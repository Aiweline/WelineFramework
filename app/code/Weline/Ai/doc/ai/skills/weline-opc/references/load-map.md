# 按需加载地图（lazy-load orchestrator · 借鉴 barkain）

> **问题**：SKILL.md 全量注入约 30K 字符，但一次任务通常只用 1-2 个工作流——
> 其余全是噪声 token（每会话浪费 5-7K）。
> **规则**：宿主读完 SKILL.md 后，按下表**只加载当前场景命中的文件**；
> 未命中的一律不读。「全读一遍再开工」视为违反本规则。

## 触发 → 最小必读集

| 场景/触发词 | 必读（按序） | 禁止读（除非后续命中） |
|---|---|---|
| 任何开工 | **methodology.md**（最高优先级·第一读）· shared-context.md · decisions.md · （涉站时）站点画像+money-model.yaml | workflows/*.yaml 全部 |
| 运营 X 站 / 冷启动 | methodology.md §1+§3 · playbooks/site-operations.md · state/orchestration.md §1 · 对应 money-models/*.md | social 98 子能力正文 |
| 写博客/文案 | capabilities/content/<对应>/SKILL.md · **proof-kb.md**（强制拉事实卡）· **social-demand-mining.md §3-4**（素材取证+布局饱和合同） | seo doctor 系列 |
| 社媒发布/排期 | workflows/site-daily-social.yaml · ego-browser-hard-rules.md | seo/* |
| 挖词/SEO 审计 | state/orchestration.md §1 · capabilities/seo/<对应>/SKILL.md | content/* |
| SEO 机器取证（脚本层） | capabilities/seo/_vendor/claude-seo/scripts/ 对应脚本 `--help`（page_checks/transport_check/sitemap_discovery/content_quality/drift_*） | 一次读全部脚本 |
| 结构化数据/富结果 | capabilities/seo/schema-doctor/SKILL.md · references/deprecated-types-2024-2026.md | 其余 |
| SEO 回归/上线对比 | capabilities/seo/drift-watcher/SKILL.md · references/comparison-rules.md | 其余 |
| 排产/文章布局/brief | capabilities/seo/content-planner/SKILL.md · references/page-type-templates.md · keyword-miner/references/output-contract.md | 其余 |
| agent 可读性/llms.txt/WebMCP | capabilities/seo/agentic-doctor/SKILL.md | 上游 seo-agentic/references 全量 |
| 社媒需求词/词库对比/gap 选题 | **social-demand-mining.md**（三合一合同全文）· sop-four-phase.md §3 · capabilities/seo/keyword-miner/SKILL.md §0.5 | 其余 |
| 竞品/调研/市场分析 | **deep-research.md**（数据驱动标准·先读）· capabilities/research/<对应>/SKILL.md · evidence-real-web.md | 其余 |
| 1688 找品/导入/同款/比价 | **1688-official-sourcing.md**（硬约束+反模式·先读）· capabilities/product/1688-official/SKILL.md · workflows/1688-product-import.yaml 对应节点 · `~/.agents/skills/1688-product-find/references/capabilities/<命令>.md`（命令执行前置·官方要求） | 其余 workflows |
| 定价/变现/决策 | decision-money.md · capabilities/decision/<对应>/SKILL.md · **红队触发时 + red-team/SKILL.md** | seo/* |
| 跑通/正式/干活 | workflows/project-run-through.yaml · ticket-contract.md · owner-operate-ship-accept.md | 其余 workflows |
| 周运/复盘 | workflows/weekly-ops.yaml · report-money-front.md · metrics/aarrr | site-daily-ops.yaml |
| 交接工程 | workflows/obc-eng-handoff.yaml · capabilities/obc-project-manager/SKILL.md | 运营类 |
| 审批中断恢复 | state/orchestration.md §6 · 对应 snapshot.yaml | 全部重新侦察 |
| 能力/工具挂了 | skills-compatibility.json · SKILL.md §能力预检 | 其余 |

## 默认只读三份（开工三读之外不加码）

开工三读（shared-context / decisions / 站点画像）+ 场景命中集，**总量控制**：
- 常规任务注入文件数 ≤ 6 份（不含 capability 自身 SKILL.md）；
- 超过 8 份说明路由判断太宽，回去重判场景。

## skill 原子能力 vs command 编排链（显式分层 · 借鉴 pm-skills）

**两层不要混**：

| 层 | 是什么 | 例子 | 怎么调 |
|---|---|---|---|
| **skill（原子能力）** | 单一职责、可独立验收的最小能力单元，登记在 skill-catalog.yaml | seo/keyword-miner · content/blog-writer · decision/red-team | 由编排层派单给子智能体执行；也可被用户直接点名 |
| **command/chain（编排链）** | 多个原子能力的命名串行/并行组合，定义在 orchestration.md §10 与 workflows/*.yaml | ship-a-post · win-buyers-leaving-competitor · project-run-through | 用户一句话触发整条链；链内每步仍走原子能力派单 |

纪律：
1. 原子能力**内部不得**再编排其他原子能力（套娃 = 架构腐化）——需要组合就上升为 chain 登记。
2. chain 的每步产出必须落盘（中间产物可审计），禁止「链内黑盒传递」。
3. 新增能力时先判：是原子（进 catalog + role-tree）还是编排（进 orchestration.md §10 chain 表）？
   判不清默认原子——编排可以随时后加，拆糊了的原子很难拆回来。
4. workflows/*.yaml 是**机器可跑**的编排定义；orchestration.md §10 chain 表是**人读菜谱**——
   两者必须同步，新增 chain 两边都要登记。
