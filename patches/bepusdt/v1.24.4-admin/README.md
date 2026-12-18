# BEpusdt v1.24.4 管理后台首屏

[模板补丁](admin-loading.patch)只改上游 `web/index.html`。旧页面请求不存在的 `/assets/css/loading.css`，占位元素也没有样式。修复后使用主样式已经包含的 `.loading-page > .dc-loader`。Vue 挂载时会替换 `#app` 内的占位元素。无需新增路由或改动收银台。

## 应用和复测

在 Epay 仓库根目录执行。需要本机已有的上游 Git 对象、Node.js 25、pnpm 10 及对应的离线缓存。以下命令只在临时副本构建后台。

```sh
set -eu
pack="$PWD/patches/bepusdt/v1.24.4-admin"
work="$(mktemp -d)"
python3 -IB "$pack/verify.py" patch
git --no-lazy-fetch archive 8a91be6a155c28cc07db18aaad0ecd06aae71582 web | tar -x -C "$work"
git -C "$work" apply --whitespace=error-all "$pack/admin-loading.patch"
(
  cd "$work/web"
  pnpm install --offline --frozen-lockfile --ignore-scripts --shamefully-hoist
  pnpm run build:prod
)
python3 -IB "$pack/verify.py" dist --dist "$work/web/dist"
node "$pack/playwright_verify.cjs" --dist "$work/web/dist" --out-dir "$work/shots"
```

浏览器检查需要本机可解析的 `playwright` 模块和已安装的 Chromium，可通过 `NODE_PATH` 和 `PLAYWRIGHT_EXECUTABLE_PATH` 指定。测试以本地文件响应请求，暂缓主模块，检查桌面、手机和窄屏动画，再放行主模块检查登录页。截图和检查结果保存在指定的输出目录。

用未修补的构建产物作为 `--dist` 输入时，静态引用和浏览器检查都应退出 1。修复后均应退出 0。旧路径仍不提供文件，页面不再请求它。

## 网关构建边界

按上游发布流程将 `web/dist/` 内的构建结果复制到同一版本独立网关源码的 `static/secure/`，再编译 `./main`。静态文件由 Go 编译时嵌入。只改 HTML 源文件不会更新现有二进制。此补丁可独立于 EVM 扫描补丁应用。
