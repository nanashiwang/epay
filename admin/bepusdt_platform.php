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
html:has(#bepusdt-platform-admin),
body:has(#bepusdt-platform-admin),
body.bp-admin-page {
  background-color: #f5f7fb;
}

.bp-admin {
  --bp-bg: #f5f7fb;
  --bp-card: #ffffff;
  --bp-surface: #f8fafc;
  --bp-track: #eef2f7;
  --bp-border: #e2e8f0;
  --bp-border-strong: #cbd5e1;
  --bp-ink: #0f172a;
  --bp-ink-2: #334155;
  --bp-muted: #64748b;
  --bp-primary: #2563eb;
  --bp-primary-hover: #1d4ed8;
  --bp-primary-tint: #eff6ff;
  --bp-primary-border: #bfdbfe;
  --bp-usdt: #0d9488;
  --bp-usdt-bg: #ecfdf5;
  --bp-usdt-border: #a7f3d0;
  --bp-usdt-ink: #065f46;
  --bp-usdc: #2563eb;
  --bp-usdc-bg: #eff6ff;
  --bp-usdc-border: #bfdbfe;
  --bp-usdc-ink: #1d4ed8;
  --bp-ok: #059669;
  --bp-ok-bg: #ecfdf5;
  --bp-ok-border: #a7f3d0;
  --bp-ok-ink: #065f46;
  --bp-warn: #d97706;
  --bp-warn-bg: #fffbeb;
  --bp-warn-border: #fde68a;
  --bp-warn-ink: #92400e;
  --bp-danger: #dc2626;
  --bp-danger-bg: #fef2f2;
  --bp-danger-border: #fecaca;
  --bp-danger-ink: #991b1b;
  --bp-shadow: 0 1px 2px rgba(15, 23, 42, 0.04), 0 4px 14px rgba(15, 23, 42, 0.03);
  --bp-mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;

  max-width: 1280px;
  width: 100%;
  margin: 0 auto;
  padding: var(--bp-top-pad, 88px) 24px 44px;
  color: var(--bp-ink);
  font-size: 13.5px;
  line-height: 1.55;
  background: transparent;
}

.bp-admin,
.bp-admin *,
.bp-admin *::before,
.bp-admin *::after {
  box-sizing: border-box;
}

.bp-admin[hidden],
.bp-admin [hidden] {
  display: none !important;
}

/* Header */
.bp-admin .bp-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 20px;
  margin-bottom: 18px;
}

.bp-admin .bp-header-main {
  min-width: 0;
  flex: 1;
}

.bp-admin .bp-eyebrow-row {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 6px;
}

.bp-admin .bp-eyebrow {
  display: inline-flex;
  align-items: center;
  padding: 2px 10px;
  border-radius: 999px;
  font-size: 11.5px;
  font-weight: 600;
  letter-spacing: 0.02em;
  background: var(--bp-primary-tint);
  border: 1px solid var(--bp-primary-border);
  color: var(--bp-primary);
}

.bp-admin h1 {
  margin: 0;
  font-size: 24px;
  font-weight: 700;
  letter-spacing: -0.01em;
  color: var(--bp-ink);
  line-height: 1.25;
}

.bp-admin .bp-subtitle {
  margin: 6px 0 0;
  font-size: 13px;
  color: var(--bp-muted);
  line-height: 1.55;
  max-width: 780px;
}

.bp-admin .bp-links {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  flex-shrink: 0;
}

/* Modern Buttons */
.bp-admin .bp-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  height: 38px;
  padding: 0 15px;
  border-radius: 8px;
  border: 1px solid var(--bp-border);
  background: var(--bp-card);
  color: var(--bp-ink-2);
  font-size: 13px;
  font-weight: 600;
  line-height: 1;
  cursor: pointer;
  white-space: nowrap;
  text-decoration: none;
  transition: background-color 0.14s ease, border-color 0.14s ease, color 0.14s ease, box-shadow 0.14s ease;
}

.bp-admin .bp-btn:hover:not(:disabled) {
  background: var(--bp-surface);
  border-color: var(--bp-border-strong);
  color: var(--bp-ink);
  text-decoration: none;
}

.bp-admin .bp-btn:focus-visible,
.bp-admin input:focus-visible,
.bp-admin summary:focus-visible {
  outline: none !important;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.22);
}

.bp-admin .bp-btn:disabled,
.bp-admin input:disabled {
  opacity: 0.52;
  cursor: not-allowed;
  box-shadow: none;
}

.bp-admin .bp-btn-sm {
  height: 32px;
  padding: 0 12px;
  font-size: 12px;
  border-radius: 7px;
}

.bp-admin .bp-btn-primary {
  background: var(--bp-primary);
  border-color: var(--bp-primary);
  color: #ffffff;
  box-shadow: 0 1px 2px rgba(37, 99, 235, 0.2), 0 3px 8px rgba(37, 99, 235, 0.12);
}

.bp-admin .bp-btn-primary:hover:not(:disabled) {
  background: var(--bp-primary-hover);
  border-color: var(--bp-primary-hover);
  color: #ffffff;
}

.bp-admin .bp-btn-outline {
  background: var(--bp-card);
  border-color: var(--bp-primary-border);
  color: var(--bp-primary);
}

.bp-admin .bp-btn-outline:hover:not(:disabled) {
  background: var(--bp-primary-tint);
  border-color: var(--bp-primary);
  color: var(--bp-primary-hover);
}

.bp-admin .bp-btn-emerald {
  background: var(--bp-ok);
  border-color: var(--bp-ok);
  color: #ffffff;
  box-shadow: 0 1px 2px rgba(5, 150, 105, 0.18);
}

.bp-admin .bp-btn-emerald:hover:not(:disabled) {
  background: #047857;
  border-color: #047857;
  color: #ffffff;
}

.bp-admin .bp-btn-amber {
  background: var(--bp-warn-bg);
  border-color: var(--bp-warn-border);
  color: var(--bp-warn-ink);
}

.bp-admin .bp-btn-amber:hover:not(:disabled) {
  background: #fef3c7;
  border-color: var(--bp-warn);
  color: #78350f;
}

.bp-admin .bp-preset-btn.is-active {
  background: var(--bp-primary-tint);
  border-color: var(--bp-primary);
  color: var(--bp-primary);
}

/* Badges */
.bp-admin .bp-badge {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  border-radius: 999px;
  padding: 2px 9px;
  font-size: 11.5px;
  font-weight: 600;
  line-height: 1.5;
  white-space: nowrap;
  border: 1px solid transparent;
}

.bp-admin .bp-badge--enabled {
  background: var(--bp-ok-bg);
  border-color: var(--bp-ok-border);
  color: var(--bp-ok-ink);
}

.bp-admin .bp-badge--paused {
  background: var(--bp-warn-bg);
  border-color: var(--bp-warn-border);
  color: var(--bp-warn-ink);
}

.bp-admin .bp-badge--unconfigured {
  background: var(--bp-track);
  border-color: var(--bp-border);
  color: var(--bp-muted);
}

.bp-admin .bp-badge--danger {
  background: var(--bp-danger-bg);
  border-color: var(--bp-danger-border);
  color: var(--bp-danger-ink);
}

/* Alerts */
.bp-admin .bp-alert {
  padding: 11px 15px;
  border-radius: 10px;
  margin: 0 0 14px;
  border: 1px solid var(--bp-primary-border);
  border-left: 4px solid var(--bp-primary);
  background: var(--bp-primary-tint);
  color: var(--bp-ink);
  font-size: 12.5px;
  line-height: 1.55;
}

.bp-admin .bp-alert--warn {
  background: var(--bp-warn-bg);
  border-color: var(--bp-warn-border);
  border-left-color: var(--bp-warn);
  color: var(--bp-warn-ink);
}

.bp-admin .bp-alert--danger {
  background: var(--bp-danger-bg);
  border-color: var(--bp-danger-border);
  border-left-color: var(--bp-danger);
  color: var(--bp-danger-ink);
}

.bp-admin .bp-alert--ok {
  background: var(--bp-ok-bg);
  border-color: var(--bp-ok-border);
  border-left-color: var(--bp-ok);
  color: var(--bp-ok-ink);
}

/* 4-Column Balanced KPI Cards */
.bp-admin .bp-kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
  margin-bottom: 18px;
}

.bp-admin .bp-card {
  background: var(--bp-card);
  border: 1px solid var(--bp-border);
  border-radius: 13px;
  padding: 20px 22px;
  margin-bottom: 18px;
  box-shadow: var(--bp-shadow);
  min-width: 0;
}

.bp-admin .bp-kpi-card {
  background: var(--bp-card);
  border: 1px solid var(--bp-border);
  border-radius: 13px;
  padding: 15px 17px;
  box-shadow: var(--bp-shadow);
  min-width: 0;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
}

.bp-admin .bp-stat-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  min-height: 24px;
}

.bp-admin .bp-stat-label {
  font-size: 12.5px;
  font-weight: 600;
  color: var(--bp-muted);
  white-space: nowrap;
}

.bp-admin .bp-kpi-value {
  display: block;
  margin: 10px 0 6px;
  font-size: 21px;
  font-weight: 700;
  line-height: 1.2;
  color: var(--bp-ink);
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.bp-admin .bp-kpi-fraction {
  font-size: 24px;
  letter-spacing: -0.02em;
}

.bp-admin .bp-kpi-note {
  display: block;
  font-size: 12px;
  color: var(--bp-muted);
  line-height: 1.45;
  font-variant-numeric: tabular-nums;
}

/* Merged 4th KPI Card (Probe & Update Timestamps) */
.bp-admin .bp-kpi-timeline {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.bp-admin .bp-time-block {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.bp-admin .bp-time-block + .bp-time-block {
  padding-top: 8px;
  border-top: 1px dashed var(--bp-border);
}

.bp-admin .bp-time-row {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 8px;
  min-width: 0;
}

.bp-admin .bp-time-label {
  font-size: 12px;
  font-weight: 600;
  color: var(--bp-muted);
  white-space: nowrap;
  flex-shrink: 0;
}

.bp-admin .bp-time-val {
  font-family: var(--bp-mono);
  font-size: 12.5px;
  font-weight: 600;
  color: var(--bp-ink);
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.bp-admin .bp-time-sub {
  display: block;
  font-size: 11.5px;
  color: var(--bp-muted);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.bp-admin .bp-time-sub.is-error {
  color: var(--bp-danger);
  font-weight: 600;
}

/* Card Header + Collapsible Details */
.bp-admin .bp-card-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px 16px;
  margin-bottom: 14px;
}

.bp-admin .bp-card-head h2 {
  margin: 0;
  font-size: 17px;
  font-weight: 700;
  color: var(--bp-ink);
}

.bp-admin .bp-card-sub {
  margin: 4px 0 0;
  font-size: 12.5px;
  color: var(--bp-muted);
}

.bp-admin .bp-details {
  margin: 0 0 16px;
  border: 1px solid var(--bp-border);
  border-radius: 9px;
  background: var(--bp-surface);
}

.bp-admin .bp-details summary {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 8px 13px;
  font-size: 12px;
  font-weight: 600;
  color: var(--bp-ink-2);
  cursor: pointer;
  list-style: none;
  user-select: none;
}

.bp-admin .bp-details summary::-webkit-details-marker {
  display: none;
}

.bp-admin .bp-details-chevron {
  font-size: 11px;
  color: var(--bp-muted);
  transition: transform 0.15s ease;
}

.bp-admin .bp-details[open] .bp-details-chevron {
  transform: rotate(180deg);
}

.bp-admin .bp-details-body {
  padding: 10px 13px 12px;
  border-top: 1px solid var(--bp-border);
  font-size: 12px;
  color: var(--bp-muted);
  line-height: 1.65;
}

.bp-admin .bp-details-body code {
  font-family: var(--bp-mono);
  font-size: 11.5px;
  padding: 1px 5px;
  border-radius: 4px;
  background: var(--bp-card);
  border: 1px solid var(--bp-border);
  color: var(--bp-ink);
}

/* Inputs & Free Quota Single-Row Bar */
.bp-admin .bp-field label {
  display: block;
  font-size: 12.5px;
  font-weight: 600;
  color: var(--bp-ink-2);
  margin: 0 0 6px;
}

.bp-admin input[type="url"],
.bp-admin input[type="password"],
.bp-admin input[type="number"] {
  display: block;
  width: 100%;
  height: 40px;
  padding: 0 12px;
  border: 1px solid var(--bp-border-strong);
  border-radius: 8px;
  background: var(--bp-card);
  color: var(--bp-ink);
  font-size: 13.5px;
  transition: border-color 0.14s ease, box-shadow 0.14s ease;
}

.bp-admin input[type="url"] {
  font-family: var(--bp-mono);
  font-size: 12.5px;
}

.bp-admin input[type="number"] {
  font-variant-numeric: tabular-nums;
  font-weight: 600;
}

.bp-admin .bp-hint {
  display: block;
  font-size: 12px;
  color: var(--bp-muted);
  margin-top: 6px;
  line-height: 1.55;
}

.bp-admin .bp-quota-bar {
  display: flex;
  align-items: flex-end;
  flex-wrap: wrap;
  gap: 12px;
}

.bp-admin .bp-quota-input-col {
  flex: 0 1 240px;
  min-width: 180px;
}

.bp-admin .bp-quota-presets {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

.bp-admin .bp-quota-presets .bp-btn {
  height: 40px;
}

.bp-admin .bp-quota-submit-col {
  margin-left: auto;
}

.bp-admin .bp-quota-submit-col .bp-btn {
  height: 40px;
  padding: 0 18px;
}

/* Gateway Fields */
.bp-admin .bp-field-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
  margin-bottom: 18px;
}

/* Grouped USDT / USDC Network Cards */
.bp-admin .bp-net-header {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  padding-top: 16px;
  border-top: 1px solid var(--bp-border);
  margin-bottom: 14px;
}

.bp-admin .bp-net-header h3 {
  font-size: 15px;
  font-weight: 700;
  margin: 0;
  color: var(--bp-ink);
}

.bp-admin .bp-net-tools {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

.bp-admin .bp-net-groups {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.bp-admin .bp-coin-group {
  border: 1px solid var(--bp-border);
  border-radius: 12px;
  padding: 14px;
  background: var(--bp-surface);
}

.bp-admin .bp-coin-group-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 11px;
}

.bp-admin .bp-coin-title {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.bp-admin .bp-coin-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 2px 10px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 800;
  letter-spacing: 0.02em;
}

.bp-admin .bp-coin-group.is-usdt .bp-coin-pill {
  background: var(--bp-usdt-bg);
  border: 1px solid var(--bp-usdt-border);
  color: var(--bp-usdt-ink);
}

.bp-admin .bp-coin-group.is-usdc .bp-coin-pill {
  background: var(--bp-usdc-bg);
  border: 1px solid var(--bp-usdc-border);
  color: var(--bp-usdc-ink);
}

.bp-admin .bp-coin-desc {
  font-size: 12.5px;
  font-weight: 600;
  color: var(--bp-ink-2);
}

.bp-admin .bp-coin-counter {
  display: inline-flex;
  align-items: center;
  padding: 2px 10px;
  border-radius: 999px;
  font-size: 11.5px;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  background: var(--bp-card);
  border: 1px solid var(--bp-border);
  color: var(--bp-ink-2);
}

.bp-admin .bp-coin-group.is-usdt .bp-coin-counter.has-selected {
  background: var(--bp-usdt-bg);
  border-color: var(--bp-usdt-border);
  color: var(--bp-usdt-ink);
}

.bp-admin .bp-coin-group.is-usdc .bp-coin-counter.has-selected {
  background: var(--bp-usdc-bg);
  border-color: var(--bp-usdc-border);
  color: var(--bp-usdc-ink);
}

.bp-admin .bp-coin-cards {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
}

.bp-admin .bp-net-item {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 11px 13px;
  border: 1px solid var(--bp-border);
  border-radius: 10px;
  background: var(--bp-card);
  cursor: pointer;
  transition: border-color 0.14s ease, background-color 0.14s ease, box-shadow 0.14s ease;
  margin: 0;
  font-weight: 400;
  min-width: 0;
}

.bp-admin .bp-net-item:hover {
  border-color: var(--bp-border-strong);
}

.bp-admin .bp-coin-group.is-usdt .bp-net-item.is-checked {
  border-color: var(--bp-usdt);
  background: var(--bp-usdt-bg);
  box-shadow: 0 0 0 1px var(--bp-usdt) inset;
}

.bp-admin .bp-coin-group.is-usdc .bp-net-item.is-checked,
.bp-admin .bp-net-item.is-checked {
  border-color: var(--bp-usdc);
  background: var(--bp-usdc-bg);
  box-shadow: 0 0 0 1px var(--bp-usdc) inset;
}

.bp-admin .bp-net-item.is-inactive-checked {
  border-color: var(--bp-warn);
  background: var(--bp-warn-bg);
  box-shadow: 0 0 0 1px var(--bp-warn) inset;
}

.bp-admin .bp-net-item input[type="checkbox"] {
  width: 16px;
  height: 16px;
  margin: 2px 0 0;
  accent-color: var(--bp-primary);
  flex-shrink: 0;
}

.bp-admin .bp-coin-group.is-usdt .bp-net-item input[type="checkbox"] {
  accent-color: var(--bp-usdt);
}

.bp-admin .bp-net-body {
  min-width: 0;
  flex: 1;
}

.bp-admin .bp-net-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
}

.bp-admin .bp-net-title {
  display: block;
  font-weight: 700;
  font-size: 13.5px;
  color: var(--bp-ink);
  line-height: 1.35;
}

.bp-admin .bp-net-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--bp-border-strong);
  flex-shrink: 0;
}

.bp-admin .bp-net-item.is-checked .bp-net-dot {
  background: var(--bp-ok);
}

.bp-admin .bp-net-item.is-inactive-checked .bp-net-dot {
  background: var(--bp-warn);
}

.bp-admin .bp-net-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
  align-items: center;
  margin-top: 6px;
  font-size: 11.5px;
  color: var(--bp-muted);
}

.bp-admin .bp-net-meta code {
  font-family: var(--bp-mono);
  font-size: 11px;
  padding: 1px 6px;
  border-radius: 5px;
  background: var(--bp-surface);
  border: 1px solid var(--bp-border);
  color: var(--bp-ink-2);
}

.bp-admin .bp-tag {
  display: inline-flex;
  align-items: center;
  padding: 1px 7px;
  border-radius: 999px;
  font-size: 10.5px;
  font-weight: 600;
  line-height: 1.5;
  background: var(--bp-track);
  color: var(--bp-muted);
}

.bp-admin .bp-tag--ok {
  background: var(--bp-ok-bg);
  color: var(--bp-ok-ink);
}

.bp-admin .bp-tag--warn {
  background: var(--bp-warn-bg);
  color: var(--bp-warn-ink);
}

/* Action Bar */
.bp-admin .bp-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
  margin-top: 18px;
  padding-top: 16px;
  border-top: 1px solid var(--bp-border);
}

.bp-admin .bp-actions-right {
  margin-left: auto;
}

/* Audit Table */
.bp-admin .bp-audit-wrap {
  overflow-x: auto;
  max-width: 100%;
  border: 1px solid var(--bp-border);
  border-radius: 10px;
  background: var(--bp-card);
}

.bp-admin .bp-audit-wrap > p {
  margin: 0;
  padding: 20px 16px;
}

.bp-admin .bp-audit-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12.5px;
}

.bp-admin .bp-audit-table th,
.bp-admin .bp-audit-table td {
  text-align: left;
  padding: 11px 14px;
  border-bottom: 1px solid var(--bp-border);
  vertical-align: middle;
}

.bp-admin .bp-audit-table th {
  background: var(--bp-surface);
  color: var(--bp-muted);
  font-weight: 600;
  font-size: 12px;
  white-space: nowrap;
}

.bp-admin .bp-audit-table tr:last-child td {
  border-bottom: 0;
}

.bp-admin .bp-audit-time {
  font-family: var(--bp-mono);
  font-size: 12px;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  color: var(--bp-muted);
}

.bp-admin .bp-audit-actor {
  font-family: var(--bp-mono);
  font-size: 12px;
  white-space: nowrap;
  color: var(--bp-ink-2);
}

.bp-admin .bp-action-pill {
  display: inline-flex;
  align-items: center;
  padding: 2px 9px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
  white-space: nowrap;
  background: var(--bp-track);
  border: 1px solid var(--bp-border);
  color: var(--bp-ink-2);
}

.bp-admin .bp-action-pill.is-ok {
  background: var(--bp-ok-bg);
  border-color: var(--bp-ok-border);
  color: var(--bp-ok-ink);
}

.bp-admin .bp-action-pill.is-blue {
  background: var(--bp-primary-tint);
  border-color: var(--bp-primary-border);
  color: var(--bp-primary);
}

.bp-admin .bp-action-pill.is-warn {
  background: var(--bp-warn-bg);
  border-color: var(--bp-warn-border);
  color: var(--bp-warn-ink);
}

.bp-admin .bp-action-pill.is-danger {
  background: var(--bp-danger-bg);
  border-color: var(--bp-danger-border);
  color: var(--bp-danger-ink);
}

.bp-admin .bp-audit-detail {
  overflow-wrap: anywhere;
  color: var(--bp-ink-2);
}

/* Responsive Breakpoints */
@media (max-width: 1100px) {
  .bp-admin .bp-kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 960px) {
  .bp-admin .bp-header {
    flex-direction: column;
    align-items: flex-start;
  }
  .bp-admin .bp-field-grid {
    grid-template-columns: 1fr;
  }
  .bp-admin .bp-coin-cards {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .bp-admin .bp-quota-submit-col {
    margin-left: 0;
  }
}

@media (max-width: 600px) {
  .bp-admin {
    padding: var(--bp-top-pad, 78px) 14px 32px;
  }
  .bp-admin h1 {
    font-size: 20px;
  }
  .bp-admin .bp-links {
    width: 100%;
  }
  .bp-admin .bp-links .bp-btn {
    flex: 1 1 calc(50% - 4px);
    font-size: 12px;
    padding: 0 10px;
  }
  .bp-admin .bp-kpi-grid,
  .bp-admin .bp-coin-cards {
    grid-template-columns: 1fr;
  }
  .bp-admin .bp-card {
    padding: 16px 14px;
  }
  .bp-admin .bp-coin-group {
    padding: 11px;
  }
  .bp-admin .bp-net-item {
    padding: 10px 11px;
    gap: 8px;
  }
  .bp-admin .bp-net-meta {
    gap: 4px;
    font-size: 11px;
  }
  .bp-admin .bp-net-meta code {
    font-size: 10.5px;
    padding: 1px 5px;
  }
  .bp-admin .bp-quota-bar {
    flex-direction: column;
    align-items: stretch;
  }
  .bp-admin .bp-quota-input-col {
    flex: 1 1 auto;
  }
  .bp-admin .bp-quota-presets .bp-btn {
    flex: 1 1 calc(50% - 4px);
    height: 36px;
    font-size: 12px;
  }
  .bp-admin .bp-quota-submit-col,
  .bp-admin .bp-quota-submit-col .bp-btn {
    width: 100%;
  }
  .bp-admin .bp-actions .bp-btn {
    flex: 1 1 calc(50% - 5px);
  }
  .bp-admin .bp-actions-right {
    margin-left: 0;
  }
  .bp-admin .bp-audit-wrap {
    border: 0;
    background: transparent;
  }
  .bp-admin .bp-audit-table thead {
    display: none;
  }
  .bp-admin .bp-audit-table,
  .bp-admin .bp-audit-table tbody,
  .bp-admin .bp-audit-table tr,
  .bp-admin .bp-audit-table td {
    display: block;
    width: 100%;
  }
  .bp-admin .bp-audit-table tr {
    padding: 12px;
    margin-bottom: 10px;
    border: 1px solid var(--bp-border);
    border-radius: 10px;
    background: var(--bp-surface);
  }
  .bp-admin .bp-audit-table tr:last-child {
    margin-bottom: 0;
    border-bottom: 1px solid var(--bp-border);
  }
  .bp-admin .bp-audit-table td {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 10px;
    padding: 4px 0;
    border: 0;
    white-space: normal;
  }
  .bp-admin .bp-audit-table td::before {
    content: attr(data-label);
    color: var(--bp-muted);
    font-weight: 600;
    font-size: 11.5px;
    flex-shrink: 0;
  }
}

/* Dark Mode — Coordinated Navbar + Slate Console */
@media (prefers-color-scheme: dark) {
  html:has(#bepusdt-platform-admin),
  body:has(#bepusdt-platform-admin),
  body.bp-admin-page {
    background-color: #0b1220 !important;
    color: #e2e8f0;
    color-scheme: dark;
  }

  body:has(#bepusdt-platform-admin) .navbar-default,
  body.bp-admin-page .navbar-default {
    background-color: #0f172a !important;
    background-image: none !important;
    border-color: #1e293b !important;
  }

  body:has(#bepusdt-platform-admin) .navbar-default .navbar-collapse,
  body.bp-admin-page .navbar-default .navbar-collapse,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-form,
  body.bp-admin-page .navbar-default .navbar-form {
    background-color: #0f172a !important;
    border-color: #1e293b !important;
  }

  body:has(#bepusdt-platform-admin) .navbar-default .navbar-toggle,
  body.bp-admin-page .navbar-default .navbar-toggle {
    border-color: #334155 !important;
    background-color: transparent !important;
  }

  body:has(#bepusdt-platform-admin) .navbar-default .navbar-toggle:hover,
  body.bp-admin-page .navbar-default .navbar-toggle:hover,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-toggle:focus,
  body.bp-admin-page .navbar-default .navbar-toggle:focus {
    background-color: #1e293b !important;
  }

  body:has(#bepusdt-platform-admin) .navbar-default .navbar-toggle .icon-bar,
  body.bp-admin-page .navbar-default .navbar-toggle .icon-bar {
    background-color: #f8fafc !important;
  }

  body:has(#bepusdt-platform-admin) .navbar-default .navbar-brand,
  body.bp-admin-page .navbar-default .navbar-brand,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-brand:hover,
  body.bp-admin-page .navbar-default .navbar-brand:hover,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-brand:focus,
  body.bp-admin-page .navbar-default .navbar-brand:focus {
    color: #f8fafc !important;
    background-color: transparent !important;
    background-image: none !important;
  }

  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav > li > a,
  body.bp-admin-page .navbar-default .navbar-nav > li > a {
    color: #e2e8f0 !important;
    background-color: transparent !important;
    background-image: none !important;
  }

  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav > .active > a,
  body.bp-admin-page .navbar-default .navbar-nav > .active > a,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav > .active > a:hover,
  body.bp-admin-page .navbar-default .navbar-nav > .active > a:hover,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav > .active > a:focus,
  body.bp-admin-page .navbar-default .navbar-nav > .active > a:focus,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav > .open > a,
  body.bp-admin-page .navbar-default .navbar-nav > .open > a,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav > .open > a:hover,
  body.bp-admin-page .navbar-default .navbar-nav > .open > a:hover,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav > .open > a:focus,
  body.bp-admin-page .navbar-default .navbar-nav > .open > a:focus,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav > li > a:hover,
  body.bp-admin-page .navbar-default .navbar-nav > li > a:hover,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav > li > a:focus,
  body.bp-admin-page .navbar-default .navbar-nav > li > a:focus {
    background-color: #1e293b !important;
    background-image: none !important;
    color: #f8fafc !important;
  }

  body:has(#bepusdt-platform-admin) .navbar-default .dropdown-menu,
  body.bp-admin-page .navbar-default .dropdown-menu,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav .open .dropdown-menu,
  body.bp-admin-page .navbar-default .navbar-nav .open .dropdown-menu {
    background-color: #111a2e !important;
    background-image: none !important;
    border-color: #26344d !important;
    box-shadow: 0 12px 32px rgba(2, 6, 23, 0.6);
  }

  body:has(#bepusdt-platform-admin) .navbar-default .dropdown-menu .divider,
  body.bp-admin-page .navbar-default .dropdown-menu .divider,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav .open .dropdown-menu .divider,
  body.bp-admin-page .navbar-default .navbar-nav .open .dropdown-menu .divider {
    background-color: #26344d !important;
  }

  body:has(#bepusdt-platform-admin) .navbar-default .dropdown-menu > li > a,
  body.bp-admin-page .navbar-default .dropdown-menu > li > a,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav .open .dropdown-menu > li > a,
  body.bp-admin-page .navbar-default .navbar-nav .open .dropdown-menu > li > a {
    color: #e2e8f0 !important;
    background-color: transparent !important;
    background-image: none !important;
  }

  body:has(#bepusdt-platform-admin) .navbar-default .dropdown-menu > li > a:hover,
  body.bp-admin-page .navbar-default .dropdown-menu > li > a:hover,
  body:has(#bepusdt-platform-admin) .navbar-default .dropdown-menu > li > a:focus,
  body.bp-admin-page .navbar-default .dropdown-menu > li > a:focus,
  body:has(#bepusdt-platform-admin) .navbar-default .dropdown-menu > .active > a,
  body.bp-admin-page .navbar-default .dropdown-menu > .active > a,
  body:has(#bepusdt-platform-admin) .navbar-default .dropdown-menu > .active > a:hover,
  body.bp-admin-page .navbar-default .dropdown-menu > .active > a:hover,
  body:has(#bepusdt-platform-admin) .navbar-default .dropdown-menu > .active > a:focus,
  body.bp-admin-page .navbar-default .dropdown-menu > .active > a:focus,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav .open .dropdown-menu > li > a:hover,
  body.bp-admin-page .navbar-default .navbar-nav .open .dropdown-menu > li > a:hover,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav .open .dropdown-menu > li > a:focus,
  body.bp-admin-page .navbar-default .navbar-nav .open .dropdown-menu > li > a:focus,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav .open .dropdown-menu > .active > a,
  body.bp-admin-page .navbar-default .navbar-nav .open .dropdown-menu > .active > a,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav .open .dropdown-menu > .active > a:hover,
  body.bp-admin-page .navbar-default .navbar-nav .open .dropdown-menu > .active > a:hover,
  body:has(#bepusdt-platform-admin) .navbar-default .navbar-nav .open .dropdown-menu > .active > a:focus,
  body.bp-admin-page .navbar-default .navbar-nav .open .dropdown-menu > .active > a:focus {
    background-color: #1e293b !important;
    background-image: none !important;
    color: #f8fafc !important;
  }

  .bp-admin {
    --bp-bg: #0b1220;
    --bp-card: #111a2e;
    --bp-surface: #17233a;
    --bp-track: #0f172a;
    --bp-border: #26344d;
    --bp-border-strong: #364968;
    --bp-ink: #f1f5f9;
    --bp-ink-2: #cbd5e1;
    --bp-muted: #94a3b8;
    --bp-primary: #3b82f6;
    --bp-primary-hover: #2563eb;
    --bp-primary-tint: rgba(37, 99, 235, 0.18);
    --bp-primary-border: rgba(96, 165, 250, 0.36);
    --bp-usdt: #14b8a6;
    --bp-usdt-bg: rgba(13, 148, 136, 0.18);
    --bp-usdt-border: rgba(45, 212, 191, 0.34);
    --bp-usdt-ink: #5eead4;
    --bp-usdc: #60a5fa;
    --bp-usdc-bg: rgba(37, 99, 235, 0.2);
    --bp-usdc-border: rgba(96, 165, 250, 0.38);
    --bp-usdc-ink: #93c5fd;
    --bp-ok: #10b981;
    --bp-ok-bg: rgba(5, 150, 105, 0.18);
    --bp-ok-border: rgba(52, 211, 153, 0.32);
    --bp-ok-ink: #6ee7b7;
    --bp-warn: #f59e0b;
    --bp-warn-bg: rgba(217, 119, 6, 0.16);
    --bp-warn-border: rgba(251, 191, 36, 0.32);
    --bp-warn-ink: #fcd34d;
    --bp-danger: #ef4444;
    --bp-danger-bg: rgba(220, 38, 38, 0.16);
    --bp-danger-border: rgba(248, 113, 113, 0.34);
    --bp-danger-ink: #fca5a5;
    --bp-shadow: 0 2px 10px rgba(2, 6, 23, 0.4);
  }

  .bp-admin input[type="url"],
  .bp-admin input[type="password"],
  .bp-admin input[type="number"] {
    background: #17233a;
    border-color: #2f415f;
    color: #f1f5f9;
  }

  .bp-admin .bp-btn-amber:hover:not(:disabled) {
    background: rgba(217, 119, 6, 0.26);
    color: #fde68a;
  }
}
</style>
<main class="container merchant-workspace admin-subscriptions bp-admin" id="bepusdt-platform-admin" data-csrf="<?=htmlspecialchars($_SESSION['bepusdt_platform_csrf'], ENT_QUOTES, 'UTF-8')?>">
  <header class="bp-header">
    <div class="bp-header-main">
      <div class="bp-eyebrow-row">
        <span class="bp-eyebrow">支付接口 · 稳定币直收托管与免费名额</span>
      </div>
      <h1>BEpusdt 平台托管网关</h1>
      <p class="bp-subtitle">统一管理全站稳定币免费账号名额、单一公网 HTTPS 托管网关、开放网络组合与签名探测；商户直收款项链上直达本人钱包，平台绝不代收。</p>
    </div>
    <div class="bp-links">
      <a class="bp-btn" href="/index.php?doc=help&amp;topic=admin_setup">管理配置说明 ↗</a>
      <a class="bp-btn" href="./glist.php">用户组套餐权益 →</a>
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

  <section class="bp-kpi-grid" aria-label="平台托管状态概览">
    <article class="bp-kpi-card">
      <div class="bp-stat-head">
        <span class="bp-stat-label">托管服务状态</span>
        <span id="bp-status-badge" class="bp-badge bp-badge--unconfigured">读取中</span>
      </div>
      <strong id="bp-stat-status" class="bp-kpi-value">正在读取…</strong>
      <small id="bp-stat-status-note" class="bp-kpi-note">核对平台网关启用与探测状态</small>
    </article>

    <article class="bp-kpi-card">
      <div class="bp-stat-head">
        <span class="bp-stat-label">站点免费名额</span>
        <span id="bp-quota-badge" class="bp-badge bp-badge--unconfigured">读取中</span>
      </div>
      <strong id="bp-stat-quota" class="bp-kpi-value">—</strong>
      <small id="bp-stat-quota-note" class="bp-kpi-note">核对全站合格商户稳定币免费账号名额</small>
    </article>

    <article class="bp-kpi-card">
      <div class="bp-stat-head">
        <span class="bp-stat-label">开放网络概览</span>
        <span id="bp-networks-badge" class="bp-badge bp-badge--unconfigured">核对中</span>
      </div>
      <strong id="bp-stat-networks" class="bp-kpi-value bp-kpi-fraction">—</strong>
      <small id="bp-stat-networks-note" class="bp-kpi-note">实际开放 — · 已配置 —</small>
    </article>

    <article class="bp-kpi-card bp-kpi-timeline">
      <div class="bp-time-block">
        <div class="bp-time-row">
          <span class="bp-time-label">最近探测</span>
          <strong id="bp-stat-verified" class="bp-time-val">—</strong>
        </div>
        <small id="bp-stat-revision" class="bp-time-sub">配置版本 —</small>
      </div>
      <div class="bp-time-block">
        <div class="bp-time-row">
          <span class="bp-time-label">最近更新</span>
          <strong id="bp-stat-updated" class="bp-time-val">—</strong>
        </div>
        <small id="bp-stat-error" class="bp-time-sub">暂无异常记录</small>
      </div>
    </article>
  </section>

  <section class="bp-card" aria-labelledby="bp-quota-heading">
    <div class="bp-card-head">
      <div>
        <h2 id="bp-quota-heading">站点免费名额配置</h2>
        <p class="bp-card-sub">独立控制合格商户可免费使用的稳定币账号数（平台托管与自有网关共用），不占用其他付费通道名额。</p>
      </div>
    </div>

    <details class="bp-details">
      <summary><span>查看免费名额计费与套餐隔离规则</span><span class="bp-details-chevron" aria-hidden="true">▾</span></summary>
      <div class="bp-details-body">
        设为 <code>0</code> 时完全维持原用户组套餐逻辑；设为 <code>1–20</code>（本站标准全网络免费配置为 <code>12</code>）时，状态正常、开启收款权限且满足站点实名要求的商户无需购买套餐即可使用，不依赖下方托管网关已配置或启用，不修改商户用户组、到期时间、余额及其他支付通道费率，也不占用支付宝/微信等通用套餐付费名额（更高套餐既有上限完整保留）。
      </div>
    </details>

    <form id="bp-quota-form" method="post" action="./bepusdt_platform.php" autocomplete="off" novalidate>
      <div class="bp-quota-bar">
        <div class="bp-field bp-quota-input-col">
          <label for="bp-free-accounts">每名合格商户免费账号数（0–20）</label>
          <input type="number" id="bp-free-accounts" name="free_accounts" min="0" max="20" step="1" value="0" inputmode="numeric" required disabled>
        </div>
        <div class="bp-quota-presets" role="group" aria-label="免费名额快捷预设">
          <button type="button" id="bp-quota-preset-12" class="bp-btn bp-preset-btn" disabled>设为 12（全网络免费）</button>
          <button type="button" id="bp-quota-preset-0" class="bp-btn bp-preset-btn" disabled>设为 0（按原套餐）</button>
        </div>
        <div class="bp-quota-submit-col">
          <button type="submit" id="bp-quota-save" class="bp-btn bp-btn-primary" disabled>保存免费名额</button>
        </div>
      </div>
      <span class="bp-hint" id="bp-quota-hint">填写 0–20 的整数。调额保存立即生效，不影响下方网关凭据、探测状态及商户已有到账验收。</span>

      <div id="bp-quota-dirty-notice" class="bp-alert bp-alert--warn" style="margin-top:12px;margin-bottom:0" hidden>免费名额有未保存的更改，点击「保存免费名额」后立即对全站生效（不影响下方网关表单未保存内容）。</div>
    </form>
  </section>

  <section class="bp-card" aria-labelledby="bp-config-heading">
    <div class="bp-card-head">
      <div>
        <h2 id="bp-config-heading">网关凭据与开放网络配置</h2>
        <p class="bp-card-sub">配置公网 HTTPS 托管实例与允许商户选用的稳定币网络组合；API Token 独立加密存储，保存后永不回显。</p>
      </div>
    </div>

    <details class="bp-details">
      <summary><span>查看凭据加密、版本轮换与探测说明</span><span class="bp-details-chevron" aria-hidden="true">▾</span></summary>
      <div class="bp-details-body">
        修改网关地址或 API Token 保存后会自动清除探测状态并暂停平台托管，需重新探测通过后再启用。API Token 采用独立用途 AES-256-GCM 加密存储，保存后立即清空密码框且绝不回显，商户任何接口与页面均无法获知平台凭据；在途订单始终按建单快照验签。
      </div>
    </details>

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
          <button type="button" id="bp-select-available" class="bp-btn bp-btn-sm" disabled>全选可用直收模板</button>
          <button type="button" id="bp-clear-networks" class="bp-btn bp-btn-sm" disabled>清空选择</button>
        </div>
      </div>

      <div id="bp-networks-grid" class="bp-net-groups" role="group" aria-label="开放币种与网络复选框网格">
        <p class="bp-hint">正在加载币种与网络列表…</p>
      </div>

      <div id="bp-dirty-notice" class="bp-alert bp-alert--warn" style="margin-top:14px;margin-bottom:0" hidden>当前表单有未保存的更改；请先点击「保存配置」，再执行接口探测或启用托管。</div>

      <div class="bp-actions">
        <button type="submit" id="bp-save" class="bp-btn bp-btn-primary" disabled>保存配置</button>
        <button type="button" id="bp-probe" class="bp-btn bp-btn-outline" disabled>探测接口</button>
        <button type="button" id="bp-enable" class="bp-btn bp-btn-emerald" disabled>启用托管</button>
        <button type="button" id="bp-disable" class="bp-btn bp-btn-amber" disabled>停用托管</button>
        <button type="button" id="bp-refresh" class="bp-btn bp-actions-right" disabled>刷新</button>
      </div>
    </form>
  </section>

  <section class="bp-card" aria-labelledby="bp-audit-heading">
    <div class="bp-card-head">
      <div>
        <h2 id="bp-audit-heading">最近操作审计</h2>
        <p class="bp-card-sub">记录管理员对站点免费名额、平台托管网关配置变更、签名回显探测与启停的操作审计。</p>
      </div>
    </div>
    <div id="bp-audit" class="bp-audit-wrap">
      <p class="bp-hint">正在读取审计记录…</p>
    </div>
  </section>
</main>
<script src="/assets/js/bepusdt-platform-admin.js?v=<?=htmlspecialchars($bpJsVer, ENT_QUOTES, 'UTF-8')?>"></script>
</body>
</html>
