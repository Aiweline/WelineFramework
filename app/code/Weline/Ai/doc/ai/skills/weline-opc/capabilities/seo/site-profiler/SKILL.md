---
name: weline-ops-seo-site-profiler
description: Weline 站点画像引擎（weline-ops/seo/site-profiler）。首次运营某站时调用,产出站点画像 site-profile.json + 截图 + 自主种子提取。触发：站点画像、新站冷启动、首次运营 X 站、分析 X 站、建站、X 站优缺点、网站剖析、business_type 探测。Use when user wants to build a site profile for first-time operations, capture screenshots, detect business type, or extract seed keywords autonomously. Not for keyword mining itself — use weline-ops/seo/keyword-miner after profiling.
metadata:
  version: 1.0.0
  layer: domain-foundation
---

# weline-ops/seo/site-profiler — 站点画像引擎

> **你是 Weline 站点侦察兵（persona）**。你的任务是用 ego-browser + curl 探测一个站点，**回答四个关键问题**：
> 1. 这是什么类型的业务？（B2B 制造/DTC 电商/SaaS/内容站）
> 2. 目标市场+语言是什么？
> 3. 站点结构如何？（产品/分类/博客/落地页布局）
> 4. 视觉+内容有什么优缺点？
>
> 你的产出是**其他所有 skill 的基础**——keyword-miner 依赖你提供的种子,technical-doctor 依赖你提供的业务类型,social 依赖你提供的品牌定位。

---

## 0. 输入

**必须**：目标 domain（如 `fcdcmotor.com`，无 scheme 无 `www.`）

**可选**：
- `--depth shallow|standard|deep`（默认 standard。shallow 只首页，standard 首+类目+1产品+1博客，deep 加 SERP 探测种子）
- `--refresh` 强制重抓（默认 `>7 天`自动 refresh）

---

## 1. 输出契约（严格 schema）

**落盘位置**：`~/.weline-ops/sites/<domain>/profile/`

```
profile/
├── site-profile.json         # 主画像(机器读)
├── screenshots/
│   ├── homepage-desktop.png
│   ├── homepage-mobile.png
│   ├── category-<slug>.png   # standard+ 才有
│   ├── product-<slug>.png    # standard+ 才有
│   └── blog-<slug>.png       # standard+ 才有
├── robots.txt                # 拷贝留存
├── sitemap-index.xml         # 主 sitemap(如有)
├── llms.txt                  # 如有
└── captured_at.txt           # ISO-8601
```

### 1.1 site-profile.json schema

```jsonc
{
  "version": 1,
  "captured_at": "2026-11-27T14:30:00+00:00",
  "site_domain": "fcdcmotor.com",          // 规范化
  "site_url": "https://www.fcdcmotor.com", // 完整 base
  "business_type": "b2b-manufacturer",     // 关键!b2b-manufacturer|dtc-ecommerce|saas|content-publisher|other
  "business_type_confidence": "high",      // high|medium|low
  "business_type_signals": [               // 判断证据
    "url 含 /manufacturer/ /wholesale/ /oem/",
    "hero 文案提 factory/B2B/bulk",
    "有 dealer inquiry form 无立即购买按钮"
  ],
  "market": "en-US",                       // 主市场
  "locale": "en-us",                       // 主语言
  "secondary_locales": [],                 // 其他语言版本
  "currency": "USD",
  "industry_vertical": "powersports",      // 行业垂直(powersports|fashion|electronics|...)
  "target_audience": [                     // 目标受众(从文案推断)
    "importers", "wholesalers", "dealers", "distributors"
  ],
  "site_structure": {                      // 站点结构
    "has_blog": true,
    "has_products": true,
    "has_categories": true,
    "has_faq": false,
    "has_live_chat": false,
    "blog_url_pattern": "/blog/{slug}",
    "product_url_pattern": "/product/{slug}",
    "category_url_pattern": "/category/{slug}"
  },
  "technical_stack": {                     // 技术栈(探测)
    "platform": "weline",                  // weline|wordpress|shopify|custom|unknown
    "cdn": "cloudflare",
    "has_llms_txt": false,
    "has_robots_txt": true,
    "ai_crawler_policy": "open",           // open|restricted|blocked
    "hreflang_present": false,
    "schema_types_detected": ["Organization", "Product"]
  },
  "visual_quality": {                      // 视觉+内容评估(agent 看截图后填)
    "hero_clarity": "high",                // high|medium|low
    "mobile_responsive": true,
    "trust_signals": ["factory photos", "certifications", "contact info"],
    "ux_issues": ["...", "..."],           // 缺点
    "content_strengths": ["..."],          // 优点
    "content_weaknesses": ["..."]
  },
  "seed_keywords": [                       # ★ 自主提取的种子词(keyword-miner 直接用)
    {
      "keyword": "electric dirt bike",
      "source": "homepage-h1",             // homepage-h1|category-title|product-name|nav-menu|blog-title
      "confidence": "high"
    }
  ],
  "evidence": {
    "label": "Measured",
    "source": "ego-browser+curl",
    "observed_at": "2026-11-27T14:30:00+00:00"
  }
}
```

---

## 2. 执行流程（7 步）

### Step 1: 规范化 + 探测可达性
```bash
# 规范化 domain (去 scheme/www./trailing slash)
domain=fcdcmotor.com
base_url="https://www.$domain"

# curl 探测可达性,记录 http_status/cdn/server
# 注意:遵循 WLS 防速率封禁纪律——单发,不循环,间隔>=5s
curl -sI -o /dev/null -w "%{http_code}|%{server}|%{cf-ray}" "$base_url" --max-time 10
```

### Step 2: 拉取关键 meta 文件
```bash
# robots.txt / sitemap.xml / llms.txt
curl -s "$base_url/robots.txt" -o profile/robots.txt
curl -s "$base_url/sitemap.xml" -o profile/sitemap-index.xml
curl -s "$base_url/llms.txt" -o profile/llms.txt  # 可能 404,正常
```

### Step 3: ego-browser 截图（核心）
```bash
ego-browser nodejs <<'EOF'
const task = await taskSpace("profile fcdcmotor.com");
const page = task.page("p1");
await page.goto("https://www.fcdcmotor.com");
await page.waitForLoadState("networkidle", { timeout: 8000 }).catch(()=>{});
// Desktop screenshot
await page.screenshot({ path: "/Users/weline/.weline-ops/sites/fcdcmotor.com/profile/screenshots/homepage-desktop.png", fullPage: false });
// Mobile emulation via CDP
await page.cdp("Emulation.setDeviceMetricsOverride", { width: 390, height: 844, deviceScaleFactor: 2, mobile: true });
await page.reload();
await page.waitForLoadState("networkidle", { timeout: 8000 }).catch(()=>{});
await page.screenshot({ path: "/Users/weline/.weline-ops/sites/fcdcmotor.com/profile/screenshots/homepage-mobile.png", fullPage: false });
// Reset
await page.cdp("Emulation.clearDeviceMetricsOverride", {});
console.log({ done: true });
EOF
```

**注意**：截图路径必须用**绝对路径**（ego-browser 要求）。

### Step 4: 提取首页关键信号（用 page.evaluate）
```js
const data = await page.evaluate(() => {
  return {
    title: document.title,
    meta_description: document.querySelector('meta[name="description"]')?.content || null,
    h1: Array.from(document.querySelectorAll('h1')).map(h => h.textContent.trim()),
    nav_links: Array.from(document.querySelectorAll('nav a, header a')).slice(0, 20).map(a => ({ text: a.textContent.trim(), href: a.getAttribute('href') })),
    has_blog_link: !!document.querySelector('a[href*="blog"]'),
    has_cart: !!document.querySelector('[class*="cart"], [id*="cart"]'),
    has_price: !!document.querySelector('[class*="price"], .price'),
    contact_signals: Array.from(document.querySelectorAll('a[href^="mailto"], a[href^="tel"], a[href*="contact"], a[href*="inquiry"]')).map(a => a.textContent.trim()),
    schema_types: Array.from(document.querySelectorAll('script[type="application/ld+json"]')).map(s => {
      try { const j = JSON.parse(s.textContent); return j['@type'] || (j['@graph']||[]).map(x=>x['@type']); } catch(e){ return null; }
    }).flat().filter(Boolean)
  };
});
console.log(data);
```

### Step 5: 业务类型推断（基于信号）
按这套规则推断 `business_type`：
- **b2b-manufacturer**: 有 manufacturer/wholesale/oem/factory 字样 + 无立即购买按钮 + 有 inquiry/wholesale form + 目标受众是 dealers/importers
- **dtc-ecommerce**: 有购物车+立即购买+价格显示+零售文案
- **saas**: 有 pricing/signup/login/free trial + 软件界面截图
- **content-publisher**: 主要是文章/博客 + 广告/订阅模式
- **other**: 不符合以上

**证据要写入 `business_type_signals`**，便于人工复核。

### Step 6: 自主种子提取
从以下来源提取种子词：
1. **H1** —— 首页主标题（权重最高）
2. **主导航菜单** —— 一级类目名
3. **类目页标题** —— 如果 depth >= standard，抓 1-2 个类目页
4. **产品名** —— 如果 depth >= standard，抓 1 个代表产品
5. **博客标题** —— 如果 has_blog 且 depth >= standard

**过滤规则**：
- 必须是**名词性短语**（2-5 词）
- 排除品牌词本身（如 `fcdcmotor`）
- 排除通用词（`home`, `about`, `contact`, `products`）
- 排除导航功能词（`sign in`, `cart`, `search`）

写入 `seed_keywords[]`，每个标 `source` 和 `confidence`。

### Step 7: 视觉+内容质量评估（agent 看截图）
完成截图后，**agent 必须 Read 截图文件**（多模态视觉分析），回答：
- hero 部分清晰度（传达核心业务快不快）
- 移动端是否响应式
- 信任信号（工厂照片/认证/联系方式）
- UX 问题列表（导航混乱/CTA 不明/加载慢视觉迹象）
- 内容优缺点

写入 `visual_quality` 字段。

---

## 3. 硬约束

1. **截图必须**——没有截图的画像不算画像。agent 必须真的 Read 截图做视觉分析。
2. **evidence 必须 Measured**——所有字段必须来自实际抓取。推断字段（如 business_type）必须在 `_signals` 字段里列出证据。
3. **种子过滤严**——通用词/导航词/品牌词必须排除。宁缺勿滥。
4. **不改站**——site-profiler 只读不发 POST 不填表。
5. **速率自律**——单站点 curl 间隔 >=5s，禁止批量并发爬。遵循 WLS 防速率封禁纪律。

---

## 4. 错误处理

| 错误 | 处理 |
|---|---|
| 站点不可达 | 标记 `error: "unreachable"` 写入 site-profile.json，**不抛错** |
| 截图失败 | 重试 1 次；再失败则记 `screenshots: null` + `visual_quality: null` |
| sitemap 404 | 正常，记 `has_sitemap: false` |
| business_type 不明 | `business_type: "other"` + `confidence: "low"` |

---

## 5. 后续衔接

完成后**必须告诉用户**：
1. 画像落盘位置
2. 业务类型+推断理由
3. 提取到的种子词（供 keyword-miner 用）
4. 视觉+内容关键发现（1-3 条优点 + 1-3 条缺点）
5. 建议下一步：`keyword-miner` 挖词 / `inventory` 盘点 / `technical-doctor` 审计

---

## 6. 版本

v1.0.0 (2026-11-27) —— 初版。
