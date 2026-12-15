<?php
namespace lib;

final class BepusdtAccount
{
    private $db;
    public function __construct($db) { $this->db=$db; }

    private static function groupChannels($db,array $group,int $gid): array
    {
        $info=$group['info']??'';
        if (empty($info) && $gid!==0) $info=$db->findColumn('group','info',['gid'=>0]);
        $channels=json_decode(is_string($info)?$info:'{}',true);
        return is_array($channels)?$channels:[];
    }

    public static function ineligibleReason(array $user): string
    {
        if ((int)$user['status']!==1) return '商户已停用，暂不能操作收款账号';
        if ((int)$user['pay']===2) return '收款权限待审核';
        if ((int)$user['pay']!==1) return '商户尚未开通收款权限';
        if (!empty($GLOBALS['conf']['cert_force']) && empty($user['cert'])) return '请先完成强制实名认证';
        return '';
    }

    public static function entitlement($db,int $uid,bool $lock=false,?array $platform=null): array
    {
        if ($lock && $platform===null) $platform=BepusdtPlatform::row($db,true);
        [$user,$group,$plan]=MerchantSubscription::current($db,$uid,$lock);
        $channels=self::groupChannels($db,$group,(int)$user['gid']);
        $reason=self::ineligibleReason($user);
        $eligible=$reason==='';
        $free=BepusdtPlatform::freeQuota($db,$platform);
        $usage=MerchantChannel::usage($db,$uid,$plan['self_service']);
        $planActive=(bool)$plan['active'];
        $planLimit=(int)$plan['limit'];
        $planSelf=$planActive && $plan['self_service'] && MerchantChannel::installed();
        $active=$eligible && ($planActive || $free>0);
        // 关闭免费名额时，未初始化通用自助的站点仍沿用原套餐的配置与启用门禁。
        $paidChannelsOff=$free===0 && $plan['self_service'] && !MerchantChannel::installed();
        if (!$active || $paidChannelsOff) $saveLimit=$enableLimit=0;
        elseif (!$planActive) $saveLimit=$enableLimit=$free;
        elseif (!$planSelf) $saveLimit=$enableLimit=max($free,$planLimit);
        else {
            $saveLimit=min(max($free,$planLimit),$free+max(0,$planLimit-$usage['other']['saved']));
            $enableLimit=min(max($free,$planLimit),$free+max(0,$planLimit-$usage['other']['enabled']));
        }
        return [
            'name'=>$group['name']??'默认套餐','endtime'=>$user['endtime'],'channels'=>$channels,
            'limit'=>$free===0?$planLimit:($active?$enableLimit:$free),
            'self_service'=>$free===0?$plan['self_service']:($planSelf && $planLimit>$free),
            'used'=>$usage['bepusdt']['saved']+($free===0 && $plan['self_service']?$usage['other']['saved']:0),
            'enabled_used'=>$usage['bepusdt']['enabled']+($free===0 && $plan['self_service']?$usage['other']['enabled']:0),
            'active'=>$active,'eligible'=>$eligible,'ineligible_reason'=>$reason,
            'free_limit'=>$free,'plan_active'=>$planActive,'plan_limit'=>$planLimit,'plan_self_service'=>$planSelf,
            'bepusdt_used'=>$usage['bepusdt']['saved'],'bepusdt_enabled_used'=>$usage['bepusdt']['enabled'],
            'save_limit'=>$saveLimit,'enable_limit'=>$enableLimit,
        ];
    }

    public static function requireEntitlement($db,int $uid,bool $lock=false,?array $platform=null): array
    {
        $entitlement=self::entitlement($db,$uid,$lock,$platform);
        if (!$entitlement['eligible']) throw new \InvalidArgumentException($entitlement['ineligible_reason']);
        if (!$entitlement['active']) throw new \InvalidArgumentException('当前套餐未开通自助收款或已到期，请先购买或续期');
        return $entitlement;
    }
    public function owned($uid,$id,$lock=false)
    {
        $r=$this->db->getRow('SELECT A.*,S.name,S.status,S.channel,T.name trade_type FROM pre_bepusdt_account A JOIN pre_subchannel S ON S.id=A.id AND S.uid=A.uid JOIN pre_channel C ON C.id=S.channel JOIN pre_type T ON T.id=C.type WHERE A.uid=:uid AND A.id=:id AND A.deleted_at IS NULL'.($lock?' FOR UPDATE OF A,S':''),[':uid'=>$uid,':id'=>$id]);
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
                $entitlement=self::requireEntitlement($this->db,(int)$uid,true,$platform);
                if (!$id && $entitlement['bepusdt_used'] >= $entitlement['save_limit']) throw new \InvalidArgumentException('已达到稳定币账号名额，请归档闲置账号或联系管理员调整名额');
                if ($id && !$entitlement['free_limit'] && $entitlement['self_service']) {
                    if (!$entitlement['plan_self_service']) throw new \InvalidArgumentException('当前套餐未开通通道自助配置');
                    if ($entitlement['used']>$entitlement['limit']) throw new \InvalidArgumentException('已超过套餐账号总数，请归档闲置账号');
                }
                $old=$id?$this->owned($uid,$id,true):null;
                if ($old && (int)$old['status']!==0) throw new \InvalidArgumentException('请先停用账号再编辑');
                $type=$input['trade_type']??($old['trade_type']??'usdt.trc20');
                if ($old && ($old['trade_type']!==$type || (int)$old['channel']!==(int)$parent)) throw new \InvalidArgumentException('账号币种与网络不能修改，请新增对应组合的账号');
                BepusdtNetwork::requireTemplate($this->db,$GLOBALS['conf'],$type,(int)$parent,$entitlement['channels'],true);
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
                BepusdtAddress::claim($this->db,$uid,$type,$address);
                $fields=['gateway_mode'=>$mode,'endpoint'=>$endpoint,'secret'=>$secret,'address'=>$address,'timeout'=>$timeout,
                    'active_address_key'=>$mode==='platform'?$type.':'.$address:null];
                if (!$id) {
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
        $entitlement=self::requireEntitlement($this->db,$uid);
        $r=$this->owned($uid,$id);
        BepusdtNetwork::requireTemplate($this->db,$GLOBALS['conf'],$r['trade_type'],(int)$r['channel'],$entitlement['channels']);
        if (($r['gateway_mode']??'self')==='platform') {
            BepusdtPlatform::requireAvailable($this->db,$GLOBALS['conf'],$r['trade_type']);
            return $r['tested_at']?'平台已统一校验接口，原到账测试仍有效，无需再次转账测试':'平台已统一校验接口，请直接创建测试收款';
        }
        if ($r['verified_at'] && time()-strtotime($r['verified_at'])<15) throw new \InvalidArgumentException('请稍等 15 秒再校验');
        $config=$this->config($r);
        // 探测期间释放数据库锁，回写只接受仍属于该商户的同一版本。
        try { $verified=(new BepusdtClient($config['appurl'],$config['appkey']))->probe()===true; }
        catch (\Throwable $e) { $verified=false; }
        $message=DbTransaction::run($this->db,function() use ($uid,$id,$r,$verified) {
            $platform=BepusdtPlatform::row($this->db,true);
            if ($verified) $access=self::requireEntitlement($this->db,$uid,true,$platform);
            else MerchantSubscription::current($this->db,$uid,true);
            $current=$this->owned($uid,$id,true);
            if ($current['revision']!==$r['revision'] || $current['secret']!==$r['secret']) throw new \InvalidArgumentException('配置已变更，请重新校验');
            if (!$verified) {
                $error='接口校验失败，请检查地址、证书及 Token';
                if ($current['tested_at']) $error.='。原到账测试仍有效，修复后只需重新校验接口，无需再次转账测试。';
                $this->db->update('bepusdt_account',['verified_at'=>null,'last_error'=>$error],['id'=>$id,'uid'=>$uid]);
                return $error;
            }
            $template=BepusdtNetwork::requireTemplate($this->db,$GLOBALS['conf'],$current['trade_type'],(int)$current['channel'],$access['channels'],true);
            $this->db->update('bepusdt_account',['verified_at'=>'NOW()','last_error'=>null],['id'=>$id,'uid'=>$uid]);
            $this->audit($uid,$id,'接口校验通过');
            if (!$current['tested_at']) return '接口签名校验通过，请继续测试收款与到账回调';
            $msg='接口校验通过，原到账测试仍有效，无需再次转账测试。';
            $enabled=$access['bepusdt_enabled_used'];
            if ($enabled+($current['status']?0:1)>$access['enable_limit']) return $msg.'请先停用超出名额的账号。';
            if (!$current['status']) return $msg.'可以直接启用账号。';
            $selected=$this->db->findColumn('bepusdt_route','account_id',['uid'=>$uid,'type'=>$template['type']]);
            if ((int)$selected!==(int)$id) return $msg.'账号已启用，可设为默认收款。';
            $route=self::route($this->db,$uid,$template['type'],$current['trade_type'],0);
            return $msg.($route?'已恢复默认收款。':'已保留默认设置，请核对通道的开放条件。');
        });
        if (!$verified) throw new \InvalidArgumentException($message);
        return $message;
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
            $entitlement=self::requireEntitlement($this->db,(int)$uid,true,$platform);
            $r=$this->owned($uid,$id,true);
            $template=BepusdtNetwork::requireTemplate($this->db,$GLOBALS['conf'],$r['trade_type'],(int)$r['channel'],$entitlement['channels'],true);
            if ($r['gateway_mode']==='platform') BepusdtPlatform::requireAvailable($this->db,$GLOBALS['conf'],$r['trade_type'],$platform);
            elseif (!$r['verified_at']) throw new \InvalidArgumentException('请先校验接口');
            $config=$this->config($r,$platform);
            $type=$template['type'];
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
            $activate=in_array($action,['enable','default'],true);
            if ($activate) $entitlement=self::requireEntitlement($this->db,$uid,true,$platform);
            else MerchantSubscription::current($this->db,$uid,true);
            $r=$this->owned($uid,$id,true);
            if ($activate) {
                BepusdtNetwork::requireTemplate($this->db,$GLOBALS['conf'],$r['trade_type'],(int)$r['channel'],$entitlement['channels'],true);
                if ($r['gateway_mode']==='platform') {
                    BepusdtPlatform::requireAvailable($this->db,$GLOBALS['conf'],$r['trade_type'],$platform);
                    if ($r['address']==='') throw new \InvalidArgumentException('托管账号缺少收款地址');
                }
                if ($r['gateway_mode']!=='platform' && !$r['verified_at']) {
                    throw new \InvalidArgumentException($r['tested_at']?'请重新校验接口，原到账测试仍有效，无需再次转账测试。':'请先校验接口，再测试收款与到账回调。');
                }
                if (!$r['tested_at']) throw new \InvalidArgumentException('请先完成测试收款与到账回调。');
                $additional=$action==='enable' && !$r['status']?1:0;
                if ($entitlement['bepusdt_enabled_used']+$additional>$entitlement['enable_limit']) throw new \InvalidArgumentException('已达到稳定币启用账号名额，请先停用闲置账号');
            }
            if ($action==='enable') $this->db->update('subchannel',['status'=>1],['id'=>$id,'uid'=>$uid]);
            elseif ($action==='disable') $this->db->update('subchannel',['status'=>0],['id'=>$id,'uid'=>$uid]);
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
            if (!isset(BepusdtNetwork::TYPES[$name])) return null;
            $platform=BepusdtPlatform::row($db);
            if (!$platform) return null;
            // 已选托管，或免费模式已有自有账号时，缺少默认账号应暂停该方式。
            $hosted=$db->getColumn("SELECT MAX(A.gateway_mode='platform') FROM pre_bepusdt_account A JOIN pre_subchannel S ON S.id=A.id AND S.uid=A.uid
                JOIN pre_channel C ON C.id=S.channel WHERE A.uid=:uid AND C.type=:type AND A.deleted_at IS NULL",[':uid'=>$uid,':type'=>$type]);
            if ($hosted===false || (int)$hosted===1 || ($hosted!==null && BepusdtPlatform::freeQuota($db,$platform)>0)) return false;
            return null;
        }
        try {
            $entitlement=self::requireEntitlement($db,(int)$uid);
            $r=(new self($db))->owned($uid,$route['account_id']);
            if ((int)$r['status']!==1 || !$r['tested_at'] || $entitlement['bepusdt_enabled_used']>$entitlement['enable_limit']) return false;
            if (($r['gateway_mode']??'self')==='platform') {
                if (BepusdtNetwork::normalizeAddress($name,$r['address'])==='' || !BepusdtPlatform::isAvailable($db,$GLOBALS['conf'],$name)) return false;
            } elseif (!$r['verified_at']) return false;
            $p=BepusdtNetwork::requireTemplate($db,$GLOBALS['conf'],$name,(int)$r['channel'],$entitlement['channels']);
            if ((int)$p['type']!==(int)$type || $r['trade_type']!==$name) return false;
            if ($money>0 && ((!empty($p['paymin']) && $money<$p['paymin']) || (!empty($p['paymax']) && $money>$p['paymax']))) return false;
            if (!empty($p['timestart']) || !empty($p['timestop'])) {
                $hour=(int)date('H');
                if ($p['timestart']<$p['timestop'] ? ($hour<$p['timestart'] || $hour>$p['timestop']) : ($hour<$p['timestart'] && $hour>$p['timestop'])) return false;
            }
            return ['typeid'=>$type,'typename'=>$name,'plugin'=>'bepusdt','channel'=>$p['id'],'subchannel'=>$r['id'],'rate'=>100,'mode'=>1,'apptype'=>$p['apptype'],'paymin'=>$p['paymin'],'paymax'=>$p['paymax'],'bepusdt_managed'=>1];
        } catch (\Throwable $e) { return false; }
    }
}
