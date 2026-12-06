# OPC 需求工程方法论（intake-methodology · 开工最高优先级契约）

> **这是「拿到一句话之后怎么办」的总纪律**，凌驾于所有 workflows/*.yaml 之上：
> workflows 告诉你「某类事的执行树长什么样」，本文件告诉你**「先怎么理解需求、再选哪棵树、按什么顺序走」**。
> **用户视角（硬）**：用户只下达命令（如「运营 changanhanfu.com」「分析下这个品类」），
> **不需要、也不会填写** intake 卡、五段闸门、五件套等任何字段——这些是 **agent 内部流程纪律**，
> 由本技能体系强制执行，对用户不可见；agent 只在最后对用户报结果。
> **禁令（第一硬规）**：拿到一句话需求，**禁止跳过需求分解直接执行、禁止不调研就动手、禁止凭感觉挑技能**。
> 违反了 = 本轮作废，重走。

---

## 0. 第一原理：赚钱模式驱动（money-model-driven · 最高纲领）

> **一个团队能成功是有一套能赚钱的套路，做就行了。技能只是这套赚钱模式流程内的具体知识。**

**OPC 的存在不是为了「会用很多技能」，是为了反复跑通赚钱套路。** 全部组织逻辑以此为中心：

1. **套路（money model）是资产，技能是套路的雇员。**
   一个套路 = 需求从哪来 → 怎么满足 → 钱从哪来 → 多久见到钱 → 什么算成了什么算死了。
   技能（挖词/写文/发帖/审计）只是套路某一环用的知识——**脱离套路用技能 = 在错误的战场上打胜仗**。
2. **开工第一件事不是问「用什么技能」，是问「跑哪条套路」。**
   - 已有站点/产品 → 它属于哪条套路？（SEO 内容获客型？社媒种草转化型？）
   - 什么都没有 → 先选套路（domain-explore + decision-money 的 proven_peer 证据），再开工。
   - **选不出套路的需求不接**——没有赚钱闭环的事，做得再漂亮也是消耗。
3. **套路必须是被验证过的（proven peer），不是独创的。**
   决策偏见 `proven_peer_monetization_first`（decision-money.md）是本纲领的闸门：
   找不到「别人已用这条路赚到钱」的证据 → 默认 reject，除非你书面承担赌博。
   **我们赚的是「已验证路径 × 更快执行」的钱，不是「发明新模式」的钱。**
4. **每个站点台账首页写死它跑的套路**（`~/.weline-ops/sites/<domain>/money-model.yaml`，schema 见 §0.1）——
   之后所有运营动作对照套路做：**这个动作服务套路的哪一环？答不上 = 不做。**
5. **五段式（§2）是套路的执行节奏**：探查=验证套路需求真实存在，研究=核验套路在别人身上的赚钱证据，
   判决=选不选这条套路，执行=跑套路的链，验收=对照套路的钱效指标而不是动作完成数。

### 0.1 套路档案 schema（money-model.yaml · 硬）

```yaml
# ~/.weline-ops/sites/<domain>/money-model.yaml —— 每站一份，选套路时建
model_id: seo-content-ecommerce     # 套路 id（对应 playbooks/money-models/<id>.md）
model_name: SEO 内容获客电商型
chosen_at: 2026-11-27
proven_peers:                       # 验证证据（判决段产出，禁空）
  - who: example.com
    evidence_url: https://...
    model_note: 同类目内容站引流到电商,月 X 单
demand_loop:                        # 需求从哪来（套路第一环）
  source: Google 长尾搜索（面料/场合/体型痛点词）
  capture: 博客痛点文 → 产品页
money_loop:                         # 钱从哪来（套路核心环）
  mechanism: 内容排名 → 进站 → 产品页询盘/下单
  first_revenue_eta_days: 45
key_metrics:                        # 钱效指标（验收对照这个,不是发文数）
  north_star: 月询盘数
  leading: [收录页数, 词库 TOP20 占位率, 产品页 CTR]
kill_criteria:                      # 事先写死的放弃线
  - 90 天收录页 < 30 或零询盘 → 换套路或换品类
chain:                              # 套路的五段链（playbook 里展开）
  explore: 品类痛点词验证（reddit/Amazon review/SERP）
  research: peer 赚钱核验 + 价带 + 竞对内容密度
  decide: decision-money 闸门 + red-team
  execute: 词库→排产→日更→分发→转化路径优化
  verify: 对照 key_metrics 周验
```

### 0.2 内置套路库（playbooks/money-models/ · 持续沉淀）

每跑通/研究透一条套路，沉淀一份 playbook 进库。**库是 OPC 最值钱的资产**——
技能会过时，平台算法会变，但「哪条套路在什么条件下赚钱」的认知复利滚雪球。
首批内置见 `playbooks/money-models/`（SEO 内容电商型/社媒种草转化型等）；
不够用时先走 domain-explore 现找 proven peer，**禁止凭空发明套路**。

---

## 0b. 为什么需要这层（防什么）

| 失败模式 | 后果 | 本方法论的对策 |
|---|---|---|
| 用户说「运营 X 站」→ 直接开写博客 | 没画像没词库，写出来的东西不排名不转化，纯 AI slop | §1 强制需求分解 + §3 流转矩阵锁死顺序 |
| 用户说「分析下竞品」→ 抓两个页面就交报告 | 没有 peer 赚钱模式核验，结论不可决策 | §2 阶段纪律：探索→研究→判决，缺阶段不得交付 |
| 用户说「帮我定价」→ 直接给数字 | 没查竞对价带没核成本，定价是拍脑袋 | §4 每阶段产出物清单 fail-closed |
| 智能体挑「自己会做的」而不是「最相关的」 | 在舒适区空转，需求背后的真问题没人碰 | §1.3 隐藏需求强制挖掘 + §3.2 最相关原则 |

**核心思想（模拟企业 OPC）**：企业里一个需求进来，不是老板亲自撸袖子干——
是 **拆需求（要什么/为什么/隐藏什么）→ 定方向（领域探查/商机判决）→ 深研究（证据/核验）→ 决策（gate）→ 执行（派工）→ 验收（闭环）**。
每一步都有「不做完不许进下一步」的闸门。这套顺序就是防走弯路的套路。

---

## 1. 需求分解（mandatory intake · 任何需求第一拍）

收到**任何**用户输入后，第一拍**必须**产出需求分解卡。禁止任何形式的「先干了再说」。

### 1.1 需求分解卡 schema（硬 · 落盘）

落盘 `<opc_root>/dispatch/<run_id>/00_intake.md`（simulate/formal 都要）：

```markdown
# Intake: <一句话需求> (<date>)
## surface_request      用户原话（逐字）
## true_goal            他真正想要的结果（一句话,以终为始）
## money_model          ★第一问★ 这件事跑哪条赚钱套路？（已有 money-model.yaml 引档案编号；
                       没有则写 model_candidates[] + 选套路的探索任务；答不上 = 不接,见 §4 禁令0）
## hidden_needs[]       原话没说但 implied 的需求（每条写推断依据）
## assumptions[]        我在补的假设（每条标 verify_cost: low/mid/high）
## stakeholders[]       牵涉谁（用户/站点访客/Google/竞对/工程）
## constraints[]        硬约束（授权范围/预算/时间/不可逆）
## success_metrics[]    怎么算成了（对照套路 key_metrics 的钱效指标,禁「发文数」类动作指标）
## kill_criteria[]      什么情况该放弃（事先写,防沉没成本）
## unknowns[]           我不知道且影响判断的（→ 变成探索任务）
## route                intent_class + 选的 playbook/workflow（写选择理由）
## mode                 simulate | formal（写判定依据）
```

### 1.2 填写纪律（硬）

1. **hidden_needs 不得为空**——写不出 2 条说明你没分析，回去重分析。
   例：「运营 changanhanfu.com」hidden = ①要的是**出单**不是出文章（文章是手段）②要**持续**不是一次性 ③多半**没词库没画像**是冷启动。
2. **true_goal 以终为始**——写「最终商业结果」（询盘/收入/排名/心智），不是「完成动作」（发文/审计）。
   动作是手段不是目标。如果 true_goal 和 surface_request 一样 = 没挖，重挖。
3. **unknowns 变任务不是变借口**——每条 unknown 必须挂到某个探索节点（谁去查、什么时候有答案），
   禁止留在卡里当装饰。
4. **route 写选择理由**——为什么进这条 playbook 而不是别的，一句话。说不清 = 路由判断太宽，重判。

### 1.3 什么时候可以轻量化（唯一豁免）

- 用户点名的是**单个原子能力**（「把这篇博客改写成 X thread」）且**无歧义**：
  intake 卡可压缩到 surface/true_goal/route 三行，其余省。
- **歧义即全量**——只要需求有第二种合理解释，全量分解，禁轻量化。
- 「运营/分析/研究/帮我看看/怎么办」类**开放需求永不轻量化**。

---

## 2. 阶段流转纪律（企业 OPC 套路 · 五段式）

所有开放型需求按五段走，**段间有闸门，缺段不得交付**：

```
①领域探查 EXPLORE  →  ②深度研究 RESEARCH  →  ③判决 DECIDE  →  ★计划桥 PLAN  →  ④执行 EXECUTE  →  ⑤验收 VERIFY
   有什么/谁在做        证据是不是真的           做不做/做哪个       编译成可执行计划    派工真落地        对照 intake 验收
   R_domain_explore     R1_research+R2_verify    R_decision+red-team   plan-orchestrator   执行岗+R_supervisor  R_obc_pm+R2_verify
```

> **★计划桥 PLAN（新增 · 补「分析完不落地」的病根）**：③判决回答「做不做/跑哪条套路」，
> 但「具体到每一天派谁做什么、用什么指标检查、什么算死」需要被**编译成可执行计划**——这一步以前缺，
> 导致 ④执行沦为没有主线的日更流水。计划桥由 `capabilities/marketing/plan-orchestrator` 内核承担：
> **画像 + 需求心理 + 增长词 + 变现 → `marketing/plan.yaml`（增长槽 + 钱效指标 + kill 线）→ 周任务槽 → 定期检查 → 派工 → 回流调计划**。
> 产出物 `plan.yaml` 是 ④段派工的唯一依据（无计划不派工），且 ⑤验收对照的是计划里的钱效指标。
> 计划桥本身有回炉环：连续 2 期未达 kill 线 → 回 ③换套路或 ②换战场，不许「按计划发」装作推进。
> 详见 `playbooks/marketing-plan-operations.md` + `workflows/marketing-plan-build.yaml` + `workflows/marketing-cycle.yaml`。
>
> 剪裁：**计划桥不是每个需求都要走**——单原子任务（改一篇文案）直连 ④⑤；新站/新品类/换套路/跑增长必走；
> 例行的 site-daily-ops 日更在已有 plan.yaml 下按计划推进（计划桥只在「计划缺失/到期/检查」时开）。

| 段 | 进段条件 | 出段闸门（缺一则停） | 主要角色 |
|---|---|---|---|
| ① EXPLORE | intake 卡完成 | 领域/对象清单 + 每条带证据链接；禁凭记忆列清单 | R_domain_explore / R1_research |
| ② RESEARCH | ①的清单存在 | **deep-research 五件套**（market-cards/psych-profile/claims-register/falsification-log/data-gaps，见 `references/deep-research.md`）+ peer 赚钱模式表 + verified/unverified 双清单 | R1_research + R2_verify |
| ③ DECIDE | ②的五件套齐 | decision_record 全字段（含 red_ocean/who_pays/kill）；**decision_record 里禁止出现 L4 无数据断言**；触发条件时 red-team 报告 | R_decision (+red-team) |
| ★ PLAN | ③ verdict=approve* | `marketing/plan.yaml`（每 slot kpi+actions+verify+kill + north_star 钱效）+ `weeks/<W>.yaml` + `inputs/gaps.md`；仅 plan.md 不算落地 | plan-orchestrator (R_growth_planner) |
| ④ EXECUTE | ★计划桥产物存在（或原子任务豁免） | 每票 artifact_preview/产物 + artifact_sha256（formal）+ watch 挂拍；**每动作服务某 slot 的某 kpi** | 执行岗 + R_supervisor |
| ⑤ VERIFY | ④产物存在 | 对照 intake.success_metrics **与 plan.kpi** 逐条判定 + 验收人≠执行人 + 公网/线上证据（formal） | R_obc_pm + R2_verify |

**②研究段的执行标准是 `references/deep-research.md`（数据驱动核心）**：市场调研三件套（需求规模/趋势/竞争格局）+ 用户心理学层（JTBD/痛点阶梯/反对意见表/情感功能权重）+ 数据分析链（收集→清洗→交叉→模式→**反证**→结论）。一切以数据驱动为核心——**没数据就去调研，调研不到标 data_gap 变探索任务，没有「凭经验」这个选项**。新站/新品类/换套路全套必做；老站每 90 天 refresh。

### 2.1 段位剪裁规则（什么情况下可以跳段）

- **不是每个需求都要走全五段**——剪裁权在 intake.route，但**每一跳的省略必须写理由**：
  - 例行日更（site-daily-ops）→ ①②压缩（台账里已有），但 ③④⑤ 不省。
  - 单原子任务（改写文案）→ ①②③省，直接 ④⑤。
  - 新站/新品类/新方向 → **五段全走，一段不省**。
- **禁止剪裁掉 DECIDE 段**——「先干了再请示」是架构腐化。唯一例外：用户明确书面授权过的例行动作（decisions.md 里有记录的，如每日 5 博客）。
- **VERIFY 段永不剪裁**——没有验收的执行 = 没发生。

### 2.2 循环与回退

- ③判 `need_more_data` → 回 ①或②（哪段缺回哪段），**最多 2 圈**；2 圈还不够 = 升级用户，禁无限空转。
- ⑤验收 fail → 回 ④ 重跑或回 ③ 重裁，写明回退原因。
- red-team 判 `killed` → 不进 ④，归档 decisions.md。

---

## 3. 流转矩阵（intake → 哪条链 · 含隐藏需求预判）

> 这是「分析需求后面隐藏的需求，需要哪些人去做什么事情」的**显式答案表**。
> 判断顺序：先 intent 分类 → 查本表 → 按 chain 走 → 缺段补段。

### 3.1 主矩阵

| 用户表面说 | 隐藏需求（经验预判） | intent_class | playbook / 五段映射 | 默认套路候选 |
|---|---|---|---|---|
| **运营 X 站**（给了 URL） | 要出单不是出文章；多半冷启动无画像无词库；要持续节奏 | site_operate | `playbooks/site-operations.md` 五段全走 | seo-content-ecommerce（实物+信息差）/ social-seeding（视觉品）|
| **分析 X / 研究 X** | 要的是「能不能做/怎么做」的判断不是信息堆砌 | analysis | product-analysis.yaml；①②③重，④⑤轻 | 判决段产出套路候选 |
| **不知道做什么 / 找商机** | 要别人已验证的赚钱模式，不要创新赌博 | domain_explore | domain-explore.yaml 五段全走，③用 proven_peer 偏见 | proven peer 反推套路 |
| **写博客/文案** | 要能排名/转化，不是凑字；缺事实卡会写成空话 | content_create | orchestration §1 步骤5 + §2；①②压缩④⑤全 | 必属某套路的 execute 环，先查 money-model.yaml |
| **推社媒/发帖** | 要传播不是搬运；要符合平台调性 | social_distribute | orchestration §2 + ship-a-post chain | social-seeding 的 execute 环 |
| **定价/变现/商业模式** | 要竞对价带实证，不要理论框架 | monetization | business-model+pricing+red-team；②③重 | 定价是套路的钱环参数 |
| **跑通/正式/干活** | 要落地+上线+验收，不是方案汇报 | run_through | project-run-through.yaml formal 五段全走 | 继承既有套路或先选 |
| **营销计划 / 增长计划 / 分析画像后做计划** | 要的是「按画像+需求定制、能落地、能检查」的计划，不是一篇战略散文 | marketing_plan | `playbooks/marketing-plan-operations.md` + `marketing-plan-build.yaml`（BUILD：画像+需求+词→plan.yaml→周任务）| 套路的增长槽配比 |
| **跑营销计划 / 营销周期 / 增长复盘 / 计划检查** | 要的是「对照钱效指标真的推进+该改就改」，不是流水账 | marketing_cycle | `marketing-cycle.yaml`（CYCLE：检查→派工→落地→回流→调计划）| 既有 plan.yaml；无则先 BUILD |
| **帮我看看/怎么办**（模糊） | 他自己也没想清楚——先探查再帮他想清楚 | unclear | **禁止猜**：先 intake 全量分解 + 问 1-2 个关键澄清 | 澄清后进对应行 |
| **复盘/周报** | 要知道「什么有用什么没用下周怎么办」不是流水账 | review | weekly-ops.yaml；②⑤重 | 对照套路 key_metrics 复盘 |

### 3.2 最相关原则（硬 · 反舒适区）

1. 派技能时问：**「这个需求的核心瓶颈是什么？哪个技能直接打那个瓶颈？」**——不是哪个技能我会用/用过。
2. 每次派单在 trace 里写 `relevance_reason: 一句话`——为什么这个技能是最相关的。写不出 = 重选。
3. **禁按字母/熟悉度/惯性派单**；禁止「上次用 X 这次还用 X」不看需求。

### 3.3 角色配置矩阵（谁干什么 · 五段通览）

| 段 | 主责角色 | 技能池（按相关性选，非全用） | 交付物 |
|---|---|---|---|
| ①探查 | R_domain_explore / R1_research | internet-money-domain-explore · firecrawl-search/scrape · research/reddit/twitter/producthunt/competitor-analysis | 领域清单+证据索引 |
| ②研究 | R1_research + R2_verify | **deep-research.md 矩阵**：keyword-miner(M1) · last30days(M1/M2/原话) · seo-competitor-analysis(M3) · research/reddit(JTBD/ objection 原话富矿) · social/audience-research · analyst-research · verifying | **五件套**：market-cards + psych-profile + claims-register + falsification-log + data-gaps |
| ③判决 | R_decision（+red-team 条件触发） | decision-money 闸门 · business-model · before-you-build · decision-playbook · red-team | decision_record + redteam 报告 |
| ④执行 | 按域：seo 执行岗/content 写作岗/social 发布岗/R_obc_pm（工程） | 对应 capabilities 原子能力 | 产物+hash+watch |
| ⑤验收 | R_obc_pm + R2_verify + R_supervisor | verifying · aarrr-website-metrics | 验收单（对照 intake.metrics）|

---

## 4. 硬禁令（违反 = 本轮作废）

0. **禁无套路开工（最高禁令）**：intake 卡 `money_model` 答不上就派技能/开跑 = 作废。
   没有套路档案的需求，第一动作永远是「选套路」（domain-explore 或 peer 核验），不是干活。
   **脱离套路的技能使用 = 在错误的战场上打胜仗。**
1. **禁跳 intake**：任何开放需求没有 `00_intake.md` 就直接派技能/开跑 = 作废重走。
2. **禁不探查就结论**：①②段没有真实证据（URL/抓取痕迹）就出分析结论 = 造数，整轮作废。
3. **禁绕过判决**：没有 decision_record（或用户书面预授权）就 formal 执行 = 作废。
4. **禁验收缺席**：formal 执行完没有对照 intake.success_metrics 的验收单 = 任务未闭环，不得 closed。
   验收对照的是**套路的钱效指标**（询盘/排名/转化），不是动作完成数（发文数/抓取数）。
5. **禁一次性心态**：运营类需求验收单里必须含「下一拍节奏」（谁/什么时候/自动还是手动）——
   运营是持续状态不是一次性项目。
6. **禁自己全部干完**：五段中 ①②③⑤必须是独立子智能体（one_role_one_subagent 不变），
   宿主只调度+拼报告。

---

## 5. 与现有文件的关系（不重复 · 各司其职）

| 层 | 文件 | 管什么 |
|---|---|---|
| **本层（方法论）** | `references/methodology.md` | 需求怎么拆、五段怎么流转、为什么 |
| **计划桥层** | `capabilities/marketing/plan-orchestrator/` + `playbooks/marketing-plan-operations.md` | 把 ③判决 编译成可执行计划（增长槽+钱效指标+kill）、拆周、定期检查、派工、回流调计划 |
| **流程接入层** | `capabilities/flow-template/` + `references/flow-templates/` | 系统流程模板（三级继承 system→org→project）；组织/项目继承模板改成自己的流程并物化 |
|  playbook 层 | `references/playbooks/*.md` | 各 intent 的五段**具体化**执行手册（含每一步技能/产物/坑）|
| 执行树层 | `references/workflows/*.yaml` | 机器可跑的节点树（角色/交接物/分支）|
| 状态机层 | `state/orchestration.md` | 台账缺口驱动的下一步推导 |
| 路由层 | `SKILL.md` 路由表 | 用户一句话 → intent 分类速查 |
| 能力层 | `capabilities/` + `tools/` | 原子技能本身（是计划桥编排的材料，不反过来指挥计划）|

**冲突时优先级**：本方法论 > 计划桥 > 流程模板 > playbook > workflows > 状态机。
（状态机管「台账缺什么补什么」，方法论管「先理解需求再决定补不补」——需求理解错了，补得再快也是错方向。
计划桥管「按画像+需求定下做什么、用什么指标检查、怎么落地、缺什么找用户」——没有它，执行就沦为无主线的日更流水。
流程模板管「用哪套流程」——把方法论/计划桥具象成可继承可复用的蓝图，组织/项目继承后改自己的部分接入。）
