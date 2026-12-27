# Weline_FpcWarm

## 模块定位

FPC 协助预热：让另一台 Weline 框架 checkout（协助方）替目标站（被协助方）渲染店面 FPC 叶面，回传后由目标站原子激活。

- **两个方向**：目标站后台「让别人协助预热」（生成 grant：绑定站点 + 域名 + 允许模式，token 只显示一次）；协助方「帮别人预热」（填同步地址 + token 登记，然后 warm / push）。
- **协助方渲染读目标库**，但必须读目标库的**本地副本**（从库或一致性快照）：直连线上库经隧道约 40–100s/页，本地副本 1–3s/页。
- **三种模式**：`online`（HTTP 分片回传，地址 + token）、`ssh`（受限 SSH 用户直传，rsync + 远端 stage/activate）、`replica`（线上主库 → 本地从库复制）。模式由 token 携带，本地条目可按 token 支持的方式切换。
- **单次临时库（2026-12-25）**：从库只读、永不写回。每次渲染预热（非 dry-run / push-only）由 `FpcWarmReplicationService::openWarmClone` 从本站从库复制出 `<库名>_warmrun` 临时库，并写出指向它的 `var/fpc-warm/<site>.warm.env.php`；主题编译（子进程 `WELINE_ENV_FILE=… bin/w theme:update site --site=<code> -f`）与全部渲染进程都连这份环境；`warm()` 的 `finally` 里 `closeWarmClone` 删除临时库、环境文件与 `var/env-scope/<scope>/` 运行态，下次重新复制。
    - 复制期间暂停从库 SQL 线程取一致快照，会话开 `sql_log_bin=0` + `NO_AUTO_VALUE_ON_ZERO`（否则 `website_id=0` 默认站会被自增改号或撞键，表现为全站 404「当前请求没有匹配到可用网站」），复制后在线程恢复前逐表比对精确行数，不齐即失败并删库。
    - 暂停前在复制状态里落 `clone_pause{pid}` 标记；进程在暂停期间被杀时，`assertWarmReplica` / 巡检 `probe` 调 `recoverAbandonedClonePause` 接管：持有进程已死且 SQL 线程干净停止才恢复线程并删半成品库；有 `Last_SQL_Error` 一律失败，交修复流程。
    - 有视图 / 触发器 / 存储过程的库拒绝复制（`clone_unsupported_*`），不做半套拷贝。
- **主题代次沿用门禁（2026-12-25，按输入摘要收敛）**：店面世代编码末段 `.e{epoch}` 是主题指针切换世代，页面里烘焙的世代与线上不一致时前端会一直提示「主题已发布新版本」。主题是否要编译只看构建输入摘要（Theme `ThemeSourceDigest`：设计主题链 + 启用模块 `view/theme` + 启用模块集合 + 主题链范围版本行 + 注入计划摘要，记在批次清单 `source_digest`），**不再每次全量编译**。协助方在临时库跑 `theme:update site`（不带 `-f`）：摘要等于当前代次 → 零编译（`unchanged`）；本机缺该代次产物 → 只补齐当前代次、不换世代（`materialized`）；摘要变了 → 增量构建新代次（`compiled`）。页面烘焙所在代次 `{theme_id: {batch_id, epoch, source_digest}}` 写进每个包的 `manifest.theme_batches`（HTTP 分片、整包、SSH 通道三条路径一致）；目标站 `stage` 走 `adoptThemeBatches` → `ThemeSiteCompileService::adoptForWebsite`：已是该批次且同世代 → 零编译（`aligned`）；本站恰好落后一代且本机输入摘要一致 → 用**同一批次号**增量构建并切换（`adopted`，下次预热从库指针即指向本机已有产物的批次）；跳代 `epoch_gap`、输入不一致 `source_mismatch`、主题集合不符一律返回 `theme_batch_mismatch:…`，不开暂存世代、不导入、不激活。代次变了的渲染不会续进旧部署（续跑身份含代次；只推送不编译时沿用已存部署）。
- **激活安全**：目标站把回传包导入 staging 世代（从 live 硬链接播种），断言 code commit / theme build id / expected count 后原子 promote；协助期间线上预热池暂停，激活或中断后恢复。
- **关键代码**：`Controller/Backend/FpcWarm.php`（管控台）、`Controller/Backend/Sync.php` + `Controller/SyncActions.php`（同步端点）、`Service/FpcWarmAssistService.php`（登记/预热/回传）、`Service/FpcWarmGrantService.php`（授权）、`Service/FpcWarmSenderService.php`（渲染与打包）、`Service/FpcWarmReceiverService.php`（staging/激活）、`Console/Fpc/Warm.php`（`fpc:warm register|warm|push|stage|activate|rollback|list|replication|inventory`）。后台 AJAX 盘点与主从面板走 CLI 写缓存，请求 Fiber 只读缓存或轮询 `pending`。

操作流程与排障见 `doc/ai/skills/fpc-assist-warm/SKILL.md`；口径与判定策略见 `doc/需求.md`；变更证据见 `doc/开发日志.md`。

## 知识维护约定

- 长期事实写入本模块 `doc/`。
- 不在本文复制全局规则或客户端规则。
- 无法由当前证据确认的行为必须标记待确认。
