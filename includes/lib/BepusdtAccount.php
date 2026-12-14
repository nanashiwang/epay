<?php
namespace lib;

final class BepusdtAccount
{
    private $db;
    public function __construct($db) { $this->db=$db; }
    public function owned($uid,$id,$lock=false)
    {
        $r=$this->db->getRow('SELECT A.*,S.name,S.status,S.channel,T.name trade_type FROM pre_bepusdt_account A JOIN pre_subchannel S ON S.id=A.id AND S.uid=A.uid JOIN pre_channel C ON C.id=S.channel JOIN pre_type T ON T.id=C.type WHERE A.uid=:uid AND A.id=:id AND A.deleted_at IS NULL'.($lock?' FOR UPDATE':''),[':uid'=>$uid,':id'=>$id]);
        if (!$r) throw new \InvalidArgumentException('收款账号不存在');
        return $r;
    }
    public function audit($uid,$id,$action,$detail='') { $this->db->insert('bepusdt_audit',['uid'=>$uid,'account_id'=>$id,'action'=>$action,'detail'=>$detail,'created_at'=>'NOW()']); }
    public function config(array $r,?array $platform=null,bool $credentials=true): array
    {
        $type=$r['trade_type']??$this->db->getColumn('SELECT T.name FROM pre_subchannel S JOIN pre_channel C ON C.id=S.channel JOIN pre_type T ON T.id=C.type WHERE S.id=:id AND S.uid=:uid',[':id'=>$r['id'],':uid'=>$r['uid']]);
        $mode=$r['gateway_mode']??'self';
        $result=['gateway_mode'=>$mode,'account_revision'=>(int)($r['revision']??1),'platform_revision'=>0,'platform_available'=>true,
            'address'=>$r['address'],'trade_type'=>$type,'timeout'=>(int)$r['timeout'],'bepusdt_managed'=>1,
            'account_id'=>(int)$r['id'],'owner_uid'=>(int)$r['uid'],'mode'=>1,'costrate'=>0];
        if ($mode==='self') return $result+['appurl'=>$r['endpoint'],'appkey'=>GatewaySecrets::decrypt($r['secret'],$r['uid'])['token']];
        $platform=$platform??BepusdtPlatform::row($this->db);
        $result['platform_revision']=(int)($platform['revision']??0);
        $result['platform_available']=$mode==='platform' && $platform && BepusdtPlatform::isAvailable($this->db,$GLOBALS['conf'],$type,$platform);
        // Generic channel reads (including Plugin::loadForPay on a historical callback) need no platform secret.
        if ($credentials && $result['platform_available']) return $result+BepusdtPlatform::credentials($platform);
        return $result+['appurl'=>'','appkey'=>''];
    }

    public function save($uid,array $input,$parent)
    {
        $mode=$input['gateway_mode']??'self';
        if (!in_array($mode,['self','platform'],true)) throw new \InvalidArgumentException('网关接入模式不正确');
        $endpoint=$input['endpoint']??'';
        $token=$input['token']??'';
        if ($mode==='platform') {
            if ($endpoint!=='' || $token!=='') throw new \InvalidArgumentException('平台托管模式禁止提交网关地址或 Token');
            if (empty($input['trade_type'])) throw new \InvalidArgumentException('请选择平台开放的币种与网络');
        }
        if (!$parent) throw new \InvalidArgumentException('该币种与网络尚未开通，请联系管理员更新收款模板');
        if ($mode==='self') {
            $endpoint=GatewayHttp::endpoint($endpoint);
            GatewayHttp::addresses(parse_url($endpoint,PHP_URL_HOST));
        }
        $id=(int)($input['id']??0);
        $timeout=filter_var($input['timeout']??1200,FILTER_VALIDATE_INT);
        if ($timeout<120 || $timeout>3600) throw new \InvalidArgumentException('付款窗口须为 120–3600 秒');
        try {
            return DbTransaction::run($this->db,function() use($uid,$input,$parent,$id,$mode,$endpoint,$token,$timeout) {
                $platform=BepusdtPlatform::row($this->db,true);
                if (!$platform) throw new \InvalidArgumentException('请联系管理员完成 BEpusdt 地址归属迁移');
                $policy=MerchantSubscription::requireActive($this->db,$uid,true);
                if ($policy['self_service']) MerchantChannel::quota($this->db,$uid,false,$id?0:1);
                $old=$id?$this->owned($uid,$id,true):null;
                if ($old && (int)$old['status']!==0) throw new \InvalidArgumentException('请先停用账号再编辑');
                $type=$input['trade_type']??($old['trade_type']??'usdt.trc20');
                if ($old && ($old['trade_type']!==$type || (int)$old['channel']!==(int)$parent)) throw new \InvalidArgumentException('账号币种与网络不能修改，请新增对应组合的账号');
                $address=BepusdtNetwork::normalizeAddress($type,trim($input['address']??''));
                $name=trim($input['name']??'');
                if ($mode==='platform') {
                    BepusdtPlatform::requireAvailable($this->db,$GLOBALS['conf'],$type,$platform);
                    if ($address==='') throw new \InvalidArgumentException('平台托管必须填写本人收款地址');
                    if ($name==='') $name=BepusdtNetwork::label($type);
                    $secret=GatewaySecrets::encrypt(['mode'=>'platform'],$uid);
                } else {
                    $token=trim($token);
                    if ($token==='' && $old && $old['gateway_mode']==='self') $token=GatewaySecrets::decrypt($old['secret'],$uid)['token'];
                    if (!preg_match('/\A[\x21-\x7e]{8,256}\z/D',$token)) throw new \InvalidArgumentException('请填写 8–256 位 API Token');
                    $secret=GatewaySecrets::encrypt(['token'=>$token],$uid);
                }
                if ($name==='' || mb_strlen($name)>30) throw new \InvalidArgumentException('账号名称请填写 1–30 个字');
                $p=$this->db->getRow('SELECT C.*,T.name typename,T.status type_status FROM pre_channel C JOIN pre_type T ON T.id=C.type WHERE C.id=:id',[':id'=>$parent]);
                if (!$p || $p['typename']!==$type || (int)$p['type_status']!==1 || $p['plugin']!=='bepusdt' || (int)$p['mode']!==1 || (int)$p['status']!==0 || (json_decode($p['config'],true)['bepusdt_managed']??null)!==1) throw new \RuntimeException('该币种与网络的 BEpusdt 自助收款模板未配置或已关闭');
                BepusdtAddress::claim($this->db,$uid,$type,$address);
                $fields=['gateway_mode'=>$mode,'endpoint'=>$endpoint,'secret'=>$secret,'address'=>$address,'timeout'=>$timeout,
                    'active_address_key'=>$mode==='platform'?$type.':'.$address:null];
                if (!$id) {
                    $count=$this->db->getColumn('SELECT COUNT(*) FROM pre_bepusdt_account WHERE uid=:uid AND deleted_at IS NULL',[':uid'=>$uid]);
                    if ($count>=$policy['limit']) throw new \InvalidArgumentException('已达到套餐账号数量，请归档闲置账号或联系管理员调整套餐');
                    $id=$this->db->insert('subchannel',['uid'=>$uid,'channel'=>$parent,'name'=>$name,'status'=>0,'info'=>'{}','addtime'=>'NOW()','usetime'=>'NOW()']);
                    $this->db->insert('bepusdt_account',$fields+['id'=>$id,'uid'=>$uid,'created_at'=>'NOW()']);
                } else {
                    $this->db->update('subchannel',['name'=>$name],['id'=>$id,'uid'=>$uid]);
                    $this->db->update('bepusdt_account',$fields+['revision'=>$old['revision']+1,'verified_at'=>null,'tested_at'=>null,'last_error'=>null],['id'=>$id,'uid'=>$uid]);
                    if ($old['address']!==$address) BepusdtAddress::releaseUnused($this->db,$uid,$type,$old['address']);
                }
                $this->audit($uid,$id,$old?'修改配置':'新增账号');
                return $id;
            });
        } catch (\PDOException $e) {
            if (($e->errorInfo[1]??null)===1062 && str_contains($e->getMessage(),'uniq_bepusdt_active_addr')) throw new \InvalidArgumentException('该网络和地址已有托管账号，请使用原账号或先归档');
            throw $e;
        }
    }

    public function listing($uid,?array $status=null): array
    {
        $status=$status??BepusdtPlatform::publicStatus($this->db,$GLOBALS['conf']);
        $open=array_column($status['networks'],'type');
        $rows=$this->db->getAll('SELECT A.id,A.gateway_mode,A.endpoint,A.address,A.timeout,A.verified_at,A.tested_at,A.last_callback,A.last_error,S.name,S.status,T.name trade_type,R.account_id default_id FROM pre_bepusdt_account A JOIN pre_subchannel S ON S.id=A.id AND S.uid=A.uid JOIN pre_channel C ON C.id=S.channel JOIN pre_type T ON T.id=C.type LEFT JOIN pre_bepusdt_route R ON R.account_id=A.id AND R.uid=A.uid AND R.type=C.type WHERE A.uid=:uid AND A.deleted_at IS NULL ORDER BY A.id DESC',[':uid'=>$uid]);
        if ($rows===false) throw new \RuntimeException('请联系管理员完成 BEpusdt 接入迁移');
        foreach ($rows as &$row) {
            $row['platform_ready']=$row['gateway_mode']==='self' || in_array($row['trade_type'],$open,true);
            if ($row['gateway_mode']==='platform') $row['endpoint']='';
        }
        return $rows;
    }

    public function verify($uid,$id): string
    {
        MerchantSubscription::requireActive($this->db,$uid);
        $r=$this->owned($uid,$id);
        if (($r['gateway_mode']??'self')==='platform') {
            BepusdtPlatform::requireAvailable($this->db,$GLOBALS['conf'],$r['trade_type']);
            return '平台已统一校验接口，请直接创建测试收款';
        }
        $c=$this->config($r);
        if ($r['verified_at'] && time()-strtotime($r['verified_at'])<15) throw new \InvalidArgumentException('请稍等 15 秒再校验');
        try { (new BepusdtClient($c['appurl'],$c['appkey']))->probe(); }
        catch (\Throwable $e) { $this->db->update('bepusdt_account',['verified_at'=>null,'last_error'=>'接口校验失败，请检查地址、证书及 Token'],['id'=>$id,'secret'=>$r['secret']]); throw $e; }
        if (!$this->db->exec('UPDATE pre_bepusdt_account SET verified_at=NOW(),last_error=NULL WHERE id=:id AND secret=:secret',[':id'=>$id,':secret'=>$r['secret']])) throw new \RuntimeException('配置已变更，请重新校验');
        $this->audit($uid,$id,'接口校验通过');
        return '接口签名校验通过，请继续测试收款与到账回调';
    }
    public static function testVersion(array $config): array
    {
        return ['gateway_mode'=>$config['gateway_mode'],'account_revision'=>$config['account_revision'],
            'platform_revision'=>$config['platform_revision']];
    }

    public static function matchesTest(array $snapshot,string $network,array $current): bool
    {
        return $network===$current['trade_type'] && $current['platform_available']
            && !array_diff_assoc(self::testVersion($current),$snapshot)
            && ($snapshot['appurl']??null)===$current['appurl']
            && isset($snapshot['appkey'],$snapshot['address']) && hash_equals($current['appkey'],$snapshot['appkey'])
            && BepusdtNetwork::sameAddress($network,$snapshot['address'],$current['address']);
    }

    public function testOrder(int $uid,int $id,string $amount): string
    {
        $amount=BepusdtClient::decimal($amount,2);
        if ((float)$amount<0.1 || (float)$amount>100) throw new \InvalidArgumentException('测试金额须为 0.10–100.00 元');
        return DbTransaction::run($this->db,function() use ($uid,$id,$amount) {
            $platform=BepusdtPlatform::row($this->db,true);
            $policy=MerchantSubscription::requireActive($this->db,$uid,true);
            $r=$this->owned($uid,$id,true);
            if ($r['gateway_mode']==='platform') BepusdtPlatform::requireAvailable($this->db,$GLOBALS['conf'],$r['trade_type'],$platform);
            elseif (!$r['verified_at']) throw new \InvalidArgumentException('请先校验接口');
            $config=$this->config($r,$platform);
            $type=$this->db->findColumn('channel','type',['id'=>$r['channel']]);
            if (isset($policy['channels'][$type]) && (int)$policy['channels'][$type]['channel']===0) throw new \InvalidArgumentException('套餐已关闭该支付方式');
            $marker=json_encode(['bepusdt_test'=>1]+self::testVersion($config),JSON_THROW_ON_ERROR);
            $old=$this->db->getRow("SELECT O.trade_no,B.state,B.config_snapshot,B.network,B.address
                FROM pre_order O LEFT JOIN pre_bepusdt_order B ON B.trade_no=O.trade_no
                WHERE O.uid=:uid AND O.subchannel=:id AND O.channel=:channel AND O.type=:type AND O.tid=3 AND O.status=0
                  AND O.money=:money AND O.param=:marker AND O.addtime>DATE_SUB(NOW(),INTERVAL 1 HOUR)
                  AND ((B.trade_no IS NULL AND TIMESTAMPADD(SECOND,:timeout,O.addtime)>NOW())
                      OR (B.state='waiting' AND B.expires_at>NOW() AND B.uid=O.uid AND B.account_id=O.subchannel AND B.channel_id=O.channel))
                ORDER BY O.addtime DESC,O.trade_no DESC LIMIT 1",
                [':uid'=>$uid,':id'=>$id,':channel'=>$r['channel'],':type'=>$type,':money'=>$amount,':marker'=>$marker,':timeout'=>$r['timeout']]);
            if ($old) {
                if ($old['state']===null) return $old['trade_no'];
                if (self::matchesTest(GatewaySecrets::decrypt($old['config_snapshot'],$uid),$old['network'],$config)
                    && ($config['address']==='' || BepusdtNetwork::sameAddress($r['trade_type'],$config['address'],$old['address']))) return $old['trade_no'];
            }
            $trade=date('YmdHis').random_int(10000,99999);
            $url=$GLOBALS['siteurl'].'user/bepusdt.php?paid='.$trade;
            $this->db->insert('order',['trade_no'=>$trade,'out_trade_no'=>'bepusdt-test-'.$trade,'uid'=>$uid,'tid'=>3,'type'=>$type,'channel'=>$r['channel'],'subchannel'=>$id,
                'name'=>BepusdtNetwork::label($r['trade_type']).' 收款测试','money'=>$amount,'realmoney'=>$amount,'getmoney'=>$amount,'addtime'=>'NOW()','status'=>0,'notify_url'=>$url,'return_url'=>$url,
                'domain'=>$_SERVER['HTTP_HOST'],'ip'=>$GLOBALS['clientip'],'param'=>$marker]);
            $this->audit($uid,$id,'创建测试订单',$trade);
            return $trade;
        });
    }

    public function action($uid,$id,$action)
    {
        return DbTransaction::run($this->db,function() use($uid,$id,$action) {
            $platform=BepusdtPlatform::row($this->db,true);
            MerchantSubscription::current($this->db,$uid,true);
            $r=$this->owned($uid,$id,true);
            if (in_array($action,['enable','default'],true)) {
                $policy=MerchantSubscription::requireActive($this->db,$uid);
                if ($policy['self_service']) MerchantChannel::quota($this->db,$uid,true,$action==='enable' && !$r['status']?1:0);
                if ($r['gateway_mode']==='platform') {
                    BepusdtPlatform::requireAvailable($this->db,$GLOBALS['conf'],$r['trade_type'],$platform);
                    if ($r['address']==='') throw new \InvalidArgumentException('托管账号缺少收款地址');
                }
                if (($r['gateway_mode']!=='platform' && !$r['verified_at']) || !$r['tested_at']) throw new \InvalidArgumentException('请先通过接口校验和测试订单到账验收');
                $enabled=$this->db->getColumn('SELECT COUNT(*) FROM pre_bepusdt_account A JOIN pre_subchannel S ON S.id=A.id WHERE A.uid=:uid AND A.deleted_at IS NULL AND S.status=1 AND A.id<>:id',[':uid'=>$uid,':id'=>$id]);
                if ($enabled>=$policy['limit']) throw new \InvalidArgumentException('已达到套餐启用账号数量，请先停用其它账号');
            }
            if ($action==='enable') $this->db->update('subchannel',['status'=>1],['id'=>$id]);
            elseif ($action==='disable') $this->db->update('subchannel',['status'=>0],['id'=>$id]);
            elseif ($action==='default') {
                if ((int)$r['status']!==1) throw new \InvalidArgumentException('请先启用账号');
                $type=$this->db->findColumn('channel','type',['id'=>$r['channel']]);
                $this->db->exec('INSERT INTO pre_bepusdt_route (uid,type,account_id) VALUES (:uid,:type,:id) ON DUPLICATE KEY UPDATE account_id=VALUES(account_id)',[':uid'=>$uid,':type'=>$type,':id'=>$id]);
            } elseif ($action==='unroute') $this->db->delete('bepusdt_route',['uid'=>$uid,'account_id'=>$id]);
            elseif ($action==='archive') {
                if ($r['status'] || $this->db->find('bepusdt_route','uid',['uid'=>$uid,'account_id'=>$id])) throw new \InvalidArgumentException('请先停用并取消默认');
                $this->db->update('bepusdt_account',['deleted_at'=>'NOW()','active_address_key'=>null],['id'=>$id,'uid'=>$uid]);
                BepusdtAddress::releaseUnused($this->db,$uid,$r['trade_type'],$r['address']);
            } else throw new \InvalidArgumentException('未知操作');
            $this->audit($uid,$id,$action);
        });
    }
    public static function route($db,$uid,$type,$name,$money)
    {
        if (empty($GLOBALS['conf']['bepusdt_parent']) || !empty($GLOBALS['platform_payment'])) return null;
        $route=$db->find('bepusdt_route','*',['uid'=>$uid,'type'=>$type]);
        if (!$route) {
            if (!isset(BepusdtNetwork::TYPES[$name]) || !BepusdtPlatform::row($db)) return null;
            // A hosted account is an explicit direct-wallet choice; never let an unset default
            // quietly fall through to a platform pool for the same payment type.
            if ($db->getColumn("SELECT 1 FROM pre_bepusdt_account A JOIN pre_subchannel S ON S.id=A.id AND S.uid=A.uid
                JOIN pre_channel C ON C.id=S.channel WHERE A.uid=:uid AND C.type=:type AND A.gateway_mode='platform'
                  AND A.deleted_at IS NULL LIMIT 1",[':uid'=>$uid,':type'=>$type])) return false;
            return null;
        }
        try {
            $policy=MerchantSubscription::requireActive($db,$uid);
            if (isset($policy['channels'][$type]) && (int)$policy['channels'][$type]['channel']===0) return false;
            $r=(new self($db))->owned($uid,$route['account_id']);
            $enabled=$db->getColumn('SELECT COUNT(*) FROM pre_bepusdt_account A JOIN pre_subchannel S ON S.id=A.id WHERE A.uid=:uid AND A.deleted_at IS NULL AND S.status=1',[':uid'=>$uid]);
            if ((int)$r['status']!==1 || !$r['tested_at'] || $enabled>$policy['limit']) return false;
            if (($r['gateway_mode']??'self')==='platform') {
                if (BepusdtNetwork::normalizeAddress($name,$r['address'])==='' || !BepusdtPlatform::isAvailable($db,$GLOBALS['conf'],$name)) return false;
            } elseif (!$r['verified_at']) return false;
            if ($policy['self_service']) MerchantChannel::quota($db,$uid,true);
            $p=$db->getRow('SELECT C.*,T.status type_status FROM pre_channel C JOIN pre_type T ON T.id=C.type WHERE C.id=:id',[':id'=>$r['channel']]);
            if (!$p || (int)$p['type_status']!==1 || $p['plugin']!=='bepusdt' || (int)$p['mode']!==1 || (int)$p['type']!==(int)$type || !empty($p['daystatus']) || !isset(BepusdtNetwork::TYPES[$name]) || $r['trade_type']!==$name || (int)$p['status']!==0 || (json_decode($p['config'],true)['bepusdt_managed']??null)!==1) return false;
            if ($money>0 && ((!empty($p['paymin']) && $money<$p['paymin']) || (!empty($p['paymax']) && $money>$p['paymax']))) return false;
            if (!empty($p['timestart']) || !empty($p['timestop'])) {
                $hour=(int)date('H');
                if ($p['timestart']<$p['timestop'] ? ($hour<$p['timestart'] || $hour>$p['timestop']) : ($hour<$p['timestart'] && $hour>$p['timestop'])) return false;
            }
            return ['typeid'=>$type,'typename'=>$name,'plugin'=>'bepusdt','channel'=>$p['id'],'subchannel'=>$r['id'],'rate'=>100,'mode'=>1,'apptype'=>$p['apptype'],'paymin'=>$p['paymin'],'paymax'=>$p['paymax'],'bepusdt_managed'=>1];
        } catch (\Throwable $e) { return false; }
    }
}
