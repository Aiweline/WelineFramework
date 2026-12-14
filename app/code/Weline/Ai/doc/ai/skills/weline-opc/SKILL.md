---
name: weline-opc
description: >
  weline-opc 一人公司（OPC/OBC）中台·统一调度技能。一站式整合：运营（SEO/社媒/内容/调研）+ 营销（获客/定价/留存/公关）+ 商业 + 决策 + 通用工具，
  能力全部内嵌 capabilities/ 与 tools/，不再依赖散落独立技能。用两棵树调度：role-tree（角色→能力）+ workflow-trees（分析→核数→决策→执行→归档），
  并用 state/orchestration.md 台账状态机自动组织流程——读了目标就能自动拆流程、按站点台账状态决定下一步、调哪个能力。
  HARD: one_role_one_subagent via the host's real subagent tool. Modes simulate|formal. Simulate
  never posts/emails/mutates site; must emit per-node tickets. User says 跑通/干活/
  不要只汇报 → workflow project-run-through (formal), never stop at report-only.
  Framework how-to via Weline MCP (thin site knowledge). Triggers: OPC/OBC运转, 一人公司,
  运营某个站点/站点自动运营, 每天更新5篇博客, 市场分析, 竞品分析, 挖词/关键词, SEO运营, 社媒运营,
  写博客/写文案, 营销/获客/定价/变现/留存, 营销计划/增长计划/分析画像后做计划/跑营销计划/营销周期/增长复盘,
  新建流程/流程模板/继承模板/流程接入/推荐用哪套流程/复制流程改成自己的,
  不知道做什么, 产品分析, 周运营, 交给OPC,
  跑通/正式, opc-weekly/opc-operate/opc-run-through/marketing-plan-build/marketing-cycle/flow-template.
  Read references/architecture.md + role-tree.yaml + skill-catalog.yaml + state/orchestration.md + matching workflows/*.yaml.
---

# weline-opc — 一人公司总调度（能力树 × 工作流树 × 台账状态机）

> **2026-11-27 整合版**：本技能统一了原 `weline-ops`（运营4领域）、`my-opc-os`（OPC 调度内核）、`obc-project-manager`、`opc-site-autopilot` 及全部营销/商业/决策/工具类独立技能。
> 能力全部内嵌 `capabilities/`（业务）与 `tools/`（通用工具），调度权威在 `references/skill-catalog.yaml` + `role-tree.yaml`。
> **自动组织流程**：接目标后先读 `state/orchestration.md` + 站点台账状态，自动决定先做什么后做什么。
> **用户只下命令**（如「运营 X 站」「分析这个品类」），不需要理解或填写 intake 卡/五段闸门/五件套——
> 这些是 agent 内部流程纪律，由本技能强制执行，对用户不可见；agent 只对用户报结果。
>
> **技能来源与安装**：本技能及姊妹技能（weline-agent/weline-coder 等）的**基础来源**是框架
> `Weline_Ai/doc/ai/skills/`；`~/.agents/skills/` 是安装位。已安装就直接读本地，**不回源**；
> 缺失或过期才跑 `tools/skill-install/install.sh` 安装/同步。详见 `references/skill-source.md`。

## 开工三读+一读（硬）

任何 capability 启动前**必须**先读，缺即上下文腐烂：

0. `references/methodology.md` —— **需求工程方法论（最高优先级）**：赚钱模式驱动 + intake 需求分解 + 五段流转纪律（探查→研究→判决→执行→验收）。**拿到一句话禁止直接干活**——先 intake 分解、先定套路。技能只是赚钱套路流程内的具体知识，脱离套路用技能 = 在错误的战场上打胜仗。
1. `references/shared-context.md` —— 用户/客户/红线/工具栈共享基石
2. `references/decisions.md` —— 决策台账（date+reason+superseded-by）
3. 站点画像（如涉及具体站）—— `~/.weline-ops/sites/<domain>/profile/site-profile.json` + **`money-model.yaml`（该站跑的赚钱套路，没有则本run必须先选）**

读完才能开工。**没读 = AI slop**。

### playbook 层（intents → 五段执行手册）

| 场景 | 手册 |
|---|---|
| 运营 X 站 / 接管站点 | `references/playbooks/site-operations.md`（旗舰链：探查→画像→词库→判决选套路→执行→验收） |
| 赚钱套路库 | `references/playbooks/money-models/`（seo-content-ecommerce · social-seeding-conversion · 持续沉淀） |

### 按需加载（硬 · lazy-load）

开工三读之外**不要**全量阅读 references/ 与 workflows/——按 `references/load-map.md` 的
「触发→最小必读集」表只加载当前场景命中文件（常规 ≤6 份）。全读一遍再开工 = 违反规则。
load-map.md 同时定义 **skill 原子能力 vs command 编排链**的显式分层（原子禁套娃编排）。

### 跨宿主能力核对（硬 · fail-closed）

派单前核对 `references/skills-compatibility.json`：当前宿主不可用的 core 能力且无 fallback →
票直接 `blocked`，禁止隐式失败、禁止宿主假扮。fallback 生效必须在票上写 `degraded_from=<capability>`。

## 0. 能力层地图（capabilities/）

| 领域 | 路径 | 干什么 |
|---|---|---|
| SEO 运营 | `capabilities/seo/` | 画像/盘点/挖词/排产/6 doctor（technical·onpage·schema·backlinks·geo·agentic）/验收/drift/复盘（14 子能力 + `_vendor/claude-seo` 确定性脚本层）|
| 社媒运营 | `capabilities/social/` | 101 子能力（写作/日历/排期/发布/平台增长/分析/视觉）|
| 内容运营 | `capabilities/content/` | 博客/文案/SEO写作/策略/中文润色/简报/公众号（7 子能力）|
| 调研 | `capabilities/research/` | 竞品/Reddit/X/PH/需求/开域/近30天舆情（7 子能力）|
| 营销 | `capabilities/marketing/` | 获客/定价/变现/留存/公关/AB/落地页/站审计（16 子能力）|
| 品牌 | `capabilities/brand/` | logo/banner/域名（3 子能力）|
| 决策 | `capabilities/decision/` | 商业模式/战略评审/预审/决策框架/研报/红队（8 子能力）|
| 指标 | `capabilities/metrics/` | AARRR 台账 |
| 编排辅助 | `capabilities/opc-site-autopilot` `capabilities/obc-project-manager` | 站点每日自动化 + 业务 PM 交接工程 |
| 通用工具 | `tools/` | firecrawl×5 / nanobanana / archive / local-vault / verifying |

## 0.1 自动组织流程（核心 · 每次必读）

接到站点运营/营销/业务目标时，**不要凭感觉决定顺序**：
1. 用本文 §路由 判断目标属于哪个/哪些领域。
2. 读 `state/orchestration.md` 的状态机 + `~/.weline-ops/sites/<domain>/` 台账当前状态。
3. **从第一个缺口开始跑**（不缺不跑、fail-closed、禁造数）。详见 `state/orchestration.md`。

### 路由速查（用户说一句 → 去哪）

| 用户说 | 编排路径 |
|---|---|
| **新建流程 / 流程模板 / 继承模板 / 流程接入 / 推荐用哪套流程** | **`R_flow_architect` → `capabilities/flow-template`**（系统流程模板库 `references/flow-templates/`；三级继承 system→org→project；三入口：推荐继承/手动选/从零；物化 `sites/<domain>/flows/<id>.yaml`）|
| 运营 X 站 / 新站冷启动 | **先 methodology intake 分解 + 查 money-model.yaml** → `playbooks/site-operations.md` 五段链（探查画像→研究词库→判决选套路→执行→验收）；禁跳步直接写博客 |
| 挖词 / 关键词研究 | seo/keyword-miner（词库唯一权威引擎；五路词源含社媒需求词 + 零付费站内发现，见 social-demand-mining）|
| 排产 / 文章布局 / brief | seo/content-planner（词库 → 可写布局；不写正文）|
| 技术SEO/外链/GEO/结构化/agent 可读性 | seo/ 对应 doctor（technical·onpage·schema·backlinks·geo·agentic）|
| SEO 回归 / 上线前后对比 | seo/drift-watcher（拍基线 → diff）|
| 写博客 / 写文 | content/blog-writer 或 seo-writer（**前置**：素材取证 evidence-pack + 词云对比 gap 判定，见 social-demand-mining；禁裸写）|
| 写营销文案 / 落地页 | content/copywriter 或 marketing/saas-landing-page |
| 博客推社媒 | content → social/cross-platform-repurposing → hook-writer → scheduling → ego 发布 |
| 社媒日历/排期/发帖 | social/content-calendar + scheduling-and-queue → ego-browser 发布 |
| 竞品分析 | research/competitor-analysis 或 seo/seo-competitor-analysis |
| Reddit/X/PH 调研 | research/reddit / twitter / producthunt / requesthunt / last30days |
| 不知道做什么 | research/internet-money-domain-explore（真上网）→ decision 闸门 |
| 定价/变现/商业模式 | decision/business-model + marketing/pricing + monetization-strategy |
| 红队/攻击方案/找漏洞/premortem | decision/red-team（批准前打承重墙假设；与 strategic-review 互补）|
| 获客/GTM/发布 | marketing/gtm-saas / launch-strategy / cold-email / community-marketing |
| **营销计划 / 增长计划 / 分析画像后做计划** | **`marketing-plan-build` → `R_growth_planner`**（`plan-orchestrator` 内核：画像+需求心理+增长词+变现 → `marketing/plan.yaml` 增长槽+钱效指标 → 周任务槽 → 缺口清单；`playbooks/marketing-plan-operations.md`）|
| **跑营销计划 / 营销周期 / 增长复盘 / 计划检查** | **`marketing-cycle` → `R_growth_planner`**（`plan-orchestrator`：定期检查钱效→keep/scale/fix/kill→派 ACTOR 真落地→回流→调计划；无 plan.yaml 先 marketing-plan-build）|
| 留存/付费墙/公关 | marketing/churn-prevention / paywalls / public-relations |
| **长尾词效果监控 / 长尾词日报 / 长尾词效果怎么样** | **`longtail-effect-monitor`**（`references/longtail-effect-monitor.md`：注册表 `opc/seo/longtail-keywords.json` → 每日四信号 GSC曝光点击/排名/询盘/收录 → keep/scale/fix/kill 裁决；**挖词不注册 = 断链**） |
| 月度复盘 | seo/ops-reporter + social/analytics + metrics/aarrr 联合 |
| 跑通/正式/干活 | project-run-through workflow · formal（落地→上线→验收，禁只汇报）|

---


> **入口前置**：顶层路由 `weline-lane-router` 判定 `lane=opc_obc` 后再进本插件（见 `意图路由.md` / `/lane-route`）。改框架码须 `R_obc_pm` 交接工程，禁止 OPC 角色直接写 `app/code`。
>
> **口令「运营某个站点」** → 三段调用链，按序执行：
> ① **建/校验每日站点运营自动化**：加载 `capabilities/opc-site-autopilot/SKILL.md`
> （config + playbook + LaunchAgent + 运行时注册表）→ **试跑（`--preflight` + `--dry-run`）并报告**。
> **正式首轮（发布/改站/调 agent）必须用户显式确认**；用户未说明的参数（时间/模式/篇数/语种等）
> 必须先问、让用户选择或填写（见该技能 §2 A1.5），**禁止默认定死后直接正式执行**。
> ② **当日按 `workflows/site-daily-ops.yaml` 跑博客闭环**（5 痛点 → 5 博客 → GSC/GA4 → 有据优化 → 当日需求复核）；
> 每日任务与周运/产品分析互不替代。
> ③ **同一站若 `opc/daily-social/config.json#authorization.daily_social_publish=true` 且已排程**（`~/OPC/sites/daily-social-schedules.json` 有条目）
> → **同日由 OPC 调用 `site-daily-social`**（工作流 `workflows/site-daily-social.yaml` · 技能 `ego-browser` · 发布执行 `R_social_publish`，
> 用 ego 直接操作官方渠道；Postiz 通道已停用）；**未授权或预检 FAIL → 只列缺失项与申请入口、不发布**（fail-closed）。

## 插件安装

本技能为本机统一技能：`~/.agents/skills/weline-opc/`（经 symlink 暴露给宿主）。

能力全部内嵌 `capabilities/` 与 `tools/`；权威是本 `SKILL.md` + `references/`（架构/角色树/技能目录/工作流）+ `state/`（台账状态机）；改运营合同改这里，不要只改口头约定。

## 依赖预检（硬 · 缺能力怎么办）

开 `run_id`、派子智能体之前：核对 `references/skill-catalog.yaml` 里该能力的 `path` 是否真实存在于 `capabilities/` 或 `tools/`。

- 缺 core 能力 → 对应票 `status=blocked`，`blocked_by=capability_missing:<id>`，**禁止**宿主假扮该角色；决策最多 `need_more_data`
- 缺 optional → `skipped`，报告写明即可

禁止静默跳过 core 依赖。

`{opc_root}` 见下方「报告落点」（站柜 = `{local_path}/opc`；框架仓无站/跨站 = `{framework_repo}/dev/opc`）。

- 机器清单：`dependencies.json`（人读 `dependencies.yaml`）  
- **bundled**：插件内 `skills/<id>/`（含 `aarrr-website-metrics`、`internet-money-domain-explore`）  
- **global**：`~/.agents/skills/<id>/` 或 `~/.cursor/skills/<id>/`  
- **缺 core** → 对应票 `status=blocked`，`blocked_by=skill_missing:<id>`，**禁止**宿主假扮该角色；决策最多 `need_more_data`  
- **缺 optional** → `skipped`，报告写明即可  

禁止静默跳过 core 依赖。

## 能力预检（开工 30 秒 · 2026-10-28 实测）

派单前先确认本机今天到底有什么手脚，别到阶段中途才发现：

| 能力 | 2026-10-28 实测状态 | 顶替方案（禁止因此造数或停工） |
|------|--------------------|--------------------------------|
| 宿主 `web_search` | 可能无 key（`DEEPSEEK_API_KEY` 缺失直接报错） | 用 ego lite 打开 `https://www.google.com/search?q=…`，抓 `a h3` 的 title/url/snippet，证据标 `verification: serp_fact` |
| GSC | ego 内正常（需已登录 Google 身份） | `num_of_days=7|28|90`（`14` 无效，回落到 3 个月）；配方见 `fcdc-seo-operations/references/gsc-and-publish-recipes.md` |
| GA4 | 该域**偶发** `ERR_CONNECTION_CLOSED`（2026-10-28 13:22/13:31 失败，14:02 重试即通） | ①先隔几分钟**重试一次**再判 blocked；②线上站向用户**要一次**数据位置（GA4 资源名/ID、导出路径、询盘/订单导出、OpsDesk 只读入口），拿到就登记进 `config.json#data_sources` + registry notes + 站内 playbook（FCDC 已登记 account 394032501 / property 536804301）；③拿不到 → 改走**站外 web 取证**（SERP/社区/官方页）支撑当日判断，报告写 `analytics=n/a` 并提醒用户：缺分析数据只能按「开发站/未接数据」运营 |
| 每日 runner | 可能 429/执行器停用而 `exit 1` | **当日宿主接管**，步骤见 `opc-site-autopilot` §7.1；不得只报「今天失败」 |


## 目的

一人公司用 **专业运营轮转** 跑网站**项目**：OPC 选工作流 → 派角色 → 角色调技能 → 指标(AARRR) → 分析/核数 → **决策闸门** → 回交 OPC 再派执行。  
站点（如 PlayingInChina）只是项目条目；**怎么运营是 OPC 的事**。框架改法 **少写**，交给 **Weline MCP**。

权威文件（每轮必读相关子集）：

| 文件 | 用途 |
|------|------|
| `references/shared-context.md` | **开工必读 1**：用户/客户/红线/工具栈共享上下文基石（防上下文腐烂） |
| `references/decisions.md` | **开工必读 2**：决策台账，date+reason+superseded-by；开工必读 |
| `references/architecture.md` | 两棵树 + 轮转模型 |
| `references/role-tree.yaml` | **能力树**（角色→技能） |
| `references/skill-catalog.yaml` | **技能去留权威**（core/optional/alias/out）；防重复派单 |
| `references/workflows/*.yaml` | **工作流树**（含产品分析闭环、站点每日运营） |
| `references/workflows/site-daily-ops.yaml` | **站点每日自动运营**：5 痛点→5 博客→GSC/GA4→有据优化→需求复核（口令「运营某个站点」） |
| `references/workflows/site-daily-social.yaml` | 站点每日社媒发布（发布执行 R_social_publish） |
| `references/workflows/marketing-plan-build.yaml` | **营销计划制定**：画像+需求心理+增长词+变现 → `marketing/plan.yaml`（机器真身）→ 周任务槽 → 缺口清单（口令「营销计划/增长计划」） |
| `references/workflows/marketing-cycle.yaml` | **营销计划周期执行**：每周检查钱效→派 ACTOR 真落地→台账回流→调计划（口令「跑营销计划/营销周期/增长复盘」） |
| `capabilities/marketing/plan-orchestrator/SKILL.md` | **营销计划编排内核**（顶层：计划是主线，底层技能是材料；增长槽+钱效指标+定期检查+真落地+gap 找用户要） |
| `capabilities/flow-template/SKILL.md` | **系统流程模板接入**（三级继承 system→org→project；推荐/手动/从零三入口；`scripts/flow_template.rb` 引擎；物化成 `sites/<domain>/flows/<id>.yaml`） |
| `references/flow-templates/README.md` | **系统流程模板库**（内置 6 套：marketing-cycle / site-daily-ops / weekly-ops / project-run-through / product-analysis / sentiment-watch + `_base` 骨架） |
| `references/workflows/sentiment-watch.yaml` | **站点舆情监控**（R_social_listen · 只读定期）：画像对齐→站外提及→核验→主题/情绪→crisis/watch/opportunity→交接运营 |
| `capabilities/opc-site-autopilot/SKILL.md` | **站点自动运营定时任务创建器**（config/playbook/launchd；每日跑法合同） |
| `state/orchestration.md` | **状态机驱动编排**：读站点台账状态 → 自动决定下一步（自动组织流程核心） |
| `state/ledger-schema.md` | 站点台账状态 schema（~/.weline-ops/sites/<domain>/） |
| `references/automation.yaml` | 定时/事件自动调度配置 |
| `references/roles.md` / `routing.md` | 人读摘要与意图路由 |
| `references/decision-money.md` | 决策官：先验别人已赚钱模式 → 避红海 → 再拍板 |
| `references/tech-adjustment-gate.md` | **每轮必裁**是否技术调整；无 → `none` / 报告「技术调整：无」；要动码 → R_obc_pm |
| `references/ticket-contract.md` | 任务单硬合同：would_do + **artifact_preview**；decision/核数字段齐全；formal 强制 artifact_sha256 + 执行人≠验收人 |
| `references/proof-kb.md` | **proof-kb 事实库合同**：drafting 强制拉事实卡，数字/承诺只引用卡片禁现编；事实变更 route-fact 联动更新 |
| `references/deep-research.md` | **deep research 规程（数据驱动核心）**：市场调研三件套+用户心理学层(JTBD/痛点阶梯/objection)+分析链反证步+claims L1-L4 分级；没数据就调研，没有凭经验选项 |
| `references/load-map.md` | **按需加载地图**：场景→最小必读集；skill 原子 vs command 编排链显式分层 |
| `references/skills-compatibility.json` | **跨宿主能力矩阵 + fail-closed 降级表**：core 不可用即 blocked，禁隐式失败 |
| `references/sop-four-phase.md` | **四阶段强制工作流 SOP**：Plan（趋势前置校验+社媒词开采+词云对比+防内部竞争）→ Execute（素材取证前置+布局饱和高密度内容+Schema+发布+IndexNow/站长主动推送）→ Monitor&Sync（GSC/Bing/Yandex/百度站长矩阵巡检·收录异常五分类·技术修复需求单→`opc/tech/ledger.json` 闭环）→ Optimize（高曝光低CTR/4-15位词/有流量无转化三通道归因动作）。执行段合同，daily-ops 是其实例化 |
| `references/social-demand-mining.md` | **社媒需求词开采×词库云对比×素材取证 三合一合同**：Reddit/FB 群组/YouTube/Quora 开采 ≥50 真实需求词（每条五证齐全）→ 三层对比站内词库云出 gap 清单（missing 才写）→ 素材取证四类（统计数据官方源/规格/原话/竞对）无 pack 不开写 → 关键词布局饱和矩阵（簇宽覆盖非密度堆砌）。2026-12-04 用户指令固化 |
| `references/hot-topic-and-analytics-channels.md` | **热话题发现 + 分析通道矩阵（机器实测合同）**：本机哪条腿真能跑——Trends(ego)✅ / anysearch✅ / Mastodon✅ / Reddit(ego 可绕)⚠️ / GSC(ego 已登录)✅ / GA4(本站 n/a·浏览器只有 FCDC property)❌ / last30days(需 py3.12·本类目无相关性)⚠️。禁止通道幻觉与跨站数据；§User actions 固定列出 GA4 埋点等缺口。2026-12-07 真机验证固化 |
| `references/longtail-effect-monitor.md` | **长尾词效果监控合同（2026-12-08 用户裁决固化）**：选品/挖长尾不是做完就完了——注册表 `opc/seo/longtail-keywords.json`（产词不注册 = 断链）→ 每日四信号（GSC曝光点击/排名位置/询盘转化/收录状态，fail-closed 禁造数）→ 每日汇报（§Money 置顶）→ 周度 keep/scale/fix/kill 裁决并轨 marketing-cycle |
| `references/full-sales-ops-loop.md` | **网络销售运营全职责闭环合同（2026-12-07）**：六模块——①收录修复闭环(GSC抽样→技术票→R_obc_pm改码→scp上线→Google重新验证→回执) ②数据洞察(GA4/CTA布局审计) ③社媒50词/天台账(日增去重) ④热点行业词并入 ⑤用词/热点写文章 ⑥客户线索(人工外发)。含真子智能体契约(OPC只调度,禁宿主自扮)+落实到网站验收 |
| `references/report-money-front.md` | 总报告 **§Money scorecard 必须置顶**；跑完自审能否指导收钱 |
| `references/evidence-real-web.md` | **严重**：外网真搜真抓；绝对禁止造数；工具挂了 fail-closed |
| `references/dataflow-contract.md` | **严重**：数据需求→调用链→中间研报→交接包；禁止只有看板摘要 |
| `references/owner-operate-ship-accept.md` | **严重**：OPC 是老板；formal 改完须自上线+自验收；对用户只报结果 |
| `references/browser-chrome-devtools.md` | **严重**：连外部 Chrome 之前先读 `chrome-devtools-grant.json` 并复用；禁止自己直连 `9222` / `puppeteer.connect` / 再 `--autoConnect`；禁止 activate 抢焦点 |
| `references/ego-browser-hard-rules.md` | **严重**：ego 是 OPC 唯一浏览器通道。用前必读 `ego-browser skill`；账户同步 `ego-browser import --browser chrome --profile Default --no-default`（禁 `--clear-existing-profiles`、禁批量同步未授权 profile）；**禁备份/禁外部复制 profile/禁堆积 cache**；磁盘 >5G 触发 cache 清理、>10G 整 profile 评估删除 |
| `references/supervisor-5min.md` | **严重**：每条运营任务挂 5min 监督员，控员工做站点优化 |
| `references/site-optimize-evidence-gate.md` | **严重**：优化前本站→站外取证；无 gate pass 禁止改站 |
| `references/wb-op-artifacts.md` | **严重**：WB-OP 截图必须落盘 `artifacts/wb-op/<page_id>/live.webp`；intake `ensure-wbop-artifacts.sh`；核验 fail-closed |

## 模式

| mode | 行为 |
|------|------|
| **simulate**（默认，含自动化；仅当用户要模拟/演练） | 不发帖/发信/付费/改主题与业务码。沿工作流树走完整节点，为每个角色·技能写 `would_do` **并附技能形 `artifact_preview` 草稿**（见 ticket-contract；禁止空壳「将要调用」）。 |
| **formal** | 仅执行 `decision_record` 已批准项；仍禁未批外发；**必须真正改站柜/主题或交接工程**；进度写入 `formal-changes/`；**改完须自上线 + 自验收**（见 `owner-operate-ship-accept.md`）。 |

### 跑通 vs 汇报（硬）

| 用户意图 | 工作流 | 收口标准 |
|----------|--------|----------|
| 「模拟 / 演练 / 先别改站」 | weekly-ops / product-analysis · **simulate** | 任务单 + 报告即可；`executed=false` OK |
| 「给这个项目 / 跑通 / 正式 / 干活 / 不要只汇报」 | **`project-run-through` · formal** | 落地 → **上线** → **验收**；禁止只交「怎么运营」总报告；禁止停在「待你确认提交」 |

### 每任务自持到完成（硬 · 禁止纯汇报挂起）

OBC/OPC **每收到任务**：除非已 `status=closed`（自判完成+证据），否则必须一直自跑、自更新。

1. 用户选择 **组织团队**，或任何任务涉及 OPC：下发当刻 OPC **自己**挂后台 `opc-task-intake.sh` → `*.watch.json`（`run_until_done=true` · **默认 `supervise=true` · 5min**）  
2. 工作流：`workflows/task-own-until-done.yaml`（**每拍先 `OWN_SUPERVISE` 再 `OWN_STEP`**；做完进 `awaiting_obc`）  
3. 同回合 **Task 派 `R_supervisor`** 首拍；本机挂起 **KeepAlive** `com.weline.opc.task-own-loop`：约每 **5 分钟**巡检未完成票  
4. **完成裁决（R_obc_pm 决策官自转，不甩用户）**：票达 `awaiting_obc` 后，**裁决权在 `R_obc_pm`（决策官）**——R_obc_pm 按 `close_when` + 证据判 `obc_accept`（pass → `status=closed`；fail → 拒收/重跑），报告列其裁决与依据。**巡检宿主只复验证据、把裁决项递交 R_obc_pm，不得自判 `obc_accept`，也不得把日常 closed 甩回 OBC（用户）**。R_obc_pm 是运营收口的业务决策权（含每日运营完成票的日常 accept、blocked 日 A/B、长循环结案），不是橡皮图章；仅确属 OBC 级业务分歧才升级给用户（见 `ticket-contract.md`）。
5. 安全网：`com.weline.opc.task-watchdog` 每 15min（同样认 `awaiting_obc`）  
6. **站点优化**：须过 `site-optimize-evidence-gate`（本站数据 → 不足则站外取证 → `evidence_gate=pass` 才动手）  
7. 仅用户明示「先停」才可 `paused=true`  

**周运**不能替代本闭环。见 `ticket-contract.md` · `supervisor-5min.md`。

## 轮转（调度内核）

```text
OPC
  → 读 automation / 用户意图 → 选 workflow 树
       · 跑通意图 → project-run-through（formal）
       · 否则分析/周运营树
→ 展开节点：分析岗(R1/R3) → 核数(R2) → 产品选项(R4)
  → 决策岗(R_decision) 闸门
       ├ approve → 【计划桥】R_growth_planner: marketing-plan-build 产 plan.yaml（无计划不派工）
       │            → site-execute（SEO/内容/销售…）按 plan 增长槽派工
       │            和/或 R_obc_pm（要改框架/结账时 → 工程 Team:项目经理:）
       ├ need_more_data → 回到情报节点
       └ reject → 归档结束
  → 增长态持续：marketing-cycle（每周检查钱效 keep/scale/fix/kill → 派工真落地 → 回流调计划）
  → formal 须落 formal-changes/ → 按站规上线（如 git push）→ 公网/Host 验收证据
  → 写 opc_root/reports + dispatch/（对用户只报结果；缺口 §User actions 对话提示）
```

**跑通（缺则只会汇报）**：`workflows/project-run-through.yaml`。  
**产品分析** canonical 树：`workflows/product-analysis.yaml`。  
**周运营**：`workflows/weekly-ops.yaml`。  
**接管站点**：`workflows/site-operate.yaml`（跑通意图转 project-run-through）。  
**站点每日自动运营**：`workflows/site-daily-ops.yaml`（技能 `opc-site-autopilot`；每站 launchd `com.weline.opc.site-daily-ops.<slug>`）。  
**OBC→工程交接**：`workflows/obc-eng-handoff.yaml`（角色 `R_obc_pm` · 技能 `obc-project-manager` · **双层验收**）。

## 报告落点

| 场景 | `opc_root`（硬） | 示例 |
|------|------------------|------|
| **站项目**（registry `local_path`） | `{local_path}/opc/` | `websites/changanhanfu.com/opc/` |
| **框架仓级 / 无站 / 跨站**（Weline 框架仓库） | `{framework_repo}/dev/opc/` | `…/框架/dev/opc/` |
| 本机镜像（可选） | `~/OPC/runs/…` | 不替代仓内 SoT |

```
# 站项目
{local_path}/opc/reports/…
{local_path}/opc/dispatch/<run_id>/…

# 框架仓（禁止写到仓库根 opc/）
{framework_repo}/dev/opc/reports/…
{framework_repo}/dev/opc/dispatch/<run_id>/…
```

**禁止**：在框架仓库根创建 `opc/`（如 `框架/opc/`）。临时运营产物归 `dev/`（与 `dev/session`、`dev/team`、`dev/tmp` 同属开发工作区）。站柜 SoT 仍在 `{local_path}/opc/`，**不要**把站任务误写到框架仓 `dev/opc/`（除非任务明确是跨站/框架级调度）。

总报告必须遵守：
- `report-money-front.md`：§Money + **§Tech adjustment** + **§Metrics(AARRR)**  
- `tech-adjustment-gate.md`：决策官必裁是否技术调整；**无则写「技术调整：无」**  
- `dataflow-contract.md`：§Dataflow（需求→调用链→研报→交接）  

写完自审：①能指导赚钱？②技术调整是否明示无/怎么改？③指标是否诚实？④能否复现调用链？任一否 → 同回合改。

## 硬规则

0. **一角色一真实子智能体（严重 · `one_role_one_subagent`）**  
   - 宿主 Agent = **仅 OPC 调度**：选 workflow、开 `run_id` 目录、写任务单壳、派角色、收产物、拼总报告。  
   - 每个工作流节点上的 **分析/核数/产品/决策/执行角色** 必须用宿主**本环境真实存在的子智能体工具**派独立会话干活（可并行的并行）。工具按环境选：Cursor=`Task`；DSH=`subagent`/`spawn_teammate`；细则见 `references/architecture.md` §派单工具按宿主环境定。  
   - **判真三要件**（缺一 = 假扮，本轮作废）：①派单工具返回独立会话/agent id（非宿主自身）；②该 id 可独立回查到本角色首轮任务书；③角色产物落盘 run 目录可追溯。  
   - **禁止**宿主换「R1/R2/R_decision」口吻自己写研报/核数/审议当「角色已工作」；禁止把宿主自身输出改个角色名记进 trace；禁止 `subagent_id` 填宿主会话 id 或编造 uuid。  
   - 报告 `02_invocation_trace.json` 必须含每个角色的 **`subagent_id`**；无 id → 本轮作废，须重派。OPC 调度员自身节点（load_context/拼报告/写 trace）记 `null(dispatcher)`。  
   - 宿主**无任何子智能体工具** → 不开跑多角色工作流：写 `status.executor=degraded` + `blocked_reason=no_subagent_tool`，只做单角色能完成的事并如实告知用户。  
   - simulate 也不豁免：simulate=子智能体只读/写 dispatch 草稿且不改站，**不是**宿主假扮。  
1. 调度必须 **走树**，禁止只跑自己临时想到的几步。  
2. simulate 必须 **展开任务单**（`automation.policy.expand_full_role_tree_on_simulate`），且每张遵守 `ticket-contract.md`（含 artifact_preview）。  
3. formal 执行前必须有 **decision_gate** 产出（除非用户显式跳过并书面承担）；decision_record 字段齐全见 `decision-money.md`。  
4. `PA_VERIFY` 必须落盘 `peer_models_verified.json` + `unverified_list.json`。  
5. **禁止造数**（见 `evidence-real-web.md`）：市场/热度/收入/价带须真搜或明确 unverified/blocked；禁止用记忆冒充本轮网页。  
6. 用户「不知道做什么」→ 先派 `R_domain_explore` + `internet-money-domain-explore`（真上网），再进决策/产品分析。  
7. 外发默认永不自动；**站内博客发布**按 `config.authorization.daily_blog_publish`（用户 2026-10-23 授权，见 `opc-site-autopilot`）；**站级社媒定时发布**仅在 `opc/daily-social/config.json#authorization.daily_social_publish=true` 且该站发布适配器预检通过时由 `R_social_publish` 执行（工作流 `site-daily-social`；汉服自 2026-10-24 由 `com.weline.opc.hanfu-daily-social` 承担）；其余外部社媒/邮件/付费广告/账号注册仍永不自动。  
8. 站柜知识 thin：registry 记 `local_path` + 约束（如 theme-only）；怎么改 Weline 问 MCP。  
9. **跑通意图（严重 · `project_run_through_not_report_only`）**  
   - 用户把站当项目交给 OPC，并说跑通 / 正式 / 干活 / 不要只汇报 / 去工作 → **必须** `workflow=project-run-through` 且 `mode=formal`。  
   - 有 ≤72h 的 `approve` / `approve_with_conditions` → 晋升 formal `decision_record` 后立刻执行；无则先短跑决策再执行。  
   - **禁止**再开一轮纯 simulate 总报告后收口（那是「缺流程」的失败模式）。  
   - formal 零落地且写不出 blocker → 本轮作废，须重派执行 / R_obc_pm。  
   - 结账/`app/code` 改动走 R_obc_pm，不假装 OPC 已改框架。
10. **老板自持上线+验收（严重 · `owner_operate_ship_and_accept`）**  
   - OPC 是项目老板：formal 已批主题/站柜/内容改动 → **自己 commit（scoped）+ 按站规部署上线 + 自己验收**；对用户只汇报结果。  
   - Motor/FCDC：`git push origin/master` = 上线；验收须证明公网可见本拍关键文案/字段，禁止只报仓内 `php -l`。  
   - **禁止**收口句：「请回复提交 / 请批准上线 / 请你点一下验收」。用户明示「先别上线/先停」才暂停。  
   - 仍禁自动：未批外发、付费广告、大额付费。细则：`owner-operate-ship-accept.md`。
11. **外部 Chrome：连接之前先找复用（严重 · `opc_chrome_devtools_no_focus`）**  
   - 任何打开、点击、填写之前，先读 `~/.cursor/chrome-devtools-grant.json`。`owner_pid` 还在且 `socket` 还在 → 只调用已挂的 MCP `user-chrome-devtools`。  
   - **禁止** `puppeteer.connect`、直连 `ws_endpoint` / `127.0.0.1:9222`、再跑 `chrome-devtools-mcp --autoConnect`、再开新的 `--wsEndpoint`。记录失效时也禁止自己连，只走 MCP 启动器。  
   - MCP 失败不要改走 CDP 脚本。那会再弹出「要允许远程调试吗」。  
   - **禁止** AppleScript / `osascript` `activate` 抢用户焦点；`select_page` 必须 `bringToFront=false`。  
   - 身份门禁不变（如 FCDC 须 `zhentianzhidi@gmail.com`）。细则：`browser-chrome-devtools.md`；规则：`rules/opc-chrome-devtools-no-focus.mdc`（alwaysApply，改完即被宿主读取）。
12. **阶段自愈 · 只交结果（严重 · `opc_result_only_self_heal`）**  
   - 阶段问题自己处理；对用户默认只报最终结果。细则：`result-only-self-heal.md`；规则：`rules/opc-result-only-self-heal.mdc`。
13. **每任务 5min 监督 + 证据优化（严重 · `opc_supervise_5min_evidence`）**  
   - 用户每发运营/站点优化任务 → 挂 `supervise=true`（5min）+ Task 派 `R_supervisor`。  
   - 优化动作必须有数据依据：**本站优先，没有就站外找**；无 `evidence_gate.pass` 禁止改站。  
   - 细则：`supervisor-5min.md` · `site-optimize-evidence-gate.md`；规则：`rules/opc-supervise-5min-evidence.mdc`。
14. **执行器不可用 = 当日接管（严重 · `opc_runner_takeover_same_day`）**
   - 定时 runner 因 429/401/执行器路径停用而失败时，宿主**当日**接管该 run（`opc-site-autopilot` §7.1），产物仍落当日 `dispatch/<run_id>/`。
   - 接管前先读现场（runner 日志 + `status.json`），确认是执行器失败而不是内容逻辑失败；`status.json` 写 `takeover{at,reason,evidence}`，`runner_active=false`。
   - 改站动作先做「这个值由哪一层渲染」判定（`opc-site-autopilot` §5 规则 13）：来源是主题/代码 → `R_obc_pm`；实测不生效的迁移必须删掉并单独提交回滚，不得留假「已修」。

## 自动化

- 配置：`references/automation.yaml`  
- 本机定时：`~/OPC/scripts/weekly-ops.sh` + LaunchAgent（应对齐 `weekly-ops` workflow + simulate）  
- **站点每日自动运营**：`~/OPC/scripts/site-daily-ops.sh` + LaunchAgent `com.weline.opc.site-daily-ops.<slug>`；
  每站由 `config.json` 驱动（`opc-site-autopilot` 建），排程注册表 `~/OPC/sites/daily-ops-schedules.json`；
  默认 09:00 formal，但 formal 只授权站内内容发布 + gate pass 的内容级优化。  
- 改自动正式模式前必须改配置且用户知情。

### 执行体定位（2026-11-02 实测 · 别再把定时器当自动运营）

- **定时器只出票，不执行**：`site-daily-ops.sh` / `hanfu-daily-social.sh` / `task-own-loop.sh` / `task-watchdog.sh`
  都只调 `lib/native-exec.sh` 的 `opc_emit_ticket`（落 `~/OPC/inbox/*.md` + 播报），不派发任何模型。
- **本机没有可被 launchd 拉起的 headless 入口**：`dsh` 不在 PATH，
  `/Applications/DeepSeek Harness.app/Contents/Resources/app.asar` 是文件不是可执行入口。
  因此「无人值守自动跑完整闭环」当前**不成立**；执行者是宿主原生会话，等于人工/会话触发。
- **票据回收与限流**：`opc-inbox-gc.sh`（watchdog 出票后自动调；短周期票 7 天、站点票 30 天、
  inbox 总量兜底 2000 且站点票豁免兜底）；own-loop 同 watch 出票去重窗口 `OPC_OWN_TICKET_DEDUPE_SECONDS`（默认 3600s）、
  停滞 24h（`OPC_OWN_STALE_HOURS`）转 `paused` 并只出一张升级票、整轮票据预算 `OPC_OWN_TICKET_BUDGET=8`。
- **只读自动化（不需要 agent）**：`com.weline.opc.daily-watch` 每天 09:45 / 17:00 跑
  `opc-daily-watch.sh` → 站点探活 + 收录面（`opc/evidence/readonly-probe/<date>.json`）
  + 待接票据日报（`~/OPC/outbox/pending-<stamp>.md`）+ 一条系统通知。
- **舆情监控（定期 · 只读 · 已脚本化）**：`com.weline.opc.sentiment-watch` 每周一 11:00 跑 `sentiment-watch.sh`
  → 先跑 `opc-sentiment-collect.sh` 确定性预采集（Bing 网页 / HN Algolia / Mastodon 标签；Reddit·Bluesky·DDG 实测被拒记 `blocked[]`），
  落 `{run_dir}/artifacts/mentions-raw.json` 并写 `status.items_raw`
  → 再为每站出一张 `sentiment-<slug>-<date>-*.md` 票据（同日同站只出一次，`--force` 才覆盖）
  → 宿主会话按 `sentiment-watch` 工作流只做核验/打分/主题（不重复从零抓）
  → 产物 `{local_path}/opc/sentiment/<date>/{items,analysis,alerts}.json` + 报告 + `handoff.md`，
  供 `site-daily-ops` P1（第 4 路来源 D）与 `weekly-ops` 引用；crisis 只出 alert + 通知，不自动动作。
- **统一入口（少记命令）**：`~/OPC/scripts/opc-flow.sh status|tickets|daily <slug>|social <slug>|sentiment <slug>|collect <slug>`
  —— 只做路由，不复制业务逻辑；所有任务仍是「出票给宿主会话」，不等于已执行。
- **浏览器只有一条通道：ego lite（2026-11-02 用户指定）**。社媒发布、渠道核验、发布能力预检一律
  `ego_doctor` → `ego_recall` → `ego_run` → 收口 `completeTaskSpace(name, { keep: false })`
  （CLI：`task.finish({ keep: [] })`）；同目标单 taskSpace、同站复用页、禁 puppeteer/Playwright/headless、
  禁抢焦点、禁读 Cookie。探针实现 `lib/ego_probe.py`（返回 `PAGES=<n>`）。
  **Postiz 通道已停用**（用户原话「Postiz 不需要，改成 ego 直接操作」）：`local-social-ops` 在 catalog 标 `out`，不派单、不建实例。
- **登录态持久化（2026-11-02 用户需求）**：ego 每个 profile 的 Cookies/Local Storage/Login Data 就存在本机
  `~/Library/Application Support/Citro Labs/ego lite/Profile <n>/`，**登录一次下次仍在**——前提是三条：
  ① 固定用同一个 profile（`~/OPC/config/ego-profile.json`，用 `opc-browser-profile.sh pin "<Profile 18|名字>"` 落盘；
     探针/脚本按它创建空间，`profileId` 只对**新建**空间生效）；② 任何人不得清 Cookie / 站点数据
     （见 ego 技能 `references/clearing-state.md`，有些清除会打到整个 profile）；③ 换机/重装前有备份。
  备份/恢复/体检：`~/OPC/scripts/opc-browser-profile.sh status|pin|backup|verify|restore`
  （备份排除缓存，默认只留 1 份，存 `~/OPC/secrets/browser-profiles/`，600 权限；恢复要求 ego 已退出）。
  禁止：把 profile 备份提交进仓库、把 Cookie 值抄进日志/报告、用新 profile 覆盖旧 profile 来"修登录"。
- **要给"真自动"必须补**：① headless agent 入口（出票即执行）；② 生图凭证
  （`~/OPC/secrets/gemini-api-key`，脚本已自动载入）或明确只做图文；③ 每轮 `obc_accept` 自动裁决。
