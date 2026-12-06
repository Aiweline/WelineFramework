# 站点台账状态 Schema（weline-opc 状态机的事实源）

> 每个站点一份台账，跨领域共享，**是状态机驱动编排的输入**。
> 权威目录：`~/.weline-ops/sites/<domain>/`（domain 规范化：无 scheme、无 trailing slash、无 `www.`）

## 组织 / 流程目录（flow-template 接入层）

```
~/.weline-ops/
├── registry.json                # 站点注册表（keyed by domain）
├── orgs/<org>/flow-templates/   # 组织级流程模板（layer=org，inherits: system/<id>，多站共享定制）
│   └── <id>.yaml
└── sites/<domain>/
    └── flows/                   # ★项目级流程实例（flow-template instantiate 产出）
        ├── <id>.yaml            # 合并后的项目流程声明（layer=project，不跑不排程）
        └── <id>.README.md       # 人读接入说明（怎么跑/缺口/覆写点）
```

> 模板库权威在 `references/flow-templates/*.tpl.yaml`（system）+ 上述 org/project 位；schema 见
> `capabilities/flow-template/references/template-schema.md`。`flows/<id>.yaml` 存在=项目已接入该流程；
> 排程仍需用户在 `automation.yaml` 显式确认，物化不自动写 cron。

## 目录结构与状态文件

```
sites/<domain>/
├── profile/
│   ├── site-profile.json        # 站点画像（业务类型/市场/语言/受众/种子词）★状态机关键
│   └── screenshots/             # 首页/关键页截图
├── inventory/
│   ├── urls.json                # 全站 URL 清单
│   └── pages.json               # 逐页元数据
├── keywords/
│   ├── keywords.json            # 词库（意图聚类+优先级）★状态机关键
│   └── evidence/                # 挖词证据（autocomplete/SERP/PAA/GSC）
├── content/
│   └── content-plan.json        # 排产单（哪些词→哪些页→状态）★状态机关键
├── audit/
│   ├── technical-<date>.json    # 技术 SEO 审计
│   ├── onpage-<date>.json       # on-page 审计
│   ├── schema-<date>.json       # JSON-LD 审计
│   ├── backlinks-<date>.json    # 外链审计
│   └── geo-<date>.json          # GEO/AI Overview 审计
├── verify/
│   ├── assertions-<date>.json   # 词库覆盖+schema 机器断言（pass/fail）★状态机关键
│   └── drift-<date>.json        # SEO 回归 drift
├── social/
│   └── brand-profile.md         # 社媒品牌调性（写文案前必读）
├── marketing/                   # ★营销计划（plan-orchestrator 内核 · 见 references/workflows/marketing-plan-build.yaml + marketing-cycle.yaml）
│   ├── plan.yaml                # 计划真身（增长槽+钱效指标+kill 线，schema=capabilities/marketing/plan-orchestrator/references/plan-schema.md）★状态机关键
│   ├── plan.md                  # 人读摘要（由 plan.yaml 渲染 + 可选 marketing-plan 战略段）
│   ├── inputs/
│   │   ├── persona-ref.md       # 画像引用（不复制；as_of+run_id）
│   │   ├── psych-profile.json   # 需求心理（JTBD/痛点阶梯/objection）
│   │   ├── keywords-ref.json    # 增长词切片（引 keywords/keywords.json）
│   │   └── gaps.md              # ★缺什么找用户要（GSC/ESP/支付/账号/预算）+ 影响槽
│   ├── weeks/<yyyy>-W<nn>.yaml  # 本周任务槽（从 plan 90 天里程碑拆）
│   ├── runs/<date>-cycle.md     # 每轮检查记录（逐槽 verdict+落地+证据+下轮调整）
│   └── ledger.jsonl             # 计划执行流水（slot/action/owner/subagent/artifact/result）
├── playbook/                    # 站级专属 SOP（如 fcdc-seo-operations）
└── ops/
    ├── weekly-yyyyww.md         # 周/月复盘报告
    └── ledger.json              # 操作流水（什么时候做了什么）★状态机关键
```

## 状态字段约定（每个 JSON 顶层必须有）

```json
{
  "_meta": {
    "domain": "example.com",
    "capability": "seo-keyword-miner",
    "updated_at": "2026-11-27T10:00:00+08:00",
    "status": "done | partial | failed | stale",
    "evidence_level": "measured | estimated | unknown"
  }
}
```

## 硬规则（继承 _shared/output-contract.md + evidence-labels.md）

1. **证据三级**：Measured（真实 API/工具返回）/ Estimated（推算）/ Unknown（无数据写 `null`，**禁止写 0**）。
2. **不编数字**：粉丝数/排名/流量/impressions/搜索量/difficulty 必须真实来源；无付费源时**禁止凭经验填数字**。
3. **多站点不串**：读写前必须确认目标 domain，禁跨站混数据。
4. **registry.json**：`~/.weline-ops/registry.json` 记录所有站点元数据（domain/local_path/约束）。新站先注册再干活。

## 台账与框架仓的边界

- 站点台账 `~/.weline-ops/sites/<domain>/` = 该站运营的**唯一事实源**。
- 站点项目仓 `{local_path}/opc/` = 该站运转报告/任务单（沿用 my-opc-os 约定）。
- 框架仓 `dev/opc/` = 跨站/框架级调度产物。**禁止**仓库根 `opc/`。
