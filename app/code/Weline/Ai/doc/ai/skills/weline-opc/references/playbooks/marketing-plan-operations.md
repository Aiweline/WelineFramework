# Playbook：营销计划（marketing-plan · plan-orchestrator 旗舰链）

> 用户说「营销计划 / 增长计划 / 分析画像后做计划 / 跑营销计划 / 增长复盘」时的**真实分步执行手册**。
> 本手册把 methodology 五段式里「DECIDE → EXECUTE」之间缺的**计划桥**具体化：
> 画像+需求+增长词+变现 → 结构化计划 → 周任务 → 定期检查 → 真落地 → 回流调计划。
> **顺序是纪律**：无画像不计划，无计划不派工，派工必落地，落地必回流。
> 顶层是 `plan-orchestrator`（参谋+调度+检查），底层技能（seo/content/social/marketing）是它编排的材料。

## 第 0 拍：判定入口（宿主自己，不派单）

1. 站点已注册（`~/.weline-ops/registry.json`）+ 有套路（`money-model.yaml`）？
   - 无套路 → 先走 `playbooks/site-operations.md` 第 0/3 拍选套路，再回本手册。
2. 判定意图：
   - 「做营销计划 / 增长计划 / 分析画像后做计划」→ **BUILD**（`marketing-plan-build.yaml`）
   - 「跑营销计划 / 营销周期 / 增长复盘 / 计划检查」→ **CYCLE**（`marketing-cycle.yaml`）
   - 「跑通/干活」且用户要的是增长 → BUILD 后立即 CYCLE formal
3. 写 `00_intake.md`（methodology §1.1）；`money_model` 填套路 id；`success_metrics` 填**钱效**（询盘/订单/营收），禁发文数。

## 第 1 拍：BUILD — 画像+需求就绪（缺就补，别跳过）

**目的**：计划必须长在真实画像和真实需求上，不能凭记忆。

| 步骤 | 谁 | 技能/来源 | 产物 | 坑 |
|---|---|---|---|---|
| 1.1 画像 | R2_verify | `{local_path}/opc/site-persona.md`（缺失→site-daily-ops P0b 补采）| `marketing/inputs/persona-ref.md` | 只引用不复制；记 as_of；禁凭记忆 |
| 1.2 需求心理 | R1_research | deep-research §3（reddit/竞对评论/audience-research）| `marketing/inputs/psych-profile.json`（JTBD+痛点阶梯 L1-L4+objection）| 每层要真实原话+URL；无数据标 L4 进 gaps |
| 1.3 增长词 | R6_seo | `seo/keyword-miner`（缺失/>7天重建）| `marketing/inputs/keywords-ref.json`（TOP quick-win→growth 切片）| volume 无源 null；禁编数 |
| 1.4 站缺陷 | R6_seo | technical/onpage/website-audit | `audit_ref` | 可空；有则供 convert/prove |
| 1.5 缺口 | R_growth_planner | 上面几拍里用户才能补的 | `marketing/inputs/gaps.md` | agent 能做的（捕获取/写页）不进 gaps |

**出段闸门**：persona-ref + psych-profile + keywords-ref 三件齐（audit/gaps 可空但 gaps 须显式写「无」）；
缺画像/需求 → fail-closed 回补采，禁凭空写计划。

## 第 2 拍：BUILD — 设计增长槽 + 钱效指标

**目的**：把「这站怎么赚钱」拆成 6 个可测的增长槽，每槽有钱效指标和可派工动作。

按 `capabilities/marketing/plan-orchestrator/references/plan-schema.md`：

1. **配比遵守套路**：seo 型 → traffic 主 + capture/convert 次；social 型 → amplify 主 + convert 次。
2. **north_star 钱效**：询盘/订单/营收/转化率；**禁止**发文数/发帖数。
3. **每槽必填**：slot/priority/money_loop_stage/owner_role/objective/kpi(每数字带 label)/actions(可派工)/cadence/verify_after_days/kill_if。
4. **actions[].capability** 必须是 catalog `status: core`；optional 须 gaps 列依赖或用户批。
5. 战略叙事（可选）：让 `marketing/marketing-plan` / `gtm-saas` 产 13 段叙事灌 `plan.md`，**不改 plan.yaml 结构**。

**出段闸门**：plan.draft.yaml 每 slot 完整 + north_star 钱效 + 配比守套路，缺一打回。

## 第 3 拍：BUILD — 决策闸门（条件触发）

- 新增长槽 / 预算 > 0 / 换套路 / 不可逆动作 → 派 `R_decision`（+`red-team`）审 plan.draft。
- 例行动作（decisions.md 已授权）→ OPC 自审技术调整=none 放行。
- verdict：approve/approve_with_conditions → 定稿；need_more_data → 回 B0（≤2 圈）；reject → 归档。

## 第 4 拍：BUILD — 定稿 + 拆周 + 派发

1. 写 `marketing/plan.yaml`（过 schema 校验）+ `plan.md`（渲染 + 战略段）。
2. 拆本周 `marketing/weeks/<yyyy>-W<nn>.yaml`：slots_due(行动作+spec+owner+deliverable)+user_actions。
3. formal → 派 `marketing-cycle`；simulate → 出 would_do + 任务单停。

**出段闸门**：plan.yaml + weeks/<W>.yaml + gaps.md 三件齐 = 计划成立；**只有 plan.md = 未落地，作废**。

## 第 5 拍：CYCLE — 定期检查（每周 + 按需）

**这是解「只分析不干活」的核心**。每周跑 `marketing-cycle.yaml`：

| 步骤 | 谁 | 读 | 判 | 坑 |
|---|---|---|---|---|
| 5.1 拉数据 | R_data+R2 | keywords/verify/gsc/ga4/social | 逐槽 kpi 真实值（带 source+label）| 拿不到标 Unknown+null 进 data_gap，禁造数 |
| 5.2 逐槽裁决 | R_growth_planner | metrics vs plan.kpi | keep/scale/fix/kill + 数据证据 | 连续 2 期未达 kill → 强制 fix/kill；缺口无法测 → blocked_by_gap |
| 5.3 用户动作 | OPC | gaps.md + verdicts | 未解决阻塞级 → §User actions + 对话提示 | 禁埋报告 |

**裁决口径**：
- `keep`：达预期节奏，按计划推进；
- `scale`：超预期，加动作/预算（预算须用户批准）；
- `fix`：未达领先指标但未触 kill → 换词战场/换内容角度/换渠道，写回退原因；
- `kill`：触 kill 线 → 该槽下线或回 BUILD 换套路（过 decision）。

## 第 6 拍：CYCLE — 派工真落地 + 回流

按 `plan-orchestrator/references/skill-consumption.md` 矩阵派 ACTOR：

| 槽 | 派谁 | 真干活 | 产物 |
|---|---|---|---|
| traffic | R6_seo→R7_content | 挖词→排产→写页→发布→断言 | 公开 URL + verify/assertions |
| capture | R8_growth | 审计捕获面→上最小可行捕获(mailto+UTM/样章换邮箱) | capture-audit + 部署记录 |
| convert | R5_site | CRO/落地页/询盘通路（改码→R_obc_pm）| CRO 改动记录 |
| prove | R7_ugc | 真实 UGC 聚合 E-E-A-T | ugc-candidates |
| amplify | R_social_publish | ego 分发（须授权）| channel-status + 公开核验 |
| 工程 | R_obc_pm | 改 app/code/结账/模板 | eng_handoff |

每动作：一真子智能体 + subagent_id + 产物路径 +（formal）sha256 + 验收人≠执行人。**零落地且无 blocker = 本工作流失败**。

## 第 7 拍：CYCLE — 回流 + 调计划 + 收口

1. `marketing/ledger.jsonl` 记每动作 {slot, action, owner, subagent_id, artifact, result, observed_at}。
2. 有 fix/kill → 调 `plan.yaml`（v+1），写 `runs/<date>-cycle.md`（逐槽 verdict+落地+证据+下轮调整）。
3. 监督（R_supervisor 抽核）+ Money 报告（north_star 进度置顶）+ §User actions 对话提示。
4. OBC 验收：本周 due actions 有产物/公开 URL（或 blocked 明因）→ closed。

## 全程硬规（本 playbook 专属）

- **无画像不计划 / 无计划不派工 / 派工必落地 / 落地必回流**——四句话是纪律。
- **底层技能是材料**：任何技能调用都要答「服务哪个 slot 的哪个 kpi」；答不上 = 不做。
- **检查是硬节**：计划不是写完就完，每期必须对照钱效指标重判；不许「按计划发」装作推进。
- **缺口找用户要**：GSC/ESP/支付/预算/账号 → gaps.md + §User actions 对话提示；agent 能做的自己做，不许推给用户。
- **画像/计划全归档**：`~/.weline-ops/sites/<domain>/marketing/` 是唯一事实源，跨轮可查。
- **改码边界**：触及 app/code/结账/模板/路由 → 停，派 R_obc_pm，OPC 不直写。
- **必要时联日报/周运**：BUILD 选出的高意向词可直接喂 site-daily-ops 的选题源；CYCLE 数据可喂 weekly-ops 复盘，不重复跑。
