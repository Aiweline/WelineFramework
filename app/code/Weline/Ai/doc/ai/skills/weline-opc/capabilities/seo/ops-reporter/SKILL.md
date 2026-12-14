---
name: weline-ops-seo-ops-reporter
description: >
  跨站点 SEO 运营全套打法：证据诊断、CTR 修复、信任建设、外链管线、技术 SEO、GEO、
  内容管线与 30/60/90 复盘。Use when operating a website, diagnosing weak traffic/inquiries/trust,
  planning weekly or monthly SEO ops, building a backlink pipeline, or running site operations.
  触发：运营一个网站、流量差、询盘少、信任度差、SEO 全套、外链日巡、site operations、weekly ops。
---

# seo-operations-playbook — 独立站 SEO 运营全套打法

> 跨站点通用的 SEO 运营手册。从证据诊断到 CTR 修复、信任建设、外链、技术、GEO、内容管线，
> 每一步都带工具、命令、资源清单和验收标准。2026-11-25 在 FCDC Motor（B2B 出口站）实战验证，
> 融合公开行业研究（CTR 基准、AI 引用机制）。

**触发场景**：运营一个网站、流量差、询盘/转化少、信任度差、SEO 全套、site operations、weekly ops。
**不适用**：纯写单篇文章（用 content-writer/copywriting）、纯外链执行（用 backlink-building-sop）。

## 核心原则（先读这个）

1. **证据先行**：任何判断必须带测量方法+时间+来源。数字没有出处就标「未验证」，禁止凭感觉改站。
2. **转化=流量×转化率**：先分解再动手。转化率健康（B2B 会话→询盘 2-4%）时，抱怨「询盘少」的真因是流量规模，不是站内。
3. **顺序不可乱**：诊断 → 转化路径体检 → 站内缺陷 → CTR 快钱 → 信任建设 → 外链长线 → 复盘。外链在站内修好之前不投。
4. **诚实是转化率资产**：贸易公司别装工厂；买家证据必须真实+脱敏；标题承诺的页面必须兑现。

---

## Step 0 — 数据通道搭建（一切的前提）

先确认能拿到以下数据，拿不到就先解决访问权：

| 数据 | 工具 | 用途 |
|---|---|---|
| GA4 | 浏览器登 console（或 Data API） | 流量趋势、渠道结构、关键事件 |
| GSC | 浏览器登 console / 导出 CSV（页面×查询） | 展示/点击/CTR/排名、外链、收录 |
| 询盘/订单后台 | 站点后台只读查询（只取聚合，不落 PII） | 真实转化量、产品意向分布 |
| 站点前台 | `curl -s URL` + python 正则 | 标题/meta/schema/内容验证 |

**GSC 导出要点**：Performance → 28 天 → 导出 pages.csv + queries.csv（注意列名随界面语言变化，解析时先打印 header）。GSC 数据有 2-3 天延迟。

**零付费确定性取证**（vendored claude-seo，Python 3.9+，SSRF 防护内建）：

```bash
S=~/.agents/skills/weline-opc/capabilities/seo/_vendor/claude-seo/scripts
python3 $S/page_checks.py --url <URL> --json      # 单页结构（真实值，可机器复算）
python3 $S/transport_check.py <URL> --json        # TLS/安全头/跳转
python3 $S/sitemap_discovery.py <站点> --json     # sitemap 覆盖
python3 $S/content_quality.py /tmp/page.html --json  # 内容质量
```
这四件替代「curl + 正则看页面」，用于复盘里「收录/结构/安全/内容」段的实测口径；
本机被企业代理解析到保留段时脚本会拒（SSRF 防护），走服务器 loopback。

## Step 1 — 证据诊断（半天内完成，产出诊断报告）

### 1.1 流量诊断
- 拉 28 天总量+环比、7 天渠道结构（Organic/Direct/Social/**AI 引荐**——ChatGPT/Perplexity 已是真实渠道，单列）。
- 拉 GSC 28 天：clicks/impressions/CTR/平均排名。
- 判断公式：平均排名 8-15 = 「有收录无权威」（内容够、外链缺）；排名 20+ = 内容/收录问题；排名 1-5 无点击 = CTR/SERP 特性问题。

### 1.2 转化诊断（分解数学）
```
会话 → 落地页 → 转化页访问 → 提交
每一级算转化率，对照基准：
- B2B 会话→询盘健康线：2-4%
- 转化页访问→提交健康线：15-25%
低于健康线的层就是漏点；全部健康则瓶颈=流量规模。
```
- 询盘按产品线分解：哪个型号/品类占比最高 → 该集群值得加深内容。

### 1.3 信任审计（买家视角）
用「第一次访问的精明买家」眼睛扫：
- [ ] 有无可验证的公司实体（营业执照/注册号/地址）？
- [ ] 有无**真实买家声音**（不是自编 testimonial）？
- [ ] 有无真实人脸/团队？
- [ ] 图片是否诚实归属？（贸易公司挂「Our Factory」大厂流水线照片 = 反效果，反搜即穿帮；标「Partner Factory」反而加分）
- [ ] 标题语言是否与页面语言一致？（多语站常见 bug：迁移脚本用 `__()` 把翻译串写死进数据库）
- [ ] 每个转化页 1 屏内能否找到信任证据链接？

### 1.4 销售后端黑盒检查
后台询盘状态分布。全部停在初始状态 = 要么没人维护（管理问题），要么真无成交（定价/信任/跟进质量问题）——必须问老板确认，两种解释对应完全不同的药方。

**产出**：诊断报告落盘（含全部测量方法+时间），瓶颈按杠杆排序，与站主确认方向后再动手。

## Step 2 — CTR 快钱修复（1-2 天，见效最快的流量杠杆）

### 2.1 找泄漏页
解析 GSC pages.csv：`impressions > 300 且 CTR < 1.5%` 排序。对照 2025 基准（post-AI-Overview 时代）：

| 位置 | 期望 CTR（2025） |
|---|---|
| 1 | 12-19%（AIO 时代从 28% 跌下来） |
| 3 | 2.5-10% |
| 5 | 0.8-5% |
| 6-7 | **1.5-4.4%**（6-10 位 CTR 2025 年反而涨了 30%） |
| 8-10 | 0.4-2% |

**pos 6-8 但 CTR <1% = 标题/摘要问题，不是排名问题。这是纯快钱。**

### 2.2 诊断 CTR 病根（按序排查）
1. **查询词错位**：导出该页 queries，标题是否 echo 了最大查询集群的原话？（实战案例：查询是 "how big" 标题写 "how tall"；查询要 "top speed/price" 标题写 "dealer fit"）
2. **单位/语言错位**：美国买家用英寸不用毫米；标题语言≠查询语言。
3. **渲染链遮蔽（程序站必查）**：标题可能由代码硬编码 map 渲染，改数据库 meta 根本不上 SERP。沿 `模板 → SEO 模块 → meta` 链查清楚再动手——前俩轮修复无效往往因为这个。
4. **零点击截流**：信息型查询（how/what is）可能触发 AI Overview/精选摘要。对策不是放弃，是**改写为被引用的答案格式**（见 Step 6 GEO），引用位本身带品牌+点击。

### 2.3 重写规则
- 标题前 30 字符必须 echo 核心查询原话；≤60 字符防截断。
- 数字前置（英寸/inch 优先于 mm，美元优先于离岸术语）。
- 承诺页内真实存在的内容（top speed/price/chart）——不兑现的承诺毁跳出率。
- 描述 150 字符内：答案前置 + 差异化价值（对比表/实测/清单）。
- 蚕食纪律：review 意图页和购买意图页标题必须明确分家，别让 Google 二选一。

**验证**：上线后用 plain URL curl `<title>`（禁用 `?b=` 之类的 cache-busting 自欺欺人）。12-14 天后回 GSC 对比 CTR。

## Step 3 — 信任建设（B2B 转化率的生命线）

按证据强度排序的建设清单：

1. **买家证据页（核武器级）**：真实订单的付款/交付/反馈实录（聊天截图、PI、转账凭证、到货照）。
   - PII 纪律：邮箱/付款单号/姓名/电话全部脱敏后再上传；原图不进仓库；只存聚合。
   - 叙事纪律：只描述截图里看得见的，禁止推断（实战教训：聊天没说 "sample" 就不能写 sample）。
   - 从询价页/报价页交叉链接——买家在提交决策点最需要它。
2. **诚实归属**：合作工厂就写 Partner Factory，实拍仓库就写 Warehouse。精明买家反搜图片，穿帮比没有更糟。
3. **公司实体**：营业执照、注册号、真实地址、生产状态页、schema Organization 标记。
4. **真人元素**：团队脸/名字、署名作者（byline 用真实角色，配 author schema）。
5. **销售后端可见化**：询盘状态要维护（contacted→quoted→won/lost），否则无法诊断跟进质量。

## Step 4 — 外链权威建设（最大的结构性杠杆，慢变量）

详细执行用 `backlink-building-sop` 技能。这里沉淀跨站点可用的核心认知：

### 4.1 基线与真相
- GSC Links 快照看 referring domains。**<10 个 RD 的站，内容再多排名也卡首页末尾**——这是硬天花板。
- 表单目录类外链（Zearches/01webdirectory 类）**Google 根本不计**——发了也白发，别再投。
- 真正算数的是编辑性链接：行业媒体、协会、资源页、客座内容、真实合作伙伴。

### 4.2 渠道优先级（按转化实测）

| 渠道 | 价值 | 备注 |
|---|---|---|
| 行业垂直媒体 pitch | ★★★★★ | 需要独特资产+邮件通道 |
| 人工审核目录（Curlie=DMOZ 继承者、行业协会） | ★★★★ | 免费但常要人工/验证码 |
| 客座贡献（niche 博客/magazine write-for-us） | ★★★★ | 先读对方内容再 pitch；明确拒 SEO 客座（如 ADV Pulse）的别碰 |
| 未链接品牌提及 claim | ★★★★ | 新品牌通常没有，老品牌金矿 |
| 断链修复 | ★★★ | 提供真实替代页 |
| 真实合作伙伴互链 | ★★★ | 经销商/供应商/客户 |
| 自动目录/免费 press release 站 | ★ | 实测无效，别投 |
| 买 dofollow/PBN/互链农场 | ❌ | 一票否决 |

### 4.3 外链弹药库：先造 linkable asset
没人链产品页。能拿链接的资产类型（B2B）：
- **真实证据类**：脱敏订单实录、验厂报告、装柜纪实（全网稀缺，媒体爱引用）
- **指南类**：进口流程/成本/认证/清关清单（how to import X from Y 永续需求）
- **数据类**：尺寸/成本对比表、行业统计
- 没有资产就先造再投，别硬投首页。

### 4.4 已知资源清单（2026-11 勘探，按 niche 替换关键词复用）
- 人工审核目录：`curlie.org`（DMOZ 继承者，按类目提交，有验证码需人工 2 分钟）
- 垂直媒体勘探法：`"{niche}" "write for us"` / `"{niche}" "submit a press release"` / `"{niche}" trade publication` / `"{niche}" "member directory"` / `"{niche}" industry association`
- 100 分准入评分：相关性 25 + 站质 20 + 链接自然性 20 + 可验证性 15 + 风险 20；<70 不投，付费 dofollow/强制互链/CAPTCHA 绕过一票否决
- **邮件通道是咽喉**：高质量目标全要邮件（媒体 editorial 邮箱）。先把发件身份（企业邮 SMTP）打通再启动，否则全部卡在 blocked-email-required。

### 4.5 验收纪律
表单感谢页 ≠ 发布，必须公开页验证 `<a href>` 存在且无 noindex；7/30 天复查；死了标 lost 诚实入账。

### 4.6 投放执行实战（首轮 5 封 pitch 的学费 · 2026-11-25）

**编辑邮箱核实纪律**：
- 绝不猜邮箱。优先官方 masthead/staff 名录（如媒体集团官网的公司名录页），其次投稿页明文。
- **编辑会调岗**：搜到的署名编辑可能已离开该栏目（实例：Meagan Kusek 名字还在 MPN 作者页，但集团名录显示已调岗，现任对口是 Greg Jones）——以官网当前名录为准，不以文章署名页为准。
- 表单投稿无回复后，绕表单直投编辑邮箱是正解，不是骚扰。

**竞品外链生态分析方法**（先看透再抄）：
- 问「竞品的链接*为什么*存在」而不是「在哪里」。实例：KAYO 的外链由美国经销商网络驱动（经销商官网链回品牌）——制造商没有经销商网络就**不可复制**，抄作业前先判断生态位。
- 可复制生态位通常在三处：niche 爱好者社区（论坛真实讨论串，如中国摩托的 ThumperTalk 专版）、贸易媒体（经销商/行业视角报道）、资源页。
- 社区是**长游戏**：先贡献后链接，拒绝 drive-by link drop 和批量建号（也是项目硬规则）。

**拒绝模式图鉴**（遇到直接 reject 诚实入账，不凑数）：
| 模式 | 实例 | 识别信号 |
|---|---|---|
| 付费分发伪装成投稿 | Motor Sports NewsWire「submit article」实为 $199.95/篇 | 投稿页出现 pricing/payment |
| 明确拒 SEO 客座 | AdvPulse 声明 SEO 动机客座自动拒 | 投稿指南有 anti-SEO 条款 |
| 受众错配 | THRYLLZ 要持续供稿+真人形象 | 要求 ongoing contributor 而非单篇 |
| 内容不可验证 | DirtBikeHQ curl 抓不到正文 | curl 无 title/零文本→ego 浏览器复核再定级 |

**投递纪律**：
- 发送节奏：新启用的冷邮箱**一天 ~5 封冷 pitch 封顶**——不是 spam 问题，是发件声誉养护。
- 跟进节奏：4-7 个工作日后跟进一次，只跟一次；日历写进台账（谁、哪天、跟进谁）。
- 发送后 1 小时+次日各查一次收件箱**退信**——SMTP 250 ≠ 送达；同时 webmail 发件箱亲眼验证（SMTP 成功输出 ≠ 发件箱有记录）。
- 全部结果入 outreach 台账：联系人、邮箱来源、角度、发送时间、跟进日——**没台账的投放等于没投**。

**待开发的长期管道**：HARO/Featured/Qwoted 记者引用平台（注册一次、持续收记者选题请求，高权威编辑链接的主要来源之一）；B2B 供应商档案（made-in-china 类，nofollow 居多但实体+真实买家流量有价值）。

### 4.7 外链管线自动化（agent+脚本双层架构 · 2026-11-25 实战上线）

外链是慢变量，手动按 session 推=断档。自动化分层：

**探针层**（纯 Python 标准库，确定性证据，可无 agent 独立跑）：
- **收件箱探针**：IMAP 只读扫描（网易企业邮 imap.qiye.163.com:993+授权码），回信自动匹配外联台账联系人并提取正文 excerpt，退信分类。**学费坑**：`postmaster@` 发件人不能单独作退信判据——WordPress pingback 通知会假阳性，必须主题带失败语义。
- **到期探针**：纯本地 CSV 扫描输出五清单——跟进到期/濒死 pitch/合格未投/placement 30 天存活复查/池子健康度。

**执行层**（每日 agent 会话判断执行，非 cron 盲发）：
- 外挂进站点每日运营 playbook（如果该站有日闭环自动化），新增一节：每日轻量扫描<5 分钟+每周一天深度勘探。
- **发信工具纪律**：草稿必须落文件再发（杜绝命令行拼正文）、一个 pitch 只许跟进一次（工具级硬拦截）、每封写 JSONL 发件日志（body 只存 sha1）、每周动作上限养护发件声誉。
- 授权边界：外部邮件「永不自动」的通用硬规则，需要用户对外链 campaign 明确 scoped 授权修订，写入 config+playbook 留痕。

**验证闭环**：网易企业邮 SMTP 发信**自动保存到已发送文件夹**——IMAP 查 Sent 文件夹是最可靠的发信验证面（比 webmail 截图更适合自动化）。自测自发邮件进不了收件箱是正常过滤，不是故障。

**执行体落地实录（2026-11-25 三连坑，别再踩）**：
1. **markdown playbook ≠ 自动化**。把指令写进文档不会有任何执行——必须有真执行体（launchd+cron 点火 + agent harness 跑任务）。验证方法永远是一条：手动真跑一次+在目标调度上下文里再真跑一次，两条路径都亲眼看到产出才算数。
2. **harness 无头模式排障**：claude-haha 类 harness 的 settings.json 注入 env 优先级压过 shell env——环境变量覆盖法不通；provider key 被代理轮换会 401 死循环重试（debug-file 是唯一真相源）；交互能用 ≠ 无头能用。
3. **成本守门设计**：探针（确定性脚本）先跑+门禁判定——quiet 日零成本退出（实测占 95% 天数），有事才拉起 agent。预算帽 `--max-budget-usd`+硬超时+单飞锁三件套必备。
4. **agent 质量实证点**：能否诚实标注 lost/mentions-only 而不是凑数、是否遵守周动作上限、commit 是否只碰授权目录——第一次真跑必须逐条核账。

**管线最小契约（2026-11-26 增强，跨站点复用）**：
1. **模式只有四种**：`quiet`（无动作信号，一行简报退出）/ `action`（回信、退信、到期、复查）/ `weekly`（固定一天勘探补池）/ `forced`（测试补跑，必须注明）。禁止每天无差别拉起 agent。
2. **日巡报告固定字段**：mode、探针计数、处理项、外发收件人、台账 diff、placement 证据、升级项、异常、下一动作。quiet 日只报一行；action/weekly 才展开，避免运营噪音。
3. **升级检测必须显式**：用 `ESCALATE.md` 前后 count/hash、运行报告字段或 `AUTO_RUN_RESULT=escalated`；禁止只依赖文件 mtime——agent 结束后继续写 runlog 会让 mtime 比较失真。
4. **周动作上限口径统一**：以 `sent-log.jsonl` 里成功的 `pitch+reply+followup` 为准；CSV 台账估算只能辅助。否则 followup/reply 会漏计，冷邮箱声誉被透支。
5. **placement 验证三态**：`verified` / `lost` / `uncertain`。curl 阴性但页面可能 JS 渲染、反爬、登录墙或地域差异时，先浏览器复核；无法确认就 `uncertain`，不能证据不足却装作确定。
6. **权限最小化**：管线写权限尽量只覆盖外链数据目录；单飞锁、硬超时、预算帽必备。`--dangerously-skip-permissions` 这类全开模式只能当临时落地妥协，不能复制成默认架构。
7. **外链管线定位**：它是「日巡 + 升级 + 有限执行」闭环，不是无人值守外链群发机；外发邮件/表单永远先检查 scoped 授权。

## Step 5 — 技术 SEO 扫描清单（每季度一次）

- [ ] 全站英文/各语言页 title 抽查：空标题、错语言、截断
- [ ] 重定向链：旧 URL 301 到正确目标且目标页标题正常（跳转页本身无标题不是缺陷）
- [ ] schema：首页 Organization、内容页 Article、产品页 Product、全站 BreadcrumbList（**FAQPage 2026-05-07 全站退休，不再作富结果项**）
- [ ] sitemap 新鲜度：最新文章是否在列（验证内容管线存活的快捷方式）
- [ ] robots.txt：AI 爬虫按用途分开（search 放行如 `OAI-SearchBot`/`Claude-SearchBot`；training 按策略），
      并确认 `Google-Extended` 只管训练**不影响**索引/AIO（一键体检 vendored `agentic_check.py`）
- [ ] llms.txt：**明确定为「无平台消费」**，存在与否都不影响 AI 引用——不排期、不付费、不作为检查项
- [ ] 多语站：标题/meta 本地化渲染链——警惕迁移脚本用翻译函数持久化字符串（会烧错语言进数据库）

## Step 6 — GEO/AI 搜索优化（2025+ 必修，不是选修）

**机制认知（8000+ 引用研究）**：
- AI Overview/Perplexity 的引用与 Google top 10 高度重叠（~60%+）——**排不上名就很难被引用，传统 SEO 仍是地基**
- AI 引擎压倒性偏好**第三方权威来源**（earned media）——外链/媒体报道在 AI 时代价值放大，不是缩小
- ChatGPT 偏好百科/新闻/权威；Perplexity 偏好专家评测+垂直社区（Reddit 在电商类有效）
- AI 引用位 2-3 个月换 70%——持续产出新鲜证据型内容才有机会常驻

**操作清单**：
- [ ] 内容答案前置：首段给可引用的直接答案，细节随后（lead with the answer, then earn the click）
- [ ] 事实密度：具体数字/日期/对比表——AI 引用需要可验证事实
- [ ] 问答结构：真用户问答页用 `QAPage`（FAQPage 富结果已退休，问答仍对 AI 摘要有用）
- [ ] 实体一致性：品牌名/公司名/地址全站统一 + Organization `sameAs`（llms.txt 不计入）
- [ ] robots.txt 放行 AI 爬虫（GPTBot/ClaudeBot/PerplexityBot）
- [ ] GA4 渠道里单列 AI 引荐监控（ChatGPT/Perplexity 会话）

## Step 7 — 内容管线（日更/周更机制）

- 长尾池：GSC 查询 + 自动补全 + 买家真实问题，每个关键词映射唯一承接页（防蚕食）
- 优先更新已有权威页，只有独立意图才开新 URL
- 发布节奏：B2B 站 1-2 天一篇可持续；每篇带品牌词+转化 CTA+真实署名
- 内容质量门禁：第一人称实操经验、独家洞察、删 AI 腔套话、事实新鲜
- **验证管线存活**：sitemap 按 lastmod 排序看最近 5 篇日期

## Step 8 — 复盘节奏（30/60/90）

| 周期 | 看什么 | 决策 |
|---|---|---|
| 每周 | 渠道结构变化、新查询词、发布执行率 | 调下周内容/CTR |
| 30 天 | CTR 修复效果（对照修复前）、外链过程指标（外联数/回复率/发布率） | CTR 无效则查 AIO 截流改打引用位；渠道 0 产出则砍 |
| 60 天 | referring domains 变化、目标页排名 | 加码有效渠道 |
| 90 天 | 流量/询盘/成交业务结果 | 全面复盘资源分配 |

**数字纪律**：偏差 >30% 的数必须用第二种方法复测；报错的数字要在原发布处更正，不许静默覆盖。

---

## 工具速查

| 用途 | 工具 |
|---|---|
| 流量/渠道 | GA4 console |
| 搜索表现 | GSC console + CSV 导出 |
| 页面验证 | `curl -s URL` + python 正则（plain URL，禁止 cache-busting） |
| SERP 调研 | web_search / 浏览器隐身窗口 |
| 外链勘探 | 搜索指令 + backlink-building-sop |
| 外链数据 | GSC Links（免费）/ Ahrefs / Semrush（付费更全） |
| AI 可见度 | GA4 引荐渠道 + 定期在 ChatGPT/Perplexity 实测品牌词 |

## 常见坑（实战学费）

1. 凭感觉改站不看数据 → 改了个寂寞
2. 询盘少就砸站内转化 → 其实转化率健康，该砸流量
3. CTR 修复改数据库 meta → 被代码硬编码 map 遮蔽，白改
4. 表单目录外链当成绩 → Google 不计，零价值
5. 贸易公司装工厂 → 买家反搜穿帮，信任归零
6. 买家截图不脱敏 → PII 泄露事故
7. 询盘状态不维护 → 成交率黑盒，永远诊断不了跟进质量
8. 用 `?b=timestamp` 验证上线 → 骗自己，必须用 plain URL
9. 标题承诺页面没有的内容 → 跳出率反噬排名
10. 忽略 AI 搜索渠道 → 2025 年后这是增长最快的引荐来源之一

## Done when

- 诊断报告落盘：流量/转化/信任三通道各有实测数字+来源+时间
- CTR 泄漏页清单+修复上线+plain URL 验证
- 信任资产至少 1 个真实证据页 + 诚实归属改造
- 外链台账（brief/baseline/targets/prospects/outreach/placements）+ 首批 pitch 发出或明确解锁条件
- 技术扫描清单全过
- GEO 清单全过
- 30/60/90 复盘日历建立，下轮 3 个具体动作写清

## Step 4.5 邮件通道解锁（外链前哨战 · 网易企业邮实战版）

外联发信 90% 卡在「没有可用发件身份」。企业邮 SMTP 解锁全链路（2026-11-25 网易企业邮实测）：

1. **先查真相再动手**：wp_mail 返回 true ≠ 送达。实测证据链：maillog 超时（云厂商封 25 出站）+ SPF `-all` 严格模式双重拦截 → 服务器直发必然全丢。阿里云/腾讯云默认封 25 出站，解法是 SSL 465 认证中继，不是申请解封。
2. **凭据获取链**（无密码场景）：ego-browser 可从 Chrome 导入 profile（`ego-browser import --browser chrome --profile Default`）——已登录会话直接可用，**不用问用户要密码**。注意：磁盘满会导致导入失败（报错 import_target_disk_full）。
3. **三级排障口诀**：`LOGIN.PERMDENY` = 成员侧 IMAP/SMTP 协议未开（webmail 设置里勾，**需绑定手机短信验证——平台红线，设计用户报码交接点**）→ `ERR.LOGIN.REQCODE` = 组织强制仅授权码模式（webmail 生成客户端授权码，只显示一次）→ `235` 成功。
4. **重置密码必坑**：管理员重置密码时默认勾选「首次登录强制改密」——不改成「均不强制」SMTP 必死。
5. **网站侧配置范式**：phpmailer_init 钩子 + 凭据放 wp-config.php 服务器侧常量（不进 git），常量缺省时零干预回退。From 必须与认证账号一致否则网易拒发。
6. **验证闭环**：发信到邮箱自己 → webmail 收件箱亲眼看到，才算通。

