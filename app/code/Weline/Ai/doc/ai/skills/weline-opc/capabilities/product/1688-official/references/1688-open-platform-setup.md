# 1688 开放平台凭据申请指引（ALI1688_* 三件套）

官方 API（`gw.open.1688.com` fenxiao.crossborder）需要**1688 开放平台应用凭据**。缺凭据时 capability 标 `blocked`，不得伪造商品数据、不得用 ego DOM 抓取冒充官方 API。

## 三件套 env（全部经环境变量注入，禁止明文落仓/台账）

| env | 说明 | 有效期 |
|---|---|---|
| `ALI1688_APP_KEY` | 应用 AppKey | 长期 |
| `ALI1688_APP_SECRET` | 应用 AppSecret（签名密钥） | 长期 |
| `ALI1688_REFRESH_TOKEN` | OAuth refresh_token（自动换 access_token） | 长期 |
| `ALI1688_ACCESS_TOKEN` | 直接给 access_token（约 10h，优先级低于 refresh） | ~10h |

## 申请三步

### 1. 注册/登录 1688 开放平台
- 入口：<https://open.1688.com>
- 用 1688 账号登录（需企业/个体工商户资质做跨境分销方案）。

### 2. 创建应用 + 订购跨境分销方案
- 控制台 → 我的应用 → 创建应用，记下 `AppKey` / `AppSecret`。
- 订购解决方案：**「跨境ERP / 独立站 SaaS 数字化解决方案」**（详情页 solutionKey ≈ `1697015308755`）。该方案解锁 `fenxiao.crossborder` 全部接口（product.search.keywordQuery / queryProductDetail / imageQuery / category.translation.getById / shopSearch / offerRecommend / image.upload 等 9+ 接口）。
- 不订阅方案 → API 返回无权限错误。

### 3. OAuth 授权换 token
- 应用详情 → 授权管理 → 生成授权链接，1688 卖家/买家账号扫码授权。
- 授权回调拿 `code` → 调 `system.oauth2.getToken` 换 `access_token` + `refresh_token`。
- 把三件套写进运行环境 env（**不要写进任何 git 仓库文件**）：

```bash
export ALI1688_APP_KEY="..."
export ALI1688_APP_SECRET="..."
export ALI1688_REFRESH_TOKEN="..."
# 验证（应输出 CRED_OK）：
[ -n "$ALI1688_APP_KEY" ] && [ -n "$ALI1688_APP_SECRET" ] && [ -n "$ALI1688_REFRESH_TOKEN" ] && echo CRED_OK
```

## token 缓存

官方 skill 的 `auth.py` 自动把刷新后的 token 缓存在 `~/.openclaw/workspace/skills/.1688_token_cache.json`（所有 1688 skill 共用）。access_token 过期时用 refresh_token 自动续期，无需人工干预。

## 缺凭据时怎么办

1. 报告标 `blocked`，附本指引。
2. 若用户明确接受风险，可回退 ego DOM 管线（`harvest.js`），但台账必须标 `source=ego-dom-fallback`，且报告注明「非官方 API、风控风险自担」。
3. **禁止**：伪造商品数据、把 ego 抓取标为官方 API 成功、把凭据明文写进仓库/台账/日志。
