# Weline_MroParts — 设备专用零件与密封件模块

## 模块定位

承载 MRO 工业维护耗材站点（设备专用零件 + OEM 件号 + 交叉参考 + 批量/定制询盘）的特殊业务逻辑。遵循框架扩展点选型与事件规范：不改 `view/tpl`、不手改 `generated/`、不私造未登记事件名、不篡改框架事件语义；通过产品类型 Provider SPI、Sitemap Provider SPI、`theme.public_route.*`、通用 `process_uri_before` 事件与 `SeoPageProfileBag` 接入框架。

## 与主题的分工

- **模块（`Weline_MroParts`）**：
  - 领域表与仓储：`Model/Part.php`（`w_weline_mro_part`）、`PartCross`、`Equipment`、`PartUsage`、`RfqBatch`；`Service/PartRepository`。
  - 自定义产品类型 `mro_part`：`extends/module/Weline_Product/ProductProvider/MroPartProductProvider.php` 继承 `AbstractBuiltInProductProvider`，发布门禁校验 `oem_number` 非空与 `mro_page_type ∈ {direct, quote, custom}`。
  - 路由：`theme.public_route.mro` → `Controller/Router.php`；`etc/event.xml` 挂载通用已登记事件 `Weline_Framework_Router::process_uri_before` 的观察者 `ClaimMroNamespaceUriBefore`（防 CMS 抢占命名空间、回填实体参数、旧 `/product/{key}` 301 到 `/parts/{OEM}`）。
  - SEO 与 Sitemap：控制器经 `SeoPageProfileBag::replace` 发布唯一 `canonical_url` 与 `robots`；`extends/module/Weline_Seo/SitemapUrlProvider/MroSitemapUrlProvider.php`（`supportsSiteLanguagePathExpansion() = false`）。
  - RFQ：`RfqService` 组合调用官方 `ProductQuoteRequestSubmitInterface`（一个批次一次调用，避免验证码 token 复用失效），批次与多行明细、附件路径存 `RfqBatch` 表。
  - 默认内容模板：`view/templates/frontend/*.phtml`。
- **`mro` 主题**：
  - 页面壳布局：`frontend/layouts/mro/default.phtml`。
  - 主题覆盖模板：`Weline_MroParts/templates/frontend/*.phtml`（框架 `ThemeDirectoryResolver` 自动优先于模块默认模板）。
  - 页头导航（Parts | Equipment | Custom | Applications | Capabilities | RFQ）、品牌字标、首页真实数据与入口链接。

## 关键数据与 URL 契约

- 零件作为 `product_type = mro_part` 的商品写入站点商品分片（复用框架 Product/Offer/Attribute 生命周期），EAV 写 `oem_number` 与 `quote_only = 1`。
- 商品 `store_product.selected` 与 `store_offer.selected` 均为 `0`：不进入原生 `/products` 门店货架与原生 `ProductSitemapUrlService`（其 `isSelected` 门自动跳过），也不进入 PLP。
- 唯一主件 canonical：`/parts/{OEM}`（官方大写形式，支持数字开头如 `69352C1`）。小写访问或交叉旧号访问 `/parts/{key}` → 301 到主件；主件号访问 `/cross-reference/{主OEM}` → 301 到 `/parts/{OEM}`；旧号/交叉号访问 `/cross-reference/{旧号}` → 200 独立对照页（自引用 canonical）；未知编号 → 真 404。
- 爆炸图/定位页（2026-12-29 升级为 Blender 真实 3D + 压缩流式播放）：用 **Blender 4.2 LTS** 参数化建模 11 套设备系统总成（齿轮泵/MCV 泵、剖切转向油缸、远程快换接头、后桥升降盖、负荷控制轴、SCV 多路阀），导出 **glTF 2.0 二进制 `.glb`（Draco 网格压缩 `KHR_draco_mesh_compression` level 7）** 至 `view/statics/models/`，单个模型约 28–287 KB；配套 WebP 海报图与原生 `.blend` 源工程（存于非公开的 `tools/blender/blend/`）。前端 `view/statics/js/mro-exploded-3d.js` 用 **Three.js r169（`GLTFLoader` + `DRACOLoader` wasm + `OrbitControls` + `RoomEnvironment` PBR）** 解码播放：自动爆炸入场动画、Play/Pause、0–100% 爆炸滑块、合体/爆炸预设、视角复位、自动旋转、引线标签与装配引导线开关；HTML 件号标签（`data-part-number` / `aria-label` / `title`）防重叠布局，3D 网格射线拾取与 BOM 行、预览卡、RFQ 预填双向联动；图下保留完整可爬 BOM 表格。结构壳体/轴类标 `role="context"`（仅作装配参考，不误作在售 SKU）。建模脚本：`tools/blender/build_exploded_models.py`（脚本内 `explode` 向量已按 glTF `export_yup` 规则转换为 `(dx, dz, -dy)`）。
- RFQ：GET 参数 `part` / `model` / `system` / `position` / `qty` 预填；多行明细 `item_part[]` 等；附件白名单 `jpg/jpeg/png/webp/pdf` ≤ 5MB；`robots=noindex,follow`，canonical 指向干净 `/rfq`。
- 所有 MRO 控制器首版显式关闭 FPC（`@Extra type=fpc enabled=false`），防止参数预填页串缓存与改价滞后。

## 官方安装、种子与验收命令

```bash
php bin/w module:enable Weline_MroParts
php bin/w setup:upgrade
php bin/w extends:rebuild
php bin/w mro:seed-parts --website=1116
php bin/w sitemap:refresh --website=1116
php bin/w cache:clear
php bin/w fpc:clear -w 1116 --all -f
php bin/w server:reload
```
