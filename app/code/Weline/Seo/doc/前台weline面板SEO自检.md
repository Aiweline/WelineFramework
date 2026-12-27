# 前台 Weline 面板 · SEO 自检与速度体检（生产可用）

> 目的：不靠手搓解析 JSON-LD 验 SEO。店面页敲 `weline` 打开 Weline 面板，直接在面板内做 SEO 检查、速度与网页规范体检。
> 实现：`Weline_DeveloperWorkspace`（瘦引子 + Provider 壳 + `PanelAccessService` 穿章门禁）+ `Weline_Seo`（`SeoTabProvider` 与 `__WELINE_SEO_INSPECTOR__`）。

## 1. 打开条件与穿章鉴权（2026-12-25 起生效）

| 环境 | 条件 | 打开方式 |
|---|---|---|
| **本地 / 开发模式** | `DEV` / `DEBUG` / `WLS_DEV_MODE` 任一为真 | 页面直接有瘦引子，敲 `weline` 立即打开，无需穿章 |
| **生产模式** | 站点存在穿章密钥（`FpcPierceStamp::readSecret() !== ''`，正常安装都有） | 敲 `weline` 后：① 当前 URL query 带 `w_fpc_pierce` 则自动验证直开；② 否则弹窗**填写穿章**（可填 64 位 hex 密钥、或粘贴带 `w_fpc_pierce` 的完整链接），验证通过后才挂载面板 DOM |

- **穿章哪里拿**：后台 FPC / 穿透签章管理页（`FpcPierceStampAdminService::status()['secret']`），或运维配置 `wls.fpc_pierce_secret` / `generated/framework/fpc_pierce_secret`。
- **凭证存放**：验证通过的穿章只存在当前标签页的 `sessionStorage['weline_panel_pierce']`（关标签页即失效）；**不写** `w_weline_fpc_pierce` 穿章 Cookie、**不写**旧 `w_weline_panel` 会话 Cookie，刷新或跳页测速不用重输。
- **彻底移除的旧机制**：`dev_tool.panel.enable_in_prod` 开关、`dev_tool.panel.token` / `dev_tool.panel.token_hash`、Visitor `visitor/panel/access_token*` 与 `POST .../panel/session` token 换票接口均已删除；旧 `env.php` 里残留的这两个键不再被读取（上线清理需先备份再定点删除）。
- **FPC 缓存说明**：升级前已缓存的 FPC HTML 叶（尤其旧 gzip/br 变体）可能不含引子；未缓存/回源 MISS 或刷新后的缓存叶才含瘦引子。若页面敲 `weline` 无反应，先确认 HTML 含 `data-weline-panel-bootstrap`（或清该页 FPC 缓存后重试）。
- 面板内点「退出授权」立即清除本标签页 sessionStorage 穿章并收起面板。

## 2. 面板里做 SEO 验收与速度体检（本仓事实）

- **SEO Tab（由 `Weline_Seo` 的 `SeoTabProvider` 提供）**：首次点击时才通过 `ctx.loadAsset` 懒加载 `seo-inspector/inspector.js` 与 CSS（业务页面 `<head>`/footer 不再输出任何 `data-weline-panel-seo-bootstrap` 内联脚本）；数据操作走 `seo_panel` BinQuery QueryProvider（`gscInspect` / `crawlStart` / `crawlResult`），在「SEO 校验」页签核对标题/描述/robots/canonical/hreflang/JSON-LD 与问题清单。
- **速度体检 Tab（`speed-audit`，由 `Weline_DeveloperWorkspace` 提供）**：
  - 「开始测试」：自动收起面板 → 扫描图片固定宽高、JS 阻塞、CSS 资源、Web Vitals（LCP/CLS/TTFB/TBT 估算）与服务端口径 → 右下角弹出小浮卡逐条定位高亮、复制元素/选择器/问题/给 AI 的清单；全程报**真实实测值与规则通过率**（不伪造 Google 0–100 分）。
  - 「冷加载刷新复测」：默认「访客缓存态 (FPC HIT)」口径会先调 `speed_audit.prepareColdRun` 清 HttpOnly trace Cookie 并清理目标页 FPC 缓存变体，去掉 URL 上的 `w_fpc_pierce` 刷新；页面加载与指标冻结期间不加载面板壳/不武装 trace，冻结后才恢复面板并出 `mode=cold` 报告。
- **耗时统计 / 框架 Tab**：走 `panel_core` 显式命名 BinQuery 操作；服务端 Trace 追踪默认**不再随开壳自动开启**（避免污染测速），如需 SQL/模板 trace 可在耗时统计里显式开启。

## 3. 命令行批量校验（机器证据，推荐）

面板用于人工排查与定位，机器回归用仓内脚本 `tests/seo_audit_urls.php`（纯 curl，不需要 bootstrap）：

```bash
# 按 sitemap 抽样 20 条，商品页强校验商家信息字段
php tests/seo_audit_urls.php \
  --sitemap=https://<站点>/sitemaps/default/canonical/sitemap_weline-product-product_en-us_1.xml \
  --limit=20 --strict-merchant

# 指定 URL 文件 / 单 URL
php tests/seo_audit_urls.php --urls=/tmp/urls.txt --limit=50
php tests/seo_audit_urls.php --url=https://<站点>/product/<slug> --strict-merchant
```

输出每条一行，结尾 `SUMMARY total=… bad=… ok=…` + 问题计数；**有 BAD 时 exit 1**（可直接当 CI / 验收门禁）。
检查项：HTTP 200、`<title>`、meta description、canonical、robots、JSON-LD 是否可解析、
Product/ProductGroup 的 `name`≤150 / `description` / `brand` / `hasVariant` / `offers`，
以及 `--strict-merchant` 下的 `hasMerchantReturnPolicy.merchantReturnDays`、`shippingDetails`、`Organization.email/address`。

## 4. 生产实例说明与验收证据

- **历史配置说明**：`changanhanfu.com` 在 2026-10-26 曾按旧机制写入 `dev_tool.panel.enable_in_prod=true` 和 `dev_tool.panel.token_hash`（备份 `/root/backup/env.php.before-dev-panel-*`）。自本版本起这两个键**不再被代码读取**（线上如部署本版本，无需保留 token；清理旧键需先备份 `env.php` 再定点删除并 `php -l`）。上线后生产门禁改为穿章本身，若要回滚旧行为只能回滚代码。
- **本机验收实测（2026-12-25）**：DEV 实例未敲 `weline` 前零面板 JS 请求，敲 `w-e-l-i-n-e` 后渲染 11 个 Provider 一级 Tab 且只加载当前 Tab bundle；PROD 强制生产实例错穿章被拒且不挂载面板 DOM，正确穿章通过后只存 `sessionStorage` 不写 Cookie，后续 Tab 数据请求凭 `params.w_fpc_pierce` 通过后端校验。
