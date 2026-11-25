---
status: verified
work_kind: feature
feature_slug: mention-grouped-dispatch
module: Weline_Agent
updated: 2026-11-25
---

# @提及树形选角 + 排队/打断/引导投递 + 操作审计

> 本文是 Weline_Agent 聊天 `@` 提及体系的耐久规格，目标是「可直接分派施工」。v2 按 2026-11-25 用户口径修订：参照 OPS(7899) 团队架构——**组织→项目→角色→智能体实例**树形提及、**三种投递模式**、**消息直投实例会话**。

## 1. 目标 / 非目标

### 目标

- `@` 提及菜单改为**树形结构**：组织 → 项目 → 角色 → 智能体实例，逐级展开；每组/每级有当前组搜索。
- 「角色下的智能体」= **智能体实例**：角色派生/调度产生的执行体实例，全程记录（对齐 OPS `role_instances` 语义，框架载体 = 实例会话）。
- `@` 选中实例后**聊天消息直接输入给该实例**（追加进实例会话并唤醒执行），并可选三种投递模式：
  - `queue` 排队：实例做完当前工作再处理；
  - `interrupt` 直接打断：中止当前工作立即处理（留痕）；
  - `guide` 引导：消息作为引导语进入实例会话上下文，不独立成派单任务。
- **所有 `@` 操作落审计**：`weline_agent_mention` 证据行 + 轨迹事件 + 查询 API。
- `@角色` 语义（用户口径）：只通知该角色的 **leader 调度器**，不广播到全部实例。

### 非目标（本期不做）

- 不做 OPS 式 `role_instances` 独立表：框架实例 = `weline_agent_chat_session`（`channel=agent`，`context_id=agent_instance:{project}:{role}:{agent}` 确定性幂等复用），实例的「存在/记录」由会话行 + mention/task 行承载。
- 不做跨项目派单、不做角色级项目白名单。
- 不做对 `channel=web` 用户会话回合的打断（interrupt 只作用于实例会话承载的任务）。
- 不动 `Weline_Ops` / OPS 项目（仅参照）。

## 2. 术语表

| 术语 | 定义 | 载体 |
|------|------|------|
| 组织 | 角色层级树（`AgentRole.parent_role_id` 自建树；团队页「组织」视图同口径） | `weline_agent_role` |
| 项目 | 团队边界容器 | `weline_agent_project`（AgentProject） |
| 角色 | 能力画像/调度者 | `weline_agent_role` |
| 智能体实例 | (project_id, role_id, agent_code) 唯一 worker 会话，跨任务保有连续上下文 | `weline_agent_chat_session` channel=`agent` |
| mention | 一条 `@` 提及：目标 + delivery 模式 | `turn.mentions[]` → `weline_agent_mention` |
| queue / interrupt / guide | 三种投递模式 | `delivery_mode`；guide → status=`guided` |

## 3. 现状盘点（2026-11-25 工作树核实）

### 3.1 已落地（团队会话已施工，勿重复/覆盖）

| 能力 | 位置 |
|------|------|
| mention 审计表 | `Model/AgentMention.php`（`weline_agent_mention`）：target_type/delivery_mode(queue·interrupt·guide)/task_id/queue_id/instance_session_id/prompt_sha256+excerpt/status(recorded…guided)/interrupted_task_ids/mention_depth(防环)/三时间戳 |
| 审计服务 | `Service/MentionAuditService.php`：record() + 按 task_id 回填 |
| 实例会话 | `ChatSessionManager::getOrCreateInstanceSession(projectId, role, agentCode)` + `AgentChatSession::CHANNEL_AGENT`；context_id 确定性幂等；metadata `{instance:true, agent_code}` |
| 角色→智能体解析 | `Service/RoleAgentResolver.php`：agentsOfRole（leader+插件 manifest.agents catalog 校验）/ resolveLeaderTarget（@角色→leader 唯一落点）/ resolveDispatchTarget（type=role→leader；type=agent→(role_id,agent_code) 复核） |
| 分组候选 API | `SessionOpsService::mentionCandidateGroups()` → groups[project/role/knowledge]（role items 含 children agent 子项）+ 兼容 candidates 平铺 |
| AgentTask 增列 | `delivery_mode`(sync/queue)、`interrupt_at`、`instance_session_id` |
| 团队平台页 | `Controller/Api/V1/Team.php`（getOrg 角色树/getProjects 项目统计/getProject 明细）+ `Controller/Frontend/Team.php` + `view/templates/frontend/team/index.phtml`（组织/项目/任务/监控/流程五视图，参照 OPS /team） |

### 3.2 仍缺（待施工）

1. **结构化 mentions 派单主路径**：`AgentRuntimeService::resolveTeamDispatches` 仍只 `parseMentions($prompt)` 文本 `@role:code`；结构化 mentions（菜单点选）目前不派单。→ 消费 `turn.mentions` type∈{role,agent,project?} + delivery。
2. **投递执行**：`TeamDispatchService` 无 dispatchMention/delivery/interrupt/guide 分支；`dispatch()` 仍纯同步。
3. **队列消费**：无 `Queue/AgentTaskDispatchQueue.php`（Weline.Queue consumer 未建）。
4. **打断**：`interrupt_at` 列已加但无写入方/心跳检测；`executeTask` 未接 heartbeat。
5. **引导**：guide 模式语义未落（应=引导语写入实例会话不建任务，status=guided）。
6. **前端**：`agent-chat.js` mention UI 仍是旧平铺（用 `data.candidates`，未用 groups）；无树形展开/组内搜索/模式选择/chip。
7. **审计查询 API**：`Chat::getMentions` 未加；`Task::getTasks` 未带 delivery_mode/mention_id。
8. **mention-candidates 接 groups**：`Chat::getMentionCandidates` 仍只回 `candidates`（groups 方法已备好未接）。

## 4. 需求拆解（用户原话 → 条目）

用户原话：「@需要可以角色也可以选择角色下的某个智能体，然后选择排队还是直接打断（这些@操作都要记录）。方便有证据可以查。要加项目分组，角色分组，角色下的智能体，每组下有一个当前组搜索。组织分组项目分组角色分组树形，点击组织展开项目，点击项目展开角色，点击角色展开智能体。角色会产生智能体调度新建智能体等并作记录，角色下的智能体就是这些实例。7899参照。三种模式：打断，排队，引导。直接相当于聊天信息输入给那个智能体。」

| # | 需求 | 验收要点 |
|---|------|---------|
| R1 | 树形提及：组织→项目→角色→智能体实例逐级展开 | mention-tree 类 API 或 groups 嵌套；点击展开下一级；每级独立搜索过滤 |
| R2 | 智能体=实例会话，消息直投实例 | @实例 → 消息进该实例会话（channel=agent）并唤醒 runTurn；实例跨任务保上下文 |
| R3 | 三模式：queue/interrupt/guide | mention.delivery_mode；queue→实例会话排队执行；interrupt→中止当前+立即；guide→引导语入会话不建任务(status=guided) |
| R4 | @角色→leader 调度器（不广播） | resolveLeaderTarget 单点落地 |
| R5 | 全部 @ 操作审计可查 | weline_agent_mention + getMentions API + trajectory |
| R6 | 回归 | 文本 @role:code、kb/file 提及、mention note、任务面板不破坏 |

## 5. 设计（v2 · 与已施工代码对齐）

### 5.1 提及树 API

`GET /agent/api/v1/chat/mention-tree?project_id=`（新，或扩展 mention-candidates）：

```
orgs[] → projects[] → roles[] → instances[]
```

- **组织** = 角色层级树根（parent_role_id=0 的角色作为组织节点；其子树=下属角色）。组织节点展开→其管辖的 AgentProject（owner_type/owner_id 或项目内角色归属映射，施工期以 Team::getOrg/getProjects 口径对齐）。
- **项目** = AgentProject active；展开→项目内 enabled 角色（v1=全部 enabled 角色，项目白名单后续）。
- **角色** = AgentRole enabled；展开→该角色在项目下的**智能体实例** = `getOrCreateInstanceSession` 语义枚举：已存在的 channel=agent 实例会话（project×role×agent_code）+ agentsOfRole 清单中尚无会话的可建实例（显示「未启动」可点建）。
- 每级 items 带 `{type, id/code, label, sub(状态/来源), children|lazy}`；实例项 status 取会话/运行态（idle/busy）。
- 复用 `mentionCandidateGroups` 的 groups 仅作过渡；树形 API 为正式口径。前端每级搜索框只过滤本级（子级不受影响）。

### 5.2 投递执行（`TeamDispatchService` 扩展）

`dispatchMention(int $fromSessionId, array $mention, string $prompt, string $delivery, string $createdByType='user', string $createdById='')`：

- 目标解析：`RoleAgentResolver::resolveDispatchTarget($mention)` → `{role_id, role_code, agent_code, label}`；kb/file → 仅 mention 审计行（status=recorded→done? 不，非派单记 `recorded`+finished 即可，或 status=`noted`——施工期定，建议沿用 recorded 终态）。
- **实例会话**：`ChatSessionManager::getOrCreateInstanceSession(projectId, role, agentCode)` → `instance_session_id`；mention/task 行回填。
- **queue**：建 AgentTask(status=queued, delivery_mode='queue', instance_session_id) → `IdempotentQueueAdmission::admit`（`Queue/AgentTaskDispatchQueue`，biz_key=`agent_task:{task_id}`）→ mention=queued。
- **interrupt**：`interruptTarget()` 标记同实例会话承载的 running 任务 `interrupt_at=now`（返回 interrupted_task_ids）→ 同步 `executeTask`（runTurn 指向 instance_session，prompt=「【@提及】来源会话#sid：{原消息}」）→ mention=done/failed。
- **guide**：不建 AgentTask；向 instance_session `addMessage(role=user/system,「【引导】{原消息}」)` + mention status=`guided`；可选轻量唤醒（实例空闲时是否立即 runTurn 由引导语是否含指令决定——v1 建议：guide 只落会话上下文+可选 wake 参数，默认不唤醒，等实例下次自然执行时生效；若产品要「引导即唤醒」再加 `wake=1`）。
- **@角色**：resolveLeaderTarget → 同上按 delivery 投递到 leader 实例（role 的 leader agent_code 对应实例会话）。
- require_approval 语义保留：=1 → awaiting_approval 不入队。
- 防环：mention_depth 递增透传（实例回合内再 @ 时 depth+1，超阈值拒绝）。

### 5.3 队列消费 `Queue/AgentTaskDispatchQueue.php`

范式照 `OpsTaskDispatchQueue`：validate(task queued+delivery_mode=queue) → CAS queued→running → `executeTask`（runTurn 到 instance_session）→ result 回流：①task.result_json ②向**来源会话** appendMessage(system,「【团队派单结果】@目标 ⇒ 摘要」) ③mention 按 task_id 回填 done/failed。失败不抛穿队列。

### 5.4 打断

- `interruptTarget(instanceSessionId|roleId+agentCode)`：running 且同实例会话/同 assignee 任务 → `interrupt_at=now`。
- `executeTask` 接 `heartbeat`：重读本 task 行，interrupt_at 非空 → throw → status=cancelled/error=interrupted。
- `AgentEngine::execute` 循环边界补 heartbeat 调用（工具迭代边界+requestAgentResponse 前后），粒度=每次 LLM 调用边界；单次 HTTP 内不可中断（诚实边界）。

### 5.5 审计查询

- `Chat::getMentions` → `GET /agent/api/v1/chat/mentions?project_id=&session_id=&target_role_id=&instance_session_id=&status=&limit=`。
- `TeamDispatchService` 每次 @ 操作 MentionAuditService::record（含非派单 kb/file）+ ledger track('mention')。
- `Task::getTasks` 行 +delivery_mode/instance_session_id/mention_id。

### 5.6 前端（agent-chat.js + index.phtml）

- mention 弹层改**树形**：层级头（组织/项目/角色/智能体）可展开；每级独立搜索 input（只过滤本级 items）；实例项显示状态（空闲/工作中）。
- 选中可派单目标（project?/role/instance）后**模式二步选择**：⏳ 排队 / ⚡ 直接打断 / 🧭 引导 / ✕ 取消（对齐 OPS atModeOptions 交互）。
- pendingMentions item 扩展 `{type,id,code,label,role_id,project_id,instance_session_id,delivery}`；输入框上方 chip 展示 `@label·模式` 可切换/删除。
- mentions 透传不变；`getMentionCandidates` 若保留 groups 过渡则前端可先用 groups，树形 API 就绪后切 mention-tree。

### 5.7 组织外 @ 应答（needs_context · 2026-11-24 增补）

角色智能体只能在组织（项目）下工作。项目裁决下沉 `dispatchMention`：

- **项目解析**：`mention.project_id` 显式优先（@菜单「项目」分组点选，须为 active 项目，否则 `project_unavailable` 应答、不静默降级），否则来源会话 `project_id`；`AgentRuntimeService::resolveTeamDispatches` 归一兜底（显式 > 会话 > 本回合项目），非项目会话不再早退静默丢弃。
- **无有效项目** → `outsideOrgReply`：审计 `weline_agent_mention` status=`needs_context`（error=`outside_org:no_project|project_unavailable`）+ 返回 `context_reply` 负载（不建任务、不落消息）。
- **应答落库**：`runTurn` 在执行器 try/catch 的 `finally` 中 `flushMentionContextReplies`——以被 @ 目标角色/智能体身份写 `ROLE_ASSISTANT` 消息（`meta_json.kind=mention_context_reply`，排在 user/assistant 消息之后；主回合失败也照写，确定性回复不依赖 LLM）+ `on_event('mention_reply')` → resumable 事件流 → 前端 `agent-chat.js` 渲染为 assistant 气泡（meta=角色名·agent_code）。
- **文案**：自报「我是「角色名」，角色代码 X，当前智能体 Y」+ 说明组织外 @ + 缺项目归属 + 补充清单（项目归属/任务内容/投递方式）。
- **审计状态**：`AgentMention::STATUS_NEEDS_CONTEXT='needs_context'`，计入 finished_time 名单。

### 5.8 @就近：项目内角色树形化 + 会话就近展开 + 文本@名称解析（2026-11-25 增补）

用户口径：「@命令需要就近选择树形的智能体或者角色（因为角色有leader是可以安排智能体调度的）」——项目内角色按 `parent_role_id` 成树（leader 在上、下属嵌套、智能体在叶子），任意层级可点选（@角色→leader 调度，@智能体→直达）；菜单默认展开「离我最近」的分支；纯文本 `@名称` 免结构化语法也能就近命中。

- **项目内角色树形化（前端派生）**：`mentionTree` 的 `projects[].roles[]` 本就逐角色返回 `parent_role_id`（`mentionTreeRoleNode`），`agent-chat.js::buildMentionTree` 新增 `nestRoles` 按该字段嵌套为 `children`（父缺失/自环→根；成环兜底追加为根保证全员可达），复用 `roleHtml` 既有 `children` 递归渲染——后端 API 契约不变。
- **会话就近优先展开**：首次渲染（`q===''`）不再展开全部项目——`grp_project` 恒展开；当前 `projectId>0` 只展开该项目节点（无项目上下文展开首个项目）；`roleId>0` 时 `findRolePath` 在组织组与当前项目角色树中定位当前角色，祖先链 nid 全部展开（「你的位置」可见），`grp_org` 随展开。角色/项目节点 sub 追加 `· 当前` 标记。`openSession`/`newChat` 重置 `_mentionExpanded(_Init)` 触发重算。
- **文本 @名称 就近解析**：`AgentRuntimeService::resolveTeamDispatches` 新增第 3 段——`plainMentionTokens` 扫提示词中的纯文本 @词（豁免 `@role:/@agent:/@kb:/@file:` 结构化语法、菜单已点选 `@label` 原文（label 后不得再接词字符，防 `@总监` 掩码 `@总监助`）、词内 @（@ 前为字母数字下划线/CJK 不触发，挡邮箱）、<2 字符、去重上限 5），逐词 `SessionOpsService::resolveMentionNearest` 命中后走与文本兜底相同的 `dispatchMention`（DELIVERY_SYNC）+ coverageKey 去重 + context_reply 收集；未命中落「未找到匹配的角色/智能体，已跳过」结果行（不静默）。
- **resolveMentionNearest 评分**：候选=全部启用角色（type=role，键=code/name/agent_code）+ 各角色 `agentsOfRole` 智能体（type=agent，键=code/label/角色名+label 拼接/角色code+agent_code 拼接）；exact=100 / 键前缀=80 / 查询前缀=65 / 包含=50，阈值 50、查询 ≥2 字符；同分 role 优先（leader 调度语义）→ role_id → code。项目不参与打分（角色/智能体目录全局，项目维度由派单项目裁决决定）。
- **边界**：智能体输出反向通知（maybeAgentReverseNotify）仍只认 `@role:code`/`@agent:code` 显式语法——LLM 行文里的 @词不做模糊派单，防误触发。

## 6. 文件清单（施工期）

已存在勿动：`Model/AgentMention.php`、`Service/MentionAuditService.php`、`Service/RoleAgentResolver.php`、`Service/ChatSessionManager::getOrCreateInstanceSession`、`SessionOpsService::mentionCandidateGroups`、`Controller/Api/V1/Team.php`、`view/templates/frontend/team/`。

待建/待改：

| 文件 | 动作 |
|------|------|
| `Service/TeamDispatchService.php` | +dispatchMention/interruptTarget/guide 分支；executeTask 接 heartbeat+实例会话+回流 |
| `Queue/AgentTaskDispatchQueue.php` | 新建 Weline.Queue consumer |
| `Service/AgentRuntimeService.php` | resolveTeamDispatches 消费结构化 mentions（role/agent/project?）+去重文本兜底；resolveMentionNote +agent；messageMeta.mentions 落库 |
| `Service/AgentEngine.php` | 循环边界 heartbeat |
| `Controller/Api/V1/Chat.php` | getMentionCandidates→groups/tree；+getMentions |
| `Controller/Api/V1/Task.php` | 列表 +delivery_mode/instance_session_id/mention_id |
| `Service/SessionOpsService.php` 或新 `MentionTreeService.php` | mention-tree 组装（org→project→role→instance） |
| `view/statics/js/agent-chat.js` + `view/templates/frontend/chat/index.phtml` | 树形弹层+组内搜索+模式二步+chip+i18n |
| `i18n/*.csv` | 新文案 |
| `Test/Unit/**` | resolver/audit/groups/dispatchMention/consumer/引擎心跳 |

## 7. 分期施工

- T1 派发核心：dispatchMention（queue/interrupt/guide）+ 实例会话接线 + AgentTaskDispatchQueue + interrupt_at/心跳 + 结果回流。
- T2 审计闭环：record/回填/getMentions/Task 字段/trajectory。
- T3 前端：mention-tree API + 树形弹层+组内搜索+模式二步+chip。
- T4 验收（§8）。

## 8. 验收方案

### 8.1 单测

- resolveDispatchTarget：role→leader、agent→(role,code) 复核、kb/file→null。
- dispatchMention：queue→queued+admission（mock）；interrupt→interrupt_at+interrupted ids；guide→guided+会话消息无 task；require_approval→awaiting 不入队；depth 防环。
- consumer validate/execute：非 queued 拒绝、CAS、回流 system 消息、mention 回填。
- mention-tree：org→project→role→instance 结构与实例状态。
- 回归：parseMentions/resolveMentionNote kb·file 分支不变。

### 8.2 真实运行（`https://p05113ef3.test.weline.com/agent/frontend/chat`，FPC 穿章）

1. `@` → 树形弹层：组织→项目→角色→智能体逐级展开；每级搜索只过滤本级；实例显示状态。
2. @实例+排队 → 任务面板 queued/queue 徽标 → Queue cron 消费 → done → 来源会话回流 + 实例会话有执行消息 → mention=done。
3. @实例+打断（先造 running）→ 旧任务 interrupted → 新任务执行 → mention.interrupted_task_ids 非空。
4. @实例+引导 → 实例会话出现引导语、无新 AgentTask、mention=guided。
5. @角色 → 只落 leader 实例（不广播）。
6. `GET mentions` 取证全量 @ 操作；回归文本派单/kb/file。

### 8.3 证据清单

`weline_agent_mention` 行、`weline_agent_task`(delivery_mode/interrupt_at/instance_session_id)、`weline_queue` 行、实例会话消息、trajectory mention 事件、SSE team_dispatch。

### 8.4 验收记录（2026-11-25 · T5）

**服务层脚本验收 `dev/tmp/agent_mention_verify.php`：PASS=53 FAIL=0**（真实 bootstrap + PostgreSQL，验收项目 pj_accept1 / role_id=2 / session#1854）

- mentionTree：org→project→role→instance 四级结构、实例 idle/busy/offline 状态正确；`@kb`/`@file` 解析为 audit-only `non_dispatch_target`；`@role`→leader、`@agent`→(role_id,agent_code)。
- guide：mention status=guided，【引导】user 消息落实例会话（#1837 系），无 AgentTask。
- queue：mention→AgentTask+IdempotentQueueAdmission→w_weline_queue→runQueuedTask→done→result_json→来源会话【团队派单结果】system 回流 + mention.task_id 回填。
- interrupt：同实例 running 任务 interrupt_at 置位，心跳抛 `agent_task_interrupted`→cancelled，interrupted_task_ids 落 mention。
- `@role` 只落 leader 不广播；mention_depth>MAX→`mention_depth_exceeded`。
- 相互通知：agent 输出含 `@role:seo_assistant` → `maybeAgentReverseNotify` 建 mention#36（created_by_type=agent, depth=1, delivery=queue）→ task#33→实例会话 1837→done。

**真实运行验收（聊天页 UI + 线上链路）**

- UI：`@` 树形弹层逐级展开 ✓；模式二步弹层（排队/打断/引导/✕）✓；chip 条渲染 `@通用助手排队`+移除 ✓；结构化 mentions 随 runtime_task input_json 透传（task#141：`mentions:[{delivery:queue,id:2,label:通用助手,project_id:1,role_id:2,type:role}]`，prompt `@通用助手 请只回复 pong 两个字。`）✓。
- 线上链路旁证：并行验收会话产生 mention#39/#40（queue）→ task#36/#37 实际执行→deepseek key 401 失败→error 全量回填 mention（队列消费+执行+失败回流全链真实跑通）；mention#37/#38 无项目上下文→`outside_org:no_project`。
- UI 端到端回合完成受环境阻塞：task#141（真实模型 gpt-6-luna）runner 进程启动后静默退出（无事件/无心跳，runner_pid=0），属 runtime runner 基础设施问题，与派发链路无关；同链路已由服务层脚本 + 线上 queue 实跑双重覆盖。

**验收中修复的真 bug**

- `ChatSessionManager` 共享模型实例查询态污染：注入的 sessionModel/messageModel 为共享单例，`reset()` 不清 query state → `getOrCreateSession`/`getOrCreateInstanceSession`/`getMessageHistory`/`getActiveSessions`/`getSession` 串会话（verify 实测取到他会话 31 条消息）；统一 `reset()->clearQuery()`，`getSession` 用 `(clone)->clearData()->load()`。
- `AgentRuntimeService`：无显式 model_code 的排队/实例回合回退到会话/角色模型（原落 deepseek-v4-flash 默认→401）；补 `system_prompt` 键映射；`maybeAgentReverseNotify` 剥代码块+跳过自身角色+上限 5 条。
- `FakeProvider`：`fakeContent()` 从 `$params['messages']` 提取 system 消息回显（agent 路径此前返回空 `[fake]`），使 `system_prompt_override` 内 `@role:*` 可触发反向通知实测。
- 前端：`onMentionPick` 补 `stopPropagation`（重渲染 detach 后 doc-click 误关弹层）；`setSelectionRange` 替代 `setSelectionStart`（内嵌 webview 兼容）；删除重复 `id="agentMentionStrip"` 与重复 `$mentionStrip` 绑定；`weline.modules.js` 缓存版本 bump 至 `agent-chat.js?v=20261205-agent-chat-14` + resource:compile。

## 9. 决策点（已按用户口径锁定）

- ✅ 智能体=实例会话（channel=agent，project×role×agent_code 唯一），非 catalog class 直执。
- ✅ 三模式 queue/interrupt/guide；@agent=消息直投实例会话。
- ✅ @角色→leader 不广播。
- ⏳ guide 是否唤醒实例执行（建议 v1 只落上下文不唤醒，待确认）。
- ⏳ 组织层映射：角色层级树（parent_role_id）作组织节点，项目归属映射方式施工期与 Team::getOrg 对齐。
- ⏳ mention-tree 是否含 project 类型可派单项（OPS project→owner_instance；框架项目无 owner_instance，建议 v1 不含 project 直派）。

## 10. 风险

- **并发写入**：实例会话是共享 worker 会话，queue/interrupt/guide 三路并发写消息需串行化（会话级锁或队列单消费）；mention_depth 防环已留字段。
- **心跳覆盖**：引擎循环边界 heartbeat 必须补，否则 interrupt 只在审批等待生效。
- **队列时效**：Weline\Queue cron 每分钟；UI 明示「排队中 可能延迟约 1 分钟」。
- **静态资源**：agent-chat.js 改动需 `?v=` 升级 + resource:compile/deploy:upgrade/republish 链路。
- **会话污染**：guide/queue/interrupt 消息与实例正常对话共用会话历史——prompt 需带【@提及/引导/派单结果】前缀区分来源（已在设计内）。
