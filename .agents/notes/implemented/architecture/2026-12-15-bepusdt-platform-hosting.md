# Agent Note: BEpusdt 平台托管与商户自有双模式

Status: implemented

## Problem

只有收款钱包的商户无法使用原来要求自备网关的接入方式。多个商户共用一个 BEpusdt 实例时，必须区分谁可以操作网关、每笔订单付到哪个地址，以及关停网关后凭什么确认已付款订单。

## Existing capabilities and impact

既有订阅网关笔记和多币种笔记与本决定部分重叠。前者定义直收资金归属、订阅权益和订单密文，后者定义 12 个币种网络和每个组合的默认账号。双模式复用这两组契约。通用支付通道的共享名额和支付核对的查单证据仍由原服务维护。[订阅网关](2026-10-09-bepusdt-merchant-subscription.md) · [多币种网络](../feature/2026-10-09-bepusdt-multichain.md) · [通用通道](2026-10-09-merchant-payment-channels.md) · [支付核对](../feature/2026-10-09-payment-review.md)

商户管理自己 UID 下的子通道。管理员从后台“支付接口”管理单个托管实例。支付 API、插件收银台、签名通知和业务通知重试继续使用同一订单号。[商户 API](../../../../user/bepusdt_api.php) · [管理员 API](../../../../admin/bepusdt_platform_api.php) · [能力地图](../../../../docs/FEATURE_MAP.md)

## Decision

平台网关的 Token 使用独立用途 `bepusdt-platform` 并绑定 UID 0。托管账号保存绑定商户 UID 的模式标记密文。管理员保存配置、探测、启停均有独立 CSRF 和操作审计。商户看到的平台信息只包含当前可用的网络。凭据轮换使平台版本递增、托管暂停，并清除托管账号的到账验收。探测绑定发起时的版本与密文，15 秒内只允许一次尝试。撤销单个网络会使该网络上的托管账号版本递增，重新开放后须再次测试。[平台网关服务](../../../../includes/lib/BepusdtPlatform.php)

托管订单总是向上游传入商户指定的非空地址。自有网关继续允许使用本人的钱包池。BEpusdt v1.24.2 的 `CreateTransaction` 把 `req.Address` 交给构单过程，`BuildTrade` 对显式地址仅使用该钱包计算金额。EVM 地址在存储、响应核对、查询和交易去重时统一小写。TRON 和 Solana 保留 Base58 大小写并校验解码长度。经核对的本地上游引用为 `bepusdt/releases/v1.24.2`，提交 `d4d3239780270227fc43ef9f210456b7395a3044`。[网络目录](../../../../includes/lib/BepusdtNetwork.php)

钱包按 `(family, normalized_address)` 登记归属，InnoDB 主键和行锁将同一钱包的并发登记串行化。一个商户可在不同 EVM 链复用地址。托管账号还有 `(trade_type, normalized_address)` 唯一键，归档才释放该账号占用的组合。在途订单独立保留钱包归属。迁移按原账号 ID 顺序回填，遇到跨 UID 冲突则回滚回填，供管理员核对后重跑。原始账号、订单密文和链上凭证保留。[地址归属](../../../../includes/lib/BepusdtAddress.php) · [数据库定义](../../../../install/bepusdt.sql) · [幂等迁移](../../../../scripts/bepusdt-setup.php)

下单在事务中锁定当前配置、核对套餐和路由，并写入 `creating` 及加密快照。事务提交就是该订单进入在途的分界。HTTPS 在提交后执行，超时进入待核对。快照绑定账号版本、托管凭据版本、网络和指定地址。回调使用原始快照处理付款，只有当前版本的测试单可以更新 `tested_at`。业务通知在到账事务提交后投递。平台月费和余额充值仍通过平台自己的收款通道。[收款账号](../../../../includes/lib/BepusdtAccount.php) · [创建与回调](../../../../includes/lib/BepusdtGateway.php)

## Alternatives considered

- 只支持商户自有网关可以将实例运维完全交给商户，但只有钱包的商户仍需负责扫链和保持网关在线。
- 将统一 Token 复制到每个商户配置可以沿用原表单，却扩大凭据读取面，也让一次轮换变成多份密钥的协调操作。
- 让平台钱包池自动分配托管地址可以减少填写步骤，但客户可能付到商户没有指定的钱包。上游已支持明确的订单地址，因此托管模式将它作为必填项。

## Consequences

商户可以选择共享网关或自己的网关，客户付款均直达商户钱包。管理员能够按网络暂停新单。创建结果未知时，钱包归属要保留到订单核清。站点需备份主密钥，运营者在同一实例轮换 Token 前须排空旧订单和回调重试，因为上游发送通知时使用当时的实例 Token。小额回调验证收款路径，钱包私钥持有证明需单独的地址签名机制。[运行说明](../../../../docs/BEPUSDT_SUBSCRIPTION.md)

## Verification

- 本地 PHP 8.3.37 / MySQL 8.0.46 实跑 `tests/bepusdt-subscription.php` 共 480 项。覆盖旧库重复迁移、两个 PHP 进程争用地址、Base58 精确比较、托管唯一性、探测与凭据轮换交错、旧测试和新验收隔离、平台暂停和历史管理员回调。[双模式用例](../../../../tests/bepusdt-platform.php) · [多网络用例](../../../../tests/bepusdt-multichain.php)
- 签名支付请求经过实际商户 API、插件收银台和 HTTP `pay.php` 回调。离线协议桩核对指定地址、通知签名和重复投递。支付核对使用原实例查单，账务状态由签名通知更新。验证覆盖真实 PHP/MySQL、环回 HTTP 和合成交易。
- 同环境通过商户通道 108 项、支付核对 36 项、RuntimeHealth 16 项、帮助中心 724 项、商户运营 42 项、开通引导 12 项、订单保留 14 项和原生码 80 项。检查 CI 同步覆盖管理端、商户端和网关端入口。[BEpusdt CI](../../../../.github/workflows/bepusdt-subscription.yml) · [运行健康检查](../../../../tests/runtime-health.php)
