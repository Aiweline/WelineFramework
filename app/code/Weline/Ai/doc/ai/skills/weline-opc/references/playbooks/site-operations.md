# Playbook：运营 X 站（site-operations · 旗舰链）

> 用户说「运营 <domain>」/「把 X 站交给 OPC」时的**标准五段执行手册**。
> 本手册把 methodology.md 的五段式具体化：每一步谁去做、用什么技能、产出什么、什么坑。
> **顺序是纪律**：跳步 = 在错误的战场上打胜仗。

## 第 0 拍：intake + 套路判定（宿主自己做，不派单）

1. 写 `00_intake.md`（schema 见 methodology §1.1），其中 `money_model` 判定：
   - `~/.weline-ops/sites/<domain>/money-model.yaml` **已存在** → 引档案编号，直接进第 3 拍（执行节奏）。
   - **不存在** → 该站没选过套路，本run必须先完成第 1-2 拍（探查+研究+判决选套路）。
2. 查台账现状：`ls ~/.weline-ops/sites/<domain>/` —— 哪些产物已有、新鲜度如何（状态机 orchestration §1）。
3. **冷启动判定**（无画像无词库）→ 五段全走；**老站续跑** → ①②压缩，从缺口进。

## 第 1 拍：领域探查 EXPLORE（派 R1_research / R_domain_explore）

**目的**：搞清这个站做什么生意、服务谁、别人在这个领域怎么赚钱。**禁止凭首页印象下结论。**

| 步骤 | 谁 | 技能 | 产出 | 坑 |
|---|---|---|---|---|
| 1.1 站点画像 | R1_research | `seo/site-profiler`（ego 截图+页面解析） | `profile/site-profile.json` + 截图 | 只读，禁改站 |
| 1.2 品类需求探查 | R1_research | `research/reddit` + `research/last30days` + firecrawl-search | 用户真实痛点/搜索意图清单（含证据 URL） | 痛点必须来自真实社区/搜索，禁脑补 |
| 1.3 竞对扫描 | R1_research | `research/competitor-analysis` 或 `seo/seo-competitor-analysis` | 3-5 个竞对：流量来源/内容密度/变现方式 | 至少 1 个直接竞对 |
| 1.4 台账注册 | 宿主 | registry.json upsert | 站点元数据 | domain 规范化（无 scheme 无 www） |

**出段闸门**：画像 json + 痛点清单（≥5 条带 URL）+ 竞对表（≥3 行）三件齐，缺一进不了下一拍。

## 第 2 拍：深度研究 RESEARCH（派 R1_research + R2_verify）

**目的**：数据驱动地验证「这条套路在别人身上能赚钱」+ 摸清用户心理+摸清仗怎么打。
**执行标准：`references/deep-research.md`（数据驱动核心）——一切以数据驱动，没数据就去调研，调研不到标 data_gap 变探索任务，没有「凭经验」选项。**

| 步骤 | 谁 | 技能 | 产出 | 坑 |
|---|---|---|---|---|
| 2.0 市场调研三件套 | R1_research | keyword-miner + last30days + firecrawl（Trends/SERP 计数）+ seo-competitor-analysis | **market-cards.json**：M1 需求规模（量级+证据+置信）/ M2 趋势方向（斜率+证据）/ M3 竞争格局（玩家分层+缝隙） | 无付费工具时用免费三元组推断标 L2，禁跳过禁填「中等」 |
| 2.1 用户心理学分析 | R1_research | research/reddit（原话富矿）+ social/audience-research + 竞对评价区抓取 | **psych-profile.json**：JTBD + 痛点阶梯 L1-L4（每层配真实用户原话+URL）+ objection 反对意见表 + 情感/功能驱动权重 | 每层必须有真实原话；禁营销腔编痛点 |
| 2.2 数据分析链 | R1_research | 收集→清洗→交叉→模式→**反证**→结论 | **claims-register.json**（全部断言 L1-L4 分级）+ **falsification-log.md**（每条核心结论的反证搜索记录） | ≥3 独立渠道交叉；无反证步的研究=没做完 |
| 2.3 peer 赚钱核验 | R1_research | firecrawl-scrape + analyst-research | peer_monetization_models 表（谁/怎么赚/价带/证据） | decision-money 硬要求 |
| 2.4 关键词战场测绘 | R1_research | `seo/inventory`（本站）+ `seo/keyword-miner` | `inventory/urls.json` + `keywords/keywords.json` | volume 无付费源写 null，禁编数 |
| 2.5 核数 | R2_verify | verifying | verified/unverified 双清单 | 营销话术（"月赚10万"）一律 unverified |
| 2.6 proof-kb 建卡 | R1_research+用户 | references/proof-kb.md | 首批事实卡 ≥3 张（价格带/核心卖点/边界） | **未建卡 → 后续内容排产禁启动** |
| 2.7 数据缺口登记 | R2_verify | — | **data-gaps.json**：调不到的数据+每条挂探索任务（谁查/怎么查/何时有） | 缺口变任务不是变借口 |

**出段闸门（五件+三件齐）**：deep-research 五件套（market-cards/psych-profile/claims-register/falsification-log/data-gaps）+ peer 模式表 + 词库 + kb 卡。**缺一不进判决；判决庭上 decision_record 出现 L4 断言 = 闸门作废回炉。**

## 第 3 拍：判决 DECIDE（派 R_decision，条件触发 red-team）

**目的**：定套路、定打法、定放弃线。

1. R_decision 按 decision-money.md 闸门裁决，产出 decision_record 全字段。
   核心问题：**这个站跑哪条套路？**（答案落盘 `money-model.yaml`，schema 见 methodology §0.1）
   - 电商独立站+长尾搜索需求 → 大概率 `seo-content-ecommerce`
   - 视觉驱动品类+年轻客群 → 可能 `social-seeding-conversion` 为主、SEO 为辅
   - 也可能双套路主次——但**必须写明谁是主**，禁和稀泥。
2. **red-team 触发检查**（methodology §12.1/orchestration §12.1）：≥3 天投入 → 必选。
   派 red-team 攻击选定的套路（攻击者≠研究者）。
3. verdict=approve* → 进第 4 拍；need_more_data → 回第 1/2 拍（最多 2 圈）；reject → 归档。

**出段闸门**：money-model.yaml 落盘 + decision_record 全字段 + redteam 报告（如触发）。

## 第 4 拍：执行 EXECUTE（按套路链派工）

**目的**：跑套路的 execute 环。以 `seo-content-ecommerce` 为例：

| 顺序 | 谁 | 技能 | 产出 |
|---|---|---|---|
| 4.1 | R1/seo 执行 | `seo/content-planner` | `content/content-plan.json` 排产单（词库→文章映射） |
| 4.2 | content 写作岗 | `content/blog-writer` 或 `seo-writer`（**先拉 proof-kb 卡**） | 博客正文（drafting 全程 [kb:id] 标注） |
| 4.3 | seo 执行 | `seo/technical-doctor` + `schema-doctor`（按需） | 技术审计+修复建议（改站走 evidence-gate） |
| 4.4 | social 分发岗 | `social/cross-platform-repurposing` → hook-writer → scheduling | 社媒变体+排期 |
| 4.5 | R_social_publish | ego-browser 发布 | **必须 human-in-the-loop**（per-tool approval） |
| 4.6 | 宿主 | opc-site-autopilot | 每日自动化 config + launchd（运营节奏固化） |

每票走 ticket-contract（artifact_preview + formal 强制 sha256 + watch 挂拍 + R_supervisor 5min）。

## 第 5 拍：验收 VERIFY（派 R_obc_pm + R2_verify）

1. 对照 intake.success_metrics + money-model.key_metrics 逐条判定——**验收的是钱效指标不是动作数**：
   - 错：「本周发了 35 篇」；对：「收录页 12→31，词库 TOP20 占位 3 词，询盘 0（预期内，第 45 天首询盘）」。
2. 验收人 ≠ 执行人；formal 必须公网证据（线上 URL 可见改动）。
3. 验收单含**下一拍节奏**：每日几篇/每周几篇、自动化任务状态、下周重点。
4. drift 监控：后续每周 verifier + drift-watcher 回归，验收不过回第 4 拍修复。

## 全程硬规（本 playbook 专属补充）

- **运营是持续状态**：本 playbook 闭环一次只是首轮；之后由 `site-daily-ops` 工作流接管日常节奏，
  weekly-ops 接管周复盘。首轮验收单必须登记自动化已建（或为什么没建）。
- **main/content 饥饿线**：orchestration §8 ship-vs-build——内容草稿积压 >10 未发布触发 ship-mode，
  停止一切新研究先发库存。
- 跨域 skill 共享靠文件不靠调用（weline-ops 硬规则不变）。
