# 社媒需求词开采 × 词库云对比 × 素材取证 三合一契约（social-demand-mining）

> **地位**：SEO 内容获客型套路（seo-content-ecommerce）的**需求侧增强合同**。
> 解决的核心病：传统挖词（autocomplete/SERP/PAA）只能挖到「已经在搜的词」，
> 挖不到「买家在社区里用真实语言表达、但还没形成稳定搜索习惯」的需求——
> 而后者恰是低竞争高转化的词源。
> 依据：用户 2026-12-04 指令「社媒相关群组探索找到用户真实需求关键词，对比我们网站的关键词云，找不到就写文章。写文章就需要找素材，找统计数据等。综合这些数据做运营，不是简单的写文章，关键词布局要够足」。
>
> 挂载点：sop-four-phase Plan 段 P1（候选词池的第四路来源）+ Execute 段 E0/E1（取证与布局饱和合同）。
> 本文是合同，`site-daily-ops.yaml` 是实现，冲突以本文为准并修 YAML。

---

## 0. 三合一数据链（一图）

```
┌────────────────────┐     ┌──────────────────┐     ┌─────────────────┐
│ A. 社媒需求词开采    │     │ B. 词库云对比      │     │ C. 素材取证      │
│ reddit/FB/YT/quora  │────→│ 50词 × keywords.json│────→│ 统计数据/同行案例/  │
│ → social-demand-     │     │ × 已发布内容云       │     │ 用户原话/proof-kb │
│   keywords.json     │     │ → gap-keywords.json │     │ → evidence-pack   │
└────────────────────┘     └──────────────────┘     └─────────────────┘
        每词带 source_url+原话          gap=有需求无覆盖            每断言可点开
                  │                            │                         │
                  └──────────────┬─────────────┴─────────────┬───────────┘
                                 ↓                           ↓
                    content-plan.json 排产            seo-writer 高密度成文
                    （一页一主词·簇饱和）              （answer-first+FAQ+schema）
```

**一条证据链贯穿到底**：文章里每个关键词能回溯到某条社区原话，每个数据断言能回溯到取证来源。
评审（R_supervisor）与验收（R_obc_pm）按链抽查，链断 = 返工。

---

## 1. A 段：社媒需求词开采（demand mining）

### 1.1 数据源矩阵（按矿脉贫富排序 · 跨境 B2B 默认配置）

| 源 | 开采面 | 通道 | 反爬应对 |
|---|---|---|---|
| Reddit 子版块 | 品类子版（如 r/DirtBikes/r/motorcycles）+ 商业子版（r/smallbusiness/r/importing/r/Entrepreneur） | JSON API `search.json`（须 UA）/ web_search `site:reddit.com` 降级 | UA 必设；blocked 时 serp_fact 降级标注 |
| Facebook 公开群组 | 经销商/批发/进口主题公开组与公开帖 | web_search 发现 + 公开可见内容 | 不硬闯登录；抓不到正文记 `access=blocked_partial`，group 名+帖主题仍算证据 |
| YouTube 评论 | 品类主题热门视频评论区 | web_fetch 视频页/搜索摘要 | 评论是「买家真实语言」富矿，型号对比类尤甚 |
| Quora | `site:quora.com` 品类疑问句 | web_search | 疑问句式天然是长尾词 |
| Amazon/平台 review（可选） | 同类产品差评/问答 | firecrawl/web_fetch | 售后痛点金矿 |

### 1.2 关键词提炼合同（每条五证齐全）

```json
{
  "keyword": "how many dirt bikes fit in a 40ft container",
  "source_urls": ["https://reddit.com/r/DirtBikes/comments/..."],
  "quote": "ordered my first container, had no idea you can only fit X units...",
  "platform": "reddit",
  "intent_type": "logistics_compliance",
  "persona": "dealer_importer",
  "heat": 3,
  "mined_at": "2026-12-04"
}
```

- **五证齐全**：keyword + source_url + quote（逐字原话 ≤200 字符）+ intent_type + persona。缺 source_url/quote = 该词作废。
- **intent_type 枚举**：purchase_decision / comparison / logistics_compliance / after_sales / scam_fear / pricing / regulation / other。
- **heat**：同主题跨帖/跨平台出现次数合并计数（1-5），多个 source_url 合并进同一 keyword。
- **规模**：单次开采 ≥50 个去重词；维度覆盖矩阵（决策/对比/物流/关税合规/售后/避坑/价格 MOQ/付款/市场适应）不允许有超过 2 个空格。
- **语言保真**：用买家原话措辞做 keyword（"how many fit in a container" 而不是 "container loading capacity optimization"）——社区语言=搜索语言；编辑腔改写进 seo-writer 环节再做。
- **负面信号词是痛点金矿**：scam / never arrived / quality not as described / customs seized / no after-sales / wrong HS code / dead on arrival。

### 1.3 与既有挖词的关系（不替代，是第四路）

```
candidates.json 五路来源：
  路1 autocomplete 扩词（既有 suggest）
  路2 SERP related/PAA（既有 serp-ingest）
  路3 GSC 夹层词（既有 enrich/gsc）
  路4 社媒需求词（本契约 · social-demand-keywords.json → 并入时标 origin=social）
  路5 站内零付费候选发现（vendored keyword_discover.py：n-gram/可选 autocomplete，只产候选不产搜量）
```
并入规则：社媒词进 candidates 带 `origin: social`、`social_evidence: {quote, source_url}`；
demand 打分缺的（社区词常无 Trends 数据）按 `data_gap=true` + heat 折算先验（heat≥3 视同 quick-win 候选进二轮 enrich），
**禁止**因无 Trends 数据直接丢弃社媒词——那等于丢了这个合同的全部意义。

---

## 2. B 段：词库云对比（gap analysis · 本契约核心）

### 2.1 三层对比面

社媒需求词（集合 S）逐一对比三层站内资产：

| 层 | 数据 | 命中判定 |
|---|---|---|
| L1 词库层 | `opc/seo/keywords.json` + `candidates.json` | 词/近义簇已在词库且 band≠low-demand → `in_library` |
| L2 内容云层 | 已发布内容标题/H1/slug/主词（published-ledger + inventory + WP REST posts） | 已有页面**主词**承接该需求 → `covered`；只在正文次要位置出现 → `partial` |
| L3 排产层 | `content-plan.json` | 已排产未发布 → `scheduled` |

### 2.2 gap 判定（写文章的触发器）

```
gap = 词 ∈ S 且 L2 判定 ∈ {missing, partial} 且 L3 ≠ scheduled
```

- `missing`：站内无任何承接页 → **新写**。
- `partial`：有页但承接弱（该需求只是正文一笔带过/无独立章节）→ **补全或新写**（一页一主词原则裁决：
  该词可做独立主词 → 新写；只是既有主词的次词 → 补全进既有页并进 Optimize 通道）。
- `covered`/`scheduled`：不写，进验收录/排名监控。

### 2.3 gap 排序（排产优先级）

```
gap_score = heat×0.35 + intent_value×0.35 + trend_modifier + gap_type_modifier
  intent_value：purchase_decision/pricing/logistics_compliance=3，comparison/regulation=2，after_sales/scam_fear=2（信任建设），other=1
  trend_modifier：rising +1.5 / evergreen +1.0 / declining ×0.4 / unknown +0.8（社媒词无趋势数据的折中，不加分不淘汰）
  gap_type_modifier：missing +2 / partial +0.5
```
降序取当日 posts_per_day 篇目；其余进 content-plan.json 排队（state=queued, origin=social_gap）。
**反凑数闸**：gap_score 全线 <2 或全部撞内部竞争 → 当日转「更新老文」模式，禁强行发文。

### 2.4 产物 schema：`artifacts/gap-keywords.json`

```json
{
  "run_id": "daily-ops-YYYYMMDD",
  "mined_total": 52,
  "comparison": {
    "in_library": 18, "covered": 9, "partial": 6, "missing": 14, "scheduled": 5
  },
  "gaps": [
    {"keyword": "...", "heat": 4, "intent_type": "logistics_compliance",
     "gap_type": "missing", "gap_score": 8.4,
     "social_evidence": {"quote": "...", "source_url": "..."},
     "decision": "write_new", "cluster": "container-loading"}
  ],
  "data_coverage": {"social_mined": 52, "library_compared": true, "content_cloud_source": "wp-rest+published-ledger"}
}
```

---

## 3. C 段：素材取证（evidence pack · 写文章之前必做）

> 用户原话「写文章就需要找素材，找统计数据等」的机械化落实。
> **没有 evidence pack 不开写**——这是防 AI slop 的上游闸。

### 3.1 取证四类（每篇至少凑齐三类）

| 类 | 内容 | 通道 | 示例（摩托车站） |
|---|---|---|---|
| C1 统计数据 | 行业规模/增长率/关税税率/市场份额/法规生效日期 | web_search + 官方源（政府海关/行业协会/统计门户）+ 竞品公开数据 | 「EU 2026 起 L3e 类电摩新法规」「US HTS 8711.40 关税 2.4%」「全球 dirt bike 市场 $X bn CAGR Y%」 |
| C2 事实/规格数据 | 产品规格/装柜量/重量尺寸/认证要求 | 站内 proof-kb 卡 + 供应商规格书 + 实测 | 「40ft HQ 柜可装 X 台 CBU / Y 台 CKD」 |
| C3 用户原话 | 社媒开采的 quote（已有）+ 竞对评价区 | A 段产物复用 + 补抓 | 「no idea you can only fit X units」 |
| C4 同行/竞对实践 | 竞对价格带/MOQ/交付条款/内容打法 | SERP top10 抓取 + 竞对站 | 「KAYO 经销商 MOQ 5 台起」 |

### 3.2 取证合同

- **每条证据带 source_url + retrieved_at + 原文摘录**；官方源优先（gov/edu/协会 > 行业媒体 > 博客）。
- **proof-kb 联动**（既有 `references/proof-kb.md` 不变）：可复用的数字/承诺建卡或更新卡，正文引用 `[kb:id]`；一次性数据不进卡但必须进 evidence pack。
- **冲突处理**：两源数字冲突 → 都记录+取保守值+正文写区间或约数，禁取顺眼的那个。
- **分级沿用 deep-research**：L1 measured/L2 corroborated/L3 stated/L4 unknown；正文禁用 L4。
- **产物**：`artifacts/evidence-pack-<slug>.json` 每篇一份：`{claims:[{claim, level, source_url, quote, kb_card?}], stats[], quotes[], competitor_facts[]}`。

---

## 4. 关键词布局饱和合同（seo-writer 执行细则 · E1 增强）

> 用户原话「关键词布局要够足」的机械化落实。「足」= 覆盖簇的宽度，不是单词的密度堆砌。

### 4.1 布局矩阵（每篇必须填满）

| 位置 | 内容 | 硬规则 |
|---|---|---|
| title | 主词前置 + CTR 元件（数字/年份/指南感） | ≤60 字符 |
| meta description | 主词 + 1 次词 + 价值承诺 + CTA | ≤155 字符 |
| H1 | 主词（可与 title 微异） | 全站唯一 |
| 首段 answer-first | ≤80 词直答 + 主词前 100 词内出现 | GEO/精选摘要位 |
| H2×4-7 | 每个 H2 覆盖一个次词/子需求（来自 gap 词的簇） | H2 必须是「可写的结构」非空话 |
| 正文次词簇 | 8-15 个相关次词自然分布（同义/上下位/场景变体） | 每个次词至少出现一次，禁同句堆砌 |
| FAQ | 3-5 条 PAA/社区疑问句式长尾（直接用社媒原话改写的问题） | 每答 40-60 词，FAQPage schema |
| 表格/清单 | ≥1 结构化块（规格表/对比表/步骤清单）——统计数据落点 | 数据带脚注来源 |
| 内链 | ≥3 条：产品页/相关博文/转化页（/get-quote/） | 描述性锚文本，禁 click here |
| CTA | 首屏内 + 文末各一 | 与 intent_type 匹配（询盘/下载/对比） |

### 4.2 簇饱和度判定（评审卡控）

- 该词的同簇需求（B 段同 cluster 的其他 gap 词）至少 60% 在文内有承接（H2/FAQ/段落）——
  写一篇文章要同时把簇里小问题答掉，让一页成为该需求的完整承接面。
- 关键词密度自然区间 0.5-1.5%（主词）；超 2% = stuffing 返工。
- R_supervisor 评审加验：**每个 H2 能否回答「这节服务哪个次词/哪条社区原话」**，答不上 = 结构失效返工。

---

## 5. 全链角色分工（one_role_one_subagent 不变）

| 段 | 角色 | 产物 |
|---|---|---|
| A 开采 | R3_demand | social-demand-keywords.json + social-demand-report.md |
| B 对比 | R6_seo | gap-keywords.json（含排序+write_new/merge_existing 裁决） |
| C 取证 | R1_research（+R2_verify 抽核） | evidence-pack-\<slug\>.json ×N |
| 写作 | R7_content（content/seo-writer） | 正文 draft + sources.md |
| 评审 | R_supervisor | evaluator loop ≤3 轮 |
| 发布+推送 | R6_seo / 站适配器 | posts-published.json + index-push.json |

---

## 6. 硬禁令

1. **禁无证据词**：没有 source_url+quote 的「社媒词」= 编造，整批作废。
2. **禁跳对比直接写**：没过 B 段 gap 判定的词不进排产（防止把已覆盖的需求重写一遍制造词食）。
3. **禁无取证开写**：evidence pack 不存在或三类未凑齐，R7_content 拒写并进 data_gap。
4. **禁密度思维**：布局饱和是簇宽度合同，不是主词复读；密度超 2% 自动返工。
5. **禁编辑腔关键词**：title/H1/FAQ 优先用社区原话句式（买家怎么问就怎么写），seo 腔改写只许在 meta/正文行文层。
