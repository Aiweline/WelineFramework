# 总报告赚钱前置（硬）

OPC 目的是 **帮站点更快收到真钱**。每份 `opc/reports/*.md`（simulate 也一样）正文 **第一节必须是赚钱面板**，禁止一上来只列任务单目录。

## § Money scorecard（必有）

| 字段 | 要求 |
|------|------|
| chosen_model + peer | 来自已验证 peer，非空想 |
| SKU / 定价 | 具体到可卖物（如 r1 @ $12.99） |
| path_to_first_dollar | 访客 → 付费 → 交付，≤5 步 |
| first_revenue_eta_days | 数字 |
| 14d_success / kill | 可判定 |
| do_not_spend | 本轮禁止烧时间的事（扩库/卖团/无履约门票…） |
| expected_cash_if_hit | 粗算：单价 × 目标单数（标明假设） |

## § 14-day cash plan（必有）

按日或按阶段：只写 **直接通向收款** 的动作；SEO/品牌若写，必须标明「服务预售」而非替代预售。

## § Evidence · 红海/模式（有判断时必有）

凡报告写「红海 / 不卖团 / 不自营代订」等，必须有 **数字表**（摘自 `08_red_ocean_evidence.json`）：竞对、指标、数值、日期、来源、estimate/verified。  
无表 → 删掉红海结论或改 `need_more_data`。

## § Tech adjustment（必有 · 见 tech-adjustment-gate.md）

Money 后必须有技术调整裁决（`R_decision` 产出）：

| 展示 | 要求 |
|------|------|
| **技术调整** | 无技术工作时必须写 **「技术调整：无」**（对应 `tech_adjustment=none`） |
| 依据 / 怎么改 / 归属 | `none` 时怎么改写「—」、归属 `n/a`；非 none 须可执行 how + owner |

禁止漏写本节；禁止无裁决却列一堆「或许要改代码」空建议。

## § Metrics / AARRR（必有 · 技能 aarrr-website-metrics）

Money / Tech adjustment 后、Dataflow 前必须有海盗指标表：Acquisition / Activation / Retention / Revenue / Referral。  
无测量 → `n/a`；**禁止**编 UV/CVR。并写本周 **1 个**主实验（或「未开实验」）。

## § Dataflow（必有 · 见 dataflow-contract.md）

运营要哪些数据、调了哪个分析角色/技能/工具、研报路径、核验与交接包。  
**禁止**只有角色看板而无中间产物文件。

## 自审（跑完必做）

Agent 写完报告后自问：

1. 老板只读 §Money 能否决定「批不批 / 卖什么 / 何时 kill」？  
2. §Tech adjustment 是否明示 **无** 或 **怎么改 + 谁做**？  
3. §Metrics 是否诚实（n/a 而非假数）？  
4. 只读 §Dataflow + dispatch，能否验证 formal 会上真调用？  
5. **§User actions 是否存在并在对话里向用户逐条显式提示过**？（流程/审计检出的
   工程·账号·生意决策类事项——支付网关、平台授权、埋点、定价、外发批准——
   只有用户能做或拍板，禁止埋在报告里不提；确实无项才写「本轮无需用户动作」。）  

任一否 → **同回合改正报告**。
