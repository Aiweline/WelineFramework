# 站点优化 · 数据依据门禁（严重）

凡 **站点优化 / SEO / 内容改站 / 转化改版 / 主题文案** 动手前，必须先有可回查数据依据。  
禁止「凭感觉改站」「凭记忆竞对」。

## 取证顺序（硬）

```text
1) 本站数据（onsite）
   GSC / Analytics / AARRR 台账 / 站柜 opc 既有核验 / CRM·订单抽样 / 页面实测
        ↓ 不足或缺失
2) 站外数据（offsite）
   竞对页 scrape · SERP · 行业公开报告 · firecrawl / WebSearch（真搜真抓）
        ↓ 仍不足
3) need_more_data / blocked
   禁止 formal 改站；simulate 只写拟 query + 缺口，禁止伪造成绩
```

## 最低证据包（动手前）

落盘到本 run `dispatch/<run_id>/evidence/`（或票内引用路径）：

| 文件 | 何时必须 |
|------|----------|
| `onsite_metrics.json` | 有本站源则必写（可标 `coverage=partial`） |
| `offsite_signals.json` | 本站不足时必写（含 URL + `retrieved_at`） |
| `optimize_rationale.md` | 每次拟改前：改什么 → 哪条数据支撑 → 预期指标 |
| `evidence_gate.json` | 监督员签发：`verdict=pass\|fail` + 引用路径 |

`evidence_gate.json` 示例：

```json
{
  "verdict": "pass",
  "checked_at": "2026-10-15T12:20:00+08:00",
  "onsite": {"status": "partial", "paths": ["evidence/onsite_metrics.json"]},
  "offsite": {"status": "ok", "paths": ["evidence/offsite_signals.json"]},
  "allowed_actions": ["seo_title_fix", "faq_copy"],
  "blocked_actions": [],
  "reason": "本站 GSC 仅有品牌词；站外 SERP 补足非品牌意图后批准 FAQ"
}
```

## 禁止

- 无 `evidence_gate.verdict=pass` 却 formal 改主题/站柜/上线  
- 本站无数据又不去站外取证，直接「优化」  
- 用模型记忆冒充本轮 GSC/竞对数字  
- 把柜内旧报告当「本轮已取证」却不标 `cabinet` + 过期日  

## 与既有政策

- 外网真搜：`evidence-real-web.md`  
- 调用链：`dataflow-contract.md`  
- 监督节奏：`supervisor-5min.md`  
