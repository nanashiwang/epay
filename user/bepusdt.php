<?php
require '../includes/common.php';
if ($islogin2!=1) { header('Location: ./login.php'); exit; }
header('Cache-Control: no-store');
if (empty($_SESSION['bepusdt_csrf'])) $_SESSION['bepusdt_csrf']=bin2hex(random_bytes(24));
$title='USDT / USDC 收款账号';
$bepCssVer=substr((string)@sha1_file(__DIR__.'/assets/css/bepusdt.css'),0,12)?:'1';
$bepJsVer=substr((string)@sha1_file(__DIR__.'/assets/js/bepusdt.js'),0,12)?:'1';
$bepHeaderFree=(!empty($conf['bepusdt_parent']) && class_exists('\lib\BepusdtPlatform') && method_exists('\lib\BepusdtPlatform','freeQuota'))?\lib\BepusdtPlatform::freeQuota($DB):0;
include './head.php';
?>
<link rel="stylesheet" href="assets/css/bepusdt.css?v=<?=htmlspecialchars($bepCssVer,ENT_QUOTES,'UTF-8')?>">
<div id="content" class="app-content" role="main"><div class="app-content-body"><main class="collection bep-console" id="bepusdt" data-csrf="<?=htmlspecialchars($_SESSION['bepusdt_csrf'],ENT_QUOTES,'UTF-8')?>">
  <header class="bep-header">
    <div class="bep-header-main">
      <div class="bep-title-row">
        <h1>稳定币收款</h1>
        <span class="bep-hero-badge">USDT / USDC · 链上直达钱包</span>
      </div>
      <div class="bep-sub-row">
        <p id="bep-header-desc">支持平台托管（免搭网关）与自有 BEpusdt 双模式，资金直达本人钱包。<?=$bepHeaderFree>0?'免费名额不占其他通道配额。':''?></p>
        <a class="bep-help-link" href="/index.php?doc=help&amp;topic=bepusdt">帮助与排障 ↗</a>
      </div>
    </div>
    <button type="button" class="bep-btn bep-btn-primary bep-add-btn" id="bep-add" disabled>＋ 添加收款账号</button>
  </header>

  <div class="bep-nav-bar">
    <nav class="bep-seg-nav" aria-label="收款方式"><?php if(!empty($conf['merchant_channels'])){?><a class="bep-seg-item" href="channels.php">支付通道</a><?php } ?><a class="bep-seg-item" href="collection.php">支付宝收款</a><a class="bep-seg-item is-active" href="bepusdt.php" aria-current="page">USDT / USDC 收款</a><a class="bep-seg-item" href="groupbuy.php">我的套餐</a></nav>
  </div>

  <section class="bep-summary-strip" aria-label="收款状态概览">
    <div id="bep-plan" class="bep-kpi-card">
      <div class="bep-kpi-top"><span class="bep-kpi-label">权益与名额</span><span class="bep-kpi-pill">读取中</span></div>
      <div class="bep-kpi-main"><strong class="bep-kpi-val">正在读取…</strong><span class="bep-kpi-sub">核对收款权益</span></div>
    </div>
    <div id="bep-platform-banner" class="bep-kpi-card">
      <div class="bep-kpi-top"><span class="bep-kpi-label">平台托管网关</span><span class="bep-kpi-pill">读取中</span></div>
      <div class="bep-kpi-main"><strong class="bep-kpi-val">正在读取…</strong><span class="bep-kpi-sub">核对开放网络</span></div>
    </div>
    <div id="bep-route-summary" class="bep-kpi-card">
      <div class="bep-kpi-top"><span class="bep-kpi-label">默认收款路由</span><span class="bep-kpi-pill">读取中</span></div>
      <div class="bep-kpi-main"><strong class="bep-kpi-val">正在读取…</strong><span class="bep-kpi-sub">核对默认收款状态</span></div>
    </div>
  </section>

  <div id="bep-status-alert" class="bep-alert-banner" role="alert" hidden></div>

  <details class="bep-guide">
    <summary>
      <span class="bep-guide-sum-left">
        <span class="bep-guide-icon">i</span>
        <span>接入步骤与注意事项</span>
        <span class="bep-guide-sum-hint">平台托管 3 步免搭网关 · 自有网关 4 步独立接入</span>
      </span>
      <span class="bep-guide-chevron" aria-hidden="true">▾</span>
    </summary>
    <div class="bep-guide-body">
      <div class="bep-guide-col">
        <h3>平台托管模式 <span class="bep-guide-tag">免搭网关 · 3 步</span></h3>
        <ol class="bep-guide-steps">
          <li>选择平台开放网络并填写本人钱包地址</li>
          <li>发起测试收款并完成链上到账回调验收</li>
          <li>启用账号并设为该币种网络默认收款</li>
        </ol>
      </div>
      <div class="bep-guide-col">
        <h3>自有网关模式 <span class="bep-guide-tag is-self">独立部署 · 4 步</span></h3>
        <ol class="bep-guide-steps">
          <li>保存公网 HTTPS BEpusdt 网关与 API Token</li>
          <li>点击「校验接口」完成签名回显探测</li>
          <li>发起测试收款并完成链上到账回调验收</li>
          <li>启用账号并设为该币种网络默认收款</li>
        </ol>
      </div>
      <p class="bep-guide-foot">请严格按收银台显示的网络、地址和精确币额转账（同名代币跨链不通用）；修改配置后须重新验收，任何异常绝不降级或切换其他钱包。</p>
    </div>
  </details>

  <div id="bep-message" role="status" aria-live="polite" hidden></div>

  <nav class="bep-tabs" aria-label="网关管理">
    <button type="button" data-bep-tab="accounts" class="selected"><span>收款账号</span><span class="bep-tab-count" id="bep-tab-count">0</span></button>
    <button type="button" data-bep-tab="orders">支付订单</button>
    <button type="button" data-bep-tab="notify">通知记录</button>
    <button type="button" data-bep-tab="audit">操作记录</button>
  </nav>

  <section id="bep-accounts" class="collection-grid"><p class="collection-empty">正在加载收款账号…</p></section>
  <section id="bep-record-view" hidden>
    <div id="bep-records" class="collection-table"></div>
    <div class="collection-pagination">
      <button type="button" id="bep-prev" class="bep-btn">上一页</button>
      <span id="bep-page"></span>
      <button type="button" id="bep-next" class="bep-btn">下一页</button>
    </div>
  </section>

  <dialog id="bep-dialog" class="collection-dialog bep-dialog">
    <form id="bep-form" method="post" action="./bepusdt.php" autocomplete="off">
      <div class="collection-dialog-title bep-dialog-header">
        <div>
          <h2 id="bep-title">添加收款账号</h2>
          <p class="bep-dialog-sub">配置本人直收钱包或自有网关，绝不索取私钥或助记词</p>
        </div>
        <button type="button" id="bep-close" class="collection-close bep-dialog-close" aria-label="关闭">×</button>
      </div>
      <input name="id" type="hidden" value="0">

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

      <div class="bep-form-row">
        <div class="bep-field">
          <label class="bep-label"><span id="bep-name-label">账号名称</span><input name="name" maxlength="30" placeholder="例如：我的 USDT 收款钱包"></label>
        </div>
        <div class="bep-field">
          <label class="bep-label">付款窗口（秒）<input name="timeout" type="number" min="120" max="3600" value="1200" required></label>
        </div>
      </div>

      <div class="bep-field">
        <label class="bep-label">币种与网络<select name="trade_type" required aria-describedby="bep-network-help"></select></label>
        <p id="bep-network-help" class="collection-help">保存后不能修改组合；需要其他币种或网络时新增账号。</p>
      </div>

      <div id="bep-self-fields" class="bep-self-group">
        <div class="bep-field">
          <label class="bep-label">BEpusdt 网关地址<input name="endpoint" type="url" maxlength="250" disabled placeholder="https://pay.example.com/"></label>
        </div>
        <div class="bep-field">
          <label class="bep-label">API Token<input name="token" type="password" autocomplete="new-password" maxlength="256" spellcheck="false" disabled placeholder="保存后不回显，编辑时留空保留"></label>
        </div>
      </div>

      <div class="bep-field">
        <label class="bep-label"><span id="bep-address-label">本人收款地址（必填）</span><input name="address" maxlength="128" spellcheck="false" aria-describedby="bep-address-help" placeholder="填写该网络的本人收款钱包地址"></label>
        <p id="bep-address-help" class="collection-help"></p>
      </div>

      <div id="bep-edit-notice" class="bep-dialog-notice" hidden></div>
      <p class="bep-security-footnote">订单按人民币计价，由网关换算所选稳定币。请核对收银台网络、代币合约、地址及精确数量（同名代币跨链不通用）；更换配置后须重新验收。</p>
      <div id="bep-form-error" role="alert"></div>
      <div class="collection-actions bep-dialog-actions">
        <button type="button" id="bep-cancel" class="bep-btn">取消</button>
        <button type="submit" class="bep-btn bep-btn-primary" disabled>保存配置</button>
      </div>
    </form>
  </dialog>

  <dialog id="bep-test-dialog" class="collection-dialog bep-dialog bep-test-dialog">
    <form id="bep-test-form" method="post" action="./bepusdt.php" autocomplete="off" novalidate>
      <div class="collection-dialog-title bep-dialog-header">
        <div>
          <h2 id="bep-test-title">发起收款测试</h2>
          <p class="bep-dialog-sub">前往收银台完成一笔链上到账验证，回调确认后即可启用</p>
        </div>
        <button type="button" id="bep-test-close" class="collection-close bep-dialog-close" aria-label="关闭">×</button>
      </div>

      <div id="bep-test-target" class="bep-test-target"></div>

      <div class="bep-field">
        <label class="bep-label" for="bep-test-amount">测试金额（人民币 0.10–100.00 元）</label>
        <div class="bep-amount-input-wrap">
          <span class="bep-amount-prefix">¥</span>
          <input id="bep-test-amount" name="amount" type="number" min="0.10" max="100.00" step="0.01" value="1.00" inputmode="decimal" disabled required>
        </div>
        <div class="bep-amount-presets" role="group" aria-label="快捷测试金额">
          <button type="button" class="bep-preset-chip is-active" data-test-amount="1.00">¥1.00</button>
          <button type="button" class="bep-preset-chip" data-test-amount="5.00">¥5.00</button>
          <button type="button" class="bep-preset-chip" data-test-amount="10.00">¥10.00</button>
        </div>
      </div>

      <p class="bep-test-note">进入收银台后由你自行向本人收款钱包转账，不会自动扣款；请核对收银台网络、收款地址与精确稳定币数量。</p>
      <div id="bep-test-error" class="bep-form-error" role="alert"></div>
      <div class="collection-actions bep-dialog-actions">
        <button type="button" id="bep-test-cancel" class="bep-btn">取消</button>
        <button type="submit" id="bep-test-submit" class="bep-btn bep-btn-primary" disabled>发起测试收款</button>
      </div>
    </form>
  </dialog>
</main></div></div>
<?php include './foot.php'; ?>
<script src="assets/js/bepusdt.js?v=<?=htmlspecialchars($bepJsVer,ENT_QUOTES,'UTF-8')?>"></script>
