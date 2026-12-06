# OPC 架构：两棵树 + 一轮转（建议定稿）

> 用户称「OBC」= 本系统 **OPC**（`my-opc-os`）。  
> **分发形态**：Cursor 本地插件 `~/.cursor/plugins/local/my-opc-os/`（`.cursor-plugin/plugin.json` + skills/agents/commands/rules）。  
> **站点 = 项目**：如 PlayingInChina 只是 registry 里的一个项目；**具体怎么运营**由 OPC 技能树/工作流执行，不靠站柜手写百科。

## 你的思路哪里对

1. **OPC 是调度中心**，不是亲自做完所有分析的人。  
2. **角色绑定技能**要可配置、可遍历（树比扁平表更适合自动调度）。  
3. **决策也有流程**：分析岗捞数 → 结论 → 决策岗拍板 → 回到 OPC 再派执行岗。  
4. **网站框架怎么改**：Weline MCP / 柜内 docs 已够，OPC **少写站务百科**，只登记 `local_path` + 约束（如 theme-only）。

## 建议修正（比「一个大树塞所有东西」更稳）

不要把「组织能力」和「办事流程」揉成一棵树，否则调度器难自动跑。拆成：

| 树 | 文件 | 管什么 |
|----|------|--------|
| **能力树 Role Tree** | `role-tree.yaml` | 公司有哪些角色、每个角色挂哪些技能、输入输出契约 |
| **工作流树 Workflow Tree** | `workflows/*.yaml` | 某类事怎么轮转：节点=角色调用，边=交接物 |
| **自动化配置** | `automation.yaml` | 何时跑哪条工作流（cron / 接管 / 手动） |
| **证据政策** | `evidence-real-web.md` | 外网真搜真抓；**禁止造数** |
| **开域探索** | `workflows/domain-explore.yaml` + 技能 `internet-money-domain-explore` | 不知道做什么时先探赚钱路子 |

轮转（闭环）：

```text
OPC
 ├─ 选 workflow
 │    · 用户「给项目 + 跑通/干活」→ project-run-through（formal）★
 │    · 否则 product-analysis / weekly-ops / site-operate
 ├─ 按树走到「分析」节点 → 派 R1/R2/R3 → 收 evidence 包
 ├─ 走到「决策」节点 → 派 R_decision → 产出 decision 包（批准/驳回/带条件）
 ├─ 若批准 → 「执行」子树 site-execute
 │    · simulate → 任务单 + artifact_preview（不改站）
 │    · formal → 真正改主题/站柜 或 R_obc_pm→工程；写 formal-changes/
 └─ 归档 → 下一拍（或等定时器）
```

**决策岗是闸门**：未决策通过，执行岗不得 formal 改站/外发。simulate 仍要走完整树并写出每节点 would_do，且每张任务单必须带 **技能形 `artifact_preview`**（见 `ticket-contract.md`）——测试模式=「写出要交什么报告」，不是空壳步骤列表。

**跑通不是汇报**：用户要 OPC「自己跑通项目」时，调度必须进 `project-run-through`，以落地或 blocker 收口；把 simulate 总报告当交付 = 流程缺失（失败）。

**任务自持到完成（硬）**：用户选择组织团队，或任何任务涉及 OPC，OPC 自己挂 `*.watch.json`（`run_until_done=true`）并挂起 `task-own-loop`。后台约每 5 分钟巡检并回写 progress。员工做完只到 `awaiting_obc`；**OBC 监督通过（`obc_accept=pass`）才 `closed`**。禁止「汇报完等用户再喊」。仅用户明示暂停才可 `paused=true`。

**每任务 5min 监督（硬）**：上述后台巡检每拍先由 `R_supervisor` 看过程；站点优化取证顺序 **本站 → 站外 → 再动手**（`supervisor-5min.md` · `site-optimize-evidence-gate.md`）。无 `evidence_gate.pass` 禁止 formal 改站。完成票另由 `R_obc_pm` 监督。

## 一角色一真实子智能体（严重）

OPC **不是**宿主一个人换角色名写完全部产物。

| 谁 | 做什么 |
|----|--------|
| **宿主 = OPC** | 选树、开 `run_id`、派 `Task`、收交接、拼 §Money 总报告 |
| **子智能体 = 角色** | R1 投研、R2 核数、R4 产品、R_decision、**R_obc_pm**…各自独立 `Task`；写自己的 artifact |

### OBC 项目经理 vs 工程项目经理

| | OBC `R_obc_pm` | Weline `Team:项目经理:` |
|--|----------------|-------------------------|
| 归属 | OPC 插件 `my-opc-os` | **工程团队插件** `weline-engineering-team` + MCP 权威 |
| 输入 | 决策/数据/站项目 | `obc_eng_handoff` + SESSION |
| 输出 | 业务需求包 + 业务验收 | 技术施工调度 + 技术汇审（一席一真子智能体） |
| 完成 | 两侧 acceptance 都 pass | 同左 |

禁止：宿主假扮「R1 说…R_decision 判…」却无 `subagent_id`。  
`02_invocation_trace.json` 每步必有 `subagent_id`；缺则作废重跑。  

## 派单工具按宿主环境定（host_adapter · 硬）

「一角色一 Task」里的 **Task 是抽象动作**，不是固定工具名。派单前宿主必须先探明本环境有什么子智能体工具，用**真实存在**的那个：

| 宿主环境 | 派单方式 | 判定「真子智能体」的证据 |
|----------|----------|--------------------------|
| Cursor IDE | `Task`（`generalPurpose` 等） | Task 返回的 agent id |
| DSH 宿主（有 `subagent`/`subagent_fork` 工具） | 每个**角色**一次 `subagent` 调用（不可并行节点可同回合多调） | 工具返回的 subagent id，且该 id 在 `~/.dsh/sessions/<host-dir>/<id>/` 有真实会话文件 |
| 同时有 `spawn_teammate`/team 工具 | 优先 `spawn_teammate`（持久队友，可 resume 互聊），节点级单活用 `subagent` | teammate target + 会话文件 |
| 无任何子智能体工具 | **禁止开跑多角色工作流**；写 `status.executor=degraded` + `blocked_reason=no_subagent_tool`，只做单角色能完成的事并向用户说明 | — |

**判真三要件**（缺一 = 假扮，本轮作废）：
1. 派单工具返回了**独立的会话/agent id**（不是宿主自己的会话）；
2. 该 id 可独立回查（会话文件存在，首轮 prompt 是本角色的任务书，含角色名 + run_id + 工件路径）；
3. 角色产物落盘在 run 目录且带该 id 可追溯。

**禁止的假扮模式**（体感「一个智能体假装团队」的来源）：
- 宿主换前缀写「R1_research：…」的研报正文（没有独立会话 = 假）；
- 把宿主自己上一步的输出改个角色名记进 trace；
- `subagent_id` 填宿主自身会话 id 或编造的 uuid；
- 用同步工具调用（如直接跑 curl/bash）替代角色子智能体后，在 trace 里写成「R1 已完成」。
- 允许的例外：**OPC 调度员本人**的节点（load_context / 拼报告 / 写 trace）`subagent_id` 记 `null(dispatcher)`；
  **监督拍**若宿主无子智能体工具，按上表降级行，不得冒充。

工程团队（`weline-engineering-team`）的 `one_seat_one_agent` 同理适用本节工具判定。

## 外部 Chrome（GSC / 已登录站）

OPC 连用户本机已登录 Chrome：**只走 `chrome-devtools-mcp`**（命名空间 `user-chrome-devtools`），`select_page(bringToFront=false)`。  
禁止 AppleScript `activate` 抢焦点。见 `browser-chrome-devtools.md`。

## 和 Weline MCP 的边界

| 谁 | 负责 |
|----|------|
| **Weline MCP** | 框架硬规则、模块怎么改、主题/路由/验收 |
| **OPC** | 生意与站点运营节奏：派谁、用哪技能、决策轮转、报告 |
| **站柜 `{local_path}/opc/`** | 该站运转报告与任务单（少放框架教程）；例 `websites/<site>/opc/` |
| **框架仓 `dev/opc/`** | 无站/跨站/框架级调度产物；**禁止**仓库根 `opc/` |

落点细则见主 `SKILL.md`「报告落点」。`dev/opc` 与 `dev/session`、`dev/team`、`dev/tmp` 同属 ephemeral 开发工作区，不进模块文档。
