# weline-opc 路由细节

权威去重：`skill-catalog.yaml`（含 path 指向 capabilities/tools；tombstone 记录已并入的旧技能名）。
自动编排：`state/orchestration.md`（读台账状态自动决定下一步）。

## 意图 → 工作流 / 能力链

| 用户说法 | 去向 |
|----------|------|
| **新建流程 / 流程模板 / 继承模板 / 流程接入 / 给这站·这组织配流程 / 推荐用哪套流程 / 复制流程改成自己的** | **`R_flow_architect` → `capabilities/flow-template`**（三级继承 system→org→project；三入口：推荐继承/手动选/从零；`scripts/flow_template.rb list/show/recommend/validate/instantiate`；模板库 `references/flow-templates/`）|
| 不知道做什么 / 赚钱路子 | `domain-explore` → R_domain_explore（`internet-money-domain-explore` 真上网） |
| **跑通 / 正式 / 干活 / 不要只汇报 / 去工作** | **`project-run-through` · formal**（可复用≤72h 决策） |
| 接管 / 运转网站（未说跑通） | `site-operate` → 探活 → product-analysis 或 weekly-ops |
| **运营某个站点 / 运营 <站> / 自动运营 / 每日运营** | **`site-daily-ops` +（社媒已授权）`site-daily-social`**；首建走 `capabilities/opc-site-autopilot`；每日由 OPC 调度、真子智能体执行 |
| 产品分析 / 卖什么 | `product-analysis`（含 dataflow） |
| 决策 / 变现 | R1→R2→R_decision（`pricing` 唯一定价主技能） |
| OBC经理 / 交给工程 / 双层验收 | R_obc_pm（`capabilities/obc-project-manager`）→ `obc-eng-handoff` → 工程 Team:项目经理: |
| 市场规模 | `analyst-research` → `verifying` |
| 行业周观察 / 主题简报 | `content/brief-generator`（原 topic-brief） |
| GTM / ICP | `marketing/gtm-saas` + `solo`:offer |
| 落地页 | `marketing/saas-landing-page` + `content/copywriter` |
| 站点画像 / 分析站点 | **`seo/seo-site-profiler`**（核心入口）→ `seo/seo-inventory` |
| 挖词 / 关键词研究 / 长尾词 | **`seo/seo-keyword-miner`**（词库唯一权威引擎，ex seo-geo）；长尾价值看 `keywords/evidence` 实测，不许凭经验排序 |
| 运营排产 / 文章布局 | **`seo/seo-content-planner`** 从词库产排产单；缺失/过期 → 先补 keyword-miner |
| 要真实关键词数据 | 派 R_data（`seo-keyword-miner` enrich + 浏览器 Trends/SERP/GSC）；拿不到留 null+Unknown，写 `data_coverage`，禁经验补数 |
| 技术 SEO / 抓取 / CWV | `seo/seo-technical-doctor` |
| 单页 on-page / 掉量 | `seo/seo-onpage-doctor` 或 `seo/on-page-seo-auditor` |
| 结构化数据 / JSON-LD / 富结果 | `seo/seo-schema-doctor` |
| 外链 / 站外信号 / backlink | `seo/seo-backlinks-doctor`（含原 offsite-signal-analyzer/quality-link-prospect） |
| AI Overview / GEO | `seo/seo-geo-doctor` |
| AI agent 能不能用我的站 / llms.txt / WebMCP / agentic | `seo/seo-agentic-doctor` |
| 程序化 SEO / pSEO | `seo/seo-programmatic`（optional；B2B 慎薄页） |
| SEO 验收 / 词有没有落地 | `seo/seo-verifier`（机器断言） |
| SEO 回归 / 上线前后对比 / 改了有没有坏 | `seo/seo-drift-watcher`（基线 diff） |
| SEO 复盘 / 周月报 | `seo/seo-ops-reporter` |
| SEO（FCDC / fcdcmotor.com） | 台账 playbook `~/.weline-ops/sites/fcdcmotor.com/playbook/fcdc-seo-operations`（优先于通用 seo 链） |
| 写博客 / 写文 | `content/blog-writer`（全流程）或 `content/seo-writer`（SEO 长文） |
| 写营销文案 | `content/copywriter`（原 copywriting） |
| 内容策略 / 日历 | `content/content-strategist`（原 content-strategy） |
| 中文去 AI 味 | `content/zh-polish` |
| 微信公众号 | `content/wechat-ai-publisher` |
| 社媒文案/日历/排期/改写 | **`social` 领域**（content-calendar/scheduling-and-queue/cross-platform-repurposing/hook-writer 等 101 子能力） |
| **舆情 / 舆情监控 / 口碑 / 社交监听** | **`sentiment-watch` → `R_social_listen`**（social 领域 community-management/audience-research + firecrawl/reddit 采集 + `verifying` 核验；`marketing/public-relations` 只在危机口径时开） |
| 社媒账号注册/台账 | `social/media-social`；批量开号 `social/brand-social-account-ops` |
| 社媒发布 / 每天发社媒 | `site-daily-social` → `R_social_publish`（`ego-browser` 直接操作官方渠道；Postiz 已停用）；未授权只列缺失项、不发布；文案归 R7_content |
| **营销计划 / 增长计划 / 分析画像后做营销计划** | **`marketing-plan-build` → `R_growth_planner`**（`plan-orchestrator` 内核：画像+需求心理+增长词+变现 → `marketing/plan.yaml` 增长槽+钱效指标 → 周任务槽 → 缺口清单）；`playbooks/marketing-plan-operations.md` |
| **跑营销计划 / 营销周期 / 增长复盘 / 计划检查** | **`marketing-cycle` → `R_growth_planner`**（`plan-orchestrator`：定期检查钱效→keep/scale/fix/kill→派 ACTOR 真落地→台账回流→调计划）；无 plan.yaml 先走 marketing-plan-build |
| 增长点子 / A/B | `marketing/marketing-ideas` / `ab-testing`（战法/实验材料，归 plan 的槽内执行） |
| 社区获客 | `marketing/community-marketing` 或 `research/reddit`（二选一主派） |
| 冷邮 | `marketing/cold-email`（optional，默认 skip，须批准外发） |
| 留存/流失 | `marketing/churn-prevention` |
| 付费墙 | `marketing/paywalls` |
| 销售物料/漏斗 | `marketing/sales-enablement` + `marketing/revops` |
| 需求信号 | `research/reddit`；有钥再 `research/requesthunt`/`twitter`/`producthunt`；近30天舆情 `research/last30days` |
| 竞品分析 | `research/competitor-analysis` 或 `seo/seo-competitor-analysis` |
| 品牌 | `brand/domain-hunter` / `logo-creator` / `banner-creator` |
| 网站审计 / CRO | `marketing/website-audit` / `marketing/saas-landing-page` |
| 商业模式/战略/预审 | `decision/business-model` / `strategic-review` / `before-you-build` / `decision-playbook` |
| 账税客服 | `solo`:books\|tax\|support\|time |
| AARRR 台账 | `metrics/aarrr-website-metrics` |
| 归档 | `tools/archive` + `tools/local-vault` |
| 网络抓取 | `tools/firecrawl-search`/`scrape`/`map`/`monitor`/`parse` |
| AI 生图 | `tools/nanobanana`（由 logo/banner/社媒视觉调用） |
| 改主题/路由/框架 | **Weline MCP / weline-framework**（非 OPC） |

## 展开任务单规则

1. 只展开 `status: core`；`optional` 仅当节点需要或用户点名。
2. `alias`/tombstone 不生成第二张票——按 catalog tombstone 映射到已并入的新能力。
3. `requires_key: true` 且无钥 → `blocked`，禁止造数补全。
4. simulate 全树展开时：**跳过** firecrawl-monitor、strategic-review、cold-email、churn、brand 生图——除非工作流显式需要。
5. 每张情报票遵守 `dataflow-contract.md` + `evidence-real-web.md`。
6. 派单前核对 catalog `path` 在 `capabilities/`/`tools/` 真实存在；缺 core → blocked，禁假扮。
