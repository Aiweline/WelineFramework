# 流程画布页 · 可视化工作台全面升级 PRD

| 字段 | 值 |
|---|---|
| 版本 | v2.0（**重写**：v1.x 误读为「监听团队面板」，v2.0 纠正为「升级画布本身」） |
| 日期 | 2026-11-27 |
| 作者 | pm |
| 状态 | 待评审 |
| 影响范围 | `app/code/Weline/Agent/view/templates/frontend/flow/index.phtml` + `app/code/Weline/Agent/view/statics/js/agent-flow.js` + CSS |
| 验收标准 | 见同目录 `ACCEPTANCE.md` |
| 红线 | **零删减**——见 §2.4 保留原则 |

---

## 1. 用户原始需求（两段拼合）

> **第一段**：「AI创建流程，直接以后改成进入画布，右侧直接展示智能体的会话，然后用户可以随时跟画布助手智能体直接聊天工作，调整节点之类的。同时也可以点开某个节点进行点击会话单独修改节点或者下属。」
>
> **第二段（澄清）**：「我是说我们的智能体画布要改成这个样子（编队视图+任务依赖流向图样式），不是让你监听别人的团队。」+「新建节点之类的那些功能还在，也能右侧助手聊天来改，也就是旧的功能都还在」。

**正确理解**：把流程画布本身升级为一张**有角色头像/状态徽章/依赖流向/可点击观察**的可视化工作台，右侧常驻聊天面板让画布助手默认在场；节点可点击单独会话调整。**不是**新增团队监控面板、**不是**监听真实 TeamFlow。

## 2. 背景与目标

### 2.1 用户场景故事

**场景 A · 新用户首次建流程**
小明打开 Weline Agent 流程编排页，希望用 AI 帮自己搭一条「公众号日报」流水线。他现在的体验是：点击工具栏深处一个不起眼的「AI 生成」按钮，右侧抽屉才弹出来。多数新用户根本不知道有这功能。**理想体验**：进入画布页，右侧就是一块始终在场的会话面板，第一句就是助手问候：「描述你想要的流程，我直接帮你在画布上搭出来」。

**场景 B · 老用户微调节点**
小红已经有一条 5 节点的流程。她发现第 3 节点的提示词太啰嗦，希望 AI 帮她改写，同时把第 4 节点的角色换成「编辑」。她**不想离开画布**，只想点一下第 3 节点，右侧直接面向这个节点说话。**理想体验**：点节点 → 右侧面板自动切到「节点助手」模式并绑定该节点，画布上该节点高亮；她说「改简洁一些，下游加一道校对」，助手只动这一支。

**场景 C · 运行中实时观察**
老王点下「▶ 运行流程」，希望**一眼看清**哪个节点正在跑、哪个已完成、哪个出错、哪个还在排队——而不是只看底部一行行文字日志。**理想体验**：节点卡片上有状态徽章：执行中(橙) / 空闲(绿) / zZ(灰) / 阻塞(黄) / 失败(红) / 完成(绿勾)；卡片左上角还有角色头像与模型徽章，整个画布像一张机器人编队图。

**场景 D · 一眼读懂流程拓扑**
老周打开别人分享的一条流程，画布节点散乱排布，看不出谁是上游谁是下游。**理想体验**：「自动排列」触发**按依赖深度分层**布局——左→右阅读，L0 起点在最左，收尾在最右，连线左→右清晰，跟那张参考截图一样。

### 2.2 业务目标

| 目标 | 衡量 |
|---|---|
| 提高 AI 助手发现率 | 「AI 生成」按钮点击量 ÷ 画布页 PV 提升 ≥ 3 倍（即便它是备用入口） |
| 降低节点调整操作步数 | 从 3 步降为 2 步 |
| 提升运行时可观察性 | 用户自述"能否一眼看出跑到哪"评分提升 |
| 不破坏画布操作 | 验收用例 R 段（红线回归）全 PASS |

### 2.3 非目标（本期不做）

- 不新增 team 页 live tab；不监听真实 TeamFlow/AgentFlow。
- 不动产物管理抽屉（`#afDeliverables`）的展示形态。
- 不动 `chat` 独立页 `/agent/frontend/chat`。
- 不做协同编辑、多人会话同步。
- 不引入 SSE/WebSocket 推送到画布面板（沿用现有 DB 轮询驱动运行直播）。
- 不做节点卡自定义颜色主题。

### 2.4 保留原则（**约束红线**，零删减）

> 用户原话：「新建节点之类的那些功能还在，也能右侧助手聊天来改，也就是旧的功能都还在」。

本次改造为**纯增量**，**任何既有功能、按钮、入口、交互一律保留**。验收用例 R 段将逐条回归。

| 既有功能 | 保留承诺 |
|---|---|
| toolbar 「AI 生成」按钮 | 保留在原位置，点击行为不变（触发 build mode 会话） |
| toolbar 「体检/自动排列/复制/导出/导入/分享/链接安装/产物管理」全部按钮 | 完全保留 |
| 节点卡上「🧭 节点助手 / 💬 角色对话 / 📋 派单 / ✨ 优化提示词」按钮 | 完全保留；点击仍触发对应 mode 的 afChat（且**面板/抽屉双态**：面板折叠时效果等同旧抽屉弹出，面板展开时切 Tab） |
| 节点卡基本操作（拖拽/连线/双击展开/编辑表单/复制/删除/上下移动） | 完全保留 |
| 画布空白处「＋」添加 FAB | 完全保留 |
| `.af-canvas-stale` 冲突提示条 | 完全保留 |
| `.af-del` 产物管理抽屉 | 完全保留（仍 fixed 抽屉形态） |
| `.af-run` 底部运行输入 + 日志 | 完全保留 |
| 分享链接 / 深链 `?flow_id=` / `?share=` 落地行为 | 完全保留 |
| 侧栏汉堡菜单（≤900px） | 完全保留 |
| 语音输入「🎤」 | 完全保留 |
| 现有 `.af-nodebox-status` 状态字符（run/done/err/pend/skip） | 保留**作为数据底层**；视觉层升级为徽章样式，但状态机不变 |

**面板 vs 抽屉是同一组件的两种状态**：
- **常驻展开**：桌面端默认状态；面板占位主区右侧。
- **手动收起**：用户点 `×` → 折叠为窄条（桌面/平板）或隐藏（移动）。
- **触发即开**：用户在任何状态下点节点按钮（旧路径），面板/抽屉都会展开到对应 mode——折叠窄条自动展开、移动隐藏自动召出。这就是"两条路径殊途同归"。

---

## 3. 现状盘点

### 3.1 现状架构

```
.af-app (flex)
├── .af-side   左栏 250px — 品牌/导航/项目树/流程列表
└── .af-main   主区 flex:1
     ├── .af-manage   流程管理列表（始终可见）
     ├── .af-detail   流程详情（点行展开）
     │    ├── toolbar
     │    ├── .af-stage   画布（节点卡片+SVG 连线，自由拖拽布局）
     │    └── .af-run     运行输入 + 日志
     └── （fixed）.af-chat    会话抽屉 400px · 默认隐藏 · transform: translateX(102%)
     └── （fixed）.af-del     产物抽屉 460px · 默认隐藏
```

**关键 CSS**（`index.phtml` line 517-525）：
```css
.af-chat {
    position: fixed; top:0; right:0; bottom:0; width:400px; max-width:94vw;
    z-index: 80;
    transform: translateX(102%);   /* ← 默认隐藏 */
    transition: transform .22s ease;
}
```

**节点卡现状**（`.af-nodebox`，216px 宽，自由拖拽 absolute 定位）：
- 头部：序号方块（`.af-nodebox-idx`，1/2/3 数字）+ 标题 + 状态字符（run/done/err/pend/skip）+ caret
- 中部：`preview` 提示词预览两行 + 表单域（角色/prompt/模型/…）
- 底部：上下移动 + 删除 + AI 操作行（🧭/💬/📋/✨）
- 状态视觉：仅有文字 `af-nodebox-status.run/done/err/pend/skip` + 运行时 `is-live-running` 橙色边框脉冲
- **无头像、无模型徽章、状态字符非徽章化、无机器人视觉**

**连线现状**（`.af-edges` SVG）：
- 自由坐标系，节点 x/y 用户拖拽决定
- 连线单向：节点 N → 节点 N+1（串行拓扑）
- 已有「自动排列」按钮 `autoLayout()`，但仅为简单横排/纵排——**未按依赖深度分层**

### 3.2 已有 4+1 种 mode

| mode | 标签 | 触发入口 | 是否建会话 | 作用范围 |
|---|---|---|---|---|
| `build` | 生成 | toolbar「AI 生成」 | ✓ 服务端 session | 整个流程 |
| `assist` | 节点助手 | 节点卡「🧭 节点助手」 | ✓ 服务端 session | 本节点+下游 |
| `task` | 角色对话 | 节点卡「💬 角色对话」 | ✓ 服务端 session | 单节点角色 |
| `dispatch` | 派单 | 节点卡「📋 派单」 | ✗ 一次性动作 | 单节点 |
| `optimize` | 优化提示词 | 节点卡「✨ 优化提示词」 | ✗ 一次性动作 | 单节点 |

### 3.3 保留 / 修改 / 升级

| 项目 | 处置 | 说明 |
|---|---|---|
| `.af-chat` DOM 结构（head/msgs/hint/modelbar/input） | **保留** | 内部布局基本够用 |
| `openCanvasChat` / `openNodeActionChat` / mode 数据流 | **保留** | 后端契约不变 |
| `.af-chat` fixed/transform 隐藏态 | **修改** | 改为默认 flex 布局占位；隐藏时 width:0 |
| `.af-chat-close` 按钮 | **改造语义** | 从「关闭抽屉」改为「折叠面板」 |
| 节点卡头部布局 | **升级** | 序号方块 → 角色头像（机器人/emoji）；新增模型徽章、状态徽章 |
| 节点卡状态字符 | **升级** | 保留底层数据；视觉改为彩色徽章 pill |
| `.af-edges` 连线 | **升级** | 左→右流向箭头；起止节点 with 圆点+箭头 |
| `autoLayout()` | **升级** | 按依赖深度分层布局（左→右；串行拓扑天然是链式） |
| 节点点击行为 | **新增** | 单击节点卡空白处 → 右侧滑出该节点的会话/产出观察抽屉 |
| toolbar「AI 生成」按钮 | **保留但降权** | 仍是显式入口；画布空态则面板已自带问候，无需点击 |
| 节点卡「🧭/💬/📋/✨」按钮 | **保留** | 是 mode 切换的重要触发器 |
| `.af-del` 产物抽屉 | **不动** | 仍为 fixed 抽屉；与右栏共存时 z-index 高于面板 |
| 移动端 ≤900px 行为 | **修改** | 面板仍是 fixed 全屏抽屉（不并排），但默认隐藏需手动召出 |

---

## 4. 核心交互设计 · 四大支柱

本次改造由 4 个支柱组成，**缺一不可**：

```
支柱 1：节点卡视觉升级 → 机器人编队感
支柱 2：流向与分层升级 → 左→右依赖拓扑一眼看清
支柱 3：右侧常驻聊天面板 → 助手默认在场（原用户第一段需求）
支柱 4：节点观察抽屉 → 点节点开店看会话/产出（原用户第二段需求）
```

### 4.1 支柱 1 · 节点卡视觉升级

**目标**：让每个节点看起来像「一个机器人在执行任务」，参考用户提供的截图风格。

#### 4.1.1 卡头部新结构

```
┌─────────────────────────────────────┐
│ [头像] 节点标题          [状态徽章] │
│  40px  加粗              彩色 pill │
│        模型徽章 · 角色名            │
│        小 pill                      │
└─────────────────────────────────────┘
```

| 元素 | 数据 | 渲染规则 |
|---|---|---|
| 头像 `.af-nodebox-avatar` | role.avatar 或 role.emoji；fallback 首字符 | 40×40 圆形或圆角方形；角色有 emoji 用 emoji；无则字符渐变色 |
| 标题 `.af-nodebox-title` | node.label / role.name | 加粗 13px，1 行截断 |
| 副标题 `.af-nodebox-subtitle` | role.name + model_code | 11px 灰色，1 行截断 |
| 模型徽章 `.af-nodebox-model` | node.model_code \|\| role.default_model | 小 pill（10px mono），深灰边框 |
| 状态徽章 `.af-nodebox-badge` | 派生自 node.status + liveNodeInfo | 见 §4.1.2 |
| caret / chatbtn / 序号 | 保留 | caret 仍在右上；序号 `.af-nodebox-idx` 视觉淡化但保留（不删） |

#### 4.1.2 状态徽章（**关键**）

新增 `.af-nodebox-badge` 元素，彩色 pill 形状，置于卡右上角。状态派生规则：

```
派生输入：
  - node.status (服务端 graph 节点级状态，多数时候为静态)
  - this.liveNodeInfo[node_key] (运行时 DB 轮询直播：status/input_summary/started_time/output/duration_ms)
  - this.anomalies[node_key]   (异常徽标)
  - this._liveActive           (是否整流在跑)

徽章状态机：
  if liveNodeInfo.status == 'running'      → 「执行中」 橙色  (af-warn)
  if liveNodeInfo.status == 'done'         → 「完成」   绿色  (af-ok)
  if liveNodeInfo.status == 'failed'       → 「失败」   红色  (af-err)
  if anomalies[node_key]                   → 「阻塞」   黄色  (af-warn 偏红) + ⚠
  if _liveActive && liveNodeInfo 为空       → 「排队」   灰色  (af-text-3)
  if !_liveActive && !node.role_id          → 「zZ」    灰色  (未配置角色休眠)
  默认                                      → 「空闲」   绿色淡 (af-ok 半透明)
```

视觉参数（建议）：
- 字体 10px 加粗；padding 2px 8px；圆角 999px
- 执行中带 1.6s 脉冲动画（沿用 `af-live-pulse` 关键帧或新写 `af-badge-pulse`）
- zZ 带睡眠呼吸动画（透明度 0.6-1.0 缓变）

#### 4.1.3 卡身保留

卡身（preview/表单/操作行/AI 操作行）**完全保留现有结构**，仅头部视觉重构。`buildNodeCard`/`buildNodeForm` 不动业务逻辑，只改头部 DOM 生成。

### 4.2 支柱 2 · 流向与分层升级

#### 4.2.1 决策：双模式布局

| 模式 | 触发 | 行为 |
|---|---|---|
| **自动分层**（新默认） | 新建流程 / 点「自动排列」/ AI 生成画布后 | 按依赖深度左→右分层布局；节点 x/y 由算法计算写入 |
| **手动自由** | 用户拖拽任意节点后 | 自动切换到手动模式；当前流程记住手动布局 |

toolbar 新增**布局模式切换器** `.af-layout-mode`：「⚡ 自动分层 | ✋ 手动自由」二态切换。当前模式持久化到流程 meta（`graph.layout_mode`，未设置默认 auto）。

#### 4.2.2 自动分层算法

由于本框架是**串行拓扑**（节点 1→2→3→…→N），分层算法很简单：

```
layer(node_i) = i      # 节点在数组中的索引即深度
x(i) = padding_left + i * (node_width + horizontal_gap)
y(i) = padding_top  (或加 staggered 偏移避免完全水平单调)

# 增强版：考虑分支（若未来支持并行）：
# layer(n) = 1 + max(layer(dependencies(n)))
```

**首版实现**：串行链 → 每个节点 i 放在 column i；所有节点同一 y（或 +/-20px 错列）。节点宽 216px，列间距 120px（连线长度），行高不限。

**视觉优化**：
- L0（第一个节点）左侧加 `▶` 起点徽标
- LN（最后一个节点）右侧加 `■` 终点徽标
- 已实现：节点卡上有序号 `.af-nodebox-idx` 自然承担「层号」语义

#### 4.2.3 连线升级

当前 `.af-edges` 已用 SVG 画线。升级点：

| 项 | 现状 | 升级 |
|---|---|---|
| 方向 | 隐式（串行连接） | 显式箭头 marker-end |
| 颜色 | 单一 `#3a3733` | 默认 `#3a3733`；执行中线段 `#d9b25f`；已完成 `#7fb98a`；失败 `#e57373` |
| 粗细 | 1px | 默认 1.5px；激活执行 2px |
| 起点/终点装饰 | 无 | 起点圆点 r=3、终点箭头 marker |
| 曲线形态 | 直线 | 贝塞尔曲线（水平控制点 30% 长度） |

#### 4.2.4 手动模式保留

- 用户拖动节点 → 自动切换到 `layout_mode=manual`（不再自动排列）
- 用户点「自动排列」→ 强制按分层算法重排 + 切回 `layout_mode=auto`
- 模式状态显示在 toolbar `.af-layout-mode` 切换器

### 4.3 支柱 3 · 右侧常驻聊天面板

（**即原 v1.0 PRD 的全部内容，此处保留核心决策**，详细规则见 §5）

| 决策点 | 决定 |
|---|---|
| 默认展开 vs 抽屉 | **桌面端默认展开** |
| 面板宽度 | **默认 380px，可拖拽 320-560px** |
| mode 切换 UI | **顶部 Tab + context-aware 自动切** |
| 节点未选中默认 mode | **build** |
| 折叠态 | **右缘留 32px 窄条** |
| 模式切换是否保留会话 | **build/assist/task 同节点保留；跨节点/跨模式重建 sessionId** |

### 4.4 支柱 4 · 节点观察抽屉

**目标**：用户单击节点卡空白处（不点按钮/表单），右侧滑出一个抽屉显示该节点的：
- 最近会话列表（前 5 条 session）
- 最近产出（前 5 条 deliverable）
- 运行历史（前 5 次 run 状态）

#### 4.4.1 触发与共存规则

| 触发 | 行为 |
|---|---|
| 单击节点卡空白处（不点按钮/输入框） | 打开观察抽屉 |
| 双击节点卡 | 沿用现有 expanded 表单展开，**不触发**抽屉 |
| 点节点按钮（🧭/💬/📋/✨） | 沿用现有 afChat 触发，**不触发**观察抽屉 |
| 点击空白画布 | 关闭抽屉 |
| ESC 键 | 关闭抽屉 |

#### 4.4.2 与右侧常驻面板的关系

- 观察抽屉 `position: fixed`，z-index **高于**右侧常驻面板（覆盖其上）
- 宽度 420px
- 关闭后常驻面板保持原状
- 与 `.af-del` 产物管理抽屉**共存**：afDel 是流程级产物列表，本抽屉是节点级观察——两者 z-index 相同，后开者覆盖先来者

#### 4.4.3 抽屉内容结构

```
┌─ .af-node-inspect ────────────────┐
│ [头像] 节点3 · 数据清洗      [×] │
│ ┌─ Tabs ─────────────────────┐   │
│ │ 会话(3) | 产物(5) | 运行(2)│   │
│ └────────────────────────────┘   │
│ [列表内容]                        │
│  - 会话项：title + 时间 + 消息数 │
│  - 产物项：title + 类型 + 时间  │
│  - 运行项：status + 时间 + 耗时 │
│                                  │
│ [💬 与该节点角色对话] [🧭 节点助手]│ ← 底部快捷操作
└──────────────────────────────────┘
```

底部快捷操作直接复用现有 `openNodeTaskChat` / `openNodeAssist`，把节点观察抽屉作为入口聚合器。

#### 4.4.4 数据源（全部沿用现有 API）

| 数据 | 接口 | 备注 |
|---|---|---|
| 节点会话列表 | `GET /agent/api/v1/chat/sessions?flow_id=&node_key=` | 若该接口不支持 node_key 过滤，前端拉全部按 node_key 过滤 |
| 节点产物 | `GET /agent/api/v1/flow/deliverables?flow_id=` + node_key 过滤 | 沿用 `.af-del` 同接口 |
| 节点运行记录 | `GET /agent/api/v1/flow/runs?flow_id=` + 节点级输出提取 | 沿用 `.af-run` 同接口 |

**风险**：后端可能需补 node_key 过滤参数；若不补，前端过滤兜底（性能可接受，单流程量级 <100）。

---

## 5. 支柱 3 详细规则（右侧面板）

### 5.1 桌面端布局（≥1024px）

```
┌──────────┬──────────────────────────────────┬────────────┐
│ .af-side │ .af-main (flex:1, min-width:0)    │ .af-chat   │
│  250px   │  ├─ .af-manage / .af-detail       │  380px     │
│          │  │   toolbar/stage/run            │  (可拖拽)  │
└──────────┴──────────────────────────────────┴────────────┘
                                            ↑ 拖拽分割条 8px
```

- `.af-app` 整体 flex 行布局不变；`.af-chat` 作为 flex 子项，**不再 `position: fixed`**。
- `.af-main` 维持 `flex:1; min-width:0`，宽度自动收缩。
- `.af-chat` 占 `width: var(--af-chat-w, 380px); flex: none;`。
- 分割条 `.af-chat-resizer`：宽 8px、cursor: col-resize、悬停高亮。
- 折叠时 `.af-chat` 宽度变 32px，只显示一条「⇤」展开按钮竖条。

### 5.2 面板内信息架构

```
┌─────────────────────────────────────┐
│ [⇤] 画布助手 · 流程X      [↗][—]    │ ← head：折叠/标题/工作台/收起
│ ┌───────┬───────┬───────┐           │
│ │ 生成  │ 节点  │ 对话  │           │ ← mode Tab 行（仅 build/assist/task 三个会话 mode）
│ └───────┴───────┴───────┘           │   dispatch/optimize 不进 Tab，由节点按钮触发
│ 当前节点：节点3 · 数据清洗           │ ← context 行（仅 assist/task 显示）
│ ┌─────────────────────────────────┐ │
│ │ assistant: 你好，描述你想要的… │ │
│ │ user: 3 个节点公众号流程        │ │
│ └─────────────────────────────────┘ │
│ hint · model bar                    │
│ ┌──────────────────────┬──┬──┐      │
│ │ textarea             │🎤│送│      │
│ └──────────────────────┴──┴──┘      │
└─────────────────────────────────────┘
```

**mode Tab 规则**：
- 仅 `build` / `assist` / `task` 三种**会话型** mode 进 Tab。
- `dispatch` / `optimize` 是**一次性动作**，不进 Tab；触发时面板顶部用 alert 条提示「当前为派单模式（一次性）」，完成后自动回切到上一会话 mode。
- Tab 点击主动切换 = 用户显式选择；节点按钮触发 = context-aware 自动选择。两者并存。

### 5.3 关键交互行为

| 行为 | 规则 |
|---|---|
| **首次进入画布页**（无 flow_id query） | 面板展开 + mode=build + 面板内显示静态问候文案（不发请求）；用户输入后首次发送才真正调用 `canvas-session` |
| **进入画布页**（已有 flow_id） | 面板展开 + mode=build + 不自动创建 session；用户点发送才创建 |
| **点节点卡「🧭 节点助手」** | 面板展开 + 切到 assist Tab + 绑定该 nodeKey + 节点 `is-chatbound` 高亮 |
| **点节点卡「💬 角色对话」** | 同上但切到 task Tab |
| **点节点卡「📋/✨」** | 一次性动作条，**不改变 Tab 状态**；完成后回到上一 mode |
| **点空白画布** | 不清空面板，不切换 mode |
| **关闭/折叠按钮** | 折叠为 32px 窄条；sessionId 保留；展开后不重建会话 |
| **mode Tab 主动切换** | 不重建会话，但若 build→assist 而 nodeKey 为空 → 提示「请先点击画布上的节点」并禁用发送 |
| **拖拽宽度** | mousedown on resizer → mousemove 更新 `--af-chat-w` CSS 变量；320 ≤ w ≤ 560；持久化到 `localStorage.afChatW` |
| **画布空态** | 中央占位文案保留；面板默认显示 build 模式问候 |

### 5.4 响应式断点（面板）

| 断点 | 行为 |
|---|---|
| `≥1280px` | 面板默认 380px，可拖 320-560 |
| `1024-1279px` | 面板默认 340px，可拖 320-480 |
| `768-1023px` | 默认折叠为 32px 窄条；展开后 fixed 抽屉宽 320px |
| `<768px` | 默认完全隐藏；toolbar 图标召出后 fixed 全屏 |

---

## 6. 边界用例

| 用例 | 处理 |
|---|---|
| 画布空（无节点） | mode=build 可用；assist/task Tab 禁用（tooltip：画布还没有节点） |
| 节点未选中但用户切到 assist Tab | 输入框禁用 + 提示「请点击画布上的节点」 |
| 流程未保存（flowId=0） | 沿用现有 `requireSavedFlow` 逻辑 |
| 多节点连续切换 | 同 mode 不同 nodeKey → 复用面板但**重建 sessionId** |
| 助手中途改画布 | 现有 `showStaleBadge` 冲突提示沿用 |
| 产物抽屉 `.af-del` 打开 | z-index 高于面板，覆盖其上 |
| 节点观察抽屉打开 | z-index 高于面板；与 `.af-del` 同层后开覆盖先来 |
| 节点拖拽出右缘 | 面板占位后 stage 可视宽 = 主区宽 - 380px |
| 布局模式切换时运行中 | 允许切换；节点位置移动不影响运行时 liveNodeInfo 数据流 |
| `afChatWorkbench` 「↗」跳转 | 保留；跳转到 chat 页后回到画布会话状态保留在 sessionId 中 |
| 折叠态用户点节点按钮 | 自动展开面板并切到对应 mode |
| 节点卡头像缺失 | fallback 首字符 + 角色色板渐变背景 |
| 状态徽章与 is-live-running 脉冲冲突 | 徽章脉冲替代 border 脉冲；保留 border 高亮但去掉 animation |

---

## 7. 响应式断点约束

| 断点 | 节点卡 / 流向 | 右侧面板 | 观察抽屉 |
|---|---|---|---|
| `≥1280px` | 节点 216px / 分层横排 | 380px 并排 | 420px fixed |
| `1024-1279px` | 节点 216px / 分层横排 | 340px 并排 | 420px fixed |
| `768-1023px` | 节点 216px / 分层可横滚 | 折叠 32px / 展开 fixed 抽屉 | 全屏 fixed |
| `<768px` | 节点 200px / 分层可横滚 | 默认隐藏，召出后全屏 | 全屏 fixed |

---

## 8. 验收标准（摘要）

详见 `ACCEPTANCE.md`。核心断言：
- AC-NODE-01：节点卡存在 `.af-nodebox-avatar` `.af-nodebox-model` `.af-nodebox-badge` 三元素
- AC-NODE-02：执行中节点徽章文案为「执行中」+ 橙色
- AC-LAYOUT-01：进入画布页，桌面视口 1280px，`.af-chat` 默认 visible 且 width=380px
- AC-FLOW-01：「自动排列」触发后节点 x 坐标单调递增（左→右分层）
- AC-FLOW-02：连线 SVG 含 marker-end 箭头
- AC-INSPECT-01：单击节点卡空白处 → 观察抽屉滑出；含 会话/产物/运行 3 个 Tab
- AC-REGRESSION：所有 R 段回归用例 PASS

---

## 9. 风险与开放问题

| 风险 | 等级 | 缓解 |
|---|---|---|
| 3626 行 `agent-flow.js` 是单文件巨石，节点卡头部重构可能波及 is-chatbound / expanded 状态 | 高 | 验收用例 R 段逐项回归；实施时仅改 `buildNodeCard` 的头部 DOM 生成，不动事件绑定 |
| 后端 `chat/sessions`/`deliverables`/`runs` 接口可能不支持 node_key 过滤 | 中 | 前端拉全部按 node_key 客户端过滤；量小性能可接受 |
| 自动分层会破坏用户已手摆的布局 | 中 | 双模式：拖动即手动；「自动排列」显式触发才重排 |
| 已有用户习惯「点按钮弹抽屉」 | 中 | 默认展开占位但保留折叠入口；folding 状态持久化 |
| dispatch/optimize 一次性 mode 与会话 mode 并存 Tab 状态混淆 | 中 | 一次性 mode 不进 Tab；UI 用 alert 条替代 mode pill |
| 节点卡新增元素可能影响 expanded 表单布局 | 低 | 头部布局收缩为固定高 60px，卡身以下内容保持现状 |
| `paintChatBoundNode` 依赖 `.af-chat.open` class | 低 | 折叠态不再依赖 open class，重构判断为「面板可见性 + nodeKey」 |

### 开放问题（需团队经理/设计师确认）

1. 节点卡头像图片资源——首版用 emoji 兜底，是否需要为内置角色预制 robot SVG icon？默认 **emoji 兜底**。
2. 状态徽章是否需要 zZ 呼吸动画？默认 **不要动画**（减少视觉噪音），仅执行中带脉冲。
3. 自动分层 y 轴错列 ±20px 是否必要？默认 **同一 y**（串行拓扑无需错列）。
4. 观察抽屉的「运行」Tab 是否需要展示节点级输出摘要？默认 **是**（前 200 字符）。

---

## 10. 实施清单（给工程师参考）

### 10.1 节点卡升级（支柱 1）

1. `agent-flow.js` `buildNodeCard`：头部 DOM 重构为「头像 + 标题/副标题 + 模型徽章 + 状态徽章」
2. 新增 `deriveNodeBadge(node)` 状态派生函数
3. 新增 `updateNodeBadge(node_key)` 增量更新接口；在 liveNodeInfo 轮询回调/anomalies 更新时调用
4. CSS：`.af-nodebox-avatar` `.af-nodebox-badge` `.af-nodebox-model` `.af-nodebox-subtitle` 新增；保留 `.af-nodebox-status` 作为隐藏 fallback 或删除
5. 兼容：旧 graph JSON 无头像字段时用 emoji/字符 fallback

### 10.2 流向与分层升级（支柱 2）

1. `autoLayout()` 重写为依赖分层算法（串行链场景）
2. 新增 `layout_mode` 流程 meta 字段，AUTO/MANUAL 二态
3. 新增 toolbar `.af-layout-mode` 切换器
4. `renderEdges()` 升级：箭头 marker、贝塞尔曲线、执行中颜色
5. 拖拽监听器：dragend 时切换 layout_mode=manual

### 10.3 右侧常驻聊天面板（支柱 3）

1. `index.phtml`：
   - `.af-chat` CSS：去 fixed/transform，改 flex 子项；新增 `--af-chat-w` 变量、`.af-chat-resizer`、`.af-chat-collapsed`、`.af-chat-tabs` 样式
   - `.af-chat` DOM 内插入 mode Tab 行、context 行
   - `.af-app` 新增 `.af-chat-resizer` 元素
   - 媒体查询按 §7 重写
2. `agent-flow.js`：
   - `openChat()`/`closeChat()` 改为切换「折叠」而非「显示/隐藏」
   - 新增 `setChatMode(mode, opts)`、`toggleChatCollapse()`、`initChatResizer()`
   - `paintChatBoundNode()` 不再依赖 `.open` class
   - 节点按钮触发逻辑保留，调用 `setChatMode` 统一

### 10.4 节点观察抽屉（支柱 4）

1. `index.phtml`：新增 `.af-node-inspect` 抽屉 DOM（含 Tabs + 列表 + 底部快捷操作）
2. `agent-flow.js`：
   - 新增 `openNodeInspect(node)` / `closeNodeInspect()` / `renderNodeInspectTab(tab)`
   - 节点卡点击事件代理：区分单击（观察）/双击（展开）/按钮点击（mode 触发）
   - 数据拉取：sessions/deliverables/runs 三个接口
3. CSS：抽屉 + Tabs + 列表项样式
4. 节点卡点击冲突解决：引入 250ms 单击延迟（等待双击判定）；或改为「单击卡头空白区」才触发抽屉

### 10.5 不修改部分

- 任何后端 API；`canvas-session` 契约不变
- `.af-del` 产物抽屉
- `.af-run` 运行日志面板
- 侧栏布局

---

## 11. 验收工程师协作约定

- 验收脚本必须能在 ego-browser 中驱动 Chrome 实际打开画布页。
- 所有宽度/位置断言用 `page.evaluate` 取 `getBoundingClientRect()`，不接受 CSS class 字符串断言（class 名未来可能改）。
- mode pill 文案必须包含「生成/节点助手/角色对话」之一。
- 状态徽章断言用 `document.querySelector('.af-nodebox[data-key="<key>"] .af-nodebox-badge').textContent` 包含关键词。
- 失败用例必须附 `UC-{X}{N}-{desc}.png` 截图。
