---
status: draft
work_kind: feature
feature_slug: model-context-switch-fallback
module: Weline_Agent
updated: 2026-11-26
---

# 模型上下文感知切换守卫 + 压缩降级链（OPS REQ-004 对齐）

> 与 OPS 项目已验收实现同源（`src/OPS/server.py` `/api/convs/{cid}/compact` + `app.html` `#ctx-modal` + `_failover_eligible` 降级链）。用户口径：「小模型」= **用户要切换的那个目标模型**（非自动挑选）。

## 1. 目标 / 非目标

### 目标

- **切换守卫**：`#agentModelSelect` 切换时，会话历史估算 tokens > 目标模型 ctx×`CTX_WORK_RESERVE(0.5)` → 弹三选框：
  1. **先压缩再切换**：用「原模型」压缩历史到目标预算内再应用切换；原模型额度/连接类故障时**自动降级用目标小模型试压**；全失败提示换大上下文模型；
  2. **仍要切换**：跳过压缩直接应用；
  3. **取消**：下拉回退原模型。
- **压缩降级链**（OPS `attempts` 对齐）：摘要模型链 = `[原模型, 目标小模型]`；仅 `_failover_eligible`（额度/连接类）错误才降级，参数类错误直接失败；每个候选按**自身 ctx** 收紧送入历史文本（小模型装不下长历史是预期内的，能压多少算多少）；全失败且末错为额度/连接/上下文超限类 → `need_big_model` + 「建议先切换到大上下文模型再试」。
- **压缩预算**：`target_context>0` → 压缩后历史 ≤ 其×0.5（沿用现有 `postCompact` 口径）；区分 `skipped`（历史太短无需压缩 → 前端继续切换）与失败。
- **会话模型持久化**：确认切换后 `model_code` 写入会话 `default_model_code` 列；`session-config` 读写携带；打开会话恢复下拉值。
- **模型清单数字 ctx**：`index.phtml` modelItems 与 `postScanProviders` models[] 增加 `ctx`（int）字段，前端直接做阈值判断。

### 非目标（本期不做）

- **回合级自动兜底**：OPS `/api/chat` 另有 `_fallback_model`（同供应商最小 ctx 聊天模型自动重试，`model_fallback` 事件）。用户本次定义的「小模型」= 切换目标，回合中无目标可言 → 本期不移植；如后续需要再对齐。
- 不做供应商/provider 维度（框架 AiModel 全局池，无 provider 分组选择 UI）。
- 不动 OPS 项目代码（仅参照）。
- 压缩历史切分沿用框架现有 `keepRecent=8` + 预算裁剪，不移植 OPS 的 token 预算 tail 切分（已有验收的存量行为不重写）。

## 2. 术语表

| 术语 | 定义 |
|------|------|---|
| ctx | 模型上下文窗口 tokens；`ModelContextService::contextTokens()`（名称标注→家族表→128k 兜底） |
| 工作预算 | `ctx × CTX_WORK_RESERVE(0.5)`——历史压缩后应落入的上限 |
| 压缩目标 | `target_context`：compact 预算参数 = 新模型 ctx（后端 ×0.5） |
| 原模型 | 切换前生效模型：`postCompact.model_code` 显式值 > 最近一条带 `model_code` 的消息 > 会话 `default_model_code` > 会话角色 model_id→AiModel |
| 目标小模型 | 用户在下拉选中的新模型 = `target_model_code`，压缩降级链第二候选 |
| failover_eligible | 额度类（quota/insufficient/billing/credit/余额/额度/429/rate limit）或连接类（连不上/timeout/HTTP 5xx）错误；`AiBillingException` 三类 code 同判 |
| ctx_over | 上下文超限类错误（context length/maximum context/too many tokens/超出上下文…）→ 触发 `need_big_model` 但**不**触发降级重试 |

## 3. 现状盘点（2026-11-26 工作树核实）

### 3.1 已落地（勿重复/覆盖）

| 能力 | 位置 |
|------|------|
| ctx/est 服务 | `Service/ModelContextService.php`：`contextTokens/estTokens/estMessagesTokens/estHistoryTokens/fmtCtx`，常量 `CTX_WORK_RESERVE=0.5 / AUTO_COMPACT_RATIO=0.6 / AUTO_COMPACT_MIN_MESSAGES=12` |
| auto-compact | `AgentRuntimeService::maybeAutoCompact`（行1066-1094）：est > ctx×0.6 → `SessionOpsService::compact($sid,8,$ctx×0.5)` |
| compact | `SessionOpsService::compact($sessionId,$keepRecent=8,$budgetTokens=0): bool`（行239-307）：摘要+保留尾部，预算裁剪保留尾部至 ≤budget；`generateSummary`（行347-379）模型链=角色 model_id→AiModel→session default_model_code；`sessionContextTokens`（行313-345）同链解析 ctx |
| API | `Chat.php`：`postCompact` 收 `target_context`（行477-493）；`getSessionConfig/postSessionConfig`（行331-434，metadata 键 work_mode/exec_tier/kb_ids/sandbox）；`postScanProviders` models 含 `ctx_label`（行570-600）；`postSend` 透传 `model_code` |
| 会话列 | `AgentChatSession::schema_fields_DEFAULT_MODEL_CODE` 已存在；建会话时写首回合 model_code（`AgentRuntimeService` 行400-402）；fork 透传 |
| 消息列 | `AgentChatMessage::schema_fields_MODEL_CODE`：每回合 user 消息 meta 落库（`ChatSessionManager::addMessage` 行149-152；`AgentRuntimeService` 行89-91） |
| 前端 | `agent-chat.js`：`#agentModelSelect`、`decorateModelOptions` ctx_label（行479-490）、`onModelChange` 仅赋值（行657-659）、`persistSessionConfig`（行1679-1684）、`loadSessionConfig`（行1509+）、`/compact` 斜杠命令与会话菜单「压缩历史」 |
| 模板 | `index.phtml`：`.ac-modal` 体系已存在（`#agentProjectModal` 参照）、`$modelItems` 已算 `ctx_label`（行36-46）可直接加 `ctx` |
| 路由 | 约定映射：`getSessionContext`→`GET session-context`（同 `getSessionConfig`→`session-config`），无需注册 |
| 额度异常 | `AiBillingException::getBillingCode()`：INSUFFICIENT_BALANCE/PROVIDER_QUOTA_EXCEEDED/PROVIDER_UNAVAILABLE；`classifyMessageToCode()`；provider 错误原文保留在 format 后 message 内 |

### 3.2 缺口（待施工）

1. 前端无切换守卫/三选弹窗（OPS `#ctx-modal` 未移植）。
2. `compact` 不接收摘要模型参数与降级链；返回 bool 无 skipped/need_big_model/used-model 信息。
3. 摘要输入无按候选模型 ctx 收紧的字符预算（现拼全量 transcript，每条 ≤1500 字）。
4. `postCompact` 不接收 `model_code`/`target_model_code`。
5. 无 `session-context` 端点（est_tokens + 生效模型）。
6. `session-config`/`getSessionConfig` 不含 `model_code`；`default_model_code` 列建后不再更新。
7. 模型清单无数字 `ctx`（只有 `ctx_label` 字符串）。

## 4. 需求拆解（用户原话 → 条目）

用户原话：「为了兼容上下文很小的模型切换，但是要告诉用户不建议当前长上下文突然切换成小的长上下文。硬要切换就是我说的算法，先尝试用原来的模型压缩（根据小模型的上下文，至少留一半的空间，因为小模型注定压缩不了大上下文），然后再切换交给小模型。如果大模型额度不够了，就尝试小模型，让小模型试试，不行就提示用户换大上下文的模型。先计划，再开发，验收。」+ 澄清：「小模型=用户要换的那个小模型」。

| # | 需求 | 验收要点 |
|---|------|---------|
| R1 | 切到小 ctx 模型且 est > 新ctx×0.5 → 三选弹窗警告 | 弹窗含 est/新旧 ctx/半预算；文案含「不建议/挤占工作空间」语义 |
| R2 | 「先压缩再切换」：原模型压缩到新ctx×0.5 预算后应用切换 | compact 带 `model_code`=原模型、`target_context`=新ctx、`target_model_code`=新模型；成功后 select 生效+会话持久化 |
| R3 | 原模型额度/连接故障 → 自动用目标小模型试压 | failover_eligible 才降级；小模型按自身 ctx 收紧输入；返回 used model |
| R4 | 全失败（额度/连接/ctx超限）→ 提示换大上下文模型 | `need_big_model` + 指引文案；弹窗保留可改选「仍要切换/取消」 |
| R5 | 「仍要切换」/「取消」 | 仍要→直接应用+持久化；取消→select 回退 |
| R6 | 压缩/生效模型解析以「实际在用」为准 | 显式参 > 最近消息 model_code > session default > 角色 |
| R7 | 回归 | 普通发送、auto-compact、/compact、工具调用、session-config、stream/sync 不破坏 |

## 5. 实施方案

### 5.1 后端 · Weline_Agent

**`Service/SessionOpsService.php`**

- `compact(int $sessionId, int $keepRecent=8, int $budgetTokens=0, string $modelCode='', string $fallbackModelCode=''): array`
  - 返回 `['ok'=>bool,'skipped'=>bool,'error'=>string,'need_big_model'=>bool,'model_code'=>string,'fallback_used'=>bool,'est_tokens'=>int]`（取代 bool；`maybeAutoCompact` 不用返回值，无破坏）
  - `skipped`：消息数 ≤ keepRecent+2 / transcript 空 / 摘要为空（区分于失败）
  - 摘要链交给 `generateSummaryWithFallback`
- `sessionEffectiveModelCode(int $sessionId): string`（新·public）：最近消息 model_code（倒序首个非空）→ `default_model_code` → 角色 model_id→AiModel code → ''
- `sessionEffectiveModelName(string $code): string`（新·private）：AiModel 按 model_code 查 name（供 contextTokens 家族匹配）
- `sessionContextTokens` 改用 `sessionEffectiveModelCode` 解析（与摘要链同口径）
- `generateSummaryWithFallback(AgentChatSession $session, array $toSummarize, string $primaryCode, string $fallbackCode): array`（新·private，替代 generateSummary）：
  - 候选 = [primary ?: sessionEffectiveModelCode] + [fallback 若不同]；逐候选：
    - `s_ctx = ModelContextService->contextTokens(code, name)`；`charBudget = min(60000, max(8000, int(s_ctx*0.55)))`（OPS `_history_char_budget` 对齐）
    - `transcript = buildTranscript($toSummarize, charBudget)`（新·private，OPS `_conv_history_text` 对齐：user/assistant 行 `角色：内容≤1500字`，旧→新累计至预算跳出）
    - `$ai->generate('', $code, 'agent', null, ['messages'=>[['role'=>'user','content'=>$prompt.$transcript]]], null, true)`
    - 成功非空 → 返回 used=code；`Throwable` → `isFailoverEligible` 且还有候选 → continue；否则 break
  - 末错分类：`isFailoverEligible || isCtxOverflow` → `need_big_model=true`
- 错误分类（新·private 静态，OPS hints 对齐 + AiBillingException）：
  - `isQuotaError`：billingCode ∈ {INSUFFICIENT_BALANCE, PROVIDER_QUOTA_EXCEEDED, PROVIDER_UNAVAILABLE} 或消息含 quota/insufficient/billing/credit/余额/额度/429/rate limit
  - `isFailoverEligible`：isQuotaError || 连接类（连不上/timeout/timed out/http 5xx）
  - `isCtxOverflow`：context length/context_length/maximum context/too many tokens/token limit/exceeds the context/上下文长度/超出上下文

**`Controller/Api/V1/Chat.php`**

- `getSessionContext`（新 → `GET session-context?session_id=`）：`{est_tokens, messages, model_code, model_name, ctx, ctx_label}`；est=estHistoryTokens(500)，model= sessionEffectiveModel 解析 + AiModel name + contextTokens/fmtCtx
- `postCompact`：增加 `model_code`（原模型）、`target_model_code`（目标小模型）透传；`target_context` 口径不变；返回 `{success, msg, data:{skipped, need_big_model, model_code, fallback_used, est_tokens}}`；失败且 need_big_model 时 msg 附「建议先切换到大上下文模型再试」
- `postSessionConfig`：`model_code` 键 → trim/长度≤64/`AiModel` active 校验 → 写 `AgentChatSession::schema_fields_DEFAULT_MODEL_CODE` + save（不走 metadata patch）
- `getSessionConfig`：返回 `model_code` = 会话 `default_model_code`
- `postScanProviders`：models[] 增加 `'ctx' => $ctxTokens`

**`Controller/Frontend/Chat.php` + `index.phtml`**

- `$modelItems` 增加 `'ctx' => $ctxTokens`
- 新增 `#agentCtxModal` 弹窗 markup（三按钮：取消/仍要切换/先压缩再切换）+ `.ac-ctx-*` 样式（复用 ac-modal 变量）

### 5.2 前端 · `view/statics/js/agent-chat.js`

- `modelCtxOf(code)`：`this.models` 找 `ctx`（int）→ 缺省解析 `ctx_label`（`/([\d.]+)\s*([KM])/i`）→ 0
- `onModelChange` → `guardedModelSwitch(prev,next)`（Promise<bool>）：
  - `!sessionId` 或 `next===prev` → true
  - `GET session-context`（不缓存，每次切换拉一次；catch → true fail-open）
  - `est<=0 || newCtx<=0 || est <= floor(newCtx*0.5)` → true
  - 否则 `showCtxModal({used,target,limit,ctx,compactModel:d.model_code||prev,targetModel:next})`
- `showCtxModal/closeCtxModal`：Promise 弹窗（OPS 同款，单实例 `_ctxResolver` 悬挂保护）
- 「先压缩再切换」：`POST /compact {session_id, target_context:info.ctx, model_code:info.compactModel, target_model_code:info.targetModel}` →
  - `success&&data.skipped` → 提示「历史较短无需压缩，继续切换」→ resolve(true)
  - `success` → `openSession(sessionId)` 刷新历史 → resolve(true)
  - 失败 → `ctxErr` 显示 msg（含 need_big_model 指引），按钮恢复，弹窗保留
- `applyModel(code)`：`modelCode=code` + `select.value=code` + `sessionId>0 → persistSessionConfig({model_code:code})`
- `loadSessionConfig`：`cfg.model_code` 存在且在模型清单中 → 恢复 `modelCode`+select 值
- `newChat` 不重置 modelCode（沿用现状：SPA 内选择延续，新会话首条消息写 default_model_code）

### 5.3 测试

- `SessionOpsService` compact 新签名/降级链：模块现有 phpunit 基建（`php bin/w phpunit:run --phpunit --module=Weline_Agent`）回归；新增分类器/候选链单测（若模块测试目录有 service 测试先例则随之）
- 手工 API 验证：`session-context`、`postCompact` 带参、`session-config model_code` 持久化

## 6. 验收方案（真实运行）

环境：`https://p05113ef3.test.weline.com/agent/frontend/chat`（FPC 穿章 `w_fpc_pierce` 取 `generated/framework/fpc_pierce_secret`；静态改动 URL 带 `_wb_nc=<unix_ms>`；验收浏览器禁缓存+抹自动化标志；交付后关闭）。

| # | 用例 | 预期 |
|---|------|------|
| A1 | 长历史会话切小 ctx 模型 | 弹三选窗，文案含 est/ctx/半预算数字 |
| A2 | 先压缩再切换（原模型有额度） | compact 用原模型成功，历史降到预算内，select 生效，session-config 持久化 model_code |
| A3 | 压缩失败 → 仍要切换 | 错误可见（含 need_big_model 指引时），切换生效 |
| A4 | 取消 | select 回退原值，不发 compact 请求 |
| A5 | 压缩降级 | 原模型额度不足（构造余额=0账户绑定）→ 自动用目标小模型试压：小模型装得下→成功注明 used；装不下→need_big_model 指引 |
| A6 | 会话恢复 | 切换后刷新/重开会话 → 下拉回到已切模型 |
| A7 | 回归 | 普通问答、工具调用、/compact、auto-compact、session-config 其他键、stream/sync 正常 |

A5 触发：本地盘点 `weline_ai_account`/`weline_ai_model`，造余额不足账户绑「原模型」（触发 AiBillingException 402），目标小模型用有余额账户；或直接调 `postCompact` API 构造参数验证降级链返回结构。

## 7. 风险 / 注意

- 工作区 128 modified + 69 untracked 在途变更；`ModelContextService.php`/`SessionOpsService.php` 未跟踪——施工前 `git status` 复核，增量编辑不覆盖。
- `compact()` 返回值 bool→array：仅 2 调用点（postCompact 用返回值、maybeAutoCompact 忽略），安全；Tests 若有 compact 断言需同步。
- 降级仅 failover_eligible：ctx_over/参数类错误不重试（OPS 对齐）；`AiBillingException` PROVIDER_UNAVAILABLE 归连接类可降级。
- transcript 字符预算按**候选模型自身 ctx**逐次重建（不可先拼一次复用）。
- `model_code` 持久化到列而非 metadata：`setSessionConfig` 只写 metadata，需单独 setData+save；`postSessionConfig` 校验模型存在防脏值。
- JS/CSS 验收遵守 `_wb_nc`+禁缓存+FPC 穿章规则（`.devin/rules/local-browser-urls.md`）。
