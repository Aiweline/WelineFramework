# 智能体框架基建增强（agent-framework-infrastructure）

> 2026-11-25 需求口径（用户原话浓缩）：
> ①致命问题——智能体是否具备重试和上下文压缩？参考 Claude Code 客户端源码，我们的智能体工程按他们的来；
> ②AI 智能体模块要具备基础架构——类似 langchain 的智能体框架，但通用基础做好，其他模块写自己的智能体非常轻松；
> ③各种中间事件齐全；RAG 一个简单命令/一个 code 就能用，开箱即用；
> ④最轻量智能体开发 = **dir 目录范式**（允许自定义逻辑）或**文档驱动**——智能体除了逻辑，AI 都能做，
>   最轻量级别就是文档驱动：`extends` 下文档可驱动流程，主体写少量逻辑；也可重型开发。
> ⑤先规划确认理解。这是智能体框架的基建增强。

## 0. 现状盘点（实测，非推测）

| 能力 | 现状 | 缺口 |
|---|---|---|
| 引擎重试 | **AgentEngine 零重试**——一次 LLM 调用失败即回合失败；provider 层仅 Anthropic 有个体重试、`ModelFailoverClassifier` 有故障分类但未接入引擎回合 | 致命 |
| 上下文压缩 | **引擎零压缩**——历史无限增长，前端已有「上下文超出容量」弹窗（切模型时）但回合内无自动压缩；`ModelContextService` 仅有模型窗口元数据 | 致命 |
| 中间事件 | 回合内过程靠消息落库+SSE 透出，**无统一事件总线**——技能前后、重试、压缩、错误等关键节点无 hook，外部无法观测/干预 | 大 |
| 技能注册 | 技能是 `Skill/*.php` 平铺类 + seeder 手动写库注册——新模块加技能要懂 seeder/绑定/Schema 全套 | 中 |
| RAG | `MemoryService`/`ProjectKnowledgeService` 存在但各写各的——无统一「一行接入」的检索注入面 | 中 |
| 智能体定义 | 角色=DB 行（提示词/技能绑定/模型），无「目录即智能体」范式——新模块交付一个智能体要写 seeder+SQL，无法文档驱动 | 大 |
| 流程编排 | FlowRunner/flow.canvas 已强（本次会话刚验收）——但流程节点无法消费「目录智能体」 | — |

## 1. 设计总则

1. **对标 Claude Code 的韧性内核，但不照抄实现**——它是单用户 CLI，我们是多租户组织化平台；学它的：自动压缩、分类重试、hooks 事件、subagent 隔离上下文。
2. **框架做厚、接入做薄**——模块写智能体最少只需一个目录+Markdown；最重可继承 `AgentLogicInterface` 写全自定义逻辑。中间所有档位都支持。
3. **不破坏既有**——AgentEngine/SkillInterface/FlowRunner/chat.ask 等已验收能力全部保留，基建以「内嵌层」方式增强而非重写。
4. **一切能力入库可观测**——重试/压缩/事件落 `weline_agent_turn_event` 类台账，前端会话可见（用户在事件流里能看到「正在重试」「上下文已压缩」）。

## 2. 分期方案

### P0 韧性内核（对标 Claude Code · 致命项）

**P0.1 分类重试 `TurnResilienceService`**
- 错误分类（沿用并扩展 `ModelFailoverClassifier`）：rate_limit(429)/overloaded(529)/server(5xx)/network/timeout → **可重试**；auth(401/403)/invalid_request(400)/context_overflow(413 类) → 不可重试或转压缩路径
- 策略：指数退避+抖动（0.5s→1s→2s→4s 封顶 8s，±25% jitter，最多 4 次）， Claude Code 同形；429 尊重 `Retry-After` 头
- **模型级联**：重试耗尽→按故障分类换供应商fallback 链（账户级回退已有，接进引擎）；级联全程事件可见
- 工具调用失败不进 LLM 重试——按现有诚实语义回 tool error 消息由模型自我纠正（已验证正确的行为，保留）

**P0.2 上下文压缩 `ContextCompactionService`（核心）**
- 回合开始前/每次工具迭代后估算 token（`ModelContextService` 窗口元数据 + 字符/4 粗算校准）
- 阈值触线（默认窗口 85%，可配）→ **自动压缩**：较早消息分批摘要（用便宜模型），产出「压缩记忆块」替换原消息；最近 N 条（默认 12）+ 所有未闭环 tool_call 对**永不压缩**（防工具链断裂）
- 摘要质量要求（Claude Code 同形）：保留——用户原始需求 verbatim、已做决策及原因、文件/数据关键事实、未完成事项；丢弃——寒暄、重复确认、已被后续覆盖的中间态
- **压缩事件落库+会话内 system 提示行**（「上下文已压缩：23 条早期消息 → 摘要」），用户可感
- 手动触发：`/compact` 斜杠命令 + API；role 级配置开关
- 压缩记忆跨回合持久（消息 meta `kind=context_summary`），后续回合直接复用不重压

**P0.3 回合检查点**：长回合（派单/流程节点）中途失败可续——turn state（迭代步数/已完成的工具调用/压缩状态）落库，worker 重启后能从断点续跑而非从头再来（WLS worker reload 场景实测痛点）

### P1 事件总线 `AgentEventBus`（中间事件齐全）

对标 Claude Code hooks（PreToolUse/PostToolUse/UserPromptSubmit/SessionStart/Stop），我们的事件面更全：

| 事件 | 时机 | 载荷 |
|---|---|---|
| `turn.start` / `turn.end` / `turn.error` | 回合生命周期 | session/role/model/prompt 摘要 |
| `llm.before` / `llm.after` / `llm.retry` / `llm.failover` | 每次模型调用 | 消息数/估算 token/耗时/错误分类/第几次重试 |
| `tool.before` / `tool.after` / `tool.error` | 每次技能执行 | skill_code/参数摘要/耗时/成败 |
| `context.compress` | 压缩发生 | 压缩前后 token/消息数/摘要块 id |
| `message.persist` | 消息落库 | role/kind/长度 |
| `turn.iteration` | 每轮工具循环 | 迭代序号/剩余预算 |

- 订阅方式：①模块代码 `AgentEventBus::on('tool.after', callable)`；②**DB 持久**（`weline_agent_event` 表，会话事件流 API 可追溯）；③SSE 透传前端（事件流面板可见重试/压缩过程）
- hooks 可**干预**（而不仅是观测）：`tool.before` 返回 block 可阻止执行（权限/门禁场景）、`llm.before` 可改写消息（注入层场景）——这是对标 Claude Code hooks 的关键能力

### P2 智能体基础框架（langchain 式但原生）

**P2.1 核心抽象收口**
```
AgentInterface        智能体 = 角色定义 + 能力包 + 可选自定义逻辑
AgentLogicInterface   重型扩展点：beforeTurn/afterTurn/buildContext/onError 可全重写
ToolRegistry          技能一行注册：ToolRegistry::register(SkillClass) 自动解析 schema/seeder 全免
MemoryInterface       记忆统一面（现有 MemoryService 适配）
RagInterface          一行接入（见 P2.2）
AgentEventBus         事件总线（P1）
```

**P2.2 RAG 一行接入**：`rag()->use('knowledge_code')` —— 声明后该智能体每次回合自动检索注入上下文（top-k 可配），无需写任何检索代码。底层适配现有 `ProjectKnowledgeService`+embedding；知识源一行注册：`rag()->registerSource(code, provider)`。技能形态同步暴露 `rag.query`（模型主动查）与自动注入（被动）双模式。

**P2.3 技能开发体验**：`@Skill` 属性声明式（PHP Attribute）——类上标注 code/name/参数 schema，`ToolRegistry` 扫描自动注册，seeder 手写时代终结；参数校验/schema 生成/LLM 工具描述全部自动。

### P3 dir 目录范式 + 文档驱动（最轻量开发）

**P3.1 目录契约**：
```
app/code/<Vendor>/<Module>/agents/<agent_code>/
├── agent.md            # 必需：人设+职责+边界+协作规则（→ system prompt 主体）
├── agent.json          # 可选：模型偏好/技能清单/上下文参数/RAG 绑定（缺省全走默认）
├── extends/            # 可选：文档驱动流程——
│   ├── onboarding.md   #   首次接任务时怎么做（步骤文档，AI 读懂执行）
│   ├── review.md       #   交付前自检清单
│   └── *.md            #   任意场景文档，agent.json 里按触发条件挂载
├── knowledge/          # 可选：自带知识文件（.md/.txt）→ 自动入 RAG 该智能体命名空间
└── Agent.php           # 可选重型扩展：implements AgentLogicInterface，接管任意钩子
```

**P3.2 加载器 `AgentPackLoader`**：模块安装/升级时扫描 `agents/` 目录 → 自动建/更新角色行（versioned，文档 hash 变更才更新）→ 技能绑定/knowledge 入库全自动。**模块交付智能体 = 把目录放进包**，零 seeder 零 SQL。

**P3.3 文档驱动语义**：`extends/*.md` 不是注释——会注入智能体上下文（按场景触发词/显式引用），AI 按文档步骤执行。这是「除了逻辑 AI 都能做」的落地：写文档=写智能体。`Agent.php` 存在时优先执行自定义逻辑，文档作补充上下文。

**P3.4 脚手架**：`php bin/w agent:scaffold <Vendor_Module> <code>` 一行生成标准目录骨架（含示例 agent.md/extends），新手 5 分钟出第一个智能体。

### P4 既有资产迁移与验收

- `general`/`ops_controller` 等现有角色逐步迁目录范式（不强制，DB 角色永兼容）
- 流程编排节点可直接引用目录智能体 code
- 验收方式沿用本项目铁律：真实 LLM 链路 + 浏览器实测 + 单测，每 P 段独立验收矩阵

## 3. 关键决策点（待用户拍板）

1. **压缩摘要用什么模型**：建议默认「当前回合同模型」（质量优先），可选「便宜专用模型」（成本优先）——或按角色配？
2. **文档驱动边界**：`extends/*.md` 全量进上下文 vs 按需检索注入？建议——onboarding 类小文档全量、大文档走 RAG 检索，超阈值自动切换
3. **P0-P3 实施顺序**：建议严格按 P0(韧性致命)→P1(事件)→P3(目录范式)→P2(框架收口) ——P3 提前因为它才是「开箱即用」的主价值面，P2 部分能力其实已被现有技能体系覆盖
4. **Claude Code 参照深度**：Github 上官方未开源客户端本体（npm 包 minified），可参照的是 Claude Agent SDK 文档+社区逆向分析+OpenCode 等开源平替的实现逻辑——按「学设计不学代码」执行，同意否？

## 3.5 已拍板决策（2026-11-25 用户确认）

1. 按 **P0→P1→P3→P2** 顺序实施，即日开工；
2. 压缩摘要模型 = **当前回合同模型**（质量优先）；
3. `extends/*.md` **全部按需检索注入**（不全量进上下文）——统一走 RAG，上下文最省；
4. 现有 DB 角色（general 等）**并存不强制迁移**，新智能体走目录范式。

## 4. 工作量粗估（不承诺工期，仅供排期参考）

- P0 韧性内核：核心 2 服务 + 引擎织入 + 压缩质量调优，最重
- P1 事件总线：表+总线+引擎埋点+前端事件流，中等
- P3 目录范式：加载器+契约+脚手架+RAG 自动入库，中等
- P2 框架收口：抽象+Attribute 注册+RAG 一行接入，中等偏小

## 5. 实施进度（跨会话续作锚点）

### 进度快照（2026-11-25 16:45 更新）

- **P0.1 重试**：DONE（TurnResilienceService + 引擎织入 + 单测 8/8）。真实 429 验收：供应商无法按需制造 429，单元+接线级验证为准，生产观察补实。
- **P0.2 压缩**：DONE + 验收 8/8（真实 LLM 摘要 84k→24.7k tokens）。
- **P0.3 断点续跑**：既有 Resumable 设施确认存在。
- **P1 事件总线**：DONE。AgentEventBus（on/dispatch/通配/block 干预/payload 改写/异常吞咽/SSE 桥/台账持久化）；引擎埋点 turn.start/end/error + tool.before（可 block/改写参数）/tool.after/error + llm.retry + context.compress；单测 7/7；台账实测写入 event_turn_start/end。
- **P2 收口**：DONE。#[Skill] 属性 + SkillAutoRegistrar（demo.echo 实测注册）；AgentRagService 一行门面（agent 命名空间 RAG，ref 隔离，复用混合检索）。
- **P3 目录范式**：DONE。DirAgentLoader（agents/<code>/ 目录 upsert 角色 + RAG 索引 + boot 重型逻辑）；php bin/w agent:scaffold + agent:sync；ContextBuilder 自动按需检索注入（人设增强 query）；test_scribe 端到端验收。
- **验收揪出的真 bug**：(1) agent 命名空间 chunk 泄漏进项目 KB 通用检索——无 refPrefix 时排除 agent: ref；(2) auto-RAG 与项目 knowledge_context 互斥门控错误——改独立叠加注入；(3) 检索 query 与领域规范 bigram 零重叠漏召——人设增强 query。


- [x] **P0.1 分类重试**（2026-11-25 已织入）：`TurnResilienceService`（分类/退避+抖动/Retry-After 封顶 30s/重试事件回调）+ `AgentEngine::requestAgentResponse` 首试路径织入——429/5xx/网络/超时按 0.5-8s 退避最多 `turnOpts.retry_max_attempts`（默认 3）次，auth/参数错/context_overflow 不重试直抛；重试事件经 `emitEvent('llm_retry')` 透出 SSE。单测 `TurnResilienceServiceTest` 8 例全绿。**未验**：真实链路重试行为（需制造 429/5xx 场景验收）；fallback 级联路径暂未走韧性重试（仅首试路径）。
- [ ] **P0.2 上下文压缩 ContextCompactionService**（下一会话首要）：触线 85% 自动压缩、最近 12 条+未闭环 tool_call 对永不压缩、摘要模型=当前回合同模型（已拍板）、压缩事件 system 行+SSE、`/compact` 手动、meta kind=context_summary 跨回合复用。
- [ ] **P0.3 回合断点续跑**
- [ ] **P1 事件总线 AgentEventBus**（llm_retry 等已先用 emitEvent 直发，P1 时收口进总线）
- [ ] **P3 dir 目录范式**（extends/*.md 按需检索注入——已拍板）
- [ ] **P2 框架收口**（@Skill Attribute、rag()->use 一行接入）
