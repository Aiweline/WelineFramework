---
name: weline-ops-content-blog-writer
description: >-
  Weline 站点文章（博客）生产全流程技能：选题 → 写作 → 配图/封面（webp + FileAsset 登记）→ 绑定文章（zh 与 -en 双行）
  → 缓存/发布（命名空间 + FPC 叶 + reload）→ 六项验收。触发：写文章、发博客、生成文章、文章配图、博客封面、
  cover_image、placeholder、blog publish、OPC 每日文章、汉服博客、locale pack、upsert-blog-locale-packs、
  BLOG_IMAGE_NO_DUPLICATE、R2 配图。禁止裸 SQL 改文章后再靠 cache:warm 生效。
---

# weline-blog-article — 文章生产流程（按流程做，别再走弯路）

一句话：**先按仓库既有入口写（服务/脚本），配图必须登记 FileAsset，绑定要写 zh 与 `-en` 两行，最后用「命名空间 + FPC 叶 + 一次成功渲染」发布，六项验收到齐才算完成。**

权威文档（冲突以仓内为准）：
- `app/code/Weline/Blog/data/BLOG_IMAGE_NO_DUPLICATE.md` —— 配图与 FileAsset 硬规则（R2）
- `websites/changanhanfu.com/opc/playbooks/site-daily-ops.md` —— 每日选题/内容运营打法
- `app/code/Weline/Blog/data/upsert-blog-locale-packs.php` —— 多语言批量写入的现役脚本
- 发布链见 `weline-deploy`；缓存细节见 `weline-cache`；生产排障见 `weline-wls-ops`

## 1. 先判入口（选错入口 = 后面全在补救）

| 场景 | 入口 | 说明 |
|---|---|---|
| 单篇新建/改稿 | 后台 UI 或 `BlogPostAdminService`（`Service/BlogPostAdminService.php:106` 写 `cover_image` 等字段） | 走模型 → 自动触发事件与缓存失效 |
| 多语言批量 | `php app/code/Weline/Blog/data/upsert-blog-locale-packs.php <pack.json\|目录>` | 现役脚本：更新中英/多语言包，自动建 `<slug>-<locale>` 变体行 |
| 批量整改（R2） | 文档写的 `remediate-hanfu-content-r2.php --dry-run/--apply/--verify` | ⚠️ **该脚本当前仓内不存在**（`ls app/code/Weline/Blog/data/` 只有 3 个 php）。用前先核实；不存在就走前两条 |
| 导出英文包 | `php app/code/Weline/Blog/data/export-en-posts-for-locale-packs.php` | 先导出再翻译再 upsert |

**禁止**：直接 `UPDATE w_weline_blog_post` 改 `cover_image`/正文然后靠 `cache:warm` 生效。裸 SQL 会跳过（a）FileAsset 登记（b）命名空间失效（c）URL/搜索投影通知——上次线上出现「图片文件 200、列表仍 placeholder」，根因就是这个。

## 2. 写作（内容层）

- 结构：≥6 个内容章节，导语唯一、不与其他文章复制；标题层级成组（H2/H3）。
- 事实边界：任何数字/条款/引用必须带来源 URL + `retrieved <时间>`；无法核实就写「未验证」，不编。
- 正文默认**不插 `<img>`**（R2 §1.6）；确有图文需求要单独立 FileAsset + 语境说明 + 重复校验。
- 语言：站点按 locale 取行；中文为主、`-en` 变体按需生成（见 §4）。

## 3. 配图 / 封面（本次踩坑最多，按顺序做）

### 3.1 选图标准（R2 §1）
1. 一个主题一张封面，**形制/对象必须能从图里辨认**（领型、腰线、裙褶、袍身结构）；只有「古风氛围」不算。
2. 不得用无关库存图、抽象占位、文字海报、Logo、水印、与标题不符的商品图。
3. 中英同主题共用一张允许（同一主题的语言版本，不算跨主题重复）。
4. 民族服饰内容按 `china-ethnic-groups.php` 的资料边界，别把汉服形制套成民族服饰。

### 3.2 图源（2026-10-28 实测可用性）
| 源 | 结论 |
|---|---|
| Wikimedia Commons API（`commons.wikimedia.org/w/api.php`，`generator=search/categorymembers` + `imageinfo&iiprop=url\|size\|extmetadata`） | ✅ 可用、无需 key；能直接读到许可/作者/原始页 |
| Pexels / Unsplash 搜索页 | ❌ 403/307，别浪费时间；其 CDN 直链虽 200 但无法发现图片 ID |
| Openverse API | ❌ 本机不可达 |

许可纪律：
- **只用 CC0 / Public domain** 可以免署名商用（首选）。
- **CC BY-SA** 可用于商用，但**必须**：文末加署名行（作者 + 许可 + 来源），并在 `SOURCE.txt`/资产 metadata 里记录「裁剪版同许可」。
- 许可不能凭印象：每张图用 `extmetadata.LicenseShortName` / `Artist` / `descriptionurl` 回读后再下载。

### 3.3 处理（webp）
```bash
# 目标尺寸：与卡片/既有资产一致 —— 卡片 3:2 用 900×600；沿用 r2 资产口径用 1600×900
python3 -c "from PIL import Image; im=Image.open('src'); ..."   # 居中/定点裁剪到目标比例
cwebp -q 72 -m 6 -sharp_yuv cover.png -o cover-01.webp          # 目标 ≤110KB；细节多的降到 q68
```
实测参考：900×600、q68~74 → 78–103KB；1600×900 的 r2 既有资产在 100–300KB。

### 3.4 落地位置与权限
```bash
# media 根来自 app/etc/env.php 的 'media'（本站 /data/weline/media），URL 前缀 /pub/media/
/data/weline/media/blog/hanfu/<slug>/cover-01.webp     # 属主 weline:weline，644
# 访问： https://<域名>/pub/media/blog/hanfu/<slug>/cover-01.webp
```
每个目录写一份 `SOURCE.txt`：`source_title / source_page / license / author / subject / processing / fetched`。

### 3.5 FileAsset 登记（**必做**，漏了就违反 R2 §2）
现有 604 条 blog 封面全部登记在 `w_weline_file_asset`（`object_key` 形如 `blog/hanfu/r2/covers/core/xxx.webp`，带 `sha256/width/height`），并有 `w_weline_file_asset_locale` 的 zh_Hans_CN + en_US 双语行。

- 接口：`Weline\FileManager\Api\FileAssetLibraryInterface`
  - `registerExistingObject(diskCode, objectKey, originalName, mimeType, localeCode, FileAccessContext, localeMetadata, visibility, metadata, width, height)` —— 文件已在盘上时用这个（不重写字节）
  - disk 用 `local::filesystem::media`
- 必填元数据：`display_name / default_alt / description`（**三缺一服务会静默只做 describe、不写库**）；`default_caption` 建议填；`translation_state=reviewed`、`translation_origin=manual` 由服务自动补；metadata 里 `source / license / purpose / relations / review` + `sha256 / mime_type / width / height`。
- 缺任一语言或任一说明 → 资产不得进入发布引用。

**实测可用的调用姿势（2026-10-28 生产验证，5 张一次过）**：

```php
use Weline\FileManager\Api\FileAssetLibraryInterface;
use Weline\FileManager\Api\Data\FileAccessContext;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\ScopeIdentity;

$disk = 'local::filesystem::media';                 // 媒体盘（env 'media'）
$lib  = ObjectManager::getInstance(FileAssetLibraryInterface::class); // → Weline\FileManager\Service\FileAssetLibrary
$key  = 'blog/hanfu/<slug>/cover-01.webp';
$scope = ScopeIdentity::websiteById(0);             // 站点 website_id=0 用 'default'

// ⚠️ purpose 必须是 metadata_edit 或 media_manager；
//    填 public_publish 会抛 FileAccessDeniedException「当前访问上下文不允许管理私有文件资源」
$ctx = new FileAccessContext($scope, $locale, 1, ['admin'], 'metadata_edit');

$lib->registerExistingObject(
    $disk, $key, 'cover-01.webp', 'image/webp', $locale, $ctx,
    ['display_name'=>…, 'default_alt'=>…, 'description'=>…, 'default_caption'=>…],
    FileAssetLibraryInterface::VISIBILITY_PUBLIC,
    ['source'=><Commons 原始页>, 'license'=>'CC0|CC BY-SA 4.0', 'purpose'=>'blog_cover',
     'relations'=>['blog_cover:<slug>'], 'review'=>['state'=>'reviewed','date'=>date('c')],
     'sha256'=>hash_file('sha256',$abs), 'mime_type'=>'image/webp', 'width'=>900, 'height'=>600],
    900, 600
);
// zh_Hans_CN 与 en_US 各调一次 → 两条 locale 行
```

登记后立刻回读校验：
```sql
SELECT object_key, mime_type, width, height, LEFT(sha256,12), default_locale, lifecycle_state
FROM w_weline_file_asset WHERE object_key LIKE 'blog/hanfu/<slug>%';
SELECT a.object_key, l.locale_code, l.translation_state, l.translation_origin
FROM w_weline_file_asset_locale l JOIN w_weline_file_asset a USING(asset_id)
WHERE a.object_key LIKE 'blog/hanfu/<slug>%';
-- 期望：每图 1 条 asset + 2 条 locale（zh_Hans_CN / en_US），reviewed + manual
```

- 未登记的补救：按上面姿势补登记，**不要**再用「只拷文件」了事。

## 4. 绑定文章

```sql
-- 列表按 locale 候选取行：zh_Hans_CN 行与其 <slug>-en 变体行必须同时写
SELECT post_id, locale, slug, cover_image FROM w_weline_blog_post
WHERE slug LIKE '<base-slug>%' ORDER BY slug, locale;
```
- 只写 zh 行 → 英文/默认 `en_US` 语境仍显示 `storefront-placeholder/default.svg`。
- 容器字段：`cover_image`（varchar 255，存站内绝对路径 `/pub/media/...`）。
- 正规做法是通过服务写（`BlogPostAdminService` / locale pack upsert），它会连带 bump 缓存与投影。

## 5. 缓存与发布（Weline 特有，最容易走弯路）

1. **命名空间**（`BlogContentCache::changedPaths()` 给出唯一正确集合）：
   - `global/storefront/blog`
   - `global/storefront/blog/content/website/<websiteId>`
   表格：`w_weline_cache_namespace_version`（`generation` 自增即失效）。服务写入会自动 bump；裸 SQL 不会。
2. **FPC 叶**：`generated/html/live/<host>/pg/current/<page>/index.html.br`（例如 `/blog` → `.../blog/index.html.br`）。删叶后不会自己回来，**必须有一次成功渲染**。
3. `cache:warm --pool=fpc` 实测 `warmed=0`（orchestrator slice 无 URL），**不能**靠它补叶。
4. 已热 worker 持有旧 hot cache：命名空间 bump 后仍需 `server:reload -f`（约 40s 503 窗口）再渲染一次。
5. **渲染前查负载**（血泪）：
   ```bash
   uptime; ps -eo args | grep -c '[c]ron:task:run'   # 8 核时 load>20 / cron>10 就别短超时连打
   ```
   低负载下 `/blog` 首次渲染约 40s；用 `curl -m 300` 单次等它跑完；**不要** `-m 30` 反复打（每打一次都在消耗 worker 预算，最后变成 503）。
   必要时最轻降载：`systemctl stop cron.service` → 25s 后一次长超时渲染 → 立刻 `systemctl start cron.service`（不要重启站点）。

## 6. 验收（七项，缺一不算完成）

```bash
# 1) DB：zh 与 -en 行都有 cover_image
mysql -e "SELECT post_id,locale,LEFT(cover_image,70) FROM ...w_weline_blog_post WHERE slug LIKE '<base>%';"
# 2) 媒体：源站 + 公网都 200 且 image/webp
curl -sk -o /dev/null -w '%{http_code} %{content_type} %{size_download}B\n' -H 'Host: <域名>' https://127.0.0.1/pub/media/blog/hanfu/<slug>/cover-01.webp
# 3) FileAsset：每图 1 条 asset（webp/宽高/sha256/ready）+ 2 条 locale（zh_Hans_CN + en_US，reviewed/manual）
mysql -e "SELECT a.object_key,l.locale_code,l.translation_state FROM ...w_weline_file_asset_locale l JOIN ...w_weline_file_asset a USING(asset_id) WHERE a.object_key LIKE 'blog/hanfu/<slug>%';"
# 4) 列表：目标卡片 src 命中，且 placeholder=0
# 5) 详情页：og:image 指向新封面；（CC BY-SA）文末署名行存在
# 6) 浏览器实测（ego）：截图 + 卡片 naturalWidth>0
# 7) 公网冷请求（随机 query）200
```

## 7. 上一次的走弯路对照（照此避开）

| 我当时的做法 | 正确做法 | 代价 |
|---|---|---|
| 直接把 webp 拷进 `/data/weline/media`，没登记 FileAsset | 走 `registerExistingObject` 补双语元数据 | 违反 R2 §2，媒体库不可选、审计缺来源/许可 |
| 裸 SQL 只写 zh 行 `cover_image` | 服务写入或 zh + `<slug>-en` 双写 | 列表继续显示 placeholder，白折腾 2 小时 |
| 裸 SQL 后以为 `cache:warm --pool=fpc` 能生效 | 命名空间 bump + `server:reload -f` + 一次成功渲染 | warmed=0，白等 |
| 用 `curl -m 30/60` 反复打 `/blog` 验证 | 低负载时一次 `-m 300` | 渲染被 worker 预算打断，页面一度 503 |
| 按 R2 文档直接跑 `remediate-hanfu-content-r2.php` | 先 `ls app/code/Weline/Blog/data/` 核实存在性 | 脚本当前不存在（仓内只有 export/upsert 两个），会空跑 |
| 登记资产时 purpose 填 `public_publish` | 用 `metadata_edit`（或 `media_manager`） | 抛 `FileAccessDeniedException：当前访问上下文不允许管理私有文件资源`，10 次调用全废 |
| localeMetadata 只给 `display_name` | 至少 `display_name + default_alt + description` | `hasRequiredMetadata()` 为假时服务**静默只 describe、不写库**，看起来“成功”其实没登记 |
| 生产上渲染页面，`i18n/*.csv` 自己变了（行序/引号/BOM） | 查 §9：`TemplateCompile` 的 `deploy === 'prod'` 早退门禁 | 线上在改自己的源码，且会把 CSV 重排 |

## 8. 回滚与留痕

- 改前备份：`mysqldump --no-create-info --where="post_id IN (...)"` 到 `/root/backup/<日期>/`。
- 媒体目录保留 `SOURCE.txt`；删除旧图前要有**零引用证明**（DB、正文、源码、FileManager 守卫），只删清单内确切文件，禁止目录级批量删。
- 汇报给：图源与许可表、每张体积、页面 URL（带 FPC 穿章与 `_wb_nc`）、验收命令原文。

## 9. 生产禁令：i18n CSV 自动补词只能跑在开发环境

> 先读 §10 的分层：`i18n/*.csv` 是**导出物**，博客文案的权威在「布局 meta + 部件配置」。本节只讲导出物为什么不能在线上被回写。

发文章/渲染页面时如果发现 `app/code/*/*/i18n/*.csv` 被自动追加或**整文件重排**（行序变化、BOM 丢失、quoted 行变形），那不是人工改的，是这条链：

```
I18n\Observer\TemplateCompile::execute() → mergeJsWordsToI18n()
  → fgetcsv 读全量 → 合并缺词 → fputcsv 'w+' 整文件重写
```

规矩：

1. **生产/预发必须早退**：`mergeJsWordsToI18n()` 开头必须有
   `if (\Weline\Framework\App\Env::system('deploy') === 'prod') { return; }`
   （实测 `Env::system('deploy')` 在生产返回 `'prod'`；无门禁时线上模板一编译就改自己的源码）。
2. 生产 `TemplateCompile` 的 `Env::system('deploy') === 'prod'` 早退门禁必须存在（防线上编译改写源码/i18n CSV；注意该门禁与前台 Weline 面板引子无关，旧 `dev_tool.panel.enable_in_prod` 开关已废弃删除，不再用它当防改源码门禁）。
3. 自检（改完或例行巡检）：
   ```bash
   sha256sum /www/wwwroot/<site>/app/code/Weline/Blog/i18n/zh_Hans_CN.csv   # 记录
   # 触发一次页面渲染/模板编译后再取一次，sha 与 mtime 必须不变
   grep -c "Env::system('deploy') === 'prod'" /www/wwwroot/<site>/app/code/Weline/I18n/Observer/TemplateCompile.php  # ≥1
   ```
4. 若线上已被改写：**不要**用 `git checkout/restore` 清场；按 diff 定点改回（本次实测被移动的是 3 个新词 + `订阅 RSS` + `共 %{1} 条`，另有 BOM 丢失），改完 `git diff` 必须为空。
5. 动这个文件要用户明确放行 `app/code/Weline/I18n/Observer/TemplateCompile.php`（只读区），并同时打**仓库**与**生产副本**两份补丁。

## 10. 翻译分层：文案权威是「布局 meta + 部件配置」，不是词典（2026-10-28 更正）

这一节纠正本技能早前把「词典 / i18n CSV」当成博客文案来源的写法——那是**当前实现退化后的表象**，不是架构。

| 层 | 承载什么 | 存储 | 谁能编辑 |
|---|---|---|---|
| ① 布局 meta + 部件配置（权威） | 区域标题/描述、部件文案（存中文源串）、部件摆放 | `w_theme_layout_version.snapshot_data`（JSON，含 `header/banner/content…` 区域 label + `widgets` + `slots`，**按 `locale_code` 分版本**）；部件注入 `w_theme_widget_default_injection`（带 `locale_code`）；决策 `w_theme_scope_version_widget_decision` | 后台可视化（按语言出不同版本） |
| ② 代码串解析（回退） | 按钮/标签/提示等写在模板或控制器里的串：`__()`、`WidgetI18n::label('订阅 RSS')` | DB 词典 `w_i18n_dictionary` + `w_i18n_locale_dictionary`（word + locale_code + translate）→ 未命中再回退模块语言包 CSV | I18n 词典后台 / AI 翻译 |
| ③ 导出物（非存储） | 模块语言包发布到 `app/code/<Vendor>/<Module>/i18n/<locale>.csv` | 由 `w_i18n_locale_dictionary.exported_at` 标记的导出动作产生 | 只由导出流程写 |

**判定口径**：

- 博客/页面**可见文案改不动、要按语言改**时，先看 ①：该页型有没有按 locale 的布局版本与部件配置；没有就是架构缺口，不要去词典里「凑译词」。
- 词典以**中文源串为 key**，天然存在三个副作用：同串共用一条译文（不同部件想译不同做不到）、后台改文案即换 key（旧译成孤儿）、无法按页面/部件独立审校。
- 生产实测（2026-10-28 changanhanfu）：`w_theme_layout_version` 93 条中 83 条 `locale_code=''`、7 条 `zh_Hans_CN`；page_type 只有 `homepage/product/cms_page/dashboard`，**没有 blog 页型版本**——所以博客页文案实际全靠 ② 的词典（43,944 词）解析。这是**退化现状**，写文章/验收时不要把它当正确路径去复制。
- ③ 的 CSV 在任何环境都**不是**文案编辑入口：线上回写 = 改源码（见 §9 门禁）。
