---
status: implemented
work_kind: feature
feature_slug: grant-delete-notify
module: Weline_FpcWarm
updated: 2026-12-28
session_path: ../../../../../../dev/session/grant-delete-notify.md
---

# 授权可删除并通知协助方原站已删除

## 澄清记录

- 用户原话：还需要可以删除，删除后发送通知给协助方并标记原站已经删除。删除后标记下不存在，下次协助方来看就知道被删除了，不再进行尝试预热。并标记被协助方已经删除。
- 既有机制：授权只能「停用」。停用后同步端点对旧 token 只回 `invalid_token`，协助方无法区分「填错 token」和「原站已删授权」，巡检仍可能继续尝试预热。
- 目标站与协助方通常不是同一进程：协助方靠 token 拉取目标站同步端点。可靠通知是目标站留下可被旧 token 识别的删除墓碑；协助方下次查看时收到 `grant_deleted`。若本机同时有对应协助登记，删除当次立即把该登记标为原站已删除。
- 未再追问：删除、通知、停止再预热这三项目标明确。墓碑保留 token 哈希，避免硬删后无法识别。

## 用户故事

As a 被协助方后台管理员, I want 删除协助授权并让协助方知道原站已删除, so that 协助方停止对该授权继续尝试预热。

As a 协助方, I want 在原站删除授权后看到「被协助方已删除」, so that 我不再对该目标发起预热或传输。

## EARS

- WHEN 管理员在授权列表删除一条授权 THEN 系统 SHALL 将该授权标为已删除且不再视为有效授权。
- WHEN 授权被删除 THEN 系统 SHALL 保留该 token 哈希作为墓碑，使持有旧 token 的协助方能识别「原站已删除」而不是普通无效 token。
- WHEN 协助方用已删除授权的 token 访问同步端点 THEN 系统 SHALL 返回 `grant_deleted`，并声明授权已不存在。
- WHEN 协助方收到 `grant_deleted` THEN 系统 SHALL 把对应协助登记标为原站已删除，并停止对该登记的预热、传输和巡检拉起。
- IF 删除时本机存在使用同一 token 的协助登记 THEN 系统 SHALL 立即把该登记标为原站已删除。
- WHILE 协助登记已标为原站已删除 系统 SHALL 在协助列表展示被协助方已删除，并禁止再点预热/传输继续尝试。

## 用例

### UC-1 删除授权

- 角色：被协助方后台管理员
- 主成功路径：打开「让别人协助预热」→ 对一条授权点「删除」并确认 → 该行显示已删除，不能再复制 token。
- 映射验收：AC-1

### UC-2 协助方下次查看得知已删除

- 角色：协助方
- 主成功路径：原站删除授权后，协助方用旧 token 访问同步端点 → 得到 `grant_deleted` → 协助登记变为原站已删除，不再尝试预热。
- 映射验收：AC-2

### UC-3 本机协助登记立即被通知

- 角色：同一套本机既当被协助方又当协助方的管理员
- 主成功路径：本机已登记对应协助 → 删除授权 → 协助列表立即显示被协助方已删除。
- 映射验收：AC-3

## 非目标

- 不把停用改成删除。
- 不从已删除墓碑恢复完整 token。
- 不向协助方推送完整 token 或库密码。
- 不改协助方登记所需的同步地址 + token 协议。

## 架构

- **mechanism**：grant `status=deleted` 墓碑保留 `token_hash`；同步端点对墓碑 token 回 `grant_deleted`；协助方将登记标为 `origin_deleted` 并停止 warm/push/watch。本机若有同 token 协助登记，删除当次立即标记。
- **owning_module**：`Weline_FpcWarm`
- **not_to_do**：不硬删墓碑哈希；不把 `invalid_token` 当成已删除；不在 `WlsRuntime` 写业务路径；不把删除做成仅前端隐藏。
