<?php
require '../includes/common.php';
use lib\BepusdtPlatform;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function platform_reply(int $code,string $msg,array $extra=[]): void
{
    echo json_encode(['code'=>$code,'msg'=>$msg]+$extra,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if (($islogin??0)!=1) {
    http_response_code(401);
    platform_reply(-3,'请先登录管理员账号');
}
$act=$_GET['act']??'get';
try {
    if ($act==='get') platform_reply(0,'',['data'=>BepusdtPlatform::adminStatus($DB,$conf)]);
    if (!in_array($act,['save','save_quota','probe','enable','disable'],true)) throw new InvalidArgumentException('未知操作');
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !is_string($_POST['csrf']??null) || empty($_SESSION['bepusdt_platform_csrf']) || !hash_equals($_SESSION['bepusdt_platform_csrf'],$_POST['csrf'])) {
        http_response_code(403);
        platform_reply(-1,'页面验证已过期，请刷新重试');
    }
    if (!BepusdtPlatform::migrated($DB)) throw new InvalidArgumentException('请先执行 BEpusdt 接入迁移');
    $actor=(string)$conf['admin_user'];
    $extra=[];
    if ($act==='save') {
        $extra['credentials_changed']=BepusdtPlatform::save($DB,$_POST,$actor);
        $msg=$extra['credentials_changed']?'凭据已保存，托管已暂停，请重新探测后启用':'平台配置已保存';
    } elseif ($act==='save_quota') {
        $quota=BepusdtPlatform::saveFreeQuota($DB,$_POST['free_accounts']??null,$actor);
        $msg=$quota?'已保存，每个合格商户有 '.$quota.' 个稳定币免费账号名额':'免费名额已关闭，按原套餐计算';
    } elseif ($act==='probe') {
        BepusdtPlatform::probe($DB,$actor);
        $msg='平台网关接口探测通过';
    } else {
        BepusdtPlatform::setEnabled($DB,$conf,$act==='enable',$actor);
        $msg=$act==='enable'?'平台托管已启用':'平台托管已暂停';
    }
    platform_reply(0,$msg,$extra+['data'=>BepusdtPlatform::adminStatus($DB,$conf)]);
} catch (InvalidArgumentException|RuntimeException $e) {
    $extra=[];
    if ($act==='probe') {
        try { $extra['data']=BepusdtPlatform::adminStatus($DB,$conf); } catch (Throwable $ignored) {}
    }
    platform_reply(-1,$e instanceof PDOException?'数据库操作失败，请核对迁移与审计记录':$e->getMessage(),$extra);
} catch (Throwable $e) {
    platform_reply(-1,'操作未完成，请刷新核对配置');
}
