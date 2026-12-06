# 流程画布页 · 可视化工作台全面升级 — 验收用例表

> 需求：把流程画布升级为「机器人编队 + 依赖流向 + 右侧常驻聊天 + 节点观察抽屉」的可视化工作台；
> 覆盖节点卡视觉/流向分层/聊天面板/观察抽屉四大支柱 + 全部旧功能零删减回归。
> 范围：仅前端视图层；后端 `/agent/api/v1/canvas-session` 契约不变。

## 环境

- URL: `https://p05113ef3.test.weline.com/agent/frontend/flow?w_fpc_pierce=288c9d0758522f62b8eb18fe4564d9497e3961aa32487d967fbe072e20de9c98`
- 测试流程：准备至少 1 个已保存的 3+ 节点流程（建议含「数据清洗」「编辑」「发布」类标签），其中至少 1 节点绑定有 emoji 角色
- 角色：流程生成助手 / 任意节点角色
- 模型：GLM-5.3-Flash（或 `__auto__`）
- 视口：1280×800（桌面主验） / 1024×768（平板） / 375×800（移动）

---

## A. 布局与默认状态（右侧常驻聊天面板）

| ID | 场景 | 步骤 | 期望 |
|---|---|---|---|
| UC-A1 | 桌面端默认展开 | 1280×800 视口下打开 `/agent/frontend/flow`（无 flow_id query） | `.af-chat` 元素 visible；`getBoundingClientRect().width` ∈ [360, 400]（默认 380±20 容差）；面板为 flex 子项**不**为 fixed（不存在 `transform: translateX(102%)` 计算样式）；`.af-main` 宽度 = 视口宽 - 250(侧栏) - 面板宽 |
| UC-A2 | 折叠窄条（≥1024 桌面段通用） | 1280×800 视口点 `.af-chat-close` 按钮 | 面板宽度变为 ≤48px（含 32px 窄条 + 内边距）；右缘仍有可见的展开按钮；`.af-main` 自动撑满释放的宽度 |
| UC-A3 | 折叠态重新展开 | UC-A2 后点击窄条 | 面板恢复至折叠前宽度（默认 380 或用户拖拽值；1024-1279 段默认 340）；消息历史保留不丢失 |
| UC-A4 | 分割条拖拽（≥1280 桌面段） | 1280×800 视口拖拽 `.af-chat-resizer` 从 380px 向左拖到 500px | 拖动过程中面板宽度实时跟随；松开后 `localStorage.afChatW === '500'`；刷新页面后宽度仍为 500 |
| UC-A5 | 拖拽下限（≥1280 桌面段） | 1280×800 视口拖拽 resizer 试图 < 320px | 面板宽度钳制在 320px 不再缩小 |
| UC-A6 | 拖拽上限（≥1280 桌面段） | 1280×800 视口拖拽 resizer 试图 > 560px | 面板宽度钳制在 560px 不再放大（**注意：1024-1279 段上限是 480，桌面段才是 560**；1024 段的 clamp 验证见 UC-A8） |
| UC-A7 | 1024 桌面默认展开 | 1024×768 视口首次打开画布页 | 面板默认 expanded，flex 占位 340px（与主区并排，**不**为 fixed 抽屉，**不**默认折叠）；resizer 可见可拖；主区宽度被挤压但合法（toolbar 自然换行） |
| UC-A8 | 1024 拖拽调宽（320-480 clamp） | 1024×768 视口拖动 `.af-chat-resizer` 试图拖至 300px / 500px | `localStorage.afChatW` 实时更新；实际宽度 clamp 在 **320-480** 范围（下限 320，上限 480，**不**是桌面段的 560）；松开后面板宽度保持在 clamp 后的值 |

## B. mode Tab 与切换

| ID | 场景 | 步骤 | 期望 |
|---|---|---|---|
| UC-B1 | mode Tab 渲染 | 桌面端打开画布页 | 面板头部可见 3 个 Tab：生成 / 节点助手 / 对话；dispatch/optimize 不出现在 Tab 行 |
| UC-B2 | 默认 mode=build | 画布空态（无节点） | 生成 Tab 高亮；输入框 placeholder 含「描述你想要的流程」；assistant 区域可见 build 问候文案 |
| UC-B3 | 节点触发 assist | 打开 3 节点流程 → 点第 2 节点卡「🧭 节点助手」按钮 | 面板切到「节点助手」Tab 高亮；`.af-chat-mode` pill 显示「节点助手」+ 节点名；该节点卡片出现 `is-chatbound` class（高亮边框） |
| UC-B4 | 节点触发 task | 点节点卡「💬 角色对话」→ 选一个智能体 | 面板切到「对话」Tab；`af-chat-mode` pill 显示「角色对话：节点名」；该节点高亮 |
| UC-B5 | 手动切回 build | UC-B3 后手点「生成」Tab | 生成 Tab 高亮；placeholder 变为 build 文案；节点 is-chatbound 高亮被清除 |
| UC-B6 | assist 无节点提示 | 手点「节点助手」Tab 但画布无选中节点 | 输入框被禁用或 placeholder 提示「请先点击画布上的节点」；发送按钮禁用 |
| UC-B7 | dispatch 不进 Tab | 点节点卡「📋 派单」 | Tab 行高亮保留在原 mode；面板顶部出现一次性 alert 条「当前为派单模式（一次性）」；发送后 alert 条消失，回到原 mode |
| UC-B8 | optimize 不进 Tab | 点节点卡「✨ 优化提示词」→ 留空发送 | 同 UC-B7；优化结果回填节点 textarea（节点卡内 prompt_override 输入框可见新文本） |

## C. 会话行为

| ID | 场景 | 步骤 | 期望 |
|---|---|---|---|
| UC-C1 | build 发消息 | 在生成 Tab 输入「3 节点公众号流程：采集→写作→发布」点发送 | 用户气泡出现；assistant 流式回复；`flow.canvas` 工具调用后画布上 1-2 分钟内出现 3 个节点 |
| UC-C2 | assist 限定范围 | 切到节点2 assist → 输入「把 prompt 改简洁，下游加一道校对」 | assistant 仅修改节点2 与下游；上游节点1 不变 |
| UC-C3 | 跨节点切换重建会话 | 在节点2 assist 会话后点节点3 「🧭」 | 面板切换到节点3 上下文；is-chatbound 高亮移到节点3；消息列表显示新会话（不复用节点2内容） |
| UC-C4 | 折叠保留 sessionId | UC-C1 后折叠面板再展开 | 会话历史保留；不重新创建 sessionId |
| UC-C5 | dispatch 派单 | 节点绑定角色后点「📋 派单」→ 输入需求 → 发送 | 消息区出现「任务已下达」类回执；底部 `.af-log` 出现【节点派单】日志 |
| UC-C6 | optimize 回填 | 点「✨ 优化提示词」→ 留空发送 | assistant 回显优化后 prompt；节点卡 textarea 同步更新；isDirty=true（等待自动保存） |
| UC-C7 | 模型选择 | 切到 build Tab → 改 `afChatModel` 为非 auto 模型 → 发送 | 该回合使用所选模型；procline `◆` 行显示对应 model_code |

## D. 边界与异常

| ID | 场景 | 步骤 | 期望 |
|---|---|---|---|
| UC-D1 | 画布空态 assist/task Tab 禁用 | 全新流程（无节点） | 节点助手/对话两个 Tab 禁用（置灰 + tooltip）；点击不切换 |
| UC-D2 | 未保存流程 assist | 拖动一个新节点但尚未保存 → 立即点「🧭」 | 触发 `requireSavedFlow`；自动保存成功后正常打开；失败则 alert 提示 |
| UC-D3 | 助手改画布冲突 | assist 会话中助手修改画布 → 用户同时本地改某节点 | 出现 `.af-canvas-stale` 提示条；点击后画布刷新到服务端版本 |
| UC-D4 | 产物抽屉共存 | 面板展开时点击 toolbar「产物管理」 | `.af-del` fixed 抽屉覆盖在面板上方；面板宽度不被压缩；关闭产物抽屉后面板保持原状 |
| UC-D5 | 节点拖拽越界 | 折叠面板状态 vs 展开状态下拖节点到右缘 | 展开时节点 x 上限受主区可视宽度约束；折叠时释放 380px 空间节点可更靠右 |

## E. 响应式断点

| ID | 场景 | 步骤 | 期望 |
|---|---|---|---|
| UC-E1 | 移动 375 默认隐藏 | 375×800 视口打开画布页 | `.af-chat` 完全不可见（display:none 或 visibility:hidden）；toolbar 出现「💬 助手」按钮 |
| UC-E2 | 移动 375 召出 | 点 toolbar「💬」按钮 | 面板 fixed 全屏覆盖；关闭按钮（×）语义为「关闭抽屉」 |
| UC-E3 | 移动节点触发 | 375 视口点节点卡「🧭」 | 自动召出全屏面板 + 切到对应 mode |
| UC-E4 | 平板 768 折叠条 | 768×1024 视口 | 默认折叠 32px 窄条；展开为 fixed 抽屉 320px |
| UC-E5 | 1280+ 并排 | 1280×800 视口 | 面板与主区并排（非覆盖）；面板宽 380px；可拖范围 320-560；主区 toolbar flex-wrap 自然换行不溢出 |
| UC-E6 | 断点跳变边界（**附加验证**） | 分别用 1023×768 / 1024×768 / 1279×800 / 1280×800 四组视口依次打开画布页 | 1023：面板默认折叠 32px（平板段）；1024：面板 flex 340px 并排（桌面段起）；1279：可拖上限 480；1280：可拖上限 560。宽度跳变干净无中间态 |

## F. 兼容与回归

| ID | 场景 | 步骤 | 期望 |
|---|---|---|---|
| UC-F1 | 跳转 chat 工作台 | 面板展开 → 点「↗」按钮 | 跳转 `/agent/frontend/chat?session=<id>`；返回画布后会话仍在 |
| UC-F2 | 旧链接 deep link | 打开 `/agent/frontend/flow?flow_id=<id>` | 流程自动展开；面板默认展开 + mode=build；不自动创建会话 |
| UC-F3 | 分享链接落地 | 打开 `?share=<token>` | 流程安装并打开；面板行为同 UC-F2 |
| UC-F4 | 语音输入 | 面板内点「🎤」 → 说话 → 停止 | textarea 填充识别文本；派单/优化模式同样可用 |

## N. 节点卡视觉升级（支柱 1）

| ID | 场景 | 步骤 | 期望 |
|---|---|---|---|
| UC-N1 | 卡头部 3 元素存在 | 任一节点卡 | 卡头部存在：`.af-nodebox-avatar` + `.af-nodebox-model` + `.af-nodebox-badge` 三个元素 |
| UC-N2 | 头像渲染 | 节点绑定有 emoji 角色 | `.af-nodebox-avatar` 内含 emoji 字符或 img；尺寸 ≥32×32px |
| UC-N3 | 头像 fallback | 节点角色无 emoji 无 avatar | `.af-nodebox-avatar` 显示角色名首字符 + 渐变背景 |
| UC-N4 | 模型徽章 | 节点绑定了 model_code | `.af-nodebox-model` 文案含模型 code；样式为小 pill |
| UC-N5 | 副标题 | 节点卡 | 标题下方存在 `.af-nodebox-subtitle`，含角色名 |
| UC-N6 | 序号保留 | 节点卡 | 原 `.af-nodebox-idx` 序号仍在（视觉可淡化但不删除） |
| UC-N7 | 状态徽章 · 执行中 | 触发流程运行 → 节点进入 running | 该节点 `.af-nodebox-badge` 文案为「执行中」；颜色为橙色系；带脉冲动画 |
| UC-N8 | 状态徽章 · 完成 | 节点运行完成 | 徽章文案为「完成」；颜色为绿色系 |
| UC-N9 | 状态徽章 · 失败 | 节点运行失败 | 徽章文案为「失败」；颜色为红色系 |
| UC-N10 | 状态徽章 · 阻塞 | 节点文件锁异常（`anomalies[node_key]` 非空） | 徽章文案为「阻塞」；颜色为黄色系；可带 ⚠ 标记 |
| UC-N11 | 状态徽章 · 排队 | 流程运行中但未到该节点 | 徽章文案为「排队」；颜色为灰色系 |
| UC-N12 | 状态徽章 · zZ | 节点未绑定角色且流程未运行 | 徽章文案为「zZ」；颜色为灰色系（视觉休眠感） |
| UC-N13 | 状态徽章 · 空闲 | 默认态（节点已绑定角色但未运行） | 徽章文案为「空闲」；颜色为绿色淡 |
| UC-N14 | 卡身保留 | 节点卡 expanded | 卡身仍含 preview / 表单 / 操作行 / AI 操作行；布局不被新头部破坏 |

## L. 流向与分层升级（支柱 2）

| ID | 场景 | 步骤 | 期望 |
|---|---|---|---|
| UC-L1 | 自动排列分层 | 准备 4 节点流程 → 点「自动排列」 | 节点 x 坐标单调递增：x(节点1) < x(节点2) < x(节点3) < x(节点4)；所有节点 y 坐标相同或差值 ≤40px |
| UC-L2 | 布局模式切换器 | toolbar 内 | 存在 `.af-layout-mode` 切换器，含「自动分层」「手动自由」二态 |
| UC-L3 | 拖拽切手动 | 布局模式为自动 → 拖动任一节点 | 切换器自动跳到「手动自由」；流程 meta 持久化 layout_mode=manual |
| UC-L4 | 点自动排列回 auto | 手动模式 → 点「自动排列」 | 节点重新按分层排布；切换器跳到「自动分层」；meta.layout_mode=auto |
| UC-L5 | 连线箭头 | 任意两节点连线 | SVG 中存在 marker-end 箭头（或 path 末端手绘箭头三角） |
| UC-L6 | 连线贝塞尔 | 任意两节点连线 | 连线路径 `d` 属性含 `C`（三次贝塞尔）或 `Q`（二次贝塞尔）控制点 |
| UC-L7 | 执行中连线颜色 | 流程运行中 → 节点 N 完成，节点 N+1 执行中 | 节点 N → N+1 之间连线颜色为橙黄色（`#d9b25f` 或类似暖色） |
| UC-L8 | 已完成连线颜色 | 节点 N 与 N+1 均完成 | 连线颜色为绿色系 |
| UC-L9 | 失败连线颜色 | 节点 N 失败 | 节点 N-1 → N 连线颜色为红色系 |
| UC-L10 | 起点终点标识 | 自动分层布局下 | L0（第一个节点）左侧或卡上有 `▶` 起点标记；末尾节点有 `■` 终点标记 |
| UC-L11 | 连线颜色静态 | 流程未运行 | 连线颜色为默认 `#3a3733` 或类似暗灰 |

## O. 节点观察抽屉（支柱 4）

| ID | 场景 | 步骤 | 期望 |
|---|---|---|---|
| UC-O1 | 单击空白处开抽屉 | 单击节点卡空白区域（不点按钮/输入框） | `.af-node-inspect` 抽屉从右滑出；宽 420px 左右；z-index 高于右侧常驻面板 |
| UC-O2 | 抽屉 3 Tab | 抽屉内 | 存在 3 个 Tab：「会话(N)」「产物(N)」「运行(N)」；N 为对应数量 |
| UC-O3 | 会话 Tab 内容 | 切到「会话」Tab | 列表显示该节点最近的 session 项（标题+时间）；点击跳转 `/agent/frontend/chat?session=` |
| UC-O4 | 产物 Tab 内容 | 切到「产物」Tab | 列表显示该节点最近 deliverable（标题+类型+时间） |
| UC-O5 | 运行 Tab 内容 | 切到「运行」Tab | 列表显示该节点最近运行（status+时间+耗时）；含输出摘要前 200 字符 |
| UC-O6 | 双击不触发抽屉 | 双击节点卡 | 节点 expanded 状态切换（原行为）；抽屉**不**滑出 |
| UC-O7 | 点按钮不触发抽屉 | 点节点卡「🧭」按钮 | 触发 assist mode afChat；抽屉**不**滑出 |
| UC-O8 | 点空白画布关抽屉 | 抽屉展开 → 点画布空白 | 抽屉滑出关闭 |
| UC-O9 | ESC 关抽屉 | 抽屉展开 → 按 ESC | 抽屉滑出关闭 |
| UC-O10 | 抽屉底部快捷操作 | 抽屉展开 | 底部存在「💬 与该节点角色对话」「🧭 节点助手」两按钮；点击触发对应 mode |
| UC-O11 | 抽屉与产物抽屉共存 | 抽屉展开时再点 toolbar「产物管理」 | `.af-del` 也打开；后开者覆盖先来者；关闭互不影响 |
| UC-O12 | 抽屉与右侧面板共存 | 抽屉展开时右侧面板仍展开 | 抽屉覆盖在右侧面板上方；面板宽度不被压缩 |

## R. 旧功能零删减回归（**红线**，全 PASS 才算不破坏）

> 每条都对应 PRD §2.4 保留原则；任何一条失败 = 实施破坏了既有功能。

| ID | 场景 | 步骤 | 期望 |
|---|---|---|---|
| UC-R1 | toolbar 全部按钮存在 | 1280px 视口打开画布详情 | DOM 中存在且 visible：`#flowLintBtn` `#flowAiBtn` `#flowArrangeBtn` `#flowDupBtn` `#flowExportBtn` `#flowImportBtn` `#flowShareBtn` `#flowUrlBtn` `#flowDeliverablesBtn` |
| UC-R2 | 「AI 生成」按钮旧路径 | 点 `#flowAiBtn` | 触发 build mode 会话；面板/抽屉打开到 build |
| UC-R3 | 节点卡「🧭 节点助手」按钮存在且可点 | 任一节点卡 hover/展开 | 节点卡内存在文本含「节点助手」的按钮；点击触发 assist mode |
| UC-R4 | 节点卡「💬 角色对话」按钮存在且可点 | 同上 | 存在文本含「角色对话」的按钮；点击触发 task mode（或弹智能体 picker） |
| UC-R5 | 节点卡「📋 派单」按钮存在且可点 | 同上 | 存在文本含「派单」的按钮；点击触发 dispatch 一次性 mode |
| UC-R6 | 节点卡「✨ 优化提示词」按钮存在且可点 | 同上 | 存在文本含「优化提示词」的按钮；点击触发 optimize 一次性 mode |
| UC-R7 | 节点拖拽 | 鼠标按下节点卡并拖动 50px | 节点卡 x/y 更新；松开后自动落库；连线跟随 |
| UC-R8 | 节点双击展开/收起 | 双击节点卡 | 节点卡在 expanded/collapsed 两态间切换 |
| UC-R9 | 节点编辑表单 | 节点卡展开后修改 prompt_override textarea | 触发自动保存；刷新页面后值仍存在 |
| UC-R10 | 节点删除按钮 | 节点卡展开后点删除 | 节点从画布消失；自动保存 |
| UC-R11 | 「＋」添加节点 FAB | 点任意 `+` FAB | 在该位置出现新节点 |
| UC-R12 | `.af-canvas-stale` 冲突条 | 服务端推进版本（模拟） → 用户本地有未保存修改 | `#afCanvasStale` 加 `show` class；点击刷新画布 |
| UC-R13 | `.af-del` 产物抽屉 | 点 `#flowDeliverablesBtn` | `.af-del` 加 `open` class，从右滑出 |
| UC-R14 | 底部运行输入 + 日志 | 输入文本 → 点 `#flowRunBtn` | 触发运行；`.af-log` 显示日志 |
| UC-R15 | 侧栏汉堡菜单（≤900px） | 800×600 视口 | `#afMenuBtn` visible；点击召出侧栏 |
| UC-R16 | 体检/排列/复制/导出/导入/分享/链接安装按钮可点 | 依次点击 | 不抛 JS 错；按各按钮既有逻辑响应 |

---

## 验收方式

- ego-browser 实际驱动 Chrome；
- 每个用例截图存 `app/code/Weline/Agent/doc/evidence/canvas-chat-redesign/UC-{X}{N}-{desc}.png`；
- 文本/几何断言用 `page.evaluate(() => document.querySelector('<sel>').getBoundingClientRect())` 形式；
- mode pill 断言用 `document.querySelector('.af-chat-mode').textContent` 包含关键词；
- 状态徽章断言用 `document.querySelector('.af-nodebox[data-key="<key>"] .af-nodebox-badge').textContent` 包含关键词；
- 连线颜色断言用 `document.querySelector('.af-edges path').getAttribute('stroke')` 或 computed style；
- 验收报告写 `evidence/canvas-chat-redesign/REPORT.md`；
- 全 PASS 才算实施完成。

## 用例统计

- A 布局：8
- B mode：8
- C 会话：7
- D 边界：5
- E 响应式：6（含 UC-E6 断点跳变边界附加验证）
- F 兼容：4
- N 节点卡视觉：14
- L 流向分层：11
- O 节点观察抽屉：12
- R 旧功能回归（红线）：16

**总计 91 条**

---

## 修订记录

### v2.1 · 2026-11-27 · 断点矩阵对齐 DESIGN §8

QA 第一轮验收发现 UC-A7/A8 把 1024 误判为「平板段（默认折叠 + fixed 抽屉）」。team-lead 仲裁：**DESIGN §8 正确**——1024-1279 属桌面段（flex 340px 并排 + 可拖 320-480），ACCEPTANCE 需修订。

| 用例 | 修订前 | 修订后 |
|---|---|---|
| UC-A7 | 「1024 断点默认折叠」（错） | 「1024 桌面默认展开」——flex 340px 并排 + resizer 可拖 + 主区被挤压合法 |
| UC-A8 | 「1024 展开为抽屉」（错） | 「1024 拖拽调宽（320-480 clamp）」——验证 1024 段 clamp 上限是 480 而非桌面段的 560 |
| UC-A1 | 默认宽度容差模糊 | 明确为 [360, 400]（380±20）；强调「flex 子项而非 fixed」 |
| UC-A2/A3 | 未限定断点段 | 明确「≥1024 桌面段通用」；A3 补「1024-1279 段默认 340」 |
| UC-A4/A5/A6 | 未限定断点段 | 全部明确「≥1280 桌面段」；A6 加注「1024 段上限 480 ≠ 桌面段 560」 |
| UC-E5 | 表述粗 | 补「面板宽 380px；可拖范围 320-560」 |
| UC-E6 | —（新增） | 附加验证：1023/1024/1279/1280 四组跳变边界干净无中间态 |

其他用例经审计无断点错误：UC-E1/E2/E3 移动段正确，UC-E4 平板段正确，UC-B/C/D/F/N/L/O/R 各段均不涉及断点矩阵判断。

## 风险与备选

- 工程量估算：CSS 改写 ~250 行；节点卡头部重构 ~120 行 JS；分层算法 ~80 行 JS；连线升级 ~100 行 JS；面板/resizer ~200 行 JS；观察抽屉 ~250 行 JS；
- 旧 `transform: translateX(102%)` 路径在移动/平板仍需保留——按断点切换 layout 模式；
- `paintChatBoundNode` 不再依赖 `.open` class 是关键重构点，需回归所有节点按钮触发路径；
- 单击 vs 双击冲突：建议用 250ms 单击延迟，或限定单击触发区域为卡头空白区；
- 失败兜底：若 resizer 拖拽实现复杂度过高，首版可固定 380px，仅保留折叠/展开；
- 失败兜底：若 node_key 过滤后端不支持，前端拉全部客户端过滤——必须在验收报告标注性能基线。
