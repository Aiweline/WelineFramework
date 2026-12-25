# Theme 开发总指南

> **写任何 `.phtml` / 模板 / 布局 / 部件前**：先读 [AI硬规则索引.md](../../../Ai/doc/AI硬规则索引.md) 与 [Taglib 场景映射表.md](../../../Taglib/doc/场景映射表.md)。
>
> **统一入口（先读）**：[主题统一规范](../theme-unified-spec.md) — 默认主题=机制、设计主题=品牌、同 key 文件覆盖契约、品牌内容迁出流程、验收清单；本指南只展开操作细节。
>
> **先判 `work_mode`（硬）**：维护默认主题 / 新开 design / Theme PHP 运行时是三件事。工程团队主题席须先声明 `work_mode∈{default_theme,design_theme,theme_module_runtime}` 再落文件——完整双模式手册见 [主题开发.md](../../../../../../dev/ai-command/ai/主题开发.md)；新建 design 操作摘要见 [theme-inheritance「新建设计主题」](../theme-inheritance-and-file-conventions.md#新建设计主题操作摘要)。
>
> **`design_theme` 继承硬禁（`theme_design_must_inherit_not_mutate_source_widgets`）**：已有 `app/design/{Vendor}/{theme}` 时，改外观**只能**在 design 树继承覆盖；**禁止**直接改上游 `app/code` 主题源。若仅靠 design 继承做不到 → **停手询问用户**（框架/默认层缺口），禁止静默改上游解围。
>
> **默认层禁 `!important`（`theme_default_forbids_css_important`）**：默认主题视觉/布局 CSS **禁止** `!important`；须靠级联原生生效，便于自定义主题继承覆盖。流程见 [主题开发.md「默认层级联与 design 继承改法」](../../../../../../dev/ai-command/ai/主题开发.md) 与 [theme-css-variables-only.md](../theme-css-variables-only.md)。
>
> **`theme.css` 架构≠风格（`theme_css_architecture_not_style_shell`）**：`assets/css/theme.css` 只定主题架构。Token/变量：外观盘 → `theme:disk:compile` → theme-head 合包。风格叶**禁止**进 `theme.css` / theme-head 布局合包；店面 chrome 仍走部件 bake——**加强合包 ≠ 拆 header 风格**。详见 [theme-css-architecture-vs-style.md](../theme-css-architecture-vs-style.md) 与 [主题开发.md Mode A](../../../../../../dev/ai-command/ai/主题开发.md)。
>
> 适用范围：WelineFramework 当前主题开发、布局开发、部件开发、主题覆盖、前端请求链路、Taglib 与可视化编辑器相关开发。
>
> MCP / AI 侧将本指南视为 **`frontend_development`（前端开发规范）** 表面；其中「前台 section 身份属性（`weline-code`）」只是规范条目之一，不是独立技能名。

## 1. 先读什么

建议按下面顺序建立上下文，再动源码：

0. **先判 work_mode** → [主题开发.md](../../../../../../dev/ai-command/ai/主题开发.md) Mode A/B/C；新建 design 再读 inheritance「新建设计主题」节
1. `AGENTS.md`
2. `app/code/Weline/Ai/doc/AI开发治理.md`
3. `app/code/Weline/Theme/doc/README.md`
4. `app/code/Weline/Theme/doc/theme-inheritance-and-file-conventions.md`
5. `app/code/Weline/Theme/view/theme/README.md`
6. 按任务命中以下专项文档：
   - 主题继承/文件落点：`app/code/Weline/Theme/doc/theme-inheritance-and-file-conventions.md`
   - 布局：`app/code/Weline/Theme/doc/layout-discovery-guide.md`
   - **布局固化与应用部件默认注入（权威）**：`app/code/Weline/Theme/doc/布局固化与默认注入.md`
   - 部件：`app/code/Weline/Theme/doc/部件开发指南.md`
   - Slot 属性：`app/code/Weline/Theme/doc/widget-slot-attributes.md`
   - **前台 section `weline-code`（强约束）**：`app/code/Weline/Theme/doc/frontend-section-weline-code.md`
   - **CSS/PHTML 变量强约束（`REQ-THEME-0007`）**：`app/code/Weline/Theme/doc/theme-css-variables-only.md`（审计清单：`theme-hardcoded-visual-audit.md`）
   - **基础视觉与激活/对比度规范（`w-` 类 + `--w-*` Token）**：`app/code/Weline/Theme/doc/设计系统/基础视觉规范.md`（`w-button` 为唯一按钮原语，`button.phtml` 通用组件亦走 `--w-btn-*` 槽位；禁平行 `w-btn` 类、组件私有 hover 与 `btn-*` 混搭；徽标/激活类、实底深背景自动浅字、反色面按钮、自定义主题变量继承）
   - **theme.css 架构 vs 风格（硬）**：`app/code/Weline/Theme/doc/theme-css-architecture-vs-style.md`
   - Theme.js：`app/code/Weline/Theme/doc/Theme.js使用指南.md`
   - **主题发布 ↔ 店面世代身份（维护必读）**：`app/code/Weline/Theme/doc/架构/主题开发与店面世代.md`
   - 浏览器业务请求：`app/code/Weline/Frontend/doc/Weline.Api使用指南.md`
   - 前端勾连总图：`app/code/Weline/Frontend/doc/架构/店面世代与前端工作流.md`
   - Taglib：`app/code/Weline/Taglib/doc/README.md`

不要先读 `view/tpl`、`generated/`、旧计划文档或历史任务记录来猜当前规则。

## 2. 先判断你在改哪一层

### 2.1 Layout

适合做这些事：

- 页面骨架
- 区域分区
- `<w:slot>`、`<w:hook>`、`<w:block>`、`<w:widget>` 挂载点
- 页面级默认 `meta`
- 页面级默认 widget/slot seed

当前源路径：

- `app/code/Weline/Theme/view/theme/{area}/layouts/{layoutType}/{option}.phtml`
- `app/design/{Vendor}/{theme}/frontend/layouts/{layoutType}/{option}.phtml`
- `app/design/{Vendor}/{theme}/theme/frontend/layouts/{layoutType}/{option}.phtml`
- `app/design/{Vendor}/{theme}/view/theme/frontend/layouts/{layoutType}/{option}.phtml`

`layoutType` 允许嵌套（目录含 `/`）。路径约定：**末段文件名 = `option`，前面的目录段拼成 `layoutType`**。

正确示例（与公开路由 `customer/account/login` 对齐）：

```text
layouts/account/login/default.phtml
→ layoutType=account/login，option=default
→ 控制器：protected ?string $layoutType = 'account/login';
```

不要写成：

```text
layouts/account/login.phtml          # 那是 layoutType=account，option=login（扁平 option）
account.login                        # 点号旧式会拆成 type=account + option=login，与嵌套约定不同
```

嵌套与点号对照、发现优先级细则见 [`../theme-inheritance-and-file-conventions.md`](../theme-inheritance-and-file-conventions.md) 与 [`../layout-discovery-guide.md`](../layout-discovery-guide.md)。

规则：

- `app/design` 可以覆盖 `Weline_Theme` 默认布局。
- 业务模块 `view/theme` 只能追加新布局，不能覆盖 `Weline_Theme` 默认布局。
- 同逻辑 key 的发现优先级固定为：`app/design` 主题链 -> `Weline_Theme/view/theme` -> 其他模块 `view/theme`。

### 2.2 Partial

适合做这些事：

- header/footer/sidebar/breadcrumb/head 等可复用片段
- layout 内部局部结构
- 由主题配置切换的局部模板

当前源路径：

- `app/code/Weline/Theme/view/theme/{area}/partials/{type}/{option}.phtml`
- 对应设计主题可在 `app/design/**/frontend/partials/...` 或 `view/theme/frontend/partials/...` 覆盖

不要把完整业务流程塞进 partial。

**页头页尾强契约**：header/footer 是主题 chrome，不是布局私有内容。布局只能通过 `<w:block class="Weline\Theme\Block\Partials" type="header|footer">` 挂载，禁止写死默认 Theme 或其他模块的 chrome；即使页面回退到模块布局，也必须解析到当前活动主题的 header/footer。详见 [主题页头页尾强契约](../主题页头页尾强契约.md)。

### 2.3 Component

适合做这些事：

- button/card/input/modal/table/badge 等基础可复用 UI 原语
- 表单控件、基础容器、通用展示单元

当前源路径：

- `app/code/Weline/Theme/view/theme/{area}/components/*.phtml`

组件要尽量保持“无业务、可组合、可复用”。

### 2.4 Widget

适合做这些事：

- 可视化编辑器要消费的可拖拽部件
- 运营可配置参数的内容块
- 需要 `@widget.*` / `@param` 元数据的模块化页面部件

当前源路径：

- 模板：`app/code/{Vendor}/{Module}/view/theme/{area}/widgets/{type}/{code}/default.phtml`
- 注册表：`app/code/{Vendor}/{Module}/extends/module/Weline_Widget/{ModuleName}/widget.php`

说明：

- 当前推荐注册方式是集中定义：`extends/module/Weline_Widget/{ModuleName}/widget.php`
- 旧的 `extends/Weline_Widget/...` 仍有兼容扫描，但不要再把它当首选模式
- 部件元数据优先来自模板头部的 `@widget.*` 与 `@param` 注释

### 2.5 Taglib

适合做这些事：

- 需要模板语义扩展时
- 需要 `<w:...>` 自定义标签时
- 需要把一套模板规则编译成统一输出时

不要为了一个普通布局片段就创建 Taglib。能用 layout / partial / component / widget 解决的，优先不用 Taglib。

### 预览与运行三态（身份权威）

Theme 请求里「当前主题 / Scope / draft|published / version」的权威来源只有三种，改预览或店面解析前必须先判定属于哪一态。全文见 [`../preview-and-runtime-modes.md`](../preview-and-runtime-modes.md)；MCP 技能 `weline-theme-development` 必读该文档。

| 状态 | 权威 | 入口要点 |
|------|------|----------|
| **可视化编辑预览** | **参数为主**（query + typed `editor_context`） | 编辑器 iframe → **真实店面 path** + `editor_mode`；勿种店面预览 Token；禁止 `theme-preview/content` 冒充画布 |
| **版本真实预览** | **Token 反解析参数为准**（URL 不能覆盖主题身份） | `start-preview` → 真实店面 + `weline_preview_token` |
| **正式（正常店面）** | **RequestContext / 路径 / Scope**；目标按 selection 选 P/formal，再读同 V/R 的 page/chrome/assets | 访客 URL；无有效预览 Token |

业务逻辑与交付路径必须与正式店面同构（MCP `preview_storefront_delivery_parity`）；只允许在身份装配层分支。

版本/路径改造按[主题固化物实施方案](./spec/layout-entity-per-version-isolation.md)执行（2026-09-25，任务 1–6 代码与本机转换已落地；Playwright UC 验收未跑）。release/revision 是内部数据引用；新运行不保留旧 r/d/s、current.json 或旧页面版本兼容。

### 可视化编辑器与 Weline UI 2.0

Theme Editor 不是演示壳。Weline UI 迁移只统一主题 token、通用组件、浮层和编辑器 chrome，不得删除或降级布局预览、部件库、结构视图、拖拽排序、inside/before/after 插入、嵌套 slot、版本/发布、锁、AI 与配置能力。重写成本接近独立项目的拖拽、富文本等专用引擎可继续保留，但必须由 Theme 模块持有、通过适配器接入，并且不能向全局输出第三方 UI 主题。

可视化拖拽固定采用双层协议：

- `theme-editor.js` 创建唯一 `session_id`，持有待拖部件、候选、取消态和提交去重状态。
- `editor-mode.js` 依据 iframe 内真实指针实时计算 `inside|before|after`、`sort_order` 与参考块，只通过 `drop-candidate` 上报。
- 父页复用与结构视图相同的 slot accept、exclusive、multiple、max 和保存链路；iframe 不拥有最终业务判定。
- 原生 iframe `drop` 丢失时，父页只能用同一 session 的最新短时候选兜底一次；Escape、离开边界、切换视图、刷新和 pagehide 必须清理，不得误插入或重复保存。
- 根内容 slot 的额外高度、绿色接纳边、前后插入线与状态标签只在 `body.editor-mode` 生效；正式前台布局不受影响。
- 每次变更同时回归结构视图和可视化视图，并在 375/768/1024/1440 下验证命中、边界、滚动、键盘取消和插入后实际渲染。

### 通用浮层与移动端自适应

菜单、Popover、Tooltip、Combobox、图标选择器和主题工具栏统一复用 `Weline.UI` 浮层原语。模板只声明 `data-w-component`、触发器、面板、语义 placement 与可选 `data-w-viewport-padding`，不要写 `left/top`、视口宽度补丁或独立 portal。共享内核会根据 visual viewport 与 safe area 自动翻转、限界、收缩、滚动并在缩放、滚动和旋转后重排；嵌套子层属于父层的逻辑交互区域，Escape 一次只关闭最上层并恢复焦点。移动端控件触控目标和面板宽高由 foundation 自动适配，业务主题只使用语义 token 调整视觉。

右键菜单仍使用同一 `data-w-component="menu"` 契约；可用不参与 Tab 顺序的微型虚拟触发器记录点击位置，但面板必须使用 `.w-menu` / `.w-menu__item` / `.w-menu__divider` 和 `data-tone` / `data-state`，不得在业务 CSS 重复背景、边框、阴影、hover 或视口定位。

### 表单控件与容器宽度

Weline UI 的原生 `input`、`select`、`textarea` 必须以包含块宽度为上限并允许在 flex/grid 中收缩；`.w-input`、`.w-select`、`.w-textarea` 默认填满可用宽度。不得依靠 modal 的 `overflow: hidden` 掩盖越界，也不要为单个页面重复添加宽度补丁。checkbox、radio、button、submit 等固有尺寸控件保持内容或组件定义的尺寸，不应用 full-width 规则。至少在普通表单、modal 和 375px 视口验证无表单控件导致的横向滚动。

### 2.6 Browser API / Theme.js

适合做这些事：

- 页面交互
- 浏览器侧数据刷新
- 前端 QueryProvider 调用
- 浏览器侧 stream / SSE 订阅

当前规则：

- **默认且唯一**：站内业务请求只能走 `theme.js -> Weline.Api.* -> worker/query-bin`（BinQuery）
- **禁止当回退**：不得先打 HTTP 控制器 / 原生 fetch，再把 BinQuery 写成 catch 降级；无 `Weline.Api` 时本地空数据，不得发明第二套原生通道
- 使用：
  - `Weline.Api.resource('provider')`
  - `Weline.Api.graph()`
  - `Weline.Api.createStream()` / `Weline.Api.stream()`

#### 前端 JS 模块加载（硬约束）

前台主题/部件/布局 **禁止** 用 `<script src="@static(...js)">`、裸 `<js>` 或自造 loader 拉取**业务模块级**脚本。必须：

1. 在模块 `view/statics/frontend/weline.modules.js`（或 `backend/`）注册；
2. 部件根节点 `data-weline-load` / `data-weline-declare`，或 head hook `module-declarations` 内 `Weline.declare(...)`；
3. **改完登记 / 新增 / 迁移模块后必须收集**：`php bin/w resource:compile welineModules`（或全量 `resource:compile`）。只改源 `weline.modules.js`、不 compile → 运行时 `Frontend|Backend/.../statics/base/weline.modules.js` 不会更新，店面仍读旧配置。

#### 部件静态资源固化（硬约束）

部件 CSS/JS **静态文件**须在 `<w:widget layout-source="…" source="…">`（或 `@widget.layout_source` / `@widget.source`）声明；派生 PHTML 保留声明，复用正常资源加载，按声明位置统一去重排放，不生成资源 sidecar。禁止所有部件内联 CSS/可执行 JS（含 style= 与 on*=）及模板裸资源标签。详见 [部件静态资源固化规范.md](../部件静态资源固化规范.md)、[部件开发指南.md](../部件开发指南.md)。

完整规范见 [前端JS模块加载规范.md](../前端JS模块加载规范.md)、[Theme.js使用指南.md](../Theme.js使用指南.md)。MCP 规则 id：`theme_js_module_declare_only`（含 bake head 静态 `.js` 书面例外）。

主题运行时会读取服务端唯一的 opaque meta 并立即预热 Scope/Backend Worker bootstrap。业务代码不得手工构造、复制或持久化 bootstrap ID，也不得在 Worker/身份失效后绕过刷新流程。

后台 `ModuleLoader` 对动态脚本使用 `loading / loaded / failed` 显式状态：同一逻辑路径（包括带 `_weline_retry` 的重试 URL）只保留一个 in-flight 请求，并发调用共享结果；只有 loaded，或预期全局模块已经就绪的服务端直出脚本，才可直接复用，声明阶段的按需加载 Proxy 不属于已就绪模块。服务端直出脚本存在但全局模块缺失、模块仅为不完整 fallback，或动态脚本触发 onerror 时，必须移除该元素，让上层清理 `loadingModules` 后的下一次用户刷新真正重新发起脚本请求，不得把残留的失败 `<script>` 误认为成功。加载器仅在真实失败后为同一路径附加递增的 `_weline_retry` 查询参数，绕过浏览器同页失败 URL 的负缓存；正常首次加载不附加该参数，继续使用既有静态资源缓存。

禁止：

- 禁止 `fetch`
- 禁止 `XMLHttpRequest`
- 禁止 `$.ajax`
- 禁止 `axios`
- 禁止手写 `/api/framework/query-bin`
- 禁止手写业务 REST URL
- 禁止「HTTP 主路径 + BinQuery 回退」（BinQuery 不是 fallback）
- 禁止部件/布局直接 `@static` / `<script src>` 加载已登记或应登记的 JS 模块（见上「前端 JS 模块加载」）

## 3. 当前 Theme 目录的权威位置

默认主题源目录是：

- `app/code/Weline/Theme/view/theme/frontend`
- `app/code/Weline/Theme/view/theme/backend`

目录分工：

- `layouts/`：页面骨架
- `partials/`：局部片段
- `components/`：基础 UI 原语
- `widgets/`：编辑器部件
- `variables/`：主题 token
- `colors/`：色盘覆盖
- `assets/css`：area 级公共样式
- `assets/js/theme.js`：统一前端运行时入口

`Weline_Frontend::theme/...`、`theme.json`、`design/frontend/default` 这类旧文档示例不能再当现行开发规范。

## 4. CSS 与样式约定

默认主题 CSS 契约：

- 共享默认主题组件类使用 `w-` 前缀
- 典型类包括：`w-btn`、`w-card`、`w-form-control`、`w-table`、`w-badge`、`w-alert`、`w-modal`
- 主题 token 使用：
  - 前端：`--weline-theme-*`（色盘叶子 `--color-*`；默认可继承合同见 `theme-semantic-color-matrix.md`）
  - 后端：`--backend-theme-*` / `--backend-color-*`
- **基础组件禁止私写色**：`w-button` / `w-input` / `w-alert` 等只消费上述语义 Token；品牌主题只改 `colors/_*.css` 叶子（MCP `theme_base_components_token_only`）
- **跨区组件必须按区域切换 token**：同一套 UI 若同时出现在前台与后台，须用明确 area 属性切换，并在组件根上强制标题/正文颜色；禁止在后台页面误用 `--weline-theme-*`（未注入时会回退成浅色底，再叠加 `bootstrap-dark` 的浅色 `h1–h6`，出现白底白字）
- 后台模块页必须按《[后端主题开发标准](../backend/后端主题开发标准.md)》使用 `w-backend-page` + `w-card`/`w-table`/`w-button` 等语义类；`page-title-box`/`card`/`card-body` 只保留在 `theme.css` 兼容层，新模板禁止再写
- 组件变量应引用主题 token，不要重新发明第二套不兼容变量体系

推荐：

- 业务结构可额外带模块自己的 BEM 类
- 默认主题能力优先复用 `w-*`

禁止：

- 新增无前缀全局基础组件类来替代 `w-*`
- 在可复用组件里大量硬编码颜色、边框、圆角、阴影

## 4.1 前端文案与 i18n（高压线 · 开发语言默认中文）

**开发成员约定（强制）**：前端开发语言默认**简体中文**。模板 / 菜单 / ACL / `__()` / `@lang` / `<lang>` 的用户可见源串必须写中文；**禁止**英文当默认源串。多语言展示靠模块 **中英 CSV**（`i18n/zh_Hans_CN.csv` + `i18n/en_US.csv`）翻译——**不是 CSS、也不是把模板改成英文**。MCP：`module_i18n_chinese_source_default` / `frontend_ui_requires_zh_en_csv`；权威：`模块翻译CSV规范.md`。

主题模板（layout / partial / component / widget 的 `.phtml`）里，用户可见文案**必须**使用 `<lang>` 标签与 `@lang()` / `@lang{}` 内联语法；**不要**在 HTML 正文或属性里写 `<?= __('...') ?>`。

**为什么前端首选 `@lang` / `<lang>`，而不是 `__()`**：

- 无参数时，`<lang>` / `@lang` 在**模板编译期**直接烘焙为当前 locale 的静态译文，运行时零词典查询
- `__()` 是 PHP 运行时函数，每次请求都要查词典；也无法用于 Taglib / `w:*` 标签属性（属性禁止 `<?=` / `<?php`）
- 编译期自动收集词条到 i18n 词典，翻译维护成本更低

**推荐写法**：

```html
<!-- HTML 正文：源串写中文 -->
<h1><lang>用户管理</lang></h1>
<button><lang>保存</lang></button>

<!-- HTML 属性 -->
<input placeholder="<lang>请输入用户名</lang>" />
<a title="@lang(删除)"><lang>删除</lang></a>

<!-- w:* 标签属性（禁止 <?= __() ?>） -->
<w:select placeholder="@lang(请选择站点)" />

<!-- 页面内联 script -->
<script>alert('@lang(操作成功)');</script>

<!-- 带占位符 -->
<p><lang args="['name' => $user->getName()]">欢迎，%{name}！</lang></p>

<!-- 源文含逗号：禁止裸 @lang{a, b}（逗号当参数分隔 → ParseError）；用 <lang> 或加引号 -->
<p><lang>支持 .ico, .png, .svg</lang></p>
<span>@lang('支持 .ico, .png, .svg')</span>
```

**硬规则**：

1. `@lang()` / `@lang{}` 把未加引号的逗号当参数分隔；含逗号源文必须 `<lang>…</lang>` 或 `@lang('…')`（权威：`01-lang标签使用指南.md`；MCP id `at_lang_no_unquoted_comma`）。
2. **中英 CSV 同回合齐写**：新增/改动用户可见文案后，必须维护本模块 `i18n/zh_Hans_CN.csv`（第二列中文身份）与 `i18n/en_US.csv`（第二列真实英文），再执行 `php bin/w i18n:collect`，并抽检当前 locale。未完成双语不得宣称 UI 交付完成。

**仍使用 `__()` 的合理场景**（仅限 PHP 逻辑层，不在 HTML 直接输出）：

- Controller / Service / Block 组装后交给模板的动态字符串
- `<?php ?>` 块内分支逻辑所需的文案
- 外部 `.js` 文件依赖的全局变量注入（在 PHP 块赋值 `window.i18nTexts` 等）

详细语法与占位符规则：`app/code/Weline/Framework/doc/4-内置标签/01-lang标签使用指南.md`  
CSV 与 collect：`app/code/Weline/I18n/doc/模块翻译CSV规范.md`

## 5. 布局与部件的边界

layout 只负责：

- 页面骨架
- 区域与 slot
- 默认占位
- 结构级 meta / param

layout 不负责：

- 复杂交互
- 业务查询
- 前端直连接口
- 权限/库存/价格等业务计算

widget 负责：

- 可配置、可复用、可拖拽的业务展示单元
- 参数化内容块
- 编辑器消费的元数据与 slot 协议

component 负责：

- 基础 UI 原子能力
- 无状态或轻状态的通用渲染单元

## 6. Slot / Widget 当前规则

优先掌握：

- `<w:slot ...>`：模板级 slot 暴露
- `data-wslot` 系列属性：编辑器识别的 DOM slot 标记
- `@widget.*`：部件元数据
- `@param`：部件配置字段

### 6.0 Theme 只负责机制（严重 · 抽象通则）

**各自功能各自模块自己管理布局与模板；`Weline_Theme` 只提供主题机制（含让 `app/design` 主题继承/重写），禁止 Theme 兜底其它业务模块的功能布局与主内容模板。**（MCP：`theme_mechanism_not_foreign_content`）

- **负责**：布局发现与 design 覆盖、slot 宿主、固化 / 默认注入**运行时**、chrome/partial、Theme **自有**部件与皮肤 Token；给外国模块预留**空扩展槽**（槽在 Theme，注入声明在拥有模块）。
- **不负责**：任意业务模块 path 页的主内容与功能布局（登录/商品/结账等只是举例，规则是模块边界通则）。
- **禁止兜底 / 空挂**：不得用 Theme **required** `default_injections`、Theme 树内「代管」模板，去填外模块布局主内容或把外模块功能塞进 Theme。
- **正确**：拥有模块自管布局 + 本模块 content / `fetch`；外观定制走 design **继承重写**；其它模块向 Theme chrome 空槽自声明注入（如 Visitor → `header-pixel-bootstrap`）。Theme 可选舞台部件可保留编辑器拖拽，但 **`default_injections` 必须为空**，不得成为店面有无业务主内容的前提。
- 权威短规格：[theme-mechanism-not-foreign-content.md](./spec/theme-mechanism-not-foreign-content.md)。

重点规则：

- **硬规则（本模块才可标签内嵌）**：`<w:widget>` / `fetch(.../widgets/...)` **只能**引用**本模块**部件。Theme 布局仅可内嵌 `Weline_Theme`；Customer/Product 等自有布局亦同理——禁止布局标签拉第三方部件。
- **同模块 XOR**：同一模块下，布局/宿主已用标签内嵌某部件 ↔ **禁止**再在该部件 JSON 写 `default_injections`（二选一，否则会重复出现两个）。布局已提供 → 清空 JSON 并标 `placement=layout`；走注入 → 布局只留空 `<w:slot>` + `placement=injection`。禁止用页级 presence / 槽内 count 等运行时「只留一份」打补丁。**同码叠渲必须硬失败**（`required_default_injection_duplicate` / Seeder×placement=layout 门禁），禁止 soft-skip。门禁：`php bin/w frontend:check-required-injection-sibling-fetch`（`setup:upgrade` 致命）。
- **DEV 同槽重复口径（硬）**：**DEV 红框/红条是正常、专门设计的开发告警**（看见问题用），不是店面故障、禁止当噪音关掉或 soft-dedupe 掩盖。红条报同槽同部件多份 → 定性为**重复注入**；处置=**注入只留一路**（清任意一边）。面向用户**只给两选一**（A 留布局/固化、清另一路误注；B 留注入、清布局/固化那份），禁止把 bake / 旧产物 / 来源戳当主叙事。跨槽同码合法多种植不在此列。指令镜像：[主题开发.md](../../../../../dev/ai-command/ai/主题开发.md)「DEV 同槽重复」。
- **固化完备（纯 PHTML）**：原布局、编辑意图与默认注入生成派生模板，落盘 **`generated/theme-layout-entities/`**（**关系固化**）；已有对应文件时优先选择，否则使用原模板，再经 **Taglib 编译** 得到按语种 `com_*`。两步勿混，见权威文 §0.0。装卸、移动、参数及语言配置变更均同步重生成。固化目录仅保存 PHTML，语言差异随参数进入同一 PHTML；升级按受影响布局重建。店面不通过 Overlay 或重播种修补缺件。权威：[布局固化与默认注入.md](../布局固化与默认注入.md) §0。
- **局部开发重固（硬默认）**：改某一主题的某一布局/选项后，用 `php bin/w theme:upgrade -t {theme} -l {layout_type} [-o {option}]` 级联收窄；无 `-l`=该主题全部布局，仅 `-l`=该布局全部选项，`-l -o`=仅该选项。见权威文 [布局固化与默认注入.md](../布局固化与默认注入.md) §3.5。禁止无必要整站绑主题全量固化。
- **硬规则（跨模块禁布局互调 · 只走 JSON）**：不同模块之间 **禁止**在布局/partial 里互相 `<w:widget>` / `fetch` 调用对方部件；外国部件**只能**经**拥有该部件的模块**的 JSON `default_injections` + 空槽进入——**不是**经 Theme 代持外模块主内容。门禁：`php bin/w frontend:check-theme-layout-widgets`。
- **硬规则（默认注入 · 固化进布局模板 · 必须记住）**：JSON 应用部件默认注入在**固化布局模板**时写入；只要目标槽存在且无 `user_deleted@{versionId}`，就必须固化进去——不得用激活态/版本号省略。唯一省略=人工卸载。店面遗漏 → **固化方案/触发出问题**。权威：[布局固化与默认注入.md](../布局固化与默认注入.md)。MCP：`required_default_always_present_without_user_deleted`；短规格：`doc/开发/spec/required-default-always-present.md`。**前提**：注入声明落在正确拥有模块；Theme 不得用本规则把外模块主内容「合法化」空挂到自己。
- **硬规则（固化 = 模板）**：PHTML 中的显式部件调用顺序表达布局关系，命名子槽回调表达嵌套；保留主题组件、虚拟模板与 Block 分派。运行时处理动态业务和语言选择，不读取布局配置侧车或把首次请求 HTML 当作模板。原 PHP、Hook、条件、Partial 与资源上下文保持正常模板语义。
- **工程团队**：部件相关施工/复审分配给专席 **部件开发工程师**（MCP `widget_development` / `工程团队.md`）。
- `position` / `page_layouts` / `slot` / `supports` 表示部件允许出现的位置和协议
- `default_injections`：跨模块开箱进槽的**唯一合法路径**（经布局固化写入模板；**声明在拥有模块**）；同模块若已布局内嵌则不得再写；Theme 不得把 required 注入当作外模块 path 页主内容唯一来源
- 全局 chrome 自有部件（全部菜单、政策链接、整页脚、FAQ）由 Theme partial/部件模板原生内嵌；不得在部件 Meta 注解保留第二份默认注入。页脚业务链接仍由各拥有模块向标准空槽注入。
- Dashboard 注入可选 `default_view`（`DashboardView.code`）：声明后才在对应视图身份就绪时自动挂载；删除后写 `user_deleted`，手动“应用”可恢复
- Theme 监听 `Weline_Dashboard::layout_identity_ready`，只匹配 `default_view === view_code` 做一次性补齐
- `accept="*"` 表示接受所有部件
- `accept="a,b,c"` 是硬白名单
- **强约束**：前台字面 `<section>` 与 `w:slot wrapper="section"` **必须**配置非空语义 `weline-code`（命名与写法见 `frontend-section-weline-code.md`）；缺省会被 `setup:upgrade` / Rules 致命拦截，且 Visitor Pixel 无法稳定归因区块来源

规范文档：

- `app/code/Weline/Theme/doc/布局固化与默认注入.md`
- `app/code/Weline/Theme/doc/部件开发指南.md`
- `app/code/Weline/Theme/doc/widget-slot-attributes.md`
- `app/code/Weline/Theme/doc/widget-rules.md`
- `app/code/Weline/Theme/doc/frontend-section-weline-code.md`
- `app/code/Weline/Widget/doc/开发指南.md`

## 7. 严禁直接修改的东西

绝对不要改：

- `generated/`
- `view/tpl/`
- 编译后的模板输出
- 扫描/收集后的生成注册表

正确做法：

- 从 `view/tpl` 反查真实源模板
- 改 `view/theme`、`app/design`、`extends/module/...`、Taglib、Hook、配置或生成链路

## 8. 什么时候需要什么验证

### 改了布局 / partial / 组件 / widget 模板

- 至少做 `php -l <file>`
- 若触及前台 `<section>` / `wrapper="section"`：必须跑 `php bin/w frontend:check-section-code`（退出码 0）
- 如影响真实页面，补最接近的 `php bin/w http:request <route>`
- 用户可见改动最终要有 Browser 冒烟，除非环境阻塞

### 改了 Controller / 路由

- `php bin/w setup:upgrade --route`
- 再做路由或 HTTP 验证

### 改了 Widget 注册 / 元数据 / 编辑器消费路径

- 验证扫描或注册刷新流程
- 必要时验证可视化编辑器或对应 QueryProvider 输出

### 改了浏览器侧请求逻辑

- 确认最终代码走 `Weline.Api.*`
- 不得保留 raw ajax/fetch fallback

### 改了 JS 模块登记 / `weline.modules.js` / 模块级 `.js` 归属路径

- **必须**跑 `php bin/w resource:compile welineModules`（或全量 `resource:compile`）收集进 `view/statics/base/weline.modules.js`
- 抽查编译产物里该模块 `paths` / `globalVar` / `load` 已更新；勿手改 `base/` 产物当源

### 需要运行 WLS

- 只能起独立测试实例
- 使用 `9502+`
- 结束后必须 stop

## 9. 最常见的错误做法

- 按旧文档在 `Frontend/doc/README.md` 里照着写 `$.ajax`（禁止）
- 把 `Weline_Frontend::theme/...` 当当前主题主路径
- 直接改 `view/tpl`
- 在 layout 里塞业务流程与交互脚本
- 不区分 layout / partial / component / widget 的职责
- 不写 `@widget.*` / `@param` 就想让编辑器自动识别
- 前台 `<section>` / `wrapper=section` 不配 `weline-code`（升级致命 + Pixel 溯源降级）
- 直接在浏览器侧拼 query-bin URL
- 把 `app/design` 覆盖与模块 `view/theme` 追加混为一谈
- 在 `.phtml` 的 HTML 正文或属性里写 `<?= __('...') ?>`（应优先 `<lang>` / `@lang()` 编译期静态译文）
- 改了 `weline.modules.js` 或模块级 JS 归属却不跑 `resource:compile welineModules`（店面仍读旧 base 配置）

## 10. 推荐给 AI / 开发者的最短路径

如果需求是“开发主题”或“改页面 UI”，建议先问自己：

1. 这是页面骨架还是局部片段？
2. 这是基础组件还是可视化编辑器部件？
3. 这次改动属于默认主题，还是某个设计主题覆盖？
4. 有没有浏览器业务请求？如果有，是否走了 `Weline.Api.*`？
5. 新增/改动的前台 section 是否已配非空语义 `weline-code`？
6. 用户可见文案是否已用 `<lang>` / `@lang()`，而非 HTML 里的 `<?= __() ?>`？
7. 若改了 JS 模块登记 / 归属，是否已 `php bin/w resource:compile welineModules`？
8. 最终验证入口是什么？

然后对应去读：

- layout：`layout-discovery-guide.md`
- widget：`部件开发指南.md`
- section code：`frontend-section-weline-code.md`
- request：`Weline.Api使用指南.md`
- overall：本文件

## 11. 相关文档

- `app/code/Weline/Theme/doc/README.md`
- `app/code/Weline/Theme/view/theme/README.md`
- `app/code/Weline/Theme/doc/layout-discovery-guide.md`
- `app/code/Weline/Theme/doc/部件开发指南.md`
- `app/code/Weline/Theme/doc/widget-slot-attributes.md`
- `app/code/Weline/Theme/doc/frontend-section-weline-code.md`
- `app/code/Weline/Theme/doc/Theme.js使用指南.md`
- `app/code/Weline/Theme/doc/架构/主题开发与店面世代.md`
- `app/code/Weline/Frontend/doc/Weline.Api使用指南.md`
- `app/code/Weline/Frontend/doc/架构/店面世代与前端工作流.md`
- `app/code/Weline/Taglib/doc/README.md`
- `app/code/Weline/Framework/doc/4-内置标签/01-lang标签使用指南.md`（前端 i18n 首选）

## 12. 商城默认内容视觉

默认首页部件必须可直接上线，不得使用电子产品、家居等演示分类或纯渐变促销占位：

- `hero-slider` 无运营 slides 时使用三组汉服商品视觉；桌面 16:5、移动 3:4 通过 `<picture>` 切换，图片不烘焙文字，文案按中英文 locale 输出。
- `category-grid` 无数据源时只展示真实顶级分类：女装、男装、童装、配饰、套装与场景；方图来自已登记的 R2 FileAsset。
- 响应式验收固定覆盖 375 / 768 / 1024，检查主体裁切、文字安全区、按钮可读性、分类形制与图片对应关系。
- 模板只能引用 `pub/media` 中已经登记并具备双语 reviewed/manual 元数据的资源；替换后不得继续引用抽象 SVG 或 demo helper。
