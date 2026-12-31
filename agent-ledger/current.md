# Agent Ledger — current
# 窗口：最近 7 天 · 更新：2026-12-31

## 在制品

| agent_id | 会话/批次 | 状态 | 开始 | 摘要 |
|---|---|---|---|---|
| opencode-d8a921 | 本会话 | done | 12-15 01:00 | 删除耗材站 mro-demo 的 6 个 demo 产品（本地 + 生产） |
| opencode-ses_d85bdeeb | 本会话 | doing | 12-15 23:25 | 耗材站中英双语产品数据补全：核心字段、option 标签语料、品牌名中文全部清零（en 侧 CJK=0）；导入在飞需周期重跑幂等脚本直至结束 |
| dsh-session-3ffb7b74 | 本会话 | done | 12-16 19:40 | 用户授权两项已完成上线：①stalwart 0.16.19→0.16.26 + dkimVerify strict→relaxed（真因=配置残留，装上日起从未发出过信），submission 探针 created、acq outreach 探针 PASS、管理面/日志修复；②聊天默认模型换绑 auto/free + is_default 钉换（kimi-k3 无钥上游不认），ego 真机回合成功。剩余：daocharms core:update 未完成；磁盘 91% 待 housekeeping；7 封孤儿草稿是否补发待业务确认。注意：Product 4 文件仍是别的会话在飞脏改勿动 |
| dsh-session-3ffb7b74 | 本会话 | done | 12-16 22:03 | daocharms 部署链补齐：核心停在 11-18 e554c16f3 + 15:10 core:update 中断死锁。清锁 → core:update -b release-0b2e9bf948 -f（44 新增+25875 更新）→ s:up -f（16m40s）→ server:reload → maintenance:disable。主题 rsync 上传（Amayum/official 父主题生产缺失导致 /contact 500）→ theme:update -t daocharms 代次 tu-20261216-232015。Amayum 业务模块 38 文件 gap（Helper/AmayumView 缺失）→ rsync 补齐 → /contact 200。验收：/ /products /contact 全 200 亚秒；磁盘 86%（6.7G 剩）。已知遗留：/case-studies 404 本机同样复现（既有缺陷非本次引入，推断 hyphen→camelCase 控制器解析问题未验证）；daocharms 无邮局域名 outreach 探针不适用；stalwart recovery env 收尾未做 |
| dsh-session-3ffb7b74 | 本会话 | done | 12-16 18:00 | 已清僵尸文件锁 30+（脑模型仓/playinginchina/dev-tmp）+ 获客链 13 把死锁全部释放（owner=f2208c03 已死会话） |
| opencode-ses_d5ec1637 | 本会话 | blocked | 12-23 13:10 | 耗材站 specpartssupply.com 协助预热：生产 grant 已生成、本机 assist #5 已登记；生产库快照 21M 导入本地 MySQL 副本 `weline_spec_mro_replica`（712 表）；全量 480 页渲染完成 0 失败（~1.3s/页）。回传被目标站卡住：同步端点 POST 挂起、WLS 后台无响应、SSH banner 超时（店面静态根仍 200）。#5 已置 stopped 防巡检空转；待目标机恢复后 push→activate→验收 HIT |
| lead-hanfu-overlap-1231 | 本会话 | done | 12-31 04:20 | 汉服站 /new-arrivals 响应式重叠排查（纯诊断零文件改动）：ego 真机 16 宽度实测锁定重叠区间——1180–1512 右下滑槽压最右商品图（ow21–60）；≤901 左社条压部门卡左缘（ow8–9）；≤834 左下滑槽整块压第 1 商品图；≥1600 零重叠。根因=浮层槽无任何响应式避让（storefront-float-layer.css 仅一条 @720px 媒体查询缩 inset）+ new-arrivals grid 断点不让位浮层。修复三方向已给待用户批准。浏览器已收口（空间关闭无残留） |
| lead-hanfu-overlap-1231 | 本会话 | done | 12-31 08:50 | 汉服站浮层让位 v2 修复落地+全链路验证：storefront-float-layer.css +33 行三条让位带（display:none !important——start≤900 / middle-start 768–901 / end 1180–1512；根因=SSR 内联发布样式 ID 选择器无 !important 压过文件类规则致 v1 失效）；重发布 5 镜像+清缓存后 ego 18 宽度×2 滚动位复扫三条带全命中、边界精确、带外零回归；4 测试 3 过 1 既有无关失败（weline-theme-editor.js 含被禁拼接串，HEAD 即失败，12-25 提交遗留）。浏览器已收口 |

### dsh-session-3ffb7b74 · 2026-12-16
- **做什么**：接手 session-ae9a9182 未完成链。已完成：清锁；入库 commit 5a4bcb2e30（agent-chat 失败文案 reason 优先）、ae4b88634b（探针 www 归一）、OPC 1688 模板 commit。双气泡修复（d038cee8e8）已 deploy:upgrade 上线（pub/static sha=source sha=18422c27b958，guard=4，curl 200 已验证）
- **打算动**：无 app/code 写入计划；只读诊断 stalwart 邮件发送 forbiddenToSend（两台服务器 aiweline/changanhanfu 同病）；ego 验收 /agent/frontend/chat
- **锁**：无长期锁，随用随放
- **发现**：获客 outreach 在 aiweline/changanhanfu 两机探针全 FAIL：`touchLead` 返回 `send_failed: 邮件提交失败：forbiddenToSend`（JMAP EmailSubmission/set 被 stalwart 拒）；stalwart 管理 API 401（admin-credentials.json 与 /etc/weline/mail-admin.credential 凭据对不上），外网 tcp/25 被封（云厂商默认）。推断：10-19 recovery 事件后凭据轮换未同步
- **架构变更**：无
- **进展**：生产聊天修复链已上线验收。19:00 截止证据：①本地 AgentEngineTest 30/30 OK（modality 护栏测试在内），模块级 8 个失败全部是 DeliverableTagCodecTest 既有欠债（'values' 键测试没跟上代码，与本批修复无关）；②core:update -b dev -f + setup:upgrade 双链完成（另一并行会话同推 dev，最终 tree 一致），新静态构建号 f50ed23fa323 已落地；③线上 agent-chat.min.js 含 `p.reason || p.error || p.message` 提取链（count=1）、agent-flow.min.js finishedOnce guard（count=4）；④ego 真机验收：失败卡显示「模型 API 密钥无效或已过期…（模型 kimi-k3 缺少API密钥配置 点击前往配置供应商账户…）」=reason 文案落地，失败回合只有 1 个终态卡、（无输出）气泡=0，正路径 auto/free 模型回合成功回「好」；⑤截图 /tmp/agent-chat-final-verify-1797418734811.png(132K)、/tmp/agent-chat-success-path-1797418848887.png(135K)。根因链：kimi-k3 catalog 裸模型 config.api_key 空 + magpie knows no model "kimi-k3"（bare 名未映射）+ gemini-2.5-flash-image 错绑文本角色（已被 modality 护栏挡）。配置债务未清：catalog 裸模型密钥/上游映射、deepseek 账户 key 失效，待用户决策。stalwart forbiddenToSend 诊断子智能体仍在跑。
- **进展**：进行中

## 条目详情

### opencode-d8a921 · 2026-12-15
- **做什么**：删除耗材站 specpartssupply.com（本机 website #1116 / 生产 website_id=1）的 6 个 demo 产品（GSK-SIL-58MM、FLT-PP-5UM-10、NYL-MC-BUSH-40、INS-HS-3TO1-KIT、FST-SS304-M6-100、GSK-EPDM-FF80）
- **打算动**：本地 PG `mig_clone_productcurrent20260810_20260810022347_e07e` 的 `w_product_ws_1116_*`；生产 fcdc `/www/wwwroot/specpartssupply.com`（MySQL `weline_specpartssupply_com` + `pub/media/mro/*.svg`）
- **锁**：无
- **发现**：执行期间本机有另一个进程正在向 mro-demo 持续导入 1688 商品（A2-*，product_id 440+，12-15 01:10 之后仍在新增）——未干预，删除只针对 6 个 demo SKU
- **架构变更**：无
- **进展**：完成。两个环境的产品及占位 SVG 已删；本地搜索文档 438 行、B2B 阶梯价 54 行已清；生产 `server:reload` 尝试失败（surge 64s 未 READY），canonical worker 未被 drain，站点 loopback 探活 200

| lead-hanfu-ops-1217 | hanfu-audience-research-20261217 | doing | 12-17 13:27 | 汉服运营R1：三席取证完成——社媒10需求簇全verified（购>穿>外国人礼仪>款识>历史>名称>场合>DIY>旅拍>纹样弱）；国际席 Top3 越/泰/日 strong、印尼马来次强、柬埔寨弱；盘点席 240篇：ethnic-world-dress118占半、纹样1篇、why-interested 0篇 gap。汇总 round1-synthesis.md 落盘：需求×覆盖矩阵+三语选题+站点建议（vi/th/ja locale 缺失是 blocked 决策项）。本轮只读未改站。下一轮：选题成稿+纹样图谱首文+locale 决策。

| lead-hanfu-ops-1217 | hanfu-audience-R3-deploy | done | 12-17 14:55 | 纹样文上线 changanhanfu.com：3表备份 var/backup/blog-audience-r1-motif-20261217141519 → rsync seed/locale-pack×8/封面 → weline 身份 seed created=2 + upsert ×8 → 10/10 locale 全200（title 各语种命中，封面 200/77520B）。4页冷渲染503重试后转200=队列超时非永久失败（load≈14）。 |

| lead-hanfu-ops-1217 | hanfu-audience-R4-why | done | 12-17 15:30 | 第二篇缺口文「为什么世界迷上汉服」上线：5通道动机拆解（复兴/古装剧/旅拍/场合/日常），Met 70588 十二章纹女袍封面；本地 zh+en created=2，线上同；8 locale-pack upsert created=1×8。10/10 locale 穿章探活 200（ar 冷渲染 503→重试 200 同 R3 模式）。翻译席 loc-b 自发 commit+push（996cd0820a 仅含其4文件，已记反例，脏改未动）。备份 var/backup/blog-audience-r2-why-20261217150222。 |

| lead-hanfu-ops-1217 | hanfu-audience-R5-name | done | 12-17 16:55 | 「为什么叫汉服」上线 zh+en（hanfu-name-origin/-en，10/10 前序模式复用）：词源拆解（汉=汉族非汉朝、2003 复兴定名、hanbok/kimono/qipao/áo dài 边界），Met 36445 史晨碑拓片封面。vi_VN 包已译但被 resolver localeSlugSuffixMap 白名单挡（unsupported locale），用户拍板「就研究支持的语言」→ 放弃越南语，pack 留仓。曾遇 dispatcher 全站超时（000/503）→ server:reload 滚动重启恢复。备份 var/backup/blog-audience-r3-name-20261217155351。 |

| lead-hanfu-ops-1217 | hanfu-audience-R6-parts | done | 12-17 17:06 | 「这套汉服叫什么」上线 zh+en+id（hanfu-parts-guide/-en/-id）：部件名速查（命名规律=形制字+结构修饰，上衣/下装/外罩/连体四类+Taobao检索词），Cleveland 1983.32 清嘉庆吉服 CC0 封面。vi→id 因 localeSlugSuffixMap 白名单。备份 var/backup/blog-audience-r4-parts-20261217170412。 |

| lead-hanfu-ops-1217 | hanfu-audience-R7-costume | done | 12-17 17:24 | 「剧服vs真汉服」上线 zh+en+id（hanfu-vs-costume/-en/-id）：5 失真点（袖型/放量/面料/工艺/结构）+ 观剧自查清单 + 剧服元素可不可入真汉服。东汉舞伎俑（Sichuan 100s CE）封面。备份 var/backup/blog-audience-r5-costume-20261217171405。id upsert 跑约 10min 才完（一度 000 探活中断）。 |

| lead-hanfu-ops-1217 | hanfu-audience-R8-diy | done | 12-17 17:50 | 「想自己做汉服」上线 zh+en+id（hanfu-diy-guide/-en/-id）：DIY 全流程（选形制马面裙起→找可调纸样→选面料→4工艺→5坑→周路线）。元明云肩绣片 CC0 封面。备份 var/backup/blog-audience-r6-diy-20261217173356。 |

| lead-hanfu-ops-1217 | hanfu-audience-R9-floral | done | 12-17 18:05 | 「汉服花卉纹样字典」上线 zh+en+id（hanfu-floral-motifs/-en/-id）：牡丹/莲/梅/兰/菊/宝相花/缠枝/折枝八种花+速查法。明景德镇梅瓶 CC0 封面。备份 var/backup/blog-audience-r8-flower-20261217175430。 |

### lead-hanfu-overlap-1231 · 2026-12-31
- **做什么**：用户报汉服站（changanhanfu.test.weline.com）/new-arrivals 响应式重叠：左侧社交浮条压「部门」筛选卡左缘、右侧浮条压商品图。纯诊断：ego 真机 16 宽度（1920/1740/1600/1512/1440/1366/1280/1180/1024/992/901/834/768/600/480/390）实测 + 浮层 CSS 与 new-arrivals 模板源码逐字阅读。
- **打算动**：零文件改动。app/code/Weline/** 只读诊断；修复需用户明确许可 + 工程流程（prepare_project 等）。
- **锁**：无。
- **发现**：①重叠区间（已验证，ego 实测）：≥1600 零重叠；1180–1512 `slot--end`（右下 60×60）压最右商品图 ow21–60px；768–901 `slot--middle-start`（左社条 x0 w≈43–45）压部门卡左缘 ow8–9/oh136；≤834 `slot--start`（左下 172×131）整块压第 1 商品图左下 ow172/oh122+；≤600 部门抽屉 off-canvas（关闭态正常）但 start 仍压图。②根因（已验证，源码）：`Theme/view/statics/css/storefront-float-layer.css` 槽位 absolute 贴视口八方向（:52-100），唯一媒体查询 @720px 只缩 inset/FAB（:475-543），全文件无任何让槽隐藏/移让避让内容的规则，内容侧也无预留 padding；`Product/view/templates/frontend/new-arrivals/index.phtml` grid 断点 :299-314（4 列→3@68rem→2@48rem→1@32rem）全文件无浮层避让。③误报排除：img 盒宽于卡片（298 vs 244@1740；298 vs 220@992）但 docScrollW==innerWidth 无横向滚动、被容器裁切，列视觉干净非可见缺陷（推断：卡片 overflow 未直测）。④用户截图组合（桌面 4 列+左缘压部门卡+右条压第 4 图）在 16 宽度均未复现（左缘重叠仅 ≤901 且当时 grid 已 2 列）；坐实需用户窗口内宽/筛选抽屉是否展开（未验证）。⑤站柜 websites/changanhanfu.com/changan-hanfu-store/ CSS 覆盖未查（未验证）。
- **架构变更**：无。
- **进展**：完成。收口证据：task.finish({keep:[]}) → {"spaceId":6,"closedSpace":true,"closedManagedLabels":["p1"]}，runtime 标记 [6 hanfu-overlap-diag closed]，listTaskSpaces() 无在飞残留（id 6 为带 taskId 的历史登记记录）；ps -Ax | grep -c 'ego lite.app' = 24（用户常驻 ego lite 应用与 helper 进程，非本任务残留页）。截图只引用路径：/tmp/hanfu-new-arrivals-1740.png（859181B）。修复三方向已给：内容侧避让（冲突区间页面级留 gutter）/ 槽侧让位（浮层 CSS 加断点隐藏或移让）/ grid 让位（调 new-arrivals 断点或加右 padding）；均待批准后实施。

### lead-hanfu-overlap-1231 · 2026-12-31（v2 修复收工）
- **做什么**：承接同日 04:20 诊断条目，按「槽侧让位」方向实施修复并全链路验证。注：本修复阶段未单独登记开工（沿用诊断期条目），此处补收工总结。
- **结果**：①修复落地 `app/code/Weline/Theme/view/statics/css/storefront-float-layer.css` +33/-0（v2 marker L545；shasum 改后 1ed16eeeacfed11bc15ef3f3d736ba557261b7fb5cda6d4e0fa6c05fe3e58c57 / HEAD d7baa089e938d8df8c4e520f6f26344b8f8d18befa3ed3ddcca10f23fc9a3342），三条让位规则 `display: none !important`：start ≤900（L560-564）/ middle-start 768–901（L566-570）/ end 1180–1512（L572-576）。根因=页面 SSR 内联发布样式带 ID 选择器（`body #w-storefront-float-layer .w-storefront-float-layer__slot--start{display:flex}`，prio=""）特异性压过文件普通类规则，v1 让位规则失效；v2 加 !important 按重要性层胜出。②生效链：重发布 hosts=5 镜像 grep 全命中 v2 marker → cache:clear（43 池清/12 持久跳过）→ fpc:clear 范围=1 URL → loopback 单次 curl HTTP/2 200 + x-wls-fpc-status: MISS + x-weline-title-locale: zh_Hans_CN|ok|新到汉服 | 长安汉服。③CSSOM 实时证据（探针 1308×785）：三条 v2 规则在场且 prio=important、media 正确；内联竞争规则仍在场 prio=""；CSS_FETCH 页面实际 URL status=200 len=20993 hasV2Marker=true。④ego 真机 18 宽度×2 滚动位复扫（375/414/768/834/900/901/950/1024/1179/1180/1280/1366/1440/1512/1513/1550/1600/1920；数据 dev/tmp/2026-12-31-float-layer-resweep{,2,3}.json）：三条让位带全命中——start ≤900 全 none、>900 全 flex 172×131；middle-start 768–901 全 none、带外可见；end 1180–1512 全 none、带外可见；边界精确（900→none/901→flex、901 上界 none、1179→可见/1180→none、1512→none/1513→可见）；375 start=none 实锤内联 flex 被 !important 压过。带外可见性与修前一致（零回归）。⑤测试（php -d opcache.enable_cli=0 bin/w phpunit:run）：MiniCartDrawerStackingContractTest OK（1 测 6 断言）/ FloatChromeCriticalParityTest OK（9 测 78 断言）/ StorefrontFloatLayerQuickLoginContractTest OK（5 测 10 断言）/ ThemeViewContractsTest 1 既有失败（见发现①）。
- **实际改动文件**：`app/code/Weline/Theme/view/statics/css/storefront-float-layer.css`（+33/-0，唯一 app/code 改动）；`dev/session/2026-12-31-republish-float-layer-css.php`（重发布脚本）；`dev/tmp/2026-12-31-float-layer-resweep{,2,3}.json`（复扫数据）——dev/ 下两批为 gitignore 工作文件。未改 PHP 类，无需 server:reload。
- **发现的问题**：①ThemeViewContractsTest 1 失败=HEAD 既有、与本改动无关（已验证）：子契约 `ThemeEditorTypedFileImagePicker::testThemeEditorActionUrlsAreBinQueryPathSafe`（ThemeViewContractsTest.php:2678）`assertStringNotContainsString("config.apiBase + '/update-sort'", $src)`，$src=`Theme/view/statics/ui/pages/weline-theme-editor.js`；grep -c 该串=1（确在文件中→NotContains 必失败）；该 JS 与测试文件 git status/diff 均为空（clean，磁盘即 HEAD），JS 最后提交 3179b71ef3（12-25 11:37 按钮体系收敛）→ HEAD 即失败，非本次引入；未修（非本次范围）。②带外既有压叠观察项（修前同可见态即存在，只报不改）：375/414 middle-start×card0(33×222)、end×card0/1(40×40)、side×card0(44×50)；768–900 end×card1/3(60×60/60×41)、side×card1；901–1179 end×card2/5(48–52×60)、start/middle-start×sidebar；1280–1512 middle-start×sidebar(5–9px)、side×card2/3(27–32×50)、start×sidebar 局部；1550–1920 start×sidebar(42–86px 局部)。③测量备注：首轮 900/1280/1440/1600 顶部位 scrollY 漂移至 62（疑似 scroll anchoring 迟到 tick），已在真实 scrollY=0 重测（resweep3 topOk 全 true），display 结论不受影响；375/1513 首轮 scrollY===0 等待超时（滚动恢复竞态），settle 重试后成功。
- **架构变更**：无。
- **遗留**：无阻塞遗留。ego 任务空间 id=7 已 task.finish({keep:[]}) → {"spaceId":7,"closedSpace":true,"closedManagedLabels":["p1"]}，runtime 标记 closed，无在飞残留。内联冲突规则确切产线未验证（候选 SharedChromeService::emitFloatLayerCriticalCss，推断），修复不依赖该结论。ThemeViewContractsTest 既有失败待后续会话处理（12-25 提交遗留）。
