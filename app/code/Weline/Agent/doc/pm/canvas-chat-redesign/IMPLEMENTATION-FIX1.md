# IMPLEMENTATION-FIX1 · t5 修复循环第 1 轮

> 修复 QA 反馈的 6 条必修项。不动 N/O/L/R 段（已 PASS）。
> 验收范围收紧：UC-A7/A8 不算失败（DESIGN §8 vs ACCEPTANCE 不一致，team-lead 拍板按 DESIGN）；UC-C7 既有设计不算失败。

## 修复 diff 清单

### 修复 1 · UC-B2：init 默认 mode='build' + paintChatTabs
**根因**：`chat.mode` constructor 初始化为 `''` 空串；`paintChatTabs` 仅在 `openChat()` 内调用 —— 但首次加载页面 `openChat` 不被触发（除非用户主动点击）→ reload 后 3 Tab 全不 active + placeholder 是 fallback 文案。

**修复**：`initChatPanel` 末尾追加：
```js
if (!this.chat.mode) this.chat.mode = 'build';
this.paintChatTabs();
```

### 修复 2 · UC-B3：openNodeAssist 显式 setChatMode('assist') + paintChatBoundNode
**根因**：原实现把 mode 切换完全寄托在 `openCanvasChat` 的 canvas-session API 异步响应 —— 时序晚、且如果 API 慢/失败用户得不到即时反馈。

**修复**：`openNodeAssist` 在 `requireSavedFlow` 回调开头**先显式**：
```js
self.chat.nodeKey = node.node_key;
self.chat.nodeLabel = self.nodeTitle(node, self.nodes.indexOf(node));
self.setChatMode('assist');
self.paintChatBoundNode();
self.openCanvasChat('assist', node.node_key, {});
```

### 修复 3 · UC-B4：openNodeTaskChat 同上（task mode）
同 fix 2 —— `openNodeTaskChat` 在 `requireSavedFlow` 回调开头显式 `setChatMode('task') + paintChatBoundNode`。
注：`openNodeChatPicker` 是多智能体选择器，最终路由到 `openNodeTaskChat` —— 在 `openNodeTaskChat` 修就够了。

### 修复 4 · UC-B6：switchChatMode 先 setChatMode(mode) 再判 input 禁用
**根因**：原实现 assist/task 无节点时**只禁用 input，从未真正切 chat.mode** —— 所以 Tab 永不 active。

**修复**：`switchChatMode` 开头**先** `this.setChatMode(mode)` —— 无论是否有节点都切 mode + 重绘 Tab active。然后再判 input 禁用逻辑。
新增统一入口 `setChatMode(mode)` 方法：
```js
FlowApp.prototype.setChatMode = function (mode) {
    if (['build','assist','task','dispatch','optimize'].indexOf(mode) < 0) return;
    this.chat.mode = mode;
    this.paintChatTabs();
    if (this.$chatModeDot) this.$chatModeDot.dataset.mode = mode;
};
```

### 修复 5 · UC-B7/B8：openNodeActionChat 显式 setChatMode 触发 alert 行填充
**根因**：`.af-chat-once` alert 行的填充逻辑只在 `paintChatTabs` 内，而 `paintChatTabs` 由 `openChat` 触发——`openNodeActionChat` 调用时 `chat.mode='dispatch'` 已赋值，`openChat` 内确实跑了 `paintChatTabs`。但 QA 实测 alert 行**文本为空 + 无 data-m** —— 怀疑时序竞争或once-text 元素查找失败。

**修复**：`openNodeActionChat` 在 `openChat` 后**显式再调** `setChatMode(mode) + paintChatBoundNode` —— 双保险确保 alert 行填充。

### 修复 6 · UC-E1/E4：init 断点判定逻辑纠正
**根因**：constructor 把 `chatPanelState` 默认 `'expanded'`；init 判定平板逻辑是 `chatPanelState === 'expanded' ? 'expanded' : 'collapsed'` —— constructor 默认值命中前一枝 → 平板错误 expanded。移动同理（虽然 <768 走 hidden 但代码本身依赖单点 vw 判定）。

**修复**：
1. constructor 新增 `_userPanelChoice` 字段，**仅当 localStorage 显式存了 'expanded'/'collapsed'** 才赋值；constructor 默认值不再被视为"用户偏好"
2. init 判定改 `matchMedia` + 断点默认值优先：
```js
if (isMobile || vw < 768) initState = 'hidden';          // 移动恒 hidden（用户偏好不覆盖）
else if (isTablet || (vw >= 768 && vw < 1024)) {
    initState = (this._userPanelChoice === 'expanded') ? 'expanded' : 'collapsed';  // 平板默认 collapsed
} else {
    initState = (this._userPanelChoice === 'collapsed') ? 'collapsed' : 'expanded';  // 桌面默认 expanded
}
```

### 附带微调：openCanvasChat 服务端 node_key 兜底
**微隐患**：原 `self.chat.nodeKey = d.node_key || ''` —— 服务端异常时会覆盖掉 fix 2/3 已显式设置的 nodeKey。

**修复**：`self.chat.nodeKey = d.node_key || nodeKey || ''` —— 服务端空时 fallback 到入参。

---

## 部署

```
pub/static/Weline/Agent/js/agent-flow.js       208200 → 211588 B
pub/static/Weline/Agent/js/agent-flow.min.js   208200 → 211588 B （同尺寸 copy）
```
语法验证：`node --check agent-flow.js` PASS

---

## 不动的部分（QA 提示已 PASS）

- N 段节点卡视觉 10/10
- O 段观察抽屉 8/8
- L 段连线 5 态 5/5
- R 段零删减 16/16
- A 段 resizer 拖拽 6/8（A7/A8 不算失败）
- E 段 1280 并排 + E2 召出 fixed

## 重测期望

| 用例 | 期望 |
|---|---|
| UC-B2 | reload 后 build tab active + placeholder「描述你想要的流程…」 |
| UC-B3 | 点🧭 → assist tab active + 节点 is-chatbound class + context 行显示「当前节点：xxx」 |
| UC-B4 | 点💬 → task tab active + picker 弹出（如多智能体）+ 节点 is-chatbound |
| UC-B6 | 手点 assist tab 无节点 → assist tab active + input disabled + placeholder「请先点击画布上的节点」 |
| UC-B7 | 点📋 → once alert 行文本「派单模式 · 一次性，发送后回切」+ data-m="dispatch" |
| UC-B8 | 点✨ → once alert 行文本「优化提示词模式 · 一次性，发送后回切」+ data-m="optimize" |
| UC-E1 | 375 移动默认 hidden（display:none）只能 afChatInvoke 召出 |
| UC-E4 | 768 平板默认 collapsed 32px 窄条 |

## 修复签名

engineer（canvas-chat-redesign team）· 2026-11-27
