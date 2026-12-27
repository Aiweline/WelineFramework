# Weline 面板全量 Provider 化与页面速度/规范体检实施计划

- 文档状态：**已实施并完成真实浏览器功能验收**（2026-12-25 实施落地；实施实录见文末 §15）
- 归属模块：`Weline_DeveloperWorkspace`
- 协同模块：`Weline_Framework`、`Weline_Server`、`Weline_Seo`、`Weline_Visitor`、`Weline_I18n`、`Weline_Maintenance`、`Weline_Payment`、`Weline_Frontend`、`Weline_Theme`、`Weline_FileManager`
- 决策来源：需求人原始诉求 + `grill-me` 8 轮单题裁决（见 §1 决策锁定表）+ 仓内源码逐项取证
- 适用范围：前台/后台店面与开发工具面板（`weline` 面板，内部 DOM id `#dev-tool-panel`）

---

## 1. 决策锁定表（后续实施不可偏离）

| 编号 | 决策项 | 已定结论 |
|---|---|---|
| D1 | 穿章与签章的界限 | **穿章**（`w_fpc_pierce` / `w_weline_fpc_pierce`，安装级开发人员身份证明 + FPC 穿透凭证）是面板唯一凭证；**签章**（worker 工作证明，`weline-api-worker.js` 的 scope session / `signing_secret` 请求签名）属于底层通信协议，不拿来代替面板鉴权，也不改动它。 |
| D2 | 取消独立 token 与面板会话 | 彻底删除 `dev_tool.panel.token` / `dev_tool.panel.token_hash`、Visitor 的 `visitor/panel/access_token` / `visitor/panel/access_token_hash` 及对应后台配置 UI；删除 `w_weline_panel` 会话 Cookie 与 `panel/session` 换票接口。水合请求每次都直接校验穿章，无状态、不落库、不签发面板会话。轮换穿章密钥立即吊销所有已打开面板。 |
| D3 | DEV 与 PROD 门禁 | **开发模式**（`DEV` / `DEBUG` / `WLS_DEV_MODE`）：免穿章，敲 `weline` 直接吊起。**生产模式**：取消 `enable_in_prod` 开关，只要站点存在穿章密钥（`FpcPierceStamp::readSecret() !== ''`）就注入极简引子；敲 `weline` 时先从 URL query 取穿章，无则弹窗手填；**验证穿章成功后才加载壳并挂载 `#dev-tool-panel` 到 DOM**，失败面板根本不出现在 DOM 中。 |
| D4 | 穿章携带与存储 | 后续水合请求统一用一个参数 `w_fpc_pierce`（BinQuery 中即 `params.w_fpc_pierce`），由壳 `ctx.query()` 自动附加；公共 QueryProvider 基类统一在 descriptor 声明（防 422）并校验。同时兼容请求外层 URL query 穿章与 HttpOnly 穿章 Cookie（即「携带穿章请求」）。手填/验证通过的穿章存 **`sessionStorage`**（按 origin 隔离，刷新/跳页/冷加载复刷不丢，关闭标签页即清，支持手动「退出授权」清除），绝不写 `localStorage`、绝不写穿章 Cookie、不往普通业务页面 URL 拼章。 |
| D5 | Tab 全量 Provider 化 | 面板所有 Tab（含现有内建 Tab、扩展一级 Tab、二级子 Tab）全部由归属模块的 `PanelTabProvider` 提供 JSON manifest。JS/CSS 在 Tab 激活时才按需异步加载；每个 Tab 使用独立容器，不再共抢 `#dev-tool-content`。 |
| D6 | 数据接口收口 | 所有 Tab 数据请求统一 `ctx.query()` → `Weline.Api` → **各模块自己的 BinQuery `QueryProvider`**（内部复用本模块 Service）。废弃 `developer_workspace` 的 `PANEL_ROUTES` 白名单桥、仅供面板用的旧 REST 接口和裸 `fetch`；删除 `BrowserBusinessRequestRules` 对 `weline-panel-visitor.js` 的裸 fetch 豁免。 |
| D7 | 速度体检归属与打分 | 「速度体检」Tab 壳、跑分流程、定位/高亮、复制与通用指标采集归 `Weline_DeveloperWorkspace`；具体检查规则通过 `PageAuditRuleProvider` 由各模块提供。第一期做**即时体检** + **冷加载刷新复测**，只报真实指标值（红黄绿阈值）与规则通过率，**不伪造 Google 0–100 分**；真 Lighthouse 节流跑分只预留 `runner` 接口。 |
| D8 | 测试与定位交互 | 点「开始测试」→ 面板收起 → 右下角弹出可拖动的「体检小浮卡」，支持「上一处 / 下一处」直接逐条滚动定位并高亮，一键复制元素 / 选择器 / 问题 / AI 修复清单，全程不必重新展开面板；点「展开结果」才重新展开面板看完整列表。 |

---

## 2. 现状源码取证（为什么必须重构而不是只加一个 Tab）

1. **引子不纯**：
   - `DeveloperWorkspace/Observer/DevToolPanelObserver.php::renderLazyPanelLoader()`（约 `:515`）输出 `data-weline-panel-bootstrap` 内联脚本，但脚本内 `l()` 会立即插入 `dev-tool-panel-loader.js`（约 46KB，`x.async=false`），即页面加载即拉取 46KB JS，并未等到用户敲 `weline`。
   - `dev-tool-panel-loader.js` 的 `restorePanelFromState()` 在 `localStorage['dev-panel-state'].collapsed === false` 时自动展开面板，并可能自动武装 `tpl-perf` / `trace`（约 `:822`），污染测速。
2. **扩展 Tab 三套写法并存**：
   - **Hook 双文件注入**：`Weline_DeveloperWorkspace::backend::partials::dev-tool-panel::tabs-after` 塞按钮，`search-areas-after` 塞搜索区、`<template>`、`<style>`、`<script>`。涉及 `developer`、`i18n`、`wls`、`wls-probes`。`Server` 的 `search-areas-after.phtml` 已达 1356 行。
   - **壳 HTML 跨请求缓存 300 秒**：`DevToolPanelObserver::renderPanel()`（`panelHtmlCache` + `payloadStore->set('panel', ...)`）把整个壳含扩展 HTML 一起缓存，缓存 key 未包含语言 locale，存在跨语言文案串味风险。
   - **业务页面内联面板脚本**：`Weline_Seo` 的 `HeadRenderer::renderSeoPanelTabBootstrap()` 在每页内联 JS 注册 `seo` Tab（`inspector.js` 本体虽在点击 Tab 时才懒拉，但内联引导每页都在）；`Weline_Visitor` 的 `VisitorPanelBootstrapHtmlService` 在每页内联两大段 `<script>` 注册 `visitor` Tab 并挂报告队列。
   - **全局队列与定时器重试**：`__WELINE_PANEL_TAB_QUEUE__`、`WelinePanel.registerTab`；高级维护二级子 Tab 依赖 `window.WelineAdvancedMaintenance.registerChild`（由 Maintenance 定义全局）和 `setTimeout(registerChild, 50)` 无限重试（`Maintenance` 与 `Payment` 的 DevRelay）。
3. **壳硬编码与共享容器冲突**：
   - 所有 Tab 共用 `#dev-tool-content`，互相 `innerHTML = ...` 覆盖。
   - `dev-tool-panel-loader.js::normalizeTabReport()`（约 `:866`）写死 `wls` / `seo` / `visitor` 的 `contractVersion`。
4. **数据接口分散与裸 fetch 欠账**：
   - `DeveloperWorkspaceAdminQueryProvider` 内维护硬编码 `PANEL_ROUTES` 白名单转发 REST。
   - `Visitor`（`/api/visitor/rest/v1`）和 `Server`（`/server/test/wls-performance-panel`）面板用裸 `fetch`，`weline-panel-visitor.js` 靠 `BrowserBusinessRequestRules` 的特批豁免绕过 `weline_api_not_raw_fetch`（规则/30 §9）。
   - `BinQueryGateway::validateParams()` 与 `FrontendQueryGateway::validateParams()` 对未在 descriptor 声明的参数直接抛 422 `Unknown BinQuery param`。
5. **可直接复用的资产**：
   - `TemplateInspectorQueryProvider`（`template_inspector`）：已示范「QueryProvider + `DeveloperAccessPolicy` / 面板门禁 + 前端 `Weline.load('api')`」模式。
   - `template-inspector.js`：已有 `<!--w-tpl:...-->` 模板来源注释区间解析、`find(element)` 反查 `.phtml` 链、`locate()` 滚动居中 + 高亮框 + 4 秒 pin、复制。
   - `Seo/view/statics/seo-inspector/inspector.js`：已有图片缺 `width/height` 检查（约 `:4150` 段）与 `collectResourceTimingIssues()` 大 JS/大 CSS/弱压缩资源检查（约 `:4083`、`:4170` 段）——只是目前与 SEO 揉在一起且无元素级定位。
   - 后台已有穿章管理来源：`Server/Service/Fpc/FpcPierceStampAdminService.php` 的 `status()['secret']`、`rotateAndPublish()`；`FpcPierceStamp` 明文密钥存于 `env: wls.fpc_pierce_secret` 或 `generated/framework/fpc_pierce_secret`（0600）。

### 2.1 穿章的副作用（必须时刻牢记）

- `Framework/Http/Fpc/FpcPierceStamp.php`：校验的是固定 64 位 hex 密钥（`hash_equals`），无自带过期时间，直到 `rotateSecret()`。
- `PierceStampFpcBypassProvider`：请求 query 或 Cookie 任一带有效穿章 → `bypass_serve_and_publish`（FPC 不命中也不写入）。
- `Server/Security/WorkerPolicyKernel.php::isPiercePass()`：L4 只认 query/Cookie 穿章；命中后跳过 `shared_ban`、清除本连接 IP 封禁并放行攻击规则扫描。
- `w_weline_fpc_pierce` Cookie 是 **HttpOnly**（JS `document.cookie` 读不到）。
- 结论：**绝不能在面板鉴权时写 `w_weline_fpc_pierce` Cookie 或给业务页面 URL 拼穿章**，否则开发者浏览的每个页面都穿透 FPC，测不到真实访客 FPC HIT 速度。穿章只放在面板自身的 BinQuery POST 参数（body 内，不进 URL、不进访问日志 query、不触发 L4 穿章豁免与页面 FPC bypass）。
- 手填的穿章放在 BinQuery body `params.w_fpc_pierce` 时，WLS L4 `isPiercePass` 看不到它（不豁免限流/封禁）——这更安全；错章请求也自然受 WLS 常规防爆破限流约束，无需自建锁表。

---

## 3. 总体目标架构

### 3.1 三层异步水合模型

```text
[Layer 0 业务页面 HTML]
  仅 1 个内联引子（<=1.5KB，零外链、零网络请求）
  - 只做：监听键盘词 weline（排除输入框/输入法组合中/修饰键）+ window 事件 weline-panel:open
  - 特殊分支：检测到 sessionStorage 冷加载复测标记时 → 不自动展开面板、不预拉壳、不武装 trace
  - 不含任何 Tab HTML / template / 内联业务脚本 / 其他模块 bootstrap

       │ 用户敲 weline（或显式调起事件）
       ▼

[Layer 1 鉴权门 + 壳水合（Shell Hydration，一次性）]
  DEV  → 直接异步加载 shell.js + shell.css → 挂载壳 DOM
  PROD → URL ?w_fpc_pierce 或 sessionStorage 候选穿章 → verifyPierce 校验
         （无候选则弹「输入穿章」模态框，支持粘贴纯 hex 或带 w_fpc_pierce 的完整 URL）
         校验通过 → 存 sessionStorage → 才加载 shell.js + shell.css 并挂载壳 DOM
         校验失败 → 面板 DOM 不出现，仅模态框报错
  壳挂载后 → 拉空骨架（Tab 条为空）→ 调 BinQuery panelManifests 拿 JSON manifest 列表 → 按 order 渲染按钮

       │ 用户点击某 Tab（或 activateTab(id)）
       ▼

[Layer 2 Tab 水合（Tab Hydration，按需）]
  按 manifest.entry.js / entry.css 懒加载静态资源（URL 级 Promise 缓存，只执行一次）
  → 为该 Tab 建独立 <section data-weline-panel-tab="id"> 容器
  → 调 bundle 注册的 mount(root, ctx)
  → Tab 内部统一调 ctx.query(op, params) → 该模块自己的 BinQuery QueryProvider 拉数据渲染
  → 切走触发 AbortController（ctx.signal）取消在途请求，LRU keep-alive 最近 3 个 Tab，超出调 unmount
```

### 3.2 为什么双层 Provider

1. **Tab 层 Provider**（`PanelTabProvider`）：每个一级/二级 Tab 由归属模块声明「我是谁、排第几、图标、JS/CSS 资源地址、数据 QueryProvider 名、允许的 operation 白名单、多语言文案、report 契约版本」。
2. **检查规则层 Provider**（`PageAuditRuleProvider`）：在「速度体检」这一个 Tab 内部，图片规则由媒体/主题模块供、JS/CSS 规则由前端模块供、服务端指标由 Server 供，避免 `DeveloperWorkspace` 硬编码其他模块的规范细节。

### 3.3 模块依赖安全铁律（防止模块禁用导致编译崩溃）

- **`QueryProvider` 会被 `framework:compile` 全量编译，不看 DeveloperWorkspace 模块是否启用。**
  - 因此，所有模块面板 QueryProvider 共用的 `AbstractPanelQueryProvider` **必须放在 `Weline_Framework` 模块内**（`Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider`），绝不能放在 `DeveloperWorkspace` 目录让外模块跨模块继承。
  - 该基类校验穿章只依赖 Framework 自身的类：`Weline\Framework\Http\Fpc\FpcPierceStamp`、`Weline\Framework\Runtime\DeveloperAccessPolicy`（均常驻），不引用 `DeveloperWorkspace` 的 Service 类。
- `PanelTabProviderInterface` / `PageAuditRuleProviderInterface` 只被 `DeveloperWorkspace` 自己的 Registry 实例化消费，可安全放在 `DeveloperWorkspace/Interface/`（与 `SitemapUrlProviderInterface` 放 `Seo` 同一模式）。

---

## 4. Provider 契约与文件落点

### 4.1 Extends 声明

新建 `app/code/Weline/DeveloperWorkspace/extends.php`（同时新建 `extends.md`，缺 `extends.md` 会被 `ExtendsScanner` 记 warning）：

```php
<?php

declare(strict_types=1);

return [
    'type' => 'module',
    'documentation' => 'extends.md',
    'extends' => [
        'PanelTabProvider' => [
            'path' => 'extends/module/Weline_DeveloperWorkspace/PanelTabProvider',
            'interface' => 'Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface',
            'description' => 'weline 面板一级/二级 Tab 清单 Provider。',
            'required' => false,
            'multiple' => true,
        ],
        'PageAuditRuleProvider' => [
            'path' => 'extends/module/Weline_DeveloperWorkspace/PageAuditRuleProvider',
            'interface' => 'Weline\DeveloperWorkspace\Interface\PageAuditRuleProviderInterface',
            'description' => '速度/规范体检规则 Provider（各模块提供自己的检查项）。',
            'required' => false,
            'multiple' => true,
        ],
    ],
];
```

注意：`framework:compile` 不负责重建 `generated/extends.php`。新增/修改 `extends.php` 或 `extends/` 目录实现后，必须执行 `php bin/w extends:rebuild`（生成 `generated/extends.php` 只由工具写，禁止手改）。

### 4.2 `PanelTabProviderInterface`

位置：`app/code/Weline/DeveloperWorkspace/Interface/PanelTabProviderInterface.php`

```php
namespace Weline\DeveloperWorkspace\Interface;

interface PanelTabProviderInterface
{
    /**
     * 只返回可 JSON 序列化的清单元数据，禁止返回 HTML 或 <script> 字符串。
     */
    public function getManifest(): array;

    /**
     * 只做轻量同步判断（模块开关、area 前后台匹配）。
     * WLS 运行时探测等耗时检查放到 QueryProvider 激活后异步查。
     *
     * @param array{area: string, locale: string, is_backend: bool} $context
     */
    public function isAvailable(array $context): bool;
}
```

`getManifest()` 返回键约定：

| 键 | 类型 | 说明 |
|---|---|---|
| `id` | string | Tab 唯一 ID，如 `speed-audit`、`developer`、`wls` |
| `parent` | ?string | 二级子 Tab 填父级 `id`（如 `maintenance-advanced`），一级为 `null` |
| `module` | string | 归属模块名（如 `Weline_Server`） |
| `title` | string | 当前语言译文（PHP `__()` 或 `InlinePhraseMarker::plain()`） |
| `icon` | string | 面板既有图标名 |
| `order` | int | 排序权重（沿用现有视觉顺序） |
| `areas` | string[] | `['frontend']`、`['backend']` 或 `['frontend', 'backend']` |
| `entry` | array | `{ js: string, css: string }`，用 `PublicStaticUrl::fromModuleSource()` 生成，确保 PROD 静态镜像路径正确 |
| `query_provider` | string | 本 Tab 数据对应的 BinQuery provider 名（`ctx.query` 强制绑定它） |
| `allowed_operations` | string[] | 允许前端调用的 operation 白名单（壳侧校验，越权直接拒绝） |
| `contract_version` | string | 本 Tab report 契约，如 `weline-panel-wls/v1` |
| `command` | string | 如 `weline-panel:wls` |
| `labels` | array | 本 Tab UI 词条字典（当前语言），避免 JS 写死文案 |

### 4.3 `PageAuditRuleProviderInterface`

位置：`app/code/Weline/DeveloperWorkspace/Interface/PageAuditRuleProviderInterface.php`

```text
getRuleManifests(): array  // 一个 Provider 可声明本模块的一组规则
  每条规则包含：
  - id: string              // 如 'image-explicit-dimensions'
  - group: string           // 'images' | 'javascript' | 'css' | 'vitals' | 'server' | 'seo'
  - title: string           // 当前语言
  - description: string
  - level_when_hit: string  // 'critical' | 'warning' | 'notice'
  - modes: string[]         // ['instant'] 或 ['instant', 'cold']
  - entry: { js: string }   // 规则前端函数包静态地址（PublicStaticUrl）
  - server_provider?: string // 可选：需要服务端补充证据时的 QueryProvider 名
  - server_op?: string       // 对应 operation 名（会被该规则 manifest 合并进速度体检 allowed_operations 或经专用桥白名单放行）
```

规则前端函数包加载后通过 `window.__WELINE_PANEL_AUDIT_RULE_DEFINE__(ruleId, ruleFn)` 注册：

```text
async function ruleFn(ruleContext) → RuleResult
```

- `ruleContext` 提供：`document`、排除选择器（自动排除 `#dev-tool-panel`、右下角浮卡、高亮层、引子标记）、预采集好的 `perf`（navigation / resource / paint / buffered observer 数据快照）、`runtimeMeta`（`mode`、`fpcMode`、`viewport`、`requestId`）、`labels`。
- `RuleResult` 包含：`ruleId`、`status`（`'pass' | 'fail' | 'warn' | 'info' | 'na'`）、`metrics`（`[{label, value, unit, threshold, level}]`）、`items`（`Finding[]`）。
- 浏览器不支持某 PerformanceObserver 类型（如 `longtask`）时返回 `status: 'na'` 并在 UI 标注「当前浏览器不支持采集」，禁止伪造 0ms 通过。

### 4.4 两个 Registry

- `DeveloperWorkspace/Service/Panel/PanelTabProviderRegistry.php`
- `DeveloperWorkspace/Service/Panel/PageAuditRuleProviderRegistry.php`
- 读取 `ExtendsData::getExtendedBy('Weline_DeveloperWorkspace')`，由 ExtendsRegistry 保证源模块启停过滤；用 `ObjectManager::getInstance($class)` 实例化并 `instanceof` 校验。
- 同 `id` 被两个 Provider 声明：抛 `RuntimeException` 并写错误日志（禁止静默覆盖导致随机归属）。
- 按 `order` 升序、同 `order` 按 `id` 稳定排序；父级 `parent` 指向不存在的 Tab ID 或形成环时写日志并忽略该子项（或降级为一级末尾并告警，推荐忽略并在测试环境抛异常）。请求内 memoize，不写业务类跨请求私有静态缓存。

---

## 5. 穿章鉴权与公共 QueryProvider 基类设计

### 5.1 `PanelAccessService` 重构（`DeveloperWorkspace/Service/PanelAccessService.php`）

保留对外契约 `DeveloperAccessProviderInterface`（`canAccessPanel(?Request)`、`canAccessApi(?Request)`、`shouldInjectBootstrap()`、`hasActivePanelSession()`、`canAccessRawHttp(string)`）不变，内部改为纯穿章：

```text
isDeveloperMode(): bool
  = (defined('DEV') && DEV) || (defined('DEBUG') && DEBUG) || (defined('WLS_DEV_MODE') && WLS_DEV_MODE)

shouldInjectBootstrap(): bool
  - DEV/开发模式：true（即使尚未生成 pierce secret，本机开发也能打开）
  - 生产：FpcPierceStamp::readSecret() !== ''（只读，不写文件、不查 DB、不查 SystemConfig）
  - 穿章密钥生成放在安装/升级阶段调 FpcPierceStamp::ensureSecret() 兜底，热路径只读已有 secret

canAccessPanel(?Request $request = null): bool
canAccessApi(?Request $request = null): bool
  1. isDeveloperMode() → true
  2. FpcPierceStamp::readSecret() === '' → false
  3. FpcPierceStamp::hasValidStamp(queryArray($request), HTTP_COOKIE) → true 或 false

// 供 QueryProvider 基类在拿到 $params['w_fpc_pierce'] 后显式调用（也可放公共静态校验器）：
canAccessWithExplicitPierce(?Request $request, ?string $explicitPierce): bool
  1. isDeveloperMode() → true
  2. secret 为空 → false
  3. explicitPierce 非空且为字符串：
       统一 strtolower(trim($explicitPierce)) 后与 readSecret() 做 hash_equals（注意 FpcPierceStamp
       原生 query 分支不做 strtolower，显式参数这里要规范化为小写 hex 再比对，并校验 ctype_xdigit/长度格式）
  4. 若 explicitPierce 为空：回落 canAccessApi($request)（认外层 URL query 或 HttpOnly Cookie）

hasActivePanelSession(): bool
  - 语义改为「当前请求带有有效穿章 Cookie」：FpcPierceStamp::isValidRequest(HTTP_COOKIE, [])（或 Cookie 头校验）
  - 不含「DEV 恒 true」，与原有接口契约注释一致

canAccessRawHttp(string $rawRequest): bool
  - 去掉 token / w_weline_panel 分支；解析 raw request 的 query 与 Cookie 头调 FpcPierceStamp::hasValidStamp
  - DEV 模式 true
```

删除的旧方法/属性：`DEFAULT_COOKIE_NAME`、`SESSION_TTL`（及面板 cookie 相关 `cookieName()`）、`tokenMaterials`、`configuredTokenHashKeys`、`configuredPlainTokenKeys`、`appendMaterial`、`configValue` / `systemConfig`（顺带去掉每次鉴权读 SystemConfig 的潜在 DB/缓存开销）、`verifyToken`、`verifyTokenHash`、`authenticateToken`、`authenticate`、`issueSession`、`hasValidSession`、`hasValidSessionCookie`、`sessionSigningKey`、`authorizeSessionRequest`、Bearer / `X-Weline-Panel-Token` 分支。

### 5.2 公共基类 `AbstractPanelQueryProvider`（放 Framework）

位置：`app/code/Weline/Framework/Service/Query/Provider/AbstractPanelQueryProvider.php`

职责：让任何模块只需实现白名单操作表和业务处理函数，即可自动获得「descriptor 声明 `w_fpc_pierce` + 执行前统一鉴权 + 剥离敏感参数」。

伪代码：

```php
namespace Weline\Framework\Service\Query\Provider;

abstract class AbstractPanelQueryProvider implements QueryProviderInterface
{
    final public function execute(string $operation, array $params = []): mixed
    {
        $operations = $this->panelOperations(); // ['listTabs' => ['mode'=>'read','description'=>..., 'params'=>[...]], ...]
        if (!isset($operations[$operation])) {
            throw new \InvalidArgumentException('Unsupported panel operation: ' . $operation);
        }

        // 常驻 Worker 铁律：Request 必须执行时现取，不可构造器缓存跨请求对象
        $request = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Framework\Http\Request::class);
        $pierce = isset($params['w_fpc_pierce']) && is_scalar($params['w_fpc_pierce'])
            ? (string)$params['w_fpc_pierce'] : null;

        if (!$this->checkPanelPierceAccess($request, $pierce)) {
            return [
                'success' => false,
                'code' => 'panel_pierce_invalid',
                'message' => (string)__('穿章无效或未授权'),
            ];
        }

        // 业务参数里剔除穿章，避免进入业务 SQL/日志/响应
        unset($params['w_fpc_pierce']);
        return $this->handlePanelOperation($operation, $params);
    }

    private function checkPanelPierceAccess($request, ?string $pierce): bool
    {
        // 1. DEV/DEBUG/WLS_DEV_MODE 直接放行（与本机开发模式一致）
        // 2. $request 已有有效外层 query / HttpOnly Cookie 穿章（调 DeveloperAccessPolicy::canAccessApi($request)）放行
        // 3. $pierce 非空：规范化小写后与 FpcPierceStamp::readSecret() 做 hash_equals
        // 其余一律 false（DeveloperWorkspace 未启用时，2 在 PROD 为 false，但 1/3 仍能独立正确工作）
    }

    final public function getDescriptor(): array
    {
        $ops = [];
        foreach ($this->panelOperations() as $name => $def) {
            $params = $def['params'] ?? [];
            // 统一覆盖注入可选参数，结构上杜绝 BinQuery/FrontendQuery validateParams 422
            $params['w_fpc_pierce'] = [
                'type' => 'string',
                'required' => false,
                'description' => (string)__('开发人员穿章'),
            ];
            $ops[] = [
                'name' => $name,
                'description' => (string)($def['description'] ?? $name),
                'frontend' => true,       // 店面无后台登录态需可调用
                'external' => false,      // 绝不对外开放
                'auth' => 'any',          // 鉴权由基类 canAccessApi + 穿章承担（与 TemplateInspector 同模式）
                'mode' => $def['mode'] ?? 'read', // 纯读 read；改开关状态 write
                'params' => $params,
                'returns' => $def['returns'] ?? ['type' => 'map'],
            ];
        }
        return [
            'provider' => $this->getProviderName(),
            'name' => $this->getProviderTitle(),
            'module' => $this->getProviderModule(), // 返回子类所在模块名，不硬编码 DeveloperWorkspace
            'operations' => $ops,
        ];
    }

    abstract protected function panelOperations(): array;
    abstract protected function handlePanelOperation(string $operation, array $params): mixed;
    abstract protected function getProviderTitle(): string;
    abstract protected function getProviderModule(): string;
}
```

补充规则：
- `w_fpc_pierce` 在 query 中进入 body 参数，**禁止**为带面板操作的 BinQuery 开启 `BinQueryCache` 公开缓存（`external=false` 本身也不会生成 CDN 规则）；前端 `ctx.query` 调用必须带 `{silent: true, keepBusinessResult: true}`。
- 每个模块一个或少数几个内聚的面板 QueryProvider（见 §9 迁移矩阵），避免为每个小按钮建一个 Provider。
- 增加 Framework 单测：遍历所有 `extends/module/Weline_Framework/Query/` 下继承该基类的编译后 descriptor（通过 `QueryProviderRegistry` 或 `query:help` 结果），断言全部含 `w_fpc_pierce`、 `external === false`、`frontend === true`。

### 5.3 前端唤起与「验证成功才出现面板 DOM」流程

1. 引子属性只带非敏感配置：`data-weline-panel-bootstrap="1"`、`data-dev-mode="0|1"`、`data-api-base="..."`（可选，走 BinQuery 后基本不用）、`data-no-extract="true"`。**引子里不带 token、不写 `window.WelinePanel` 对象。**
2. DEV（`data-dev-mode="1"`）：直接异步加载 `shell.js` + `shell.css`（URL Promise 缓存）→ 挂载 `#dev-tool-panel` 到 `body` → 拉 manifest。
3. PROD（`data-dev-mode="0"`）：
   - 候选穿章优先级：`sessionStorage['weline_panel_pierce']` → `location.search` 的 `w_fpc_pierce` 参数。
   - 有候选：调 BinQuery 校验（用一个最小公开的校验通道：可在 `developer_workspace` 提供 `verifyPierce` 操作，但该操作自身的 `w_fpc_pierce` 参数就是要验的候选穿章，`execute` 里基类若直接因错章返回 `panel_pierce_invalid` 就能区分「穿章错」与网络错误；**注意**：基类统一拦截错章返回 `success:false, code:panel_pierce_invalid` 正好可当 verify 结果，无需单独免鉴权后门）。
     - 校验通过 → 把该穿章值写入 `sessionStorage['weline_panel_pierce']` → 加载 `shell.js`/`shell.css` → 挂载面板 DOM。
     - 校验失败 → 若候选来自 `sessionStorage` 或 URL，清除 `sessionStorage` 中失效值 → 弹出「输入穿章」对话框。
   - 无候选：直接弹「输入穿章」对话框。
4. 对话框 UX（遵守 `no_native_js_dialogs`，不用 `window.prompt/alert/confirm`）：
   - 纯 DOM 模态框（支持 Escape 关闭、Enter 提交、焦点圈定、`aria-live` 错误提示）。
   - 输入兼容三种格式：64 位 hex 密钥本体、`w_fpc_pierce=xxxx` 串、或完整 URL（前端 `new URL(...)` 或正则提取 `w_fpc_pierce` 参数值后再提交）。
   - 提示语：「请填写开发人员穿章（可在后台 → FPC / 穿透签章管理中复制，或粘贴带 `w_fpc_pierce` 的访问链接）」。当前有后台登录态时可附后台 FPC 穿章管理页链接。
   - 验证失败只在此对话框内红字报错，**`#dev-tool-panel` 绝不被创建**。
5. `sessionStorage` 键规范：
   - `weline_panel_pierce`：验证通过的穿章原值（按站点 origin 隔离，浏览器关闭该标签页即销毁）。
   - 面板头部提供「退出授权」小按钮：清除 `sessionStorage['weline_panel_pierce']`、清空面板内存穿章、销毁面板 DOM（下次敲 `weline` 重新走门禁）。
   - 绝不写 `localStorage` 存穿章，绝不写 `w_weline_fpc_pierce` Cookie。
   - 冷加载复测（选「访客 HIT 口径」时）：刷新目标 URL 临时去掉 query `w_fpc_pierce`，但 `sessionStorage` 中的穿章保留，因此面板复测结束后验证水合请求照常可用。

### 5.4 `hasActivePanelSession` 与内存翻倍（`DevToolMemoryLimitBootstrap`）

- `Framework/Runtime/DevToolMemoryLimitBootstrap.php` 现在预检 `$_COOKIE['w_weline_panel']` 再调 `hasActivePanelSession()`。
- 改造为预检 `FpcPierceStamp::COOKIE_NAME`（`w_weline_fpc_pierce`）及 `_w` 后缀键存在，再调 `hasActivePanelSession()`（校验穿章 Cookie 有效）。
- 这样只有带穿章 Cookie 的开发者请求才会放大 `memory_limit`（DEV 环境 `isDeveloperMode` 不使 `hasActivePanelSession` 恒真，防止本地全站请求翻倍 OOM 的老问题）。
- 对「手填穿章 + `sessionStorage`」会话：页面普通请求不带穿章 Cookie，不全局抬内存；只有 `db/explain` 或完整 SQL trace 拉取等明确重内存的 `QueryProvider` 方法内部临时上调 `memory_limit` 并在 `finally` 恢复原值（Worker 进程不残留放大）。

### 5.5 `DevToolMemoryLimitBootstrap` 与 `TemplateSourceMarker` / 在线翻译不受影响项

- `TemplateSourceMarker` 的 Cookie 签名本身就用 `FpcPierceStamp` 密钥 HMAC，不依赖 `w_weline_panel`，继续有效。
- `TemplateInspectorSession` 目前开启模板标记时 `setCookie(FpcPierceStamp::COOKIE_NAME, ensureSecret(), ...)`（HttpOnly）——**保留还是调整要审慎**：开启模板标记后浏览器带穿章 Cookie 浏览页面会穿透 FPC（现状如此，标记关闭时它只清除「自己签发的穿章」，见开发日志 2026-12-24 记录）。本计划保持 `TemplateInspectorSession` 现有行为不改动，并在文档注明「开启模板标记本身属于显式诊断模式，会穿透 FPC；测速前冷加载流程会提示或处理」。
- 冷加载复测前，`prepareColdRun` 服务端操作通过 `Set-Cookie` 清除 `TraceGate` 的 panel trace Cookie 与 `tpl-perf` Cookie（HttpOnly 只能由服务端响应头清，JS 清不了）。模板来源标记若处于开启态，在冷加载复测弹确认说明「当前已开启模板来源标记（会穿透 FPC/注入注释），将先关闭再复测以保证访客口径纯净」，确认后调 `template_inspector.stop` 关闭再刷新，测完提示用户原状态。

---

## 6. 异步水合壳与 Tab bundle 契约

### 6.1 静态壳资源（取代 `/panel` 返回 HTML）

- 新建：
  - `app/code/Weline/DeveloperWorkspace/view/statics/panel-shell/shell.js`
  - `app/code/Weline/DeveloperWorkspace/view/statics/panel-shell/shell.css`
  - （可选拆轻量引导器 `panel-shell/boot.js`，仅鉴权与拉壳用，控制在 ~8KB 内）
- 壳只含纯 UI 骨架代码，不含任何业务数据，是公开静态资源（经 `PublicStaticUrl` 带版本号或构建戳）。因此**不再需要 `GET /panel` 拉 HTML 壳**，也彻底告别 300 秒跨请求 HTML 缓存。
- 壳注入 DOM 用 `document.createElement('template')` 解析静态模板或直接 `createElement` 构建，外部脚本加载一律用 `loadScriptOnce(url)`（动态创建 `<script src>`，`onload/onerror` 管理 Promise map，失败清缓存允许重试）和 `loadStyleOnce(url)`（`link[rel=stylesheet]`）。
- **禁止** `innerHTML = ...` 后取出 `<script>` 再 `appendChild` 执行的旧 `executeScripts` 模式。
- 全局 `window.WelinePanel` 只在壳成功加载并鉴权后定义，避免未授权生产页面暴露 `WelinePanel` 内部句柄（`PaymentServiceContractsTest` 等关于未授权不暴露的检查按新语义更新）。

### 6.2 Tab bundle 注册契约

各模块的 Tab JS 放各自 `view/statics/panel-tabs/<tab-id>.js`（CSS 同目录 `<tab-id>.css`），IIFE 形式，无构建依赖：

```javascript
(function (window, document) {
  'use strict';
  // 避免重复执行守卫由壳 loadScriptOnce 负责；bundle 内用唯一注册回调名
  function define(definition) {
    if (typeof window.__WELINE_PANEL_DEFINE__ === 'function') {
      window.__WELINE_PANEL_DEFINE__('wls', definition);
    }
  }
  define({
    mount: function (root, ctx) { /* 渲染本 Tab 骨架并 ctx.query(...) */ },
    unmount: function (reason) { /* 清理本 Tab 独占的页面级资源 */ },
    report: function (ctx) { return { /* 可序列化数据 */ }; }
  });
})(window, document);
```

### 6.3 `ctx` 上下文对象（壳注入每个 Tab）

| 成员 | 签名 / 行为 |
|---|---|
| `id` / `module` | 当前 Tab ID 与归属模块 |
| `root` | 当前 Tab 专属容器 `<section data-weline-panel-tab="...">`，**不使用全局 `#dev-tool-content` 互相覆盖** |
| `signal` | `AbortController.signal`，切换卸载/关闭面板/重新加载时 `abort()`，旧异步响应落地前先检查 `signal.aborted` 防止写进新页面 |
| `labels` | manifest 下发的当前语言词条 |
| `query(operation, params)` | ① 检查 `operation` 在 `manifest.allowed_operations` 内（不在直接 reject，防 Tab 越权调用其他模块接口）；② 从内存/sessionStorage 自动合并 `w_fpc_pierce`（仅非 DEV 或存在时）；③ 调 `window.Weline.load('api')` → `api.resource(manifest.query_provider)[operation](mergedParams, {keepBusinessResult:true, silent:true, requestTimeoutMs: ...})`；④ 若返回 `code === 'panel_pierce_invalid'` 或 HTTP 401/403，清掉失效 sessionStorage 穿章、触发壳的重新验证穿章流程并抛可读错误 |
| `collapse()` | 收起面板为边缘触发钮，状态只记内存/sessionStorage（不写跨会话自动展开） |
| `expand()` | 展开面板并保持当前 Tab |
| `switchTab(tabId)` | 切换 Tab（如 SEO 桥接跳 SEO Tab） |
| `locate(targetPayload)` | 调用共享定位/高亮器（见 §8.5） |
| `copy(text)` | `navigator.clipboard.writeText`，失败降级并明确返回错误，不静默吞错 |
| `publish(data)` | 聚合到 `window.__WELINE_PANEL_REPORT__` / `script#weline-panel-report` |

### 6.4 二级子 Tab（`parent`）统一渲染

- 壳从 `panelManifests` 结果中先画一级 Tab（`parent == null`），某一级 Tab 存在子项（`parent === id`）时在其容器内顶部渲染二级子 Tab 栏（按 `order` 排序）。
- 子项 JS/CSS 同样在该子项首次点击时才水合；子项拥有各自的子容器与 `ctx`。
- 彻底废弃 `WelineAdvancedMaintenance.registerChild`、`__WELINE_ADVANCED_MAINTENANCE_CHILDREN__` 和 `setTimeout(..., 50)` 重试。

### 6.5 Report 契约去硬编码

- 删除 loader 中的 `normalizeTabReport()` 对 `wls`/`seo`/`visitor` 的硬编码分支。
- 改为：壳执行 `report(options)` 时，只汇总**已挂载过/有缓存报告**的 Tab（默认绝不为了汇总报告去静默加载全部未打开 Tab 的业务包）；仅当调用方显式传 `{tabs: ['seo']}` 且传 `{hydrate: true}` 时才按需水合并执行该 Tab 的 `report(ctx)`，每个 Tab 超时上限（如 5s）隔离，单个失败只记录该 Tab error 不拖垮整份报告。
- 输出统一写 `window.__WELINE_PANEL_REPORT__`、`<script id="weline-panel-report" type="application/json">` 并派发 `weline-panel:report` 事件，每段按 manifest 的 `contract_version` / `command` 写入，外层沿用 `weline-panel-console/v1`。

---

## 7. Trace、FPC 缓存与「绝不干扰前端」防护

### 7.1 引子绝不预载 JS、绝不自动展开、绝不自动武装 Trace

- 删除 `renderLazyPanelLoader()` 里 `l()` 立即插入 `dev-tool-panel-loader.js`（46KB）的逻辑。引子内联代码只做键盘词与自定义事件监听；命中后才插入第一个外链 `<script src=".../panel-shell/boot.js">`（动态 `<script>` 默认 async，非 parser 阻塞）。
- 删除/禁用 `restorePanelFromState` 自动展开面板及自动 `setTplPerfOverlay(true)` / `ensureDocumentTraceCapture()` 行为（`localStorage` 只用于非敏感 UI 尺寸偏好，不保存跨会话自动展开或自动武装诊断态）。
- **取消壳打开即自动 `setTraceRecording(true)` 的旧行为**（现有 `openLoadedPanel()` 会自动写 Trace HttpOnly Cookie 武装 `TraceGate::isArmed()`，导致 SQL/模板/Event 全链路额外计时，开着面板测速等于边踩油门边测油耗）。改为在「耗时统计」Tab 里提供显式开关「开启服务端 Trace 追踪（下次刷新采集）」，由该 Tab 的 QueryProvider 调 `TraceGate::issuePanelTraceCookie` 开关。

### 7.2 普通访客请求绝不写 Trace 存储（生产取消 `enable_in_prod` 后的阻断级修复）

- 现状 `DevToolPanelObserver::shouldStoreTracePayload()` 在 `!Runtime::isPersistent()`（非 WLS 常驻的 PHP-FPM 部署）直接 `return true`——非 WLS 环境下**每个请求**都写 trace 存储。
- 若生产所有有 pierce secret 的站都注入引子，必须同步收紧：
  - `shouldInjectBootstrap()`（页面是否有引子）**绝不作为** `TraceGate` 武装或写 trace 存储的条件。
  - 仅在以下情况写 trace 存储：① `TraceGate::isArmed()`（已通过有效穿章显式开启追踪）；② 请求带 `X-Weline-Trace: 1` 且 `canAccessApi` 穿章校验通过；③ 配置的采样率 `dev_tool.panel.wls_trace_sample_rate > 0`（默认保持 `0.0`）。
  - 删除 `!Runtime::isPersistent() → return true` 分支。
- 引子输出前检查 `$panelAccess->shouldInjectBootstrap()` 与 `TraceGate::shouldSkipForCurrentRequest()`；未授权访客请求除了 `</body>` 前拼一段静态字符串（唯一变量是不带请求私有数据的静态属性）外，不查 SystemConfig、不查数据库、不写 SharedCache。

### 7.3 修掉 FPC 缓存里旧 `data-request-id` 与「Trace 读一次就删」

- **现状问题**：
  - 引子带 `data-request-id="<生成时requestId>"`，FPC 缓存叶若保存它，后续 HIT 页面拿到的是旧 requestId；loader 又拿它查 `trace?id=...`。
  - 现有 trace 存储语义是「成功读取后删除」（`DevToolPanelObserver` 类注释第 40 行明确说明）→ 同 FPC 页面第二个标签页/第二个开发者再查就空了。
- **计划修正**：
  1. `DevToolPayloadStore` 的 trace 读取拆出**非破坏性 `get`**（读到不删，统一靠 300s TTL 过期），新的 trace 查询 `QueryProvider` 只用非破坏读取。若旧 REST 仍调用旧删除式方法，一并改为非破坏（TTL 已兜底，删除无必要）。
  2. 缓存写入侧与命中侧配合：在 FPC HTML 落盘/缓存前剥离引子标签里的 `data-request-id`（或在 FPC 缓存准入前处理），FPC 命中输出时在该标签上替换/补写**当前请求的 `TraceGate::ensureRequestId()`**（限定只替换 `data-weline-panel-bootstrap` 标签片段，用单次有界字符串处理，不跑全 HTML DOM 解析）；未开 trace 的 HIT 请求在「耗时统计」里如实提示「本次响应为 FPC 缓存命中，未生成服务端 Trace，可开启追踪后刷新」，不拿旧 ID 冒充当前 trace。
  3. 同步检查 `Framework/Runtime/TelemetryBroadcaster.php::containsDevToolMarkup()`：现在它检查 `id="dev-tool-panel"` 或 `window.__WELINE_REQUEST_ID__=`，新引子不再有 `__WELINE_REQUEST_ID__`，改为同时识别 `data-weline-panel-bootstrap`（同步更新 `TelemetryBroadcasterTest`），保证有引子的响应不被遥测误判走非预期分支。
  4. 若线上 nginx `.br` 直出磁盘 HTML 层存在把引子固化进 `.br` 的路径，需在实施 P3 真机验收时用 `curl` 两次连续请求比对返回 HTML 中的引子 `data-request-id` 是否为各自响应的 `X-Weline-Request-Id`（若磁盘静态层无法逐请求替换，则将 `requestId` 改为前端从当次响应的 `Server-Timing` 头读取——在 `Server-Timing` 增加 `w-reqid;desc="..."` 并由 FPC HIT 路径写入；实施前先做一次磁盘 `.br` 直出实测决定走 HTML 替换还是 `Server-Timing` 读取）。**验收标准写死：面板查到的 trace requestId 必须等于本次文档请求的 `X-Weline-Request-Id`。**

---

## 8. 「速度体检」详细设计

### 8.1 位置与命名

- 一级 Tab：`id = 'speed-audit'`，标题 `速度体检`，`order = 15`（紧跟「耗时统计」10，排在「框架」20 前）。
- Provider：`DeveloperWorkspace` 的 `SpeedAuditTabProvider`。
- 数据 QueryProvider：`DeveloperWorkspace` 新建 `SpeedAuditQueryProvider`（provider 名 `speed_audit`，继承 Framework 的 `AbstractPanelQueryProvider`），负责：
  - `listRules`：汇总 `PageAuditRuleProviderRegistry` 当前可用规则 manifest（含各规则包 JS URL 与词条）；
  - `serverEvidence`：返回 FPC 状态、缓存/压缩响应头提示、本次 `requestId` 关联的 trace 摘要（若存在）；
  - `prepareColdRun`：服务端下发 `Set-Cookie` 关闭 trace/tpl-perf HttpOnly Cookie，返回清理成功确认。

### 8.2 检查规则矩阵（各模块 `PageAuditRuleProvider` 提供）

Provider 文件放 `<源模块>/extends/module/Weline_DeveloperWorkspace/PageAuditRuleProvider/<Name>RuleProvider.php`，对应规则前端函数包放 `<源模块>/view/statics/panel-audit-rules/<group>.js`。

| 归属模块 | 规则 ID | 判据（对标 PageSpeed/Lighthouse 与仓内硬规则） | 定位对象 |
|---|---|---|---|
| `Weline_FileManager` / `Weline_Theme`（按图片组件归属定主 Provider，`FileManager` 为主） | `image-explicit-dimensions` | `<img>` 缺 HTML `width` 或 `height`；检查计算样式/`aspect-ratio`/`height:auto` 是否形成稳定比例（对齐 `image_explicit_width_height_css`） | `<img>` |
| `Weline_FileManager` | `image-aspect-ratio-mismatch` | `width`/`height` 属性比与 `naturalWidth/naturalHeight` 偏差 >10% 且无合理 `object-fit` | `<img>` |
| `Weline_FileManager` | `image-modern-format` | 大于阈值的 PNG/JPG 建议 WebP/AVIF（结合 `transferSize`/`decodedBodySize`） | `<img>` |
| `Weline_Theme` | `image-offscreen-lazy` | 首屏折叠线以下 `getBoundingClientRect().top > innerHeight` 的 `<img>` 未标 `loading="lazy"`（排除当前激活轮播图） | `<img>` |
| `Weline_FileManager` | `image-oversized-delivery` | `naturalWidth` 远大于渲染宽×DPR（如 >2 倍）或图片传输字节超预算 | `<img>` |
| `Weline_Frontend` | `render-blocking-script` | `<head>` 内 `<script src>` 无 `defer`/`async` 且非 `type="module"`（含第三方同步脚本）；正文巨型内联脚本提示 | `<script>` 标签 |
| `Weline_Frontend` | `render-blocking-stylesheet` | `<link rel="stylesheet">` 非 `media="print"`/非匹配 media 的阻塞样式表；`@import` 链 | `<link>` 标签 |
| `Weline_Frontend` | `static-asset-weight-compression` | 从 SEO `inspector.js` 迁来 `collectResourceTimingIssues()` 核心判定：一方 JS >260KB、大 CSS、明显弱压缩（注意跨域无 TAO 时 `transferSize/encodedBodySize` 为 0 不当作「未压缩」，标 `na`/info 说明 TAO 限制） | `<script src>` / `<link>` 元素（能匹配到 DOM 节点时） |
| `Weline_Theme` | `third-party-script-summary` | 第三方脚本域名数量与请求/字节汇总（迁移自 `collectResourceTimingIssues` 的第三方统计） | 对应第三方 `<script>` 标签或汇总 |
| `Weline_DeveloperWorkspace` | `cls-sources` | `PerformanceObserver({type:'layout-shift', buffered:true})` 按 Google 会话窗口（间隔 <1s、窗口时长 <5s，取最大窗口值，绿 ≤0.1 / 黄 ≤0.25 / 红 >0.25）；从 `entry.sources[].node` 直接拿移位元素 | 真实 `Element` |
| `Weline_DeveloperWorkspace` | `lcp-element` | `largest-contentful-paint` 最后一条有效 entry 的 `element` 与 `startTime`（绿 ≤2.5s / 黄 ≤4s / 红 >4s）；同时展示 LCP 类型（图片/文本） | LCP 元素 |
| `Weline_DeveloperWorkspace` | `ttfb-fcp-breakdown` | `PerformanceNavigationTiming`：`responseStart` 为 TTFB（绿 <800ms）、`fetchStart → domainLookupStart → connectStart → secureConnectionStart → requestStart` 各段耗时分解；`paint` 的 `first-contentful-paint` | 汇总条目（非元素定位，点卡片滚回页面顶部或不画框，按钮显示「无具体单元素」） |
| `Weline_DeveloperWorkspace` | `longtask-tbt-estimate` | `longtask` 条目统计 `duration - 50ms` 之和作为 TBT 估算（明确标注「未节流本机估算」）与长任务次数/最长单次 | 汇总条目（若有可定位的 script 发起栈信息再附 selector，无则不强行伪造） |
| `Weline_Server` | `fpc-cache-and-headers` | 当前页面 FPC 命中/穿透状态（结合缓存口径与 `serverEvidence`）、`cache-control`、压缩状态、提醒当前是否处于穿章 MISS 态 | 汇总卡片（点击可跳「耗时统计」或复制响应头摘要） |
| `Weline_Server` | `server-trace-summary` | 仅在已有 trace 数据时展示 SQL 次数/耗时、慢模板 span Top（复用 trace，不额外开启采集） | 提供「去耗时统计查看」按钮调 `ctx.switchTab('performance')` |
| `Weline_Seo` | `seo-summary-bridge` | 仅做跳转桥：提示 SEO 深度规范（title/canonical/hreflang/JSON-LD/alt）去「SEO」Tab 查看；若 `window.__WELINE_SEO_INSPECTOR__` 恰好已加载则顺带汇总 pass/warn/fail 计数，**不为了测速强拉 8600 行 SEO 脚本** | 「打开 SEO 标签」按钮调 `ctx.switchTab('seo')` |

**SEO 去重**：`inspector.js` 里的图片 `width/height` 检查与 `collectResourceTimingIssues()` 静态资源体积/压缩检查抽到共享位置或由速度体检规则包承接；SEO Tab 内对应条目改为引用速度体检结果摘要或移除重复展示（点击引导到速度体检），不在两个 Tab 各算一套且口径不一。

### 8.3 `Finding` 数据契约

```json
{
  "findingId": "f-12",
  "ruleId": "image-explicit-dimensions",
  "level": "critical",
  "title": "图片缺少固定宽高",
  "evidence": "缺少 width/height 属性；naturalWidth=1200, naturalHeight=800, 当前渲染 380×210",
  "advice": "为图片补 width/height 属性并配 CSS height:auto，优先使用 <w:file:image>",
  "target": {
    "selector": "main > section.hero > img.hero-img",
    "tag": "img",
    "htmlSnippet": "<img class=\"hero-img\" src=\"/media/banner.jpg\">",
    "resourceUrl": "https://example.test/media/banner.jpg",
    "rect": {"x": 0, "y": 120, "width": 380, "height": 210},
    "template": {
      "path": "app/design/Weline/demo/layouts/home/default.phtml",
      "module": "Weline_Theme",
      "chain": ["app/code/Weline/Theme/view/theme/frontend/layouts/default.phtml", "app/design/Weline/demo/layouts/home/default.phtml"]
    }
  }
}
```

- `target` 为可 JSON 序列化快照，可进 `report()` 与 AI 报告。
- `Element` 真实引用只保存在当前文档内存 `Map<findingId, Element>` 中；序列化报告里绝不放 Element 句柄。
- 选择器生成策略：优先 `#id`（非随机哈希 id 时）→ 唯一稳定 `data-*` 属性 → 简短类名 + 必要的 `:nth-of-type`，控制层级深度；定位优先用内存 `el`（且校验 `el.isConnected`），不在则回退 `document.querySelector(selector)`，仍找不到在浮卡显示「元素已随异步渲染移除，请重新测试」，不报错崩溃。
- `htmlSnippet` 生成：`el.outerHTML` 中把超长 `data:` URI / 超长 `srcset` 替换为 `[omitted]`，整体截断到 2KB（防把几 MB base64 写进剪贴板或报告）。
- **模板来源链**（Weline 特色）：
  - 若 `window.WelineTemplateInspector` 已存在，直接复用其 `find(el)` 与层级链。
  - 否则每次测试运行**最多做一次** `TreeWalker(NodeFilter.SHOW_COMMENT)`：先探测文档里是否存在 `<!--w-tpl:`（可快速检查 body 片段或首屏注释），有才收集所有注释区间成扁平数组；查找某元素归属时遍历该小数组做区间包含判断（复杂度与元素数量解耦，**绝不对每个被测节点做一次全树注释扫描**）。未开启模板标记且无注释时 `template` 为 `null`，浮卡显示「开启模板标记可查看来源文件」并附带一键去「开发者」Tab 开启的入口。

### 8.4 两种测试模式流程（含防自污染细节）

**模式 A：即时体检（`instant`）**
```text
用户点「开始测试」
  → 清除旧高亮与小浮卡标记（ctx.collapse() 先收起面板）
  → 移除所有面板在页面上的视觉覆盖物（面板容器改 collapsed 隐藏，不占布局）
  → 等 2 个 requestAnimationFrame 让布局与重排稳定
  → 一次性快照 performance.getEntriesByType('navigation'|'resource'|'paint')
     并用 PerformanceObserver buffered 读 LCP / layout-shift / longtask（不支持 buffered 的降级读取缓存）
  → 按规则分片执行（每批之间 await scheduler.yield?.() || nextFrame()，防止一次同步扫几千节点自造 Long Task）
  → 汇总实测指标与通过率 = 通过规则数 / 适用规则数（'na' 规则不计入分母并在界面注明）
  → 显示右下角「体检小浮卡」，自动选中首条 critical（无则首条 warning）并定位高亮
```

**模式 B：冷加载刷新复测（`cold`）**
1. 用户点「冷加载复测」，缓存口径二选一（默认访客口径）：
   - `访客 FPC HIT 口径`（默认）：目标 URL **去掉 query `w_fpc_pierce`**（保留其他业务 query）。
   - `穿章穿透口径（测源站渲染）`：目标 URL **带上 `w_fpc_pierce`**（明确告诉用户此时是 MISS / bypass）。
2. 若用户处于 trace / tpl-perf / 模板标记开启状态：提示「为测真实访客速度，将临时关闭追踪类开关」并调用 `prepareColdRun`（服务端 `Set-Cookie` 清 trace/tpl-perf）和必要的 `template_inspector.stop`。
3. 写一次性标记 `sessionStorage['weline_speed_cold_run'] = JSON.stringify({nonce, fpcMode, expectedPath, startedAt: Date.now()})`（不放裸密钥，穿章已在 `weline_panel_pierce` 里）。
4. `ctx.collapse()` 收起面板 → `location.replace(targetUrl)`（或用 `location.href = targetUrl`，避免测试 URL 在历史记录里无限叠层，推荐 `location.replace` 并保存原地址在标记里供完成后恢复显示——注意保留原 URL 在报告里供用户切回）。
5. 刷新后引子最先检查 `sessionStorage['weline_speed_cold_run']`（超 120 秒视为过期并删除）：
   - 标记存在：**引子完全不加载 `boot.js` / `shell.js`、不自动打开面板、不武装任何 trace/tpl-perf**。页面加载期零面板网络与脚本开销。
   - 指标冻结：浏览器原生已缓存 navigation / paint / resource timing；引子在 `window.load` 后进入安静窗口采样（如连续 1.5s 无新增 resource start 或最长 4s 超时），在此之前挂一个最小的 `PerformanceObserver`（仅监听 `largest-contentful-paint`、`layout-shift`、`longtask`，不碰 DOM、不发请求）收集到冻结时刻为止的条目，把指标快照 JSON 暂存进 `sessionStorage['weline_speed_cold_metrics']`（限制体积如 <200KB，resource 明细只保留聚合统计与前 100 大资源，避免撑爆 sessionStorage 配额导致 QuotaExceededError）。
   - **冻结完成后**才动态加载壳 → 用 `sessionStorage` 里的穿章验证 → 挂载壳但**保持收起态** → 跑规则并弹出右下角「体检小浮卡」（顶部标注「冷加载复测 · 访客 HIT 口径 / 穿章 MISS 口径」与实测 LCP/CLS/TTFB）→ 清除一次性冷加载标记。
   - LCP 防污染：计算 LCP 时只采用 `entry.startTime <= freezeTime` 且**早于任何面板 DOM 注入时间**的条目；面板 shell 和浮卡在指标冻结后才进 DOM，从物理时序上杜绝面板自己成为 LCP 最大元素或触发 CLS。
   - 若刷新后穿章已失效（如后台轮换密钥）：绝不自动循环刷新；清除过期冷标记，显示可关闭的提示并允许重新输入穿章。

### 8.5 定位、高亮与小浮卡

小浮卡（文字示意）：

```text
┌────────────────────────────────────────────────────┐
│ 速度体检 · 冷加载(HIT)   第 3/12 条     [展开] [×]  │ ← 标题栏可拖动
├────────────────────────────────────────────────────┤
│ TTFB 182ms · LCP 2.84s · CLS 0.183 · 通过率 71%      │
├────────────────────────────────────────────────────┤
│ [严重] 图片缺少固定宽高                              │
│ main > section.hero > img.hero-img                  │
│ 证据: 缺 width/height 属性；原图 1200×800            │
│ 来源: layouts/home/default.phtml（有模板链时显示）    │
│ 建议: 补 width="1200" height="800" + CSS height:auto │
├────────────────────────────────────────────────────┤
│ [上一处] [下一处]   [复制元素] [复制问题] [更多▾]     │ ← 更多：复制选择器 / 复制当前全部 / 复制给 AI
└────────────────────────────────────────────────────┘
```

- 小浮卡 `position: fixed; right: 16px; bottom: 16px; width: min(360px, calc(100vw - 32px))`，`z-index` 高于一般店面浮层但低于 token/穿章模态框；所有布局关键 CSS 用内联 style 或高优先级 `#dev-tool-audit-float` ID 选择器限定，防主题 `div`/`button` 全局样式污染。
- 高亮框与角标带 `data-weline-audit-overlay` 属性、`pointer-events: none`、内联样式隔离；点击「上一处/下一处」：
  1. 取元素（内存引用优先，selector 兜底）；
  2. `el.scrollIntoView({block: 'center', inline: 'nearest', behavior: 'instant'})`；
  3. 下一次 `requestAnimationFrame` 重新读 `getBoundingClientRect()` 更新高亮框位置与标签内容；
  4. 高亮显示期间用 passive `scroll` / `resize` 在 rAF 里同步坐标；确需感知节点移除时用 `Weline.dom.observe`（禁止对 `document`/`body` 裸 `new MutationObserver`，遵守硬规则）。
- 「标记全部问题」开关（在「更多」与展开结果页）：最多为前 50 个可见问题画编号小角标并说明「仅标前 50」；按 Esc 或点 `×` 一键清空所有高亮与浮卡。

### 8.6 复制内容格式（一键可用）

1. **复制元素**：干净的 `outerHTML`（超长 data URI 缩略，截断 2KB）。
2. **复制选择器**：稳定 CSS 选择器字符串。
3. **复制问题**（Markdown 纯文本，可直接贴工单或聊天）：
   ````
   [严重] 图片缺少固定宽高
   页面: https://...（测试口径: 即时本机 / 冷加载 FPC HIT）
   选择器: main > section.hero > img.hero-img
   来源模板: app/design/.../default.phtml（若可得）
   实测证据: 缺少 width/height 属性；原图 1200×800，渲染 380×210
   元素片段:
   ```html
   <img class="hero-img" src="/media/banner.jpg">
   ```
   修复建议: 补 width/height 属性 + CSS height:auto；Weline 优先用 <w:file:image width="..." height="..."> 输出。
   ````
4. **复制给 AI（修复清单）**：Markdown 汇总页面 URL、设备视口、缓存口径、核心指标实测值、规则通过率，再按 `critical → warning → notice` 列出全部问题（每条含 ruleId、selector、htmlSnippet、template chain、evidence、advice），开发者可直接交给 AI 定位修改。
5. **机器可读报告**：`report(ctx)` 返回 `contract_version = 'weline-panel-speed/v1'`、`command = 'weline-panel:speed-audit'` 的完整结构（含指标、规则通过率、findings 的可序列化 `target`），并支持 `publish()` 写入 `window.__WELINE_PANEL_REPORT__` 和 `script#weline-panel-report`，供浏览器脚本/AI agent 直接读取。

---

## 9. 现有 Tab 迁移矩阵与旧代码清理

### 9.1 全量迁移矩阵

Provider 路径：`<源模块>/extends/module/Weline_DeveloperWorkspace/PanelTabProvider/<Name>TabProvider.php`。
QueryProvider 路径：`<源模块>/extends/module/Weline_Framework/Query/<Name>QueryProvider.php`（继承 Framework 的 `AbstractPanelQueryProvider`）。
前端 bundle 路径：`<源模块>/view/statics/panel-tabs/<tab-id>.js`（及同名 `.css`）。

| Tab ID | 标题 / order | 新 `PanelTabProvider`（归属模块） | 数据 QueryProvider（归属模块） | 迁移与清理要点 |
|---|---|---|---|---|
| `performance` | 耗时统计 / 10 | DeveloperWorkspace `PerformanceTraceTabProvider` | `developer_workspace`（或拆 `developer_trace`） | 把 `dev-tool-panel.phtml` 写死的按钮、HTML 与 `renderPerformanceStats` 等拆成独立 bundle；Trace 追踪开关显式放这里，不再开壳自动武装 |
| `speed-audit` | 速度体检 / 15 | DeveloperWorkspace `SpeedAuditTabProvider` | `speed_audit`（DeveloperWorkspace） | 新功能；内部用 `PageAuditRuleProviderRegistry` |
| `framework` | 框架 / 20 | DeveloperWorkspace `FrameworkTabProvider` | `developer_workspace` | 路由/Hook/DB/事件等子页拆到独立 `root` 容器内渲染，不改全局 DOM |
| `docs` | 文档 / 30 | DeveloperWorkspace `DocsTabProvider` | `developer_workspace` | 文档列表/搜索走本模块 QueryProvider（内部复用 Document Service）；删除壳 `builtInOrder` 写死值 |
| `wls` | WLS 服务 / 40 | Server `WlsTabProvider` | `wls_panel`（Server 新建） | 1356 行 `search-areas-after.phtml` 拆出前端 JS/CSS 到 `panel-tabs/wls.js/.css`；后端逻辑下沉/复用 Server Service 供 `wls_panel` 调；是否 WLS 运行态在 Tab 激活后异步查 |
| `wls-probes` | 安全探针 / 45 | Server `WlsProbesTabProvider` | `wls_panel`（Server） | **保持现有「一级 Tab」位置不变**（减少用户习惯变化；实施时如想并入 `wls` 二级只需改 manifest `parent`） |
| `i18n` | 国际化 / 50 | I18n `I18nTabProvider` | `i18n_panel`（I18n 新建） | 删 `<template id="weline-panel-i18n-template">` Hook 注入；`weline-panel-i18n.js` 改 `mount/unmount` 导出，DOM 由 JS 创建 |
| `developer` | 开发者 / 60 | DeveloperWorkspace `DeveloperTabProvider` | `template_inspector`（已有，改为继承 `AbstractPanelQueryProvider`） | 133 行 `weline-panel-developer.js` 改为独立容器挂载，`ctx.query` 替代 `api.resource` 直调；作为 P2 第一个样板迁移 |
| `visitor` | 访问事件 / 190 | Visitor `VisitorTabProvider` | `visitor_panel`（Visitor 新建） | `Api/Rest/VisitorPanelAnalyticsActionsTrait` 等查询逻辑复用/下沉 Service 供 `visitor_panel`；`weline-panel-visitor.js` 去裸 `fetch` 全改 `ctx.query`；移除 `BrowserBusinessRequestRules` 对它的豁免及 `VisitorPanelBootstrapHtmlService` 面板引导脚本注入；`event-sandbox-monitor.js` 作为独立显式开关保留自己的按需加载（鉴权同步改为穿章） |
| `seo` | SEO / 200 | Seo `SeoTabProvider` | `seo_panel`（Seo 新建） | 收敛 `seo/crawl/start`、`seo/crawl/result`、`seo/gsc/inspect` 到 `seo_panel`（内部复用 Seo Service）；`inspector.js` 去掉对 `WelinePanel.apiFetch("seo/...")` 的依赖改由 `ctx.query` 或适配器注入；移除 `HeadRenderer::renderSeoPanelTabBootstrap` 及 `slot` 中面板输出调用（正常 SEO meta/JSON-LD 不动） |
| `maintenance-advanced` | 高级维护 / 9990 | Maintenance `MaintenanceTabProvider` | `maintenance_panel`（Maintenance 新建） | 维护页预览子项用 `parent: 'maintenance-advanced'` 的 manifest；壳统一渲染二级 Tab 栏 |
| `dev-relay`（或沿用现有二级子项内部 id） | DevRelay 中继 / 101 | Payment `DevRelayTabProvider`（`parent: 'maintenance-advanced'`） | `dev_relay_panel`（Payment 新建） | 删 Payment 656 行 `search-areas-after.phtml` 与 `registerChild`/`setTimeout` 重试；SSE/长轮询状态通过 `ctx.query` 或 `Weline.Api` 标准接口接入（禁止裸 EventSource 自造鉴权通道），写操作走 `mode: 'write'` |

### 9.2 必须同变更集删除的旧代码（仓内禁新旧双路径并存）

1. **Hook 声明与模板**：
   - 各模块 `view/hooks/Weline_DeveloperWorkspace/backend/partials/dev-tool-panel/tabs-after.phtml` 和 `search-areas-after.phtml`（DeveloperWorkspace、Server、I18n、Maintenance、Payment）。
   - `DeveloperWorkspace/view/hooks/dev-tool-panel.phtml` 中的 `$extraTabsHtml` 和 `$extraSearchAreasHtml` 输出、`window.DevToolPanelRegisterExtensionTab` / `window.DevToolPanelExtensionLoaders` 兼容桥，以及拆空后剩余的内联壳样式与内置 Tab 硬编码（迁移进 `shell.css` / 各 Tab CSS bundle）。
   - `DeveloperWorkspace/Api/HookNames.php` 中 `DEVTOOL_PANEL_TABS_AFTER` / `DEVTOOL_PANEL_SEARCH_AREAS_AFTER`、`hook.php` 对应项、`doc/hook/backend/partials/dev-tool-panel/` 文档。
   - 实施前先全仓 Grep 这两个完整 Hook 名确认无其他非面板消费者；若有非面板消费者再单独保留非面板用途。
2. **后端旧路由与转发**：
   - `DeveloperWorkspaceAdminQueryProvider` 的 `PANEL_ROUTES` 常量、`panelRequest` 旧白名单桥和 token `panel/session` 分支。
   - `DeveloperWorkspace/Api/Rest/V1/Panel.php`（`postSession` 删除；`getIndex` 旧 HTML 壳也不再使用，删除整个旧面板 HTML/session REST 控制器——若外部脚本引用 `panel/session` 需同步在文档标注废弃，本仓已知引用只有 loader 与文档）。
   - 仅供面板调用且已被 QueryProvider 替代的旧 REST 控制器动作（如 `Api/Rest/V1/Seo/Crawl.php`、`Gsc.php` 若仅供面板使用；`Visitor` 被外部 App 使用的 REST 路由保留薄 Controller 调同一 Service 并同样走穿章门禁 `DeveloperAccessPolicy`）。
   - `Framework/Http/PublicApiAuthRouteMatcher.php::DEMO_PATH_PATTERNS` 中的 `'dev/tool/rest/v1/panel'`、`'dev/tool/rest/v1/panel/session'`（以及后续随对应面板 REST 下线清理的条目，同步改 matcher 测试）。
   - `Visitor/Api/Rest/PanelProtectedTrait.php` 报错文案「需要有效的开发面板 Token」改为「需要有效穿章」；若面板不再调 Visitor REST，仍保留该 Trait 校验 `DeveloperAccessPolicy` 保护外部接口。
3. **SystemConfig 配置与后台表单**：
   - 删除 `DeveloperWorkspace/extends/module/Weline_SystemConfig/Config/backend/panel.phtml` 整个文件。
   - 清理 `Visitor/extends/module/Weline_SystemConfig/Config/backend/tracking.phtml` 中的 `visitor_panel_security` 配置组（`access_token_hash` / `access_token` 与 `enable_in_prod` 文案），保留正常 Visitor 追踪开关。
   - 旧 `w_weline_panel` Cookie 在服务端不再被认可；升级后可在文档说明用户浏览器残留旧 Cookie 无害（不再被读取验证），无需批量清用户浏览器。
4. **前端队列与全局变量**：
   - `__WELINE_PANEL_TAB_QUEUE__`、`__WELINE_PANEL_TABS__`、`__WELINE_PANEL_REPORT_PROVIDERS__` 外部自注册、`DevToolPanelRegisterExtensionTab`、`window.WelineAdvancedMaintenance`。
   - `dev-tool-panel-loader.js`（46KB 旧 loader）在静态壳全面替换后删除文件或废弃不再被任何引子引用（推荐删除文件并清理引用，防历史缓存 HTML 误拉旧逻辑）。
   - `BrowserBusinessRequestRules` 对 `weline-panel-visitor.js` 的豁免及其测试断言。
5. **规则要求的静态契约测试同步更新**（这些测试钉死旧源码字符串，不同步改必红）：
   - `Maintenance/Test/Unit/View/MaintenanceViewContractsTest.php`（原断言 `WelinePanel.registerTab` / `registerChild`）
   - `Payment/Test/Unit/Service/PaymentServiceContractsTest.php`（原断言 `registerChild` 及 `assertStringNotContainsString('WelinePanel.registerTab', ...)` 相关文件路径）
   - `Server/Test/Unit/View/ServerViewContractsTest.php`
   - `DeveloperWorkspace/Test/Unit/Observer/DevToolPanelObserverTest.php`、`DeveloperWorkspaceAdminQueryProviderTest.php`
   - `DeveloperWorkspace/Test/Unit/Service/PanelAccessServicePierceTest.php`（保留穿章断言，移除 token/session 断言，补新矩阵）
   - `Framework/Test/Unit/Http/ResponseTest.php`（原断言未配 `enable_in_prod` 时无 `data-weline-panel-bootstrap`）
   - `Framework/Test/Unit/Runtime/DeveloperAccessPolicyTest.php`、`Framework/Test/Unit/Media/MediaContractsTest.php`（钉 `hasActivePanelSession` 字面值相关）
   - `Framework/Test/Unit/DevAi/BrowserBusinessRequestRulesTest.php`（移除 visitor 豁免断言）
   - `Framework/Test/Unit/Runtime/TelemetryBroadcasterTest.php`

---

## 10. 分阶段实施步骤（P0 → P5）

### 通用纪律（全程遵守）
- 本机 PHP 必须用绝对路径 `/opt/homebrew/opt/php@8.4/bin/php`（PATH 里的 php 属于别的项目）。
- 改前读磁盘当前内容（本仓多会话并发写，禁止用旧上下文覆盖）；改前/改后记录被编辑既有文件的 `shasum -a 256`。
- 严禁 `git checkout --` / `git restore` / `git clean` / `git stash` 清理工作区；严禁脚本批量替换（`sed -i`、`re.sub` 批量重写等），全部逐文件 Read + Edit。
- 只改源文件，不手改 `generated/` 和 `view/tpl/`；提交只用 `git commit -- <明确文件列表>`。
- 模块 `etc/module.php` 有模型/接口/配置或功能变更按模块版本规则 bump 对应版本，并用 `setup:upgrade -m <模块>` 升级（涉及新 Hook/新 Provider 目录/删 Hook/删 SystemConfig 表单的模块均需 bump 并执行对应升级）。
- 改完常驻 WLS Worker 后必须 `php bin/w server:reload` 生效；若改了 Master 侧加载或遇 IPC 不可达按既有预案 `server:stop` + `server:start`（不用 `restart -r` 当作改 Master 的手段）。

### P0：基线确认与引用全盘点
- 记录 `git status`、目标测试当前基线（`vendor/bin/phpunit --no-configuration --bootstrap app/bootstrap_phpunit.php <测试>`，汇报时写明 bootstrap）。
- 全仓 Grep 列清单：`tabs-after`/`search-areas-after`（dev-tool-panel 下的）、`DEVTOOL_PANEL_TABS_AFTER`、`PanelAccessService` 各公开方法、`panel/session`、`w_weline_panel`、`enable_in_prod`、`VisitorPanelBootstrapHtmlService`、`renderSeoPanelTabBootstrap` 的所有 PHP/JS/phtml/测试/文档引用方。
- 实测确认 FPC 磁盘 `.br` 直出或内存 FPC 是否固化引子 `data-request-id`，选定 §7.3 的 requestId 方案（HTML 标签替换或 `Server-Timing` 头下发当前 requestId）。

### P1：穿章鉴权收口 + Framework 公共基类（后端独立可测）
- 在 `Framework/Service/Query/Provider/` 新建 `AbstractPanelQueryProvider`，编写其 descriptor 合并与穿章校验单测（含「DeveloperWorkspace 类不存在时仍可独立校验穿章」测试）。
- 重构 `PanelAccessService`（删 token/session/enable_in_prod），同步改 `DeveloperAccessProvider`（`canAccessApi` 等透传不变，内部行为变穿章）、`DevToolMemoryLimitBootstrap`。
- 删除 `Panel.php`（`postSession`/`getIndex`）、清理 `PublicApiAuthRouteMatcher`、清理 SystemConfig `panel.phtml` 与 Visitor `tracking.phtml` 门禁组、改 `Visitor` `PanelProtectedTrait` 文案、清理 `DeveloperWorkspaceAdminQueryProvider` 的 `PANEL_ROUTES`/`panelRequest`（本阶段先给壳过渡期留 `panelManifests`/`verifyPierce`/`trace` 等自有操作，或 P1/P2 同批提交）。
- 补 `PanelAccessService` 单测矩阵（DEV 无穿章放行；PROD 无 secret 拒绝；`explicitPierce` 大小写规范化；外层 query `w_fpc_pierce`；HttpOnly Cookie `w_weline_fpc_pierce` 与 `_wN` 后缀；轮换 secret 后旧章立即失效；token 不再有效）。

### P2：Extends Tab Provider 机制 + 静态壳 + Developer 样板 Tab
- 新建 `DeveloperWorkspace/extends.php`、`extends.md`、两个 Interface、两个 Registry、`PanelTabProvider` 聚合与 `panelManifests` BinQuery 操作。
- 新建静态壳 `panel-shell/boot.js`、`shell.js`、`shell.css`：
  - 穿章门禁模态框（无原生对话框）、`sessionStorage` 存取、「退出授权」按钮；
  - 独立 Tab 容器、LRU keep-alive（3 个）与 `AbortController` 取消；
  - `loadScriptOnce` / `loadStyleOnce`（Promise map + 失败可重试）；
  - `ctx.query`（`allowed_operations` 校验 + 自动注入 `w_fpc_pierce` + `panel_pierce_invalid` 处理）；
  - 二级子 Tab `parent` 渲染；
  - `report` 聚合（无 `wls/seo/visitor` 硬编码）。
- 瘦身 `DevToolPanelObserver` 引子（不预拉 JS、不自动恢复展开、收紧 `shouldStoreTracePayload`、删除 HTML 壳缓存拼装、处理 `TelemetryBroadcaster::containsDevToolMarkup`）。
- 迁移 `developer` Tab 为第一个样板（新建 `DeveloperTabProvider`、`weline-panel-developer.js` 改独立容器 + `template_inspector` 继承新基类、删 DeveloperWorkspace 自身两个 Hook phtml）。
- **里程碑 M2 验收**：未敲 `weline` 页面零面板网络请求、无 `#dev-tool-panel`；DEV 敲 `weline` 秒开壳、点「开发者」才拉对应 JS；PROD 模拟错穿章开不出面板 DOM、对穿章才出现；刷新免重输、关闭标签页后重验。

### P3：全量 Tab 迁移 + 速度体检壳与定位复制引擎
- 按 §9.1 迁完其余全部 Tab（含各模块 `*QueryProvider` 收敛 Service、裸 fetch 移除、`wls`/`visitor`/`seo` 页面内联 bootstrap 与旧 Hook 全删、旧 46KB loader 与 `/panel` HTML 退役）。
- 删除 `HeadRenderer::renderSeoPanelTabBootstrap`（保留正常 SEO head）、摘除 `VisitorPanelBootstrapHtmlService` 面板注册脚本注入。
- 实现「速度体检」壳（`SpeedAuditTabProvider`、`speed_audit` QueryProvider、`speed-audit.js/.css`）：
  - 即时体检执行器（排除自身 DOM、分片 yield、buffered 指标收集与降级 `na`）；
  - 冷加载复测执行器（`prepareColdRun` 清 HttpOnly trace cookie、`sessionStorage` 一次性 nonce、URL 按口径去/留穿章、安静窗口指标冻结后才拉壳）；
  - 元素定位器与高亮层（复用/抽取 `template-inspector.js` 的画框逻辑为共享工具，模板标记查看器也调它，避免两套蓝框叠加；`Weline.dom.observe` 替代裸 `MutationObserver`）；
  - 模板来源链区间索引（一次注释扫描）；
  - 右下角小浮卡（拖动、上一处/下一处、复制元素/选择器/问题/AI、展开结果、Esc 清理）；
  - `report`（`weline-panel-speed/v1`）与 `publish` 接入。

### P4：各模块 `PageAuditRuleProvider` 规则实现与 SEO 去重
- 按 §8.2 表实现 `FileManager`、`Theme`、`Frontend`、`DeveloperWorkspace`、`Server`、`Seo` 的规则 Provider 与规则 JS 包。
- 将 `inspector.js` 的 `collectResourceTimingIssues()` 与图片宽高检查迁移/去重，SEO 侧同步清理重复口径并保证 `SeoViewContractsTest` / `HeadRenderer` 测试同步更新。
- 跑 `extends:rebuild`、`framework:compile`、`cache:clear`、`server:reload`（顺序注意：先 `extends:rebuild` 让新 Extends 与 QueryProvider 进 `generated/extends.php`，再 `framework:compile` 编出完整 `query_providers.php`——仓内已有 Extends 不全导致 QueryProvider 残缺的教训，绝不可颠倒或漏跑）。

### P5：测试、文档/Skill 同步与真机闭环验收
- 按 §11 跑全量相关单测与 Playwright e2e，全部通过后做文档与快照更新、版本号 bump 与模块升级。
- 汇报交付地址（本地验收 URL 带 SNI/`--resolve` 或本机可访问地址，若需给带穿章的验收链接按规则带 `w_fpc_pierce` 但注意测速口径区分）。

---

## 11. 测试与验收标准

### 11.1 单元测试（统一带 `--bootstrap app/bootstrap_phpunit.php`，汇报必写 bootstrap）

命令模板：
```bash
/opt/homebrew/opt/php@8.4/bin/php vendor/bin/phpunit --no-configuration --bootstrap app/bootstrap_phpunit.php <测试文件或目录>
```

新增/更新测试矩阵：
- **Provider Registry**：正确收集多模块 Provider、禁用源模块被 `ExtendsData` 过滤后不出现、`parent` 二级关系排序与孤儿处理、重复 `id` 抛异常、文案随 locale 变化不受跨请求 HTML 缓存影响（因新架构不缓存 HTML 壳）。
- **AbstractPanelQueryProvider**：自动合并 `w_fpc_pierce` 到 descriptor；`validateParams` 传 `w_fpc_pierce` 不报 422；错章返回 `panel_pierce_invalid` 且**不进入**子类 `handlePanelOperation`；`$params` 传给子类前已剔除 `w_fpc_pierce`；DEV 无穿章放行；`external=false` / `frontend=true`。
- **PanelAccessService**：§5 门禁全矩阵；token、`enable_in_prod`、`w_weline_panel` 字符串不再出现在 `PanelAccessService.php` 源码中（静态契约断言防回潮）。
- **引子契约测试**：`DevToolPanelObserver` 输出含 `data-weline-panel-bootstrap`，但**不含** `dev-tool-panel-loader.js`、不含 `<script src=` 立即预载逻辑、不含 Tab HTML；非授权非武装请求不写 `DevToolPayloadStore` trace（mock store 断言 `set` 调用次数为 0）。
- **全量旧 Tab 迁移契约**：新 manifest 列表包含预期的全部 Tab ID（`performance`、`speed-audit`、`framework`、`docs`、`wls`、`wls-probes`、`i18n`、`developer`、`visitor`、`seo`、`maintenance-advanced` 与 Payment 二级子项）；源码树中不再存在面板用 `tabs-after` / `search-areas-after` Hook 文件。
- 所有 QueryProvider 编译后可用 CLI 验证：
  ```bash
  /opt/homebrew/opt/php@8.4/bin/php bin/w framework:compile
  /opt/homebrew/opt/php@8.4/bin/php bin/w query:help developer_workspace
  /opt/homebrew/opt/php@8.4/bin/php bin/w query:help speed_audit
  /opt/homebrew/opt/php@8.4/bin/php bin/w query:help wls_panel
  /opt/homebrew/opt/php@8.4/bin/php bin/w query:help visitor_panel
  /opt/homebrew/opt/php@8.4/bin/php bin/w query:help seo_panel
  /opt/homebrew/opt/php@8.4/bin/php bin/w query:help template_inspector
  ```

### 11.2 Playwright e2e（放 `DeveloperWorkspace/Test/e2e/frontend/`）

运行注意（仓内经验）：用 `tests/e2e` 的 playwright，显式 `PLAYWRIGHT_TARGET_ORIGIN`、关闭 html 报告 `PLAYWRIGHT_HTML_REPORT=0`、输出目录 `/tmp/pw-*`，本机测试域名用显式 resolve/SNI 映射。

1. **引子零干扰（未打开面板）**：
   - 页面 HTML 中 `data-weline-panel-bootstrap` 恰好 1 个；
   - Network 中无 `boot.js` / `shell.js` / `dev-tool-panel-loader.js` / `weline-panel-*.js` / `inspector.js` / `wls-performance-panel` 请求；
   - DOM 中无 `#dev-tool-panel`；`window.WelinePanel` 未暴露内部壳方法；无额外 trace payload 写入。
2. **生产穿章门禁矩阵**（测试用独立实例/覆写 `DEV` 常量不可行，用配置/子进程 server 或测试专用入口模拟 `isDeveloperMode=false`）：
   - URL 无穿章敲 `weline` → 弹穿章输入框，输入错章点确定 → 报错且 DOM 中仍无 `#dev-tool-panel`；
   - 输入正确穿章 → `#dev-tool-panel` 出现且 Tab 按钮来自 manifest；
   - 输入 `?w_fpc_pierce=xxx` 完整 URL → 前端提取密钥正确验证；
   - URL 自带 `w_fpc_pierce=<正确值>` → 敲 `weline` 不弹窗直接开；
   - 伪造 `w_weline_panel=xxx` 或旧 `token` → 不认可；
   - 后台轮换 pierce secret 后，后续 `ctx.query` 返回 `panel_pierce_invalid` 并引导重新输入。
3. **Tab 懒水合与隔离**：
   - 打开壳只加载 manifest，不加载任何 Tab 业务 JS/CSS；点击 Tab A 后只加载 A 的资源；点击 Tab B 后 A 的在途慢请求被 `AbortController` 中止或结果被 `signal.aborted` 丢弃，不覆盖 B 的 DOM；反复切换 A/B 不重复执行 bundle、不重复绑定点击事件。
4. **DEV 模式直通**：DEV 下无穿章敲 `weline` 直接出现壳并可拉 manifest。
5. **速度体检即时模式闭环**（在测试 fixture 页预埋一个无 `width/height` 的 `<img id="audit-target-img">` 和 head 同步 `<script src>`）：
   - 点「开始测试」→ `#dev-tool-panel` 变为收起态；
   - 右下角小浮卡出现并显示实测指标与通过率；
   - 点击「下一处」定位到目标图片时，`getBoundingClientRect()` 处于视口内，页面存在 `data-weline-audit-overlay` 高亮框且图片被框住；
   - 授权 clipboard 后点「复制元素」「复制问题」，断言剪贴板包含 `<img`、selector、`width` 修复建议；
   - 按 Esc 后所有高亮框与小浮卡消失。
6. **冷加载复测**：
   - 选访客 FPC HIT 口径：触发后浏览器刷新 URL 不含 `w_fpc_pierce`；
   - 刷新后到指标冻结前，Network 无 `shell.js` / `boot.js` 请求；冻结后自动出现收起态壳的右下角小浮卡，`mode === 'cold'` 且 FPC 口径标注正确；
   - 若请求前种了 trace Cookie，`prepareColdRun` 后刷新请求不再携带有效武装 trace Cookie（响应头 `Set-Cookie` 清除生效）；
   - 同一页面连续两次请求文档的 `X-Weline-Request-Id` 与面板实际读取 trace 所用 `requestId` 一致（防 FPC 缓存旧 ID 回归）。
7. **老功能不回归**：模板来源标记开启后，「开发者」Tab 仍能列出模板树、定位 `.phtml` 与复制引用链；「高级维护」下 Maintenance 子项与 Payment DevRelay 二级 Tab 均能正常打开并加载各自数据；SEO Tab 能加载 `inspector` 并完成一次当前页 SEO 检查；Visitor Tab 通过 `visitor_panel` BinQuery 拉到分析数据且 `BrowserBusinessRequestRules` 检查通过。
8. **访客 FPC HIT 不受影响**：验证穿章打开面板但「未开启任何追踪 Cookie」的情况下，随后请求普通店面页 URL（不带 `w_fpc_pierce`）不带 `w_weline_fpc_pierce` Cookie，FPC 仍可 HIT（用响应头/FPC 标记判定）。

---

## 12. 文档、AI Skill 与快照同步清单

实施完成后同一交付批次更新（现在只落盘本计划，不改这些文件）：

1. **模块人工文档**（dirty-load 增量改，不覆盖他人改动）：
   - `DeveloperWorkspace/doc/README.md`：补 Provider Tab 开发指南（如何写一个 `PanelTabProvider`、QueryProvider、Tab bundle；如何加 `PageAuditRuleProvider`）、穿章鉴权说明。
   - `DeveloperWorkspace/doc/开发工具面板使用指南.md`：全文已严重过时（还在写 `php bin/m`、AJAX 拉 `/dev/tool/api/routes`、无鉴权说明），重写为「输入 `weline`、DEV 直开、生产穿章、Tab 清单、速度体检用法」。
   - `DeveloperWorkspace/doc/需求.md` / `开发日志.md`：登记本次需求与实施记录（不删历史）。
   - 删除或清理 `DeveloperWorkspace/doc/hook/backend/partials/dev-tool-panel/*.md`（随 Hook 退役），同步清理 `hook.php` / `AI-INDEX.md` 引用说明。
   - `Seo/doc/前台weline面板SEO自检.md`：更新为「生产有穿章密钥即可唤起、URL 带 `w_fpc_pierce` 或弹窗手填穿章」，删除 `enable_in_prod` / `token_hash` / `w_weline_panel` 描述，把「生产 changanhanfu 已开启配置」一节标注为历史配置（升级后旧键失效），更新离线 curl 验证方式。
   - `Server` / `Visitor` / `Maintenance` / `Payment` 相关面板文档同步去掉旧 `registerChild` / Hook 注册说明。
2. **AI Skill 过期规则同步**（MCP Skill 若从模块 skill 同步，改权威源文件）：
   - `app/code/Weline/Ai/doc/ai/skills/weline-opc/capabilities/seo/verifier/SKILL.md`：打开流程从「`enable_in_prod` + `token_hash` + 输 token」改为穿章流程。
   - `app/code/Weline/Ai/doc/ai/skills/weline-opc/capabilities/content/blog-writer/SKILL.md`：删除「生产 `dev_tool.panel.enable_in_prod` 必须为 false」的过时规则（该开关已删除），改为「面板引子不预载业务脚本，接口受开发人员穿章保护」。
3. **自动快照**（`AI-INDEX.md` / `功能现状.md`）：
   - 禁止手改。实施完成后运行 `dev/ai/scripts/generate-module-docs.php --include-dirty --module=<受影响模块>`（若有其他会话在飞快照，用 `--protect=` 保护），并跑技能要求的 UTF-8 与契约校验、收敛性检查。

---

## 13. 上线与生产安全注意事项（本计划落盘阶段不执行任何线上操作）

- **生产暴露面变化需知**：取消 `enable_in_prod` 后，只要生产站存在 `wls.fpc_pierce_secret`（几乎每台正常安装都有），所有店面 HTML 都会带一个 ≤1.5KB 的内联引子；数据与壳 manifest 全部要求有效穿章（错章 401/403 或业务 `panel_pierce_invalid`），不暴露敏感数据，也不暴露未授权 `WelinePanel` 壳。
- **未内置额外开关**：按 D3 共识，`enable_in_prod` 彻底取消。默认方案**不再内置**新的面板开关（上一轮提到的 env 级紧急 `dev_tool.panel.disable_bootstrap` 也未默认纳入）。因此若某生产站上线后临时需要撤下引子，只能通过热修回滚 `shouldInjectBootstrap` 返回值来关闭——上线前必须清楚这一点。如后续你决定要一个 env-only 逃生键，在 P1 加一行判断即可，不放进任何后台 UI。
- **线上旧 `env.php` 键**：changanhanfu.com 等生产 `app/etc/env.php` 里已配的 `dev_tool.panel.enable_in_prod` 和 `dev_tool.panel.token_hash` 在新代码中不再被读取（自然失效）。上线清理时必须：先 `cp` 备份到 `var/backup/`（带时间戳、0600）、用 PHP 脚本或定点编辑只删这两个键、`php -l` 检查通过后再 reload，严禁整文件覆盖或脚本正则盲改。
- **生产发布纪律**：线上生产 git HEAD / 发布状态不可信，禁止在生产执行 `git pull` 或 `deploy:release -r refs/heads/dev`（会被 deploy-webhook 或旧代码覆盖外科修改）。部署需另起上线任务：逐文件比对后外科同步（含 `generated/extends.php`、`query_providers.php` 用生产 `weline` 身份跑 `extends:rebuild` + `framework:compile` 或按发布产物同步规则处理）、清缓存、WLS 重启，并用 `weline` 属主核对无 root 属主残留文件。MCP `doc-skill` 等仓内契约测试通过后才具备交付条件。

---

## 14. 非阻塞默认取值（实施时照此执行，如你有异议可随时改）

| 小项 | 本计划默认取值 |
|---|---|
| `wls-probes` 层级 | 保持现有「一级 Tab」（order 45），不擅自挪进二级 |
| Tab keep-alive 策略 | 最近最多保留 3 个已挂载 Tab 容器（隐藏切换，不重新拉数据）；超出 LRU 卸载并调 `unmount`，`ctx.signal` 中断请求 |
| 小浮卡默认是否自动定位首条 | 开启：测完默认选中并定位第一条 `critical`（没有则第一条 `warning`），符合「点击测试收起后直接看到定位点」；用户点 `×` 或 Esc 随时清框 |
| `sessionStorage` 穿章键名 | `weline_panel_pierce`（按 origin 天然隔离） |
| 手动输入框接受格式 | 64 位 hex 原串、`w_fpc_pierce=xxx` 片段、完整 URL（前端提取参数值，统一 trim + 小写后提交校验） |
| 生产紧急 env 逃生键 | **不实现**（遵守彻底取消面板开关的决定） |

---

## 15. 实施与验收实录（2026-12-25 收口补充）

### 15.1 最终落地的架构与文件

- **公共 QueryProvider 基类（放 Framework）**：`Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider`——`execute`/`getDescriptor` final，自动为所有子类 operation 声明可选 `w_fpc_pierce`（防 `validateParams` 422），设置 `frontend=true, external=false, auth='any'`，进入 handler 前统一校验穿章（DEV 免验；PROD 先验显式 `w_fpc_pierce` 再验请求外层 query/HttpOnly 穿章 Cookie）并剔除该参数。
- **纯穿章门禁**：`DeveloperWorkspace\Service\PanelAccessService` 重写为穿章唯一凭证（无 token、无 `w_weline_panel` 会话、无 `enable_in_prod`）。`shouldInjectBootstrap` = DEV 真 或 `FpcPierceStamp::readSecret() !== ''`；`TelemetryBroadcaster` 纳入该策略保证生产非缓存 MISS 响应引子 100% 确定性注入（不靠抽样广播）。`DevToolMemoryLimitBootstrap` Cookie 预检改为 `w_weline_fpc_pierce`。
- **Extends 双层 Provider**：`DeveloperWorkspace/extends.php`（补 `extends.md`）声明 `PanelTabProvider` 与 `PageAuditRuleProvider` 及两个 Registry（按 `file_path` 前缀过滤、支持 `class_name` 缺省从源文件解析命名空间+类名、`parent` 孤儿保护、重复 ID 报错）。
- **面板 Tab 全量 Provider 化清单（实测 manifests 返回 13 项，DEV 前台 11 个一级 + 2 个二级）**：
  - `DeveloperWorkspace`：`performance`(10)、`speed-audit`(15)、`framework`(20)、`docs`(30)、`developer`(60)；
  - `Server`：`wls`(40)、`wls-probes`(45) → `wls_panel`（性能静态库经 `ctx.loadAsset` 复用；安全探针测试包因须测真实客户端出口 IP 与封禁响应保留浏览器直连请求，其余业务数据全走 `ctx.query`）；
  - `I18n`：`i18n`(50) → `i18n_panel`；`Visitor`：`visitor`(190) → `visitor_panel`（15 个 op 全直调 Service/Model）；`Seo`：`seo`(200) → `seo_panel`（`inspector.js` 4 处旧 `apiFetch` 改为 `WelinePanelProviderCall`）；
  - `Maintenance`：`maintenance-advanced`(9990) + 二级 `maintenance-preview` → `maintenance_panel`；`Payment`：二级 `payment-dev-relay` → `dev_relay_panel`（仅前台可见性对齐父级，日志改游标轮询 `ctx.query`，无裸 SSE/fetch）。
- **壳与旧代码清理**：
  - 内联瘦引子只监听 `w-e-l-i-n-e` 键盘词与 `weline-panel:open` 自定义事件，不预拉任何外链 JS、不自动恢复展开/武装 trace、不携带 `data-request-id`（避免 FPC 缓存旧 ID）。
  - 壳脚本为静态 `panel-shell/boot.js` + `shell.css`；纯壳 HTML 经 `panel_core.panelShell` 在鉴权通过后按需渲染一次（不跨会话缓存），内建三件套复用成熟模板 JS 与搜索区（按钮栏 100% 由 Provider manifest 渲染），扩展 Tab 各自独立 `<section data-weline-panel-tab>` 容器（互不 `innerHTML` 覆盖，LRU 3 保活并移除淘汰节点、AbortController 取消）。
  - 已删除：`Api/Rest/V1/Panel.php`、SystemConfig `panel.phtml`、Visitor `tracking.phtml` 的 `visitor_panel_security` 组、`DeveloperWorkspaceAdminQueryProvider` 的 `PANEL_ROUTES`/`panelRequest`、`HookNames` 两个面板 Hook 常量与 `hook.php` 对应声明、全部模块的 dev-tool-panel Hook phtml 及其 `.md` 文档、SEO `HeadRenderer::renderSeoPanelTabBootstrap` 页面内联脚本、Visitor 面板内联引导注册脚本（`event.xml` 两个 observer 注册已摘除）、旧 `weline-panel-i18n.js` / `weline-panel-visitor.js`；`PublicApiAuthRouteMatcher` 移除旧 `panel`/`panel/session` 白名单；旧 `dev-tool-panel-loader.js` 已不再被任何引子引用。
  - `Trace::getIndex` 去掉读一次即删（靠 TTL 过期）；`DevToolPanelObserver::shouldStoreTracePayload` 去掉非持久环境全量写盘漏洞，普通访客不写 trace 存储；开壳不再自动武装 `TraceGate` trace Cookie。

### 15.2 速度体检实现要点

- 规则包落地：`DeveloperWorkspace`（LCP/CLS/TTFB/FCP/TBT）、`FileManager`（4 条图片规则）、`Frontend`（JS/CSS 阻塞与大 JS 3 条规则）、`Server`（FPC/运行时/Trace 口径规则），`speed_audit.listRules` 汇总 manifest、前端激活测试时才懒加载各规则 JS 包。SEO 自身规则保留在 SEO Tab（提供 `seo-summary` 口径边界；速度体检不为了 SEO 深查强拉 8600 行 inspector）。
- 测试交互：点测试即收起面板 → 右下角可拖动小浮卡（自动定位首条**可定位**的严重/警告问题）→ 上一处/下一处/定位当前 + 复制元素/选择器/问题/给 AI 清单；head 内 `<script>`/`<link>` 标 `target.locatable=false` 不画 0 尺寸空框。
- 冷加载复测稳定性加固：测前调 `prepareColdRun(targetUrl)` 由服务端 `TraceGate::issuePanelTraceCookie(false)` 等清 HttpOnly Cookie 并调 `FullPageCacheCoordinator::purgeUrls()` **级联清理目标 URL 的 FPC 各编码缓存变体**——修复了偶发命中升级前无引子旧缓存叶导致冷加载标记无人消费的竞态。刷新后引子自带轻量 buffered 采集与安静窗口冻结，冻结完成才拉壳恢复（`speed-audit` 读取 `sessionStorage` 冻结指标出报告并保持收起弹小浮卡）。

### 15.3 实测验证证据（本机，PHP 8.4.27，bootstrap `app/bootstrap_phpunit.php`）

- **构建与 CLI**：`extends:rebuild` 与 `framework:compile` 通过（129 模块，126 QueryProviders），`query:help` 逐个确认 `panel_core`、`speed_audit`、`wls_panel`、`seo_panel`、`visitor_panel`、`i18n_panel`、`maintenance_panel`、`dev_relay_panel`、`template_inspector` 全部注册且带 `w_fpc_pierce` 参数；`setup:upgrade --route` 完成路由/注册表刷新且维护模式正常关闭（`env.php` `maintenance=false`）。
- **单测**：`DeveloperWorkspace/Test/Unit` 36 tests / 458 assertions 全绿（0 fail / 0 error）；`SeoAuditContractsTest` 68 assertions 全绿；`RequestLifecycleTraceTest` 20 tests 全绿；跨模块干净面板单测批次 99 tests / 1290 assertions 除 1 条已证 HEAD 既有失败外全绿。
- **官方 Playwright runner 与补充实测**：更新后的 `Weline_DeveloperWorkspace-trace-lease.spec.js` 与 `-plan-suite.spec.js` 经官方 runner 运行 **4 passed**（契约更新为显式开关 + 开壳不自动武装 Trace）；浏览器实测 `window.WelinePanel.setTplPerfOverlay(true/false)` 经 `panel_core` 调用成功且 Cookie 开关生命周期正确。46KB 废弃旧文件 `view/statics/js/dev-tool-panel-loader.js` 已物理删除并清理全部活引用。已证与本任务无关的基线/他人会话既有失败（未改动其源文件，如实列出）：
  - `HeadRendererSeoProfileTest::testEmptyImageAltFallsBackToTitle`：`TitleComposer` 将 title 组为 `Contact Us | Shop`，断言期望 `og:image:alt` 为 `Contact Us`；该方法测试与 `renderSocial` 在 HEAD diff 中零改动（hunk 仅在 slot 40–54 行与被删 bootstrap 方法）。
  - `SeoViewContractsTest` 聚合中 `InspectorProductGroupJsonLd` 字面量 `optional: ["Review"]` 在 `git show HEAD:.../inspector.js` 中同样不存在（`inspector.js` 本次 diff hunk 全部位于 8046 行后的请求桥）。
  - `VisitorViewContractsTest` 聚合中 7 个 Pixel 项失败（源自另一会话正在脏改的 `PixelBootstrapHtmlService.php`、`body-end-dynamic.phtml`）及 `VisitorApiContractsTest` 中 `visitor/rest/v1/pixel::POST` 短别名缺失（路由表实际为 `pixel/index::POST` / `post-index::POST`，在本次改 `--route` 前的批次就已红）。Visitor 面板自身的迁移契约/bootstrap/Observer 单测均通过。
  - `PaymentServiceContractsTest` 聚合中 2 个非面板支付业务项（资产 order_type、优惠币种展示 `CNY`）失败，DevRelay 面板契约断言在聚合中通过。
- **真实 Chromium 浏览器功能验收**（Playwright Chromium，`--no-proxy-server` 直连本机两个隔离 `php -S` 实例：DEV 18281 与强制 `DEV=false` 的 PROD 18082，浏览器实测截图存 `/tmp/panel-acceptance/`）：
  - DEV 核心 16/16 PASS：未敲 `weline` 引子 1 个、零面板 DOM、零面板 JS 网络请求；敲 `w-e-l-i-n-e` 后 11 个 Provider 一级 Tab 渲染且只加载当前 Tab bundle；即时测速自动收起面板、右下角小浮卡与高亮框出现、检出预埋的缺宽高 `#speed-audit-test-img`、定位框像素吻合且滚入视口、剪贴板捕获复制元素/问题/选择器内容正确、`script#weline-panel-report` 含报告；切换 Tab 懒加载独立容器 DOM 状态保留；内建「框架」Tab 经 `panel_core` 拉到真实路由列表。
  - 扩展 Tab 逐个激活：WLS、安全探针、国际化、开发者、访问事件、SEO（懒加载 8600 行 inspector 正常渲染 79 通过/2 失败统计）及「高级维护」二级「维护页」「DevRelay 中继」全部独立渲染正常，0 pageerror、0 穿章/权限 BinQuery 失败。
  - 冷加载复测连续 3 次 × 5 断言 = 15/15 PASS：`load` 时刻引子在位（1 个）但面板/boot/Tab 脚本均未加载，刷新后 URL 去穿章，自动出 `mode=cold` 实测指标报告并保持收起弹小浮卡。
  - PROD 门禁矩阵 10/10 PASS：`data-dev-mode="0"`；无 URL 穿章弹窗、错穿章被拒且面板 DOM 不创建；对穿章挂载后 `sessionStorage` 存章且零 Cookie 写入；凭 `params.w_fpc_pierce` 拉后端路由成功；跳新 URL 免重输直开；退出清章后重弹窗；URL 自带穿章免弹窗直开；0 pageerror。

### 15.4 部署上线注意（本次未做任何线上操作）

- 上线前如需启用 WLS 常驻环境，记得执行 `php bin/w extends:rebuild` → `php bin/w framework:compile` → 重启 WLS Master/Workers（WLS 进程内缓存 `QueryProviderRegistry::$processCompiledLoaded` 不随热 reload 刷新编译索引，需新进程才加载最新编译结果——本次本地验收中已实测确认）。
- 生产旧 FPC 缓存叶（尤其压缩变体）在 TTL 过期或缓存清理前可能不含新引子；上线后如需立即在所有页面敲 `weline` 可用，建议在低峰期清一次店面 FPC 缓存或预热新叶。
- 生产 `app/etc/env.php` 遗留的 `dev_tool.panel.enable_in_prod` / `dev_tool.panel.token_hash` 不再被读取，清理时先备份再定点删除并 `php -l` 校验。
