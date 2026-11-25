# 无项目绑定会话的项目解析能力（agent-project-resolve-unbound）

## 用户故事

用户在**个人会话（无项目绑定）**里问通用助手「查一下长安汉服项目的交付物」。
修复前：deliverable_list 报「无法确定项目ID：会话未绑定项目」、escalate 同样失败、
agent 连「按名字查项目」的能力都没有，只能反问用户要数字 ID——项目明明存在于系统。

## 验收标准

- AC-1（主路径）：个人会话（project_id=0）中 agent 用 `org.route action=projects query=长安`
  能拿到 project_id/name/key/workdir 名录；随后 `deliverable_list project_id=3` 返回交付物。
- AC-2（捷径）：`deliverable_list project=长安汉服`（名称直传）自动解析为 project_id=3 并返回清单。
- AC-3（异常态）：查不存在的项目名返回空名录+引导文案，不报错不 500。
- AC-4（回归）：绑定项目的会话不传任何参数仍走会话绑定（resolveProjectId 优先级：
  显式 project_id > project 名称 > 会话绑定 > flow_scope）。
- AC-5（真机 LLM 回合）：真实模型在 personal session 收到「查长安汉服交付物」类请求时，
  自主选用 projects/名称参数完成查询，不再以「会话未绑定项目」失败告终。

## 明确不做

- 跨项目权限隔离（本期内网工具默认可读全部活跃项目名录）
- escalate 链路的无项目语义改造（独立问题，本项目解析能力先行）
