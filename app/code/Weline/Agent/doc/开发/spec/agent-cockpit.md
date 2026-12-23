# 智能体驾驶舱（Agent Cockpit）

> 前端总览主管界面：一屏看清各项目下各流程状态、待办审批与今日待办，并就地审查批准。
> 落地日期：2026-12-23 · 模块：Weline_Agent · 页面：`/agent/frontend/cockpit`

## 1. 定位与边界

驾驶舱回答三个问题：

1. **各项目、各流程现在怎么样？**（运行中 / 失败 / 最近一次 / 调度 / 产物）
2. **什么在等用户拍板？**（任务审批 / 产物复核 / 流程运行异常 / 工具授权）
3. **今天还有什么？**（今日待办时间线 + 今日定时）

边界：只读聚合 + 复用既有审批 API。驾驶舱**不改**任务状态机、不执行流程、不新建表、不接管 FlowRunner/AgentEngine。

## 2. 页面信息架构（顶部 tab）

页面 `/agent/frontend/cockpit`（自包含全屏应用页，与 chat/flow/team 同族，不走 theme layout）：

- 顶栏：项目筛选、统计窗口（7/14/30 天）、刷新、自动刷新（30s，页面隐藏时暂停）、更新时间。
- KPI 带：待审批任务 / 待复核产物 / 异常运行 24h / 运行中 / 今日定时；卡片可点，跳到对应 tab + 过滤。
- **总览**：项目卡（流程状态、在跑/待批/失败/待复核/今日定时、活跃流程迷你行、最近活动）+ 右栏「今日待办」。
- **待办审批**：统一收件箱（任务 / 产物 / 运行 / 工具授权），筛选 chips；卡片可展开详情，就地批准/拒绝/退回，或深链来源。
- **流程矩阵**：按项目分组，流程行的运行/在跑/待批/失败/最近运行/调度摘要，点行打开画布。

## 3. 数据通道

| 用途 | 入口 |
|------|------|
| 只读聚合 | `GET /agent/api/v1/cockpit/summary?project_id=&days=` → `Controller/Api/V1/Cockpit.php` → `Service/CockpitService::summary()` |
| 任务批准 | `POST /agent/api/v1/task/approve {task_id}`（既有） |
| 任务拒绝 | `POST /agent/api/v1/task/reject {task_id}`（既有） |
| 产物复核 | `POST /agent/api/v1/deliverable/status {deliverable_id,status}`（既有） |

**为什么不用 BinQuery**：`AgentQueryProvider::op()` 的操作 `auth=backend`，前端页 worker 会话是 frontend area，实测
`agent.listProjects` 返回 `Operation authorization requirements are not satisfied.`（同一浏览器后台页成功）。
本模块既有前端应用（chat/flow/team）全部使用 `/agent/api/v1/*` HTTP 契约；驾驶舱沿用同族机制，
不为前端页伪造后台鉴权，也不引入第二套权限通道。

## 4. 聚合规则（CockpitService）

- 纯 ORM（禁手写业务 SQL），每类模型都有扫描上限（项目 200 / 流程 500 / 运行 3000+在途 500 /
  任务 800+待批 300 / 产物 600+待复核 300 / 调度 300）。
- KPI 计数走 `COUNT` 真值，不拿截断列表长度冒充全量。
- 复用 `FlowStatsService::statsForFlows()` 取流程的 token/产物/最近运行统计。
- 非终态运行跨窗口补齐（创建早于窗口但仍在跑/待批的不能漏）；在途任务同理。
- 今日待办按桶配额保留（审批/失败/运行/定时），审批积压不会饿死今日定时。
- 今日完成/失败计数按 `finished_time >= todayStart` 单独取，并分项目回填。
- 单腿异常不炸整页：`warnings` 返回失败腿 key，前端顶部降级条提示，其余数据照常。
- 工具授权是限时审批（约 120s）：超过 150s 标「已超时」，只读标注，不在驾驶舱写库。
- 运行超过 30 分钟无进展标注「疑似卡住」，只标注不收割。

## 5. 深链

- 任务 / 产物 → `/agent/frontend/chat?session={session_id}`（chat 已支持 `?session=` 深链）。
- 流程 / 运行 → `/agent/frontend/flow?flow_id={flow_id}`（flow 已支持 `?flow_id=` 深链）。

## 6. 权限与安全

- 权限面与模块既有前端应用一致：API 无新增鉴权模型；审批写操作复用既有 task/deliverable 端点。
- 页面所有动态内容用 `textContent`/DOM 构建，不使用 `innerHTML` 注入。
- 聚合数据含任务提示词/产物摘要，属于内部管理信息；如需更高保密级别，应先给 chat/flow/team 统一加登录门禁，
  而不是只在驾驶舱做半套。

## 7. 前端资产与约定

- 模板：`view/templates/frontend/cockpit/index.phtml`；`@Extra type=fpc enabled=false`。
- JS：`view/statics/js/agent-cockpit.js`，在 `weline.modules.js` 注册为 `agentCockpit`（`data-weline-load="agentCockpit"`）。
- CSS：`view/statics/css/agent-cockpit.css`（`--ck-*` 变量，沿用 Agent 暗色暖调 accent `#d97757`）。
- 改静态文件后必须 republish 到 `generated/static/live/{host}` 并 bump `?v=`（浏览器 immutable 缓存）。
- 新增 `.phtml` 里的字面 `<section>` 必须带非空 `weline-code`（`php bin/w frontend:check-section-code`）。

## 8. 验收

- 单测：`vendor/bin/phpunit --bootstrap app/code/Weline/Agent/Test/bootstrap.php app/code/Weline/Agent/Test/Unit/Service/CockpitServiceTest.php`
- 聚合探针：dev 临时脚本（见验收台账本轮记录）。
- 浏览器真机：三 tab 切换、项目筛选、KPI 联动、审批卡展开、深链 href、无 console error。
- 写路径：临时任务拒绝 → cancelled；临时产物批准 → approved（验收后清理）。

证据与轮次记录：`doc/验收台账.md`。
