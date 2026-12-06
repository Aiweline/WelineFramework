# 工具阶梯 · 哪条通道真能出词（按可用性排序）

> 顺序原则：**先跑免费且可复现的通道，付费通道只是加速，不是前提。**
> 每次开工先 `python3 seoops.py probe --site <站点> --out <opc/seo>`，用 `capability.json` 决定本轮用哪几档；`usable_now` 里没有的通道不许假装有数据。

## 0. 通道总表

| 档 | 通道 | 要钥? | 能拿到什么 | 证据标签 | 本机实测（2026-10-30） |
|---|---|---|---|---|---|
| T0 | Google Autocomplete HTTP | 否 | 真实搜索建议（长尾、疑问句、比较词） | Measured | ✅ 通（中英文都出词） |
| T0 | **Bing Autosuggest** | 否 | 第二引擎补全（算法不同，交叉验证需求） | Measured | ✅ `api.bing.com/osjson.aspx` |
| T0 | **YouTube Suggest** | 否 | 视频/教程需求（`ds=yt`） | Measured | ✅ 通 |
| T0 | **Amazon Suggest** | 否 | **电商购买回路**（最有商业价值）：谁在 Amazon 上搜什么 | Measured | ✅ `completion.amazon.com/api/2017/suggestions` |
| T0 | 站点 sitemap | 否 | 站内资产：URL/类型/locale/slug/title | Measured | ✅ 通（注意 CF：默认 UA 会 403，必须浏览器 UA） |
| T1 | **Google Trends（浏览器内 fetch）** | 否 | 12 个月相对兴趣 0–100、趋势方向、相关查询 top/rising | Measured | ✅ 通（见 §4；curl 直连会 429） |
| T1 | **Wikipedia Pageviews** | 否 | 话题关注度（月浏览量，绝对值） | Measured | ✅ Wikimedia REST |
| T1 | ego 浏览器 + Google SERP | 否 | top10 域名、related、PAA、广告位、我方位置 | Measured | ✅ 通（见 §3） |
| T1 | ego 浏览器 + GSC | 需登录 Google | 28/90 天 queries：clicks/impressions/CTR/position，夹层词（pos 5–20） | Measured | ⚠️ 需登录态，`ego_run` 里自证；拿不到标 n/a |
| T1 | ego 浏览器 + 竞品站 | 否 | 竞品内容形态、目录结构、覆盖主题（做 gap 的另一半） | Measured | ✅ 通 |
| T2 | DataForSEO API | 是（`DATAFORSEO_LOGIN/PASSWORD`） | 搜量、难度、CPC、ranked keywords、competitor gap | Measured | ❌ 本机无钥 |
| T2 | Firecrawl | 是（`FIRECRAWL_API_KEY`） | 批量抓 SERP/页面（keyless 已不可用） | Measured | ❌ 本机未认证（`--status` = Not authenticated） |
| T3 | Ahrefs 免费关键词工具 | 网页 | 曾给 volume/KD | — | ❌ **2026-10-30 实测已被注册墙挡**（提交后无结果表），不可依赖 |
| T3 | Semrush / SerpApi | 是 | 同上 | Measured | ❌ 未配置 |

> 没有付费/注册通道时 → 绝对搜索量、难度一律 `null` + `Unknown`；**用 `enrich` 的 demand/competition 代理指标排序**（口径见 `metrics-layer.md`），不许用经验值、区间、「大概 1k」代替。

## 1. T0 — Google Autocomplete（最便宜的长尾矿）

```bash
curl -s 'https://suggestqueries.google.com/complete/search?client=firefox&hl=en&gl=us&q=hanfu%20dress'
# → ["hanfu dress",["hanfu dress female","hanfu dress pattern",...],...]
```

批量展开（脚本已封装）：

```bash
python3 scripts/seoops.py suggest \
  --seed "hanfu" --seed "hanfu dress" --seed "chinese hanfu" \
  --locale en-us --questions --modifiers wholesale custom size chart \
  --out <site>/opc/seo
```

展开策略（缺一不可，对应 `strategies` 字段）：

| strategy | 怎么拼 | 挖到什么 |
|---|---|---|
| `seed` | 种子原词 | 基线需求 |
| `question` | `how to / what is / why / which / where to buy / can i / is / are / do / does / best / cheap / wholesale / custom / vs` + seed | 疑问长尾（直接变 H2/FAQ） |
| `modifier` | seed + `wholesale / custom / size / men / women / kids / pattern / ...` | 商业长尾、B2B 词 |
| `alpha` | seed + `a`…`z` | 无提示词盲扫，补全词族 |
| `paa` / `related` | 来自 SERP 证据 | 真实问句（最高价值 H2 素材） |

## 2. T0 — 站点 sitemap（先知道「已有什么」，才谈 gap）

```bash
python3 scripts/seoops.py inventory --site https://www.changanhanfu.com --locale en-us --fetch-titles 20 --out <opc/seo>
```

- CF/WAF 站点：脚本已带浏览器 UA；仍 403 就用 ego 打开 `/sitemap.xml` 存本地，再 `inventory --file <本地 xml>`。
- Weline 站 sitemap 是 index（`/sitemaps/default/canonical/sitemap_<模块>_<locale>_1.xml`），按 locale 只展开目标语言的子表。
- `--fetch-titles N` 会抓 N 个页面的 `title/meta description/h1`，这是后面算 coverage 的依据。

## 3. T1 — ego 浏览器抓 SERP（无钥拿到 top10 / related / PAA）

**一段脚本跑完一个词**（ego 运行时每次调用不保留变量，必须一次写完）：

```
taskSpace: seo-serp
```

```js
const q = 'hanfu dress';
const task = await useOrCreateTaskSpace('seo-serp');
await openOrReuseTab('https://www.google.com/search?q=' + encodeURIComponent(q) + '&hl=en&gl=us&num=20', { wait: true, timeout: 30 });
await wait(2.0);   // 结果区是异步渲染的，不 wait 会抓到空列表
const data = await js(`
(() => {
  const norm = s => (s||'').replace(/\\s+/g,' ').trim();
  const rows = [];
  // 有机结果：Google 已改成 #rso h3（旧的 div.g 大多失效）
  document.querySelectorAll('#rso h3').forEach(h => {
    const a = h.closest('a');
    if (!a) return;                       // AI Overview 标题没有链接，跳过
    const box = h.closest('div[data-snc]') || h.closest('#rso > div') || h.closest('div.g');
    let cite = '';
    if (box) { const c = box.querySelector('cite'); if (c) cite = norm(c.textContent); }
    // 关键：href 是 https://www.google.com/goto?url=...（取不到真实域名），域名只能从 cite 取
    const host = cite.replace(/^https?:\\/\\//i, '').split(/[\\s\\/›]/)[0].replace(/^www\\./i, '').toLowerCase();
    if (!host || !host.includes('.')) return;
    rows.push({ domain: host, title: norm(h.textContent).slice(0,120) });
  });
  const uniq = []; const seen = new Set();
  for (const r of rows) { if (!seen.has(r.domain)) { seen.add(r.domain); uniq.push(r); } }
  const related = [...document.querySelectorAll('.EIaa9b a')]
      .map(e => norm(e.textContent)).filter(t => t.length > 10 && t.length < 90 && !/^\\d+$/.test(t));
  const paa = [...document.querySelectorAll('div.related-question-pair [role="heading"], .wQiwMc [role="heading"]')]
      .map(e => norm(e.textContent)).filter(t => t.length > 8 && t.length < 140 && !/error has occurred/i.test(t));
  const ourHost = 'changanhanfu.com';   // ← 换成本站域名
  const pos = uniq.findIndex(r => r.domain.includes(ourHost));
  return {
    keyword: ${JSON.stringify(q)},
    locale: 'en-us',
    top_domains: uniq.slice(0,20).map(r => r.domain),
    top_titles: uniq.slice(0,20).map(r => r.title),
    features: [related.length ? 'related_searches' : null, paa.length ? 'paa' : null].filter(Boolean),
    related: [...new Set(related)].slice(0,12),
    paa: [...new Set(paa)].slice(0,10),
    our_position: pos >= 0 ? pos + 1 : null,
    captcha: /unusual traffic|captcha|before you continue/i.test(document.title + document.body.innerText.slice(0,500)),
    captured_at: new Date().toISOString(),
    source: 'ego-browser-google'
  };
})()
`);
cliLog(JSON.stringify(data));
await completeTaskSpace('seo-serp', { keep: false });
```

拿到 `data` 后落盘（下一段脚本或直接让 agent 写文件）：

```bash
# 把上面 JSON 存成 opc/seo/evidence/serp-hanfu-dress.json，再合并进候选池
python3 scripts/seoops.py serp-ingest --file <opc/seo>/evidence/serp-hanfu-dress.json --out <opc/seo>
```

要点（2026-10-30 实测修正，照抄旧配方会抓空）：

| 坑 | 现实 | 正确做法 |
|---|---|---|
| 结果容器 | `div.g` 基本没了 | 用 `#rso h3`，再从 `h3.closest('a')` 取链接 |
| 域名 | href 是 `https://www.google.com/goto?url=<base64>` | **只从结果块 `cite` 文本取域名**，先剥 `https://`、`www.` 再按 `[\s/›]` 切 |
| PAA | 旧 selector 抓到导航噪声 | `div.related-question-pair [role="heading"]` / `.wQiwMc [role="heading"]` |
| related | 分页的 2、3、4 也会命中 | 过滤纯数字与长度 <10 的文本 |
| 异步渲染 | `openOrReuseTab` 返回时 DOM 还没结果 | `await wait(2)` 后再 `js()` |
| 我方位置 | 前 20 没出现本站 | `our_position: null`（=未进前排），不要写 0 或 100+ 假装测过 |

- related/PAA 是**真实问句**，优先进文章 H2 和 FAQ，比凭空想小节强；
- 一个词一份证据文件（`captured_at` 必填），便于复现与 28 天后对比；
- 收尾 `completeTaskSpace('seo-serp', { keep: false })`，别留标签页。

## 4. T1 — Google Trends（页面内 fetch，拿真实兴趣 + 相关查询）

curl 直连 trends 会 429（实测）；必须**在浏览器页面上下文里 fetch**（同源带 cookie）：

```js
// ego_run：先打开一次页面拿 cookie，再在页面内 fetch 三个端点
await openOrReuseTab('https://trends.google.com/trends/explore?date=today%2012-m&geo=US&q=' + encodeURIComponent(kw) + '&hl=en-US', { wait: true, timeout: 40 });
await wait(2.2);
const data = await js(`
(async () => {
  const parse = async (u) => {
    const r = await fetch(u, { credentials: 'include' });
    const t = await r.text();
    return JSON.parse(t.slice(t.indexOf('{')));   // 关键：前缀 ")]}'" 用 indexOf('{') 切，别用正则
  };
  const cmp = { comparisonItem: [{ keyword: ${JSON.stringify('KW')}, geo: 'US', time: 'today 12-m' }], category: 0, property: '' };
  const ex = await parse('/trends/api/explore?hl=en-US&tz=0&req=' + encodeURIComponent(JSON.stringify(cmp)));
  const ts = (ex.widgets || []).find(w => w.id === 'TIMESERIES');
  const rq = (ex.widgets || []).find(w => w.id === 'RELATED_QUERIES');
  const out = {};
  if (ts) {
    const md = await parse('/trends/api/widgetdata/multiline?hl=en-US&tz=0&req=' + encodeURIComponent(JSON.stringify(ts.request)) + '&token=' + ts.token);
    const pts = md.default.timelineData || [];
    const vals = pts.map(p => p.value[0]);
    out.series = { len: vals.length, avg: Math.round(vals.reduce((a,b)=>a+b,0)/(vals.length||1)), max: Math.max.apply(null, vals), last5: vals.slice(-5) };
  }
  if (rq) {
    const rd = await parse('/trends/api/widgetdata/relatedsearches?hl=en-US&tz=0&req=' + encodeURIComponent(JSON.stringify(rq.request)) + '&token=' + rq.token);
    out.related = (rd.default.rankedList || []).map(l => (l.rankedKeyword || []).slice(0,10).map(k => ({ q: k.query, v: k.value })));
  }
  return out;
})()
`);
```

落盘格式 = `evidence/metrics-browser.json` 里 `{ "<keyword>": { "trends": {avg,max,trend_direction_pct,related_top,related_rising,source:"google-trends"} } }`，再 `metrics-ingest` 并入。

口径注意（实测）：
- `avg` 是**相对兴趣 0–100**，不是搜索量；跨词比较只在同一 geo/时间窗内有效；
- 低基数词的「暴涨（rising +14350%）」是噪声：`wholesale hanfu` avg=2、rising +396%，实际无需求 → 判 `low-demand`；
- `related_top/rising` 是真实问句/新词（如 `mens hanfu dress` rising 140850），可直接进候选池。

## 5. T1 — GSC（夹层词是目前最赚的一档）

```text
ego_run: 打开 https://search.google.com/search-console/performance/search-analytics?resource_id=<站点资源>
  时间窗 28 天 → 导出/抄录 queries → 落 evidence/gsc-28d.json
  （需要登录；登录态不在就标 n/a，并明确「本轮无 GSC 数据」）
```

取数口径（避免假数据）：
- 只取 `num_of_days=28`（90 天另存），**14 天无效**（GSC 会回落）；
- 记 `clicks/impressions/ctr/position` 四件套 + 导出时间；
- `position 5–20` 的词 = 夹层词，直接进 `quick-win`（`seoops.py brief` 会给 +3 分）。

若用户提供 GSC 导出 CSV，直接解析成 `evidence/gsc-28d.json`（字段见 output-contract §3 `performance`）。

## 6. T2 — 付费档（有钥才开，别为跑通去要钥）

```bash
export DATAFORSEO_LOGIN=... DATAFORSEO_PASSWORD=...
python3 scripts/keyword_research.py "hanfu dress" --limit 50      # 词+搜量+CPC
python3 scripts/competitor_gap.py "changanhanfu.com" "competitor.com" --limit 100   # 词差距
python3 scripts/related_keywords.py "hanfu" --depth 2 --limit 100 # 相关词
python3 scripts/serp_analysis.py "hanfu dress" --depth 20         # SERP 竞争格局
```

这些脚本**只在 `probe` 显示 `dataforseo.available=true` 时才跑**；跑出来的数字要回填进 `candidates.json` 的 `metrics` 并把 `volume_label` 改成 `Measured`。

## 7. 通道不可用时的降级路线（不是停工）

```text
无 DataForSEO  ──→ autocomplete 出长尾 + ego 抓 SERP/PAA 判断竞争 + 站内覆盖判断机会
无 GSC         ──→ 用 ego 抓「site:域名 关键词」判断是否已被收录/靠前；同时在报告里写明「无 GSC 数据」
无 firecrawl   ──→ ego 浏览器逐页抓（量小但真实），禁止用假数据凑量
```

降级时**必须**在 `keywords.json.channels` 和最终报告里写明缺哪档、缺了会影响哪个判断（比如「无搜量 → 无法按需求量排序，只能按意图+覆盖+竞争排序」）。
