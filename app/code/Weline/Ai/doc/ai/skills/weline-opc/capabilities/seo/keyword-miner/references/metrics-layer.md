# 指标层 · 真实免费数据源与价值打分（v2）

> 本文件回答两件事：**① 长尾词的价值凭什么判断（不许拍脑袋）；② 每个数字从哪个免费通道来、什么时候取的。**
> 采集执行人：OPC **数据分析师 R_data**（见 `role-tree.yaml`）；消费人：`R6_seo`（出词表/布局）、`R2_verify`（核数）。
> 产物：`opc/seo/evidence/metrics.json`（唯一指标真相）。

## 1. 通道总表（全部免费，实测 2026-10-30）

| 通道 | 拿什么 | 成本 | 证据 | 实测 |
|---|---|---|---|---|
| Google Autocomplete | 补全命中/排名/广度 | 无钥 | Measured | ✅ HTTP 直连 |
| Bing Autosuggest | 同上（第二引擎，算法不同） | 无钥 | Measured | ✅ `api.bing.com/osjson.aspx` |
| YouTube Suggest | 同上（看视频/教程需求） | 无钥 | Measured | ✅ `ds=yt` |
| Amazon Suggest | 同上（**电商购买回路**，最有商业价值） | 无钥 | Measured | ✅ `completion.amazon.com/api/2017/suggestions` |
| Google Trends | 12 个月相对兴趣（0–100）、趋势方向、相关查询 top/rising | 无钥（需浏览器） | Measured | ✅ 页面内 fetch 三个端点 |
| Wikipedia Pageviews | 话题关注度（月浏览量，绝对值） | 无钥 | Measured | ✅ Wikimedia REST |
| Google SERP | top10 域名、related、PAA、AI Overview、广告位、我方位置 | 无钥（需浏览器） | Measured | ✅ 见 tool-ladder §3 |
| GSC | 自有站 impressions/clicks/CTR/position（28d/90d） | 需登录 | Measured | ⚠️ 登录态未实测 |
| DataForSEO / Ahrefs / Semrush | 真实搜索量、难度、CPC | 付费/注册 | Measured | ❌ 无钥，本链路不依赖 |

**红线**：这些通道都给不出「绝对月搜索量」。`volume` 一律 `null` + `Unknown`；
排序用 demand / competition 代理指标，**禁止**把 Trends 指数说成搜索量，也禁止编「月搜 N」。

## 2. 指标采集（R_data 执行）

```bash
SEO=<local_path>/opc/seo
# ① Python 免费通道：4 引擎补全证据 + 维基关注度（前 N 个候选，含种子词）
python3 ~/.agents/skills/seo-geo/scripts/seoops.py enrich --locale en-us --limit 40 --out $SEO
# ② 浏览器通道（ego）：Trends / SERP / GSC → 落 JSON，再并入
python3 ~/.agents/skills/seo-geo/scripts/seoops.py metrics-ingest --file $SEO/evidence/metrics-browser.json --out $SEO
# 或一次性合并
python3 ~/.agents/skills/seo-geo/scripts/seoops.py enrich --limit 40 --browser $SEO/evidence/metrics-browser.json --out $SEO
```

`enrich` 产出 `evidence/metrics.json`，每个词一段：

```jsonc
{
  "keywords": {
    "hanfu dress": {
      "observed_at": "...",
      "google":  {"breadth": 10, "hit": true, "rank": 1, "sample": ["..."], "source": "google-suggest", "label": "Measured"},
      "bing":    {"breadth": 21, "hit": true, "rank": 1, ...},
      "youtube": {"breadth": 10, "hit": true, "rank": 1, ...},
      "amazon":  {"breadth": 0,  "hit": false, "rank": null, ...},
      "wikipedia": {"term": "Hanfu", "avg": 17145, "last_month": 15248, "months": 12, "source": "wikimedia-pageviews"},
      "trends": {"avg": 39, "max": 100, "trend_direction_pct": -24,
                 "related_top": [["chinese hanfu", 100]], "related_rising": [["mens hanfu dress", 140850]],
                 "source": "google-trends", "label": "Measured"},
      "serp": {"top_domains": ["fashionhanfu.com", "en.wikipedia.org", "amazon.com", "..."],
               "features": ["related_searches", "ai_overview"], "our_position": null},
      "gsc": {"impressions": 0, "clicks": 0, "position": null, "window": "28d"}   // 有登录才有
    }
  },
  "channels": {"google_suggest": {"available": true}, "gsc": {"available": "login"}}
}
```

浏览器通道的抓取配方（Trends 三个端点、SERP、GSC）见 `tool-ladder.md` §3/§4；GSC 未登录就**别写数字**，只在报告写「无 GSC 数据」。

## 3. 需求强度 demand（0–1，加权、缺项自动重分配）

```text
trends 指数 0.30   ← avg(0-100)/100
google 补全 0.18
amazon 补全 0.12   ← 电商回路最强商业信号
youtube 补全 0.08
bing 补全   0.08
wikipedia   0.24   ← avg 月浏览量 / 50000 封顶
GSC 曝光    有则：demand = 0.5×代理需求 + 0.5×min(impressions/2000,1)
```

引擎补全折算规则（`engine_demand`）：

| 补全状态 | 得分 | 含义 |
|---|---|---|
| 命中且排名 1–3 | 1.00 | 该词本身就是高频补全（强需求） |
| 命中排名 4–6 | 0.75 | 中 |
| 命中排名 >6 | 0.50 | 弱但仍被搜 |
| 未命中但有补全 | 0.25 | 只是「可扩展」，不算需求 |
| 无补全数据 | 不计入（该权重按比例重分配） | Unknown |

## 4. 竞争强度 competition（0–1，越低越好；无 SERP 证据为 null）

```text
competition = min(1, 0.5×(大站占比) + 0.3×min(top域名数/10,1) + 0.2×min(广告位数/4,1))
大站 = amazon/wikipedia/etsy/walmart/aliexpress/ebay/temu/shein/reddit/youtube/pinterest
```

无 SERP 证据时按 0.6 中位估计，并在 `value.missing` 记 `serp`，报告写明「竞争未实测」。

## 5. 价值分（value，0–10）与分档

```text
value = (意图权重/3) × 10 × (0.5 + 0.5×demand) × (0.4 + 0.6×(1−competition)) × 缺口系数 × 长尾系数
缺口系数：missing 1.35 / partial 1.15 / thin 1.0 / covered 0.85
长尾系数：≥3 实词 1.1，否则 1.0
意图权重：transactional 3.0 / commercial 2.2 / informational 1.4 / navigational 0.6

分档：≥6.5 quick-win ｜ 4.5–6.5 growth ｜ <4.5 long-term
低需求闸门：trends 均值 <5 且无 GSC 曝光 → band=low-demand，**不进文章布局**（不是没机会，是先别投产能）
无指标：value=null，按先验打分并标 data_gap=true，进 keywords.json 但不许排在 quick-win 前面
```

## 6. 实测样例（changanhanfu en-US，2026-10-30）

| 词 | trends avg | 方向 | 结论 |
|---|---|---|---|
| hanfu | 56 | −9% | 核心头词，竞争高（wikipedia/amazon 占位） |
| hanfu dress | 39 | −24% | 需求在缩，但相关词 `mens hanfu dress` 暴涨（rising 140850） |
| wholesale hanfu | **2** | +396%（低基数噪声） | **判 low-demand**：兴趣几乎为零 → 不排产（此前靠「想」会把它当 B2B 机会） |

> 这一条就是「数据打脸想当然」的实证：没有 Trends/Wikipedia 数据时，`wholesale hanfu near me` 会被当成 quick-win；接上真实指标后它掉到 low-demand。

## 7. 数据缺口要写进报告（不许沉默）

每次交付必须给 `data_coverage`：

```json
{"keywords_with_metrics": 41, "keywords_total": 827, "with_trends": 6, "with_gsc": 0, "with_serp": 5, "ratio": 0.05}
```

缺口三档处置：
1. **ratio <0.2** → 只允许对已测词做排产，报告写「其余 N 词仅结构化先验，未作为本轮依据」；
2. **无 GSC** → 夹层词策略停用，报告写「无自有站实测数据」；
3. **无 SERP** → 竞争按中位估计，报告写「竞争未实测，quick-win 有误判风险」。
