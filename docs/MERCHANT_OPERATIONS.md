# 包月商户运营与部署更新

本扩展复用现有用户组、订阅事件和通知任务。管理员设定套餐，商户自行配置收款账户；不自动扣款、不代商户退款，也不把直收本金变成平台余额。

## 新增迁移

已完成 collection、bepusdt、merchant-channel 迁移的站点，备份数据库后执行：

```sh
php scripts/merchant-operations-setup.php --apply
```

仅创建 `subscription_resolution`、`subscription_reminder` 两张表，可重复执行，不修改价格、有效期或支付状态。未执行时管理员页面提示迁移，邮件提醒不运行；原有收款路径仍使用已有表。Docker 内命令为 `docker compose exec --user www-data app php scripts/merchant-operations-setup.php --apply`。

## 现场保全与首次引入预检

以站点用户在站点目录查看 `bash epay.sh --help` 和 `git --no-optional-locks status --short --branch --untracked-files=all`。旧脚本会忽略 `update` 后的参数，仅在帮助列出 `update-check` 的版本上使用 `update --check`。当前仓库仍跟踪 `config.php`，忽略规则不能隐藏已跟踪的修改。

在网站目录以外准备权限为 0700 的备份目录，保留站点配置、收款主密钥和未跟踪原件。用 `umask 077` 限制新文件权限。可在站点目录把 `git diff --cached --binary` 和 `git diff --binary` 分别重定向至该受限目录，保留索引和工作区两个版本。差异文件可能含凭据，留在受限备份中。用文件校验值核对副本。

如果当前检出缺少预检入口，待修复版本通过审查并可从上游获取后，可将已审查提交中的脚本写入项目根目录的一个新临时文件。这样脚本能检查实际站点和它的本地改动。以下示例仅做离线预检，`REVIEWED_COMMIT` 应为运维已核对的完整提交号，`origin/main` 应已刷新至该提交。

```sh
cd /var/www/epay
(
    set -e
    umask 077
    test "$(git rev-parse refs/remotes/origin/main)" = "${REVIEWED_COMMIT:?请指定已审查提交}"
    runner=$(mktemp ./.epay-update.XXXXXXXX)
    trap 'rm -f -- "$runner"' EXIT
    git show "$REVIEWED_COMMIT:epay.sh" > "$runner"
    EPAY_DEPLOY_MODE=host bash "$runner" update --check --no-fetch
)
```

临时脚本自身可能列为可保留的未跟踪文件。需要保留已审核的非重叠修改时，先按下一节准备清单和备份目录，以站点用户导出相同的 `EPAY_UPDATE_KEEP_LIST`、`EPAY_BACKUP_DIR` 再运行这段命令。预检若列出阻断项，保留原站，在独立检出中逐项合并定制、比对冲突文件并验收。第一次用临时脚本正式更新时，在维护窗口将最后一行的参数改为 `update --no-fetch`。Docker 站点显式选 `EPAY_DEPLOY_MODE=docker`。

## 宿主机的一条更新命令

以下示例用于 `/var/www/epay` 由 `www-data` 拥有的原生站点。默认策略要求跟踪文件干净。站点长期保留的未暂存修改可以逐项审核，列入站点外的 `EPAY_UPDATE_KEEP_LIST`。清单只授权 Git 报告为未暂存修改的确切路径，不解释通配符。每个仓库相对路径以 NUL 结尾。清单与其所在目录须由 root 或执行更新的用户拥有，组和其他用户不可写。

管理员在受信任的站点外目录准备清单和专用备份目录。下面的清单只授权 `config.php`。有其他跟踪定制时，将审核过的路径逐个作为同一条 `printf` 的参数。非冲突的未跟踪文件自动纳入本次校验，无需逐个录入。

```sh
install -d -o root -g www-data -m 0750 /etc/epay
install -d -o www-data -g www-data -m 0700 /var/backups/epay
(umask 077; printf '%s\0' config.php > /etc/epay/update.paths0)
chown root:www-data /etc/epay/update.paths0
chmod 0640 /etc/epay/update.paths0
```

在确认 `/usr/local/bin/epay` 和 `/usr/local/bin/epay-update` 均未被占用后，将以下启动器保存为 `/usr/local/bin/epay`，设置属主 `root:root` 和权限 0755。父目录仅管理员可写。用 `ln -s epay /usr/local/bin/epay-update` 添加快捷命令。两个入口供管理员使用，依赖 Linux 的 `flock` 和 `runuser`。

```sh
#!/bin/sh
set -eu
case "${0##*/}" in
  epay-update) set -- update "$@" ;;
esac
case "${1:-}" in
  update|update-check|backup|verify|help|--help|-h|'') ;;
  *) echo '用法：epay update [--check] [--no-fetch] | epay backup | epay verify' >&2; exit 2 ;;
esac
cd /var/www/epay
exec /usr/bin/flock -n -E 75 /usr/local/bin/epay /usr/sbin/runuser -u www-data -- \
  /usr/bin/env -i PATH=/usr/bin:/bin LANG=C.UTF-8 GIT_TERMINAL_PROMPT=0 \
  GIT_CONFIG_COUNT=3 GIT_CONFIG_KEY_0=fetch.unpackLimit GIT_CONFIG_VALUE_0=1 \
  GIT_CONFIG_KEY_1=core.hooksPath GIT_CONFIG_VALUE_1=/dev/null \
  GIT_CONFIG_KEY_2=submodule.recurse GIT_CONFIG_VALUE_2=false \
  EPAY_DEPLOY_MODE=host EPAY_UPDATE_KEEP_LIST=/etc/epay/update.paths0 \
  EPAY_BACKUP_DIR=/var/backups/epay \
  /bin/sh -ec '
    if ! grep -q "EPAY_UPDATE_KEEP_LIST" ./epay.sh || ! grep -q "update-check" ./epay.sh; then
      echo "脚本版本过旧，请核对站点部署版本。" >&2
      exit 1
    fi
    exec /bin/bash -- ./epay.sh "$@"
  ' epay "$@"
```

从任意目录运行 `epay-update --check` 预检，运行 `epay-update` 正式更新。`epay update` 进入相同流程，两种写法均支持 `--no-fetch`。启动器对两个入口共用一把非阻塞锁，已有任务时返回 75。它先切换到站点用户，检查脚本是否支持预检和保留清单，旧脚本会被拒绝。首次升级按上文的临时脚本流程引入新版。Git 保留下载的对象包，减少写入历史对象目录的需要，同时禁用仓库钩子和子模块递归。直接执行仓库脚本时，获取上游和快进也会禁用 Git 钩子。继续使用严格策略的站点可省略启动器中的清单变量。

在维护窗口暂缓修改这些文件。启用清单后，脚本在预检时记录已放行的跟踪文件和 Git 报告的非冲突未跟踪文件，在数据库备份后重新核对清单与文件，在快进后再次核对原文件。比对包括原始字节、文件类型、权限和属主属组，符号链接核对其目标文本。不可读文件、特殊文件或嵌套仓库无法核对时中止。忽略文件仍检查上游路径冲突。默认备份目录中若有符合过期清理文件名的受保护文件，本次保留旧备份。暂存、分叉、隐藏索引标记、同名或父子路径冲突均须先人工处理。文件在快进后变动时，命令返回失败并保留当前现场，使用站外副本核对。

## 旧 Docker 首次升级

旧主密钥可能只在旧容器 `/var/www/epay-collection.key` 中。保持旧容器运行，按上面的步骤用已审查脚本预检和更新。快进之后、重建之前，脚本读取旧容器的 `EPAY_COLLECTION_KEY_FILE`，复制 32 字节文件至 `collection_keys` 持久卷，检查已有文件必须一致，并设置 PHP 服务用户与 0600 权限。缺失、冲突或无法确认状态都会中止重建。旧站需要商户运营迁移时，核对数据库备份后显式执行 `docker compose exec --user www-data app php scripts/merchant-operations-setup.php --apply`。

默认卷名为 `epay_collection_keys`，自定义名称使用 Compose 的 `EPAY_COLLECTION_KEY_VOLUME`。保全脚本通过 `docker compose config --format json` 确认卷名。仅有独立 `docker-compose` 命令的旧环境，应先核对实际卷名并显式导出 `EPAY_COLLECTION_KEY_VOLUME`。自定义应用容器名时设置 `EPAY_APP_CONTAINER`。卷内文件在新容器中的位置为 `/var/lib/epay-keys/collection.key`，位于网站根目录外。

数据库备份不包含主密钥。使用主机的备份工具，单独加密备份该卷，限制备份访问，并验证与数据库配套恢复。不要执行 `docker compose down -v` 或直接替换卷内密钥。

全新安装仍需按[商户通道部署说明](MERCHANT_CHANNELS.md)完成四项迁移；Docker 内推荐以 `--user www-data` 执行。collection 初始化可创建首个主密钥；已有 collection 配置但文件缺失时会拒绝生成新文件。

## 任务与提醒

Supervisor 管理 `collection-worker`：基础表和可读的 32 字节主密钥未就绪时等待，就绪后运行原生码监测与通知重试。异常退出自动重启。非 Docker 继续使用现有 systemd 单元或 `php scripts/collection-worker.php`。

独立 `subscription-worker` 每 5 分钟检查一次套餐提醒，每轮重新读取邮件配置。慢 SMTP 不再阻塞收款监测。Docker 自动管理两个进程；非 Docker 增加 `scripts/epay-subscription.service`（按部署位置调整工作目录），或单独运行 `php scripts/subscription-worker.php`。两个任务完成一轮后分别写入无敏感信息的心跳。后台原有“会员到期邮件通知”开关为启用状态、SMTP 可用且商户邮箱有效时，在 7/3/1 天提醒阶段及到期后分别发送。以商户、到期时间和阶段去重，失败 1 小时后重试；每次最多尝试 50 封。续期后的新到期时间重新计数。任务停机后只发送当前阶段，不补发所有错过阶段；到期超过 7 天不补发。邮件与数据库无法原子提交，崩溃时可能重复投递；这不影响收款和权益。

站内提醒即时计算，不依赖邮件开关。首页及“我的套餐”在到期前 7 天内和到期后显示提示。关闭购买或平台收月费账号缺失时，已有权益和最近 20 笔历史仍可查看。

## 异常付款与统计

后台“商户管理 → 套餐异常处理”核对 `review` 状态的已付款套餐。开通不同套餐会替换当前权益，按处理时起算已购月数；同套餐从当前有效期与现在的较晚时间累加。另一选项只登记已经完成的外部处理，必须提供凭证编号，不执行转账或退款。

处置需要管理员会话、CSRF、原因、影响确认及未变化的权益版本。订单、权益、事件和审计在事务内处理；重复提交、并发冲突或审计保存失败均拒绝变更。记录保留操作者、订单、金额、时间和前后权益；原因、凭证对商户可见。

工作台和商户收入统计只计算 `tid=0` 已付款业务订单，排除测试和平台业务。按日邀请返现依据历史订单凭证排除自助通道、商户 BEpusdt、新订阅付款和测试订单；原生码零费直收按账号归属与实收/入账金额相等判断，旧收费订单保留原返现路径。此规则不追溯追回既有返现，也不因商户后来换套餐而改变历史分类。

## 验证与发布边界

`tests/merchant-operations.php` 在独立 `epay_bepusdt_*test` MySQL 数据库验证处置、返现、历史、统计和提醒。`tests/docker-operations.sh` 只创建临时容器、卷和合成主密钥，检查重建后解密、权限、重启以及缺失/冲突拒绝。生产 Docker 镜像也会包含帮助文章。

无 SSL 证书时，从只读 Nginx 模板生成完整 HTTP 配置；证书到位后重启恢复 HTTPS 块。启动前执行 `nginx -t`，避免隐藏配置损坏。

代码推送、CI 和本地合成验收不代表生产已迁移或真实邮件已送达。部署后仍需确认通知进程、主密钥恢复能力、普通商户页面、实际邮件与商户主动的小额收款。当前仓库没有自动 Release/安装包流程，运行版本沿用 `3096` / 数据库版本 `2053`；扩展表由上述显式迁移维护。

## 订单凭证保留

48 小时未付款清理和管理员单笔、批量、按时间清理均保留订阅订单、商户直收快照、原生码账号关联订单、收款记录和通知凭证。已付款但通知未完成的订单同样保留。批量包含受保护订单时整批拒绝，请排除后重试；其他普通订单沿用原清理规则。当前不自动归档受保护凭证，运维需监控订单表增长。

## 新商户开通

启用自助通道后，默认组、未填结算资料且无历史业务订单的新商户首页显示开通指南。其他商户可从侧栏“开通收款指南”进入。四步分别读取权益、账号与测试、实际可用支付方式、已到账业务单的通知成功记录。购买关闭时显示说明并保留已有进度；不会更改旧套餐、审核资格或默认通道。

## 订阅运营看板

管理员在“商户管理 → 订阅运营看板”按最多 366 天查询已付款套餐订单，分别查看余额支付与外部支付确认额、续购、日汇总和套餐汇总。有效、7 天内到期、已到期及异常人数是当前状态，不受成交日期筛选影响。当前显示已付款状态的套餐成交，不代表会计收入、MRR 或支付机构结算到账；线下退款和已关闭的异常处理仍需凭证核对。到期名单按 20 条分页。

## 支付异常核对

先备份，再执行 `php scripts/payment-review-setup.php --apply`（Docker 加 `docker compose exec --user www-data app` 前缀）。仅增加核对审计。管理员与商户侧栏均有“支付异常核对”，商户只能操作自己的记录。支持按订单号查询、最近通知结果、核对原因和凭证登记；已付款的业务订单可重试通知，每次操作至少间隔 15 秒，重复提交不会再次执行。最近 5 次处理在订单下展示，完整审计保存在 payment_review。

BEpusdt 已有网关单号时可按原快照查单，核对单号、网络、地址及金额。查单仅提供证据，请在网关重发原始签名回调，系统继续按原验签链入账。没有网关单号时需到网关后台核对。登记原因不移除异常、不改变余额或付款状态。处理中断的审计先核对外部结果，再决定是否再次操作。

## 更新后自动验收

`bash epay.sh update --check`（别名 `update-check`）只检查升级条件。默认 fetch 会刷新 Git 对象与远端引用，`--no-fetch` 仅使用已有的 `origin/main`，也可用于正式 `update`。预检逐项显示分支差距、暂存及未暂存路径、与上游冲突或可保留的未跟踪文件。路径比较覆盖改名、文件与父子目录冲突以及会被上游占用的忽略文件。`assume-unchanged` 和 `skip-worktree` 即使在当前文件干净时也阻断更新。退出码 0 表示当前检出可快进或已是最新，非 0 时先按报告保全现场。

正式更新在预检通过且确有新提交时创建 `epay_db_*.sql.gz`。默认目录为 `backups/`。可将 `EPAY_BACKUP_DIR` 设为站点外已存在、当前用户可写的专用目录绝对路径，手动 `backup` 同样生效。临时文件、完整压缩包和 30 天保留清理均使用同一目录。宿主机和 Docker 都使用 `mysqldump --single-transaction --quick --no-tablespaces`，MySQL 8 应用库账号无需为导出表空间增加全局 `PROCESS` 权限。压缩成功后才发布完整备份。Docker 从 `.env` 读取 `DB_USER`、`DB_NAME` 和 `DB_PASS` 的单行字面值，支持引号和注释。需要变量展开或复杂转义的字段会提示核对。宿主机由站点用户的 PHP CLI 读取 `config.php`，调用本机 `mysqldump`。两条路径都经环境变量传递密码。备份后再次检查本地状态，按预检记录的提交快进。

Docker 随后保全主密钥、重建并在容器内以 `www-data` 运行 `scripts/health-check.php`。如果快进后在保全或构建步骤中断，保留旧容器，修复原因后依次完成 `bash epay.sh preserve-key`、`docker compose up -d --build` 和 `bash epay.sh verify`。宿主机直接运行同一 PHP 检查，root 且存在 `www-data` 时切换为该用户。可用 `systemctl status epay-collection.service epay-subscription.service` 查看常驻任务，按变更窗口重启任务、按站点实际单元名重载 PHP-FPM，再次执行 `bash epay.sh verify`。已快进的检出再次运行 `update` 会提示已是最新，运行验收须单独确认。

检查数据库版本、扩展表及字段、站点外主密钥和各类最近密文样本，并要求 collection 在 120 秒、subscription 在 660 秒内完成一轮。Docker 每次启动生成新的任务标识，旧容器心跳不能代替新进程验收。只有任务尚未就绪会每隔 5 秒重试，最多 13 次。Docker 和装有 `timeout` 的宿主机为每次检查设置 20 秒上限，其他宿主机直接运行 PHP。通知积压、已停止重试及超过 1 小时的通知单独提示，可从“支付异常核对”处理。Compose 也会定期运行同一检查。

`epay-update` 和 `epay update` 的退出码 0 表示对应预检、已是最新或完整更新成功；策略阻断、备份、快进、文件校验或更新后的运行验收失败返回 1。快进后失败时，HEAD 已经更新，命令会指明失败步骤。单独的 `verify` 中，0 表示必要检查通过（仍须阅读积压提示），1 表示安装、迁移、数据库或密钥检查失败，后台任务在重试后仍未就绪返回 2。解密只抽查各类型最近记录，外部网关、SMTP、真实收款和全量历史数据仍需独立核验。健康检查的数据库连接错误返回失败且不输出凭据，旧业务连接行为保持兼容。
