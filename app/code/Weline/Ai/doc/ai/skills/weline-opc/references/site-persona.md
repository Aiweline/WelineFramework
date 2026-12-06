# OPC 网站画像（Site Persona）· 模板与生成规范

> 每个受管站点一份：`{local_path}/opc/site-persona.md`。OPC 每轮运营的 P0 必读；
> 社媒找痛点、R7_ugc 找素材、R3_demand 合成需求，全部以画像为对齐基准。

## 画像回答什么

「向社媒找痛点时，拿什么判断一条讨论是不是**这个站的**需求？」——答案就是画像。
没有画像，社媒挖掘会漂：抓来一堆中国旅游泛讨论，跟站点的 URL 结构、变现路径、人群对不上。

## 模板（生成时逐节填，禁止留空不写）

```markdown
# {site} 网站画像

## 1. 站点一句话
{是什么，卖给谁，怎么赚钱。例：English-first 入境游信息+线路站，
卖给来华外国游客，变现 = $12.99 decision pack + Plan My Trip 询盘}

## 2. 人群画像（3 个以内）
| 人群 | 进站意图 | 决策障碍 | 变现点 |
|---|---|---|---|
| {首次来华 30-50 岁自由行} | { visa/支付/门票怎么搞 } | {信息碎片+语言} | {decision pack} |
| {回头客/深度游} | {小众目的地/线路} | {交通接驳} | {询盘定制} |

## 3. URL 结构与内容资产（SEO 结构基线）
- 信息架构：{首页/总览/详情/分类清单——从 sitemap 或 firecrawl-map 实抓}
- 页面类型 × 数量：{destinations 6380 / routes N / guide N / blog N}
- 关键词集群：{从 docs/SEO规划.md 引用，勿复制；注明 as_of 日期}
- 内链骨架：{总览↔详情↔分类↔博客 怎么连}

## 4. SEO/GEO 缺陷基线（最近一次审计）
- 抓取/索引：{canonical 冲突? sitemap 覆盖? 孤岛页?}
- 结构化数据：{有/无 FAQPage/Article/Trip schema}
- GEO（AI 可见性）：{llms.txt? 数据是否有 AI 引用友好格式?}
- UGC 信号：{有无 Traveler Q&A / 评论 / E-E-A-T 载体}
- 审计日期 + 审计 run_id：{____}

## 5. 变现与转化路径
{入口页 → 信任建立 → CTA → 转化事件；哪些页有 CTA、哪些没有}

## 6. 数据通道状态
- GSC: {resource 名 / 最近的可用日期 / 已知 lag}
- GA4: {property / 事件覆盖}
- 不可用时诚实写：{blocked 原因}

## 7. 社媒挖掘锚点（给 R3_demand / R7_ugc 的查询种子）
- Reddit 版块：{r/travel_china, r/chinatravel...}
- 论坛：{TripAdvisor forum 版块}
- 高价值查询模板：{"{目的地} ticket price", "{目的地} worth it", "how many days in {城市}"}
- 负面信号词（避坑讨论）：{scam, overpriced, tourist trap, closed}

## 8. 红线与口径
{站柜 constraints 原样引用：theme_only / 价格 indicative / 图片开放许可 等}

## 9. 需求缺口（缺什么找用户要 · 与营销计划 gaps 对齐）
{画像/运营推进中发现的、只有用户本人能补的缺口：GSC 授权 / GA4 属性 / ESP 注册 / 支付网关 / 社媒官方号 / 预算 / 品牌素材}
| 缺口 | 影响（人群/变现/哪个增长槽） | 谁能补 | 预计耗时 |
|---|---|---|---|
| {GSC 未授权} | {traffic 槽无实测点击，kpi 只能 Unknown} | {用户} | {5min} |
```

> **§9 纪律**：agent 自己能做的（挖词/写页/捕获面 mailto+UTM/UGC 聚合）**不进 §9**——出现即偷懒；
> 每条必须挂影响面（哪个人群/变现点/增长槽）+ 为什么只有用户能做。§9 同步进 `~/.weline-ops/sites/<domain>/marketing/inputs/gaps.md`，
> 由 marketing-cycle 每轮在对话里显式提示用户。

## 生成方式（两步，缺一不可）

1. **结构实抓**（R5_site/R2_verify，真上网）：firecrawl-map + sitemap + 首页/样例详情页实抓，
   填 §1/§3/§5；禁止凭记忆写 URL 结构。
2. **审计补缺陷**（R6_seo + R7_ugc）：跑 `seo/seo-onpage-doctor` 单页检查 / `seo/seo-keyword-miner` 检查单 + UGC 载体盘点，
   填 §4；每条缺陷注明证据（URL + 检查项 + 结果）。

生成后写 `as_of` 日期与来源 run_id；**每 30 天或大改站后刷新一次**。

## 在工作流中的挂载

- `site-daily-ops` P0 必读画像 → P1 社媒挖掘的查询种子从 §7 取 → 需求合成必须对齐 §2 人群与 §5 变现路径。
- **`marketing-plan-build` / `marketing-cycle`（plan-orchestrator 内核）**：画像经 `marketing/inputs/persona-ref.md` 引用（不复制，记 as_of），
  作为增长槽设计的人群/变现锚点；§9 需求缺口同步到 `marketing/inputs/gaps.md`。
- 新站点接入 OPC（`运营某个站点`）时，生成画像 = 建站级配置的一部分（与 config.json / playbook 并列）。
- **画像归档**：画像工作副本 `{local_path}/opc/site-persona.md`；台账引用 `~/.weline-ops/sites/<domain>/marketing/inputs/persona-ref.md`，30 天或大改站刷新。
