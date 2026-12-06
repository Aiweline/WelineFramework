# PM 体验优化覆盖层 — 激活指南

## 来源

产品经理体验报告（2026-11-27）发现以下 P0/P1 问题：

| 级别 | 问题 | 修复策略 |
|------|------|---------|
| P0-1 | 顶栏 14 个控件一字排开"按钮汤"，无视觉分组 | CSS：分组空隙 + 次级降噪 |
| P0-2 | 首条消息后欢迎卡仍占视觉中心 | CSS+JS：检测到有消息时压缩为迷你条 |
| P1-4 | ask/plan/code 英文档无解释 | CSS 中文角标 + JS tooltip |
| P1-5 | 会话列表机器人汇报噪音 | CSS+JS：识别"来自下级…汇报"打 collab 类降噪 |
| P1-7 | 会话 badge `ping · #2266` 含义不清 | JS：加 title 提示 |
| P1-9 | @ 提及弹层 7 类资源挤成一团 | CSS：组头加对比、叶子行距加宽 |
| P2-12 | 模式 chip 文字过长挤压布局 | CSS：max-width + ellipsis |
| P2-13 | 巡检任务噪音 | CSS+JS：识别 `[巡检` 打 patrol 类降噪 |

## 文件清单（新增、零侵入）

```
app/code/Weline/Agent/view/statics/css/agent-chat-pm-polish.css   — 视觉覆盖层
app/code/Weline/Agent/view/statics/js/agent-chat-pm-polish.js     — 行为增强层
app/code/Weline/Agent/doc/pm-polish/README.md                     — 本文档
```

## 设计原则

- **不修改** `index.phtml` / `agent-chat.js` 任何一行代码。
- 纯 CSS 覆盖：靠选择器 specificity + 顺序在后战胜默认样式。
- 纯 JS 增强：仅追加 class 与 title，不劫持/覆盖原逻辑。
- 失败静默：任何一步出错不会破坏原聊天页。
- 可卸载：删除两个文件 + 移除注入行即可恢复原状。

## 激活（一行注入）

打开 `app/code/Weline/Agent/view/templates/frontend/chat/index.phtml`，
在 `</body>` 闭合标签前（建议放在第 1302 行内联 `<script>` 之后）追加：

```html
<link rel="stylesheet" href="/static/agent/css/agent-chat-pm-polish.css">
<script defer src="/static/agent/js/agent-chat-pm-polish.js"></script>
```

> 静态资源路径前缀以站点 `Weline_Static` 模块的实际路由为准。
> 若路由前缀不同（如 `/statics/`、`/pub/static/`），按站点实
> 际情况调整即可——文件名不变。

## 验证清单

激活后访问 `https://<site>/agent/frontend/chat`：

- [ ] 顶栏视觉分组：项目/角色/模型主选 + 模式/档位次级 + 任务/协作/产物右置
- [ ] ask/plan/code chip 有中文角标（"·问" / "·划" / "·码"）
- [ ] 发送第一条消息后，欢迎卡片立即压缩成顶部迷你条，不再遮挡对话
- [ ] 左侧"来自下级…汇报"型会话视觉弱化（半透明），hover 恢复
- [ ] 点"任务"按钮，巡检类任务半透明
- [ ] hover 会话 sid badge 显示 tooltip "当前会话 ID（点击复制）"

## 后续建议（更深入，需改原代码）

以下修复需要修改 `index.phtml` / `agent-chat.js` 本体，不在覆盖层范畴：

1. 顶栏瘦身（把沙盒/目标/KB/项目/模式收进 ⚙ 弹层，主顶栏只留 4 个控件）
2. 欢迎卡片三 chip 按角色动态生成（不再是 PM 自 high 的演示用例）
3. 会话列表"我的对话 / 系统协作"分组+系统组默认折叠
4. 任务面板三分组（需审批 / 运行中 / 历史）
5. AI 回复内部信息脱敏（pj_xxxx、绝对路径折叠为 hover 显示）
6. 角色 system prompt 不再外泄内部 ID/路径（这是后端 prompt 改动）

如确认要推进，请单独开任务授权改原文件。
