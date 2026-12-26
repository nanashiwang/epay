# Agent Note: MetaAPI 单商户钱包与测试验收

Status: implemented

## Problem

商户在 MetaAPI 控制支付入口，在 Epay 维护收款地址。跨站管理需要区分谁可改收款方、哪笔到账证明当前地址可用，以及谁决定开放充值。

## Decision

沿用[托管和自有双模式](2026-12-15-bepusdt-platform-hosting.md)的托管账号、名额、版本和订单快照。新[服务端入口](../../../../epay-wallet.php)只授权一个商户，独立密钥绑定域名、商户和请求时效，共享文件去重。响应绑定请求随机数。[管理操作](../../../../includes/lib/HostedWallets.php)复用账号事务、审计、验收、默认路由。测试和业务到账分区展示，验收不会直接开放收款。

## Alternatives considered

- 复用支付签名可少配一份文件，但会把改收款方的能力交给所有已有支付客户端。
- 在 MetaAPI 复制账号和回执便于查询，但无法在 Epay 的同一事务内检查地址版本、名额与默认账号。

## Verification

隔离 MySQL 的[钱包用例](../../../../tests/bepusdt-wallet.php)覆盖跨商户、过期、重放、未验收、默认变更、旧版本、测试/业务到账和权限撤销。MetaAPI 客户端经过本机 PHP 入口交叉验证。真实上链和生产配置不在验证范围内。

## Consequences

该授权能改变单个商户的默认收款方，必须独立保管和撤销。所有 PHP 进程需共享支持锁的重放记录。外部调用超时后先重读状态，不能推断写入失败。见[运维说明](../../../../docs/BEPUSDT_SUBSCRIPTION.md)。
