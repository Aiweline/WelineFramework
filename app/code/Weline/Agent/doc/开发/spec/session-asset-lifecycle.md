# 会话/流程资产生命周期治理（session-asset-lifecycle）开发规格

> 需求背景（用户原话归纳）：①缺少会话定期处理能力，会话数据会暴涨；②清理会话时要能选择是否删除会话相关的输出产物，二者要关联起来；③流程删除时关联资产同理要选；④如果选择不删除，实体删除后关联信息要存一份到资产管理的地方，方便后面继续删除——否则产物成了无法区分来源的孤儿；⑤只在用户删除会话/流程时**没有**选择删除关联的时候才记录；⑥有会话级别和流程级别的区分。

## 1. 目标与范围

- **会话定期 GC**：常驻 cron `agent_session_gc`（每日），物理清理过期会话实体+消息，防 `weline_agent_chat_session/message` 无界暴涨。
- **删除联动双选择**：删除会话/流程时用户选择「同时删除关联产物」或「保留产物」。
  - 选删除 → 关联 deliverable 物理删除。
  - 选保留（默认）→ deliverable 打孤儿快照（`origin_type/origin_label/origin_deleted_at`），实体删除后仍可在产物台账识别来源并后续删除。
- **产物台账可管理**：后台交付物列表展示来源（含孤儿标记）、支持筛选孤儿、支持手动删除。
- **两级区分**：`origin_type=session`（会话级）/ `origin_type=flow`（流程级）。

**明确不做**：active 会话的自动删除（用户数据，永不自动清）；usage/trajectory 审计账本的 GC（另案）；手动/任务级（manual/task ref_type）产物不参与孤儿快照（无实体删除场景）。

## 2. 现状核对（实现前已实锤）

| 点 | 现状 |
|---|---|
| 会话量 | 2053 active + 4 archived + 13 deleted，消息 8067 行，无任何定期清理 |
| 会话删除 | `Chat::postDelete` 软删除（status=deleted），消息与实体永久保留，无产物联动 |
| 流程删除 | 仅后台 `Backend/Flow::postDelete` 硬删流程行；run/node_run 成孤儿；产物 `ref_id='{run_id}:{node_key}'` 失去 run→flow 解析链，无法追溯来源——正是用户说的痛点 |
| 前端流程删除 | 画布页**没有**删除入口（只有后台列表） |
| 产物归属 | `ref_type=session, ref_id=session_id`（会话级 7 条）；`ref_type=node, ref_id='{flow_run_id}:{node_key}'`（流程级 48 条） |
| 产物管理 | 后台 `Backend/Deliverable` 只有列表，无删除操作、无来源列 |

## 3. 设计

### 3.1 Deliverable 模型加三列（schema diff 自动同步）

| 列 | 类型 | 语义 |
|---|---|---|
| `origin_type` | varchar(16) null | `session`/`flow`——实体删除时的来源级别 |
| `origin_label` | varchar(255) null | 来源标题快照（会话标题/流程名），实体删后仍可读 |
| `origin_deleted_at` | int null | 来源实体删除时间（unix）；null=来源健在或未孤儿化 |

**只在「用户删除实体且未选级联删除」时写入**；选级联删除的产物直接物理删除不留痕。`idx_deliverable_origin` 索引（origin_type, origin_deleted_at）。

### 3.2 `Service/AssetLifecycleService`（联动核心）

| 方法 | 语义 |
|---|---|
| `handleSessionDeleted(int $sessionId, bool $withAssets, string $sessionTitle): array` | 会话删除联动：捞 `ref_type=session AND ref_id=$sessionId` 产物——withAssets=true 物理删除并计数；false 写孤儿快照（origin_type=session, label=会话标题，deleted_at=now）。返回 `{deleted:n, orphaned:n}` |
| `handleFlowDeleted(int $flowId, bool $withAssets, string $flowName): array` | 流程删除联动：先按 flow_id 捞全部 flow_run id → 产物 `ref_type=node AND ref_id` 前缀匹配 `{run_id}:` ——withAssets=true 物理删除；false 写孤儿快照（origin_type=flow, label=流程名）。返回计数 |
| `cascadeFlowRuns(int $flowId): array` | 流程执行日志级联：node_run（按 run_id IN）+ flow_run 物理删除，返回计数。执行日志不是用户资产，流程实体没了它们不可展示无意义，一律随流程删除 |
| `purgeExpiredSessions(): array` | GC 主体（见 3.3） |

### 3.3 会话 GC（`Cron/SessionGcRunner`，每日 04:10）

`execute_name=agent_session_gc`，`cron_time=10 4 * * *`。

| 分量 | 规则 |
|---|---|
| `purgeDeleted` | `status=deleted AND updated_at < now-30天` → 物理删除会话行+全部消息行 |
| `purgeArchived` | `status=archived AND updated_at < now-90天` → 同上 |
| `orphanMessages` | 消息 session_id 无对应会话行（历史硬删残留）→ 物理删除 |
| active 会话 | **永不触碰** |

保留期常量化：`DELETED_RETENTION_DAYS=30` / `ARCHIVED_RETENTION_DAYS=90`（系统配置 `agent.session_gc.*` 后续可接，本期常量）。单轮上限 `PURGE_LIMIT=500` 防历史脏数据拖垮 cron。返回各分量计数摘要。

GC 物理删会话不触碰产物——产物在会话删除时点已按用户选择处理过（删除/快照），GC 只是实体清尾。

### 3.4 API 改造

- `Chat::postDelete {session_id, with_assets?}`：软删会话后调 `handleSessionDeleted`。兼容：缺省 with_assets=false=保留+快照（安全默认）。
- `Backend/Flow::postDelete id&with_assets`：`handleFlowDeleted` → `cascadeFlowRuns` → 删流程行。
- 新 `Api/V1/Flow::postDelete {flow_id, with_assets?}`：前端画布用（API 侧此前无删除端点），同后台逻辑，带 ACL 一致性（前端页面用户即管理员场景，沿用 API 既有鉴权口径）。

### 3.5 前端

- **agent-chat.js** 会话 ⋯ 删除：confirm 文案升级为带选择的小弹层——「同时删除该会话的关联产物」复选框（默认不勾=保留并打来源快照），确认后带 `with_assets` 提交。
- **agent-flow.js** 流程列表行加「删除」按钮（此前没有）：同款选择弹层 → `POST /flow/delete`。
- **agent-flow.js 产物抽屉**：孤儿产物（origin_deleted_at 非空）条目加来源徽标「来源:流程「xx」已删」。

### 3.6 后台交付物台账

- 列表加「来源」列：ref_type/ref_id 可读化 + 孤儿时显示 `origin_type「origin_label」已删` 徽标。
- 加 `postDelete` 操作（行级删除，孤儿产物后续清理的落点——用户需求④）。
- 顶部筛选加「只看孤儿产物」。

### 3.7 版本

`etc/module.php` → 2.6.0；`Upgrade.php` 加 `LIFECYCLE_VERSION='2.6.0'` 门（本期无播种需求，留门备注；schema 列由 schema diff 自动同步）。

## 4. 验收标准（AC）

| AC | 场景 | 期望 |
|---|---|---|
| AC-1 | 会话删除·保留产物 | 会话软删；ref_type=session 产物写 origin_type=session/origin_label=标题/origin_deleted_at，产物行仍在 |
| AC-2 | 会话删除·级联 | with_assets=1 → 产物物理删除，DB 无残留 |
| AC-3 | 流程删除·保留产物 | 流程行+run+node_run 删除；节点产物写 origin_type=flow/origin_label=流程名快照 |
| AC-4 | 流程删除·级联 | with_assets=1 → 节点产物物理删除 |
| AC-5 | GC cron | 造数：deleted 31 天前会话+消息、archived 91 天前、孤儿消息 → sweep 全清；active/新 deleted 不动；幂等二轮全 0 |
| AC-6 | 产物台账 | 孤儿产物来源列显示「流程/会话「xx」已删」；postDelete 可删；筛选孤儿生效 |
| AC-7 | 前端双路径 | 画布删除流程带选择弹层；chat ⋯ 删除带资产选择；两条路径实测落库正确 |
| AC-8 | cron 注册 | `agent_session_gc` 在册并手动跑 success |

## 5. 实测证据

（2026-11-26 真机验收，库 mig_clone_productcurrent20260810，站点 p05113ef3.test.weline.com）

| AC | 结果 | 实测记录 |
|---|---|---|
| AC-1 | ✅ | 会话 2085 + 产物#57（ref_type=session）→ `POST /agent/api/v1/chat/delete {session_id:2085}` → `{success,assets:{deleted:0,orphaned:1}}`；#57 实测 `origin_type=session origin_label=AC测试会话-保留产物 origin_deleted_at=1795593453`，行保留；会话 status=deleted |
| AC-2 | ✅ | 会话 2086 + 产物#58 → `with_assets:1` → `{deleted:1,orphaned:0}`；#58 物理删除（count=0），会话软删 |
| AC-3 | ✅ | 流程 60 + run#52 + node_run + 产物#59（ref 52:node_x）→ `POST /agent/api/v1/flow/delete {flow_id:60}` → `{assets:{deleted:0,orphaned:1},runs:{flow_runs:1,node_runs:1}}`；flow/run/node_run 全删；#59 `origin_type=flow origin_label=AC流程-保留产物 origin_deleted_at>0` 保留 |
| AC-4 | ✅ | 流程 61 + run#53 + 产物#60 → `with_assets:1` → `{deleted:1}`；三者+产物全物理删除 |
| AC-5 | ✅ | 造数：deleted 32 天前会话 2088+消息、archived 95 天前 2089+消息、孤儿消息 session 999999、active 2090 → `purgeExpiredSessions()` 实测 `{purged_deleted:1,purged_archived:1,purged_messages:2,orphan_messages:1}`；2088/2089+消息全清、2090+消息原样存活；cron 直跑二轮幂等 |
| AC-6 | ✅ | 后台 `deliverable/listing?orphan=1` 200：两个孤儿产物在列、「只看孤儿」筛选项渲染、「会话/流程「xx」已删」徽标渲染 5 处、行级删除表单在；`post-delete id=59` 删除生效（初版缺 trait 500，修复后 302 重定向 + 物理删除复核通过，id=57 复验） |
| AC-7 | ✅ | `/agent/frontend/flow` 200（.af-flow-del 样式在页）、`/agent/frontend/chat` 200；agent-flow.js 实服务含 askFlowDeleteAssets×2、agent-chat.js 含 askSessionDeleteAssets×2（静态 FPC 陈旧镜像清理后复核） |
| AC-8 | ✅ | `cron:task:run agent_session_gc -f` → status=success run_times=1 runtime=2.05s runtime_error 空；第二轮孤儿消息（session 999998）真实清 0 |

### 排障记录（验收中修复）

1. **`where()` 参数顺序**：框架签名 `where(field, value, condition)`，初版 4 处写成 `where(field, condition, value)` 在 PG 严格类型下直接 TypeError（AC-2 首次报 `Argument #3 must be of type string, array given`）→ 全部纠正；顺带修复 Backend/Deliverable.php 项目名映射一处既存同错（被 try/catch 静默吞掉的隐形 bug）。
2. **`respondMutation` 缺失**：Backend/Deliverable 未 use `AgentHtmlSafeMutationTrait` → postDelete 500（删除本身已生效）→ 补 trait 后 302 正常。
3. **静态 FPC 陈旧**：`generated/static/live/{host}` 镜像里 agent-flow.js 为旧版（冷填充后无失效机制，生产靠 `?v=` 戳换 key）→ 定点删除两个文件的镜像后复核新代码生效。
4. **cron 直跑静默跳过**：`cron:task:run <name>` 不带 `-f` 时按 cron_time 到期判定（04:10 才到期故静默跳过），手动验收须 `-f`。
