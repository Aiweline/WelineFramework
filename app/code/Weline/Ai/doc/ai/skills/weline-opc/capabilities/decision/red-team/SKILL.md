---
name: red-team
description: 红队攻击已成形的方案/计划/文案——主动找承重墙假设、失败模式、被忽视的反面证据。与 strategic-review（决策前评审）互补：strategic-review 帮你选对，red-team 在你选定之后往死里打。触发：红队/red-team/攻击这个方案/找漏洞/承重墙/会不会失败/premortem/事前验尸。
user-invocable: true
---

# Red Team — 方案红队攻击

> **借鉴**：pm-skills `/red-team-prd`——主动攻击自己的方案，找承重墙假设（load-bearing assumptions）。
> **定位**：不是唱反调表演，是**在付出代价之前先死一遍**（premortem）。

## 何时调用（硬）

- decision_record 进入 `approve` 裁决**之前**，凡满足任一：
  - 涉及 ≥500 元支出或 ≥3 天投入
  - 改站/改价/改渠道的不可逆动作
  - decision-money 闸门里 `red_ocean=mid|high` 但仍拟批准
- 用户说「红队一下 / 攻击这个方案 / premortem / 找漏洞」
- weekly-ops 复盘发现同一方向连续 2 周无进展 → 对该方向的在行方案强制红队

## 输入

1. 被攻击对象：方案文本 / decision_record.json / 排产单 / 文案稿 / workflow chain 计划
2. 上下文：shared-context.md + decisions.md（知道哪些已经拍死，不重复攻击已决事项）
3. proof-kb 相关卡（检查方案是否依赖 unverified 事实）

## 攻击流程（5 步 · 全部必填）

### Step 1 承重墙假设清单
列出方案成立**必须**为真的假设，按「塌了就全完」排序。每条写：
```
A1: [假设内容]
    若假的后果: ...
    现有证据: [有/无/间接]
    验证成本: [元/小时]
```
禁止少于 3 条——找不到 3 条承重墙说明你还没读懂这个方案。

### Step 2 premortem（事前验尸）
设定「6 个月后这个方案彻底失败了」，倒写失败故事：
- 最可能的 3 种死法（按概率排序，每种写明触发链条）
- 每种死法的**早期信号**（什么指标/事件在第 2 周就该警报）

### Step 3 反面证据主动搜
用 firecrawl-search / research/* 真搜「这个方向的失败案例/红海证据/别人放弃的原因」。
禁只搜支持性证据（确认偏误）。至少 3 条真实反面信号或写 `searched_but_none_found`+查询词。

### Step 4 利益冲突与激励扭曲检查
- 方案受益人是谁？有没有「对提出者有利但对公司不利」的扭曲？
- 是否在用「忙碌指标」（发文数/抓词数）替代「结果指标」（询盘/收入）？
- ship-vs-build 检查：是不是又在造一个永远不会上线的东西？

### Step 5 攻击结论（三选一，必须落地）

| 结论 | 含义 | 后续 |
|---|---|---|
| `survives` | 攻击后方案仍成立 | 把发现的 2-3 个风险写进 decision_record.conditions[] 作为监控项 |
| `survives_with_patch` | 方案可用但须补 X | 写明 patch 内容，回 decision 重裁 |
| `killed` | 承重墙已塌/红海证据确凿 | 写明致命假设编号，决策改 reject，归档进 decisions.md |

## 输出格式（硬）

落盘 `<opc_root>/dispatch/<run_id>/redteam-<topic>.md`：

```markdown
# Red Team: <方案名> (<date>)
## 承重墙假设 (n=..)
## Premortem 三种死法
## 反面证据 (searched: ...)
## 激励扭曲检查
## 结论: survives|survives_with_patch|killed
## 必须监控的风险（进 conditions[]）
```

## 纪律

1. **红队不是否决权**——结论只是输入，裁决权仍在 R_decision/用户。
2. **禁止表演式攻击**——每条攻击必须可验证或可证伪，「我感觉会失败」不算数。
3. **禁止攻击已决事项**——decisions.md 里 active 的决策不重复攻击（除非有新反面证据，且要走 supersede 流程）。
4. **攻击者 ≠ 方案作者**——派红队票时必须由未参与该方案起草的子智能体执行（对齐 ticket-contract 执行人≠验收人）。
5. 红队票本身也走 ticket-contract：would_do/artifact_preview/watch 一样不少。
