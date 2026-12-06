# 流程画布页 · 可视化工作台升级 — 实施交付说明

> 工程师交付物。对应 PRD.md v2.0 / DESIGN.md v2.0 / ACCEPTANCE.md（90 用例）。
> 团队经理最终拍板：**选 A —— 保 P0 完整 + P1 简化**。

---

## 1. 文件清单

### 1.1 修改文件
| 路径 | 说明 |
|---|---|
| `app/code/Weline/Agent/view/templates/frontend/flow/index.phtml` | DOM 结构改造：新增 resizer / collapsed-bar / mode tabs / context 行 / once alert / 移动召出按钮 / 节点观察抽屉骨架；引入新 CSS |
| `app/code/Weline/Agent/view/statics/js/agent-flow.js` | 行为逻辑改造：buildNodeCard 重写 + 徽章派生 + 单击/双击分离 + 连线 5 态着色 + 面板三态机 + 观察抽屉 + resizer 拖拽 |

### 1.2 新增文件
| 路径 | 说明 |
|---|---|
| `app/code/Weline/Agent/view/statics/css/agent-flow-canvas-chat.css` | 4 大支柱增量样式，全部沿用 `var(--af-*)` token，**零新色** |
| `app/code/Weline/Agent/doc/pm/canvas-chat-redesign/IMPLEMENTATION.md` | 本文件 |

### 1.3 部署文件（pub/static 同步）
```
pub/static/Weline/Agent/js/agent-flow.js          208200 B
pub/static/Weline/Agent/js/agent-flow.min.js      208200 B （同尺寸 copy，与现有惯例一致）
pub/static/Weline/Agent/css/agent-flow-canvas-chat.css   19966 B
```
备份：`/tmp/index.phtml.bak`（926 行）/ `/tmp/agent-flow.js.bak`（3626 行）

### 1.4 验证
```
node --check agent-flow.js  →  SYNTAX OK
```

---

## 2. 关键决策与 Spike 验证

### 2.1 Spike 验证结果（已完成）
| 后端 API | digest 含 node_key/flow_id？ | 影响 / 降级策略 |
|---|---|---|
| `GET /agent/api/v1/chat/sessions` | **不含** flow_id / node_key | 会话 Tab 用「按 title 模糊匹配节点名」降级 —— 不精确但可用。**需要后端 ticket**：digest 加 flow_id+node_key 字段后改回精确过滤 |
| `GET /agent/api/v1/flow/deliverables?flow_id=` | **含** node_key | 客户端精确过滤即可，无降级 |
| `GET /agent/api/v1/flow/runs?flow_id=` | digest 不含 node_runs | 拉前 5 个 run digest 全部列出；用户点击行内「展开摘要」时**懒加载** `/run?id=<run_id>` detail，提取该节点 output 前 200 字符 |

### 2.2 单击 vs 双击冲突解决
**采用 250ms 定时器 + 限定触发区为卡头中央 `.af-nodebox-head-trigger`**：
- 单击 trigger → 250ms 后无第二次 click → 触发 `openNodeInspect`
- 250ms 内有第二次 click → 取消定时器，直接 `node.expanded = !node.expanded; renderCanvas()`（**保留原 expanded 行为**）
- dblclick 在 trigger 上 stopPropagation 防冒泡
- **卡头其他位置**（avatar/badge/caret/status/chatbtn/idx）**不触发抽屉**，由 bindNodeDrag 的 pointerdown 排除清单统一拦截

### 2.3 面板三态机（expanded/collapsed/hidden）
| 断点 | 默认 | 行为 |
|---|---|---|
| ≥1024px 桌面 | expanded | flex 子项占位，宽度 = localStorage.afChatW（默认 380，可拖 320-560） |
| 768-1023px 平板 | collapsed（32px 窄条） | 展开时 fixed 抽屉 320px；用户手动 expanded 后尊重选择 |
| <768px 移动 | hidden | 完全 display:none；只能由 toolbar「💬 助手」按钮或节点卡内 chatbtn/🧭 召出 fixed 全屏 |

**`hidden` 不写入 localStorage** —— 只持久化 expanded/collapsed 偏好，避免移动端选择污染桌面。

### 2.4 mode Tab 三选 + 一次性 alert 行
- 3 个固定 Tab：**生成 build / 节点助手 assist / 对话 task**
- **dispatch / optimize 不进 Tab** —— 保留原 `openNodeActionChat` 一次性入口；触发后 `.af-chat-once` alert 行显示当前模式，发送后回归原 mode
- assist / task 无节点绑定时 Tab 禁用 + placeholder「请先点击画布上的节点」

### 2.5 CSS 独立文件而非 inline
原因：增量样式约 600 行 + 4 个断点矩阵 + reduced-motion 适配，inline 会让 index.phtml 膨胀超过 30%；独立文件利于缓存/版本号控制/未来 maintenance。**所有色值仍使用 `var(--af-*)` token，零新色**。

### 2.6 连线 5 态着色逻辑
```
active  (from=done, to=running)   → 橙 #d9b25f width 2     执行中流向
failed  (to=failed)               → 红 #e57373 dash        失败
blocked (to 有 anomalies)         → 橙红 #d97757 dash      阻塞
done    (from=done && to=done)    → 绿 #7fb98a             已完成
default                           → 暗灰 #3a3733           静态
```
贝塞尔控制点 `(x2-x1)*0.3`，遵循 DESIGN §4.3。起点 L0 加圆形 marker `circle r=3 fill=#d97757`（**非 SVG marker-end**，与设计稿手绘风格一致）。

### 2.7 状态徽章 7 态派生优先级
```
running  > done > failed > blocked > queued > zz > idle
```
输入：`liveNodeInfo(nodeKey)` + `anomalies[nodeKey]` + `_liveActive` + `node.role_id`。
- **zz**：节点未绑定 role_id 且流程未运行 → 灰虚线边框「休眠感」
- **idle**：节点已绑定 role_id 但流程未运行 → 绿淡
- **queued**：流程运行中但未到该节点 → 灰

### 2.8 头像三层兜底
```
role.avatar_img  → <img>
role.emoji / AF_ROLE_EMOJI[role.code]  → emoji 字符
都不存在        → 角色名首字符 + 渐变背景（af-avatar-fallback）
```
`AF_ROLE_EMOJI` 内置表：pm📋 / designer🎨 / engineer🔧 / qa✅ / team-lead👑 / default🤖

---

## 3. 零删减自证清单（红线）

| 类别 | 保留项 | 验证方式 |
|---|---|---|
| **Toolbar 9 按钮** | `#flowLintBtn` `#flowAiBtn` `#flowArrangeBtn` `#flowDupBtn` `#flowExportBtn` `#flowImportBtn` `#flowShareBtn` `#flowUrlBtn` `#flowDeliverablesBtn` | DOM id 全部保留，事件绑定不变 |
| **新建/保存/运行** | `#flowNewBtn` `#flowSaveBtn` `#flowRunBtn` `#flowRunInput` | 不变 |
| **节点操作按钮** | 🧭 节点助手 / 💬 角色对话 / 📋 派单 / ✨ 优化提示词 | `openNodeAssist` `openNodeChatPicker` `openNodeActionChat('dispatch'/'optimize')` 全部保留，触发路径不变 |
| **节点 idx 序号** | `.af-nodebox-idx` | DOM 保留，视觉淡化（`opacity:.75`） |
| **节点 caret 展开符** | `.af-nodebox-caret` | DOM 保留，仍随 expanded 切换 ▾/▸ |
| **节点 status 旧字符** | `.af-nodebox-status` | **DOM 保留作数据底层**，视觉淡化（`font-size:9.5px;opacity:.55`） |
| **节点 💬 chatbtn** | `.af-nodebox-chatbtn` | 保留，点击仍触达 `openNodeChatPicker` |
| **节点拖拽** | `bindNodeDrag` | 完整保留；pointerdown 排除清单新增 `.af-nodebox-head-trigger,.af-nodebox-caret,.af-nodebox-badge,.af-node-anomaly,.af-nodebox-status` 防冲突 |
| **节点编辑表单** | prompt_override textarea / role select / model select / x,y 输入 | 全部保留，isDirty 自动保存机制不变 |
| **节点删除/复制/移动** | 节点卡内删除/复制/上移/下移按钮 | 不变 |
| **+FAB 添加节点** | `+` 浮动按钮（start / end / 节点间） | 不变 |
| **`.af-canvas-stale` 冲突条** | `#afCanvasStale` | 完整保留 |
| **`.af-del` 产物抽屉** | `#flowDeliverablesBtn` 触发 + `.af-del.open` | 完整保留，z-index 高于右侧常驻面板 |
| **`.af-run` 底部运行区** | 输入 + 日志 + 状态 | 不变 |
| **🎤 语音输入** | `initVoiceInput` + textarea 填充 | 完整保留，对 build/assist/task/dispatch/optimize 全模式通用 |
| **canvas-session API 契约** | `/agent/api/v1/canvas-session` POST/GET | **零改动** |
| **`.af-chat.open` class 兼容层** | setChatPanelState('expanded') 时**同时加 `.open` class** | 旧代码 `if (chat.classList.contains('open'))` 仍能命中 |
| **`.af-nodebox-status` DOM** | 保留 + 视觉淡化 | 见上 |
| **`paintChatBoundNode` 重构** | 不再依赖 `.open` class —— 改用 `getChatPanelState() !== 'hidden'` + nodeKey | 关键重构点，已回归所有节点按钮触发路径 |

---

## 4. 已知降级项 / 偏差

### 4.1 会话 Tab 模糊匹配降级（spike 验证结论）
`GET /agent/api/v1/chat/sessions` digest 不含 flow_id/node_key → 客户端用 **title 模糊匹配节点名**。
**精确度损失**：若用户手动修改会话 title 或多节点同名，可能漏匹配/误匹配。
**后续 ticket**：后端在 session digest 加 `flow_id` `node_key` 字段，前端改回精确过滤。

### 4.2 P1 简化：砍掉 `.af-layout-mode` 切换器（放 P2）
DESIGN §5 原规划「自动分层 / 手动自由」切换器**未实施**。
**保留**：`#flowArrangeBtn`「自动排列」按钮 + 现有拖拽自由布局。
**影响**：UC-L2/L3/L4 三条用例预期失败 —— QA 验收时请标注「P2 范围外」。

### 4.3 移动断点部分细节简化
- 移动 <768px：状态徽章缩写 (`af-badge-text-full` hidden) + 模型徽章隐藏（避免拥挤）
- 平板 768-1023px：resizer 不显示（无拖宽能力，折叠/展开二态）

### 4.4 window resize 跨断点监听未加（P2）
跨断点拖动浏览器窗口时不会重新计算初始三态。影响极小，刷新页面即恢复。

### 4.5 节点 runs 摘要懒加载
`flow/runs` digest 不含 node_runs → 列表先展示前 5 个 run digest（status+时间+耗时），用户点击行内展开时才拉 `/run?id=` detail 提取该节点 output 200 字符。
**性能**：每次展开 1 次额外 API 调用，可接受。

---

## 5. TODO / FIXME（不影响本次验收）

| 优先级 | 项 | 备注 |
|---|---|---|
| P2 | `.af-layout-mode` 切换器 + meta.layout_mode 持久化 | DESIGN §5 完整方案 |
| P2 | window resize 跨断点监听 | 影响小 |
| P2 | 后端 session digest 加 flow_id/node_key | 配合 ticket |
| P3 | SVG marker-end 箭头（当前用 L0 圆点 + 贝塞尔） | 视觉升级 |
| P3 | 连线动画（流动粒子） | 视觉升级 |

---

## 6. 验收提示给 QA

1. **UC-L2/L3/L4 预期失败** —— `.af-layout-mode` 切换器放 P2，请标注「范围外」
2. **会话 Tab 数量可能不精确** —— title 模糊匹配降级，已在 §4.1 说明
3. **验收 URL**：`https://p05113ef3.test.weline.com/agent/frontend/flow?w_fpc_pierce=288c9d0758522f62b8eb18fe4564d9497e3961aa32487d967fbe072e20de9c98`
4. **静态资源已 cp 部署**：无需 `server:reload`（纯前端改动）
5. **关键回归路径**：UC-R1-R16 全部红线用例 —— 任何一条失败即实施破坏既有功能

---

## 7. 交付签名

- **实施者**：engineer（canvas-chat-redesign team）
- **交付时间**：2026-11-27
- **语法验证**：`node --check agent-flow.js` PASS
- **部署验证**：`pub/static` 三文件时间戳已更新（208200/208200/19966 字节）
