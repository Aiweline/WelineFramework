# 长尾词效果监控合同（longtail-effect-monitor · 2026-12-08 建）

> 背景：用户裁决——「选品/挖长尾不是做完就完了，做了这些长尾词，要看到持续效果如何，每天汇报一次」。
> 本合同是**长期指标回路**：挖词（keyword-miner / 选品选品挖掘）→ 站内承接页发布 → **逐日监控四个效果信号** → keep/scale/fix/kill 裁决 → 回流排产。
> 禁止：造数、凭印象汇报「应该有效果」、只报一次就再也不看。

## 1. 监控对象注册表（SoT）

每站一份：`{local_path}/opc/seo/longtail-keywords.json`（或多站共用时 `~/OPC/longtail/<slug>.json`）。

```json
{
  "term_id": "brk-pads-shape-guide",
  "topic_cluster": "brake pads shape guide",
  "queries": [
    "apollo dirt bike brake pads shape",
    "pit bike brake pads ebc 032 equivalent"
  ],
  "landing_url": "https://www.fcdcmotor.com/<slug>/",
  "opportunity_source": "2026-12-08 longtail selection report #2",
  "first_seen": "2026-12-08",
  "status": "planned|published|active|scaled|fixed|killed"
}
```

- **新增长尾词/承接页时必须在同一 PR/同一轮次里注册**，没注册 = 该词不在监控内。
- `queries` 是簇的 2-5 个代表检索词，不要求穷尽；`**landing_url** 一个承接页为主（簇级监控，不做词级细拆）。

## 2. 每日四个效果信号（fail-closed，无数据写 n/a 禁编）

| 信号 | 数据源 | 判读 |
|---|---|---|
| **GSC 曝光/点击** | ego 已登录 GSC（**用 URL-prefix 资源** `https://www.<domain>/`，2026-12-09 实测 `sc-domain:` 资源当前账号无权限）；页面过滤必须用 **regex + slug**（`&page=~<slug>`，`+`包含匹配+全URL 会漏 `/de/` 等多语种变体），28d 窗口 | impressions>0 且增长 = Google 认可中；impressions=0 超 14 天 = 收录/索引问题 |
| **排名位置** | 同上（avg position） | position ≤20 = 进二页内，可推 CTR；position 无数据 = 未参与排名 |
| **询盘/转化** | `/get-quote/` 询盘记录（站点侧导出或人工日报）按 landing_url 来源 | qualified inquiry = 北极星；无 CRM 读数写 n/a |
| **收录状态** | GSC coverage 或 site: 探针 | not indexed >14 天 = 技术问题票 → `opc/tech/ledger.json` |

数据源优先级与台账参照 `hot-topic-and-analytics-channels.md`（GSC ego ✅，GA4 缺则站外/站内替代）。**任何一项取不到写 `blocked:<原因>`，禁止用估值填充。**

## 3. 每日汇报格式（§Money 前置）

```
## 长尾词效果日报 <date>
### Money scorecard（置顶）
- 本日长尾词带来的询盘数 / 样车预付数（无则 0，禁编）
### 逐簇四信号
| term | imp/clicks/pos (28d) | 收录 | 转化 | 裁决 |
### 裁决动作
- keep / scale（加内链/扩簇/上社媒） / fix（标题CTR、内容浅、未收录） / kill（90 天零曝光零点击）
### §User actions（仅当 blocked 项需要用户）
```

## 4. 周度裁决（与 marketing-cycle 对齐）

- 连续 7 天数据后做第一轮 keep/scale/fix/kill；之后每周一次并轨 marketing-cycle。
- **scale 动作**（表现好）：扩同簇卫星词、加内链、产对比/FAQ 内容。
- **fix 动作**（有曝光无点击）：改标题/meta；**有排名无收录、有流量无转化**：走 sop-four-phase Optimize 三通道归因。
- **kill**：90 天全零 → 页合并/301 或换承接角度，注册表标 killed 留档。

## 5. 与其他合同的关系

- **挖词侧**：`social-demand-mining.md` 产词 → 本合同注册监控。**产词不注册 = 断链**。
- **执行侧**：`sop-four-phase.md` Monitor&Sync 段覆盖技术巡检；本合同是**业务效果层**，两者互补不替代。
- **站点画像**：`site-persona.md` 北极星 = qualified B2B inquiries / sample prepaid，转化信号以此为准。
