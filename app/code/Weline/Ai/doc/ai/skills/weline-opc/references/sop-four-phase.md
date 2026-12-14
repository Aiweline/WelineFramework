# weline-opc · 四阶段强制工作流 SOP（Plan → Execute → Monitor&Sync → Optimize）

> **地位**：本文是 weline-opc 站点运营（尤其 SEO 内容获客型站点）的**标准作业程序骨架**。
> 任何「运营 X 站」类目标，在 `methodology.md` 五段式（探查→研究→判决→执行→验收）与
> money-model 选定的前提下，**执行段必须按本四阶段强制闭环运转**。
> 与既有体系的关系：methodology 五段式 = 元流程（任何需求）；本四阶段 = 执行段内部的运营微循环。
> `workflows/site-daily-ops.yaml` 是本 SOP 的每日实例化；本文是合同，YAML 是实现，冲突以本文为准并修 YAML。
>
> 版本：v2 · 2026-12-04 · v1 依据：用户指令「趋势洞察/站长平台矩阵/流量归因/产研协同纳入标准 SOP」；
> v2 依据：用户指令「社媒群组找真实需求关键词对比站内词库云，找不到就写文章；写文章要找素材找统计数据；综合数据做运营不是简单写文章；关键词布局要够足」——
> 新增 Plan P1a/P1b（社媒开采+词云对比）与 Execute E0（素材取证前置）+ E1 布局饱和合同，细则合同 `references/social-demand-mining.md`。

---

## 0. 总览：四阶段状态机

```
┌─────────┐   keywords+plan.yaml    ┌──────────┐  published+push receipts  ┌──────────────┐
│  PLAN   │ ───────────────────────→│ EXECUTE  │ ─────────────────────────→│ MONITOR&SYNC │
│ 趋势前置 │                        │ 生产发布  │                           │ 站长矩阵巡检  │
│ 校验+排产│                        │ +主动推送 │                           │ +产研需求单   │
└─────────┘                        └──────────┘                           └──────┬───────┘
     ↑                                                                             │ tech-tickets → 技术台账
     │                                                                             │ opportunities.json
     │                                                                             ↓
│ 词库再平衡 │←────────────────────────────────────────────────────────────│  OPTIMIZE   │
│  (下轮输入)│   keep/scale/fix/kill 回流                                   │ 归因→动作    │
└─────────┘                                                                 └──────────────┘
```

**四阶段全强制**：任何一日运营 run 缺任一阶段的产出物即 `run_incomplete`；
Monitor&Sync 与 Optimize 无数据时写 `blocked`/`none` 明因，**禁止省略节点**。

**阶段产物索引进出口**（每 run 落 `{run_dir}/artifacts/`，跨 run 台账落 `{local_path}/opc/seo/` 或 `opc/tech/`）：

| 阶段 | 核心产物 | 台账/长期文件 |
|---|---|---|
| Plan | `artifacts/trend-check.json` `artifacts/plan-gate.json` `artifacts/social-demand-keywords.json` `artifacts/gap-keywords.json` | `opc/seo/content-plan.json` `opc/seo/keywords.json` |
| Execute | `artifacts/posts-published.json` `artifacts/index-push.json` | `opc/seo/published-ledger.jsonl` |
| Monitor&Sync | `artifacts/webmaster-matrix.json` `artifacts/tech-tickets.json` | `opc/tech/ledger.json`（技术项目台账） |
| Optimize | `artifacts/opportunities.json` `artifacts/optimize-actions.json` | `opc/seo/optimization-log.jsonl` |

---

## 1. Trigger 触发条件

| 触发源 | 条件 | 进入方式 |
|---|---|---|
| 定时（主） | 站点 `opc/daily-ops/config.json` 启用且 launchd/cron 到点（默认每日 09:00） | 完整四阶段全跑 |
| 用户口令 | 「运营 X 站」「每日运营」「跑 SEO 闭环」 | 完整四阶段全跑 |
| 用户口令（单阶段） | 「查收录/站长平台」「分析流量」「优化这个词」「这周趋势怎么样」 | 允许单阶段进入，但**入口阶段之前阶段的数据必须读台账**（不许空跑） |
| 事件 | 收录异常告警/GSC 异常波动/技术票闭环回流 | 单点进入 Monitor&Sync 或 Optimize |

**触发前置闸（硬）**：methodology 开工三读 + money-model.yaml 存在。无 money-model 的站**先选套路**再进 Plan，禁止直接挖词。

---

## 2. 输入参数（run 级）

```yaml
run_input:
  site: <domain>                 # 必填，对应 ~/OPC/sites/registry.md 条目
  mode: simulate|formal          # 默认 simulate；发布/推送/改站须 formal + decision_gate
  date: <yyyy-mm-dd>             # 默认当日；补跑可指定
  phases: [plan, execute, monitor, optimize]   # 默认全量；单阶段进入须给出 reason
  force: false                   # true 时无视幂等 skip
  budget:
    posts_per_day: 5             # 由 config.authorization.daily_blog_publish 控制 formal 发布权
    ego_sessions_max: 2          # 浏览器通道并发上限（防 WLS/平台风控）
  data_windows:
    trends: 90d                  # 趋势校验回望窗口
    gsc: 28d                     # GSC 归因基线
    ga4: 28d                     # GA4 行为基线
```

**参数纪律**：用户未明示的参数**必须问或按 config 默认值**，禁止临时发明。`mode=formal` 且 `daily_blog_publish=false` → Execute 只产草稿。

---

## 3. 阶段一：PLAN（趋势前置校验 + 挖词 + 防内部竞争）

> 目标：进入写作的每一个词都过「值得写+没人抢+时机对」三闸。

### 3.1 分步执行逻辑

| 步 | 动作 | 角色/能力 | 产物 |
|---|---|---|---|
| P1 | **候选词池（五路来源）**：读取/重建 `opc/seo/candidates.json`（新鲜度 ≤7 天直读，否则 probe→inventory→suggest 重建）。五路：①autocomplete 扩词 ②SERP related/PAA ③GSC 夹层词 ④**社媒需求词**（P1a，2026-12-04 起强制）⑤零付费站内候选发现（vendored `keyword_discover.py`，只产候选不产搜量） | R6_seo / keyword-miner | candidates.json |
| P1a | **社媒需求词开采（强制 · 合同 `references/social-demand-mining.md` §1）**：R3_demand 从 Reddit 子版块/FB 公开群组/YouTube 评论/Quora 开采 ≥50 个真实需求词，每条五证齐全（keyword+source_url+逐字 quote+intent_type+persona）；负面信号词（scam/never arrived/customs seized 等）是痛点金矿 | R3_demand | `artifacts/social-demand-keywords.json` |
| P1b | **词库云对比（强制 · 合同 §2）**：社媒词 × 三层站内资产（L1 词库层 keywords.json / L2 内容云层已发布主词 / L3 排产层 content-plan）→ gap 判定（`missing`→新写 / `partial`→补全或新写裁决）；gap_score 排序（heat×0.35+intent×0.35+trend+gap_type），其余进 content-plan 排队（origin=social_gap）；**反凑数闸**：全线 <2 或全撞内部竞争 → 转更新老文模式 | R6_seo | `artifacts/gap-keywords.json` |
| P2 | **趋势前置校验（强制）**：对每个候选主词跑趋势体检——Google Trends（90d 斜率）、百度指数/微信指数（仅作国内参考不进境外打分）、TikTok/社媒热榜（品类相关时）+ **autocomplete 快照对比发现新词**（与上一期 autocomplete 快照 diff，新出现的建议词=需求演化信号，落 `new_words`）。输出三分法：`rising`（飙升，斜率显著为正且近 14d 加速）/ `evergreen`（常青，波动在基线 ±30% 内）/ `declining`（衰退，连续 30d 下行）；社媒词无 Trends 数据时 trend=unknown 不加分不淘汰 | R_data / keyword-miner + ego 或 API | `artifacts/trend-check.json` + autocomplete 原始快照落盘 |
| P3 | **时机打分**：`rising × 1.5 / evergreen × 1.0 / declining × 0.4` 计入 demand 合成；`declining` 词仅在「变现价值 high 且衰退 <6 个月」时可留，须标注 | R6_seo | 更新 keywords.json |
| P4 | **防内部竞争校验（强制）**：①对照 `published-ledger.jsonl` 与 `content-plan.json`，同 cluster 已有一页 → 禁止再排同主词（一页一主词）；②次词撞车 → 合并为一篇或换词；③站内搜索 `site:` 实测确认无主 URL 已占位 | R6_seo / inventory | `artifacts/plan-gate.json` |
| P5 | **排产**：按 value×trend_score 降序取当日 `posts_per_day` 篇目，写回 `content-plan.json`（状态 queued→scheduled） | R6_seo | content-plan.json |

### 3.2 异常处理

| 异常 | 处置 |
|---|---|
| Trends 通道 blocked（429/验证码） | 该词 `trend=unknown`，**不加分也不淘汰**；evidence 标 `trend_status=blocked+reason`；连续全 blocked → 整阶段降级但不停止（趋势校验是加分项不是否决项） |
| 候选池为空/全部 low-demand | 进 `need_more_data`：回 R_domain_explore 或挖词换种子；**禁止凑数排产** |
| 全部候选撞内部竞争 | 当天排产降为「更新老文」模式（进 Optimize 的内容补全通道），不强行发新文 |

### 3.3 输出模板：`artifacts/plan-gate.json`

```json
{
  "run_id": "daily-ops-20261203",
  "checked_words": 42,
  "verdicts": [
    {"keyword": "wholesale hanfu clothing", "trend": "rising", "trend_evidence": "gtrends 90d +41%",
     "competition_internal": "none", "decision": "scheduled", "score": 8.2},
    {"keyword": "hanfu price in china", "trend": "declining", "trend_evidence": "gtrends 90d -18%",
     "competition_internal": "none", "decision": "scheduled_with_note", "score": 5.1,
     "note": "衰退但变现价值高，保留观察"},
    {"keyword": "hanfu vs qipao", "trend": "evergreen",
     "competition_internal": "CONFLICT: hanfu-vs-qipao-vs-cheongsam (post 1850)",
     "decision": "rejected_cannibalization"}
  ],
  "data_coverage": {"trend_checked": 38, "trend_blocked": 4},
  "gate": "pass"
}
```

---

## 4. 阶段二：EXECUTE（高信息密度内容 + Schema + 发布 + 主动推送）

### 4.1 分步执行逻辑

| 步 | 动作 | 关键硬规则 |
|---|---|---|
| E0 | **素材取证（强制前置 · 合同 `references/social-demand-mining.md` §3）**：写作前每篇先产 `artifacts/evidence-pack-<slug>.json`——四类取证至少凑齐三类：C1 统计数据（行业规模/关税/法规，官方源优先）、C2 事实规格数据、C3 用户原话（A 段社媒 quote 复用）、C4 同行竞对实践；每条带 source_url+retrieved_at+原文摘录；claims 按 L1-L4 分级，正文禁用 L4；**无 evidence pack 不开写** | R1_research + R2_verify 抽核 |
| E1 | **写作**：按 content-plan 选题产出成品（双语站点双语）；**关键词布局饱和合同（合同 §4）**：title 主词前置 / H1 唯一 / 首段 answer-first 主词前置 / H2×4-7 每个覆盖一个次词 / 正文 8-15 次词簇自然分布（密度 0.5-1.5%，超 2% stuffing 返工）/ FAQ 3-5 条直接用社媒原话改写疑问句 / 同簇 gap 词 ≥60% 在文内有承接 / title-H1-FAQ 优先用社区原话句式 | 高信息密度合同：answer-first 导语 ≤80 词、结构化表格/清单 ≥1、FAQ 3-5 条、事实断言全部带本轮检索来源（sources.md + evidence-pack）、proof-kb 事实卡对齐、去 AI 水印、EN≥900 词/ZH≥1500 字（或按站配置） |
| E2 | **Schema 注入（强制项检查）**：Article + FAQPage + BreadcrumbList 至少齐；商品关联页加 Product/Offer 引用 | 缺失 → 不阻塞发布但**自动生成技术票**（见 Monitor&Sync T3），模板级缺失必须工程修 |
| E3 | **QA 门禁**：零宽字符/AI 套话/内链白名单/来源数/word count | 任一 fail → 返工，禁带病发布 |
| E4 | **发布**（formal 授权内）：幂等 ingest + 封面 + loopback 核验 200/标题/canonical 自指 | 生产操作纪律：loopback 探针、禁高频 curl、备份先行、框架命令走 weline 用户 |
| E5 | **主动推送（新增·强制）**：发布后 30 分钟内完成——① IndexNow（Bing/Yandex 一key多投）批量提交新 URL；② Google：GSC API `urlInspection` 或 sitemap ping（sitemap 须先刷新）；③ 百度站长：主动推送 API（有国内站才走）；④ 回执落盘 | 无凭证的平台写 `push_status=no_credentials` 并进 §User actions；**禁止假装已推送** |

### 4.2 输出模板：`artifacts/index-push.json`

```json
{
  "run_id": "daily-ops-20261203",
  "urls": ["https://example.com/blog/foo-en"],
  "channels": {
    "indexnow": {"status": "submitted", "count": 10, "receipt": "200", "at": "2026-12-03T10:00Z"},
    "google_sitemap": {"status": "refreshed", "active_locs": 6060},
    "google_inspection": {"status": "no_credentials"},
    "baidu": {"status": "not_applicable", "reason": "境外站无百度站长资产"}
  }
}
```

---

## 5. 阶段三：MONITOR & SYNC（站长平台矩阵巡检 + 产研协同）

> 本阶段是**本次升级核心**：把「收录健康」和「技术修复闭环」变成每日肌肉记忆，而不是出了事才查。

### 5.1 站长矩阵巡检（M1-M4）

| 步 | 动作 | 平台覆盖 |
|---|---|---|
| M1 | **资产盘点**：读 `config.json#webmaster_properties`——GSC/Bing/Yandex/百度各自是否已验证、凭证通道（ego 登录态/API key）。未注册的平台 → §User actions 申请项，不阻塞其余 | 四平台矩阵 |
| M2 | **Sitemap/Robots 巡检**：各平台 sitemap 提交状态、抓取错误数、robots.txt 实测（`curl loopback /robots.txt` + 平台后台报告对照）；sitemap locs 数 vs 站点实际页面数比值 | 异常即进分类 |
| M3 | **收录异常分类（强制五分法）**：对 GSC 覆盖率报告+抽样 URL inspection，把未收录/异常 URL 归入——①`crawled_not_indexed`（已抓取未索引：内容质量/价值信号问题 → **运营侧**，进 Optimize）；②`discovered_not_indexed`（发现未抓取：抓取预算/内链/站点权重问题 → 内链加强+推送）；③`duplicate`（重复/canonical 错乱 → **技术侧**）；④`redirect_error`/`404`（链接腐烂 → **技术侧**或运营修内链）；⑤`blocked_by_robots`/`noindex`（指令错误 → **技术侧**） | 每类计数+URL 样本 ≤10 |
| M4 | **渲染与性能抽查**：抽取 3-5 个核心页（首页+最新发布+转化页）实测 TTFB、渲染阻塞资源、canonical 正确性、移动端可用性；超阈（TTFB>1.5s / canonical 非自指 / 阻塞 >3 资源）→ 技术票 | loopback+公开 double-check |

### 5.2 产研协同反馈（T1-T4 · 技术修复需求单闭环）

| 步 | 动作 |
|---|---|
| T1 | **需求单生成**：M3/M4 的技术侧异常 + E2 的 schema 模板缺失 + 日常发现的框架缺陷 → 汇总为结构化《技术修复需求单》`artifacts/tech-tickets.json` |
| T2 | **去重合并**：对照 `opc/tech/ledger.json` 已有 open 票，同根因合并（追加证据），不重复开票 |
| T3 | **交接**：ticket 写入 `opc/formal-changes/R_obc_pm_handoff-<run>.json`（格式遵既有 handoff 合同：severity/observed/not_verified/asked/repro），同步状态进 `opc/tech/ledger.json`（status=submitted） |
| T4 | **闭环跟踪**：每轮 Monitor 先**回检** ledger 中 submitted/in_progress 票——生产实测验证已修复票 → status=verified_closed（附复验证据）；超 14 天未动 → escalation 标记进日报 §User actions；修复验证失败的票 reopen 并回写证据 |

### 5.3 输出模板

`artifacts/webmaster-matrix.json`：
```json
{
  "run_id": "daily-ops-20261203",
  "platforms": {
    "gsc": {"verified": true, "channel": "ego", "sitemap": {"submitted": "yes", "locs": 6060, "errors": 0}},
    "bing": {"verified": false, "action_needed": "register_and_verify"},
    "yandex": {"verified": false, "action_needed": "register_and_verify"},
    "baidu": {"verified": false, "action_needed": "not_applicable_overseas"}
  },
  "index_anomalies": {
    "crawled_not_indexed": {"count": 12, "samples": ["url1"], "owner": "operations"},
    "discovered_not_indexed": {"count": 30, "samples": ["url2"], "owner": "operations"},
    "duplicate": {"count": 3, "samples": ["url3"], "owner": "tech"},
    "redirect_or_404": {"count": 0, "samples": [], "owner": "tech"},
    "blocked_directive": {"count": 0, "samples": [], "owner": "tech"}
  },
  "render_probe": {"ttfb_p50_ms": 800, "canonical_errors": 8, "samples": ["zh_CN blog locale regression → ENG-LOCALE-1"]}
}
```

`opc/tech/ledger.json`（长期台账）条目：
```json
{
  "ticket_id": "ENG-LOCALE-1",
  "title": "zh_CN 博客详情页渲染回退 en_US",
  "severity": "high",
  "status": "submitted",
  "opened_run": "hanfu-cb100-20261203",
  "handoff_file": "opc/formal-changes/R_obc_pm_handoff-hanfu-cb100-20261203-locale.json",
  "evidence_runs": ["hanfu-cb100-20261203"],
  "recheck_after": "2026-12-10",
  "closed_evidence": null
}
```

### 5.4 异常处理

| 异常 | 处置 |
|---|---|
| GSC 通道 blocked | 降级链：Bing Webmaster → 站内日志/access log → Cloudflare Analytics；全 blocked 计 `data_degraded` 天数，连续 3 天 stop-the-line（沿用既有纪律） |
| 技术票闭环验证时生产不可达 | 不当场判 fail：标 `recheck_pending`，隔日复检；连续 3 次不可达升级给用户 |
| 异常量超大（如 404 数百条） | 样本归档全量落 CSV，报告只写计数+TOP10+根因聚类，**禁止报告灌水** |

---

## 6. 阶段四：OPTIMIZE（流量归因 → 动作）

### 6.1 归因三分通道（O1-O3）

| 通道 | 判据（GSC/GA4 实测，窗口 28d） | 动作 |
|---|---|---|
| **O1 高曝光低 CTR** | impressions ≥ 500/28d 且 CTR < 同位置基准（位次 1-3: <3%；4-10: <1.5%） | TDK 改写（title 前置主词+数字/钩子等 CTR 元件）；改动登记 `optimization-log.jsonl` 做**时间序列 A/B**（28d 后对照 CTR，禁止同页 14d 内二次改写） |
| **O2 4-15 位潜力词** | 词 average position 4-15 且 impressions 增长 | 三选一组合：①内链加权（从 ≥3 个相关页加锚文本链入）；②内容补全（对照 TOP3 SERP 补缺章节/表格/FAQ）；③外链机会清单（进 backlog，不自动执行） |
| **O3 有流量无转化** | GA4 pageviews 达标但 bounce >75% 或 engagement <30s 或零转化事件 | 首屏+CTA 优化：answer-first 是否成立、捕获锚点（询盘/订阅/批发 CTA）是否首屏可见、内容-意图错配修正； evidence_gate pass 后才动手（既有纪律不变） |

### 6.2 执行纪律

1. **所有动作先过 evidence_gate**（`site-optimize-evidence-gate.md`）——无 gate pass 禁止改站，这与既有硬规则完全一致。
2. **只允许内容级改动**（title/meta/H1/内链/FAQ/alt/summary/CTA 文案）；模板/代码/结构 → 转 Monitor&Sync T1 技术票。
3. **每个动作落 `opc/seo/optimization-log.jsonl`**：`{date, url, action_type, before, after, evidence_ref, review_after}`；28d 后 Monitor 阶段回检效果，无效动作写复盘（负反馈也是资产）。
4. **回流 Plan**：O2 内容补全发现的衍生词、O1 改写验证有效的 title 模式 → 写入词库与写作规范经验，下轮 Plan 继承。

### 6.3 输出模板：`artifacts/opportunities.json`

```json
{
  "run_id": "daily-ops-20261203",
  "window": "28d",
  "high_impressions_low_ctr": [
    {"url": "/blog/foo-en", "impressions": 1200, "ctr": 0.008, "position": 5.2,
     "action": "tdk_rewrite", "status": "executed", "review_after": "2026-12-31"}
  ],
  "striking_distance": [
    {"keyword": "hanfu shipping cost", "position": 7.1, "url": "/blog/hanfu-shipping-cost-en",
     "action": "internal_links+content_gap", "status": "executed"}
  ],
  "traffic_no_conversion": [
    {"url": "/blog/bar-en", "pageviews": 300, "bounce": 0.81,
     "action": "cta_first_screen", "status": "gate_pending"}
  ],
  "no_opportunity": false
}
```

`none` 纪律：三通道全空 → 写 `"no_opportunity": true` 并**禁止为改而改**（沿用 insights empty_result_allowed 纪律）。

---

## 7. 跨阶段硬规则汇总（与既有体系的对齐声明）

1. **禁造数**（evidence-real-web.md）全程适用：趋势/收录/流量数字必须带 source+retrieved_at；通道挂了写 blocked 不写估值（唯一例外：词库 competition 估计值必须显式标注 estimated）。
2. **fail-closed**：core 能力缺失 → 对应票 blocked，禁宿主假扮（skills-compatibility.json）。
3. **one_role_one_subagent**：四阶段角色派单纪律不变；阶段产物 trace 须含 subagent_id。
4. **决策闸门**：Execute 发布、Optimize 改站属 formal 动作，须 decision_record 或预授权（如每日博客发布授权）覆盖；外发/付费永不自动。
5. **stop-the-line**：数据源连续 3 天全 blocked → 暂停发布，只做结构选题+UGC。
6. **技术分界**：OPC 不动 `app/code`；一切代码/模板/框架修复走 R_obc_pm，经 Monitor&Sync T3 交接。
7. **报告合同**：日报在既有 sections 基础上**必须新增**——`§Webmaster_matrix`（四平台状态+收录异常五分类计数）、`§Tech_tickets`（新开/闭环/逾期三列表）、`§Optimize_actions`（执行了啥+待回检清单）；§Money 置顶不变。
8. **幂等**：每阶段先读 status.json；重跑跳过已完成步（force=true 除外）。

---

## 8. 异常处理总表（跨阶段）

| 级别 | 场景 | 处置 |
|---|---|---|
| L1 自恢复 | 单平台通道 429/超时 | 隔 ≥5min 重试一次；仍败 → blocked 明因，阶段其余继续 |
| L2 降级 | 核心数据源不可用 | 按降级链走替代源并标 `degraded_*`；报告明示 |
| L3 停线 | 连续 3 天全数据 blocked / 发布链路全坏 | stop-the-line，如实报告用户，只做只读类工作 |
| L4 升级 | 技术票逾期 14 天 / 需用户凭证或决策 / 大流量异常下跌 >50% | §User actions + 对话显式提示，不静默 |

---

## 9. 落地映射（本文 → 既有文件）

| SOP 元素 | 落点 |
|---|---|
| Plan P2/P3 趋势前置校验 | `workflows/site-daily-ops.yaml` SD_P0D_METRICS 内增 trend-check 子步（或 keyword-miner 能力内 enrichment） |
| Plan P4 防内部竞争 | content-plan.json 生成逻辑既有，本 SOP 固化为 gate 产物 plan-gate.json |
| Execute E5 主动推送 | daily-ops P2 publish 后新增 `index-push` 节点；凭证登记 config.json#webmaster_properties |
| Monitor M1-M4 | daily-ops P3 扩展：GSC 之外加 Bing/Yandex/百度资产盘点 + 收录异常五分类（artifacts/webmaster-matrix.json） |
| Sync T1-T4 | 新建 `opc/tech/ledger.json` 台账契约；handoff 格式沿用 formal-changes 既有合同 |
| Optimize O1-O3 | daily-ops P4 insights/rationale 细分三通道判据与动作模板 |
| 报告新节 | report-money-front.md 扩展 §Webmaster_matrix/§Tech_tickets/§Optimize_actions |

**实施顺序建议**（渐进、不推翻现有每日闭环）：
1. 先落 Sync T1-T4（台账+工单闭环）——成本最低收益最快（本批次 ENG-LOCALE-1 即首例）。
2. 再落 Execute E5（IndexNow 一键多投，凭证一次配置长期收益）。
3. 然后 Monitor M3 五分类（GSC 已有通道，主要是分类逻辑）。
4. 最后 Plan 趋势前置与 Optimize 三通道（依赖数据积累，边跑边校准阈值）。
