# 托管网关的只读 RPC 主备切换

适用基线为 BEpusdt v1.24.4 上游提交 `8a91be6a155c28cc07db18aaad0ecd06aae71582`，兼容本站已核验的 R4 扫描版本。部署时应基于在用的 R4 源码和匹配的内嵌静态文件构建。干净上游仅用于兼容测试，不能替代已含本地修复的网关。

## 启用条件

| 网络 | 网关内已有的主节点 | 备用 |
| --- | --- | --- |
| Ethereum / ERC20 | `https://ethereum-rpc.publicnode.com` | `https://eth.api.pocket.network` |
| BSC / BEP20 | `https://bsc-rpc.publicnode.com` | `https://bsc.api.pocket.network` |
| Polygon | `https://polygon-bor-rpc.publicnode.com` | `https://poly.api.pocket.network` |
| TRON / TRC20 | `grpc.trongrid.io:50051`，未配置 API Key | `tron-grpc.publicnode.com:443`，验证 TLS |

EVM 主节点可带一个末尾斜线。管理员原有的单节点设置仍然有效，其他地址、带密钥的 TronGrid 或其他网络不会加入此池。切换不改数据库、商户账号和付款路由，不新增后台开关。

* 只代理扫链及确认要用的读操作。EVM 先核对链 ID 与最新块时间，校验返回 ID、批次、区块或收据。备节点若把单项批次解包为对象，先还原数组再做校验。主备第一次读头并行检查，备用预热每条链在每个进程最多一次。
* TRON 校验创世块、链头新鲜度、指定块高和交易身份。沿用主节点原有无密钥 gRPC 连接方式。备用使用独立 TLS 连接，不转发调用者的元数据。
* 主节点报错、超时、限流或响应无效时，当前读请求最多转到备用一次。故障冷却依次为 30、60、120、240 秒，HTTP `Retry-After` 可延长等待，最多一小时。下次有请求且冷却已过时先验证主节点。回切需要实际读取成功。无请求时不会定时探测。日志的 `selected=0` 代表主节点，`selected=1` 代表备用。
* EVM 备用共用请求间隔，普通请求启动后至少等待 500 毫秒，批量请求后等待 1.5 秒。若两端都失败，错误交回扫描任务，R4 保留失败区间。回执失败状态不会因切换被改成成功。订单精确匹配、确认深度、回调及签名仍由原网关负责。

公共服务能看到来源 IP、公开区块、合约查询和链上交易哈希。不要用它们传递凭据、商户单号或签名。两家公共服务同时不可用时仍会延迟确认。重启会清空内存里的节点状态和扫描进度，原有回溯范围仍然适用。参考 [Pocket Network 网络和用量说明](https://docs.pocket.network/developers/supported-chains/) 和 [PublicNode TRON](https://tron.publicnode.com/)。

## 构建与检查

使用本地已准备好的网关源码树，保留其中的 `app`、`static`、`main`、`LICENSE` 和 Go 模块文件。准备工具检查四个接入文件的版本，只写入新的同级目录。上线还需单独核验全树基线与当前运行文件。

```sh
set -eu
export GOPROXY=off GOTOOLCHAIN=local GOWORK=off
python3 -IB patches/bepusdt/rpc-failover/prepare.py "$GATEWAY_SOURCE" "$BUILD_TREE"
cd "$BUILD_TREE"
go mod verify
go vet ./...
go test -mod=readonly -count=1 ./...
go test -mod=readonly -count=1 -race ./...
CGO_ENABLED=0 go test -mod=readonly -count=1 ./...
GOOS=linux GOARCH=amd64 CGO_ENABLED=0 go build -mod=readonly -buildvcs=false -trimpath \
  -ldflags '-X github.com/v03413/bepusdt/app.Version=v1.24.4-8a91be6-rpcpool1 -s -w -buildid=' \
  -o "$OUTPUT" ./main
```

默认测试只用合成数据和回环服务。若获准读取公共链，可在独立进程执行下列检查。用公开区块样本核对两端，模拟主端失败只发生在测试客户端，等待真实冷却时间再回切。不加载商户数据库，不创建订单、发起转账或回调。

```sh
EPAY_PUBLIC_READ_CHECK=1 go test -count=1 -timeout=210s -run '^TestPublicReads$' -v ./app/rpcpool
```

上线前核验 Epay 和网关都没有在途订单、待确认或待回调。保留原二进制和一致的 SQLite 快照并检查完整性。替换程序前再次核对。仅重启网关，对比进程文件、运行状态、配置和静态资源。验收失败时换回校验过的旧程序并重启，保留当前数据库，避免覆盖期间的新数据。
