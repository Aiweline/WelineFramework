# 平台凭证配置清单

Postiz 需要的是**各平台开发者应用**的 Client ID / Client Secret，不是平台账号密码。
所有值只写进该站 Postiz 的 `.env`（已 gitignore）；不要写进技能目录、git 仓、聊天记录。

## 通用必配

| 变量 | 说明 |
|---|---|
| `DATABASE_URL` | 该站 Postgres 连接串 |
| `REDIS_URL` | 该站 Redis 连接串 |
| `JWT_SECRET` | 该站随机长字符串（`openssl rand -hex 32`） |
| `FRONTEND_URL` | 该站 Postiz 对外地址，回调地址的基址 |
| `NEXT_PUBLIC_BACKEND_URL` | 浏览器访问后端地址（docker 模式为 `<FRONTEND_URL>/api`） |
| `BACKEND_INTERNAL_URL` | 容器内后端地址（官方镜像保持 `http://localhost:3000`） |
| `STORAGE_PROVIDER` | `local` 或 `cloudflare` |
| `TEMPORAL_ADDRESS` | `localhost:7233`（dev）或 `host.docker.internal:7233`（docker） |
| `TEMPORAL_NAMESPACE` | `postiz-<slug>`，每站必须不同 |

## 平台凭证

回调地址统一为：`${FRONTEND_URL}/integrations/social/<provider>`。

| 平台 | provider | 变量 | 申请入口 |
|---|---|---|---|
| X / Twitter | `x` | `X_API_KEY` `X_API_SECRET` | https://developer.x.com/en/portal/dashboard |
| LinkedIn | `linkedin` | `LINKEDIN_CLIENT_ID` `LINKEDIN_CLIENT_SECRET` | https://www.linkedin.com/developers/apps |
| LinkedIn 主页 | `linkedin-page` | 同上 | 同上 |
| Facebook | `facebook` | `FACEBOOK_APP_ID` `FACEBOOK_APP_SECRET` | https://developers.facebook.com/apps |
| Instagram | `instagram` | `FACEBOOK_APP_ID` `FACEBOOK_APP_SECRET` | 同上 |
| Threads | `threads` | `THREADS_APP_ID` `THREADS_APP_SECRET` | 同上 |
| YouTube | `youtube` | `YOUTUBE_CLIENT_ID` `YOUTUBE_CLIENT_SECRET` | https://console.cloud.google.com/apis/credentials |
| TikTok | `tiktok` | `TIKTOK_CLIENT_ID` `TIKTOK_CLIENT_SECRET` | https://developers.tiktok.com/ |
| TikTok Business | `tiktok-business` | `TIKTOK_BUSINESS_CLIENT_ID` `TIKTOK_BUSINESS_CLIENT_SECRET` | 同上 |
| Pinterest | `pinterest` | `PINTEREST_CLIENT_ID` `PINTEREST_CLIENT_SECRET` | https://developers.pinterest.com/apps/ |
| Reddit | `reddit` | `REDDIT_CLIENT_ID` `REDDIT_CLIENT_SECRET` | https://www.reddit.com/prefs/apps |
| Discord | `discord` | `DISCORD_CLIENT_ID` `DISCORD_CLIENT_SECRET` `DISCORD_BOT_TOKEN_ID` | https://discord.com/developers/applications |
| Slack | `slack` | `SLACK_ID` `SLACK_SECRET` `SLACK_SIGNING_SECRET` | https://api.slack.com/apps |
| Mastodon | `mastodon` | `MASTODON_URL` `MASTODON_CLIENT_ID` `MASTODON_CLIENT_SECRET` | `https://<实例>/settings/applications` |
| Tumblr | `tumblr` | `TUMBLR_CLIENT_ID` `TUMBLR_CLIENT_SECRET` | https://www.tumblr.com/oauth/apps |
| Dribbble | `dribbble` | `DRIBBBLE_CLIENT_ID` `DRIBBBLE_CLIENT_SECRET` | https://dribbble.com/account/applications |
| GitHub（登录） | `github` | `GITHUB_CLIENT_ID` `GITHUB_CLIENT_SECRET` | https://github.com/settings/developers |
| Bluesky | `bluesky` | 无（连接时填 App Password） | https://bsky.app/settings/app-passwords |

## 可选

| 用途 | 变量 | 说明 |
|---|---|---|
| 邮件激活 | `RESEND_API_KEY` `EMAIL_FROM_ADDRESS` `EMAIL_FROM_NAME` | 配了就必须邮件激活；不配自动激活 |
| 关闭注册 | `DISABLE_REGISTRATION=true` | 自托管建议首站注册后开启 |
| 云存储 | `CLOUDFLARE_ACCOUNT_ID` `CLOUDFLARE_ACCESS_KEY` `CLOUDFLARE_SECRET_ACCESS_KEY` `CLOUDFLARE_BUCKETNAME` `CLOUDFLARE_BUCKET_URL` `CLOUDFLARE_REGION` | 同时把 `STORAGE_PROVIDER=cloudflare` |
| AI 文案/图片 | `OPENAI_API_KEY` | 可选 |
| 付费 | `STRIPE_*` | 自托管可全部留空 |

## 回调地址注意事项

- Meta（Facebook / Instagram / Threads）、TikTok、YouTube 等审核通常要求 **HTTPS 公网回调**；本地调试需用 Cloudflare Tunnel / ngrok 暴露该站端口，并把 `FRONTEND_URL`、`MAIN_URL`、`NEXT_PUBLIC_BACKEND_URL` 一起改成隧道域名后重启。
- 改完 `.env` 必须重启该站 Postiz（`NEXT_PUBLIC_*` 在启动时读取）。
- 回调地址在平台后台必须与 `${FRONTEND_URL}/integrations/social/<provider>` 完全一致。

## Postiz API Key

- 位置：Postiz 界面 → Settings → Public API 页面（显示当前组织 API Key）
- 存放：`~/.config/local-social-ops/<slug>.env`，内容 `POSTIZ_API_KEY=...`，权限 600
- 调用时用原始 Key：`Authorization: <API_KEY>`（不加 `Bearer`）
