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

1. **授权记录永远在目标站后台生成，不在协助方本机生成**。token 只显示一次，轮换即旧 token 失效。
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
- 后台不可达但目标机 SSH 可用时，授权可在目标机用同一服务生成（等价于后台按钮，token 只打印一次，拿到即登记、勿留 shell 历史）：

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

### 4. 渲染

```bash
php bin/w fpc:warm warm --assist-id=N --limit=3    # 先试点，确认 ~1–3s/页
```

本机代码必须是目标站部署 commit 的一致 checkout；否则生成的 HTML 与线上不一致（manifest 的身份断言来自目标站回告，不会替你发现代码差异）。

主题编译是内置步骤（不需要手跑）：①协助方 `warm` 渲染前先对本机该站主题执行 `ThemeSiteCompileService`（与 `theme:update -t <主题>` 同一收敛，`--force` 也照跑）；②被协助方在 stage 新世代前同样编译一次并安装随包的内容寻址包；③push 完成（`activate`/`activateDeploy` promote 世代成功）后，被协助方**先编译线上该站主题，成功后才按 URL 清理 CDN**（`activate_theme_compile_failed:*` 失败关闭、不清 CDN）。渲染引用的内容寻址包（`theme-head/`、`widget-assets/` 的 `{hex}.css|js`）随包携带，被协助方只补缺并独立扫描 HTML 校验——这些包名含渲染机主题代次，不随包就必然 404（样式错乱）；先清 CDN 后编主题则会让边缘回源拉到引用未就位静态包的页面。

### 5. 回传并激活

```bash
php bin/w fpc:warm push --assist-id=N
```

只有渲染完成标记存在才会传输（缺 `var/fpc-warm/<site>.render-complete` 时返回 `render_incomplete`）。传输成功即导入暂存世代 → 版本断言 → 原子切换；协助期间目标站线上预热池暂停，激活或中断后恢复。

### 6. 验收（目标站回环 + 穿章）

```bash
curl -k -H 'Host: <目标域名>' -I https://127.0.0.1/<已预热页面>
# 期望：x-weline-fpc: HIT / x-fpc-edge: nginx
```

公网探活与穿章规则见技能 `production-http-probe`；禁止从 Agent 本机 curl 公网生产 FQDN。

## 判定与排障

| 现象 | 含义 | 处置 |
|---|---|---|
| `render_incomplete` | 渲染未完成，缺完成标记 | 续跑 `warm`，不是传输坏 |
| `local_theme_compile_failed:*` / stage `theme_compile_failed:*` | 本机 / 目标站该站主题编译未通过（`verify_failed*`、`backoff`、`setup_upgrade_running`、`coalesced`） | 按原因修主题（`theme:update status -t <主题>`），禁止绕过 |
| `activate_theme_compile_failed:*` | push promote 已完成，但线上主题编译/校验未通过，已阻止 CDN 清理 | 修好主题编译后重跑 push（无待传页时在线上手动 `theme:update auto` 或 `fpc:warm purge` 前确保主题可用） |
| `static_dependency_missing_locally:*` | 本机渲染引用的内容寻址包不在本机 `pub/static` | 本机主题产物坏，先修本机再重烤 |
| `static_dependencies_missing:N:*` / `static_dependency_conflict:*` | 目标站拒绝导入：页面引用的包不在且未随包 / 同名不同字节 | 用同一 commit 重烤重推；禁止手拷 CSS 绕门禁 |
| 502/503 | 目标站不可用（worker 停 / OOM） | 先修站点，再谈预热 |
| `403 x-wls-deny-reason: shared_ban` | 协助方出口 IP 被封 | 停请求约 600s，或走回环/穿章 |
| 后台前缀全 404 | 区域路由或后台入口未生效 | 查 `router.area_routes.backend.prefix` 与 `generated/routers/backend_pc.php`，`setup:upgrade --route` + `server:reload` |
| 激活 `version_mismatch:*` | 本地渲染代码与目标站不一致 | 换到目标站 commit；仅临时窗口可用 force |
| `db unreachable (...attempt N)` 反复重试 | 渲染库连不上/太慢（典型：对着隧道直连线上库） | 停止任务，按第 3 步换本地副本 |
| ssh 能连通端口但卡在 banner exchange | sshd 侧连接饱和或机器过载（未验证单一根因） | 停止重试、等几分钟再试；站点 HTTPS 根仍 200 不代表 SSH 可用，两者独立 |

逃生通道（同机可用）：`fpc:warm stage --dir=<包>` → `fpc:warm activate`；`fpc:warm rollback`；`fpc:warm list`。

## 验收

- [ ] 汇报里写明目标站（被协助方）与协助方分别是谁
- [ ] 授权在目标站后台生成；token 未落盘、未打印、未进日志
- [ ] `warm` 与 `push` 使用同一个 assist-id
- [ ] 至少一个页面实测 `x-weline-fpc: HIT`
