# 工作流树索引

| id | 文件 | 用途 |
|----|------|------|
| `project-run-through` | `project-run-through.yaml` | **给项目即跑通**：复用/补决策 → formal 执行 → 验收（禁停汇报） |
| `product-analysis` | `product-analysis.yaml` | 产品分析：情报→核数→选项→**决策闸门**→回交 OPC→执行子树 |
| `weekly-ops` | `weekly-ops.yaml` | 周运营轮转（可定时） |
| `site-operate` | `site-operate.yaml` | 接管/运营某站入口（跑通意图转 project-run-through） |
| `site-execute` | `site-execute.yaml` | 决策批准后的执行平行岗（formal 须落地） |
| `marketing-plan-build` | `marketing-plan-build.yaml` | **营销计划制定**：画像+需求心理+增长词+变现 → `marketing/plan.yaml`（机器真身）→ 周任务槽 → 缺口清单（口令「营销计划/增长计划」） |
| `marketing-cycle` | `marketing-cycle.yaml` | **营销计划周期执行**：每周检查钱效 → 派 ACTOR 真落地 → 台账回流 → 调计划（口令「跑营销计划/营销周期/增长复盘」） |
| `obc-eng-handoff` | `obc-eng-handoff.yaml` | OBC 项目经理整理需求 → 工程 PM；双层验收 |

跑通闭环（用户给站 + 要干活）：

```text
OPC
 └─ project-run-through (mode=formal)
     ├─ 复用 ≤72h approve* 或短跑决策
     ├─ 晋升 formal decision_record
     ├─ theme/柜内 → site-execute formal 落地
     ├─ 结账/框架 → R_obc_pm → eng
     └─ 验收证据 + Money 报告（executed=true|blocked）
```

产品分析闭环（简化）：

```text
OPC
 └─ product-analysis
     ├─ R0 上下文
     ├─ 钉问题
     ├─ INTEL ∥ R1 上网研报 + R3 需求信号
     ├─ R2 核数
     ├─ R4 选项（未拍板）
     ├─ R_decision 闸门
     │    ├ approve → site-execute（R5/R6/R7/R9…）
     │    ├ need_more_data → 回 INTEL
     │    └ reject → 归档
     └─ R12 归档
```

营销计划闭环（plan-orchestrator 内核 · 补「分析完不落地」的断点）：

```text
OPC
 └─ marketing-plan-build（画像+需求心理+增长词+变现 → plan.yaml → 周任务）
     ├─ B0 装上下文（money-model/persona/psych/keywords/audit 缺失即补采）
     ├─ B1 设计增长槽（traffic/capture/convert/retain/prove/amplify · 每槽 kpi+actions+kill）
     ├─ B2 决策闸门（新槽/大预算/换套路 → R_decision+red-team）
     └─ B3 定稿 plan.yaml + 拆 weeks/<W>.yaml + （formal）派 marketing-cycle
          ↓
 └─ marketing-cycle（每周 · 定期检查 → 派工落地 → 回流 → 调计划）
     ├─ C1 读计划 + 真实数据（逐槽 kpi）
     ├─ C2 逐槽判 keep/scale/fix/kill（连续 2 期未达 → 强制 fix/kill）
     ├─ C3 派 ACTOR 真落地（traffic/content/capture/convert/prove/amplify/工程）
     ├─ C4 ledger 回流 + 必要时调 plan.yaml（v+1）
     └─ C5 监督 + Money 报告 + §User actions（缺口找用户要，对话显式提示）
```
