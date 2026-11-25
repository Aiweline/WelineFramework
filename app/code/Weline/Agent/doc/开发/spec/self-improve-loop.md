---
status: verified
work_kind: process
feature_slug: self-improve-loop
module: Weline_Agent
updated: 2026-11-26
---

# 自改进闭环（Self-Improve Loop）· 增强版提示词与验收协议

> 用途：PM/编排方驱动「平台自己发现缺陷 → @派单 → 智能体修复 → 真实验证 → 台账闭环」的
> 可重复流程。本文是**派单提示词模板 + 体检矩阵 + 验证协议 + 台账格式**的单一事实源。
> R5（SELF-001 MemoryService）已验证链路可行；本文把它产品化并补齐遗漏面。

## 1. 闭环定义（七步，不可跳步）

```
① 体检   全维度功能体检（§3 矩阵逐项跑，产出缺陷候选清单）
② 立案   缺陷编 SELF-NNN，写 issue（§4 模板），证据必须真实可复现
③ 派单   经 mention（queue 模式优先）@ 目标角色/智能体，落 w_weline_agent_mention+task
④ 承接   智能体在实例会话内用工具链读码→改码→自验（php -l 等）
⑤ 验证   编排方独立复验：不轻信 agent 汇报，重跑探针/查库/看 diff（§5 协议）
⑥ 清单   task/mention 终态 + deliverable(code) + worklog 闭环
⑦ 汇报   验收台账追加轮次记录 + 缺陷台账状态流转 + 用户汇报
```

**铁律**：①体检必须全项跑（不许只看上轮失败项）；⑤验证必须独立复验；
任何一步缺证据 = 该用例不算通过，退回重做。

## 2. 角色分工

| 角色 | 职责 | 载体 |
|------|------|------|
| 编排方（PM） | 体检、立案、派单、独立验证、台账、汇报 | 本会话/PM 会话 |
| 承接方 | 读码、改码、自验、汇报改动点 | 角色实例会话（channel=agent） |
| 派单通道 | mention → AgentTask → Weline.Queue → executeTask → runTurn | `TeamDispatchService` |

## 3. 体检矩阵（每轮必跑全项）

> 状态标记：✅通过 / ❌失败(缺陷号) / ⚠️部分 / ⬜未验。每项需「本轮新证据」，不许沿用旧 ✅。

### L1 页面层（浏览器实测，零 JS error）
- [ ] L1.1 `/agent/frontend/chat` 渲染：侧栏三入口+会话列表分组+色点+模型选择器+@弹层+chip 条+图片按钮+模式/档位 chip
- [ ] L1.2 `/agent/frontend/team` 渲染：五 Tab（组织/项目/任务/监控/流程）+角色管理
- [ ] L1.3 `/agent/frontend/flow` 渲染：流程列表+画布+AI 生成抽屉+节点四按钮
- [ ] L1.4 小屏抽屉（390px 汉堡菜单）chat/team/flow 三页
- [ ] L1.5 底部版本行含「下载桌面版」三页一致

### L2 API 冒烟（curl 全量，含 `_wb_nc` 防负缓存）
- [ ] L2.1 GET 类全端点 200：chat/{sessions,history,models,mention-candidates,mention-tree,mentions,session-config,session-context,workmodes,usage,export}、team/{org,projects,project}、task/tasks、monitor/{overview,projects,roles,traces,timeseries,digest,models}、flow/{flows,roles,agents,models,flow,runs,run,export}、role/{list,agents,form-meta,options}、project/{projects,integrations}、deliverable/list、browser/status
- [ ] L2.2 POST 类安全端点：session-config GET/POST、tool-approval 回写、task/approve 对不存在 id 返回正确错误
- [ ] L2.3 路由完整性：新增控制器方法后 `s:up` 重建路由（generated/routers 编译产物）

### L3 会话操作
- [ ] L3.1 send/postSend 同步回合落库（user+assistant 消息）
- [ ] L3.2 stream/postStream SSE 事件序：session→agent_info→chunk→content→done
- [ ] L3.3 thinking 事件（reasoning 模型）
- [ ] L3.4 会话操作六件套：export MD / rewind / fork / compact / archive / usage
- [ ] L3.5 rename / clear / delete / unarchive
- [ ] L3.6 session-config：work_mode/exec_tier/model_code 持久化+resolved 回读

### L4 工具调用链（真实工具落库，非叙述）
- [ ] L4.1 filesystem.read：权限→类加载→参数→沙盒→执行→审计全链 success
- [ ] L4.2 filesystem.write：schema 无 action 时推断 write（D10 修复回归）
- [ ] L4.3 filesystem.delete / list
- [ ] L4.4 shell.execute：权限缺口状态（D12）——期望 Permission denied 不炸整回合
- [ ] L4.5 http.request / database.query / browser.ego 按角色授权实测
- [ ] L4.6 审批链：requires_confirmation 技能在 web 会话走 tool-approval 回写；agent 通道 auto_approve 策略（D11）
- [ ] L4.7 tool_call 审计行终态正确（无 stuck pending——D1 回归）

### L5 派单体系
- [ ] L5.1 mention-tree 分组树（组织/项目/角色/智能体/知识库/文件）
- [ ] L5.2 queue 模式：AgentTask queued→队列消费→done/failed+回流+审计
- [ ] L5.3 interrupt 模式：interrupt_at 写入+心跳边界中止
- [ ] L5.4 guide 模式：guided 状态+实例会话引导语，无任务
- [ ] L5.5 sync 模式：直接执行
- [ ] L5.6 组织外 @ → needs_context 补充清单
- [ ] L5.7 mentions 审计查询 API 全字段

### L6 流程画布
- [ ] L6.1 flows 列表/详情/画布渲染
- [ ] L6.2 canvas-sync 自动保存（宽松规范化+乐观锁+project 绑定）
- [ ] L6.3 canvas-session 三模式：assist（本节点+下游）/ task（角色对话）/ optimize（提示词）
- [ ] L6.4 flow.canvas 工具：agent NL→add_node/add_edge→版本+1→画布刷新
- [ ] L6.5 作用域强拒：assist 改上游节点被拒
- [ ] L6.6 node-task 派单→AgentTask done
- [ ] L6.7 duplicate/export/import/lint/generate/run/runs

### L7 团队平台
- [ ] L7.1 团队页五 Tab 数据渲染
- [ ] L7.2 角色管理 CRUD（Role.php 六端点+前端 tab）
- [ ] L7.3 项目 CRUD（**postSave owner_id——D14**）
- [ ] L7.4 任务列表/审批 approve/reject
- [ ] L7.5 监控矩阵/轨迹/时序/摘要
- [ ] L7.6 deliverable CRUD+状态流转

### L8 记忆与知识
- [ ] L8.1 memory 节点读写（getRelevantMemories access_count 落库——SELF-001 回归）
- [ ] L8.2 **search() whereLike fatal——D13**
- [ ] L8.3 forget/遗忘分支
- [ ] L8.4 知识库 chunk 检索白名单（@kb 提及→本轮检索）

### L9 模型与配置
- [ ] L9.1 /chat/models 全量目录（供应商分组）
- [ ] L9.2 workmodes 列表+解析链（turn>会话>角色>项目>默认）
- [ ] L9.3 scan-providers 供应商探测
- [ ] L9.4 model-context / getModelContext
- [ ] L9.5 **任务模型解析读会话 default_model_code——D9**

### L10 调度与后台
- [ ] L10.1 schedule CRUD/run/toggle（backend）
- [ ] L10.2 patrol 巡检服务
- [ ] L10.3 plugin scan/toggle（backend）
- [ ] L10.4 monitor digest/timeseries/traces
- [ ] L10.5 后台页：chat/deliverable/flow/memory/monitor/plugin/role/schedule/skill/session 各 listing 200

### L11 数据与队列完整性
- [ ] L11.1 无 stuck 状态：task queued 超时未消费、tool_call pending、mention recorded 超期
- [ ] L11.2 外键/孤儿：mention.task_id、task.instance_session_id、deliverable.ref_id 指向有效
- [ ] L11.3 schema 一致：module.php 版本 vs w_module_version vs 实际列
- [ ] L11.4 队列表消费：AgentTaskDispatchQueue 无积压

### L12 安全与边界
- [ ] L12.1 沙盒围栏：工作区外路径读写被拒（D7 回归）
- [ ] L12.2 权限校验：未授权技能工具调用被拒且如实回报
- [ ] L12.3 FPC 穿章：无 w_fpc_pierce 的后台/前台访问行为正确（302 登录或穿章放行）
- [ ] L12.4 XSS：前端动态内容 textContent（团队页/会话列表）

## 4. Issue 模板（派单提示词 · 复制即用）

```text
【Issue SELF-NNN · P{0-3} {缺陷|需求}】{一句话标题}

背景：{模块/文件/功能面}

已实测证据（必填，禁止臆测）：
- {探针/命令/HTTP 响应/DB 查询的真实输出，含行号}
- {复现步骤：入口→操作→实际 vs 期望}

根因定位（若已知）：{文件:行号 + 机制解释}

修复范围（硬约束）：
- 只允许改：{文件白名单}
- 禁止：改方法签名/返回结构、动无关文件、引入新依赖、改测试断言迁就实现
- 风格：跟随所在文件既有约定（中文注释、紧凑写法）

已知平台坑（必须遵守）：
- toModels()/fetchArray() 行模型 _primary_key=''，save() 静默丢写；写操作必须
  clone ObjectManager::getInstance(X::class)->clearData()->load($pk) 重载再 save()
  （范式：TeamDispatchService::interruptTarget）
- opcache.validate_timestamps=0：改完代码必须 server:reload 才生效（agent 侧
  已可用 shell.execute 跑 php bin/w server:reload，若无权限则汇报由编排方 reload）
- filesystem.write 的 action 推断已内置（D10），但仍建议显式传 action 字段
- shell.execute 无 shell.* 权限授权时必 Permission denied——本任务禁止依赖它
- requires_confirmation/is_dangerous 技能在本通道走 auto_approve_tools 白名单；
  若遇审批超时，汇报而非重试死循环

验收标准（编排方将独立复验，你需保证代码正确）：
- php -l 语法通过
- {针对缺陷的真实运行验证步骤，含期望 DB/API 结果}
- {回归项：不得破坏的相邻功能}

完成后汇报格式：
1. 改动清单（文件:行号 + 一句话）
2. 根因确认/修正说明
3. 自验结果（命令+输出摘要）
4. 遗留风险
```

## 5. 验证协议（编排方独立复验 · 不许跳）

| 步骤 | 动作 | 合格线 |
|------|------|--------|
| V1 静态 | `php -l` 全部改动文件 + `git diff` 审范围 | 语法过、只动白名单文件 |
| V2 定向 | 重跑 issue 里的复现探针 | 缺陷现象消失 |
| V3 数据 | DB 查询验证落库（计数/状态/字段） | 真实行变化，非缓存 |
| V4 回归 | 跑相邻功能探针 + 相关 PHPUnit | 不破坏既有行为 |
| V5 热载 | `server:reload` 后复测（opcache=0 必做） | reload 后行为一致 |
| V6 链路 | task/mention/deliverable/worklog 终态齐全 | 审计闭环无断点 |

**反模式（禁止）**：只看 agent 文字汇报就标 ✅；只 php -l 就算修复；
复用上轮探针结果不重跑；改测试迁就实现；绕过沙盒/权限"验证"。

## 6. 台账格式（验收台账.md 追加规范）

- **轮次记录**：`R{n}（主题）`：体检矩阵全项结果摘要 + 新发现缺陷号 + 派单/验证证据链 + 遗留项
- **缺陷台账**：`D{n}` 连续编号；状态机 `⬜未修 → 🟡已派单 → 🔧已修待验 → ✅已修+实测 / ⚠️绕行 / ❌修复失败退回`
- **用例台账**：L1-L12 逐项状态+本轮证据；失败项必须挂缺陷号
- 每条证据必须含：探针命令或 HTTP 请求 + 关键输出 + 时间

## 7. 轮次规则（防遗漏）

1. **全项重跑**：每轮从 §3 矩阵头跑到尾，不按上轮缺口裁剪——回归面会随并行会话改动漂移
2. **新证据**：每个 ✅ 必须有本轮产生的证据（命令输出/截图/DB 行），旧证据只作参考不作数
3. **缺陷即立案**：体检发现任何 ❌ 立即编 SELF-NNN 立案派单，不攒批、不口头记录
4. **一单一验**：每个 SELF-NNN 独立验证闭环后才开下一单（除非缺陷同根因可合并，需注明）
5. **绕行≠修复**：⚠️绕行必须写明绕行手段+根治 issue 号；不许把绕行记成 ✅
6. **收尾条件**：矩阵全 ✅（⚠️需用户豁免）+ 缺陷台账无 ⬜/🟡/🔧 + 轮次记录含证据链 → 目标可标完成

## 8. 派单通道实操备忘（本机环境）

- 建项目：`w_weline_agent_project` workdir=框架根、sandbox=true（围栏内可写 app/code）
- 通用助手 role_id=2 agent_code=chat_agent，实例会话 (project×role×agent_code) 幂等
- 实例会话需预置：`metadata.auto_approve_tools=["filesystem.write","filesystem.delete"]`
  + `default_model_code` 选可用模型（当前 `auto/glm-5.3-flash`，workbuddy 通道）
- role.model_id 兜底：general 角色 model_id=314（glm-5.3-flash）
- 派单：postStream/postSend 带结构化 mentions `[{type:"agent",id:2,agent_code:"chat_agent",delivery:"queue",prompt:"..."}]`
  或直接 TeamDispatchService::dispatchMention 等效路径
- 队列消费：Weline.Queue cron 自动消费 AgentTaskDispatchQueue；sync 任务直接 executeTask
- 验收后清理：探针数据（测试 memory 节点/临时 flow/测试项目）删除，不污染正式数据
