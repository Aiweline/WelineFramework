# WebUI 浏览器验收与交付地址门禁

> **硬规则**：凡触及页面 / 模板 / 后台 UI / 前台交互的任务，**开发完成 ≠ 代码写完**。必须由 AI **亲自用当前宿主可用的真实 Browser（操作员浏览器）按用例自测**，并在面向用户的交付汇报末尾列出「交付地址」。单测、curl、口头「看起来对」**一律不算** Web 完成。

权威流程：[AI工程交付流程.md](../../Ai/doc/AI工程交付流程.md) §6–§7。机器契约：`workflow_contract.v1.feature_delivery_urls`、`closeout_delivery_reminder`、`chapter_delivery.webui_*`。

## 何时必须执行

触发任一即强制：

- 改了 `.phtml` / layout / widget / partial / Taglib 渲染
- 改了后台或前台 Controller 页面输出
- 改了用户可见交互（表单、Toast、菜单、配置页、结账等）
- 用户要求「验收 / 交付 / 完成汇报」且表面含 Web

纯 Service / 无 UI 的 CLI：Browser 写 `N/A`，但交付地址小节仍须写 CLI 入口或 `N/A` 理由。

## Browser 工具（客户端无关）

**不绑定某一 IDE / 某一厂商。** 使用**当前 AI 宿主已提供的、能真实打开页面并交互**的 Browser 能力，例如：

| 宿主示例 | 可用能力（择一即可） |
|----------|----------------------|
| Cursor | 内置 / IDE Browser、Browser MCP |
| Codex / Claude Code / 其他 | 宿主自带 Browser、Playwright/Puppeteer 驱动的真实浏览器、等价操作员自动化 |

硬要求：

1. 必须是**真实页面交互**（导航、点击、填写、提交、观察 Toast/跳转/DOM），不是 HTTP 探活。
2. **禁止写死**「只能用 Cursor 内置 Browser」——规范只要求「宿主可用的真实 Browser」。
3. 当前宿主**没有任何**可交互 Browser 时：不得宣称 Web/UI 完成；只能报「代码已改，WebUI 验收未完成（宿主无 Browser）」并列出已探活 URL 供人工续测。

## 门禁 A：Browser 操作员自测（WB-OP）

1. **先有用例**：URL、步骤、期望结果（来自 `doc/需求.md` 或 TaskContract）；禁止先写代码后补「随便点一下」。
2. **起真实 WLS**（测试实例），确认 Worker/静态资源已加载本次改动。
3. **打开当前宿主可用的真实 Browser，且打开即禁用 HTTP 缓存（硬，`browser_cache_disabled_on_open`）**，再按用例逐步操作（点击、填写、提交、看 Toast/跳转）。
3a0c. **Google Chrome 连接前先复用（硬契约，`google_chrome_reuse_before_connect`）**：要操作**用户本机已登录的 Google Chrome**（chrome-devtools、CDP、社媒、邮箱、第三方站）时，导航、点击、填写或脚本之前必须先读 `~/.cursor/chrome-devtools-grant.json`。`owner_pid` 还在且 `socket` 还在 → 只调用已经挂上的 MCP `user-chrome-devtools`。禁止 `puppeteer.connect`、禁止直连 `ws_endpoint` 或 `127.0.0.1:9222`、禁止再起 `chrome-devtools-mcp`、禁止 `--autoConnect` 或新的 `--wsEndpoint`。记录没有或主人已死，仍然禁止自己开连接，只走启动器 `chrome-devtools-reuse.mjs`（它桥接，或向 Chrome 申请一次）。MCP 失败或 `list_pages` 为空就停，禁止改走 CDP/JS 直连。每一条新的调试连接都会再问「要允许远程调试吗」，Chrome 不会记住。不要点掉顶栏里关掉远程调试的控件。编辑器内置验收 Browser 不走本条。
3a0. **用户 Chrome 按功能使用标签组（硬，`browser_tab_group_identity`）**：Agent 操作**用户本机 Google Chrome**（chrome-devtools 连上的那个，含社媒注册、邮箱、第三方站）时，先开或复用**一个**标签组，标题就是这次功能的身份，形如 `AI·{功能短名}`。一个功能一组。新开的页只放进这一组，也只操作这一组里的页。禁止把页开进用户看不见的隔离上下文，禁止在用户原有标签里混着点。不要为了建组去把 Chrome 整窗抢到前台。这一功能收口（做完、停住或放弃）时删掉该组及其标签。编辑器内置验收 Browser 没有 Chrome 标签组，不走本条。建不出组就停，不要把无组标签当成已经分组。
3a. **操作员 Browser 默认虚拟平面 / 非抢占后台（硬，`browser_operator_non_preemptive`）**：WB-OP（及同类自动化：默认无头 Playwright 等）是**一套虚拟操作面**——在宿主 Browser / webview / 工具通道内完成点击与填写，**禁止**与用户抢 OS/IDE 焦点、鼠标、键盘。Cursor ide-browser：`browser_navigate` **省略** `position`（后台开页、保留用户焦点）；**禁止**默认传 `position:"active"`、把 Browser 面板/有头 Chromium 强行拉到前台，或用会夺取指针/按键的系统级键鼠注入去点验收页。后台 ≠ 免测——仍须按用例跑完 WB-OP。仅当用户**明确**要求观看/聚焦 Browser 时才可前台（与 `e2e_playwright_headless_default` 同精神）。
3b. **打开即抹掉自动化检测标志（硬，`browser_strip_automation_flags`）**：与禁缓存同序、在页面脚本跑人机验证之前执行。WB-OP / Playwright 必须像真人浏览器，否则云端 reCAPTCHA / 人机验证会按「自动化」拦截登录与提交。
   - **宿主 Browser（Cursor ide-browser 等）**：CDP `Page.addScriptToEvaluateOnNewDocument`（或等价 init script）注入：把 `navigator.webdriver` 置为 `undefined`/`false`；再 `browser_navigate`（**禁止** `browser_cdp` `Page.reload`——在 Cursor 上会重载整个工作台窗口并杀死全部智能体）。
   - **正式 Playwright runner**：Chromium `launchOptions` 须含 `--disable-blink-features=AutomationControlled`，并用 `ignoreDefaultArgs` 去掉 `--enable-automation`；`context.addInitScript` 同样清掉 `navigator.webdriver`（仓库 `tests/e2e/playwright.config.js` 已默认开启）。
   - **禁止**：带着默认 `navigator.webdriver===true` / AutomationControlled 去点登录、提交、人机验证；禁止把「Human-machine verification failed / reCAPTCHA 拦自动化」写成 WB-OP pass 或甩测借口。
4. **禁止替代物**（真机 Web 测试硬门槛）：
   - **真机定义**：宿主 Browser 打开验收 URL → 工具通道 `browser_click` / `browser_fill` / `browser_press_key` 等真操作员动作 → **`browser_take_screenshot` 改动面** → Agent **宿主 Read 截图文件（视觉）** 核对文案/布局/交互态，并按审图查裁切/溢出/一字竖排/密度挤压（`acceptance_phase_requires_shentu`）；可见 fail **同回合修好**再报 PASS
   - 禁止只用 `curl` / `http:request` 宣称页面可用
   - 禁止只用 PHPUnit / 契约测试宣称 UI 完成
   - **禁止**仅用 CDP `Runtime.evaluate` / `getBoundingClientRect` 尺寸数字 / DOM 文本抽取 / Network 拦截 / 页内 `fetch` / 只 snapshot YAML **不截图 Read** / **拍了截图却不 Read** 冒充 WB-OP 或视觉 PASS（evaluate/metrics 可作辅助诊断，**不得**作为 Web/视觉闭环主证据）
   - 禁止「代码已改，请用户自己打开看」代替 AI 自测（宿主无 Browser 时除外，须明确标注未完成）
   - 禁止带着默认磁盘缓存验收本回合改过的 CSS/JS/HTML（易误判「没改到」）
   - 禁止未抹自动化标志就宣称登录/人机验证路径已验收
   - 禁止默认抢占式前台打开验收 Browser（须后台非抢占，见 3a）
5. 未跑通用例时，汇报只能写：**「代码已改，WebUI 验收未完成」**，禁止写「已完成 / 已交付」。

## 门禁 A2：Playwright 端到端（E2E，硬，`ui_feature_requires_e2e` + `plan_full_pathway_e2e_suite` + `forbid_user_manual_test_handoff`）

凡 **`work_kind=feature`**（不限 participate / browser / UI 路径；后端修复同样适用；`non_feature` 除外）还必须：

1. **计划**：每个章节硬绑定独立 `acceptance.type=e2e`（description 须含完整功能通路/前后端/Playwright 等信号；Agent **自动编写并跑通**该章用例，自行闭环，禁止甩给人）。
2. **计划级组套件**：另含 `id=e2e-plan-suite`（或描述含「计划链路/功能链路/e2e组/完整功能通路」）；**全部章节通路 e2e PASS 之后**，统一再跑整条功能链路组测。
3. **真实执行** `php bin/w e2e:run <模块 test/e2e/...spec.js> --project=chromium`（或 `npx playwright test …` + 仓库 `tests/e2e/playwright.config.js`），**默认无头**（`e2e_playwright_headless_default`：不自动弹 Chromium；仅显式 `--headed`/`--ui` 或用户要求观看时才有界面），并把 **PASS evidence** 写入对应验收项；**status 必须为 `passed`**（禁止 `skipped`/`na` 冒充）。组套件 evidence 还须含 suite/组测/多 `.spec.js`/功能链路等信号。
4. **仅正式 runner（硬，`e2e_playwright_formal_runner_only`）**：Playwright 必须由 runner 管生命周期（结束自动收浏览器）。**禁止** Agent 用 `node -e` / 一次性 `chromium.launch` 探活、后台挂起不管，导致 `chrome-headless-shell` 残留（含音频/CPU 泄漏）。缺覆盖则补模块 `Test/e2e` / `test/e2e` 的 `.spec.js` 再走正式入口。宿主 WB-OP（IDE Browser）不受本条约束。
5. **AI 录制落点（硬，`e2e_ai_record_into_module_formal_path`）**：录制脚本进所属模块 `test/e2e`/`Test/e2e` 的 `frontend/` 或 `backend/`；优先 `data-testid`；录完仍用本条正式 runner。细则：`tests/e2e/AI录制与发布门禁.md`。
6. **全量发布前购物通路（硬，`full_release_requires_commerce_pathway_e2e`）**：用户明示全量发布 / 购物相关生产同步前，必须 `php bin/w e2e:run --suite=commerce-release` 全 PASS（清单 `tests/e2e/manifests/commerce-release-gate.v1.json`；可控支付驱动，不绑 PayPal 钱包 DOM）。真沙盒可选 `commerce-paypal-sandbox`。未过只能报「发布门禁未过」。不是仓库全部 smoke。
7. **禁止冒充 e2e**：仅 `curl`、仅 IDE Browser CDP `Runtime.evaluate`、口头「浏览器点过了」→ `e2e_evidence_weak` / `plan_suite_e2e_evidence_weak`，`closeout_allowed=false`。
8. **禁止半截汇报 / 甩测给用户**：不得写「请刷新后再试 / 请你测试 / 请自行验证」；只做部分章节、未跑章 e2e 或未跑组套件 → 只能报 **「代码已改，e2e 未通过」**，禁止宣称计划完成。
9. 与 WB-OP 关系：操作员 Browser（WB-OP）**不能替代**本门禁；两者都需要时都要做。

证据须含可机读信号之一：`e2e:run` / `playwright` / `.spec.js` / `passed(N)`。

### A2.1 门禁前置体检与单实例（硬，架构级）

`php bin/w e2e:run` 在启动 Playwright 前会跑前置体检（`Weline\Framework\Test\Service\E2eGatePreflight`）：

| 检查 | 行为 | 为什么 |
|------|------|--------|
| 单实例租约 | `var/process/e2e_release_gate.lock`（flock）被占用即 fail-closed，并打印持有者 pid/suite/command | 并发跑两个门禁会互抢 WLS Worker、FPC 构建锁与主题布局编译锁，把功能用例变成 `worker_timeout` 假失败 |
| 浏览器残留 | 启动前清理 `chrome-headless-shell` 等残留 | 上一轮崩溃留下的浏览器会持续吃 CPU/内存 |
| 本机负载 | 1 分钟负载 / 核数 > `WELINE_E2E_MAX_LOAD_PER_CPU`（默认 2.0）→ 套件运行 fail-closed；单 spec 调试可 `--allow-busy` | 高负载下 15s 的 Worker 请求超时会先于断言触发 |
| 站点探活 | 跑 `tests/e2e/framework/runtime-info.php`，目标 origin 不可达 → fail-closed | WLS 没起就开跑只会得到一屏超时 |
| 主题探针 | `websites_theme_application` 权威解析；`database_error` → fail-closed | 主题表 schema 漂移会让整站渲染降级，用例失败却看不出原因 |

**后台任务让路（硬）**：租约持有期间，`cron:task:run` 与 `queue:run` 主动跳过（缓存预热、AI 翻译重试、CDN 预热会持续抢 Worker 与数据库）。租约随 `e2e:run` 进程退出自动释放，崩溃也由 flock 兜底，不需要人工恢复。

**夹具超时（硬）**：`execFileSync` 调 PHP 夹具（带 stdin）默认 180s 超时（`WELINE_E2E_FIXTURE_TIMEOUT_MS`）。夹具卡死时用例以可读错误失败，而不是把整轮门禁同步冻住。

**过滤运行（硬）**：`--case-id` 先解析到声明该 `[case:ID]` 的 spec 文件，再交给 Playwright。禁止「收集全部 spec + `--grep`」——一个非法的 spec→spec `require` 会让所有过滤运行一起报 `should not import test file`。`E2eCollectionContractTest` 守住这条契约。

**跳过预算（硬）**：套件运行会额外产出 JSON 报告（`tests/e2e/test-results/gate-summary.json`），`e2e:run` 按 `[case:ID]` 对账。只有清单 `allowed_skips` 里显式声明原因的用例才允许 `test.skip`；出现新的静默跳过一个就让门禁失败（`Weline\Framework\Test\Service\E2eGateSkipBudget`）。豁免必须带原因，修好后删除豁免。

### 打开即禁用缓存（WB-CACHE，硬）

每次**打开或导航**验收页之前必须禁用该会话的 HTTP 缓存；**默认磁盘缓存会导致本回合 CSS/JS/HTML 误判 PASS**（旧 bundle 仍画出「已修好」的假象）。不要求清空整个浏览器用户配置缓存（宿主常禁止）。

| 宿主示例 | 推荐动作（按序） |
|----------|------------------|
| Cursor ide-browser | `Network.enable` → `Network.setCacheDisabled({cacheDisabled:true})` → `browser_navigate`；**验收导航 URL 必须带安装级 `w_fpc_pierce=<secret>`**（只许 `FpcPierceStamp::buildQuerySuffix()` / `ensureSecret()`；`ensureSecret()` 会把落后的 `generated/framework/fpc_pierce_secret` 追平 env 真源。禁止直接 `cat` 兜底文件当章。用 `?`/`&`，禁止叠第二个 `?`）——无穿章则 `_wb_nc`/诊断 query 不能打穿 **HTML** FPC；**本回合改过静态资源时，还必须再带 `_wb_nc=<unix_ms>`**（Nginx 对静态 location 亦将 `_wb_nc`/`_weline_dev` 打回 `@wls_static_origin` remirror，避免 `generated/static/live` 旧叶），并抽检已加载脚本/样式正文含本回合标记（`fetch(...,{cache:'no-store'})` 或 curl `Cache-Control: no-cache`）；若 `setCacheDisabled` 被拒：注明降级并用 pierce+`_wb_nc=` 再 navigate（或关标签再开）；**禁止** `browser_cdp` `Page.reload`（会重载整个 Cursor 窗口、杀死全部智能体） |
| Playwright / Puppeteer / 其它 CDP | 等价 CDP `Network.setCacheDisabled`，或会话级禁用缓存后再导航；验收 URL 同样须穿章；本回合改静态时再 cache-bust query + 正文抽检（Playwright 页内 `page.reload` 可用——不是 Cursor `browser_cdp`） |
| 无 CDP 能力 | 对验收 URL **必须**带穿章 + 缓存破坏 query；仍须在日志注明限制 |

**禁止假 PASS**：跳过禁缓存或跳过穿章就宣称 WB-OP PASS（明示 `visitor-path` HIT 探针除外）；仅用 CDP `Runtime.evaluate` 触发 UI、却从未用操作员 `browser_click` 证明同路径；未抽检本回合静态正文却声称「已加载新 JS/CSS」。

打开顺序（机器契约 `closeout_delivery_reminder.browser_open_order`）：

```text
probe_http_with_max_time_before_navigate → prefer_background_non_preemptive_navigate → disable_http_cache_for_session → strip_automation_detection_flags → navigate_after_cache_disabled_never_page_reload → prove_this_turn_static_when_changed → run_wb_op_and_optional_wb_vis
```

### 卡住即 fail-closed 释放（WB-FAIL，硬，`browser_operator_fail_closed_release`）

中途 Browser 挂死会拖死整轮 Agent（Cursor「Explored N tools, 1 browser action」后停住）。**禁止无限等待**。

1. **打开前探活**：对字面验收 URL 执行 `curl --max-time 5`（禁止 10/15/30s）；仅接受 `200`/`302`/`308`/`401`/`403`。超时 / DNS 失败 / 连不上 / Host 畸形（token 当主机名、无可用 FQDN、有 `*.test.weline.com` 却不用）→ **禁止** `browser_navigate`，直接报「代码已改，WebUI 验收未完成」+ 探活错误。
2. **异常即关**：任一 Browser 工具超时、报错、`No browser tab`、lock 卡住、导航空转 → **立即** `browser_lock` unlock（若已锁）→ 关闭本回合全部验收标签 → 可选 `php bin/w e2e:cleanup-browsers` → 汇报阻断；**禁止**继续持 lock 跑长 shell。
3. **重试上限**：同 URL 导航重试 ≤2 次，仍失败则 fail-closed 收口，不得空转。
4. 与门禁 D 关系：门禁 D 管**交付后**关标签；本条管**中途卡住**强制释放，避免宿主会话冻住。

## 门禁 B：视觉证据（WB-VIS）+ 截图审图（硬）

适用：**任何** Web/UI/.phtml/CSS/页面改动或有视觉布局的前台/后台 UI，且**当前宿主能截图**。

- **硬**：交互后至少一张改动面 `browser_take_screenshot`，随后宿主 **Read 该截图**（视觉）并跑审图清单；**拍了不 Read = 未做 WB-VIS**
- fail-closed：可见左侧/边缘裁切、溢出、一字竖排、名称被操作列挤没 → **同回合修布局**，禁止用 metrics「宽度够」宣称 PASS
- 至少覆盖断点：≈768 / ≥1024；表面面向手机时再加 375（相关时再加 1440）
- 截图存归属模块 `doc/evidence/`（分章则 `doc/evidence/ch{N}/`）
- 模块若有 `doc/原型设计.md` 则对照视觉清单；**无该文件时不虚构原型验收**
- 无截图能力或非视觉面：WB-VIS 记 `N/A` 并写明原因，但 **WB-OP 仍须完成**（有可交互 Browser 时）；无法截图 Read 时只能报「WebUI 验收未完成」

## 门禁 C：交付地址汇报（每次功能完成必报）

### 本机默认 Host（硬）

| 项 | 规则 |
|---|---|
| **默认主 Host** | `{project_hash}.test.weline.com`（例：`p05113ef3.test.weline.com`） |
| **主链形态** | `https://{project_hash}.test.weline.com/path`（托管 Nginx 80/443；http 会 308 到 https） |
| **禁止带端口** | 本机交付/汇报 URL **一律不带** `:端口`（含 WLS Worker `:9555`）；无端口探活不通则如实报阻塞，禁止改用带端口地址 |
| **禁止作主验收** | `*.weline.test`（例：`p05113ef3.weline.test`）——即使 `/etc/hosts` 也解析，也不得作为交付主链 |
| **回退** | 仅当不存在可用的 `*.test.weline.com` 时，才用 `127.0.0.1` / `localhost` |
| **MCP 契约** | `agent_guidance.feature_delivery_urls`（含 `default_local_host` / `forbidden_primary_hosts`）、`closeout_delivery_reminder`、`hard_constraints.feature_delivery_urls` |
| **技能 / 规则** | Cursor 技能 `local-browser-urls`；仓库 `.cursor/rules/local-browser-urls.mdc` |

面向用户的**最终/阶段性交付回复末尾**必须有独立小节：

```markdown
## 交付地址

- [后台系统配置](https://p05113ef3.test.weline.com/后台前缀/system-config/...?w_fpc_pierce=<把<install_secret>替换为当前生效真实值>)
- [前台某某页](https://p05113ef3.test.weline.com/path?w_fpc_pierce=<把<install_secret>替换为当前生效真实值>)
- API / Query：`w_query ...` 或 N/A
```

> 上面是**模板**：`<…>` 只是给你看的占位符，**交付给用户的链接里必须已替换成真实值**。占位符链接等于未交付。

硬要求：

| 项 | 要求 |
|----|------|
| 小节标题 | `交付地址`（或 `Delivery URLs`） |
| 主验收链接 | 可点击 Markdown `[名称](http(s)://完整URL)`（本机 WLS 常为 `http://`） |
| FPC 打穿章 | 店面/后台**主验收** URL（含规划/会话/related_web_urls）**必须**带安装级 `w_fpc_pierce=`（`FpcPierceStamp::ensureSecret()`：env `wls.fpc_pierce_secret` 优先、`generated/framework/fpc_pierce_secret` 兜底）；已有 query 用 `&`，禁止叠第二个 `?`。**HARD · 交付链接里的章必须是已解析的真实值**：`<PIERCE>` / `<install_secret>` / `PIERCE` 等占位符链接 = **未交付地址**（点开送字面量，`var/server/nginx/conf/fpc-pierce.map.conf` 匹配不上 → FPC HIT，等于谎称已打穿）。**env 与兜底文件不一致时以 env/map 为准**，用兜底值会「看着带章、实际仍 HIT」。规则/文档/模板正文仍**禁止**写死密钥值（会轮换即过期误导），只写取法；交付/汇报链接内联真实值允许（本地开发章不是生产凭据） |
| 穿透自证 | 交付前必须证明章生效：同一 URL 带章 `x-wls-fpc-status: MISS` + `cache-control: … no-store`，不带章 `HIT`；**两者都 HIT = 章未生效**，先修密钥源再交付，不得照发 |
| 默认 Host | `{project_hash}.test.weline.com`（例：`p05113ef3.test.weline.com`）；**禁止**把 `*.weline.test` 当作主验收 Host |
| 探活 | 交付前对字面 URL（含穿章）`curl` 探活；失败不得交死链 |
| 覆盖面 | 本功能涉及的全部前台页、后台页；有 API 一并列出 |
| visitor-path | 仅当用例明示测访客 FPC HIT / html-disk 时，可无穿章并标注 `visitor-path`（次链） |
| 无 UI | 写 `N/A` + CLI/接口入口，**禁止省略整节** |

禁止：

- 省略「交付地址」小节
- 主验收店面/后台链接缺 `w_fpc_pierce=`
- 主验收链接的 `w_fpc_pierce=` 值是占位符（`<PIERCE>` / `<install_secret>` / `PIERCE`）而非已解析的真实值——占位符链接=未交付
- 章值与环境/边缘 map 不一致（看着带章、实际仍 FPC HIT）
- 臆造路由 / Host
- 主链用仅某客户端可点的伪协议（如 `command:simpleBrowser.api.open`）——主链用标准 `http(s)://…` Markdown 链接；宿主 opener 仅可作辅链
- 有可用 `*.test.weline.com` Host 时强行改成 `127.0.0.1`
- 有可用 `*.test.weline.com` 时把主验收写成 `*.weline.test`（即使 `/etc/hosts` 也解析后者）
- 仅变色「打开」文字、无 Markdown 链接语法
- 把源码路径拼成假 URL（如 `…/app/code/.../*.php`）

技能细节：`local-browser-urls`（探活、Host 优先、穿章、query 勿二次编码）。

## 标准收口顺序（固定）

```text
1. 用例已定义（URL + 步骤 + 期望）
2. 代码 / Schema / i18n:collect / setup:upgrade 等前置完成
3. curl --max-time 探活字面 URL（失败则不得开 Browser）
4. AI 用当前宿主真实 Browser：**先禁用 HTTP 缓存**，再跑完 WB-OP（必要时 WB-VIS 截图）；卡住则 fail-closed unlock+关标签
5. 用户可见回复：结论 + 证据摘要 + 末尾「交付地址」
6. **立即关闭**本回合打开的全部验收 Browser 标签/webview（硬：`browser_release_after_delivery`）
7. 开发日志写入：用例结果、截图路径、URL 清单、所用 Browser 工具名、缓存禁用方式、已关闭验收 Browser
```

## 门禁 D：汇报交付地址后关闭 Browser（WB-REL，硬）

顺序固定：**先写「交付地址」，再关 Browser**。禁止测完不关、禁止把空转标签留给用户手动清。

1. 凡本回合为验收打开过宿主真实 Browser（含 Cursor Glass / Simple Browser / ide-browser、Playwright 会话等），在面向用户的「交付地址」小节写出之后，**必须立即关闭**这些标签/会话。
2. Cursor：先 `browser_lock` unlock（若已锁），再对验收标签逐个 `browser_tabs` `action=close`；不得只 unlock 不关。
3. 其它宿主：结束/关闭等价操作员浏览器会话，不留后台空转进程。
4. **例外**：仅当用户**明确**要求保留标签时可不关，并在汇报中注明「按用户要求保留 Browser」。
5. 本回合从未打开过 Browser（纯逻辑 / N/A）：本门禁记 `N/A`。
6. 违规形态：交付后仍挂着 Browser 标签导致 Renderer 空转占 CPU——视为收口未完成。
7. **工具收口（推荐强制）**：除宿主 Browser 关标签外，Agent/CI 还应清理自动化残留进程：
   - `php bin/w e2e:run …` 结束后会自动跑清理（Playwright `globalTeardown` + PHP 二次收口）
   - 手动/验收后补清：`php bin/w e2e:cleanup-browsers`（可选 `--close-acceptance-tabs` 关闭系统 Chrome 里 `*.test.weline.com` 验收标签）
   - 干跑：`php bin/w e2e:cleanup-browsers --dry-run`
   - 清理对象：`chrome-headless-shell` / Chrome for Testing / 失效 `chrome-devtools-mcp`（9222 已死）/ `/tmp` 临时 profile；**不退出**用户日常 Google Chrome
   - 禁清：`PLAYWRIGHT_BROWSER_CLEANUP=0` 或 `WELINE_E2E_BROWSER_CLEANUP=0`

## 会话纠正清单

| 违规 | 正确做法 |
|------|----------|
| 「代码改完了」无 Browser | 补跑 WB-OP；未跑则改口为验收未完成 |
| 只 curl 200 就交 UI | curl 只探活；交互必须真实 Browser |
| 带着默认缓存验本回合 CSS/JS | 打开前 `setCacheDisabled` 再 `browser_navigate`；禁止 `browser_cdp` `Page.reload` |
| `browser_cdp` `Page.reload`「清缓存」 | 会重载整个 Cursor 工作台；改用 `setCacheDisabled` 或 `_wb_nc=` 再 navigate |
| 默认 `position:active` / 抢鼠标键盘 | 虚拟平面后台开页（省略 `position`）；禁止与用户抢焦点/键鼠；仅用户要求观看时前台 |
| 交付不写地址 | 末尾补「交付地址」小节 |
| 让用户自己找路由 | AI 列出探活过的完整 http(s) 链接 |
| 主 Host 写成 `*.weline.test` | 改用 `{project_hash}.test.weline.com` |
| 规范写死某一 IDE Browser | 改用「宿主可用真实 Browser」表述 |
| 写完交付地址仍不关 Browser | 立即 unlock + close 本回合验收标签；用户未要求保留则不得留下 |
| 错误 Host / 无超时 curl 后开 Browser 卡住 | 先 `curl --max-time 5`；卡住立即 unlock+关标签（`browser_operator_fail_closed_release`） |

## 相关

- [AI工程交付流程.md](../../Ai/doc/AI工程交付流程.md)
- [AI硬规则索引.md](../../Ai/doc/AI硬规则索引.md)
- [开发标准与验收.md](./开发标准与验收.md)
