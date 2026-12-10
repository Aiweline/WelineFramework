# 智能体脱壳协议（Detached Agent Worker Protocol）· 实施计划

> 目标：在 Agent 模块现有的服务端运行之外，增加一种「脱壳」运行模式——智能体运行时以 **签名的二进制 worker** 形式在客户机 Web Worker 中执行，服务端只做**记录与控制**，并负责**持续在线签发**；worker 一旦签发失效即停止工作。
>
> 约束：Agent 模块的开发方式保持不变（PHP 侧仍然拥有流程、记录、工具与权限），脱壳协议由 Agent 模块自己做桥接。模型可在 worker 中直接调用，但只持有短期授权租约，不持有供应商密钥。

## 1. 目标与非目标

**目标**
- 同一份智能体定义支持两种执行体：`server`（现状，AgentEngine/FlowRunner）与 `detached`（客户机 worker）。
- 协议化：帧协议版本化、幂等、可断点续传；服务端按帧记录到 `AgentFlowRun / AgentFlowNodeRun / AgentTrajectory`。
- 签发模型：worker 产物本身是**签名二进制**（可执行代码 + 清单 + 有效期），运行期还需**短期租约**（模型/工具），两者都必须在线续签；失效即拒绝执行（fail-closed）。
- 模型在 worker 直接调用：通过网关的短期模型租约（只下发票据与端点，不发供应商 Key）。

**非目标**
- 不把服务端工具（`org.route`、工作区文件、shell、DB、流程运行）搬到客户端执行。
- 不改变现有 Agent 模块的模块结构、工具契约与流程记录表。
- 不做多租户改造（依赖项，单独立项）。

## 2. 现状（仓内实证）

| 能力 | 位置 | 说明 |
|---|---|---|
| 浏览器 Worker 运行时 | `app/code/Weline/Frontend/view/statics/js/weline-api-worker.js` | 前端 Worker 已存在 |
| BinQuery 网关 | `app/code/Weline/Framework/Service/Query/BinQueryGateway.php`、`FrontendQueryGateway.php` | 前端 Worker ↔ 服务端查询通道 |
| Worker 签发/失效 | `app/code/Weline/Framework/Service/Query/FrontendWorkerSessionService.php` | `worker_session_token` + `signing_secret` + `lns_at`；`SESSION_TTL=7200`、`STREAM_TICKET_TTL=60`、`NONCE_TTL=180`、`SCOPE_BOOTSTRAP_TTL=120`；`__Host-Weline-Worker-Scope` cookie |
| 服务端智能体执行 | `app/code/Weline/Agent/Service/AgentEngine.php`、`FlowRunner.php` | 现有执行体，保持不变 |
| 流程记录 | `AgentFlowRun`、`AgentFlowNodeRun`、`AgentTrajectory` | 脱壳模式复用同一记录面 |
| 工具面 | `Skill/OrgRouteSkill.php`（org.route） | 服务端权威工具，客户端只能 RPC |

## 3. 架构

```
┌─────────────── 服务端（Agent 模块，壳） ───────────────┐      ┌──────── 客户机 ────────┐
│ DetachedAgentBridge (新)                              │      │ signed worker (二进制) │
│  ├─ 协议编解码 (DetachedProtocol)                      │◄────►│  ├─ 验签/有效期        │
│  ├─ 会话/流程/节点记录 (复用现有模型)                  │ BinQ │  ├─ JS 智能体循环       │
│  ├─ 工具 RPC 鉴权桥 (org.route 等)                     │  uery│  ├─ 本地安全工具       │
│  ├─ 签发权威 (DetachedLeaseService)                    │      │  └─ 模型直调(租约)     │
│  └─ 模型租约下发 (网关)                                │      └────────────────────────┘
└───────────────────────────────────────────────────────┘
```

- **壳**：服务端只保存/推进流程记录，接收 worker 上报的帧并校验；下发控制帧（取消、限额、改派）。
- **实体**：worker 内的 JS 运行时执行智能体循环、上下文拼装、工具解析与模型流式消费。
- **桥接**：Agent 模块内实现 `DetachedAgentBridge`，协议不进入 Framework 核心；Framework 只提供现有 BinQuery/worker 签发底座。

## 4. 协议（v1 草案）

传输：复用 BinQuery 的 worker 会话通道（含 nonce/stream ticket），消息为紧凑 JSON（后续可换二进制编码）。

| 帧 | 方向 | 载荷 | 说明 |
|---|---|---|---|
| `hello` | W→S | `{proto, worker_id, signature, expires_at, capabilities}` | 启动握手；签名/有效期不合法直接拒绝 |
| `hello.ok` | S→W | `{session_token, lease: {model_lease, tool_lease}, context_digest}` | 下发短期租约（模型/工具各一份） |
| `attach` | W→S | `{session_id, run_id?, node_key?}` | 服务端按 token 解析归属，不接受客户端自报身份 |
| `context` | S→W | `{system_prompt, history_digest, tool_schema_digest, model_catalog_digest}` | 上下文材料按摘要下发，正文按需拉 |
| `turn.start` | W→S | `{turn_id, input}` | 一个回合开始 |
| `model.delta` | W→S | `{turn_id, seq, text?, reasoning?}` | 流式增量（服务端可采样记录） |
| `model.done` | W→S | `{turn_id, finish_reason, usage}` | 用量入账 |
| `tool.call` | W→S | `{turn_id, call_id, tool, args}` | 服务端逐次鉴权后执行（或命中客户端安全白名单） |
| `tool.result` | S→W | `{call_id, ok, result, truncated?}` | 结果回传 |
| `checkpoint` | W→S | `{turn_id, seq, state_blob}` | 断点；服务端落库供换机续跑 |
| `control` | S→W | `{action: cancel\|limit\|handoff, payload}` | 控制面，worker 必须服从 |
| `turn.done` | W→S | `{turn_id, output, deliverable_ops}` | 回合交付 |
| `lease.renew` | W→S | `{lease_id, nonce}` | 在线续签；过期未续 → worker 自停 |
| `lease.renewed` | S→W | `{lease_id, expires_at, token}` | 新租约 |

**协议规则**：`proto` 版本不匹配即拒绝；每帧带 `seq` 且幂等；未知帧忽略并回 `error{code:unsupported}`；错误码 `auth_expired / signature_invalid / tool_denied / lease_expired / protocol_mismatch`。

## 5. 签发与失效（用户硬要求）

1. **worker 产物 = 签名二进制**：打包产物（JS 运行时 + 清单）由服务端签发，含 `worker_id`、`version`、`expires_at`、签名。worker 启动先验签 + 校验有效期，任何一项失败即拒绝启动。
2. **运行期短期租约**：模型租约与工具租约各自独立、短 TTL（建议 60–300s），由 `lease.renew` 在线续签；服务端可随时吊销（用户登出、改权限、风控）。
3. **必须一直在线签发**：租约到期且未能续签 → worker 立即停止发起模型/工具调用，只允许把最后一个 `checkpoint` 上报；上报也失败则本地丢弃并提示。
4. **时钟不可信**：有效期以服务端时间为准（握手/续签响应带 `server_time`），客户端只做相对计时；偏差超过阈值即要求重新握手。
5. **fail-closed**：验签失败、租约过期、服务端不可达、协议错误 → 一律停，不降级为本地放行。

## 6. 数据与记录（只记录与控制）

- 复用：`AgentFlowRun`（run 状态）、`AgentFlowNodeRun`（节点状态/输出）、`AgentTrajectory`（帧级事件）、`AgentUsageRecord`（模型用量）。
- 新增记录：`detached_attempts`（worker_id、签名版本、租约发放/吊销、checkpoint 序号）。
- 服务端**不保存全量 token 流**（默认只存 turn 输入/输出、工具调用与用量）；采样策略可配置。

## 7. 安全模型

**威胁模型（2026-12-10 用户口径）**：信任机器主人（客户本人），防的是**别人**——同机其他进程/站点、网络中间人、其他客户、被注入的第三方代码。机器主人的自我篡改不在防护目标内（且服务端逐调用鉴权已把它限制在本人授权范围内）。

- 客户端不可信（针对第三方）：身份只认 `session_token`；每个 `tool.call` 服务端重新鉴权（项目归属、角色权限、产物边界），并写审计。
- 会话防窃取/防重放：`__Host-` HttpOnly Cookie + nonce + seq + 短 TTL + `hash_equals` 时序安全比较（复用现有 worker 会话机制）。
- worker 产物签名：防第三方往客户 worker 注入代码；根密钥只在服务端，客户端只持公钥验签，支持轮换。
- 供应商 Key 永不下发；模型调用只凭短期租约打网关，网关侧记账/限流。
- **跨客户隔离是「别人」威胁的最大缺口**：当前会话/产物/平台记录全局共享，无 per-user 维度——多客户前必须补租户隔离，并让每次工具调用都校验租户归属。
- 有效期以服务端时间为准（客户端时钟不可信）；租约过期/续签失败即停（fail-closed）。

## 8. 分期任务

**P0 · 协议与桥接（服务端）**
0. **Worker 类型化（基座增强，不改前端默认行为）**：`WorkerTypeRegistry`（Framework\Service\Query）从各模块 `etc/worker_types.php` 发现类型声明（TTL/能力/工具范围/租约），`FrontendWorkerSessionService::createSession(..., $workerType)` 按类型收紧 TTL（只取 min，不放大）并记录 `worker_type`；默认类型 `default` 的 ttl=0 → 前端现有 worker 行为完全不变。Agent 模块注册 `agent.detached`（TTL 300s、model_lease/tool_rpc/checkpoint、租约 120s）。
   - 验收：`php bin/w phpunit:run --phpunit --name=WorkerTypeRegistryTest`；实测 `createSession(..., 'agent.detached')` 的 `expires_at ≤ now+300`，默认会话仍为原 TTL。
1. `app/code/Weline/Agent/Service/Detached/DetachedProtocol.php`：帧编解码 + 版本协商 + 错误码（纯逻辑，可单测）。
2. `app/code/Weline/Agent/Service/Detached/DetachedAgentBridge.php`：attach/context/tool.call/checkpoint/turn.done 的桥接；身份解析与记录写入。
3. `app/code/Weline/Agent/Service/Detached/DetachedLeaseService.php`：模型/工具租约签发、续签、吊销；依赖 `FrontendWorkerSessionService` 的签名底座。
4. 单测：协议编解码、版本拒绝、租约过期判定、时钟偏差。
   - 验收：`php bin/w phpunit:run --phpunit --name=DetachedProtocolTest`

**P1 · 前端 worker 运行时**
5. `app/code/Weline/Agent/view/statics/js/detached-worker/`：验签、循环、模型流式消费、工具 RPC、checkpoint 上报（二进制产物构建脚本）。
6. 页面入口：聊天页模式开关（`server` / `detached`），BinQuery 模型选择面板。
   - 验收：ego 真机开 detached 模式跑一个回合，服务端 `AgentFlowNodeRun`/`AgentTrajectory` 有帧记录。

**P2 · 工具 RPC 与模型租约**
7. 工具 RPC 白名单与鉴权（复用 OrgRouteSkill 的动作分发）。
8. 网关模型租约（只下发票据+端点）。
   - 验收：worker 直调模型成功；伪造/过期租约被拒。

**P3 · 韧性与多租户（依赖项）**
9. checkpoint 恢复、换机续跑、worker 崩溃处理。
10. per-user 租户隔离。

## 8.1 实施进度（2026-12-10）

- P0-0 WorkerTypeRegistry + `agent.detached` 类型：**已完成**（单测 6/6；真机 TTL：默认 600s 不变，脱壳 300s）。
- P0-1 DetachedProtocol：**已完成**（单测 8/8）。
- P0-2/3/4 DetachedAuthorityService（租约 + Ed25519 清单签名）、DetachedAgentBridge、API `/agent/api/v1/detached/{manifest,handshake,frame,renew}`：**v1 已完成**（单测 6/6）。
- P1 客户端运行时 `detached-worker.mjs`：**v1 已完成**，本地 Node 验收全通过（清单验签 300s / 篡改拒收 / 三份租约 300·120·120s / 在线续签 / 真实模型直调 / 工具 RPC / 越权工具拒绝 / 检查点 / 收口 / 无租约拒绝）。
- 剩余：聊天页模式开关、BinQuery 模型选择面板、节点运行集成、浏览器 Worker 打包、多租户隔离。

## 9. 验收标准

- 协议：版本、幂等、错误码、检查点各有单测。
- 签发：篡改产物 → 拒启；租约过期 → 停；续签成功 → 继续（三态真机各验一次）。
- 记录：脱壳回合在服务端有 run/node/trajectory/usage 记录，可查。
- 安全：客户端伪造身份/越权工具参数被服务端拒绝。
- 回归：`server` 模式行为不变（现有流程测试全绿）。

## 10. 风险

- JS 运行时与 PHP 运行时行为漂移 → 共享同一份工具契约与测试向量。
- 客户机不可靠（离线、休眠、慢）→ 检查点 + 服务端可接管（必要时重新以 server 模式续跑）。
- 租约续签抖动导致误停 → 续签提前量 + 短退避 + 明确错误码。
- 安全边界被客户端绕过 → 服务端逐调用鉴权是唯一防线，不做任何客户端信任。
