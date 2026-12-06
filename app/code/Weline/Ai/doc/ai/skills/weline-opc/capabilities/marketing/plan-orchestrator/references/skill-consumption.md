# 底层技能怎么被 plan-orchestrator 消费（编排矩阵 · 索引层）

> OPC 的索引要说明每个底层技能**怎么被处理**：在计划里它是「输入材料 / 动作执行者 / 可选咨询」哪一类，
> 读什么、产什么、归哪个增长槽、验收看什么。本矩阵是内核派工的唯一依据。
> 原则：**技能是材料，计划是主线**。任何底层技能的调用都必须回答「服务哪个 slot 的哪个 kpi」。

## 三类消费方式

| 类 | 含义 | 内核怎么用 | 能不能反推计划 |
|---|---|---|---|
| **INPUT 输入材料** | 技能产出台账文件，内核读 | 读文件切片进 plan.yaml 的 kpi/actions | 否 |
| **ACTOR 动作执行者** | 内核派角色调技能真干活 | 落到 week 任务槽，产物落盘 + watch | 否（按 slot 派） |
| **ADVISOR 可选咨询** | 产战略叙事/选项供参考 | 灌 plan.md 叙述层或 R_decision 选项 | 否（产建议不拍板） |

## 编排矩阵（按增长槽）

### traffic 槽（让陌生人进来 · 主指标：自然点击/收录页/词库占位）

| 技能 | 类 | 读 | 产 | 说明 |
|---|---|---|---|---|
| `seo/seo-site-profiler` | INPUT | 站点 | profile/site-profile.json | 计划 BUILD 前置：画像入口 |
| `seo/keyword-miner` | INPUT+ACTOR | seeds/site-profile | keywords/keywords.json（增长词）| 核心：本周选题来源；TOP 增长词切片进 keywords-ref.json |
| `seo/content-planner` | ACTOR | keywords.json | content-plan.json | 词→文章排产 |
| `seo/inventory` | INPUT | 站点 | inventory/urls.json | 覆盖盘点 |
| `content/seo-writer` / `content/blog-writer` | ACTOR | content-plan 单条 + proof-kb | 正文草稿 | 写作；禁双派同 URL |
| `content/copywriter` | ACTOR | offer/痛点 | 文案/落地页文案 | 营销文案 |
| `seo/technical-doctor` `schema-doctor` `onpage-doctor` | ACTOR | 页面 | audit/*.json + 修复建议 | 收录/schema/CWV；改码走 R_obc_pm |
| `seo/verifier` | ACTOR | keywords+content-plan | verify/assertions | 验收：词覆盖+断言，回流 kpi.baseline |
| `seo/drift-watcher` `ops-reporter` | ACTOR | baseline | drift/周报 | 回归与复盘 |
| `research/competitor-analysis` / `seo/seo-competitor-analysis` | INPUT | SERP | 竞对 gap | 战场选择 |

### capture 槽（冷流量变资产 · 主指标：邮箱订阅/询盘数）

| 技能 | 类 | 读 | 产 | 说明 |
|---|---|---|---|---|
| `marketing/website-audit` | INPUT+ACTOR | 站 | capture-audit.json | 捕获面审计（footer/博客尾/询盘表单实测 POST）|
| `marketing/saas-landing-page` | ACTOR | offer/persona | 落地页/捕获页 | 上最小可行捕获面（mailto+UTM 先行）|
| `content/copywriter` | ACTOR | psych objection | 捕获 CTA 文案 | 转化角度来自 psych-profile |
| `marketing/sales-enablement` | ADVISOR | offer | 询盘话术/表单字段 | 询盘转化 |
| `metrics/aarrr-website-metrics` | INPUT | 埋点/GSC/GA4 | aarrr_scorecard | 捕获 kpi 口径 |

### convert 槽（资产变钱 · 主指标：询盘→订单/客单）

| 技能 | 类 | 读 | 产 | 说明 |
|---|---|---|---|---|
| `marketing/pricing` | ADVISOR | 竞对价带/成本 | 定价方案 | 拍板走 R_decision |
| `marketing/saas-landing-page` | ACTOR | persona/objection | 转化页 | CRO |
| `marketing/website-audit` | ACTOR | 站 | 转化缺陷审计 | 漏斗断点 |
| `marketing/paywalls` | ADVISOR | 变现模式 | 付费墙选项 | 仅应用内；网站优先落地页 |
| `decision/business-model` `monetization-strategy` | ADVISOR | 数据 | 变现选项 | R_decision 闸门拍板 |

### retain 槽（留下继续买 · 主指标：复购/留存）

| 技能 | 类 | 说明 |
|---|---|---|
| `marketing/churn-prevention` | ADVISOR+ACTOR | 有订阅/会员才开；否则 gap |
| `social/email-and-newsletter` | ACTOR | 生命周期邮件（需 ESP，否则 gap esp-missing）|

### prove 槽（让转化可信 · 主指标：UGC/E-E-A-T）

| 技能 | 类 | 说明 |
|---|---|---|
| `R7_ugc`（reddit+firecrawl-scrape+verifying）| ACTOR | 真实游客讨论聚合为 E-E-A-T；禁编造原话 |
| `social/social-proof-and-testimonials` | ACTOR | 评价/案例 |

### amplify 槽（放大已验证爆款 · 主指标：社媒→站引流/爆款率）

| 技能 | 类 | 说明 |
|---|---|---|
| `social/cross-platform-repurposing` `hook-writer` | ACTOR | 一篇拆多平台变体 |
| `social/short-form-video-script` `thumbnail-design` `ai-video` | ACTOR | 视觉素材（nanobanana）|
| `social/scheduling-and-queue` | ACTOR | 排期 |
| `ego-browser`（R_social_publish）| ACTOR | 唯一发布通道；须授权，human-in-the-loop |
| `social/analytics-and-reporting` | INPUT | 爆款率/归因 |
| `marketing/launch-strategy` `social/campaign-and-launch-planning` | ADVISOR+ACTOR | 单次战役（属 amplify 槽执行材料）|

### 横向咨询 / 编排辅助

| 技能 | 类 | 说明 |
|---|---|---|
| `marketing/marketing-plan` | ADVISOR | 产 13 段战略叙事灌 plan.md；**不替代 plan.yaml**（见其 references/opc-binding.md）|
| `marketing/gtm-saas` | ADVISOR | ICP/定位/渠道叙事 |
| `marketing/marketing-ideas` | ADVISOR | 139 战法库，交叉引用选槽内战术 |
| `marketing/ab-testing` | ACTOR | 槽内 A/B（需流量基线，否则 gap）|
| `marketing/community-marketing` `cold-email` `public-relations` | ADVISOR/ACTOR | 按槽需要；外发须批准 |
| `research/reddit` `last30days` `requesthunt` | INPUT | 需求/舆情信号喂 psych/capture 角度 |
| `decision/red-team` `strategic-review` | ADVISOR | 大投入/换套路前攻击计划 |
| `R_obc_pm`（obc-project-manager）| ACTOR | 计划里需要改框架/结账/模板 → 交接工程，OPC 不写 app/code |

## 派工硬规（内核执行）

1. **一动作一票**：week 任务槽里每个 action 派一个真子智能体（one_role_one_subagent），写 subagent_id，缺失本轮作废。
2. **派前核对**：catalog `path` 真实存在且 status=core；optional 需 gap 列依赖或用户批准；requires_key 无钥 → blocked，禁造数。
3. **同 URL 不双派**：seo-writer vs copywriter 同页只派其一；社区获客 community-marketing vs reddit 只派其一。
4. **产物必落盘 + 验收**：ACTOR 产物必须有路径 + （formal）sha256；验收人≠执行人。
5. **改码边界**：任何触及 app/code/结账/模板/路由 → 停，派 R_obc_pm，禁 OPC 直写。
