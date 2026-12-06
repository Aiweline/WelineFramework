---
name: plan-orchestrator
description: >
  OPC 营销计划编排内核（顶层调度，不是底层文案技能）。把「站点画像 + 用户需求心理 + 变现路径 + SEO 增长词」
  编译成一份可执行的营销计划（marketing/plan.yaml），再把它分解成每周可派工的任务槽（traffic/capture/convert/retain/prove），
  按钱效指标定期检查、真实落地（写内容/发页/上捕获面/派工程），并把执行结果回流到台账、驱动下一轮计划调整。
  缺什么（账号/凭证/GSC/ESP/支付）就列成 user-action 找用户要；画像/需求/计划全部归档到站点台账。
  底层技能（seo/content/social/marketing/decision）只是本内核编排的材料——内核决定做什么、为什么、按什么指标验收、怎么落地。
  Use when 用户说 营销计划 / 增长计划 / 怎么增长 / 给站定制营销 / 分析画像后做计划 / 营销方案落地 / 增长复盘 / 计划检查 / 营销周期 /
  marketing plan / growth plan / build the marketing plan for this site.
metadata:
  version: 1.0.0
  layer: orchestrator
  owner_role: R_growth_planner
---

# plan-orchestrator — 营销计划编排内核（顶层，不是文案技能）

> **一句话**：本技能是 OPC 的「增长参谋部」。它**不亲自写文案/挖词/发帖**——它把画像、需求、变现、增长词
> **编译成计划**，把计划**分解成每周任务槽**，**定期对照钱效指标检查**，**派真实子智能体去落地**，
> 再把落地结果**回流台账驱动下一轮**。底层 `capabilities/` 里的技能都是它编排的材料。
>
> **与 `marketing/marketing-plan` 的分工（硬）**：`marketing-plan` 是**外部 fCMO 风格的通用 13 段计划写作技能**
> （吃 `~/marketing-plans/<slug>/`，面向咨询交付）。本内核是 **OPC 原生、站点台账驱动、可落地可检查** 的计划引擎——
> 它**可以直接调用** `marketing/marketing-plan` 产「战略叙事章节」，但计划的**机器真身是 `plan.yaml`**（结构化、有 owner/指标/槽位/落地动作），
> 不是一份 markdown。见 `references/skill-consumption.md`。

## 0. 内核在 OPC 里的位置（为什么需要它）

OPC 现有能力是「原子技能 + 日更流水」：
- `site-daily-ops` 每天「挖 5 痛点→写 5 篇→看图→优化」，**没有上层计划约束它为什么做这些、做完离赚钱还差什么**；
- `weekly-ops` 有 AARRR 台账和实验槽，但**不产出可执行的增长计划**，也不把计划分解到天/周；
- `marketing-plan` / `launch-strategy` / `gtm-saas` 是**孤立可选技能**，没有工作流调用它们、没有产物落盘位、没有执行反馈。

结果：分析做了、日报写了，**但没有一条「画像→需求→计划→派工→落地→检查→调计划」的闭环**。
本内核就是补这条闭环的**顶层编排层**。

```
权威分层（冲突时上层压下层）：
  methodology.md（五段式总纪律）
    └─ plan-orchestrator（本内核：把五段式里的「计划桥」做成可执行引擎）
         ├─ workflows/marketing-plan-build.yaml   （建计划：画像+需求→plan.yaml→周任务分解）
         ├─ workflows/marketing-cycle.yaml        （跑计划：检查→派工→落地→回流）
         └─ capabilities/*（底层材料：挖词/写作/发布/捕获/审计/决策——被内核消费，不反过来指挥内核）
```

## 1. 计划 ≠ 文档。计划的机器真身是 `plan.yaml`（硬）

一份「营销计划」在 OPC 里必须落盘为结构化文件，才有 owner、指标、槽位、落地动作、检查点：

```
~/.weline-ops/sites/<domain>/marketing/
├── plan.yaml                 # ★ 计划真身（machine-readable，schema 见 references/plan-schema.md）
├── plan.md                   # 人读摘要（由 plan.yaml 渲染，可附 marketing-plan 战略章节）
├── inputs/
│   ├── persona-ref.md         # 引用 site-persona.md（不复制，记 as_of）
│   ├── psych-profile.json     # 需求心理（JTBD/痛点阶梯/objection；来自 deep-research 或本内核补采）
│   ├── keywords-ref.json      # 引用 keywords/keywords.json 的 TOP 增长词切片
│   └── gaps.md                # ★ 缺什么找用户要（账号/凭证/数据源/预算），每条挂 user-action
├── weeks/
│   └── 2026-Wnn.yaml          # 每周任务槽分解（从 plan.yaml 的 90 天里程碑拆到周）
├── runs/
│   └── <date>-cycle.md        # 每轮检查记录（对照钱效指标→做了什么→学到什么→改了什么）
└── ledger.jsonl               # 计划执行流水（谁/何时/哪个槽/产物/结果）
```

**禁止**只交一份 markdown 计划就收口——没有 `plan.yaml` + `weeks/` + `inputs/gaps.md` = 计划未落地，作废重做。

## 2. 计划的骨架：增长槽 + 钱效指标（不是动作清单）

计划的核心是**增长槽（growth slots）**，每个槽回答「服务钱环哪一环」。标准槽位（见 `plan-schema.md`）：

| 槽 | 服务钱环 | 主指标（钱效） | 常用底层材料 |
|---|---|---|---|
| `traffic` | 让陌生人进来 | 自然点击/收录页/词库占位 | seo/keyword-miner · content-planner · seo-writer · blog-writer |
| `capture` | 把冷流量变资产 | 邮箱订阅/询盘数 | marketing/sales-enablement · landing 捕获面 · content 捕获 CTA |
| `convert` | 资产变钱 | 询盘→订单/客单 | marketing/saas-landing-page · pricing · website-audit(CRO) |
| `retain` | 留下继续买 | 复购/留存 | marketing/churn-prevention · email lifecycle（有则用） |
| `prove` | 让转化可信 | UGC/E-E-A-T/评论 | R7_ugc · social-proof · review 聚合 |
| `amplify` | 放大已验证爆款 | 社媒→站引流/爆款率 | social/* · cross-platform-repurposing |

**每个槽必须有**：owner 角色、钱效指标（Measured/Estimated/Unknown）、本周动作（可派工）、验收方式、kill 线。
**动作量（发文数/发帖数）是反指标，不进 north_star**（见 `playbooks/money-models/*` 的钱效指标段）。

## 3. 三步内核循环（建立 → 检查 → 调整）

```
① BUILD（建计划）     workflows/marketing-plan-build.yaml
   画像/需求就绪(或补采) → 选增长槽配比 → 配钱效指标+kill线 → 拆 90 天里程碑 → 落 plan.yaml → 拆本周 weeks/<W>.yaml
        ↓                                              ↓ 缺账号/凭证/数据 → inputs/gaps.md + user-action 找用户要
② CHECK（定期检查）    workflows/marketing-cycle.yaml（每周定时 + 按需）
   读台账真实数据(GSC/GA4/词占位/UGC/询盘) → 对照每槽钱效指标 → 判 keep/scale/fix/kill → 记 runs/<date>-cycle.md
        ↓
③ EXECUTE + FEEDBACK（按判派工 + 回流）
   keep/scale → 派执行岗真落地（写页/发内容/上捕获面/派工程）→ 产物落盘+watch
   fix/kill   → 回 BUILD 调槽位/换词战场/换套路（写明回退原因，最多 2 圈）
        → ledger.jsonl 回流 → 下一轮 CHECK 闭环
```

**检查是硬节的**：每个槽的钱效指标新一期数据到达（周）必须重判；连续 2 期未达 kill 线的槽 → 强制 fix/kill 决策，
不许「继续按计划发」装作在推进（这正是当前「只分析不干活」的病根）。

## 4. 底层技能怎么被消费（索引 · 详见 references/skill-consumption.md）

内核**只编排、不重写**底层技能。消费方式三类：

1. **输入材料**（内核读它们产出的台账文件）：`site-persona.md`（画像）、`psych-profile.json`（需求心理）、
   `keywords/keywords.json`（增长词）、`audit/*.json`（站缺陷）、`evidence/*`（数据）。
2. **动作执行者**（内核派角色调技能真干活）：seo 链写页、content 链写文、social 链分发、marketing/sales 链做捕获与转化、R_obc_pm 派工程。
3. **可选咨询**（内核让 `marketing/marketing-plan` / `gtm-saas` 产战略叙事段落，灌进 `plan.md` 的叙述层，但**不替代 plan.yaml 的结构化真身**）。

**禁止**：让底层技能反过来决定计划、或绕过计划直接派发（绕过 = 回到「日更流水无主线」）。

## 5. 缺什么找用户要 + 画像归档（硬）

- **数据源缺口**（GSC 未授权/GA4 无属性/无 ESP/支付未配/无社媒账号）→ 写 `inputs/gaps.md`，
  每条 `[谁做] 动作 — 为什么 — 影响哪个槽 — 预计耗时`，并**并入 cycle 报告 §User actions 在对话里显式提示**（禁埋报告）。
- **画像归档**：画像 `site-persona.md`、需求 `psych-profile.json`、计划 `plan.yaml`、每轮 `runs/` 一律落站点台账
  `~/.weline-ops/sites/<domain>/marketing/`，跨轮可查；`inputs/persona-ref.md` 只引用不复制，记 `as_of`。
- **缺口变任务是纪律不是借口**：gaps 里每条必须挂到某个动作或某次用户动作，禁挂空装饰。

## 6. 开工硬读

1. 本文件 + `references/plan-schema.md`（plan.yaml 字段权威）
2. `references/skill-consumption.md`（底层技能编排矩阵——每个槽派什么技能、读什么、写什么）
3. `references/inputs-gaps.md`（缺什么找用户要的清单模板 + 画像归档规范）
4. `../../_shared/output-contract.md` + `../../metrics/aarrr-website-metrics/SKILL.md`（钱效指标口径，禁造数）
5. `state/ledger-schema.md`（站点台账后 `marketing/` 槽位）
6. 站点 `site-persona.md` / `opc/daily-ops/config.json` / money-model.yaml（套路决定槽位配比）

## 7. 与其他计划的边界

| 问题 | 谁答 | 本内核怎么用 |
|---|---|---|
| 这站跑哪条赚钱套路？ | `money-model.yaml` + methodology §0 | 套路决定增长槽主次配比（seo 型→traffic 主；social 型→amplify 主） |
| 用户为什么买/不买？ | `psych-profile.json`（deep-research 产出） | 决定 capture/convert 槽的文案角度与 objection 对策 |
| 该挖哪些词？ | `keywords/keywords.json`（keyword-miner） | traffic 槽直接取 TOP 增长词当本周选题 |
| 计划的战略叙事怎么写？ | `marketing/marketing-plan`（可选） | 灌 `plan.md` 叙述段，不改 plan.yaml 结构 |
| 单次上线/发布怎么做？ | `launch-strategy` / `site-daily-social` | 作为 amplify 槽下的战役执行材料 |
| 该不该做这件事？ | `decision-money` 闸门 | 新槽/大预算/不可逆 → 先过 R_decision |

变。内核是「总参谋 + 总调度 + 总检查」，原子技能是「部队」。
