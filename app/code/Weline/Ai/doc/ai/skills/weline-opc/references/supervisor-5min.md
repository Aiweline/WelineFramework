# 5 分钟监督控制员工（严重）

用户每发出一条 **OPC 继续运营 / 站点优化** 要求任务后，OPC **必须**在下发当刻挂上 **监督员**（`R_supervisor`），按约 **5 分钟** 节奏巡检并控制执行岗推进站点优化——禁止只派员工不管、禁止无数据就改站。

## 触发（硬）

| 时机 | 必须动作 |
|------|----------|
| 用户选择组织团队，或任何任务涉及 OPC/OBC | OPC **自己**挂后台：`opc-task-intake.sh` 写 watch，`supervise=true` · `supervise_interval_minutes=5` |
| intake 成功 | 确保 LaunchAgent `com.weline.opc.task-own-loop`（步距默认 300s）已挂；本票进 `task-own-until-done` |
| 每 5 分钟 | 后台巡检未完成任务；每步 OWN_STEP 前必须先过 `OWN_SUPERVISE` |
| 任务达到完成条件 | `status=awaiting_obc`，交 **`R_obc_pm`（决策官）按 `close_when` + 证据裁决 `obc_accept`**（pass → `status=closed`；fail → 拒收/重跑；报告列裁决依据）。**巡检宿主只复验证据、把裁决项递交 R_obc_pm，不得自判 `obc_accept`，也不得把日常 closed 甩回 OBC（用户）**。 |

仅用户明示「先停 / 不要监督」才可 `paused=true` 或 `supervise=false`。

## 监督员职责（`R_supervisor`）

每 5 分钟一拍（与 own-loop 同拍或紧随其后）必须：

1. **读票**：open watch + 执行岗进度 + 既有 evidence  
2. **查依据**：按 `site-optimize-evidence-gate.md`  
   - 本站有数？→ 要求更新 `onsite_metrics.json`  
   - 本站无数/不足？→ **强制派** R1/R2（或自己调 firecrawl/WebSearch）补 `offsite_signals.json`  
3. **签发门禁**：写/更新 `evidence/evidence_gate.json`（`pass` 才允许本拍优化动作）  
4. **控员工**：`pass` → 派/催 R5/R6/R7/R8 等执行已批准优化项；`fail` → 禁止改站，只允许取证节点  
5. **WB-OP 落盘（硬）**：凡页面验收票，intake 须已跑 `ensure-wbop-artifacts.sh`；席位必须写入 `artifacts/wb-op/<page_id>/live.webp|png`；核验用 `verify-wbop-artifacts.sh` fail-closed（见 `wb-op-artifacts.md`）。缺目录/空图 → 该页不得 pass。  
6. **回写 watch**：`progress`、`last_supervise_at`、`evidence_gate_path`、`next_check_at=+5min`  
7. **对用户**：遵守 `result-only-self-heal`——阶段问题自愈；不对用户甩「缺数据怎么办」除非真硬 blocker  

## 组织团队与全部 OPC 任务（硬）

用户选择「组织团队」，以及之后凡涉及 OPC 的任务，都走同一条后台，不另起第二套定时器：

1. OPC 在下发当刻自己调用 `opc-task-intake`，挂起 `com.weline.opc.task-own-loop`。
2. 该进程保持挂起，大约每 5 分钟巡检一次，检查未完成票并回写 watch。
3. 员工自判做完只到 `awaiting_obc`。**`R_obc_pm`（决策官）**读完成证据按 `close_when` 裁决 `obc_accept`：pass 写 `status=closed`；fail 写拒收/重跑；报告列裁决依据。**巡检宿主只复验证据、把裁决项递交 R_obc_pm，不得自判 `obc_accept`，也不得把日常 closed 甩回 OBC（用户）**。

## 与 own-loop / watchdog 关系

| 组件 | 间隔 | 作用 |
|------|------|------|
| **监督员（本文件）** | **5 min** | 证据门禁 + 控制站点优化员工 |
| `task-own-loop` | 默认 300s | 推进未完成票；**内嵌监督检查清单** |
| `task-watchdog` | 15 min | 漏挂/到期安全网 |

监督不是第二套周运；**不能**用 weekly-ops 替代 per-ticket 监督。

## 任务单 / watch 增量字段

```json
{
  "supervise": true,
  "supervise_interval_minutes": 5,
  "optimize_scope": "site",
  "evidence_gate_path": "…/evidence/evidence_gate.json",
  "last_supervise_at": null,
  "supervisor_role": "R_supervisor"
}
```

## 聊天会话中的监督（硬）

宿主 OPC 调度在用户发任务的**同一回合**：

1. 开 `run_id` + intake（挂 watch）  
2. 用 **Task** 派 `R_supervisor`（`agents/opc-r-supervisor.md`）做首拍取证/门禁  
3. 有 `pass` 后再派执行岗；无则只派情报/核数  
4. `02_invocation_trace.json` 必须含监督员 `subagent_id`  

LaunchAgent 拉起的 cursor-agent 步：按 own-loop prompt 内嵌监督清单执行（等同监督拍）。
