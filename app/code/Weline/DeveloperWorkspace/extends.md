# Weline_DeveloperWorkspace 扩展点说明

## PanelTabProvider

- **路径**：`extends/module/Weline_DeveloperWorkspace/PanelTabProvider/`
- **接口**：`Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface`
- **用途**：为 weline 面板贡献一级 Tab（`parent` 为 `null`）或二级子 Tab（`parent` 指向父 Tab `id`）。
- `getManifest()` 只返回 JSON 可序列化元数据；JS/CSS 静态 bundle 在 Tab 首次激活时由壳按需加载。
- bundle 为 IIFE，执行后调用 `window.WelinePanelRegistry.define(tabId, { mount(root, ctx), unmount?(reason), report?(ctx) })` 注册自身。
- Tab 数据通过 `ctx.query(operation, params)` 调用 `manifest.query_provider` 指定的本模块 BinQuery `QueryProvider`（继承 `Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider`）。

## PageAuditRuleProvider

- **路径**：`extends/module/Weline_DeveloperWorkspace/PageAuditRuleProvider/`
- **接口**：`Weline\DeveloperWorkspace\Interface\PageAuditRuleProviderInterface`
- **用途**：为「速度体检」Tab 贡献检查规则；规则前端包通过 `window.WelinePanelAuditRegistry.defineRule(ruleId, scanFn)` 注册扫描函数。
