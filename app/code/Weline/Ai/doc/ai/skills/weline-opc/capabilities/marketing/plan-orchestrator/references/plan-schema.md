# plan.yaml schema（营销计划机器真身 · v1）

> 权威字段定义。`plan-orchestrator` 与 `workflows/marketing-plan-build.yaml` / `marketing-cycle.yaml` 只认本 schema。
> 落盘位置：`~/.weline-ops/sites/<domain>/marketing/plan.yaml`。字段只增不删；改 schema 升 version 并同步本文件。
> 钱效指标口径继承 `capabilities/metrics/aarrr-website-metrics` 与 `_shared/evidence-labels.md`（Measured/Estimated/Unknown，禁写 0 冒充无数据）。

## 顶层

```yaml
plan_id: <domain>-<yyyymmdd>-v<n>
version: 1
domain: example.com
generated_by: plan-orchestrator
generated_at: 2026-12-01T10:00:00+08:00
generated_from:                    # 计划的输入溯源（缺什么写 null + gap 引用）
  money_model: seo-content-ecommerce          # 引用 money-model.yaml#model_id
  persona_ref: inputs/persona-ref.md          # as_of + run_id
  psych_profile: inputs/psych-profile.json    # 或 null（gap: psych-missing）
  keywords_ref: inputs/keywords-ref.json      # 引 keywords/keywords.json 切片
  site_audit: audit/technical-<date>.json     # 可空
horizon_days: 90
north_star:                        # ★ 全计划对齐的单一钱效指标
  metric: 月询盘数                 # 或 月订单数 / 月营收 —— 钱效，不是动作
  baseline: null                   # Measured 才填；无数据 null + Unknown
  target_by_day90: 30
  evidence: {label: Unknown, note: "转化链路未通，先以 capture 槽邮箱订阅为代理指标"}
kill_criteria:                     # 全局放弃线（来自 money-model.kill_criteria，可加站级）
  - 90 天收录页 < 30 或词库 TOP20 占位 = 0 → 暂停加内容，回炉技术/词库方向
  - 120 天零询盘 → 换套路或换品类（书面裁决）
slots: [ {...}, {...} ]            # 增长槽，见下
```

## 增长槽（slot）——计划的核心单元

```yaml
slots:
  - id: traffic-seo-longtail
    slot: traffic                  # traffic|capture|convert|retain|prove|amplify
    priority: primary              # primary|secondary|watch
    money_loop_stage: 进站          # 服务钱环哪一环（来自 money-model.money_loop）
    owner_role: R6_seo             # 主责角色（真子智能体执行）
    support_roles: [R_data, R2_verify]
    objective: 用高意向长尾痛点词拿自然点击，导到产品页
    kpi:                           # ★ 钱效指标（周期检查对照这个）
      leading:                     # 领先指标
        - {metric: 收录页数, baseline: null, target: 30, label: Unknown}
        - {metric: 词库 TOP20 占位词数, baseline: null, target: 5, label: Unknown}
      lagging:                     # 滞后/钱指标
        - {metric: 自然点击/28d, baseline: null, target: 500, label: Unknown}
    actions:                       # 本周可派工动作（每条可落到 workflow 节点）
      - {id: A1, desc: 挖/刷新词库 TOP 增长词, capability: seo/keyword-miner, output: keywords/keywords.json}
      - {id: A2, desc: 词→排产单, capability: seo/content-planner, output: keywords/content-plan.json}
      - {id: A3, desc: 写并发布 N 篇高意向页, capability: content/seo-writer, output: 公开 URL}
      - {id: A4, desc: 词覆盖+schema 断言, capability: seo/verifier, output: verify/assertions-<date>.json}
    cadence: daily                 # daily|weekly|biweekly
    verify_after_days: 28
    kill_if: 90 天 TOP20 占位 = 0
    evidence_policy: 禁造数；无 GSC → 代理指标 + gap

  - id: capture-email-inquiry
    slot: capture
    priority: secondary
    money_loop_stage: 建资产
    owner_role: R8_growth
    objective: 冷流量先收邮箱/询盘，转化链路未通期间积累可测资产
    kpi:
      leading: [{metric: 邮箱订阅数, baseline: null, target: 100, label: Unknown}]
      lagging: [{metric: 询盘数/月, baseline: null, target: 10, label: Unknown}]
    actions:
      - {id: C1, desc: 审计 footer/博客尾/询盘表单可达性(实测POST), capability: marketing/website-audit, output: marketing/runs/capture-audit.json}
      - {id: C2, desc: 上最小可行捕获面(mailto+UTM 或 ESP), capability: marketing/saas-landing-page, output: 公开 URL}
    cadence: weekly
    verify_after_days: 14
    kill_if: null
    gaps: [esp-missing, inquiry-endpoint-unverified]   # → inputs/gaps.md
```

## 字段约束（硬）

1. **north_star 必须是钱效指标**（询盘/订单/营收/转化率），**禁止**用「发文数/发帖数/粉丝总数」当 north_star。
2. **每个 slot 必须有 kpi + actions + verify_after_days + kill_if**——缺一 = 该槽不可执行，BUILD 段打回。
3. **kpi 每个数字带 label**（Measured/Estimated/Unknown）；Unknown 不填假 baseline（写 null）。
4. **actions[].capability 必须存在于 skill-catalog.yaml 且 status=core**（optional 须在 gap 里列依赖或用户批准）。
5. **priority 配比遵守 money-model**：seo 型套路 → traffic 为 primary；social 型 → amplify 为 primary；convert 永远至少 secondary（有流量没转化=死法）。
6. **gaps 与 inputs/gaps.md 双向对齐**：这里列的每个 gap id 在 gaps.md 有一条 user-action。

## 周任务槽（weeks/<yyyy>-W<nn>.yaml）

由 plan.yaml 的 90 天里程碑拆出，是**真正派工的粒度**：

```yaml
week: 2026-W49
from_plan: <plan_id>
slots_due:
  - slot_id: traffic-seo-longtail
    actions: [A3]                  # 本周做到哪几个动作
    spec: {posts: 5, keywords: [<TOP>], owner_page_band: quick-win}
    owner_role: R7_content
    deliverable: 5 篇公开 URL + 捕获 CTA
    check_next_cycle: 收录/占位/点击
  - slot_id: capture-email-inquiry
    actions: [C1]
    owner_role: R8_growth
    deliverable: capture-audit.json
user_actions:                      # 本周需要用户做的（从 gaps.md 拉）
  - {who: user, desc: 授权 GSC 资源, why: traffic 槽缺实测点击, eta: 5min}
```

## 与台账其它文件的关系

- `keywords/keywords.json` / `keywords/content-plan.json`：traffic 槽的**输入**（读，不回写权威词表）；
- `audit/*.json`：convert/prove 槽的缺陷输入；
- `verify/*.json`：验收断言，回流到 slot.kpi.leading 的 Measured baseline；
- `ops/ledger.jsonl` / `marketing/ledger.jsonl`：本轮执行流水；cycle 检查读它判断「计划动作是否真发生」。
