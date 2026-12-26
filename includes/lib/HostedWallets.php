<?php
namespace lib;

// Keep all mutations on the same merchant service used by user/bepusdt_api.php.
final class HostedWallets
{
    private $db;
    private BepusdtAccount $accounts;
    public function __construct($db)
    {
        $this->db=$db;
        $this->accounts=new BepusdtAccount($db);
    }

    private function state(int $uid,array $platform): array
    {
        global $conf;
        $db=$this->db;
        $ent=BepusdtAccount::entitlement($db,$uid,false,$platform);
        if (!$ent['eligible']) throw new \InvalidArgumentException('unavailable');
        $templates=BepusdtNetwork::available($db,$conf,$ent['channels']);
        $status=BepusdtPlatform::publicStatus($db,$conf,$platform,$templates);
        $open=array_column($status['networks'],'type');
        $valid=$ent['eligible'] && $ent['active'];
        $routes=[];
        foreach ($db->getAll('SELECT R.type,R.account_id,T.name FROM pre_bepusdt_route R JOIN pre_type T ON T.id=R.type WHERE R.uid=:uid',[':uid'=>$uid]) as $row) {
            $routes[$row['name']]=$row;
        }
        $networks=[];
        foreach (BepusdtNetwork::TYPES as $type=>$_) {
            $route=$routes[$type]??null;
            $networks[]=['type'=>$type,'available'=>$valid && in_array($type,$open,true),
                'default_id'=>(int)($route['account_id']??0),
                'ready'=>$route && (bool)BepusdtAccount::route($db,$uid,$route['type'],$type,0)];
        }
        $wallets=[];
        $rows=$db->getAll("SELECT A.id,A.revision,A.address,A.tested_at,S.name,S.status,T.name network
            FROM pre_bepusdt_account A JOIN pre_subchannel S ON S.uid=A.uid AND S.id=A.id
            JOIN pre_channel C ON C.id=S.channel JOIN pre_type T ON T.id=C.type
            WHERE A.uid=:uid AND A.gateway_mode='platform' AND A.deleted_at IS NULL ORDER BY A.id DESC",[':uid'=>$uid]);
        // Test trade numbers begin with the local creation timestamp. Read each
        // merchant's history once, even when several wallets share a network.
        $tests=array_column($db->getAll("SELECT A.id,O.status,O.param,B.state,B.expires_at,B.paid_at,
            (O.addtime>DATE_SUB(NOW(),INTERVAL A.timeout SECOND)) open_window
            FROM (SELECT subchannel,MAX(trade_no) trade_no FROM pre_order
                WHERE uid=:uid AND tid=3 GROUP BY subchannel) L
            JOIN pre_order O ON O.trade_no=L.trade_no
            JOIN pre_bepusdt_account A ON A.uid=O.uid AND A.id=O.subchannel
            LEFT JOIN pre_bepusdt_order B ON B.trade_no=O.trade_no AND B.account_id=A.id AND B.uid=A.uid",
            [':uid'=>$uid]),null,'id');
        // Only EVM addresses (0x) are case-insensitive. Test orders do not
        // count as customer payments, even when the gateway reports success.
        $payments=array_column($db->getAll("SELECT B.account_id,MAX(B.paid_at) last_paid FROM pre_bepusdt_order B
            JOIN pre_order O ON O.trade_no=B.trade_no AND O.uid=B.uid AND O.subchannel=B.account_id
            JOIN pre_bepusdt_account A ON A.id=B.account_id AND A.uid=B.uid
            JOIN pre_type T ON T.id=O.type AND T.name=B.network
            WHERE B.uid=:uid AND B.state='paid' AND O.tid=0 AND O.status=1
            AND BINARY IF(LEFT(A.address,2)='0x',LOWER(B.address),B.address)=BINARY A.address
            GROUP BY B.account_id",[':uid'=>$uid]),'last_paid','account_id');
        foreach ($rows as $row) {
            $net=$row['network'];
            if (!isset(BepusdtNetwork::TYPES[$net])) continue;
            $id=(int)$row['id'];
            $last=$tests[$id]??null;
            $test='none';
            if ($last) {
                $marker=json_decode($last['param']??'',true);
                if (($marker['bepusdt_test']??null)===1 && ($marker['account_revision']??null)===(int)$row['revision']
                    && ($marker['platform_revision']??null)===(int)$platform['revision']) {
                    $test=$last['state']??($last['open_window']?'created':'expired');
                    if ($test==='waiting' && strtotime($last['expires_at'])<=time()) $test='expired';
                    if ($test==='paid' && ((int)$last['status']!==1 || !$last['paid_at'])) $test='unknown';
                }
            }
            $wallets[]=['id'=>$id,'revision'=>(int)$row['revision'],'network'=>$net,'name'=>$row['name'],'address'=>$row['address'],
                'enabled'=>(bool)$row['status'],'tested'=>(bool)$row['tested_at'],
                'last_paid'=>$payments[$id]??'','test'=>$test];
        }
        return ['networks'=>$networks,'wallets'=>$wallets,'saved'=>$ent['bepusdt_used'],'limit'=>$ent['save_limit']];
    }

    public function handle(array $request): array
    {
        global $conf;
        $uid=(int)$request['pid'];
        $action=$request['action']??'';
        $net=$request['network']??'';
        $id=$request['id']??0;
        $db=$this->db;
        return DbTransaction::run($db,function() use($db,$uid,$action,$net,$id,$request,$conf) {
            $platform=BepusdtPlatform::row($db,$action!=='status');
            if (!$platform || empty($conf['bepusdt_parent'])) throw new \InvalidArgumentException('unavailable');
            if ($action==='status') return $this->state($uid,$platform);
            if (!in_array($action,['add','edit','test','activate'],true) || !isset(BepusdtNetwork::TYPES[$net])
                || !is_int($id) || ($action==='add'?$id!==0:$id<1)) throw new \InvalidArgumentException('invalid');
            $ent=BepusdtAccount::requireEntitlement($db,$uid,true,$platform);
            BepusdtPlatform::requireAvailable($db,$conf,$net,$platform);
            $parent=(int)(BepusdtNetwork::parents($conf)[$net]??0);
            $template=BepusdtNetwork::requireTemplate($db,$conf,$net,$parent,$ent['channels'],true);
            $route=(int)$db->findColumn('bepusdt_route','account_id',['uid'=>$uid,'type'=>$template['type']]);
            if ($id) {
                $row=$this->accounts->owned($uid,$id,true);
                if ($row['gateway_mode']!=='platform' || $row['trade_type']!==$net || (int)$row['channel']!==$parent
                    || ($request['revision']??0)!==(int)$row['revision']) throw new \InvalidArgumentException('stale');
            }
            $result=[];
            if ($action==='add' || $action==='edit') {
                if ($id && ($id===$route || $row['status'] || $row['tested_at'])) throw new \InvalidArgumentException('locked');
                $address=trim($request['address']??'');
                $name=trim($request['name']??'');
                if ($address==='' || mb_strlen($name)>30 || preg_match('/[<>\x00-\x1f]/',$name)) throw new \InvalidArgumentException('invalid');
                if ($id && $db->getColumn("SELECT 1 FROM pre_order O LEFT JOIN pre_bepusdt_order B ON B.trade_no=O.trade_no
                    WHERE O.uid=:uid AND O.subchannel=:id AND O.status=0 AND (B.state IN ('creating','unknown') OR
                    (B.state='waiting' AND B.expires_at>NOW()) OR (B.trade_no IS NULL AND TIMESTAMPADD(SECOND,:timeout,O.addtime)>NOW())) LIMIT 1",
                    [':uid'=>$uid,':id'=>$id,':timeout'=>$row['timeout']])) throw new \InvalidArgumentException('busy');
                $id=(int)$this->accounts->save($uid,['id'=>$id,'name'=>$name,'gateway_mode'=>'platform','trade_type'=>$net,
                    'address'=>$address,'timeout'=>$row['timeout']??1200],$parent);
            } elseif ($action==='test') {
                $trade=$this->accounts->testOrder($uid,$id,$request['amount']??'');
                $result['checkout']='/pay/submit/'.$trade.'/';
            } else {
                if (($request['default_id']??0)!==$route) throw new \InvalidArgumentException('stale');
                if (!$row['tested_at']) throw new \InvalidArgumentException('unverified');
                if (!$row['status']) $this->accounts->action($uid,$id,'enable');
                $this->accounts->action($uid,$id,'default');
            }
            $this->accounts->audit($uid,$id,'MetaAPI '.$action,'admin #'.$request['actor']);
            return $result+['id'=>$id];
        });
    }
}
