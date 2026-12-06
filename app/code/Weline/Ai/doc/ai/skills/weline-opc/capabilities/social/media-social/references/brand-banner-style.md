# 社媒品牌图风格：ink-paper-lockup（宣纸水墨 · 左徽右文）

来源：2026-10-29 用户指定的参考图（changanhanfu.com Facebook 封面 1640×624）。
副本：`websites/changanhanfu.com/media-social/art/reference-style-1640x624.png`。
渲染器：`scripts/render_brand_banner.py`（Pillow 确定性排版，禁止让生图模型写字）。

## 硬规则（用户指定，适用于所有站点 / 所有平台开号做图）

1. **封面与横幅禁止空白图**：不能只放水墨山水 / 纯色 / 无文字图，必须带文字号召（CTA）与域名。
2. **海外英语优先**：英文主标题字号最大；中文只做第二行辅助，不得反过来。
3. **文字只由脚本排版**：生图模型只允许产背景，不允许产文字 / 标志。
4. **一条横幅最多 5 行字**：eyebrow → 主标题（CTA）→ 英文副行 → 中文副行 → 域名。
5. **品牌色锁定**：宣纸底 + 深红 + 墨黑 + 金；禁止大红渐变块、促销贴纸、emoji、霓虹、多色蒙版。
6. **头像**：沿用品牌圆形徽记 + 中文标准字 + 英文名，不加口号；封面/横幅才放 CTA。

## 版式（基准 1640×624，按 min(W/1640, H/624) 等比缩放，左对齐、垂直居中）

| 元素 | 规格 |
|---|---|
| 顶栏 | 高 8（随比例缩放），红→金线性渐变 `#8E2A24 → #C89E27` |
| 圆形徽记 | 直径 214，中心 (258, 206)；纸色底 + 1px 金环 |
| 中文标准字 | 84px 宋体（Songti SC Bold），`#8E1E1A`，字距 6，圆心对齐 |
| 金色饰线 | y=462，宽 300，2px `#BFA46A`，中心菱形 |
| 英文标准字 | 21px Baskerville，字距 5，`#B08D57` |
| 竖分隔线 | x=410，y=168–412，2px `#BFA46A` |
| eyebrow | 22px Baskerville，字距 4，`#8E1E1A`，大写 |
| eyebrow 下金线 | y=181，宽 352，3px `#BFA46A` |
| 主标题（英文 CTA） | 56px Baskerville Bold，`#211D1A` |
| 英文副行 | 26px Baskerville，`#443A32` |
| 中文副行 | 25px 宋体，`#605448`，字距 3 |
| 域名 CTA | 36px Baskerville Bold，`#8E1E1A` |
| 背景水印 | 品牌中文名 0.17H，`#78604C`，alpha 22，落在 0.79W / 0.32H |

背景：站点原生宣纸水墨横幅（山水在右、竹在右、左侧留白），左侧叠纸色渐隐蒙版保证文字对比度；
顶部保留朱红印章，不加额外装饰。

## 文案模板（英文优先）

```
eyebrow_en:  TRADITIONAL CHINESE CLOTHING
headline_en: PARTNER WITH US            # 必须是号召句，不是品类名
sub_en:      Global wholesale & distribution  ·  OEM welcome
sub_cn:      海外批发 · 经销合作
cta:         changanhanfu.com           # 只放主域名，不放后台/内网地址
```

同类可选主标题：`WHOLESALE & PARTNERSHIP` / `BECOME A PARTNER` / `SOURCING MADE SIMPLE`；
禁止 `WELCOME TO OUR PAGE` 这类无号召句。

## 平台尺寸（注册开号必交）

| 用途 | 尺寸 | 说明 |
|---|---|---|
| Facebook 主页封面 | 1640×624 | 头像会压左下，重要文字保持在上 2/3 |
| X / Bluesky 横幅 | 1500×500 | 3:1 |
| YouTube 频道横幅 | 2560×1440 | 16:9，安全区居中 |
| 通用 16:9 | 1280×720 | 站内 / 邮件 / 文章头图 |
| LinkedIn 公司页 | 1128×191 | 超扁，当前布局需另做 compact 版，未验收前不生成 |
| Instagram / TikTok | 无横幅 | 只做头像 + 帖子首图 |

## 使用

```bash
python3 <skill>/scripts/render_brand_banner.py \
  --config websites/<site>/media-social/brand-banner.json
```

- 每站一份 `brand-banner.json`：品牌名、logo 源图与裁剪框、文案、背景源、输出列表与目录。
- 背景源必须是**未叠字的干净图**（存 `media-social/art/`），禁止拿已叠字成品当背景，避免套娃。
- 输出双份：`assets-brand-social/` 与 `social-assets/`（两目录历史同源）。
- 新站第一次做图先复制 changanhanfu 的 json 改字段，再跑 `--out-dir /tmp/preview` 肉眼验收。

## 验收（缺一即不合格）

- [ ] 文件尺寸与平台要求一致，图像非空白（灰度 stddev > 20）
- [ ] 英文主标题字号 > 中文副行；英文为第一视觉层级
- [ ] 有明确 CTA 与主域名；域名拼写正确
- [ ] 五行文字无裁切、无重叠；竖线不压字
- [ ] Logo 徽记完整圆形，不拉伸、不混入标准字下半截
- [ ] 顶栏渐变、纸色、深红、金与参考图一致
