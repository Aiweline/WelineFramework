# 流程健康巡检 + 流程页产物/统计/手风琴（flow-health-patrol）开发规格

> 需求背景（用户原话归纳）：①排查「任务都完成了但还在跑」的 token 无限消耗泄漏，需要全流程定时巡检；流程定时关闭时下面角色/子智能体要跟着停，否则一次性流程会一直跑；②流程界面要有产物管理入口，按时间倒序看该流程产物；③流程列表每行显示运行次数/tokens/产物数/上次运行，可点击数字跳对应位置；④表格行可手风琴展开异步加载运行状态详情，运行记录可「打开编排」也可「打开会话」跟牵头人提需求。

## 1. 目标与范围

- **巡检收割**：常驻 cron（`agent_health_runner`，*/5min）全量扫描四类泄漏——僵尸 flow_run/node_run、僵尸 queued 任务、disabled 流程级联（在途 run 取消 + 节点巡检停用）、token 用量异常告警。
- **disabled 即时级联**：`POST /flow/save` 状态降级为 disabled 时同步触发级联，不等 cron。
- **流程页信息密度**：列表行统计（运行/↓tokens/产物/上次）+ 数字可点 + 手风琴展开运行记录（异步加载、有进行中 run 时 6s 轮询）+ 产物管理抽屉（时间倒序）+ 运行行三操作（详情/打开编排/会话）。

**明确不做**：flow 级 cron 调度新功能；token 异常自动断流（只告警，防误杀）；`awaiting_approval` 不收割（显式等人工的设计态）。

## 2. 泄漏点核对（实现前已实锤）

| 泄漏 | 修复前现状 |
|---|---|
| 僵尸 flow_run/node_run | 无任何收割器，worker 死亡即永久 running |
| 僵尸 queued 任务 | `reapStaleTasks` 只在监控页/会话读路径顺带跑，无 cron 常驻；queued 态无超时收割 |
| disabled 流程级联 | `syncNodePatrols` 只扫 `STATUS_ACTIVE` upsert、从不清理 → disabled 流程的节点巡检（scope=node, ref_id=`{flow_id}:{node_key}`）照跑烧 token；在途 run/任务继续跑 |

## 3. 设计

### 3.1 `Service/AgentHealthService`（巡检核心，7 个 sweep 分量）

| 方法 | 语义 |
|---|---|
| `reapStaleTasks` | 复用 `TeamDispatchService::reapStaleTasks`（实例会话心跳口径收割孤儿 running 任务） |
| `reapStaleQueuedTasks` | `AgentTask.status=queued AND created_time < now-1800s` → `failed`+error 留痕 |
| `reapStaleFlowRuns` | queued>30min→failed；running 但最近节点活动>30min（`lastRunActivityAt`=run 时间戳与全部 node_run 时间戳最大值）→failed；`awaiting_approval` 豁免 |
| `reapOrphanNodeRuns` | node_run pending/running 但所属 run 已终态/丢失 → failed |
| `sweepDisabledFlowRuns(?flowId)` | disabled/draft 流程的 queued+running run → `cancelled`（result_json 记 `reaped_reason`） |
| `sweepDisabledFlowPatrols(?flowId)` | 非 active 流程（含流程行丢失）的 enabled 节点巡检 → `disabled`；流程恢复 active 时 `upsertPatrol` 自动复活（实测验证） |
| `detectTokenAnomalies` | usage `ref_type=node_run` 近 1h 按 node_run→flow_id 聚合：单流程>500k 或全局>2M → `monitor_alert` 轨迹（`hasHealthAlertToday` 当日去重，只告警不断流） |

收割语义与正常失败同路径：`failRun`/`cancelRun` → run 终态 + `cascadeRunChildren`（node_run→failed/skipped、派生 AgentTask→interrupt_at 或终态）+ `AgentLedgerService::track('flow_run_reaped')` 审计。单轮 `SCAN_LIMIT=200` 防历史脏数据拖垮 cron。

**时间字段口径（实测坑）**：业务时间列是 `created_time/started_time/finished_time`（unix int，beforeSave 写入）；框架审计列是 `create_time/update_time`（datetime 串）。巡检一律用业务列。

### 3.2 `Cron/AgentHealthRunner`

`execute_name=agent_health_runner`，`cron_time=*/5 * * * *`，`unlock_timeout=10`；`execute()` 调 `sweep()` 返回各分量计数摘要（cron:task:collect 自动登记，系统 crontab 每分钟驱动）。

### 3.3 `Flow.php postSave` 即时级联

`status` 由非 disabled 变为 `disabled` 时同步调 `sweepDisabledFlowRuns(flowId)` + `sweepDisabledFlowPatrols(flowId)`——不等 cron；恢复 active 不触发（巡检由 PatrolRunner `syncNodePatrols`→`upsertPatrol` 下轮自动重建，enabled 复位）。

### 3.4 `Service/FlowStatsService` + Flow API 扩展

- `getFlows` 每行附 `stats={run_count,running_count,last_run_at,last_run_status,total_tokens,deliverable_count}`：run 聚合自 `AgentFlowRun`；tokens 聚合 `AgentUsageRecord(ref_type=node_run)`→node_run.flow_id；deliverable 关联 `AgentDeliverable(ref_type=node, ref_id='{run_id}:{node_key}')`→run.flow_id。
- `getRuns?flow_id=` 每行附 `tokens/deliverable_count/session_id`（`AgentChatSession.context_id='flow_run_{run_id}'` 反查，批量 IN 防 N+1）。
- `getRun?id=` 详情同上字段。
- 新端点 `getDeliverables?flow_id=&limit=` → `data.deliverables` 时间倒序（created_time DESC），含 run_id/node_key 归属。

### 3.5 前端（agent-flow.js + flow/index.phtml）

- 列表行 `.af-flow-stats`：`运行 N`(可点→手风琴) · `↓X tok` · `产物 N`(可点→产物抽屉) · `上次 X前`；`.af-acc-caret` 由 CSS `rotate(90deg)` 表开合态。
- 手风琴 `.af-flow-acc`：点「运行 N」或箭头 → `GET /runs?flow_id=` 异步渲染 ≤20 条 runrow（状态点/编号/相对时间/tokens·产物·耗时/input 截断/操作钮）；有 queued/running/awaiting run 时 6s 后自动再刷（收起即停）。
- runrow 操作：`详情`→底部日志面板（复用 showRunDetail，node_runs 明细+交接背景）；`打开编排`→同流程闪高亮/异流程 `openFlow` 切换；`会话`（仅 session_id>0）→ `/agent/frontend/chat?session={id}`（复用既有 `?session=` 深链）。
- 产物抽屉 `.af-del`（复用 af-chat 抽屉样式）：标题「产物管理 · {流程名}」+ N 项，条目=名称/version徽标/status徽标/`type · run#id · node_key · 时间`/url 链接/path/`<details>`查看内容；工具栏「产物管理」按钮=当前流程；统计行「产物 N」=任意流程不切画布直开。

## 4. 验收标准（AC）

| AC | 场景 | 期望 |
|---|---|---|
| AC-1 | cron sweep 全量 | 返回 7 分量计数；僵尸 queued 任务→failed、僵尸 run→failed、孤儿 node_run→failed、disabled 流程 run→cancelled、其巡检→disabled、token 超阈→monitor_alert（当日去重） |
| AC-2 | disabled 级联即时 | postSave active→disabled：在途 run 同步 cancelled（result_json.reaped_reason）、节点巡检同步 disabled、轨迹落账 |
| AC-3 | 巡检恢复 | disabled→active + patrol_runner：upsertPatrol 把巡检 enabled 复位 |
| AC-4 | 列表统计 | getFlows 每行 stats 六字段正确（flow#49 实测 21 runs/34.1M tok/44 产物） |
| AC-5 | 运行详情 | getRuns 行附 tokens/deliverable_count/session_id；getDeliverables 时间倒序含 run/node 归属 |
| AC-6 | 手风琴 | 统计行/箭头展开→异步加载 run 列表；详情→日志面板；打开编排→画布；会话→chat?session= 深链载入会话 |
| AC-7 | 产物抽屉 | 时间倒序、run/node 归属、查看内容可展开 |
| AC-8 | cron 注册 | `cron:task:collect` 后 agent_health_runner 在册，`cron:task:run -f` status=success |

## 5. 实测证据（2026-11-25/26）

- **AC-1**：造数 run47(queued)/48(running)/49(disabled-flow)/node114(孤儿)/task96(queued)/patrol19/token spike → 两轮 sweep：`flow_runs:2, queued_tasks:1, node_runs:1, disabled_runs:1, disabled_patrols:2, token_alerts:1` → DB 复核 run47/48=failed、run49=cancelled、node113/114=failed、task96=failed+error、patrol19=disabled、traj#1061/1077/1078 `flow_run_reaped` + traj#1062 `monitor_alert`（流程#20 60万tok）。二轮 sweep 全 0（幂等+去重）。
- **AC-2**：真实 API `POST /flow/save` flow#52 active→disabled → run#51 同步 cancelled（`reaped_reason=flow disabled: in-flight run cancelled`）、patrol#18 同步 disabled、traj 落账。
- **AC-3**：flow#52 disabled→active + `cron:task:run agent_patrol_runner -f` → patrol#18 enabled=enabled 复活。
- **AC-4/5**：getFlows 36 行 stats 全量返回；getDeliverables?flow_id=20 → 4 项时间倒序 `data.deliverables`；getRuns flow20 → run46 tokens=622179/deliverables=4/session_id=2049，reaped runs session_id=0。
- **AC-6/7**：ego-browser 实测——统计行渲染（运行 3/↓622.2k tok/产物 4/上次 1 小时前）；点「运行 3」手风琴异步出 3 runrow；「会话」→ `chat?session=2049` 会话 8 消息载入；「详情」→ 底部日志面板 node_runs+交接背景；「打开编排」→ flow#20 画布 4 节点加载；产物抽屉 4 项时间倒序+查看内容展开。
- **AC-8**：`cron:task:run agent_health_runner -f` → CronTask#112 status=success run_times=1。
- **契约测试**：`Test/Unit/Service/FlowHealthContractTest.php` 73 断言全绿（字段名/常量/方法存在性钉死）。
- **顺手修**：产物 version 徽标 `vv1`→`v1`（version 已含 v 前缀，JS 渲染重复）。

## 6. 遗留/边界

- `awaiting_approval` run 不收割（等人工，设计态）；queued run 阈值 30min、running 活性水位 30min——正常长流程节点持续推进不误伤（活性取全部 node_run 时间戳最大值）。
- token 告警阈值为保守初值（单流程 500k/h、全局 2M/h），后续按真实用量调。
- 手风琴 20 条上限、产物抽屉 100 条上限；超长历史需后续分页。
- 静态资源改动须 `deploy:upgrade` 同步 live 树（dev 直出模块源的页面不受影响，但 `?v=` 版本串为手工值，发布时注意 bump）。
