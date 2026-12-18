# 1688 官方技能双轨接入合同（clawhub + 开放平台跨境 API）

> 裁决日期：2026-12-18。背景：浏览器爬虫管线病灶累积——负词 query 被引擎改喂热搜消费品
> （召回崩塌）、NEEDS_HANDOFF 风控墙、NAV_RETRY 超时潮、单波 8-10 品+40-58s 长暂停。
> 用户裁决「双轨：clawhub 先行 + 开放平台并行申请」。

## 两轨定位

| 轨 | 技能 | 鉴权 | 能力面 | 状态 |
|---|---|---|---|---|
| **A. clawhub 官方网关** | `1688-product-find`（已装 `~/.agents/skills/1688-product-find/`，官方 v1.7.0） | AK 单钥，`cli.py configure <AK>`；`cli.py get_ak` 可走浏览器 OAuth 自动拿 | 文本搜/图搜/链接找同款/比价；返回 price·sku_title·supplier·sold_count·yx_index·服务标签 | ✅ 2026-12-18 实测端到端通 |
| **B. 开放平台跨境 API** | `1688-product-search`（源码已存 `/tmp/clawhub-skills/1688-product-search/`，未装） | AppKey+AppSecret+refresh_token 三件套：开放平台注册应用→订购「跨境ERP/独立站SaaS数字化解决方案」→OAuth 授权 | 9 接口含 **product-detail（详情）**；**原生多语言返回（subjectTrans 英文标题）**，`country` 不支持 zh 必须传 en | ⏳ 等用户申请凭证 |

### 硬约束（从官方 SKILL.md 提炼，违反=事故）

1. **禁止编造**商品价格/链接/productId/规格——一切商品内容必须来自工具返回。
2. AK 未配置或命令失败时**禁止浏览器降级冒充搜索**（浏览器 fallback 只允许做详情采集，不允许替代搜索）。
3. **禁止网页搜索引擎替代**官方 API。
4. 首次执行任何命令前必须先读对应 `references/capabilities/*.md`（text_search/image_search/link_search/compare/configure）。
5. query 必须**完整保留用户意图**：排序要求、价格区间、品牌限定、场景/材质/形态/用途属性全部直接写进 query 自然语言——官方 AI 搜索原生理解工业/商用意图。**排除条件的正确表达=正向属性富化，不是显式负词**（2026-12-18 实测：plain「工业无尘擦拭纸」8/8 全命中；加「不要家用不要厨房用纸」召回崩塌 8→1；正向富化「工业车间SMT无尘擦拭纸 大卷 吸油吸水 无纺布」满召 8 条）。仅当正向表达仍串扰时才谨慎追加排除词，并复测召回数。
6. 跨境 API 语言参数**必须传 en 不能传 zh**。

## 节点接线（1688-product-import.yaml 权威定义，此处为操作细则）

### PI_FIND —— API 优先（轨道 A，现役）

```bash
python3 ~/.agents/skills/1688-product-find/cli.py text_search \
  --query "<画像类目+属性约束+排除条件+排序要求，自然语言全文>" \
  --sort sold_desc --limit 20
```

- 输出契约不变：`offer_url`(detail_url)·`title_zh`(title)·`price_band_cny`(price)·
  `sales_or_repurchase_signal`(sold_count+yx_index)·`has_spec_images`（sku_title 多值特征推断，不确定标 unknown）。
- SKU 查重照旧 `A2-{item_id}`。
- `sold_count`+`yx_index`（严选指数）直接可当候选排序信号，比浏览器估读稳定。
- 图搜/同款链路可用 `image_search`/`link_search`（竞对图找货源场景）。

### PI_HARVEST —— 双态

**现状（轨道 B 凭证未到位）**：浏览器 harvest.js 详情采集继续服役，但只访问**已选定**的 detail 页
（候选由 PI_FIND API 产出，不再浏览器扫列表波）——曝光面降一个数量级，风控墙压力骤减。

**目标态（轨道 B 凭证到位后）**：`product-detail <offer_id> --country en` API 直采，
原生英文标题/规格/图（subjectTrans）——PI_TRANSLATE 标题环节可跳过或只做质量润色。
切换时更新本文件与 workflow notes，凭证以 env 引用（`ALI1688_APP_KEY`/`ALI1688_APP_SECRET`/`ALI1688_REFRESH_TOKEN`），**禁止明文落任何仓内文件**。

### 凭证申请指引（用户侧动作，轨道 B）

1. https://open.1688.com 用 1688 账号登录 → 控制中心 → 我的应用 → 创建应用（等审核）→ 拿 AppKey/AppSecret
2. 订购「跨境ERP/独立站SaaS数字化解决方案」绑定应用
3. OAuth 授权页 `https://auth.1688.com/oauth/authorize?client_id=<APPKEY>&site=1688&redirect_uri=<回调>` 拿 code → getToken 换 refresh_token（有效期约半年）
4. 拿到后告诉牵头人，配 env 即切换

## 反模式台账（血泪，勿复踩）

- ❌ query 挂 `-负词` 或 offerTags 进 URL 搜索（浏览器时代病灶，引擎改喂热搜消费品）
- ❌ API 时代把显式负词（"不要XX/非XX"）塞进 query——实测召回崩塌 8→1；排除意图一律转正向属性表达（场景+材质+形态+用途写全）
- ❌ `gongyepin` 域名（已死）
- ❌ 浏览器扫列表波寻品（风控墙+超时+慢）——列表寻品一律 API
- ❌ AK/Token 明文写进 workflow/台账/证据文件
