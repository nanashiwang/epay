<?php
// Included by the isolated DB suite after the self-hosted multichain scenarios.
if (PHP_SAPI!=='cli' || !defined('IN_CRONLITE')) exit;
use lib\BepusdtNetwork as Network;
use lib\BepusdtPlatform as Platform;
use lib\GatewaySecrets as Secrets;

putenv('EPAY_TEST_PLATFORM_CSRF='.bin2hex(random_bytes(24)));
putenv('EPAY_TEST_MERCHANT_CSRF='.bin2hex(random_bytes(24)));
function adminBep($act,$fields=[],$options=[]) {
    return probe(array_replace(['platform_api'=>true,'administrator'=>true,'with_status'=>true,'multichain'=>true,'wire'=>true,
        'method'=>$act==='get'?'GET':'POST','get'=>['act'=>$act],'post'=>$fields+['csrf'=>getenv('EPAY_TEST_PLATFORM_CSRF')]],$options));
}
function userBep($act,$fields=[],$uid=1000,$options=[]) {
    return probe(['uid'=>$uid,'multichain'=>true,'wire'=>true,'method'=>$act==='list'?'GET':'POST','get'=>['act'=>$act],'post'=>$fields+['csrf'=>getenv('EPAY_TEST_MERCHANT_CSRF')]]+$options);
}
function testTrade($id,$amount='1.00') {
    $res=userBep('test',['id'=>(string)$id,'amount'=>$amount]);
    check($res['code']===0 && preg_match('~^/pay/submit/([0-9]+)/$~D',$res['url'],$m),'create or reuse test checkout');
    return $m[1];
}
function cashier($trade) {return probe(['multichain'=>true,'wire'=>true,'cashier'=>$trade]);}
function platformReceipt($trade,$key,$changes=[]) {
    global $DB;
    $snapshot=$DB->find('bepusdt_order','*',['trade_no'=>$trade]);
    $data=$changes+['order_id'=>$trade,'trade_id'=>$snapshot['provider_id'],'token'=>$snapshot['address'],'amount'=>(float)$snapshot['money'],
        'actual_amount'=>$snapshot['coin_amount'],'status'=>2,'block_transaction_id'=>'chain-'.$trade];
    $data['signature']=lib\BepusdtClient::sign($data,$key);
    return $data;
}
function ageBepProbe() { $GLOBALS['DB']->exec("UPDATE pre_bepusdt_platform_audit SET created_at=DATE_SUB(NOW(),INTERVAL 16 SECOND) WHERE action='开始探测'"); }

// Emulate an upgrade with mixed-case accounts, historical ciphertext, a disabled type and live receipts.
$eth='usdt.erc20'; $ethParent=(int)$parents[$eth];
$oldId=$ids[$eth];
$oldAddress='0x'.str_repeat('Ab',20);
$legacy=$DB->find('bepusdt_account','*',['id'=>$oldId]);
$DB->update('user',['gid'=>$gid,'endtime'=>$expiry],['uid'=>1001]);
$oldCopy=$DB->insert('subchannel',['uid'=>1000,'channel'=>$ethParent,'name'=>'旧账号','status'=>0,'info'=>'{}','addtime'=>'NOW()','usetime'=>'NOW()']);
$DB->insert('bepusdt_account',['id'=>$oldCopy,'uid'=>1000,'endpoint'=>$legacy['endpoint'],'secret'=>$legacy['secret'],'address'=>$oldAddress,'created_at'=>'NOW()']);
$DB->update('bepusdt_account',['address'=>$oldAddress],['id'=>$oldId]);
$DB->update('type',['status'=>0],['id'=>$type]);
$legacyPaid=$DB->getRow("SELECT * FROM pre_bepusdt_order WHERE network='usdt.erc20' AND state='paid' LIMIT 1");
$receiptAddress='0x'.str_repeat('aA',20);
$oldTx=$legacyPaid['txid'];
$oldKey=hash('sha256',$eth.'|'.$receiptAddress.'|'.$oldTx);
$DB->update('bepusdt_order',['address'=>$receiptAddress,'txid'=>$oldTx,'receipt_key'=>$oldKey],['trade_no'=>$legacyPaid['trade_no']]);
$DB->exec('ALTER TABLE pre_bepusdt_account DROP INDEX uniq_bepusdt_active_addr, DROP COLUMN gateway_mode, DROP COLUMN revision, DROP COLUMN active_address_key');
foreach (['bepusdt_platform','bepusdt_platform_audit','bepusdt_address'] as $name) $DB->exec('DROP TABLE pre_'.$name);
check(!adminBep('get')['body']['data']['migrated'] && !Platform::publicStatus($DB,$conf)['enabled'],'missing migration is read-only and closed');
result(spawn(['setup'=>true])); result(spawn(['setup'=>true]));
$upgraded=$DB->find('bepusdt_account','*',['id'=>$oldId]);
check($upgraded['gateway_mode']==='self' && $upgraded['revision']==1 && $upgraded['active_address_key']===null && $upgraded['secret']===$legacy['secret'],'upgrade preserves legacy credentials and account defaults');
check($upgraded['address']===strtolower($oldAddress) && $DB->findColumn('bepusdt_account','address',['id'=>$oldCopy])===$upgraded['address'],'legacy mixed-case duplicate is normalized for both accounts');
check($DB->findColumn('bepusdt_address','uid',['family'=>'evm','address'=>$upgraded['address']])==1000,'legacy duplicates reserve one owner');
check($DB->findColumn('bepusdt_order','receipt_key',['trade_no'=>$legacyPaid['trade_no']])===hash('sha256',$eth.'|'.strtolower($receiptAddress).'|'.$oldTx),'historical paid EVM key shares new uniqueness namespace');
check($DB->findColumn('bepusdt_order','config_snapshot',['trade_no'=>$legacyPaid['trade_no']])===$legacyPaid['config_snapshot'],'historical snapshot byte-for-byte unchanged');
check($DB->findColumn('type','status',['id'=>$type])==0 && $DB->findColumn('channel','status',['id'=>$ethParent])==0,'upgrade respects disabled type and template');
check($DB->getColumn("SELECT collation_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='pre_bepusdt_address' AND column_name='address'")==='utf8mb4_bin','binary collation in installed ownership table');
$DB->update('type',['status'=>1],['id'=>$type]);
$svc->action(1000,$oldCopy,'archive');

foreach ([['administrator'=>false,'anonymous'=>true],['administrator'=>false]] as $options) {
    $res=adminBep('get',[],$options); check($res['http']===401 && $res['body']['code']===-3,'admins only');
}
foreach (['save','save_quota','probe','enable','disable'] as $action) {
    foreach ([['method'=>'GET'],['post'=>['csrf'=>'invalid']]] as $options) {
        $res=adminBep($action,[],$options); check($res['http']===403 && $res['body']['code']===-1,'method and CSRF '.$action);
    }
}
$host='platform-gateway.invalid'; $newHost='next-platform-gateway.invalid';
$token=bin2hex(random_bytes(24)); $newToken=bin2hex(random_bytes(24));
$wire=[$host=>['key'=>$token],$newHost=>['key'=>$newToken]];
$stateFile=tempnam(sys_get_temp_dir(),'bep-local-wire-'); putenv('EPAY_TEST_WIRE_STATE='.$stateFile);
$persist=function() use (&$wire,$stateFile) {file_put_contents($stateFile,json_encode($wire,JSON_THROW_ON_ERROR),LOCK_EX);};
$persist(); register_shutdown_function(static function() use ($stateFile) {if (is_file($stateFile)) unlink($stateFile);});
$settings=['endpoint'=>'https://'.$host.'/','token'=>$token,'networks'=>[$eth,'usdc.base','usdt.trc20','usdt.solana']];
$initial=adminBep('get')['body']['data'];
check($initial['migrated'] && !$initial['configured'] && !$initial['enabled'] && count($initial['available_templates'])===12,'initial admin view and templates');
check($initial['free_accounts']===0,'新站默认按原套餐授权');
check(adminBep('save_quota',['free_accounts'=>'12'],['administrator'=>false])['http']===401,'仅管理员能保存免费名额');
foreach ([null,'',-1,'21','1.1','0foo',[],true,false] as $bad) {
    check(adminBep('save_quota',['free_accounts'=>$bad])['body']['code']===-1,'拒绝非法免费名额');
}
$quotaStatus=adminBep('save_quota',['free_accounts'=>'12'])['body']['data'];
check($quotaStatus['free_accounts']===12 && !$quotaStatus['enabled'] && !$quotaStatus['configured'] && $quotaStatus['revision']===$initial['revision'],'无需托管凭据即可独立开放 12 个名额');
check($quotaStatus['audit'][0]['action']==='保存免费名额' && $quotaStatus['audit'][0]['actor']==='local-admin' && str_contains($quotaStatus['audit'][0]['detail'],'0 个调整为 12 个'),'管理员调额审计含原值和新值');
result(spawn(['setup'=>true])); check(Platform::freeQuota($DB)===12,'常规重复迁移保留站点值');
$DB->exec('ALTER TABLE pre_bepusdt_platform DROP COLUMN free_accounts');
check(!Platform::migrated($DB) && Platform::freeQuota($DB)===0 && adminBep('save_quota',['free_accounts'=>'12'])['body']['code']===-1,'缺列的旧库只使用原套餐');
result(spawn(['setup'=>true])); check(Platform::migrated($DB) && Platform::freeQuota($DB)===0,'旧库补列默认为 0');
result(spawn(['setup'=>true,'free_accounts'=>20]));
check(Platform::freeQuota($DB)===20 && adminBep('get')['body']['data']['audit'][0]['actor']==='cli:bepusdt-setup','CLI 显式配置 20 并审计');
reject(fn()=>result(spawn(['setup'=>true,'free_accounts'=>'12.5'])),'非法 CLI 数值中止');
check(Platform::freeQuota($DB)===20,'非法 CLI 参数保留设置');
adminBep('save_quota',['free_accounts'=>'0']);
foreach ([['endpoint'=>'http://'.$host],['endpoint'=>'https://127.0.0.1/'],['endpoint'=>'https://'.$host.':8080/'],['token'=>''],['token'=>'short'],['token'=>str_repeat('x',257)],['networks'=>['usdt.unsupported']]] as $bad) {
    check(adminBep('save',$bad+$settings)['body']['code']===-1,'invalid platform setting rejected');
}
$saved=adminBep('save',$settings)['body'];
check($saved['code']===0 && $saved['credentials_changed'] && $saved['data']['has_token'] && !$saved['data']['verified_at'],'saving first token requires verification');
$secret=$DB->findColumn('bepusdt_platform','secret',['id'=>1]);
check(!str_contains(json_encode($saved),$token) && !str_contains(json_encode($saved),$secret) && Secrets::decrypt($secret,0,'bepusdt-platform')===['token'=>$token],'admin response omits token and ciphertext');
reject(fn()=>Secrets::decrypt($secret,1000),'platform secret independent purpose and UID');
$same=adminBep('save',['token'=>'','networks'=>implode(',',$settings['networks'])]+$settings)['body'];
check($same['code']===0 && !$same['credentials_changed'] && $DB->findColumn('bepusdt_platform','secret',['id'=>1])===$secret,'blank token preserves original ciphertext');
check(adminBep('enable')['body']['code']===-1,'no enable without probe');
check(adminBep('probe',['csrf'=>getenv('EPAY_TEST_MERCHANT_CSRF')])['http']===403,'merchant CSRF cannot authorize platform probe');
check(adminBep('probe')['body']['code']===0,'actual admin API validates signed echo');
check(adminBep('probe')['body']['code']===-1,'probe cooldown covers repeats');
check(adminBep('save',['token'=>'','networks'=>'']+$settings)['body']['code']===0 && adminBep('enable')['body']['code']===-1,'no enable without open template');
adminBep('save',['token'=>'']+$settings); check(adminBep('enable')['body']['data']['enabled'],'enable verified gateway');
$public=userBep('list'); $view=json_encode($public);
check($public['platform']['enabled'] && count($public['platform']['networks'])===4 && !str_contains($view,$host) && !str_contains($view,$token) && !str_contains($view,$secret),'merchant only sees available network metadata');
ageBepProbe(); $wire[$host]['key']=$newToken;$persist(); $failed=adminBep('probe')['body'];
check($failed['code']===-1 && !$failed['data']['enabled'] && !$failed['data']['verified_at'] && !str_contains(json_encode($failed),$token),'failed signed echo clears verification, pauses, safe error');
check(adminBep('probe')['body']['code']===-1,'cooldown also covers failure');
$wire[$host]['key']=$token;$persist(); ageBepProbe(); adminBep('probe'); adminBep('enable');

$addr='0x'.str_repeat('aBcd',10);
// Different from the historical AbAb address. Another UID must never acquire it while claimed.
$fields=['gateway_mode'=>'platform','trade_type'=>$eth,'address'=>$addr];
foreach ([['address'=>''],['address'=>'invalid'],['endpoint'=>$settings['endpoint']],['token'=>$token],['trade_type'=>'usdc.erc20'],['gateway_mode'=>'unexpected']] as $bad) {
    check(userBep('save',$bad+$fields)['code']===-1,'hosted form rejects invalid inputs');
}
$gatewayId=userBep('save',$fields)['id']; $acct=$svc->owned(1000,$gatewayId);
check($acct['name']===Network::label($eth) && $acct['address']===strtolower($addr) && $acct['endpoint']==='' && $acct['active_address_key']===$eth.':'.strtolower($addr),'default label, canonical wallet and unique key');
check(Secrets::decrypt($acct['secret'],1000)===['mode'=>'platform'] && !str_contains(json_encode(userBep('list')),$host),'merchant ciphertext contains only mode');
check(userBep('save',$fields)['code']===-1 && userBep('save',['address'=>strtolower($addr)]+$fields,1001)['code']===-1,'unique pair and cross-merchant ownership');
check(userBep('save',['gateway_mode'=>'self','name'=>'自有','endpoint'=>$input['endpoint'],'token'=>$token]+$fields,1001)['code']===-1,'self-hosted cannot claim another owner');
$sibling=userBep('save',['trade_type'=>'usdc.base']+$fields)['id']; check($sibling>0,'same merchant can use its EVM wallet on another chain');
check(userBep('verify',['id'=>(string)$gatewayId])['code']===0,'hosted verify never calls gateway');
$hostType=(int)$DB->findColumn('channel','type',['id'=>$ethParent]); $DB->delete('bepusdt_route',['uid'=>1000,'type'=>$hostType]);
check(lib\Channel::getSubmitInfo($hostType,$eth,1000,$gid,1)===false,'unselected hosted account cannot fall back to platform pool');
check(userBep('enable',['id'=>(string)$gatewayId])['code']===-1,'hosted requires a paid test');
foreach (['usdt.trc20'=>'T'.str_repeat('B',33),'usdt.solana'=>str_repeat('B',44)] as $pair=>$base) {
    $variant=substr($base,0,-1).'b';
    $a=userBep('save',['trade_type'=>$pair,'address'=>$base]+$fields,1001);
    $b=userBep('save',['trade_type'=>$pair,'address'=>$variant]+$fields);
    check($a['code']===0 && $b['code']===0 && !Network::sameAddress($pair,$base,$variant),'binary wallet ownership on '.$pair);
    userBep('archive',['id'=>(string)$a['id']],1001); userBep('archive',['id'=>(string)$b['id']]);
}
check(userBep('save',['trade_type'=>'usdt.solana','address'=>str_repeat('A',32)]+$fields)['code']===-1,'Solana checked after decoding Base58');
$race=$fields; $race['address']='0x'.str_repeat('A1',20);
$req=['multichain'=>true,'get'=>['act'=>'save'],'post'=>$race+['csrf'=>getenv('EPAY_TEST_MERCHANT_CSRF')]];
$p1=spawn(['uid'=>1000]+$req); $p2=spawn(['uid'=>1001]+$req);
$r1=json_decode(result($p1),true); $r2=json_decode(result($p2),true);
$codes=[$r1['code'],$r2['code']];sort($codes);check($codes===[-1,0],'two PHP processes racing for one address yield one winner');
$winner=$r1['code']===0?1000:1001;
check((int)$DB->findColumn('bepusdt_address','uid',['family'=>'evm','address'=>strtolower($race['address'])])===$winner,'database owner matches successful save');
userBep('archive',['id'=>(string)($r1['id']??$r2['id'])],$winner);
check(!$DB->findColumn('bepusdt_address','uid',['family'=>'evm','address'=>strtolower($race['address'])]),'archive releases unused wallet');

// Exercise the real pay.php -> Plugin::loadForPay -> php://input callback. Only the network peers are simulated.
$temp=sys_get_temp_dir().'/bep-http-'.bin2hex(random_bytes(6)); mkdir($temp,0700);
$router=$temp.'/router.php'; $guard=bin2hex(random_bytes(24));
putenv('EPAY_TEST_HTTP_GUARD='.$guard); putenv('EPAY_TEST_HTTP_ROOT='.ROOT);
file_put_contents($router, <<<'ROUTER'
<?php
if (PHP_SAPI!=='cli-server' || $_SERVER['REMOTE_ADDR']!=='127.0.0.1' || !hash_equals(getenv('EPAY_TEST_HTTP_GUARD'),$_SERVER['HTTP_X_TEST_GUARD']??'') || !preg_match('~^/pay/notify/([0-9]{10,32})/$~D',$_SERVER['REQUEST_URI'],$match)) {http_response_code(404);exit;}
define('BEPUSDT_LOOPBACK_TEST',true);
require getenv('EPAY_TEST_HTTP_ROOT').'tests/bepusdt-bootstrap.php';
require ROOT.'tests/bepusdt-test-transport.php';
foreach (['bepusdt_parent','bepusdt_parents','bepusdt_cutover'] as $field) $conf[$field]=$DB->findColumn('config','v',['k'=>$field]);
$_GET['s']='notify/'.$match[1].'/'; chdir(ROOT); require ROOT.'pay.php';
ROUTER
);
$socket=stream_socket_server('tcp://127.0.0.1:0'); $listen=stream_socket_get_name($socket,false); fclose($socket);
$server=proc_open([PHP_BINARY,'-S',$listen,'-t',$temp,$router],[['pipe','r'],['file',$temp.'/log','a'],['file',$temp.'/log','a']],$pipes);
fclose($pipes[0]);
try {
    $started=false;
    for ($i=0;$i<100;$i++) {
        $ping=@stream_socket_client('tcp://'.$listen,$error,$message,0.1);
        if ($ping) {fclose($ping);$started=true;break;} usleep(10000);
    }
    check($started,'isolated HTTP callback server ready');
    $deliver=static function(string $trade,array $data) use ($listen,$guard): string {
        $options=['method'=>'POST','header'=>"Content-Type: application/json\r\nX-Test-Guard: ".$guard,'content'=>json_encode($data),'ignore_errors'=>true,'timeout'=>4];
        return (string)file_get_contents('http://'.$listen.'/pay/notify/'.$trade.'/',false,stream_context_create(['http'=>$options]));
    };
    $unversioned=testTrade($gatewayId,'2.00');
    $DB->update('order',['param'=>'{"bepusdt_test":1}'],['trade_no'=>$unversioned]);
    check(cashier($unversioned)['type']==='error','pre-migration unsent test cannot qualify current config');
    $first=testTrade($gatewayId); check($first===testTrade($gatewayId),'reuse unsent same-version test');
    $gate='bep-checkout-'.bin2hex(random_bytes(12));
    check((int)$DB->getColumn('SELECT GET_LOCK(:gate,0)',[':gate'=>$gate])===1,'test holds the synthetic reply');
    putenv('EPAY_TEST_CREATE_GATE='.$gate);
    $checkout=spawn(['multichain'=>true,'wire'=>true,'cashier'=>$first]);
    putenv('EPAY_TEST_CREATE_GATE');
    try {
        $deadline=microtime(true)+5;
        while ($DB->findColumn('bepusdt_order','state',['trade_no'=>$first])!=='creating' && microtime(true)<$deadline) usleep(10000);
        check($DB->findColumn('bepusdt_order','state',['trade_no'=>$first])==='creating','real checkout committed its reservation before upstream reply');
        $adminBefore=Platform::row($DB);
        $rotation=['endpoint'=>'https://'.strtoupper($host).':443','token'=>$newToken]+$settings;
        $denied=adminBep('save',$rotation)['body'];
        check($denied['code']===-1 && str_contains($denied['msg'],$first) && Platform::row($DB)===$adminBefore,'concurrent same-instance rotation is rejected atomically during create');
    } finally {
        $DB->getColumn('SELECT RELEASE_LOCK(:gate)',[':gate'=>$gate]);
    }
    check(json_decode(result($checkout),true)['type']==='jump' && $first===testTrade($gatewayId),'reuse unexpired verified snapshot');
    check(adminBep('save',$rotation)['body']['code']===-1 && Platform::row($DB)===$adminBefore,'waiting for payment still protects token');
    check($deliver($first,platformReceipt($first,$newToken))==='fail' && $DB->findColumn('order','status',['trade_no'=>$first])==0,'an upstream that already changed its signing token cannot settle the old order');
    $snapshot=Secrets::decrypt($DB->findColumn('bepusdt_order','config_snapshot',['trade_no'=>$first]),1000);
    check($snapshot['gateway_mode']==='platform' && $snapshot['address']===strtolower($addr) && $snapshot['account_revision']===1 && $snapshot['platform_revision']==$saved['data']['revision'],'encrypted order binds address and both revisions');
    check($snapshot['appkey']===$token && lib\Channel::getSub($gatewayId)['appkey']==='','only trusted order code resolves platform token');
    $next=testTrade($gatewayId,'1.10'); check($next!==$first,'amount change requires new test');
    $fields['address']='0x'.str_repeat('cdEF',10);
    check(userBep('save',['id'=>(string)$gatewayId]+$fields)['code']===0,'edit disabled account');
    check(cashier($next)['type']==='error','unopened old version test cannot bind edited wallet');
    $fresh=testTrade($gatewayId); check($fresh!==$first && $fresh!==$next && testTrade($gatewayId)===$fresh,'new version gets its own reusable order within the same second');
    check($deliver($first,platformReceipt($first,$token))==='ok' && !$svc->owned(1000,$gatewayId)['tested_at'],'old callback paid but edited config still awaits test');
    check(cashier($fresh)['type']==='jump','fresh cashier');
    $upper=platformReceipt($fresh,$token,['token'=>$fields['address']]);
    check($deliver($fresh,$upper)==='ok' && (bool)$svc->owned(1000,$gatewayId)['tested_at'],'real PHP callback accepts mixed-case EVM');
    $expired=testTrade($gatewayId,'2.20'); cashier($expired);
    $DB->update('bepusdt_order',['expires_at'=>'2020-01-01 00:00:00'],['trade_no'=>$expired]);
    check(testTrade($gatewayId,'2.20')!==$expired,'expired upstream checkout is not reused');
    check($deliver($expired,platformReceipt($expired,$token,['status'=>3]))==='ok'
        && $DB->findColumn('bepusdt_order','state',['trade_no'=>$expired])==='expired','signed expiry is recorded before attempting token rotation');
    $beforeRotation=Platform::row($DB);
    $denied=adminBep('save',$rotation)['body'];
    check($denied['code']===-1 && str_contains($denied['msg'],$expired) && Platform::row($DB)===$beforeRotation,
        'an expired hosted checkout still blocks a different token on its own instance');
    check($deliver($expired,platformReceipt($expired,$newToken))==='fail'
        && $DB->findColumn('order','status',['trade_no'=>$expired])==0,'expired checkout still requires the original signing token');
    check($deliver($expired,platformReceipt($expired,$token))==='ok'
        && $DB->findColumn('bepusdt_order','state',['trade_no'=>$expired])==='paid','late success under the original token settles the expired checkout');
    check(userBep('enable',['id'=>(string)$gatewayId])['code']===0 && userBep('default',['id'=>(string)$gatewayId])['code']===0,'tested hosted account can be selected');
    check(userBep('save',['id'=>(string)$gatewayId]+$fields)['code']===-1,'edit requires disabling account first');
    $ethType=$DB->findColumn('channel','type',['id'=>$ethParent]);
    $route=lib\Channel::getSubmitInfo($ethType,$eth,1000,$gid,1);check($route['subchannel']==$gatewayId && $route['rate']===100,'hosted selected in normal route');
    $GLOBALS['platform_payment']=true; check(lib\BepusdtAccount::route($DB,1000,$ethType,$eth,1)===null,'platform purchases use their own channels');unset($GLOBALS['platform_payment']);
    $parent=$ethParent; $type=$ethType;
    foreach ([1,2,4] as $tid) { $order=makeOrder($gatewayId,$tid);check(cashier($order['trade_no'])['type']==='error','platform payment cannot start on merchant gateway'); }
    $moneyBefore=$DB->findColumn('user','money',['uid'=>1000]);
    $businesses=[];
    foreach ([0,1] as $payerMode) {
        $DB->update('user',['mode'=>$payerMode],['uid'=>1000]);
        $external='hosted-api-'.$payerMode;
        $res=probe(['wire'=>true,'multichain'=>true,'pay_api'=>$external,'trade_type'=>$eth]);
        check($res['code']==1,'signed merchant pay API');
        $order=$DB->find('order','*',['out_trade_no'=>$external]); $businesses[]=$order['trade_no'];
        check($order['subchannel']==$gatewayId && $order['money']===$order['getmoney'] && $order['realmoney']==='1.00','payer fee mode, minimum fee and random price excluded');
        check(cashier($order['trade_no'])['type']==='jump','real plugin sends address-bound create');
    }
    $beforeRevoke=testTrade($gatewayId,'1.20'); check(cashier($beforeRevoke)['type']==='jump','test opened before network revocation');
    $open=testTrade($gatewayId); check(cashier($open)['type']==='jump','test created before credential rotation');
    $pendingNoCashier=makeOrder($gatewayId);
    adminBep('save',['token'=>'','networks'=>['usdc.base']]+$settings);
    check(lib\Channel::getSubmitInfo($ethType,$eth,1000,$gid,1)===false && cashier($pendingNoCashier['trade_no'])['type']==='error','network revocation blocks new routing and new snapshots');
    $rows=array_column(userBep('list')['data'],null,'id');check(!$rows[$gatewayId]['platform_ready'] && $rows[$ids['usdt.trc20']]['platform_ready'],'revoked hosted network leaves self account operational');
    check(userBep('test',['id'=>(string)$gatewayId])['code']===-1 && userBep('verify',['id'=>(string)$gatewayId])['code']===-1,'merchant cannot trigger revoked gateway');
    adminBep('save',['token'=>'']+$settings);
    check($deliver($beforeRevoke,platformReceipt($beforeRevoke,$token))==='ok' && !$svc->owned(1000,$gatewayId)['tested_at'],'reopening a network does not let its revoked test qualify');
    adminBep('disable');
    check(!$svc->config($svc->owned(1000,$gatewayId))['platform_available'] && lib\BepusdtAccount::route($DB,1000,$ethType,$eth,1)===false,'disabled platform preserves historical channel identity and closes new routes');
    $trade=$businesses[0];$paid=platformReceipt($trade,$token,['token'=>$fields['address']]);
    check($deliver($trade,platformReceipt($trade,$token,['status'=>3]))==='ok'
        && $DB->findColumn('bepusdt_order','state',['trade_no'=>$trade])==='expired','business expiry allows the subsequent late paid callback');
    check($deliver($trade,$paid)==='ok' && $deliver($trade,$paid)==='ok','disabled platform confirms one real business callback');
    check($DB->getColumn('SELECT COUNT(*) FROM pre_collection_notify WHERE trade_no=:t AND success=1',[':t'=>$trade])==1 && $DB->findColumn('order','notify',['trade_no'=>$trade])==0,'wire merchant validates downstream signature and acknowledges exactly once');
    check($DB->findColumn('user','money',['uid'=>1000])===$moneyBefore && !$DB->getColumn('SELECT COUNT(*) FROM pre_record WHERE trade_no=:t',[':t'=>$trade]),'no principal, fee or referral credit');
    $collision=platformReceipt($businesses[1],$token,['block_transaction_id'=>$paid['block_transaction_id'],'token'=>strtolower($fields['address'])]);
    check($deliver($businesses[1],$collision)==='fail' && $DB->findColumn('order','status',['trade_no'=>$businesses[1]])==0,'canonical address deduplicates the chain receipt transactionally');
    $settings2=['endpoint'=>'https://'.$newHost.'/','token'=>$newToken,'networks'=>$settings['networks']];
    // The in-flight probe captures the old revision. A second PHP/DB session rotates it before the reply.
    ageBepProbe();
    $updated=null;
    $duringProbe=static function($credentials) use ($settings2,&$updated) {
        $updated=adminBep('save',$settings2)['body'];
        return new class {public function probe(){return true;}};
    };
    reject(fn()=>Platform::probe($DB,'local-admin',$duringProbe),'stale successful probe cannot overwrite concurrent credential rotation');
    check($updated['credentials_changed'] && $updated['data']['revision']===$saved['data']['revision']+1 && !$updated['data']['verified_at'] && !$updated['data']['enabled'],'rotate endpoint and token: pause, advance version, reset probe');
    check(!$svc->owned(1000,$gatewayId)['tested_at'] && (bool)$svc->owned(1000,$ids['usdt.solana'])['tested_at'],'rotation resets only hosted tests');
    // Instance A still owes callbacks. Instance B can rotate its own token independently.
    $isolated=['token'=>bin2hex(random_bytes(24))]+$settings2;
    $independent=adminBep('save',$isolated)['body'];
    check($independent['code']===0 && $independent['credentials_changed'],'pending old-instance orders do not block the new instance rotating independently');
    $wrongReturn=adminBep('save',['endpoint'=>$settings['endpoint'],'token'=>'']+$isolated)['body'];
    check($wrongReturn['code']===-1 && adminBep('get')['body']['data']['endpoint']===$settings2['endpoint'],'returning with an inherited incompatible token is rejected');
    check(adminBep('save',$settings)['body']['code']===0,'returning with the original token preserves pending callbacks');
    check(adminBep('save',$settings2)['body']['code']===0,'the independent instance can resume while original receipts drain');
    $audit=adminBep('get')['body']['data']['audit'];
    check(count(array_diff(['停用托管','启用托管','保存配置','探测通过','探测失败'],array_column($audit,'action')))===0 && $audit[0]['actor']==='local-admin','admin actions carry actor and redacted audit details');
    ageBepProbe(); adminBep('probe'); adminBep('enable');
    check(lib\BepusdtAccount::route($DB,1000,$ethType,$eth,1)===false,'updated gateway still requires merchant acceptance');
    $afterRotation=testTrade($gatewayId);check($afterRotation!==$open && cashier($afterRotation)['type']==='jump','rotated platform gets new checkout');
    check($deliver($open,platformReceipt($open,$wire[$host]['key']))==='ok' && !$svc->owned(1000,$gatewayId)['tested_at'],'old signed test cannot qualify new platform revision');
    check($deliver($afterRotation,platformReceipt($afterRotation,$token))==='fail','rotated order rejects prior credential');
    check($deliver($afterRotation,platformReceipt($afterRotation,$newToken))==='ok' && (bool)$svc->owned(1000,$gatewayId)['tested_at'],'new signed test restores eligibility');

    $trade=$businesses[1]; $oldOrder=$DB->find('bepusdt_order','*',['trade_no'=>$trade]);
    foreach (['payment-review','merchant-channel'] as $sqlFile) foreach (explode(';',file_get_contents(ROOT.'install/'.$sqlFile.'.sql')) as $sql) if (trim($sql)!=='') $DB->exec($sql);
    $wire[$host]['inspect']=['trade_id'=>$oldOrder['provider_id'],'order_id'=>$trade,'fiat'=>'CNY','trade_type'=>$eth,'token'=>$fields['address'],'money'=>$oldOrder['money'],'actual_amount'=>$oldOrder['coin_amount'],'status'=>2]; $persist();
    check(str_contains(result(spawn(['wire'=>true,'multichain'=>true,'review_trade'=>$trade])),'重发原始签名回调') && $DB->findColumn('order','status',['trade_no'=>$trade])==0,'online PaymentReview uses original gateway evidence only');
    $svc->action(1000,$gatewayId,'disable'); $svc->action(1000,$gatewayId,'unroute');
    $svc->action(1000,$gatewayId,'archive');
    check($DB->findColumn('bepusdt_account','active_address_key',['id'=>$gatewayId])===null && userBep('save',$fields,1001)['code']===-1,'archive frees active slot but preserves in-flight wallet owner');
    $DB->update('user',['endtime'=>'2020-01-01 00:00:00'],['uid'=>1000]);
    check($deliver($trade,platformReceipt($trade,$token))==='ok' && $DB->findColumn('order','status',['trade_no'=>$trade])==1,'archived, expired merchant receives pre-rotation business callback');
    $DB->update('user',['endtime'=>$expiry],['uid'=>1000]);
    check(userBep('save',$fields,1001)['code']===0,'after last in-flight order settles another owner may register');

    $modeFields=['id'=>(string)$sibling,'trade_type'=>'usdc.base','address'=>$addr];
    $modeTest=testTrade($sibling);check(cashier($modeTest)['type']==='jump','hosted checkout before mode switch');
    check(userBep('save',$modeFields+['gateway_mode'=>'self','endpoint'=>$settings['endpoint'],'name'=>'自有'])['code']===-1,'platform credential cannot be inherited by self mode');
    $asSelf=$modeFields+['gateway_mode'=>'self','endpoint'=>$settings['endpoint'],'token'=>$token,'name'=>'自有'];
    check(userBep('save',$asSelf)['code']===0 && !$svc->owned(1000,$sibling)['tested_at'],'switch to self requires fresh verification');
    check($deliver($modeTest,platformReceipt($modeTest,$newToken))==='ok' && !$svc->owned(1000,$sibling)['tested_at'],'old hosted test does not qualify self mode');
    adminBep('disable'); check(userBep('verify',['id'=>(string)$sibling])['code']===0 && testTrade($sibling)!==$modeTest,'self gateway probe and test independent from platform');
    ageBepProbe(); adminBep('probe');adminBep('enable');
    check(userBep('save',['gateway_mode'=>'platform']+$modeFields)['code']===0 && $svc->owned(1000,$sibling)['revision']==3,'self back to hosted advances version');
    $wire[$newHost]['reply_address']='0x'.str_repeat('f',40); $persist();
    $wrong=testTrade($sibling);
    check(cashier($wrong)['type']==='error' && $DB->findColumn('bepusdt_order','state',['trade_no'=>$wrong])==='unknown','mismatched destination becomes unknown without redirect');
    $svc->action(1000,$sibling,'archive');
    check((int)$DB->findColumn('bepusdt_address','uid',['family'=>'evm','address'=>strtolower($addr)])===1000,'unknown order retains the requested wallet lock after archive');
    unset($wire[$newHost]['reply_address']); $persist();
    $cipher=$DB->findColumn('bepusdt_order','config_snapshot',['trade_no'=>$wrong]);
    try {
        $DB->update('bepusdt_order',['config_snapshot'=>substr($cipher,0,12)],['trade_no'=>$wrong]);
        $unreadable=adminBep('save',$isolated)['body'];
        check($unreadable['code']===-1 && str_contains($unreadable['msg'],$wrong) && str_contains($unreadable['msg'],'快照'),'unreadable in-flight snapshot cannot silently authorize a credential change');
    } finally {
        $DB->update('bepusdt_order',['config_snapshot'=>$cipher],['trade_no'=>$wrong]);
    }
    $blocked=adminBep('save',$isolated)['body'];
    check($blocked['code']===-1 && str_contains($blocked['msg'],$wrong),'unknown outcome still protects the original endpoint after account archive');
    check(adminBep('disable')['body']['code']===0 && adminBep('save',['token'=>'','networks'=>[]]+$settings2)['body']['code']===0,'unknown allows pause and network-only edits');
    check(adminBep('save',['token'=>$isolated['token']]+$settings)['body']['code']===0,'after A drains its own orders it accepts a new token while B has an unknown order');

    // Existing administrator orders created before cutover have no BEpusdt snapshot.
    $adminParent=$DB->insert('channel',['type'=>$ethType,'plugin'=>'bepusdt','mode'=>0,'status'=>1,'name'=>'旧管理员网关','rate'=>'100.00',
        'config'=>json_encode(['address'=>$oldAddress,'appkey'=>$token,'appurl'=>$settings['endpoint']])]);
    $legacyOrder=makeOrder(0,3);$trade=$legacyOrder['trade_no'];
    $DB->update('order',['channel'=>$adminParent,'addtime'=>'2020-01-01 00:00:00'],['trade_no'=>$trade]);
    $data=['order_id'=>$trade,'trade_id'=>'legacy-'.$trade,'amount'=>1,'token'=>strtolower($oldAddress),'status'=>2];
    $data['signature']=lib\BepusdtClient::sign($data,$token);
    check($deliver($trade,$data)==='ok' && $DB->findColumn('order','status',['trade_no'=>$trade])==1,'legacy administrator receipt keeps normal settlement and EVM case rules');
} finally {
    proc_terminate($server); proc_close($server); unlink($router); unlink($temp.'/log'); rmdir($temp);
}
