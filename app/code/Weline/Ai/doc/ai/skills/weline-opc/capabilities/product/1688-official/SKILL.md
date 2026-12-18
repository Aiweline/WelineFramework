---
name: weline-ops-product-1688-official
slug: 1688-official
displayName: "1688 官方开放平台 · 找品/采集"
summary: "1688 官方 API 找品与采集（clawhub 官方 skill），替代 ego DOM 抓取"
description: 'Use when the user asks to "1688产品导入" / "从1688找品" / "1688选品" / "1688采集" and the run needs structured product data (title/specs/price/images/supplier) for the Weline import pipeline. Routes to the official 1688 open-platform skills installed from clawhub.1688.com (1688-product-search, 1688智能选品) instead of fragile ego DOM scraping. Falls back to ego-browser harvest.js only when official API credentials are absent. 1688官方API/找品/采集/导入'
version: "1.0.0"
metadata: {"author": "weline", "version": "1.0.0", "discipline": "product-sourcing", "phase": "collect"}
---

# 1688 官方开放平台 · 找品/采集

把 clawhub.1688.com 官方「1688 Skill Hub」的电商 skill 接进 weline-opc，替代自写 `harvest.js` 的 ego DOM 抓取，解决「导入 1688 经常出问题」。

## 双轨定位（2026-12-18 裁决：clawhub 先行 + 开放平台并行申请）

| 轨 | 通道 | 鉴权 | 状态 | 节点分工 |
|---|---|---|---|---|
| **A. clawhub 网关** `1688-product-find` | skills-gateway.1688.com 官方 AI 搜索（text/image/link/compare） | AK 单钥（已配置，`cli.py get_ak` 可浏览器 OAuth 自动拿） | ✅ 已实测端到端通 | **PI_FIND 找品唯一通道**——不需要开放平台三件套 |
| **B. 开放平台跨境 API** `1688-product-search` | gw.open.1688.com fenxiao.crossborder 9 接口 | AppKey+AppSecret+refresh_token 三件套 | ⏳ 等用户申请 | **PI_HARVEST 采集目标态**（product-detail，原生英文 subjectTrans）+ PI_FIND 备选 |

操作细则+硬约束+反模式台账：`references/1688-official-sourcing.md`（先读）。
本 capability（1688-official）= 轨道 B 的执行封装：vendor 安装 + adapter + 凭据检查。
**PI_FIND 不依赖本 capability**——轨道 A 的 AK 今天就能跑；浏览器扫列表波寻品已全面禁止（不是降级选项）。

## 为什么换官方 API

现有 `1688-product-import` workflow 的 `PI_FIND`/`PI_HARVEST` 靠 `harvest.js` 用 ego 登录态 + DOM 选择器 + URL 过滤器参数硬刚 1688 详情页：风控滑块频发、规格表锚点脆、图片 URL 后缀需剥离、字段靠正则猜。官方开放平台（`gw.open.1688.com` fenxiao.crossborder）返回**结构化 JSON**（标题/规格/SKU/价格/图片/供应商），无风控、字段稳定。

## 官方 skill 清单（clawhub.1688.com 实测）

| slug | 用途 | 本 capability 用途 |
|---|---|---|
| `1688-product-search` | 9 接口：类目/关键词/图片/详情/相关性/货盘底池 | **主采集**（PI_FIND+PI_HARVEST 数据源） |
| `1688智能选品` | 自然语言/图片/链接找商品+卖点 | PI_FIND 候选寻品 |
| `1688找供应商` | 按需求找供应商/工厂 | 供应商补全 |
| `1688 Shopkeeper` | 选品铺货到抖音/拼多多/小红书/淘宝 | 跨平台分发（非本站导入） |
| `1688采购寻源` | 采购寻源数字人 | B2B 采购场景 |

社区版另有 `1688-商品热销榜单`（linkfox-ai）等，可选。

## Skill Contract

**Expected output**: `harvest_row` JSONL（对齐 `channel/import.md` importer 契约）+ 采集报告。

- **Reads**: 站点画像（类目/人群/价格带）、关键词或 1688 offer URL、`ALI1688_*` 凭据。
- **Writes**: `candidates/{batch}.jsonl`（每行一商品）+ `media/{item_id}/` 原图。
- **Done when**: 每行含 `item_id/title/specs/price_cny/media_files/source_url`，media 文件本地落盘非 0 字节，缺图整品跳过记缺口。
- **Primary next**: `PI_TRANSLATE`（翻译）→ `PI_IMPORT`（import-1688-catalog.php）。

## 凭据（硬门槛 · 缺则 blocked）

官方 API 需 1688 开放平台三件套，**全部经 env 注入，禁止明文落仓/台账**：

```
ALI1688_APP_KEY
ALI1688_APP_SECRET
ALI1688_REFRESH_TOKEN     # 或 ALI1688_ACCESS_TOKEN（直接用，约10h有效）
```

凭据来源见 [references/1688-open-platform-setup.md](references/1688-open-platform-setup.md)（open.1688.com 注册应用→订购「跨境ERP/独立站SaaS数字化解决方案」→OAuth 授权换 token）。

**缺凭据时**：capability 状态 = `blocked`，输出申请指引，不得用 ego DOM 抓取冒充「官方 API 成功」，不得伪造商品数据。

## 执行流程

### 0. 前置检查（每次必跑）

```bash
# 凭据齐不齐
[ -n "$ALI1688_APP_KEY" ] && [ -n "$ALI1688_APP_SECRET" ] && [ -n "$ALI1688_REFRESH_TOKEN" ] \
  && echo "CRED_OK" || echo "CRED_MISSING"
# 官方 skill 装没装
ls ~/.agents/skills/1688-product-search/SKILL.md 2>/dev/null && echo "SKILL_OK" || echo "SKILL_MISSING"
```

- `CRED_MISSING` 或 `SKILL_MISSING` → 走「降级/安装」分支，**不进 API 调用**。

### 1. 安装官方 skill（首次或升级）

```bash
bash capabilities/product/1688-official/scripts/install-1688-skills.sh
# 或只装一个：bash .../install-1688-skills.sh 1688-product-search
```

装到 `~/.agents/skills/<slug>/`，写 `.1688-skill-manifest.json`（版本+下载URL+sha256）。已装则校验版本，落后重装。

### 2. 找品（PI_FIND 数据源）

**现役通道=clawhub 网关 AK（轨道 A，无需三件套）**：

```bash
python3 ~/.agents/skills/1688-product-find/cli.py text_search \
  --query "<类目+场景+材质+形态+用途，正向属性富化>" --sort sold_desc --limit 20
```

- query 排除意图**禁写显式负词**（"不要XX"实测召回崩塌 8→1）——转正向属性表达，细则见 `references/1688-official-sourcing.md`。
- 命令执行前置：先读 `~/.agents/skills/1688-product-find/references/capabilities/text_search.md`（官方硬要求）。

开放平台备选（轨道 B 凭据到位后）：

```bash
cd ~/.agents/skills/1688-product-search
python3 scripts/product_search.py keyword-search "<关键词>" --country en --page-size 20
# 或图片找同款：python3 scripts/product_search.py image-search --image-path <img>
# 类目：python3 scripts/product_search.py category <cateId>
```

候选筛选沿用画像（类目/价格带/一件代发/实力商家），输出 `candidate_products`（offer_id/标题/价格带/销量信号/有无规格图）。

### 3. 采集（PI_HARVEST 数据源）

官方 API 取详情 → adapter 转 `harvest_row`：

```bash
python3 capabilities/product/1688-official/scripts/1688-api-to-harvest.py \
  --offer-ids <id1,id2,...> \
  --out candidates/{batch}.jsonl \
  --media-dir harvest/media
```

adapter 调官方 `product-search` 的 detail 接口，逐字段映射到 importer 契约：

| harvest_row 字段 | 官方 API 来源 |
|---|---|
| `item_id` | offerId（幂等键→SKU=A2-{item_id}） |
| `title` | 商品标题（zh） |
| `specs` | SKU/属性矩阵 → `{"键":"值"}` |
| `price_cny` | SKU 最低价 / 价格阶梯最低档 |
| `media_files` | 主图+详情图 URL → 下载落 `media/{item_id}/` |
| `source_url` | `https://detail.1688.com/offer/{id}.html` |
| `supplier_name`/`supplier_years`/`supplier_certs` | 供应商信息接口 |

规格图原图规则不变：剥 `_sum/尺寸` 后缀保留 `-0-cib` 本体（同 harvest.js specSrc 规范）。

### 4. 兜底路径（凭据缺失时 · 仅采集）

找品无降级——PI_FIND 的 AK 通道不依赖开放平台凭据，**浏览器扫列表波寻品已全面禁止**（不是降级选项，是病灶本身）。

仅 PI_HARVEST 采集环节，`CRED_MISSING` 期间用现有 ego DOM 管线兜底：

- `harvest.js`（`dev/team/mro-consumables-import/harvest/`）只访问 PI_FIND 已选定的 detail 页采集，产出同一 `harvest_row` JSONL。
- 兜底必须在台账标 `source=ego-dom-fallback`，且报告注明「非官方 API、风控风险自担」。
- **禁止**把 ego 抓取结果标为「官方 API 成功」。

## 数据契约（对齐 channel/import.md）

importer 输入 JSONL 宽容别名，adapter 输出用规范名：`item_id / title / specs / price_cny / media_files / source_url / supplier_name / supplier_years / supplier_certs / mro_unit / skus[] / images[] / harvested_at`。

- 缺图商品整品跳过记缺口（C-06）。
- `price_cny` 分→元归一、>¥100k 脏值拦截沿用 importer QA-018 闸。
- 规格名翻译落 `OptionLocalDescription(en_US)`，公开 code 框架派生（`o<sha256(zh)[:10]>`）。

## Handoff Summary

> Emit the standard shape from [skill-contract.md §Handoff Summary Format](../../references/skill-contract.md)。

产出 `harvest_row` JSONL + `media/` 后交 `PI_TRANSLATE`；凭据缺失交 blocked 清单 + 申请指引。
