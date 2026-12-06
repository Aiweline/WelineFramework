# 关键词运营 SOP（业界 8 步法 → 本框架可执行版）

> 来源：主流独立站/电商 SEO 运营打法（Ahrefs/Semrush 的 keyword gap、GSC 夹层词、PAA/related 长尾、pillar-cluster 内容架构）压缩成一条可复现流水线。
> 每一步都写清：**输入 → 动作 → 产出 → 判据（怎样算做完）**。
> 脚本：`scripts/seoops.py`；契约：`references/output-contract.md`；通道：`references/tool-ladder.md`。

## 0. 一句话目标

**不是「做 SEO 检查」，而是「产出一份能直接排产的文章清单」**：哪个词、什么意图、谁承接、写什么结构、内链到哪、多久回看。

## Step 1 — 定基线（Baseline）

- 输入：站点 URL、目标市场/locale、业务目标（询盘/成交/订阅）、现有流量（GSC/GA4 有就拿，没有标 n/a）。
- 动作：`probe` 判通道 → 读站点柜 `opc/site-persona.md`（业务、受众、币种、卖点）→ 记录「本站现在靠什么词活着」（GSC top queries 或 SERP `site:` 采样）。
- 产出：`capability.json` + 报告里一行基线（「无 GSC，本轮按公开 SERP + autocomplete 判断」）。
- 判据：知道**哪些数据是真有**、哪些是缺的。缺数据不许编。

## Step 2 — 盘点存量（Inventory）

- 动作：`inventory` 拉 sitemap → 按类型（home/blog/product/category/faq）和 locale 分类 → 抓 title/meta/h1。
- 产出：`inventory.json`。
- 判据：能回答「每个 cluster 现在有没有承接页、页面主题是什么」。没有这一步，gap 分析就是空谈。

## Step 3 — 种子词（Seeds）

四类种子，缺一不可：

1. **品类词**：卖什么就有什么（`hanfu`、`hanfu dress`、`wedding hanfu`）；
2. **产品/规格词**：SKU、材质、朝代形制、尺码（`ming dynasty hanfu`、`hanfu plus size`）；
3. **场景/人群词**：`for wedding`、`for cosplay`、`for kids`、`for men`；
4. **竞品/替代词**：竞品品牌词、`vs`、`alternative`、`wholesale supplier`。

- 产出：`seoops.py --seed` 列表（写进报告，可审计）。
- 判据：种子覆盖「我卖什么 / 谁买 / 和谁比」三面。

## Step 4 — 扩词（Expansion，长尾生产线）

按 `tool-ladder` 跑三路，全部落 `candidates.json`：

| 路 | 命令/动作 | 补什么 |
|---|---|---|
| autocomplete | `suggest --questions --modifiers ... --alpha` | 真实搜索建议、疑问句、修饰词族 |
| SERP 证据 | ego 抓 top10 + related + PAA → `serp-ingest` | 竞争对手在吃什么词、问句长尾 |
| GSC 夹层 | 导出 28d queries，取 position 5–20 | 已有排名、推一把就上首页的词 |

长尾修饰矩阵（每个种子都要过一遍）：

```text
疑问类：how to / what is / why / which / can i / is / are / does
比较类：vs / best / top / alternative / review / worth it
交易类：buy / price / cost / cheap / wholesale / bulk / moq / custom / order
人群类：for men / women / kids / plus size / beginners / cosplay / wedding
属性类：pattern / fabric / silk / size chart / color / dynasty / style
地域类：near me / usa / uk / australia / canada（有本地页才做）
```

**扩出来的词必须过相关性闸门**（否则 a-z 盲扫会带进邻域噪声）：

- 判据：关键词归一后（`hanfus → hanfu`）必须**包含某个种子短语**；不包含 → `off_topic: true`，留在词表做审计但不进文章布局；
- 实测噪声样本（种子 `hanfu`）：`how to make chinese dressing for salad`、`where do hindus come from`、`best chinese dress watch`、`韩服阳朔`；
- 判据：候选词数 ≥ 种子数 × 20，长尾（≥3 实词）占比 ≥ 40%，`off_topic` 占比 < 30%。

## Step 4.5 — 真实指标采集（R_data 数据分析师，禁止凭感觉判断长尾价值）

- 输入：`candidates.json`（候选词）+ 站点市场/locale。
- 动作：`seoops.py enrich`（4 引擎补全 + Wikipedia 浏览量）＋ ego 抓 Trends / 头部词 SERP / GSC → `metrics-ingest`。
- 产出：`evidence/metrics.json`（每词带 source + observed_at）+ `data_coverage`。
- 判据：**有值的词必须能回查来源**；拿不到绝对搜索量就 `null` + `Unknown`，用 demand/competition 排序（公式见 `metrics-layer.md`）。
- 分工（缺一即不合格）：SEO 出候选词 → **R_data 出数** → **R2_verify 抽核** → SEO 打分排产。

## Step 5 — 竞争差距（Gap，决定「写什么才有机会」）

三种 gap，分别对应不同动作：

| gap 类型 | 定义 | 动作 |
|---|---|---|
| **Coverage gap（缺页）** | 竞品有词有页，我们没有 | 新建 pillar 文章/落地页 |
| **Depth gap（薄页）** | 我们有页但内容薄、没覆盖子主题 | 扩写现有页（优先，权重已积累） |
| **Intent/Format gap（错配）** | 词是商业意图，我们给的是资讯页（或反之） | 改页面类型或新建对应格式 |

怎么做（无付费工具版）：

1. 对每个核心 cluster 抓 SERP top10（ego），记 `top_domains`；
2. 抓竞品站 sitemap/目录，看它在该 cluster 写了多少页、什么格式（guide / 对比 / 集合页）；
3. 用 `inventory.json` 对照 → 我们缺哪些子主题；
4. 判定「这个 SERP 有没有内容缝隙」：全是电商集合页 → 写深度指南有缝隙；全是大站百科 → 先做长尾再碰头词。

- 产出：`keywords.json` 每条词的 `serp` + `coverage` 两段。
- 判据：每个进排产的词，都能说出「谁在排、我们缺页/薄页/错配」中的哪一条。

## Step 6 — 意图与聚类（Intent & Clustering）

- 意图四分类（`informational / commercial / transactional / navigational`），映射信息型/对比型/交易型页面格式与字数带宽（见 output-contract）。
- 聚类规则：**一个 cluster = 一个承接页（owner）**，cluster 内选一个 pillar 主词 + 5–10 个支持词。
- 聚类依据：词干重合 + SERP 重叠（同一批域名同时排 → 同一 cluster）。
- 归一与特异性（实测踩过）：`hanfus` 必须归到 `hanfu`（否则复数长尾全掉 misc）；同分时**更长种子赢**
  （`hanfu dress plus size` 归 `hanfu dress`，不是 `hanfu`），否则全站会挤成一个大簇、只能产 1 篇文章。
- 判据：cluster 数 ≥ 4（种子数级别）、没有两个 cluster 抢同一个主词（`cannibalization` 为空）、每个 cluster 有唯一 owner 页。

## Step 7 — 优先级（打 100 分不如打 10 分）

`seoops.py` 的可解释打分（v2，写进 `priority.reason`；完整推导 `metrics-layer.md` §3–§5）：

```text
demand = 0.30×Trends + 0.18×Google补全 + 0.12×Amazon补全 + 0.08×YouTube + 0.08×Bing
       + 0.24×Wikipedia浏览量（有 GSC 曝光则与代理指标各占一半；继承来的 Trends 权重降到 0.12）
competition = 0.5×大站占比 + 0.3×top域名数 + 0.2×广告位
              （类目错配：SERP 全是旅游/预订站 → 至少 0.9）
value = (意图权重/3)×10 × (0.5+0.5×demand) × (0.4+0.6×(1−competition)) × 缺口系数 × 长尾系数
        缺口系数 missing 1.35 / partial 1.15 / thin 1.0 / covered 0.85；长尾系数 ≥3 实词 1.1
分档：≥6.5 quick-win ｜ 4.5–6.5 growth ｜ <4.5 long-term ｜ Trends<5 且无 GSC 曝光 → low-demand（不排产）
```

排产规则：每轮先清 `quick-win`（1–2 周能见效），`growth` 排队，`long-term` 只占 20% 产能（做 pillar 与内链），
`low-demand` 不投产能（数据说没人搜，先别写）。
- 判据：当日排产每篇都能落到一个分档，且 reason 里的 demand/competition 能追到 `metrics.json` 的原始通道。

## Step 8 — 产出与闭环（Deliver → Verify → Re-run）

1. `brief` 生成 `keywords.json` + `content-plan.json` + `content-plan.md`；
2. 运营按 plan 前 N 篇排产（`opc-site-autopilot` 每日任务），写作按 `primary/secondary/h2_outline/word_band/internal_links` 落地；
3. 发布后 `weline-seo-verify` 断言：主词在 title/meta/H1/首段，canonical 正确，JSON-LD 存在，内链 ≥3 → 回写 `coverage.verified_at`；
4. 28 天后回填 `performance`（GSC clicks/impressions/position）→ 重跑 `brief`，形成迭代。

- 判据：`content-plan.md` 里每个 article 至少有 `coverage_status` 和一条可复现证据；发布 28 天有回填或明确写「未到回看期」。

## 常见失败模式（这份 SOP 就是来堵这些的）

| 症状 | 根因 | 堵法 |
|---|---|---|
| 技能只会讲 SEO 理论 | 正文没有工具调用步骤 | 每个 Phase 必须绑定 `seoops.py` 子命令或 ego 配方 |
| 挖词靠「想」 | 没有 autocomplete/SERP/GSC 三路取数 | Step 4 三路缺一即未完成 |
| 编造搜量/难度 | 没钥却要排序 | `metrics=null + Unknown`，按意图/覆盖/竞争排序 |
| 文章写完没排名 | 无意图匹配、无内链、无 cluster 归属 | Step 6 强制一页一主词 + 内链 ≥3 |
| 同题内耗 | 两篇抢一词 | `cannibalization` 检查，非空即返工 |
| 词表做完就烂在硬盘 | 没有交接契约 | output-contract §5 明确谁读什么、何时读 |
