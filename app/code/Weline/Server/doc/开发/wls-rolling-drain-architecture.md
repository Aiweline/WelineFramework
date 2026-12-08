---
status: ready-for-plan
work_kind: bugfix+feature
feature_slug: wls-rolling-drain-lifecycle
module: Weline.Server
phase: P2-architecture
updated: 2026-12-08
session_path: dev/session/wls-rolling-drain-lifecycle.md
spec_path: app/code/Weline/Server/doc/开发/spec/wls-rolling-drain-lifecycle.md
---

# WLS 滚动排水与排水生命周期 — 架构设计

> 架构席(P2)产出。输入:spec ready-for-plan(同目录)+ 2026-12-08 生产实证(changanhanfu 两 HTTP worker drain 后 epoll 悬挂 13h/11h)。本文只设计不改码。

## 0. 现况盘点(代码实证)

### 0.1 已有机制全景

| 机制 | 位置 | 现状 |
|---|---|---|
| Planned-recycle 意向 | worker `exit_reason(memory_pressure_drain…)` → master | 工人触发内存阈后发意向,等 master TYPE_DRAIN 或 30s/12s 超时自排水 |
| 单名额串行槽 | `ServiceOrchestrator::$activePlannedWorkerRecycle`(单例)+ `$pendingPlannedWorkerRecycles`(队列) | 名义上已是「一次一个」,但**不是滚动闸**——缺陷见 §2 |
| 替补先行(new-first) | `startPlannedRecycleSurgeWorker` + `advancePlannedWorkerRecycleAfterReady` + surge READY 后 `sendDrainForActivePlannedRecycle` | reuseport/shared_fd 满足时热 surge 先行,READY 前不 drain |
| drain 生命周期决策 | `ControlMessage::drainLifecycleDecision`(L1056-1087) COMPLETE/CLOSE_IDLE/FORCE/WAIT | 函数本身逻辑正确(需求席已核) |
| 在途归零再等排水钟 | worker.php L3436-3457,`drain_wait_inflight_sec` 默认 120 | 内存类 DRAIN 先关监听等在途归零再起排水钟 |
| stop-all 兜底 | `waitForAllDrained` 超时→`terminateAllAfterDrain` | **仅 stop-all 流程有;planned-recycle 没有对应兜底** |

### 0.2 滚动闸为什么「有串行槽却仍会齐排」

`activePlannedWorkerRecycle` 名义上单例,但三条路径绕过:

1. **完成不闭环**:槽位清理挂在 `advancePlannedWorkerRecycleAfterReady`(新 READY 顶替旧 pid)与 drain-send 失败;`handleDrainingComplete`(L20319)**不清槽**。被排 worker 悬挂 → 槽位永不释放 → 后续 pending 队列全部积压——或更糟,槽位在新 worker 顶替 READY 时即被清掉(L20674-20679),**此时被排 worker 只发了 TYPE_DRAIN 还在排水生命周期中**,下一个 drain 立即放行。即:现语义是「替补 READY 即放行下一个」,**不以被排 worker 退出为生命周期终点**——这正是 spec EARS-ROLL-01 要求的「整个排水生命周期」与现实现的语义差。替补 READY 是下一 drain 的**必要条件**,但 spec 要求排水生命周期(含退出)也是串行粒度的一部分——见 §3 裁决 A2。
2. **自排水旁路**:worker `plannedRecycleAwaitMasterUntil` 超时(30s)与 `wlsHttpDrainAfterResponseIfRequested` 在内存/admission 紧急场景**直接自排水**,不等 master 闸。同步内存爬升下多个 worker 同时越阈、同时发意向,master 闸只放了第一个,其余 30s 后各自自排水——**事实上的齐排**,master 闸被自己的超时旁路架空。
3. **reload/restart 批量 drain**:reload 路径(`broadcastDrainToAll` / 批量 reload fiber)按代际或批次发 DRAIN,根本不过 planned-recycle 槽。reload 是用户可控操作,批量 drain 本身合理,但内存类 drain 与 reload drain 并发时无互斥,可叠加成事实齐排。

### 0.3 僵尸悬挂根因诊断(三个嫌疑点的裁决)

实证指纹:drain 后状态 S、零在飞、零连接、纯 epoll、存活 13h/11h。对照代码逐条裁决:

**R1(定罪)·长连接 fiber 永驻,在途归零等不到**:worker.php L3442 的归零条件是 `$activeRequests === 0 && $activeFibers === []`。`is_long_lived=true` 的 fiber(L6167,SSE/WebSocket/H2 经 `longLivedProtocolResolver` 识别)在 `WorkerFiberContextTracker::idleReleaseDecision` 中**无条件豁免释放**(L150-157,`reason=long_lived` 永不 release)。若一个长连接 fiber 的 waker 失效/连接端死而不自知(TCP 半开,内核 epoll 永不报 readable),该 fiber 永远悬在 `$activeFibers` 里 → **L3442 的归零条件永假,排水钟永不启动**。`drain_wait_inflight_sec` 本应是该路径的封顶——它确实兜底(120s 后照起排水钟),所以 R1 单独不解释 13h。**但它解释了为什么悬挂 worker 永远不进排水生命周期**,是关键共谋。

**R2(定罪)·排水钟启动后 DRAIN 决策可达但兜底链断在「决策之外」**:即使排水钟启动,drainLifecycleDecision 的 FORCE 依赖**主循环每轮都跑到 L2949-3011 的决策块**。该块在 `$shouldExit && $ipcDraining` 内执行,而整个 drain 闭环依赖 worker 主循环迭代。两个真实断点:(a)`drainDeadlines` hard 上限 `min(7200)`——配置上界 2h,与 spec「分钟级有界」直接冲突,spec §8.1 已点名;(b)更根本的:**整个排水退出链全部押注在 worker 主循环活着且单调推进**。fiber resume 中若执行阻塞调用(同步 DB/HTTP 客户端在 fiber 内退化阻塞是已知形态),主循环停摆,epoll 永不返回——进程表现出的正是「S 态、零在飞、纯 epoll、永不退出」。worker 侧任何 in-process 兜底(deadline/clock)都无法在循环停摆时自救。**结论:in-process 兜底在原理上不可信,必须有 master 侧进程级兜底**。

**R3(定罪)·planned-recycle 无 drain 完成看门狗**:`sendDrainForActivePlannedRecycle` 发出 TYPE_DRAIN 后,master 侧**没有任何定时机制**验证该 worker 在界内退出。stop-all 有 `waitForAllDrained` + `terminateAllAfterDrain`,planned-recycle 对等地什么都没有。surge watchdog(`schedulePlannedRecycleSurgeWatchdog`)只看 surge READY 超时,不看被排 worker 退出。于是:R1/R2 任一卡住 → worker 不死 → master 不查 → 13h 僵尸。kill 后 /blog 恢复,佐证僵尸本身占位/占内存加剧新代压力。

**R4(排除)·keep-alive 计数**:CLOSE_IDLE 路径(L3061)无条件 fclose 全部 `$connections` 并清空表,空闲 keep-alive 不可能阻断 FORCE/COMPLETE——但注意 L2980-3001 的计数口径:`connectionCount=count($connections)`。若连接被 fclose 但**未从 `$connections` 表 unset**(部分关闭路径只 fclose 不 unset——实证 grep:连接 EOF 处理路径有 unset,但 fiber 取消路径 wlsCancelActiveFiberForHttpConnection 的一致性未全核),则 `connectionCount>0` 永真 → COMPLETE 永不可达,只能靠 FORCE。这是次要嫌疑,列为实现期必核项(见 §5 C3),不定罪。

**R5(结构性)·重启升级坍缩**:L1816-1821:已 draining 再收 TYPE_DRAIN 只**放宽** hard 窗口(`max`),永不收紧。restart 级水位升级 drain 时,宽窗口被继承,排水反而更慢。这是 design bug,在滚动延迟下会被放大(spec §8.2 的冲突场景)。

## 1. 架构总览

```
worker(内存阈)                master/orchestrator                    worker(被排)
   │ exit_reason(intent)          │                                    │
   ├─────────────────────────────►│ RollingDrainScheduler(新)          │
   │                              │  pool 粒度串行闸 + 生命周期跟踪     │
   │                              │  1. 候补入队(可观察)               │
   │                              │  2. 轮次到→先验替补 READY           │
   │                              │  3. 发 TYPE_DRAIN ─────────────────►│ 关监听/在途归零/排水钟
   │                              │  4. 生命周期看门狗(新)◄─────────────┤ draining_complete / exited
   │                              │  5. 超时→升级链:重发→SIGTERM→SIGKILL │
   │                              │  6. 进程退出确认→槽位释放→下一个     │
```

核心改动:**把「串行槽」升级为「滚动排水调度器」,槽位生命周期 = 排水全生命周期(发 DRAIN→进程退出确认),并配进程级看门狗**。所有决策在 master,worker 之间零协调(spec §8.7)。

## 2. 冻结裁决(spec §8 的 8 个开放项)

**A1·悬挂上界 `P1_EXIT_BOUND_SECONDS = 600`(10 分钟)**。分层:drain hard deadline 收紧到默认 120s、配置上限从 7200s 压到 300s;master 看门狗在 hard+宽限(见 A4)后升级,任何路径总悬挂 ≤600s。7200 上限直接废弃——它名义是上限实际是悬挂许可证。

**A2·滚动闸语义:生命周期串行,不是发射串行**。同池(pool=role×监听族,HTTP 池/SSL 池各自独立)同一时刻至多一个 worker 处于「已发 DRAIN 且进程未退出确认」状态;下一个 drain 的双重前提:(a) 前者的替补 READY,(b) **前者进程已退出或已被看门狗强杀确认**。这与现实现(替补 READY 即清槽)不同——刻意收紧:齐排的代价是 503 实证,慢一排的代价被 A3 兜住。池规模=1 豁免(spec EARS-ROLL-03)。

**A3·排队与更紧急水位的优先级**:排队等轮次的 worker 若越 restart/OOM 带,**不提前齐排、不提前强杀**;它继续按既有 admission 语义拒绝新请求(它仍在监听时可服务),并**提升为队首**(priority jump,不越过正在排水的那一个)。若其内存触及 master 侧致命阈(现有 restart 逻辑),允许 master 对该 worker 单独发 restart 级 drain——这本身就是排水,自然入闸,语义不分裂。齐排在任何情况下不是解。

**A4·看门狗升级链(master 侧,新)**:发 TYPE_DRAIN 时刻 T0。(1) T0+hard+`drain_wait_inflight_sec`+30s 宽限(默认总 ~270s)未收到 `draining_complete` 且进程仍活 → 重发 TYPE_DRAIN(收紧窗口,不放宽——修 R5);(2) +60s 仍无 → SIGTERM(worker 有 SIGTERM→gracefulExit 路径,worker.php L2476);(3) +30s 仍活 → SIGKILL 并登记 `drain_watchdog_kill` trace。全程上界 ≈360s ≪ 600s 预算,留余量给极端路径。看门狗对 planned-recycle/reload/max_requests 全部 drain 生效(A5)。

**A5·滚动闸作用域**:内存类(memory_pressure_drain/restart、zend_mm_ratchet、fiber_output_buffer_overflow)**必须**过闸;max_requests 回收**纳入**闸(它本就走 planned-recycle 同路,且 stagger 机制证明同排有害);reload/restart 批量操作**豁免串行闸但生命周期看门狗照管**——用户操作语义是整代替换,串行化会把 reload 拖成小时级;其与内存 drain 的并发叠加由「生命周期串行」自然限制(内存 drain 遇到 reload 批量排水时,闸视其为排水生命周期占用,排队等待,reload 完成后继续)。worker 自排水旁路**废除等待超时的自主决心语义**,改为:超时未获 master DRAIN → 重发意向并上报,只有 master 失联(IPC 断)才允许自排水(此时 master 已死,无所谓齐排)。

**A6·替补失败降级**:surge 拉起失败/超时(现有 120s watchdog)→ 不越过闸、不 drain 下一个;重试上限 3 次指数退避(30/60/120s);三次失败 → 放弃本轮滚动,被排 worker 继续服务(它不 drain 就不损失容量),报警 trace `rolling_drain_replacement_failed`。这是显式降级不是静默齐排。

**A7·真机验收环境**:changanhanfu 生产观察窗(三站同机天然内存压力)+ 缩阈注入夹具;探针走 SSH 本机 127.0.0.1+Host 头(production_http_probe 军规),动态路径 /blog,密度 5s/跳,覆盖 ≥2 个完整代际。

**A8·adaptive drain 提前量**:X=600s 倒排提前量在滚动延迟下的意义**保持原样不重估**——它是触发时间提前,不是排水时长;滚动延迟期间 RSS 继续爬升由 A3 的 admission/restart 语义接管,不要求改阈值(spec AC-PACE-ADMISSION-HEADROOM)。

## 3. 编排落点(master 侧机制)

新组件 **`RollingDrainScheduler`**(建议 `Service/Drain/RollingDrainScheduler.php`,被 ServiceOrchestrator 持有),状态机:

```
per-pool 队列条目: {worker_id, pid, reason, queued_at, priority}
ACTIVE 条目: {worker_id, pid, drain_sent_at, hard_deadline_sec, surge_id?, phase}
phase: awaiting_replacement → drain_sent → completing → (exit_confirmed) → done
                                    └── watchdog: regrant → sigterm → sigkill
```

- **入队**:`requestPlannedWorkerRecycle` 改投 scheduler(替代裸 pending 数组);priority=restart 带级 > drain 级 > max_requests。
- **放行条件**(每 master tick 评估):池内无 ACTIVE 或 ACTIVE.phase=done;队首替补 READY(池规模≥2);pool=1 直接放。
- **退出确认**:以进程级为准——`draining_complete` IPC 或 exited 消息或 PID 消失(`probeProcessState`),三者先到为准。**这是槽位释放的唯一信号**,修正现实现 READY 即清槽的语义差(§0.2.1)。
- **看门狗**:A4 升级链,计时器挂 master 主循环既有 scheduleMainLoopTask。
- **可观察**:每个 phase 迁移写 `traceStartup('rolling_drain', …)` + WlsLogger 单行;queued 状态周期性(30s)报 `[RollingDrain] worker#N queued pos=k pool=http reason=…`(EARS-ROLL-05)。
- **worker 侧配套**(不改语义只修漏洞):(a) drain-inflight 等待期内长连接 fiber 不计入永久阻断——归零条件改为「非 long-lived 在途」或 long-lived 单独设上限(L3442,R1);(b) L1816 重收 DRAIN 改为**收紧取 min**(R5);(c) 自排水旁路收窄到 IPC 失联(A5);(d) hard 上限 7200→300(A1)。

## 4. 影响面清单(handoff 后端席)

| # | 文件 | 改动性质 | 风险 |
|---|---|---|---|
| 1 | `Service/Drain/RollingDrainScheduler.php`(新) | 新组件,~400 行估 | 低,纯新增 |
| 2 | `Service/ServiceOrchestrator.php` | `requestPlannedWorkerRecycle`/`grantNextPlannedWorkerRecycle`/`advancePlannedWorkerRecycleAfterReady`/`handleDrainingComplete`/`sendDrainForActivePlannedRecycle` 改造入闸;看门狗 task 注册;reload 批量 drain 打点(豁免但仍入生命周期跟踪) | 高,35k 行巨型文件,改动面集中但函数调用链深;**注意该文件已在巨型文件拆分路线图上,不要趁机拆分** |
| 3 | `bin/worker.php` | L3442 归零条件口径;L1816-1821 min 收紧;自排水旁路收窄(L3460-3483);L1857/L3449 min(7200)→min(300) | 中,8038 行热路径,每处改动点状 |
| 4 | `bin/worker_ssl.php` | 与 worker.php 对偶的全部同型改动(L4546/L6561/L11395-11405 区域) | 中,**双生文件必须同步改,漏一个是既往事故模式** |
| 5 | `IPC/ControlMessage.php` | `drainDeadlines` 上限 7200→300;可观察性字段(rolling queue pos)如需随 drain 下发 | 低 |
| 6 | `Runtime/WorkerFiberContextTracker.php` | `idleReleaseDecision` 的 long_lived 无条件豁免需在 drain 态下可覆盖——建议不改判策本身,由 worker 在 drain 态传参 heartbeat=0/ttl 收紧语义 | 低 |
| 7 | `Service/WorkerResponseMemoryGuard.php` | 不改阈值;仅需在发意向时携带 priority 提示(drain/restart 带) | 低 |
| 8 | 测试 | 新增 RollingDrainScheduler 单测(串行/队首提升/看门狗升级链/替补失败降级);`ServiceOrchestratorPlannedRecycleDrainTest` 语义更新(READY 不清槽→退出才清槽);worker 侧既有 ControlMessageDrainLifecycleTest 不受影响 | 中,既有测试对旧语义有断言会红,需同步更新——这是设计变更不是回归 |
| 9 | 配置 | `wls.orchestrator.drain_hard_max_sec`(新,默认 300)、`rolling_drain_watchdog_*`(重发/sigterm/sigkill 三档) | 低,全部有默认值零配置可跑 |

**不改**:Dispatcher admission 语义、memory_limit、内存增长根因、max_requests stagger 机制本身、fiber 调度器。

## 5. 实现期必核项(诊断遗留,不定罪但必须验证)

- **C1**:fiber 取消路径(`wlsCancelActiveFiberForHttpConnection`)与连接表 `$connections` 的 unset 一致性——fclose 未 unset 会让 connectionCount 永真(R4)。
- **C2**:`activeRequests` 计数器的增减配对——每个 `++` 路径是否有对应 `--`(admission 拒绝路径 L5780 有手动 `--`,审计全量),泄漏 1 个即归零永假。
- **C3**:drain 态下 wlsReleaseIdleFibersStep 是否被调用(drain 后主循环仍跑,会调;但 long_lived 豁免仍生效)——验证 R1 修复后归零口径覆盖。
- **C4**:master 侧 `probeProcessState` 对僵尸/defunct 与存活的区分——看门狗退出确认必须不把 defunct 当存活,也不把存活当退出。
- **C5**:reload 批量 drain 与 ACTIVE 内存 drain 并发时,reload 路径不得对已在 ACTIVE 的 worker 重发宽窗 DRAIN(R5 的批量版)。

## 6. 验收映射(供 P3 对照)

| 设计点 | 覆盖 acceptance |
|---|---|
| 生命周期串行闸 + 退出确认清槽(A2) | AC-ROLL-SERIAL、AC-ROLL-REPLACEMENT-FIRST |
| pool=1 豁免 | AC-ROLL-SINGLE-EXEMPT |
| 滚动全过程至少一个 READY 非排水 worker(A2+A6) | AC-ROLL-NO503、AC-PACE-NO503-WINDOW |
| queued 可观察 trace/日志 | AC-ROLL-OBSERVABLE |
| worker 归零口径修正 + 排水钟闭环 | AC-DRAIN-COMPLETE |
| CLOSE_IDLE/FORCE 现有逻辑保留 | AC-DRAIN-SOFT-IDLE、AC-DRAIN-HARD-FORCE |
| master 看门狗升级链(A4) | AC-DRAIN-BOUNDED-EXIT(≤600s 上界) |
| reload 豁免串行但入看门狗(A5) | AC-DRAIN-RELOAD-PARITY |
| restart 队首提升不越过(不改为齐排)(A3) | AC-PACE-DRAIN-OVERLAP |
| 不动 admission 阈值 | AC-PACE-ADMISSION-HEADROOM |

## 7. 风险与未裁决

- **35k 行 ServiceOrchestrator 手术风险高**:建议 RollingDrainScheduler 完全独立成类,orchestrator 内只做委托点替换,Diff 控制在 5 个函数内。
- **600s 上界在低配主机 surge 慢启动场景**:surge READY 本身可能要 30-60s(编译/opcache 暖),排队链长时队尾等待可达数分钟——由 A3 admission 语义承接,不视为缺陷;UC-3 实测验证。
- **双生文件 worker.php/worker_ssl.php** 同步改动是硬要求,建议后端席按对照表逐条双打勾。
- 未裁决:HTTP/2 连接计数在 worker.php 恒传 0(L3010)——h2 若未来启用,drain 计数口径要补,本票不阻塞。
