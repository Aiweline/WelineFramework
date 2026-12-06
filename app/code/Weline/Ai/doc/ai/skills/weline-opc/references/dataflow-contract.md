# 数据流与调用链合同（严重）

OPC 必须能回答：**谁缺什么数据 → 调了哪个角色/技能/工具 → 产出了哪份报告 → 下游怎么消费**。  
禁止只交「角色看板摘要」而无中间产物与流转记录——否则无法验证 formal 会上线真操作。

## 总报告必有章节

在 §Money 之后必须有：

### § Dataflow（硬）

1. **数据需求表** `operator_data_needs`：运营角色要什么字段/指标（名称、用途、谁生产）  
2. **调用链** `invocation_trace`：有序步骤  
   `caller_role → callee_role → skill → tool_or_agent → command/证据 → artifact_path → status`  
3. **产物目录**：本 run `dispatch/` 下真实文件列表（研报、核验 JSON、交接包）  
4. **交接包** `handoff_*.json`：下游消费的字段快照（不是空指针）

缺 §Dataflow 或调用链无 `artifact_path` → 报告不合格，须同回合重写。

## 任务单增量字段（情报/分析/核数/运营消费方）

| 字段 | 要求 |
|------|------|
| `data_needs` | 本票要补的数据字段列表 |
| `invokes` | 调用的下游角色/技能（可空） |
| `consumes_artifacts` | 上游文件路径（相对 dispatch 或绝对） |
| `produces_artifacts` | 本票落盘文件（须真实存在或明确 planned 路径） |
| `handoff_to` | 交给谁 + 交哪些字段 |

## simulate vs formal（可验证性）

| | simulate | formal |
|--|----------|--------|
| 只读/柜内/已批准外网 | **鼓励真跑**并落盘研报 | 真跑 |
| 改站/发帖/收款 | 禁止 | 仅批准项 |
| 调用链 | 必须写清；真跑的标 `executed=true` + 命令痕迹 | 全部真跑节点写 progress |
| 未跑的外网 | `status=planned/blocked` + 拟 command；**禁止伪造 scrape 正文** | — |

## 最低中间产物（产品分析/站点运营类 run）

至少落盘：

- `01_operator_data_needs.json`  
- `02_invocation_trace.json`  
- `03_research_memo.md`（分析岗；有引用路径）  
- `04_peer_or_market_table.json`  
- `05_verified_facts.json` + `unverified_list.json`  
- `06_handoff_to_ops.json`（给站长/SEO/内容的可执行字段）  
- `07_ops_backlog_from_data.md`（运营如何用上述数据）  
- `08_red_ocean_evidence.json`（**凡涉及红海/拒卖团/拒某模式必须有**；见 decision-money.md）

有钱闸门时另加既有 `money_scorecard.json` / `proposed_decision_record.json`（须含 `red_ocean_evidence` 引用路径）。
