# 统一词库层 · 产出契约（v1）

> 作者：`seo-geo`（挖词/差距/长尾/布局）｜ 消费者：`opc-site-autopilot` / `site-daily-ops`（排文章）、`weline-blog-article`（写作）、`weline-seo-verify`（验收）
> 任何一方改 schema 必须同步本文件版本号 + 通知上面三方；字段只增不删，删除走 v2。

## 1. 落盘位置（唯一权威路径）

站点目录 `<site_local_path>/opc/seo/`（`<site_local_path>` 取 `~/OPC/sites/registry.md` 的 `local_path`）：

```text
opc/seo/
├── capability.json        # 通道探测结果（谁真的能用、什么时候探测的）
├── inventory.json         # 站内资产盘点（URL/类型/locale/slug/title/meta/h1）
├── seeds.json             # 种子词（suggest 落盘，brief 复用；避免从空标题里瞎猜）
├── candidates.json        # 未定稿候选词池（autocomplete/SERP/PAA 原样累积，可重复追加）
├── evidence/
│   ├── metrics.json               # ★ 真实指标（R_data 产出：4 引擎补全 / Trends / Wikipedia / SERP / GSC）
│   ├── metrics-browser.json       # 浏览器抓的 trends/SERP/GSC 原始件（metrics-ingest 并入上者）
│   ├── serp-<keyword-slug>.json   # 每个词一份 SERP 证据（top10/related/PAA/ads/我方位置）
│   └── gsc-<window>.json          # GSC 导出/抄录（28d / 90d）
├── keywords.json          # ★ 定稿词库（唯一词表真相）
└── content-plan.json/.md  # ★ 文章布局（运营排产直接读）
```

规则：
- `candidates.json` 是**原料池**，可反复 `suggest` / `serp-ingest` 追加，不做去重之外的加工；
- `keywords.json` 是**成品**，只由 `seoops.py brief` 生成（可手工改，但改完 `generated_by` 要标 `manual`）；
- 运营**只读** `content-plan.json` 排产，不回写词表；验收回写只允许动 `keywords.json` 的 `coverage` / `performance` 两段。

## 2. 证据分级（写入 `evidence.label`，全链路强制）

| label | 含义 | 允许出现的地方 |
|---|---|---|
| `Measured` | 通道真实返回（autocomplete / SERP / GSC / 站点 sitemap） | 数值、排名、覆盖状态 |
| `Estimated` | 由实测**派生**（词族规模、季节方向、难度分级） | 必须写 `evidence.note` 说明推导方式 |
| `Unknown` | 无数据源 | `metrics.volume/difficulty/cpc` 留 `null` |

**硬红线**：没有付费词库源（DataForSEO/Ahrefs/Semrush）或 GSC 数据时，`volume`/`difficulty` 一律 `null` + `Unknown`，**禁止**用「经验值 / 大概 / 行业通常」填数字，也不许把 `null` 写成 `0`。

## 3. `keywords.json` schema

```jsonc
{
  "version": 1,
  "generated_by": "seo-geo/scripts/seoops.py brief",
  "generated_at": "2026-10-30T02:40:00+00:00",
  "site": "https://www.changanhanfu.com",
  "market": "en-US",
  "locale": "en-us",
  "seeds": ["hanfu", "hanfu dress"],
  "channels": { "google_autocomplete": {"available": true}, "gsc": {"available": "manual_check"} },
  "evidence_policy": { "Measured": "...", "Estimated": "...", "Unknown": "..." },
  "stats": {
    "keywords": 312, "long_tail": 208, "off_topic": 41, "clusters": 9,
    "coverage": {"covered": 12, "thin": 20, "partial": 33, "missing": 247},
    "bands": {"quick-win": 18, "growth": 74, "long-term": 216, "low-demand": 4},
    "serp_sampled": 24,
    "data_coverage": {"keywords_with_own_metrics": 41, "keywords_inherited_metrics": 180,
                      "keywords_total": 312, "with_trends": 6, "with_gsc": 0, "with_serp": 5,
                      "ratio": 0.131}
  },
  "metrics_channels": { "google_suggest": {"available": true}, "gsc": {"available": "login"} },
  "keywords": [
    {
      "keyword": "hanfu dress plus size",
      "locale": "en-us",
      "intent": "commercial",              // informational|commercial|transactional|navigational
      "funnel": "consideration",           // awareness|consideration|decision
      "long_tail": true,                   // ≥3 个实词
      "cluster": "hanfu dress",            // 一个 cluster 一个承接页
      "strategies": ["alpha", "paa"],      // 怎么被挖到的（可审计）
      "seen_count": 3,
      "metrics": { "volume": null, "difficulty": null, "cpc": null, "volume_label": "Unknown",
                   "demand": 0.435, "competition": 0.24, "serp_category": null,
                   "trend_avg": 39, "wiki_views_avg": 17145,
                   "suggest_breadth": {"google": 10, "bing": 12, "youtube": 10, "amazon": 10},
                   "gsc": null, "inherited_from": null,
                   "sources": ["trends", "google", "amazon", "youtube", "bing", "wikipedia", "serp"],
                   "missing": ["gsc"] },
      "evidence": { "label": "Measured", "source": "google-autocomplete",
                    "observed_at": "2026-10-30T02:41:00+00:00", "ref": "hanfu dress p" },
      "serp": {
        "top_domains": ["a.com", "b.com"], "top_urls": ["https://..."],
        "our_position": 14,                // 没有就是 null，不许猜
        "features": ["paa", "related_searches"],
        "related": ["..."], "paa": ["..."],
        "captured_at": "2026-10-30T02:45:00+00:00", "source": "ego-browser-google"
      },
      "coverage": { "status": "missing",   // covered|thin|partial|missing
                    "page_url": null, "page_title": null, "matched": 0 },
      "priority": { "score": 7.4, "band": "quick-win",
                    "reason": "intent=commercial coverage=missing cluster_match=1.0 serp_domains=10" },
      "off_topic": false,                  // true = autocomplete 噪声，留在词表但禁止进文章布局
      "performance": null                  // 发布 28 天后回填 {gsc_clicks, impressions, position, date_range}
    }
  ]
}
```

**相关性规则（防噪声）**：关键词归一后必须包含某个种子短语（`hanfus` 归一为 `hanfu`）；否则标 `off_topic: true`。
真实踩过：种子 `hanfu` 的 a-z 盲扫会带出 `how to make chinese dressing for salad`、`where do hindus come from`，不滤就会被当成选题。

## 4. `content-plan.json` schema

```jsonc
{
  "version": 1, "generated_by": "...", "generated_at": "...",
  "site": "...", "market": "en-US", "locale": "en-us",
  "rules": ["一页一主词", "排序按 priority.score", "事实必须有来源"],
  "articles": [
    {
      "cluster": "hanfu dress",
      "primary_keyword": "hanfu dress plus size",
      "secondary_keywords": ["hanfu dress for women", "..."],
      "intent": "commercial", "funnel": "consideration",
      "format": "comparison-roundup",     // guide|comparison-roundup|collection-or-product|support-page
      "word_band": "1500-2200",
      "title": "...", "h1": "...",
      "h2_outline": ["...", "..."],
      "internal_links": ["https://www.changanhanfu.com/..."],
      "owner_page": "/blog/hanfu-dress-plus-size",   // 已有就复用，避免同簇两页
      "coverage_status": "missing",
      "priority_score": 7.4, "band": "quick-win",
      "serp": { "sampled": true, "our_position": null,
                "our_position_note": "null = 抓取结果里没有本站（未进前排），不是排名 0，也不是没测",
                "top_domains": ["fashionhanfu.com", "..."], "features": ["related_searches", "ai_overview"] },
      "gap_type": "coverage-gap（缺页）",   // coverage-gap|intent-gap|depth-gap|refresh
      "evidence": { "label": "Measured", "source": "google-autocomplete", "observed_at": "...",
                    "volume": null, "difficulty": null, "note": "无付费源，禁止写数字" }
    }
  ],
  "cannibalization": [ { "cluster": "hanfu", "a": "hanfu dress", "b": "hanfu clothing" } ]
}
```

## 5. 交接契约（谁读什么、什么时候读）

| 消费者 | 读什么 | 时机 | 禁止 |
|---|---|---|---|
| 运营排产（`site-daily-ops`） | `content-plan.json.articles`，按 `band=quick-win → growth` 取当日 N 篇 | 每日开工第一步；`generated_at` 超 7 天 → 先重跑词库 | 无 plan 时凭感觉选题、同簇重复选题 |
| 写作（`weline-blog-article` / `content-writer`） | 单篇 article 对象：`primary_keyword`/`secondary_keywords`/`h2_outline`/`word_band`/`internal_links` | 起草前 | 改主词、改 H2 结构而不回写；编造数字/规格 |
| 验收（`weline-seo-verify`） | `keywords.json` + `content-plan.json` 的 `owner_page` | 发布后立即 | 只看页面 200 就算通过 |
| 复盘（运营周报） | `keywords.json.keywords[].performance` + GSC 28d | 发布 28 天后 | 用一轮数据当趋势 |

## 6. 状态机（coverage）

```text
missing ──发布──> covered（词在 title/meta/H1/正文出现 + 有排名）
   │                   │
   ├─有旧页但不同义─> partial ──改写──> covered
   ├─有旧页但太薄──> thin ──扩写──> covered
   └─有旧页但抢错词─> （见 cannibalization）合并/重定向
```

改状态必须由 `weline-seo-verify` 的断言结果驱动并写 `coverage.verified_at`，禁止人工「觉得覆盖了」直接改。
