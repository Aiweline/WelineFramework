---
status: ready-for-plan
work_kind: bugfix+feature
feature_slug: wls-rolling-drain-lifecycle
module: Weline.Server
updated: 2026-12-08
session_path: dev/session/wls-rolling-drain-lifecycle.md
fe_be_scope: WLS worker/master/dispatcher 编排层(纯后端运行时,无 UI)
---

# WLS worker 滚动排水与排水生命周期修复

## 1. 目标

修复三宗生产实证缺陷,使 WLS worker 排水(drain)在内存压力触发下表现为**滚动排水**而非全池同排:

1. **滚动排水缺失 → admission timeout 503**:同代 worker 内存曲线同步爬升,内存压力触发 drain 时全池几乎同时进入排水,无可用 worker 承接新连接,dispatcher 侧产出 `x-wls-admission: timeout` + `retry-after: 2` 的 503。目标:master 侧将内存类 drain 调度改为**串行滚动**——同代 worker 一次只排一个,且替补 worker READY 后才允许下一个 drain;单 worker 池例外(原地换代)。
2. **drain 后僵尸悬挂**:drain 完成的 worker 应退出进程,但生产实证(changanhanfu, 2026-12-08)两个 HTTP worker drain 后 idle 悬挂 13h/11h——状态 S、零在飞、纯 epoll 等待、白占约 630MB RSS。目标:任何 drain 路径下 worker 都不许无限期悬挂;决策函数 `drainLifecycleDecision` 在 connectionCount=0 且无 pending work 时必须抵达 COMPLETE 退出,即使有计数泄漏/路径绕过,也必须有有界兜底。
3. **快速回收节奏下的滚动排水 503 窗口**:HTTP worker 现约每 10 分钟换一代(RSS 单边爬升,4min=270MB → 22min=716MB),排水频率高。本票**不修内存增长根因**(属 `wls-worker-memory-tuning` 的 admission/容量领域),但须保证:快速回收节奏下滚动排水**不产生 admission timeout 503 窗口**。

用户裁决(2026-12-08):「worker回收太快了,排水还出问题才会导致503,排水应该是滚动的,除非只有一个worker」。

## 2. 范围

### 包含

- master 侧内存类 drain 的**滚动编排**:同一 worker 池(按 pool/type 分组,如 HTTP 池、SSL 池)同一时刻至多一个 worker 处于排水生命周期(含等待在途归零、等待退出、替补拉起尚未 READY 的全部阶段)。
- 替补先行:下一个 drain 发起前,被排 worker 的替补 worker 必须已进入可承接连接的 READY 状态。
- 单 worker 池例外:池规模 = 1 时保持既有原地换代语义(不受串行闸限制,但同样遵守排水生命周期修复)。
- drain 生命周期闭环:进入 drain 的 worker 必须在有界时间内退出进程;退出路径覆盖:在途归零 COMPLETE、soft deadline 空闲连接关闭、hard deadline FORCE,以及**最终兜底**(超过 hard deadline 后仍不退出时的强制终止)。
- 排水可观察性:master/worker 日志或状态快照能区分「等待滚动轮次」「排水中」「等待退出」「已完成/被强制」各阶段,使 503 归因可取证。
- 不破坏既有 reload/stop 路径语义:reload 继续接受新连接直到新 worker 就绪;手动 reload/restart 触发的 drain 同样走滚动闸(或经 P1 冻结的明确豁免)。

### 不包含

- 修复 worker 内存单边爬升的根因(属 `wls-worker-memory-tuning` 范围)。
- 提高单 worker `memory_limit` 规避排水(用户既往裁决,禁止)。
- 改动 admission 决策本身的阈值语义(50/45/10MiB 或 30%/15%/10% 三档,见 `wls-worker-memory-tuning` spec,本票不改)。
- 任何 UI/后台面板新页面(可观察性以日志/既有状态通道为限)。
- max_requests 计数触发的回收节奏改造(既有 `worker_recycle_stagger_requests` 机制不动;本票管的是内存类 drain,滚动闸是否覆盖 max_requests 类回收列为 P1 风险)。

## 3. 角色

- **WLS master 进程**:滚动排水编排者;唯一有权决定同一时刻哪个 worker 进入排水。
- **WLS worker 进程**:排水生命周期的执行者;必须在有界时间内完成退出。
- **dispatcher/admission**:消费者视角的受害者/受益者;滚动排水的成效以它不再因全池同排产出 `x-wls-admission: timeout` 503 为证。
- **WLS 运维操作员/验收席**:在真机制造内存压力,观察滚动排水过程取证。

## 4. 已确认澄清(2026-12-08)

| 主题 | 已确认决定 |
|---|---|
| 滚动语义 | 「排水应该是滚动的,除非只有一个 worker」——同池同代 worker 内存类 drain 串行化,一次一个;替补 READY 后才许下一个。 |
| 单 worker 池 | 池规模 = 1 时例外,维持原地换代,不引入额外串行约束(除生命周期闭环外)。 |
| 503 窗口 | 快速回收节奏(约 10 分钟/代)下滚动排水不得产生 admission timeout 503 窗口。 |
| 内存上限 | 禁止提高单 worker memory_limit 规避(既往裁决)。 |
| reload/stop | 修复不得破坏 reload/stop 路径语义:reload 继续接受新连接直到新 worker 就绪。 |
| 内存根因 | 本票不修内存增长根因。 |
| 僵尸悬挂 | drain 后悬挂 13h/11h 是缺陷,必须在任何路径下有界;已确认生产实例为 changanhanfu 三站同机环境。 |

以上为用户已确认的裁决,不是待回答问题。

## 5. 用户故事与 EARS 验收

### US-1:内存压力触发时同池 worker 滚动排水

作为站点运维方,我希望内存压力触发 drain 时同池 worker 一个一个地排水换代,以便任何时刻都有足够 READY worker 承接新连接,不再出现 admission timeout 503。

- **EARS-ROLL-01 / AC-ROLL-SERIAL** — WHILE 一个 worker 池(pool/type 分组)中存在处于排水生命周期任一阶段(已发 TYPE_DRAIN、等待在途归零、等待退出、替补未 READY)的 worker 时,系统 SHALL NOT 向同池第二个 worker 发起内存类 drain。
- **EARS-ROLL-02 / AC-ROLL-REPLACEMENT-FIRST** — WHEN 滚动轮次轮到下一个 worker 排水时,系统 SHALL 在前一个被排 worker 的替补已进入 READY(可承接连接)状态后才发起该次 drain;IF 替补拉起失败或超时,THEN 系统 SHALL 推迟而不是越过该闸全池齐排。
- **EARS-ROLL-03 / AC-ROLL-SINGLE-EXEMPT** — IF 池规模 = 1,THEN 系统 SHALL 保持既有原地换代语义,不因滚动闸阻断该唯一 worker 的内存类 drain。
- **EARS-ROLL-04 / AC-ROLL-NO503** — WHILE 滚动排水过程进行时,系统 SHALL 保证池中始终存在至少一个 READY 且未在排水的 worker 承接新连接(池规模 ≥ 2 时);排水全过程 SHALL NOT 因全池同排产生 `x-wls-admission: timeout` 503。
- **EARS-ROLL-05 / AC-ROLL-OBSERVABLE** — WHEN worker 因滚动闸排队等待排水轮次时,系统 SHALL 使该等待状态可观察(日志或既有状态通道),以便区分「等待滚动轮次」与「排水中/悬挂」。

**隐形需求摘要:** 滚动闸的对象是内存类(含 restart 带)触发的 drain;闸的粒度是池(pool/type)而非全实例(HTTP 池与 SSL 池互不阻塞)。「一次一个」以整个排水生命周期计,不是以发出 TYPE_DRAIN 瞬间计——替补未 READY 前生命周期未结束。pool=1 的例外不允许反向解释为多 worker 池可以并发排。

### US-2:drain 后 worker 有界退出,不产生僵尸悬挂

作为站点运维方,我希望进入排水的 worker 无论走哪条路径都在有界时间内退出进程,以便不再出现 13h/11h 的僵尸悬挂白占内存。

- **EARS-DRAIN-01 / AC-DRAIN-COMPLETE** — WHEN 排水 worker 的 connectionCount=0 且无在途/未决工作(activeRequests、pendingApplicationWork、longLivedConnections、http2Connections 全为 0)时,系统 SHALL 走 COMPLETE 路径退出进程,不得无限期停留在 epoll idle。
- **EARS-DRAIN-02 / AC-DRAIN-SOFT-IDLE** — WHEN 排水超过 soft deadline 且无未决应用工作但仍有空闲 transport 连接(如 keep-alive)时,系统 SHALL 关闭空闲连接推进排水,不得把空闲 keep-alive 计为永久阻断排水的工作。
- **EARS-DRAIN-03 / AC-DRAIN-HARD-FORCE** — WHEN 排水 elapsed 达到 hard deadline 时,系统 SHALL 走 FORCE 路径终止剩余连接并退出,无论 SSE/WebSocket/H2 等长连接是否收敛。
- **EARS-DRAIN-04 / AC-DRAIN-BOUNDED-EXIT** — IF worker 在 hard deadline 到期后仍因任何原因(计数泄漏、fiber 状态泄漏、路径绕过)未退出,THEN 系统 SHALL 存在最终兜底机制在有界附加时间内强制结束该进程;任何 drain 路径下 worker 悬挂总时长 SHALL 有界,具体上界数值由 P1 冻结(参考量级:分钟级,绝不是小时级)。
- **EARS-DRAIN-05 / AC-DRAIN-RELOAD-PARITY** — WHEN drain 由手动 reload/restart 或内存类触发任一通道发起时,生命周期闭环约束(COMPLETE/soft/hard/兜底)SHALL 一致适用,不得存在某条触发路径绕过排水退出决策。

**隐形需求摘要:** 僵尸实证的两个进程零在飞、纯 epoll、状态 S——即「早该 COMPLETE 却没走到」。修复不限于找出单点绕过路径:即使计数/状态泄漏未被完全定位,hard deadline 与最终兜底的双层有界语义也必须兜住,这是行为合同不是实现建议。kill 后服务恢复(`/blog` 200)证明僵尸本身即可致 503,悬挂时长上界必须由验收实测取证。

### US-3:快速回收节奏下滚动排水不产生 503 窗口

作为站点访客,我希望即使 worker 约每 10 分钟换一代的高频回收节奏下,动态页面也不出现 admission timeout 503。

- **EARS-PACE-01 / AC-PACE-NO503-WINDOW** — WHILE worker 池按生产观察到的节奏(约每 10 分钟一代、同代内存同步爬升)持续发生内存类回收时,系统 SHALL 通过滚动排水保证动态请求(非 FPC 命中路径)不出现 `x-wls-admission: timeout` 503 窗口。
- **EARS-PACE-02 / AC-PACE-DRAIN-OVERLAP** — WHEN 内存压力几乎同时命中同池多个 worker(内存曲线同步爬升的必然形态)时,系统 SHALL 将它们按滚动闸依次排水而不是并发齐排;后续 worker 的排水等待 SHALL NOT 使它们越过 restart/OOM 硬边界——若等待期间某 worker 触及更紧急水位,其处置优先级与排队语义由 P1 冻结,但 SHALL NOT 以「放弃滚动、全池齐排」为解法。
- **EARS-PACE-03 / AC-PACE-ADMISSION-HEADROOM** — WHILE 某 worker 因滚动闸延迟排水而其内存继续爬升时,admission 侧既有的按 worker 准入/拒绝语义 SHALL 继续生效;滚动排水 SHALL NOT 要求放宽或修改既定 admission/drain/restart 阈值。

**隐形需求摘要:** 此故事是前两者的合流压力测试:内存同爬意味着 drain 需求天然并发到达,滚动闸因此必然制造「等待排水但仍超寿运行」的窗口,该窗口内 worker 必须继续正常服务或按既有 admission 语义拒绝,而不是进入半死不活状态。验收必须在真机或等价多 worker 环境实测,不接受纯单测推断。

## 6. 验收 ID 与 UC 映射

| Acceptance ID | 验收意图 | 覆盖 UC |
|---|---|---|
| AC-ROLL-SERIAL | 同池同一时刻至多一个内存类排水生命周期 | UC-1、UC-3 |
| AC-ROLL-REPLACEMENT-FIRST | 替补 READY 后才许下一个 drain;替补失败推迟不越过 | UC-1、UC-4 |
| AC-ROLL-SINGLE-EXEMPT | 单 worker 池原地换代不受串行闸阻断 | UC-2 |
| AC-ROLL-NO503 | 池规模 ≥2 时排水全程无 admission timeout 503 | UC-1、UC-3 |
| AC-ROLL-OBSERVABLE | 滚动排队等待状态可观察可区分 | UC-1、UC-3 |
| AC-DRAIN-COMPLETE | 零连接零在途即退出,不 idle 悬挂 | UC-3、UC-5 |
| AC-DRAIN-SOFT-IDLE | soft deadline 后关闭空闲 keep-alive 推进排水 | UC-5 |
| AC-DRAIN-HARD-FORCE | hard deadline 强制终止并退出 | UC-5 |
| AC-DRAIN-BOUNDED-EXIT | 任何路径悬挂总时长有界(上限 P1 冻结,分钟级) | UC-5、UC-6 |
| AC-DRAIN-RELOAD-PARITY | reload/restart 与内存类触发适用同一生命周期闭环 | UC-6 |
| AC-PACE-NO503-WINDOW | 高频回收节奏下动态请求无 admission timeout 503 窗口 | UC-3 |
| AC-PACE-DRAIN-OVERLAP | 并发 drain 需求按滚动闸依次处理且不弃闸齐排 | UC-3 |
| AC-PACE-ADMISSION-HEADROOM | 滚动延迟排水期间既有 admission 语义不变 | UC-3 |

以上是供计划 `acceptance[].covers_use_cases` 对齐的验收定义,不是执行结果;本席未运行任何验收。

## 7. 用例规格

以下环境/参数名须由 P1 测试环境映射到真实实例;本文不猜线上地址或账号。所有 UC 已定义但未执行,不代表验收通过。真机验收首选 changanhanfu 生产或等价多 worker 环境(session 约束);生产探活遵守 `production_http_probe`:禁 Agent 本机 curl 生产 FQDN,SSH 站柜主 Host 后 127.0.0.1+Host 头探活。

### UC-1:内存压力下多 worker 池滚动排水(主成功)

- **角色:** 验收席/运维操作员;流量由受控压测发起。
- **前置:** 隔离或生产观察窗口内 HTTP worker 池规模 ≥ 2;内存压力夹具(或利用既有自然爬升)可使同池多个 worker 先后/同时越过 drain 阈;`{{WLS_WORKER_STATUS_CMD}}`(观察 worker 代次/状态/RSS)与 `{{DYNAMIC_ROUTE_PROBE}}`(非 FPC 命中动态页探针,如 /blog)由环境提供;可读取 master/worker 日志。
- **主成功步骤:**
  1. 施加内存压力使同池至少两个 worker 在相近时间越过 drain 触发阈。
  2. 观察 master 编排:第一个 worker 进入排水生命周期,其余越过阈值的 worker 处于「等待滚动轮次」而不是同时排水。
  3. 确认第一个被排 worker 的替补拉起并 READY 后,第二个 worker 才开始排水。
  4. 全过程持续探测 `{{DYNAMIC_ROUTE_PROBE}}`:记录每一跳的响应码与 `x-wls-admission` 头。
  5. 核对日志/状态通道可区分「等待滚动轮次」「排水中」「等待退出」各阶段。
- **备选/异常:** 若任一跳出现 `x-wls-admission: timeout` 503、或观测到两个同池 worker 并发处于排水生命周期、或替补未 READY 即发起下一次 drain,判失败。FPC 命中的首页 200 不得作为无 503 的证据(遮蔽效应,须用非命中路径)。
- **期望结果:** 排水串行滚动,全程无 admission timeout 503;状态可观察。
- **映射 acceptance:** `AC-ROLL-SERIAL`、`AC-ROLL-REPLACEMENT-FIRST`、`AC-ROLL-NO503`、`AC-ROLL-OBSERVABLE`。
- **状态:** 需求已定义,未执行。

### UC-2:单 worker 池例外(原地换代)

- **角色:** 验收席。
- **前置:** 测试实例某池配置为单 worker;内存压力夹具可触发 drain。
- **步骤:**
  1. 触发该唯一 worker 的内存类 drain。
  2. 观察其按既有原地换代语义完成换代(新 worker READY 后旧 worker 退出),不因滚动闸被无限推迟。
  3. 核对排水生命周期闭环约束同样适用(有界退出)。
- **备选/异常:** 若单 worker 池因滚动闸出现 drain 被永久挂起、或换代后旧进程悬挂超时,判失败。
- **期望结果:** 单 worker 池例外成立,原地换代语义保持。
- **映射 acceptance:** `AC-ROLL-SINGLE-EXEMPT`。
- **状态:** 需求已定义,未执行。

### UC-3:快速回收节奏压力合流(关键反回归)

- **角色:** 验收席;压测流量。
- **前置:** 池规模 ≥ 2;通过缩小 drain 阈或注入内存负载夹具,使 worker 以不低于生产观察到的节奏(约 10 分钟/代)连续回收;`{{DYNAMIC_ROUTE_PROBE}}` 探针持续运行并记录全量响应(建议 ≥ 1 分钟/跳的密集探测,持续覆盖至少 2 个完整回收代际)。
- **步骤:**
  1. 启动节奏化内存压力,使同代 worker 内存近似同步爬升、drain 需求并发到达。
  2. 持续观察至少两个完整回收代际:排水逐一滚动、无并发齐排。
  3. 分析探针记录:统计 `x-wls-admission: timeout` 出现次数(期望 0)与响应时序。
  4. 核对被延迟排水的 worker 在等待期间:要么正常服务,要么按既有 admission 语义拒绝(带正确 admission 头类别,非 timeout 形态),不进入半死不活状态。
- **备选/异常:** 任何 `x-wls-admission: timeout` 503 出现即判失败;若夹具无法制造同步爬升节奏,该轮无效不得判通过。
- **期望结果:** 高频回收节奏下滚动排水稳定,动态请求零 timeout 503。
- **映射 acceptance:** `AC-ROLL-SERIAL`、`AC-ROLL-NO503`、`AC-PACE-NO503-WINDOW`、`AC-PACE-DRAIN-OVERLAP`、`AC-PACE-ADMISSION-HEADROOM`、`AC-ROLL-OBSERVABLE`。
- **状态:** 需求已定义,未执行;节奏参数与探针密度由 P1 对齐冻结。

### UC-4:替补拉起失败/超时(异常路径)

- **角色:** 验收席。
- **前置:** 池规模 ≥ 2;夹具可使替补 worker 拉起失败或显著延迟(如注入 fork/启动故障)。
- **步骤:**
  1. 触发第一个 worker 排水,并使其替补拉起失败或超时。
  2. 观察 master:推迟后续 drain(不越过闸全池齐排);观察重试/降级行为(具体语义 P1 冻结)。
  3. 核对既有 admission/容量降级行为仍然一致(不新造第二套降级)。
- **备选/异常:** 若替补失败导致后续 drain 越过闸并发齐排、或 master 死锁不再调度任何排水,判失败。
- **期望结果:** 替补失败时滚动闸保持,系统行为可观察且最终收敛(收敛方式 P1 冻结)。
- **映射 acceptance:** `AC-ROLL-REPLACEMENT-FIRST`。
- **状态:** 需求已定义,未执行;故障注入方式与降级语义由 P1 冻结。

### UC-5:drain 后有界退出,无僵尸悬挂(缺陷修复主 UC)

- **角色:** 验收席。
- **前置:** 池规模 ≥ 2;可构造三类场景:(a) 在途归零型——drain 期间连接自然收敛到 0;(b) 空闲 keep-alive 型——客户端保持 idle keep-alive 连接但无在途请求;(c) 长连接型——SSE/WebSocket/H2 或永不收敛连接(可用夹具模拟);`{{P1_EXIT_BOUND_SECONDS}}` 由 P1 冻结。
- **步骤:**
  1. 场景 (a):触发 drain,使在途归零,观察 worker 走完 COMPLETE 退出(进程消失),记录从 drain 发起到进程退出时长。
  2. 场景 (b):drain 后仅留 idle keep-alive,观察 soft deadline 后空闲连接被关闭、排水推进、进程退出。
  3. 场景 (c):保持长连接不收敛,观察 hard deadline 到达 FORCE 路径、进程退出。
  4. 全部场景核对:进程退出总时长 ≤ `{{P1_EXIT_BOUND_SECONDS}}`;无 S 态 epoll idle 悬挂残留。
  5. (取证)若实现包含「计数泄漏/路径绕过」的根因修复,用生产同形态复查:drain 发起后零在飞纯 epoll 的进程不得存活超过有界时间。
- **备选/异常:** 任一场景进程超过有界时间不退出即判失败;判据是进程级(PS/状态快照),不是日志自述。
- **期望结果:** 三类场景全部有界退出;僵尸悬挂不可复现。
- **映射 acceptance:** `AC-DRAIN-COMPLETE`、`AC-DRAIN-SOFT-IDLE`、`AC-DRAIN-HARD-FORCE`、`AC-DRAIN-BOUNDED-EXIT`。
- **状态:** 需求已定义,未执行。

### UC-6:reload/restart 触发路径的生命周期一致性

- **角色:** 验收席。
- **前置:** 池规模 ≥ 2;可执行手动 reload/restart。
- **步骤:**
  1. 在若干 worker 上构造与 UC-5 相同的三类连接场景。
  2. 执行手动 reload(或 restart),观察被换代 worker 的排水路径适用与内存类 drain 相同的生命周期闭环(COMPLETE/soft/hard/兜底)。
  3. 核对 reload 语义未被破坏:新 worker 就绪前旧 worker 继续承接新连接的既有行为保持(以 P1 冻结的 reload 语义基线对照)。
- **备选/异常:** 若 reload 路径 worker 悬挂超过有界时间、或 reload 语义出现回归(提前拒接新连接/请求被截断),判失败。
- **期望结果:** 各触发通道生命周期闭环一致;reload 既有语义无回归。
- **映射 acceptance:** `AC-DRAIN-RELOAD-PARITY`、`AC-DRAIN-BOUNDED-EXIT`。
- **状态:** 需求已定义,未执行。

## 8. P1/P2 开放设计风险(不是待用户回答的问题)

以下留给领域/架构/测试席在 P1 对齐冻结或 P2 架构阶段处理;本席不替实现选方案。

1. **P1 — 悬挂上界数值:** `{{P1_EXIT_BOUND_SECONDS}}` 具体取值(建议分钟级;hard deadline 现状可配 1–7200s,drainDeadlines 上限 2h 显然与「有界」意图冲突,是否收紧由架构席定)。
2. **P1 — 滚动等待与更紧急水位的冲突:** 排队等排水轮次的 worker 若触及 restart/OOM 级水位,优先级语义(提前强杀 vs 继续排队)须冻结;不得以齐排为解。
3. **P1 — 滚动闸的作用域:** max_requests 类回收是否纳入滚动闸;reload/restart 触发是否同闸或豁免;闸粒度按 pool/type 的精确定义(HTTP 与 SSL 池独立)。
4. **P1 — 替补失败降级:** 替补拉起失败/超时时的重试、退避与最终降级语义。
5. **P1 — 真机验收环境:** changanhanfu 生产观察窗口 vs 等价多 worker 测试实例的选择、内存压力夹具形态(自然爬升 vs 缩阈注入)、探针密度与时长。
6. **P2 — 僵尸根因定位:** 哪条路径绕过/卡住 drainLifecycleDecision(重点嫌疑:长连接/keep-alive 计数、fiber 状态泄漏、TYPE_DRAIN 未到 vs reload 路径差异);根因修复与兜底机制的分工——兜底是必须的 regardless,根因修复决定悬挂是否在正常路径就收敛。
7. **P2 — 编排落点:** 滚动闸实现在 master 侧(MasterControlServer/MasterProcess)的具体机制、状态机扩展与可观察通道;不得要求 worker 之间直接协调。
8. **P2 — 与 adaptive drain 提前量的交互:** WorkerResponseMemoryGuard 的 drain 倒排提前量(X=600s)在滚动延迟下的意义;延迟排水期间 RSS 继续爬升越过 restart 带的处理。

## 9. 就绪检查

- [x] YAML `status: ready-for-plan`、`work_kind: bugfix+feature`、slug 与模块已标明;SESSION `dev/session/wls-rolling-drain-lifecycle.md` 已存在,本席未修改。
- [x] 目标、范围、非目标、角色、用户裁决(2026-12-08)已写入;无未答复的产品问题。
- [x] 3 个用户故事均有可观察 EARS 与隐形需求摘要。
- [x] UC-1 主成功、UC-2 单池例外、UC-3 节奏合流、UC-4 替补失败、UC-5 有界退出、UC-6 reload 一致性均有角色/前置/步骤/备选异常/期望结果/acceptance 映射。
- [x] 每个 acceptance ID 列出覆盖 UC,可供计划写入 `acceptance[].covers_use_cases`。
- [x] 未定事项均列为 P1/P2 设计风险;本文未选择实现方案、未编写任何代码或补丁步骤。
- [x] 验收纪律已内嵌:真机/等价多 worker 环境、进程级判据、非 FPC 命中路径探针、生产探活走 SSH 本机。

**结论:** 需求澄清与用例门禁已满足,状态 `ready-for-plan`,可进入 P1 对齐冻结与 P2 架构设计;这不表示架构已冻结、代码已实施或任何 UC 已验收通过。
