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

  let tab = 'accounts', page = 1, revision = 0, active = false, loaded = false, networks = [], platform = { enabled: false, networks: [] }, editingAccount = null;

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
        platformPlaceholder: '必填：T 开头的 34 位本人 TRON 地址（精确区分大小写）',
        selfPlaceholder: 'T 开头的 TRON 地址（精确区分大小写）；留空由自有网关分配',
        platformHelp: 'TRON (TRC20) 地址以 T 开头，精确区分大小写。客户付款仅直收至你指定的本人钱包，平台绝不代收，失败绝不切换其他钱包。',
        selfHelp: '填写时须为 T 开头 TRON 地址（精确区分大小写）并锁定跨商户归属；留空则由你的自有 BEpusdt 网关钱包池分配。',
      },
      evm: {
        platformPlaceholder: '必填：0x 开头的 42 位本人 EVM 地址（自动标准化小写）',
        selfPlaceholder: '0x 开头的 42 位 EVM 地址（自动标准化小写）；留空由自有网关分配',
        platformHelp: 'EVM 网络地址为 0x 开头的 42 位十六进制字符，不区分大小写（系统自动标准化为小写）。客户付款仅直收至该指定钱包，平台绝不代收。',
        selfHelp: '填写时须为 0x 开头的 42 位 EVM 地址（自动标准化为小写）并锁定跨商户归属；留空则由你的自有 BEpusdt 网关钱包池分配。',
      },
      solana: {
        platformPlaceholder: '必填：本人 Solana Base58 收款地址（精确区分大小写）',
        selfPlaceholder: 'Solana Base58 地址（精确区分大小写）；留空由自有网关分配',
        platformHelp: 'Solana 地址为 32 字节公钥的 Base58 编码，精确区分大小写。客户付款仅直收至你指定的本人钱包，平台绝不代收，失败绝不切换其他钱包。',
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
      const result = await response.json();
      if (result.code !== 0) throw new Error(result.msg || '操作失败');
      return result;
    } catch (e) {
      if (e.name === 'AbortError') throw new Error('请求超时，请刷新确认结果后再操作');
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
      b.disabled = true;
      try { await run(); } catch (e) { message(e.message); } finally { b.disabled = disabled; }
    };
    return b;
  }

  function edit(account = null) {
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
    $('bep-title').textContent = account ? '编辑网关' : '添加网关';
    dialog.showModal();
  }

  async function action(a, act, prompt) {
    if (prompt && !window.confirm(prompt)) return;
    const r = await api(act, { id: a.id });
    message(r.msg);
    await accounts();
  }

  function loadError(e) {
    message(e.message);
    if (!loaded) {
      $('bep-plan').textContent = '套餐读取失败，请重试；恢复前不能新增网关。';
      $('bep-accounts').replaceChildren(button('重新加载', () => accounts().catch(loadError)));
    }
  }

  async function accounts() {
    const r = await api('list'), plan = r.subscription;
    active = Boolean(plan.active);
    loaded = true;
    networks = Array.isArray(r.networks) ? r.networks : [];
    platform = r.platform && typeof r.platform === 'object'
      ? { enabled: Boolean(r.platform.enabled), networks: Array.isArray(r.platform.networks) ? r.platform.networks : [] }
      : { enabled: false, networks: [] };

    const platformOpen = platform.enabled && platform.networks.length > 0;
    $('bep-plan').textContent = `${plan.name} · ${plan.active ? '使用中' : '未开通或已到期'} · 有效期 ${plan.endtime || '未开通'} · 已用 ${plan.used} / ${plan.limit} 个自助账号。` +
      (!networks.length ? ' 尚未开放币种与网络，请联系管理员更新收款模板。' : '') +
      (plan.active ? '' : ' 可查看历史记录、停用或归档，请前往“我的套餐”购买或续期。');

    const banner = $('bep-platform-banner');
    banner.hidden = false;
    if (platformOpen) {
      banner.className = 'collection-notice good';
      banner.textContent = `平台托管网关可用（已开放 ${platform.networks.length} 种币种与网络）：点击“＋ 添加网关”默认优先展示平台托管模式，只需选择网络并填写你本人的收款地址即可直收；也可随时选择接入自有 BEpusdt 网关。`;
    } else {
      banner.className = 'collection-notice';
      banner.textContent = '平台统一托管网关当前未开放或已暂停；你仍可正常添加和使用自有 HTTPS BEpusdt 网关独立收款。';
    }

    $('bep-add').disabled = !active || plan.used >= plan.limit || !networks.length;
    $('bep-add').title = !networks.length
      ? '尚未开放币种与网络，请联系管理员更新收款模板'
      : plan.used >= plan.limit
        ? '账号数量已满，请归档闲置账号后再添加'
        : '';

    $('bep-accounts').replaceChildren();
    const list = Array.isArray(r.data) ? r.data : [];
    if (!list.length) {
      const emptyText = active
        ? (platformOpen
          ? '还没有网关账号。点击右上角“＋ 添加网关”，可直接选用平台托管网关（仅填本人钱包地址），或接入自有 BEpusdt 网关。'
          : '还没有网关账号。添加你自己的 HTTPS BEpusdt 地址和 Token 即可开始接入。')
        : '还没有网关账号。开通套餐后可选用平台托管网关或添加自己的 BEpusdt。';
      $('bep-accounts').append(node('p', emptyText, 'collection-empty'));
    }

    for (const a of list) {
      const isPlatform = a.gateway_mode === 'platform';
      const platformReady = isPlatform ? Boolean(a.platform_ready) : true;
      const isEnabled = Boolean(Number(a.status));
      const isDefault = Boolean(a.default_id);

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
        } else if (a.tested_at) {
          badgeText = '已测试到账';
          badgeCls = 'collection-badge online';
        } else {
          badgeText = '待测试到账';
        }
      } else if (a.tested_at) {
        badgeText = '已测试到账';
        badgeCls = 'collection-badge online';
      } else if (a.verified_at) {
        badgeText = '待测试到账';
      }
      top.append(titleWrap, node('span', badgeText, badgeCls));
      card.append(top);

      let usageStatus;
      if (isPlatform && !platformReady) {
        usageStatus = '平台托管暂停或网络已关闭（不可新建单，旧单回调照常）' + (isEnabled ? ' · 已启用' : ' · 已停用');
      } else if (isEnabled) {
        usageStatus = active ? '已启用' : '套餐到期，已暂停收款';
      } else {
        usageStatus = '已停用';
      }
      if (isDefault) usageStatus += ' · 默认收款';

      const dl = document.createElement('dl');
      const entries = [
        ['接入模式', isPlatform ? '平台托管网关' : '自有 BEpusdt 网关'],
        ['币种与网络', networkName(a.trade_type)],
        ['使用状态', usageStatus],
        ['网关地址', isPlatform ? '平台统一托管网关' : (a.endpoint || '—')],
        ['收款地址', isPlatform ? (a.address || '—') : (a.address || '网关自动分配')],
        ['接口校验', isPlatform ? (platformReady ? '由平台统一校验' : '平台托管未就绪') : a.verified_at],
        ['测试到账', a.tested_at],
        ['最近回调', a.last_callback],
      ];
      for (const [key, value] of entries) {
        const row = document.createElement('div');
        row.append(node('dt', key), node('dd', value));
        dl.append(row);
      }
      card.append(dl);

      if (isPlatform && !platformReady) {
        card.append(node('p', '平台托管当前已暂停或该币种网络已关闭：新订单已阻断（绝不降级或切换钱包），已创建的在途订单回调照常验签入账。如需自管，可先停用后编辑切换为自有网关。', 'bep-card-alert'));
      }
      if (a.last_error) card.append(node('p', a.last_error, 'bep-card-alert'));

      const actions = node('div', '', 'collection-actions');
      actions.append(button(
        '编辑',
        () => edit(a),
        !active || isEnabled,
        isEnabled ? '请先停用账号后再编辑' : (!active ? '套餐未开通或已到期' : '')
      ));

      if (!isPlatform) {
        actions.append(button('校验接口', () => action(a, 'verify'), !active));
      }

      const testDisabled = isPlatform ? (!active || !platformReady) : (!active || !a.verified_at);
      const testTitle = !active
        ? '套餐未开通或已到期'
        : (isPlatform && !platformReady
          ? '平台托管当前未就绪，无法创建测试订单'
          : (!isPlatform && !a.verified_at ? '请先完成接口校验' : ''));
      actions.append(button('测试收款', async () => {
        const amount = window.prompt('测试金额（人民币 0.10–100.00 元）。进入收银台后由你自行向你的收款钱包转账，不会自动扣款。', '1.00');
        if (amount === null) return;
        const result = await api('test', { id: a.id, amount });
        window.location.assign(result.url);
      }, testDisabled, testTitle));

      const enableDisabled = !isEnabled && (!active || !a.tested_at || (isPlatform && !platformReady));
      const enableTitle = !isEnabled
        ? (!active ? '套餐未开通或已到期' : (!a.tested_at ? '请先完成测试收款并收到到账回调' : (isPlatform && !platformReady ? '平台托管当前未就绪，无法启用' : '')))
        : '';
      actions.append(button(
        isEnabled ? '停用' : '启用',
        () => action(a, isEnabled ? 'disable' : 'enable', isEnabled ? '停用后不再创建新交易，已创建的订单仍会正常处理到账回调。确认停用？' : null),
        enableDisabled,
        enableTitle
      ));

      const defaultDisabled = !isDefault && (!active || !isEnabled || (isPlatform && !platformReady));
      const defaultTitle = !isDefault
        ? (!active ? '套餐未开通或已到期' : (!isEnabled ? '请先启用该账号' : (isPlatform && !platformReady ? '平台托管当前未就绪，无法设为默认' : '')))
        : '';
      actions.append(button(
        isDefault ? '取消默认' : '设为默认',
        () => action(
          a,
          isDefault ? 'unroute' : 'default',
          isDefault
            ? '取消后此币种与网络将停止使用该账号收款。确认取消？'
            : (isPlatform
              ? '新 ' + networkName(a.trade_type) + ' 订单将通过平台托管网关直收至你填写的本人钱包地址（绝不代收）。确认切换？'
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
      if (tab === 'accounts') await accounts();
      else {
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
  $('bep-add').onclick = () => edit();
  for (const id of ['bep-close', 'bep-cancel']) $(id).onclick = () => dialog.close();
  dialog.addEventListener('close', () => {
    editingAccount = null;
    form.reset();
  });

  form.onsubmit = async e => {
    e.preventDefault();
    const submit = form.querySelector('[type=submit]');
    submit.disabled = true;
    $('bep-form-error').textContent = '';
    try {
      const mode = currentMode();
      const payload = {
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
      const r = await api('save', payload);
      dialog.close();
      message(r.msg);
      await accounts();
    } catch (err) {
      $('bep-form-error').textContent = err.message;
    } finally {
      submit.disabled = false;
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
