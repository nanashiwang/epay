<?php
require '../includes/common.php';
if ($islogin2!=1) { header('Location: ./login.php'); exit; }
header('Cache-Control: no-store');
$title='开通收款指南';include './head.php';
use lib\HelpCenter as H;
$guideError=false;
try {$guide=\lib\MerchantOnboarding::progress($DB,$uid);} catch (Throwable $e) {$guideError=true;}
$guideUser=!$guideError && isset($guide['u']) && is_array($guide['u'])?$guide['u']:$userrow;
$userEligible=!$guideError && (int)($guideUser['status']??0)===1 && (int)($guideUser['pay']??0)===1 && (empty($conf['cert_force']) || !empty($guideUser['cert']));
$bepFree=!$guideError && !empty($conf['bepusdt_parent'])?max(0,(int)($guide['bepusdt_free']??0)):0;
$bepEligible=!$guideError?(array_key_exists('bepusdt_eligible',$guide)?((bool)$guide['bepusdt_eligible'] && $userEligible):$userEligible):false;
$bepFreeActive=$bepFree>0 && $bepEligible;
$bepReason=!$guideError?(string)($guide['bepusdt_ineligible_reason']??''):'';
if (!$guideError && !$bepEligible && $bepReason==='') {
    if ((int)($guideUser['status']??0)!==1) $bepReason='商户已停用，暂不能操作收款账号';
    elseif ((int)($guideUser['pay']??0)===2) $bepReason='收款权限待审核';
    elseif ((int)($guideUser['pay']??0)!==1) $bepReason='商户尚未开通收款权限';
    elseif (!empty($conf['cert_force']) && empty($guideUser['cert'])) $bepReason='请先完成强制实名认证';
}
$qualifyHref=(!$guideError && !empty($conf['cert_force']) && empty($guideUser['cert']))?'certificate.php':'userinfo.php';
?>
<link rel="stylesheet" href="/user/assets/css/merchant-workspace.css">
<div id="content" class="app-content" role="main"><div class="app-content-body"><main class="merchant-workspace">
<header class="mw-heading"><div><p class="mw-eyebrow">开通收款指南</p><h1>用自己的支付账户开始收款</h1><p><?=$bepFree>0?($bepEligible?'无需购买套餐即可免费配置 '.$bepFree.' 个 USDT / USDC 稳定币直收账号（平台托管仅填本人钱包或自有网关）；支付宝、微信等其他自助通道按月开通软件服务。':'站点向合格商户开放 '.$bepFree.' 个 USDT / USDC 稳定币免费直收名额；当前账号需先完成收款资格审核或实名认证后方可使用。'):'按月购买软件服务，自行管理支付宝、微信或 USDT / USDC 等通道。'?></p></div><a href="index.php">返回工作台</a></header>
<?php if ($guideError) { ?><p class="mw-notice" role="alert">暂时无法读取开通进度，请稍后刷新；持续失败请联系管理员检查数据迁移。</p><a href="onboarding.php">重新加载</a><?php } else { ?>
<?php if (empty($conf['group_buy'])) { ?><p class="mw-notice">套餐购买暂未开放。<?=$bepFree>0?($bepEligible?'已有付费权益仍按原到期时间生效；你仍可直接使用站点开放的 '.$bepFree.' 个 USDT / USDC 免费收款名额。':'已有付费权益仍按原到期时间生效；站点开放的 '.$bepFree.' 个 USDT / USDC 免费名额需先满足收款资格后可用。'):'已有权益仍按原到期时间生效，请联系管理员了解开放时间。'?></p><?php } ?>
<?php if (!$userEligible) { ?><p class="mw-notice">收款需要完成账号审核及站点要求的实名认证<?=$bepReason!==''?'（当前状态：'.H::escape($bepReason).'）':''?>。<a href="certificate.php">检查实名认证</a> · <a href="userinfo.php">查看账户资料</a></p><?php } ?>
<section class="mw-card"><h2>你的开通进度</h2><ol class="mw-steps">
<?php if ($bepFree>0) { ?>
<?php if (!$bepEligible) { ?>
<li><b>1. 确认收款权益</b><span><?=$guide['policy']['active']?'付费套餐在有效期内（'.H::escape($guide['g']['name']).' · '.H::escape($guide['u']['endtime']).' 到期），但当前暂不可收款：'.H::escape($bepReason?:'请先完成商户审核与实名要求').'（满足收款资格后方可使用站点 '.$bepFree.' 个稳定币免费名额）':'站点为合格商户提供 '.$bepFree.' 个稳定币免费名额，当前暂不可用：'.H::escape($bepReason?:'请先完成商户审核与实名要求')?></span><a href="<?=$qualifyHref?>">核对账户资格</a></li>
<?php } else { ?>
<li><b>1. 确认收款权益</b><span><?=$guide['policy']['active']?'已开通付费套餐 · '.H::escape($guide['g']['name']).' · '.H::escape($guide['u']['endtime']).' 到期（另享 '.$bepFree.' 个稳定币免费名额）':'USDT / USDC 免费直收已开启（享 '.$bepFree.' 个免费账号名额，无需购买套餐）；其他付费通道套餐未开通'?></span><a href="<?=$guide['policy']['active']?'groupbuy.php':'bepusdt.php'?>"><?=$guide['policy']['active']?'查看套餐与价格':'直接配置 USDT / USDC'?></a></li>
<?php } ?>
<li><b>2. 配置自己的账号</b><span>已添加 <?=(int)$guide['added']?> 个账号；<?=$bepEligible?'稳定币可选平台托管（仅填本人钱包）或自有网关，免费名额不占其他付费通道名额':'待满足收款资格后，可免费配置稳定币（平台托管或自有网关，不占其他付费通道名额）'?></span><span><a href="bepusdt.php"><?=$bepEligible?'配置 USDT / USDC（免费）':'查看 USDT / USDC 状态'?></a><?php if (!empty($conf['merchant_channels'])) { ?> · <a href="channels.php"><?=$bepEligible?'配置其他通道':'查看其他通道'?></a><?php } ?></span></li>
<?php } elseif (!$bepEligible) { ?>
<li><b>1. 选择包月套餐</b><span><?=$guide['policy']['active']?'付费套餐在有效期内（'.H::escape($guide['g']['name']).' · '.H::escape($guide['u']['endtime']).' 到期），但当前暂不可收款：'.H::escape($bepReason?:'请先完成商户审核与实名要求'):'尚未开通或已到期（且当前暂不可收款：'.H::escape($bepReason?:'请先完成商户审核与实名要求').'）'?></span><a href="<?=$qualifyHref?>">核对账户资格</a></li>
<li><b>2. 配置自己的账号</b><span>已添加 <?=$guide['added']?> 个账号；待满足收款资格后可配置启用</span><a href="<?=!empty($conf['merchant_channels'])?'channels.php':'bepusdt.php'?>">查看收款通道</a></li>
<?php } else { ?>
<li><b>1. 选择包月套餐</b><span><?=$guide['policy']['active']?'已开通 · '.H::escape($guide['g']['name']).' · '.H::escape($guide['u']['endtime']).' 到期':'尚未开通或已到期'?></span><a href="groupbuy.php">查看套餐与价格</a></li>
<li><b>2. 配置自己的账号</b><span>已添加 <?=$guide['added']?> 个账号；密钥由你保管和配置</span><a href="<?=!empty($conf['merchant_channels'])?'channels.php':'bepusdt.php'?>">配置收款通道</a></li>
<?php } ?>
<li><b>3. 测试、启用与默认路由</b><span>通用 / USDT / USDC 通道：<?=$guide['tested']?> 个已测试到账。原生码：<?=$guide['nativeVerified']?> 个已校验接口，仍需测试收款。当前可用 <?=count($guide['types'])?> 种支付方式</span><a href="/index.php?doc=help&amp;topic=testing">查看测试步骤</a></li>
<li><b>4. 接入你的业务网站</b><span><?=$guide['integrated']?'已记录业务订单到账与通知成功':'尚未记录业务订单通知成功；请核对金额、订单号和网站发货结果'?></span><a href="userinfo.php?mod=api">获取 API 接入信息</a></li>
</ol></section>
<div class="mw-grid"><section class="mw-card"><h2>开通前准备</h2><p><?=$bepFree>0?($bepEligible?'使用 USDT / USDC 只需准备本人收款钱包地址（平台托管）或自建 BEpusdt 网关（无需购买套餐）；如需接入支付宝、微信、QQ 等机构直收，请准备对应机构商户号参数并开通付费自助套餐。':'请先完成账号收款审核与站点要求的实名认证；满足收款资格后无需购买套餐即可配置 USDT / USDC 稳定币直收（平台托管仅填本人钱包或自有网关）。'):'准备支付机构的商户号、应用参数或自建 BEpusdt 网关地址。套餐决定可用通道和账号数量，支付机构另有签约要求与费率。'?></p><a href="/index.php?doc=help&amp;topic=choose">选择适合的接入方式 →</a></section><section class="mw-card"><h2>怎么确认已经可用</h2><p>保存成功只表示配置已保存。请完成通道测试，启用并选择默认账号，再通过业务网站验收订单和通知。测试付款由你操作。</p><a href="order.php">查看订单记录 →</a> · <a href="onboarding.php">刷新开通进度</a></section></div>
<?php } ?></main></div></div>
<?php include './foot.php'; ?>
