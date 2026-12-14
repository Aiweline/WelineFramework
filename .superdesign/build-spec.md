# 跨境汉服 B2B/B2C · 页面施工规范（worker 必读）

## 目标站点
新站柜：`/Users/weline/Project/Official/框架/websites/changanhanfu-b2b/ui/design/`
参照现网：`/Users/weline/Project/Official/框架/websites/changanhanfu.com/ui/design/`（视觉与文案来源）

## 你要做什么
写**静态 HTML 设计稿**页面（与现网 UI v2 设计稿同规格，可直接双击打开）。
**不要**改任何 `app/code/**`、不要改 `app/design/**`、不要动 `websites/changanhanfu.com/**`。
你只拥有被分配给你的那几个页面文件的写权限。

## 已存在的公共资源（**只读引用，不要改**）
- `_design-v2.css` — 主设计系统（token + 控件）
- `_design-b2b.css` — B2B 批发层新增组件（vipcard / depositsplit / modeswitch / creditinput / flowsteps / channels / tbc / factory / exportchain / rules / inquiry / vipbadge / rfqline / wtoolbar / ratiobox）
- `_design-v2.js` — 交互（购物袋抽屉 / 搜索面板 / 尺码弹窗 / 折叠 / 商品数据 / 排序筛选 / reveal 动画 / toast）
- `_chrome.js` — **注入页头 + 页脚 + 顶栏**。每个页面只需放一个空的 `<div data-chrome></div>`，脚本会插入 chrome。
- `assets/products/*.webp` — 8 张真实商品图（jinyu / luoshen / shaohua / qiuyun / jiuwei / fuyao / liujin / chunbu）
- `assets/ui-v2/*.webp` — 编辑图（hero-oriental / chapter-tang / chapter-song / chapter-ming / atelier-scene / atelier-detail / atelier / paper-texture.svg）

## 页面骨架（严格照抄这个结构）
```html
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title>长安汉服 · 页面标题</title>
<link rel="stylesheet" href="_design-v2.css?v=20261208a" />
<link rel="stylesheet" href="_design-b2b.css?v=20261208a" />
<script src="_chrome.js?v=20261208a" defer></script>
<script src="_design-v2.js?v=20261110e" defer></script>
</head>
<body data-nav="Hanfu">

<div data-chrome></div>

<!-- 面包屑（有需要才加） -->
<nav class="crumbs" aria-label="Breadcrumb">
  <a href="home.html">Home</a><span>/</span>
  <span>当前页</span>
</nav>

<!-- 页面主体 -->

<div class="trust-strip">
  <div><b>…</b>…</div><div><b>…</b>…</div><div><b>…</b>…</div><div><b>…</b>…</div>
</div>

</body>
</html>
```
`data-nav` 取值只能是：`Hanfu` / `Mamian` / `Wholesale` / `Size guide` / `Journal`
（对应 `_chrome.js` 里导航的高亮项；没有匹配就留空字符串。）

## 视觉硬钉（违反 = 返工）
1. **只用 `_design-v2.css` + `_design-b2b.css` 里的 class**。不写新的颜色值、不写新的 hex。
   需要新样式时，加到 `_design-b2b.css` 末尾（**你是唯一允许改这个文件的人**，改前先读）。
2. 主色朱砂 `--cinnabar` 是唯一强调色；金色 `--gold` 只用在深色面上。
   **禁止**黄橙促销贴纸堆、禁止渐变按钮、禁止圆角胶囊、禁止 emoji 当图标。
3. 版心由 `--gutter` 一条轨控制（1280 最大宽），不要写死 1280px 容器。
4. 标题用 `.h1` / `.h2` / `.h3`（serif），正文 sans，数字用 `font-variant-numeric: tabular-nums`。
5. 中文用「」《》標點混排要自然；文案风格：陈述句 + 数字，不堆形容词。
6. 断点 1180 / 960 / 560 —— 375 宽不能有横向滚动。
7. 商品图一律 `<img ... width= height= loading="lazy">`，引用 `assets/products/*.webp`。
8. 位图只许 `.webp`。不许生成 PNG/JPEG。

## 事实纪律（**最重要**）
- 所有数字必须来自下面的事实清单。**禁止编造** MOQ、批发单价、阶梯价、生产交期、样品费、
  Incoterm、付款方式/账期、报价有效期、报关关税文件 —— 这些一律用 `.tbc` 组件写成「待确认」。
  `.tbc` 用法：`<span class="tbc">起订量待确认</span>`
- 批发规则（13 档 VIP、定金 30%、授信 ≤80%、现金 ≥20%、FX 冻结、退货口径）照抄事实清单，
  **不要改口径**。
- 现有零售事实照抄事实清单（7–12 天、免关税美欧英、一次免费换码、30 天质量问题、
  333 款 / 4,576 SKU / 6 家工厂 / 16 家已扫供应商）。

## 事实清单（唯一数据来源）

### 品牌与工厂
- 站名：长安汉服 / CHANG'AN HANFU。运营主体：Chengdu Amayun Technology Co., Ltd.（成都阿玛云科技有限公司）
- 服务时间：周一至周五 09:00–18:00（法定节假日除外）
- 6 家曹县源头工厂：Huazhaoji Apparel（est.2023，51–100 人，成人汉服/马面裙）、
  Xinyao Garments（est.2014，101–200 人，汉服/演出服）、Jianzhou Apparel（est.2016，11–50 人，童装与成人汉服）、
  Caibao Garments（est.2018，11–50 人，专供汉服，库存现货）
- 曹县（山东）汉服产业带；16 家 1688 供应商已完成全店扫描（其中 6 家有合格汉服）
- 333 款已发布商品 / 4,576 个 EAV SKU / 7,030 张媒体
- 四步流程：Sampling 打样 → Production 生产 → Finishing & stock 后整入库 → Direct shipping 直发
- 三个角色：工厂打样 / 车间生产 / 工厂直发

### 零售事实
- 全球配送 7–12 天；质量��题 30 天
- 免关税：美/欧/英 prepaid；澳/加/新/中东到付
- 一次免费换码（30 天内，美/欧/英附预付标签）
- 支付：Visa / Mastercard / PayPal / Apple Pay
- 尺码 XS–2XL，cm 权威 / inch 镜像。列：Size / US / EU / Bust / Waist / Hip / Height / Hem
  XS 0–2 32–34 80–84 62–66 86–90 150–158 240
  S 4–6 36 84–88 66–70 90–94 155–163 250
  M 8–10 38–40 88–92 70–74 94–98 160–168 260
  L 12–14 42 92–98 74–80 98–104 163–172 270
  XL 16–18 44 98–104 80–86 104–110 165–175 280
  2XL 20–22 46–48 104–112 86–94 110–118 165–178 290
- 按形制选码：Ruqun 襦裙=胸围+裙长（叠穿偏大）/ 魏晋=身高+胸围（多垂坠偏大）/
  唐制=胸围+胸下围（高腰舒适偏大）/ 明制=腰围+臀围（臀围大偏大）/ 马面裙=腰围（取大腰围·可调系带）/
  大码=胸围+臀围（按量体不按标签）
- 松量三档：Close 贴合（宋制花鸟·明制领）/ Relaxed 宽松（魏晋叠穿·日常园游·首次穿着推荐）/ Inclusive 大码（同比例不硬拉伸）
- 零售价（真实抓取值）：Jin yu 高腰襦裙 $320.35；Luo shen fu 广袖直裾 $201.15；
  Shao hua 高腰马面裙 $113.24（原价 $119.20，-5%）；Qiu yun ji 明制马面裙 $193.70；
  Jiu wei 唐代诃子裙 $312.90；Fu yao 胸上襦裙 $101.32；Liu jin 胸上襦裙 $178.80；Chun bu wan 唐代诃子裙 $253.30
- 面料克重（演示值）：Jin yu 刺绣绢纹绸 210 g/m²；Luo shen fu 刺绣缎 240；Shao hua 印花丝混 180；
  Qiu yun ji 盘金织锦 320；Jiu wei 刺绣织锦 300；Fu yao 绢纱 118；Liu jin 刺绣真丝 200；Chun bu wan 真丝斜纹 220
- 朝代分布：唐制 106 / 明制 104 / 晋制 50 / 宋制 7 / 汉朝 6 / 魏晋 1
- 分类：女装（Ruqun 襦裙 / Aoqun 袄裙 / Mamian 马面裙 / Quju 曲裾 / Beizi 褙子 / Women Robes）、
  男装（Yuanling 圆领袍 / Zhishen 直身 / Lanshan 道袍 / Men Beizi 褙子）、童装（Girls / Boys）、
  配件（Hair & Crowns 发饰 / Footwear 鞋 / Belts & Pendants 腰封与吊坠 / Wraps & Capes 披帛）、
  套装场景（Daily 日常 / Wedding 婚礼 / Festival 节庆）
- 面料标签：polyester 涤纶 / silk 真丝 / zhijin 织金 / chiffon 雪纺；另有缎、绢纱、丝混
- 评价：收货 14 天后采集，描述「穿」不是「开箱」；一条 4.9 / 126 条评价，2 条 4.8 / 84，1 条 4.7 / 63 等
- 联盟分销：8% 佣金、专属折扣码、逐款分享链接、月度结算

### 批发事实（13 档 VIP —— 门槛 / 可抵扣额度，单位 USD）
VIP Level 0 (vip0, sort 0) 0 / 0
VIP1 (vip1, 1) 5,000 / 1,000
VIP Level 2 (vip2, 2) 15,000 / 2,500
VIP Level 3 (vip3, 3) 35,000 / 5,000
VIP Level 4 (vip4, 4) 70,000 / 10,000
VIP Level 5 (vip5, 5) 120,000 / 18,000
VIP Level 6 (vip6, 6) 200,000 / 30,000
VIP Level 7 (vip7, 7) 320,000 / 45,000
VIP Level 8 (vip8, 8) 450,000 / 60,000
VIP Level 9 (vip9, 9) 600,000 / 80,000
VIP Level 10 (vip10, 10) 750,000 / 100,000
VIP11 (vip11, 11) 900,000 / 120,000
VIP12 (vip12, 12) 1,000,000 / 150,000
- 升级规则：注册批准后从最低可用档开始，按**累计已付批发消费**自动升级
- 授信性质：资产类抵扣（非营销券），与全站支付抵扣无关；仅 B2B 订单可用；
  **只抵本期定金**，不抵尾款 / 运费 / 全额小计；用后从钱包扣减，同档消费不自动补充；
  耗尽后需升级或运营授信才能再增长
- 定金：含税商品小计 × 30%；尾款约 70% + 运费，商家确认后支付；
  批发不可用营销券与满减；运费走尾款不走定金
- 最低现金比：站点当前为 20%（授信最多覆盖 80%）；即便全额授信也要付现金定金，尾款仍须付
- 汇率：钱包记站点本位币（USD）；结算币种不同则按站点 FX 换算；
  可用上限 = min(换算后可用授信, 本期定金, 定金 − 最低现金可抵部分)；
  往返舍入超出可用余额时按钱包本位币 clamp 并可能调整显示金额；
  提交即冻结该单 FX 快照，支付过程不重新计价；无 FX 汇率时不能使用批发授信
- 批发退货：按质量 / 承运责任规则；正常在范围内的磨损（可熨的运输褶皱、轻微线头、
  约定容差内的批次色差）通常**不构成**退货理由；确认的质量问题需逐件或批次证据，
  按责任范围处理，一般不作整单无理由退货
- 批发目录：333 款商品 / 4,576 个 EAV SKU；规格轴为颜色 / 款式 / 尺码的真实组合，
  规格切换时商品主图跟随；**禁止**把款式、角色、图款、配件塞进颜色轴

## 交付
写完后用 Bash 自检并回报：
```
cd /Users/weline/Project/Official/框架/websites/changanhanfu-b2b/ui/design
for f in <你的文件名>; do
  echo "== $f"; grep -c 'class=' "$f"; grep -o 'href="[^"]*"' "$f" | grep -v '^href="#"' | grep -v 'assets/' | sort -u | head
done
```
并用 ego-browser 打开每个页面（`file://` 绝对路径）确认：
- 页头/页脚出现（`header.hd` 与 `footer.foot` 存在）
- 页面高度 ≥1800px
- `document.documentElement.scrollWidth <= window.innerWidth`（无横向滚动）
回报时给出每个页面的标题、块级结构清单、以及自检结果。
