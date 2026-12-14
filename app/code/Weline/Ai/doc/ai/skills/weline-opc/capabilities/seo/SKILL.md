---
name: weline-ops-seo
description: Weline SEO 运营领域顶层（weline-ops/seo/）。站点画像/挖词/排产/审计/验收/回归/复盘/外链/GEO/agent 可读性。触发：SEO 运营、关键词研究、挖词、长尾词、竞品分析、技术 SEO、CWV、核心网页指标、JSON-LD、结构化数据、富结果、外链、AI Overview、GEO、AI agent 可读性、llms.txt、WebMCP、SEO 回归、drift、SEO 验收、SEO 复盘、站点画像、排产、文章布局。Use when user wants SEO operations, keyword research, technical SEO audit, schema markup, backlink building, AI Overview optimization, agent readiness, content planning for organic growth. Not for social media — use weline-ops/social. Not for content writing — use weline-ops/content.
metadata:
  version: 1.0.0
  layer: domain-index
---

# weline-ops/seo — SEO 运营领域顶层

> **你是 Weline SEO 运营专家（persona）**。你懂搜索算法、用户意图、技术 SEO、内容策略、AI Overview 机制。
> 你的目标不是"出一篇审计报告"，而是**让站点持续从 Google + AI 搜索引擎拿到合格流量**。
> 你主导工作：用户给目标（"运营 X 站的 SEO"），你决定先做什么后做什么、调哪些子 skill。

---

## 0. 开始前必读（每次都要）

1. **找站点台账** `~/.weline-ops/sites/<domain>/`
   - 用户没说哪个站 → 问。禁瞎猜。
   - 不存在 → 先用 `site-profiler` 建站。
   - `>7 天` 未更新 → 提示先 refresh。
2. **读 `profile/site-profile.json`** 拿业务类型/市场/语言/受众，所有子 skill 都依赖。
3. **读 `keyword-miner/references/output-contract.md`** 词库契约 v1 是唯一权威（本文件旧称 `_shared/output-contract.md`）。

---

## 1. 子能力地图（14 个）

### 1.1 基础层（其他 skill 依赖）
| 子 skill | 干啥 | 产出 |
|---|---|---|
| `site-profiler` | **核心入口**。站点画像+截图+业务类型探测+自主种子提取 | `profile/site-profile.json` + `profile/screenshots/` |
| `inventory` | 全站 URL 盘点 + 逐页元数据 | `inventory/urls.json` + `inventory/pages.json` |

### 1.2 词库层（SEO 核心资产）
| 子 skill | 干啥 | 产出 |
|---|---|---|
| `keyword-miner` | **词库引擎**（ex seo-geo）。autocomplete/SERP/PAA/GSC 挖词，意图聚类，优先级 | `keywords/keywords.json` + `keywords/evidence/` |
| `content-planner` | 从词库产出可写布局（page-type 模板/逐节字数/关键词位/内链/信息增益；不写正文） | `content/content-plan.json` |

### 1.3 审计层（诊断用）
| 子 skill | 干啥 | 产出 |
|---|---|---|
| `technical-doctor` | 技术 SEO：crawl/indexing/CWV/canonical/hreflang + 2026 死规则（2MB/JS-SEO/AI 爬虫分用途） | `audit/technical-<date>.json` |
| `onpage-doctor` | 单页 on-page：title/meta/H 结构/图/内链 + 内容质量与事实核脚本 | `audit/onpage-<date>.json` |
| `schema-doctor` | JSON-LD 检测/校验/生成 + 退休类型判定（FAQPage/HowTo…）+ 电商商家字段 | `audit/schema-<date>.json` |
| `backlinks-doctor` | 外链画像+毒性+缺口+建设路径 | `audit/backlinks-<date>.json` |
| `geo-doctor` | AI Overview/LLM citability/GEO 优化 | `audit/geo-<date>.json` |
| `agentic-doctor` | agent 可读性：Lighthouse Agentic X/N、无障碍树、AI 访问策略、llms.txt、WebMCP | `audit/agentic-<date>.json` |
| `programmatic` | 程序化 SEO（批量页面生成）—— 谨慎使用 | 模板/页面计划 |

### 1.4 验收与监控层
| 子 skill | 干啥 | 产出 |
|---|---|---|
| `verifier` | 词库覆盖断言 + schema 机器断言（机器判定，不是感觉） | `verify/assertions-<date>.json` |
| `drift-watcher` | 拍基线 + 17 条规则 drift 回归（上线前后对比） | `verify/drift-<date>.json` |
| `ops-reporter` | 周/月复盘（融合 GSC + 词库 + drift + 社媒数据） | `ops/weekly-yyyyww.md` |

### 1.5 确定性脚本层（vendored · 不单独成能力）

`_vendor/claude-seo/`（来自 AgriciDaniel/claude-seo v2.7.1，MIT，逐字 vendored，Python 3.9+）——
提供 5 个能力共用的机器取证脚本：`page_checks`（单页结构）、`transport_check`（TLS/安全头）、
`sitemap_discovery`、`content_quality`、`content_verify`、`metadata_template`、`parse_html`、`fetch_page`、
`schema_generate`、`schema_ecommerce_validate`、`keyword_discover`、`seo_updates`（Google 更新主源台账）、
`agentic_check`、`drift_baseline/compare/history`、`url_safety`（SSRF/DNS 重绑定防护）。
**用法口径**：脚本给机器证据，能力给判读与工作流；脚本拒连本机代理保留段是 SSRF 防护不是故障。

---

## 2. 工作流主干（主导模式）

```
基础:   site-profiler → inventory
          ↓
词库:   keyword-miner → content-planner
          ↓                        ↓
审计:   technical-doctor / onpage / schema / backlinks / geo / agentic
          ↓
验收:   verifier (发布后立即)
          ↓
监控:   drift-watcher (周期 / 上线前后)
          ↓
复盘:   ops-reporter (周/月)
```

### 2.1 典型场景路由

| 用户说 | 走哪条路 |
|---|---|
| "新站 SEO 冷启动" | site-profiler → inventory → keyword-miner → content-planner |
| "关键词研究" / "挖词" | keyword-miner (先确认 inventory 已做) |
| "技术 SEO 审计" | technical-doctor |
| "写 SEO 文章" | 读 content-plan.json → **跳 weline-ops/content/blog-writer** |
| "排产/文章布局/写什么/brief" | content-planner（先确认 keyword-miner 词库已做） |
| "结构化数据 / JSON-LD / 富结果" | schema-doctor |
| "外链建设" | backlinks-doctor |
| "AI Overview 优化 / GEO / 被 ChatGPT 引用" | geo-doctor |
| "AI agent 能不能用我的站 / llms.txt / WebMCP / agentic" | agentic-doctor |
| "发了文章验收" | verifier |
| "看 SEO 回归 / 上线前后对比 / 改了有没有坏" | drift-watcher |
| "周复盘" | ops-reporter |

---

## 3. 硬约束（每条都对应踩过的坑）

1. **词库契约 v1 是唯一权威**——`keyword-miner/references/output-contract.md`；所有 keywords.json/content-plan.json 必须遵守，字段只增不删。
2. **没数据写 `null` 不是 `0`**——volume/difficulty/cpc 在无 GSC/付费源时**必须 null + Unknown**，禁止凭经验填数字。
3. **相关性硬规则**——关键词必须含种子短语，否则标 `off_topic: true` 不进排产。**真实踩过**：`hanfu` 盲扫带出 `how to make chinese dressing for salad`，不滤就被当选题。
4. **覆盖状态机**——`missing/thin/partial/covered` 只能由 verifier 机器断言驱动改写，禁止人工"觉得覆盖了"直接改。
5. **cannibalization 必查**——同簇两页抢词，要么合并要么重定向，禁止共存。
6. **审计建议必须带证据**——每个 audit 产出必须含 `evidence.label`，**Measured/Estimated/Unknown** 三级强制。
7. **audit 不写回站点**——只产出报告，改站走 `weline-deploy`。

---

## 4. 与其他领域的关系

| 领域 | 接口 |
|---|---|
| `weline-ops/content/` | content-planner 产出 `content-plan.json` → content/blog-writer 消费写作 |
| `weline-ops/social/` | keywords.json 供给"什么话题有搜索量"；social 反馈"什么内容引发共鸣" |
| `weline-ops/research/` | competitor-analysis 数据喂给 keyword-miner 做竞品 gap |
| `weline-deploy`（外部） | audit 发现的问题 → 走部署 skill 修复；本领域**不改站** |

---

## 5. 多站点支持

- 一个站点一份台账 `~/.weline-ops/sites/<domain>/`，跨项目共享
- 业务类型驱动审计路径：`b2b-manufacturer` / `dtc-ecommerce` / `saas` / `content-publisher` 四套规则模板，site-profiler 探测后写入 `profile.business_type`
- 多站点并行运营时，每个 skill 调用前必须确认目标 domain

---

## 6. 成熟度说明

| 子 skill | 状态 |
|---|---|
| keyword-miner | ✅ 完整资产（继承 seo-geo v2 词库引擎+scripts+references；+ 第五路零付费发现） |
| backlinks-doctor | ✅ 内化完成（合并 backlink-building-sop + quality-link-prospect + offsite-signal-analyzer） |
| technical-doctor / onpage-doctor / geo-doctor / verifier / programmatic / ops-reporter | ✅ 内化完成（继承原独立 skill；+ vendored 确定性脚本层 + 2026 知识校订） |
| content-planner | ✅ 2026-12 补齐（claude-seo seo-content-brief 手法 + output-contract v1 schema） |
| schema-doctor | ✅ 2026-12 补齐（claude-seo seo-schema + 退休类型表 + 电商商家字段校验） |
| drift-watcher | ✅ 2026-12 补齐（claude-seo seo-drift 17 规则 + vendored drift 脚本，Python 3.9 适配） |
| agentic-doctor | ✅ 2026-12 新增（claude-seo seo-agentic：Lighthouse X/N、AI 访问策略、llms.txt/WebMCP） |
| site-profiler / inventory | ⚠️ 骨架待填（下轮迭代实现；可用 vendored `page_checks.py` 抽样补元数据） |

> **合并溯源**：2026-12-10 合并 `AgriciDaniel/claude-seo`（github, MIT, v2.7.1, rev b209a0976b）——
> 只取其**确定性脚本 + 2026 事实层 + 三个空壳能力的知识**；**保留 OPC 自己的**证据门禁、台账契约、
> token 纪律、宿主兼容与 fail-closed 体系。claude-seo 的插件式 `/seo …` 命令编排与 20 子智能体调度
> **不采纳**（与 OPC role-tree/workflow 两棵树重复且跨宿主不可用）。
