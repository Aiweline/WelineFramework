# IMPLEMENTATION-FIX2 · t5 修复循环第 2 轮 — UI 反馈与保存解耦

> 修 QA 在 v43 重测中发现的 root cause：**`requireSavedFlow` 阻塞 UI 反馈**。
> v43 时已修 setChatMode 统一入口但仍把 UI 反馈放在 requireSavedFlow 回调内 —— 若 flushAutoSave 阻塞 / native alert headless hang，UI 永无反馈。

## 验收困境还原（QA 提供）

QA 在 v43 重测 UC-B3/B4 仍 FAIL：
- 浏览器确实加载 v43 新 js（含 `self.setChatMode('assist')`）
- 但 assist tab 不 active、节点无 is-chatbound
- alert 也未弹出（alerts=[] 空）
- JS error 也未抛出

**root cause**：上一轮修复把 `setChatMode/paintChatBoundNode` 放在 `requireSavedFlow` **回调内**：
```js
// v43 错误结构
openNodeAssist:
  requireSavedFlow(cb=function() {
      chat.nodeKey = ...;
      setChatMode('assist');    // ← 在 cb 内
      paintChatBoundNode();
      openCanvasChat(...);
  })

requireSavedFlow:
  flushAutoSave().then(function () {
      if (flowId>0 && !isDirty()) { cb(); return; }
      alert('请先保存流程');    // ← 若 dirty 且不弹 alert，cb 永不执行
  })
```

QA 之前在验收 R 段拖拽过 analyze 节点 → isDirty=true → flushAutoSave resolve 后 isDirty 仍 true → 走 alert 分支 → headless Chrome native alert 行为不明（有时 auto-dismiss 有时 hang）→ cb 永不执行 → setChatMode 永不被调 → UI 永无反馈。

## 修复 v44 · UI 反馈与保存解耦

### openNodeAssist / openNodeTaskChat
**修复前**（v43）：UI 反馈在 requireSavedFlow 回调内
**修复后**（v44）：UI 反馈在 requireSavedFlow **之外**（入口处立即执行）

```js
openNodeAssist:
  // 立即反馈 UI（不等保存）
  chat.nodeKey = node.node_key;
  chat.nodeLabel = nodeTitle(...);
  setChatMode('assist');    // ← 入口即调，立即反馈
  paintChatBoundNode();
  // 然后再处理保存（决定是否能 openCanvasChat 建服务端会话）
  requireSavedFlow(function () {
      openCanvasChat('assist', node.node_key, {});
  });
```

**效果**：用户点🧭/💬 → 即时看到 assist/task tab active + 节点 is-chatbound 高亮 → 然后保存流程后台并行进行。保存失败 only 影响 openCanvasChat 服务端会话创建，不影响 UI 反馈。

### openNodeDispatch / openNodeOptimize
**修复前**：openNodeActionChat 在 requireSavedFlow 回调内 → 保存阻塞时 once alert 行永不出现
**修复后**：直接调 openNodeActionChat（其内部已自带 setChatMode+paintChatBoundNode 即时反馈）

```js
openNodeDispatch:
  // 立即反馈 once alert 行（不等保存）
  openNodeActionChat('dispatch', node);
```

注意：`sendNodeDispatch`/`sendNodeOptimize` 在用户真正点发送时仍校验保存状态（sendChat 内部节点动作分支）。

## 部署清单

| 文件 | 操作 | 大小 |
|---|---|---|
| `weline.modules.js` | bump agent-flow-43 → **agent-flow-44** | 1687B |
| `agent-flow.js` | cp 到 pub/static/js/ + .min.js | **212790B**（+445B vs v43） |

**远程验证**：
```
curl https://p05113ef3.test.weline.com/static/Weline/Agent/frontend/weline.modules.js
→ "Weline_Agent::js/agent-flow.js?v=20261227-agent-flow-44" ✓

curl https://p05113ef3.test.weline.com/static/Weline/Agent/js/agent-flow.js
→ 212790B ✓ 含解耦注释 "UI 反馈与保存解耦（UC-B3 root cause fix）" ✓
```

## 重测期望（QA 用 v44）

| 用例 | 期望 |
|---|---|
| UC-B3 | 点🧭 → **立即** assist tab active + 节点 is-chatbound（不等保存）；保存后台并行 → openCanvasChat 建会话 |
| UC-B4 | 点💬 → **立即** task tab active + 节点 is-chatbound + picker 弹出 |
| UC-B7 | 点📋 → **立即** once alert 行显示「派单模式 · 一次性」+ data-m="dispatch" |
| UC-B8 | 点✨ → **立即** once alert 行显示「优化提示词模式 · 一次性」+ data-m="optimize" |

## 关键学习（用户级 memory 候选）

**UI 反馈与副作用解耦**：
- UI 反馈（mode 切换 / 高亮 / alert 行）是**即时行为** —— 不等任何 promise/IO
- 副作用（保存 / 服务端会话创建）是**后台行为** —— 可以慢，可以失败，不阻塞 UI
- 错误模式：把 UI 反馈放在 promise.then 回调内 —— promise 阻塞 = UI 阻塞
- 正确模式：UI 反馈入口即调；副作用作为后续 promise 链

**native alert 在 headless Chrome 行为不明**：
- 测试环境下 alert 可能 auto-dismiss / hang / 完全不弹
- 关键 UI 反馈不应依赖 alert 成功
- 后续优化方向：改 alert 为 `.af-log` 行内回执或 toast 通知

## 修复签名

engineer（canvas-chat-redesign team）· 2026-11-27
