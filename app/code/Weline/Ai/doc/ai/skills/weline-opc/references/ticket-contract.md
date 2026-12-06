# 任务单合同（simulate / formal）

每张 `opc/dispatch/<run_id>/Txx-*.md` **必须**满足本表。禁止只写「将要调用某技能」无交付物草稿。

## 必填 front / 字段

| 字段 | simulate | formal |
|------|----------|--------|
| `workflow_node` | 工作流树节点 id | 同左 |
| `role` + `skill` | 能力树叶子 | 同左 |
| `executed` | 默认 `false`；仅允许的只读探活可为 `true` | 做完才 `true` |
| `status` | `planned` / `blocked` / `skipped`；若 `executed=true` 则必须 `done` | `done` / `failed` / `blocked` |
| `blocked_by` | 缺密钥、`skill_missing:<id>`（见插件 `check-dependencies.sh`） | 同左 |
| `progress` | 未执行写 `0% — would_do only`；已执行写百分比+一句事实 | 写已完成步骤 |
| `Objective` | 本票要回答的**问题**（一句话） | 同左 |
| `Inputs` | 消费的上游产物 | 同左 |
| `would_do` | **有序步骤**（≥3，可执行粒度） | 可改为 `did` |
| `artifact_preview` | **技能形草稿**（见下）——simulate 也要有 | 正式产出路径 |
| `outputs_target` | 产物名/路径 | 同左 |
| `external_side_effects` | simulate 必须 `none`（或只读说明） | 如实 |
| `data_needs` / `invokes` / `consumes_artifacts` / `produces_artifacts` / `handoff_to` | 情报与运营消费票必填（见 dataflow-contract） | 同左 |

## artifact_preview（硬）

simulate **不等于**空壳。预览必须是该技能若执行会交出的**内容草稿**，至少一项：

- 表格（peer 模式 / 核验矩阵 / 选项对比）
- JSON 结构（decision_record 全字段、证据包索引）
- 文案/大纲（销售页、日历、FAQ）≥5 行
- 评分清单（audit）≥5 项带拟分或未知标记

禁止：仅「输出 URL 列表」「写进 vault」而无示例行。

## decision_record（硬 · 对齐 decision-money.md）

闸门票与 `proposed_decision_record.json` / formal `decision_record.json` 必须含：

`peer_models[]` · `chosen_model` · `red_ocean` · `red_ocean_evidence`（路径或内嵌表）· `why_not_red_or_how_wedge` · `who_pays` · `why_pay_now` · `first_revenue_eta_days` · `cheapest_paid_test`（含 kill）· `verdict` · `conditions[]` · `rejected[]` · **`tech_adjustment`** · **`tech_adjustment_why`** · **`tech_adjustment_how`** · **`tech_adjustment_owner`** · **`tech_adjustment_items[]`**（见 `tech-adjustment-gate.md`；无技术工作 → `none` + 空数组）

缺任一字段 → 不得标 `approve*`（simulate 也不得在报告里冒充完整闸门）。  
写了 `red_ocean=high|mid` 却无 `08_red_ocean_evidence.json` 数字行 → 闸门作废，改 `need_more_data`。  
缺 `tech_adjustment` → 闸门作废（运营必须裁「要不要动技术」）。

## 核数节点（硬）

`PA_VERIFY` 必须落盘：

- `peer_models_verified.json`（每条：claim / status / evidence）
- `unverified_list.json`（未核或仅柜内）

无此二文件不得在报告写「已核验通过」。

## artifact hash + 验收分离（硬 · 借鉴 claude-inc trust layer）

交付物防伪与验收独立性——给状态机加 trust layer：

1. **artifact_hash**：`executed=true` 或 `status=done` 的票，必须在 front matter 或文末写
   `artifact_sha256: <hash>`——对 `outputs_target` 主产物文件算 SHA-256：
   `shasum -a 256 <file> | awk '{print $1}'`。
   - 多产物：写 `artifact_sha256:` 列表（每行 `  - <path>: <hash>`）。
   - 产物是纯文本片段（无落盘文件）→ 对片段本身算 hash 并注明 `inline:`。
2. **执行人 ≠ 验收人**：验收（`obc_accept` 判定、`close_when` 核验）必须由**不是**该票执行者的角色完成：
   - 执行角色在票上记 `executed_by: <role/agent_id>`；
   - 验收角色记 `accepted_by: <role/agent_id>`，两者相同 → 验收无效，须重派验收。
   - R_obc_pm 日常 accept 不受此限（它是决策岗不是执行岗），但 **R_obc_pm 自己执行的票不得自己 accept**。
3. **hash 复验**：验收时重算 hash 与票面记录比对：
   - 一致 → 产物未被事后篡改，验收继续；
   - 不一致 → `tamper_detected`，验收 fail，票回炉重跑并记录差异。
4. simulate 票不强制 hash（产物是草稿），但 formal 票**强制**。

## 状态一致性

| executed | status | progress 措辞 |
|----------|--------|----------------|
| false | planned/blocked/skipped | 「未执行，仅 would_do」 |
| true | **done**（或 failed） | 写实测结果；`would_do` 可改标题为 `did` |

## 任务自持 watch（硬 · 每任务必挂 · 跑到自判完成）

**凡 OPC/OBC 下发的任务**（含打回、挂起、等工程、等复验、formal 未关），**下发当刻**必须：

1. 同目录落盘 `opc/dispatch/<run_id>/<ticket_id>.watch.json`
2. `run_until_done: true`（默认）
3. 调用 `~/OPC/scripts/opc-task-intake.sh`（或等价：写 watch + 确保 own-loop）
4. 工作流：`task-own-until-done`（`workflows/task-own-until-done.yaml`）
5. **运营/站点优化票**另须：`supervise=true` · `supervise_interval_minutes=5` · `optimize_scope=site`（见 `supervisor-5min.md`）

```json
{
  "ticket_id": "OPC-…",
  "status": "open",
  "run_until_done": true,
  "paused": false,
  "workflow": "task-own-until-done",
  "next_check_at": "2026-10-12T16:10:00+08:00",
  "interval_minutes": 5,
  "supervise": true,
  "supervise_interval_minutes": 5,
  "optimize_scope": "site",
  "supervisor_role": "R_supervisor",
  "evidence_gate_path": null,
  "last_supervise_at": null,
  "obc_accept": "pending",
  "obc_role": "R_obc_pm",
  "background_patrol": "com.weline.opc.task-own-loop",
  "site": "playinginchina.com",
  "ticket_path": "…/01_ui_reject_ticket.md",
  "check_objective": "一句话：要推进/验什么",
  "close_when": "自判完成条件（须证据）",
  "progress": "0% — intake",
  "attempts": 0,
  "last_run_at": null
}
```

| 规则 | 要求 |
|------|------|
| 谁写 | 下发该票的 OPC 调度 / R_obc_pm / R_decision |
| 谁跑 | **后台挂起**：`task-own-loop.sh` + LaunchAgent `com.weline.opc.task-own-loop`（KeepAlive，约每 5 分钟巡检 `open` 与 `awaiting_obc`） |
| 监督 | 过程：**每拍先** `OWN_SUPERVISE`（`R_supervisor`）。完成：`awaiting_obc` 由 **`R_obc_pm`（决策官）按 `close_when` + 证据裁决 `obc_accept`**（pass → `status=closed`；fail → 写明拒收/重跑；报告须列 R_obc_pm 裁决与依据）。**巡检宿主只复验证据、把裁决项递交 R_obc_pm，不得自判 `obc_accept`，也不得把日常 closed 甩回 OBC（用户）**。`R_obc_pm` 是运营收口的业务决策权（含每日运营完成票的日常 accept 与 blocked 日 A/B、长循环结案），不是橡皮图章；仅确属 OBC 级业务分歧才升级给用户。 |
| 安全网 | `task-watchdog.sh` + `com.weline.opc.task-watchdog`（每 15min） |
| 每步 | agent 必须可验证推进 + 回写 `progress`/`attempts`/`last_run_at`/`last_supervise_at`；未完成不得 `closed` |
| 优化门禁 | formal 改站前必须 `evidence_gate.verdict=pass`（`site-optimize-evidence-gate.md`） |
| 完成 | `close_when` 有证据 → `status=awaiting_obc`；**裁决权在 `R_obc_pm`（决策官）**：R_obc_pm 按 `close_when` + 证据判 `obc_accept`（pass → `status=closed`；fail → 拒收/重跑），报告列其裁决与依据。**巡检宿主不得自判 `obc_accept`，不把日常 closed 甩回 OBC（用户）**。确需 OBC 级业务分歧才升级用户。 |
| 暂停 | 仅用户明示「先停」→ `paused=true`；否则禁止停成汇报式挂起 |
| 禁止 | 无 watch；无监督挂拍；无依据改站；只写报告等用户再喊；周运代替 own-loop |

周运 `com.weline.opc.weekly` **不能替代** per-ticket own-until-done / 5min 监督。

## 外网证据（对齐 evidence-real-web.md）

情报/探索/决策票若声称「网上最热 / 竞对收入 / 价带」：

- simulate **未跑搜索**：`artifact_preview` 只能写 **拟 query**，禁止伪造 scrape 正文或数字。  
- 本轮若 `executed=true` 或报告写 `live_web`：必须真有 search/scrape（或 Browser）痕迹与 URL。  
- 造数 → 整轮报告作废，须重跑。
