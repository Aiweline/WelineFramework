# Evidence Labels（证据分级 · 唯一权威定义）

> 全 weline-ops 强制使用。任何产出 JSON 的 skill，其 evidence 字段必须遵守本规范。
> 来源：继承自 `seo-geo/references/output-contract.md` v1，扩展为全 ops 通用。

## 三级 evidence label

| label | 含义 | 允许出现的地方 | 禁止 |
|---|---|---|---|
| `Measured` | 通道/工具/API **真实返回**的数据 | 数值、排名、位置、覆盖状态、impressions、clicks、fan count | 用估算/经验值冒充实测 |
| `Estimated` | 由实测**派生**的二阶数据 | 词族规模、季节方向、难度分级、潜在流量 | 必须写 `evidence.note` 说明推导方式；不能不写推导过程 |
| `Unknown` | **无数据源** | 任何字段 | 用 `0` 或 `" N/A"` 占位（用 `null`）；禁止用「行业通常」「大概」「经验值」填数字 |

## 硬红线

1. **没数据源时 `null`，不是 `0`**。`volume=0` 意味着"有数据但这个词量为 0"，`volume=null` 才是"没有数据"。这两个语义完全不同。
2. **派生数据必须解释**。Estimated 字段必须配 `evidence.note` 写清楚推导逻辑（例：`"demand = suggest_breadth_total / 40，实测 4 个引擎 suggest 数"`）。
3. **数据时间戳必填**。`evidence.observed_at` ISO-8601 必填，超 7 天的数据要标注 `stale: true`。
4. **来源必填**。`evidence.source` 取值范围：`google-autocomplete` `bing-autocomplete` `serp-api` `gsc` `psi` `crux` `moz` `bing-webmaster` `common-crawl` `manual` `estimate` `unknown`。
5. **付费源缺失时禁写数字**。如果没有 DataForSEO/Ahrefs/Semrush/GSC 任一真实源，`volume`/`difficulty`/`cpc` 一律 `null` + `Unknown`。**踩过坑**：种子 `hanfu` 盲扫曾把 `how to make chinese dressing for salad` 写进词库，因为没正确标 off-topic + Unknown。

## 何时用哪一级

```
通频道直回 ──> Measured (例:autocomplete 返回"suggest_breadth: {google:10}")
                ↓ 加工
派生/分级 ──> Estimated (例:"demand 0.4,由 4 引擎 suggest 数 / 40 推出")
                ↓ 无源
无数据   ──> Unknown   (例:没有付费词库,volume=null)
```

## JSON 字段模板

```jsonc
{
  "evidence": {
    "label": "Measured",                // 必填,三选一
    "source": "google-autocomplete",    // 必填
    "observed_at": "2026-11-27T10:00:00+00:00",  // 必填 ISO-8601
    "stale": false,                     // 超过 7 天标 true
    "note": "..."                       // Estimated 必填,其他可省
  }
}
```
