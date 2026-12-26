# 彩虹易支付系统

**彩虹易支付系统** 由郑州追梦网络科技有限公司开发，是一款开源的免签约支付产品，能够帮助开发者一站式接入支付宝、微信、财付通、QQ钱包等多种支付方式，实现高效的支付集成。

---

## 功能特色

- **多渠道支付集成**：支持支付宝、微信、财付通、QQ钱包、微信WAP、银联等多种支付方式  
- **便捷的支付解决方案**：简化支付流程，支持快速集成和上线，提供完整的 API 接口  
- **后台管理和数据统计**：提供支付统计、代付统计、利润分析等多种后台管理功能  
- **安全可靠**：采用 RSA 公私钥验证，支持风控检测和黑名单管理  
- **插件扩展**：支持丰富的支付插件，可根据需求灵活扩展  
- **移动端优化**：全新的手机版支付页面，支持各种移动端支付场景  

---

## 更新日志

### 2026/12/26 · v3097

- 新增可选的 [MetaAPI 单商户钱包管理](docs/BEPUSDT_SUBSCRIPTION.md#metaapi-单商户钱包管理)。支持管理托管地址、创建测试单、查看到账及手动设置默认钱包。
- 默认未授权，保持现有商户支付和回调流程。两站需单独配置授权文件，数据库版本仍为 2053。

### 2025/11/10
1. 后台新增转账付款统计  
2. 付款页面新增最近付款人按钮  
3. 支持开启分账失败的订单 24 小时后重试  
4. 支付通道支持设置开放时间段  
5. 新增订单小票打印功能  
6. API 接口增加参数，可限制买家身份证号 / 姓名 / 最小年龄（仅支持支付宝官方接口）

### 2025/10/23
1. 修复微信收付通合单支付确认结算  
2. 修复轮询情况下订单偶尔支付通道错乱的问题  
3. 未支付订单清理时间调整为 48 小时  

### 2025/09/27
1. 微信小程序支付前支持获取手机号码  
2. 投诉单兼容关联多个订单的情况  
3. 部分支付插件增加关闭订单接口  

---

## Docker 部署

### 环境要求

- Linux 服务器（Ubuntu/Debian/CentOS）
- Git、Docker 和 Docker Compose。请由管理员预先安装并确认当前账号有容器操作权限。

### 新服务器一键部署

```bash
# 1. 克隆仓库
git clone <your-repo-url> /opt/epay && cd /opt/epay

# 2. 交互式配置数据库并启动容器
bash epay.sh init
```

初始化向导会依次询问：
- 站点域名
- HTTP/HTTPS 端口
- MySQL root 密码、数据库名、用户名、密码、表前缀

完成后自动启动容器并输出访问地址。

### 管理命令

```bash
bash epay.sh update --check    # 查看部署模式、分支关系、本地修改和冲突路径
bash epay.sh update            # 预检通过后备份、快进并验收
bash epay.sh verify            # Docker 或宿主机只读运行验收
bash epay.sh init              # Docker 首次部署
bash epay.sh preserve-key # 重建前保全旧容器的收款主密钥
bash epay.sh backup    # 手动备份数据库，可用 EPAY_BACKUP_DIR 指定站点外目录
bash epay.sh restart   # 重启服务
bash epay.sh logs      # 查看实时日志
bash epay.sh status    # 查看运行状态
bash epay.sh ssl       # 配置 SSL 证书
bash epay.sh down      # 停止所有服务
```

### Docker 与宿主机更新

原生 PHP/MySQL 站点按[宿主机启动器说明](docs/MERCHANT_OPERATIONS.md#宿主机的一条更新命令)一次性配置后，管理员可在任意目录执行：

```bash
epay-update --check             # 预检，默认刷新 origin/main
epay-update --check --no-fetch  # 离线核对缓存的 origin/main
epay-update                     # 预检、数据库备份、快进、校验文件和运行状态
```

以站点用户操作时也可以链接到自己的 bin 目录。例如 `bash /var/www/epay/epay.sh install-cli --bin "$HOME/bin/epay-update"`。链接名为 `epay-update` 时直接进入 `update`，链接名为 `epay` 时保留 `epay update` 等子命令。目录须已存在并在 PATH 中。安装器支持 `--dry-run`，默认目标为 `/usr/local/bin/epay`，保留已占用的路径。

**旧脚本可能把 `update --check` 当作正式更新。** 先运行 `bash epay.sh --help` 确认帮助中有 `update-check`。首次引入新版脚本和保留现场定制的做法见[运维步骤](docs/MERCHANT_OPERATIONS.md#现场保全与首次引入预检)。

```bash
cd /var/www/epay
bash epay.sh update --check              # 默认 fetch origin/main，仅刷新 Git 元数据
bash epay.sh update-check --no-fetch     # 完全离线，使用上次获取的 origin/main
bash epay.sh update                      # 重新预检，再执行正式更新
bash epay.sh verify                      # 也可单独验收当前运行状态
```

预检返回 0 表示当前 `main` 已是最新或可以快进，且本地文件符合更新策略。默认要求跟踪文件干净。宿主机可用 `EPAY_UPDATE_KEEP_LIST` 指向站点外受限清单，逐个允许与上游无重叠的已审核未暂存修改。其余非冲突未跟踪文件保留在原处。暂存改动、隐藏索引标记、本地独有提交及路径冲突均阻断更新。已是最新时跳过备份和更新，运行状态由 `verify` 单独确认。

- **宿主机**。仅有 `config.php` 时自动选择 `host`。以站点用户执行更新和备份。管理员的启动器先切换到 `www-data`，再进入仓库脚本。PHP CLI 读取数据库配置，本机 `mysqldump` 导出，快进后运行共享健康检查。systemd 常驻任务和 PHP-FPM 的重载由运维安排。
- **Docker**。仅有 `.env` 时选择 `docker`。两份配置共存时，只读查询 `EPAY_APP_CONTAINER`（默认 `epay-app`），容器已创建即可识别。无法确认时，请显式使用 `EPAY_DEPLOY_MODE=host bash epay.sh update --check` 或 `EPAY_DEPLOY_MODE=docker`，并将同一模式用于正式更新。脚本在数据库容器中备份（`EPAY_DB_CONTAINER` 默认 `epay-db`），快进后先保全旧容器收款主密钥，再重建并以 `www-data` 验收。

默认数据库备份位于 `backups/epay_db_*.sql.gz`。设置 `EPAY_BACKUP_DIR=/var/backups/epay` 后，手动备份和更新备份都写入这个预先创建的站点外专用目录。请单独加密备份站点配置与收款主密钥。扩展迁移需显式执行，步骤和验收范围见[商户运营说明](docs/MERCHANT_OPERATIONS.md#更新后自动验收)。

### SSL 证书配置

```bash
# 方式一：通过 CLI 工具
bash epay.sh ssl
# 按提示输入证书和私钥文件路径

# 方式二：手动复制
docker cp epay.pem epay-app:/etc/nginx/ssl/epay.pem
docker cp epay.key epay-app:/etc/nginx/ssl/epay.key
bash epay.sh restart
```

### 从现有服务器迁移

```bash
# 1. 在旧服务器导出数据库
mysqldump -u root -p epay > backup.sql

# 2. 在新服务器初始化
cd /opt/epay && bash epay.sh init

# 3. 导入数据
docker exec -i epay-db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -u root -- "$MYSQL_DATABASE"' < backup.sql
```

### 架构说明

```
docker-compose.yml
├── epay-app (Nginx + PHP 8.3 FPM)
│   ├── 项目代码挂载 /var/www/epay
│   └── SSL 证书挂载 /etc/nginx/ssl
└── epay-db (MySQL 8.0)
    └── 数据持久化 Docker Volume
```

**关键设计：**
- `.env` 通常被 Git 忽略。当前仓库跟踪 `config.php`，现场修改默认阻断更新。宿主机可在核对该路径后将它加入保留清单。
- MySQL 数据通过 Docker Volume 持久化，容器重建不丢数据
- `update` 命令执行前自动备份数据库，备份文件保留 30 天
- 内置 Cloudflare Real IP 识别和 HTTPS 检测

### 文件说明

| 文件 | 说明 |
|------|------|
| `Dockerfile` | PHP 8.3 + Nginx Alpine 镜像定义 |
| `docker-compose.yml` | App + MySQL 服务编排 |
| `epay.sh` | CLI 管理工具（init/update/backup 等） |
| `.env.example` | 环境变量模板，复制为 `.env` 使用 |
| `docker/nginx.conf` | Nginx 站点配置（含 Cloudflare + SSL） |
| `docker/php.ini` | PHP 运行参数 |
| `docker/entrypoint.sh` | 容器启动脚本，自动生成 config.php |
| `docker/supervisord.conf` | Nginx + PHP-FPM 进程管理 |

---

## 打赏二维码

如果你觉得对你有帮助，欢迎打赏支持 ❤️

### 微信打赏
<img src="https://cdn.nodeimage.com/i/kgpolIW90QcsVO85dhO0li6ZDj40KttH.webp" width="180" />


---

## 商户包月与自配支付通道

商户购买包月服务后，可自行配置支付宝、微信、QQ、易支付兼容网关、支付宝收款码及 BEpusdt。管理员管理套餐与平台月费收款，无需为每位商户录入收款密钥。具体支持模式、显式迁移步骤和权限边界见[商户支付通道说明](docs/MERCHANT_CHANNELS.md)。

## 开发协作与决策记录

改动前先查阅[能力地图](docs/FEATURE_MAP.md)，核对真实入口、权限、实现与测试，再按[决策记录流程](docs/AGENT_NOTES.md)记录非平凡取舍。仓库已接入 project-decision-kit 1.0.1；开发机安装 Python 3.9+ 和 Bun 后，执行 `python3 .agents/workflow.py doctor` 检查安装，执行 `bash .agents/verify-notes.sh` 校验工具完整性和笔记。业务测试及生产验收仍按各模块要求执行。

## 用户帮助中心

用户中心点击“帮助中心”，或访问本站 `/index.php?doc=help`，可按分类阅读、搜索操作步骤。支付通道、支付宝收款码、USDT / USDC 收款和套餐页面也提供对应教程入口，未登录用户同样可以阅读。

仓库内可从[帮助目录](docs/help/README.md)或[第一次使用](docs/help/start.md)开始。22 篇本地教程覆盖套餐、支付宝与微信配置、密钥、BEpusdt、网站接入、通知验签、退款和排障；另有[支付FM的 97 篇来源索引](docs/help/sources.md)。教程按本项目实际功能编写，原站专属的收费、软件和接口已标注适用范围，不直接作为本站操作流程。

## BEpusdt 商户包月接入

商户可在用户中心自行配置 BEpusdt，按套餐开通 USDT / USDC 多网络直收。请先阅读[配置、迁移与验收说明](docs/BEPUSDT_SUBSCRIPTION.md)；升级代码不会自动开通套餐或迁移数据库。上游基线见[外部上游追踪](docs/UPSTREAMS.md)。

## 推荐插件

推荐使用 **Bepusdt** 插件进行 USDT / USDC 多网络收款。
Bepusdt 是适用于彩虹易支付系统的稳定币收款插件，收到的货币直接转入商户钱包，不经过任何第三方。

**插件开源地址**：  
🔗 [https://github.com/v03413/bepusdt](https://github.com/v03413/bepusdt)

---
