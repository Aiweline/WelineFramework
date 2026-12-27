---
name: weline-ops-seo-verifier
description: Weline 站点 SEO 结果验收（词库对齐断言 + JSON-LD 机器断言 + 前台 Weline 面板）。触发：验 SEO、SEO 结果、词有没有落地、关键词覆盖、GSC 报错复验、结构化数据、商家信息、富结果、JSON-LD、weline 面板、SEO 检测、开 dev 面板。
metadata:
  version: 2.0.0
---

# weline-seo-verify — SEO 结果验收（薄壳）

**一句话**：验收两件事——**① 词有没有真的落到页面上**（对齐 `opc/seo/keywords.json` 词库层）、**② 结构化数据对不对**（JSON-LD 机器断言）；前台面板只给人看，不算证据。

补词/改结构属于改站，走运营证据门禁，不在本技能做。词库层契约见
`~/.agents/skills/seo-geo/references/output-contract.md`。

权威文档（冲突以仓内为准）：
- `app/code/Weline/Seo/doc/前台weline面板SEO自检.md`（开关/token/端点/证据模板）
- `app/code/Weline/DeveloperWorkspace/doc/开发工具面板使用指南.md`
- `app/code/Weline/Seo/doc/SeoProfileExtensionGuide.md`（Provider 扩展）

## 0. 词库对齐验收（第一优先，机器可判定）

站点词库层在 `<local_path>/opc/seo/`（`keywords.json` + `content-plan.json`）。发布文章/产品页后逐篇断言：

```bash
python3 ~/.agents/skills/weline-seo-verify/scripts/verify_keyword_coverage.py \
  --plan <local_path>/opc/seo/content-plan.json \
  --site https://www.<站点> \
  --limit 5 \
  --keywords <local_path>/opc/seo/keywords.json \
  --write-back \
  --out <local_path>/opc/dispatch/<run>/evidence/seo_keyword_coverage.json
```

断言的 8 项（任一 FAIL 即该篇不通过）：

| # | check | 判据 |
|---|---|---|
| 1 | `title_has_primary` | 主词实词 ≥60% 出现在 `<title>` |
| 2 | `h1_has_primary` | 主词实词 ≥60% 出现在唯一 H1 |
| 3 | `first100_has_primary` | 主词实词 ≥60% 出现在正文前 100 词（answer-first） |
| 4 | `meta_description_present` | meta description 存在且含主词（≥40%）或某个副词（≥60%） |
| 5 | `canonical_present` | canonical 存在 |
| 6 | `jsonld_present` | 至少 1 个 `application/ld+json` |
| 7 | `internal_links` | 站内链接 ≥3 |
| 8 | `word_count_band` | 字数 ≥ `content-plan.json` 给的 `word_band` 下限 |

结果语义（不许含糊）：

| 结果 | 含义 | 处置 |
|---|---|---|
| `PASS` | 8 项全过 | `--write-back` 把 `coverage.status=covered` + `verified_at` 回写 `keywords.json` |
| `FAIL` | 词没落地 | 报告列 `failed_checks`；补齐 title/H1/首段词位后重发重验，**禁止**写「已优化」 |
| `NOT_PUBLISHED` | 页面 403/404/取不到 | 先发布或先用带章 URL 重取；既不算过也不算失败 |

- exit code：`0` = 无 FAIL；`1` = 有 FAIL；`2` = 输入错误。CI/日报按 exit code 判。

### 0.5 补充机器断言（vendored claude-seo，发布后同跑）

词位断言之外，加三件确定性核验，避免「词落了但质量/事实/schema 仍坏」：

```bash
S=~/.agents/skills/weline-opc/capabilities/seo/_vendor/claude-seo/scripts
# ① 结构化数据：页内 JSON-LD 数量/有效性（与 §2 仓内断言互补）
python3 $S/page_checks.py --url <发布 URL> --json        # 看 facts.jsonld_blocks / jsonld_invalid
# ② 内容质量：QRG 对齐（发现薄内容/堆词/AI 腔）
python3 $S/content_quality.py /tmp/published.html --json
# ③ 事实核：可验证主张 vs 引用缺口（未引用的统计/权威句会被点名）
python3 $S/content_verify.py /tmp/published.md --json
```
判读：`content_quality.flags` 与 `content_verify` 的未引用主张进报告 `notes`，**不改** PASS/FAIL 主判据
（主判据仍是 8 项词位 + §2 JSON-LD 断言）；任何一项进报告都要带证据，不许「感觉可以」。 
- Cloudflare/WAF 站点：脚本已带浏览器 UA；仍 403 时改用 ego 打开页面取 HTML 存本地，再手工核对同样 8 项（报告里写「浏览器取证」）。
- 需要绕 FPC 缓存时在同域 URL 后加 `w_fpc_pierce=<secret>`（取法见交付地址规则），别把章写进脚本默认值。

## 1. 前台 Weline 面板（给人看的问题清单）

1. **确认面板是否可开**
   - 生产：站点存在穿章密钥（`FpcPierceStamp::readSecret() !== ''`）即注入瘦引子；无需 `enable_in_prod`、无需 `token_hash`（二者均已废弃删除）。
   - 本地：`DEV`/`DEBUG`/`WLS_DEV_MODE` 为真即可免穿章直开。若页面为升级前旧 FPC 缓存叶不含引子，先刷新该页 FPC 缓存。
2. **打开**：店面页空白处**不在输入框**敲 `weline`（依次输入 w-e-l-i-n-e）→ 生产 URL 自带 `w_fpc_pierce` 直接开，否则弹窗**填写穿章**（验证通过才挂载面板 DOM）；穿章只存当前标签页 `sessionStorage`，不写 Cookie。
3. **面板内看 SEO/性能**：SEO 页签（标题/描述/canonical/hreflang/JSON-LD/问题清单）；速度体检页签（图片宽高/JS 阻塞/Web Vitals，测完收起用右下角小浮卡定位复制）；耗时统计页签（TTFB、trace）。
4. **退出**：点面板右上「退出授权」即清掉 sessionStorage 穿章；关标签页也会自动失效。

## 2. JSON-LD 机器断言（结构化数据证据）

一条命令批量跑：

```bash
php tests/seo_audit_urls.php \
  --sitemap=https://<站点>/sitemaps/default/canonical/sitemap_weline-product-product_en-us_1.xml \
  --limit=20 --strict-merchant
```

输出 `SUMMARY total=… bad=… ok=…`，有 BAD 即 exit 1；`--strict-merchant` 校验
`hasMerchantReturnPolicy.merchantReturnDays` / `shippingDetails` / `brand` / `Organization` 联系信息。

再按需人工抽查 JSON-LD 原文：
- `curl` 页面取 `application/ld+json`，断言目标字段原文（如 `offers.hasMerchantReturnPolicy.merchantReturnDays`、`shippingDetails`、`brand`、`Organization.email`）；
- 需要绕过 FPC 时加 `w_fpc_pierce=<secret>`（取站点 `generated/framework/fpc_pierce_secret`），改过静态再叠 `_wb_nc=<ts>`；
- 抽样要覆盖多语言/多分类，别只看一个 PDP。

## 3. 收尾与硬约束

**收尾**：GSC 报错项逐条对应「JSON-LD 字段 → 证据片段」；词库对齐结果逐篇对应「主词 → 失败项 → 证据」；GSC 的「验证修正」只能由用户点（API 无此动作）。

- 开发人员穿章密钥不写进任何公开文档/汇报；只写「取法/存放位置」（验收交付链接除外，按仓内交付地址规则处理）。
- `app/code/Weline/**` 默认只读；改 Seo/Server 代码需用户原话授权。
- **面板 200 ≠ SEO 正确**；**页面 200 ≠ 词落位**——只认 §0/§2 的机器断言。
- 词库层回写只允许动 `coverage` / `performance` 两段；不许手改 `priority`/`cluster` 冒充结果。
- 没有 `content-plan.json` 时不要凭感觉验词：先让 `seo-geo` 产出词表（或明确写「本轮无词库，SEO 效果不可判」）。
