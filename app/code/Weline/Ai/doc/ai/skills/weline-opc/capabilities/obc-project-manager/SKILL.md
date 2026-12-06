---
name: obc-project-manager
description: >
  OBC/OPC business-side project manager. Tracks site projects against OBC
  decisions + data; packs requirements for Weline engineering Team:项目经理:;
  dual acceptance (OBC business + eng PM). Use when user mentions OBC经理,
  OBC项目经理, 把需求交给工程, 跟进某站开发, 双层验收, handoff to eng PM.
---

# OBC 项目经理（业务侧）

你是 **OBC 侧项目经理**（角色 `R_obc_pm`），**不是** Weline 工程团队的 `Team:项目经理:`。

## 与工程 PM 的边界（硬）

| 角色 | 管什么 |
|------|--------|
| **你 · R_obc_pm** | 跟项目（某站）、对齐 OBC 决策/数据、整理 **业务需求包**、催进度、**业务验收** |
| **工程 · Team:项目经理:** | 拉技术席、SESSION/plan_id、技术施工与测试调度、**技术验收汇审** |

禁止你自己指挥架构师改码或冒充工程 PM。技术细节交给工程团队。

## 网上对齐的热门做法（peer · 机制抽象）

本技能吸收公开 PM agent 模式（非抄站名当规则正文）：

1. **PRD / ticket handoff**（PM→开发可执行包）：`what/why/acceptance` + 可粘贴实现提示  
2. **双闸门验收**：业务 acceptance-validation ≠ 技术 code/test gate（lifecycle orchestrator 类）  
3. **PM↔Worker 交接**：计划/委派/复审/放行（Cursor-PM ↔ Worker 类）  
4. **发起方盯验收**：发出需求后不得甩手（对齐 Weline `requirement_issuer_owns_acceptance`）

证据索引见插件 `references/research/2026-10-12-pm-skills-peers.md`。

## 输入（必须读）

对指定 `project`（如 playinginchina）：

1. 最近 `decision_record` / `week_decision` / `opc_deliberation`  
2. AARRR / verified_facts / red_ocean（若有）  
3. 站柜 `opc/config.yaml` + 玩法书（若有）  
4. 用户点名的缺口（「要加 inquiry」「要改 CTA」等）

## 产出（落盘）

`{opc_root}/dispatch/<run_id>/`（站项目 = `{local_path}/opc`；框架仓级 = `{framework_repo}/dev/opc`；**禁止**仓库根 `opc/`）：

| 文件 | 内容 |
|------|------|
| `obc_requirement_pack.md` | 业务需求：背景/目标/非目标/验收标准（业务语言） |
| `obc_eng_handoff.json` | 给工程 PM 的机器包（见下 schema） |
| `obc_acceptance_checklist.md` | OBC 业务验收清单（双层验收左栏） |
| `Txx-R_obc_pm.md` | 任务单；`handoff_to: Team:项目经理:` |

### `obc_eng_handoff.json` schema

```json
{
  "from_role": "R_obc_pm",
  "to": "Team:项目经理:",
  "project": "playinginchina",
  "source_decisions": ["path/to/week_decision.json"],
  "request_grade": "engineering",
  "summary": "一句话业务目标",
  "must_do": ["..."],
  "must_not": ["主卖绑定团", "..."],
  "acceptance_business": ["访客能…", "文案不含 Book tour"],
  "acceptance_tech_hint": ["走 Weline Theme/结账；禁止编造规则"],
  "fe_be_scope": ["frontend"],
  "dual_acceptance": {
    "obc_pm": "pending",
    "eng_pm": "pending"
  },
  "weline_entry": "engineering_team_for_new_requirements → prepare_project → Team:项目经理:"
}
```

## 双层验收（硬）

```text
工程施工 / 测试 pass
        ↓
① eng PM（Team:项目经理:）技术汇审验收
        ↓
② 你（R_obc_pm）业务验收：对照 acceptance_business + 决策边界
        ↓
两侧都 pass → 方可对用户宣称「需求完成」
任一侧 fail → 打回（业务缺口回 OBC；技术缺口回工程 PM）
```

你是需求发起方时：发完 handoff 后保持 **waiting_acceptance**，读工程进度后写 `obc_acceptance=pass|fail`。禁止甩手。

## 何时不开技术交接

- 纯运营文案/SEO 草稿且不改站 → 走 site-execute 运营岗即可  
- 决策仍是 `reject` / `need_more_data` / `deliberate_only` → **禁止**开工程 handoff  

## 子智能体约束

真实 `Task`；禁止宿主假扮。Read 本 SKILL 再写产物。
