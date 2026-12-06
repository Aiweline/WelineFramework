---
name: flow-template
description: >
  系统流程模板接入能力。新建流程（组织级/项目级）时，可从系统模板库继承，改自己要改的部分接入成自己的流程；
  也可让智能体按站点画像/money-model 推荐 top-N 模板，用户挑一个继承；也可手动浏览模板清单选；也可从空骨架手写。
  三级继承：system（框架内置）→ org（组织定制）→ project（项目实例），最终物化成可跑的工作流树+automation+台账槽位。
  模板不复制工作流定义，只声明组合/参数/何时推荐/可覆写点，工作流树权威仍在 references/workflows/*.yaml。
  Use when 用户说 新建流程 / 流程模板 / 继承模板 / 流程接入 / 给这站/这组织配一套流程 / 推荐用哪套流程 / 复制某流程改成自己的 /
  flow template / inherit template / instantiate flow / process template.
metadata:
  version: 1.0.0
  layer: meta
  owner_role: R_flow_architect
---

# flow-template — 系统流程模板接入（继承 / 推荐 / 选择 / 物化）

> **一句话**：把「一套流程该用哪些工作流树、哪些角色、哪些可调参数、什么条件下该用、哪些点允许覆写」
> 固化成**声明式模板**，组织/项目**继承**它再改自己的部分，接入成一个可跑的项目流程。
> 这是「系统默认流程模板」层：模板是蓝图，工作流树是因，物化后才跑得起来。

## 0. 三级继承模型

```
references/flow-templates/<id>.tpl.yaml        layer=system   随框架版本走（内置 6 套）
        ↓ inherits: system/<id>
~/.weline-ops/orgs/<org>/flow-templates/<id>.yaml   layer=org   组织定制（改参数/加席位/加审核步）
        ↓ inherits: org/<org>/<id>
~/.weline-ops/sites/<domain>/flows/<id>.yaml        layer=project 项目实例（最深，锁定 + 引台账）
        ↓ 物化
  automation.yaml 排程引用 + 台账槽位 + （可选）项目本地 workflow 覆写副本
```

- **继承**：子级只写差异（`params` 覆写、`override_points` 列的节点/参数），未写的自动取父级；
- **不复制工作流定义**：模板 `workflows[].path` 指向 `references/workflows/*.yaml` 权威文件，物化只生成「引用+参数+台账槽」；
- **只增不删**：覆写走 `override_points` 白名单（安全改动清单），改白名单外要写理由（防误伤）。

## 1. 新建流程的三种入口（用户视角，硬）

| 用户意图 | 模式 | 怎么做 |
|---|---|---|
| 「不知道用哪套，你推荐」 | **推荐继承 mode=recommend** | 读站点 registry/persona/money-model/gaps → 智能体给 top-3 模板 + 推荐理由 + 站点画像依据 + 预计缺口 → 用户选 → instantiate |
| 「用 A 流程 / 列出来我挑」 | **手动选择 mode=manual** | `flow_template.rb list` → `show <id>` → 用户拍板 → instantiate |
| 「都不合适，从空白建」 | **从零 mode=scratch** | 以 `_base.tpl.yaml` 为骨架，写到 org 或 project 级 |

**纪律**：
- **推荐必须先问后物化**：给推荐是建议，用户不拍板不 instantiate、不覆盖已有 `flows/<id>.yaml`。
- **推荐必须带理由+依据**：每条推荐写「为什么这模板适合这个站（画像哪点/money-model 哪条）+ 落地还缺什么（gaps）」。
- 物化后的项目流程只是「接入口令 + 排程 + 台账槽」；真正执行仍由 OPC 调度对应工作流树，不另造一套引擎。

## 2. 运行（引擎脚本）

```bash
S=~/.agents/skills/weline-opc/capabilities/flow-template/scripts/flow_template.rb
ruby $S list                          # 列系统模板（tpl_id/title/applies 摘要）
ruby $S show   <tpl_id>               # 看模板全文 + 参数 + 适用 + 可覆写点 + 缺口
ruby $S recommend --site <domain>     # 按 registry/persona/money-model 打分推荐 top-N（附理由）
ruby $S validate <path.tpl.yaml>      # 校验模板结构（schema 必需字段/继承链/workflows 可解析）
ruby $S instantiate --tpl <id> --site <domain> [--org <org>] [--mode simulate|formal] [--dry-run]
                                      # 生成 sites/<domain>/flows/<id>.yaml + 接入说明；不改台账/不排程，只写声明
```

`instantiate` 做的事（**只写声明，不执行**）：
1. 解析继承链（system→org→project 合并，子覆父）；
2. 写 `~/.weline-ops/sites/<domain>/flows/<id>.yaml`（合并后的项目流程，含 params/vars/produces/gaps）；
3. 写 `~/.weline-ops/sites/<domain>/flows/<id>.README.md`（人类可读：怎么跑、缺口、下一步）；
4. 把 `requires_gaps` 并入 `~/.weline-ops/sites/<domain>/marketing/inputs/gaps.md`（若有 marketing 目录）；
5. **不**改 automation（排程需用户确认）、**不**跑工作流（那是 instantiate 之后的执行）。

## 3. 推荐引擎怎么打分（详见 references/recommendation.md）

信号（从台账取，缺则降权 + 记 gap）：
- `registry.json` 的 business_type / platform / active_ops_domains；
- `money-model.yaml` 的 model_id（决定 marketing/social 主次）；
- `site-persona.md` 的 §2 人群/§5 变现/§6 数据通道状态；
- `marketing/inputs/gaps.md`（GSC/GA4/ESP 缺失 → 相关模板降级为「先补数据」）；
- 用户意图关键词命中 `applies_when.intent`。

输出每条推荐：`{tpl_id, score, why(画像依据), gaps(落地前要补), fit(simulate可直接跑|需补数据|需补授权)}`。
**top-N=3**，最高分标「推荐」，其余标「备选」；全不匹配 → 建议从零（_base）。

## 4. 与其它层的关系

| 层 | 谁 | 关系 |
|---|---|---|
| 流程模板 | 本能力 + `references/flow-templates/` | 声明式蓝图（组合+参数+何时用） |
| 工作流树 | `references/workflows/*.yaml` | 模板引用的执行树权威；模板不复制其定义 |
| 角色树 | `references/role-tree.yaml` | 模板 `roles[].inherits_role` 引用角色；可 declare 自定义角色 |
| 自动化 | `references/automation.yaml` | 物化后由用户确认排程；模板自带推荐 cron 但不自动写入 |
| 台账 | `state/ledger-schema.md` | 模板 `produces[]` 对应台账槽位；状态机按槽位判断新鲜度 |
| 方法论 | `references/methodology.md` | 流程模板是「方法论 → 具体流程」的接入层；不改五段纪律 |

## 5. 开工硬读

1. 本文件 + `references/template-schema.md`（模板字段权威）
2. `references/instantiate-protocol.md`（物化+继承合并规则）
3. `references/recommendation.md`（推荐打分与输出格式）
4. `references/flow-templates/README.md`（内置模板清单）
5. `state/ledger-schema.md`（组织/项目台账目录）
