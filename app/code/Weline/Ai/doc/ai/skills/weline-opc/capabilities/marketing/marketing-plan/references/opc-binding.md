# marketing-plan 的 OPC 绑定（strategy narrative as a material under plan-orchestrator）

> 本文件说明外部通用技能 `marketing-plan`（吃 `~/marketing-plans/<slug>/` 的 fCMO 风格 13 段计划写作技能）
> 在 OPC 里**怎么被处理**：它是 `plan-orchestrator` 内核的 **ADVISOR 材料**——产战略叙事段落灌进 `plan.md` 叙述层，
> **不替代** `plan.yaml` 的结构化真身，**不独立产计划**，**不派工**。
> 权威消费矩阵见 `capabilities/marketing/plan-orchestrator/references/skill-consumption.md`。

## 1. 角色定位（硬）

| 项 | marketing-plan（本技能） | plan-orchestrator（内核） |
|---|---|---|
| 产物 | 13 段 markdown 战略计划（Notion 风格） | `marketing/plan.yaml`（增长槽+钱效指标+kill）+ `weeks/` + `gaps.md` |
| 输入 | `~/marketing-plans/<slug>/materials/` + 自建 intake | OPC 台账：persona-ref/psych-profile/keywords-ref/audit |
| 是否派工 | 否 | 是（派 ACTOR 真落地） |
| 是否检查 | 否（一次性交付） | 是（每期对照钱效指标重判） |
| OPC 里的位置 | ADVISOR（战略叙事） | 内核（唯一调度者） |

**禁**：让 marketing-plan 产出的 markdown 直接当 OPC 计划收口；OPC 的「计划成立」判据永远是 `marketing/plan.yaml` 存在且每 slot 完整。

## 2. 什么时候调用本技能（由 plan-orchestrator 决定）

仅当 `marketing-plan-build.yaml` 的 `MP_B1_DESIGN` 节点判定「需要 fCMO 级战略叙事」时：
- 新站/新品类首次做计划（需要 12 个月叙事、AARRR 全景、资金阶段解锁）；
- 用户明确要「一份可给投资人/合伙人看的战略计划」；
- 需要 13 段框架里的某些段（执行摘要、战略框架、90 天路线、12 月展望、衡量框架）作为 `plan.md` 的叙述骨干。

不适合时（例行增量、单槽调整）**不调用**——直接用 plan.yaml 结构 + 内核渲染的 plan.md 即可。

## 3. 输入转接（不新建 client 目录）

OPC 不复制画像到 `~/marketing-plans/` 制造双份漂移。调用本技能时把 OPC 台账作为 materials 灌入：

| marketing-plan 需要的 | 从 OPC 台账取 |
|---|---|
| 客户/产品概况 | `money-model.yaml` + `site-persona.md` §1/§2 |
| ICP / 人群 | `marketing/inputs/persona-ref.md`（§2 人群表） |
| 当前漏斗与数据 | `marketing/runs/<date>-metrics.json` + `keywords/keywords.json` |
| 已有/在途/卡点 | `marketing/inputs/gaps.md` + `decisions.md` |
| 工具栈 | `shared-context.md` §5 |

**做法**：把上述切片写到 `~/.weline-ops/sites/<domain>/marketing/inputs/marketing-plan-materials.md`（或临时目录），
让本技能以其为 materials 跑 INIT，**不**改本技能自身的 `~/marketing-plans/` 路径安全纪律（`[a-z0-9-]` slug、禁越界）。
产出 13 段 markdown → 取需要的段渲染进 `marketing/plan.md` 叙述层。

## 4. 输出回灌（叙述层，不改结构）

- 本技能产 `final_plan.md` → plan-orchestrator 抽取：执行摘要 / 战略框架 / 90 天路线叙事 / 12 月展望 / 衡量框架；
- 灌进 `marketing/plan.md`（人读摘要的叙述段）；
- **`plan.yaml` 的结构（slots/kpi/actions/weeks）由内核产，不由本技能产**——本技能说「应聚焦 X 渠道、三件大赌注」，
  内核把它翻译成具体 slot + kpi + 可派工 action，再校验 schema。

## 5. 冲突裁决

若本技能的战略叙事与内核的 plan.yaml 结构冲突（如技能建议重投付费广告，但钱效指标未达标/预算未批）：
**以内核 + decision 闸门为准**，叙事改写或标注「建议项，未进 plan」。

## 6. 调用模板（给 plan-orchestrator 的 MP_B1_DESIGN 节点）

```yaml
- id: MP_B1_NARRATIVE   # 可选节点
  role: R_growth_planner
  skills: [marketing-plan]
  when: 需 fCMO 级战略叙事（新站/新品类/投资人版计划）
  input: [{domain}/marketing/inputs/marketing-plan-materials.md]
  produce: [{domain}/marketing/inputs/narrative-sections.md]   # 13 段的叙事骨干
  usage: 渲染进 plan.md 叙述层；不产 plan.yaml 结构；不派工
  not: [replace_plan_yaml, dispatch_from_markdown]
```
