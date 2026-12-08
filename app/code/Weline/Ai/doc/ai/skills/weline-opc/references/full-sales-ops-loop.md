# 网络销售运营全职责合同（full-sales-ops-loop · 2026-12-07）

> **地位**：site-daily-ops 的**扩展模块**，把 OPC 从「发文」扩成「网络销售运营全职责闭环」。
> 依据用户 2026-12-07 原话：收录修复要抽样→技术→scp 上线→Google 重新验证；分析 GA4 找 CTA 布局；
> 社媒每天 50 词做成参考台账供写作用；分析热点行业词；自动找客户；OPC 要真开子智能体运营团队，落实到网站验收。
>
> **一句话闭环**：收录健康 → 技术修复上线 → 数据洞察(GA4/CTA) → 50 词台账 → 用词/热点写内容 → 客户线索 → 网站验收。

---

## 0. 六个模块 + 真子智能体（一图）

```
[1 收录修复]  R6_seo+GSC抽样 → tech-ticket → R_obc_pm 改码 → scp/部署上线 → Google 重新验证 → 回执
[2 数据洞察]  R2_verify 读 GA4(若可用)/GSC + 页面CTA审计 → insights
[3 社媒50词]  R3_demand 真采 ≥50 词/天 → social-words-ledger.json（五证齐全，日增台账）
[4 热点行业词] R3_demand Trends+anysearch → trend-check.json（并入 3 的台账标 origin=trend）
[5 内容生成]  R7_content 用 [3][4] 的词/热点 找素材写文章 → 发布 → 公开核验
[6 客户线索]  R8_growth 公开渠道采集 B2B 线索 + 分发包（人工发，禁自动外发）
   ↓ 全部产物落盘 → OPC 汇总 → obc_accept 对照"网站验收"
```

---

## 1. 模块①：收录修复闭环（indexing-repair · 用户点名重点）

**链路（缺一步不算闭环）**：
1. **取证**：GSC「编制索引」「网址检查」「服务器错误(5xx)」+ 页面抽样 HTTP（loopback）。
2. **抽样验证**：对未收录/5xx 样本抽 ≥10 条，curl 真实状态码 + 渲染检查，判 5xx/软404/重定向/canonical 问题。
3. **出技术票**：根因分类 → `artifacts/tech-tickets.json` + `opc/tech/ledger.json`（同根因合并不重复开票）。
4. **技术处理**：属 app/code/主题/路由/服务端 → `R_obc_pm` 交接工程；工程改完。
5. **更新上线**：部署（weline-deploy 链 / scp 到生产）+ 生产 loopback 复验修复生效。
6. **Google 重新验证**：GSC「网址检查→请求编入索引」或「重新验证修复」（浏览器人工可触发项明确标注需用户/工程操作）。
7. **出回执**：`artifacts/indexing-repair.json`（样本→根因→票→修复→上线→重验 全链 + retrieved_at）。

**硬**：禁止「报了问题就算完」；修复必须**上线 + 复验**；改 app/code 严禁 OPC 直写，走 R_obc_pm。

---

## 2. 模块②：数据洞察（GA4 / CTA）

- **GA4**：先按通道矩阵核 property 归属。本站当前 **n/a**（无自有 property/无埋点）→ 不阻塞，改用 **页面 CTA 审计 + GSC** 出转化洞察。
- **CTA 审计**（sales-enablement / website-audit）：盘点每个主要落地页（首页/分类/PDP/博客尾/询盘页）的 CTA 现状——
  有无、位置、文案、目标链接 200 可达、移动端可见性；产出 `artifacts/cta-audit.json` + 改进提案（内容级 vs 模板级）。
- **转化漏点**：首屏无 CTA / CTA 指向死链 / 只有浏览型内链无捕获锚点。

## 3. 模块③：社媒 50 词台账（social-words-ledger · 每天）

- 复用 `social-demand-mining.md` §1 的开采合同：Reddit/FB/YT/Quora/anysearch/Mastodon，**≥50 去重真词/天**，每条五证齐全（keyword+source_url+quote+intent+persona）。
- **台账日增**（append，不覆盖）：`opc/seo/social-words-ledger.json`，字段含 `mined_at`、`day`、`(keyword,source_url)` 去重键；同日重复只增不重。
- **供写作引用**：文章生成时按 gap 选词，正文/FAQ 用社区原话；`articles[].source_words[]` 回指台账 id。
- blocked 源（Reddit 匿名 403/Bluesky/DDG）记 reason，用 anysearch/Mastodon/ego 登录降级。

## 4. 模块④：热点行业词

- 复用 `hot-topic-and-analytics-channels.md` §1：Trends(ego) + anysearch + Mastodon，产出 `artifacts/trend-check.json`，
  每条 source_url+published_at+direction+fit；30 天外只作背景。热词并入台账标 `origin=trend`。

## 5. 模块⑤：内容生成（用词/热点）

- R7_content 以 [3] 台账词 + [4] 热点为输入，按 `social-demand-mining.md` §3 取证（四类凑三）再写；§4 关键词布局饱和。
- 产出、发布、公开核验同现有 P2（双语、封面非重图、200）。

## 6. 模块⑥：客户线索（lead-gen · 人工外发）

- R8_growth 从**公开合法渠道**采集潜在 B2B 客户：行业目录/展会公开名录/公开社媒商家/B2B 询盘渠道/竞对经销商公开信息。
- 产出 `artifacts/lead-list.json`（公司/渠道/公开联系方式/匹配度/证据 URL）+ `artifacts/lead-outreach-pack.md`（分发包：建议开场白，带 disclosure）。
- **外发永不自动**：只出清单与文案，用户/人工发；禁抓取受限/私密数据。

---

## 7. 真子智能体契约（用户硬要求）

- OPC = 只调度。每模块由**真实子智能体**执行（宿主 Agent 工具 / DSH subagent / 对应 spawn 工具），可并行。
- 判真三要件：①派单返回独立 agent id；②能回查其任务书；③产物落 run 目录。
- 无子智能体工具 → 写 `executor=degraded/no_subagent_tool`，不假扮，不算闭环。
- `02_invocation_trace.json` 每角色记 subagent_id。

## 8. 闭环验收（落实到网站）

`obc_accept` 对照：①收录修复有「抽样→票→上线→重验」回执 ②CTA 审计有改进提案 ③50 词台账当日 ≥50 ④热点并入 ⑤文章公开 200 ⑥线索清单+分发包 ⑦全部产物落盘。缺项 → fail 或 blocked 明因。

## 9. 硬禁令

1. 禁「报问题不修/不验」：收录闭环必须上线+复验。
2. 禁自动外发（线索/社媒/邮件）。
3. 禁造数：通道 blocked 写原因，不编词/不编线索。
4. 禁 OPC 直改 app/code/主题。
5. 禁宿主自扮子智能体。
