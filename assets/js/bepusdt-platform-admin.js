(() => {
  'use strict';

  const root = document.getElementById('bepusdt-platform-admin');
  if (!root) return;
  if (document.body) document.body.classList.add('bp-admin-page');

  const $ = id => document.getElementById(id);
  const form = $('bp-form');
  const quotaForm = $('bp-quota-form');

  function syncNavbarOffset() {
    const nav = document.querySelector('.navbar-fixed-top');
    if (!nav) return;
    const minPad = window.innerWidth <= 600 ? 78 : 88;
    const navHeight = Math.ceil(nav.getBoundingClientRect().height || 0);
    root.style.setProperty('--bp-top-pad', `${Math.max(minPad, navHeight + 26)}px`);
  }
  syncNavbarOffset();
  window.addEventListener('resize', syncNavbarOffset, { passive: true });

  const KNOWN_NETWORKS = [
    { type: 'usdt.trc20', name: 'USDT / TRON (TRC20)', family: 'tron' },
    { type: 'usdt.erc20', name: 'USDT / Ethereum (ERC20)', family: 'evm' },
    { type: 'usdt.bep20', name: 'USDT / BSC (BEP20)', family: 'evm' },
    { type: 'usdt.polygon', name: 'USDT / Polygon', family: 'evm' },
    { type: 'usdt.arbitrum', name: 'USDT / Arbitrum One', family: 'evm' },
    { type: 'usdt.solana', name: 'USDT / Solana', family: 'solana' },
    { type: 'usdc.erc20', name: 'USDC / Ethereum (ERC20)', family: 'evm' },
    { type: 'usdc.bep20', name: 'USDC / BSC (BEP20)', family: 'evm' },
    { type: 'usdc.polygon', name: 'USDC / Polygon', family: 'evm' },
    { type: 'usdc.arbitrum', name: 'USDC / Arbitrum One', family: 'evm' },
    { type: 'usdc.base', name: 'USDC / Base', family: 'evm' },
    { type: 'usdc.solana', name: 'USDC / Solana', family: 'solana' },
  ];

  const FAMILY_TEXT = {
    tron: 'TRON · 大小写敏感',
    evm: 'EVM · 自动小写',
    solana: 'Solana · 大小写敏感',
  };

  const ACTION_LABELS = {
    save: '保存配置',
    '保存配置': '保存配置',
    save_quota: '保存免费名额',
    '保存免费名额': '保存免费名额',
    probe: '接口探测通过',
    probe_ok: '接口探测通过',
    '探测通过': '接口探测通过',
    probe_fail: '接口探测失败',
    probe_failed: '接口探测失败',
    '探测失败': '接口探测失败',
    enable: '启用托管',
    '启用托管': '启用托管',
    disable: '停用托管',
    '停用托管': '停用托管',
  };

  function actionTone(rawAction, label) {
    const key = String(rawAction || label || '');
    if (/enable|启用|probe_ok|探测通过|^probe$/i.test(key) && !/失败|fail/i.test(key)) return 'is-ok';
    if (/fail|失败/i.test(key)) return 'is-danger';
    if (/disable|停用|暂停/i.test(key)) return 'is-warn';
    if (/save|保存/i.test(key)) return 'is-blue';
    return '';
  }

  function shortChainTitle(item) {
    const raw = String(item?.name || item?.type || '');
    const stripped = raw.replace(/^USD[TC]\s*\/\s*/i, '').trim();
    return stripped || raw;
  }

  let state = null;
  let initialized = false;
  let baseline = { endpoint: '', networks: '' };
  let quotaBaseline = '0';
  let busy = false;

  const node = (tag, text, cls) => {
    const el = document.createElement(tag);
    if (text !== undefined && text !== null) el.textContent = String(text);
    if (cls) el.className = cls;
    return el;
  };

  function showMessage(text, tone = 'info') {
    const box = $('bp-message');
    if (!text) {
      box.textContent = '';
      box.hidden = true;
      return;
    }
    box.className = 'bp-alert' + (tone === 'ok' ? ' bp-alert--ok' : tone === 'warn' ? ' bp-alert--warn' : tone === 'danger' ? ' bp-alert--danger' : '');
    box.textContent = text;
    box.hidden = false;
  }

  function showCredentialNotice(text) {
    const box = $('bp-credential-notice');
    box.textContent = text || '';
    box.hidden = !text;
  }

  function selectedNetworks() {
    return Array.from(form.querySelectorAll('input[name="bp_network"]:checked')).map(el => el.value);
  }

  function isDirty() {
    if (!initialized || !state || state.migrated === false) return false;
    const endpoint = $('bp-endpoint').value.trim();
    const token = $('bp-token').value;
    const nets = [...selectedNetworks()].sort().join(',');
    return endpoint !== baseline.endpoint || token !== '' || nets !== baseline.networks;
  }

  function isQuotaDirty() {
    if (!initialized || !state || state.migrated === false || !quotaForm) return false;
    const input = $('bp-free-accounts');
    return Boolean(input && input.value.trim() !== quotaBaseline);
  }

  function availableTemplateSet(data) {
    const list = Array.isArray(data?.available_templates) ? data.available_templates : [];
    const set = new Set();
    for (const item of list) {
      if (item && typeof item.type === 'string' && item.available !== false && item.enabled !== false) {
        set.add(item.type);
      }
    }
    return set;
  }

  function mergedCatalog(data) {
    const map = new Map(KNOWN_NETWORKS.map(item => [item.type, { ...item }]));
    const templates = Array.isArray(data?.available_templates) ? data.available_templates : [];
    for (const item of templates) {
      if (item && typeof item.type === 'string') {
        map.set(item.type, {
          ...(map.get(item.type) || {}),
          type: item.type,
          name: item.name || map.get(item.type)?.name || item.type,
          family: item.family || map.get(item.type)?.family || '',
        });
      }
    }
    const saved = Array.isArray(data?.networks) ? data.networks : [];
    for (const type of saved) {
      if (typeof type === 'string' && !map.has(type)) {
        map.set(type, { type, name: type, family: '' });
      }
    }
    return Array.from(map.values());
  }

  function syncCardVisuals() {
    const avail = availableTemplateSet(state);
    const grid = $('bp-networks-grid');
    for (const label of grid.querySelectorAll('.bp-net-item')) {
      const input = label.querySelector('input[name="bp_network"]');
      if (!input) continue;
      const isAvail = avail.has(input.value);
      label.classList.toggle('is-checked', input.checked && isAvail);
      label.classList.toggle('is-inactive-checked', input.checked && !isAvail);
      const statusTag = label.querySelector('[data-template-tag]');
      if (statusTag) {
        if (isAvail) {
          statusTag.className = 'bp-tag bp-tag--ok';
          statusTag.textContent = '模板可用';
        } else if (input.checked) {
          statusTag.className = 'bp-tag bp-tag--warn';
          statusTag.textContent = '已选 · 模板不可用';
        } else {
          statusTag.className = 'bp-tag';
          statusTag.textContent = '模板不可用';
        }
      }
    }

    for (const groupEl of grid.querySelectorAll('.bp-coin-group')) {
      const counterEl = groupEl.querySelector('[data-group-counter]');
      if (!counterEl) continue;
      const coinLabel = groupEl.dataset.coinLabel || '网络';
      const groupInputs = Array.from(groupEl.querySelectorAll('input[name="bp_network"]'));
      const checkedCount = groupInputs.filter(el => el.checked).length;
      counterEl.textContent = `${coinLabel} · 已选 ${checkedCount} / ${groupInputs.length}`;
      counterEl.classList.toggle('has-selected', checkedCount > 0);
    }

    updateNetworkSummary();
  }

  function updateNetworkSummary() {
    const avail = availableTemplateSet(state);
    const inputs = Array.from($('bp-networks-grid').querySelectorAll('input[name="bp_network"]'));
    const catalogLen = inputs.length || KNOWN_NETWORKS.length;
    const formUnavailable = inputs.filter(el => el.checked && !avail.has(el.value)).length;
    const savedNetworks = Array.isArray(state?.networks) ? state.networks : [];
    const readySaved = savedNetworks.filter(t => avail.has(t)).length;
    const isServing = Boolean(state && state.migrated !== false && state.configured && state.verified_at && state.enabled);
    const actualOpenCount = isServing ? readySaved : 0;

    let summary = `系统直收模板可用 ${avail.size} / ${catalogLen} 个；已配置 ${savedNetworks.length} 个，当前实际向商户开放 ${actualOpenCount} 个。`;
    if (formUnavailable > 0) {
      summary += ` 注意：当前勾选含 ${formUnavailable} 个直收模板不可用项（请勿在支付通道页手动开启应保持停用的模板通道），该项不会向商户开放。`;
    } else {
      summary += ' 仅在保存配置、探测通过并启用托管后，已配置且直收模板可用的网络才会实际向商户开放。';
    }
    $('bp-network-summary').textContent = summary;
  }

  function syncButtons() {
    const migrated = initialized && state ? state.migrated !== false : false;
    const dirty = isDirty();
    const quotaDirty = isQuotaDirty();
    $('bp-dirty-notice').hidden = !dirty;
    if ($('bp-quota-dirty-notice')) $('bp-quota-dirty-notice').hidden = !quotaDirty;

    if (quotaForm) {
      for (const el of quotaForm.querySelectorAll('input, button')) {
        el.disabled = busy || !migrated;
      }
      const rawVal = $('bp-free-accounts') ? $('bp-free-accounts').value.trim() : '';
      if ($('bp-quota-preset-12')) $('bp-quota-preset-12').classList.toggle('is-active', rawVal === '12');
      if ($('bp-quota-preset-0')) $('bp-quota-preset-0').classList.toggle('is-active', rawVal === '0');

      const quotaSaveBtn = $('bp-quota-save');
      if (quotaSaveBtn) {
        quotaSaveBtn.title = !initialized
          ? '正在初始化或读取失败，请等待加载或点击“刷新”重试'
          : (!migrated ? '请先执行数据库迁移' : '');
      }
    }

    for (const el of form.querySelectorAll('input')) {
      el.disabled = busy || !migrated;
    }
    $('bp-select-available').disabled = busy || !migrated;
    $('bp-clear-networks').disabled = busy || !migrated;
    const saveBtn = $('bp-save');
    saveBtn.disabled = busy || !migrated;
    saveBtn.title = !initialized
      ? '正在初始化或读取失败，请等待加载或点击“刷新”重试'
      : (!migrated ? '请先执行数据库迁移' : '');
    $('bp-refresh').disabled = busy;

    const avail = availableTemplateSet(state);
    const savedNetworks = Array.isArray(state?.networks) ? state.networks : [];
    const activeIntersection = savedNetworks.filter(type => avail.has(type));

    const probeBtn = $('bp-probe');
    if (!initialized) {
      probeBtn.disabled = true;
      probeBtn.title = '请等待配置初始化完成';
    } else if (!migrated) {
      probeBtn.disabled = true;
      probeBtn.title = '请先执行数据库迁移';
    } else if (!state?.configured) {
      probeBtn.disabled = true;
      probeBtn.title = '请先填写并保存公网 HTTPS 网关地址与 API Token';
    } else {
      probeBtn.disabled = busy;
      probeBtn.title = dirty ? '当前表单有未保存的更改，请先保存配置后再探测' : '向已保存的平台网关发起签名回显探测';
    }

    const enableBtn = $('bp-enable');
    let enableReason = '';
    if (!initialized) enableReason = '请等待配置初始化完成';
    else if (!migrated) enableReason = '请先执行数据库迁移';
    else if (state?.enabled) enableReason = '平台托管当前已处于启用状态';
    else if (!state?.configured) enableReason = '请先保存平台网关地址与 API Token';
    else if (!state?.verified_at) enableReason = '请先点击“探测接口”并通过签名回显探测';
    else if (activeIntersection.length === 0) enableReason = '已配置的开放网络与当前可用直收模板交集为空，请勾选至少 1 个直收模板可用的网络并保存';

    if (enableReason) {
      enableBtn.disabled = true;
      enableBtn.title = enableReason;
    } else {
      enableBtn.disabled = busy;
      enableBtn.title = dirty ? '当前表单有未保存的更改，请先点击“保存配置”' : '启用平台统一托管网关';
    }

    const disableBtn = $('bp-disable');
    disableBtn.disabled = busy || !migrated || !state?.enabled;
    disableBtn.title = !state?.enabled ? '平台托管当前未启用' : '暂停平台托管（不影响已创建在途订单回调）';
  }

  function renderNetworks(data) {
    const grid = $('bp-networks-grid');
    grid.replaceChildren();
    const checkedSet = new Set(Array.isArray(data?.networks) ? data.networks : []);
    const catalog = mergedCatalog(data);

    const groups = [
      {
        key: 'usdt',
        label: 'USDT',
        symbol: '₮ USDT',
        desc: 'Tether USD 稳定币直收网络',
        cls: 'is-usdt',
        items: catalog.filter(item => String(item.type).toLowerCase().startsWith('usdt.')),
      },
      {
        key: 'usdc',
        label: 'USDC',
        symbol: '$ USDC',
        desc: 'USD Coin 稳定币直收网络',
        cls: 'is-usdc',
        items: catalog.filter(item => String(item.type).toLowerCase().startsWith('usdc.')),
      },
      {
        key: 'other',
        label: '其他',
        symbol: '其他',
        desc: '扩展币种网络',
        cls: 'is-other',
        items: catalog.filter(item => !/^usd[tc]\./i.test(String(item.type))),
      },
    ];

    for (const group of groups) {
      if (!group.items.length) continue;
      const section = node('div', null, `bp-coin-group ${group.cls}`);
      section.dataset.coinLabel = group.label;

      const head = node('div', null, 'bp-coin-group-head');
      const titleWrap = node('div', null, 'bp-coin-title');
      titleWrap.append(
        node('span', group.symbol, 'bp-coin-pill'),
        node('span', group.desc, 'bp-coin-desc')
      );
      const counter = node('span', `${group.label} · 已选 0 / ${group.items.length}`, 'bp-coin-counter');
      counter.setAttribute('data-group-counter', group.key);
      head.append(titleWrap, counter);

      const cardsWrap = node('div', null, 'bp-coin-cards');
      for (const item of group.items) {
        const label = node('label', null, 'bp-net-item');
        label.title = item.name || item.type;

        const input = document.createElement('input');
        input.type = 'checkbox';
        input.name = 'bp_network';
        input.value = item.type;
        input.checked = checkedSet.has(item.type);
        input.addEventListener('change', () => {
          syncCardVisuals();
          syncButtons();
        });

        const body = node('div', null, 'bp-net-body');
        const topRow = node('div', null, 'bp-net-top');
        topRow.append(
          node('span', shortChainTitle(item), 'bp-net-title'),
          node('span', '', 'bp-net-dot')
        );
        body.append(topRow);

        const meta = node('span', null, 'bp-net-meta');
        meta.append(node('code', item.type));
        if (item.family && FAMILY_TEXT[item.family]) {
          meta.append(node('span', FAMILY_TEXT[item.family]));
        }
        const statusTag = node('span', '', 'bp-tag');
        statusTag.setAttribute('data-template-tag', '1');
        meta.append(statusTag);
        body.append(meta);

        label.append(input, body);
        cardsWrap.append(label);
      }

      section.append(head, cardsWrap);
      grid.append(section);
    }

    syncCardVisuals();
  }

  function renderAudit(rows) {
    const wrap = $('bp-audit');
    wrap.replaceChildren();
    const list = Array.isArray(rows) ? rows : [];
    if (!list.length) {
      wrap.append(node('p', '暂无平台托管操作审计记录。', 'bp-hint'));
      return;
    }
    const table = node('table', null, 'bp-audit-table');
    const thead = document.createElement('thead');
    const headRow = document.createElement('tr');
    const cols = ['时间', '操作人', '动作', '说明'];
    for (const col of cols) headRow.append(node('th', col));
    thead.append(headRow);
    table.append(thead);

    const tbody = document.createElement('tbody');
    for (const item of list) {
      const tr = document.createElement('tr');
      const rawAction = item.action || '';
      const actionLabel = ACTION_LABELS[rawAction] || rawAction || '—';
      const tone = actionTone(rawAction, actionLabel);

      const timeTd = node('td', item.created_at || '—', 'bp-audit-time');
      timeTd.setAttribute('data-label', '时间');

      const actorTd = node('td', item.actor || '—', 'bp-audit-actor');
      actorTd.setAttribute('data-label', '操作人');

      const actionTd = document.createElement('td');
      actionTd.setAttribute('data-label', '动作');
      actionTd.append(node('span', actionLabel, 'bp-action-pill' + (tone ? ' ' + tone : '')));

      const detailTd = node('td', item.detail || '—', 'bp-audit-detail');
      detailTd.setAttribute('data-label', '说明');

      tr.append(timeTd, actorTd, actionTd, detailTd);
      tbody.append(tr);
    }
    table.append(tbody);
    wrap.append(table);
  }

  function renderState(data, opts = {}) {
    state = data || {};
    initialized = true;
    const fallbackNotice = $('bp-fallback-notice');
    if (fallbackNotice) fallbackNotice.hidden = true;
    const migrated = state.migrated !== false;
    $('bp-migration-notice').hidden = migrated;

    const freeAccounts = migrated ? Math.max(0, Math.min(20, Number(state.free_accounts) || 0)) : 0;
    const quotaBadge = $('bp-quota-badge');
    if (quotaBadge) {
      if (!migrated) {
        quotaBadge.className = 'bp-badge bp-badge--danger';
        quotaBadge.textContent = '待迁移';
        $('bp-stat-quota').textContent = '0 个（原套餐）';
        $('bp-stat-quota-note').textContent = '完成数据库迁移后可配置免费名额';
      } else if (freeAccounts > 0) {
        quotaBadge.className = 'bp-badge bp-badge--enabled';
        quotaBadge.textContent = '已开启';
        $('bp-stat-quota').textContent = `${freeAccounts} 个 / 商户`;
        $('bp-stat-quota-note').textContent = `合格商户托管与自有网关共用 ${freeAccounts} 个免费账号`;
      } else {
        quotaBadge.className = 'bp-badge bp-badge--unconfigured';
        quotaBadge.textContent = '按原套餐';
        $('bp-stat-quota').textContent = '0 个（原套餐）';
        $('bp-stat-quota-note').textContent = '未开启免费名额，沿用用户组套餐限额';
      }
    }

    const avail = availableTemplateSet(state);
    const savedNetworks = Array.isArray(state.networks) ? state.networks : [];
    const configuredCount = savedNetworks.length;
    const readyNetworks = savedNetworks.filter(type => avail.has(type));
    const readyCount = readyNetworks.length;
    const unavailableCount = configuredCount - readyCount;
    const isServing = Boolean(migrated && state.configured && state.verified_at && state.enabled);
    const actualOpenCount = isServing ? readyCount : 0;
    const latestAction = Array.isArray(state.audit) && state.audit.length ? state.audit[0].action : '';
    const wasDisabled = latestAction === '停用托管' || latestAction === 'disable';

    const badge = $('bp-status-badge');
    if (!migrated) {
      badge.className = 'bp-badge bp-badge--danger';
      badge.textContent = '待迁移';
      $('bp-stat-status').textContent = '未完成迁移';
      $('bp-stat-status-note').textContent = '请先执行 bepusdt-setup.php --apply';
    } else if (isServing) {
      badge.className = 'bp-badge bp-badge--enabled';
      badge.textContent = '已启用';
      $('bp-stat-status').textContent = '托管运行中';
      $('bp-stat-status-note').textContent = actualOpenCount
        ? `正在向商户开放 ${actualOpenCount} 种稳定币网络`
        : '注意：当前无可用直收模板网络，实际开放 0 个';
    } else if (state.configured) {
      badge.className = 'bp-badge bp-badge--paused';
      badge.textContent = '已暂停';
      $('bp-stat-status').textContent = wasDisabled ? '托管已停用' : '已配置 · 暂停';
      $('bp-stat-status-note').textContent = state.verified_at
        ? (readyCount > 0 ? '探测已通过，点击“启用托管”后生效' : '探测已通过，请勾选至少 1 个可用模板网络')
        : '需探测接口通过并启用托管后开放';
    } else {
      badge.className = 'bp-badge bp-badge--unconfigured';
      badge.textContent = '未配置';
      $('bp-stat-status').textContent = '未配置网关';
      $('bp-stat-status-note').textContent = '商户当前仍可使用自有 BEpusdt 网关';
    }

    const netBadge = $('bp-networks-badge');
    if (netBadge) {
      if (!migrated) {
        netBadge.className = 'bp-badge bp-badge--danger';
        netBadge.textContent = '待迁移';
      } else if (isServing && actualOpenCount > 0) {
        netBadge.className = 'bp-badge bp-badge--enabled';
        netBadge.textContent = '开放中';
      } else if (configuredCount > 0) {
        netBadge.className = 'bp-badge bp-badge--paused';
        netBadge.textContent = '未开放';
      } else {
        netBadge.className = 'bp-badge bp-badge--unconfigured';
        netBadge.textContent = '未勾选';
      }
    }

    $('bp-stat-networks').textContent = `${actualOpenCount} / ${configuredCount}`;
    const baseNetCounts = `实际开放 ${actualOpenCount} · 已配置 ${configuredCount}`;
    if (!migrated) {
      $('bp-stat-networks-note').textContent = `${baseNetCounts}（请先执行迁移脚本）`;
    } else if (!state.configured) {
      $('bp-stat-networks-note').textContent = `${baseNetCounts}（可用模板 ${avail.size} 个）`;
    } else if (isServing) {
      if (actualOpenCount > 0 && unavailableCount > 0) {
        $('bp-stat-networks-note').textContent = `${baseNetCounts}（另有 ${unavailableCount} 个模板不可用）`;
      } else if (actualOpenCount > 0) {
        $('bp-stat-networks-note').textContent = `${baseNetCounts}（全部正常开放）`;
      } else {
        $('bp-stat-networks-note').textContent = `${baseNetCounts}（所选直收模板均不可用）`;
      }
    } else if (!state.verified_at) {
      $('bp-stat-networks-note').textContent = state.last_error
        ? `${baseNetCounts}（探测未通过，可用模板 ${readyCount} 个）`
        : `${baseNetCounts}（待探测启用，可用模板 ${readyCount} 个）`;
    } else if (readyCount === 0) {
      $('bp-stat-networks-note').textContent = unavailableCount > 0
        ? `${baseNetCounts}（${unavailableCount} 个直收模板不可用）`
        : `${baseNetCounts}（尚未勾选开放网络）`;
    } else {
      $('bp-stat-networks-note').textContent = `${baseNetCounts}（启用后将开放 ${readyCount} 个）`;
    }

    $('bp-stat-verified').textContent = state.verified_at || '未探测';
    $('bp-stat-revision').textContent = `配置版本 v${state.revision ?? 1}` + (state.has_token ? ' · Token 已加密保存' : ' · 未保存 Token');

    $('bp-stat-updated').textContent = state.updated_at || '尚无更新';
    const errEl = $('bp-stat-error');
    errEl.textContent = state.last_error ? `最近异常：${state.last_error}` : '最近无探测或运行异常';
    errEl.title = state.last_error ? state.last_error : '';
    errEl.classList.toggle('is-error', Boolean(state.last_error));

    quotaBaseline = String(freeAccounts);
    if ($('bp-free-accounts') && !opts.preserveQuotaForm) {
      $('bp-free-accounts').value = quotaBaseline;
    }

    const tokenInput = $('bp-token');
    if (state.has_token) {
      tokenInput.required = false;
      tokenInput.placeholder = '已加密保存，留空保留原 Token';
      $('bp-token-hint').textContent = '当前已加密保存 Token（永不回显）。留空保存将保留原 Token；输入新 Token 保存会自动清除探测状态并暂停托管。';
    } else {
      tokenInput.required = true;
      tokenInput.placeholder = '首次配置必填 8–256 位可见字符';
      $('bp-token-hint').textContent = '首次配置必填 8–256 位可见 ASCII 字符；保存成功后立即清空密码框，绝不回显。';
    }

    baseline = {
      endpoint: (state.endpoint || '').trim(),
      networks: [...savedNetworks].sort().join(','),
    };

    if (!opts.preserveGatewayForm) {
      $('bp-endpoint').value = state.endpoint || '';
      tokenInput.value = '';
      renderNetworks(state);
    } else {
      syncCardVisuals();
    }
    renderAudit(state.audit);
    syncButtons();
  }

  async function api(act, fields, renderOpts = {}) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 25000);
    try {
      const options = { cache: 'no-store', credentials: 'same-origin', signal: controller.signal };
      if (fields) {
        const body = new URLSearchParams(fields);
        body.set('csrf', root.dataset.csrf);
        options.method = 'POST';
        options.body = body;
      }
      const response = await fetch('bepusdt_platform_api.php?' + new URLSearchParams({ act }), options);
      const result = await response.json();
      if (result && result.data && typeof result.data === 'object') {
        renderState(result.data, renderOpts);
      }
      if (!result || result.code !== 0) {
        const err = new Error(result?.msg || '请求失败，请稍后重试');
        err.hasData = Boolean(result && result.data && typeof result.data === 'object');
        throw err;
      }
      return result;
    } catch (e) {
      if (e.name === 'AbortError') throw new Error('请求超时，请点击“刷新”确认最新状态');
      throw e;
    } finally {
      clearTimeout(timer);
    }
  }

  async function runTask(work) {
    if (busy) return;
    busy = true;
    syncButtons();
    try {
      await work();
    } finally {
      busy = false;
      syncButtons();
    }
  }

  async function load(silentMessage = true) {
    await runTask(async () => {
      if (silentMessage) showMessage('');
      try {
        await api('get');
      } catch (e) {
        showMessage(e.message, 'danger');
        if (!state) {
          $('bp-stat-status').textContent = '读取失败';
          $('bp-networks-grid').replaceChildren(node('p', '读取平台托管配置失败，请点击“刷新”重试。', 'bp-hint'));
          $('bp-audit').replaceChildren(node('p', '无法读取审计记录。', 'bp-hint'));
        }
      }
    });
  }

  $('bp-endpoint').addEventListener('input', syncButtons);
  $('bp-token').addEventListener('input', syncButtons);
  if ($('bp-free-accounts')) {
    $('bp-free-accounts').addEventListener('input', syncButtons);
  }
  if ($('bp-quota-preset-12')) {
    $('bp-quota-preset-12').addEventListener('click', () => {
      if (!initialized || !state || state.migrated === false) return;
      $('bp-free-accounts').value = '12';
      syncButtons();
    });
  }
  if ($('bp-quota-preset-0')) {
    $('bp-quota-preset-0').addEventListener('click', () => {
      if (!initialized || !state || state.migrated === false) return;
      $('bp-free-accounts').value = '0';
      syncButtons();
    });
  }
  if (quotaForm) {
    quotaForm.addEventListener('submit', e => {
      e.preventDefault();
      if (!initialized || !state || state.migrated === false) return;
      const preserveGateway = isDirty();
      runTask(async () => {
        showMessage('');
        try {
          const rawQuota = $('bp-free-accounts').value.trim();
          const result = await api('save_quota', { free_accounts: rawQuota }, { preserveGatewayForm: preserveGateway });
          showMessage(result.msg || '站点免费名额已保存', 'ok');
        } catch (err) {
          showMessage(err.message, 'danger');
        }
      });
    });
  }

  $('bp-select-available').addEventListener('click', () => {
    const avail = availableTemplateSet(state);
    for (const input of form.querySelectorAll('input[name="bp_network"]')) {
      input.checked = avail.has(input.value);
    }
    syncCardVisuals();
    syncButtons();
  });

  $('bp-clear-networks').addEventListener('click', () => {
    for (const input of form.querySelectorAll('input[name="bp_network"]')) {
      input.checked = false;
    }
    syncCardVisuals();
    syncButtons();
  });

  form.addEventListener('submit', e => {
    e.preventDefault();
    if (!initialized || !state || state.migrated === false) return;
    const preserveQuota = isQuotaDirty();
    runTask(async () => {
      showMessage('');
      showCredentialNotice('');
      try {
        const payload = {
          endpoint: $('bp-endpoint').value.trim(),
          token: $('bp-token').value,
          networks: selectedNetworks().join(','),
        };
        const result = await api('save', payload, { preserveQuotaForm: preserveQuota });
        $('bp-token').value = '';
        if (result.credentials_changed === true) {
          showCredentialNotice('网关地址或 API Token 已更新：系统已自动清除探测状态并暂停平台托管。请立即点击下方「探测接口」，验证通过后再点击「启用托管」。');
          showMessage(result.msg || '配置已保存，请重新探测接口后再启用托管', 'warn');
        } else {
          showMessage(result.msg || '平台托管配置已保存', 'ok');
        }
      } catch (err) {
        $('bp-token').value = '';
        showMessage(err.message, 'danger');
      }
    });
  });

  $('bp-probe').addEventListener('click', () => {
    if (isDirty()) {
      showMessage('检测到未保存的表单更改，请先点击「保存配置」后再探测接口。', 'warn');
      return;
    }
    const preserveQuota = isQuotaDirty();
    runTask(async () => {
      showMessage('');
      try {
        const result = await api('probe', {}, { preserveQuotaForm: preserveQuota });
        showCredentialNotice('');
        showMessage(result.msg || '平台网关接口探测通过', 'ok');
      } catch (err) {
        if (!err.hasData) {
          try { await api('get', null, { preserveQuotaForm: preserveQuota }); } catch (_) {}
        }
        showMessage(err.message, 'danger');
      }
    });
  });

  $('bp-enable').addEventListener('click', () => {
    if (isDirty()) {
      showMessage('检测到未保存的表单更改，请先点击「保存配置」后再启用托管。', 'warn');
      return;
    }
    const preserveQuota = isQuotaDirty();
    runTask(async () => {
      showMessage('');
      try {
        const result = await api('enable', {}, { preserveQuotaForm: preserveQuota });
        showCredentialNotice('');
        showMessage(result.msg || 'BEpusdt 平台托管已启用', 'ok');
      } catch (err) {
        showMessage(err.message, 'danger');
      }
    });
  });

  $('bp-disable').addEventListener('click', () => {
    if (!window.confirm('确认停用 BEpusdt 平台托管？停用后商户托管账号将立即停止创建新订单（绝不降级或切钱包），已创建的在途订单仍按原快照正常处理回调。')) {
      return;
    }
    const preserveQuota = isQuotaDirty();
    runTask(async () => {
      showMessage('');
      try {
        const result = await api('disable', {}, { preserveQuotaForm: preserveQuota });
        showMessage(result.msg || 'BEpusdt 平台托管已停用', 'warn');
      } catch (err) {
        showMessage(err.message, 'danger');
      }
    });
  });

  $('bp-refresh').addEventListener('click', () => load(false));

  load(true);
})();
