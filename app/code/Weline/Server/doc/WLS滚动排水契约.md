---
status: authoritative
module: Weline.Server
feature_slug: wls-rolling-drain-lifecycle
updated: 2026-12-08
architecture_doc: 开发/wls-rolling-drain-architecture.md
acceptance: dev/team/wls-rolling-drain/channel/tester-acceptance.md
---

# WLS 滚动排水契约

> 正式模块文档。2026-12-08 用户裁决落地：「排水应该是滚动的，除非只有一个 worker」。
> 真机验收 PASS（本机 test 实例 epoch 74，78 个完整 drain 生命周期）：滚动串行零重叠、替补先行零违规、全程零 `x-wls-admission: timeout`、悬挂有界退出实测 76s。

## 1. 契约总览

WLS 对 worker 的内存类/计数类回收实行**滚动排水（Rolling Drain）**：同一时刻、同一 worker 池内，至多一个 worker 处于排水生命周期。任何路径下的排水都有**有界退出保证**——从发出 TYPE_DRAIN 到进程退出确认，总时长硬上界 600 秒。

三条核心语义：

1. **滚动串行（不齐排）**：同代 worker 内存曲线同步爬升是常态。排水若齐排，全池同时 drain 将无可用 worker 承接新连接，产生 `x-wls-admission: timeout` 503。滚动闸保证任意时刻只有一个排水生命周期在进行。
2. **替补先行（replacement-first）**：池规模 ≥2 时，必须先拉起替补（surge）worker 并确认 READY，才向被排 worker 下发 TYPE_DRAIN。排水全程始终至少有一个 READY 非排水 worker 可承接流量。
3. **有界退出（bounded exit）**：排水不得以任何形式悬挂。worker 侧退出决策 + master 侧进程级看门狗两层纵深，任何路径总悬挂 ≤600s。

## 2. 滚动闸语义（RollingDrainScheduler）

编排全部在 master 侧（`Service/Drain/RollingDrainScheduler.php`），worker 之间零协调。

### 2.1 生命周期串行，不是发射串行

- 槽位生命周期 = **排水全生命周期**：发 TYPE_DRAIN → **进程退出确认**才清槽。
- 退出确认三信号先到为准：`draining_complete` IPC / worker exited 消息 / PID 消失（`probeProcessState`）。
- **不是**「替补 READY 即清槽」：替补 READY 是放行下一个 drain 的**必要条件**而非充分条件；放行下一个的双重前提是 (a) 前者替补 READY 且 (b) 前者进程已退出或被看门狗强杀确认。
- 池粒度：HTTP 池 / SSL 池各自独立成闸（pool = role × 监听族）。

### 2.2 入闸范围

| 触发类型 | 是否过滚动闸 | 说明 |
|---|---|---|
| memory_pressure_drain / restart 带 | **必须过闸** | 内存类是滚动排水的主要对象 |
| zend_mm_ratchet / fiber_output_buffer_overflow | **必须过闸** | 同属内存类 |
| max_requests 计数回收 | **纳入闸** | 走 planned-recycle 同路；同排有害已由 stagger 机制实证 |
| reload / restart 批量操作 | **豁免串行，但照入看门狗** | 用户操作语义是整代替换，串行化会把 reload 拖成小时级；其排水生命周期仍被跟踪 |

### 2.3 排队纪律

- **不越过**：排队中的 drain 意图不得越过正在排水者。
- **队首提升**：排队 worker 若越 restart/OOM 紧急带，提升为队首（priority jump），但**仍不越过正在排水的那一个**；越紧急水位**不构成齐排理由**——齐排在任何情况下不是解。
- 放行顺序 = priority + FIFO（真机实证：冻挂解除后按 4→2→1100→3 依序放行，无一越过）。

### 2.4 替补失败降级

- surge 拉起失败/超时（120s watchdog）→ 不越过闸、不 drain 下一个。
- 重试上限 3 次，指数退避 30/60/120s；三次失败 → 放弃本轮滚动，被排 worker 继续服务（不 drain 就不损失容量），trace 报警 `rolling_drain_replacement_failed`。
- 显式降级路径：`surge_timeout_fallback`（direct shared_fd 场景下 new-first 不可用时的 drain-first 降级）属设计内行为，trace 可查。

### 2.5 worker 侧配套语义

- 自排水旁路收窄：超时未获 master DRAIN 时重发意向并上报；**只有 IPC 失联（master 已死）才允许自排水**。
- 重收 TYPE_DRAIN 取 min 收紧窗口，不放宽（修既有 design bug：宽窗口继承会让排水反而更慢）。
- drain hard deadline 配置上限 7200s **已废弃**，现为 300s。7200 名义是上限实际是悬挂许可证。

## 3. 单 worker 池例外

池规模 = 1 时豁免串行闸：

- 原地换代：surge new-first 流程仍走通（替补拉起后换岗），另有 `surge_timeout_fallback`（30s 替补超时）降级 drain-first 的实证路径。
- 单池不阻塞服务，`draining_complete` 即退，无悬挂。
- 该例外是用户裁决原文的组成部分（「除非只有一个 worker」）。

## 4. drain 生命周期保证（有界退出）

### 4.1 分层防线

| 层 | 机制 | 时序 |
|---|---|---|
| worker 侧 | 关监听 → 在途归零（`drain_wait_inflight_sec` 默认 120s 封顶）→ 排水钟 → `drainLifecycleDecision` COMPLETE/CLOSE_IDLE/FORCE | 正常秒级退出 |
| master 健康检查链 | `healthCheckRestartOrEscalate`：进程无响应即杀+复活 | **真机实测 ≈76s 杀灭悬挂进程**（第一响应者） |
| master 滚动排水看门狗 | drain_sent + hard+inflight+30s（≈270s）重发收紧 → +60s SIGTERM → +30s SIGKILL | 总 ≈360s，纵深防御 |

### 4.2 运维注意：看门狗不是第一响应者

**watchdog 升级链（270s 重发 → 330s SIGTERM → 360s SIGKILL）在真机上通常无法被观测到**——master 健康检查链永远先杀（实测 ≈76s）。看门狗是纵深防御（覆盖「进程有响应但拒不退出」的假想场景），其正确性由单测保障（RollingDrainSchedulerTest 9/9）。**运维文档与排障手册不得承诺「看门狗 360s 强杀」是第一响应者**；真机悬挂的第一杀灭者永远是健康检查链。

### 4.3 总上界

任何路径下，从 TYPE_DRAIN 发出到进程退出确认的总时长 **≤ P1_EXIT_BOUND_SECONDS = 600s**。真机实测上界反而更紧（76s）。

## 5. 可观察性与取证

- **取证入口：`var/log/wls-startup-trace.log`（jsonl）**。事件链：`planned_recycle_queued` / `planned_recycle_granted` / `surge_start` / `surge_ready` / `rolling_drain_exit_confirmed` / `child_exit_reason` / `child_ready` / `drain_watchdog_kill`，逐 drain 可回放。
- **`[RollingDrain] worker#N queued pos=k` 的 WlsLogger info 行不落盘**（master 端 info 级日志去向未明）；trace 已含等量信息。**运维取证看 trace，不要去找 `wls-*.log`——该文件不存在**。
- 每 phase 迁移写 `traceStartup('rolling_drain', …)`；queued 状态周期性（30s）报队位。

## 6. 排障判读速查

| 现象 | 判读 |
|---|---|
| `x-wls-admission: timeout` 503 | **本票已消灭**：滚动排水下全程零发生。若复现即回归，查滚动闸。 |
| `X-WLS-Admission: memory_pressure` 503 | admission 既有内存水位语义，**归 wls-worker-memory-tuning 容量域**，非滚动排水回归。 |
| drain 后 worker 悬挂 >600s | 滚动排水契约被违反，属严重事故；先查 master 健康检查链是否存活。 |
| drain 排队不进 | 查 trace `planned_recycle_queued/granted` 序列；正常语义是排队不越过，不是故障。 |
| `surge_timeout_fallback` | direct shared_fd 下 new-first 不可用的设计内降级，非故障。 |

## 7. 既有约束关系

- **不改**：Dispatcher admission 语义、memory_limit、内存增长根因（归 wls-worker-memory-tuning）、fiber 调度器。
- reload/restart 批量 drain 与内存 drain 并发叠加时，内存 drain 视批量排水为生命周期占用而排队等待，reload 完成后继续——这是「生命周期串行」的自然推论。
- adaptive drain 提前量 X=600s 保持原样：它是触发时间提前，不是排水时长；滚动延迟期间 RSS 继续爬升由 admission/restart 语义接管。

## 8. 验收基线（2026-12-08 本机真机）

- 78 个完整 drain 生命周期，跨 worker 重叠 **0/7021**。
- 67 个 surge_ready grant 全部 READY 后才发 TYPE_DRAIN，违规 0。
- 探针 1489×200 vs 52×503，`x-wls-admission: timeout` = **0**。
- 僵尸注入（SIGSTOP 冻结 drain 中 worker）实测 76s 内被杀灭清槽。
- 报告全文：`dev/team/wls-rolling-drain/channel/tester-acceptance.md`。
