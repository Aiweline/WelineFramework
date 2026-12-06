---
name: internet-money-domain-explore
description: >
  Domain explorer for internet monetization paths when the user does not know
  what to sell or build. MUST use real web search/scrape (firecrawl --sources web
  and/or host WebSearch/Browser). FORBID inventing traffic, MRR, or “hottest”
  claims. Triggers: 不知道做什么, 赚钱路子, 领域探索, domain explore, what business
  online, OPC explore money.
---

# internet-money-domain-explore — 互联网赚钱领域探索

## 何时用

- 用户/OPC **还不知道做什么、卖什么、选哪条路**  
- 需要「现在网上最热/最常见的互联网变现路子」地图，再交给决策官筛选  
- **不是**替某个已定站做细产品分析（那走 `product-analysis`）；本技能是 **开域探索**

## 硬规则（严重）

1. **必须真上网**：至少一轮 `firecrawl search … --sources web`（Alexandria 失败时仍用 web），并对 ≥2 条结果 `firecrawl scrape`（或宿主 WebSearch + 打开原文）。允许宿主 Browser 只读打开公开页。  
2. **绝对禁止造数**：禁止编造月访、MRR、佣金比例、「保证月入X」；原文没有就写 `unverified` / `not stated`。  
3. **每条路子必须带 URL**：`path` 无 `evidence_urls[]` → 作废，不得进报告主表。  
4. **工具挂了就停手**：Firecrawl/网络不可用 → `status=blocked`，产出空表 + 阻塞原因；**禁止**用「凭印象补全热门路子」。柜内旧 docs 只能作补充，不能冒充本轮网页取证。  
5. **标注日期与局限**：写 `retrieved_at`；第三方博客/YouTube 标题 ≠ 审计过的财务数据。

## 依赖技能（编排）

| 顺序 | 技能/工具 | 用途 |
|------|-----------|------|
| 1 | `firecrawl-search`（`--sources web`） | 发现来源 |
| 2 | `firecrawl-scrape` | 抓正文 |
| 3 | `verifying` | 标 verified / estimate / marketing-claim |
| 4 | （可选）宿主 Browser | 打不开 scrape 时只读核原文 |
| 5 | 交回 OPC → `R_decision` / `product-analysis` | 选路与站级落地 |

## 推荐查询（可改，须记录实际用过的 query）

见 `references/seed-queries.md`。至少覆盖：

- one-person / solo / indie 变现模型  
- digital products / micro-SaaS / productized services / affiliate / info products  
- 「hottest / most profitable online」类词（结果当 **线索**，必须 scrape 核对，禁止直接当事实）

## 产出（机器可读 + 人读）

目录建议：`~/OPC/runs/<date>/domain-explore-<topic>/` 或 `{opc_root}/dispatch/<run_id>/`（站=`{local_path}/opc`；框架仓=`dev/opc`；禁仓库根 `opc/`）

1. `domain_paths.json` — 路子列表（schema 见 `references/output-schema.md`）  
2. `evidence_index.json` — URL → 摘录/抓取路径  
3. `DOMAIN_EXPLORE.md` — 人读：热度线索、路子表、适合一人公司的短名单、**下一步交给谁**

## 路子表最低字段

`id` · `name` · `how_money_works` · `speed_to_cash_hint` · `evidence_urls[]` · `claim_status` · `fit_solo` · `red_flags`

## Done when

- 真搜 + 真抓已发生（命令/工具痕迹可回查）  
- ≥5 条带 URL 的路子 **或** 明确 blocked  
- 无裸数字；营销夸张句已降级为 `marketing-claim`  
- 交给 OPC：建议 spawn `product-analysis` 或 `need_user_pick`（用户从短名单选 1 条）
