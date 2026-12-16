# 系统流程模板库（flow-templates）

> **这是什么**：OPC 的「系统默认流程模板」。它不是某条工作流树本身，而是**声明式蓝图**——
> 把「一类业务该用哪些角色/挂哪些工作流树/产哪些台账槽/哪些参数可调/智能体何时该推荐它」打包成可继承的模板。
> 其他组织、其他项目可以**从模板继承**，只改自己要改的部分（`override_points`），快速接入自己的流程。
>
> **三级继承**（详见 `capabilities/flow-template/references/template-schema.md`）：
> ```
> system（本目录，框架随版本走）
>   └─ org（组织定制：~/.weline-ops/orgs/<org>/flow-templates/<id>.yaml，inherits: system/<id>）
>        └─ project（项目实例：~/.weline-ops/sites/<domain>/flows/<id>.yaml，inherits: org/<org>/<id>）
> ```
> **物化后**：项目实例被「编译」成可跑的 workflow 树 + automation 排程 + 台账槽位（不复制工作流定义，只引用+覆写参数）。

## 新建流程的三种入口（用户视角）

| 用户想要 | 走哪条 |
|---|---|
| 「不知道用哪套流程，你推荐」 | **`flow-template` 推荐继承**：智能体读站点画像/money-model→给 top-N 模板+推荐理由→用户选→物化 |
| 「我要 A 流程」/「列出来我挑」 | **手动选择模板**：`flow_template.rb list` → `show <id>` → `instantiate` |
| 「都不合适，我从空白建」 | **从零**：以 `_base.tpl.yaml` 为骨架手写 org/project 模板 |

## 内置系统模板

| tpl_id | 对应工作流树 | 适用 | 产出台账 |
|---|---|---|---|
| `marketing-cycle` | `marketing-plan-build` + `marketing-cycle` | 需要画像+需求→计划→定期检查→落地→调计划的增长闭环 | `marketing/plan.yaml` 等 |
| `site-daily-ops` | `site-daily-ops` + `site-daily-social` | 每日内容+社媒自动运营 | `daily-ops/`、`reports/` |
| `weekly-ops` | `weekly-ops` | 周运营轮转/AARRR 复盘 | `ops/weekly-*` |
| `project-run-through` | `project-run-through` + `site-execute` | 给项目即跑通（决策→正式执行→验收） | `formal-changes/` |
| `product-analysis` | `product-analysis` | 产品/品类分析→决策闸门→执行 | `dispatch/*/decision_record` |
| `sentiment-watch` | `sentiment-watch` | 舆情监控 | `sentiment/` |
| `1688-product-import` | `1688-product-import` | 1688 找品→采集→翻译→网站导入→规格图原图→真机验收（默认流程名「1688产品导入」） | `flows/1688-product-import.yaml`、`profile/site-persona.md`、`dispatch/*/evidence_pack/` |

> 模板**不重复工作流定义**，只声明「组合哪些树 + 参数 + 何时推荐 + 可覆写点」。工作流树的权威仍在 `references/workflows/*.yaml`。

## 快速用法

```bash
# 列出系统模板
ruby ~/.agents/skills/weline-opc/capabilities/flow-template/scripts/flow_template.rb list
# 看某模板详情（含参数/适用/可覆写点）
ruby .../flow_template.rb show marketing-cycle
# 按站点推荐（读 registry + persona + money-model）
ruby .../flow_template.rb recommend --site changanhanfu.com
# 物化成项目流程（生成 sites/<domain>/flows/<id>.yaml + 接入说明，不改台账）
ruby .../flow_template.rb instantiate --tpl marketing-cycle --site changanhanfu.com --mode simulate
```

**推荐原则**：智能体给 top-N 必须附「推荐理由 + 站点画像依据 + 预计缺口」，用户拍板后才物化；禁止不征求直接覆盖已有流程。
