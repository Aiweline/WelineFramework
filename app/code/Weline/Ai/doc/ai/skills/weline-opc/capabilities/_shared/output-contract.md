# 统一词库+台账层 · 产出契约（v2 · weline-ops）

> 作者：`weline-ops/seo/keyword-miner` ｜ 消费者：`weline-ops/seo/content-planner`（排产）、`weline-blog-article`（写作）、`weline-ops/seo/verifier`（验收）、`weline-ops/seo/ops-reporter`（复盘）
> v1 → v2 变化：台账从 `<site_local_path>/opc/seo/` 迁移到 `~/.weline-ops/sites/<domain>/`，支持多站点跨项目共享。新增 `cluster_visual` / `ai_overview_captured` / `site_domain` 字段，**只增不删**。
> 任何一方改 schema 必须同步本文件版本号 + 通知四方；字段只增不删，删除走 v3。

## 1. 落盘位置（唯一权威路径）

**v2 关键变化**：站点目录从 `<site_local_path>/opc/seo/` 迁移到 **`~/.weline-ops/sites/<domain>/`**（`<domain>` 是不含 scheme 的规范域名，如 `fcdcmotor.com`）。

```text
~/.weline-ops/sites/<domain>/
├── profile/
│   ├── site-profile.json      # 站点画像（v2 新增,跨领域共享）
│   ├── screenshots/           # 首屏/移动/关键页截图
│   └── captured_at.txt
├── inventory/
│   ├── urls.json              # 全站 URL 清单
│   ├── pages.json             # 逐页元数据（title/meta/h1/wordcount/type/locale）
│   └── captured_at.txt
├── keywords/                  # 词库层(继承 seo-geo v1 完整结构)
│   ├── capability.json        # 通道探测结果
│   ├── seeds.json             # 种子词
│   ├── candidates.json        # 原料池(追加)
│   ├── keywords.json          # ★ 定稿词库（唯一词表真相）
│   ├── evidence/
│   │   ├── metrics.json       # 真实指标
│   │   ├── metrics-browser.json
│   │   ├── serp-<slug>.json   # 每词一份 SERP 证据
│   │   └── gsc-<window>.json
│   └── content-plan.json/.md  # ★ 文章布局
├── audit/                     # 各类审计(v2 新增)
│   ├── technical-<date>.json
│   ├── onpage-<date>.json
│   ├── schema-<date>.json
│   ├── backlinks-<date>.json
│   ├── geo-<date>.json
│   ├── visual-<date>.json     # 视觉/内容/UX 优缺点（v2 新增,看截图）
│   └── screenshots/
├── verify/
│   ├── assertions-<date>.json # 词库覆盖+schema 断言
│   └── drift-<date>.json      # baseline diff
├── social/                    # 社媒(v2 新增)
│   ├── brand-profile.md       # 品牌唯一事实源
│   ├── voice.md
│   ├── content-calendar.json
│   └── published/
└── ops/
    ├── weekly-<yyyyww>.md
    ├── monthly-<yyyymm>.md
    └── ledger.jsonl           # 操作流水
```

**多站点**：`~/.weline-ops/registry.json` 记录所有 site 的元数据（business_type/market/locale）。

**规则**：
- `candidates.json` 是**原料池**，可反复 `suggest` / `serp-ingest` 追加，不做去重之外的加工；
- `keywords.json` 是**成品**，只由 `keyword-miner` 生成（可手工改，但改完 `generated_by` 要标 `manual`）；
- 运营**只读** `content-plan.json` 排产，不回写词表；验收回写只允许动 `keywords.json` 的 `coverage` / `performance` 两段。
- 跨 skill 共享通过 `~/.weline-ops/sites/<domain>/` 文件交换，**不互相直接调用**。

## 2. 证据分级

完全继承 `_shared/evidence-labels.md`，此处不重复。强制三级 `Measured` / `Estimated` / `Unknown`。

## 3. `keywords.json` schema (v2)

```jsonc
{
  "version": 2,                              // v1 -> v2
  "generated_by": "weline-ops/seo/keyword-miner",
  "generated_at": "2026-11-27T02:40:00+00:00",
  "site_domain": "fcdcmotor.com",            // v2 新增,规范化域名(无 scheme)
  "site": "https://www.fcdcmotor.com",       // 完整 URL
  "market": "en-US",
  "locale": "en-us",
  "business_type": "b2b-manufacturer",       // v2 新增,从 site-profile.json 复制
  "seeds": ["electric dirt bike", "pit bike"],
  "seeds_source": "auto-extracted",          // v2 新增: auto-extracted|manual|hybrid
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
      "keyword": "electric dirt bike for adults",
      "locale": "en-us",
      "intent": "commercial",              // informational|commercial|transactional|navigational
      "funnel": "consideration",           // awareness|consideration|decision
      "long_tail": true,
      "cluster": "electric dirt bike",
      "cluster_visual": "profile/screenshots/cluster-electric-dirt-bike.png",  // v2 新增,截图引用
      "strategies": ["alpha", "paa"],
      "seen_count": 3,
      "metrics": { "volume": null, "difficulty": null, "cpc": null, "volume_label": "Unknown",
                   "demand": 0.435, "competition": 0.24, "serp_category": null,
                   "trend_avg": 39, "wiki_views_avg": 17145,
                   "suggest_breadth": {"google": 10, "bing": 12, "youtube": 10, "amazon": 10},
                   "gsc": null, "inherited_from": null,
                   "sources": ["trends", "google", "amazon", "youtube", "bing", "wikipedia", "serp"],
                   "missing": ["gsc"] },
      "evidence": { "label": "Measured", "source": "google-autocomplete",
                    "observed_at": "2026-11-27T02:41:00+00:00", "ref": "electric dirt bike a" },
      "serp": {
        "top_domains": ["sur-ron.com", "..."],
        "top_urls": ["https://..."],
        "our_position": null,
        "features": ["paa", "related_searches", "ai_overview"],
        "ai_overview_captured": true,       // v2 新增,是否触发 AIO
        "related": ["..."], "paa": ["..."],
        "captured_at": "2026-11-27T02:45:00+00:00", "source": "ego-browser-google"
      },
      "coverage": { "status": "missing", "page_url": null, "page_title": null, "matched": 0 },
      "priority": { "score": 7.4, "band": "quick-win",
                    "reason": "intent=commercial coverage=missing cluster_match=1.0 serp_domains=10" },
      "off_topic": false,
      "performance": null
    }
  ]
}
```

**v2 新增字段一览**：
- `site_domain` / `business_type` / `seeds_source` —— 顶层元数据
- `keywords[].cluster_visual` —— 词簇截图引用（相对站点根的路径）
- `keywords[].serp.ai_overview_captured` —— 该词是否触发 AI Overview

**相关性规则**（继承 v1）：关键词归一后必须包含某个种子短语；否则标 `off_topic: true`。

## 4. `content-plan.json` schema (v2)

```jsonc
{
  "version": 2,
  "generated_by": "weline-ops/seo/content-planner",
  "generated_at": "...",
  "site_domain": "fcdcmotor.com",
  "site": "...", "market": "en-US", "locale": "en-us",
  "rules": ["一页一主词", "排序按 priority.score", "事实必须有来源"],
  "articles": [
    {
      "cluster": "electric dirt bike",
      "primary_keyword": "electric dirt bike for adults",
      "secondary_keywords": ["..."],
      "intent": "commercial", "funnel": "consideration",
      "format": "comparison-roundup",     // guide|comparison-roundup|collection-or-product|support-page
      "word_band": "1500-2200",
      "title": "...", "h1": "...",
      "h2_outline": ["...", "..."],
      "internal_links": ["https://www.fcdcmotor.com/..."],
      "owner_page": "/blog/electric-dirt-bike-adults",
      "coverage_status": "missing",
      "priority_score": 7.4, "band": "quick-win",
      "visual_refs": {                    // v2 新增,视觉素材引用
        "hero_image": "profile/screenshots/hero-electric-dirt-bike.png",
        "cluster_visual": "profile/screenshots/cluster-electric-dirt-bike.png"
      },
      "serp": { "sampled": true, "our_position": null,
                "ai_overview_captured": true,
                "top_domains": ["sur-ron.com", "..."], "features": ["ai_overview", "paa"] },
      "gap_type": "coverage-gap",
      "evidence": { "label": "Measured", "source": "google-autocomplete", "observed_at": "...",
                    "volume": null, "difficulty": null, "note": "无付费源,禁止写数字" }
    }
  ],
  "cannibalization": [ { "cluster": "e-bike", "a": "electric dirt bike", "b": "electric mountain bike" } ]
}
```

## 5. 交接契约（谁读什么、什么时候读）

| 消费者 | 读什么 | 时机 | 禁止 |
|---|---|---|---|
| `content-planner`（排产） | `keywords.json` 按 `band=quick-win → growth` 取当日 N 篇 | 每日开工第一步；`generated_at` 超 7 天 → 重跑词库 | 无 plan 时凭感觉选题、同簇重复选题 |
| `weline-blog-article`（写作） | 单篇 article 对象 + `visual_refs` | 起草前 | 改主词/H2 结构不回写；编造数字/规格 |
| `verifier`（验收） | `keywords.json` + `content-plan.json` 的 `owner_page` | 发布后立即 | 只看页面 200 就算通过 |
| `ops-reporter`（复盘） | `keywords.json.keywords[].performance` + GSC 28d | 发布 28 天后 | 用一轮数据当趋势 |
| `social/`（社媒） | `content-plan.json.articles[].title+h1+visual_refs` 做 repurpose | 内容发布后 | 直接复制博客正文当社媒帖 |

## 6. 状态机（coverage）

```text
missing ──发布──> covered（词在 title/meta/H1/正文出现 + 有排名）
   │                   │
   ├─有旧页但不同义─> partial ──改写──> covered
   ├─有旧页但太薄──> thin ──扩写──> covered
   └─有旧页但抢错词─> （见 cannibalization）合并/重定向
```

改状态必须由 `verifier` 的断言结果驱动并写 `coverage.verified_at`，禁止人工「觉得覆盖了」直接改。

## 7. v1 → v2 迁移路径

现有 `<site_local_path>/opc/seo/` 数据：
1. 复制 `keywords.json` 到新位置 `~/.weline-ops/sites/<domain>/keywords/keywords.json`
2. 在文件顶部加 `"version": 2` + `"site_domain": "<domain>"` + `"business_type": "<auto-detected>"`
3. `evidence/` 整目录复制
4. 老路径保留 30 天作为备份，然后删除
