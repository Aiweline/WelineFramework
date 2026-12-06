# 共享上下文基石（所有 capability 开工前必读）

> **借鉴**：coreyhaines31/marketingskills 的 `.agents/product-marketing.md` 模式 + Reddit second-brain 实战复盘的「上下文腐烂」痛点。
> **作用**：防止「每个 agent 从 0 开始，不知道用户是谁、客户是谁、已决定什么」。
> 任何 capability 启动时**必须先读这个文件 + `decisions.md`**，再开工。缺这两条 = 上下文腐烂。

---

## 1. 用户与商业模式（Weline 一人公司）

**用户**：Weline（zhentianzhidi@gmail.com），一人公司运营者。
**业务模式**：多站点矩阵（汉服/跨境电商/SEO 流量站），靠内容+SEO+社媒获客，变现路径：
- 直接销售（站点内付款/订单）
- 询盘转化（Plan My Trip / 定制服务）
- 数字产品（decision pack 等）

**核心约束**：
- 一人公司——没有团队、没有时间浪费在重复劳动上
- 多站点并行——changanhanfu.com / fcdcmotor.com / amayum.com / playinginchina.com 等
- 变现优先——所有运营动作必须最终答「这跟收钱什么关系」
- 中国/出海双语——内容/社媒跨语言

## 2. 客户画像（默认适用于多站）

| 类型 | 特征 | 决策障碍 | 变现点 |
|---|---|---|---|
| 首次来华 30-50 岁自由行 | 英语/小语种，信息碎片 | visa/支付/门票怎么搞 | decision pack 数字产品 |
| 回头客/深度游 | 已来过 1+ 次，找小众 | 交通接驳/语言 | 询盘定制 |
| 汉服/文化爱好者 | 女性为主 18-35 | 尺码/搭配/物流 | 直接销售 |

## 3. 当前优先级（随时被 decisions.md 覆盖）

- **主战场**：changanhanfu.com（汉服）、fcdcmotor.com（电机配件）
- **战术优先级**：SEO 词库覆盖 > 社媒矩阵建立 > 内容产量 > 转化率优化
- **不做**：价格战、低质量 AI slop 内容、全自动驾驶（无审批）

## 4. 不变红线（永远适用）

1. **不可逆动作必须 human-in-the-loop**：发帖/付款/删除/外链建设，一律 alert + 等批准
2. **AI slop copy 是生存威胁**：内容产出必须配 lint，禁泛词、强制细节、强制数据点
3. **build ≠ ship**：content 产出只是半成品，发布/分发/收款才叫 ship。**unshipped pile > 10 篇触发 ship-mode 警报**
4. **速率限制 in code not in prompt**：社媒/SEO 的 daily caps 写进 skill 代码，不靠 prompt 纪律
5. **DOM verify after action**：任何浏览器/自动化动作后必须验证 DOM 真变了，「成功」上报但什么都没发出去=失败

## 5. 工具栈与默认通道

- **浏览器**：ego lite（OPC 唯一通道，详见 `references/ego-browser-hard-rules.md`）
- **调研**：firecrawl-search/scrape/map/monitor/parse + mcp__magpie 系列 + 宿主 web_search
- **AI 生图**：tools/nanobanana
- **归档**：tools/archive + tools/local-vault
- **核数**：tools/verifying
- **社媒发布**：ego 直发（Postiz 已停用）
- **代码改动**：走 R_obc_pm 交接工程（Team:项目经理:），OPC 不亲自改框架代码

## 6. 调度硬规则（开工前 recap）

- **状态机驱动**：`state/orchestration.md` + `~/.weline-ops/sites/<domain>/` 台账决定下一步，不靠感觉
- **证据三级**：Measured / Estimated / Unknown。无数据写 `null`，**禁止写 0**
- **fail-closed**：缺前置/缺密钥/缺证据 → blocked，禁硬跑禁造数
- **审批闸门**：formal 仅执行 decision_record 已批准项；simulate 只产 would_do+artifact_preview

## 7. 与其它文件的边界

- 本文件回答「**我是谁、我客户是谁、我红线是什么**」——通用、少变
- `references/decisions.md` 回答「**我已经决定过什么**」——带日期带原因，被 supersede 的决策要标记
- `references/site-persona.md` 回答「**这个站的画像是什么**」——每站一份
- 三者不互相替代。开工必须三读。

---

**给所有 capability 的开工咒语**：

```
读 references/shared-context.md → 读 references/decisions.md → 读站点画像（如有）
→ 才能开始干活
```
