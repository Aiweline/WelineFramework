---
name: weline-ops-social-postiz-publisher
description: 本地社媒运营。按站点调度本机 Postiz 实例：查渠道、发帖、排期、查帖子、补配置。触发「本地运营 <站点>」「社媒运营 <站点>」「<站点> 发帖」。未配置平台密钥时只列缺失项与申请入口，不发布、不猜值。
---

# 本地社媒运营（一站点一 Postiz）

一个站点 = 一个独立 Postiz 项目（独立目录 / 端口 / 数据库 / Temporal namespace）。本技能按 `sites/<slug>.env` 定位该站的 Postiz，先预检再执行。

## 何时使用

- 用户说「本地运营 <站点>」「社媒运营 <站点>」「给 <站点> 发帖 / 排期 / 看渠道 / 看帖子」
- 用户问某站社媒“缺什么配置 / 为什么发不出去”
- 排除：改 Postiz 源码 → 用 `wb-atomic-dev`；跨站批量 → 逐站执行

## 输入

- 站点 slug（必需）。没给 → 列出 `sites/*.env` 让用户选，不猜
- 动作：预检 / 查渠道 / 草稿 / 排期 / 立即发 / 查帖子。默认先预检并汇报

## 步骤

1. 解析站点：读 `sites/<slug>.env`；不存在 → 提示用 `scripts/new-site.sh <slug>` 建站或先登记
2. 预检：`bash scripts/preflight.sh <slug>`。FAIL → 原文输出 `MISSING` 与申请入口，**停止**，不发布
3. 查渠道：`curl -H "Authorization: $POSTIZ_API_KEY" "$POSTIZ_API_URL/public/v1/integrations"`；目标平台不在返回里 → 让用户在该站 UI 连接（`$POSTIZ_URL`）
4. 写内容：按用户要求产出文案/配图；**封面 / 横幅 / 头像类品牌图**一律按 `~/.cursor/skills/media-social/references/brand-banner-style.md`（ink-paper-lockup：宣纸水墨 · 左徽右文 · 深红/墨黑/金；英语优先 + CTA + 主域名，禁止空白图），用同目录 `scripts/render_brand_banner.py` 的确定性排版（读 `websites/<site>/media-social/brand-banner.json`），文字不交给生图模型；默认先 `type=draft` 存草稿
5. 发布：`POST $POSTIZ_API_URL/public/v1/posts`；只有用户明确说“直接发/立即发”才用 `now` 或 `schedule`
6. 验收：`GET /public/v1/posts` 查状态；回报 post id、渠道、时间

## 检查清单

- `sites/<slug>.env` 存在，`POSTIZ_URL` 有 HTTP 响应
- `preflight.sh` exit 0，`MISSING` 为空
- 目标平台出现在 `/public/v1/integrations` 返回里
- 发布响应含 post id，`/public/v1/posts` 能查到
- 全程未在对话/日志/技能目录输出任何密钥值

## 禁止

- 用浏览器或 SSH 登录生产后台抓取平台密钥（安全策略拦截，必须用户自填）
- 在对话、日志、技能文档、git 仓内回显或保存密钥值
- 预检失败仍发布
- 多站点共用一个 Postiz 实例 / 数据库 / Temporal namespace（task queue 固定 `main`，会串站）
- 把平台账号密码当 API 密钥：Postiz 要的是各平台开发者 App 的 Client ID / Secret
- 用空白水墨图 / 纯色图 / 无文字图当社媒封面或横幅（2026-10-29 用户指定，必须带英文 CTA + 域名）

## 一站点一 Postiz 约定

| 项 | 约定 |
|---|---|
| 目录 | `dev/postiz-sites/<slug>/`（首站可用 `dev/postiz-app`） |
| 对外端口 | 每站一个 4210、4211…（官方镜像 5000→host） |
| 数据 | 每站独立 postgres/redis 容器与卷 |
| 调度 | 共用本机 Temporal，但每站独立 namespace `postiz-<slug>` |
| 平台密钥 | 该站 `.env`（已 gitignore） |
| Postiz API Key | `~/.config/local-social-ops/<slug>.env`（chmod 600） |
| 脚手架 | `scripts/new-site.sh <slug>`：只生成文件，不启动 |

## OAuth 本地回调可用性（决定 PLATFORMS 怎么填）

Postiz 回调 = `${FRONTEND_URL}/integrations/social/<平台>`。本地 `http://localhost` 时：

| 平台 | localhost 回调 | 结论 |
|---|---|---|
| Google / YouTube | 可用 | 本地可接 |
| X | 可用 | 本地可接 |
| Meta（FB/IG/Threads） | 开发模式部分可用 | 生产再接 |
| TikTok / Pinterest | 不可用（要 HTTPS） | 本地不接 |

→ 站点首次跑通时把 `sites/<slug>.env` 的 `PLATFORMS` 收敛到 localhost 可用的平台；要接 HTTPS-only 平台需命名隧道 + Cloudflare Access，**禁止匿名 quick tunnel**（会把带 API Key 的管理面板裸暴露公网）。

## 未配置提示格式

```
站点 <slug> 缺少配置：
- X_API_KEY / X_API_SECRET → https://developer.x.com/en/portal/dashboard
  回调：http://localhost:<Postiz 端口>/integrations/social/x
- POSTIZ_API_KEY → Postiz UI → Settings → Public API 页面复制
填入 <env 路径> 后重启：<命令>
```

平台变量与申请入口见 `references/platform-credentials.md`；公共 API 用法见 `references/postiz-public-api.md`。本机 Postiz 默认端口 4210（以实例实际端口为准，写进回调时逐字替换 `<Postiz 端口>`）。

## 站点未就绪时的补齐分工

预检 FAIL 时按缺失项分派，能由 AI 做的不要推给用户：

| 缺失项 | 谁做 | 怎么做 |
|---|---|---|
| 实例未启动 / 容器没跑 | AI | `docker compose -f <POSTIZ_COMPOSE_FILE> up -d`，再 `curl -m 5 -o /dev/null -w '%{http_code}' <POSTIZ_URL>`，等到非 000 |
| Temporal namespace 不存在 | AI | `temporal operator namespace create --namespace postiz-<slug>`（命令见 `scripts/new-site.sh` 末尾提示） |
| 平台开发者 App 凭证（`*_CLIENT_ID/SECRET` 等） | 用户 | 列出变量、申请入口、回调地址，等用户填入该站 `.env` 后重启 |
| 渠道登录态失效（cookie 过期 / 换了出口 IP） | **AI 自己重登** | 先读站点凭据柜 `websites/<site>/credentials/social-accounts.md`：有邮箱+密码就填；台账写 Google/Apple SSO 就走 SSO（ego 里已登录的 Google 账号点「继续」）。**禁止因为「没登录态」就整轮交还用户**（2026-11-18 用户原话：「重新登录，有登录信息，做好以后不要问了，问我的这个流程有问题」） |
| 验证码 / 2FA / TOTP / 通行密钥 / 人机挑战 | 用户 | 这是唯一必须用户设备的一步：停下该渠道，当回合明确报「卡在哪一步、需要你给什么」，其余渠道继续发，不发整轮不扩大 |
| 新法律条款 / 付费墙 | 用户 | 停该渠道，记「待用户操作」+ 需用户做的那一步 |

## 浏览器自动化（Postiz UI）

- 本机已装 Google Chrome DevTools MCP（user scope）：
  `claude mcp add --scope user chrome-devtools -- npx -y chrome-devtools-mcp@latest`
  `claude mcp list` 应显示 `chrome-devtools: … ✓ Connected`。
- 新装 MCP **需重开会话**才会加载工具；当前会话看不到新工具属正常。
- 用它打开 `$POSTIZ_URL`、点 Integrations、查页面状态。
- 边界：**登录态由 AI 自己重建**——柜内邮箱+密码直接填，台账写明 SSO 的走 Google/Apple SSO（ego 登录态里的 Google 账号一点即过）。只有 TOTP / 短信验证码 / 通行密钥 / reCAPTCHA 这类必须用户设备的环节才交还用户，并且交接时只说「哪一步、需要什么」，不说「请你登录一下」。禁止把用户的口令或平台密码写进对话、日志、技能正文。

## 已知坑（2026-10-26 本机实测）

- **出口挂了不必买流量**：Clash 订阅自带「剩余流量：0」或节点端口全不通时，用生产机隧道顶上——`ssh -N -D 127.0.0.1:1081 <生产host>` + `networksetup -setsocksfirewallproxy Wi-Fi 127.0.0.1 1081`，ego 即走机房出口（2026-11-18 实测 US 199.102.218.203 / 134.209.48.30，YouTube/X/FB/TikTok 全 200）；收尾必须 `networksetup -setsocksfirewallproxystate Wi-Fi off` + `pkill -f 'ssh -N -D 127.0.0.1:1081'`。
- **换出口 IP 会踢掉登录态（2026-11-18）**：ego 默认 profile 只剩 YouTube（Google 会话还在）；X / TikTok 点 Google SSO 会要求「Google 身份验证器 TOTP」（柜内没有 TOTP 密钥，这一步只能用户手机）；Instagram 邮箱+密码被强制跳 `/auth_platform/` reCAPTCHA；Facebook 柜内本来就无在用密码。Mastodon（柜内邮箱+密码）可正常登录并发视频。
- **Mastodon 附件顺序不能省**：直接对已存在的 `input[type=file]` 设文件，视频会被前端静默丢弃（不发任何上传请求）；正确＝开写框 → 点「上传图片、视频或音频」（先 `Page.setInterceptFileChooserDialog`）→ 对新出现的 input 设文件 → 等缩略图出现 → 「替代文本」弹窗填完点「完成」→ 发布。

- **Temporal namespace 没建**：容器起来了但日志刷 `Namespace postiz-<slug> is not found`，orchestrator 每几秒重启，前端 `/api` 返回 502。先建 namespace 再重试。
- **admin-tools 镜像 entrypoint 是 `tini -- sleep infinity`**：直接 `docker run <image> temporal ...` 会一直挂着不返回；必须 `--entrypoint temporal`，且全局 `--address` 要放在子命令前：
  ```bash
  docker run --rm --network temporal-network --entrypoint temporal \
    temporalio/admin-tools:1.28.1-tctl-1.18.4-cli-1.4.1 \
    --address temporal:7233 operator namespace create --namespace postiz-<slug>
  ```
- **preflight 全角括号 bug**：`"$p（…）"` 会被 bash 当成变量名一部分报 `unbound variable`，写成 `"${p}（…）"`。

## 证据

- `bash scripts/preflight.sh <slug>` 的原始输出
- `/public/v1/integrations` 与 `/public/v1/posts` 返回原文
- 发布响应里的 post id
