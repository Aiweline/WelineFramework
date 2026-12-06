# 推荐引擎（recommendation · 智能体按站点画像推荐模板）

> 用户说「推荐用哪套流程 / 不知道用哪套」时，智能体（R_flow_architect）按本规程给 **top-3 模板 + 理由 + 缺口**，
> 用户拍板后才 `instantiate`。推荐是建议，不是自动物化。

## 1. 取信号（按可用性，缺则降权 + 记 gap）

| 信号 | 来源 | 用途 |
|---|---|---|
| business_type / platform / active_ops_domains | `~/.weline-ops/registry.json` | 模板 `applies_when.business_type` 命中 |
| money_model.model_id | `~/.weline-ops/sites/<d>/money-model.yaml` | 主次流程（seo 型偏 marketing/site-daily；social 型偏 amplifier/sentiment） |
| 人群/变现/数据通道 | `{local_path}/opc/site-persona.md` §2/§5/§6 | 判断能否测 kpi、缺哪些数据 |
| 已存在的流程 | `~/.weline-ops/sites/<d>/flows/*.yaml` | 已建的不重复推荐（除非版本过期） |
| 缺口 | `marketing/inputs/gaps.md`、persona §9 | 模板 `requires_data/requires_gaps` 对照 → fit 降级 |
| 用户意图原话 | 对话 | 命中 `applies_when.intent` |

## 2. 打分（0–100，可解释）

```
score = 50
  + business_type 命中模板 applies_when.business_type      +20
  + money_model 命中模板 applies_when.money_model          +20
  + 意图关键词命中模板 applies_when.intent                  +25（多词命中至多 +30）
  + 模板 requires_data 全部可用                            +15
  - 每个缺失 data（GSC/GA4/ESP…）                          -10
  - 每个 requires_gap（账号/授权/支付）                    -8
  - 已存在同类项目流程且未过期                             -40（避免重复）
  （下限 0，上限 100）
```

## 3. 输出格式（硬 · 每条推荐必须可决策）

```yaml
site: <domain>
intent: "<用户原话>"
context_used: [registry, money_model, persona, gaps]   # 实际读到的
recommendations:
  - tpl_id: marketing-cycle
    rank: 1
    score: 88
    badge: 推荐            # 推荐 | 备选
    why: "seo-content-ecommerce 套路 → traffic 主槽；per-son §2 为研究型买家，需痛点内容导流；缺 GSC 但可用代理指标起步"
    gaps: [gsc-auth, esp-register]      # 落地前要补
    fit: needs_data        # ready | needs_data | needs_authorization | needs_gap
  - tpl_id: site-daily-ops
    rank: 2
    score: 71
    badge: 备选
    why: "已有日更授权则与 marketing-cycle 互补（计划→日更落地）；无授权则降为草稿"
    gaps: [daily_blog_publish 授权]
    fit: needs_authorization
  - tpl_id: weekly-ops
    rank: 3
    score: 64
    badge: 备选
    why: "周复盘槽，长跑必备；需 GA4 才能填 AARRR"
    gaps: [ga4-property]
    fit: needs_data
fallback_if_none: 从零（_base.tpl.yaml 手写 org/project 模板）
next: 用户选一个 → instantiate；可 multi-select 组合（如 marketing-cycle + weekly-ops）
```

## 4. 纪律

1. **必须问后物化**：推荐完停，等用户选；不自动 instantiate、不覆盖已有流程。
2. **理由要有画像依据**：每条 why 引用具体信号（money-model 哪条 / persona 哪节），禁空泛「很合适」。
3. **缺口透明**：gaps 与 fit 必须真实反映，不把「需补 GSC」的模板说成 ready 骗用户选。
4. **可组合**：marketing-cycle（计划）+ weekly-ops（复盘）/ site-daily-ops（日更落地）常组合，允许用户多选；组合时提示相互依赖。
5. **全不匹配**：建议从零（_base），并说明「为什么内置都不够」（哪个维度缺），把用户真实需求登记为候选新模板。
