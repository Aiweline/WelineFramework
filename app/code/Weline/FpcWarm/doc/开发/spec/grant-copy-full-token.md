---
status: ready-for-plan
work_kind: feature
feature_slug: grant-copy-full-token
module: Weline_FpcWarm
updated: 2026-12-28
session_path: ../../../../../../dev/session/grant-copy-full-token.md
---

# 授权列表可复制完整 token

## 澄清记录

- 用户原话：选中后台「复制末位」，要求完整复制，认为只复制末尾没有意义。
- 现场：本机后台「让别人协助预热」授权表，token 列显示 `****7c16`，「复制末位」只写入 `****7c16`。
- 既有机制：grant 只存 sha256 与末 4 位，完整 token 只在签发/轮换当次会话展示。哈希不可逆，旧授权无法还原完整 token。
- 本规格按用户目标纠偏：列表要复制能拿去登记的完整 token，而不是末位标识。
- 未再追问：复制目标明确；旧授权无法还原是存储事实，不是产品可选项。

## 用户故事

As a 后台管理员, I want 在已生成授权列表里复制完整 token, so that 我可以把同步地址和 token 交给协助方，而不必只拿到末 4 位。

## EARS

- WHEN 管理员在授权列表点击复制 token THEN 系统 SHALL 把该授权当前完整 token 写入剪贴板。
- WHEN 授权是本能力上线前签发、库中没有可还原密文 THEN 系统 SHALL 不提供「复制末位」，并提示须轮换后才能复制完整 token。
- IF 管理员轮换授权 THEN 系统 SHALL 立即作废旧 token，并让列表复制到新的完整 token。
- WHILE 授权仍有效且已保存可还原密文 系统 SHALL 允许已登录且具备协助预热权限的管理员再次复制完整 token。

## 用例

### UC-1 列表复制完整 token

- 角色：后台管理员
- 主成功路径：打开「让别人协助预热」→ 对已保存密文的授权点「复制 token」→ 剪贴板为完整 `fw_…` token，不是 `****` 末位。
- 映射验收：AC-1

### UC-2 旧授权不能假装复制完整 token

- 角色：后台管理员
- 主成功路径：打开仍只有哈希的旧授权 → 看不到「复制末位」→ 看到须轮换后才能复制完整 token。
- 映射验收：AC-2

### UC-3 轮换后可复制新完整 token

- 角色：后台管理员
- 主成功路径：对旧授权点轮换并确认 → 新 token 出现 → 列表「复制 token」得到完整新 token。
- 映射验收：AC-3

## 非目标

- 不从哈希反推旧 token。
- 不把完整 token 写进日志或同步给未授权访客。
- 不改协助方登记协议。
