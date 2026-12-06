# 技术调整闸门（硬 · OPC 运营每轮必裁）

OPC 每周/每次决策除「卖什么 / 唯一实验」外，**必须裁决是否要技术调整**。  
禁止只写运营节奏却漏掉「要不要动技术」。

权威消费方：`R_decision` → `week_decision.json` / `proposed_decision_record.json` → 总报告 § Tech adjustment。

## 字段（必填）

| 字段 | 类型 | 要求 |
|------|------|------|
| `tech_adjustment` | `none` \| `theme_only` \| `eng_handoff` \| `blocked_need_data` | **无技术工作 = 必须写 `none`**，报告写「技术调整：无」 |
| `tech_adjustment_why` | string | 一句话依据（为何 none / 为何要动） |
| `tech_adjustment_how` | string \| null | `none` 时为 `null`；否则写怎么改（主题路径 / 工程 handoff 范围） |
| `tech_adjustment_owner` | `opc` \| `R_obc_pm` \| `n/a` | `none` → `n/a`；theme-only 可 OPC formal；`app/code` → **必须** `R_obc_pm` |
| `tech_adjustment_items[]` | array | `none` 时 **空数组 `[]`**；有项时每项含 `id` · `surface`（theme\|checkout\|analytics\|other）· `why` · `how` · `blocks_money`（bool） |

## 判定启发式（给决策官）

问三句（对照 AARRR / H1 / 店面探活）：

1. **收钱路径是否被技术卡住？**（结账、履约深链、PDP CTA、维护 503、Worker Scope…）  
2. **本周唯一实验是否依赖改主题/改码？**（仅监控指标 → 通常 `none`）  
3. **是否仅为「更好看/扩库」而想改技术？** → 默认 **none**（不进本周技术槽）

| 情况 | `tech_adjustment` |
|------|-------------------|
| 路径已通、本周只持有测 paid / 只出文案 outbox | **`none`** |
| 仅改 `app/design/...` 或站柜文案且 theme-only | `theme_only`（须 formal 才执行） |
| 要动 `app/code` / 结账 / 支付 / 埋点基建 | `eng_handoff` → spawn `obc-eng-handoff` |
| 证据不足不知卡在哪 | `blocked_need_data` |

## 报告写法（硬）

总报告在 §Money 之后、§ Metrics 之前（或紧接决策结论）必须有：

```markdown
## § Tech adjustment（技术调整）

| 项 | 值 |
|----|-----|
| 技术调整 | **无** / theme-only / 需工程交接 / 证据不足 |
| 依据 | … |
| 怎么改 | 无则写「—」 |
| 归属 | n/a / OPC formal / R_obc_pm |
```

- **`技术调整：无`** 时禁止再列空的「建议工程做某某」清单冒充有工单。  
- 非 `none` 时 `how` 必须可执行（路径或 handoff 包指向）。

## 与双层验收

`eng_handoff` → `R_obc_pm` 出 `obc_eng_handoff.json`；工程 Team:项目经理: 技术验收后再回 OPC 业务验收。  
`none` / `theme_only` 不强制开工程 SESSION。
