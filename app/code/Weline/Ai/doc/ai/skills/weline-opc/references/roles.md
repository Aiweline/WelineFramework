# 角色摘要（人读）

**机器权威**：`role-tree.yaml` + `skill-catalog.yaml`（去留/别名以 catalog 为准）。

```text
OPC（总调度）
├── CORP
│   ├── R_supervisor 5min监督 → verifying, aarrr, firecrawl（本站→站外→再优化）
│   ├── R0_context 秘书 → solopreneur-context
│   └── R12_archive → archive, local-vault [, firecrawl-parse]
├── INTEL
│   ├── R1_research → firecrawl-search/scrape [, map/monitor], analyst-research [, brief-generator]
│   ├── R2_verify → verifying, local-vault
│   ├── R3_demand → reddit [, requesthunt/twitter/producthunt]（多需密钥）
│   ├── R_social_listen 舆情监控官 → social（listening/打分/互动机会）, firecrawl-search/scrape/monitor, verifying [, public-relations, competitor-analysis, reddit, twitter, brief-generator]
│   │     定期（周 + 按需）：画像对齐 → 站外提及 → 核验 → 主题/情绪 → crisis/watch/opportunity → 交接运营；只读、禁造数
│   └── R_domain_explore → internet-money-domain-explore + firecrawl + verifying
├── DECIDE
│   └── R_decision → monetization-strategy, business-model, before-you-build,
│                     pricing, decision-playbook
│                     [, paywalls, strategic-review, wayfinder]
│                     ※ pricing-strategy / ai-seo 已合并为 alias（tombstone），不双派
└── BUILD
    ├── R4_product → gtm-saas, solo:offer|onboard
    ├── R5_site → website-audit, saas-landing-page
    ├── R6_seo → seo-site-profiler + seo-keyword-miner（词库统一层）；FCDC→fcdc-seo-operations；optional: seo-programmatic / seo-backlinks-doctor / competitor-analysis / seo-technical-doctor / seo-onpage-doctor
    ├── R7_content → content-strategist, copywriter, social-domain（optional: seo-writer）
    ├── R7_ugc → ugc-aggregation（reddit / firecrawl-scrape 内部调度；optional: requesthunt）— E-E-A-T 体验信号，禁编造游客发言
    ├── R_social_accounts → media-social（开号 + 两边台账；optional: social-domain）— 密码只进 credentials/
    ├── R_social_publish → ego-browser（唯一发布执行通道：ego_doctor→ego_recall→ego_run→收口 keep:false）｜optional: social-domain — 无 authorization.daily_social_publish=true 不发布；Postiz 通道已停用
    ├── R8_growth → launch-strategy, aarrr-website-metrics [, marketing-ideas/plan, ab-testing, community-marketing, solo:leads/revenue, cold-email, churn]
    ├── R9_sales → sales-enablement, revops [, aarrr 协同]
    ├── R10_brand → domain/logo/banner（按需）
    ├── R11_ops → solo:support|books|tax|time
    └── R_obc_pm → obc-project-manager（业务需求包 → Team:项目经理:；双层验收）
```

**不进树**：`grid` / `masonry` / `prototype` / `add-new-opc-skill` / `skill-name`（见 catalog `out`/`meta`）。

框架改站：Weline MCP + **工程 Team:项目经理:**；OBC 侧由 **R_obc_pm** 整理需求并业务验收，不代替工程 PM。

**每日站点自动运营**（`opc-site-autopilot` + `workflows/site-daily-ops.yaml`）：不新增角色；按阶段复用
R0_context（上下文）→ R1_research / R3_demand / R2_verify（5 痛点）→ R7_content / R2_verify（5 篇博客）
→ R2_verify / R6_seo（GSC/GA4 与洞察）→ R_supervisor（证据门禁）→ R_decision（改站裁决）
→ R_obc_pm（技术调整交接 + OBC 验收）→ R12_archive（归档）。

**每日站点社媒发布**（`workflows/site-daily-social.yaml` + 站级 `opc/daily-social/config.json`）：新增 `R_social_publish`；
按适配器分派 `R_social_publish`（默认 `ego-browser` 直接用 ego 操作官方渠道；站级 playbook 只提供内容规范与渠道清单）
→ R7_content（文案）→ R2_verify（逐渠道公开核验）→ R_supervisor（证据门禁）→ R_obc_pm（收口）。
授权 fail-closed：`authorization.daily_social_publish` 非 true 一律只列缺失项、不发布。
