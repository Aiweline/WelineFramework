# Weline_FpcWarm

## 模块定位

FPC 协助预热：让另一台 Weline 框架 checkout（协助方）替目标站（被协助方）渲染店面 FPC 叶面，回传后由目标站原子激活。

- **两个方向**：目标站后台「让别人协助预热」（生成 grant：绑定站点 + 域名 + 允许模式；完整 token 密封保存，授权列表可再复制；可删除授权，删除后协助方再次查看会得知原站已删除并停止预热）；协助方「帮别人预热」（填同步地址 + token 登记，然后 warm / push）。上线前只存哈希的旧授权须轮换一次后才能再复制完整 token。
- **协助方渲染读目标库**，但必须读目标库的**本地副本**（从库或一致性快照）：直连线上库经隧道约 40–100s/页，本地副本 1–3s/页。
- **三种模式**：`online`（HTTP 分片回传，地址 + token）、`ssh`（受限 SSH 用户直传，rsync + 远端 stage/activate）、`replica`（线上主库 → 本地从库复制）。模式由 token 携带，本地条目可按 token 支持的方式切换。
- **单次临时库（2026-12-25）**：从库只读、永不写回。每次渲染预热（非 dry-run / push-only）由 `FpcWarmReplicationService::openWarmClone` 从本站从库复制出 `<库名>_warmrun` 临时库，并写出指向它的 `var/fpc-warm/<site>.warm.env.php`；主题编译（子进程 `WELINE_ENV_FILE=… bin/w theme:update site --site=<code> -f`）与全部渲染进程都连这份环境；`warm()` 的 `finally` 里 `closeWarmClone` 删除临时库、环境文件与 `var/env-scope/<scope>/` 运行态，下次重新复制。
    - 复制期间暂停从库 SQL 线程取一致快照，会话开 `sql_log_bin=0` + `NO_AUTO_VALUE_ON_ZERO`（否则 `website_id=0` 默认站会被自增改号或撞键，表现为全站 404「当前请求没有匹配到可用网站」），复制后在线程恢复前逐表比对精确行数，不齐即失败并删库。
    - 暂停前在复制状态里落 `clone_pause{pid}` 标记；进程在暂停期间被杀时，`assertWarmReplica` / 巡检 `probe` 调 `recoverAbandonedClonePause` 接管：持有进程已死且 SQL 线程干净停止才恢复线程并删半成品库；有 `Last_SQL_Error` 一律失败，交修复流程。
    - 有视图 / 触发器 / 存储过程的库拒绝复制（`clone_unsupported_*`），不做半套拷贝。
- **主题代次沿用门禁（2026-12-25，按输入摘要收敛）**：店面世代编码末段 `.e{epoch}` 是主题指针切换世代，页面里烘焙的世代与线上不一致时前端会一直提示「主题已发布新版本」。主题是否要编译只看构建输入摘要（Theme `ThemeSourceDigest`：设计主题链 + 启用模块 `view/theme` + 启用模块集合 + 主题链范围版本行 + 注入计划摘要，记在批次清单 `source_digest`），**不再每次全量编译**。协助方在临时库跑 `theme:update site`（不带 `-f`）：摘要等于当前代次 → 零编译（`unchanged`）；本机缺该代次产物 → 只补齐当前代次、不换世代（`materialized`）；摘要变了 → 增量构建新代次（`compiled`）。页面烘焙所在代次 `{theme_id: {batch_id, epoch, source_digest}}` 写进每个包的 `manifest.theme_batches`（HTTP 分片、整包、SSH 通道三条路径一致）；目标站 `stage` 走 `adoptThemeBatches` → `ThemeSiteCompileService::adoptForWebsite`：已是该批次且同世代 → 零编译（`aligned`）；本站恰好落后一代且本机输入摘要一致 → 用**同一批次号**增量构建并切换（`adopted`，下次预热从库指针即指向本机已有产物的批次）；跳代 `epoch_gap`、输入不一致 `source_mismatch`、主题集合不符一律返回 `theme_batch_mismatch:…`，不开暂存世代、不导入、不激活。代次变了的渲染不会续进旧部署（续跑身份含代次；只推送不编译时沿用已存部署）。
- **边烤边传**：页面入 outbox 即可 SSH stage / HTTP 分片；预热启动与巡检并行拉起 `push --wait-for-renderer`。渲染未完成或 warm 仍在跑时，后台「传输」和 CLI `push` 也自动进入同一流水线。SSH 每轮只 stage `SSH_SHIP_BATCH`（100）页，禁止把当前全部 pending 攒成一包再传。`outboxPending` 用 ORM COUNT（禁止无界拉表被吞成 0）；部分推送保持 `running`。渲染完成标记出现后仍须排空本 deploy 剩余 pending，再激活；禁止首批带 activate 后返回。`resolveActiveDeployId` 只认最新任务。混代/摘要拒绝后若 `--fresh` 重烤已在跑，巡检判定 `rejected_pack_rewarming`，不得再中止恢复进程；流水线等拒绝标记清掉后传新 deploy。渲染进度回写必须重新装载 job 行，禁止用开烤快照把已传输计数盖回 0。
- **SSH 直传不回退 HTTP**：`mode=ssh` 只走 brotli 整包 + 并行 rsync + 远端 stage。rsync/ssh 失败保留 stderr 原文并重试；仍失败则返回真实原因。禁止因一次 rsync 255 掉进 HTTP 两页分片。`mode=online` 仍走 HTTP，配置了 `ssh_target` 时 HTTP 失败可降级 SSH。
- **SSH 登录用户探测失败关闭**：先解析远端 `id -un`（忽略并进 stdout 的横幅）。探测失败不得按非 root 跳过 `su weline`，否则 stage 会以 root 跑框架命令并被 env 用户门禁拒绝。
- **渲染默认并发**：CLI/巡检省略 `--concurrency`/`--batch`（值为 0）时使用模块默认 worker 数与批次大小，不得压成单页串行。
- **身份失效先重烤**：目标站静态代次或主题代次前进后，旧包会被 stage/activate 拒绝。巡检用 `action=status` 回告的现场身份判定世代；进行中的 warm/push 发现漂移即中止；传输代次门禁失败立即 `--fresh` 重烤。不得继续整包重传，也不得把中止标成人工 `stopped`。status 超时不得再叠加 register 握手，以免拖死进行中的烘焙。列表展示最近传输原因（`var/fpc-warm/{site}.push-result.json`）。
- **烘焙静态契约（2026-12-29）**：`WELINE_ENV_FILE` 会整文件替换本机 env.php。overlay 必须带上目标站 StaticBuildId 与 `static_flat_urls` / `static_rand_version`；缺契约的旧烤包视为 stale，必须 `--fresh`。
- **source_mismatch 停传并对齐主题源（2026-12-29）**：目标站因输入摘要拒绝 stage 时，巡检不得继续整包重传。`mode=ssh` 先把目标站 `app/design` rsync 到 `var/fpc-warm/origin-design/<site>`，烘焙进程用 `WELINE_THEME_DESIGN_OVERLAY` 读这份源，编译摘要必须等于目标站 `ThemeSourceDigest`，再 `--fresh`。摘要仍不一致则失败关闭。HTTPS status 不可达、维护 JSON、或回告缺少身份字段时 SSH 回读目标站身份；`invalid_token` 仍失败关闭。warm 先拿站点锁再同步 overlay。编译 epoch 必须等于目标站 epoch，否则失败关闭。商品 ID 路径 301 到同站 slug 时渲染跟随跳转。烘焙请求带 `X-Fpc-Warm-Render`，不得命中本机旧 html-disk。
- **烘焙页面世代（2026-12-29）**：warm clone 的 env-scope 必须写入目标站 `publish_state.json` 与主题指针。HTML 的 `generationUid` 不得退化成部署构建号。缺 origin 世代文件时拒绝开烤。
- **激活安全**：目标站把回传包导入 staging 世代（从 live 硬链接播种），断言 code commit / theme build id / expected count 后原子 promote；协助期间线上预热池暂停，激活或中断后恢复。
- **主从状态**：列表读 `var/fpc-warm/replication/{site}.json`。巡检探针用 PDO 读本机从库 `SHOW SLAVE STATUS`，不依赖 cron `PATH` 里的 `mysql`；本机管理命令走 `mysqlClientBin()` 绝对路径。健康从库不得被写成 `replica_status_unavailable`。
- **盘点展示即将过期（2026-12-30）**：每一次成功盘点（CLI `fpc:warm inventory`、后台「盘点」弹窗、巡检读取的同一份结果）都给出 `expiring_soon` / `requeue_now` / `requeue_soon` / `expiring_soon_pages`。即将过期窗为 remaining>0 且 remaining <= max(60, floor(ttl*0.10))；无默认 TTL，无 TTL 页仍只走世代。巡检自动预热仍只覆盖缺失 + 已过期；界面写明即将过期页要等真正过期后才自动排队。
- **关键代码**：`Controller/Backend/FpcWarm.php`（管控台）、`Controller/Backend/Sync.php` + `Controller/SyncActions.php`（同步端点）、`Service/FpcWarmAssistService.php`（登记/预热/回传）、`Service/FpcWarmGrantService.php`（授权）、`Service/FpcWarmSenderService.php`（渲染与打包）、`Service/FpcWarmReceiverService.php`（staging/激活）、`Service/FpcWarmReplicationService.php`（主从）、`Console/Fpc/Warm.php`（`fpc:warm register|warm|push|stage|activate|rollback|list|replication|inventory`）。后台 AJAX 盘点与主从面板走 CLI 写缓存，请求 Fiber 只读缓存或轮询 `pending`。

操作流程与排障见 `doc/ai/skills/fpc-assist-warm/SKILL.md`；口径与判定策略见 `doc/需求.md`；变更证据见 `doc/开发日志.md`。

## 知识维护约定

- 长期事实写入本模块 `doc/`。
- 不在本文复制全局规则或客户端规则。
- 无法由当前证据确认的行为必须标记待确认。
