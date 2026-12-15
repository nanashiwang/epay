<?php
require __DIR__.'/bepusdt-bootstrap.php';
$request=json_decode(stream_get_contents(STDIN),true);
foreach (['cert_force','merchant_channels'] as $flag) if (isset($request[$flag])) $conf[$flag]=(int)$request[$flag];
if (!empty($request['wire'])) require __DIR__.'/bepusdt-test-transport.php';
if (!empty($request['multichain'])) foreach (['bepusdt_parent','bepusdt_parents'] as $key) $conf[$key]=$DB->findColumn('config','v',['k'=>$key]);
if (isset($request['setup'])) {
    $argv=['bepusdt-setup.php','--apply'];
    if (isset($request['free_accounts'])) $argv[]='--free-accounts='.$request['free_accounts'];
    require ROOT.'scripts/bepusdt-setup.php'; exit;
}
if (isset($request['settle'])) {
    try { \lib\MerchantSubscription::settle($DB,$request['settle'],'synthetic-paid');echo '1'; }
    catch (Throwable $e) {fwrite(STDERR,$e->getMessage());exit(1);}exit;
}
if (isset($request['notify'])) {
    try {(new \lib\BepusdtGateway($DB))->notify($request['notify'],$request['data']);echo '1';}
    catch (Throwable $e) {fwrite(STDERR,$e->getMessage());exit(1);}exit;
}
if (isset($request['cashier'])) { echo json_encode(\lib\Plugin::loadForPay('submit/'.$request['cashier'].'/')); exit; }
if (isset($request['review_trade'])) {
    echo (new \lib\PaymentReview())->act($DB,1000,'merchant:1000',['trade_no'=>$request['review_trade'],'action'=>'inspect','reference'=>'','reason'=>'核对原网关回报','request_key'=>bin2hex(random_bytes(16))]); exit;
}
if (isset($request['pay_api']) || isset($request['submit2'])) {
    $conf['payfee_lessthan']=10; $conf['payfee_mincost']=5;
    $conf['pay_payaddstart']=0.5; $conf['pay_payaddmin']=0.01; $conf['pay_payaddmax']=0.09;
    if (isset($request['submit2'])) {
        define('PAYPAGE_ROOT',SYSTEM_ROOT.'pages/'); define('TEMPLATE_ROOT',ROOT.'template/');
        $_GET=['typeid'=>$request['typeid'],'trade_no'=>$request['submit2']];
        chdir(ROOT); require ROOT.'submit2.php'; exit;
    }
    $_POST=['pid'=>(string)($request['uid']??1000),'type'=>$request['trade_type']??'usdt.trc20','out_trade_no'=>$request['pay_api'],'notify_url'=>'https://example.invalid/notify','return_url'=>'https://example.invalid/return','name'=>'API 测试','money'=>'1.00','clientip'=>'8.8.8.8','method'=>'jump','device'=>'pc'];
    $_POST['sign']=\lib\Payment::makeSign($_POST,'synthetic-key'); $_POST['sign_type']='MD5';
    \lib\api\Pay::create(); exit;
}
$islogin2=empty($request['anonymous'])?1:0;$userrow=$DB->find('user','*',['uid'=>$request['uid']??1000]);$uid=$userrow['uid'];
$_GET=$request['get']??[];$_POST=$request['post']??[];$_SESSION=['bepusdt_csrf'=>'synthetic-csrf','csrf_token'=>'synthetic-csrf'];
if (getenv('EPAY_TEST_MERCHANT_CSRF')) $_SESSION['bepusdt_csrf']=getenv('EPAY_TEST_MERCHANT_CSRF');
$_SERVER['REQUEST_METHOD']=$request['method']??'POST';
if (!empty($request['platform_api'])) {
    $islogin=($request['administrator']??false)?1:0;
    $conf['admin_user']='local-admin';
    $_SESSION['bepusdt_platform_csrf']=getenv('EPAY_TEST_PLATFORM_CSRF');
    if (!empty($request['with_status'])) {
        ob_start();
        register_shutdown_function(static function() {
            $body=json_decode(ob_get_clean(),true);
            echo json_encode(['http'=>http_response_code()?:200,'body'=>$body]);
        });
    }
    chdir(ROOT.'admin'); require ROOT.'admin/bepusdt_platform_api.php'; exit;
}
chdir(ROOT.'user');require ROOT.'user/bepusdt_api.php';
