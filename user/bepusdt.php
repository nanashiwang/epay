<?php
require '../includes/common.php';
if ($islogin2!=1) { header('Location: ./login.php'); exit; }
header('Cache-Control: no-store');
if (empty($_SESSION['bepusdt_csrf'])) $_SESSION['bepusdt_csrf']=bin2hex(random_bytes(24));
$title='USDT / USDC 收款账号';
$bepCssVer=substr((string)@sha1_file(__DIR__.'/assets/css/collection.css'),0,12)?:'1';
$bepJsVer=substr((string)@sha1_file(__DIR__.'/assets/js/bepusdt.js'),0,12)?:'1';
$bepHeaderFree=(!empty($conf['bepusdt_parent']) && class_exists('\lib\BepusdtPlatform') && method_exists('\lib\BepusdtPlatform','freeQuota'))?\lib\BepusdtPlatform::freeQuota($DB):0;
include './head.php';
?>
<link rel="stylesheet" href="assets/css/collection.css?v=<?=htmlspecialchars($bepCssVer,ENT_QUOTES,'UTF-8')?>">
<div id="content" class="app-content" role="main"><div class="app-content-body"><main class="collection" id="bepusdt" data-csrf="<?=htmlspecialchars($_SESSION['bepusdt_csrf'],ENT_QUOTES,'UTF-8')?>">
  <header class="collection-header"><div><div class="collection-eyebrow">BEpusdt · USDT / USDC · 平台托管与自有双模式</div><h1>稳定币收款账号</h1><p id="bep-header-desc">客户付款链上直达你的钱包，平台绝不代收。可选用平台统一托管网关（仅填本人收款地址）或接入自有 HTTPS BEpusdt 网关；每个币种与网络均需先测试到账，再启用并设为默认收款。<?=$bepHeaderFree>0?'站点免费名额内的账号不占用支付宝、微信等其他付费通道名额。':''?></p></div><button class="btn btn-primary" id="bep-add" disabled>＋ 添加网关</button></header>
  <nav class="collection-tabs" aria-label="收款方式"><?php if(!empty($conf['merchant_channels'])){?><a class="btn btn-default" href="channels.php">支付通道</a><?php } ?><a class="btn btn-default" href="collection.php">支付宝收款</a><a class="btn btn-primary" href="bepusdt.php" aria-current="page">USDT / USDC 收款</a><a class="btn btn-default" href="groupbuy.php">我的套餐</a></nav>
  <p class="collection-help"><a href="/index.php?doc=help&amp;topic=bepusdt">查看网关配置、测试与故障排查 →</a></p>
  <div id="bep-plan" class="collection-notice">正在读取收款权益与名额…</div>
  <div id="bep-platform-banner" class="collection-notice" hidden></div>
  <div class="collection-notice">平台托管模式：选择开放网络并填写本人钱包地址 → 测试到账 → 启用并设为默认（免搭网关与 Token）。自有网关模式：保存自有网关与 Token → 校验接口 → 测试到账 → 启用并设为默认。请按收银台显示的网络、地址和精确币额转账；修改配置后须重新验收，失败绝不切换其他钱包。</div>
  <div id="bep-message" role="status" aria-live="polite" hidden></div>
  <nav class="collection-tabs" aria-label="网关管理"><button data-bep-tab="accounts" class="selected">网关账号</button><button data-bep-tab="orders">支付订单</button><button data-bep-tab="notify">通知记录</button><button data-bep-tab="audit">操作记录</button></nav>
  <section id="bep-accounts" class="collection-grid"><p>正在加载网关账号…</p></section>
  <section id="bep-record-view" hidden><div id="bep-records" class="collection-table"></div><div class="collection-pagination"><button id="bep-prev" class="btn btn-default">上一页</button><span id="bep-page"></span><button id="bep-next" class="btn btn-default">下一页</button></div></section>
  <dialog id="bep-dialog" class="collection-dialog"><form id="bep-form" method="post" action="./bepusdt.php" autocomplete="off"><div class="collection-dialog-title"><h2 id="bep-title">添加网关</h2><button type="button" id="bep-close" class="collection-close" aria-label="关闭">×</button></div><input name="id" type="hidden" value="0">
    <fieldset class="bep-mode-fieldset">
      <legend>接入模式</legend>
      <div class="bep-mode-grid">
        <label class="bep-mode-card" id="bep-mode-card-platform" for="bep-mode-platform">
          <input type="radio" name="gateway_mode" value="platform" id="bep-mode-platform">
          <span class="bep-mode-content">
            <span class="bep-mode-head"><span class="bep-mode-name">平台托管网关</span><span class="bep-mode-tag" id="bep-mode-platform-tag">推荐</span></span>
            <span class="bep-mode-desc" id="bep-mode-platform-desc">免搭服务器与 Token，仅选开放网络并填写本人收款地址，款项直达你的钱包</span>
          </span>
        </label>
        <label class="bep-mode-card" id="bep-mode-card-self" for="bep-mode-self">
          <input type="radio" name="gateway_mode" value="self" id="bep-mode-self">
          <span class="bep-mode-content">
            <span class="bep-mode-head"><span class="bep-mode-name">自有 BEpusdt 网关</span></span>
            <span class="bep-mode-desc">接入你自行部署的公网 HTTPS BEpusdt 实例与 API Token，独立管理</span>
          </span>
        </label>
      </div>
      <p id="bep-mode-notice" class="collection-help" hidden></p>
    </fieldset>
    <label><span id="bep-name-label">账号名称</span><input name="name" maxlength="30" placeholder="例如：我的 USDT 网关"></label>
    <label>币种与网络<select name="trade_type" required aria-describedby="bep-network-help"></select></label>
    <p id="bep-network-help" class="collection-help">保存后不能修改组合；需要其他币种或网络时新增账号。</p>
    <div id="bep-self-fields">
      <label>BEpusdt 网关地址<input name="endpoint" type="url" maxlength="250" disabled placeholder="https://pay.example.com/"></label>
      <label>API Token<input name="token" type="password" autocomplete="new-password" maxlength="256" spellcheck="false" disabled placeholder="保存后不回显，编辑时留空保留"></label>
    </div>
    <label><span id="bep-address-label">本人收款地址（必填）</span><input name="address" maxlength="128" spellcheck="false" aria-describedby="bep-address-help" placeholder="填写该网络的本人收款钱包地址"></label>
    <p id="bep-address-help" class="collection-help"></p>
    <label>付款窗口（秒）<input name="timeout" type="number" min="120" max="3600" value="1200" required></label>
    <div id="bep-edit-notice" class="collection-notice" hidden></div>
    <p class="collection-help">订单按人民币计价，由网关换算所选稳定币。核对收银台的网络、代币合约、地址及精确数量；同名代币的跨链版本不通用。这里绝不需要钱包私钥或助记词，更换配置后需要重新验收。</p>
    <div id="bep-form-error" role="alert"></div><div class="collection-actions"><button type="button" id="bep-cancel" class="btn btn-default">取消</button><button type="submit" class="btn btn-primary" disabled>保存配置</button></div>
  </form></dialog>
</main></div></div>
<?php include './foot.php'; ?>
<script src="assets/js/bepusdt.js?v=<?=htmlspecialchars($bepJsVer,ENT_QUOTES,'UTF-8')?>"></script>
