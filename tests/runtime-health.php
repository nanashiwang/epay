<?php
require __DIR__.'/merchant-operations.php';
use lib\RuntimeHealth as Health;
use lib\WorkerRuntime as Worker;
$start=$checks;
foreach(explode(';',file_get_contents(ROOT.'install/payment-review.sql')) as $sql)if(trim($sql)!=='')$DB->exec($sql);
$conf['version']=2053;$conf['msgconfig_group']=0;
$key=tempnam(sys_get_temp_dir(),'epay-health-key-');file_put_contents($key,random_bytes(32));chmod($key,0600);putenv('EPAY_COLLECTION_KEY_FILE='.$key);
function healthRow($report,$name){foreach($report['checks'] as $r)if($r['name']===$name)return $r;return null;}
try {
    foreach([['collection_account','secret','collection','id'],['bepusdt_order','config_snapshot','bepusdt','trade_no'],['merchant_channel_order','config_snapshot','merchant-order','trade_no']] as [$table,$field,$purpose,$pk])foreach($DB->getAll('SELECT * FROM pre_'.$table) as $r)$DB->update($table,[$field=>lib\GatewaySecrets::encrypt(['synthetic'=>true],$r['uid'],$purpose)],[$pk=>$r[$pk]]);
    $platformSecret=lib\GatewaySecrets::encrypt(['token'=>bin2hex(random_bytes(24))],0,'bepusdt-platform');
    $DB->update('bepusdt_platform',['secret'=>$platformSecret,'endpoint'=>'https://gateway.invalid/'],['id'=>1]);
    $placeholder=lib\GatewaySecrets::encrypt(['mode'=>'platform'],1000,'bepusdt');
    $DB->insert('bepusdt_account',['id'=>99999999,'uid'=>1000,'endpoint'=>'','secret'=>$placeholder,'gateway_mode'=>'platform','address'=>'T'.str_repeat('A',33),'active_address_key'=>'usdt.trc20:T'.str_repeat('A',33),'created_at'=>'NOW()']);
    check(lib\GatewaySecrets::decrypt($placeholder,1000,'bepusdt')===['mode'=>'platform'],'hosted account placeholder uses normal runtime purpose');
    Worker::beat($DB,'collection');Worker::beat($DB,'subscription','disabled');
    check(Health::check($DB,$conf)['ok'],'health reads platform and hosted-account ciphertext');
    $DB->update('bepusdt_platform',['secret'=>$placeholder],['id'=>1]);
    check(!healthRow(Health::check($DB,$conf),'收款主密钥')['ok'],'platform sample must decrypt with its own purpose and UID');
    $DB->update('bepusdt_platform',['secret'=>$platformSecret],['id'=>1]);
    $DB->update('bepusdt_account',['secret'=>$platformSecret],['id'=>99999999]);
    check(!healthRow(Health::check($DB,$conf),'收款主密钥')['ok'],'merchant sample rejects platform credentials');
    $DB->update('bepusdt_account',['secret'=>$placeholder],['id'=>99999999]);
    lib\BepusdtPlatform::saveFreeQuota($DB,12,'运行检查');
    $DB->exec('ALTER TABLE pre_bepusdt_platform DROP COLUMN free_accounts');
    check(!healthRow(Health::check($DB,$conf),'收款扩展迁移')['ok'] && lib\BepusdtPlatform::freeQuota($DB)===0,'缺少站点名额列时健康检查提示迁移，原套餐仍可读取');
    $DB->exec('ALTER TABLE pre_bepusdt_platform ADD free_accounts tinyint unsigned NOT NULL DEFAULT 0');
    check(healthRow(Health::check($DB,$conf),'收款扩展迁移')['ok'],'补列后通过运行检查');
    lib\BepusdtPlatform::saveFreeQuota($DB,12,'运行检查');
    $DB->exec('ALTER TABLE pre_bepusdt_account DROP INDEX uniq_bepusdt_active_addr');
    check(!healthRow(Health::check($DB,$conf),'收款扩展迁移')['ok'] && lib\BepusdtPlatform::freeQuota($DB)===0,'缺少归属约束时停发免费名额且提示迁移');
    $DB->exec('ALTER TABLE pre_bepusdt_account ADD UNIQUE KEY uniq_bepusdt_active_addr (active_address_key)');
    $DB->exec('RENAME TABLE pre_payment_review TO pre_payment_review_hidden');
    check(!healthRow(Health::check($DB,$conf),'收款扩展迁移')['ok'],'missing migration fails');$DB->exec('RENAME TABLE pre_payment_review_hidden TO pre_payment_review');
    $DB->exec('ALTER TABLE pre_payment_review DROP COLUMN result');check(!healthRow(Health::check($DB,$conf),'收款扩展迁移')['ok'],'missing column fails');$DB->exec("ALTER TABLE pre_payment_review ADD result varchar(300) NOT NULL DEFAULT ''");
    $old=file_get_contents($key);file_put_contents($key,random_bytes(32));check(!healthRow(Health::check($DB,$conf),'收款主密钥')['ok'],'wrong 32 byte key cannot pass old ciphertext check');file_put_contents($key,$old);
    check(Health::check($DB,$conf,time()+700)['exit_code']===2,'stale worker is retryable startup failure');
    Worker::beat($DB,'subscription','error');check(!Health::check($DB,$conf)['ok'],'failed reminder heartbeat fails even when mail disabled');Worker::beat($DB,'subscription','disabled');
    check(!Health::check($DB,array_replace($conf,['msgconfig_group'=>1]))['ok'],'enabled mail requires active task completion');
    check(Health::check($DB,array_replace($conf,['version'=>1]))['exit_code']===1,'old schema fails permanently');
    $DB->update('order',['subchannel'=>91,'notify'=>-1,'endtime'=>date('Y-m-d H:i:s',time()-7200)],['trade_no'=>$managed]);$DB->update('merchant_channel_order',['paid_at'=>'NOW()'],['trade_no'=>$managed]);
    $r=Health::check($DB,$conf);check($r['ok'] && count($r['warnings'])===1,'notification backlog warns without sending');
    check($DB->findColumn('order','notify',['trade_no'=>$managed])==-1,'health checks never send retries');
    $badConfig=$dbconfig;$badConfig['dbname']='epay_bepusdt_missing_test';reject(fn()=>new lib\PdoHelper($badConfig,true),'health DB bootstrap throws instead of exit zero');
    check(!str_contains(json_encode($r),'synthetic') && !str_contains(json_encode($r),$old) && !str_contains(json_encode($r),$platformSecret),'health output excludes secrets');
} finally {unlink($key);}
echo 'Runtime health: '.($checks-$start)." checks passed\n";
