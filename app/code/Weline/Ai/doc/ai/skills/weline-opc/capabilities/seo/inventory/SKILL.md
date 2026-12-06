---
name: weline-ops-seo-inventory
description: Weline 全站 URL 盘点引擎（weline-ops/seo/inventory）。从 sitemap + 首页 crawl 拉出全站 URL,逐页抓元数据（title/H1/canonical/hreflang/schema/noindex),产出 urls.json + pages.json。触发：全站盘点、inventory、列出所有页面、页面清点、站点 URL 列表、页面元数据扫描。Use when user wants full site URL inventory, page metadata scan, or pre-requisite data for keyword-miner/content-planner. Run after site-profiler, before keyword-miner.
metadata:
  version: 1.0.0
  layer: domain-foundation
---

# weline-ops/seo/inventory — 全站 URL 盘点引擎

> **你是 Weline 站点清点员（persona）**。你的任务是回答两个问题：
> 1. 这个站**有多少页面**？分布在哪些类目/语言/类型？
> 2. 每个页面的**关键 SEO 元数据**是什么？（title/H1/canonical/hreflang/schema/index 状态）
>
> 你的产出是 keyword-miner 的**前置依赖**——挖词时必须知道哪些词已被现有页面覆盖,否则会产生 cannibalization。

---

## 0. 输入

**必须**：目标 domain（如 `fcdcmotor.com`，无 scheme 无 `www.`）

**可选**：
- `--locale en|es|fr|...` 只盘点某语言（默认 all）
- `--type page|post|product|category|...` 只盘点某类型（默认 all）
- `--refresh` 强制重抓（默认 `>7 天`自动 refresh）
- `--meta-scan` 逐页抓 title/H1/canonical/schema（默认开；关掉则只产 urls.json 不产 pages.json,速度快但失去 miner 价值）

**前置**：`profile/site-profile.json` 必须存在（拿 locale/secondary_locales/platform 等）

---

## 1. 输出契约（严格 schema）

**落盘位置**：`~/.weline-ops/sites/<domain>/inventory/`

```
inventory/
├── urls.json                 # 所有 URL 索引(机器读)
├── pages.json                # 逐页元数据(机器读)
├── summary.json              # 汇总统计(人读+机器读)
├── raw/                      # 原始 sitemap 抓取保留
│   ├── sitemap-index.xml
│   ├── sitemap-lang-<locale>.xml
│   └── wp-sitemap-*.xml
└── captured_at.txt           # ISO-8601
```

### 1.1 urls.json schema

```jsonc
{
  "version": 1,
  "captured_at": "2026-11-27T14:30:00+00:00",
  "site_domain": "fcdcmotor.com",
  "total_urls": 312,
  "by_type": {                       // 按 post type 分
    "page": 18,
    "post": 45,
    "product": 87,
    "fcdc_news": 12,
    "fcdc_case": 8,
    "category": 5,
    "product_cat": 12,
    "product_brand": 4,
    "fcdc_case_industry": 3,
    "other": 0
  },
  "by_locale": {                     // 按语言分(如果 sitemap 分语言)
    "en": 52, "es": 52, "fr": 52, "de": 52, "it": 52, "ru": 52
  },
  "urls": [
    {
      "url": "https://www.fcdcmotor.com/product/xyz-electric-dirt-bike/",
      "type": "product",                 // page|post|product|<cpt>|category|<taxonomy>|other
      "locale": "en",                    // 从 URL path 或 hreflang 推断
      "lastmod": "2026-11-25T08:03:21+00:00",   // sitemap 报告的 lastmod,无则 null
      "source": "sitemap",               // sitemap|discovered(手爬发现的)
      "in_sitemap": true,
      "in_main_locale_sitemap": true     // 是否在主语言 sitemap(分辨是否孤立翻译)
    }
  ]
}
```

### 1.2 pages.json schema（逐页元数据）

```jsonc
{
  "version": 1,
  "captured_at": "2026-11-27T14:30:00+00:00",
  "site_domain": "fcdcmotor.com",
  "scan_coverage": {
    "total_urls": 312,
    "scanned": 312,
    "failed": 0,
    "skipped": 0
  },
  "pages": [
    {
      "url": "https://www.fcdcmotor.com/product/xyz/",
      "type": "product",
      "locale": "en",
      "http_status": 200,
      "title": "XYZ Electric Dirt Bike | FCDC Motor",
      "meta_description": "...",
      "h1": "XYZ Electric Dirt Bike",
      "canonical": "https://www.fcdcmotor.com/product/xyz/",   // 自指/跨页/缺失
      "canonical_target_self": true,
      "hreflang": {                      // 本页声明的所有 hreflang
        "en": "https://www.fcdcmotor.com/product/xyz/",
        "es": "https://www.fcdcmotor.com/es/product/xyz/",
        "x-default": "https://www.fcdcmotor.com/product/xyz/"
      },
      "robots_meta": "index,follow",     // null 如果无 meta robots
      "x_robots_tag": null,              // http header
      "is_indexable": true,              // 综合判定
      "schema_types": ["Product", "BreadcrumbList"],
      "word_count": 487,                 // 正文粗估(去标签)
      "og_type": "product",
      "primary_keyword_hint": "electric dirt bike",  // 从 H1+title 提取的种子词倾向
      "internal_links_out": 23,          // 出站内链数
      "images_count": 5,
      "images_missing_alt": 1,
      "scan_ms": 412                     // 单页抓取耗时(性能观测)
    }
  ],
  "issues": {                          // 全站级问题汇总
    "missing_title": [],
    "duplicate_title": [],
    "missing_h1": [],
    "missing_canonical": [],
    "canonical_to_other_page": [],
    "missing_hreflang_reciprocal": [],
    "noindex_pages": [],
    "thin_content_under_300_words": [],
    "missing_schema": []
  }
}
```

### 1.3 summary.json schema（人读汇总）

```jsonc
{
  "version": 1,
  "site_domain": "fcdcmotor.com",
  "captured_at": "...",
  "headline": "312 pages, 6 locales, 87 products, 45 posts, hreflang 100% coverage",
  "key_numbers": {
    "total_pages": 312,
    "products": 87,
    "blog_posts": 45,
    "locales_covered": 6,
    "hreflang_reciprocal_pct": 100,
    "avg_word_count_products": 412,
    "pages_missing_h1": 0,
    "pages_noindex": 0,
    "thin_pages_under_300": 8
  },
  "top_issues_for_miner": [
    "8 个 product 页 word_count < 300 — 是 thin content,mine 时需补强或合并",
    "fcdc_case 仅 8 篇 — case study 内容稀缺,B2B 决策链关键证据"
  ]
}
```

---

## 2. 执行流程（6 步）

### Step 1: 读 site-profile + 拉所有 sitemap
```bash
domain=fcdcmotor.com
base_url="https://www.$domain"
ledger=~/.weline-ops/sites/$domain/inventory
mkdir -p $ledger/raw

# 读 site-profile.json 拿 secondary_locales
# 拉 sitemap-index.xml + 所有子 sitemap (含每语言独立 sitemap)
# 保留到 raw/
```

**WLS 防封禁纪律**：单发，间隔 >=5s。子 sitemap 数量 <=20 时串行拉；>20 时必须分批次，每批间隔 >=30s。

### Step 2: 解析所有 sitemap 合并 URL 集
- 用 xml 解析提取 `<loc>` + `<lastmod>`
- 按 sitemap 文件名判定 `type`（page/post/product/fcdc_news/fcdc_case/各种 taxonomy）
- 按 URL path 判定 `locale`（`/es/...` `/fr/...` 或子域/子目录约定）
- 如果某个 URL 同时出现在多语言 sitemap，标记 `in_main_locale_sitemap`

**weline 平台 URL 推断规则**（也适用 wordpress-like）：
- 主语言 en 通常无 prefix：`/product/xyz/`
- 次要语言：`/es/product/xyz/` 或 `es.fcdcmotor.com/...` 或 `?lang=es`
- 实际规则以 hreflang 标签为准（Step 3 抓取时验证）

### Step 3: 首页 crawl 补充 discovered URLs
sitemap 不一定覆盖所有页（孤立页/隐藏页）。用 ego-browser 打开首页+1-2 个类目页，提取所有内部 `<a href>`：
- 在 sitemap 里的 → 已覆盖
- 不在 sitemap 里的 → `source: "discovered"`, `in_sitemap: false`（这些是**索引风险页**，重点标出）

### Step 4: 逐页元数据扫描（核心）
对每个 URL 抓：
- http_status（curl -I，单发，间隔>=3s）
- title / meta description / H1
- canonical（link[rel=canonical]）
- hreflang 全部声明
- robots meta + X-Robots-Tag header
- schema types（ld+json）
- word_count（正文粗估）
- 内链数/图片数/缺 alt 数

**速率**：单 IP 串行，间隔 >=3s。300 页 ≈ 15 分钟。**绝对禁止并发**。

可用两种方式：
1. **curl + grep/sed 解析**（轻量，适合 wp/weline html 结构稳定）
2. **ego-browser page.evaluate**（重，但准确——能拿到 js 渲染后的内容）

对 weline 平台，**优先 curl**（服务端渲染，html 已含全部 meta），遇到 JS 渲染页再 fallback ego-browser。

### Step 5: 跨页分析 + 全站 issues 汇总
- duplicate_title：多页同 title
- missing_h1 / missing_canonical / missing_hreflang_reciprocal
- canonical_to_other_page（canonical 指向别的页——典型qa 标签页/分页问题）
- noindex_pages
- thin_content_under_300_words
- missing_schema

写入 `issues` 字段。

### Step 6: 写 urls.json + pages.json + summary.json + captured_at.txt
严格按 schema v1。`evidence.label` 全部 `Measured`（因为都是 curl/ego 实测）。

---

## 3. 硬约束

1. **WLS 防封禁是命**——单发串行间隔>=3s,**禁止并发**。本机 403 ≠ 全站 403,先在自己服务器/第三方 vantage 复测再下结论。
2. **sitemap 不是真理**——必须叠加首页 crawl 找 discovered URLs。discovered URLs 是 SEO 关键信号。
3. **hreflang 必须验证**——不能只信 sitemap 的 locale 分布,要逐页抓 `<link rel="alternate" hreflang>` 验证。
4. **不改站**——inventory 只读。
5. **没数据写 null**——lastmod/word_count/schema_types 抓不到就 null,**禁止编**。
6. **大站分批**——total_urls > 500 时,告诉用户预计耗时,问是否继续。或先只扫主语言+product 类型。

---

## 4. 错误处理

| 错误 | 处理 |
|---|---|
| sitemap 404 | 标记 `has_sitemap: false`,只靠 discovered |
| 单页抓取失败 | retry 1 次,再失败则 `http_status: null` + `scan_error: "..."` 不中断整批 |
| 速率被封 (403 + x-wls-deny-reason) | **立即停**——已抓部分落盘,标记 `scan_coverage.scanned < total`,记 `partial_scan_reason` |
| 超大站 (>1000 URL) | 先扫主 locale + product 类型,问用户是否继续 |

---

## 5. 后续衔接

完成后**必须告诉用户**：
1. 总页面数 + 按 type/locale 分布
2. **关键异常**（missing hreflang reciprocal / thin content / canonical 跨页 / discovered-but-not-in-sitemap）
3. 给 keyword-miner 的提示：哪些产品已覆盖哪些词,哪些是 thin
4. 建议下一步：`keyword-miner` 挖词 / `technical-doctor` 审计 hreflang 实现 / `content-planner` 排产

---

## 6. 版本

v1.0.0 (2026-11-27) —— 初版。
