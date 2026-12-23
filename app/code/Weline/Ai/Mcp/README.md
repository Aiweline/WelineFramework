# Weline Project Intelligence MCP

这是 `Weline_Ai` 内置、依赖无关的本地项目智能 MCP。它以 PHP 8.2+ 和 SQLite 运行，通过 STDIO 服务 Codex、Cursor 及其他 AI 客户端；不依赖 WLS、Weline DI、业务数据库或网络服务。

## 定位（2026-09-14）

MCP 提供技能索引、代码地图与**领域硬规则下发**：

- 技能文档索引（`resolve_skill` / `get_skill`）
- 代码地图与项目知识检索（`resolve_task_context` / `search_project_knowledge` / `get_indexed_document`）
- 领域硬规则下发（`prepare_project.agent_guidance.hard_constraints`）
- 冷启动 alwaysApply 门禁（ensure → `.cursor/rules/weline-mcp-coldstart.mdc`）

**编码与改文件使用宿主原生编辑工具**（MCP 无写仓工具）。  
**工程任务在 MCP 已挂载/可挂载时必须** `prepare_project` 并遵守 `hard_constraints`；挂不上则宿主 Read `AI硬规则索引.md`。

## 唯一知识模型

- 长期知识只来自 `app/code/Weline/Ai/doc/`、`app/code/Weline/Framework/doc/` 与 `app/code/*/*/doc/`。
- 每个知识单元必须包含 `doc/README.md`、`doc/需求.md`、`doc/开发日志.md`；专题文档按需增加。
- 派生文件清单、全文内容、符号、关系和 Hash 只存于项目隔离的 SQLite。

## 工程会话流程

1. 运行 `ensure-project-guidance.php`（挂载 MCP + 写出冷启动 `.mdc`）。
2. **必须**以仓库根目录和 `client_session_id` 调用 `prepare_project`，刷新索引与 `hard_constraints` 并遵守。
3. 按需调用 `resolve_task_context` / `search_project_knowledge` / `get_skill` 取文档与技能。
4. **写码**：宿主原生编辑；遵守 `hard_constraints`（Theme / Taglib / Payment / e2e 等）。

## 入口与工具

```bash
php bin/learningctl doctor
php bin/learning-mcp
php tests/run.php --quick
```

常用检索工具（索引面 9 个）：

- `prepare_project` / `repair_project_docs` / `project_index_status`
- `resolve_task_context`
- `search_project_knowledge` / `get_indexed_document`
- `resolve_skill` / `get_skill`
- `health`

详细契约见 [PROJECT-INTELLIGENCE.md](docs/PROJECT-INTELLIGENCE.md)，部署与维护见 [OPERATIONS.md](docs/OPERATIONS.md)，安全边界见 [SECURITY.md](docs/SECURITY.md)。

## weline-plugin 宿主层

`weline-mcp` 继续作为零依赖的 MCP 协议核心；`weline-plugin` 是它之上的宿主适配与安装门面：

```bash
php bin/weline-plugin host:list                 # 适配器与能力矩阵
php bin/weline-plugin host:detect               # 探测当前宿主
php bin/weline-plugin host:plan --host=cursor   # 默认 dry-run
php bin/weline-plugin host:install --host=cursor --yes
php bin/weline-plugin host:status
php bin/weline-plugin host:uninstall --host=cursor --yes
php bin/weline-plugin host:rollback --host=cursor
php bin/weline-plugin plugin:data:migrate        # ~/.learning-mcp -> ~/.weline-plugin/data
php bin/weline-plugin settings:show
php bin/weline-plugin settings:import --from=settings.yaml
php bin/weline-plugin audit:tail
php bin/weline-plugin compliance:import --from=compliance/rulesets
php bin/weline-plugin compliance:scan --input=compliance/fixtures/products.json
php bin/weline-plugin compliance:findings --severity=critical
php bin/weline-plugin compliance:waive --finding=<id> --reason=... --owner=...
```

- 已内置适配器：Cursor、Claude Code、VS Code/Copilot、Codex CLI、DSH、Generic MCP。
- 所有写操作默认 dry-run；`--yes` 才落盘，写前备份并登记 manifest，可 `host:rollback`。
- 管理台：Weline 后台 `ai/backend/plugin`（项目 / 规则 / MCP 与宿主 / 更新 / 合规 / 审计）。
- 合规规则包是数据（`compliance/rulesets/*.json`），检查器是代码；新增法规优先加规则包。
- 架构、宿主矩阵与取舍记录在仓内 `dev/agent-work/weline-plugin/`。

## 维护关系

`app/code/Weline/Ai/Mcp` 是唯一代码源。子目录继续使用 Apache-2.0 许可。
