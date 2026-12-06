---
name: media-social
description: >
  三站（changanhanfu.com / playinginchina.com / aiweline.com）社媒账号注册与台账技能。
  本地权威台账在 websites/<site>/media-social/（accounts.json + platforms/），
  密码只进 credentials/。注册走 Chrome DevTools 复用通道（不抢焦点），
  验证码经各站企业邮箱（mail.aiweline.com 枢纽）收取。
  Triggers: 注册社媒, 社媒账号, media-social, 开号, social account, 台账同步,
  Reddit/Instagram/TikTok/LinkedIn/Pinterest/Bluesky 注册,
  社媒封面, 社媒横幅, banner, 做社媒图, 品牌封面.
metadata:
  version: 1.0.0
  author: OPC
  scope: websites/{changanhanfu.com,playinginchina.com,aiweline.com}/media-social
---

# media-social — 三站社媒账号注册与本地台账

## 权威与边界

| 事项 | 权威 |
|---|---|
| 台账结构 | `websites/<site>/media-social/README.md`（本目录规范） |
| 账号数据 | `websites/<site>/media-social/accounts.json`（非敏感）+ `credentials/social-accounts.md`（密码，gitignored） |
| 旧记录 | `credentials/social-accounts.md`、`credentials/mastodon-fediverse-accounts.json` **原位保留**，accounts.json 用 `source: legacy` 引用 |
| 邮箱通路 | 各站企业邮箱（见下表）；验证码从企业邮局后台或 IMAP 收 |
| Chrome 通道 | chrome-devtools-reuse（复用 `~/.cursor/chrome-devtools-grant.json`），禁止直连 9222 / puppeteer.connect / activate 抢焦点 |
| MCP 硬规则 | 本技能不写 `app/code`；站内改动走 R_obc_pm 交接工程 |

## 各站邮箱与注册身份（2026-10-24 实测）

| 站 | 注册邮箱 | 收验证码 | 出站 |
|---|---|---|---|
| changanhanfu.com | `contact@changanhanfu.com` | 生产后台企业邮局（账号 2） | Resend（smtp.resend.com:587 已通） |
| playinginchina.com | `contact@playinginchina.com` | 同机后台（账号 1） | 枢纽中继 |
| aiweline.com | `social-official@aiweline.com` | 枢纽 mail.aiweline.com（IMAP） | Resend（re_dEcP… 域 Verified） |

## 注册工作流（每平台一遍）

1. **读台账**：`accounts.json` 里该平台 `status` 是否已是 live/registered；`platforms/<平台>.md` 里有没有风控笔记。
2. **查浏览器会话**：MCP `list_pages` 看该平台是否已登录**别的品牌号**——是，先停手报告（禁止退出别人的号，除非用户确认）。
3. **注册**：`new_page` 打开注册页（background，不抢焦点）→ 填企业邮箱 → 收验证码（后台企业邮局收件箱 URL 见各站 mail-backend-20261024.md）→ 填用户名/密码 → 过 onboarding。
3.5. **注册做图（硬要求，2026-10-29 用户指定）**：
   - 任何平台开号 / 换封面，**禁止空白水墨图、纯色图、无文字图**；封面与横幅必须带文字号召（CTA）+ 主域名。
   - **海外英语优先**：英文主标题最大，中文只做第二行辅助。
   - 风格与版式一律按 `references/brand-banner-style.md`（ink-paper-lockup：宣纸水墨 · 左徽右文 · 深红/墨黑/金）。
   - 生成用确定性脚本，文字**不得**交给生图模型：`python3 scripts/render_brand_banner.py --config websites/<site>/media-social/brand-banner.json`。
   - 尺寸：Facebook 1640×624 / X & Bluesky 1500×500 / YouTube 2560×1440 / 通用 16:9 1280×720；Instagram、TikTok 无横幅只做头像。
   - 新站复制 changanhanfu 的 `brand-banner.json` 改品牌字段；背景源存 `media-social/art/` 的干净未叠字图。
4. **落账（两边，缺一即未完成）**：
   - `accounts.json` 加条目（platform/username/url/status/source: opc-<date>）
   - `credentials/social-accounts.md` 追加密码段
   - `platforms/<平台>.md` 记一行流水（日期 + 卡点/结果）
5. **验证**：展开用户菜单确认登录身份 = 新号；贴出主页 URL。

## 风控已知点（2026-10-24）

- **Reddit**：onboarding 可能弹「网络安全部门已屏蔽」横幅——误报，看用户菜单确认登录态。
- **Instagram/LinkedIn/Facebook/TikTok**：浏览器会话极易被其他品牌号占用（历史卡点）。规则：会话被占 → 停手报告，禁止代退。
- **YouTube**：新建频道强制电话验证（2026-10-21 卡点未解）。
- **同一 IP 连续注册多平台**会触发平台风控；每成功 1-2 个换平台或换会话。

## 各站前十平台清单（accounts.json `target_top10`）

- changanhanfu.com：youtube / facebook / x / tiktok / pinterest / bluesky / instagram / reddit / linkedin / mastodon-fediverse
- playinginchina.com：youtube / instagram / tiktok / x / facebook / pinterest / reddit / quora / bluesky / medium
- aiweline.com：x / linkedin / github / reddit / mastodon-fediverse / bluesky / youtube / facebook / dev.to / producthunt

## 完成定义

- [ ] accounts.json 与 credentials 保险箱两边同写
- [ ] platforms/<平台>.md 有当日流水
- [ ] 登录态验证（用户菜单/主页 URL）
- [ ] 封面 / 横幅按 `references/brand-banner-style.md` 生成：非空白、英文优先、含 CTA + 域名
- [ ] 未动浏览器里别的品牌号会话

## 手机号模式与换号铁律（2026-10-25 用户指定）

与 contact 企业邮箱同逻辑：**每站一个融媒体专用手机号**（实体副卡），站内所有社媒账号统一绑定这个号。权威台账 `websites/phone-numbers.md`。
**换号 = 该站全部社媒一起换绑**：先逐平台加新号验证，再删旧号；新旧号并行至少 7 天；每个账号做邮箱找回演练通过后才停旧号。任何账号保持「手机 + 邮箱」双找回通道。
