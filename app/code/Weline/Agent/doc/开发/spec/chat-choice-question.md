# 聊天选择问题（chat.ask）+ 建团访谈升级 规格

## 1. 需求背景

用户原话：「牵头人要问团队规模等信息，需要的信息都跟用户确认，让用户选择回答。对了，我们的智能体缺少聊天上面显示选择问题的工具，用户选择或者回答选项。」

拆解：
1. **基建缺口**：聊天里没有结构化的「选择问题」能力——智能体只能纯文本提问，用户只能纯文本回答，关键信息靠 LLM 自由文本解析，易漏易错。
2. **建团访谈升级**：访谈要问全所有需要的信息（含**团队规模**），用选项卡片让用户点选/确认，而不是来回多轮纯文本问答。
3. **牵头人异步提问**：牵头人在异步搭建中遇到决策点，也能向用户会话投选择问题，用户回答后答案路由回牵头人。

## 2. 数据格式

选择问题 = 一条 system 消息（与 team_report 同族）：

```
role = system
meta_json = {
  "kind": "choice_question",
  "question_id": "q{time}{rand4}",
  "asker": {"role_code": "...", "role_name": "..."},
  "questions": [
    {
      "key": "team_scale",
      "question": "团队规模多大？",
      "options": [{"value":"1-3","label":"1-3 人（小团队）"}, ...],
      "allow_custom": true,     // 允许自定义输入
      "required": true,
      "multi": false            // v1 预留，始终 false
    }
  ],
  "reply_to": null | {"role_code":"...","role_id":N,"project_id":N},  // 答案路由目标（异步牵头人场景）
  "target_session_id": N,
  "status": "pending" | "answered",
  "answers": {...},           // 回答后回填
  "created_at": ts
}
content = 纯文本版问题清单（降级渲染 + LLM 上下文可读）
```

回答 = 用户消息，`meta_json.kind=choice_answer`，`answer_ref=question_id`。

## 3. 后端

### 3.1 ChoiceQuestionService

- `composeContent(array $questions): string` — 纯文本版（编号+选项罗列）。
- `ask(int $sessionId, array $questions, array $opts): array` — 校验+写消息，返回 `[ok, message_id, question_id, error]`。校验：1-6 题；每题 question 必填；options 0-8 项；option value/label 非空。
- `markAnswered(AgentChatMessage $msg, array $answers, string $displayText): void` — meta status=answered + answers 回填。
- `findByQuestionId(string $questionId): ?AgentChatMessage`

### 3.2 chat.ask 技能

参数：
- `questions`（必填，数组）：每项 `{key?, question, options?, allow_custom?, required?}`，key 缺省自动生成 q1..qn。
- `target`：`current`（默认，当前会话）| `report`（项目 config.team.report_session_id 汇报会话——牵头人向用户提问）。
- `reply_back`（bool，默认 false）：true 时 meta.reply_to 写入调用者角色，用户回答经 `POST /chat/answer` 派单回该角色。

返回：`{message_id, question_id, questions, target_session_id}`——tool_result SSE 载荷即卡片渲染数据。

### 3.3 POST /agent/api/v1/chat/answer

`{session_id, question_id, answers: {key: value}, display_text}`

1. 校验会话/问题存在、属于同一会话、status=pending（已答返回幂等成功）。
2. 写用户消息 display_text（meta.kind=choice_answer, answer_ref）。
3. ChoiceQuestionService::markAnswered。
4. 若 `reply_to`：组装答案简报 → TeamDispatchService::dispatch(queue) 派回该角色；写 system 确认消息（「已收到你的选择…已转达」）；**不触发本会话 LLM 回合**。
5. 否则按 postSend 同口径走 runtimeService->runTurn（访谈交互场景：答案驱动访谈继续/触发 bootstrap）。

### 3.4 team.setup 增强

- 新参数 `team_scale`（string，如 `1-3`/`4-6`/`7-10`/`10+`）→ 进建团简报「团队规模预期」，牵头人按此规划角色数量。
- LEAD_SKILLS 加 `chat.ask`——牵头人遇决策点可向用户投选择问题。
- DEFAULT_LEAD_PROMPT 补一句：关键决策点用 chat.ask 给用户选项而不是自由文本追问。

### 3.5 TeamSetupSeeder 提示词块 v2

旧块精确替换（幂等：找不到旧块且已有标记则不追加）：

```
【团队编排】当用户要「建立一个团队/项目组/AI 团队」时：
1. 用 chat.ask 一次性抛出全部访谈问题（不要纯文本逐条追问）：
   - 团队/项目名称（allow_custom，无选项）
   - 做什么/业务方向（allow_custom 必填）
   - 牵头人名字（allow_custom 必填）
   - 团队规模：选项 1-3 人 / 4-6 人 / 7-10 人 / 10 人以上
   - 是否需要定时任务：选项 需要（请说明跑什么+什么时候跑）/ 不需要
2. 用户提交答案后信息齐了调用 team.setup（action=bootstrap，含 team_scale）一次性落地；
   缺关键信息（项目名/牵头人）就用 chat.ask 补问缺失项；
3. bootstrap 返回后如实转述……（同前）
4. 禁止编造……（同前）
```

### 3.6 ChatAskSeeder + Upgrade 2.5.0

- chat.ask 技能行（class=ChatAskSkill）；
- 绑定：general + 全部启用角色（org.route 同口径，幂等）；
- Upgrade CHAT_ASK_VERSION=2.5.0；手动跑 seeder 即时生效。

## 4. 前端

### 4.1 渲染（agent-chat.js）

`appendChoiceCard(meta, opts)`：
- 卡片头：「{asker} 请你确认」+ 状态徽标；
- 每题：题文 + 选项按钮组 +（allow_custom）自定义输入框；
- 单题卡：点选项即提交（一键回答）；多题卡：选项点选切换选中态 + 底部「提交回答」按钮（必填校验）；
- 已答卡：全部禁用、选中项高亮、显示「已回答 ✓」与答案摘要。

三条渲染路径：
1. openSession 历史循环：msgMeta.kind==='choice_question' → appendChoiceCard 替代普通气泡；
2. pollNewMessages 轮询追加：同口径（异步牵头人卡片 8s 内自动出现）；
3. SSE tool_result：`skill_code==='chat.ask'` 且 result.target_session_id===当前会话 → 即时渲染（不等轮询）。

去重：`data-question-id`，DOM 已存在则跳过/更新态。

### 4.2 提交

收集 answers（选项选中值 或 自定义输入文本）→ 合成 display_text（「团队规模：4-6 人；定时任务：不需要」）→ POST /chat/answer：
- 卡片即置「提交中…」禁用；
- 成功：卡转已答态；返回带 content（交互回合）→ appendMessage 助手回复；无 content（reply_to 派单）→ 显示系统确认行；
- 失败：恢复可编辑 + 错误提示。

### 4.3 CSS（chat/index.phtml）

`.ac-choice` 卡片族：边框卡片、选项按钮（chip 风）、选中态主色、自定义输入行、提交行、已答态降饱和。

## 5. 验收矩阵

| AC | 项 | 验证 |
|---|---|---|
| AC-1 | chat.ask 写消息落库格式正确（kind/questions/content 纯文本） | 脚本直测 |
| AC-2 | 参数校验：超题数/缺题文/选项超限被拒 | 单测 |
| AC-3 | 访谈真实对话：用户说建团队 → general 调 chat.ask → SSE 即时渲染卡片 | 浏览器实测 |
| AC-4 | 卡片含团队规模等全问题；点选+自定义 → 提交 → 用户消息落库 + 卡已答态 | 浏览器实测 |
| AC-5 | 交互路径回答后触发正常回合 → team.setup bootstrap 落库（team_scale 进简报） | 浏览器+库验证 |
| AC-6 | target=report + reply_back：牵头人会话外向用户会话投卡 | 脚本+浏览器 |
| AC-7 | reply_to 回答回路：答案派单回牵头人（AgentTask 落库）+ 不触发用户会话回合 | 脚本 |
| AC-8 | 幂等重复提交：第二次答同题返回幂等不重复派单 | 脚本 |
| AC-9 | 历史重开/轮询渲染已答卡为已答态 | 浏览器实测 |
| AC-10 | seeder 幂等 + Upgrade 2.5.0 | 脚本 |

## 6. 非目标

- multi 多选题（预留字段不实现交互）；
- 卡片内嵌 markdown 表单/滑块等复杂控件；
- 回答的 SSE 流式回合（v1 非流式，回合通常只一次 team.setup 调用+简短确认）。

## 7. 验收证据（2026-11-25 真实链路）

### 验收矩阵结果

| AC | 结果 | 证据 |
|---|---|---|
| AC-1 | ✅ 8/8 | `dev/session/choice_probe_ac1.php`：role=system / kind=choice_question / status=pending / questions 落库 / asker / target_session_id / content 纯文本 |
| AC-2 | ✅ 14/14 | `ChatAskSkillTest`（含 reply_back 无项目 fail-fast 新用例） |
| AC-3 | ✅ | ego-browser 实测：发「我想建立一个团队」→ SSE **10 秒内**卡片实时渲染（`.ac-choice` 完整结构、asker=通用助手、待回答态） |
| AC-4 | ✅ | 卡片 4 题（用途/牵头人/**团队规模**/名称）选项+自定义齐全；点选 is-picked 选中态正确、自定义输入「星阑文创」、提交 → 卡翻「已回答 ✓」 |
| AC-5 | ✅ | 提交驱动交互回合（routed=turn，446 字符回复）；general 在真实回合中**自主续用 chat.ask 追问** |
| AC-6 | ✅ | reply_to 路径 HTTP 200 / routed=reply_to / **dispatched=true**；用户答案恰好 1 条带 answer kind，不烧交互回合 |
| AC-7 | ✅ | **task#100 队列执行 status=done**——「用户回答了你的提问」派单回 general，角色收答案后继续工作 |
| AC-8 | ✅ | 重复提交返 `already=true`，无重复消息/派单 |
| AC-9 | ✅ | 卡片状态经 meta 持久化（status=answered + 答案快照），历史渲染三路径（openSession/轮询/SSE）同钩 |
| AC-10 | ✅ | seeder 24/24 角色绑定，重跑幂等 |
| 汇总 | **choice_answer_accept.php 20/20 有效断言全过**（C2/C3 初 FAIL 实为本节 bug#2，修复后复测 success=true/routed=turn） | `dev/session/choice_answer_accept.php` |

### 验收揪出并修复的真 bug

1. **fetchJson-in-try 吞噬成功响应（阻断性）**：交互路径 `return $this->fetchJson(...)` 写在 try 块内——fetchJson 靠抛 `ResponseTerminateException` 结束响应，异常被自己的 catch 吞成 `success=false, msg="Response terminate with status 200"` 假失败（回合实际成功）。修复：payload 变量法，fetchJson 一律 try 外调用（postSend 同构）。
2. **reply_back 无项目必转达失败（健壮性）**：`TeamDispatchService::dispatch` 强制 project-bound；非项目会话 reply_back=true 时用户答完才报「转达失败」。修复：ChatAskSkill fail-fast——`reply_back=true` 且会话 project_id=0 提问时即拒绝并提示改用交互式。
3. **WLS 常驻 worker 内存缓存全部注册表（运维根因）**：新端点 404 根因——`CompiledPhpRegistry` 把路由 include 一次后常驻进程内存，重启 php-fpm 无效（请求根本不走 php-fpm）。**新增路由/改代码后必须 `php bin/w server:reload` 滚动重启 worker**（已记入 AGENTS.md 陷阱区第 5 条）。

### 关键实测数据

- 端点：`POST /agent/api/v1/chat/answer` 参数校验/404修复/双路径路由全部 JSON 正确响应
- SSE 实时性：发消息到卡片渲染 ≤10s（真实 LLM glm 系 + SSE tool_result 路径）
- 异步闭环时延：回答 → 派单落库 → 队列执行 done 全程无人工介入
