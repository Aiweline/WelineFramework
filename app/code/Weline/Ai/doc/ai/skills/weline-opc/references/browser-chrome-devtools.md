# OPC 外部 Chrome：chrome-devtools-mcp（不抢焦点）

> **2026-11-02 起默认通道改为 ego lite（用户指定：Postiz 不需要，改成 ego 直接操作）。**
> 社媒发布、渠道核验、发布能力预检一律走 `ego-browser`（`ego_doctor` → `ego_recall` → `ego_run` → `completeTaskSpace(keep:false)`）；
> 本文件只在用户**明确点名 Chrome**、或既有渠道 playbook 写死 Chrome 契约时参考，不再作为 OPC 默认浏览器通道。

## 为什么

用 AppleScript `activate` / 切前台标签操作用户 Chrome 会**抢 OS 焦点**，打断用户。OPC 连接已登录外部 Chrome 时，一律走 **chrome-devtools-mcp**（Cursor MCP 命名空间 `user-chrome-devtools`）。

## 连接之前先找复用（硬）

Chrome 对每一条新的调试连接都要单独点一次「允许」，而且不会记住。所以**任何** `list_pages`、点击、填写、脚本之前，先找已经存在的那一条，不要先连。

共享记录只有这一份：`~/.cursor/chrome-devtools-grant.json`。

1. **先读这份记录。** 看 `owner_pid` 是否还在（进程存在）、`socket` 文件是否还在。
2. **记录有效就只复用。** 只调用已经挂上的 MCP `user-chrome-devtools`。禁止 `puppeteer.connect`，禁止直连记录里的 `ws_endpoint` 或 `127.0.0.1:9222`，禁止再起 `chrome-devtools-mcp`，禁止 `--autoConnect`，禁止再开新的 `--wsEndpoint`。
3. **记录没有，或主人进程已死：** 仍然禁止自己连 `9222`。只调用 MCP `chrome-devtools`（启动器 `chrome-devtools-reuse.mjs`）。启动器自己桥接；真没有连接时才由它申请一次。
4. MCP 工具失败或 `list_pages` 为空：停，记 blocker。**禁止**改走 CDP / `puppeteer` / 页面脚本直连来「凑合」。那会再弹一次「要允许远程调试吗」。
5. 禁止去点顶栏「在设置中关闭」。那会拆掉这条已有连接。顶栏「自动测试软件正在控制 Chrome」留着，它不是每一次都要点的授权。

`~/.cursor/mcp.json` 的 `chrome-devtools` 必须走启动器（已接上则不要改回裸 `--autoConnect`）：

```json
"chrome-devtools": {
  "command": "/opt/homebrew/bin/node",
  "args": ["/Users/weline/.cursor/plugins/local/my-opc-os/scripts/chrome-devtools-reuse.mjs"],
  "startup_timeout_sec": 120,
  "tool_timeout_sec": 180
}
```

原先写在参数里的 `--filesystemRoot` 仍由启动器原样转给那一个主人进程，不要为每个会话再抄一份 `--autoConnect`。

启动器自己决定：记录可用就桥接；没有可用记录时，才读本机 `DevToolsActivePort` 接上已允许的调试口，再没有才 `--autoConnect` 一次。

## 标准操作顺序

0. 读 `~/.cursor/chrome-devtools-grant.json`。有效则只复用，见上一节。
1. `list_pages` — 找目标 URL（如 `search.google.com/search-console`）。
2. `select_page` — **`bringToFront: false`**（硬）。
3. 核验登录身份（页内账号指示 / `evaluate_script` 读可见邮箱），站点规则要求的身份必须匹配（FCDC：`zhentianzhidi@gmail.com`）。
4. 用 `take_snapshot` / `evaluate_script` / `click` / `fill` 等完成读写；导出证据落到站柜 `data/seo/…` 或 `opc/dispatch/…`。
5. 全程禁止：`osascript` activate、System Events 键鼠抢控、默认 `bringToFront: true`。

## 与其它 Browser 通道的分工

| 通道 | 用途 |
|------|------|
| **`user-chrome-devtools`** | OPC：GSC、已登录 Google/社媒/后台（用户外部 Chrome） |
| **`cursor-ide-browser`** | 工程/验收：本机 `127.0.0.1` 店面等；默认不抢焦点 |
| AppleScript / `osascript` activate | **禁止**作为 OPC 默认路径 |

## 失败策略

- MCP 未就绪 / `list_pages` 空 → 记 blocker。不要改用 activate，也不要自己 `puppeteer.connect` 或直连 `9222`。
- 身份核验失败 → 停手，不打开/不改 GSC 可变状态。
