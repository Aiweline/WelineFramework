# 流程画布智能体编排（flow-canvas-agent）开发规格

> 需求（用户原话背景）：「点击AI生成没反应，应该立即弹出流程生成助手这个通用的角色，根据当前项目情况和流程名称，等直接切换到智能体会话工作台（左侧弹出智能体会话），然后描述生成流程，流程面板可视化看到智能体在建设智能体工作流。节点还需要增强……分两种，一种是智能体直接下达任务的模式，一种是调整节点的节点助手（助手要了解节点全貌概览，详细再提供节点的详细查看工具）（可以调节当前节点也可以调节下属节点，不能调整上级节点）。」

## 1. 目标与范围

把流程画布从「表单编辑器」升级为「智能体工作台」：

- **AI 生成 = 会话化编排**：点「AI 生成」不再 window.prompt + 一次性 JSON，而是带上下文跳转到聊天工作台，角色=流程生成助手（flow_builder），会话 metadata 记录 `flow_scope={flow_id}`，助手通过 `flow.canvas` 工具直接读写流程草稿，画布轮询可视化其施工过程。
- **据点追加节点**：同一编排会话里继续说「下一个想要什么节点」，助手用 `node_add` 追加，画布实时出现。
- **节点卡片三件套**（展开态）：
  1. `✨ AI 优化`：对 prompt_override 做提示词工程优化（专用轻量接口，不开会话）。
  2. `💬 节点助手`：跳聊天工作台，`flow_scope={flow_id,node_key}`，助手可调当前节点+下游节点，不可调上游。
  3. `📤 下达任务`：把指令作为任务派给该节点角色/智能体（复用 AgentTask + 审计）。

## 2. 现状核对（已核实）

- `agent-flow.js` `aiGenerate()` 用 `window.prompt` + `POST /flow/generate` 一次性生成草稿；`/generate` 实测可用但走默认模型（deepseek key 无效时报错）。**且无 .catch，失败时按钮卡「生成中…」= 用户感知"没反应"**。
- 节点 = `{node_key,node_type(role|flow),role_id,flow_id,prompt_override,output_contract,label,x,y}`，拓扑序=数组顺序，保存时自动生成链式 edges（`postSave` 归一化）。
- 技能体系：`AgentSkill`(DB) → `SkillPackageManager::getToolsForRole` → `SkillInterface::execute(params, SkillContext)`；`SkillContext->getSession()` 可拿 `AgentChatSession`（含 `metadata` JSON）。
- 会话 metadata 已有持久化通道：`resolveSessionConfig` 把 turn 显式值写回 metadata；`postSessionConfig` API 同步。
- 派单基建：`TeamDispatchService::dispatchMention`（REQ-005 已交付）+ `AgentMention` 审计。
- 角色表无 flow_builder；种子范式 `Setup/GeneralRoleSeeder.php` + `Setup/Install.php`。

## 3. 设计

### 3.1 新角色 `flow_builder`（流程生成助手 / 节点助手共用）

- code=`flow_builder`，name=流程生成助手，parent=ops_controller（挂总控下），agent_code=`chat_agent`（复用通用对话 agent 壳），skills=`['flow.canvas']`。
- system_prompt：流程编排助手人设——先 `overview` 摸全貌，改动前 `node_detail` 核对，写操作只碰授权范围（scope 由服务端强制，prompt 仅说明）。

### 3.2 新技能 `flow.canvas`（`Skill/FlowCanvasSkill.php`）

actions（单 action 参数风格，同 FilesystemSkill）：

| action | 说明 | scope |
|---|---|---|
| `overview` | 流程全貌：name/status/version/nodes[](key,label,type,role,prompt 预览)/edges | 只读 |
| `roles` | 可用角色清单（role_id/code/name/描述） | 只读 |
| `node_detail` | 单节点全量（含 prompt_override/output_contract/x,y） | 只读，限 scope 内 |
| `node_update` | 改 label/role_id/prompt_override/output_contract/node_type/flow_id | scope 内节点 |
| `node_add` | 追加节点 {node_key?,node_type,role_id|flow_id,label,prompt_override,position?} | scope=flow_builder 全流；node 助手限在锚点下游末尾追加 |
| `node_remove` | 删节点（连带 edges） | scope 内节点 |
| `flow_meta` | 改 name/description/status(draft↔active 禁用由用户端做，助手只许 draft) | 全流 |

**scope 强制（服务端，非 prompt 约束）**：`SkillContext->getSession()->metadata.flow_scope`：
- `{flow_id:N}`（无 node_key）→ 全流可写（编排会话）。
- `{flow_id:N,node_key:K}`（节点助手）→ 允许集合 = K + K 在拓扑序中的所有下游节点；`node_update/node_remove/node_detail` 命中集合外 → 拒绝并返回「无权调整上级节点」。`node_add` 只能插到允许集合末尾之后（即锚点下游链尾）。
- 无 flow_scope → 拒绝一切写 action（只读 overview/roles 需 flow_id 参数）。

写路径：直接操作 `AgentFlow` model（`setGraph`+`save`），版本号 version+1；不复用 postSave（那是 HTTP 层归一化），skill 内做同等归一化（node_key 唯一/role 必填/≤MAX_NODES=20）。

### 3.3 会话 scope 传递

- `agent.chat_turn` input 新增可选 `flow_scope`（{flow_id,node_key?}）→ `resolveSessionConfig` 白名单加入 → 写入 session metadata（持久化，后续回合自动生效）。
- 聊天页深链参数：`?role_id=&project_id=&flow_id=&node_key=&auto_prompt=&new_chat=1` → init 时设置下拉+project、开新会话、若有 auto_prompt 自动发送首条（内容=编排任务说明+flow_id/node_key 上下文）。

### 3.4 前端

**agent-flow.js**：
- `aiGenerate()` 重写：取当前 flow（无则先 `postSave` 建 draft 空流程拿 flow_id）→ `location.href = /agent/frontend/chat?role_id={flow_builder}&project_id={flow.project_id}&flow_id={id}&auto_prompt=…`。删除 window.prompt。
- 画布活体化：`setInterval` 4s 轮询 `GET /flow?id=`（仅 flowId>0 且 document.visible），`version` 变了→重渲染 nodes+meta，log「AI 已更新流程至 v{n}」。
- 节点展开表单加三按钮：
  - `✨ AI优化` → `POST /flow/node-optimize {flow_id,node_key,instruction?}` → 返回 optimized_prompt → 填入 textarea（不自动覆盖，用户可再改）。
  - `💬 节点助手` → 跳 chat `?role_id=flow_builder&project_id=&flow_id=&node_key=&auto_prompt=「你是节点「X」的助手…」`。
  - `📤 下达任务` → `POST /flow/node-task {flow_id,node_key,prompt,delivery(queue|interrupt)}` → 显示任务回执（task_id/status），节点状态区可后续轮询。

**agent-chat.js**：init 读 URL 参数（role_id/project_id/flow_id/node_key/auto_prompt/new_chat）；send 时把 `flow_scope`（由 session metadata 已有则无需前端传——服务端 resolveSessionConfig 持久化；但首回合需传）拼进 input。更稳：chat_turn input 直接带 `flow_scope`，服务端写 metadata；后续回合从 metadata 读。

### 3.5 新 API（Flow.php）

- `POST /flow/node-optimize {flow_id,node_key,instruction?}` → w_query ai generateText（prompt-engineer system + role system_prompt + 当前 override）→ `{optimized_prompt}`。
- `POST /flow/node-task {flow_id,node_key,prompt,delivery?}` → 解析节点→role→leader agent → `TeamDispatchService` 新增 `dispatchNodeTask()`（内部走 createTask+execute/admitQueue+audit，audit created_by_type='node'，session_id=来源会话或 0）→ `{task_id,status,mention_id}`。

### 3.6 不做（v1 边界）

- 不做画布内嵌聊天（节点助手统一跳工作台会话，符合用户"切换到智能体会话工作台"口径）。
- 不做任意 DAG 连线编辑（保持数组序+自动链式 edges；node_add 只追加/指定位置插入）。
- flow.canvas 不动 active/disabled 流程（仅 draft；active 由用户在画布保存时流转）。

## 4. 文件清单

| 文件 | 动作 |
|---|---|
| `Skill/FlowCanvasSkill.php` | 新建 |
| `Setup/FlowBuilderSeeder.php` | 新建（角色+技能行 ensure） |
| `Setup/Upgrade.php` | 挂 seeder |
| `Service/AgentRuntimeService.php` | flow_scope 写回 metadata |
| `Controller/Api/V1/Flow.php` | +node-optimize/+node-task |
| `Service/TeamDispatchService.php` | +dispatchNodeTask |
| `view/statics/js/agent-flow.js` | AI生成重定向/轮询/节点三按钮 |
| `view/statics/js/agent-chat.js` | URL 深链 + flow_scope 传递 |
| `Test/Unit/Service/FlowCanvasContractTest.php` | 契约测试 |

## 5. 验收

1. 点「AI 生成」→ 跳聊天工作台，角色=流程生成助手，会话带 flow_scope；助手用 flow.canvas 产出节点，回流程页画布自动出现节点（version 轮询）。
2. 同会话追加「再加一个收集需求的节点」→ node_add 生效。
3. 节点展开：AI优化改写 prompt_override；节点助手会话只能改本节点+下游（改上游被拒且有提示）；下达任务生成 AgentTask+mention 审计。
4. `php -l` + 契约测试 + `s:up` + 真实 URL 验收。

## 6. 2026-11-26 增量：模型切换 + 工具链路修复 + 画布实时刷新

### 6.1 工具调用链路修复（阻断性 bug）

- **现象**：画布会话助手只回文本（"我先看一下画布现状…"）从不发起 `flow.canvas` 工具调用，`tool_call/tool_result` 事件恒为空。
- **根因**：`Weline\Ai\Service\AiService::generateStructured()` 硬编码 `'tool_calls' => []`；其下游 `generate()→callModelApi()` 只 `return $result['content']`，provider（OpenAiProvider）返回的 `tool_calls`/`assistant_message` 在 AiService 层被丢弃。`AgentEngine` 的 5 轮工具循环因此永远不触发——**所有依赖技能工具的角色（不只 flow_builder）此前都实际无工具能力**。
- **修复**：`AiService::generate()` 与 `callModelApi()` 各增可选 by-ref 参数 `?array &$rawResult`；`callModelApi` 成功时回填 provider 原始 `$result`；`generateStructured` 透传 `tool_calls`/`assistant_message`/`model`。既有调用方零影响（参数可选、返回值不变）。
- **验收**：`dev/session/flow_canvas_accept_20261126.php` 真实链路——deepseek-v4.1-flash 驱动 flow_builder 会话（flow_scope=assist@n1）连续 3 次 `flow.canvas` 调用（overview→roles→patch），`applyOps` 落库 version 1→2、新增节点+连线，scope 限定 n1 及下游生效。

### 6.2 模型切换（两处）

- **节点级 `model_code`**：`graph_json.nodes[].model_code`（role 节点）由 `FlowRunner` 注入 `turnOpts.model_code` 覆盖角色默认模型；`FlowCanvasService` patch ops 已支持读写。前端节点展开表单新增「执行模型」下拉（`GET /agent/api/v1/flow/models` 返回 text2text 活跃模型目录；留空=角色默认），`agent-flow.js` openFlow/addNode/buildGraph 全链路透传。
- **画布会话级**：会话抽屉（agent-flow.js 聊天面板）新增模型栏——首项「自动·{服务端推荐}」+全部文本模型；选择写入 `chat.modelCode`，每回合随 `chat_turn.model_code` 透传（优先级高于会话 default_model_code）。`canvas-session` 端点下发的 `model_code`（`pickCanvasModelCode`）作为自动档基准。

### 6.3 画布实时刷新

- 聊天流 `tool_result` 事件中 `skill_code=flow.canvas`（或含 canvas）时立即 `checkFlowVersion(false)` 探测版本——patch 落库 version+1 后自动重渲染，不再等 4s 轮询周期。

### 6.4 工具名 wire 编码修复（第二个阻断性 bug）

- **现象**：§6.1 修复后 `tool_calls` 已能回传，但模型仍答「没有 flow.canvas 工具」，`finish_reason=stop`、无 tool_calls。
- **根因**：OpenAI function name 仅允许 `^[a-zA-Z0-9_-]{1,64}$`；技能码带点号命名空间（`flow.canvas`/`filesystem.read`/`database.query`/`browser.ego`/`http.request`/`shell.execute`）。实测 workbuddy/magpie 网关对非法名静默丢弃工具（`tool_choice=required` 也不调用），模型视角=工具不存在。**所有点号技能此前在 function calling 下均不可用**。
- **修复**：`OpenAiProvider` 增 `encodeToolName`/`decodeToolName`——非 `[a-zA-Z0-9-]` 字节转义为 `_xHH_`（`_` 本身转义 `_x5f_`，可逆无歧义）；`convertToolsToOpenAiFormat` 出站编码、`extractToolCalls` 与流式累积入站解码，下游拿到的仍是原始技能码，零改动。
- **范围**：仅 OpenAiProvider（覆盖 deepseek/magpie/workbuddy/ollama/vllm 等全部 OpenAI 兼容供应商）。Anthropic/Gemini Provider 存在同类隐患，其历史 tool_calls 回写路径需单独评估，未在本期处理。
- **测试**：`Test/Unit/Service/Provider/OpenAiProviderToolNameEncodingTest`（4 tests / 24 assertions：wire 安全字符集、往返一致、`_x2e_` 字面量不误还原、convert/extract 闭环）。

### 6.5 会话角色装载修复

- `AgentChatSession::getRole()` 原用 `(new AgentRole())->load()`——裸 new 绕过 ObjectManager 初始化，`_primary_key` 为空导致 `WHERE main_table."" = ?` PDO 语法错误，凡带 role_id 的画布会话回合直接 500。改 `clone ObjectManager::getInstance(AgentRole::class)`（对齐 SessionOpsService 惯例）。

### 6.6 真实运行验收（2026-11-24，flow 20「验收画布-050810」）

| 场景 | 证据 |
|---|---|
| build 会话 patch | 浏览器抽屉发「加一个新节点」→ agent 调 flow.canvas add_node+add_edge，`node_72f8316e`「AI新增节点-验收」落库，version 11→12，画布自动刷新出现第 4 节点 |
| assist 会话越权 | 会话锚定 `node_18997a6f`，要求改上游 `node_3b021f3b` → `ops[0] 失败：节点不在可修改范围内`；改下游 `node_1c4b8948` → 成功 v9 |
| 浏览器节点助手 | 节点展开→🧭节点助手→抽屉开「节点助手·验收画布」会话复用（含历史），发「把当前节点 label 改成浏览器实测-助手」→ tool_call/tool_result SSE 事件、version 轮询刷画布、节点标题即时更新 |
| AI 生成按钮 | 点击 → 抽屉开「生成·验收画布-050810」，hint「描述你想要的流程，助手会直接在画布上创建/调整节点」 |
| 模型 | `pickCanvasModelCode` 选 `glm-5.3-flash`（workbuddy 本地网关），工具调用实测 finish=tool_calls |

验收脚本：`dev/session/flow_canvas_turn.php`（CLI 驱动 runTurn，含 tool events 与版本快照）。

### 6.4 端侧语音输入（2026-11-26）

- 会话抽屉输入行新增 🎤 麦克风按钮（`#afChatMic`），基于浏览器 Web Speech API（`SpeechRecognition`/`webkitSpeechRecognition`），识别在端侧完成、不经服务端。
- 行为：点击开始/再点停止；`interimResults` 实时回显到输入框（已有文本前置保留）；识别结果只填入输入框不自动发送，用户校对后回车/发送；`lang=navigator.language`。
- 兼容：不支持 SpeechRecognition 的浏览器（如 Firefox）按钮自动隐藏；`not-allowed` 权限拒绝时会话内提示。
- 对 build/assist/task/dispatch/optimize 全部会话模式通用（仅写 textarea，不干预发送逻辑）。
