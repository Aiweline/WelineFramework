# 决策台账（decisions.md）

> **借鉴**：Reddit r/Solopreneur second-brain 实战——「上下文腐烂」是 OPC 第一痛点，
> 每个 agent 从 0 开始、不知道已决定什么 = 反复推翻自己。
> **规则**：每条决策带 `date + reason + superseded-by`；被推翻的不删除，标 superseded。
> 「bot 问你为什么改主意」是 feature 不是 bug。

## 使用规则

1. **开工必读**：所有 capability 启动时（在 `shared-context.md` 之后）读这份
2. **新增**：决策时按下面 schema 追加到「Active decisions」
3. **推翻**：不删除旧条目，移到「Superseded」并写 `superseded_by` + 原因
4. **拒绝模糊**：禁止「再想想」「看情况」类条目——必须是可执行/可判断的具体决策

## Schema

```markdown
### [YYYY-MM-DD] 决策标题
- **decision**: 具体决定什么
- **reason**: 为什么（数据/痛点/约束）
- **scope**: 影响范围（哪个站/哪个域/全局）
- **superseded_by**: null（被推翻时填新决策日期+标题）
- **evidence**: 触发决策的证据/来源（URL/数据/run_id）
```

---

## Active decisions

### [2026-12-18] 1688 官方技能双轨接入：clawhub 搜索先行 + 开放平台跨境 API 详情并行
- **decision**: ① 安装 clawhub 官方技能 `1688-product-find`（v1.7.0）到 `~/.agents/skills/`，AK 已配置并实测端到端通（text_search 返回 price/sku/supplier/sold_count/yx_index 结构化数据）；② PI_FIND 节点改为官方 API 找品唯一通道（禁浏览器扫列表波——扫列表不是降级选项，是病灶本身），query 自然语言完整保留意图含排除条件（排除条件转正向属性表达，非显式负词——实测「不要XX」召回崩塌 8→1）——根治浏览器负词 query 被引擎改喂热搜消费品的召回崩塌病灶；③ PI_HARVEST 双态：浏览器 harvest.js 兜底（只采已选定 detail 页），开放平台跨境 API（product-detail，原生英文 subjectTrans，capabilities/product/1688-official adapter）为切换目标，等用户申请 AppKey/AppSecret/refresh_token（注册应用+订购跨境ERP/独立站SaaS方案+OAuth）；④ 新建 `references/1688-official-sourcing.md` 操作细则+硬约束+反模式台账；⑤ skill-catalog 注册 1688-product-find core（R1_research），role-tree R1_research 补技能位
- **reason**: 用户原话「clawhub 是官方的，应该能解决导入1688经常出问题」——浏览器爬虫管线实证病灶：NEEDS_HANDOFF 风控墙、NAV_RETRY 45s 超时潮、单波仅 8-10 品+40-58s 长暂停、负词 query 召回崩塌。官方 API 搜索自然语言原生支持排除/排序/价格带，无需本地过滤拼接
- **scope**: 全局技能层（weline-opc 1688-product-import 流程全部站点）
- **superseded_by**: null
- **evidence**: 实测 `cli.py text_search --query "304 stainless steel flange bolt torx"` 2026-12-18 返回 5 条结构化商品（含 ¥0.15-3.2 价格带+供应商+销量）；负词实证「工业无尘擦拭纸」plain 8/8 命中 vs 加「不要家用不要厨房用纸」崩塌 8→1 vs 正向富化满召 8 条；clawhub 官方技能页面作者均「1688官方」；用户裁决「双轨：clawhub 先行+开放平台并行申请 / ego 半自动授权」

### [2026-12-07] 依赖预检布局感知 + 热话题/分析通道实况矩阵（真机验证）
- **decision**: ① `check-dependencies.py` 改为布局感知（扫 `weline-opc/capabilities/**` + `tools/**` + 本体），旧技能名走别名映射（seo-geo→keyword-miner / content-strategy→strategist / copywriting→copywriter / my-opc-os→weline-opc…），修复 site-daily-ops 每天把 11 core 判 missing 的假 blocked；② runner `site-daily-ops.sh` 的 prompt「先 Read」改指合并后的权威技能 `~/.agents/skills/weline-opc`（旧独立 my-opc-os 仅回退），并引入 `OPC_SKILL` 变量；③ 新建 `references/hot-topic-and-analytics-channels.md` 通道实况矩阵 + `site-daily-ops.yaml` 加 `SD_P1_TREND` 热话题节点、P3 GSC/GA4 改 ego 通道且 GA4 记 n/a 规则；④ 站点 config `ga4_status=unavailable_no_property_no_tag`。
- **reason**: 用户原话「可以真机验证，要真会，你修改技能。新开会话验证。目标长安汉服运营，我全面运营」——此前日更 formal 开局即 `blocked: missing_core_skills`（预检器只认旧平铺布局，找不到合并后的 capabilities）；且 workflow 空喊「GSC/GA4/Trends」却没写本机哪条腿真能跑。真机实测：GSC(ego)✅ 80clicks+4610页5xx未收录、Trends(ego)✅ rouge hanfu/changshan 等 rising、anysearch✅ Mastodon✅；GA4 仅 FCDC property（本站无埋点）→ n/a。
- **scope**: 全局技能层（weline-opc）+ changanhanfu 站点台账
- **superseded_by**: null
- **evidence**: `websites/changanhanfu.com/opc/evidence/channel-verify-20261207.json` + `opc/reports/2026-12-07-channel-fix-verify.md`；preflight `ok=True present=24 missing_core=0`

### [2026-12-04] 社媒需求词×词库云对比×素材取证 三合一运营法（social-demand-mining）
- **decision**: ① 新建 `references/social-demand-mining.md` 合同：A 社媒开采（Reddit/FB 公开群组/YouTube/Quora ≥50 词，每条五证齐全 keyword+source_url+quote+intent+persona，负面信号词是金矿）→ B 词库云对比（L1 词库层/L2 内容云层/L3 排产层三层对比，missing 才写、partial 裁决、covered 不写，gap_score 排序）→ C 素材取证（C1 统计数据官方源/C2 规格/C3 原话/C4 竞对，四类凑三，无 evidence-pack 不开写）+ 关键词布局饱和矩阵（簇宽覆盖：H2 各承一次词、FAQ 用社媒原话疑问句、同簇 gap 词 ≥60% 承接，主词密度 0.5-1.5% 非堆砌）；② sop-four-phase v2：Plan 加 P1a/P1b，Execute 加 E0/E1 饱和合同，P2 趋势校验加 autocomplete 快照 diff 新词发现；③ keyword-miner 候选词池升为四路词源（社媒词 origin=social，无 Trends 数据不淘汰）；④ site-daily-ops.yaml 加 SD_P1_SOCIAL_MINE/SD_P1_GAP 节点 + SD_P2_WRITE 取证前置硬规则
- **reason**: 用户原话「社媒相关群组探索找到用户真实需求关键词50个……对比我们网站的关键词云，找不到就写文章。写文章就需要找素材，找统计数据等。综合这些数据做运营，不是简单的写文章，关键词布局要够足」——此前挖词只有 autocomplete/SERP/GSC 三路，挖不到「买家在社区用真实语言表达但还没形成稳定搜索」的低竞争词；写作缺上游取证闸导致 AI slop 风险
- **scope**: 全局（本地 AI 技能层），SEO 内容获客型套路站点全部生效
- **superseded_by**: null
- **evidence**: 用户 2026-12-04 运营指令；fcdcmotor.com run motor-ops-20261204 首批实测

### [2026-11-27] deep-research 数据驱动规程（市场调研+用户心理学+反证分析链）
- **decision**: 新建 `references/deep-research.md` 为研究段强制执行标准：① 市场调研三件套必填（M1 需求规模/M2 趋势/M3 竞争格局，付费工具缺失时免费三元组降级推断而非跳过）；② 用户心理学层必填（JTBD + 痛点阶梯 L1-L4 每层配真实用户原话+URL + objection 反对意见表 + 情感/功能权重）；③ 数据分析链硬顺序（收集→清洗→交叉→模式→**反证**→结论），核心结论必须带反证搜索记录否则研究=没做完；④ claims 四级分级（L1 measured/L2 corroborated/L3 stated/L4 unknown），**decision_record 禁含 L4 断言**；⑤ 五件套产出（market-cards/psych-profile/claims-register/falsification-log/data-gaps）不齐判决庭不开
- **reason**: 用户原话「没有市场调研，没有用户心理学分析啊。没有数据分析过程，还是乱搞。根本没有深度research。一切以数据驱动为核心，没数据都要进行调研的」——之前研究段是浅收集（抓两个页面交报告），缺市场层/心理层/分析规程
- **scope**: 全局（本地 AI 技能层）
- **superseded_by**: null
- **evidence**: 用户 2026-11-27 批评指令；老站每 90 天 refresh 三件套

### [2026-11-27] 赚钱模式驱动 + 需求工程方法论（methodology.md 升为开工第一读）
- **decision**: ① 新建 `references/methodology.md`——**赚钱模式驱动**为最高纲领：套路（money model）是资产、技能只是套路流程内的知识；intake 需求分解卡（hidden_needs/unknowns/money_model 必填）+ 五段流转纪律（探查→研究→判决→执行→验收，段间闸门 fail-closed）；② 每站必须建 `money-model.yaml`（proven_peers/demand_loop/money_loop/key_metrics/kill_criteria）；③ 套路库 `references/playbooks/money-models/`（首批 seo-content-ecommerce + social-seeding-conversion）；④ 旗舰 playbook `references/playbooks/site-operations.md`（运营 X 站五段执行手册）；⑤ 硬禁令 0：禁无套路开工
- **reason**: 用户原话「一个团队能成功是有一套能赚钱的套路，做就行了，技能只是这套赚钱模式流程内的技能具体知识」「禁止给 opc 一句需求就不分析或者不调用最相关的技能去探索」——之前体系只有松散 skill 平铺+路由表，缺需求工程和赚钱模式层
- **scope**: 全局（本地 AI 技能层）
- **superseded_by**: null
- **evidence**: 用户 2026-11-27 /goal 指令 + 追问消息

### [2026-11-27] 第二批取长补短 6 项落地（proof-kb/artifact hash/red-team/分层/lazy-load/兼容矩阵）
- **decision**: ① proof-kb 事实库（`references/proof-kb.md`）：drafting 强制拉 `~/.weline-ops/kb/cards/` + 站点级 kb 卡，数字/承诺只引用卡片禁现编，事实变更 route-fact 联动、旧卡 supersede 不删；② ticket-contract 加 `artifact_sha256`（formal 强制）+ 执行人≠验收人；③ 新建 `capabilities/decision/red-team`（批准前攻击成形方案，≥500元/≥3天/不可逆强制，攻击者≠作者，与 strategic-review 互补）；④ skill 原子 vs command 编排链显式分层（原子禁套娃编排，chain 登记 orchestration §10 + workflows 双同步）；⑤ `references/load-map.md` lazy-load（场景→最小必读集 ≤6 份，禁全量阅读）；⑥ `references/skills-compatibility.json` 跨宿主能力矩阵 + fail-closed 降级表（core 不可用即 blocked）
- **reason**: 4 路调研第二批 ROI 项——proof-kb 治文案漂移、artifact hash 给状态机加 trust layer、red-team 在付出代价前先死一遍、显式分层防架构腐化、lazy-load 省 5-7K token/会话、兼容矩阵治隐式失败
- **scope**: 全局（本地 AI 技能层）
- **superseded_by**: null
- **evidence**: 4 路调研报告（transcript 2026-11-27）+ 第一批 commit 74bbdd6 同批机制

### [2026-11-27] 浏览器统一走 ego，废弃 chrome-devtools-mcp
- **decision**: OPC 所有浏览器操作走 ego lite；chrome-devtools-mcp 仅遗留契约参考
- **reason**: ego 是 Chrome 的影子，不抢 OS 焦点、专为智能体设计；chrome-devtools-mcp 授权反复弹窗打断用户
- **scope**: 全局
- **superseded_by**: null
- **evidence**: `references/ego-browser-hard-rules.md` + 用户 2026-11-27 明确指令

### [2026-11-27] ego 禁止备份，禁止无序 import profile
- **decision**: ① 只 import 授权的 Chrome profile（当前仅 Default=zhentianzhidi@gmail.com）；② 禁止 `--clear-existing-profiles`；③ 禁外部 cp/tar 备份 profile；④ 磁盘 >5G 触发 cache 清理、>10G 整 profile 评估
- **reason**: ego 数据目录已 9.2G，无序膨胀会爆盘；备份了反正没人还原
- **scope**: 全局
- **superseded_by**: null
- **evidence**: 实测 `~/Library/Application Support/Citro Labs/ego lite/` 大小 + 用户指令「禁止 ego 做备份，会导致存储暴涨」

### [2026-11-27] 一人公司中台统一为 weline-opc，废弃散落 ops/opc 技能
- **decision**: 业务/营销/商业/决策/工具全部并入 `~/.agents/skills/weline-opc`；删除独立 weline-ops/my-opc-os/obc-project-manager/opc-site-autopilot/weline-seo + 营销商业决策调研工具 40+ 个散落技能
- **reason**: 能力真空档口——my-opc-os skill-catalog 大量死链（seo-geo/copywriting/content-strategy/social/content-writer），能力早已被 weline-ops 合并但没接进调度树；散落技能难维护
- **scope**: 全局（本地 AI 技能层）
- **superseded_by**: null
- **evidence**: git commit caee78e + 用户原话「weline-opc 才对，包括各种决策等等。我其实是 opc，一人公司」

### [2026-11-27] 框架 Weline_Ops 模块整个删除，以后用 Weline_Agent + Ai 智能体替代
- **decision**: 删除 `app/code/Weline/Ops/` 整目录 + 8 个 Lane 文件 + 清隐式依赖；3 个运营能力**不迁移**——weline-opc markdown 层已有等价物（state/orchestration.md + 站点画像 + 社媒/SEO capability），PHP 迁移是重复建设
- **reason**: 已有 Weline_Agent（流程画布/FlowRunner/OrgRoute/审批状态机）能做编排，Ops 是重复建设；且 AiAcquisition 用 class_exists 软依赖可平稳降级
- **scope**: 框架仓（不在 weline-opc 本地）
- **superseded_by**: null
- **evidence**: 用户 2026-11-27 原话「删了，以后用 Agent 和 Ai 那边的智能体来做」+ 批次B执行完成（备份 /tmp/weline-ops-backup-2026-11-27.tar.gz 77K）
- **执行结果**:
  - 删除：app/code/Weline/Ops/ 整目录（36 PHP / 48 files / 400K）+ 7 个 Lane 目录（AiAcquisition/Marketing/Promotion/Seo/Social/Visitor 各 1 个 + Ops 自身 2 个）
  - 清理：7 个 module.php optional 引用、SSA ContractsTest 断言、BlogPublishAgent/SocialOpsAgent/OpsSocialScopeSkillTest 的 Ops 引用、AiAcquisition/WebsiteProfileService 的 use+class_exists 块
  - 验证：bin/w 启动无 fatal、SSA 单测 97 断言全过、OpsSocialScopeSkillTest 3/3 全过、grep 全库零残留
  - 保留：框架 doc/ 历史文档
  - DB 清理（2026-11-27 已完成本地）：本地 dev 库已删 399 条 queue 消息 + queue_type/cron 行 + DROP 5 表（备份 /tmp/weline-ops-tables-backup-2026-11-27.sql 1.7M）；生产迁移脚本在框架仓 `dev/opc/weline-ops-removal-migration.sql`（gitignore，手动执行，注意 PG 反斜杠转义须用 starts_with 而非 LIKE）


### [2026-11-02] 社媒发布用 ego 直发，Postiz 通道已停用
- **decision**: 所有社媒发布走 ego 操作官方渠道；不再用 Postiz 桥接
- **reason**: Postiz 链路不稳定，ego 直发更可靠
- **scope**: 全局
- **superseded_by**: null
- **evidence**: `references/automation.yaml` line 168 `publish_channel: ego_browser`

### [2026-10-23] 站点每日自动运营授权：每天 5 篇博客 + 5 痛点
- **decision**: 站点 daily-ops 工作流默认 5 博客 + 5 痛点；用户已明示授权内容级发布
- **reason**: 用户口头授权「每天更新 5 个博客」
- **scope**: per-site（站点级 config.json）
- **superseded_by**: null
- **evidence**: `references/automation.yaml` line 226 `content_publish_authorized_by_user: true`

---

## Superseded decisions

> 被推翻的决策存档——保留 original decision + 原因 + 何时被谁推翻，供复盘

（暂无）

---

## 待决策问题（pending）

> 已识别但还没拍板的开放问题，agent 看到这些应该停下来问用户而不是猜

- ~~跨宿主能力矩阵~~ **已拍板 2026-11-27**：`references/skills-compatibility.json` 已建（Claude Code 优先，三端降级表 fail-closed）
- ~~proof-kb 事实库 schema~~ **已拍板 2026-11-27**：`references/proof-kb.md` 已建（站点级>全局级，五类卡片，unverified 禁引用）
- ~~red-team 角色~~ **已拍板 2026-11-27**：独立建 `capabilities/decision/red-team`（与 strategic-review 互补：review 决策前选对，red-team 选定后往死里打）
