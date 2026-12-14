# 状态机驱动编排契约（weline-opc 自动组织流程的核心）

> **这是「智能体自动组织流程跑起来」的关键契约**。
> 你（调度智能体）每次接到站点运营目标时，**不要凭感觉决定先做什么**——读站点台账的当前状态，按下表自动推出下一步。
> 借框架 Weline_Ops 的 program→task→runlog + 日更三源 + awaiting_approval 思想，**纯文档实现，不依赖 PHP**。

---

## 0. 总原则

1. **状态驱动**：先读 `~/.weline-ops/sites/<domain>/` 各 JSON 的存在性 / `_meta.updated_at` / `_meta.status` / 断言结果，再决定调哪个能力。
2. **不缺不跑**：已存在且新鲜（`<7 天`）且 `status=done` 的产物，**不重复跑**——跳到下一个缺口。
3. **fail-closed**：某能力所需前置缺失 → 先补前置，不硬跑；证据不足 → 写 `data_gap`，禁造数。
4. **领域路由在前**：先用 `SKILL.md` 路由表判断目标属于哪个/哪些领域，再用本契约排该领域内的顺序。

---

## 1. SEO 运营状态机

按依赖链排序，**从第一个缺口开始跑**：

| 步骤 | 能力 | 前置条件（跳过条件） | 产出 |
|---|---|---|---|
| 1 | `seo-site-profiler` | `profile/site-profile.json` **不存在** → 必跑；存在但 `>7 天` → refresh | 画像+截图+种子 |
| 2 | `seo-inventory` | 画像已存在 且 `inventory/urls.json` 缺失/过期 | 全站 URL+页面 |
| 3 | `seo-keyword-miner` | 画像+inventory 已存在 且 `keywords/keywords.json` 缺失/过期 | 词库 |
| 4 | `seo-content-planner` | 词库已存在 且 `content/content-plan.json` 缺失/过期 | 排产单 |
| 5 | `blog-writer`/`seo-writer` | 排产单有 `status=pending` 的条目 | 正文 |
| 6 | `seo-verifier` | 有已发布内容，跑覆盖+schema 断言 | assertions（pass/fail）|
| 7 | 修复回路 | assertions **fail** → 回对应 doctor（technical/onpage/schema/agentic）| 审计+修复建议 |
| 8 | `seo-drift-watcher` | 上线前无 baseline → 先拍基线；有 baseline → 上线后立即 compare；之后定期回归 | drift 报告 |
| 9 | `seo-ops-reporter` | 距上次 `ops/weekly-*.md` `≥7 天` | 周/月复盘 |

**新站冷启动**：1→2→3→4 全跑一遍（画像→盘点→挖词→排产）。
**持续运营**：直接从未满足的最低序号缺口进入。

---

## 2. 内容全渠道分发状态机

博客写完后推到社媒：

| 步骤 | 能力 | 条件 |
|---|---|---|
| 1 | `content/blog-writer` | 已有/新写博客 |
| 2 | `social/cross-platform-repurposing` | 改写成多平台格式 |
| 3 | `social/hook-writer` + 格式 writer（thread/caption/carousel）| 精修钩子 |
| 4 | `social/image-prompt`/`thumbnail-design`/`ai-video` | 配图/视频（可选）|
| 5 | `social/scheduling-and-queue` | 校验排期 |
| 6 | `ego-browser`（发布执行）| **必须 human-in-the-loop 显式 yes**，禁自动 send |

**前置**：写文案前必读 `social/brand-profile.md`，没读 = AI slop。

---

## 3. 调研/开域状态机

用户「不知道做什么」或要竞品/需求情报：

| 步骤 | 能力 | 条件 |
|---|---|---|
| 1 | `research/internet-money-domain-explore` | 用户不知做什么 → 真上网开域（强制 web）|
| 2 | `research/competitor-analysis` / `seo/seo-competitor-analysis` | 要竞品 |
| 3 | `research/reddit`/`twitter`/`producthunt`/`requesthunt` | 要需求信号（密钥缺失 → blocked）|
| 4 | `research/last30days` | 决策前补近 30 天舆情 |
| 5 | → `R_decision` 闸门 | 情报齐全后交决策 |

---

## 3c. 流程接入状态机（flow-template · 新建/继承流程）

用户「新建流程 / 推荐用哪套 / 给这站配流程 / 复制某流程改成自己的」：

| 步骤 | 能力 | 条件 / 判据 |
|---|---|---|
| 1 | 读上下文 | `~/.weline-ops/registry.json` + `money-model.yaml` + `persona-ref.md` + `gaps.md`（缺降权）|
| 2 | `flow_template.rb recommend --site <d>` | 用户没指定模板 → 给 top-3（每条带 why/gaps/fit）；**问后物化** |
| 2' | `flow_template.rb list` → `show <id>` | 用户要自己挑 → 列清单再选 |
| 2'' | `_base.tpl.yaml` 手写 | 内置都不合适 → 从零建 org/project 模板 |
| 3 | `flow_template.rb instantiate --tpl <id> --site <d> [--org]` | 用户拍板后 → 写 `sites/<d>/flows/<id>.yaml` + README + 并 gaps；**不排程不跑** |
| 4 | 用户确认排程 → 改 `automation.yaml` | 物化后如需定时 → 用户显式确认才写 cron |

**判据**：已有 `flows/<id>.yaml` → 默认拒绝（需 `--force` 备份覆盖）；模板 `workflows[].path` 必须可解析（validate）；
改 `override_points` 白名单外的东西 → 必须 fork 新 tpl_id。产物归档 `~/.weline-ops/sites/<domain>/flows/` + 组织模板 `~/.weline-ops/orgs/<org>/flow-templates/`。


---

## 3b. 营销计划状态机（plan-orchestrator 内核 · 补「分析完不落地」）

用户「做营销计划 / 跑营销计划 / 增长复盘」或任一站点进入增长态：读 `~/.weline-ops/sites/<domain>/marketing/` 台账状态决定下一步。

| 步骤 | 能力 / 产物 | 前置缺口判定 |
|---|---|---|
| 1 | `marketing/inputs/persona-ref.md` | 画像缺失/>30天 → site-daily-ops P0b 补采 |
| 2 | `marketing/inputs/psych-profile.json` | 需求心理缺失 → deep-research §3 补采 |
| 3 | `marketing/inputs/keywords-ref.json` | 词库缺失/>7天 → keyword-miner 重建 |
| 4 | `marketing/plan.yaml` | 无 → `marketing-plan-build`；有但 >90天 或换套路 → 重建 |
| 5 | `marketing/weeks/<W>.yaml` | 本周槽缺失 → 从 plan.yaml 拆周 |
| 6 | `marketing/runs/<date>-cycle.md` | 距上次检查 ≥7 天 → `marketing-cycle` 跑检查+派工 |
| 7 | `marketing/inputs/gaps.md` | 未解决阻塞级 → §User actions 对话提示用户 |

**判据**：plan.yaml 每 slot 有 kpi+actions+verify+kill；cycle 逐槽给 keep/scale/fix/kill；
连续 2 期未达 kill 线 → 强制 fix/kill；缺口导致无法测 kpi → `blocked_by_gap`，禁假装推进。
**缺什么找用户要**：GSC/GA4/ESP/支付/账号/预算 → gaps.md + 对话显式提示。画像/计划/检查全归档 `marketing/`。

---

## 4. 营销/决策路由

| 用户意图 | 能力域 |
|---|---|
| 定价/变现/商业模式 | `decision/business-model` + `marketing/pricing` + `marketing/monetization-strategy` |
| GTM/发布/获客 | `marketing/gtm-saas` / `launch-strategy` / `cold-email` / `community-marketing` |
| 留存/付费墙 | `marketing/churn-prevention` / `paywalls` |
| 公关/危机 | `marketing/public-relations` |
| A/B 实验/复盘指标 | `marketing/ab-testing` + `metrics/aarrr-website-metrics` |
| 落地页/站审计 | `marketing/saas-landing-page` / `website-audit` |
| 品牌物料 | `brand/logo-creator`/`banner-creator`/`domain-hunter` |

---

## 5. 日更三源连接状态（借框架 Lane 思想）

框架 `Weline_Ops` 的 Lane 车道（Seo/Social/Visitor/Content/Site/Growth/Promotion/Acquisition）思想：**每日汇总各域连接健康**。文档化实现——每日运营时检查三源：

```
每日三源连接检查（GSC / GA4 / 社媒账号）：
  GSC 已连接且可拉数 → 用实测；未连接 → 标 data_gap，改站外 SERP 取证
  GA4 偶发失败 → 隔几分钟重试一次再判 blocked
  社媒渠道 authorization.daily_social_publish=true 且预检 pass → 可发布；否则只列缺失项，不发布（fail-closed）
```

详见 `references/workflows/site-daily-ops.yaml`（每日运营闭环）。

---

## 6. 审批闸门 + interrupt+resume 状态快照（借框架 awaiting_approval + LangGraph interrupts）

### 6.1 审批闸门硬规则

- **外发类动作**（社媒发帖、冷邮件、付费、改主题）默认 `awaiting_approval`，**必须 human-in-the-loop 显式 yes** 才执行。
- simulate 模式：只产 `would_do` + `artifact_preview`，不真发。
- formal 模式：仅执行 `decision_record` 已批准项；改完自上线+自验收（见 `references/owner-operate-ship-accept.md`）。

### 6.2 interrupt+resume 快照语义（借鉴 LangGraph interrupts）

审批触发时**不要从头重跑**——dump 完整 state 快照，批后从快照续跑。

**目录结构**：
```
~/.weline-ops/sites/<domain>/state/pending_approval/<ticket_id>/
├── snapshot.yaml           # 当前状态机位置 + 已完成步骤 + 中间产物引用
├── artifact_preview.md     # 给用户审阅的产物预览
├── resume_token            # 唯一 token，批准时核对
└── approved_at.yaml        # 批准时写入：who/when/note
```

**流程**：
1. 状态机执行到需审批步 → dump `snapshot.yaml` 含 `current_step + completed_steps + intermediate_artifacts` → 写 `artifact_preview.md` → 生成 `resume_token` → 状态置 `awaiting_approval`
2. 通知用户审批（report-money-front 格式）
3. 用户批准 → 写 `approved_at.yaml` → **从 snapshot.yaml 的 `current_step` 续跑**，不重跑已完成步
4. 用户拒绝/超时 → 状态置 `rejected`/`expired`，整个 ticket 关闭（不留僵尸）

**禁止**：批准后从步骤 1 重新跑一遍——那等于丢弃用户的中间劳动。

---

## 6.3 per-tool approval 粒度（借鉴 n8n/Zapier）

审批不挂在流程段，挂在**具体能力**上。capability markdown frontmatter 可加：

```yaml
approval: required | auto | conditional
```

| 默认档位 | 适用能力 |
|---|---|
| `required` | 外发（社媒发帖/外链请求/邮件）、付款、删除、改主题、改线上配置 |
| `conditional` | 内容发布到线上（视站点 authorization）；价格/库存修改 |
| `auto` | 读取、分析、画像、调研、抓取、内部文档生成 |

`catalog` 查不到 `approval` 字段时，默认 `required`（fail-closed）。

---

## 7. evaluator-optimizer 闭环（借鉴 Anthropic building-effective-agents）

**所有内容产出类 capability**（SEO 文/社媒帖/营销文案/落地页/博客）产出后**强制挂 R_supervisor 评审**，不通过回炉，替代单次产出。

```
generate (R7_content) → evaluate (R_supervisor) 
                          ├── pass → 进下一步
                          └── fail → 反馈 + 回 generate（最多 3 轮）
                                       3 轮不过 → 标 `eval_stuck` 进人工
```

**评审维度**（R_supervisor 用 lint 清单卡控）：
- 无 AI slop 泛词（"delve into" / "in today's fast-paced world" / "revolutionize" 等黑名单）
- 有第一人称细节 / 真实数据点 / 具体案例
- 符合 brand-profile.md 调性
- 关键词自然植入（SEO 文）而非堆砌
- CTA 明确不突兀

**evaluator 必须独立于 generator**——禁止同一角色自产自习（REQ-089 修复经验）。

---

## 8. ship vs build 反失衡警报（借鉴 Reddit 实战复盘）

**经典死法**：54 drafts / 1 published；294 content slots planned / 31 shipped。
**警报规则**：

```
每周末/每周复盘时统计：
  unshipped_count = 已生成但未发布的内容数
  shipped_count    = 已发布的内容数

if unshipped_count > 10:
  触发 ship_mode_alert
  → 暂停新内容生成
  → 状态机强制切到发布/分发/收款步
  → 直到 unshipped_count < 5 才恢复正常
```

**目的**：防止状态机陷入「扫描→生成→扫描」的内循环。ship 动作（发布/分发/收款）必须显式占位。

---

## 9. caps in code + DOM verify（借鉴 Reddit 实战 + WLS 自我封禁经验）

**速率限制写进 skill 代码不是 prompt**：

| 能力 | 硬上限（in code） |
|---|---|
| 社媒发帖 | 每平台每日 ≤3 条，间隔 ≥30 分钟 |
| 社媒互动（点赞/评论/关注） | 每日 ≤20 connects / ≤40 DMs / ≤80 views |
| GSC/GA4 API 调用 | 间隔 ≥5s，并发 =1 |
| 站点 curl | 间隔 ≥5s，循环禁（详见用户 memory 的 WLS 防自我封禁规则） |

**DOM verify after action**：
任何浏览器/自动化动作后必须验证 DOM 真变了。`"成功"` 上报但什么都没发出去 = 失败。
- 发帖：必须看到帖子出现在 timeline/feed
- 表单提交：必须看到确认页/成功提示
- 删除：必须看到条目从列表消失

**human-pacing**：社媒自动化必须模拟人节奏——随机延迟、不规则间隔、单日上限——不是机器人节奏。

---

## 10. workflow chain 菜谱层（借鉴 Illyism/seo-skills）

在状态机之上加一层「命名链」——**用户一句话触发，不用每次重拆**。

```
~/.weline-ops/sites/<domain>/playbook/chains/<chain-name>.yaml
```

### 预设 chain（首批）

| chain 名 | 触发口令 | 步骤序列 |
|---|---|---|
| `ship-a-post` | 「发一篇博客」/「ship a post」 | demand-scan(site-daily-ops P1: research/reddit+last30days) → keyword-miner → seo-writer → evaluator → ego-publish → social-repurposing → ego-social-publish |
| `win-buyers-leaving-competitor` | 「抢竞品流量」 | competitor-analysis → reddit-serp → demand-scan(research/reddit+last30days) → seo-writer → evaluator → parasite-and-pr |
| `weekly-ship-report` | 「周复盘」 | ops-reporter → social-analytics → drift-watcher → archive → weekly-report |
| `rescue-zero-traffic` | 「救无流量页」 | inventory → onpage-doctor → verifier → fix-loop |
| `launch-new-cluster` | 「开新词集群」 | keyword-miner(cluster) → content-planner → 5x ship-a-post → internal-linking |

### chain schema

```yaml
name: ship-a-post
version: 1
trigger_phrases: ["发一篇博客", "ship a post", "发博客"]
steps:
  - id: demand
    capability: research/reddit+last30days    # 注：seo/demand-miner 不存在（历史死链），需求扫描走 site-daily-ops P1
    input: { site: "{domain}", count: 5 }
  - id: keyword
    capability: seo/keyword-miner
    input_from: demand.pain_points
  - id: write
    capability: content/seo-writer
    input_from: keyword.top_keyword
  - id: eval
    capability: R_supervisor
    input_from: write.draft
    evaluator_loop: true
    max_iterations: 3
  - id: publish
    capability: ego-browser
    input_from: eval.approved_draft
    approval: required    # ← per-tool approval 粒度
  - id: social
    capability: social/cross-platform-repurposing
    input_from: publish.url
  - id: social_publish
    capability: ego-browser
    input_from: social.variants
    approval: required
on_failure: halt_and_report
on_approval_pending: dump_snapshot   # 接 §6.2
```

### chain vs 状态机 vs 临时编排

- **状态机**：缺口驱动，自动决定下一步（扫描台账）
- **chain**：菜谱驱动，用户口令触发（明确知道要做什么）
- **临时编排**：一次性，听完即弃

三者互补不冲突。chain 内部每步仍遵守状态机的证据/审批硬规则。

---

## 12. red-team 决策闸门嵌入 + skill/command 分层 + proof-kb 闸

### 12.1 red-team 进闸门（借鉴 pm-skills）

decision_record 进入 `approve` 裁决**之前**，满足任一条件必须先过 `capabilities/decision/red-team`：

- ≥500 元支出或 ≥3 天投入
- 改站/改价/改渠道的不可逆动作
- `red_ocean=mid|high` 但仍拟批准
- 同一方向连续 2 周无进展后的在行方案

流程：`红队攻击 → survives / survives_with_patch / killed → survives* 把风险写进 conditions[] 监控，killed 改 reject 归档 decisions.md`。
红队票本身走 ticket-contract；**攻击者子智能体 ≠ 方案作者**（对齐执行人≠验收人）。

### 12.2 skill 原子 vs command 编排链（显式分层 · 细则在 references/load-map.md）

- 原子能力登记在 skill-catalog.yaml + role-tree.yaml；编排链登记在本文 §10 + workflows/*.yaml（两处必须同步）。
- 原子能力内部禁止再编排其他原子（套娃 = 架构腐化）；chain 每步产出必须落盘可审计。

### 12.3 proof-kb 强制拉取（细则在 references/proof-kb.md）

所有 drafting 类节点（content/*、social/*-writer、marketing/saas-landing-page）在状态机中执行前，
先拉 `~/.weline-ops/kb/cards/` + 站点级 kb：数字/承诺/事实只引用卡片，无卡即停（写通用表述或先建卡）。
新站冷启动状态机加一道闸：**首批 kb 卡（≥3 张）未建 → content 排产不得启动**（fail-closed）。

---

## 11. 无人值守接口（预留 · 本次不实现）

> 现状（继承 my-opc-os 2026-11-02 实测）：定时器**只出票不执行**，本机没有可被 launchd 拉起的 headless 入口。「无人值守自动跑完整闭环」当前**不成立**；执行者是宿主原生会话。

未来升级真无人值守需要补：
1. **headless agent 入口**——出票即执行（不需宿主会话在线）。
2. **生图凭证**——`~/OPC/secrets/gemini-api-key` 或只做图文。
3. **每轮 `obc_accept` 自动裁决**——完成票自动 pass/fail 判定。

接口预留：当宿主检测到存在可 headless 执行的 runner 时，把本契约的状态机交给 runner 消费；当前一律由宿主会话按本契约手动/半自动驱动。
