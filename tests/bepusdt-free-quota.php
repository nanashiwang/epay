<?php
// 由订阅套件载入，沿用独立测试库、随机临时密钥和内存网关。
if (PHP_SAPI!=='cli' || !defined('IN_CRONLITE')) exit;
use lib\BepusdtAccount;
use lib\BepusdtPlatform;
use lib\Channel;

$quotaChecks=$checks;
$genericGroup=$DB->insert('group',['name'=>'通用测试套餐','config'=>'{"merchant_channels_enabled":1,"merchant_channels_accounts":5}','info'=>'{}']);
$merchants=[4201=>[0,null],4202=>[$gid,'2020-01-01 00:00:00'],4203=>[$genericGroup,'2020-01-01 00:00:00']];
$groupOptions=['merchant_channels'=>1];
$conf['merchant_channels']=1;
$eventsBefore=(int)$DB->getColumn('SELECT COUNT(*) FROM pre_subscription_event');
$bepusdtKey=bin2hex(random_bytes(24));
$quotaHost='free-bepusdt.invalid';
$wire[$quotaHost]=['key'=>$bepusdtKey]; $persist();
$quotaSettings=['endpoint'=>'https://'.$quotaHost.'/','token'=>$bepusdtKey,'networks'=>['usdt.erc20','usdc.base']];
check(adminBep('save',$quotaSettings)['body']['code']===0,'准备独立测试实例');
ageBepProbe(); check(adminBep('probe')['body']['code']===0 && adminBep('enable')['body']['code']===0,'测试实例探测通过并开放托管');
$beforeQuota=BepusdtPlatform::row($DB);
check(adminBep('save_quota',['free_accounts'=>'12'])['body']['code']===0,'管理员启用 12 个共享免费名额');
$afterQuota=BepusdtPlatform::row($DB);
foreach (['endpoint','secret','networks','enabled','revision','verified_at'] as $keyName) check($afterQuota[$keyName]===$beforeQuota[$keyName],'调额保留实例字段 '.$keyName);
$typeIds=[];
foreach (['usdt.erc20','usdc.base'] as $network) $typeIds[$network]=(int)$DB->findColumn('channel','type',['id'=>$parents[$network]]);
$quotaAccounts=[];
foreach ($merchants as $freeUid=>[$freeGid,$endtime]) {
    $DB->insert('user',['uid'=>$freeUid,'gid'=>$freeGid,'endtime'=>$endtime,'key'=>'synthetic-key','status'=>1,'pay'=>1,'money'=>'23.45','msgconfig'=>serialize([])]);
    $subscription=userBep('list',[],$freeUid,$groupOptions)['subscription'];
    check($subscription['active'] && $subscription['eligible'] && !$subscription['plan_active'] && $subscription['free_limit']===12 && $subscription['save_limit']===12 && $subscription['enable_limit']===12,'默认、新增及两种过期组均按站点名额授权');
    foreach (['platform'=>'usdt.erc20','self'=>'usdc.base'] as $mode=>$network) {
        $address='0x'.str_pad(dechex($freeUid),40,'0',STR_PAD_LEFT);
        $form=['gateway_mode'=>$mode,'trade_type'=>$network,'address'=>$address];
        if ($mode==='self') $form+=['endpoint'=>$quotaSettings['endpoint'],'name'=>'自有网关','token'=>$bepusdtKey];
        $saved=userBep('save',$form,$freeUid,$groupOptions);
        check($saved['code']===0,'两种方式均可保存 '.$mode);
        $account=(int)$saved['id']; $quotaAccounts[$freeUid][$mode]=$account;
        $op=['id'=>(string)$account];
        $verify=userBep('verify',$op,$freeUid,$groupOptions);
        check($verify['code']===0 && str_contains($verify['msg'],'测试收款'),'新账号的接口校验提示继续测试');
        $notTested=userBep('enable',$op,$freeUid,$groupOptions);
        check($notTested['code']===-1 && str_contains($notTested['msg'],'测试收款'),'到账测试前保持停用并提示测试收款');
        $test=userBep('test',$op,$freeUid,$groupOptions);
        check($test['code']===0 && preg_match('~/([0-9]+)/$~D',$test['url'],$match),'免费账号创建收款测试');
        $trade=$match[1];
        check(probe(['wire'=>true,'multichain'=>true,'cashier'=>$trade]+$groupOptions)['type']==='jump','收银台创建对应网关快照');
        check(result(spawn(['wire'=>true,'multichain'=>true,'notify'=>$trade,'data'=>platformReceipt($trade,$bepusdtKey)]+$groupOptions))==='1','网关签名通知完成测试验收');
        check(userBep('enable',$op,$freeUid,$groupOptions)['code']===0 && userBep('default',$op,$freeUid,$groupOptions)['code']===0,'合格商户可启用并设默认');
        $typeId=$typeIds[$network];
        check(isset(Channel::getTypes($freeUid,$freeGid)[$typeId]) && (int)Channel::getSubmitInfo($typeId,$network,$freeUid,$freeGid,1)['subchannel']===$account,'枚举与默认收款账号一致');
        $orderNo='free-'.$freeUid.'-'.$mode;
        $api=probe(['wire'=>true,'multichain'=>true,'uid'=>$freeUid,'pay_api'=>$orderNo,'trade_type'=>$network]+$groupOptions);
        check($api['code']===1,'真实签名商户 API 创建免费直收订单');
        $order=$DB->find('order','*',['uid'=>$freeUid,'out_trade_no'=>$orderNo]);
        check((int)$order['subchannel']===$account && $order['money']===$order['getmoney'] && $order['money']===$order['realmoney'],'商户零费且跳过最低费和随机加价');
        $business=$order['trade_no'];
        check(probe(['wire'=>true,'multichain'=>true,'cashier'=>$business]+$groupOptions)['type']==='jump','实际业务单进入对应收银台');
        if ($freeUid===4201 && $mode==='self') $inFlight=$business;
        else check(result(spawn(['wire'=>true,'multichain'=>true,'notify'=>$business,'data'=>platformReceipt($business,$bepusdtKey)]+$groupOptions))==='1','免费业务单按原快照到账');
    }
    $u=$DB->find('user','gid,endtime,money',['uid'=>$freeUid]);
    check((int)$u['gid']===(int)$freeGid && $u['endtime']===$endtime && $u['money']==='23.45','领取名额和直收后保留原用户组、有效期与余额');
    check(lib\MerchantChannel::count($DB,$freeUid)===0 && lib\MerchantChannel::count($DB,$freeUid,true)===0,'免费账号不占通用套餐的保存和启用数');
}
check($DB->getColumn('SELECT COUNT(*) FROM pre_subscription_event')==$eventsBefore,'站点授权不产生订阅事件');
$uidTest=4201; $selfId=$quotaAccounts[$uidTest]['self']; $hostedId=$quotaAccounts[$uidTest]['platform'];
$selfOp=['id'=>(string)$selfId]; $hostedOp=['id'=>(string)$hostedId]; $baseType=$typeIds['usdc.base'];
$baseParent=(int)$parents['usdc.base'];
$selected=static fn()=>Channel::getSubmitInfo($baseType,'usdc.base',$uidTest,0,1);
$webTrade='2026121500000000001';
$webOrder=['trade_no'=>$webTrade,'out_trade_no'=>'free-cashier','uid'=>$uidTest,'tid'=>0,'type'=>0,'channel'=>0,'subchannel'=>0,
    'name'=>'免费商户收银台','money'=>'1.00','addtime'=>'NOW()','status'=>0,'notify_url'=>'https://example.invalid/notify','return_url'=>'https://example.invalid/return'];
$DB->insert('order',$webOrder);
$web=result(spawn(['wire'=>true,'multichain'=>true,'submit2'=>$webTrade,'typeid'=>$baseType]+$groupOptions));
$resolved=$DB->find('order','*',['trade_no'=>$webTrade]);
check(str_contains($web,'/pay/'.$webTrade) && (int)$resolved['subchannel']===$selfId && $resolved['realmoney']==='1.00' && $resolved['getmoney']==='1.00','网站收银台选择免费商户的本人网关并按原价建单');
foreach ([2,4] as $platformTid) {
    $platformTrade='202612150000000000'.$platformTid;
    $DB->insert('order',['trade_no'=>$platformTrade,'out_trade_no'=>'platform-'.$platformTid,'tid'=>$platformTid,'type'=>$baseType,'channel'=>$baseParent,'subchannel'=>$selfId,'realmoney'=>'1.00','getmoney'=>'1.00']+$webOrder);
    check(cashier($platformTrade)['type']==='error' && !$DB->find('bepusdt_order','trade_no',['trade_no'=>$platformTrade]),'充值与订阅拒绝免费商户直收凭据');
}
$assertBlocked=function(string $type) use ($DB,$selfOp,$uidTest,$selected,$groupOptions) {
    $before=(int)$DB->getColumn('SELECT COUNT(*) FROM pre_order');
    $listing=userBep('list',[],$uidTest,$groupOptions);
    check(!in_array('usdc.base',array_column($listing['networks'],'type'),true) && !in_array('usdc.base',array_column($listing['platform']['networks'],'type'),true),'两类列表筛掉已关闭组合 '.$type);
    foreach (['test','enable','default'] as $action) check(userBep($action,$selfOp,$uidTest,$groupOptions)['code']===-1,'关闭组合拒绝 '.$action);
    check($selected()===false && (int)$DB->getColumn('SELECT COUNT(*) FROM pre_order')===$before,'关闭组合不写测试订单且不回退 '.$type);
};
$DB->update('type',['status'=>0],['id'=>$baseType]); $assertBlocked('全站支付类型'); $DB->update('type',['status'=>1],['id'=>$baseType]);
$DB->update('channel',['daystatus'=>1],['id'=>$baseParent]); $assertBlocked('模板日停用'); $DB->update('channel',['daystatus'=>0],['id'=>$baseParent]);
$DB->update('channel',['status'=>1],['id'=>$baseParent]); $assertBlocked('模板误入公共池'); $DB->update('channel',['status'=>0],['id'=>$baseParent]);
$configuredParents=$conf['bepusdt_parents'];
$withoutBase=json_decode($configuredParents,true); unset($withoutBase['usdc.base']);
$conf['bepusdt_parents']=json_encode($withoutBase); $DB->update('config',['v'=>$conf['bepusdt_parents']],['k'=>'bepusdt_parents']);
$assertBlocked('撤销模板映射');
$conf['bepusdt_parents']=$configuredParents; $DB->update('config',['v'=>$configuredParents],['k'=>'bepusdt_parents']);
$oldGroupInfo=$DB->findColumn('group','info',['gid'=>0]);
$DB->update('group',['info'=>json_encode([$baseType=>['channel'=>0]])],['gid'=>0]); $assertBlocked('默认用户组');
$DB->update('group',['info'=>$oldGroupInfo],['gid'=>0]);
check((int)$selected()['subchannel']===$selfId,'恢复类型后默认账号继续生效');
$unchanged=$DB->find('bepusdt_account','revision,tested_at,verified_at',['id'=>$hostedId]);
check(adminBep('save_quota',['free_accounts'=>'1'])['body']['code']===0 && $selected()===false,'降到一个免费名额时超限暂停');
check($DB->find('bepusdt_account','revision,tested_at,verified_at',['id'=>$hostedId])===$unchanged,'调额不改变托管账号和验收');
check(userBep('disable',$hostedOp,$uidTest)['code']===0 && (int)$selected()['subchannel']===$selfId,'停用超额账号后原默认恢复');
check(adminBep('disable')['body']['code']===0 && (int)$selected()['subchannel']===$selfId && userBep('test',$selfOp,$uidTest)['code']===0,'托管单独暂停时自有网关仍可测试和收款');
check(userBep('test',$hostedOp,$uidTest)['code']===-1,'暂停仅拦截托管测试');
$DB->exec('UPDATE pre_bepusdt_account SET verified_at=DATE_SUB(NOW(),INTERVAL 16 SECOND) WHERE id=:id',[':id'=>$selfId]);
$wire[$quotaHost]['key']=bin2hex(random_bytes(32)); $persist();
$oldTest=$DB->findColumn('bepusdt_account','tested_at',['id'=>$selfId]);
$failedVerify=userBep('verify',$selfOp,$uidTest);
check($failedVerify['code']===-1 && str_contains($failedVerify['msg'],'无需再次转账测试') && $selected()===false,'已测试的自有账号重验失败暂停，错误提示只需复验接口');
$afterFailure=$DB->find('bepusdt_account','verified_at,tested_at',['id'=>$selfId]);
check(!$afterFailure['verified_at'] && $afterFailure['tested_at']===$oldTest,'接口失验仍保留此前到账测试');
foreach (['default','enable'] as $action) {
    $paused=userBep($action,$selfOp,$uidTest);
    check($paused['code']===-1 && str_contains($paused['msg'],'无需再次转账测试'),'接口失验时操作提示只需重新校验 '.$action);
}
$wire[$quotaHost]['key']=$bepusdtKey; $persist();
$verified=userBep('verify',$selfOp,$uidTest);
check($verified['code']===0 && str_contains($verified['msg'],'无需再次转账测试') && str_contains($verified['msg'],'已恢复默认收款') && (int)$selected()['subchannel']===$selfId,'重新校验即可恢复默认且提示准确');
check(adminBep('save_quota',['free_accounts'=>'0'])['body']['code']===0 && $selected()===false,'关闭免费授权后恢复原套餐');
check(result(spawn(['wire'=>true,'multichain'=>true,'notify'=>$inFlight,'data'=>platformReceipt($inFlight,$bepusdtKey)]))==='1' && (int)$DB->findColumn('order','status',['trade_no'=>$inFlight])===1,'关闭授权后在途业务单仍按快照到账');
check(userBep('records',[],$uidTest)['code']===0,'暂停后可查看记录');
check(adminBep('save_quota',['free_accounts'=>'12'])['body']['code']===0,'重新开放免费名额');
foreach ([['pay',2,'待审核'],['pay',0,'收款权限'],['status',0,'停用'],['cert',0,'实名']] as [$field,$value,$reason]) {
    $original=$DB->findColumn('user',$field,['uid'=>$uidTest]);
    $opts=['cert_force'=>$field==='cert'?1:0]+$groupOptions;
    $DB->update('user',[$field=>$value],['uid'=>$uidTest]);
    $s=userBep('list',[],$uidTest,$opts)['subscription'];
    check(!$s['eligible'] && !$s['active'] && $s['enable_limit']===0 && str_contains($s['ineligible_reason'],$reason),'真实资格原因 '.$reason);
    foreach (['verify','test','enable','default'] as $action) check(userBep($action,$selfOp,$uidTest,$opts)['code']===-1,'资格不符拒绝 '.$action);
    $selfForm=['gateway_mode'=>'self','trade_type'=>'usdc.base','name'=>'测试','endpoint'=>$quotaSettings['endpoint'],'token'=>$bepusdtKey];
    check(userBep('save',$selfForm,$uidTest,$opts)['code']===-1,'资格不符不能新增账号');
    $conf['cert_force']=$opts['cert_force'];
    check($selected()===false && !isset(Channel::getTypes($uidTest,0)[$baseType]),'资格不符无可用默认路由');
    unset($conf['cert_force']); $DB->update('user',[$field=>$original],['uid'=>$uidTest]);
}
// 同一 UID 的两个独立 PHP 进程竞争最后一个保存名额。
$raceUid=4210;
$DB->insert('user',['uid'=>$raceUid,'gid'=>0,'status'=>1,'pay'=>1,'key'=>'synthetic-key']);
$raceIds=[];
for ($savedCount=0;$savedCount<11;$savedCount++) $raceIds[]=$svc->save($raceUid,['endpoint'=>'https://8.8.8.8/']+$selfForm,$baseParent);
$request=['uid'=>$raceUid,'wire'=>true,'multichain'=>true,'get'=>['act'=>'save'],'post'=>$selfForm+['csrf'=>getenv('EPAY_TEST_MERCHANT_CSRF')]];
$DB->db->beginTransaction();
try {
    $DB->getColumn('SELECT uid FROM pre_user WHERE uid=:uid FOR UPDATE',[':uid'=>$raceUid]);
    $a=spawn($request); $b=spawn($request);
} finally { $DB->db->commit(); }
$codes=[json_decode(result($a),true)['code'],json_decode(result($b),true)['code']]; sort($codes);
check($codes===[-1,0] && BepusdtAccount::entitlement($DB,$raceUid)['bepusdt_used']===12,'第 12 个免费名额由两个并发请求竞争，只成功一个');
check(userBep('save',$selfForm,$raceUid)['code']===-1,'拒绝第 13 个未归档账号');
BepusdtPlatform::saveFreeQuota($DB,1,'本地并发测试');
$DB->exec('UPDATE pre_bepusdt_account SET verified_at=NOW(),tested_at=NOW() WHERE uid=:uid',[':uid'=>$raceUid]);
$enable=$request; $enable['get']=['act'=>'enable']; $enable['post']=['id'=>(string)$raceIds[0],'csrf'=>getenv('EPAY_TEST_MERCHANT_CSRF')];
$a=spawn($enable); $enable['post']['id']=(string)$raceIds[1]; $b=spawn($enable);
$codes=[json_decode(result($a),true)['code'],json_decode(result($b),true)['code']]; sort($codes);
check($codes===[-1,0] && BepusdtAccount::entitlement($DB,$raceUid)['bepusdt_enabled_used']===1,'同一启用名额并发只成功一个');
BepusdtPlatform::saveFreeQuota($DB,0,'本地回归');
check(userBep('disable',$selfOp,$uidTest)['code']===0 && userBep('unroute',$selfOp,$uidTest)['code']===0 && userBep('archive',$selfOp,$uidTest)['code']===0,'关闭名额后仍可停用、取消默认并归档');
echo '稳定币免费名额：'.($checks-$quotaChecks)." 项通过\n";
