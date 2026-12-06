---
name: brand-social-account-ops
description: 用 CDP 驱动的可见 Chrome 给一个品牌批量开/配海外社媒账号（注册、头像、横幅、简介、首帖、链接卡片），并在平台 UI 无法自动化时改走平台自有 API。当用户说「注册某平台账号」「补开社媒」「把这个号配置好」「换头像/横幅」「发首帖」，或需要复用长安汉服那套账号自动化harness时使用。
agent_created: true
---

# 品牌社媒账号运营（CDP harness + 平台 API 兜底）

给一个品牌在多个海外平台开号并配置到位。核心是**两条腿**：能点的用 CDP 驱动真人可见的 Chrome；点不动的（上传类控件、反爬风控）改走**平台自己的 API**。

## 0. 铁律

- **先看是不是已经有号**。很多平台「注册」其实是「接管」——品牌 handle 可能早被前同事占着，且绑在**另一个邮箱**上。先确认再动手，别浪费一轮。
- **凭据只写进 gitignored 的 vault**（如 `websites/<域名>/credentials/social-accounts.md`），**绝不提交**。
- **做完必须回读校验**。HTTP 200 / UI 显示 saved 都**不算数**；用平台的公开读接口或重新加载页面确认字段真的落地（Bluesky 的横幅就吃过这个亏：接口回 saved，实际没落库）。
- **上传类控件优先走 API**，不要在 UI 打桩上耗时间（见 §3）。
- 用户说「要美观、品牌调性」时，头像用**纯徽标版**（含字标的版本圆形裁切会切字），横幅/卡片用品牌色系，不要平台默认。

## 1. 启动 harness

在**配置副本**上开一个可见 Chrome（不要用用户的真实 profile，也不要 headless——验证码需要人看）：

```bash
cp -R "<用户真实 profile>" /tmp/wb-chrome-cdp   # 或直接用已有副本，保留登录态
"/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" \
  --remote-debugging-port=9222 --user-data-dir=/tmp/wb-chrome-cdp \
  --no-sandbox --disable-gpu --disable-dev-shm-usage --disable-extensions
```

**必须用 `run_in_background=true` 常驻启动**（或等效的独立进程组）。用 `nohup … &` 在普通调用里起，Chrome 会在该次调用结束时**被一起回收**，症状是「刚起来就 `ECONNREFUSED`」，很容易误判成崩了。

**Playwright `connectOverCDP` 要求浏览器里至少已有一个 tab**，否则报 `Browser context management is not supported`。冷启动后先开一个：

```bash
curl -s -X PUT --noproxy '*' "http://127.0.0.1:9222/json/new?about:blank"
```

沙箱里 `HTTP_PROXY` 会污染到 127.0.0.1，**必须剥掉**：

```bash
curl -s --noproxy '*' http://127.0.0.1:9222/json/version   # 探活
```

两个 runner（`assets/` 里都有）：
- `wbn.sh <任意脚本>` —— 剥代理直跑任意 node 脚本。**日常用这个。**
- `wb-drive.mjs` —— JSON plan 驱动的通用点击器，用 `wbd.sh <plan.json>` 跑。

> 坑：`wbd.sh` 把参数当 JSON plan 传，跑别的脚本会报 `SyntaxError: Unexpected token 'i'`。所以另建 `wbn.sh`。

Playwright 从仓库拿（`<repo>/tests/e2e/node_modules/playwright`），连法：

```js
import pw from '<repo>/tests/e2e/node_modules/playwright/index.js';
const browser = await pw.chromium.connectOverCDP('http://127.0.0.1:9222');
const ctx = browser.contexts()[0];
const page = ctx.pages().find(p => p.url().includes('target.com')) || await ctx.newPage();
```

## 2. UI 驱动的判据

`wb-drive.mjs` 的 step 类型：`goto / wait / clickText（精确 innerText）/ clickContains / clickCoords / clickSel / fillSel / fillLabel / fillPh / fillNth / select / setFile / fileChooser / press / eval / snap`。

按以下顺序选，越靠前越稳：

1. `clickText`（精确文本）→ `fillLabel` / `fillPh`
2. `clickSel` / `fillSel`（有稳定选择器时）
3. `clickCoords`（**最后手段**）

### 坐标点击的四条前提
- **每次点击前重新量**。任何弹窗开关都会整体位移，缓存坐标必错。
- 命中失败先怀疑**有东西挡着**（sticky footer、cookie 弹窗）。先 dump 该坐标上的 `document.elementFromPoint(x,y)`。
- **跨域 iframe 里的弹窗主文档查不到**（cookie 同意、验证码 widget）。`document.querySelectorAll` 返回空不代表没有 → 用真实鼠标坐标点，或 `frameLocator` 钻进去。
- 按钮可能**只有 `aria-label`，`innerText` 为空** → 用 `getAttribute('aria-label')` 匹配。

### 其他
- `page.evaluate` 传**字符串**会被当表达式求值（返回函数 → 序列化成 `{}`）。要传 **IIFE**：`"(() => ...)()"`。
- 用**字符串** eval 而不是箭头函数，能避免 async IIFE 导致进程被杀。
- 填 `<select>` 触发 React 必须用 `locator.selectOption()`；手搓 `HTMLSelectElement.prototype.value` setter + `dispatchEvent('change')` **不会**同步 React state。
- **placeholder 会被本地化**（中文环境是「电子邮件」「密码」），`getByPlaceholder('email')` 必超时 → 先 dump 真实 placeholder。
- `div[role=checkbox]` + `aria-checked` 的选项（不是 `<input>`）有 **React 重渲染竞态**，必须**一次点一个、点完回读 `aria-checked`**，否则互相抵消。
- Google 一键登录：Chrome 默认拦 FedCM，需在 profile `Preferences` 里设 `profile.default_content_setting_values.federated_identity_api = 1`，再 `FedCm.enable({enableUi:true})` + 监听 `FedCm.dialogShown` → `FedCm.selectAccount({dialogId, accountIndex})`。

## 3. 什么时候放弃 UI，改走 API

**信号：平台用 File System Access API 上传文件。**

判据（在页面里 eval）：
```js
typeof window.showOpenFilePicker === 'function' && document.querySelectorAll('input[type=file]').length === 0
```

Bluesky 就是这种。此时：

- `page.waitForEvent('filechooser')` **永远超时**。
- 给 `showOpenFilePicker` 打桩（返回 `[{kind:'file', name, getFile}]`）**能装、能点保存、接口也回 saved，但字段不落库** —— 别走这条路。
- 也不能让 https 页面 `fetch('http://127.0.0.1:…')` 取本地图：**混合内容拦截**，表现为 `AbortError`。

**正解：Node 侧直连平台 API。** Node 的 `fetch` 不受 CORS 限制，直接读本地文件当 body。

```js
const bytes = fs.readFileSync(localPng);
const u = await fetch(`${PDS}/xrpc/com.atproto.repo.uploadBlob`, {
  method: 'POST',
  headers: { ...H, 'Content-Type': 'image/png' },   // 直接给 Buffer
  body: bytes,
});
```

完整可跑示例见 `assets/bsky-api-example.mjs`（uploadBlob → getRecord → putRecord 合入 `banner`，带 `swapRecord` 乐观并发）。

### 拿会话令牌
- **令牌不一定在 localStorage**。Bluesky 的 `BSKY_STORAGE` 只有 `session.accounts[]` / `currentAccount`（含 `accessJwt` / `refreshJwt` / `pdsUrl`），react-query 缓存在 IndexedDB。
- `accessJwt` 约 2h，`refreshJwt` 约 90 天（过期走 `com.atproto.server.refreshSession`）。
- **写接口要打到 `pdsUrl` 指的 host**（Bluesky 是 `https://fibercap.us-west.host.bsky.network/`），不是 `bsky.social`。

### 建号前 vs 建号后
绕过 UI 调 `createAccount` 会被风控挡（Bluesky 返回 `InvalidPhoneVerification`）。**但账号建好之后**，同一套令牌调 `com.atproto.repo.*` 完全可用。所以：**注册走 UI（人可以过验证码），配置走 API。**

## 4. 各平台已知结论（勿重复踩）

| 平台 | 结论 |
|------|------|
| **Bluesky** | 注册卡 hCaptcha 拖拽字母（需人工）+ 手机验证（策略有波动）。**账号建好后全走 API**：头像/横幅/简介 `putRecord` on `app.bsky.actor.profile/self`；发帖 `createRecord` on `app.bsky.feed.post` + `embed.external` 卡片。UI 上传必失败（§3）。 |
| **Linktree** | Google 一键登录，免费版（Pro 试用页点 Skip）。主题挑品牌色。**缩略图要两步才落库**：选 `None` 后还要点 `No thumbnail`，再点 `Close thumbnail options` 才发 GraphQL。不处理的话外链会拉站点头像放大成模糊巨图。头像上传有 `ugc-cropper`，必须点 `Crop` → `Upload`。 |
| **Tumblr** | **服务端反滥用拦死**：`POST /api/v2/user/validate` → HTTP 400，两条注册路径（Google / 邮箱）都一样，页面挂 `blackbox-api.wp.com` 反欺诈 iframe。已排除网络/指纹/React 状态。**本机无解**，需换环境或人工。失败后提交按钮会被禁用，要刷新才恢复。 |
| **Pinterest** | 「接管」而非「新建」。Google 一键登录可能落到**另一个已绑定的号**上。要接管必须拿到该号自己的邮箱+密码。 |
| **Instagram / Threads** | 品牌号被封会**连带阻塞 Threads**（Threads 只能用 IG 或手机号登录）。 |
| **LinkedIn 公司页** | 卡「请完成工作场所验证」，验证入口可能直接提示「您目前无法进行验证」。 |

## 5. 顺带要检查的品牌资产缺口

配完账号后，**顺手验一下站点 head**——很多品牌站的 OG 卡片是残的，会让**所有平台的外链预览都无图**：

```bash
curl -s -L -A "<浏览器 UA>" https://<域名> | grep -o -i -E '<meta[^>]*(og:|twitter:)[^>]*>'
```

缺 `og:image` 或 `twitter:card=summary`（非 `summary_large_image`）就是缺口。可由现成的封面图按 **1.91:1 无裁切 + 同色边** 生成 1200×630 卡片图（不要硬裁，会切掉 logo/字标）。

## 6. 账号身份取证（"这个号是用什么登录的"）

账本只记「有没有号」是不够的。用户真正要的是**登录关联**：登录方式、根账号、有没有独立密码、2FA。**三方交叉取证**，不要靠推断填表。

### A. Chrome 密码库（`<profile>/Default/Login Data`，SQLite）
- `logins` 表：`origin_url` / `username_value`（**明文，这是关键**）/ `password_value`（加密，**只能粗判长度，别当明文**）。
- ⚠️ **运行中的 Chrome 会锁库** → 先 `cp` 出副本再查。
- 判据：某平台**有**条目 = 邮箱+密码注册；**没有**条目 = 大概率走 OAuth（或根本没存）。

### B. Cookie 库（`<profile>/Default/Cookies`）或 CDP `Network.getAllCookies`
后者能拿**明文值**，更好用：
```js
const cdp = await ctx.newCDPSession(page);
await cdp.send('Network.enable');
const { cookies } = await cdp.send('Network.getAllCookies');
```
身份关键 cookie：

| cookie | 平台 | 含义 |
|---|---|---|
| `c_user` / `i_user` | Facebook | 个人号 id / 当前操作的主页 id |
| `ds_user_id` | Instagram | 数字用户 id |
| `twid` | X | `u=<数字 id>` |
| `li_at` | LinkedIn | 登录票据 |
| `_auth` / `_pinterest_sess` | Pinterest | 是否登录 |
| `lt_uid` | Linktree | 是否登录 |
| **`last_login_method`** | **TikTok** | **平台直接写着 `google` / `email`** |
| `_pin_unauth` | Etsy | **反义**：出现它说明**未**登录（只是追踪 cookie） |

**判断"有没有活动会话"要看鉴权 cookie 是否存在，不要只看该域名有没有 cookie**（营销/追踪 cookie 一堆）。

### C. 平台设置页（拿邮箱/手机/2FA）
- **直接显示**：LinkedIn `mypreferences/d/sign-in-and-security`、Reddit `settings/account`（还会写明「已连接 Google 登录」）、Google `myaccount.google.com`。
- **需再输一次密码**：X 的 `settings/your_twitter_data/account`。
- **只显示当前账号名**：Pinterest `settings/account`。
- SPA 页面 `innerText` 可能拿不到懒加载区块 → 正则扫 email / `*@*` 掩码 / `+86` 手机号，再打印关键词附近的文本切片。

### D. 别忘"载体身份"
品牌号常常**不是独立账号**，而是挂在个人号 / Google 账号下。必须单独列一张**根身份表**，并标出它带哪些子账号 —— 因为改密码 / 换绑 / 被封会**连带影响**。同时记清楚哪些是**别的品牌**的号（易混用）。

## 7. 收尾

1. 回读校验每个字段（公开读接口或重新加载页面截图）。
2. 更新 vault：状态表 + 平台小节（handle / ID / 邮箱 / 密码 / PDS / 资产路径 / 已发帖 URI）+ 本机浏览器登录态行。
3. 追加当日日志，记**新踩的坑**（编号续写）。
