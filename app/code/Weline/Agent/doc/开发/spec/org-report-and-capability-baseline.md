# 组织完工汇报 + 执行岗能力基线（spec · 2026-11-26）

## 用户故事

用户作为组织所有者，在项目中 @测试工程师 派测试任务，期望：
测试工程师能**实际执行测试**（而非空谈能力）、产出**测试报告交付物**、
完工后**向上级汇报结论**，使项目流水线（测试→发布/打回）自动续走。

实测现状（任务 #133 证据）：team.setup 建团产物执行岗（开发/测试/评审/发布）
技能面仅 org.route+todo——**零执行工具**，测试工程师亲口承认
「没有文件系统读取、HTTP 请求或浏览器工具，无法实际测试」；
系统提示词写「测试结论经 org.route 上报」但 org.route **没有 report 动作**；
deliverable_register 不写角色归因（origin_type/origin_label 空）。

## 验收标准

### AC-1 report 动作（org.route）
- AC-1.1 下级角色 org.route action=report 传入结论 → 同步派单给直属上级，
  返回 task_id + 上级角色信息；任务 prompt 含「完工汇报」框架（来自谁/结论/交付物清单）。
- AC-1.2 组织顶层调用 report → 明确报错「已是顶层，直接向用户汇报」。
- AC-1.3 report 与 escalate 语义区分：escalate=需决策，report=完工知会+下一步建议。

### AC-2 交付物角色归因
- AC-2.1 org.route deliverable_register 写入 origin_type=role、
  origin_label=角色名(code)；后台列表/产出页签可见归属。
- AC-2.2 版本递升时归因保持最新登记角色。

### AC-3 执行岗技能基线（team.setup 指引）
- AC-3.1 建团指引明确：执行岗 skills 必须含 org.route+todo.write+todo.read
  +filesystem.read+filesystem.write+shell.execute（测试岗另含 http.request）；
  评审岗 filesystem 只读。
- AC-3.2 指引文本逐字存在于 buildPrompt 输出。

### AC-4 完工纪律（ContextBuilder 组织规则块）
- AC-4.1 含 org.route 的角色系统提示词含完工三件套硬规则：
  ①todo 收尾 ②deliverable_register 登记产出 ③report 向上级汇报；
  并明确「测试/评审/开发结论不登记不汇报 = 任务未完成」。
- AC-4.2 顶层角色规则：report 不可用 → 直接汇报用户。

### AC-5 存量修复
- AC-5.1 星阑文创项目执行岗（dev/reviewer/tester/release role 38-41）技能面
  补齐执行工具；协调岗（37）保持轻量。
- AC-5.2 真机重派测试任务：测试工程师用 http.request 实测页面 →
  登记测试报告交付物（带归因）→ report 给协调员 → 协调员收到并可续走。

## 明确不做

- 不改 dispatch 同步执行机制本身；不引入异步 report 收件箱（沿用同步派发通道）。
- 不做交付物审批流（已另有状态机）。
- 巡检机制不动（report 是主动汇报，巡检是被动兜底，两者互补）。

## UI 约定

- report 成功返回：`reported:true, task_id, to:{code,name}`，模型被告知
  「已向上级同步汇报；对用户回复转述汇报去向」。
