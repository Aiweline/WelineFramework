# AI Agent 桌面 APP 打包计划

> 目标：把「框架 + AI 模块依赖闭包」打包成 macOS / Windows / Linux 三端桌面应用，
> 用户下载即可用，内置智能体前端；支持自更新检查与提示；打包能力内置于 AI 模块，
> 运行 `ai:app:build` 一条命令产出全部端。

## 1. 需求拆解（分析后）

| # | 需求 | 落地形态 |
|---|------|----------|
| R1 | 三端桌面 APP（mac/win/linux），UI 自适应 | 产物 = 框架运行时 + 启动器；UI 即框架自身 `/agent/frontend/chat`，天然自适应 |
| R2 | 只含框架 + AI 模块依赖 | 模块依赖闭包：从 `Weline_Agent`/`Weline_Ai` 的 `etc/module.php` `requires` 递归解析，只拷贝闭包内模块 |
| R3 | APP 启动后内部运行智能体 | 启动器脚本：更新检查 → 启动 PHP 内置服务 → 打开浏览器到 agent 聊天页 |
| R4 | 安装插件/三方模块走模块安装机制 | 桌面端保留 `ModuleManager`/`AppStore` 能力；三方模块可随包扩展或在线安装 |
| R5 | 打包能力在 AI 模块内 | `ai:app:build` CLI 命令 + `AppPackager` 服务，全部代码位于 `app/code/Weline/Ai/` |
| R6 | 前端提供下载入口 | 前端「下载桌面版」页 + `latest.json` 更新清单，位于 `pub/downloads/agent-app/` |
| R7 | APP 自更新检查 + 提示 | 启动器每次启动拉取 `latest.json`，版本更高时提示下载并自替换 |

## 2. 关键技术决策

- **运行时形态**：`php -S 127.0.0.1:<port> -t pub pub/cli-server-router.php`（框架自带 CLI router，免 Nginx/PHP-FPM，跨平台一致）。
- **数据库**：主库切 **SQLite**（`env.php` `db.master.type=sqlite`，`pdo_sqlite`）。桌面单机单用户无需 PG/MySQL；`sandbox_db` 已验证 sqlite 链路可用。
- **PHP runtime**：按平台准备 `runtime/php-<os>/` 目录（bin/php + 扩展）。构建机提供 `--php-mac/--php-win/--php-linux`；未提供时尝试 `extend/server/php` 实体文件；都不可用则产出「需自备 runtime」的骨架包并在报告中明示。
- **产物格式**：mac = `WelineAgent.app`（Info.plist + MacOS 启动脚本）打 zip；win = zip（根目录 `启动WelineAgent.bat`）；linux = tar.gz（`weline-agent.sh`）。
- **更新机制**：`latest.json`（version/files/sha256/notes）由构建命令写入 `pub/downloads/agent-app/`；启动器用 curl 拉取、字符串比较版本号，提示后下载替换。manifest URL 可 `--update-url` 覆盖。
- **模块闭包种子**：`Weline_Agent`（前端聊天 UI）+ `Weline_Ai`；`Weline_Framework` 等作为传递依赖自动进入。

## 3. 包内容结构

```
WelineAgent-<ver>-<os>/
  runtime/php-<os>/...        # PHP 运行时（按平台）
  app/code/Weline/<闭包模块>/  # 仅依赖闭包内模块
  app/etc/env.php             # 生成：sqlite + file cache + local
  app/etc/{modules,module_dependencies}.php  # 拷贝（闭包内自洽）
  bin/{w,w.bat,server,...}    # CLI 与服务脚本
  pub/                        # 站点根（含 cli-server-router.php）
  vendor/                     # composer 依赖
  generated/                  # 编译产物（factories/classmap 等）
  VERSION                     # 版本号
  weline-agent                # 启动器（.command/.bat/.sh）
```

## 4. 实施清单

1. `Service/AppPackager.php`：闭包解析、staging、env.php 生成、三端 launcher 模板、打包、manifest、sha256
2. `Console/Ai/App/Build.php`：`ai:app:build --os= --version= --out= --update-url= --php-*=`
3. `Controller/Frontend/Download.php` + `view/templates/frontend/Download/index.phtml`：下载页（三端卡片 + 版本 + 更新说明）
4. Agent 聊天页加「下载桌面版」入口链接
5. 验收：mac 端实际构建 → 解包 → 启动 → 验证 `/agent/frontend/chat` 可用；win/linux 只验证产物结构与脚本逻辑

## 5. 风险与边界

- **PHP runtime 跨平台二进制**：本机构建只能产出 mac 实体包；win/linux 需构建机预置对应 runtime 目录（计划内 `--php-*` 参数），逻辑已覆盖。
- **sqlite 全量建表**：`setup:install/upgrade` 需能在 sqlite 下建全部闭包模块表；若个别 DDL 方言不兼容，首启 init 会暴露，属验收期修复项。
- **.app 自更新**：v1 用 zip 产物 + osascript/read 提示；签名公证（notarization）不在本期。
- **三方模块安装**：桌面端沿用框架 ModuleManager/AppStore；在线安装依赖可达的更新源，离线时仅支持随包模块。
