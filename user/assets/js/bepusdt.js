(() => {
  'use strict';
  const root = document.getElementById('bepusdt'), $ = id => document.getElementById(id), form = $('bep-form'), dialog = $('bep-dialog');
  if (!root || !form || !dialog) return;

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

  let tab = 'accounts', page = 1, revision = 0, listRevision = 0, active = false, loaded = false, networks = [], platform = { enabled: false, networks: [] }, editingAccount = null, savingInFlight = false, actionInFlight = false, pendingRefresh = null, lastListPayload = null;

  const platformRadio = $('bep-mode-platform'), selfRadio = $('bep-mode-self');
  const currentMode = () => (platformRadio.checked && !platformRadio.disabled ? 'platform' : 'self');
  const networkName = type => networks.find(n => n.type === type)?.name || platform.networks.find(n => n.type === type)?.name || KNOWN_NETWORKS[type]?.name || type;
  const networkFamily = type => networks.find(n => n.type === type)?.family || platform.networks.find(n => n.type === type)?.family || KNOWN_NETWORKS[type]?.family || '';

  const node = (tag, value, cls) => {
    const n = document.createElement(tag);
    n.textContent = value ?? '—';
    if (cls) n.className = cls;
    return n;
  };
  const message = value => { $('bep-message').textContent = value; $('bep-message').hidden = !value; };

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

  function button(label, run, disabled = false, title = '') {
    const b = node('button', label, 'btn btn-default');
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
    $('bep-title').textContent = account ? '编辑网关' : '添加网关';
    dialog.showModal();
  }

  function lockPageButtons(addTitle) {
    $('bep-add').disabled = true;
    $('bep-add').title = addTitle;
    for (const btn of $('bep-accounts').querySelectorAll('button')) {
      btn.disabled = true;
      btn.dataset.locked = '1';
    }
  }

  function lockPageForSaving() {
    lockPageButtons('正在保存网关配置，请等待保存结果返回后再操作');
  }

  function lockPageForAction() {
    lockPageButtons('正在执行账号操作，请等待服务端回执与列表同步完成后再操作');
  }

  function beginPendingRefreshUI(ctx) {
    const stateCtx = ctx || pendingRefresh || { kind: 'save' };
    renderPendingRefreshHeader(false, stateCtx.kind);
    const existingRetry = $('bep-retry-list');
    if (existingRetry) existingRetry.disabled = true;
    if (stateCtx.kind === 'action' && $('bep-accounts').querySelector('.collection-card')) {
      markExistingCardsStale(stateCtx, false);
    } else {
      for (const btn of $('bep-accounts').querySelectorAll('button')) {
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
      message('正在核对保存结果（保存请求未收到明确回执，结果未确认），请稍候，请勿重复添加…');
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

    const planEl = $('bep-plan');
    planEl.className = 'collection-notice warn';
    if (isFailure) {
      planEl.textContent = isAction
        ? '账号状态与名额用量待刷新：最新校验、启用与默认收款状态读取失败，请点击下方“重新加载账号列表”同步最新状态后再继续操作。'
        : (isUncertain
          ? '保存结果待核对 · 名额用量待刷新：保存请求未收到明确回执，结果未确认，请点击下方“重新加载账号列表”核对是否已保存（请勿重复添加）。'
          : '配置已保存 · 名额用量待刷新：最新已保存与已启用账号计数尚未同步，请点击下方“重新加载账号列表”刷新确认后再继续操作（请勿重复添加）。');
    } else {
      planEl.textContent = isInFlight
        ? '正在保存配置 · 名额用量待刷新：正在同步最新已保存与已启用账号计数，请稍候（请勿重复添加）…'
        : (isAction
          ? '账号状态与名额用量待刷新：正在同步最新校验、启用与默认收款状态，请稍候…'
          : (isUncertain
            ? '正在核对保存结果 · 名额用量待刷新：正在读取最新账号列表确认是否已保存（结果未确认，请勿重复添加）…'
            : '配置已保存 · 名额用量待刷新：正在同步最新已保存与已启用账号计数，请稍候（请勿重复添加）…'));
    }

    const platformOpen = Boolean(platform.enabled && platform.networks.length > 0);
    const banner = $('bep-platform-banner');
    banner.hidden = false;
    banner.className = 'collection-notice warn';
    if (isFailure) {
      const actionHint = isAction
        ? '最新网关校验、启用及默认路由状态尚未同步，新增与依赖校验的操作已暂时锁定；请点击下方“重新加载账号列表”恢复最新列表。'
        : (isUncertain
          ? '刚提交的网关配置保存结果待核对（结果未确认），新增入口已暂时锁定；请点击下方“重新加载账号列表”核对最新列表与名额，切勿重复提交。'
          : '刚保存的网关配置已写入服务端，新增入口已暂时锁定；请点击下方“重新加载账号列表”恢复最新列表与名额，切勿重复提交。');
      banner.textContent = platformOpen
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
      banner.textContent = platformOpen
        ? `平台托管网关已开放（支持 ${platform.networks.length} 种币种与网络）：${syncHint}`
        : `平台统一托管网关当前未开放或已暂停：${syncHint}`;
    }
  }

  function markExistingCardsStale(ctx, isFailure = true) {
    const cleanSummary = String(ctx?.summaryMsg || '操作已返回').replace(/[。；]+$/, '');
    for (const card of $('bep-accounts').querySelectorAll('.collection-card')) {
      card.classList.add('is-stale');
      const badge = card.querySelector('.collection-badge');
      if (badge) {
        badge.className = 'collection-badge error';
        badge.textContent = '状态待刷新';
      }
      for (const row of card.querySelectorAll('dl > div')) {
        const dt = row.querySelector('dt');
        const dd = row.querySelector('dd');
        if (!dt || !dd) continue;
        if (dt.textContent === '使用状态') {
          dd.textContent = isFailure
            ? '状态待刷新（请重新加载账号列表确认最新校验与收款状态）'
            : '状态待刷新（正在同步最新校验与收款状态…）';
        } else if (dt.textContent === '接口校验') {
          dd.textContent = '状态待刷新';
        }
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
      for (const btn of card.querySelectorAll('button')) {
        btn.disabled = true;
        btn.dataset.locked = '1';
        btn.title = isFailure
          ? '卡片状态待刷新，请先点击“重新加载账号列表”同步最新状态'
          : '正在同步最新账号状态，请稍候';
      }
    }
  }

  function renderPendingRefreshFailure(ctx, err) {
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
      message(`${cleanSummary}；且账号列表刷新失败${reason}。旧卡片已标为待刷新，请点击“重新加载账号列表”同步最新状态。`);
    } else if (stateCtx.kind === 'save-uncertain') {
      if (stateCtx.retryAttempted) {
        headingText = '保存结果待核对，列表核对读取失败';
        bodyText =
          '此前保存请求未收到明确回执，服务端保存结果仍未确认' +
          (err?.message ? `；本次读取最新账号列表失败（${err.message}）` : '') +
          '。请勿重复点击添加或再次提交，点击下方按钮仅重新读取最新账号列表继续核对。';
        message(`保存结果仍未确认，且读取账号列表失败${reason}；请勿重复添加，点击“重新加载账号列表”继续核对是否已保存。`);
      } else {
        headingText = '保存结果待核对，账号列表刷新待执行';
        bodyText =
          '保存请求未收到明确回执' +
          (err?.message ? `（${err.message}）` : '') +
          '，服务端保存结果未确认。请勿重复点击添加或再次提交，点击下方按钮仅重新读取最新账号列表核对结果。';
        message(`保存请求未收到明确回执${reason}，结果未确认，请勿重复添加；请点击“重新加载账号列表”核对是否已保存。`);
      }
    } else {
      const confirmedMsg = String(stateCtx.summaryMsg || '配置已保存').replace(/[。；]+$/, '');
      headingText = '配置已保存，账号列表刷新失败';
      bodyText =
        `服务端已完成保存（${confirmedMsg}），请勿再次点击添加或重复提交。` +
        (err?.message ? `列表刷新失败原因：${err.message}。` : '') +
        '点击下方按钮仅重新读取最新账号列表，恢复后可直接校验接口或发起测试收款。';
      message(`${confirmedMsg}；但账号列表刷新失败${reason}。配置已保存成功，请勿重复添加，点击“重新加载账号列表”即可恢复并继续操作。`);
    }

    const box = node('div', '', 'collection-empty bep-refresh-recovery');
    box.append(node('h2', headingText), node('p', bodyText));
    const retryBtn = node('button', '重新加载账号列表', 'btn btn-primary');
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
    if (pendingRefresh) {
      pendingRefresh.hadFailure = true;
      renderPendingRefreshFailure(pendingRefresh, e);
      return;
    }
    message(e.message);
    if (!loaded) {
      $('bep-plan').textContent = '权益与名额读取失败，请重试；恢复前不能新增网关。';
      $('bep-accounts').replaceChildren(button('重新加载', () => accounts().catch(loadError)));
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
      headerDesc.textContent = '客户付款链上直达你的钱包，平台绝不代收。可选用平台统一托管网关（仅填本人收款地址）或接入自有 HTTPS BEpusdt 网关；每个币种与网络均需先测试到账，再启用并设为默认收款。' +
        (freeLimit > 0 ? '站点免费名额内的账号不占用支付宝、微信等其他付费通道名额。' : '');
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
    const atSaveQuota = hasExplicitSaveLimit
      ? (bepSaved >= saveLimit)
      : ((Number(plan.used) || 0) >= planLimit);

    const platformOpen = platform.enabled && platform.networks.length > 0;
    const noNetworkNote = !networks.length ? ' 尚未开放币种与网络，请联系管理员更新收款模板。' : '';

    if (!eligible) {
      $('bep-plan').className = 'collection-notice warn';
      $('bep-plan').textContent = freeLimit > 0
        ? `当前账号暂不可配置稳定币收款：${ineligibleReason}。站点已为合格商户提供 ${freeLimit} 个免费稳定币账号名额（无需购买套餐）；完成审核或实名要求后即可使用，当前仍可查看历史记录、停用、取消默认或归档已有账号。`
        : `当前账号暂不可配置稳定币收款：${ineligibleReason}。请先完成账户审核或实名要求；当前仍可查看历史记录、停用、取消默认或归档已有账号。`;
    } else if (freeLimit > 0) {
      $('bep-plan').className = overEnabledLimit ? 'collection-notice warn' : 'collection-notice';
      let freeHeader;
      if (!planActive) {
        freeHeader = `站点稳定币免费权益已开启（${plan.name || '默认套餐'}${plan.endtime ? ' · 原付费套餐已到期，不影响稳定币免费收款' : ' · 无需购买套餐'}） · 独立免费名额 ${freeLimit} 个（平台托管与自有网关共用） · 当前已启用 ${bepEnabled} / ${enableLimit}，已保存 ${bepSaved} / ${saveLimit} 个。`;
      } else if (planRawLimit > freeLimit) {
        freeHeader = `站点免费名额 ${freeLimit} 个 + 当前套餐「${plan.name}」（有效期 ${plan.endtime || '永久'}） · 当前已启用 ${bepEnabled} / 可启用上限 ${enableLimit}，已保存 ${bepSaved} / 可保存上限 ${saveLimit} 个。`;
      } else {
        freeHeader = `站点稳定币免费权益已开启（当前套餐：${plan.name} · 有效期 ${plan.endtime || '永久'}） · 独立免费名额 ${freeLimit} 个（平台托管与自有网关共用） · 当前已启用 ${bepEnabled} / ${enableLimit}，已保存 ${bepSaved} / ${saveLimit} 个。`;
      }
      const freeNote = planActive && planRawLimit > freeLimit && planSelfService
        ? ` 前 ${freeLimit} 个免费账号不占用支付宝、微信等其他付费通道名额（仅超出免费名额的部分计入套餐共享总数），更高套餐上限完整保留；请先测试到账再启用收款。`
        : ' 免费账号不占用支付宝、微信等其他付费通道名额；请先完成测试到账再启用并设为默认收款。';
      const freeOverNote = overEnabledLimit
        ? ` 当前已启用账号数超出可用上限（${bepEnabled} / ${enableLimit}），超限，暂停收款；请停用多余账号至不超过 ${enableLimit} 个后自动恢复。`
        : '';
      $('bep-plan').textContent = freeHeader + freeNote + freeOverNote + noNetworkNote;
    } else {
      $('bep-plan').className = (active && overEnabledLimit) ? 'collection-notice warn' : 'collection-notice';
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
      $('bep-plan').textContent = `${plan.name || '默认套餐'} · ${plan.active ? '使用中' : '未开通或已到期'} · 有效期 ${plan.endtime || '未开通'} · ${quotaSummary}` +
        quotaNotice +
        noNetworkNote +
        (plan.active ? '' : ' 可查看历史记录、停用或归档，请前往“我的套餐”购买或续期。');
    }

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

    const banner = $('bep-platform-banner');
    banner.hidden = false;
    if (!eligible) {
      banner.className = 'collection-notice';
      banner.textContent = platformOpen
        ? `站点平台托管网关已开放（支持 ${platform.networks.length} 种币种与网络）：当前账号因「${ineligibleReason}」暂不可新增或启用网关；完成账户审核与实名要求后，即可选用平台托管模式（仅填本人收款地址）或接入自有 HTTPS BEpusdt 网关。`
        : `站点平台统一托管网关当前未开放或已暂停：当前账号因「${ineligibleReason}」暂不可新增或启用网关；完成账户审核与实名要求后，可接入自有 HTTPS BEpusdt 网关独立收款。`;
    } else if (!active) {
      banner.className = 'collection-notice';
      banner.textContent = platformOpen
        ? `站点平台托管网关已开放（支持 ${platform.networks.length} 种币种与网络）：当前套餐未开通或已到期，前往“我的套餐”开通或续期后，即可选用平台托管模式（仅填本人收款地址）或接入自有 HTTPS BEpusdt 网关。`
        : '站点平台统一托管网关当前未开放或已暂停；当前套餐未开通或已到期，前往“我的套餐”开通或续期后可接入自有 HTTPS BEpusdt 网关独立收款。';
    } else if (!networks.length) {
      banner.className = 'collection-notice';
      banner.textContent = '站点或当前用户组尚未开放可用的稳定币网络与直收模板，暂不可新增网关账号；请联系管理员检查收款模板配置。';
    } else if (overEnabledLimit) {
      banner.className = 'collection-notice warn';
      const hostPrefix = platformOpen
        ? `平台托管网关已开放（支持 ${platform.networks.length} 种币种与网络）：`
        : '平台统一托管网关当前未开放或已暂停：';
      const saveFullNote = atSaveQuota
        ? `当前已保存账号数量也已达上限（${bepSaved} / ${saveLimit}），如需继续新增请先停用并归档闲置账号。`
        : '';
      if (hasReverifyTestedSelf) {
        banner.textContent =
          `${hostPrefix}当前稳定币收款已暂停，需同时满足两项条件后恢复：① 已启用账号数超限（${overBannerDesc}），请先停用超额已启用账号至不超过 ${displayQuotaLimit} 个；` +
          `② 待重新校验接口的自有网关账号需点击「校验接口」通过验证（原有测试到账记录仍有效，无需再次转账测试）。${saveFullNote}`;
      } else {
        banner.textContent =
          `${hostPrefix}当前已启用账号数超出可用上限（${overBannerDesc}），稳定币收款已暂停；请先停用多余的已启用账号至不超过 ${displayQuotaLimit} 个后自动恢复收款。${saveFullNote}`;
      }
    } else if (atSaveQuota) {
      if (hasEnabledReverifyTestedSelf || hasEnabledClosedSelf) {
        banner.className = 'collection-notice warn';
        const selfIssue = hasEnabledReverifyTestedSelf
          ? '列表中有待重新校验接口的自有网关账号（原有测试到账记录仍有效，无需再次转账测试，重新校验接口通过即可恢复收款）'
          : '部分自有网关账号所属支付方式已关闭并暂停收款';
        banner.textContent = platformOpen
          ? `平台托管网关可用（已开放 ${platform.networks.length} 种币种与网络）：当前已保存账号数量已达上限（${bepSaved} / ${saveLimit}），归档闲置账号后可继续新增；${selfIssue}。`
          : `平台统一托管网关当前未开放或已暂停；${selfIssue}，当前已保存账号数量已达上限（${bepSaved} / ${saveLimit}），归档闲置账号后可继续新增。`;
      } else {
        banner.className = platformOpen ? 'collection-notice good' : 'collection-notice';
        banner.textContent = platformOpen
          ? `平台托管网关可用（已开放 ${platform.networks.length} 种币种与网络）：当前已保存账号数量已达上限（${bepSaved} / ${saveLimit}），归档闲置账号后可继续新增平台托管或自有 BEpusdt 网关。`
          : `平台统一托管网关当前未开放或已暂停；自有 HTTPS BEpusdt 网关不受托管暂停影响（完成校验与到账测试并设为默认后可独立收款），当前已保存账号数量已达上限（${bepSaved} / ${saveLimit}），归档闲置账号后可继续新增。`;
      }
    } else if (platformOpen) {
      banner.className = 'collection-notice good';
      banner.textContent = `平台托管网关可用（已开放 ${platform.networks.length} 种币种与网络）：点击“＋ 添加网关”默认优先展示平台托管模式，只需选择网络并填写你本人的收款地址即可直收；也可随时选择接入自有 BEpusdt 网关。` +
        (hasEnabledReverifyTestedSelf ? '（注意：列表中待重新校验接口的已测自有账号无需再次转账，重新校验接口通过即可恢复。）' : '');
    } else {
      banner.className = hasEnabledReverifyTestedSelf ? 'collection-notice warn' : 'collection-notice';
      banner.textContent = hasEnabledReverifyTestedSelf
        ? '平台统一托管网关当前未开放或已暂停；你仍可添加自有 HTTPS BEpusdt 网关（列表中待重新校验接口的已测自有账号暂不能收款，原测试到账仍有效，无需再次转账，重新校验通过即可恢复）。'
        : '平台统一托管网关当前未开放或已暂停；你仍可正常添加和使用自有 HTTPS BEpusdt 网关独立收款。';
    }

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
          ? `还没有网关账号。当前不可新增：${ineligibleReason}（请先完成账户审核或实名认证，站点免费名额无需购买套餐）。`
          : `还没有网关账号。当前不可新增：${ineligibleReason}（请先完成账户审核或实名认证后再核对收款套餐）。`;
      } else if (active) {
        emptyText = platformOpen
          ? (freeLimit > 0
            ? `还没有网关账号。当前享有 ${enableLimit} 个稳定币名额（含站点免费名额 ${freeLimit} 个），点击右上角“＋ 添加网关”可直接选用平台托管网关（仅填本人钱包地址）或接入自有 BEpusdt 网关。`
            : '还没有网关账号。点击右上角“＋ 添加网关”，可直接选用平台托管网关（仅填本人钱包地址），或接入自有 BEpusdt 网关。')
          : '还没有网关账号。添加你自己的 HTTPS BEpusdt 地址和 Token 即可开始接入。';
      } else {
        emptyText = '还没有网关账号。开通套餐后可选用平台托管网关或添加自己的 BEpusdt。';
      }
      $('bep-accounts').append(node('p', emptyText, 'collection-empty'));
    }

    for (const a of list) {
      const isPlatform = a.gateway_mode === 'platform';
      const templateReady = networks.some(n => n.type === a.trade_type);
      const platformReady = isPlatform ? (templateReady && Boolean(a.platform_ready)) : true;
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

      const card = node('article', '', 'collection-card');
      const top = node('div', '', 'collection-card-top');
      const titleWrap = node('div', '', 'bep-card-title-wrap');
      titleWrap.append(
        node('h2', a.name),
        node('span', isPlatform ? '平台托管网关' : '自有 BEpusdt 网关', 'bep-mode-pill' + (isPlatform ? '' : ' is-self'))
      );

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
      top.append(titleWrap, node('span', badgeText, badgeCls));
      card.append(top);

      const countLabel = knownEnabledCount !== null
        ? (freeLimit === 0 && selfService ? `跨通道合计已启用 ${knownEnabledCount} 个账号` : `当前已启用 ${knownEnabledCount} 个账号`)
        : `当前本页已启用 ${bepEnabledCount} 个账号`;
      const sharedHint = freeLimit === 0 && selfService ? '（含支付通道或支付宝收款）' : '';

      let usageStatus;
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
      } else if (isPlatform && !platformReady) {
        usageStatus = '平台托管暂停或网络已关闭（不可新建单，旧单回调照常）' +
          (isEnabled ? (isOverLimit ? ' · 超限，暂停收款' : '') : ' · 已停用') +
          (!active ? (!eligible ? ` · ${ineligibleReason}` : ' · 套餐未开通或已到期') : '');
        if (isDefault) {
          usageStatus += !isTested ? ' · 已保留默认设置（恢复重测后生效）' : ' · 已保留默认设置（暂停中）';
        }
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
      } else if (!active) {
        if (!eligible) {
          usageStatus = `${ineligibleReason}，已暂停收款` + (onlyNeedsReverify ? ' · 待重新校验接口' : '');
          if (isDefault) usageStatus += ' · 已保留默认设置（资格恢复后生效）';
        } else {
          usageStatus = '套餐到期，已暂停收款' + (!isTested ? '（续期后需重新测试）' : (onlyNeedsReverify ? '（续期后需重新校验接口，无需再次转账）' : ''));
          if (isDefault) usageStatus += ' · 已保留默认设置（续期后生效）';
        }
      } else if (onlyNeedsReverify) {
        usageStatus = '待重新校验接口，暂不能收款' + (isOverLimit ? ' · 超限，暂停收款' : '');
        if (isDefault) {
          usageStatus += isOverLimit
            ? ' · 已保留默认设置（重新校验并停用超额账号后自动恢复）'
            : ' · 已保留默认设置（重新校验通过后自动恢复）';
        }
      } else if (needsReverifyAndTest) {
        usageStatus = '待重新校验并测试，暂不能收款' + (isOverLimit ? ' · 超限，暂停收款' : '');
        if (isDefault) usageStatus += ' · 已保留默认设置（重测通过后生效）';
      } else if (needsRetest) {
        usageStatus = '待重新测试，暂不能收款' + (isOverLimit ? ' · 超限，暂停收款' : '');
        if (isDefault) usageStatus += ' · 已保留默认设置（重测通过后生效）';
      } else if (isOverLimit) {
        usageStatus = '超限，暂停收款';
        if (isDefault) usageStatus += ' · 已保留默认设置（停用超额账号后恢复）';
      } else if (isQuotaUncertain) {
        usageStatus = '本页已启用（需确认跨通道共享启用数未超限）';
        if (isDefault) usageStatus += ' · 已设默认（未超限时生效）';
      } else {
        usageStatus = '已启用';
        if (isDefault) usageStatus += ' · 默认收款';
      }

      const dl = document.createElement('dl');
      const entries = [
        ['接入模式', isPlatform ? '平台托管网关' : '自有 BEpusdt 网关'],
        ['币种与网络', networkName(a.trade_type)],
        ['使用状态', usageStatus],
        ['网关地址', isPlatform ? '平台统一托管网关' : (a.endpoint || '—')],
        ['收款地址', isPlatform ? (a.address || '—') : (a.address || '网关自动分配')],
        ['接口校验', isPlatform ? (platformReady ? '由平台统一校验' : '平台托管未就绪') : (a.verified_at || ((onlyNeedsReverify || needsReverifyAndTest) ? '待重新校验' : '—'))],
        ['测试到账', a.tested_at || (isEnabled && !isTested ? '待重新测试' : '—')],
        ['最近回调', a.last_callback],
      ];
      for (const [key, value] of entries) {
        const row = document.createElement('div');
        row.append(node('dt', key), node('dd', value));
        dl.append(row);
      }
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

      const actions = node('div', '', 'collection-actions');
      const editDisabled = !active || isEnabled || !templateReady;
      const editTitle = isEnabled
        ? '请先停用账号后再编辑'
        : (!active
          ? inactiveTitle
          : (!templateReady ? '该支付方式或直收模板已关闭，暂不能编辑配置' : ''));
      actions.append(button('编辑', () => edit(a), editDisabled, editTitle));

      if (!isPlatform) {
        const verifyDisabled = !active || !templateReady;
        const verifyTitle = !active
          ? inactiveTitle
          : (!templateReady ? '该支付方式或直收模板已关闭，暂不能校验接口' : '');
        actions.append(button('校验接口', () => action(a, 'verify'), verifyDisabled, verifyTitle));
      }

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
      actions.append(button('测试收款', async () => {
        if (savingInFlight || actionInFlight || pendingRefresh) return;
        const amount = window.prompt('测试金额（人民币 0.10–100.00 元）。进入收银台后由你自行向你的收款钱包转账，不会自动扣款。', '1.00');
        if (amount === null) return;
        actionInFlight = true;
        ++listRevision;
        lockPageForAction();
        message('');
        let result;
        try {
          result = await api('test', { id: a.id, amount });
        } catch (testErr) {
          await refreshAfterAction({
            kind: 'action',
            act: 'test',
            accountId: a.id,
            actionSucceeded: false,
            hadFailure: false,
            summaryMsg: testErr.message || '创建测试订单未完成',
          });
          testErr.messageHandled = true;
          throw testErr;
        }
        actionInFlight = false;
        window.location.assign(result.url);
      }, testDisabled, testTitle));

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
      actions.append(button(
        isEnabled ? '停用' : '启用',
        () => action(a, isEnabled ? 'disable' : 'enable', isEnabled ? '停用后不再创建新交易，已创建的订单仍会正常处理到账回调。确认停用？' : null),
        enableDisabled,
        enableTitle
      ));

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
      actions.append(button(
        isDefault ? '取消默认' : '设为默认',
        () => action(
          a,
          isDefault ? 'unroute' : 'default',
          isDefault
            ? '取消后此币种与网络将停止使用该账号收款。确认取消？'
            : (isPlatform
              ? '新 ' + networkName(a.trade_type) + ' 订单将通过平台托管网关直收至你填写的钱包地址（绝不代收）。确认切换？'
              : '新 ' + networkName(a.trade_type) + ' 订单将收至此网关的钱包。确认切换？')
        ),
        defaultDisabled,
        defaultTitle
      ));

      actions.append(button(
        '归档',
        () => action(a, 'archive', '归档后保留历史记录和在途订单处理。确认归档？'),
        isEnabled || isDefault,
        isEnabled || isDefault ? '请先停用并取消默认后再归档' : ''
      ));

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
      const cells = kind === 'orders'
        ? [row.created_at, row.trade_no, '¥ ' + row.money, networkName(row.network), row.coin_amount, row.state === 'waiting' && row.expires_at && Date.parse(row.expires_at.replace(' ', 'T') + '+08:00') < Date.now() ? '已超时' : (states[row.state] || row.state), row.txid]
        : kind === 'notify'
          ? [row.created_at, row.trade_no, row.target, `${row.http_code} / ${row.duration_ms} ms`, Number(row.success) ? '成功' : row.response_summary]
          : [row.created_at, row.account_id, row.action, row.detail];
      cells.forEach(v => tr.append(node('td', v)));
      if (kind === 'orders') {
        const td = document.createElement('td');
        if (row.state === 'paid' && Number(row.tid) === 0) {
          td.append(button('重试通知', async () => {
            const result = await api('retry', { trade_no: row.trade_no });
            message(result.msg);
          }));
        } else {
          td.textContent = row.last_error || '—';
        }
        tr.append(td);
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
        message(e.message);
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
      message('正在保存网关配置，新增入口已锁定，请等待保存结果返回后再操作（请勿重复添加）…');
    }
  });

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
          message(err.message);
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
      try { await records(); } catch (e) { message(e.message); }
    };
  }
  accounts().catch(loadError);
})();
