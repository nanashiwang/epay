<?php
if (!defined('IN_CRONLITE')) exit;
use lib\HelpCenter as H;
$view=\lib\MerchantWorkspace::overview($DB,$uid);
$userEligible=(int)($userrow['status']??0)===1 && (int)($userrow['pay']??0)===1 && (empty($conf['cert_force']) || !empty($userrow['cert']));
$bepFree=!empty($conf['bepusdt_parent'])?max(0,(int)($view['bepusdt_free']??0)):0;
$bepUsed=(int)($view['bepusdt_used']??0);
$bepEnabled=(int)($view['bepusdt_enabled']??0);
$bepLimit=(int)($view['bepusdt_limit']??$bepFree);
$bepEligible=array_key_exists('bepusdt_eligible',$view)?((bool)$view['bepusdt_eligible'] && $userEligible):$userEligible;
$bepFreeActive=$bepFree>0 && $bepEligible;
$bepReason=(string)($view['bepusdt_ineligible_reason']??'');
if (!$bepEligible && $bepReason==='') {
    if ((int)($userrow['status']??0)!==1) $bepReason='商户已停用，暂不能操作收款账号';
    elseif ((int)($userrow['pay']??0)===2) $bepReason='收款权限待审核';
    elseif ((int)($userrow['pay']??0)!==1) $bepReason='商户尚未开通收款权限';
    elseif (!empty($conf['cert_force']) && empty($userrow['cert'])) $bepReason='请先完成强制实名认证';
}
$qualifyHref=(!empty($conf['cert_force']) && empty($userrow['cert']))?'certificate.php':'userinfo.php';
?>
<link rel="stylesheet" href="/user/assets/css/merchant-workspace.css">
<div id="content" class="app-content" role="main"><div class="app-content-body"><main class="merchant-workspace">
<header class="mw-heading"><div><p class="mw-eyebrow">商户工作台</p><h1>今天的收款与服务状态</h1><p>收款进入你自己的支付账户，平台余额用于购买服务。</p></div><a class="btn btn-primary" href="groupbuy.php">查看套餐与续期</a></header>
<?php if ($view['notice']) { ?><p class="mw-notice" role="status"><?=H::escape($view['notice']['text'])?> <a href="groupbuy.php">查看套餐 →</a><?php if ($bepFreeActive) { ?> · <a href="bepusdt.php">USDT / USDC 免费收款 →</a><?php } ?></p><?php } elseif (!$view['policy']['active'] && $bepFreeActive) { ?><p class="mw-notice" role="status">当前付费套餐未开通或已到期；站点已为你免费开放 <?=$bepFree?> 个 USDT / USDC 稳定币直收账号名额（不占用其他付费通道名额）。 <a href="bepusdt.php">前往配置 USDT / USDC 收款 →</a></p><?php } ?>
<?php if (!$userEligible) { ?><p class="mw-notice">商户审核或实名认证尚未完成<?=$bepReason!==''?'（'.H::escape($bepReason).'）':''?>，请在个人资料中核对。<a href="certificate.php">查看认证状态</a> · <a href="userinfo.php">核对账户资料</a></p><?php } ?>
<section class="mw-stats" aria-label="收款概览">
<article class="mw-card"><span>今日业务收款</span><strong>¥<?=H::escape(number_format((float)$view['stats']['amount'],2))?></strong><small><?=H::escape($view['stats']['paid_orders'])?> 笔已付款业务订单，已排除测试</small></article>
<article class="mw-card"><span>可用支付方式</span><strong><?=count($view['types'])?> 种</strong><small>按当前权益、默认账号及通道状态计算</small></article>
<article class="mw-card"><span>待完成业务通知</span><strong><?=$view['pending']?> 笔</strong><small>包含等待重试及已停止重试的通知</small></article>
<?php if ($bepFreeActive) { ?>
<article class="mw-card"><span>当前套餐与免费名额</span><strong><?=H::escape($view['group']['name']??'默认套餐')?></strong><small><?=H::escape($view['user']['endtime']??'未开通')?> 到期 · 付费通道 <?=(int)$view['used']?> / <?=(int)$view['policy']['limit']?> 个 · 稳定币免费 <?=$bepFree?> 个（已启用 <?=$bepEnabled?> / <?=$bepLimit?>，已保存 <?=$bepUsed?> 个）</small></article>
<?php } elseif ($bepFree>0) { ?>
<article class="mw-card"><span>当前套餐</span><strong><?=H::escape($view['group']['name']??'默认套餐')?></strong><small><?=H::escape($view['user']['endtime']??'未开通')?> 到期 · 付费通道 <?=(int)$view['used']?> / <?=(int)$view['policy']['limit']?> 个 · 稳定币免费名额待资格核对（<?=H::escape($bepReason?:'待审核')?>）</small></article>
<?php } else { ?>
<article class="mw-card"><span>当前套餐</span><strong><?=H::escape($view['group']['name']??'默认套餐')?></strong><small><?=H::escape($view['user']['endtime']??'未开通')?> 到期 · <?=$view['used']?> / <?=$view['policy']['limit']?> 个账号</small></article>
<?php } ?>
</section>
<section class="mw-card"><h2>完成收款配置</h2><a href="onboarding.php">查看完整开通指南与验收进度 →</a><ol class="mw-steps">
<?php if ($bepFree>0) { ?>
<?php if (!$bepEligible) { ?>
<li><b>1. 收款权益状态</b><span><?=$view['policy']['active']?'付费套餐有效期内，但当前不可收款：'.H::escape($bepReason?:'请先完成商户审核与实名要求').'（满足收款资格后方可使用站点 '.$bepFree.' 个稳定币免费名额）':'当前暂不可收款：'.H::escape($bepReason?:'请先完成商户审核与实名要求').'（满足收款资格后可免费使用 '.$bepFree.' 个稳定币名额）'?></span><a href="<?=$qualifyHref?>">核对账户资格</a></li>
<li><b>2. 添加并测试账号</b><span>付费通道已添加 <?=(int)$view['used']?> 个；USDT / USDC 已保存 <?=$bepUsed?> 个（待满足收款资格后可配置启用）</span><span><a href="bepusdt.php">查看 USDT / USDC 状态</a><?php if (!empty($conf['merchant_channels'])) { ?> · <a href="channels.php">查看支付通道</a><?php } ?></span></li>
<?php } else { ?>
<li><b>1. 收款权益状态</b><span><?=$view['policy']['active']?'付费套餐已开通（另享 '.$bepFree.' 个稳定币独立免费名额）':'付费套餐未开通或已到期 · USDT / USDC 享 '.$bepFree.' 个免费名额可用'?></span><a href="<?=$view['policy']['active']?'groupbuy.php':'bepusdt.php'?>"><?=$view['policy']['active']?'我的套餐':'免费稳定币收款'?></a></li>
<li><b>2. 添加并测试账号</b><span>付费通道已添加 <?=(int)$view['used']?> 个；USDT / USDC 已保存 <?=$bepUsed?> 个（已启用 <?=$bepEnabled?> / <?=$bepLimit?>）</span><span><a href="bepusdt.php">配置 USDT / USDC</a><?php if (!empty($conf['merchant_channels'])) { ?> · <a href="channels.php">配置支付通道</a><?php } ?></span></li>
<?php } ?>
<?php } elseif (!$bepEligible) { ?>
<li><b>1. 开通套餐</b><span><?=$view['policy']['active']?'付费套餐有效期内，但当前不可收款：'.H::escape($bepReason?:'请先完成商户审核与实名要求'):'未开通或已到期（且当前暂不可收款：'.H::escape($bepReason?:'请先完成商户审核与实名要求').'）'?></span><a href="<?=$qualifyHref?>">核对账户资格</a></li>
<li><b>2. 添加并测试账号</b><span><?=$view['used']?'已添加 '.$view['used'].' 个账号':'尚未添加'?>（待满足收款资格后可启用）</span><a href="<?=!empty($conf['merchant_channels'])?'channels.php':'bepusdt.php'?>">查看支付通道</a></li>
<?php } else { ?>
<li><b>1. 开通套餐</b><span><?=$view['policy']['active']?'已开通':'未开通或已到期'?></span><a href="groupbuy.php">我的套餐</a></li>
<li><b>2. 添加并测试账号</b><span><?=$view['used']?'已添加 '.$view['used'].' 个账号':'尚未添加'?></span><a href="<?=!empty($conf['merchant_channels'])?'channels.php':'bepusdt.php'?>">配置支付通道</a></li>
<?php } ?>
<li><b>3. 启用并选择默认</b><span><?=$view['types']?'已可使用：'.H::escape(implode('、',array_column($view['types'],'showname'))):'尚无可用支付方式'?></span><a href="/index.php?doc=help&amp;topic=choose">查看配置步骤</a></li>
<li><b>4. 接入业务网站</b><span>通道测试后，还需验证业务订单和通知</span><a href="/index.php?doc=help&amp;topic=testing">核对完整流程</a></li>
</ol></section>
<div class="mw-grid"><section class="mw-card"><h2>查订单与通知</h2><p>已到账但业务网站未发货时，先查看对应通道的通知记录。</p><div class="mw-toolbar"><a href="payment_review.php">支付异常核对</a><a href="order.php">订单记录</a><?php if (!empty($conf['merchant_channels'])) { ?><a href="channels.php">支付通道</a><?php } if (!empty($conf['collection_parent'])) { ?><a href="collection.php">支付宝收款码</a><?php } if (!empty($conf['bepusdt_parent'])) { ?><a href="bepusdt.php">USDT / USDC 收款</a><?php } ?></div></section>
<section class="mw-card"><h2>平台账户余额</h2><p>¥<?=H::escape($userrow['money'])?>，与支付机构收到的款项分别记录。</p><div class="mw-toolbar"><a href="record.php">资金明细</a><a href="userinfo.php?mod=api">API 接入信息</a><a href="/index.php?doc=help">帮助中心</a></div></section></div>
</main></div></div>
