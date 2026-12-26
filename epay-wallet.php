<?php
// Server-to-server only. No browser session, query strings or payment signing keys.
use lib\WalletBridge;
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
define('ROOT',__DIR__.'/');
define('SYSTEM_ROOT',ROOT.'includes/');
require SYSTEM_ROOT.'autoloader.php';
Autoloader::register();
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !empty($_SERVER['QUERY_STRING'])
        || (($_SERVER['HTTPS']??'')!=='on' && (int)($_SERVER['SERVER_PORT']??0)!==443)
        || ($_SERVER['CONTENT_TYPE']??'')!=='application/json') throw new RuntimeException();
    $c=WalletBridge::config();
    $request=WalletBridge::authenticate($c,file_get_contents('php://input',false,null,0,4097),
        $_SERVER['HTTP_X_EPAY_WALLET']??'','https://'.strtolower($_SERVER['HTTP_HOST']??''));
} catch (Throwable $e) {
    http_response_code(403);exit('{"ok":false}');
}
try {
    date_default_timezone_set('Asia/Shanghai');
    require ROOT.'config.php';
    $DB=new lib\PdoHelper($dbconfig,true);
    $DB->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $conf=array_column($DB->getAll("SELECT k,v FROM pre_config WHERE k IN ('cert_force','bepusdt_parent','bepusdt_parents','merchant_channels')"),'v','k');
    $siteurl=$c['origin'].'/';
    $clientip=$_SERVER['REMOTE_ADDR']??'';
    $data=(new lib\HostedWallets($DB))->handle($request);
    $reply=['ok'=>true,'data'=>$data];
} catch (InvalidArgumentException $e) {
    $code=$e->getMessage();
    $reply=['ok'=>false,'error'=>in_array($code,['stale','unverified','busy','locked','unavailable'],true)?$code:'invalid'];
} catch (Throwable $e) {
    $reply=['ok'=>false,'error'=>'unavailable'];
}
$body=json_encode($reply,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
header('X-Epay-Wallet: '.WalletBridge::responseSignature($c,$request['nonce'],$body));
echo $body;
