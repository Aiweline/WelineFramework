<!-- weline:module-ai-index:auto-generated -->
# Weline_DeveloperWorkspace AI 开发入口

> 本文件由 `dev/ai/scripts/generate-module-docs.php` 根据当前代码结构生成。它是 AI 进入模块前的导航入口；细节仍以本模块 `doc/`、实际源码和全局规则为准。

## 必读顺序

1. `AI-ENTRY.md`
2. 全局硬规则与任务路由：`app/code/Weline/Ai/doc/AI硬规则索引.md`
3. 本文件：`app/code/Weline/DeveloperWorkspace/doc/AI-INDEX.md`
4. 模块说明：`app/code/Weline/DeveloperWorkspace/doc/README.md`
5. `app/code/Weline/Theme/doc/AI-INDEX.md`
6. `app/code/Weline/Frontend/doc/AI-INDEX.md`
7. `app/code/Weline/Taglib/doc/AI-INDEX.md`
8. 只读取本次任务相关源码、配置和验证入口

## 模块身份

- 模块代码：`Weline_DeveloperWorkspace`
- 目录：`app/code/Weline/DeveloperWorkspace`
- Vendor：`Weline`
- Module：`DeveloperWorkspace`

## 代码面清单

入口/配置文件：
- `app/code/Weline/DeveloperWorkspace/composer.json`
- `app/code/Weline/DeveloperWorkspace/etc/backend/menu.xml`

- `Api`：公开接口契约。跨模块调用优先找已发布 Interface 或 QueryProvider，不要直接依赖对方内部 Service/Model。 文件数：9
- `Block`：视图数据块。配合模板输出页面数据，变更前要读对应模板和 layout。 文件数：1
- `Console`：php bin/w 命令入口。新增/变更命令后用真实 CLI 验证。 文件数：5
- `Controller`：HTTP/后台/前台控制器入口。新增控制器后优先跑完整 `setup:upgrade`；仅需重建路由图时可用 `setup:upgrade --route`（选填）。 文件数：12
- `Helper`：模块内辅助能力。跨模块不要直接调用未发布 Helper。 文件数：1
- `Interface`：模块发布的接口契约。跨模块依赖优先使用这里的稳定契约。 文件数：2
- `Model`：ORM 数据模型与字段 schema。字段结构用 #[Col]/#[Index] 后执行 setup:upgrade。 文件数：6
- `Observer`：事件观察者。改事件数据前要检查 doc/event 和触发方。 文件数：4
- `Plugin`：插件扩展点。变更前确认被拦截对象和执行顺序。 文件数：1
- `Service`：模块内业务编排层。跨模块读取数据优先发布/使用 w_query。 文件数：20
- `Setup`：安装/升级装配。不要手改 generated，也不要在 Setup/Upgrade.php 做字段 CRUD。 文件数：5
- `etc`：模块配置。禁止 routes.xml；路由由控制器发现，完整 `setup:upgrade` 会同步；仅路由图变更时可用 `--route`（选填）。 文件数：5
- `extends`：模块扩展声明。优先使用 extends/module/{Module}/... 的当前约定。 文件数：12
- `i18n`：国际化资源。用户可见文案使用中文 source/key，en_US/zh_Hans_CN 对齐。 文件数：2
- `view/statics`：静态资源源文件。浏览器业务请求必须走 Weline.Api.*。 文件数：75
- `view/templates`：模块模板源文件。可编辑源模板；不要改 view/tpl 编译产物。 文件数：17

## 从源码识别到的开发提示

- 存在 `view/templates`，说明有模块模板源文件；主题覆盖要走 Theme 路径解析规则。
- 存在 `view/tpl`，这是编译/生成产物面，禁止直接修改。
- 存在 `extends/module`，优先使用当前扩展约定，不要回退到旧式随意扩展路径。
- 存在 `i18n`，新增用户可见文案时同步 `zh_Hans_CN.csv` 与 `en_US.csv`。
- 识别到 QueryProvider 入口：`extends/module/Weline_Framework/Query/AsyncEventProbeQueryProvider.php`、`extends/module/Weline_Framework/Query/DeveloperWorkspaceAdminQueryProvider.php`、`extends/module/Weline_Framework/Query/PanelCoreQueryProvider.php`、`extends/module/Weline_Framework/Query/SpeedAuditQueryProvider.php`、`extends/module/Weline_Framework/Query/TemplateInspectorQueryProvider.php`；前端/跨模块读数据先查 `php bin/w query:help`。

## doc 目录

- `app/code/Weline/DeveloperWorkspace/doc/CHANGELOG.md`
- `app/code/Weline/DeveloperWorkspace/doc/README.md`
- `app/code/Weline/DeveloperWorkspace/doc/api-demo-apps.md`
- `app/code/Weline/DeveloperWorkspace/doc/code3d.md`
- `app/code/Weline/DeveloperWorkspace/doc/event/hook/api-doc-collect-after.md`
- `app/code/Weline/DeveloperWorkspace/doc/hook/api-doc-collect-after.md`
- `app/code/Weline/DeveloperWorkspace/doc/hook/dev-tool-panel.md`
- `app/code/Weline/DeveloperWorkspace/doc/hook/title.md`
- `app/code/Weline/DeveloperWorkspace/doc/功能现状.md`
- `app/code/Weline/DeveloperWorkspace/doc/开发/spec/weline-panel-provider-and-speed-audit.md`
- `app/code/Weline/DeveloperWorkspace/doc/开发工具面板使用指南.md`
- `app/code/Weline/DeveloperWorkspace/doc/开发日志.md`
- `app/code/Weline/DeveloperWorkspace/doc/开发需求.md`
- `app/code/Weline/DeveloperWorkspace/doc/快速开始/Controller/创建控制器.md`
- `app/code/Weline/DeveloperWorkspace/doc/快速开始/Controller/控制器类规则.md`
- `app/code/Weline/DeveloperWorkspace/doc/快速开始/Event/事件说明及其作用.md`
- `app/code/Weline/DeveloperWorkspace/doc/快速开始/Event/声明一个事件观察者，创造一个事件.md`
- `app/code/Weline/DeveloperWorkspace/doc/快速开始/Model/使用.md`
- `app/code/Weline/DeveloperWorkspace/doc/快速开始/Model/创建.md`
- `app/code/Weline/DeveloperWorkspace/doc/快速开始/模组安装，升级，卸载时处理数据.md`
- `app/code/Weline/DeveloperWorkspace/doc/快速开始/缓存.md`
- `app/code/Weline/DeveloperWorkspace/doc/文档多语言AI翻译架构方案.md`
- `app/code/Weline/DeveloperWorkspace/doc/文档表唯一键去重.md`
- `app/code/Weline/DeveloperWorkspace/doc/框架规范/类.md`
- `app/code/Weline/DeveloperWorkspace/doc/测试/异步资源变更WebUI验收.md`
- `app/code/Weline/DeveloperWorkspace/doc/测试/测试指南.md`
- `app/code/Weline/DeveloperWorkspace/doc/需求.md`

## 开发前门禁

- 先声明本次任务命中的模块、代码面和应读文档；没有命中文档时先补读源码，不要按通用经验猜。
- 涉及浏览器前后端业务请求时，只能使用 `Weline.Api.resource()`、`Weline.Api.graph()` 或 `Weline.Api.stream()`。
- 涉及跨模块读数据时，先查 `php bin/w query:help <provider|Weline_DeveloperWorkspace> [operation]` 或对应 `w_query` 帮助。
- 涉及模板、主题、slot、widget、taglib 或 `view/theme` 时，必须先读 `app/code/Weline/Theme/doc/AI-INDEX.md`。
- 禁止直接修改 `generated/`、`view/tpl/`、`routes.xml` 或复制旧文档里的过时路径。
- 如果本文件与源码冲突，以源码为准，并在同次任务中修正模块文档。

## API 文档登录地址（2026-09-08）

前端登录从已收集的 `Weline\Api\Api\Rest\V1\Auth::postLogin` 文档记录取得 `route.path`，经现有 `buildRestUrl` 与原生 `sendHttp` 提交，不另写一套前端登录地址。`ApiDocCollector` 继续委托公开 `ApiDocumentationProviderInterface`，保留当前 `apiArea` 配置、其他 REST 路由和后台登录行为。

当前环境的双 `api` 登录路径实测 404 HTML；文档记录提供的 `/api/api/api/rest/v1/auth/login` 正常账号 HTTP 对照为 200 / code 200。页面已通过正常浏览器登录验收；产品 Demo 的权限与写入验收另行记录。回归命令：`node app/code/Weline/DeveloperWorkspace/Test/Unit/ApiDocsIdentityDemoRegression.cjs`，包含真实路径、可配置区域与登录响应保存；凭据只使用脚本内占位值。

## API 文档登录弹窗尺寸（2026-09-08）

真实截图与当前主题样式确认：页面私有外框宽度为 `32rem`，官方表单表面宽度为 `42rem`，外框裁切会隐藏右侧登录按钮。已移除 `api-docs.css` 中 `.w-api-dialog` 的两条宽度覆盖，外框与表面统一继承官方组件尺寸和窄屏约束；不修改官方 toast、浮层或溢出行为。预期桌面表单与按钮完整显示、窄屏不超出视口。源码更新后待统一编译，并在独立文档页只打开弹窗复验，不再次提交登录。
