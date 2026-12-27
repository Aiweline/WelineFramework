# 前端资源与 JS 运行时规范（CSS 变量固定位置 / 合并布局 CSS / Weline.ui 微内核）

> 权威级别：硬规范。与 `基础视觉规范.md`、`组件与Token规范.md`、`前端JS模块加载规范.md` 配套执行；MCP 技能 `frontend_development` / `theme_development` / `custom_theme_development` 均通过 `authoritative_docs` 索引本文。  
> 适用对象：原始 `Weline_Theme` 主题、后台/前台模块模板与部件 CSS/JS，以及所有 `app/design/Weline/<theme>` 设计主题。

---

## 1. CSS 变量存放位置（固定约定，禁止散落）

变量按「三层继承、单一出处」存放，禁止在模板 `<style>` 或业务组件里散落 `:root` 重定义品牌色盘：

| 层级 | 固定目录与文件 | 内容边界 | 加载方式 |
|---|---|---|---|
| **L1 原始 Theme 色盘 Token** | `app/code/Weline/Theme/view/theme/frontend/colors/_light.css`、`_dark.css`、`_default.css`；`variables/_*.css`（后台对应 `backend/` 同目录） | 全局 `--color-*` / `--weline-theme-*` 语义 Token、明暗色盘、间距字号阶梯 | `PACK_TOKENS`（默认内联发布产物，≤48KB 预算） |
| **L2 框架 `--w-*` 桥接与组件槽位 Token** | `view/ui/css/tokens/apple.css`（`--w-*` 桥接，`@layer tokens`）；组件级局部变量只写在对应组件 CSS 选择器内（如按钮 `--w-btn-{bg,fg,border}`） | 把 `--color-*` 桥接为 `--w-color-*`，定义组件局部默认槽位 | `weline-foundation.css` / `welineUi` 编译产物 |
| **L3 自定义主题品牌 Token** | `app/design/Weline/<theme>/frontend/colors/_{brand}.css` 与 `frontend/variables/_{brand}.css` | 品牌主色、纸色、字体栈、品牌间距/圆角等 Token 覆盖 | **必须列入** `frontend/partials/head/theme-head-css-overlay.php` 清单才会合并下发；不在白名单默认色盘里仅建文件不会自动进包 |

**变量继承规则**：下层通过 `var(--token, 兜底值)` 继承上层，组件只消费变量与局部槽位（例如按钮写 `--w-btn-bg: var(--w-color-primary)`）。自定义主题改品牌外观**优先只改 L3 Token 文件**，不复制组件 CSS；确需覆写组件局部槽位时（如 `.w-button { --w-btn-bg: ... }`），变量在组件选择器上局部声明，不改全局 `:root`。模板内联样式禁止写颜色字面量，只允许调整组件局部变量（如 `style="--w-btn-bg: ..."`）。

---

## 2. 布局级合并 CSS 与友好加载机制

### 2.1 按布局级别组织（禁止把所有页型 CSS 塞进 `common`）

`theme-head-css-overlay.php` 返回结构固定为：

```php
return [
    'common' => [
        // 只有每个页面都会用到的基础 Token、全局基座与全站共用壳样式
        'theme/frontend/colors/_brand-paper.css',
        'theme/frontend/variables/_brand-tokens.css',
        'theme/frontend/assets/css/base-skin.css',
    ],
    'layouts' => [
        'homepage' => [ /* 仅 homepage 布局叶 */ ],
        'product'  => [ /* PDP 专属叶（基键 product） */ ],
        'products' => [ /* PLP/分类专属叶 */ ],
        'checkout' => [ /* 结账专属叶 */ ],
    ],
];
```

- 由 `ThemeHeadChromeCssPack` 按「`PACK_TOKENS` → `PACK_STOREFRONT` → `PACK_OVERLAY(common + layouts[当前 layoutType])`」合并发布，包文件名是内容哈希（内容变 → URL 变 → CDN/浏览器自动换新）。
- **布局叶归属原则**：PDP/PLP/结账/账户专属样式必须放进 `layouts` 对应键，严禁塞进 `common` 让首页白下几百 KB。修改 `common`/`layouts` 后必须确认 `RebaseOverlayPackLink` 重钉的链接与当前请求 `layoutType` 一致（防止缓存袋串页型）。
- 平行覆盖层要合并收敛：同一类元素（如 `.ca-card`）禁止在三四份皮肤里反复以 `body.xxx` 高特异度互相覆盖；基础几何归一份基础叶，布局调整归对应 layout 叶，变量继承替代重复值。

### 2.2 首屏 critical 与异步水合契约

- **首屏内联 critical**：`<theme:layout-critical area="frontend"/>` 输出（组合源码预算 `≤16,384B`，门禁 S4；与皮肤几何一致门禁 S13）。**critical 钉的是「首帧即稳态」**：凡首屏可见的盒子（公告条、页头、hero 容器/标题/按钮/网格、悬浮层停靠位）必须同时写准布局属性（`display/position/height/padding/order/grid-template-columns`）与首帧视觉属性（`background-color/color/font-family`），否则外链 CSS 到齐时必产生 CLS 或 Speed Index 退化。
- **critical 模板替换限制**：`layout-critical-addendum.css` 不得写与皮肤冲突的臆测坐标（例如按「consent 可见」猜悬浮槽位抬升，而实际页面 consent 为 `hidden`）；改动后用 `ThemeSpecValidator` + 首帧对比探针验证。
- **部件静态 CSS**：由 `@widget.source` bake 与 `WidgetAssetOptimizer` 合并。首屏小部件样式内联前必须压缩且 **≤32KB**（可用 `wls.performance.inline_first_screen_max_bytes` 覆盖）；超过预算或外部非关键部件（音乐/客服/社媒悬浮）一律走 `media="print" onload="this.media='all'"` 非阻塞加载并附 `<noscript>` 兜底，**不得**把 60KB+ 的悬浮部件 CSS 内联进 `<head>` 或退回阻塞 `<link>`。
- **LCP 图片预加载硬规则**：`<link rel="preload" as="image">` 必须与 LCP `<img>` 最终选中的 URL **逐字节一致**：
  - 不要使用多候选 `imagesrcset`（Chromium 预扫描与渲染器候选算法可能漂移选到不同文件）；
  - 不要依赖 `rel=preload` 上的 `media`（Chromium 预加载扫描器忽略它，会把两种断点图都下载）；
  - 推荐做法：全端共用一张足够尺寸且高压缩的 WebP（例如 800w q74 约 50KB），`<source srcset>`、`<img src>`、`<link rel="preload" href>` 三者同一 URL，配合 `fetchpriority="high"`、`decoding="sync"`。

### 2.3 LCP 预加载声明与 head 片段缓存铁律（2026-12-25 实战固化）

- **LCP preload 只走布局清单声明，不走片段或布局 PHP 副作用**：在主题写 `partials/head/theme-lcp-preload.php`，返回 `['homepage' => 'assets/images/...']`（键为 `layoutType`，支持 `overlayLayoutLookupKeys` 精确→点基→前缀查找；值为主题 `frontend/` 下资源相对路径或 `/static/...` 绝对路径，框架校验 `pub/static` 文件存在）。框架观察者 `Weline\Theme\Observer\InjectLcpImagePreload` 在 `fetch_file_after` 按当前请求 `layoutType` 注入到 `<head>` 内**第一个 `<link rel="preload">` 之前**（排在 CSS 包 preload 之前，避免 LCP 图带宽被 VeryHigh CSS 抢占），在 FPC 按 URL 写盘前落盘。
- **禁止在 `partials/head/*.phtml` 里按 `REQUEST_URI` 判断输出**：这类文件标了 `@meta.cache.mode=chrome`，是跨 URL 共享袋；袋被非首页请求先烘焙就会把首页 preload 整站抹掉（实测线上 `<head>` 无 image preload、`<img>` 在 body 第 167KB 处才被发现）。
- **布局 PHP 副作用在布局袋命中时不执行**：`homepage-layout-bag` 命中时布局模板里的 `publish()` / `RequestContext::set()` 不会重跑，不能拿它当每请求 head 注入通道；同理 header/footer 片段 HTML 有进程内 L1 袋 + L2 持久 chrome 池。
- **Cloudflare `email-decode.min.js` 阻塞优化**：页面上每有一个被 CF 混淆的邮箱，CF 就会在正文该位置插入一次无 `defer/async` 的 `email-decode.min.js`（实测公告栏邮箱导致脚本插在 `</header>` 与 hero 之间，阻塞首屏解析 ~163ms，并注入两次）。修法：用 PHP `echo` 包住 `mailto:` 链接（如 `<?php echo '<!--email_off-->'; ?>`）。注意模板编译器会剥掉 `T_INLINE_HTML` 里的字面 `<!--...-->` 注释，直接写在 `.phtml` 里的 `email_off` 标记到不了 Cloudflare。
- **生产改动生效固定顺序**：
  1. PHP 类一旦被常驻 Worker 加载，**OPcache 无法在运行中的进程内替换已声明类**——改观察者/Service 类必须 `bin/w server:reload`。
  2. 等滚动重载完全结束、生命周期锁可获取后，跑官方 `bin/w cache:clear`（它走 IPC 广播清 Worker 进程内 L1 片段袋；裸调 `Scanner::clearPool` 不会清 Worker L1）。**严禁在滚动重载期间跑 `cache:clear`**。
  3. 跑 `bin/w fpc:clear --url https://<host>/`（清共享 FPC 池条目；注意 `fpc:clear --url` 对根路径 `/` 不会删 html-disk slug 文件，根页需确保共享池已失效并带真实浏览器 UA 回环验证到 MISS 后新 HTML 标记出现）。
  4. 清 Cloudflare 边缘缓存用 `CachePurger` `mode=prefixes`（精确 `urls` 模式曾出现返回 success 但边缘 `age` 继续增长不生效）。
- **Weline 模板保留字禁忌与延迟装载正确写法**：
  - `<template>` 是 Weline 模板引擎的标签解析指令，**禁止拿 HTML5 `<template>` 当包裹 `<script>` 的惰性容器**——解析器会误把内部 `<script ...>` 当模板路径解析并抛「模板文件不存在 templates/<script...>.phtml」导致整页 503。延迟装载非首屏运行时脚本请用普通 `<script defer data-weline-runtime-src="<?= ... ?>">`（无 `src` 属性，浏览器不预取），再用内联脚本在 `window.load` 时按序注入真实 `<script>`（`s.async = false` 保序）。上线任何模板改动前必须先在本地隔离实例实测 HTTP 200、`window.Weline.__initialized === true`、菜单交互与零 JS 报错。
  - **公开 HTML 加 `Cache-Control: ..., no-transform`**（`FullPageCacheCoordinator` 已固化）：`no-transform` 不影响 CDN 缓存（`cdn-cache-control` 继续给 86400s），但能阻止 Cloudflare 边缘改写 HTML 正文注入跨源 `beacon.min.js`（RUM）与 `email-decode.min.js`——跨源 RUM 脚本在 Lantern Slow 4G 下模拟网络结束时间极长，且注入时有时无导致 PSI 分数剧烈漂移。

---

## 3. JS 开发规范与 `Weline` 对象设计（框架抽象 `Weline.ui`）

### 3.1 加载纪律

1. **模块唯一入口**：`Weline_Frontend` 的 `weline.js` 只做加载器（`declare/load/mount/dom`），业务模块一律在各模块 `view/statics/{area}/weline.modules.js` 登记（裸标识符键 + `paths` + `globalVar` + 可选 `load: 'defer'|'eager'`），部件通过 `data-weline-load` / `data-weline-declare` / `Weline.declare` 声明加载；改登记必须 `php bin/w resource:compile welineModules`。
2. **尊重延迟策略**：`data-weline-load-when` 支持 `interaction`（默认 30s 兜底，或 `data-weline-load-timeout` 覆盖）、`visible`（IntersectionObserver）、`idle`、`eager`。异步片段（`global-region-async`）水合时**必须尊重 `data-weline-load-when` 策略**，且 `data-weline-declare` 只能调 `Weline.declare(name, false)`（延后声明），禁止直接 `Weline.load` 把延后模块拉进首屏。
3. **重型非首屏脚本延后**：像素统计、音乐播放器、API SDK 等不得在 HTML 解析期同步拉取。像素 bootstrap 保留 `track` 队列与捕获阶段点击监听以防丢事件，脚本本体在 `load` 后延迟空闲或首次 `pointerdown`/`keydown` 时才拉取；版本查询、翻译拉取等增强请求**放到用户与对应部件交互时**再发起。

### 3.2 `Weline.ui` 微内核（框架级抽象，自定义主题继承并支持覆盖）

框架在 `WelineCoreBundle` 中内置 `Weline/Frontend/js/ui-kernel.js`（`window.Weline.ui`），所有前台页面默认可用；自定义主题**无需复制**初始化样板，直接用声明式属性或三行代码挂载与覆盖：

| API | 说明 |
|---|---|
| `Weline.ui.define(name, setupFn \| defObj, options?)` | 注册组件定义。`setupFn(el, ctx)` 返回清理函数或 `{ destroy() }`。同名后定义覆盖先定义（自定义主题据此覆盖原始 Theme 默认实现）；传 `{ override: true }` 时自动卸载已挂载宿主并用新定义重挂。 |
| `Weline.ui.mount(name, el?, params?)` / `Weline.ui.unmount(el, name?)` / `Weline.ui.unmountTree(root)` | 幂等挂载与显式卸载。同一元素同一 `name` 重复挂载直接返回现有实例，不会重复绑事件。 |
| `Weline.ui.scan(root?)` | 扫描 `root` 内所有 `[data-w-ui~="name"]` 宿主按各组件 `when` 策略挂载（页面 DOM ready 自动 `scan(document)` 一次）。 |
| `Weline.ui.loadCss(url, { media })` / `Weline.ui.css.load(url)` | 异步 CSS 水合唯一入口：URL Promise 去重、复用页面已有 `<link>`、先 `media="print"` 非阻塞加载，`onload` 原子切 `rel="stylesheet"` + `media="all"`；失败清缓存允许重试。自定义主题一行 `Weline.ui.loadCss(url)` 完成水合，禁止手写 `eval`/`document.write` 注入样式。 |
| `Weline.ui.batch.read(fn)` / `Weline.ui.batch.write(fn)` | 一帧内先执行全部 `read` 再执行全部 `write` 的 rAF 合帧队列，消除读写交错导致的强制回流（forced reflow）。 |

`defObj` 支持的策略字段与模板属性：
- `when`（或 `data-w-ui-when`）：`'idle'`（默认，`requestIdleCallback`）、`'visible'`（近屏 `IntersectionObserver`）、`'interaction'`（首次指向本组件或全局 `pointerenter/pointerdown/touchstart/focusin/keydown` 唤醒）、`'load'`、`'eager'`（`queueMicrotask` 异步，绝不阻塞解析器）。
- `timeout`（或 `data-w-ui-timeout`）：`interaction` 兜底唤醒毫秒数（默认 30000）。
- `ctx` 注入能力：`ctx.on(target, event, fn, opts)`（绑定到 `AbortController.signal`，卸载自动解绑）、`ctx.observe(el, opts, cb)`（局部 MutationObserver，卸载自动 disconnect）、`ctx.raf(fn)`、`ctx.idle(fn, timeout)`、`ctx.read(fn)`/`ctx.write(fn)`（自动合帧且卸载后自动丢弃）、`ctx.loadCss(url)`。

### 3.3 防死循环与防阻塞硬规则

- **幂等与资源回收**：禁止在模板里裸写无幂等保护的 `init()`。`Weline.ui` 内置实例 `WeakMap` 去重、重入计数保险丝与 `AbortController` 销毁；手写模块同样必须在宿主上打一次性 `booted` 标记并处理 `pageshow` 恢复幂等。
- **MutationObserver 总线**：对 `document`/`body` 的观察必须走 `Weline.dom.observe`（共享总线，带安静窗合并、flush 抽干 `takeRecords`、≥50 层嵌套/短窗风暴保险丝）。禁止用「双 rAF 立刻 re-observe」绕过合并窗口。
- **禁止读写抖动**：写样式/DOM 后立即读 `getBoundingClientRect()`/`offsetWidth` 是强制回流重灾区，必须改为先集中读再集中写，或使用 `Weline.ui.batch.read/write`。
- **错误静默降级**：可选增强（翻译、版本元数据、像素统计）拉取失败或被 `AbortController` 超时取消时，保留 SSR 文案并静默降级（禁止 `console.error` 刷屏——Lighthouse `best-practices` 的 `errors-in-console` 会因控制台报错及 `net::ERR_TIMED_OUT` 扣至 96）。网络请求要主动设置 JS `AbortController` 超时（页面主动 abort 不产生浏览器级 `net::ERR_TIMED_OUT`），而不是让 TCP 等超时。

---

## 4. Google 标准 Web Vitals 与验收阈值

设计主题与页面验收以 PageSpeed Insights / Lighthouse（与 PSI 同版本）为准：

| 指标 | Google 良好线 | 本框架目标满分线（PSI score=1 / 100 分口径） |
|---|---|---|
| FCP | ≤1.8s | 桌面 ≤530ms / 移动 ≤1060ms（score≈1） |
| LCP | ≤2.5s | 桌面 ≤590ms / 移动 ≤1545ms（score=1；移动端加权综合 ≥0.995 亦可取整 100） |
| TBT | ≤200ms | ≤60ms（score=1） |
| CLS | ≤0.1 | ≤0.04（score=1） |
| Speed Index | ≤3.4s | 桌面 ≤738ms / 移动 ≤1953ms（score=1） |
| PSI 分类总分 | — | Performance / Accessibility / Best Practices / SEO 均 100 |

响应式要求：在 `360 / 375 / 390 / 412px`（`isMobile:true, hasTouch:true`）与桌面下检查：无横向溢出（`scrollWidth === innerWidth`）、页头高度稳定、首屏 CTA 排布不跳动、触控目标 ≥44px、表单输入字号 ≥16px（防 iOS 聚焦放大）、页面存在且仅存在一个可见 `<main>` 主地标（`landmark-one-main`）。

---

## 5. 验证命令

```bash
# 1. 主题编译与 spec 门禁（S4 critical 预算 / S11 层序 / S13 critical 与皮肤几何一致等）
php -d opcache.enable_cli=0 -d memory_limit=1G bin/w theme:compile
# 2. 改了 weline.modules.js 时
php -d opcache.enable_cli=0 bin/w resource:compile welineModules
# 3. 契约与规范 PHPUnit（基线带 app/bootstrap_phpunit.php）
php vendor/bin/phpunit --bootstrap app/bootstrap_phpunit.php \
  app/code/Weline/Theme/test/Unit/Minify/StaticAssetMinifierTest.php \
  app/code/Weline/Theme/test/Unit/Spec/LayoutCriticalAddendumContractTest.php \
  app/code/Weline/Theme/test/Unit/Spec/ThemeCriticalSkinConflictTest.php \
  app/code/Weline/Frontend/test/Unit/View/FrontendUiKernelContractTest.php
# 4. 缓存刷新注意：清首页 FPC 用精确 URL/路径，禁止无差别 --all -f 预热风暴；布局袋缓存需 cache:clear 才刷。
```

Lighthouse 本地对标 PSI 必须使用与 PSI 相同的 `throttlingMethod: 'simulate'` 及 `throttling` 参数（桌面 `rttMs:40, throughputKbps:10240, cpuSlowdownMultiplier:1`；移动 `rttMs:150, throughputKbps:1638.4, cpuSlowdownMultiplier:1.2`），并注意本机跨境访问的实测 RTT 与 Google 美国实验室差异，最终以线上 PageSpeed Insights 实跑为准。
