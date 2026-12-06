# proof-kb 事实库合同（品牌事实/数字卡片库）

> **借鉴**：Illyism/seo-skills 的 `kb/` 卡片库——治「文案漂移」：同一品牌事实在 10 篇文案里写出 10 个版本。
> **规则**：所有 drafting 类能力（content/* 全部、social/*-writer、marketing/saas-landing-page 等）
> 动笔前**必须**先拉本库；凡是「数字/承诺/事实」类表述，只能引用卡片，禁止现场编。

## 1. 库结构

```
~/.weline-ops/kb/                      # 全局事实库（跨站共享的公司级事实）
└── cards/
    ├── company-weline.yaml            # 公司级卡片
    └── ...

~/.weline-ops/sites/<domain>/kb/       # 站点级事实库（该站专属）
└── cards/
    ├── product-xxx.yaml               # 产品事实
    ├── proof-review-001.yaml          # 用户好评证据
    └── number-price-001.yaml          # 价格类数字
```

**优先级**：站点级 > 全局级。同 key 冲突时站点级胜出，并在报告中标注 `kb_override`。

## 2. 卡片 schema（硬）

```yaml
# cards/<slug>.yaml —— 一张卡 = 一个可引用事实
id: proof-review-001            # 唯一 slug，引用锚点
kind: proof | number | claim | spec | policy
  # proof  —— 第三方证据（好评/案例/媒体报道）
  # number —— 可核验数字（价格/尺寸/时效/数量）
  # claim  —— 品牌主张（"7天无理由"）
  # spec   —— 产品规格事实
  # policy —— 合规/政策边界（不能说什么的也算）
domain: changanhanfu.com        # 站点级卡必填；全局卡写 _global
statement: "唐制诃子裙复原款支持量身定制，不加价"   # 可直接进文案的 canonical 表述
statement_en: "Custom sizing included at no extra cost"  # 多语种按需扩展
evidence:
  source: "https://changanhanfu.com/policy 或 用户访谈 2026-11-20"
  verified_at: 2026-11-20
  evidence_level: measured | stated | unverified
    # measured   —— 有一手数据/文件佐证
    # stated     —— 用户/老板口述，未二次核验
    # unverified —— 待核（drafting 禁止引用此级）
confidence: high | mid | low
tags: [复原款, 定制, 价格]
do_not_say:                     # 边界：本事实的反面清单（可选）
  - "免费定制"                  # 不能说免费——是包含在售价内
supersedes: null                # 被新卡取代时填新卡 id
created_by: R_content | human
created_at: 2026-11-27
```

## 3. drafting 强制拉取规则（硬）

1. **动笔前**：content/social/marketing 任何 drafting 能力第一步扫描
   `~/.weline-ops/kb/cards/` + `~/.weline-ops/sites/<domain>/kb/cards/`，
   把 `evidence_level != unverified` 的卡按 tags 相关度拉进上下文。
2. **引用格式**：文案中的数字/承诺/事实句，末尾（内部草稿）标注 `[kb:<id>]`；
   终稿对外发布前由排版去掉标注，但**归档稿必须保留**便于审计。
3. **无卡即停**：要写的事实找不到对应卡 → 两个选择：
   - a) 写通用表述（不含具体数字/承诺）；
   - b) 先建卡（向用户或一手来源取证）再写。
   **禁止凭印象写数字**——与 `evidence-real-web.md` 的禁造数同级。
4. **unverified 卡**：可以存在（作为待核清单），但 drafting 禁止引用。

## 4. route-fact 联动更新（硬）

- 任何能力在执行中发现「事实变了」（价格调整/政策更新/产品下架）：
  ① 更新或新建卡（`verified_at` 刷新）；② 旧卡 `supersedes` 指向新卡，**不删除**（可追溯）；
  ③ 报告 `§kb_updates` 列出本轮变更。
- `verifier` / `drift-watcher` 验收时把「线上文案与 kb 卡片一致性」纳入 drift 检查：
  线上写着卡片已推翻的表述 = drift 命中，回炉。
- 用户口头纠正一个事实 = **立即建/改卡**，不能只改当下这篇文案。

## 5. 建站与维护

- **新站冷启动**：`site-profiler` 产出画像后，必须由用户/老板过一遍建首批卡
  （价格带/核心卖点/边界清单至少 3 张），否则 content 排产不得启动（fail-closed）。
- **盘点命令**：`grep -rl "evidence_level: unverified" ~/.weline-ops/kb ~/.weline-ops/sites/*/kb`
  = 待核清单，周运时过一遍。
- **卡片不在多而在准**：单站 20-50 张是健康水位；超过 100 张考虑合并同类。

## 6. 与三级证据标签的关系

`_shared/evidence-labels.md` 管的是**运营数据**（流量/排名/粉丝数）；
proof-kb 管的是**品牌事实**（产品/承诺/价格/政策）。两者互补，互不替代。
