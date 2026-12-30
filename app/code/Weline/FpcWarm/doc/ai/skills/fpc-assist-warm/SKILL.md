---
name: fpc-assist-warm
description: >-
  FPC 协助预热（本地渲染 + 回传激活）。先分清「目标站（被协助方）」与「协助方（本机）」，
  到目标站后台生成协助授权记录（grant），协助方用同步地址 + token 登记，再 warm 与 push。
  Triggers: FPC 协助预热, fpc 协助预热, FPC协助预热, fpc协助预热, 协助 FPC 预热, 协助预热, 帮别人预热, 让别人协助预热, 本地协助预热, FPC 预热, FPC预热, fpc warm, fpcwarm,
  预热推送, 线上读取磁盘文件, fpc assist warm, assist warm.
aliases:
  - weline-fpc-assist-warm
  - fpc-assist-warm
  - fpcwarm
  - FPC 协助预热
  - fpc 协助预热
  - FPC协助预热
  - fpc协助预热
  - 协助 FPC 预热
  - 协助预热
  - 帮别人预热
---

# fpc-assist-warm · FPC 协助预热

## 第一件事：分清「目标」和「被协助的」

| 角色 | 是谁 | 在哪里操作 | 职责 |
|---|---|---|---|
| **目标站 / 被协助方** | 需要预热 FPC 的站点（用其自己的域名） | **目标站后台**：`<backend-prefix>/fpcwarm/backend/fpcwarm` →「帮别人预热」 | 生成协助授权（grant）：绑定站点、协助域名、允许模式；持有目标库配置；接收暂存世代并原子激活；nginx 从 html-disk 直接返回 |
| **协助方 / 本地** | 本机框架 checkout | 本机 `bin/w fpc:warm ...` | 用同步地址 + token 登记；读目标库的**本地副本**渲染页面；打包 push |

铁律：

1. **授权记录永远在目标站后台生成，不在协助方本机生成**。完整 token 密封保存在目标站，授权列表可再复制；轮换即旧 token 失效。删除授权后同步端点对旧 token 回 `grant_deleted`，协助方须把登记标为原站已删除并停止预热。上线前只存哈希的旧授权须先轮换。
2. 说「本地协助预热」时，本地只是协助方；被预热的是目标站。
3. 不要在本机后台找授权，也不要把本机库当成目标库。

## 流程

### 0. 前置体检（目标站，只读）

```bash
php bin/w server:status                 # worker 必须运行；全停 → framework:compile → server:start
dmesg -T | grep -i 'Killed process'      # 有 OOM kill → 先治内存，不要开始
free -h                                 # 可用内存 / swap
```

后台入口必须可达（`<backend-prefix>/admin/login` 不能 404）；不可达先修 `area_routes` 与路由注册表，禁止在坏后台上盲操作。

### 1. 目标站后台生成协助记录

「FPC 协助预热」→「帮别人预热」→「生成协助授权」：选站点、协助域名（默认全选）、允许的模式（`online` / `ssh` / `replica`）→ 生成 token → 记录**同步地址**与 **token**。

### 2. 协助方登记

```bash
php bin/w fpc:warm register --sync-url=<同步地址> --token=<token> [--sync-host=<目标域名>]
```

- 登记只给「同步地址 + token」：站点身份、库名/用户/密码都由目标站 `register` 回告，不要手填。
- 目标后台/同步端点只能回环访问时：先 SSH 隧道，再 `--sync-url=https://127.0.0.1:<端口>/<路径>` + `--sync-host=<目标域名>`（push 的 Host 头取自登记回告的站点域名）。
- 后台不可达但目标机 SSH 可用时，授权可在目标机用同一服务生成（等价于后台按钮；CLI 打印完整 token 后仍可在目标站授权列表再复制，勿留 shell 历史）：

```php
$svc = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\FpcWarm\Service\FpcWarmGrantService::class);
$r = $svc->create('<website_code>', 'https://<primary-origin>', ['<domain>', 'www.<domain>'], 'https://<domain>/<backend-prefix>/fpcwarm/backend/sync', ['online']);
```

### 3. 准备本地库副本（渲染前置，硬性）

**禁止对着隧道直连线上库 warm**：每页 40–100s，且线上负载/连接超时会把任务拖死（实测 `db unreachable` 重试 10 次 / 275s 零进展）。正确做法：

```bash
# 目标机流式导出（不占目标机磁盘），本地导入
ssh <target-host> 'mysqldump -u<user> -p<pass> --single-transaction --quick --no-tablespaces <db> | gzip -1' > var/fpc-warm/replica-dumps/<site>.sql.gz
mysql -u<local> -e 'CREATE DATABASE IF NOT EXISTS <replica_db> CHARACTER SET utf8mb4'
gunzip -c var/fpc-warm/replica-dumps/<site>.sql.gz | mysql -u<local> <replica_db>
# 同一 token 重新登记，把渲染库指到本地副本（身份不变，只换库连接）
php bin/w fpc:warm register --sync-url=<同步地址> --token=<token> --sync-host=<目标域名> \
  --db-host=127.0.0.1 --db-port=3306 --db-name=<replica_db> --db-user=<local_user> --db-password=<local_pass>
```

从库模式（线上已开 binlog）用 `php bin/w fpc:warm replication --assist-id=N --op=status|setup`。

### 盘点检查

```bash
php bin/w fpc:warm inventory --assist-id=N
```

成功盘点（CLI、后台「盘点」弹窗、巡检读取的同一份结果）须给出 `expiring_soon`、`requeue_now`（= missing + expired）、`requeue_soon`（= expiring_soon），以及上限 200 条的 `expiring_soon_pages`。即将过期：已预热、`ttl>0`、`warmed_at>0`、`remaining>0` 且 `remaining <= max(60, floor(ttl*0.10))`。无默认 TTL；无 TTL 或缺少 `warmed_at` 的页仍只走世代逻辑。巡检自动预热仍只覆盖缺失 + 已过期；弹窗会写明即将过期页要等 TTL 真正过期后才自动排队，不要把 `requeue_soon` 当成巡检已经或即将自动重烤。

### 4. 渲染

```bash
php bin/w fpc:warm warm --assist-id=N --limit=3    # 先试点，确认 ~1–3s/页
# 省略 --concurrency / --batch 时用模块默认（多 worker、默认批次）；不要把 0 当成 1。
```

本机代码必须是目标站部署 commit 的一致 checkout；否则生成的 HTML 与线上不一致（manifest 的身份断言来自目标站回告，不会替你发现代码差异）。

烘焙进程用 `WELINE_ENV_FILE=var/fpc-warm/<site>.env.php` 整文件替换本机 env。该 overlay 必须含目标站 `theme_build_id` 与 `dev.static_flat_urls` / `dev.static_rand_version`。缺契约的旧页不得续传，必须 `--fresh`。试点页 HTML 不得出现协助方本机 `.build.json` 的 build_id。`mode=ssh` 还必须把目标站 `publish_state.json` 与主题指针写入 warm clone 的 env-scope；试点页 `generationUid` 必须等于线上当前世代，不得只剩部署构建号。

主题编译是内置步骤（不需要手跑）：①协助方 `warm` 渲染前先对本机该站主题执行 `ThemeSiteCompileService`（与 `theme:update -t <主题>` 同一收敛，`--force` 也照跑）；②被协助方在 stage 新世代前同样编译一次并安装随包的内容寻址包；③push 完成（`activate`/`activateDeploy` promote 世代成功）后，被协助方**先编译线上该站主题，成功后才按 URL 清理 CDN**（`activate_theme_compile_failed:*` 失败关闭、不清 CDN）。渲染引用的内容寻址包（`theme-head/`、`widget-assets/` 的 `{hex}.css|js`）随包携带，被协助方只补缺并独立扫描 HTML 校验——这些包名含渲染机主题代次，不随包就必然 404（样式错乱）；先清 CDN 后编主题则会让边缘回源拉到引用未就位静态包的页面。

### 5. 回传并激活（边烤边传）

```bash
# 后台点「预热」会并行拉起 push；渲染未完成时「传输」/CLI push 也自动进入流水线：
php bin/w fpc:warm push --assist-id=N --wait-for-renderer
# 仅当 render-complete 已写出且 warm 已停时，不带旗的 push 才在当前 outbox 推完后返回
php bin/w fpc:warm push --assist-id=N
```

**边烤边传**：页面一入 outbox 即可 SSH stage / HTTP 分片回传，不必等 `var/fpc-warm/<site>.render-complete`，也不必等全部页面渲染完。SSH 每轮只 stage 当前 pending 的一批（默认 100 页），传完继续下一批。无 marker 时只 stage 不 activate；渲染完成标记出现后仍须把本 deploy 剩余 pending 传完，队列排空后再版本断言 + 原子切换。禁止渲染一完成就把首批带 activate 并返回。若任务已标 `activated` 但 outbox 仍有该 deploy pending，按排空后续传并再激活。`resolveActiveDeployId` 只认最新任务；旧 `rendering`/`pushing` 行不得盖过当前 pending。协助期间目标站线上预热池暂停，激活或中断后恢复。列表「已传输」读任务行 `pushed`；渲染回写进度时不得用开烤快照覆盖该计数。若已传输显示 0 但待传明显小于已渲染，先查 `setJobStatus` 是否重新装载 job 行。

`mode=ssh` 只走整包 brotli + 并行 rsync + 远端 stage。预热完成后剩余页是批量文件移动。rsync/ssh 失败保留 stderr 并重试 SSH；不得回退 HTTP 两页分片。`mode=online` 才走 HTTP。

若 UI「待传」长期为 0 但已渲染很多：先查 `outboxPending` 是否仍用无界 `fetchArray`（应已改为 COUNT）；旧 bug 会把上万 pending 吞成 0，巡检不拉 push。

历史 deploy 残留会把「待传」虚高、抢占 SSH 推送。清理（保留 warm-state 当前 deploy）：

```bash
php bin/w fpc:warm outbox-gc --assist-id=N
```

### 6. 验收（双通道世代抽查）

**访客路径**只证明 FPC 有叶（`x-weline-fpc: HIT`），**不证明** HTML `generation_uid` 等于本次 activate。必须用 **穿章路径**（`w_fpc_pierce` + `_wb_nc`）对比 `activate-proof.json` 里的 `expected_generation_uid`。

```bash
# 协助机（mode=ssh）：目标机回环双通道抽样
php bin/w fpc:warm verify --assist-id=N --sample=3
# 结果：var/fpc-warm/<site>.generation-verify.json
# 登记：var/fpc-warm/<site>.activate-proof.json（activate 成功时自动写）
```

activate 成功后会后台拉起 `verify`。手工等价：

```bash
curl -k -H 'Host: <目标域名>' -I https://127.0.0.1/<path>          # visitor：x-weline-fpc: HIT
curl -k -H 'Host: <目标域名>' 'https://127.0.0.1/<path>?w_fpc_pierce=…&_wb_nc=1'  # pierce：解析 data-weline-generation
```

公网探活与穿章规则见技能 `production-http-probe`；禁止从 Agent 本机 curl 公网生产 FQDN。穿章密钥读**目标站** `FpcPierceStamp`，禁止用协助机 secret 对线上验收。

## 判定与排障

| 现象 | 含义 | 处置 |
|---|---|---|
| `render_incomplete` | 无 pending 且无完成标记 | 续跑 `warm`；渲染未完成时 push 会自动 `--wait-for-renderer` 边烤边传 |
| UI 待传=0 但已渲染很多 | 旧 `outboxPending` 无界查询被吞成 0，或 push 吃了历史 deploy | 确认已用 COUNT；push 应跟 warm-state 当前 deploy |
| `local_theme_compile_failed:*` / stage `theme_compile_failed:*` | 本机 / 目标站该站主题编译未通过（`verify_failed*`、`backoff`、`setup_upgrade_running`、`coalesced`） | 按原因修主题（`theme:update status -t <主题>`），禁止绕过 |
| `activate_theme_compile_failed:*` | push promote 已完成，但线上主题编译/校验未通过，已阻止 CDN 清理 | 修好主题编译后重跑 push（无待传页时在线上手动 `theme:update auto` 或 `fpc:warm purge` 前确保主题可用） |
| `static_dependency_missing_locally:*` | 本机渲染引用的内容寻址包不在本机 `pub/static` | 本机主题产物坏，先修本机再重烤 |
| `static_dependencies_missing:N:*` / `static_dependency_conflict:*` | 目标站拒绝导入：页面引用的包不在且未随包 / 同名不同字节 | 用同一 commit 重烤重推；禁止手拷 CSS 绕门禁 |
| 502/503 | 目标站不可用（worker 停 / OOM） | 先修站点，再谈预热 |
| `403 x-wls-deny-reason: shared_ban` | 协助方出口 IP 被封 | 停请求约 600s，或走回环/穿章 |
| 后台前缀全 404 | 区域路由或后台入口未生效 | 查 `router.area_routes.backend.prefix` 与 `generated/routers/backend_pc.php`，`setup:upgrade --route` + `server:reload` |
| 激活 `version_mismatch:*` | 本地渲染代码与目标站不一致 | 换到目标站 commit；仅临时窗口可用 force |
| `db unreachable (...attempt N)` 反复重试 | 渲染库连不上/太慢（典型：对着隧道直连线上库） | 停止任务，按第 3 步换本地副本 |
| 列表「主从 异常」但从库 `SHOW SLAVE STATUS` 仍是 Yes/Yes | 旧探针依赖 cron `PATH` 里的裸 `mysql`，客户端找不到就写成 `replica_status_unavailable` | 确认已走 PDO 探针与 `mysqlClientBin()`；`fpc:warm replication --assist-id=N --op=status` 的 `probe.healthy` 须与现场 IO/SQL 一致 |
| `mode=ssh` 预热已完成但传输极慢、日志出现 `falling back to HTTP lane` | 旧逻辑在 rsync 失败后回退 HTTP 两页分片 | 确认当前代码 `mode=ssh` 只返回 SSH 结果；日志应是 packaging/rsync，失败须带 rsync 原文 |
| SSH stage 报 `current=root, configured=weline` 或 `remote_user_detect_failed` | `id -un` 失败/夹带横幅后旧逻辑跳过 `su weline`，框架命令以 root 执行 | 确认探测失败关闭且非 weline 登录会 `su`；禁止把探测失败当成非 root |
| 待传数字不动、反复 packaging 后 `theme_batch_mismatch` / `version_mismatch` / `epoch_gap` | 目标站主题或静态代次已前进，旧包被 stage/activate 拒绝；巡检若继续 push 会整包重传 | 确认列表「传输原因」；巡检应先 `stale_bake_aborting` 中止旧任务，再 `stale_bake_rewarm` 并 `warm --fresh`。禁止 `--force` 激活旧包 |
| 反复 packaging 后 `source_mismatch`，列表一直失败 | 协助方设计主题/注入计划与目标站不一致；若再叠加 HTTPS status 隧道断开，身份漂移也看不见 | 禁止继续传同一包、禁止 `--force`。确认 `mode=ssh` 已把目标站 `app/design` 同步到 overlay，编译 digest 等于线上；status 隧道断开、维护 JSON 或回告没有身份字段时应 SSH 回读身份。对齐后 `--fresh`。编译 epoch 必须等于线上 epoch。商品 ID 路径 301 须跟随同站 slug |
| `package_mixed_theme_epochs` | 同一包里混了新旧主题 epoch，常见原因是烘焙命中本机 html-disk 旧页 | 记为 rejected pack：停传并 `--fresh`。确认渲染头 `X-Fpc-Warm-Render` 已绕过 FPC；全包同一 epoch 再传。`--fresh` 已在跑时巡检应报 `rejected_pack_rewarming`，禁止再中止恢复进程。禁止 `--force` 激活混代包，禁止同一包循环重传 |
| 烤包 HTML 含协助方本机 StaticBuildId 或 `/view/statics/` 源码路径 | overlay 丢掉了目标站 `static_flat_urls`，或渲染没用目标站 `theme_build_id` | 确认 `var/fpc-warm/<site>.env.php` 含静态契约；缺契约按 stale 处理并 `--fresh`。禁止传输这批页 |
| 烤包 `generationUid` 只剩部署构建号，线上同页带主题对和 `tu-` 批次 | warm clone 的 env-scope 没有目标站 `publish_state.json` / 主题指针 | 确认 SSH 能读到对方 `var/deploy/publish_state.json` 与 `var/theme-update/current.json`；缺文件必须失败，禁止传输这批页 |
| 目标站世代已变但旧 warm/push 仍在跑 | 进行中任务没看 `action=status` 现场身份，或中止被标成 `stopped` | 确认 `identityShouldStop` 与 `*.identity-abort`；巡检不得因 `warm_running` 放过旧世代任务 |
| 预热中途长时间零进展、进程卡在同步地址 HTTPS | 身份轮询的 status 超时后又去打 60s register，或本机 TLS 隧道假活 | 确认隧道 HTTPS 在数秒内返回；status 失败应直接结束本轮核对，不得再 handshake |
| ssh 能连通端口但卡在 banner exchange | sshd 侧连接饱和或机器过载（未验证单一根因） | 停止重试、等几分钟再试；站点 HTTPS 根仍 200 不代表 SSH 可用，两者独立 |

逃生通道（同机可用）：`fpc:warm stage --dir=<包>` → `fpc:warm activate`；`fpc:warm rollback`；`fpc:warm list`。

## 验收

- [ ] 汇报里写明目标站（被协助方）与协助方分别是谁
- [ ] 授权在目标站后台生成；token 未落盘、未打印、未进日志
- [ ] `warm` 与 `push` 使用同一个 assist-id
- [ ] 至少一个页面 visitor `x-weline-fpc: HIT`
- [ ] `fpc:warm verify` 通过（pierce 路径 `generation_uid` 与 `activate-proof` 一致）
