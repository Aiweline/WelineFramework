# 缺什么找用户要 + 画像归档（inputs-gaps 规范）

> 计划要落地，可机器/agent 做不了的缺口（账号、凭证、数据授权、支付、预算）必须**显式找用户要**，
> 不许默默跳过、不许拿「太重/太麻烦」当不做捕获/不改转化的借口。同时画像/需求/计划全部归档，跨轮可查。

## 1. 什么算「缺什么找用户要」

只有**用户本人才能做/才能拍板**的事进 gaps.md；agent 能自己解决的不进（自己解决 = 干活）。

| 缺口类 | 典型项 | 谁能补 | 影响哪个槽 |
|---|---|---|---|
| 数据授权 | GSC 资源未授权、GA4 无属性、埋点未埋 | 用户（账号/权限）| traffic/convert 的实测 kpi |
| 账号/凭证 | ESP(Mailchimp/Brevo) 未注册、社媒官方号未开、API key 缺 | 用户 | capture/amplify |
| 支付/转化 | 支付网关未配、询盘表单后端未通、checkout 不可达 | 用户/R_obc_pm 工程 | convert |
| 预算 | 付费广告预算、付费关键词工具 | 用户拍板 | 付费放大（默认不做）|
| 生意决策 | 定价/打包调整、外发分发包批准、换套路 | 用户拍板（或 R_decision 出选项）| convert/全局 |
| 内容资产 | 品牌 logo/品牌图、真实产品图、信任背书材料 | 用户提供 | prove/convert |

**不进 gaps 的**：挖词、写文、发页（已授权范围内）、审计、捕获面搭建（mailto+UTM 最小可行）、UGC 聚合——这些是 agent 的活，缺口里出现=偷懒。

## 2. gaps.md 模板（落 `~/.weline-ops/sites/<domain>/marketing/inputs/gaps.md`）

```markdown
# 营销计划缺口清单（as_of <date>）

> 每条 [谁做] 动作 — 为什么 — 影响哪个槽 — 预计耗时/影响。cycle 报告 §User actions 从本表拉取并在对话显式提示。

## 阻塞级（不补则相关槽无法测/无法落地）
- [用户] 授权 GSC 资源 <domain> — traffic 槽缺实测点击/曝光，kpi 只能标 Unknown — 影响 traffic 验收 — 约 5min
- [用户] 注册 ESP 并给 SMTP/API — capture 槽无法真收邮箱，只能 mailto 过渡 — 影响 capture kpi — 约 30min
- [用户/R_obc_pm] 接通询盘表单后端 — convert 槽无法测询盘事件 — 影响 north_star — 工程排期

## 非阻塞（有则更好）
- [用户] 提供 ≥3 张真实产品图 — prove/convert 信任信号 — 可先用现有素材
- [用户] 付费关键词工具预算 — traffic 精确 vol/难度 — 无则用 Trends+SERP 三元组估（L2）

## 已解决（留痕）
- [x] <date> 用户授权 GA4 属性 → traffic/convert 可测（证据：ga4-28d.json）
```

**规则**：
- 每条必须挂一个 slot 或全局（写「影响哪个槽」）；挂不上的 = 伪需求，删。
- 每条必须有「为什么只有用户能做」——agent 能做的立刻转成 action，不进 gaps。
- cycle 每轮把**未解决的阻塞级**重新在对话里提示（除非用户当轮已明确「先不管」）。

## 3. 画像 / 需求 / 计划归档规范

| 产物 | 位置 | 谁产 | 新鲜度 / 刷新 |
|---|---|---|---|
| 站点画像 | `{local_path}/opc/site-persona.md`（工作副本）→ 台账引用 `marketing/inputs/persona-ref.md` | site-daily-ops P0b / R2 | 30 天或大改站后刷新；ref 记 as_of + run_id |
| 需求心理 | `marketing/inputs/psych-profile.json` | deep-research（R1）或本内核补采 | 新品类/换套路全套重做；老站增量扫描 |
| 增长词切片 | `marketing/inputs/keywords-ref.json` | R_data + keyword-miner | ≤7 天；过期重跑词库 |
| 计划真身 | `marketing/plan.yaml` | plan-orchestrator（BUILD）| 每轮 CHECK 后可能调版（v 递增）|
| 人读摘要 | `marketing/plan.md` | BUILD 渲染（可附 marketing-plan 战略段）| 随 plan.yaml |
| 周任务 | `marketing/weeks/<yyyy>-W<nn>.yaml` | BUILD/cycle 拆 | 每周 |
| 检查记录 | `marketing/runs/<date>-cycle.md` | cycle（CHECK）| 每轮 |
| 执行流水 | `marketing/ledger.jsonl` | 各 ACTOR 执行时追加 | 实时 |

**画像归档纪律**：
- `persona-ref.md` **只引用不复制**（避免双份漂移），内容 = `as_of` + 路径 + 关键摘要（§2 人群 / §5 变现 / §7 锚点 各一句）；
- 画像缺失 → BUILD 段 fail-closed，先跑 site-daily-ops P0b 生成或本内核补采，禁凭记忆写计划；
- 计划里引用的每个输入（psych/keywords/audit）记 `generated_from` 溯源 + `null` 时对应的 gap id。

## 4. 与 cycle 报告的接线（硬）

`marketing-cycle.yaml` 收口时：
1. 读 `inputs/gaps.md` 未解决阻塞级；
2. 写入 cycle 报告 §User actions；
3. **在对话里逐条显式提示用户「需要你做的事」**（不是埋报告）；
4. 若某槽因缺口连续 2 期无法测 kpi → 标该槽 `blocked_by_gap`，不假装在推进。
