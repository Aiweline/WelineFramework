---
name: aarrr-website-metrics
description: >
  Website AARRR (pirate metrics) scorecard for one-person companies running
  sites/projects via OPC. Use when weekly ops, growth review, funnel, acquisition,
  activation, retention, revenue, referral, or 「指标台账」. FORBID inventing
  traffic/CVR/revenue — use n/a or measured only. Triggers: AARRR, 海盗指标,
  漏斗指标, weekly metrics, OPC metrics.
---

# aarrr-website-metrics — 网站海盗指标台账

## 目的

给 **OPC 正在运转的网站项目** 一张可周更的 AARRR 表，驱动「指标 → 实验 → 复盘」。  
站点是项目；本技能产出 **数字台账**，不改站（改站走 formal + Weline MCP）。

## 硬规则

1. **禁止造数**：没有测量就写 `n/a` + `source: none`；不得编造 UV/CVR/MRR。  
2. 每格尽量带：`value` · `as_of` · `source`（探针/分析/支付后台/柜内）。  
3. simulate：可填已测探针 + 其余 n/a；formal：对接真实分析/支付后再更新。  
4. 与 `revops` / `solo:revenue` 配合：本技能管 **指标定义与填表**；漏斗阶段定义仍可在 revops。

## 五段（网站版）

| 字母 | 含义 | 网站常见度量（示例） |
|------|------|----------------------|
| A · Acquisition | 获客 | sessions / organic clicks / referral（无则 n/a） |
| A · Activation | 激活 | 到达关键页（如 r1 PDP）/ 注册（若有） |
| R · Retention | 留存 | 回访 / 邮件打开（若有） |
| R · Revenue | 变现 | paid_count / revenue / checkout_starts |
| R · Referral | 推荐 | 分享 / 评价 / 外链提及（弱信号） |

## 产出

目录：`{opc_root}/dispatch/<run_id>/` 或 `{opc_root}/metrics/`（站=`{local_path}/opc`；框架仓=`dev/opc`；禁仓库根 `opc/`）

1. `aarrr_scorecard.json` — 机器可读  
2. `aarrr_scorecard.md` — 人读表  
3. `experiment_log.md` — 本周最多 1～3 个实验（假设/动作/成功标准/结果）

## JSON 骨架

```json
{
  "site": "playinginchina",
  "as_of": "ISO-8601",
  "mode": "simulate|formal",
  "acquisition": {"value": null, "unit": "sessions", "source": "none", "note": "n/a"},
  "activation": {"value": null, "unit": "pdp_views_r1", "source": "none"},
  "retention": {"value": null, "unit": "return_7d", "source": "none"},
  "revenue": {"value": 0, "unit": "paid_count_14d", "source": "none", "note": "checkout not live"},
  "referral": {"value": null, "unit": "mentions", "source": "none"},
  "north_star": "paid_count",
  "blockers": ["no analytics wired", "no checkout"]
}
```

## 周节奏（与 weekly-ops 对齐）

1. 填/更新 scorecard（真测能填则填）  
2. 只选 **1 个** 主实验服务 north_star  
3. 复盘写入 `experiment_log.md`（结果为空也要写「未跑」）  
4. 交决策官：hold / 改优先级 / 升级 product-analysis  

## Done when

- 五段均有行（可为 n/a）  
- north_star 明确  
- 本周实验 ≤3 且可判定成功标准  
- 无伪造流量/收入数字
