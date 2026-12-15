<?php
require '../includes/common.php';
if ($islogin != 1) {
    header('Location: ./login.php');
    exit;
}
header('Cache-Control: no-store');
if (empty($_SESSION['bepusdt_platform_csrf'])) {
    $_SESSION['bepusdt_platform_csrf'] = bin2hex(random_bytes(24));
}
$title = 'BEpusdt 平台托管';
$bpCssVer = substr((string)@sha1_file(dirname(__DIR__).'/user/assets/css/merchant-workspace.css'), 0, 12) ?: '1';
$bpJsVer = substr((string)@sha1_file(dirname(__DIR__).'/assets/js/bepusdt-platform-admin.js'), 0, 12) ?: '1';
$bpFallbackPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
include './head.php';
?>
<link rel="stylesheet" href="/user/assets/css/merchant-workspace.css?v=<?=htmlspecialchars($bpCssVer, ENT_QUOTES, 'UTF-8')?>">
<style>
.bp-admin[hidden],.bp-admin [hidden]{display:none!important}
.bp-admin input:disabled,.bp-admin button:disabled{opacity:.65;cursor:not-allowed}
.bp-admin .bp-links{display:flex;flex-wrap:wrap;gap:14px;align-items:center}
.bp-admin .bp-badge{display:inline-flex;align-items:center;border-radius:999px;padding:3px 10px;font-size:12px;font-weight:600;line-height:1.5;white-space:nowrap}
.bp-admin .bp-badge--enabled{background:#e6f6ec;color:#1f6f43}
.bp-admin .bp-badge--paused{background:#fff1e6;color:#9a4d1c}
.bp-admin .bp-badge--unconfigured{background:#eef2f7;color:#55657a}
.bp-admin .bp-badge--danger{background:#fdecec;color:#a52a2a}
.bp-admin .bp-stat-head{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}
.bp-admin .mw-stats{grid-template-columns:repeat(5,minmax(0,1fr))}
.bp-admin .mw-stats strong{font-size:19px;margin:10px 0 6px;overflow-wrap:anywhere}
.bp-admin .bp-quota-layout{display:grid;grid-template-columns:minmax(220px,280px) minmax(0,1fr);gap:18px;align-items:start}
.bp-admin .bp-quota-presets{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:28px}
.bp-admin .bp-alert{padding:14px 18px;border-radius:8px;margin:16px 0;border-left:4px solid #4675d5;background:var(--mw-tint);color:var(--mw-ink)}
.bp-admin .bp-alert--warn{background:#fff6e5;border-left-color:#d48806;color:#6e4700}
.bp-admin .bp-alert--danger{background:#fdf0ef;border-left-color:#cf372c;color:#8c1d18}
.bp-admin .bp-alert--ok{background:#eaf7ef;border-left-color:#26874e;color:#1d5e37}
.bp-admin .bp-field-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;margin-bottom:18px}
.bp-admin .bp-field label{display:block;font-weight:600;margin:0 0 6px}
.bp-admin .bp-hint{display:block;font-size:12px;color:var(--mw-muted);margin-top:6px;line-height:1.6}
.bp-admin .bp-net-header{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:18px 0 8px}
.bp-admin .bp-net-header h3{font-size:16px;margin:0}
.bp-admin .bp-net-tools{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.bp-admin .bp-net-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-top:12px}
.bp-admin .bp-net-item{display:flex;align-items:flex-start;gap:10px;padding:12px 14px;border:1px solid var(--mw-line);border-radius:10px;background:var(--mw-panel);cursor:pointer;transition:border-color .15s ease,background-color .15s ease;margin:0;font-weight:400;min-width:0}
.bp-admin .bp-net-item:hover{border-color:#4675d5}
.bp-admin .bp-net-item.is-checked{border-color:#2f6fed;background:var(--mw-tint)}
.bp-admin .bp-net-item.is-inactive-checked{border-color:#d48806;background:#fff9ed}
.bp-admin .bp-net-item input[type=checkbox]{margin:4px 0 0;flex-shrink:0}
.bp-admin .bp-net-body{min-width:0;flex:1}
.bp-admin .bp-net-title{display:block;font-weight:600;font-size:14px;color:var(--mw-ink);line-height:1.4}
.bp-admin .bp-net-meta{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-top:5px;font-size:12px;color:var(--mw-muted)}
.bp-admin .bp-tag{display:inline-block;padding:1px 7px;border-radius:999px;font-size:11px;line-height:1.5;background:#eef2f7;color:#4f6075}
.bp-admin .bp-tag--ok{background:#e6f6ec;color:#1f6f43}
.bp-admin .bp-tag--warn{background:#fff0d9;color:#995408;font-weight:600}
.bp-admin .bp-actions{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-top:20px;padding-top:16px;border-top:1px solid var(--mw-line)}
.bp-admin .bp-audit-wrap{overflow-x:auto;max-width:100%}
.bp-admin .bp-audit-table{width:100%;border-collapse:collapse;font-size:13px}
.bp-admin .bp-audit-table th,.bp-admin .bp-audit-table td{text-align:left;padding:11px 12px;border-bottom:1px solid var(--mw-line);vertical-align:top;overflow-wrap:anywhere}
.bp-admin .bp-audit-table th{color:var(--mw-muted);font-weight:600;white-space:nowrap}
.bp-admin .bp-audit-table tr:last-child td{border-bottom:0}
@media(max-width:1180px){
  .bp-admin .mw-stats{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media(max-width:960px){
  .bp-admin .bp-field-grid,.bp-admin .bp-quota-layout{grid-template-columns:1fr}
  .bp-admin .bp-quota-presets{margin-top:0}
  .bp-admin .bp-net-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media(max-width:600px){
  .bp-admin .mw-stats{grid-template-columns:1fr}
  .bp-admin .bp-net-grid{grid-template-columns:1fr}
  .bp-admin .bp-quota-presets .btn{flex:1 1 100%}
  .bp-admin .bp-actions .btn{flex:1 1 calc(50% - 6px)}
  .bp-admin .bp-audit-table thead{display:none}
  .bp-admin .bp-audit-table,.bp-admin .bp-audit-table tbody,.bp-admin .bp-audit-table tr,.bp-admin .bp-audit-table td{display:block;width:100%}
  .bp-admin .bp-audit-table tr{padding:12px 0;border-bottom:1px solid var(--mw-line)}
  .bp-admin .bp-audit-table tr:last-child{border-bottom:0}
  .bp-admin .bp-audit-table td{padding:3px 0;border:0}
  .bp-admin .bp-audit-table td::before{content:attr(data-label) "：";color:var(--mw-muted);font-weight:600}
}
@media(prefers-color-scheme:dark){
  body{background:#121a27}
  .bp-admin .btn-default{background:#2a384d;border-color:#4b5c75;color:#e3ebf5}
  .bp-admin .btn-default:hover{background:#33445d;color:#fff}
  .bp-admin .bp-badge--enabled,.bp-admin .bp-tag--ok{background:#1e4631;color:#b3eccb}
  .bp-admin .bp-badge--paused,.bp-admin .bp-tag--warn{background:#4d3416;color:#ffd59e}
  .bp-admin .bp-badge--unconfigured,.bp-admin .bp-tag{background:#2d3b50;color:#c7d4e6}
  .bp-admin .bp-badge--danger{background:#4e2226;color:#ffb8be}
  .bp-admin .bp-alert--warn{background:#3f3116;border-left-color:#e09b24;color:#ffe2a8}
  .bp-admin .bp-alert--danger{background:#462124;border-left-color:#e05247;color:#ffc4c0}
  .bp-admin .bp-alert--ok{background:#1c3d2c;border-left-color:#38a869;color:#bcefd0}
  .bp-admin .bp-net-item.is-inactive-checked{background:#3d3018;border-color:#d48806}
}
</style>
<main class="container merchant-workspace admin-subscriptions bp-admin" id="bepusdt-platform-admin" data-csrf="<?=htmlspecialchars($_SESSION['bepusdt_platform_csrf'], ENT_QUOTES, 'UTF-8')?>">
  <header class="mw-heading">
    <div>
      <p class="mw-eyebrow">支付接口 · 稳定币直收托管与免费名额</p>
      <h1>BEpusdt 平台托管网关</h1>
      <p>独立管理全站稳定币免费账号名额，以及单一公网 HTTPS 托管网关、开放网络组合与连通性探测。商户选用平台托管时只需填写本人收款地址，客户付款链上直达商户指定钱包，平台绝不代收。</p>
    </div>
    <div class="bp-links">
      <a href="/index.php?doc=help&amp;topic=admin_setup">查看管理配置说明 →</a>
      <a href="./glist.php">用户组套餐权益 →</a>
    </div>
  </header>

  <?php if ($bpFallbackPost) { ?>
  <div id="bp-fallback-notice" class="bp-alert bp-alert--danger" role="alert">
    <strong>未通过管理脚本提交：</strong>页面脚本未完成初始化时不会保存配置（已通过 POST 阻断 URL 暴露凭据）。请确认脚本正常加载后重新填写并保存。
  </div>
  <?php } ?>

  <noscript>
    <div class="bp-alert bp-alert--danger" role="alert">
      <strong>需要启用 JavaScript：</strong>为保护 API Token 安全，管理脚本完成初始化前已禁用凭据输入与提交操作。
    </div>
  </noscript>

  <div id="bp-migration-notice" class="bp-alert bp-alert--danger" role="alert" hidden>
    <strong>数据库尚未完成平台托管迁移：</strong>请先在服务器或容器内执行 <code>php scripts/bepusdt-setup.php --apply</code> 完成幂等建表与字段升级，完成后点击「刷新」。迁移完成前已禁用保存与启停操作。
  </div>

  <div id="bp-credential-notice" class="bp-alert bp-alert--warn" role="status" hidden></div>
  <div id="bp-message" class="bp-alert" role="status" aria-live="polite" hidden></div>

  <section class="mw-stats" aria-label="平台托管状态概览">
    <article class="mw-card">
      <div class="bp-stat-head">
        <span>托管服务状态</span>
        <span id="bp-status-badge" class="bp-badge bp-badge--unconfigured">读取中</span>
      </div>
      <strong id="bp-stat-status">正在读取…</strong>
      <small id="bp-stat-status-note">核对平台网关启用与探测状态</small>
    </article>
    <article class="mw-card">
      <div class="bp-stat-head">
        <span>站点免费名额</span>
        <span id="bp-quota-badge" class="bp-badge bp-badge--unconfigured">读取中</span>
      </div>
      <strong id="bp-stat-quota">—</strong>
      <small id="bp-stat-quota-note">核对全站合格商户稳定币免费账号名额</small>
    </article>
    <article class="mw-card">
      <span>网络配置与实际开放</span>
      <strong id="bp-stat-networks">—</strong>
      <small id="bp-stat-networks-note">分开展示已配置网络数与当前实际向商户开放数</small>
    </article>
    <article class="mw-card">
      <span>最近接口探测</span>
      <strong id="bp-stat-verified">—</strong>
      <small id="bp-stat-revision">配置版本 —</small>
    </article>
    <article class="mw-card">
      <span>最近更新与诊断</span>
      <strong id="bp-stat-updated">—</strong>
      <small id="bp-stat-error">暂无异常记录</small>
    </article>
  </section>

  <section class="mw-card" aria-labelledby="bp-quota-heading">
    <h2 id="bp-quota-heading">站点免费名额配置</h2>
    <p class="mw-notice">独立控制全站合格商户（状态正常、已开启收款权限且满足站点实名要求）可免费使用的未归档 BEpusdt 账号数量（平台托管与自有网关共用）。设为 <code>0</code> 时完全维持原用户组套餐逻辑；设为 <code>1–20</code>（本站标准全网络免费配置为 <code>12</code>）时无需商户购买套餐，不依赖下方托管网关已配置或启用，不修改商户用户组、到期时间、余额及其他支付通道费率，也不占用通用套餐的支付宝/微信付费名额（更高套餐既有上限完整保留）。</p>

    <form id="bp-quota-form" method="post" action="./bepusdt_platform.php" autocomplete="off" novalidate>
      <div class="bp-quota-layout">
        <div class="bp-field">
          <label for="bp-free-accounts">每名合格商户免费账号数（0–20）</label>
          <input type="number" id="bp-free-accounts" name="free_accounts" min="0" max="20" step="1" value="0" inputmode="numeric" required disabled>
          <span class="bp-hint" id="bp-quota-hint">填写 0–20 的整数。调额保存不影响下方网关凭据、探测状态及商户已有到账验收。</span>
        </div>
        <div class="bp-quota-presets" role="group" aria-label="免费名额快捷预设">
          <button type="button" id="bp-quota-preset-12" class="btn btn-default btn-sm" disabled>设为 12（本站全网络免费）</button>
          <button type="button" id="bp-quota-preset-0" class="btn btn-default btn-sm" disabled>设为 0（按原套餐）</button>
        </div>
      </div>

      <div id="bp-quota-dirty-notice" class="bp-alert bp-alert--warn" hidden>免费名额有未保存的更改，点击「保存免费名额」后立即对全站生效（不影响下方网关表单未保存内容）。</div>

      <div class="bp-actions">
        <button type="submit" id="bp-quota-save" class="btn btn-primary" disabled>保存免费名额</button>
      </div>
    </form>
  </section>

  <section class="mw-card" aria-labelledby="bp-config-heading">
    <h2 id="bp-config-heading">网关凭据与开放网络配置</h2>
    <p class="mw-notice">修改网关地址或 API Token 保存后会自动清除探测状态并暂停平台托管，需重新探测通过后再启用。API Token 采用独立用途 AES-256-GCM 加密存储，保存后永不回显，商户任何接口与页面均无法获知平台凭据。</p>

    <form id="bp-form" method="post" action="./bepusdt_platform.php" autocomplete="off">
      <div class="bp-field-grid">
        <div class="bp-field">
          <label for="bp-endpoint">公网 HTTPS 网关地址</label>
          <input type="url" id="bp-endpoint" name="endpoint" required maxlength="250" disabled placeholder="https://bepusdt.example.com（仅支持 443 / 8443 端口）">
          <span class="bp-hint">须为公网可访问的 HTTPS 地址（端口 443 或 8443），兼容 BEpusdt v1.24.2 按单指定收款地址协议。</span>
        </div>
        <div class="bp-field">
          <label for="bp-token">API Token</label>
          <input type="password" id="bp-token" name="token" autocomplete="new-password" minlength="8" maxlength="256" spellcheck="false" disabled placeholder="首次配置必填 8–256 位可见字符">
          <span class="bp-hint" id="bp-token-hint">首次配置必填 8–256 位可见 ASCII 字符；保存成功后自动清空输入框，绝不回显。</span>
        </div>
      </div>

      <div class="bp-net-header">
        <div>
          <h3>开放币种与网络范围</h3>
          <span class="bp-hint" id="bp-network-summary">勾选允许商户在「平台托管网关」模式下选用的稳定币与区块链网络组合（共 12 种受审组合）。</span>
        </div>
        <div class="bp-net-tools">
          <button type="button" id="bp-select-available" class="btn btn-default btn-sm" disabled>全选可用直收模板</button>
          <button type="button" id="bp-clear-networks" class="btn btn-default btn-sm" disabled>清空选择</button>
        </div>
      </div>

      <div id="bp-networks-grid" class="bp-net-grid" role="group" aria-label="开放币种与网络复选框网格">
        <p class="bp-hint">正在加载币种与网络列表…</p>
      </div>

      <div id="bp-dirty-notice" class="bp-alert bp-alert--warn" hidden>当前表单有未保存的更改；请先点击「保存配置」，再执行接口探测或启用托管。</div>

      <div class="bp-actions">
        <button type="submit" id="bp-save" class="btn btn-primary" disabled>保存配置</button>
        <button type="button" id="bp-probe" class="btn btn-default" disabled>探测接口</button>
        <button type="button" id="bp-enable" class="btn btn-success" disabled>启用托管</button>
        <button type="button" id="bp-disable" class="btn btn-warning" disabled>停用托管</button>
        <button type="button" id="bp-refresh" class="btn btn-default" disabled>刷新</button>
      </div>
    </form>
  </section>

  <section class="mw-card" aria-labelledby="bp-audit-heading">
    <h2 id="bp-audit-heading">最近操作审计</h2>
    <p class="bp-hint">记录管理员对站点免费名额、平台托管网关配置变更、签名回显探测与启停的操作审计。</p>
    <div id="bp-audit" class="bp-audit-wrap">
      <p class="bp-hint">正在读取审计记录…</p>
    </div>
  </section>
</main>
<script src="/assets/js/bepusdt-platform-admin.js?v=<?=htmlspecialchars($bpJsVer, ENT_QUOTES, 'UTF-8')?>"></script>
</body>
</html>
