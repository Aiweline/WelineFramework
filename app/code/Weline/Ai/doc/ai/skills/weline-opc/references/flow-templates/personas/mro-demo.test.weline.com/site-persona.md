# mro-demo.test.weline.com 网站画像（1688 产品导入专用）

status: draft-pending-user-confirm
created: 2026-12-16（1688 产品导入模板 PI_PERSONA 步分析成稿；存储位置按用户裁决在项目资料库流程目录）

## 1. 站点一句话
本地耗材（MRO consumables）英文独立站（Weline 框架本地实例，website 1116），
卖给海外维修/采购买家的密封、紧固、切削、焊接、PPE 等耗材与替换件，
变现 = 在线售卖（USD = 1688 CNY 原价 ×20，不换汇）。

## 2. 人群画像
| 人群 | 进站意图 | 决策障碍 | 变现点 |
|---|---|---|---|
| 海外小工坊/维修店采购 | 按尺寸/材质/型号找耗材替换件 | 规格对不对、量够不够 | 直接下单 |
| 维护工程师 | 按型号补件（轴承/密封/滤材） | 兼容性确认 | 直接下单 |

（推断，待用户确认）

## 3. 类目结构（实测 category-map.json，15 类）
Sealing & Gaskets / Filtration Media / Wear & Replacement Parts / Fasteners & Hardware /
Electrical Consumables / Abrasives & Grinding / Cutting Tools / Welding & Brazing /
Safety & PPE / Measuring Tools / Cleaning & Maintenance / Packaging Consumables /
Laser Cutting Consumables / Plasma Cutting Consumables / misc-mro-import（兜底桶）

## 4. SEO/GEO 缺陷基线
- 未单独审计（n/a）；库存规模以本地库在售品为准。

## 5. 变现与转化路径
类目页 → PDP 选规格（URL 带规格参数）→ 加入购物车。价格 sanity：>¥100k 脏值拦截。

## 6. 数据通道状态（2026-12-16 实测）
- 翻译端点本地 Splash（127.0.0.1:8000）：未运行（curl 000 连接拒绝）→ 单品跑通用智能体亲译兜底并回填 translate-cache；批量前须先起端点（MRO_TRANSLATE_URL 可换）。
- 导入执行：local_cli（站点根 `app/design/Weline/mro/scripts/import-1688-catalog.php`，Repository/Service 写入，幂等 SKU=A2-{item_id}）。
- 远端站扩展：remote_ssh_cli / remote_api（账户+token env 引用，禁止明文落文件）。

## 7. 找品锚点（1688 侧）
- 只找 §3 类目内耗材/替换件；优先有颜色/型号规格且带规格原图的品。
- 导入前 SKU 查重；规格图只取原图（剥 _sum/尺寸后缀，宽≥300 校验）。
- 规格名与文本全译 en_US，零 CJK（规格名落 OptionLocalDescription）。

## 8. 红线与口径
- 全部走 Repository/Service 写入，禁止裸 SQL；确定性 UUID；store0+实体店双写。
- 验收：PDP 英文标题/规格名零 CJK、规格图 naturalWidth≥300、点规格画廊切图、URL 反选命中、价格 sane。

## 9. 需求缺口
| 缺口 | 影响 | 谁能补 | 预计耗时 |
|---|---|---|---|
| 翻译端点未运行 | 批量翻译管线不可用（单品亲译兜底） | 本地起 Splash 或给远端端点 | 待定 |
| 画像待用户确认 | PI_PERSONA 闸门未过前仅草案效力 | 用户 | 1 次确认 |
