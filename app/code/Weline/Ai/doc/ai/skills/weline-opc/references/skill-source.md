# 技能安装模型（skill source → install → local use）

> **一句话**：框架 `Weline_Ai/doc/ai/skills/` 是技能**基础来源**（随框架仓版本走、MCP 可索引）；
> 宿主 `~/.agents/skills/` 是**安装位**。agent 只需**指引安装一次**，装完直接用本地副本，
> **不再回源找**。升级/新装才重跑安装。

## 两个位置的职责

| 位置 | 是什么 | 谁读 |
|---|---|---|
| `<framework>/app/code/Weline/Ai/doc/ai/skills/<skill>/` | **源**：技能权威副本，随框架 git 版本化，MCP `DocSkillCatalog`/`resolve_skill` 可索引 | 框架/MCP（索引层） |
| `~/.agents/skills/<skill>/` | **安装位**：宿主 agent 实际加载的技能目录 | Claude Code / 各宿主 agent（运行层） |

当前已知技能：`weline-opc`（一人公司中台）、`weline-agent`（多智能体台账协议）、
`weline-coder`（工程纪律）、`code-review`、`hc-sl-rule-lifecycle`、`production-http-probe`、`ui-driven-dev`。

## 安装/升级（唯一入口）

```bash
# 全量安装或同步所有源技能 → ~/.agents/skills/
~/.agents/skills/weline-opc/tools/skill-install/install.sh

# 只装/升级某一个
~/.agents/skills/weline-opc/tools/skill-install/install.sh weline-opc

# 只检查漂移（不写文件；exit 1 = 有差异）——agent 开工前可跑
~/.agents/skills/weline-opc/tools/skill-install/install.sh --check

# 卸载本地副本（源不动）
~/.agents/skills/weline-opc/tools/skill-install/install.sh --uninstall weline-opc
```

- 源路径自动探测：`WELINE_FRAMEWORK_ROOT` 环境变量 → 从 `$PWD` 向上找 `app/code/Weline/Ai` → 兜底 `~/Project/Official/框架`。
- 安装用 `rsync -a`（**不带 --delete**）：源里没有的本地独有资产（如 `examples/images/*.png`）保留，不会被误删。
- 每个安装位写 `.skill-install.json` manifest（源路径 + 框架 git rev + 安装时间）——
  agent 要判断「装的是不是最新」看这个文件 + `--check`，**不要每次任务都重读源**。

## Agent 行为纪律

1. **开工**：技能已在 `~/.agents/skills/` → 直接读本地 SKILL.md/references，**禁止**每次任务去框架仓重新拉一遍。
2. **缺失/怀旧**：本地没有该技能、或 `--check` 报 DRIFT/MISSING → 跑一次 `install.sh`，装完继续用本地。
3. **源更新后**：框架仓技能有新 commit → 重跑 `install.sh` 同步到本地，再继续。
4. **反向**：在 `~/.agents/skills/` 里改技能 = 改的是**安装位**；要沉淀回源，需把改动同步进框架 `doc/ai/skills/`（源是权威，安装位是副本）。
