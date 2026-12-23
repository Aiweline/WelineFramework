# Weline_FpcWarm

## 模块定位

FPC 协助预热：让另一台 Weline 框架 checkout（协助方）替目标站（被协助方）渲染店面 FPC 叶面，回传后由目标站原子激活。

- **两个方向**：目标站后台「让别人协助预热」（生成 grant：绑定站点 + 域名 + 允许模式，token 只显示一次）；协助方「帮别人预热」（填同步地址 + token 登记，然后 warm / push）。
- **协助方渲染读目标库**，但必须读目标库的**本地副本**（从库或一致性快照）：直连线上库经隧道约 40–100s/页，本地副本 1–3s/页。
- **三种模式**：`online`（HTTP 分片回传，地址 + token）、`ssh`（受限 SSH 用户直传，rsync + 远端 stage/activate）、`replica`（线上主库 → 本地从库复制）。模式由 token 携带，本地条目可按 token 支持的方式切换。
- **激活安全**：目标站把回传包导入 staging 世代（从 live 硬链接播种），断言 code commit / theme build id / expected count 后原子 promote；协助期间线上预热池暂停，激活或中断后恢复。
- **关键代码**：`Controller/Backend/FpcWarm.php`（管控台）、`Controller/Backend/Sync.php` + `Controller/SyncActions.php`（同步端点）、`Service/FpcWarmAssistService.php`（登记/预热/回传）、`Service/FpcWarmGrantService.php`（授权）、`Service/FpcWarmSenderService.php`（渲染与打包）、`Service/FpcWarmReceiverService.php`（staging/激活）、`Console/Fpc/Warm.php`（`fpc:warm register|warm|push|stage|activate|rollback|list|replication`）。

操作流程与排障见 `doc/ai/skills/fpc-assist-warm/SKILL.md`；口径与判定策略见 `doc/需求.md`；变更证据见 `doc/开发日志.md`。

## 知识维护约定

- 长期事实写入本模块 `doc/`。
- 不在本文复制全局规则或客户端规则。
- 无法由当前证据确认的行为必须标记待确认。
