(() => {
  'use strict';

  const root = document.getElementById('bepusdt-platform-admin');
  if (!root) return;
  const $ = id => document.getElementById(id);
  const form = $('bp-form');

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
    tron: 'TRON · 精确区分大小写',
    evm: 'EVM · 自动标准化小写',
    solana: 'Solana · 精确区分大小写',
  };

  const ACTION_LABELS = {
    save: '保存配置',
    probe: '接口探测通过',
    probe_ok: '接口探测通过',
    probe_fail: '接口探测失败',
    probe_failed: '接口探测失败',
    enable: '启用托管',
    disable: '停用托管',
  };

  let state = null;
  let baseline = { endpoint: '', networks: '' };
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
    if (!state || state.migrated === false) return false;
    const endpoint = $('bp-endpoint').value.trim();
    const token = $('bp-token').value;
    const nets = [...selectedNetworks()].sort().join(',');
    return endpoint !== baseline.endpoint || token !== '' || nets !== baseline.networks;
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
    for (const label of $('bp-networks-grid').querySelectorAll('.bp-net-item')) {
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
          statusTag.textContent = '已勾选 · 模板停用';
        } else {
          statusTag.className = 'bp-tag';
          statusTag.textContent = '模板未启用';
        }
      }
    }
  }

  function syncButtons() {
    const migrated = state ? state.migrated !== false : false;
    const dirty = isDirty();
    $('bp-dirty-notice').hidden = !dirty;

    for (const el of form.querySelectorAll('input')) {
      el.disabled = busy || !migrated;
    }
    $('bp-select-available').disabled = busy || !migrated;
    $('bp-clear-networks').disabled = busy || !migrated;
    $('bp-save').disabled = busy || !migrated;
    $('bp-refresh').disabled = busy;

    const avail = availableTemplateSet(state);
    const savedNetworks = Array.isArray(state?.networks) ? state.networks : [];
    const activeIntersection = savedNetworks.filter(type => avail.has(type));

    const probeBtn = $('bp-probe');
    if (!migrated) {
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
    if (!migrated) enableReason = '请先执行数据库迁移';
    else if (state?.enabled) enableReason = '平台托管当前已处于启用状态';
    else if (!state?.configured) enableReason = '请先保存平台网关地址与 API Token';
    else if (!state?.verified_at) enableReason = '请先点击“探测接口”并通过签名回显探测';
    else if (activeIntersection.length === 0) enableReason = '已保存的开放网络与当前可用收款模板交集为空，请勾选至少 1 个可用模板网络并保存';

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
    const avail = availableTemplateSet(data);
    const checkedSet = new Set(Array.isArray(data?.networks) ? data.networks : []);
    const catalog = mergedCatalog(data);

    for (const item of catalog) {
      const label = node('label', null, 'bp-net-item');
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
      body.append(node('span', item.name, 'bp-net-title'));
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
      grid.append(label);
    }

    const inactiveChecked = Array.from(checkedSet).filter(t => !avail.has(t)).length;
    $('bp-network-summary').textContent = `当前系统可用收款模板 ${avail.size} / ${catalog.length} 个` +
      (inactiveChecked > 0 ? `；注意：有 ${inactiveChecked} 个已勾选网络的收款模板处于停用状态，不会对商户生效。` : '。仅已勾选且模板可用的网络会向商户开放托管。');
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
      const cells = [
        ['时间', item.created_at || '—'],
        ['操作人', item.actor || '—'],
        ['动作', ACTION_LABELS[item.action] || item.action || '—'],
        ['说明', item.detail || '—'],
      ];
      for (const [label, val] of cells) {
        const td = node('td', val);
        td.setAttribute('data-label', label);
        tr.append(td);
      }
      tbody.append(tr);
    }
    table.append(tbody);
    wrap.append(table);
  }

  function renderState(data) {
    state = data || {};
    const migrated = state.migrated !== false;
    $('bp-migration-notice').hidden = migrated;

    const avail = availableTemplateSet(state);
    const savedNetworks = Array.isArray(state.networks) ? state.networks : [];
    const activeOpen = savedNetworks.filter(type => avail.has(type));
    const inactiveOpen = savedNetworks.length - activeOpen.length;

    const badge = $('bp-status-badge');
    if (!migrated) {
      badge.className = 'bp-badge bp-badge--danger';
      badge.textContent = '待迁移';
      $('bp-stat-status').textContent = '未完成数据库迁移';
      $('bp-stat-status-note').textContent = '请先执行 bepusdt-setup.php --apply';
    } else if (state.enabled) {
      badge.className = 'bp-badge bp-badge--enabled';
      badge.textContent = '已启用';
      $('bp-stat-status').textContent = '平台托管运行中';
      $('bp-stat-status-note').textContent = activeOpen.length
        ? `正在向商户开放 ${activeOpen.length} 种稳定币网络`
        : '注意：当前无可用开放模板网络，商户托管不可用';
    } else if (state.configured) {
      badge.className = 'bp-badge bp-badge--paused';
      badge.textContent = '已暂停';
      $('bp-stat-status').textContent = '已配置 · 托管暂停';
      $('bp-stat-status-note').textContent = state.verified_at
        ? '探测已通过，确认开放网络后可启用托管'
        : '需完成接口签名回显探测通过后才能启用';
    } else {
      badge.className = 'bp-badge bp-badge--unconfigured';
      badge.textContent = '未配置';
      $('bp-stat-status').textContent = '尚未配置托管网关';
      $('bp-stat-status-note').textContent = '商户当前仍可使用自有 BEpusdt 网关';
    }

    $('bp-stat-networks').textContent = `${activeOpen.length} 个生效网络`;
    $('bp-stat-networks-note').textContent = inactiveOpen > 0
      ? `已勾选 ${savedNetworks.length} 个（含 ${inactiveOpen} 个模板停用）`
      : `系统可用模板 ${avail.size} 个 · 已勾选 ${savedNetworks.length} 个`;

    $('bp-stat-verified').textContent = state.verified_at || '未探测';
    $('bp-stat-revision').textContent = `配置版本 v${state.revision ?? 1}` + (state.has_token ? ' · Token 已加密保存' : ' · 未保存 Token');

    $('bp-stat-updated').textContent = state.updated_at || '尚无更新';
    $('bp-stat-error').textContent = state.last_error ? `最近异常：${state.last_error}` : '最近无探测或运行异常';

    $('bp-endpoint').value = state.endpoint || '';
    const tokenInput = $('bp-token');
    tokenInput.value = '';
    if (state.has_token) {
      tokenInput.required = false;
      tokenInput.placeholder = '已加密保存，留空保留原 Token';
      $('bp-token-hint').textContent = '当前已加密保存 Token（永不回显）。留空保存将保留原 Token；输入新 Token 保存会自动清除探测状态并暂停托管。';
    } else {
      tokenInput.required = true;
      tokenInput.placeholder = '首次配置必填 8–256 位可见字符';
      $('bp-token-hint').textContent = '首次配置必填 8–256 位可见 ASCII 字符；保存成功后立即清空密码框，绝不回显。';
    }

    renderNetworks(state);
    renderAudit(state.audit);

    baseline = {
      endpoint: (state.endpoint || '').trim(),
      networks: [...savedNetworks].sort().join(','),
    };
    syncButtons();
  }

  async function api(act, fields) {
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
        renderState(result.data);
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
    runTask(async () => {
      showMessage('');
      showCredentialNotice('');
      try {
        const payload = {
          endpoint: $('bp-endpoint').value.trim(),
          token: $('bp-token').value,
          networks: selectedNetworks().join(','),
        };
        const result = await api('save', payload);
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
    runTask(async () => {
      showMessage('');
      try {
        const result = await api('probe', {});
        showCredentialNotice('');
        showMessage(result.msg || '平台网关接口探测通过', 'ok');
      } catch (err) {
        if (!err.hasData) {
          try { await api('get'); } catch (_) {}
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
    runTask(async () => {
      showMessage('');
      try {
        const result = await api('enable', {});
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
    runTask(async () => {
      showMessage('');
      try {
        const result = await api('disable', {});
        showMessage(result.msg || 'BEpusdt 平台托管已停用', 'warn');
      } catch (err) {
        showMessage(err.message, 'danger');
      }
    });
  });

  $('bp-refresh').addEventListener('click', () => load(false));

  load(true);
})();
