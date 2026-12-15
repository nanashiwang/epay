<?php
if (PHP_SAPI!=='cli') exit;
$nosession=true;
$_SERVER['HTTP_HOST']=getenv('HTTP_HOST')?:'localhost';
require dirname(__DIR__).'/includes/common.php';
if (!in_array('--apply',$argv,true)) exit("用法：php scripts/bepusdt-setup.php --apply [--free-accounts=0..20]\n请先备份数据库及网站外的收款加密密钥。省略名额参数会保留站点原值。\n");
$freeQuota=null;
foreach (array_slice($argv,1) as $arg) {
    if ($arg==='--apply') continue;
    if ($freeQuota!==null || !str_starts_with($arg,'--free-accounts=')) throw new InvalidArgumentException('迁移参数不正确');
    $freeQuota=\lib\BepusdtPlatform::parseFreeQuota(substr($arg,strlen('--free-accounts=')));
}
if (empty($conf['collection_parent'])) throw new RuntimeException('请先执行 collection-setup.php --apply，复用收款账号基础设施');
$DB->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
\lib\GatewaySecrets::encrypt(['check'=>1],0);
\lib\BepusdtPlatform::ensureSchema($DB);
\lib\DbTransaction::run($DB,function()use($DB,$freeQuota) {
    if ($freeQuota!==null) \lib\BepusdtPlatform::saveFreeQuota($DB,$freeQuota,'cli:bepusdt-setup');
    $parent=$DB->getColumn("SELECT v FROM pre_config WHERE k='bepusdt_parent' FOR UPDATE");
    $map=$DB->getColumn("SELECT v FROM pre_config WHERE k='bepusdt_parents' FOR UPDATE");
    $parents=\lib\BepusdtNetwork::parents(['bepusdt_parent'=>$parent,'bepusdt_parents'=>$map?:'{}']);
    foreach (\lib\BepusdtNetwork::TYPES as $name=>$network) {
        $type=$DB->getColumn('SELECT id FROM pre_type WHERE name=:name',[':name'=>$name]);
        if (!$type) $type=$DB->insert('type',['name'=>$name,'showname'=>\lib\BepusdtNetwork::label($name),'status'=>1]);
        if (empty($parents[$name])) {
            $parents[$name]=$DB->insert('channel',['mode'=>1,'type'=>$type,'plugin'=>'bepusdt','name'=>'商户 '.\lib\BepusdtNetwork::label($name).' 模板','rate'=>'100.00','costrate'=>'0.00','status'=>0,'config'=>json_encode(['bepusdt_managed'=>1])]);
        } else {
            $p=$DB->find('channel','*',['id'=>(int)$parents[$name]]);
            if (!$p || (int)$p['type']!==(int)$type || $p['plugin']!=='bepusdt' || (int)$p['mode']!==1 || (int)$p['status']!==0 || (json_decode($p['config'],true)['bepusdt_managed']??null)!==1) throw new RuntimeException('现有 BEpusdt 模板配置异常，请核对 '.$name.'，迁移未修改已有模板');
        }
    }
    if (!$parent) {
        $DB->insert('config',['k'=>'bepusdt_parent','v'=>$parents['usdt.trc20']]);
        $DB->insert('config',['k'=>'bepusdt_cutover','v'=>date('Y-m-d H:i:s')]);
    }
    $DB->exec('INSERT INTO pre_config (k,v) VALUES (:key,:value) ON DUPLICATE KEY UPDATE v=VALUES(v)',[':key'=>'bepusdt_parents',':value'=>json_encode($parents)]);
});
$CACHE->clear();
echo "BEpusdt 迁移完成。已准备平台托管配置和商户地址归属。请在后台配置网关，由商户完成测试到账。\n";
