# 双层验收 · OBC PM × 工程 PM

## 分工

| 层 | 角色 | 看什么 | 签收字段 |
|----|------|--------|----------|
| L1 技术 | `Team:项目经理:`（Weline 工程） | 代码/契约/Browser WB-OP/SESSION DoD | `eng_acceptance` / 汇审 pass |
| L2 业务 | `R_obc_pm`（OBC） | 是否兑现 decision / Money / 文案禁区 / 生意路径 | `obc_acceptance` |

## 完成定义

仅当 **L1=pass 且 L2=pass** 才可对用户写「已交付」。  
缺任一层 → 只能写「工程过了、业务未签」或「业务认可、技术未过」。

## 对齐仓内硬规则

- `requirement_issuer_owns_acceptance`：OBC PM 发起后不得甩手  
- `engineering_team_for_new_requirements`：技术施工走工程团队  
- OPC `one_role_one_subagent`：R_obc_pm 必须真子智能体  

## 工程侧插件

技术组队宿主包装：`~/.cursor/plugins/local/weline-engineering-team/`  
命令：`eng-accept-obc-handoff` · 规则：`eng-one-seat-one-agent`。
