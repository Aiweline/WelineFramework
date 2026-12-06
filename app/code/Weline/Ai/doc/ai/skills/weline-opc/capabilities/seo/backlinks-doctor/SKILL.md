---
name: weline-ops-seo-backlinks-doctor
description: >
  独立站外链建设 SOP（八步法）：盘基线、拆竞品、选承接页、建资源池、
  100 分准入评分、外联投放、发布验收、30/60/90 复盘、持续运营管线。Use when the user asks
  for 独立站外链, 外链建设, 外链 SOP, 外链打法, 外链日巡, backlink building, link building
  plan, 竞品外链, 外链资源池, guest post / resource page / broken link
  prospecting, an outreach tracker, or a backlink pipeline. Not for backlink audit only (use
  offsite-signal-analyzer), a one-URL prospect list (use quality-link-prospect),
  or on-page/internal links.
---

# backlink-building-sop — 独立站外链建设 SOP

## 目的

给一个独立站（B2B 工厂站 / DTC 品牌站 / 内容站 / 本地服务站）一套可执行、可验收、可复盘的
外链建设流程。产出是 **外链台账 + 已发布/待验证的真实链接**，不是“发了多少条”或“买了多少权重”。

一句话：**先有值得被链接的页面，再找相关的人，用可验证的方式拿到编辑链接。**

## 快速开始

1. 先填 `00-brief.md`：域名、站点类型、市场、承接页、3-5 个竞品、90 天目标。
2. 按 Step 1 → Step 8 跑；默认 `simulate`，只出计划不提交。
3. 没有数据就写 `Unknown`，不要编造；目标页不可索引/无 CTA 就先修站。
4. 只对评分 ≥85 且 `fit=pursue` 的候选执行外联；每条发布都要有公开证据。

## 何时用

- 用户要给独立站做外链规划、竞品外链拆解、外链资源池、外链执行排期。
- 已有内容/产品页，需要冷启动或突破排名瓶颈。
- 需要把外链从“到处提交”改成“评分 → 投放 → 验收 → 复盘”。
- OPC `R6_seo` 需要一份 formal 外链执行单。

## 不适用

- 只审计现有外链/毒链 → `offsite-signal-analyzer`。
- 只给一个 URL 出 8 条平台清单 → `quality-link-prospect`。
- 站内链接/锚文本内链优化 → `seo-audit` / `technical-seo-checker`。
- 买链接、PBN、站群、蜘蛛池、批量目录、评论刷链、强制互链 → 不做，改用本 SOP 的白帽路径。

## 模式与硬规则

**模式**

- `simulate`：只出基线、清单、评分、排期；不提交、不发邮件、不注册、不改站。
- `formal`：用户或 OPC 明确授权后才执行 `submit` / `pitch`；每条外部动作留证据。

**硬规则**

1. **一域一站一轮**：一次只服务一个域名；多站分开台账，不混池。
2. **质量优先**：新站 90 天 3-10 个可验证来源即可；禁止用 100 条垃圾链接换 1 条真实链接。
3. **相关性优先**：同品类、同买家、同市场 > 高权重泛站。
4. **证据分级**：每个数字标 `Measured` / `User-provided` / `Estimated` / `Unknown`；
   没有就写 `Unknown`，禁止编造 DA/DR/流量/收录。
5. **不绕过**：CAPTCHA、付费墙、身份验证、强制互链 → 标 `blocked`，不绕过。
6. **不自动化群发**：一条一条投；不批量注册账号、不 BCC 群发、不用脚本刷表单。
7. **发布才算数**：只有公开页面能看到目标 URL 才算 `published`；表单感谢页只算
   `pending_verification`。
8. **先站内后站外**：目标页打不开、没索引、没转化路径 → 先修站，不投外链。
9. **自动化只守门，不群发**：可以用脚本做收件箱、到期、存活探针和门禁；外部投放仍一条一条判断。
   未经 scoped 授权，管线不得自动外发邮件或提交表单。

## 输入

| 输入 | 必填 | 说明 |
| --- | --- | --- |
| 站点域名 | 是 | 一个域名 |
| 站点类型 | 是 | B2B 工厂 / DTC 品牌 / 内容联盟 / 本地服务 |
| 目标市场/语言 | 是 | 如 US EN、DE DE、GCC EN |
| 承接页 | 是 | 1-3 个 money page + 1-3 个 linkable asset |
| 竞品 | 是 | 3-5 个，同市场同品类 |
| 现有外链数据 | 否 | GSC Links / Ahrefs / Semrush 导出；没有则标 `Unknown` |
| 产能/预算 | 否 | 每周可投入小时数；是否接受付费赞助（仅 sponsored） |
| 禁止项 | 否 | 不做的渠道/市场/竞品 |

## 产出

默认目录：`data/seo/backlinks/`（或 OPC run 的 `evidence/`）。

| 文件 | 内容 |
| --- | --- |
| `00-brief.md` | 目标、市场、竞品、承接页、90 天目标、边界 |
| `01-baseline.md` | 现有 referring domains、dofollow 比例、锚文本、毒链风险 |
| `02-competitor-gap.csv` | 竞品外链缺口：交集/独有/渠道分类 |
| `03-targets.csv` | 承接页、锚文本计划、转化路径 |
| `04-prospects.csv` | 资源池 + 100 分评分 + `pursue/hold/reject` |
| `05-outreach.csv` | 每次外联/提交的记录、跟进、回复 |
| `06-placements.csv` | 已发布链接、锚文本、rel、验证时间、证据 |
| `07-report-YYYY-MM.md` | 30/60/90 复盘：新增/丢失、流量、排名、询盘、下一步 |
| `sent-log.jsonl` | 管线化后每次外部发送的机器日志；正文只存 hash/长度，不存密文 |
| `drafts/` | 外联、跟进、回信草稿；先落盘再发送 |
| `runs/` | 每日/每周运行报告、探针摘要、异常记录 |
| `ESCALATE.md` | 需要人回答的实质问题；无升级项时可不存在 |

## 八步 SOP

### Step 1 — 盘基线（Baseline）

目标：知道现在有什么、缺什么，避免“凭感觉做外链”。

1. 拉 GSC Links report（样本、有延迟）；有 Ahrefs/Semrush 就导出 referring domains。
2. 记录：referring domains 总数、dofollow 比例、top anchors、top linked pages、
   新/丢失趋势、明显毒链。
   GSC 不提供 `rel` 属性；dofollow 比例需 Ahrefs/Semrush 等导出，否则标 `Unknown`。
3. 没有工具/权限：用公开搜索、竞品页面、GSC 已有数据做抽查；标
   `coverage: partial`，不要把抽查说成全量。
4. 输出 `01-baseline.md`，每个数字带 source/date。

**Gate**：如果站点 <10 个可索引页面，或 money page 未上线/未索引 → 先修站，暂停外链。

### Step 2 — 拆竞品（Competitor gap）

1. 选 3-5 个竞品：同市场、同品类、同买家；不选亚马逊/维基这种不可复制目标。
2. 导出竞品 referring domains，做三张表：
   - **交集**：2+ 竞品都有、你没有 → 最高优先。
   - **独有**：单个竞品有 → 看渠道和可复制性。
   - **不可复制**：大媒体/政府/大学 → 只做品牌 PR 参考，不硬追。
3. 按渠道归类：行业目录、协会、资源页、客座、合作伙伴、媒体、社区、视频/社媒、断链。
4. 输出 `02-competitor-gap.csv`：`domain,url,channel,links_to_competitors,relevance,notes`。

**禁止**：把竞品所有外链都当目标；只选与你页面主题/买家相关的。

### Step 3 — 选承接页与内容资产（Targets & assets）

1. 本轮最多 5 个目标 URL：
   - 1-2 个 money page（产品/分类/报价/经销商）。
   - 2-3 个 linkable asset（指南、对比、成本计算、行业数据、工厂/案例）。
2. 每个目标页必须通过 5 项检查：
   - 有明确买家 job 和 CTA。
   - 页面可索引、可抓取、移动端可用。
   - 有独特信息/数据/图片/案例，不是拼凑。
   - 有内链承接（从首页/博客/产品页可达）。
   - 锚文本自然，不堆 exact match。
3. 没有 linkable asset → 先让 `content-writer` 做一篇，别硬投首页。

| 站点类型 | linkable asset 例子 |
| --- | --- |
| B2B 工厂/批发 | 进口/装柜/认证/验厂/车型对比/经销商启动指南 |
| DTC 品牌 | 尺码/材质/成本计算/选购指南/原创测试数据 |
| 内容/联盟 | 年度数据、模板、工具、行业调查、roundup |
| 本地服务 | 本地价格指南、服务对比、真实案例、区域清单 |

4. 锚文本配比（方向性运营默认，不要求精确加总，也不是排名保证）：
   - 品牌/裸 URL 40-50%
   - 品牌+品类 20-30%
   - 部分匹配 15-20%
   - 精确匹配 ≤10%
   - 通用词（here/this guide）≤10%
5. 输出 `03-targets.csv`：`target_url,page_type,buyer_job,priority,anchor_plan,conversion_path,status`。

### Step 4 — 建资源池（Prospecting）

按渠道找，不要只找“目录站”。每个候选记录来源和证据。

| 渠道 | 适合 | 搜索/入口示例 | 备注 |
| --- | --- | --- | --- |
| 竞品缺口 | 所有站 | 竞品 referring domains 导出 | 优先交集 |
| 行业目录/协会 | B2B/本地 | `"{niche}" "industry association"`, `"{niche}" "member directory"` | 人工审核、相关、无强制互链 |
| 资源页 | 内容/DTC | `"{niche}" "resources" "links"`, `intitle:"useful links" {niche}` | 只投真正相关的资源 |
| 客座/投稿 | 内容/B2B | `"{niche}" "write for us"`, `"{niche}" "guest post"` | 拒绝 link farm |
| 断链 | 所有 | 竞品 404 页、资源页外链检查 | 提供替代页，不硬塞 |
| 未链接提及 | 品牌站 | `"{brand}" -site:{brand}`, `"{brand}" review` | 先感谢/补充，再请求链接 |
| 记者引用/专家源 | 内容/DTC/B2B | HARO/Featured/Qwoted、行业记者 | 只回真实相关请求，不买名单 |
| 合作伙伴 | B2B/本地 | 经销商、供应商、客户、赞助、协会 | 真实关系最容易成 |
| 展会/商会名单 | B2B/本地 | 展会 exhibitor list、商会会员名单 | 找到真实企业再谈合作，不群发 |
| 媒体/PR | 有真实新闻 | 新品、工厂、认证、展会、案例 | 没有新闻不发通稿 |
| 社区/问答 | 所有 | Reddit/论坛/Quora/行业群 | 先贡献内容；禁止 drive-by 链接 |
| 视频/社媒资料 | 品牌站 | YouTube 描述、LinkedIn 公司页、Facebook 页 | 作为品牌实体和 referral，不吹成高权重 |

**搜索指令**（替换 `{niche}` / `{competitor}` / `{brand}`）：

```text
# 竞品内容/资源页结构（竞品外链请用 referring domains 导出）
site:{competitor} -site:www.{competitor}
"{niche}" "write for us"
"{niche}" "submit a guest post"
"{niche}" "resources" "links"
"{niche}" intitle:"useful links"
"{niche}" "recommended resources"
"{brand}" -site:{brand}
"{brand}" review
"{niche}" "member directory"
"{niche}" "industry association"
```

非英语市场：把 `{niche}` 换成当地语言的高频词；锚文本用母语审校，不直接机翻。

每个候选最少字段：`domain,url,channel,contact,why_relevant,evidence,risk`。

### Step 5 — 100 分准入评分（Qualify）

每个候选先评分，低于 70 不投。

| 维度 | 分值 | 评分标准 |
| --- | ---: | --- |
| 相关性 | 25 | 同品类/同买家/同市场 25；相邻 15；泛行业 5；无关 0 |
| 站点质量 | 20 | 真实内容+收录+正常更新 20；有内容但弱 12；薄内容 5；垃圾 0 |
| 链接自然性 | 20 | 编辑正文 20；资源页 16；人工审核目录 10；全站页脚/侧栏 3；强制互链 0 |
| 可验证性 | 15 | 公开可查+可截图 15；需登录 8；无公开页 3 |
| 风险 | 20 | 无风险 20；低风险/需人工审核 15；付费/验证码/互链 0 |

- **≥85**：`fit=pursue`，优先做。
- **70-84**：`fit=hold`，排队；有产能/渠道验证后再升级为 `pursue`。
- **<70**：`fit=reject`，写原因。

**一票否决**：

- 卖 dofollow / “SEO package” / “featured link”。
- PBN、站群、链接农场、采集站、隐藏链接。
- 强制 reciprocal link。
- 必须绕过 CAPTCHA / 批量注册 / 自动化提交。
- 赌博、成人、仿牌、诈骗、恶意软件。
- 整站全是出站链接、无真实内容。

输出 `04-prospects.csv`：
`id,domain,url,channel,contact,relevance,quality,naturalness,verifiability,risk,score,fit,evidence,notes`。

### Step 6 — 投放执行（Outreach / submission）

只对 `fit=pursue` 的行执行，一次一条。

| 动作 | 适用 | 关键点 |
| --- | --- | --- |
| `submit` | 目录/协会/资料页 | 用官方表单；填真实品牌、URL、短描述；不刷关键词 |
| `pitch` | 编辑/资源页 | 先读对方最近内容；一句话说明为什么适合；给 1-2 个 URL |
| `contribute` | 客座/专栏 | 先给 3 个选题；不要求 dofollow；接受编辑修改 |
| `claim` | 未链接提及 | 礼貌指出已提到品牌；请求补链接；不威胁 |
| `fix` | 断链 | 指出 404；提供可替代的真实页面 |
| `partner` | 经销商/供应商/客户 | 先有真实合作；互相介绍；不搞链接交换农场 |

**发送前检查**：

- 目标 URL 200、可索引、移动端可打开。
- 联系人/表单是当前有效的；不是买来的名单。
- 同一域名 30 天内没投过；不重复骚扰。
- 邮件有具体人名/站点细节；不是模板群发。

**节奏**：

- 首次发送后 4-7 个工作日跟进 1 次；含首封最多 2 次触达；没回复就 `closed_no_reply`。
- 新站每周 3-5 个合格外联、0-1 个新发布；成熟站可到每周 5-10 个外联、1-3 个发布。
  不追求一天 50 条。
- 付费赞助只做 `rel=sponsored`，不计入 dofollow KPI；不买“保证收录/保证权重”。

**模板**（英文，短）：

1）Directory/profile blurb

```text
Brand: {Brand}
Website: {URL}
Category: {category}
Description: {1-2 sentences: what you make, who you serve, where you ship}
```

2）Editorial/resource pitch

```text
Subject: A {topic} resource for your {page} readers

Hi {Name},

I read your {specific page/post} and noticed you cover {topic}. We published
{asset title} with {unique data/checklist/photos} that may be useful for your readers:
{URL}

If it fits, feel free to include it. Either way, thanks for the detailed coverage.

{Name}, {Brand}
```

3）Guest post pitch

```text
Subject: Three {niche} topics for {site}

Hi {Name},

I can contribute an original article for {site}. Three angles:
1. {angle 1}
2. {angle 2}
3. {angle 3}

I can include original photos/data and will follow your editor guidelines.
Recent work: {URL}
```

4）Unlinked mention

```text
Subject: Thanks for mentioning {Brand}

Hi {Name},

Thanks for mentioning {Brand} in {article}. Small note: the mention isn't linked.
If you're open to it, the relevant page is {URL}. No worries if not.
```

5）Broken link

```text
Subject: Broken link on {page}

Hi {Name},

Quick heads-up: {page} links to {broken URL}, which returns 404.
We have a current resource on the same topic if useful: {URL}.
```

6）Follow-up（只发一次）

```text
Subject: Re: {original subject}

Hi {Name}, just floating this back up in case it got buried. Happy to send
a shorter version or extra images if helpful.
```

输出 `05-outreach.csv`：
`id,prospect_id,contact,subject,sent_at,follow_up_at,reply,outcome,notes`。

### Step 7 — 发布验收（Verify & record）

状态机：

```text
prospect → qualified → queued → sent → follow_up → submitted
→ pending_verification → published → verified
                         ↘ rejected / blocked / not_suitable / lost
```

- `submit` 路径：`submitted → pending_verification → published`。
- `pitch` / `contribute` 路径：`sent → replied → published`，没有 `submitted` 阶段。
- `verified` = `published` 后 7/30 天复查仍存在；只有 `verified` 计入有效外链。

`published` 判定（全部满足）：

- 公开页面 HTTP 200 可打开。
- HTML 里有指向目标 URL 的 `<a href>`。
- 页面没有被 `noindex` / canonical 指向别处。
- 记录锚文本、`rel`、位置（正文/资源页/目录）、发布时间。
- 截图或保存页面 URL 作为证据。

注意：

- 表单感谢页 = `pending_verification`，不是 `published`。
- JS 渲染才出现的链接 = `pending_verification`，需用真实浏览器复核。
- 301/302 跳转链接 = 记录最终落地 URL；不到目标页不算。
- 7 天/30 天复查一次；确认消失才标 `lost`，不计入有效外链。JS/反爬/登录墙导致无法确认时标 `uncertain`。
- 品牌文字存在但没有指向目标 URL 的 outbound `<a href>` = `mentions_only`，不计入有效外链。
- `lost` 链接先确认是页面删除/改版还是故意移除；可礼貌询问一次，不纠缠。

输出 `06-placements.csv`：
`id,source_url,target_url,anchor,rel,placement_type,published_at,verified_at,status,evidence,survival_30d`。

### Step 8 — 30/60/90 复盘（Measure & iterate）

**先看过程，再看结果**：

| 层级 | 指标 | 说明 |
| --- | --- | --- |
| 过程 | 合格候选数、外联数、回复率、发布率、验收率 | 每周看 |
| 结果 | referring domains、new/lost RD、dofollow RD、锚文本分布、引荐流量 | 每月看 |
| 业务 | 目标页 impressions/clicks/position、询盘/加购/注册 | 每月看，注意归因 |

- GSC Links 有延迟和采样，不能当天看不到就判失败。
- 一条链接不等于排名变化；用目标页 vs 对照页、前后 28 天窗口。
- 30 天：跑通流程，拿到 1-2 个 `published` / `pending_verification`。
- 60 天：验证哪些渠道有回复/发布，砍掉 0 产出的渠道。
- 90 天：累计 3-10 个有效来源（新站保守值），复盘 anchor mix、referral、询盘质量。

**继续/停止规则**：

- 某渠道 ≥20 个合格候选、0 回复/0 发布 → 停，换渠道或改 pitch。
- 某渠道 ≥2 个 `verified` 且 referral/排名有正向信号 → 加码。
- 只有 nofollow/目录链接、无 referral → 降级，不吹成“高质量外链”。

## 持续运营管线（Daily operating loop）

外链是慢变量。八步法解决「怎么做」，管线解决「不断档」。当用户要求每日/自动运营时，把本 SOP 接成
**探针 → 门禁 → 执行 → 报告**闭环；没有 scoped 授权时只能 `simulate` / draft-only，不能自动外发。

### 1. 探针层（确定性、低成本、可独立运行）

- **收件箱探针**：只读扫描外联邮箱，按 `05-outreach.csv` 联系人匹配编辑回信，提取必要 excerpt；退信必须按主题/失败语义分类，不能只看 `postmaster@`。
- **到期探针**：纯本地扫描台账，输出 `followups_due`、`dying_pitches`、`qualified_unpitched`、`placements_verify_due`、`pool_health`。
- 探针结果写带日期的 JSON 证据；探针失败必须写 error 状态并停止执行层，不能凭空猜。

### 2. 门禁层（quiet 日不烧 agent）

- `quiet`：无回信、无退信、无到期跟进、无濒死 pitch、无 placement 复查，且不是每周勘探日 → 只写一行简报退出。
- `action`：任一上述信号存在 → 才拉起 agent 或人工处理。
- `weekly`：每周固定一天做新候选勘探、补充资源池、清零合格未投；不要在每个 quiet 日重复找新平台。
- `forced`：只用于测试/补跑，必须在报告里注明。

### 3. 执行优先级

1. **编辑回信**：先判断意图；资料/兴趣类可起草回复，价格、认证、交期、买家事实等实质问题必须进 `ESCALATE.md`。
2. **到期跟进**：只跟一次，带新价值点，不是催稿；濒死 pitch 诚实标 `closed_no_reply`。
3. **placement 存活复查**：先 curl/抓取；JS 渲染、反爬、登录墙或结果不稳定时用真实浏览器复核。无法确认写 `uncertain`，不得仅凭一次阴性抓取判 `lost`。
4. **退信**：入账并停止继续发送到该地址；替代联系人挖掘留给每周勘探。
5. **每周勘探**：按 Step 4/5 找候选、评分、拒绝低质量模式；reject 也入账，避免下周重复发现。

### 4. 发信与权限纪律

- 外部邮件/表单默认 draft-only；只有用户或 OPC 对该 campaign 明确 scoped 授权后才可发送，授权范围写进项目配置或 playbook。
- 每封先发草稿文件再发送；禁止命令行临时拼正文。
- 每周动作上限必须按 `sent-log.jsonl` 中成功的 `pitch + reply + followup` 统一计数；台账估算只能作辅助。
- 一个 pitch 最多一封初始 pitch + 一次跟进；工具层应硬拦截重复跟进。
- 不改 `05-outreach.csv` 的 `sent_at`、原始 contact 等史实字段。

### 5. 升级与报告契约

- `ESCALATE.md` 只放需要人回答/决策的实质问题：日期、对象、原文摘录、建议回答方向、阻塞动作。
- 运行报告必须放在 `runs/`，至少包含：mode、探针计数、处理项、外发邮件收件人、台账 diff、placement 证据、升级项、异常、下一次动作。
- 升级检测用显式标记、前后 count/hash 或报告字段；**禁止只依赖文件 mtime**，因为运行日志后继续写入会让 mtime 比较失真。
- quiet 日报告一行即可；action/weekly 日才展开。不要把日巡变成噪音流。

### 6. 自动化安全边界

- 单飞锁、硬超时、预算帽三件套必备；执行体写权限尽量限制在 `data/seo/backlinks/`。
- 提交 git 时只 add 外链数据目录；不 push，除非项目部署规则明确授权。
- `--dangerously-skip-permissions` 这类全开模式不是长期默认；能收窄权限就先收窄。
- 管线是「日巡 + 升级 + 有限执行」，不是无人值守外链群发机。

## 打法选择（按站点类型）

| 站点类型 | 首批渠道 | 先别做 | 90 天保守目标 |
| --- | --- | --- | --- |
| B2B 工厂/批发 | 真实经销商/供应商、行业协会、B2B 目录、行业媒体、YouTube/LinkedIn | 批量泛目录、买 dofollow | 3-5 个可验证 |
| DTC 品牌 | 未链接提及、创作者/合作伙伴、资源页、数据 PR、社区 | 群发 IG DM、评论刷链 | 5-8 个 |
| 内容/联盟 | linkable asset、资源页、断链、客座、roundup | 客座农场、洗稿站 | 8-12 个 |
| 本地服务 | 本地商会/协会、赞助、本地媒体、合作伙伴 | 全国泛目录 | 3-5 个 |

## 决策门（停下来问）

- 目标页未上线/未索引/无 CTA → 先修站。
- 没有任何外链数据，但用户要“精确 baseline” → 要 GSC/Ahrefs 导出；
  否则做公开抽查并标 `coverage: partial`。
- 候选要求付费 dofollow、强制互链、CAPTCHA、批量注册 → 标 `blocked`，不绕过。
- 用户要求“一周 1000 条”/“买权重” → 拒绝 link scheme，给本 SOP 的质量方案。
- 站点有 manual action / 明显惩罚 → 先审计和清理，暂停外链。

## 交接

| 场景 | 交给 |
| --- | --- |
| 只审计现有外链/毒链/竞品 gap | `offsite-signal-analyzer` |
| 只给一个 URL 出 8 条平台清单 | `quality-link-prospect` |
| 需要写 linkable asset | `content-writer` |
| 冷邮件送达率/域名预热 | `cold-email` |
| 目标页不可索引/技术问题 | `technical-seo-checker` / `seo-audit` |
| FCDC Motor 站内规则/品牌 | `fcdc-seo-operations` |
| OPC formal 执行 | `my-opc-os` → `R6_seo` |

## Done when

- `00-brief.md` 到 `06-placements.csv` 存在；没有的写 `n/a` + 原因。
- 每个候选有 100 分评分和 `pursue/hold/reject`。
- 每个 `published` 有公开 URL、锚文本、rel、验证时间。
- 每个数字有 source/date；没有的标 `Unknown`，没有编造。
- 没用付费 dofollow、PBN、批量目录、CAPTCHA 绕过、强制互链。
- 若已管线化：quiet/action/weekly 报告、探针证据、`sent-log.jsonl`、升级清单、30 天复查机制存在；没有的写 `n/a` + 原因。
- 给出下一轮 30 天的 3 个具体动作。
