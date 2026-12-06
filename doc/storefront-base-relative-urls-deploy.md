# 店面站内链接 base 相对化 — 部署说明

## 背景

店面每个页面 head 里都有 `<base href="/CNY/en_US/">`（按当前**货币+语言**动态生成）。
凡站内链接写死前导斜杠 `/xxx`，都会绕过 base、丢失货币/语言段，用户点下去回落到
站点默认语种/货币（尺码指南、面包屑、分页、语言切换等都中招）。

## 本分支（fix/storefront-base-relative-urls）框架改动

提交 `5d7bf6d15d` —— 16 个框架级 widget/layout 文件，全是「输出时经 getUrl() 补前缀」：

- `Weline/Theme/view/theme/frontend/widgets/content/policy-document/default.phtml`
- `Weline/Theme/view/theme/frontend/layouts/sitemap/default.phtml`
- `Weline/Theme/view/theme/frontend/widgets/header/mini-cart-icon/default.phtml`
- `Weline/Theme/view/theme/frontend/widgets/search/search-bar/default.phtml`
- `Weline/App/.../app-download`（×2）、`Weline/B2B/...`（×2）、`Weline/Faq/...`、
  `Weline/Shipping/.../guide`（×2）、`Weline/Checkout/.../failure`、
  `Weline/Marketing/.../cart-progress`、`Weline/Affiliate/...`（×2）、
  `Weline/Product/.../catalog/unavailable`

均无 schema/配置变更，纯模板渲染逻辑，向后兼容（getUrl 对已带前缀路径幂等）。

## 主题改动（`app/design` 被 `.gitignore`，不随 git 部署，须单独同步）

必须 rsync 到生产 `app/design/Weline/{hanfu,daocharms,playinginchina}/` 下对应文件：

### hanfu
- `frontend/widgets/content/form-dynasty-tiles/default.phtml`（8 处 getUrl）
- `frontend/partials/breadcrumb/default.phtml`（首页 `'/'` → getUrl('/')）
- `frontend/layouts/product/default.phtml`（SSR 尺码指南 `size-guide`）
- `frontend/layouts/not_found/default.phtml`、`frontend/layouts/error/default.phtml`
- `view/theme/frontend/layouts/not_found/default.phtml`、`.../error/default.phtml`
- `Weline_Blog/templates/frontend/post/detail.phtml`（`/products/` → V::url）
- `frontend/assets/js/{hanfu-pdp-cta,hanfu-category-cta,hanfu-trust-strip,hanfu-cart-empty-cta}.js`（相对路径）

### daocharms
- `frontend/layouts/homepage/default.phtml`（intent 卡片 getUrl）
- `frontend/partials/breadcrumb/default.phtml` + `Weline/Theme/view/theme/frontend/partials/breadcrumb/default.phtml`
- `Weline_Product/templates/frontend/catalog/index.phtml` + `Weline/Product/view/templates/frontend/catalog/index.phtml`（分页 getUrl）

### playinginchina
- `frontend/partials/header/default.phtml`（语言切换双轴 inject_path）
- `frontend/includes/PlayingInChinaViews.php`（filters/crumb/cta 走 PlayingInChinaData::url）
- `frontend/assets/js/playinginchina.js`（登录链接相对路径）
- `Weline_Checkout/{frontend,templates,view}/.../checkout/success.phtml`（`/routes` → url()）

## 部署后动作

每站：`php bin/w theme:update -t <theme> -f`，再 `php bin/w cache:clear`，
必要时光实例重启（WLS worker CompiledPhpRegistry 一次性加载，reload 不激活路由/静态）。

## 验收方法（DOM 枚举断言）

浏览器打开 `/{CURRENCY}/{LANG}/` 页面，枚举所有 `a[href]`，对同源、非 `#`、
非 `(static|pub|media|api)/`、非资源后缀的链接断言 pathname 以 `/{XXX}/` 或
`/{xx_XX}/` 开头；`badCount` 必须为 0。已在本机 test 实例 35 个页面验证 TOTAL_BAD=0。

注：Google OAuth `/customer/account/social-login/start` 无前缀是**正确设计**
（redirect_uri 须精确匹配），不属坏链。
