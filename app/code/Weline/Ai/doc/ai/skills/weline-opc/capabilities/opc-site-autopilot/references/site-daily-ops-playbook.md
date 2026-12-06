# {{SITE_NAME}} · 每日站点自动运营 · 执行手册 v1

> **调度**：每天 {{TIME}} {{TZ}}（LaunchAgent `com.weline.opc.site-daily-ops.{{SLUG}}`）
> **模式**：`{{MODE}}` ｜ **站点**：`{{SITE_URL}}` ｜ **站点柜**：`{{LOCAL_PATH}}`
> **配置（机器权威）**：`{{LOCAL_PATH}}/opc/daily-ops/config.json`
> **工作流**：`~/.cursor/plugins/local/my-opc-os/skills/my-opc-os/references/workflows/site-daily-ops.yaml` ｜ **技能**：`opc-site-autopilot` + `my-opc-os`
> **技术栈**：`{{STACK}}` ｜ **发布适配器**：`{{PUBLISH_ADAPTER}}`
> **数据源**：GSC `{{GSC_RESOURCE}}` ｜ GA4 `{{GA4_HINT}}`
> **站点硬约束**：`{{CONSTRAINTS}}`
> **生成日期**：{{GENERATED_AT}} ｜ **用户授权**：「运营某个站点：每天更新 5 个博客；所有修改都需要数据支撑」

---

## 0. 本轮唯一目标（完成判据）

今天要**真的做完**下面 6 件事，不是交计划：

1. 挖出**恰好 {{DAILY_PAIN_POINTS}} 个**真实用户需求痛点（有可回查来源）；
2. 发布**{{DAILY_POSTS}} 篇**对应博客到 `{{SITE_URL}}`，逐篇公开核验；
3. 读**本站 GSC + GA4**（已登录外部 Chrome），落盘真实数据；
4. 从数据里找**可执行启发**；有 → 按证据门禁优化；无 → 明确写「本轮无启发」；
5. 做**当日运营需求复核**：需求 vs 站点现状 → 改/不改/需更多数据，每条有数据支撑；
6. 报告收口：`status.json run_complete=true` + `99_daily-ops-report.md`。

一句话判据：**今天有 {{DAILY_POSTS}} 个公开博客 URL + 可回查数据 + 有依据的结论/改动，才算完成；只有草稿或计划算未完成。**

**模式分支（先判）**：

| 条件 | 行为 | status |
|------|------|--------|
| `mode=formal` 且 `authorization.daily_blog_publish=true` | 发布 {{DAILY_POSTS}} 篇 + 有据优化/改站 | `posts_published={{DAILY_POSTS}}` |
| `mode=simulate` 或 `daily_blog_publish=false` | **只产 {{DAILY_POSTS}} 篇草稿 + {{DAILY_PAIN_POINTS}} 痛点 + 只读数据 + 提案**；禁发布、禁改站、禁 `formal-changes/` | `simulated=true`、`posts_published=0`、`phases.blog_publish="simulated"` |

simulate 也必须真搜真抓、真跑角色、真写报告；**不得**假称已发布或已改站。

---

## 1. 开场硬读（顺序固定，禁止凭记忆）

1. 本文件（站级 playbook）。
2. `~/.cursor/plugins/local/my-opc-os/skills/opc-site-autopilot/SKILL.md`
   （尤其 §4 每日跑法、§5 硬规则）。
3. `~/.cursor/plugins/local/my-opc-os/skills/my-opc-os/SKILL.md`
   + `references/supervisor-5min.md` + `site-optimize-evidence-gate.md`
   + `browser-chrome-devtools.md` + `evidence-real-web.md`。
4. `{{LOCAL_PATH}}/opc/daily-ops/config.json`（授权范围/数据源/约束）。
5. 近 7 天：`{{LOCAL_PATH}}/opc/reports/*-daily-ops.md`、上一轮 `dispatch/daily-ops-*/status.json`、
   `{{LOCAL_PATH}}/opc/metrics/`（若有 AARRR 台账）。
6. 站柜约束：`{{LOCAL_PATH}}/README.md`、`server.md`（只取与发布/数据/约束相关段落）。
7. 若栈是 Weline：`app/code/Weline/Blog/doc/ai/skills/weline-blog-article/SKILL.md`
   + `dev/ai-command/blog/新建文章.md`（**跳过 MCP**，宿主直接 Read）。

---

## 2. 幂等、目录与状态（先做，防重复）

1. `RUN_DATE=$(date +%Y-%m-%d)`；`RUN_ID=daily-ops-$(date +%Y%m%d)`；
   `DISPATCH={{LOCAL_PATH}}/opc/dispatch/$RUN_ID/`。
2. 建目录：`tickets/ evidence/ artifacts/ formal-changes/ supervise/`。
3. 若 `$DISPATCH/status.json` 已存在且 `run_complete=true`：
   - 非 `--force` → **直接结束**，输出「今日已完成，跳过」。
   - `--force` → 覆盖，但**不得重发已发布的同题博客**（先查 `posts-published.json` 与站内近 7 天）。
4. 写 `status.json` 骨架（`run_complete=false`），随阶段推进回写。
5. 幂等键：每篇博客 slug 必须唯一；同题同 slug 不重复入库。

目录与产物：

```text
$DISPATCH/
├── status.json
├── 02_invocation_trace.json
├── tickets/T-<role>.md
├── evidence/
│   ├── onsite_metrics.json      ← GSC
│   ├── ga4_metrics.json         ← GA4
│   ├── offsite_signals.json     ← 站外取证（本站不足时）
│   ├── optimize_rationale.md
│   └── evidence_gate.json
├── artifacts/
│   ├── content-inventory.json   ← 站内现有内容/入口盘点
│   ├── pain-points.json         ← 恰好 {{DAILY_PAIN_POINTS}} 个
│   ├── posts-published.json     ← {{DAILY_POSTS}} 篇（含 URL/核验）
│   └── insights.json            ← 数据启发（可并入报告）
├── decision_record.json
├── formal-changes/YYYY-MM-DD.md
└── 99_daily-ops-report.md
```

---

## 2.5 P0c/P0d/P0e 词库层（每日第一件事：先取词 → 数据分析师出数 → 再排文章）

> SEO 不再靠临场想词，也不靠「感觉」判断长尾价值。词表与文章布局统一落站点词库层：`{{LOCAL_PATH}}/opc/seo/`
> （schema：`~/.agents/skills/seo-geo/references/output-contract.md`；指标口径：`seo-geo/references/metrics-layer.md`）

**三席链（缺一环即不合格）**：

```text
P0c R6_seo   候选词    probe → inventory → suggest            → candidates.json / seeds.json
P0d R_data   真实指标  enrich（4 引擎 + Wikipedia）＋ 浏览器 Trends/SERP/GSC → metrics-ingest
                       → evidence/metrics.json（带 source + observed_at + data_coverage）
    R2_verify 抽核     抽 3 条回查来源，对不上不进打分
P0e R6_seo   排产      brief（用 demand/competition 打分）     → keywords.json / content-plan.json/.md
```

1. **先读** `{{LOCAL_PATH}}/opc/seo/content-plan.json`：
   - 存在且 `generated_at` 距今 ≤ 7 天、且 `stats.data_coverage` 不为空 → 直接用：按 `articles[].band`（`quick-win` → `growth` → `long-term`）取当日 `{{DAILY_POSTS}}` 篇；`low-demand` 一律跳过；
   - 缺失 / >7 天 / 指标断档 → 按三席链重跑。
2. **候选词**（R6_seo，技能 `seo-geo`）：
   ```bash
   SEO={{LOCAL_PATH}}/opc/seo
   python3 ~/.agents/skills/seo-geo/scripts/seoops.py probe --site {{SITE_URL}} --out $SEO
   python3 ~/.agents/skills/seo-geo/scripts/seoops.py inventory --site {{SITE_URL}} --locale <站默认locale> --fetch-titles 40 --out $SEO
   python3 ~/.agents/skills/seo-geo/scripts/seoops.py suggest --seed "<品类/产品词>" --seed "<第二个品类词>" \
     --locale <站默认locale> --questions --modifiers wholesale custom "size chart" --out $SEO
   ```
3. **真实指标**（**R_data 数据分析师**，派真子智能体；禁止凭经验给长尾打分）：
   ```bash
   # ① 免费 Python 通道：4 引擎补全 + Wikipedia 关注度（40 词约 40s，断点续跑）
   python3 ~/.agents/skills/seo-geo/scripts/seoops.py enrich --locale <站默认locale> --limit 40 --concurrency 4 --out $SEO
   # ② 浏览器通道：ego 抓 Trends（tool-ladder §4）与头部词的 SERP（§3）→ 落 evidence/metrics-browser.json
   python3 ~/.agents/skills/seo-geo/scripts/seoops.py metrics-ingest --file $SEO/evidence/metrics-browser.json --out $SEO
   # ③ 第二轮补采：给当前排名靠前的词补引擎指标，再 brief（数据驱动两轮）
   python3 ~/.agents/skills/seo-geo/scripts/seoops.py enrich --top-keywords 12 --concurrency 4 --out $SEO
   ```
   - 绝对搜索量/难度拿不到 → `null` + `Unknown`；**禁止**把 Trends 指数写成「月搜 N」；
   - 交付必须写 `data_coverage`（几个词有实测/共几个词）；无 GSC 就明写「无自有站实测数据」；
   - R2_verify 抽 3 条回查来源，对不上不进打分（`metrics.json` 的 source/observed_at 可回查）。
4. **排产**（R6_seo）：
   ```bash
   python3 ~/.agents/skills/seo-geo/scripts/seoops.py brief --market <市场> --locale <站默认locale> \
     --site {{SITE_URL}} --max-articles {{DAILY_POSTS}} --out $SEO
   ```
   - 选题必须带主查询：`blog.target_query` = `articles[].primary_keyword`，沿用 `h2_outline` / `word_band` / `internal_links`；一页一主词；
   - `priority.reason` 里能看到 demand/competition/trend 及其来源；对不上就在报告写「本轮指标缺口」。
5. **通道全断**（enrich + 浏览器都拿不到数据）→ 允许退回 §3 痛点选题，但报告必须写
   「本轮无词库/无指标，文章无主查询，SEO 效果不可判」，不得声称做了 SEO。
6. **发布后必须验收**（词有没有真的落地）：
   ```bash
   python3 ~/.agents/skills/weline-seo-verify/scripts/verify_keyword_coverage.py \
     --plan $SEO/content-plan.json --site {{SITE_URL}} --limit {{DAILY_POSTS}} \
     --keywords $SEO/keywords.json --write-back --out $DISPATCH/evidence/seo_keyword_coverage.json
   ```
   FAIL 的文章：补 title/H1/首段词位后重发重验；仍 FAIL → 在报告列 FAIL 项，**禁止**写「已优化」。

---

## 3. P1 需求挖掘（OPC 全员 · 真子智能体）

> 用宿主 `Task` 分别派 **R1_research → R3_demand → R2_verify**（一角色一真子智能体）。
> 若当前执行体没有 `Task` 能力 → 立即停，写 `blocked: no_subagent_capability`，**禁止宿主自扮角色**。

### 3.0 R2_verify：先盘点站内内容（P5 对比的唯一站内基线）

抓 `{{SITE_URL}}` 的 sitemap / 博客列表 / 导航 / 主要落地页（真实抓取，禁止凭记忆），
写 `artifacts/content-inventory.json`：

```json
{"retrieved_at": "…", "source": "sitemap|blog_list|crawl", "pages": [
  {"url": "…", "title": "…", "type": "post|page|product|category", "langs": ["zh_Hans_CN"], "last_modified": "…"}
]}
```

- `url` 必须来自真实抓取（含 sitemap 声明）；抓不到 → `coverage=missing` + 原因。
- 该文件是 §7「需求 vs 站点」对比的唯一站内基线；缺它 → P5 只能 `need_more_data`，不得拍脑袋改站。

### 3.1 R1_research：真实网页取证（先取证，后合成）

- 真搜真抓（firecrawl-search/scrape 或等价 WebSearch/WebFetch），**禁止凭记忆**：
  1. 本站受众的痛点/问题：社区（Reddit/Quora/YouTube 评论/论坛）、问答、竞品评论、行业讨论；
  2. 竞品内容缺口：SERP top 10 的标题/意图/未覆盖子问题（记录 URL + `retrieved_at`）；
  3. 关键词/需求信号：长尾词、PAA、相关搜索、GSC 可查询（若上一轮 `onsite_metrics.json` 存在可引用并标 `previous_run`）；
  4. 变现意图：哪些需求靠近转化（AARRR 阶段）。
- 产出：`evidence/offsite_signals.json`（`{retrieved_at, tool, coverage, queries:[{q,top_results:[{title,url,snippet_mode}],implication}]}`）。
- 每条数据必须有 URL + 抓取时间；抓不到就写 `unverified`，不许补脑。

### 3.2 R3_demand：合成恰好 {{DAILY_PAIN_POINTS}} 个用户痛点

产出 `artifacts/pain-points.json`，**数组长度必须 = 5**，每项 schema：

```json
{
  "id": "P1",
  "pain": "一句话用户痛点（用户语言，不是内部术语）",
  "audience": "谁会痛（人群/场景/阶段）",
  "evidence": [
    {"url": "https://…", "retrieved_at": "YYYY-MM-DDTHH:MM:SS+08:00", "quote": "原文摘录或 SERP 事实"}
  ],
  "demand_signal": {"source": "gsc|serp|community|competitor", "metric": "impressions|PAA|threads|…", "value": "…"},
  "site_gap": {"existing_urls": ["{{SITE_URL}}/…"], "why_gap": "现有页面为什么没解决/覆盖差"},
  "blog": {
    "slug": "english-kebab-case",
    "title": "可点击的标题（含主查询）",
    "target_query": "主关键词",
    "intent": "informational|commercial|transactional",
    "outline": ["H2…", "H2…"],
    "angle": "与竞品差异点"
  },
  "aar_stage": "acquisition|activation|retention|revenue|referral",
  "monetization_link": "该需求如何靠近收钱（门票/线路/商品/询盘/订阅）"
}
```

硬要求：{{DAILY_PAIN_POINTS}} 个痛点必须**互不重复**、都有来源、都能映射到一篇博客；禁止泛泛「用户需要更好内容」。

### 3.3 R2_verify：逐条核验

- 对每个痛点核对：来源 URL 真的存在且支持该断言？`retrieved_at` 是本轮？信号数字是否被夸大？
- 产出 `peer_models_verified.json`（通过项）+ `unverified_list.json`（不通过项与原因）。
- 不通过的痛点 → 退回 R3 换题；仍不足 {{DAILY_PAIN_POINTS}} 个 → 允许 `blocked` 并说明，**禁止凑数造假**。

---

## 4. P2 博客生产与发布（{{DAILY_POSTS}} 篇）

> 角色：**R7_content** 写与发；**R2_verify** 逐篇过质量门禁；OPC 只调度。

### 4.1 逐篇写作（按 `weline-blog-article` / 站点适配器）

每篇必须：

1. **先查证再下笔**：工艺/事实/价格/政策类断言必须有权威来源；落 `*-sources.md`（或 posts-published 里的 sources 数组）。
2. **结构**：导语（直接回答）→ 分节 H2/H3 → 对比/步骤/清单 → FAQ → References；`min_words={{MIN_WORDS}}` 起。
3. **去 AI 水印**：先写「本篇专业身份」，用该行判断与术语；清套话结构、清零宽/不可见字符。
4. **SEO/GEO**：title ≤60 字含主查询；meta description；H1 唯一；内链到站内相关页；结构化数据（Article/FAQPage 按站点能力）；canonical。
5. **图片纪律**（Weline 站硬）：开放许可真图 + provenance；**禁止重图**（篇内不重复、不复用别篇封面/正文图）；无合规图就不配图。
6. **语种**：默认站语言 codes 全部真译（`languages=site_defaults`）；单轮时间不足时 **zh+en 先发**，余下语种在 `posts-published.json` 标 `pending_locales`，72h 内由自持循环补齐；**禁止**声称已全语种。
7. **不重复**：与近 7 天已发博客查重（slug/标题/主查询）。

### 4.2 入库发布（按 `{{PUBLISH_ADAPTER}}`）

- **Weline**（`weline_blog`）：
  1. 读 `weline-blog-article` + `新建文章.md`（跳过 MCP）。
  2. 写幂等入库脚本：`php` 脚本 require 框架 `bootstrap.php`，用 `BlogPostAdminService` 写入、
     `BlogCategoryAdminService` 定分类；放主题 data 目录（如 `app/design/Weline/<theme>/data/seed-daily-<yyyyMMdd>.php`，
     主题名以站柜 `关系.md` 为准，禁止猜）。
  3. 执行 `php <seed 脚本>`；输出入库结果（post_id/slug）。
  4. 默认站语种补齐：按既有 `upsert-blog-locale-packs.php` 路径处理；**禁起 Ollama**。
  5. 若改了主题/入口 → 清主题运行缓存 + `server:reload`（按站柜）；博客发布本身不要求改主题。
  6. 验证：打开 `{{SITE_URL}}/blog/<slug>`（无缓存）→ 200、标题/正文/语言可见、canonical 正确。
- **WordPress**：REST（application password 只从 `{{LOCAL_PATH}}/credentials/` 读）或已登录后台；只发文章，不动插件/主题代码。
- **custom**：按站柜发布手册；没有手册 → 写 `blocked: publish_adapter_missing`，只产草稿。

### 4.3 落盘

`artifacts/posts-published.json`：

```json
[
  {
    "pain_point_id": "P1",
    "slug": "…",
    "url": "{{SITE_URL}}/blog/…",
    "title": "…",
    "langs": ["zh_Hans_CN", "en_US"],
    "pending_locales": [],
    "word_count": 1200,
    "sources": ["https://…"],
    "published_at": "…",
    "verified": {"status": 200, "visible": true, "checked_at": "…", "method": "browser_no_cache"}
  }
]
```

- 数量必须 = {{DAILY_POSTS}}（或显式 blocked 原因）；未核验的不能算已发布。
- **simulate / 无发布授权**：{{DAILY_POSTS}} 篇落 `artifacts/posts-draft.json`（含 slug/title/正文路径/来源表），
  `posts_published=[]`，不得写 public URL 或「已发布」。
- 发布失败**不停其余篇**；逐篇记原因。

---

## 5. P3 数据检查（GSC / GA4 · 浏览器只读）

> 角色：**R2_verify** 取数（浏览器），**R6_seo** 出洞察。只读，不点「请求编入索引」等可变按钮。

### 5.1 浏览器协议（硬）

1. 读 `~/.cursor/chrome-devtools-grant.json`：有效 → **只复用** MCP `user-chrome-devtools`；
   无效/失效 → 只调 MCP 启动器 `chrome-devtools`（禁 `puppeteer.connect` / 直连 `9222` / 再 `--autoConnect`）。
2. `list_pages` → 找/开 GSC、GA4 → `select_page(bringToFront=false)`。
3. 核验登录身份与资源是否就是 `{{SITE_URL}}`；不符 → 停，记 `blocked: identity_mismatch`。
4. 不读 Cookie、不切账号、不 osascript activate、不抢用户标签。
5. 屏幕证据落 `artifacts/`；数字落 evidence JSON 并带 `source_urls`。

### 5.2 GSC 取数

窗口：**昨日/最近完整日** + **近 7 天 vs 前 7 天** + **近 28 天基线**（GSC 延迟 `gsc_lag_days`，未出数标注，不当 0）。
维度：总量（clicks/impressions/CTR/position）、Top queries、Top pages、国家/设备、索引覆盖（Indexing 页只读结论）。
落盘 `evidence/onsite_metrics.json`：

```json
{
  "retrieved_at": "…", "site": "{{SITE_URL}}", "property": "{{GSC_RESOURCE}}",
  "channel": "user-chrome-devtools", "coverage": "ok|partial|missing",
  "period": {"label": "7d_vs_prev_7d", "range": "2026-10-14..2026-10-20", "gsc_lag_days": 3},
  "totals": {"clicks": 0, "impressions": 0, "ctr_percent": 0, "avg_position": 0},
  "deltas": {"clicks_pct": null, "impressions_pct": null, "ctr_pp": null, "position": null},
  "top_queries": [{"query": "…", "clicks": 0, "impressions": 0, "ctr_percent": 0, "position": 0}],
  "top_pages": [{"url": "…", "clicks": 0, "impressions": 0, "ctr_percent": 0, "position": 0}],
  "notes": ["…"], "source_urls": ["https://search.google.com/search-console/…"]
}
```

### 5.3 GA4 取数

窗口同 GSC；核心：活跃用户、会话、互动率/时长、转化（站点已配置的 key events）、落地页、来源渠道。
落盘 `evidence/ga4_metrics.json`（同风格：`coverage`/`period`/`totals`/`deltas`/`top_landing_pages`/`channels`/`source_urls`）。
**禁止**用模型记忆补数字；两边都取不到 → `coverage=missing` + 原因。

### 5.4 洞察（R6_seo）

从数据里只挑**可执行**的：

- 高曝光低 CTR 页（title/meta 问题）；
- 排名 5–15 的「差一点」查询（内容补强/内链）；
- 近 7 天掉量的页（内容衰减/技术问题）；
- 高跳出/低转化的落地页（意图不匹配/CTA）；
- GA4 转化路径断点。

产出 `artifacts/insights.json`：`[{insight, evidence_ref, affected_url, expected_metric, action, risk, priority}]`。
**无 insight → 写空数组 + 「本轮无启发」**，不要为改而改。

---

## 6. P4 有数据启发才优化（证据门禁）

### 6.1 拟案（R6_seo / R5_site）

写 `evidence/optimize_rationale.md`：**改什么 → 哪条数据支撑（文件+字段/行）→ 预期指标 → 风险 → 回滚**。
只允许**内容级**低风险动作：title/meta/H1/内链/FAQ/alt/摘要/图片补全。
主题结构、模板、路由、业务码 → 不在本阶段动，转 §7 的 `R_obc_pm`。

### 6.2 取证（先本站，后站外）

- 本站数据（`onsite_metrics.json` / `ga4_metrics.json` / AARRR 台账）优先；
- 不足 → 站外真搜真抓（`offsite_signals.json`，URL + `retrieved_at`）；
- 仍不足 → `need_more_data`，**禁止**改站。

### 6.3 门禁（R_supervisor 签发）

`evidence/evidence_gate.json`：

```json
{
  "verdict": "pass|fail",
  "checked_at": "…",
  "supervisor_role": "R_supervisor",
  "supervisor_subagent_id": "…",
  "onsite": {"status": "ok|partial|missing", "paths": []},
  "offsite": {"status": "ok|missing", "paths": []},
  "allowed_actions": ["seo_title_meta_fix", "faq_copy"],
  "blocked_actions": ["theme_redesign", "production_deploy_without_decision", "fabricate_metrics"],
  "reason": "一句话：哪条数据支撑哪类动作"
}
```

- **签 pass 的前置（缺一不可）**：`artifacts/insights.json` 非空 + `evidence/optimize_rationale.md` 存在 + 每条动作有数据引用路径。
- **无 insight** → 跳过 P4：写「本轮无启发」、**不签 gate、不改站**；禁止为改而改。
- `verdict=pass` → 只执行 `allowed_actions`；逐项执行后写 `formal-changes/YYYY-MM-DD.md`（改前/改后/证据/验证）。
- `verdict=fail` → 只做取证或写提案；**禁止**改站。
- 执行前校验 `reason` 引用的 insights 条目与 rationale 段落真实存在；执行后**公开复验**（页面无缓存可见变化）才算完成。

---

## 7. P5 当日运营需求复核（需求 vs 站点 → 改站评估）

> 角色：**R3_demand** 复核 + **R_decision** 裁决；执行按裁决与门禁。

1. 用今天的 {{DAILY_PAIN_POINTS}} 个痛点 + GSC 查询词 + GA4 落地页，对照站内 `artifacts/content-inventory.json`
   （现有页面/文章/入口/内链/导航），找**结构性缺口**：该有的页没有、该合并的重复、该改的意图错位、该加的入口。
2. 每个候选改动写一条 proposal：
   ```json
   {"id":"C1","change":"…","type":"content|structure|theme|code","evidence_refs":["evidence/onsite_metrics.json#top_pages[0]","artifacts/pain-points.json#P2"],"expected_metric":"…","risk":"low|med|high","reversible":true,"owner":"OPC|R_obc_pm"}
   ```
3. **R_decision** 逐条裁决（`decision_record.json`）：`approve|approve_with_conditions|need_more_data|reject`，
   必须写明依据；无数据支撑 → 不许 approve。
4. 执行边界（硬）：
   - `content`（title/meta/H1/内链/FAQ/alt/摘要）且 gate=pass → OPC 直接执行并复验；
   - `structure/theme`（模板/主题结构/导航/路由部件）→ **一律** `R_obc_pm` 出工程需求包；OPC 不直接改；
   - `code`（`app/code/**`）→ **一律** `R_obc_pm`，OPC 不写。
   - simulate / 无发布授权 → 一律只写提案，不执行任何改动。
5. 结论写进报告「改站评估」：改了什么 / 为什么数据支持 / 没改的为什么。

---

## 8. P6 监督、交接与收口

1. **5min 监督**：runner 已挂 `T-daily-ops.watch.json`（`supervise=true`）。
   每拍先 `OWN_SUPERVISE`（R_supervisor）→ 再看 gate → 再推进；跨小时的任务由自持循环继续。
2. `02_invocation_trace.json`：每个角色一条 `{role, subagent_id, ticket_path, output_paths}`；
   缺 `subagent_id` 本轮作废（重派）。
3. `99_daily-ops-report.md` 固定结构：
   **§Money（置顶）→ §Metrics(AARRR) → §需求 {{DAILY_PAIN_POINTS}} 痛点 → §今日发布/草稿 {{DAILY_POSTS}} 篇（URL 或草稿路径）→ §GSC/GA4 →
   §优化与证据 → §改站评估 → §Tech adjustment（无 / 需 R_obc_pm）→ §Dataflow → §Blocked**。
   - Money：今天做的事离收钱近了多少；没有收入就写 `n/a`，不许编。
   - Metrics：AARRR 每项实测或 `n/a`；口径与窗口写清。
   - Tech adjustment：无则写「技术调整：无」；需要则列 `R_obc_pm` 交接项。
4. 报告副本：`{{LOCAL_PATH}}/opc/reports/YYYY-MM-DD-daily-ops.md`。
5. `status.json` 更新 `run_complete=true` + 各阶段状态 + 数量 + gate + 报告路径。
6. 任务单进入 `awaiting_obc`；OBC（R_obc_pm）核对证据后 `obc_accept=pass` 才 `closed`；
   不通过 → 打回 `open` 并写原因。
7. 对用户只报结果：**{{DAILY_POSTS}} 篇链接（或草稿路径）+ 数据结论 + 改了什么/为什么 + 明天要什么 + 阻塞项**。

---

## 9. 硬规则（违反 = 本轮作废）

1. 一角色一真子智能体；`subagent_id` 缺失即作废；宿主禁自扮角色。
2. 禁造数：数据要么真实取回（带 `retrieved_at`/`source_urls`），要么 `n/a`/`blocked`/`unverified`。
3. 改站必须有 `evidence_gate.verdict=pass`；本站不足先站外取证；仍不足 `need_more_data`。
4. 发布必须逐篇公开核验；未核验不得写「已发布」。
5. 浏览器只走已登录外部 Chrome MCP；复用不新连；不抢焦点；不读 Cookie。
6. 外部社媒/邮件/付费/注册永不自动。
7. 不写 `app/code/**`；需改交 `R_obc_pm`。
8. 幂等 + 单飞；同日不重复发。
9. 站柜约束优先；冲突取更严格者。
10. 只对用户报结果，过程问题自愈。
11. **simulate/无发布授权 = 只草稿+提案**：禁发布、禁改站、禁 `formal-changes/`；`simulated=true`、`posts_published=0`。
12. **主题结构/模板/路由/代码一律 R_obc_pm**；OPC 只做内容级（且须 gate pass）。

---

## 10. 失败与降级

| 现象 | 处理 |
|------|------|
| Chrome 未运行 / 未登录 / 身份不符 | P3 标 `blocked`；P4 改站评估改走站外证据；报告写清 |
| GSC/GA4 资源不存在 | `coverage=missing` + `source_urls=[]`；不造数 |
| 发布失败 | 该篇 `blocked` + 原因；其余继续；`run_complete` 标 `partial` |
| Task 子智能体不可用 | `blocked: no_subagent_capability`，停止，禁自扮 |
| 缺 core 技能 | 读 `missing_dependencies.json`，对应票 `blocked` |
| agent 鉴权失败 | 提示 `cursor-agent login` 或写 `~/OPC/secrets/cursor-api-key` |

---

## 11. 与其他任务的关系

- 本任务 = **每日闭环**；周运营（`weekly-ops`）/ 产品分析（`product-analysis`）/ 跑通（`project-run-through`）另行触发，互不替代。
- 站柜已有专项 playbook（如汉服 `daily-social-publish.md`）继续独立跑，不与本任务合并。
- OBC→工程交接走 `workflows/obc-eng-handoff.yaml`（`R_obc_pm`）。
