# 热话题发现 + 分析通道矩阵（agent 实测合同 · 2026-12-07）

> **地位**：`social-demand-mining`（挖需求词）与 `sop-four-phase`（Monitor&Optimize）的**通道侧合同**。
> 解决的核心病：workflow 里写着「社媒找热话题 + GSC/GA4/Trends」，但**没写清本机哪条腿真能跑**——
> 结果每天空喊，或把 blocked 通道当好的用、拿别站数据充数。
>
> 本文件是**机器实测快照**（每次大改通道后重测更新）。交付报告 `§Blocked` 必须引用本表的真实状态，
> 禁止把本表标 `blocked` 的通道写成「已取数」。
>
> 实测证据：`{local_path}/opc/evidence/channel-verify-20261207.json`。

---

## 0. 两件事，别混淆

| 目的 | 用哪个段 | 主通道 |
|---|---|---|
| **① 找最近的热门行业话题**（trend discovery：这周大家在聊什么） | 本文件 §1 | Trends + anysearch + Mastodon（+ ego Reddit） |
| **② 挖真实需求词写文章**（demand mining：买家用什么话在搜/抱怨） | `social-demand-mining.md` §1 | Reddit/FB/YouTube/Quora（+ anysearch 降级） |

热话题 ≠ 需求词。热话题喂**选题/内容日历/时事结合**；需求词喂**词库/排产/gap**。两者都做，但通道不同。

---

## 1. 热话题发现（trend discovery）

### 1.1 本机实测通道（2026-12-07）

| 通道 | 状态 | 怎么用 | 反爬/降级 |
|---|---|---|---|
| **Google Trends**（ego 浏览器） | ✅ 通 | ego 打开 `trends.google.com/trends/explore?q=<词>&date=today 3-m&geo=US`，读页内 related_rising / 子区域热度 | 唯一可靠趋势通道；`page.goto` 用 `waitUntil` 不是 `wait`；首调 taskSpace 有竞态，重试一次 |
| **anysearch**（magpie） | ✅ 通 | `mcp__magpie__anysearch__search` 直搜「<品类> trend 2026 / viral」拿媒体/社媒二手热点 | 宿主自带 web_search 额度耗尽时的主力替代 |
| **Mastodon 标签** | ✅ 通 | `curl https://mastodon.social/api/v1/timelines/tag/<tag>?limit=N` | 已内置 `opc-sentiment-collect.sh` |
| **Reddit** | ⚠️ 脚本 blocked / ego 可绕 | 脚本匿名 JSON 403；**ego 登录态打开 reddit.com 子版可读** | 不要靠匿名脚本；用 ego 打开真实帖子页 |
| **Bing web** | ⚠️ degraded | 可解析但相关性差（query 易被降级成噪声） | 只作补充，不单独依赖 |
| **YouTube** | ⚠️ 需 yt-dlp | `brew install yt-dlp` 后 last30days 可开；否则用 anysearch 搜视频标题 | — |
| **host web_search** | ❌ 常 blocked | grok free-usage 耗尽 / MiniMax 401 | 用 anysearch 替代 |
| **last30days** | ⚠️ 需 py3.12 | `python3.12 scripts/last30days.py`；系统 python3=3.9 不够 | 本机只通 HN/Polymarket/GitHub——**对消费/文化品类无相关性，不作主力** |
| **Bluesky / DDG** | ❌ blocked | — | 记 blocked，不硬闯 |

### 1.2 热话题开采合同（产出 `evidence/trend-check.json`）

```
对每个画像核心词（persona §3/§7）：
  1) ego → Google Trends：取 12 周 related_rising + 子区域热度 + 方向（rising/evergreen/declining）
  2) anysearch：搜「<词> trend 2026」「<词> viral 2026」取近月媒体/社媒热点，记 source_url + 日期
  3) Mastodon/ego-Reddit：取真实讨论帖（URL + 原话 + 时间），负面/争议信号是金矿
  产出每条：{topic, channel, source_url, quote, published_at, direction, fit(persona人群), retrieved_at}
```

- **时效闸**：`published_at` 超 30 天的只作背景，不进「本周热点」。
- **禁造热点**：无 source_url + 日期的「热点」= 编造，整条作废。
- **关联到选题**：每条热点标注可承接的 intent（informational/commercial/transactional），交 P1 合成痛点或 P2 选题。

---

## 2. 分析通道（GSC / GA4）

### 2.1 本机实测（2026-12-07）

| 通道 | 状态 | 怎么取 | 窗口/口径 |
|---|---|---|---|
| **GSC** | ✅ 通（ego 已登录） | ego 打开 `search.google.com/search-console?resource_id=sc-domain:changanhanfu.com`；读 概述/效果 的 impressions/clicks/CTR/position 与 query 表 | 7/28/90 天；GSC 隐私阈值会隐藏长尾，网页维合计可信、query 维可能 0，**不要把 0 点击当真相** |
| **GA4** | ❌ 本站 n/a | 浏览器里 GA4 只有 **FCDC** property（a394032501/p536804301），长安汉服无自有 property；生产首页 0 个 G-/GTM-/gtag 脚本（CSP 白名单含 googletagmanager 但页面未实际加载） | **禁把 FCDC 数据写进汉服报告**。要 GA4 必须先埋 measurement id + 建自有 property（工程/用户动作，见 §3） |

### 2.2 取数纪律

- **GSC 先读页面再抄数**：截图/文本证据带 `retrieved_at`；通道不可用写 `status=blocked+reason`，不阻塞其余通道。
- **GA4 不存在就写 n/a**：报告 `§Metrics` Acquisition/Retention/Referral 记 `n/a`，绝不填假 UV。
- **AARRR 大量 n/a 是正确状态**，不是失败——缺分析数据只能按「开发站/未接数据分析」运营，靠 GSC + 站外取证支撑内容决策。

---

## 3. 需要用户/工程才能补的通道（§User actions 固定项）

| 缺口 | 谁做 | 怎么做 | 影响 |
|---|---|---|---|
| GA4 无数据 | 工程/用户 | 生产 Visitor 配置或主题埋 hanfu 自有 property 的 `G-` measurement id | 有 GA4 后 AARRR 才能实测留存/转化 |
| Reddit 稳定采集 | 用户 | 配 OAuth/key；或维持每日 ego 登录态采集 | 影响 US/EU 消费者原话挖掘深度 |
| YouTube 评论 | 用户 | `brew install yt-dlp` | 解锁视频评论富矿 |

---

## 4. 硬禁令

1. **禁通道幻觉**：交付报告声称「已取 GSC/GA4/Trends」的，必须对应 `evidence/` 里的真实文件 + `retrieved_at`；本表标 blocked 的通道不得声称取到数。
2. **禁跨站数据**：GA4 浏览器里若只有别站 property，记 `blocked_property_mismatch`，绝不挪用。
3. **禁热话题无源**：无 source_url + published_at 的「热点」不进 trend-check。
4. **禁把 Trends 指数当搜索量**：Trends 是 0-100 相对兴趣，不是绝对搜索量（口径同 `keyword-miner/references/metrics-layer.md`）。
