(() => {
  'use strict';
  const root = document.getElementById('bepusdt'), $ = id => document.getElementById(id), form = $('bep-form'), dialog = $('bep-dialog');
  if (!root || !form || !dialog) return;

  document.documentElement.classList.add('bep-page');
  if (document.body) document.body.classList.add('bep-page');

  function syncHostHeaderOffset() {
    const appWrap = document.querySelector('.app-header-fixed');
    const appHeader = document.getElementById('header');
    if (!appWrap || !appHeader) return;
    const h = Math.ceil(appHeader.getBoundingClientRect().height || 0);
    appWrap.style.paddingTop = h > 50 ? `${h}px` : '';
  }
  syncHostHeaderOffset();
  window.addEventListener('resize', syncHostHeaderOffset, { passive: true });

  const testDialog = $('bep-test-dialog');
  const testForm = $('bep-test-form');
  const testAmountInput = $('bep-test-amount');

  const KNOWN_NETWORKS = {
    'usdt.trc20': { name: 'USDT / TRON (TRC20)', family: 'tron' },
    'usdt.erc20': { name: 'USDT / Ethereum (ERC20)', family: 'evm' },
    'usdt.bep20': { name: 'USDT / BSC (BEP20)', family: 'evm' },
    'usdt.polygon': { name: 'USDT / Polygon', family: 'evm' },
    'usdt.arbitrum': { name: 'USDT / Arbitrum One', family: 'evm' },
    'usdt.solana': { name: 'USDT / Solana', family: 'solana' },
    'usdc.erc20': { name: 'USDC / Ethereum (ERC20)', family: 'evm' },
    'usdc.bep20': { name: 'USDC / BSC (BEP20)', family: 'evm' },
    'usdc.polygon': { name: 'USDC / Polygon', family: 'evm' },
    'usdc.arbitrum': { name: 'USDC / Arbitrum One', family: 'evm' },
    'usdc.base': { name: 'USDC / Base', family: 'evm' },
    'usdc.solana': { name: 'USDC / Solana', family: 'solana' },
  };

  let tab = 'accounts', page = 1, revision = 0, listRevision = 0, active = false, loaded = false, networks = [], platform = { enabled: false, networks: [] }, editingAccount = null, testingAccount = null, testingSnapshot = null, savingInFlight = false, actionInFlight = false, pendingRefresh = null, lastListPayload = null;

  const platformRadio = $('bep-mode-platform'), selfRadio = $('bep-mode-self');
  const currentMode = () => (platformRadio.checked && !platformRadio.disabled ? 'platform' : 'self');
  const networkName = type => networks.find(n => n.type === type)?.name || platform.networks.find(n => n.type === type)?.name || KNOWN_NETWORKS[type]?.name || type;
  const networkFamily = type => networks.find(n => n.type === type)?.family || platform.networks.find(n => n.type === type)?.family || KNOWN_NETWORKS[type]?.family || '';

  const coinKind = type => (String(type || '').toLowerCase().startsWith('usdc.') ? 'USDC' : 'USDT');
  const chainShortName = type => {
    const full = String(networkName(type) || type || '');
    const stripped = full.replace(/^USD[TC]\s*\/\s*/i, '').trim();
    return stripped || full;
  };
  const formatMiddle = (value, head = 10, tail = 8) => {
    const s = String(value || '');
    if (s.length <= head + tail + 3) return s;
    return `${s.slice(0, head)}…${s.slice(-tail)}`;
  };

  const node = (tag, value, cls) => {
    const n = document.createElement(tag);
    if (value !== null && value !== undefined) n.textContent = value;
    else n.textContent = '—';
    if (cls) n.className = cls;
    return n;
  };

  function message(value, tone = '') {
    const box = $('bep-message');
    if (!box) return;
    if (!value) {
      box.replaceChildren();
      box.className = '';
      box.hidden = true;
      return;
    }
    const isWarn = tone === 'warn' || (!tone && /失败|异常|未确认|待刷新|待核对|超时|拒绝|请勿重复|过期|暂停|超限|变更|关闭/.test(value));
    box.className = isWarn ? 'is-warn' : '';
    const left = node('span', '', 'bep-msg-left');
    left.replaceChildren(node('span', '', 'bep-msg-dot'), node('span', value));
    const closeBtn = node('button', '×', 'bep-msg-close');
    closeBtn.type = 'button';
    closeBtn.setAttribute('aria-label', '关闭提示');
    closeBtn.onclick = () => message('');
    box.replaceChildren(left, closeBtn);
    box.hidden = false;
  }

  function renderKpiCard(el, opts) {
    if (!el) return;
    el.hidden = false;
    el.className = 'bep-kpi-card' + (opts.cardTone ? ' ' + opts.cardTone : '');
    const top = node('div', '', 'bep-kpi-top');
    const pill = node('span', '', 'bep-kpi-pill' + (opts.pillTone ? ' ' + opts.pillTone : ''));
    pill.replaceChildren();
    if (opts.pulse) pill.append(node('i', '', 'bep-pulse'));
    pill.append(document.createTextNode(opts.pillText || '—'));
    top.replaceChildren(node('span', opts.label || '', 'bep-kpi-label'), pill);

    const main = node('div', '', 'bep-kpi-main');
    main.replaceChildren(
      node('strong', opts.valueText || '—', 'bep-kpi-val'),
      node('span', opts.subText || '', 'bep-kpi-sub')
    );

    const children = [top, main];
    if (typeof opts.progress === 'number' && Number.isFinite(opts.progress)) {
      const meter = node('div', '', 'bep-kpi-meter' + (opts.meterTone ? ' ' + opts.meterTone : ''));
      const bar = document.createElement('span');
      bar.style.width = `${Math.max(0, Math.min(100, opts.progress))}%`;
      meter.replaceChildren(bar);
      children.push(meter);
    }
    if (opts.noteText) {
      children.push(node('p', opts.noteText, 'bep-kpi-note'));
    }
    if (opts.srText) {
      children.push(node('span', opts.srText, 'bep-sr-only'));
    }
    el.replaceChildren(...children);
  }

  function renderStatusAlert(text, tone = 'warn') {
    const alertBox = $('bep-status-alert');
    if (!alertBox) return;
    if (!text) {
      alertBox.replaceChildren();
      alertBox.hidden = true;
      return;
    }
    alertBox.className = 'bep-alert-banner' + (tone === 'danger' ? ' is-danger' : '');
    alertBox.replaceChildren(
      node('span', tone === 'danger' ? '!' : '提示', 'bep-alert-icon'),
      node('div', text, 'bep-alert-body')
    );
    alertBox.hidden = false;
  }

  async function copyToClipboard(text, btn) {
    if (!text) return;
    let copied = false;
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      try {
        await navigator.clipboard.writeText(text);
        copied = true;
      } catch (_) {}
    }
    if (!copied) {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', 'readonly');
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      ta.style.pointerEvents = 'none';
      document.body.appendChild(ta);
      ta.select();
      try { copied = document.execCommand('copy'); } catch (_) {}
      ta.remove();
    }
    if (copied && btn) {
      clearTimeout(btn._copyTimer);
      btn.textContent = '已复制';
      btn.classList.add('is-copied');
      btn._copyTimer = setTimeout(() => {
        if (btn.isConnected) {
          btn.textContent = '复制';
          btn.classList.remove('is-copied');
        }
      }, 1600);
    }
  }

  function addressHint() {
    const mode = currentMode();
    const type = form.elements.trade_type.value;
    const family = networkFamily(type);
    const rules = {
      tron: {
        platformPlaceholder: '必填：T 开头 34 位 TRON 收款地址',
        selfPlaceholder: 'T 开头 TRON 地址；留空由自有网关分配',
        platformHelp: 'TRON (TRC20) 地址以 T 开头，精确区分大小写。客户付款仅直收至你指定的钱包，平台绝不代收，失败绝不切换其他钱包。',
        selfHelp: '填写时须为 T 开头 TRON 地址（精确区分大小写）并锁定跨商户归属；留空则由你的自有 BEpusdt 网关钱包池分配。',
      },
      evm: {
        platformPlaceholder: '必填：0x 开头 42 位 EVM 收款地址',
        selfPlaceholder: '0x 开头 42 位 EVM 地址；留空由自有网关分配',
        platformHelp: 'EVM 网络地址为 0x 开头的 42 位十六进制字符，不区分大小写（系统自动标准化为小写）。客户付款仅直收至该指定钱包，平台绝不代收。',
        selfHelp: '填写时须为 0x 开头的 42 位 EVM 地址（自动标准化为小写）并锁定跨商户归属；留空则由你的自有 BEpusdt 网关钱包池分配。',
      },
      solana: {
        platformPlaceholder: '必填：Solana Base58 收款地址',
        selfPlaceholder: 'Solana Base58 地址；留空由自有网关分配',
        platformHelp: 'Solana 地址为 32 字节公钥的 Base58 编码，精确区分大小写。客户付款仅直收至你指定的钱包，平台绝不代收，失败绝不切换其他钱包。',
        selfHelp: '填写时须为 32 字节 Base58 Solana 地址（精确区分大小写）并锁定跨商户归属；留空则由你的自有 BEpusdt 网关钱包池分配。',
      },
    };
    const spec = rules[family];
    if (mode === 'platform') {
      form.elements.address.placeholder = spec ? spec.platformPlaceholder : '必填：填写所选网络的本人收款钱包地址';
      $('bep-address-help').textContent = spec ? spec.platformHelp : '平台托管模式必须填写本人收款地址，款项仅直收至该指定钱包，平台绝不代收。';
    } else {
      form.elements.address.placeholder = spec ? spec.selfPlaceholder : '该网络的收款地址；留空由自有网关分配';
      $('bep-address-help').textContent = spec ? spec.selfHelp : '可填写指定收款地址（锁定跨商户归属），或留空使用自有 BEpusdt 网关钱包池。';
    }
  }

  function syncModeUI() {
    const mode = currentMode();
    $('bep-mode-card-platform').classList.toggle('is-selected', mode === 'platform');
    $('bep-mode-card-platform').classList.toggle('is-disabled', platformRadio.disabled);
    $('bep-mode-card-self').classList.toggle('is-selected', mode === 'self');

    const select = form.elements.trade_type;
    const prevType = editingAccount ? editingAccount.trade_type : select.value;
    const options = mode === 'platform' ? [...platform.networks] : [...networks];
    if (editingAccount && !options.some(n => n.type === editingAccount.trade_type)) {
      options.push({
        type: editingAccount.trade_type,
        name: networkName(editingAccount.trade_type) + '（当前不可新建）',
        family: networkFamily(editingAccount.trade_type),
      });
    }
    select.replaceChildren(...options.map(n => {
      const option = node('option', n.name);
      option.value = n.type;
      return option;
    }));
    select.value = options.some(n => n.type === prevType) ? prevType : (options[0]?.type || '');
    select.disabled = Boolean(editingAccount) || options.length === 0;

    $('bep-network-help').textContent = mode === 'platform'
      ? '仅展示平台当前已探测通过并开放的币种与网络；保存后不可修改组合，需要其他网络请新增账号。'
      : '保存后不能修改组合；需要其他币种或网络时新增账号。同一个自有 BEpusdt 实例可以添加多个组合。';

    const selfFields = $('bep-self-fields');
    if (mode === 'platform') {
      $('bep-name-label').textContent = '账号名称（选填）';
      form.elements.name.required = false;
      form.elements.name.placeholder = '留空默认使用币种与网络名称';

      selfFields.hidden = true;
      form.elements.endpoint.disabled = true;
      form.elements.endpoint.required = false;
      form.elements.endpoint.value = '';
      form.elements.token.disabled = true;
      form.elements.token.required = false;
      form.elements.token.value = '';

      $('bep-address-label').textContent = '本人收款地址（必填）';
      form.elements.address.required = true;
    } else {
      $('bep-name-label').textContent = '账号名称';
      form.elements.name.required = true;
      form.elements.name.placeholder = '例如：我的 USDT 网关';

      selfFields.hidden = false;
      form.elements.endpoint.disabled = false;
      form.elements.endpoint.required = true;
      if (editingAccount && editingAccount.gateway_mode !== 'platform' && !form.elements.endpoint.value) {
        form.elements.endpoint.value = editingAccount.endpoint || '';
      }
      const needNewToken = !editingAccount || editingAccount.gateway_mode === 'platform';
      form.elements.token.disabled = false;
      form.elements.token.required = needNewToken;
      form.elements.token.placeholder = needNewToken
        ? '必填：8–256 位自有网关 API Token（保存后不回显）'
        : '保存后不回显，编辑时留空保留';

      $('bep-address-label').textContent = '所选网络收款地址（可选）';
      form.elements.address.required = false;
    }
    addressHint();
  }

  const isPlainObject = v => Boolean(v) && typeof v === 'object' && !Array.isArray(v);
  const hasNonEmptyMsg = v => typeof v?.msg === 'string' && v.msg.trim().length > 0;
  const isPositiveAccountId = v =>
    (typeof v === 'number' && Number.isSafeInteger(v) && v > 0) ||
    (typeof v === 'string' && /^[1-9]\d*$/.test(v) && Number.isSafeInteger(Number(v)));

  function isValidListPayload(r) {
    if (!isPlainObject(r) || r.code !== 0 || !Array.isArray(r.data) || !isPlainObject(r.subscription)) return false;
    const sub = r.subscription;
    if (!(typeof sub.active === 'boolean' || sub.active === 0 || sub.active === 1)) return false;
    if (sub.limit === undefined || sub.limit === null || sub.limit === '' || !Number.isFinite(Number(sub.limit))) return false;
    if (r.networks !== undefined && !Array.isArray(r.networks)) return false;
    if (r.platform !== undefined && (!isPlainObject(r.platform) || (r.platform.networks !== undefined && !Array.isArray(r.platform.networks)))) {
      return false;
    }
    return r.data.every(item => isPlainObject(item) && isPositiveAccountId(item.id) && typeof item.trade_type === 'string' && item.trade_type.trim().length > 0);
  }

  function isConfirmedAppRejection(status, result) {
    if (!isPlainObject(result) || !hasNonEmptyMsg(result)) return false;
    if (status === 200) return result.code === -1 || result.code === -3;
    if (status === 401) return result.code === -3;
    if (status === 403) return result.code === -1 && /页面验证已过期|CSRF/i.test(result.msg);
    return false;
  }

  function isValidSuccessReceipt(act, result) {
    if (!isPlainObject(result) || result.code !== 0) return false;
    if (result.msg !== undefined && typeof result.msg !== 'string') return false;
    if (act === 'list') return isValidListPayload(result);
    if (act === 'save') return isPositiveAccountId(result.id);
    if (act === 'test') return typeof result.url === 'string' && result.url.trim().length > 0;
    if (act === 'records') return Array.isArray(result.data);
    return hasNonEmptyMsg(result);
  }

  async function api(act, fields) {
    const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 25000);
    try {
      const options = { cache: 'no-store', credentials: 'same-origin', signal: controller.signal };
      if (fields) {
        const body = new URLSearchParams(fields);
        body.set('csrf', root.dataset.csrf);
        Object.assign(options, { method: 'POST', body });
      }
      const response = await fetch('bepusdt_api.php?' + new URLSearchParams({ act, ...(!fields && act === 'records' ? { kind: tab, page } : {}) }), options);
      const status = response.status;
      if (status >= 500) {
        throw new Error(`服务响应异常（HTTP ${status}），回执未确认`);
      }
      if (status !== 200 && status !== 401 && status !== 403) {
        throw new Error(`请求响应未确认（HTTP ${status}）`);
      }
      const contentType = response.headers.get('content-type') || '';
      if (/\btext\/html\b/i.test(contentType)) {
        throw new Error('服务返回非 JSON 响应，回执未确认');
      }
      const rawText = await response.text();
      if (!rawText.trim()) {
        throw new Error('服务返回空响应，回执未确认');
      }
      let result;
      try {
        result = JSON.parse(rawText);
      } catch {
        throw new Error('服务返回非 JSON 响应，回执未确认');
      }
      if (isConfirmedAppRejection(status, result)) {
        const rejected = new Error(result.msg.trim());
        rejected.serverRejected = true;
        throw rejected;
      }
      if (status !== 200) {
        throw new Error(`请求响应未确认（HTTP ${status}）`);
      }
      if (!isPlainObject(result)) {
        throw new Error('服务返回数据格式异常，回执未确认');
      }
      if (result.code !== 0) {
        throw new Error('服务回执缺少有效状态码，结果未确认');
      }
      if (!isValidSuccessReceipt(act, result)) {
        throw new Error(
          act === 'save'
            ? '保存回执缺少有效账号标识，结果未确认'
            : (act === 'list' ? '账号列表响应格式异常，请重新加载' : '服务回执数据不完整，结果未确认')
        );
      }
      return result;
    } catch (e) {
      if (e?.name === 'AbortError') throw new Error('请求超时，请刷新确认结果后再操作');
      throw e;
    } finally {
      clearTimeout(timer);
    }
  }

  function button(label, run, disabled = false, title = '', variantCls = '') {
    const b = node('button', label, 'bep-btn' + (variantCls ? ' ' + variantCls : ''));
    b.type = 'button';
    b.disabled = disabled;
    if (title) b.title = title;
    b.onclick = async () => {
      if (b.disabled || savingInFlight || actionInFlight || pendingRefresh) return;
      b.disabled = true;
      try {
        await run();
      } catch (e) {
        if (!e?.messageHandled) message(e.message);
      } finally {
        if (b.isConnected && !b.dataset.locked && !savingInFlight && !actionInFlight && !pendingRefresh) {
          b.disabled = disabled;
        }
      }
    };
    return b;
  }

  function isAccountPlatformReady(acct, availNetworks, platObj) {
    if (!isPlainObject(acct)) return false;
    if (acct.gateway_mode !== 'platform') return true;
    const type = String(acct.trade_type || '');
    const templateOk = Array.isArray(availNetworks) && availNetworks.some(n => isPlainObject(n) && n.type === type);
    if (!templateOk || !Boolean(acct.platform_ready)) return false;
    if (isPlainObject(platObj)) {
      if (!Boolean(platObj.enabled)) return false;
      if (Array.isArray(platObj.networks) && !platObj.networks.some(n => isPlainObject(n) && n.type === type)) {
        return false;
      }
    }
    return true;
  }

  function buildTestingSnapshot(account, rev) {
    const mode = account.gateway_mode === 'platform' ? 'platform' : 'self';
    return {
      listRevision: rev,
      id: String(account.id),
      gateway_mode: mode,
      trade_type: String(account.trade_type || ''),
      address: String(account.address || ''),
      endpoint: mode === 'platform' ? '' : String(account.endpoint || ''),
    };
  }

  function canTestAccount(acct, payload) {
    if (!isPlainObject(payload) || !isPlainObject(acct)) {
      return { ok: false, reason: '账号列表状态待确认，测试弹窗已自动关闭，请刷新后重新核对确认。' };
    }
    const plan = isPlainObject(payload.subscription) ? payload.subscription : {};
    const isEligible = plan.eligible !== false;
    const isActive = isEligible && Boolean(plan.active);
    if (!isActive) {
      return { ok: false, reason: '当前收款权益状态已变更，测试弹窗已自动关闭，请核对最新权益状态。' };
    }
    const availNets = Array.isArray(payload.networks) ? payload.networks : [];
    const templateOk = availNets.some(n => isPlainObject(n) && n.type === acct.trade_type);
    if (!templateOk) {
      return { ok: false, reason: '该币种网络或直收模板已关闭，测试弹窗已自动关闭，请重新核对最新状态。' };
    }
    if (acct.gateway_mode === 'platform') {
      if (!isAccountPlatformReady(acct, availNets, payload.platform)) {
        return { ok: false, reason: '平台托管已暂停或该网络已关闭，测试弹窗已自动关闭，请重新核对确认。' };
      }
    } else if (!acct.verified_at) {
      return { ok: false, reason: '自有网关接口待重新校验，测试弹窗已自动关闭，请先完成接口校验。' };
    }
    return { ok: true, account: acct };
  }

  function checkTestingSnapshot(payload, snap) {
    if (!snap || !isPlainObject(payload) || !Array.isArray(payload.data)) {
      return { ok: false, reason: '账号列表状态待刷新，测试弹窗已自动关闭，请重新核对确认后再发起测试。' };
    }
    const latest = payload.data.find(item => isPlainObject(item) && String(item.id) === snap.id);
    if (!latest) {
      return { ok: false, reason: '该收款账号已不存在或已归档，测试弹窗已自动关闭，请重新核对列表。' };
    }
    const latestMode = latest.gateway_mode === 'platform' ? 'platform' : 'self';
    const latestType = String(latest.trade_type || '');
    const latestAddr = String(latest.address || '');
    const latestEndpoint = latestMode === 'platform' ? '' : String(latest.endpoint || '');
    if (
      latestMode !== snap.gateway_mode ||
      latestType !== snap.trade_type ||
      latestAddr !== snap.address ||
      latestEndpoint !== snap.endpoint
    ) {
      return { ok: false, reason: '该账号的收款地址或网关配置已变更，测试弹窗已自动关闭，请重新核对确认后再发起测试。' };
    }
    return canTestAccount(latest, payload);
  }

  function closeStaleTestDialog(reason = '') {
    if (!testDialog || (!testDialog.open && !testingSnapshot && !testingAccount)) return false;
    if (testDialog.open) {
      testDialog.close();
    } else {
      testingAccount = null;
      testingSnapshot = null;
    }
    if (reason) message(reason, 'warn');
    return true;
  }

  function syncTestPresetVisuals() {
    if (!testForm || !testAmountInput) return;
    const raw = testAmountInput.value.trim();
    const num = Number(raw);
    for (const chip of testForm.querySelectorAll('[data-test-amount]')) {
      const targetNum = Number(chip.dataset.testAmount);
      chip.classList.toggle('is-active', raw !== '' && Number.isFinite(num) && Math.abs(num - targetNum) < 0.0001);
    }
  }

  function openTestDialog(account) {
    if (!account || savingInFlight || actionInFlight || pendingRefresh) return;
    if (!testDialog || !testForm || !testAmountInput) return;
    const snap = buildTestingSnapshot(account, listRevision);
    const check = checkTestingSnapshot(lastListPayload, snap);
    if (!check.ok) {
      closeStaleTestDialog(check.reason);
      return;
    }
    const freshAccount = check.account || account;
    testingAccount = freshAccount;
    testingSnapshot = snap;
    testForm.reset();
    $('bep-test-error').textContent = '';

    const isPlatform = freshAccount.gateway_mode === 'platform';
    const coin = coinKind(freshAccount.trade_type);
    const targetBox = $('bep-test-target');
    const head = node('div', '', 'bep-test-acct-head');
    head.append(node('span', freshAccount.name || networkName(freshAccount.trade_type), 'bep-test-acct-name'));

    const tags = node('div', '', 'bep-card-tags');
    tags.append(
      node('span', networkName(freshAccount.trade_type), 'bep-mini-tag ' + (coin === 'USDC' ? 'is-chain-usdc' : 'is-chain-usdt')),
      node('span', isPlatform ? '平台托管' : '自有网关', 'bep-mini-tag ' + (isPlatform ? 'is-platform' : 'is-self'))
    );
    head.append(tags);

    const addrLine = node(
      'div',
      freshAccount.address ? `收款钱包：${freshAccount.address}` : '收款钱包：由自有网关钱包池自动分配',
      'bep-test-acct-addr'
    );
    targetBox.replaceChildren(head, addrLine);

    testAmountInput.disabled = false;
    testAmountInput.value = '1.00';
    syncTestPresetVisuals();
    $('bep-test-submit').disabled = false;
    testDialog.showModal();
  }

  function edit(account = null) {
    if (savingInFlight || actionInFlight || pendingRefresh) return;
    editingAccount = account;
    form.reset();
    $('bep-form-error').textContent = '';
    form.elements.id.value = account ? account.id : 0;
    form.elements.name.value = account ? (account.name || '') : '';
    form.elements.endpoint.value = account && account.gateway_mode !== 'platform' ? (account.endpoint || '') : '';
    form.elements.token.value = '';
    form.elements.address.value = account ? (account.address || '') : '';
    form.elements.timeout.value = account ? (account.timeout ?? 1200) : 1200;

    const platformOpen = Boolean(platform.enabled && platform.networks.length > 0);
    const tag = $('bep-mode-platform-tag'), desc = $('bep-mode-platform-desc'), modeNotice = $('bep-mode-notice');

    if (!account) {
      if (platformOpen) {
        platformRadio.disabled = false;
        platformRadio.checked = true;
        tag.textContent = '推荐';
        tag.className = 'bep-mode-tag';
        desc.textContent = `免搭服务器与 Token，仅选开放网络（已开放 ${platform.networks.length} 种）并填写本人收款地址`;
        modeNotice.hidden = true;
      } else {
        platformRadio.disabled = true;
        selfRadio.checked = true;
        tag.textContent = '未开放';
        tag.className = 'bep-mode-tag is-off';
        desc.textContent = '平台统一托管网关当前未开放或已暂停，请使用自有 BEpusdt 网关';
        modeNotice.textContent = '平台托管当前不可用，已自动选中「自有 BEpusdt 网关」。';
        modeNotice.hidden = false;
      }
      $('bep-edit-notice').hidden = true;
    } else {
      const acctIsPlatform = account.gateway_mode === 'platform';
      const netInPlatform = platformOpen && platform.networks.some(n => n.type === account.trade_type);
      if (netInPlatform) {
        platformRadio.disabled = false;
        (acctIsPlatform ? platformRadio : selfRadio).checked = true;
        tag.textContent = '推荐';
        tag.className = 'bep-mode-tag';
        desc.textContent = '免搭服务器与 Token，仅填写本人收款地址，款项直达该钱包';
        modeNotice.hidden = true;
      } else {
        platformRadio.disabled = true;
        selfRadio.checked = true;
        tag.textContent = '当前不可用';
        tag.className = 'bep-mode-tag is-off';
        desc.textContent = '该币种网络当前未开放平台托管或平台托管已暂停';
        if (acctIsPlatform) {
          modeNotice.textContent = '该账号所属网络的平台托管当前已暂停或关闭；你可切换为「自有 BEpusdt 网关」填写自有网关地址与 Token，重新校验并测试后继续使用。';
          modeNotice.hidden = false;
        } else {
          modeNotice.hidden = true;
        }
      }
      $('bep-edit-notice').textContent = '修改地址、接入模式、网关凭据或付款窗口保存后，配置版本将递增并清空原有验收状态，须重新测试到账后才能启用。';
      $('bep-edit-notice').hidden = false;
    }

    if (account) {
      const preOpt = node('option', networkName(account.trade_type));
      preOpt.value = account.trade_type;
      form.elements.trade_type.replaceChildren(preOpt);
      form.elements.trade_type.value = account.trade_type;
    }
    syncModeUI();
    form.querySelector('[type=submit]').disabled = false;
    $('bep-title').textContent = account ? '编辑收款账号' : '添加收款账号';
    dialog.showModal();
  }

  function lockPageButtons(addTitle) {
    $('bep-add').disabled = true;
    $('bep-add').title = addTitle;
    for (const btn of $('bep-accounts').querySelectorAll('button:not([data-no-lock])')) {
      btn.disabled = true;
      btn.dataset.locked = '1';
    }
  }

  function lockPageForSaving() {
    closeStaleTestDialog('正在保存网关配置，原测试弹窗已自动关闭，请待同步完成后重新确认。');
    lockPageButtons('正在保存网关配置，请等待保存结果返回后再操作');
  }

  function lockPageForAction() {
    closeStaleTestDialog();
    lockPageButtons('正在执行账号操作，请等待服务端回执与列表同步完成后再操作');
  }

  function beginPendingRefreshUI(ctx) {
    closeStaleTestDialog('账号列表正在同步最新状态，原测试弹窗已自动关闭，请待同步完成后重新核对。');
    const stateCtx = ctx || pendingRefresh || { kind: 'save' };
    renderPendingRefreshHeader(false, stateCtx.kind);
    const existingRetry = $('bep-retry-list');
    if (existingRetry) existingRetry.disabled = true;
    if (stateCtx.kind === 'action' && $('bep-accounts').querySelector('.collection-card')) {
      markExistingCardsStale(stateCtx, false);
    } else {
      for (const btn of $('bep-accounts').querySelectorAll('button:not([data-no-lock])')) {
        btn.disabled = true;
        btn.dataset.locked = '1';
      }
    }
    if (stateCtx.kind === 'save-uncertain') {
      const recoveryBox = $('bep-accounts').querySelector('.bep-refresh-recovery');
      if (recoveryBox) {
        const h2 = recoveryBox.querySelector('h2');
        const p = recoveryBox.querySelector('p');
        if (h2) h2.textContent = '正在核对保存结果，请稍候…';
        if (p) {
          p.textContent = '正在仅通过只读请求读取最新账号列表核对保存结果（服务端保存结果未确认），请勿重复点击添加或再次提交…';
        }
      }
      message('正在核对保存结果（保存请求未收到明确回执，结果未确认），请稍候，请勿重复添加…', 'warn');
    }
  }

  async function refreshAfterAction(ctx) {
    actionInFlight = false;
    ++listRevision;
    pendingRefresh = ctx;
    beginPendingRefreshUI(ctx);
    try {
      await accounts();
    } catch (listErr) {
      if (pendingRefresh === ctx) {
        ctx.hadFailure = true;
        renderPendingRefreshFailure(ctx, listErr);
      }
    }
  }

  async function action(a, act, prompt) {
    if (savingInFlight || actionInFlight || pendingRefresh) return;
    if (prompt && !window.confirm(prompt)) return;
    actionInFlight = true;
    ++listRevision;
    lockPageForAction();
    message('');
    let r;
    try {
      r = await api(act, { id: a.id });
    } catch (actionErr) {
      await refreshAfterAction({
        kind: 'action',
        act,
        accountId: a.id,
        actionSucceeded: false,
        hadFailure: false,
        summaryMsg: actionErr.message || '操作未通过',
      });
      actionErr.messageHandled = true;
      throw actionErr;
    }
    await refreshAfterAction({
      kind: 'action',
      act,
      accountId: a.id,
      actionSucceeded: true,
      hadFailure: false,
      summaryMsg: r.msg || '操作已提交',
    });
  }

  function renderPendingRefreshHeader(isFailure = false, kind = 'save') {
    const isAction = kind === 'action';
    const isUncertain = kind === 'save-uncertain';
    const isInFlight = kind === 'save-inflight';
    $('bep-add').disabled = true;
    $('bep-add').title = isFailure
      ? (isAction
        ? '账号状态待刷新，请先点击“重新加载账号列表”同步最新状态'
        : (isUncertain
          ? '保存结果待核对，请先点击“重新加载账号列表”确认是否已保存，请勿重复添加'
          : '配置保存状态待同步，请先重新加载账号列表确认最新名额与状态，请勿重复添加'))
      : (isInFlight
        ? '正在提交网关配置，请等待服务端返回结果，请勿重复添加'
        : (isUncertain
          ? '正在核对保存结果与名额用量，结果未确认，请稍候（请勿重复添加）'
          : '正在刷新账号列表与名额用量，请稍候'));

    let planFullText;
    if (isFailure) {
      planFullText = isAction
        ? '账号状态与名额用量待刷新：最新校验、启用与默认收款状态读取失败，请点击下方“重新加载账号列表”同步最新状态后再继续操作。'
        : (isUncertain
          ? '保存结果待核对 · 名额用量待刷新：保存请求未收到明确回执，结果未确认，请点击下方“重新加载账号列表”核对是否已保存（请勿重复添加）。'
          : '配置已保存 · 名额用量待刷新：最新已保存与已启用账号计数尚未同步，请点击下方“重新加载账号列表”刷新确认后再继续操作（请勿重复添加）。');
    } else {
      planFullText = isInFlight
        ? '正在保存配置 · 名额用量待刷新：正在同步最新已保存与已启用账号计数，请稍候（请勿重复添加）…'
        : (isAction
          ? '账号状态与名额用量待刷新：正在同步最新校验、启用与默认收款状态，请稍候…'
          : (isUncertain
            ? '正在核对保存结果 · 名额用量待刷新：正在读取最新账号列表确认是否已保存（结果未确认，请勿重复添加）…'
            : '配置已保存 · 名额用量待刷新：正在同步最新已保存与已启用账号计数，请稍候（请勿重复添加）…'));
    }

    renderKpiCard($('bep-plan'), {
      label: '权益与名额',
      pillText: isFailure ? '待刷新' : '同步中',
      pillTone: 'is-warn',
      valueText: isUncertain ? '保存结果待核对' : '名额用量待刷新',
      subText: isFailure ? '请点击下方重新加载列表' : '正在同步最新计数…',
      cardTone: 'is-warn',
      srText: planFullText,
    });

    const platformOpen = Boolean(platform.enabled && platform.networks.length > 0);
    let bannerFullText;
    if (isFailure) {
      const actionHint = isAction
        ? '最新网关校验、启用及默认路由状态尚未同步，新增与依赖校验的操作已暂时锁定；请点击下方“重新加载账号列表”恢复最新列表。'
        : (isUncertain
          ? '刚提交的网关配置保存结果待核对（结果未确认），新增入口已暂时锁定；请点击下方“重新加载账号列表”核对最新列表与名额，切勿重复提交。'
          : '刚保存的网关配置已写入服务端，新增入口已暂时锁定；请点击下方“重新加载账号列表”恢复最新列表与名额，切勿重复提交。');
      bannerFullText = platformOpen
        ? `平台托管网关已开放（支持 ${platform.networks.length} 种币种与网络）：${actionHint}`
        : `平台统一托管网关当前未开放或已暂停：${actionHint}`;
    } else {
      const syncHint = isInFlight
        ? '正在提交网关配置并同步列表，新增入口已暂时锁定，请稍候…'
        : (isAction
          ? '正在同步最新账号列表与路由状态，操作入口已暂时锁定，请稍候…'
          : (isUncertain
            ? '正在核对保存结果并读取最新账号列表（结果未确认），新增入口已暂时锁定，请稍候…'
            : '刚保存的网关配置正在同步列表，新增入口已暂时锁定，请稍候…'));
      bannerFullText = platformOpen
        ? `平台托管网关已开放（支持 ${platform.networks.length} 种币种与网络）：${syncHint}`
        : `平台统一托管网关当前未开放或已暂停：${syncHint}`;
    }

    renderKpiCard($('bep-platform-banner'), {
      label: '平台托管网关',
      pillText: '入口已锁定',
      pillTone: 'is-warn',
      valueText: platformOpen ? `${platform.networks.length} 链开放` : '暂未开放',
      subText: isFailure ? '状态待重新加载确认' : '等待列表同步完成…',
      cardTone: 'is-warn',
      srText: bannerFullText,
    });

    renderKpiCard($('bep-route-summary'), {
      label: '默认收款路由',
      pillText: isFailure ? '待恢复' : '同步中',
      pillTone: 'is-warn',
      valueText: '路由状态待确认',
      subText: '请勿重复点击添加或提交',
      cardTone: 'is-warn',
    });

    renderStatusAlert(planFullText, 'warn');
  }

  function markExistingCardsStale(ctx, isFailure = true) {
    const cleanSummary = String(ctx?.summaryMsg || '操作已返回').replace(/[。；]+$/, '');
    for (const card of $('bep-accounts').querySelectorAll('.collection-card')) {
      card.classList.remove('is-default-card');
      card.classList.add('is-stale');
      for (const defTag of card.querySelectorAll('.bep-mini-tag.is-default')) {
        defTag.classList.remove('is-default');
        defTag.classList.add('is-stale-tag');
        defTag.textContent = '默认状态待确认';
      }
      const badge = card.querySelector('.collection-badge');
      if (badge) {
        badge.className = 'collection-badge error';
        badge.textContent = '状态待刷新';
      }
      const statusDd = card.querySelector('[data-meta="status"]');
      if (statusDd) {
        statusDd.className = 'is-status-warn';
        statusDd.textContent = isFailure
          ? '状态待刷新（请重新加载账号列表确认最新校验与收款状态）'
          : '状态待刷新（正在同步最新校验与收款状态…）';
      }
      const verifyDd = card.querySelector('[data-meta="verify"]');
      if (verifyDd) {
        verifyDd.textContent = '状态待刷新';
      }
      for (const oldStale of card.querySelectorAll('[data-stale-alert]')) oldStale.remove();
      const alertNode = node(
        'p',
        isFailure
          ? `操作回执（${cleanSummary}）后读取最新列表失败：当前卡片校验与默认收款状态待刷新，请点击上方「重新加载账号列表」同步最新状态后再操作。`
          : `操作回执（${cleanSummary}）已返回，正在同步最新账号列表：当前卡片校验与默认收款状态待刷新，相关操作已暂时锁定，请稍候…`,
        'bep-card-alert'
      );
      alertNode.dataset.staleAlert = '1';
      const actionsBox = card.querySelector('.collection-actions');
      if (actionsBox) card.insertBefore(alertNode, actionsBox);
      else card.append(alertNode);
      for (const btn of card.querySelectorAll('button:not([data-no-lock])')) {
        btn.disabled = true;
        btn.dataset.locked = '1';
        btn.title = isFailure
          ? '卡片状态待刷新，请先点击“重新加载账号列表”同步最新状态'
          : '正在同步最新账号状态，请稍候';
      }
    }
  }

  function renderPendingRefreshFailure(ctx, err) {
    closeStaleTestDialog();
    const stateCtx = ctx || { kind: 'save', summaryMsg: '配置已保存', actionSucceeded: true, hadFailure: true };
    stateCtx.hadFailure = true;
    pendingRefresh = stateCtx;
    $('bep-form-error').textContent = '';
    renderPendingRefreshHeader(true, stateCtx.kind);
    const reason = err?.message ? `（${err.message}）` : '';

    let headingText;
    let bodyText;
    if (stateCtx.kind === 'action') {
      const cleanSummary = String(stateCtx.summaryMsg || '操作未通过').replace(/[。；]+$/, '');
      headingText = '账号状态待刷新，列表读取失败';
      bodyText =
        `${cleanSummary}。随后读取最新账号列表失败` +
        (err?.message ? `（${err.message}）` : '') +
        '，服务端校验、启用或默认路由状态可能已变更。旧卡片已标记为待刷新并锁定操作，请点击下方按钮仅重新读取最新账号列表。';
      message(`${cleanSummary}；且账号列表刷新失败${reason}。旧卡片已标为待刷新，请点击“重新加载账号列表”同步最新状态。`, 'warn');
    } else if (stateCtx.kind === 'save-uncertain') {
      if (stateCtx.retryAttempted) {
        headingText = '保存结果待核对，列表核对读取失败';
        bodyText =
          '此前保存请求未收到明确回执，服务端保存结果仍未确认' +
          (err?.message ? `；本次读取最新账号列表失败（${err.message}）` : '') +
          '。请勿重复点击添加或再次提交，点击下方按钮仅重新读取最新账号列表继续核对。';
        message(`保存结果仍未确认，且读取账号列表失败${reason}；请勿重复添加，点击“重新加载账号列表”继续核对是否已保存。`, 'warn');
      } else {
        headingText = '保存结果待核对，账号列表刷新待执行';
        bodyText =
          '保存请求未收到明确回执' +
          (err?.message ? `（${err.message}）` : '') +
          '，服务端保存结果未确认。请勿重复点击添加或再次提交，点击下方按钮仅重新读取最新账号列表核对结果。';
        message(`保存请求未收到明确回执${reason}，结果未确认，请勿重复添加；请点击“重新加载账号列表”核对是否已保存。`, 'warn');
      }
    } else {
      const confirmedMsg = String(stateCtx.summaryMsg || '配置已保存').replace(/[。；]+$/, '');
      headingText = '配置已保存，账号列表刷新失败';
      bodyText =
        `服务端已完成保存（${confirmedMsg}），请勿再次点击添加或重复提交。` +
        (err?.message ? `列表刷新失败原因：${err.message}。` : '') +
        '点击下方按钮仅重新读取最新账号列表，恢复后可直接校验接口或发起测试收款。';
      message(`${confirmedMsg}；但账号列表刷新失败${reason}。配置已保存成功，请勿重复添加，点击“重新加载账号列表”即可恢复并继续操作。`, 'warn');
    }

    const box = node('div', '', 'collection-empty bep-refresh-recovery');
    box.replaceChildren(node('h2', headingText), node('p', bodyText));
    const retryBtn = node('button', '重新加载账号列表', 'bep-btn bep-btn-primary');
    retryBtn.type = 'button';
    retryBtn.id = 'bep-retry-list';
    retryBtn.onclick = async () => {
      retryBtn.disabled = true;
      const savedCtx = pendingRefresh;
      if (savedCtx) savedCtx.retryAttempted = true;
      beginPendingRefreshUI(savedCtx);
      try {
        await accounts();
      } catch (retryErr) {
        if (pendingRefresh === savedCtx) {
          renderPendingRefreshFailure(savedCtx, retryErr);
        }
      }
    };
    box.append(retryBtn);

    if (stateCtx.kind === 'action' && $('bep-accounts').querySelector('.collection-card')) {
      for (const oldBox of $('bep-accounts').querySelectorAll('.bep-refresh-recovery')) oldBox.remove();
      $('bep-accounts').prepend(box);
      markExistingCardsStale(stateCtx, true);
    } else {
      $('bep-accounts').replaceChildren(box);
    }

    if (tab !== 'accounts') {
      tab = 'accounts';
      root.querySelectorAll('[data-bep-tab]').forEach(b => b.classList.toggle('selected', b.dataset.bepTab === 'accounts'));
      $('bep-accounts').hidden = false;
      $('bep-record-view').hidden = true;
    }
  }

  function loadError(e) {
    closeStaleTestDialog();
    if (pendingRefresh) {
      pendingRefresh.hadFailure = true;
      renderPendingRefreshFailure(pendingRefresh, e);
      return;
    }
    message(e.message, 'warn');
    if (!loaded) {
      const failText = '权益与名额读取失败，请重试；恢复前不能新增收款账号。';
      renderKpiCard($('bep-plan'), {
        label: '权益与名额',
        pillText: '读取失败',
        pillTone: 'is-danger',
        valueText: '暂不可用',
        subText: '恢复前不可新增账号',
        cardTone: 'is-danger',
        srText: failText,
      });
      renderStatusAlert(failText, 'danger');
      const emptyBox = node('div', '', 'collection-empty');
      emptyBox.replaceChildren(
        node('p', '收款账号列表读取失败，请点击下方按钮重试。'),
        button('重新加载', () => accounts().catch(loadError), false, '', 'bep-btn-primary')
      );
      $('bep-accounts').replaceChildren(emptyBox);
    }
  }

  function renderListPayload(r) {
    if (!isValidListPayload(r)) {
      throw new Error('账号列表响应格式异常，请重新加载');
    }
    lastListPayload = r;
    const plan = r.subscription || {};
    const recoveredCtx = pendingRefresh;
    pendingRefresh = null;
    const freeLimit = Math.max(0, Number(plan.free_limit) || 0);
    const headerDesc = $('bep-header-desc');
    if (headerDesc) {
      headerDesc.textContent = '支持平台托管（免搭网关）与自有 BEpusdt 双模式，资金直达本人钱包。' +
        (freeLimit > 0 ? '免费名额不占其他通道配额。' : '');
    }
    const eligible = plan.eligible !== false;
    const ineligibleReason = (typeof plan.ineligible_reason === 'string' && plan.ineligible_reason.trim())
      ? plan.ineligible_reason.trim()
      : '当前账号暂不满足收款条件';
    const planActive = plan.plan_active !== undefined ? Boolean(plan.plan_active) : Boolean(plan.active);
    const planRawLimit = plan.plan_limit !== undefined ? Math.max(0, Number(plan.plan_limit) || 0) : Math.max(0, Number(plan.limit) || 0);
    const planSelfService = plan.plan_self_service !== undefined ? Boolean(plan.plan_self_service) : Boolean(plan.self_service);

    active = eligible && Boolean(plan.active);
    loaded = true;
    networks = Array.isArray(r.networks) ? r.networks : [];
    platform = r.platform && typeof r.platform === 'object'
      ? { enabled: Boolean(r.platform.enabled), networks: Array.isArray(r.platform.networks) ? r.platform.networks : [] }
      : { enabled: false, networks: [] };

    const list = Array.isArray(r.data) ? r.data : [];
    if ($('bep-tab-count')) $('bep-tab-count').textContent = String(list.length);

    const selfService = Boolean(plan.self_service);
    const planLimit = Math.max(0, Number(plan.limit) || 0);
    const bepEnabledCount = list.filter(item => Boolean(Number(item.status))).length;
    const bepSaved = (plan.bepusdt_used !== undefined && Number.isFinite(Number(plan.bepusdt_used)))
      ? Math.max(0, Number(plan.bepusdt_used))
      : list.length;
    const bepEnabled = (plan.bepusdt_enabled_used !== undefined && Number.isFinite(Number(plan.bepusdt_enabled_used)))
      ? Math.max(bepEnabledCount, Number(plan.bepusdt_enabled_used))
      : bepEnabledCount;
    const hasExplicitSaveLimit = plan.bepusdt_used !== undefined && plan.save_limit !== undefined && Number.isFinite(Number(plan.save_limit));
    const hasExplicitEnableLimit = plan.bepusdt_enabled_used !== undefined && plan.enable_limit !== undefined && Number.isFinite(Number(plan.enable_limit));
    const saveLimit = hasExplicitSaveLimit ? Math.max(0, Number(plan.save_limit)) : planLimit;
    const enableLimit = hasExplicitEnableLimit ? Math.max(0, Number(plan.enable_limit)) : planLimit;

    const hasTotalSaved = plan.used !== undefined && plan.used !== null && Number.isFinite(Number(plan.used));
    const totalSaved = hasTotalSaved ? Math.max(0, Number(plan.used)) : list.length;
    const hasServerEnabledUsed = plan.enabled_used !== undefined && plan.enabled_used !== null && Number.isFinite(Number(plan.enabled_used));
    const serverEnabledCount = hasServerEnabledUsed ? Math.max(0, Number(plan.enabled_used)) : null;

    let knownEnabledCount = null;
    let overEnabledLimit = false;
    let sharedQuotaUncertain = false;
    let otherSavedCount = 0;

    if (freeLimit > 0) {
      knownEnabledCount = bepEnabled;
      overEnabledLimit = active && bepEnabled > enableLimit;
    } else if (!selfService) {
      knownEnabledCount = hasServerEnabledUsed ? Math.max(bepEnabledCount, serverEnabledCount) : bepEnabledCount;
      overEnabledLimit = hasExplicitEnableLimit
        ? (active && bepEnabled > enableLimit)
        : (planLimit > 0 && knownEnabledCount > planLimit);
    } else if (hasServerEnabledUsed) {
      knownEnabledCount = Math.max(bepEnabledCount, serverEnabledCount);
      overEnabledLimit = hasExplicitEnableLimit
        ? (active && bepEnabled > enableLimit)
        : (planLimit > 0 && knownEnabledCount > planLimit);
    } else {
      const validSaved = hasTotalSaved && totalSaved >= list.length;
      otherSavedCount = validSaved ? (totalSaved - list.length) : 0;
      const minSharedEnabled = bepEnabledCount;
      const maxSharedEnabled = validSaved ? (bepEnabledCount + otherSavedCount) : Infinity;
      if (planLimit > 0 && minSharedEnabled > planLimit) {
        overEnabledLimit = true;
      } else if (planLimit > 0 && maxSharedEnabled > planLimit) {
        sharedQuotaUncertain = true;
      } else if (validSaved && otherSavedCount === 0) {
        knownEnabledCount = bepEnabledCount;
      }
    }

    const minPossibleEnabled = knownEnabledCount !== null ? knownEnabledCount : bepEnabledCount;
    const atEnableQuota = hasExplicitEnableLimit
      ? (!active || bepEnabled >= enableLimit)
      : (planLimit > 0 && minPossibleEnabled >= planLimit);
    const shownSavedCount = hasExplicitSaveLimit ? bepSaved : totalSaved;
    const shownSaveLimit = hasExplicitSaveLimit ? saveLimit : planLimit;
    const atSaveQuota = hasExplicitSaveLimit
      ? (bepSaved >= saveLimit)
      : ((Number(plan.used) || 0) >= planLimit);

    const platformOpen = platform.enabled && platform.networks.length > 0;
    const noNetworkNote = !networks.length ? ' 尚未开放币种与网络，请联系管理员更新收款模板。' : '';

    // Build complete semantic plan text & compact KPI display
    let planFullText = '';
    let planPillText = '';
    let planPillTone = 'is-ok';
    let planValText = '';
    let planSubText = '';
    let planNoteText = '';
    let planProgress = 0;
    let planMeterTone = '';
    let planCardTone = '';

    if (!eligible) {
      planFullText = freeLimit > 0
        ? `当前账号暂不可配置稳定币收款：${ineligibleReason}。站点已为合格商户提供 ${freeLimit} 个免费稳定币账号名额（无需购买套餐）；完成审核或实名要求后即可使用，当前仍可查看历史记录、停用、取消默认或归档已有账号。`
        : `当前账号暂不可配置稳定币收款：${ineligibleReason}。请先完成账户审核或实名要求；当前仍可查看历史记录、停用、取消默认或归档已有账号。`;
      planPillText = '资格待完成';
      planPillTone = 'is-warn';
      planValText = ineligibleReason;
      planSubText = freeLimit > 0 ? `合格后享 ${freeLimit} 个免费名额` : '完成后可配置收款';
      planProgress = 0;
      planCardTone = 'is-warn';
    } else if (freeLimit > 0) {
      let freeHeader;
      if (!planActive) {
        freeHeader = `站点稳定币免费权益已开启（${plan.name || '默认套餐'}${plan.endtime ? ' · 原付费套餐已到期，不影响稳定币免费收款' : ' · 无需购买套餐'}） · 独立免费名额 ${freeLimit} 个（平台托管与自有网关共用） · 当前已启用 ${bepEnabled} / ${enableLimit}，已保存 ${bepSaved} / ${saveLimit} 个。`;
      } else if (planRawLimit > freeLimit) {
        freeHeader = `站点免费名额 ${freeLimit} 个 + 当前套餐「${plan.name}」（有效期 ${plan.endtime || '永久'}） · 当前已启用 ${bepEnabled} / 可启用上限 ${enableLimit}，已保存 ${bepSaved} / 可保存上限 ${saveLimit} 个。`;
      } else {
        freeHeader = `站点稳定币免费权益已开启（当前套餐：${plan.name} · 有效期 ${plan.endtime || '永久'}） · 独立免费名额 ${freeLimit} 个（平台托管与自有网关共用） · 当前已启用 ${bepEnabled} / ${enableLimit}，已保存 ${bepSaved} / ${saveLimit} 个。`;
      }
      const isHybridSharedPlan = Boolean(planActive && planRawLimit > freeLimit && planSelfService);
      const freeNote = isHybridSharedPlan
        ? ` 前 ${freeLimit} 个免费账号不占用支付宝、微信等其他付费通道名额（仅超出免费名额的部分计入套餐共享总数），更高套餐上限完整保留；请先测试到账再启用收款。`
        : ' 免费账号不占用支付宝、微信等其他付费通道名额；请先完成测试到账再启用并设为默认收款。';
      const freeOverNote = overEnabledLimit
        ? ` 当前已启用账号数超出可用上限（${bepEnabled} / ${enableLimit}），超限，暂停收款；请停用多余账号至不超过 ${enableLimit} 个后自动恢复。`
        : '';
      planFullText = freeHeader + freeNote + freeOverNote + noNetworkNote;

      if (isHybridSharedPlan) {
        planNoteText = `前 ${freeLimit} 个免费账号不占支付宝/微信等付费通道名额，仅超出免费名额的部分计入套餐共享总数（套餐上限 ${planRawLimit} 个）。`;
      } else if (planActive && planRawLimit > freeLimit) {
        planNoteText = `含前 ${freeLimit} 个站点免费名额，套餐更高上限（${planRawLimit} 个）完整保留。`;
      } else if (planActive && planSelfService) {
        planNoteText = `独立享有 ${freeLimit} 个免费名额，不占用支付宝/微信等套餐共享通道名额。`;
      }

      planPillText = overEnabledLimit ? '超限暂停' : (planActive && planRawLimit > freeLimit ? `免费 ${freeLimit} + 套餐` : `免费名额 ${freeLimit}`);
      planPillTone = overEnabledLimit ? 'is-danger' : 'is-ok';
      planValText = `已启用 ${bepEnabled} / ${enableLimit}`;
      planSubText = `已保存 ${bepSaved} / ${saveLimit}`;
      planProgress = enableLimit > 0 ? Math.round((bepEnabled / enableLimit) * 100) : 0;
      planMeterTone = overEnabledLimit ? 'is-danger' : (bepEnabled > 0 ? 'is-ok' : '');
      planCardTone = overEnabledLimit ? 'is-danger' : '';
    } else {
      let quotaSummary;
      if (!selfService) {
        quotaSummary = `已启用 ${knownEnabledCount} / 限额 ${planLimit}（已保存 ${totalSaved} 个账号）。`;
      } else if (knownEnabledCount !== null) {
        quotaSummary = `自助账号共享已启用 ${knownEnabledCount} / 限额 ${planLimit}（本页已启用 ${bepEnabledCount} 个，合计已保存 ${totalSaved} 个）。`;
      } else {
        quotaSummary = `本页已启用 ${bepEnabledCount} 个，全部自助账号合计已保存 ${totalSaved} / 共享限额 ${planLimit} 个。`;
      }
      let quotaNotice = '';
      if (active && overEnabledLimit) {
        const overDesc = knownEnabledCount !== null ? `${knownEnabledCount} / ${planLimit}` : `本页已启用 ${bepEnabledCount} 个，共享限额 ${planLimit}`;
        quotaNotice = selfService
          ? ` 当前启用账号数超出套餐共享限额（${overDesc}），超限，暂停收款；请停用多余已启用账号（含支付通道与支付宝收款）至合计不超过 ${planLimit} 个后自动恢复。`
          : ` 当前启用账号数超出套餐限额（${overDesc}），超限，暂停收款；请停用多余账号至不超过 ${planLimit} 个后自动恢复。`;
      } else if (active && sharedQuotaUncertain) {
        quotaNotice = otherSavedCount > 0
          ? ` 其他自助通道另有已保存账号（${otherSavedCount} 个），请确认跨通道合计已启用不超过 ${planLimit} 个（超限将暂停收款）。`
          : ` 请确认跨通道合计已启用账号数不超过 ${planLimit} 个（超限将暂停收款）。`;
      }
      planFullText = `${plan.name || '默认套餐'} · ${plan.active ? '使用中' : '未开通或已到期'} · 有效期 ${plan.endtime || '未开通'} · ${quotaSummary}` +
        quotaNotice +
        noNetworkNote +
        (plan.active ? '' : ' 可查看历史记录、停用或归档，请前往“我的套餐”购买或续期。');

      const shownUsed = knownEnabledCount !== null ? knownEnabledCount : bepEnabledCount;
      planPillText = !plan.active ? '未开通/已到期' : (overEnabledLimit ? '超限暂停' : (plan.name || '套餐使用中'));
      planPillTone = !plan.active ? 'is-warn' : (overEnabledLimit ? 'is-danger' : 'is-ok');
      planValText = `已启用 ${shownUsed} / ${planLimit}`;
      planSubText = selfService ? `共享已存 ${totalSaved} / ${planLimit}` : `已保存 ${totalSaved} 个`;
      planProgress = planLimit > 0 ? Math.round((shownUsed / planLimit) * 100) : 0;
      planMeterTone = overEnabledLimit ? 'is-danger' : (plan.active && shownUsed > 0 ? 'is-ok' : '');
      planCardTone = overEnabledLimit ? 'is-danger' : (!plan.active ? 'is-warn' : '');
    }

    renderKpiCard($('bep-plan'), {
      label: '权益与名额',
      pillText: planPillText,
      pillTone: planPillTone,
      valueText: planValText,
      subText: planSubText,
      noteText: planNoteText,
      progress: planProgress,
      meterTone: planMeterTone,
      cardTone: planCardTone,
      srText: planFullText,
    });

    const displayQuotaLimit = freeLimit > 0 ? enableLimit : planLimit;
    const overBannerDesc = knownEnabledCount !== null
      ? `${knownEnabledCount} / ${displayQuotaLimit}`
      : `本页已启用 ${bepEnabledCount} 个 / 限额 ${displayQuotaLimit}`;
    const hasReverifyTestedSelf = list.some(item =>
      item.gateway_mode !== 'platform' &&
      networks.some(n => n.type === item.trade_type) &&
      !item.verified_at &&
      Boolean(item.tested_at)
    );
    const hasEnabledReverifyTestedSelf = list.some(item =>
      item.gateway_mode !== 'platform' &&
      Boolean(Number(item.status)) &&
      networks.some(n => n.type === item.trade_type) &&
      !item.verified_at &&
      Boolean(item.tested_at)
    );
    const hasEnabledClosedSelf = list.some(item =>
      item.gateway_mode !== 'platform' &&
      Boolean(Number(item.status)) &&
      !networks.some(n => n.type === item.trade_type)
    );
    const hasEnabledPausedPlatform = list.some(item =>
      item.gateway_mode === 'platform' &&
      Boolean(Number(item.status)) &&
      !isAccountPlatformReady(item, networks, r.platform)
    );
    const saveQuotaDetail = (freeLimit > 0 && planActive && planSelfService && planRawLimit > freeLimit && saveLimit < planRawLimit)
      ? `（${shownSavedCount} / ${shownSaveLimit}，含站点免费名额 ${freeLimit} 个及套餐剩余共享名额）`
      : `（${shownSavedCount} / ${shownSaveLimit}）`;
    const saveQuotaAlertText = `当前已保存账号数已达上限${saveQuotaDetail}，如需继续新增请先停用并归档闲置账号。`;
    const saveQuotaSuffix = atSaveQuota ? ` 同时${saveQuotaAlertText}` : '';

    let bannerFullText = '';
    if (!eligible) {
      bannerFullText = platformOpen
        ? `站点平台托管网关已开放（支持 ${platform.networks.length} 种币种与网络）：当前账号因「${ineligibleReason}」暂不可新增或启用网关；完成账户审核与实名要求后，即可选用平台托管模式（仅填本人收款地址）或接入自有 HTTPS BEpusdt 网关。`
        : `站点平台统一托管网关当前未开放或已暂停：当前账号因「${ineligibleReason}」暂不可新增或启用网关；完成账户审核与实名要求后，可接入自有 HTTPS BEpusdt 网关独立收款。`;
    } else if (!active) {
      bannerFullText = platformOpen
        ? `站点平台托管网关已开放（支持 ${platform.networks.length} 种币种与网络）：当前套餐未开通或已到期，前往“我的套餐”开通或续期后，即可选用平台托管模式（仅填本人收款地址）或接入自有 HTTPS BEpusdt 网关。`
        : '站点平台统一托管网关当前未开放或已暂停；当前套餐未开通或已到期，前往“我的套餐”开通或续期后可接入自有 HTTPS BEpusdt 网关独立收款。';
    } else if (!networks.length) {
      bannerFullText = '站点或当前用户组尚未开放可用的稳定币网络与直收模板，暂不可新增网关账号；请联系管理员检查收款模板配置。' + saveQuotaSuffix;
    } else if (overEnabledLimit) {
      const hostPrefix = platformOpen
        ? `平台托管网关已开放（支持 ${platform.networks.length} 种币种与网络）：`
        : '平台统一托管网关当前未开放或已暂停：';
      const saveFullNote = atSaveQuota
        ? `当前已保存账号数也已达上限${saveQuotaDetail}，如需继续新增请先停用并归档闲置账号。`
        : '';
      if (hasReverifyTestedSelf) {
        bannerFullText =
          `${hostPrefix}当前稳定币收款已暂停，需同时满足两项条件后恢复：① 已启用账号数超限（${overBannerDesc}），请先停用超额已启用账号至不超过 ${displayQuotaLimit} 个；` +
          `② 待重新校验接口的自有网关账号需点击「校验接口」通过验证（原有测试到账记录仍有效，无需再次转账测试）。${saveFullNote}`;
      } else {
        bannerFullText =
          `${hostPrefix}当前已启用账号数超出可用上限（${overBannerDesc}），稳定币收款已暂停；请先停用多余的已启用账号至不超过 ${displayQuotaLimit} 个后自动恢复收款。${saveFullNote}`;
      }
    } else if (atSaveQuota) {
      if (hasEnabledReverifyTestedSelf || hasEnabledClosedSelf) {
        const selfIssue = hasEnabledReverifyTestedSelf
          ? '列表中有待重新校验接口的自有网关账号（原有测试到账记录仍有效，无需再次转账测试，重新校验接口通过即可恢复收款）'
          : '部分自有网关账号所属支付方式已关闭并暂停收款';
        bannerFullText = platformOpen
          ? `平台托管网关可用（已开放 ${platform.networks.length} 种币种与网络）：${saveQuotaAlertText}${selfIssue}。`
          : `平台统一托管网关当前未开放或已暂停；${selfIssue}。${saveQuotaAlertText}`;
      } else {
        bannerFullText = platformOpen
          ? `平台托管网关可用（已开放 ${platform.networks.length} 种币种与网络）：${saveQuotaAlertText}`
          : `平台统一托管网关当前未开放或已暂停；自有 HTTPS BEpusdt 网关不受托管暂停影响（完成校验与到账测试并设为默认后可独立收款）。${saveQuotaAlertText}`;
      }
    } else if (platformOpen) {
      bannerFullText = `平台托管网关可用（已开放 ${platform.networks.length} 种币种与网络）：点击“＋ 添加收款账号”默认优先展示平台托管模式，只需选择网络并填写你本人的收款地址即可直收；也可随时选择接入自有 BEpusdt 网关。` +
        (hasEnabledReverifyTestedSelf ? '（注意：列表中待重新校验接口的已测自有账号无需再次转账，重新校验接口通过即可恢复。）' : '');
    } else {
      bannerFullText = hasEnabledReverifyTestedSelf
        ? '平台统一托管网关当前未开放或已暂停；你仍可添加自有 HTTPS BEpusdt 网关（列表中待重新校验接口的已测自有账号暂不能收款，原测试到账仍有效，无需再次转账，重新校验通过即可恢复）。'
        : '平台统一托管网关当前未开放或已暂停；你仍可正常添加和使用自有 HTTPS BEpusdt 网关独立收款。';
    }

    renderKpiCard($('bep-platform-banner'), {
      label: '平台托管网关',
      pillText: platformOpen ? '运行中' : '已暂停',
      pillTone: platformOpen ? 'is-ok' : 'is-warn',
      pulse: platformOpen,
      valueText: platformOpen ? `${platform.networks.length} 链开放` : '托管未开放',
      subText: platformOpen ? '免搭网关直收 · 支持自有接入' : '可使用自有 HTTPS 网关独立收款',
      srText: bannerFullText,
    });

    let defaultTotal = 0;
    let defaultReady = 0;
    let defaultUncertain = 0;
    let defaultPaused = 0;
    for (const item of list) {
      if (!Boolean(item.default_id)) continue;
      defaultTotal++;
      const itemIsPlatform = item.gateway_mode === 'platform';
      const itemTemplateReady = networks.some(n => n.type === item.trade_type);
      const itemPlatformReady = itemIsPlatform ? isAccountPlatformReady(item, networks, r.platform) : true;
      const itemIsEnabled = Boolean(Number(item.status));
      const itemIsVerified = itemIsPlatform ? itemPlatformReady : Boolean(item.verified_at);
      const itemIsTested = Boolean(item.tested_at);
      const meetsKnownConditions = active && !overEnabledLimit && itemIsEnabled && itemTemplateReady && itemIsVerified && itemIsTested;
      if (!meetsKnownConditions) {
        defaultPaused++;
      } else if (sharedQuotaUncertain) {
        defaultUncertain++;
      } else {
        defaultReady++;
      }
    }

    let routePillText = '待设默认';
    let routePillTone = '';
    let routeValText = '尚未设置默认';
    let routeSubText = list.length ? '启用已测账号并设为默认后生效' : '添加账号并测试后启用设默认';
    if (defaultTotal === 0) {
      routePillText = '待设默认';
      routePillTone = '';
      routeValText = '尚未设置默认';
      routeSubText = list.length ? '启用已测账号并设为默认后生效' : '添加账号并测试后启用设默认';
    } else if (defaultUncertain > 0) {
      routePillText = '待核对配额';
      routePillTone = 'is-warn';
      routeValText = '路由待核对';
      routeSubText = defaultPaused > 0
        ? `${defaultUncertain} 条待核对共享配额 · ${defaultPaused} 条暂停`
        : '请核对跨通道共享启用配额未超限';
    } else if (defaultReady > 0 && defaultPaused === 0) {
      routePillText = '直达钱包';
      routePillTone = 'is-ok';
      routeValText = `${defaultReady} 条默认就绪`;
      routeSubText = '已符合当前启用条件 · 绝不代收';
    } else if (defaultReady > 0 && defaultPaused > 0) {
      routePillText = '部分暂停';
      routePillTone = 'is-warn';
      routeValText = `${defaultReady} 就绪 / ${defaultPaused} 暂停`;
      routeSubText = '就绪项符合当前条件 · 暂停项待恢复';
    } else {
      routePillText = '默认已暂停';
      routePillTone = 'is-warn';
      routeValText = '已设默认 · 暂停中';
      routeSubText = '按卡片指引恢复后自动生效';
    }

    renderKpiCard($('bep-route-summary'), {
      label: '默认收款路由',
      pillText: routePillText,
      pillTone: routePillTone,
      valueText: routeValText,
      subText: routeSubText,
    });

    // Consolidated single alert banner ONLY when abnormal/warning conditions exist
    let consolidatedAlert = '';
    let alertTone = 'warn';
    if (!eligible) {
      consolidatedAlert = planFullText;
      alertTone = 'warn';
    } else if (!active) {
      consolidatedAlert = `${plan.name || '当前套餐'}未开通或已到期，新订单已暂停收款（在途回调照常）；请前往「我的套餐」开通或续期。`;
      alertTone = 'warn';
    } else if (!networks.length) {
      consolidatedAlert = bannerFullText;
      alertTone = 'danger';
    } else if (overEnabledLimit) {
      consolidatedAlert = bannerFullText;
      alertTone = 'danger';
    } else if (sharedQuotaUncertain) {
      consolidatedAlert = (otherSavedCount > 0
        ? `当前套餐跨通道共享启用限额 ${planLimit} 个（其他自助通道另有已保存账号 ${otherSavedCount} 个），请确认合计已启用不超过 ${planLimit} 个，超限将暂停收款。`
        : `当前套餐跨通道共享启用限额 ${planLimit} 个，请确认跨通道合计已启用账号数未超限。`) + saveQuotaSuffix;
      alertTone = 'warn';
    } else if (hasEnabledReverifyTestedSelf) {
      consolidatedAlert =
        '列表中存在待重新校验接口的已启用自有网关账号：原有测试到账记录仍然有效，无需再次转账测试，点击对应卡片的「校验接口」通过后即可恢复收款。' +
        saveQuotaSuffix;
      alertTone = 'warn';
    } else if (hasEnabledClosedSelf || hasEnabledPausedPlatform) {
      consolidatedAlert = (hasEnabledPausedPlatform && !platformOpen
        ? '平台统一托管网关当前已暂停，托管模式新订单已阻断（绝不降级或切钱包，在途回调照常）；自有 HTTPS BEpusdt 网关仍可独立收款。'
        : '部分已启用账号所属的币种网络或托管通道当前已关闭，新订单已暂停（绝不降级或切换其他钱包），请查看下方卡片提示。') + saveQuotaSuffix;
      alertTone = 'warn';
    } else if (!platformOpen) {
      consolidatedAlert = bannerFullText;
      alertTone = 'warn';
    } else if (atSaveQuota) {
      consolidatedAlert = saveQuotaAlertText;
      alertTone = 'warn';
    }
    renderStatusAlert(consolidatedAlert, alertTone);

    const inactiveTitle = !eligible ? ineligibleReason : '套餐未开通或已到期';
    $('bep-add').disabled = savingInFlight || Boolean(pendingRefresh) || !active || atSaveQuota || !networks.length;
    $('bep-add').title = (savingInFlight || pendingRefresh)
      ? '请等待当前配置同步完成后再操作'
      : (!active
        ? inactiveTitle
        : (!networks.length
          ? '尚未开放币种与网络，请联系管理员更新收款模板'
          : (atSaveQuota ? '账号数量已满，请归档闲置账号后再添加' : '')));

    $('bep-accounts').replaceChildren();
    if (!list.length) {
      let emptyText;
      if (!eligible) {
        emptyText = freeLimit > 0
          ? `还没有收款账号。当前不可新增：${ineligibleReason}（请先完成账户审核或实名认证，站点免费名额无需购买套餐）。`
          : `还没有收款账号。当前不可新增：${ineligibleReason}（请先完成账户审核或实名认证后再核对收款套餐）。`;
      } else if (active) {
        emptyText = platformOpen
          ? (freeLimit > 0
            ? `还没有收款账号。当前享有 ${enableLimit} 个稳定币名额（含站点免费名额 ${freeLimit} 个），点击右上角“＋ 添加收款账号”可直接选用平台托管网关（仅填本人钱包地址）或接入自有 BEpusdt 网关。`
            : '还没有收款账号。点击右上角“＋ 添加收款账号”，可直接选用平台托管网关（仅填本人钱包地址），或接入自有 BEpusdt 网关。')
          : '还没有收款账号。添加你自己的 HTTPS BEpusdt 地址和 Token 即可开始接入。';
      } else {
        emptyText = '还没有收款账号。开通套餐后可选用平台托管网关或添加自己的 BEpusdt。';
      }
      $('bep-accounts').append(node('p', emptyText, 'collection-empty'));
    }

    for (const a of list) {
      const isPlatform = a.gateway_mode === 'platform';
      const coin = coinKind(a.trade_type);
      const fullNetworkLabel = networkName(a.trade_type);
      const shortChainLabel = chainShortName(a.trade_type);
      const templateReady = networks.some(n => n.type === a.trade_type);
      const platformReady = isPlatform ? isAccountPlatformReady(a, networks, r.platform) : true;
      const selfNetworkClosed = !isPlatform && !templateReady;
      const isEnabled = Boolean(Number(a.status));
      const isDefault = Boolean(a.default_id);
      const isVerified = isPlatform ? platformReady : Boolean(a.verified_at);
      const isTested = Boolean(a.tested_at);
      const onlyNeedsReverify = !isPlatform && templateReady && !a.verified_at && isTested;
      const needsReverifyAndTest = !isPlatform && templateReady && isEnabled && !a.verified_at && !isTested;
      const needsRetest = isEnabled && !isTested && (isPlatform ? platformReady : (templateReady && Boolean(a.verified_at)));
      const isOverLimit = isEnabled && active && overEnabledLimit;
      const isQuotaUncertain = isEnabled && active && !overEnabledLimit && sharedQuotaUncertain;

      const card = node(
        'article',
        '',
        'collection-card bep-card' + (isDefault && isEnabled && active && !isOverLimit && templateReady && isVerified && isTested ? ' is-default-card' : '')
      );
      const top = node('div', '', 'collection-card-top');

      const identity = node('div', '', 'bep-card-identity');
      const avatar = node('div', '', 'bep-coin-avatar ' + (coin === 'USDC' ? 'is-usdc' : 'is-usdt'));
      avatar.replaceChildren(
        node('span', coin === 'USDC' ? '$' : '₮', 'bep-coin-sym'),
        node('span', coin, 'bep-coin-code')
      );
      avatar.title = fullNetworkLabel;

      const titleWrap = node('div', '', 'bep-card-title-wrap');
      const tagsRow = node('div', '', 'bep-card-tags');
      const chainTag = node('span', shortChainLabel, 'bep-mini-tag ' + (coin === 'USDC' ? 'is-chain-usdc' : 'is-chain-usdt'));
      chainTag.title = `${fullNetworkLabel} (${a.trade_type})`;
      const modeTag = node('span', isPlatform ? '平台托管' : '自有网关', 'bep-mini-tag ' + (isPlatform ? 'is-platform' : 'is-self'));
      tagsRow.append(chainTag, modeTag);
      if (isDefault) {
        tagsRow.append(node('span', '默认收款', 'bep-mini-tag is-default'));
      }
      titleWrap.replaceChildren(node('h2', a.name || fullNetworkLabel), tagsRow);
      identity.replaceChildren(avatar, titleWrap);

      let badgeText = '待校验';
      let badgeCls = 'collection-badge';
      if (isPlatform) {
        if (!platformReady) {
          badgeText = '平台托管已暂停';
          badgeCls = 'collection-badge error';
        } else if (isEnabled && !isTested) {
          badgeText = '待重新测试';
          badgeCls = 'collection-badge error';
        } else if (isOverLimit) {
          badgeText = '超限，暂停收款';
          badgeCls = 'collection-badge error';
        } else if (isQuotaUncertain) {
          badgeText = '需核对共享配额';
        } else if (isTested) {
          badgeText = '已测试到账';
          badgeCls = 'collection-badge online';
        } else {
          badgeText = '待测试到账';
        }
      } else if (selfNetworkClosed) {
        badgeText = '支付方式已关闭';
        badgeCls = 'collection-badge error';
      } else if (onlyNeedsReverify) {
        badgeText = '待重新校验';
        badgeCls = 'collection-badge error';
      } else if (isEnabled && (!isVerified || !isTested)) {
        badgeText = needsReverifyAndTest ? '待重新校验' : '待重新测试';
        badgeCls = 'collection-badge error';
      } else if (isOverLimit) {
        badgeText = '超限，暂停收款';
        badgeCls = 'collection-badge error';
      } else if (isQuotaUncertain) {
        badgeText = '需核对共享配额';
      } else if (isVerified && isTested) {
        badgeText = '已测试到账';
        badgeCls = 'collection-badge online';
      } else if (a.verified_at) {
        badgeText = '待测试到账';
      }
      top.replaceChildren(identity, node('span', badgeText, badgeCls));
      card.replaceChildren(top);

      // Address Block with Monospace & One-click Copy
      const addrBox = node('div', '', 'bep-addr-box');
      const addrMain = node('div', '', 'bep-addr-main');
      addrMain.replaceChildren(node('span', '收款地址', 'bep-addr-label'));
      if (a.address) {
        const addrCode = node('code', formatMiddle(a.address, 10, 8), 'bep-addr-val');
        addrCode.title = a.address;
        addrMain.append(addrCode);
        const copyBtn = node('button', '复制', 'bep-copy-btn');
        copyBtn.type = 'button';
        copyBtn.dataset.noLock = '1';
        copyBtn.title = '复制完整收款钱包地址';
        copyBtn.onclick = () => copyToClipboard(a.address, copyBtn);
        addrBox.replaceChildren(addrMain, copyBtn);
      } else {
        addrMain.append(node('span', isPlatform ? '—' : '由自有网关钱包池分配', 'bep-addr-val is-pool'));
        addrBox.replaceChildren(addrMain);
      }
      card.append(addrBox);

      const countLabel = knownEnabledCount !== null
        ? (freeLimit === 0 && selfService ? `跨通道合计已启用 ${knownEnabledCount} 个账号` : `当前已启用 ${knownEnabledCount} 个账号`)
        : `当前本页已启用 ${bepEnabledCount} 个账号`;
      const sharedHint = freeLimit === 0 && selfService ? '（含支付通道或支付宝收款）' : '';

      let usageStatus;
      let statusToneCls = '';
      if (selfNetworkClosed) {
        usageStatus = '支付方式已关闭，暂停收款（不可新建单，旧单回调照常）' +
          (isEnabled ? (isOverLimit ? ' · 超限，暂停收款' : '') : ' · 已停用') +
          (!a.verified_at && isTested ? ' · 待重新校验接口' : '') +
          (!active ? (!eligible ? ` · ${ineligibleReason}` : ' · 套餐未开通或已到期') : '');
        if (isDefault) {
          usageStatus += (active && isEnabled && Boolean(a.verified_at) && isTested && !isOverLimit)
            ? ' · 已保留默认设置（重新开放后自动恢复）'
            : ' · 已保留默认设置（重新开放后恢复生效）';
        }
        statusToneCls = 'is-status-danger';
      } else if (isPlatform && !platformReady) {
        usageStatus = '平台托管暂停或网络已关闭（不可新建单，旧单回调照常）' +
          (isEnabled ? (isOverLimit ? ' · 超限，暂停收款' : '') : ' · 已停用') +
          (!active ? (!eligible ? ` · ${ineligibleReason}` : ' · 套餐未开通或已到期') : '');
        if (isDefault) {
          usageStatus += !isTested ? ' · 已保留默认设置（恢复重测后生效）' : ' · 已保留默认设置（暂停中）';
        }
        statusToneCls = 'is-status-danger';
      } else if (!isEnabled) {
        usageStatus = onlyNeedsReverify
          ? '已停用 · 待重新校验接口' + (active && atEnableQuota ? (overEnabledLimit ? '（启用数已超限）' : '（启用名额已满）') : '')
          : '已停用';
        if (!active) usageStatus += ` · ${!eligible ? ineligibleReason : '套餐未开通或已到期'}`;
        if (isDefault) {
          usageStatus += onlyNeedsReverify
            ? (active && atEnableQuota
              ? ' · 已保留默认设置（重新校验、停用超额或闲置账号并启用后生效）'
              : ' · 已保留默认设置（重新校验并启用后生效）')
            : ' · 已保留默认设置（启用后生效）';
        }
        statusToneCls = onlyNeedsReverify ? 'is-status-warn' : '';
      } else if (!active) {
        if (!eligible) {
          usageStatus = `${ineligibleReason}，已暂停收款` + (onlyNeedsReverify ? ' · 待重新校验接口' : '');
          if (isDefault) usageStatus += ' · 已保留默认设置（资格恢复后生效）';
        } else {
          usageStatus = '套餐到期，已暂停收款' + (!isTested ? '（续期后需重新测试）' : (onlyNeedsReverify ? '（续期后需重新校验接口，无需再次转账）' : ''));
          if (isDefault) usageStatus += ' · 已保留默认设置（续期后生效）';
        }
        statusToneCls = 'is-status-warn';
      } else if (onlyNeedsReverify) {
        usageStatus = '待重新校验接口，暂不能收款' + (isOverLimit ? ' · 超限，暂停收款' : '');
        if (isDefault) {
          usageStatus += isOverLimit
            ? ' · 已保留默认设置（重新校验并停用超额账号后自动恢复）'
            : ' · 已保留默认设置（重新校验通过后自动恢复）';
        }
        statusToneCls = 'is-status-danger';
      } else if (needsReverifyAndTest) {
        usageStatus = '待重新校验并测试，暂不能收款' + (isOverLimit ? ' · 超限，暂停收款' : '');
        if (isDefault) usageStatus += ' · 已保留默认设置（重测通过后生效）';
        statusToneCls = 'is-status-danger';
      } else if (needsRetest) {
        usageStatus = '待重新测试，暂不能收款' + (isOverLimit ? ' · 超限，暂停收款' : '');
        if (isDefault) usageStatus += ' · 已保留默认设置（重测通过后生效）';
        statusToneCls = 'is-status-danger';
      } else if (isOverLimit) {
        usageStatus = '超限，暂停收款';
        if (isDefault) usageStatus += ' · 已保留默认设置（停用超额账号后恢复）';
        statusToneCls = 'is-status-danger';
      } else if (isQuotaUncertain) {
        usageStatus = '本页已启用（需确认跨通道共享启用数未超限）';
        if (isDefault) usageStatus += ' · 已设默认（未超限时生效）';
        statusToneCls = 'is-status-warn';
      } else {
        usageStatus = '已启用' + (isDefault ? ' · 默认收款中' : '（未设为默认）');
        statusToneCls = isDefault ? 'is-status-ok' : '';
      }

      const dl = node('dl', '', 'bep-meta-dl');
      dl.replaceChildren();
      const addMetaRow = (label, val, ddCls = '', dataKey = '', titleText = '') => {
        const row = node('div', '', 'bep-meta-row');
        const dd = node('dd', val ?? '—', ddCls);
        if (dataKey) dd.dataset.meta = dataKey;
        if (titleText) dd.title = titleText;
        row.replaceChildren(node('dt', label), dd);
        dl.append(row);
      };

      addMetaRow('当前状态', usageStatus, statusToneCls, 'status');
      if (!isPlatform) {
        addMetaRow('自有网关', a.endpoint || '—', 'is-mono', '', a.endpoint || '');
        addMetaRow(
          '接口校验',
          a.verified_at || ((onlyNeedsReverify || needsReverifyAndTest) ? '待重新校验' : '未校验'),
          'is-tabular',
          'verify'
        );
      }
      addMetaRow('测试到账', a.tested_at || (isEnabled && !isTested ? '待重新测试' : '未测试'), 'is-tabular');
      addMetaRow('最近回调', a.last_callback || '暂无回调', 'is-tabular');
      card.append(dl);

      if (selfNetworkClosed) {
        card.append(node(
          'p',
          '站点或当前用户组已关闭该支付方式或直收模板：新订单与测试收款已暂停（绝不降级或切换其他钱包），已创建的在途订单回调照常验签入账。' +
            (!active ? (!eligible ? `同时当前账号「${ineligibleReason}」。` : '同时当前套餐未开通或已到期。') : '') +
            (!a.verified_at && isTested ? '原有测试到账记录仍然有效（无需再次转账测试），待该支付方式重新开放后再重新校验接口。' : '') +
            (isOverLimit ? `同时当前已启用账号数超限（${countLabel}，可用限额 ${displayQuotaLimit} 个），还需停用多余已启用账号${sharedHint}。` : '') +
            (isDefault ? '原默认设置已保留，重新开放并满足启用条件后恢复生效。' : ''),
          'bep-card-alert'
        ));
      } else if (isPlatform && !platformReady) {
        card.append(node(
          'p',
          !templateReady
            ? '站点或当前用户组已关闭该支付方式或直收模板：新订单已阻断（绝不降级或切换钱包），已创建的在途订单回调照常验签入账。'
            : ('平台托管当前已暂停或该币种网络已关闭：新订单已阻断（绝不降级或切换钱包），已创建的在途订单回调照常验签入账。' +
              (isOverLimit ? `同时当前已启用账号数超限（${countLabel}，可用限额 ${displayQuotaLimit} 个），还需停用多余已启用账号${sharedHint}。` : '') +
              (active ? '如需自管，可先停用后编辑切换为自有网关。' : '')),
          'bep-card-alert'
        ));
      } else if (!active) {
        const inactiveReason = !eligible
          ? `当前账号因「${ineligibleReason}」已暂停收款与配置变更`
          : '当前套餐未开通或已到期，已暂停新订单收款（在途订单回调照常）';
        const reverifyKeep = onlyNeedsReverify
          ? '；原有测试到账记录仍然有效（无需再次转账测试），待恢复收款资格或续期后再重新校验接口即可。'
          : (isDefault ? '；原默认设置已保留，恢复资格或续期后按状态生效。' : '。');
        if (isEnabled || onlyNeedsReverify) {
          card.append(node('p', inactiveReason + reverifyKeep, 'bep-card-alert'));
        }
      } else if (onlyNeedsReverify) {
        let reverifyAlert;
        if (isEnabled && isOverLimit) {
          reverifyAlert =
            `原有测试到账记录仍然有效，无需再次转账测试；当前同时存在接口待重新校验与启用账号数超限（${countLabel}，可用限额 ${displayQuotaLimit} 个），` +
            `需点击「校验接口」通过验证并停用多余的已启用账号${sharedHint}至不超过 ${displayQuotaLimit} 个后，方可` +
            (isDefault ? '自动恢复默认收款（原默认设置已保留）。' : '恢复收款。');
        } else if (!isEnabled && atEnableQuota) {
          reverifyAlert =
            `原有测试到账记录仍然有效，无需再次转账测试；当前缺少接口签名校验，且已启用账号数已达或超出上限（可用限额 ${displayQuotaLimit} 个），` +
            `需重新校验接口通过并停用其他多余已启用账号${sharedHint}释放启用名额后，方可启用收款。`;
        } else {
          reverifyAlert =
            '原有测试到账记录仍然有效，无需再次转账测试；当前仅缺少接口签名校验，重新校验接口通过即可' +
            (isEnabled ? (isDefault ? '自动恢复默认收款。' : '恢复收款。') : '直接启用收款。');
        }
        card.append(node('p', reverifyAlert, 'bep-card-alert'));
      } else if (needsReverifyAndTest || needsRetest) {
        const overExtra = isOverLimit
          ? `同时当前已启用账号数超限（${countLabel}，可用限额 ${displayQuotaLimit} 个），还需停用多余已启用账号${sharedHint}至不超过 ${displayQuotaLimit} 个。`
          : '';
        const retestNote = needsReverifyAndTest
          ? '该账号尚未完成接口校验与到账测试，当前暂不能收款（新订单不会分配此通道）。请先校验接口并完成测试收款。' + overExtra
          : '平台配置变更或该网络重新开放后，原有测试验收已重置：当前暂不能收款（新订单不会分配此通道，绝不切换其他钱包）。' +
            (isDefault
              ? (isOverLimit
                ? `原默认设置已保留，点击下方「测试收款」完成到账回调验收并停用超额账号至不超过 ${displayQuotaLimit} 个后自动恢复默认收款。`
                : '原默认设置已保留，点击下方「测试收款」完成到账回调验收后自动恢复默认收款。')
              : '请点击下方「测试收款」完成到账回调验收后恢复收款。' + overExtra);
        card.append(node('p', retestNote, 'bep-card-alert'));
      } else if (isOverLimit) {
        card.append(node(
          'p',
          `${countLabel}，超出可用限额（${displayQuotaLimit} 个），超限，暂停收款（新订单不会分配此通道，在途订单回调照常）。` +
            (isDefault
              ? `原默认设置已保留，请停用多余的已启用账号${sharedHint}至不超过 ${displayQuotaLimit} 个后自动恢复默认收款。`
              : `请停用多余的已启用账号${sharedHint}至不超过 ${displayQuotaLimit} 个后自动恢复收款。`),
          'bep-card-alert'
        ));
      } else if (isQuotaUncertain) {
        card.append(node(
          'p',
          `当前套餐与支付通道、支付宝收款共享 ${planLimit} 个启用限额` +
            (otherSavedCount > 0 ? `（其他通道另有已保存账号 ${otherSavedCount} 个）` : '') +
            `。跨通道合计已启用不超过 ${planLimit} 个时可正常收款；若超出限额将暂停收款。`,
          'bep-card-alert'
        ));
      }
      if (a.last_error) card.append(node('p', a.last_error, 'bep-card-alert'));

      // Footer Actions with Intelligent Primary Step Highlighting
      const editDisabled = !active || isEnabled || !templateReady;
      const editTitle = isEnabled
        ? '请先停用账号后再编辑'
        : (!active
          ? inactiveTitle
          : (!templateReady ? '该支付方式或直收模板已关闭，暂不能编辑配置' : ''));

      const verifyDisabled = !active || !templateReady;
      const verifyTitle = !active
        ? inactiveTitle
        : (!templateReady ? '该支付方式或直收模板已关闭，暂不能校验接口' : '');

      const testDisabled = isPlatform
        ? (!active || !templateReady || !platformReady)
        : (!active || !templateReady || !a.verified_at);
      const testTitle = !active
        ? inactiveTitle
        : (!templateReady
          ? '该支付方式或直收模板已关闭，无法创建测试订单'
          : (isPlatform && !platformReady
            ? '平台托管当前未就绪，无法创建测试订单'
            : (!isPlatform && !a.verified_at
              ? (isTested ? '原有测试到账记录仍有效，请先重新校验接口，无需再次转账测试' : '请先完成接口校验')
              : '')));

      const enableDisabled = !isEnabled && (!active || !templateReady || !isTested || atEnableQuota || (isPlatform ? !platformReady : !a.verified_at));
      const enableTitle = !isEnabled
        ? (!active
          ? inactiveTitle
          : (!templateReady
            ? '该支付方式或直收模板已关闭，无法启用'
            : (!isPlatform && !a.verified_at
              ? (isTested ? '请先重新校验接口（原测试到账记录仍有效，无需再次转账）' : '请先完成接口校验')
              : (!isTested
                ? '请先完成测试收款并收到到账回调'
                : (isPlatform && !platformReady
                  ? '平台托管当前未就绪，无法启用'
                  : (atEnableQuota ? '已达到稳定币启用账号数量上限，请先停用其他已启用账号' : ''))))))
        : '';

      const defaultDisabled = !isDefault && (!active || !templateReady || !isEnabled || !isTested || isOverLimit || (isPlatform ? !platformReady : !a.verified_at));
      const defaultTitle = !isDefault
        ? (!active
          ? inactiveTitle
          : (!templateReady
            ? '该支付方式或直收模板已关闭，无法设为默认'
            : (!isEnabled
              ? '请先启用该账号'
              : (isOverLimit
                ? '当前启用账号数超出限额，请先停用多余账号'
                : (isPlatform && !platformReady
                  ? '平台托管当前未就绪，无法设为默认'
                  : (!isPlatform && !a.verified_at
                    ? (isTested ? '请先重新校验接口（原测试到账记录仍有效，无需再次转账）' : '请先完成接口校验')
                    : (!isTested ? '请先完成测试收款并收到到账回调' : '')))))))
        : '';

      let primaryStep = '';
      if (!isPlatform && !a.verified_at && !verifyDisabled) primaryStep = 'verify';
      else if (isVerified && !isTested && !testDisabled) primaryStep = 'test';
      else if (isVerified && isTested && !isEnabled && !enableDisabled) primaryStep = 'enable';
      else if (isEnabled && isVerified && isTested && !isDefault && !defaultDisabled) primaryStep = 'default';

      const actions = node('div', '', 'collection-actions bep-card-actions');
      actions.replaceChildren();
      const primaryGroup = node('div', '', 'bep-actions-primary');
      primaryGroup.replaceChildren();
      const secondaryGroup = node('div', '', 'bep-actions-secondary');
      secondaryGroup.replaceChildren();

      if (!isPlatform) {
        primaryGroup.append(button(
          '校验接口',
          () => action(a, 'verify'),
          verifyDisabled,
          verifyTitle,
          primaryStep === 'verify' ? 'bep-btn-primary' : ''
        ));
      }

      primaryGroup.append(button(
        '测试收款',
        () => openTestDialog(a),
        testDisabled,
        testTitle,
        primaryStep === 'test' ? 'bep-btn-primary' : ''
      ));

      primaryGroup.append(button(
        isEnabled ? '停用' : '启用',
        () => action(a, isEnabled ? 'disable' : 'enable', isEnabled ? '停用后不再创建新交易，已创建的订单仍会正常处理到账回调。确认停用？' : null),
        enableDisabled,
        enableTitle,
        isEnabled ? 'bep-btn-danger-ghost' : (primaryStep === 'enable' ? 'bep-btn-emerald' : '')
      ));

      primaryGroup.append(button(
        isDefault ? '取消默认' : '设为默认',
        () => action(
          a,
          isDefault ? 'unroute' : 'default',
          isDefault
            ? '取消后此币种与网络将停止使用该账号收款。确认取消？'
            : (isPlatform
              ? '新 ' + fullNetworkLabel + ' 订单将通过平台托管网关直收至你填写的钱包地址（绝不代收）。确认切换？'
              : '新 ' + fullNetworkLabel + ' 订单将收至此网关的钱包。确认切换？')
        ),
        defaultDisabled,
        defaultTitle,
        primaryStep === 'default' ? 'bep-btn-outline-primary' : ''
      ));

      secondaryGroup.append(
        button('编辑', () => edit(a), editDisabled, editTitle),
        button(
          '归档',
          () => action(a, 'archive', '归档后保留历史记录和在途订单处理。确认归档？'),
          isEnabled || isDefault,
          isEnabled || isDefault ? '请先停用并取消默认后再归档' : '',
          'bep-btn-danger-ghost'
        )
      );

      actions.append(primaryGroup, secondaryGroup);
      card.append(actions);
      $('bep-accounts').append(card);
    }
    if (savingInFlight) lockPageForSaving();
    else if (actionInFlight) lockPageForAction();
    if (recoveredCtx) {
      if (recoveredCtx.kind === 'save') {
        message(recoveredCtx.summaryMsg || '账号列表已恢复最新状态');
      } else if (recoveredCtx.kind === 'save-uncertain') {
        message('账号列表已恢复最新状态');
      } else if (recoveredCtx.kind === 'action') {
        if (!recoveredCtx.hadFailure || recoveredCtx.actionSucceeded) {
          if (recoveredCtx.summaryMsg) message(recoveredCtx.summaryMsg);
        } else if (recoveredCtx.summaryMsg) {
          const cleanSummary = String(recoveredCtx.summaryMsg).replace(/[。；]+$/, '');
          message(`${cleanSummary}（最新账号列表已同步）。`);
        } else {
          message('账号列表已恢复最新状态');
        }
      }
    }
    if (testDialog && (testDialog.open || testingSnapshot)) {
      const snapCheck = checkTestingSnapshot(r, testingSnapshot);
      if (!snapCheck.ok) {
        closeStaleTestDialog(snapCheck.reason);
      } else {
        testingAccount = snapCheck.account;
        testingSnapshot.listRevision = listRevision;
      }
    }
    return true;
  }

  async function accounts() {
    const seq = ++listRevision;
    let r;
    try {
      r = await api('list');
    } catch (e) {
      if (seq !== listRevision) return false;
      throw e;
    }
    if (seq !== listRevision) return false;
    return renderListPayload(r);
  }

  async function records() {
    const kind = tab, p = page, rev = ++revision, r = await api('records');
    if (rev !== revision || kind !== tab || p !== page) return;
    const table = document.createElement('table'), thead = document.createElement('thead'), tr = document.createElement('tr');
    const labels = kind === 'orders'
      ? ['时间', '订单号', '人民币金额', '币种与网络', '代币数量', '状态', '链上交易', '操作']
      : kind === 'notify'
        ? ['通知时间', '订单号', '通知地址', 'HTTP / 耗时', '结果']
        : ['时间', '账号', '操作', '说明'];
    labels.forEach(x => tr.append(node('th', x)));
    thead.append(tr);
    table.append(thead);
    const body = document.createElement('tbody');
    const states = { creating: '创建中', unknown: '待核对', waiting: '等待付款', expired: '已超时', paid: '已到账' };

    for (const row of r.data) {
      const tr = document.createElement('tr');
      if (kind === 'orders') {
        const isTimedOut = row.state === 'waiting' && row.expires_at && Date.parse(String(row.expires_at).replace(' ', 'T') + '+08:00') < Date.now();
        const stateText = isTimedOut ? '已超时' : (states[row.state] || row.state || '—');
        const stateTone = row.state === 'paid'
          ? 'is-ok'
          : (row.state === 'unknown' ? 'is-danger' : ((row.state === 'waiting' && !isTimedOut) || row.state === 'creating' ? 'is-warn' : ''));

        tr.append(
          node('td', row.created_at || '—', 'bep-cell-nowrap'),
          node('td', row.trade_no || '—', 'bep-cell-mono'),
          node('td', '¥ ' + (row.money ?? '0.00'), 'bep-cell-amount')
        );

        const netTd = document.createElement('td');
        const coin = coinKind(row.network);
        const netBadge = node('span', networkName(row.network), 'bep-mini-tag ' + (coin === 'USDC' ? 'is-chain-usdc' : 'is-chain-usdt'));
        netTd.append(netBadge);
        tr.append(netTd);

        tr.append(node('td', row.coin_amount || '—', 'bep-cell-mono'));

        const stateTd = document.createElement('td');
        stateTd.append(node('span', stateText, 'bep-record-badge' + (stateTone ? ' ' + stateTone : '')));
        tr.append(stateTd);

        const txTd = document.createElement('td');
        if (row.txid) {
          const txWrap = node('span', '', 'bep-txid-wrap');
          const txCode = node('code', formatMiddle(row.txid, 8, 6), 'bep-cell-mono');
          txCode.title = row.txid;
          const copyBtn = node('button', '复制', 'bep-copy-btn');
          copyBtn.type = 'button';
          copyBtn.dataset.noLock = '1';
          copyBtn.title = '复制完整链上交易哈希';
          copyBtn.onclick = () => copyToClipboard(row.txid, copyBtn);
          txWrap.replaceChildren(txCode, copyBtn);
          txTd.append(txWrap);
        } else {
          txTd.textContent = '—';
        }
        tr.append(txTd);

        const actionTd = document.createElement('td');
        if (row.state === 'paid' && Number(row.tid) === 0) {
          actionTd.append(button('重试通知', async () => {
            const result = await api('retry', { trade_no: row.trade_no });
            message(result.msg);
          }));
        } else {
          actionTd.textContent = row.last_error || '—';
        }
        tr.append(actionTd);
      } else if (kind === 'notify') {
        const ok = Boolean(Number(row.success));
        const targetTd = node('td', row.target || '—', 'bep-cell-mono');
        if (row.target) targetTd.title = row.target;

        const resTd = document.createElement('td');
        resTd.append(node('span', ok ? '成功' : (row.response_summary || '失败'), 'bep-record-badge ' + (ok ? 'is-ok' : 'is-danger')));

        tr.append(
          node('td', row.created_at || '—', 'bep-cell-nowrap'),
          node('td', row.trade_no || '—', 'bep-cell-mono'),
          targetTd,
          node('td', `${row.http_code ?? '—'} / ${row.duration_ms ?? '—'} ms`, 'bep-cell-mono'),
          resTd
        );
      } else {
        const actTd = document.createElement('td');
        actTd.append(node('span', row.action || '—', 'bep-record-badge'));
        tr.append(
          node('td', row.created_at || '—', 'bep-cell-nowrap'),
          node('td', row.account_id ? `#${row.account_id}` : '—', 'bep-cell-mono'),
          actTd,
          node('td', row.detail || '—')
        );
      }
      body.append(tr);
    }
    if (!r.data.length) {
      const tr = document.createElement('tr'), td = node('td', '暂无记录');
      td.colSpan = labels.length;
      tr.append(td);
      body.append(tr);
    }
    table.append(body);
    $('bep-records').replaceChildren(table);
    $('bep-page').textContent = `第 ${page} 页`;
    $('bep-prev').disabled = page === 1;
    $('bep-next').disabled = !r.more;
  }

  async function select(next) {
    tab = next;
    page = 1;
    revision++;
    root.querySelectorAll('[data-bep-tab]').forEach(b => b.classList.toggle('selected', b.dataset.bepTab === tab));
    $('bep-accounts').hidden = tab !== 'accounts';
    $('bep-record-view').hidden = tab === 'accounts';
    try {
      if (tab === 'accounts') {
        if (savingInFlight) {
          renderPendingRefreshHeader(false, 'save-inflight');
          return;
        }
        if (actionInFlight) {
          renderPendingRefreshHeader(false, 'action');
          lockPageForAction();
          return;
        }
        if (pendingRefresh) {
          if (pendingRefresh.kind === 'save-uncertain') pendingRefresh.retryAttempted = true;
          beginPendingRefreshUI(pendingRefresh);
        }
        await accounts();
      } else {
        $('bep-records').replaceChildren(node('p', '正在读取记录…'));
        await records();
      }
    } catch (e) {
      if (tab === 'accounts') loadError(e);
      else {
        message(e.message, 'warn');
        $('bep-records').replaceChildren(node('p', '读取失败，请重新选择记录页重试。'));
      }
    }
  }

  platformRadio.addEventListener('change', syncModeUI);
  selfRadio.addEventListener('change', syncModeUI);
  form.elements.trade_type.onchange = addressHint;
  form.addEventListener('keydown', e => {
    if (e.key === 'Enter' && (savingInFlight || actionInFlight || pendingRefresh)) {
      e.preventDefault();
    }
  });
  $('bep-add').onclick = () => edit();
  for (const id of ['bep-close', 'bep-cancel']) $(id).onclick = () => dialog.close();
  dialog.addEventListener('close', () => {
    editingAccount = null;
    form.reset();
    $('bep-form-error').textContent = '';
    form.elements.endpoint.disabled = true;
    form.elements.token.disabled = true;
    form.querySelector('[type=submit]').disabled = true;
    if (savingInFlight) {
      renderPendingRefreshHeader(false, 'save-inflight');
      message('正在保存网关配置，新增入口已锁定，请等待保存结果返回后再操作（请勿重复添加）…', 'warn');
    }
  });

  if (testDialog && testForm && testAmountInput) {
    for (const id of ['bep-test-close', 'bep-test-cancel']) {
      if ($(id)) $(id).onclick = () => testDialog.close();
    }
    for (const chip of testForm.querySelectorAll('[data-test-amount]')) {
      chip.onclick = () => {
        if (testAmountInput.disabled) return;
        testAmountInput.value = chip.dataset.testAmount;
        $('bep-test-error').textContent = '';
        syncTestPresetVisuals();
      };
    }
    testAmountInput.addEventListener('input', () => {
      $('bep-test-error').textContent = '';
      syncTestPresetVisuals();
    });
    testDialog.addEventListener('close', () => {
      testingAccount = null;
      testingSnapshot = null;
      testForm.reset();
      $('bep-test-error').textContent = '';
      testAmountInput.disabled = true;
      $('bep-test-submit').disabled = true;
    });
    testForm.addEventListener('keydown', e => {
      if (e.key === 'Enter' && (savingInFlight || actionInFlight || pendingRefresh)) {
        e.preventDefault();
      }
    });
    testForm.onsubmit = async e => {
      e.preventDefault();
      if (!testingAccount || !testingSnapshot || savingInFlight || actionInFlight || pendingRefresh) {
        if (testDialog.open) closeStaleTestDialog('账号列表状态已变更，请重新核对确认后再发起测试。');
        return;
      }
      const preCheck = checkTestingSnapshot(lastListPayload, testingSnapshot);
      if (!preCheck.ok) {
        closeStaleTestDialog(preCheck.reason);
        return;
      }
      const rawAmount = testAmountInput.value.trim();
      const numAmount = Number(rawAmount);
      if (!/^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/.test(rawAmount) || !Number.isFinite(numAmount) || numAmount < 0.1 || numAmount > 100) {
        $('bep-test-error').textContent = '请输入 0.10 至 100.00 之间的人民币金额（最多两位小数）';
        return;
      }
      const finalCheck = checkTestingSnapshot(lastListPayload, testingSnapshot);
      if (!finalCheck.ok) {
        closeStaleTestDialog(finalCheck.reason);
        return;
      }
      const targetId = finalCheck.account.id;
      const formattedAmount = numAmount.toFixed(2);
      $('bep-test-submit').disabled = true;
      actionInFlight = true;
      ++listRevision;
      testDialog.close();
      lockPageForAction();
      message('');

      let result;
      try {
        result = await api('test', { id: targetId, amount: formattedAmount });
      } catch (testErr) {
        await refreshAfterAction({
          kind: 'action',
          act: 'test',
          accountId: targetId,
          actionSucceeded: false,
          hadFailure: false,
          summaryMsg: testErr.message || '创建测试订单未完成',
        });
        return;
      }
      actionInFlight = false;
      window.location.assign(result.url);
    };
  }

  form.onsubmit = async e => {
    e.preventDefault();
    if (savingInFlight || actionInFlight || pendingRefresh) return;
    const submit = form.querySelector('[type=submit]');
    submit.disabled = true;
    $('bep-form-error').textContent = '';

    let payload;
    try {
      const mode = currentMode();
      payload = {
        id: form.elements.id.value,
        gateway_mode: mode,
        trade_type: form.elements.trade_type.value,
        name: form.elements.name.value.trim(),
        address: form.elements.address.value.trim(),
        timeout: form.elements.timeout.value,
      };
      if (mode === 'platform') {
        if (!payload.trade_type) throw new Error('请选择平台托管开放的币种与网络');
        if (!payload.address) throw new Error('平台托管模式必须填写本人收款地址');
      } else {
        payload.endpoint = form.elements.endpoint.value.trim();
        payload.token = form.elements.token.value;
      }
    } catch (validationErr) {
      $('bep-form-error').textContent = validationErr.message;
      if (dialog.open) submit.disabled = false;
      return;
    }

    savingInFlight = true;
    ++listRevision;
    lockPageForSaving();

    let r;
    try {
      r = await api('save', payload);
    } catch (err) {
      savingInFlight = false;
      if (err?.serverRejected) {
        if (lastListPayload) renderListPayload(lastListPayload);
        if (dialog.open) {
          $('bep-form-error').textContent = err.message;
          submit.disabled = false;
        } else {
          $('bep-form-error').textContent = '';
          message(err.message, 'warn');
        }
        return;
      }
      ++listRevision;
      $('bep-form-error').textContent = '';
      if (dialog.open) dialog.close();
      pendingRefresh = {
        kind: 'save-uncertain',
        summaryMsg: '保存请求未收到明确回执，服务端保存结果待核对',
        actionSucceeded: false,
        hadFailure: true,
        retryAttempted: false,
      };
      renderPendingRefreshFailure(pendingRefresh, err);
      return;
    }

    savingInFlight = false;
    ++listRevision;
    const savedMsg = r.msg || '配置已保存';
    const saveCtx = { kind: 'save', summaryMsg: savedMsg, actionSucceeded: true, hadFailure: false };
    pendingRefresh = saveCtx;
    $('bep-form-error').textContent = '';
    if (dialog.open) dialog.close();
    beginPendingRefreshUI(saveCtx);
    try {
      await accounts();
    } catch (refreshErr) {
      if (pendingRefresh === saveCtx) {
        saveCtx.hadFailure = true;
        renderPendingRefreshFailure(saveCtx, refreshErr);
      }
    }
  };

  root.querySelectorAll('[data-bep-tab]').forEach(b => b.onclick = () => select(b.dataset.bepTab));
  for (const [id, delta] of [['bep-prev', -1], ['bep-next', 1]]) {
    $(id).onclick = async () => {
      page = Math.max(1, page + delta);
      try { await records(); } catch (e) { message(e.message, 'warn'); }
    };
  }
  accounts().catch(loadError);
})();
