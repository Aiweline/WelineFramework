# 流程画布页 · 可视化工作台全面升级 · 视觉与交互设计稿

| 字段 | 值 |
|---|---|
| 版本 | v2.0 |
| 日期 | 2026-11-27 |
| 作者 | designer |
| 输入 | `PRD.md` v2.0 / `ACCEPTANCE.md` v2.0 |
| 范围 | flow 页画布升级（**非** team 页编队）——四大支柱：节点卡视觉 / 流向分层 / 右侧常驻聊天面板 / 节点观察抽屉 |
| 红线 | 零删减；不改后端 API；不动 `.af-del` / `.af-run` / 侧栏 |

> **重要纠偏说明**：PRD v1.x 曾误读为「监听真实团队的编队视图」，v2.0 已纠正为「**升级画布本身**」。本设计稿基于 v2.0——所有视觉设计围绕 `flow/index.phtml` 内的流程画布展开，**不涉及 team 页、不监听 TeamFlow**。

---

## 0. 设计原则

1. **零新色**——一切颜色回到 `--af-*` 既有 token；橙绿黄红灰五色语义在 chat/flow 页已统一，状态徽章沿用同一套。
2. **节点即机器人**——每个节点卡视觉上传达「一个有角色/头像/状态的机器人在执行任务」；参考用户截图的深色卡片+彩色徽章语言。
3. **左→右阅读流向**——L0 在左、收尾在右；连线单向、有箭头；视觉上不像表格，像地图。
4. **面板是常驻的助手**——默认在场但不喧宾夺主；一键折叠成 32px 窄条；不遮挡画布操作。
5. **观察是临时的**——节点观察抽屉是「快速看一眼」，用完即关；不影响常驻面板的状态。
6. **零删减**——既有按钮/交互/快捷键原样保留；新增元素只做加法。

---

## 1. ASCII 线框图

### 1.1 桌面端 1440px（默认状态：面板 380px 并排）

```
┌────────────────────────────────────────────────────────────────────────────────────────┐
│┌────────┬──────────────────────────────────────────────────┬──┬─────────────────────┐│
││        │                                                  │▓▓│                     ││
││ .af-   │  .af-main                                        │▓▓│  .af-chat           ││
││ side   │                                                  │▓▓│  (flex none)        ││
││ 250px  │ ┌──────────────────────────────────────────────┐ │▓▓│                     ││
││        │ │ .af-manage (流程管理列表 · 始终可见)          │ │▓▓│  width:             ││
││ F      │ └──────────────────────────────────────────────┘ │▓▓│  var(--af-chat-w)   ││
││        │ ┌──────────────────────────────────────────────┐ │▓▓│  默认 380px         ││
││ + 新建 │ │ .af-detail                                    │ │▓▓│                     ││
││ 保存   │ │ ┌──────────────────────────────────────────┐ │ │▓▓│ ┌─────────────────┐ ││
││        │ │ │ toolbar (flex-wrap)                      │ │ │▓▓│ │[⇤]画布助手[↗][—]│ ││
││ ───    │ │ │ [name][desc][status][project]···[⚡|✋]  │ │ │▓▓│ ├─────────────────┤ ││
││ 聊天   │ │ └──────────────────────────────────────────┘ │ │▓▓│ │ 生成│节点│对话  │ ││
││ 团队   │ │ ┌──────────────────────────────────────────┐ │ │▓▓│ ├─────────────────┤ ││
││ 流程●  │ │ │ .af-stage (画布 · 网格点背景)             │ │ │▓▓│ │▸ 当前节点：节点2│ ││
││        │ │ │                                          │ │ │▓▓│ ├─────────────────┤ ││
││ 组织/  │ │ │  ╭────────╮  ╭────────╮  ╭────────╮     │ │ │▓▓│ │                 │ ││
││ 项目   │ │ │  │🤖节点1 │─→│🔧节点2 │─→│✨节点3 │     │ │ │▓▓│ │  assistant:     │ ││
││        │ │ │  │写PRD   │  │出设计稿│  │实施   │     │ │ │▓▓│ │  你好，描述…   │ ││
││ ───    │ │ │  │▶ L0    │  │  L1    │  │  L2 ■│      │ │ │▓▓│ │                 │ ││
││ foot   │ │ │  │gpt-5 ● │  │glm  ●  │  │auto ○│      │ │ │▓▓│ │  user:          │ ││
││        │ │ │  │执行中  │  │排队    │  │待领取 │      │ │ │▓▓│ │  3节点流程     │ ││
││        │ │ │  ╰────────╯  ╰────────╯  ╰────────╯     │ │ │▓▓│ │                 │ ││
││        │ │ │                                          │ │ │▓▓│ ├─────────────────┤ ││
││        │ │ │                                          │ │ │▓▓│ │hint · model bar │ ││
││        │ │ └──────────────────────────────────────────┘ │ │▓▓│ ├─────────────────┤ ││
││        │ │ ┌──────────────────────────────────────────┐ │ │▓▓│ │[textarea][🎤][送]│ ││
││        │ │ │ .af-run  [textarea] [▶ 运行]              │ │ │▓▓│ └─────────────────┘ ││
││        │ │ │ .af-log (运行日志)                        │ │ │▓▓│                     ││
││        │ │ └──────────────────────────────────────────┘ │ │▓▓│                     ││
││        │ └──────────────────────────────────────────────┘ │▓▓│                     ││
││        │                                                  │▓▓│                     ││
│└────────┴──────────────────────────────────────────────────┴──┴─────────────────────┘│
│                                                                  ↑                  │
│                                                     .af-chat-resizer (8px)          │
└────────────────────────────────────────────────────────────────────────────────────────┘

宽度分配：250 (side) + flex (主区) + 8 (resizer) + 380 (chat) = 1440
主区可视 = 1440 - 250 - 8 - 380 = 802px
```

### 1.2 桌面端 + 节点观察抽屉滑出（420px fixed，覆盖在常驻面板之上）

```
┌────────────────────────────────────────────────────────────────────────────────────────┐
│┌────────┬────────────────────────────┬──┬──────────╲──────────────────────────────┐│
││        │                            │▓▓│           ╲ ╭──────────────────────────╮││
││ .af-   │  .af-main                  │▓▓│  .af-chat  ╲ │ .af-node-inspect         │││
││ side   │                            │▓▓│  (常驻)     ╲│ position: fixed          │││
││ 250px  │  ┌──────────────────────┐  │▓▓│             ╲│ right: 0                 │││
││        │  │ toolbar              │  │▓▓│             ╲│ width: 420px             │││
││        │  └──────────────────────┘  │▓▓│             ╲│ z-index: 85 (高于面板)   │││
││        │  ┌──────────────────────┐  │▓▓│             ╲├──────────────────────────┤││
││        │  │ .af-stage            │  │▓▓│             ╲│[🔧]节点2·出设计稿    [×]│││
││        │  │                      │  │▓▓│             ╲├──────────────────────────┤││
││        │  │  ╭───╮ ╭───╮ ╭───╮  │  │▓▓│             ╲│ 会话(3)│产物(5)│运行(2) │││
││        │  │  │ 1 │→│ 2●│→│ 3 │  │  │▓▓│             ╲├──────────────────────────┤││
││        │  │  ╰───╯ ╰───╯ ╰───╯  │  │▓▓│             ╲│                        │││
││        │  │       ↑ 选中          │  │▓▓│             ╲│ ╭────────────────────╮ │││
││        │  │                      │  │▓▓│             ╲│ │ 会话项 1           │ │││
││        │  │                      │  │▓▓│             ╲│ │ title · 时间 · 数  │ │││
││        │  │                      │  │▓▓│             ╲│ ╰────────────────────╯ │││
││        │  └──────────────────────┘  │▓▓│             ╲│ ╭────────────────────╮ │││
││        │  ┌──────────────────────┐  │▓▓│             ╲│ │ 会话项 2           │ │││
││        │  │ .af-run              │  │▓▓│             ╲│ ╰────────────────────╯ │││
││        │  └──────────────────────┘  │▓▓│             ╲│                        │││
││        │                            │▓▓│             ╲├──────────────────────────┤││
││        │                            │▓▓│             ╲│ [💬 角色对话][🧭 节点助手]││
│└────────┴────────────────────────────┴──┴──────────╲──────────────────────────────┘│
└────────────────────────────────────────────────────────────────────────────────────────┘

常驻面板 z-index: auto（flex 子项）  ·  观察抽屉 z-index: 85
.af-del 产物抽屉 z-index: 82  ·  .af-node-inspect z-index: 85（后开覆盖先来）
```

### 1.3 桌面端折叠态（面板 32px 窄条）

```
┌────────────────────────────────────────────────────────────────────────┐
│┌────────┬────────────────────────────────────────────────────────┬──┐│
││        │                                                        │⇤ ││
││ .af-   │  .af-main (撑满释放出来的宽度)                          │● ││
││ side   │                                                        │  ││
││ 250px  │ ┌────────────────────────────────────────────────────┐ │32││
││        │ │ toolbar                                            │ │px││
││        │ └────────────────────────────────────────────────────┘ │窄 ││
││        │ ┌────────────────────────────────────────────────────┐ │条 ││
││        │ │ .af-stage (横向可利用宽度 +348px)                  │ │  ││
││        │ │                                                    │ │  ││
││        │ └────────────────────────────────────────────────────┘ │  ││
││        │ ┌────────────────────────────────────────────────────┐ │  ││
││        │ │ .af-run                                            │ │  ││
││        │ └────────────────────────────────────────────────────┘ │  ││
│└────────┴────────────────────────────────────────────────────────┴──┘│
└────────────────────────────────────────────────────────────────────────┘

窄条内部：
┌────┐
│ ⇤  │  ← 32×32 展开按钮（顶部）
│    │
│ ●  │  ← 8×8 mode 状态点（中部）· 颜色 = 当前 mode
│    │
│ 💬 │  ← 12px emoji（底部，仅装饰）
└────┘
```

### 1.4 平板 768–1023px

```
折叠态（默认）：
┌──────────────────────────────────────────────┐
│┌────────┬──────────────────────────────┬──┐│
││ .af-   │  .af-main                      │⇤ ││
││ side   │  (未挤压，利用全宽)            │32││
││ 250px  │                              │px││
│└────────┴──────────────────────────────┴──┘│
└──────────────────────────────────────────────┘

展开态（fixed 抽屉 · 覆盖主区右侧）：
┌──────────────────────────────────────────────┐
│┌────────┬───────────────────╲──────────────┐│
││ .af-   │  .af-main          ╲ .af-chat     ││
││ side   │  (未被挤压)         ╲ position:   ││
││ 250px  │                     ╲ fixed       ││
││        │                     ╲ width:320px ││
││        │                     ╲ z-index:80  ││
│└────────┴───────────────────╲──────────────┘│
└──────────────────────────────────────────────┘

节点观察抽屉：全屏 fixed（420px 超出视口时 width:100%）
```

### 1.5 移动端 <768px（默认隐藏；召出后全屏）

```
默认（面板完全隐藏）：
┌─────────────────────────┐
│ ☰  toolbar   💬助手     │  ← 新增「💬 助手」按钮
│─────────────────────────│
│                         │
│  .af-main (全宽)        │
│                         │
│  stage / run            │
│                         │
└─────────────────────────┘

召出后（全屏 fixed）：
┌─────────────────────────┐
│ ╭─────────────────────╮ │
│ │ .af-chat            │ │
│ │ position: fixed     │ │
│ │ inset: 0            │ │
│ │ z-index: 80         │ │
│ │                     │ │
│ │ head [×]            │ │
│ │ tabs / context      │ │
│ │ msgs                │ │
│ │ input               │ │
│ ╰─────────────────────╯ │
└─────────────────────────┘

节点观察抽屉：全屏 fixed width:100%
```

---

## 2. 视觉规范

### 2.1 颜色 token（全部沿用 `--af-*`，**零新增色**）

| 用途 | token | 实际值 | 用在 |
|---|---|---|---|
| 页面底 | `--af-bg` | `#1c1b1a` | body / stage |
| 面板/抽屉底 | `--af-bg-side` | `#171614` | `.af-chat` / `.af-node-inspect` / `.af-del` |
| 卡片底 | `--af-bg-panel` | `#262523` | 节点卡 / 消息气泡·assistant / 输入区 |
| 卡片 hover | `--af-bg-hover` | `#2d2b28` | 节点卡 / 按钮 hover |
| 输入框底 | `--af-bg-input` | `#232220` | textarea / select |
| 边框·主 | `--af-border` | `#3a3733` | 卡片边框 / input focus |
| 边框·次 | `--af-border-soft` | `#2e2c29` | 分隔线 |
| 文本·主 | `--af-text` | `#ece9e4` | 默认 |
| 文本·次 | `--af-text-2` | `#a8a29a` | 副标题 / hint |
| 文本·弱 | `--af-text-3` | `#8a847b` | placeholder / 禁态 / 模型徽章 |
| 强调橙 | `--af-accent` | `#d97757` | 发送钮 / active Tab / 执行中徽章 |
| 强调橙 hover | `--af-accent-hover` | `#e08a68` | 按钮 hover |
| 强调橙浅底 | `--af-accent-soft` | `rgba(217,119,87,.14)` | active Tab 底 / 选中态 |
| 绿 · 完成/空闲 | `--af-ok` | `#7fb98a` | 状态徽章·完成 |
| 红 · 失败 | `--af-err` | `#e57373` | 状态徽章·失败 |
| 黄 · 阻塞/执行中 | `--af-warn` | `#d9b25f` | 状态徽章·阻塞 / 执行中 |
| 蓝 · 信息 | `--af-info` | `#7fa8c9` | 链接 / 工具步骤 / 待领取 |

### 2.2 字号 / 间距 / 圆角 / 阴影

| 用途 | 值 |
|---|---|
| 节点卡标题 | 13px / 600 / `--af-text` |
| 节点卡副标题 | 11px / 400 / `--af-text-3` |
| 模型徽章 | 10px / `--af-mono` |
| 状态徽章 | 10px / 700（加粗） |
| 面板标题 | 13px / 650 |
| mode Tab | 12.5px / 500（active 600） |
| 消息正文 | 12.8px / 1.65 |
| 输入框 | 13px / 1.6 |
| hint / meta | 11px |
| 圆角·大 | `--af-radius: 14px` — 节点卡 / 气泡 |
| 圆角·小 | `--af-radius-sm: 9px` — 按钮 / 输入框 / 徽章 |
| 徽章圆角 | `999px` — pill |
| 节点卡阴影·默认 | `0 2px 10px rgba(0,0,0,.28)` |
| 节点卡阴影·拖拽 | `0 10px 30px rgba(0,0,0,.5)` |
| 节点卡阴影·绑定 | `0 0 0 1px accent, 0 4px 18px rgba(217,119,87,.25)` |
| 抽屉阴影 | `-12px 0 40px rgba(0,0,0,.45)` |

---

## 3. 支柱 1 · 节点卡视觉升级

### 3.1 卡结构（俯视）

```
╭─────────────────────────────────╮
│ ╭────╮                          │
│ │ 🤖 │  节点标题       [● 执行中]│  ← 卡头 · 60px 高
│ │    │  副标题角色·模型          │
│ ╰────╯  [gpt-5.6] [🧭][💬][📋][✨]│
├─────────────────────────────────┤
│ prompt 预览 2 行 ···             │  ← 卡身（**完全保留既有**）
├─────────────────────────────────┤
│ [展开后] 角色/prompt/模型/...    │  ← 双击展开表单（**保留**）
├─────────────────────────────────┤
│ [↑][↓] [复制] [删除]            │  ← 节点操作行（**保留**）
╰─────────────────────────────────╯

宽 216px（**保留既有**） · 圆角 --af-radius(14px) · padding 12px 14px
```

### 3.2 卡头部分解（60px 高，新增区域）

```
╭──────────────────────────────────────────────────╮
│  ╭────╮                                          │
│  │avatar│  节点标题 (加粗 13px)         [badge]  │
│  │ 40px │  副标题 (11px 灰)                      │
│  ╰────╯  [模型徽章 pill]                         │
└──────────────────────────────────────────────────┘
   ↑        ↑                            ↑
   左       中                            右
```

| 区域 | 元素 | 规格 |
|---|---|---|
| 左 | `.af-nodebox-avatar` | 40×40 圆角方形（radius 9px）或圆形（radius 50%），emoji 居中 20px，底色 `linear-gradient(135deg, var(--af-accent), #b85c3e)` |
| 中·上行 | `.af-nodebox-title` | 加粗 13px，单行截断 |
| 中·下行 | `.af-nodebox-subtitle` | 11px `--af-text-3`，单行截断；格式 `角色名` |
| 中·下下行 | `.af-nodebox-model` | pill 徽章：10px mono `--af-text-3`，border `1px solid --af-border-soft`，padding `2px 7px`，radius `999px` |
| 右 | `.af-nodebox-badge` | 状态徽章（详见 §3.3） |
| 右上（叠加） | `.af-nodebox-caret` / `.af-nodebox-idx` | **保留**既有位置；`.af-nodebox-idx` 视觉淡化（`--af-text-3`）但保留 |

#### 头像 fallback 规则

```
if role.emoji exists       → 直接用 emoji
elif role.avatar exists    → 用 avatar URL（img 标签圆形裁切）
elif 内置角色代码匹配       → 内置 emoji 表（pm 📋 / designer 🎨 / engineer 🔧 / qa ✅ / team-lead 👑 / default 🤖）
else                       → 角色名首字符，配渐变底色
```

### 3.3 状态徽章 `.af-nodebox-badge`（关键）

#### 3.3.1 视觉规格

```
形状：彩色 pill，圆角 999px
字号：10px / 700
padding：2px 8px
位置：卡头右上角，flex none
```

#### 3.3.2 七种状态视觉

| 状态 | 文案 | 颜色 token | 背景 | 边框 | 文本色 | 动画 |
|---|---|---|---|---|---|---|
| 执行中 running | ● 执行中 | `--af-warn` | `rgba(217,178,95,.18)` | `1px solid rgba(217,178,95,.45)` | `--af-warn` | **有**——脉冲呼吸 1.8s |
| 完成 done | ✓ 完成 | `--af-ok` | `rgba(127,185,138,.15)` | `1px solid rgba(127,185,138,.4)` | `--af-ok` | 无 |
| 失败 failed | ✗ 失败 | `--af-err` | `rgba(229,115,115,.15)` | `1px solid rgba(229,115,115,.4)` | `--af-err` | 无 |
| 阻塞 blocked | ⚠ 阻塞 | `--af-warn` 偏红 | `rgba(217,119,87,.15)` | `1px solid rgba(217,119,87,.4)` | `--af-accent` | 无（有 ⚠ 已具辨识度） |
| 排队 queued | ○ 排队 | `--af-text-3` | `rgba(138,132,123,.12)` | `1px solid --af-border-soft` | `--af-text-3` | 无 |
| zZ 休眠 | ○ zZ | `--af-text-3` | `rgba(138,132,123,.1)` | `1px dashed --af-border-soft` | `--af-text-3` | **无**（遵循 PRD 决策） |
| 空闲 idle | ○ 空闲 | `--af-ok` 淡 | `rgba(127,185,138,.08)` | `1px solid rgba(127,185,138,.25)` | `--af-ok` × 80% | 无 |

```css
.af-nodebox-badge {
    font-size: 10px; font-weight: 700;
    padding: 2px 8px; border-radius: 999px;
    display: inline-flex; align-items: center; gap: 4px;
    flex: none; white-space: nowrap;
}
.af-nodebox-badge::before {
    content: ''; width: 4px; height: 4px; border-radius: 50%;
    background: currentColor;
}
.af-nodebox-badge.st-running {
    background: rgba(217,178,95,.18); color: var(--af-warn);
    border: 1px solid rgba(217,178,95,.45);
    animation: afBadgePulse 1.8s ease-in-out infinite;
}
.af-nodebox-badge.st-done {
    background: rgba(127,185,138,.15); color: var(--af-ok);
    border: 1px solid rgba(127,185,138,.4);
}
.af-nodebox-badge.st-failed {
    background: rgba(229,115,115,.15); color: var(--af-err);
    border: 1px solid rgba(229,115,115,.4);
}
.af-nodebox-badge.st-blocked {
    background: rgba(217,119,87,.15); color: var(--af-accent);
    border: 1px solid rgba(217,119,87,.4);
}
.af-nodebox-badge.st-queued {
    background: rgba(138,132,123,.12); color: var(--af-text-3);
    border: 1px solid var(--af-border-soft);
}
.af-nodebox-badge.st-zz {
    background: rgba(138,132,123,.1); color: var(--af-text-3);
    border: 1px dashed var(--af-border-soft);
}
.af-nodebox-badge.st-idle {
    background: rgba(127,185,138,.08); color: var(--af-ok);
    border: 1px solid rgba(127,185,138,.25);
    opacity: .8;
}
@keyframes afBadgePulse {
    0%, 100% { opacity: 1; }
    50%      { opacity: .6; }
}
```

**说明**：
- **执行中带脉冲**——沿用既有 `af-live-pulse` 节律 1.8s，但作用于徽章 opacity 而非 border（避免和节点卡本身的边框脉冲冲突）。
- **zZ 无动画**——遵循 PRD §9 开放问题 2 的默认答案。
- **状态字符替换**——`.af-nodebox-badge` 替代 `.af-nodebox-status` 的视觉表达；但 `.af-nodebox-status` 作为数据底层保留（**不删**），可 `hidden` 或视觉淡化。

### 3.4 卡头与卡身衔接

```
┌─────────────────────────────────┐
│ [卡头 60px · 新增]              │
├─────────────────────────────────┤  ← 1px dashed --af-border-soft 分隔线
│ [卡身 preview · 保留]            │
└─────────────────────────────────┘
```

新增分隔线：`margin-top: 10px; padding-top: 10px; border-top: 1px dashed var(--af-border-soft);`——视觉上把头部「机器人身份信息」和身体「任务配置」分开。

---

## 4. 支柱 2 · 流向与分层升级

### 4.1 布局模式切换器 `.af-layout-mode`（toolbar 新增）

```
toolbar 右侧追加：
┌──────────────────────────────┐
│ [⚡ 自动分层] [✋ 手动自由]  │
└──────────────────────────────┘
  ↑ active 高亮       ↑ inactive 灰
```

| 项 | 规格 |
|---|---|
| 整体 | 二态切换器 · pill 形容器 |
| 容器 | `border: 1px solid --af-border; border-radius: 999px; padding: 2px` 包裹两个按钮 |
| 按钮 | 11.5px / padding `4px 12px` / radius 999px / 无边框 |
| active | `background: --af-accent-soft; color: --af-accent` |
| inactive | `background: transparent; color: --af-text-3` |
| 位置 | toolbar 末尾（`af-spacer` 之后），与「体检/AI 生成/自动排列/...」按钮同行 |
| 状态持久化 | 流程 meta `graph.layout_mode`；AUTO=auto / MANUAL=manual |

```css
.af-layout-mode {
    display: inline-flex; gap: 2px;
    border: 1px solid var(--af-border); border-radius: 999px;
    padding: 2px; background: var(--af-bg-input);
}
.af-layout-mode-btn {
    font-size: 11.5px; padding: 4px 12px; border: none;
    border-radius: 999px; background: transparent;
    color: var(--af-text-3); cursor: pointer;
    transition: background .15s, color .15s;
    white-space: nowrap;
}
.af-layout-mode-btn:hover { color: var(--af-text); }
.af-layout-mode-btn.active {
    background: var(--af-accent-soft); color: var(--af-accent);
    font-weight: 600;
}
```

### 4.2 自动分层视觉

```
  padding-left = 80px                            horizontal_gap = 120px
       ↓                                                ↓
       ┌─────┐         ┌─────┐         ┌─────┐         ┌─────┐
  ▶    │ L0  │────────→│ L1  │────────→│ L2  │────────→│ L3 ■│
       │节点1│         │节点2│         │节点3│         │节点4│
       └─────┘         └─────┘         └─────┘         └─────┘
       x=80            x=80+216+120   x=80+(216+120)*2 x=80+(216+120)*3
                       =416           =752             =1088

       所有节点同一 y (padding-top = 60px)——串行拓扑无需错列

  ▶ = L0 起点徽标（左上方 12px）·  ■ = LN 终点徽标（右上方 12px）
```

| 参数 | 值 |
|---|---|
| 节点宽 | 216px（**保留既有**） |
| 列间距（水平） | 120px（连线长度） |
| padding-left | 80px |
| padding-top | 60px |
| y 错列 | **不要**（遵循 PRD §9 开放问题 3 默认答案） |
| L0 起点标记 | `▶` 字符 / 12px / `--af-ok` 绿色 / 节点卡左上外（top:-8 left:-8） |
| LN 终点标记 | `■` 字符 / 12px / `--af-text-3` 灰 / 节点卡右上外（top:-8 right:-8） |

### 4.3 连线升级（`.af-edges` SVG）

```
节点1                                            节点2
 ╰──╮  ●━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━▶  ╭──╯
    │  起点圆点 r=3    贝塞尔曲线               箭头 marker-end
    │  fill accent     stroke-width 1.5         triangle 6×6
```

#### 4.3.1 视觉规格

| 项 | 值 |
|---|---|
| 曲线 | 三次贝塞尔；控制点水平偏移 = 水平距离 × 30% |
| stroke 默认 | `--af-border` (#3a3733) |
| stroke-width 默认 | 1.5px |
| stroke-width 激活 | 2px |
| 起点装饰 | 圆点 r=3 fill `--af-accent` |
| 终点装饰 | 箭头 marker（triangle 6×6）fill `--af-text-3` |
| fill | none |

#### 4.3.2 状态着色

| 状态 | stroke | stroke-width | dash | 备注 |
|---|---|---|---|---|
| 默认 | `--af-border` | 1.5 | — | 静态未运行 |
| 执行中 active | `--af-warn` | 2 | — | 连接两端节点至少一端在跑 |
| 已完成 done | `--af-ok` | 1.5 | — | 上游节点 done |
| 失败 failed | `--af-err` | 1.5 | `4 3` 虚线 | 上游节点 failed |
| 阻塞 blocked | `--af-accent` | 1.5 | `4 3` 虚线 | 上游节点 anomalies |

```css
.af-edge {
    stroke: var(--af-border); stroke-width: 1.5; fill: none;
    marker-end: url(#afArrow);
}
.af-edge.active   { stroke: var(--af-warn); stroke-width: 2; }
.af-edge.done     { stroke: var(--af-ok); }
.af-edge.failed   { stroke: var(--af-err); stroke-dasharray: 4 3; }
.af-edge.blocked  { stroke: var(--af-accent); stroke-dasharray: 4 3; }
```

---

## 5. 支柱 3 · 右侧常驻聊天面板

### 5.1 三态总览

| 状态 | data-state | 宽度 | 触发 |
|---|---|---|---|
| 展开 expanded | `expanded` | `var(--af-chat-w)` (320–560) | 桌面默认 / 用户点窄条 |
| 折叠 collapsed | `collapsed` | 32px | 用户点 `—` 折叠按钮 |
| 隐藏 hidden | `hidden` | 0 (display:none) | 移动默认 / 移动 `×` |

**实施关键**：用 `data-state` 而非 `.open` class 表达三态。`.open` 仅用于「移动/平板 fixed 抽屉可见性」（向后兼容）。

### 5.2 面板内布局（展开态）

```
╭─────────────────────────────────────────╮
│ [⇤]画布助手·流程X            [↗][—]    │ ← head · padding 12px 14px
├─────────────────────────────────────────┤
│ [生成]  [节点助手]  [对话]              │ ← mode Tab 行 · 36px 高 · 新增
├─────────────────────────────────────────┤
│ ▸ 当前节点：节点2 · 出设计稿        [×] │ ← context 行 · 24px · 新增（仅 assist/task 显示）
├─────────────────────────────────────────┤
│ ⚡ 派单模式 · 一次性，发送后回切        │ ← 一次性 alert · 26px · 新增（仅 dispatch/optimize 显示）
├─────────────────────────────────────────┤
│                                         │
│  ············· 消息流 ·············     │ ← msgs · flex 1 · 保留
│                                         │
├─────────────────────────────────────────┤
│ hint ····                               │ ← hint · 保留
│ model bar                               │ ← modelbar · 保留
├─────────────────────────────────────────┤
│ [textarea]              [🎤] [送]       │ ← input row · 保留
╰─────────────────────────────────────────╯
```

### 5.3 mode Tab 行（**新增**）

#### 5.3.1 视觉

```
┌─────────────────────────────────────────┐
│ ┌──────┐ ┌──────────┐ ┌──────┐         │
│ │ 生成 │ │ 节点助手 │ │ 对话 │         │
│ └──────┘ └──────────┘ └──────┘         │
└─────────────────────────────────────────┘
   flex 1     flex 1        flex 1
```

| 状态 | 视觉 |
|---|---|
| 默认 | 透明底 + `--af-text-3` 文字 + 底部 2px 透明 border |
| hover | `--af-bg-hover` 底 + `--af-text` 文字 |
| active | `--af-accent-soft` 底 + `--af-accent` 文字 + 底部 2px `--af-accent` border + 字重 600 |
| disabled | opacity .4 + cursor not-allowed + tooltip |
| focus-visible | 1px `--af-accent` outline |

```css
.af-chat-tabs {
    display: flex; gap: 2px; padding: 0 12px;
    border-bottom: 1px solid var(--af-border-soft);
    flex: none;
}
.af-chat-tab {
    flex: 1; padding: 9px 4px 8px;
    font-size: 12.5px; color: var(--af-text-3); font-weight: 500;
    background: transparent; border: none; cursor: pointer;
    border-bottom: 2px solid transparent;
    transition: color .15s, background .15s, border-color .15s;
    white-space: nowrap; user-select: none;
    font-family: inherit;
}
.af-chat-tab:hover:not(:disabled) { color: var(--af-text); background: var(--af-bg-hover); }
.af-chat-tab.active {
    color: var(--af-accent); font-weight: 600;
    background: var(--af-accent-soft);
    border-bottom-color: var(--af-accent);
}
.af-chat-tab:disabled { opacity: .4; cursor: not-allowed; }
.af-chat-tab:focus-visible { outline: 1px solid var(--af-accent); outline-offset: -2px; }
```

### 5.4 context 行（**新增**，仅 assist/task 显示）

```
┌─────────────────────────────────────────┐
│ ▸ 当前节点：节点2 · 出设计稿        [×] │
└─────────────────────────────────────────┘
```

```css
.af-chat-context {
    display: flex; align-items: center; gap: 6px;
    padding: 5px 14px; font-size: 11.5px; color: var(--af-text-2);
    border-bottom: 1px dashed var(--af-border-soft);
    flex: none;
}
.af-chat-context::before { content: '▸'; color: var(--af-accent); font-size: 10px; }
.af-chat-context-name {
    flex: 1; min-width: 0; overflow: hidden;
    text-overflow: ellipsis; white-space: nowrap;
    color: var(--af-text); font-weight: 500;
    cursor: pointer;
}
.af-chat-context-name:hover { color: var(--af-accent); }
.af-chat-context-clear {
    flex: none; width: 18px; height: 18px;
    border: none; border-radius: 5px;
    background: transparent; color: var(--af-text-3);
    cursor: pointer; font-size: 12px; line-height: 1;
}
.af-chat-context-clear:hover { background: var(--af-bg-hover); color: var(--af-text); }
```

**交互**：点击节点名 → 画布平滑滚动把该节点滚动到可视中心 + 节点边框闪橙 1.2s（复用 `afStageFlash` 动画思路）。

### 5.5 一次性 alert 行（**新增**，仅 dispatch/optimize 显示）

```css
.af-chat-once {
    margin: 6px 12px 0; padding: 5px 10px;
    font-size: 11.5px; color: var(--af-warn);
    background: rgba(217, 178, 95, .12);
    border: 1px dashed rgba(217, 178, 95, .4);
    border-radius: 6px;
    flex: none;
    display: flex; align-items: center; gap: 6px;
}
.af-chat-once::before { content: '⚡'; font-size: 11px; }
.af-chat-once[data-m="optimize"]::before { content: '✨'; }
```

用 `hidden` 属性控制显隐（参考 chat 页 `[hidden] { display:none !important }` 规则）。

### 5.6 折叠窄条 `.af-chat-collapsed-bar`（**新增**）

```
╭──╮
│⇤ │  ← 32×32 展开按钮（顶部）
│  │
│● │  ← 8×8 mode 状态点（中部）
│  │
│💬│  ← 12px emoji（底部，装饰）
│  │
╰──╯
```

```css
.af-chat[data-state="collapsed"] {
    width: 32px;
    overflow: hidden;
}
.af-chat-collapsed-bar {
    display: flex; flex-direction: column; align-items: center;
    padding: 8px 0; gap: 12px; height: 100%;
    cursor: pointer;
}
.af-chat-expand-btn {
    width: 32px; height: 32px;
    background: transparent; border: none;
    color: var(--af-text-2); cursor: pointer;
    font-size: 14px; line-height: 1;
    display: flex; align-items: center; justify-content: center;
    border-radius: 6px;
    transition: background .15s, color .15s;
}
.af-chat-expand-btn:hover { background: var(--af-bg-hover); color: var(--af-accent); }
.af-chat-mode-dot {
    width: 8px; height: 8px; border-radius: 50%;
    background: var(--af-accent);  /* 颜色按 data-mode 着色 */
}
.af-chat-mode-dot[data-mode="build"]   { background: var(--af-accent); }
.af-chat-mode-dot[data-mode="assist"]  { background: var(--af-info); }
.af-chat-mode-dot[data-mode="task"]    { background: var(--af-ok); }
.af-chat-collapsed-icon {
    font-size: 12px; opacity: .55;
    margin-top: auto;  /* 推到底部 */
}
```

**点击行为**：窄条任意位置点击 → 展开面板（恢复到折叠前宽度）。

### 5.7 宽度拖拽手柄 `.af-chat-resizer`（**新增**）

```
         ┌──────┐
         │      │
   主区  │ resizer │  面板
         │      │
         └──────┘
            8px 宽，贯穿上下的 hit area
```

```css
.af-chat-resizer {
    width: 8px; flex: none;
    cursor: col-resize;
    position: relative;
}
.af-chat-resizer::before {
    content: ''; position: absolute;
    left: 3px; right: 3px; top: 0; bottom: 0;
    background: transparent;
    transition: background .15s;
}
.af-chat-resizer:hover::before,
.af-chat-resizer.dragging::before {
    background: var(--af-accent);
}
/* 拖拽期间禁用 transition 防止卡顿 */
.af-app.af-resizing * { transition: none !important; user-select: none !important; }
```

| 属性 | 值 |
|---|---|
| 宽 | 8px |
| cursor | `col-resize` |
| 默认视觉 | 透明 |
| hover / dragging | 中央 2px 竖线 `--af-accent`（左右各 3px 透明 padding） |
| 拖拽宽范围 | 320 ≤ w ≤ 560（桌面 ≥1280）/ 320 ≤ w ≤ 480（1024-1279） |
| 持久化 | `localStorage.afChatW` |

---

## 6. 支柱 4 · 节点观察抽屉 `.af-node-inspect`

### 6.1 触发与共存规则

| 触发 | 行为 |
|---|---|
| 单击节点卡**空白处**（不点按钮/输入框/表单） | 打开观察抽屉 |
| 双击节点卡 | 既有 expanded 表单展开，**不触发**抽屉 |
| 点节点按钮（🧭/💬/📋/✨） | 既有 afChat 触发，**不触发**观察抽屉 |
| 点击空白画布 | 关闭抽屉 |
| ESC 键 | 关闭抽屉 |
| 点击抽屉外（遮罩） | 关闭抽屉（≤1023px 才显示遮罩） |

**单击 vs 双击冲突解决**——采用 PRD §10.4 推荐的「**限定触发区域**」方案：
- 仅 **卡头中央非交互区**（标题/副标题/模型徽章所在的横向条带，但**排除**状态徽章/操作按钮）响应单击触发抽屉。
- 双击对整个卡仍触发 expanded。
- 250ms 延迟判定作为辅助防御（避免双击被误分为两次单击）。

**触发区视觉反馈**：hover 触发区时，背景变成 `--af-bg-hover` + 显示提示「点击查看详情」（tooltip 或卡内右下角小图标 `ⓘ`）。

### 6.2 抽屉视觉

#### 6.2.1 整体规格

```
position: fixed
top: 0; right: 0; bottom: 0
width: 420px; max-width: 94vw
z-index: 85    ← 高于 .af-chat (auto) 与 .af-del (82)
background: var(--af-bg-side)
border-left: 1px solid var(--af-border)
box-shadow: -12px 0 40px rgba(0,0,0,.45)
transform: translateX(102%)
transition: transform .22s ease

.af-node-inspect.open { transform: translateX(0); }
```

**滑出方向**：**从右向左滑出**（屏幕右缘向左滑动展开）。理由：
- 与 `.af-del` / 移动/平板 `.af-chat` 抽屉**方向一致**——用户已建立「右侧抽屉 = 临时观察」的心智。
- 抽屉位于屏幕右缘，从右滑入是物理上最自然的路径。

#### 6.2.2 内部结构

```
╭────────────────────────────────────────╮
│ [🔧]节点2 · 出设计稿              [×]  │  ← head · 56px
│    副标题 · 模型徽章 · 状态徽章        │
├────────────────────────────────────────┤
│ [会话(3)]  [产物(5)]  [运行(2)]        │  ← Tab 行 · 40px
├────────────────────────────────────────┤
│                                        │
│  ╭──────────────────────────────────╮  │
│  │ 列表项 1                          │  │
│  ╰──────────────────────────────────╯  │
│  ╭──────────────────────────────────╮  │
│  │ 列表项 2                          │  │
│  ╰──────────────────────────────────╯  │
│  ...                                 │
│                                        │
├────────────────────────────────────────┤
│ [💬 角色对话]      [🧭 节点助手]       │  ← 底部快捷操作 · 56px
╰────────────────────────────────────────╯
```

#### 6.2.3 head 视觉

```
┌────────────────────────────────────────┐
│ ╭────╮                                 │
│ │ 🔧 │  节点2 · 出设计稿          [×] │  ← 标题 14px 加粗
│ ╰────╯  角色名 · gpt-5.6-flash · ●执行中│  ← 副标题 11.5px
└────────────────────────────────────────┘

padding: 12px 14px
border-bottom: 1px solid --af-border-soft
```

| 元素 | 规格 |
|---|---|
| 头像 | 32×32 圆角方形 ·  emoji 16px · 渐变底 |
| 标题 | 14px / 600 · 单行截断 |
| 副标题 | 11.5px / `--af-text-3` · 角色名 · 模型徽章 inline · 状态徽章 inline |
| 关闭 × | 26×26 · `af-chat-iconbtn` 样式复用 |

#### 6.2.4 Tab 行视觉

```
┌──────────────────────────────────────┐
│  会话(3)   产物(5)   运行(2)         │
└──────────────────────────────────────┘
```

- 视觉与 `.af-chat-tab` **完全一致**（复用样式语言）
- 计数徽章：`(N)` 直接跟在文字后方，`--af-text-3` 11px

#### 6.2.5 列表项视觉

**会话项**：
```
╭──────────────────────────────────────╮
│ 会话标题                       ▸     │  ← 12.5px / 600 · 单行截断
│ 2 小时前 · 12 条消息                 │  ← 11px / --af-text-3
╰──────────────────────────────────────╯
padding: 9px 11px · border: 1px solid --af-border-soft · radius: 10px
hover: border-color: --af-accent
```

**产物项**：
```
╭──────────────────────────────────────╮
│ 📄 日报-mvp-design.md     [.md]     │  ← 12.5px / 600 · 类型 pill
│ 昨天 14:32 · 1.2KB                  │
╰──────────────────────────────────────╯
```

**运行项**：
```
╭──────────────────────────────────────╮
│ ● 完成                          ▸    │  ← 状态徽章 + caret
│ 3 天前 · 耗时 4.2s · 200 字符摘要…  │
╰──────────────────────────────────────╯
```

**摘要展示**（运行项可选展开）：点击行 → 行内展开 200 字符摘要（**遵循 PRD §9 开放问题 4 默认答案**）。

```css
.af-inspect-item {
    padding: 9px 11px; margin-bottom: 8px;
    border: 1px solid var(--af-border-soft); border-radius: 10px;
    background: var(--af-bg-panel);
    font-size: 12.5px;
    cursor: pointer;
    transition: border-color .15s;
}
.af-inspect-item:hover { border-color: var(--af-accent); }
.af-inspect-item-title {
    font-weight: 600; color: var(--af-text);
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    display: flex; align-items: center; gap: 6px;
}
.af-inspect-item-meta {
    font-size: 11px; color: var(--af-text-3);
    margin-top: 3px; font-family: var(--af-mono);
}
.af-inspect-item-summary {
    margin-top: 6px; padding-top: 6px;
    border-top: 1px dashed var(--af-border-soft);
    font-size: 11.5px; color: var(--af-text-2);
    line-height: 1.55; max-height: 100px; overflow-y: auto;
    white-space: pre-wrap; word-break: break-word;
}
```

#### 6.2.6 底部快捷操作

```
┌────────────────────────────────────────┐
│  [💬 角色对话]      [🧭 节点助手]      │
└────────────────────────────────────────┘

padding: 12px 14px
border-top: 1px solid --af-border-soft
display: flex; gap: 8px
```

每个按钮 flex 1 · height 36px · `af-btn` 样式（沿用既有）。

```css
.af-inspect-actions {
    display: flex; gap: 8px;
    padding: 12px 14px;
    border-top: 1px solid var(--af-border-soft);
    flex: none;
}
.af-inspect-action-btn {
    flex: 1; height: 36px;
    border: 1px solid var(--af-border); border-radius: var(--af-radius-sm);
    background: var(--af-bg-panel); color: var(--af-text);
    font-size: 13px; font-weight: 550;
    cursor: pointer; font-family: inherit;
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    transition: background .15s, border-color .15s;
}
.af-inspect-action-btn:hover {
    background: var(--af-bg-hover);
    border-color: var(--af-accent); color: var(--af-accent);
}
```

**点击行为**：点击后**关闭观察抽屉** + 触发对应 mode 的常驻面板会话（沿用 `openNodeActionChat`），主面板自动展开 + 切到对应 Tab。

### 6.3 触发区视觉反馈

为了让用户知道「点这里能开抽屉」，**卡头中央触发区**需要 hover 反馈：

```css
.af-nodebox-head-trigger {
    cursor: pointer;
    border-radius: 6px;
    transition: background .15s;
    margin: -4px -6px; padding: 4px 6px;  /* 扩大 hit area */
}
.af-nodebox-head-trigger:hover {
    background: var(--af-bg-hover);
}
.af-nodebox-head-trigger:hover::after {
    content: 'ⓘ';
    margin-left: 4px; font-size: 10px;
    color: var(--af-text-3);
}
```

或者**更克制方案**：只改 cursor，不加 ⓘ 图标（避免视觉噪音）。**推荐克制方案**——用户第一次点击后发现抽屉就学会了。

---

## 7. CSS 类命名清单（给工程师）

### 7.1 节点卡相关

| 类名 | 用途 | 新增/保留/修改 |
|---|---|---|
| `.af-nodebox` | 节点卡根 | 保留 |
| `.af-nodebox-head` | 卡头容器 | **修改**——布局改为 flex，包含头像+中列+徽章 |
| `.af-nodebox-avatar` | 头像容器 | **新增** |
| `.af-nodebox-avatar-img` | 头像 img（如有 URL） | **新增** |
| `.af-nodebox-head-main` | 中央列（标题+副标题+模型徽章容器） | **新增** |
| `.af-nodebox-head-trigger` | 中央触发区（开观察抽屉） | **新增** |
| `.af-nodebox-title` | 标题 | 保留 |
| `.af-nodebox-subtitle` | 副标题（角色名） | **新增** |
| `.af-nodebox-model` | 模型徽章 pill | **新增** |
| `.af-nodebox-badge` | 状态徽章 pill | **新增** |
| `.af-nodebox-badge.st-{state}` | 七态修饰符 | **新增** |
| `.af-nodebox-idx` | 序号方块 | **保留**（视觉淡化） |
| `.af-nodebox-caret` | 展开 caret | 保留 |
| `.af-nodebox-status` | 旧状态字符 | **保留**（数据底层，可 hidden） |
| `.af-nodebox-start` | L0 起点徽标 ▶ | **新增** |
| `.af-nodebox-end` | LN 终点徽标 ■ | **新增** |
| `.af-nodebox-head-sep` | 卡头与卡身分隔线 | **新增** |

### 7.2 连线 / 布局

| 类名 | 用途 | 新增/保留/修改 |
|---|---|---|
| `.af-edges` | SVG 连线容器 | 保留 |
| `.af-edge` | 单条连线 path | **新增**（带状态修饰符） |
| `.af-edge.active` `.af-edge.done` `.af-edge.failed` `.af-edge.blocked` | 状态着色 | **新增** |
| `#afArrow` | 箭头 marker（SVG defs） | **新增** |
| `.af-layout-mode` | toolbar 布局模式切换器容器 | **新增** |
| `.af-layout-mode-btn` | 切换器按钮 | **新增** |
| `.af-layout-mode-btn.active` | active 修饰 | **新增** |

### 7.3 右侧面板

| 类名 | 用途 | 新增/保留/修改 |
|---|---|---|
| `.af-chat` | 面板根 | **修改**（去 fixed/transform，改 flex 子项） |
| `.af-chat[data-state]` | 三态修饰 | **新增** |
| `.af-chat-resizer` | 拖拽手柄 | **新增** |
| `.af-chat-collapsed-bar` | 折叠窄条容器 | **新增** |
| `.af-chat-expand-btn` | 窄条展开按钮 | **新增** |
| `.af-chat-mode-dot` | 窄条 mode 状态点 | **新增** |
| `.af-chat-collapsed-icon` | 窄条底部 emoji | **新增** |
| `.af-chat-tabs` | mode Tab 行容器 | **新增** |
| `.af-chat-tab` | 单个 Tab | **新增** |
| `.af-chat-tab[data-mode]` | mode 修饰符 | **新增** |
| `.af-chat-context` | context 行 | **新增** |
| `.af-chat-context-name` | 节点名（点击滚动定位） | **新增** |
| `.af-chat-context-clear` | 解除绑定 × | **新增** |
| `.af-chat-once` | dispatch/optimize alert 行 | **新增** |
| `.af-chat-once[data-m]` | mode 修饰符 | **新增** |
| `--af-chat-w` | CSS 变量：面板宽度 | **新增** |
| `.af-app.af-resizing` | 拖拽中状态（禁 transition） | **新增** |

### 7.4 节点观察抽屉

| 类名 | 用途 | 新增/保留/修改 |
|---|---|---|
| `.af-node-inspect` | 抽屉根 | **新增** |
| `.af-node-inspect.open` | 打开态修饰 | **新增** |
| `.af-inspect-head` | 头部容器 | **新增** |
| `.af-inspect-avatar` | 头像 | **新增** |
| `.af-inspect-title` | 标题 | **新增** |
| `.af-inspect-subtitle` | 副标题行 | **新增** |
| `.af-inspect-close` | 关闭按钮 | **新增** |
| `.af-inspect-tabs` | Tab 行 | **新增** |
| `.af-inspect-tab` | 单个 Tab | **新增** |
| `.af-inspect-body` | 内容滚动区 | **新增** |
| `.af-inspect-list` | 列表容器 | **新增** |
| `.af-inspect-item` | 列表项 | **新增** |
| `.af-inspect-item-title` | 列表项标题 | **新增** |
| `.af-inspect-item-meta` | 列表项元数据 | **新增** |
| `.af-inspect-item-summary` | 摘要展开区 | **新增** |
| `.af-inspect-empty` | 空态 | **新增** |
| `.af-inspect-actions` | 底部快捷操作行 | **新增** |
| `.af-inspect-action-btn` | 快捷按钮 | **新增** |
| `.af-inspect-backdrop` | 遮罩（≤1023px 显示） | **新增** |

---

## 8. 断点适配矩阵

| 元素 / 断点 | ≥1280px | 1024-1279px | 768-1023px | <768px |
|---|---|---|---|---|
| **面板 `.af-chat`** | flex 380px 并排 · 可拖 320-560 | flex 340px 并排 · 可拖 320-480 | 默认折叠 32px · 展开 fixed 320px | 默认隐藏 · 召出 fixed 全屏 |
| **resizer** | 可见可拖 | 可见可拖 | 隐藏（折叠窄条替代） | 隐藏 |
| **折叠窄条** | 用户手动折叠后可见 | 同左 | **默认状态** | 不显示（直接 hidden） |
| **节点卡宽** | 216px | 216px | 216px | 200px |
| **节点连线** | 全显 | 全显 | 全显 · 横向可滚 | 全显 · 横向可滚 |
| **自动分层列间距** | 120px | 120px | 100px | 80px |
| **节点观察抽屉** | fixed 420px | fixed 420px | fixed 全屏 | fixed 全屏 |
| **抽屉遮罩** | 不显示 | 不显示 | 显示（点击关闭） | 显示 |
| **toolbar 布局模式切换器** | 完整显示「⚡ 自动分层 / ✋ 手动自由」 | 完整显示 | 缩写为「⚡/✋」emoji only | 缩写为 emoji only |
| **toolbar「💬 助手」召出钮** | 不显示（面板已在场） | 不显示 | 不显示 | **显示**（必须） |
| **状态徽章** | 完整文案「执行中」 | 完整文案 | 完整文案 | 缩写为单字符（●/✓/✗/⚠/○/zZ/○） |
| **模型徽章** | 完整 pill | 完整 pill | 完整 pill | 隐藏（避免拥挤） |

---

## 9. z-index 层级表（全页统一）

| 层级 | 元素 |
|---|---|
| z-auto (flex 流内) | `.af-side` / `.af-main` / `.af-chat`（桌面展开/折叠） / `.af-chat-resizer` |
| z-index 1 | `.af-edges`（SVG 连线） |
| z-index 2 | `.af-nodebox`（节点卡） |
| z-index 3 | `.af-add-fab` |
| z-index 55 | `.af-backdrop` / `.af-inspect-backdrop`（移动/平板抽屉遮罩） |
| z-index 60 | `.af-side`（移动 open 态） |
| z-index 70 | `.af-menu-btn`（移动汉堡钮） |
| z-index 75 | `.af-canvas-stale` |
| z-index 80 | `.af-chat`（平板/移动 fixed 抽屉态） |
| z-index 82 | `.af-del` 产物管理抽屉 |
| z-index 85 | `.af-node-inspect` 节点观察抽屉 |
| z-index 130 | `.af-agent-picker` 智能体选择浮层 |

**规则**：后开的高层抽屉覆盖先来者；常驻面板在 flex 流内不需要 z-index。

---

## 10. 开放问题答案（设计决策）

按 PRD §9 开放问题逐条给出设计师视角的答案：

| # | 问题 | 决策 | 理由 |
|---|---|---|---|
| 1 | 节点卡头像是否需要预制 robot SVG icon？ | **emoji 兜底** | 首版成本考虑；emoji 在 macOS/iOS 渲染质量已经足够好；SVG 预制可列入下期优化 |
| 2 | 状态徽章 zZ 是否需要呼吸动画？ | **不要动画** | zZ 表示休眠/未激活，动画反而干扰；仅执行中带脉冲（语义为「活跃」） |
| 3 | 自动分层 y 轴是否需要 ±20px 错列？ | **同一 y** | 串行拓扑视觉上一字排开更干净；错列在分支场景才有意义 |
| 4 | 观察抽屉「运行」Tab 是否显示节点级输出摘要？ | **是 · 200 字符** | 用户点进来就是要看结果；不显示摘要等于逼用户跳走 |

---

## 11. 动效规格

### 11.1 既有动效（保留）

- `af-live-pulse` 节点运行中边框脉冲 1.8s —— **改造**：将脉冲动画从边框转移到状态徽章 opacity（避免双重脉冲）
- `afBlink` streaming 光标 1s —— 保留
- `afMicPulse` 麦克风录音 1s —— 保留
- `af-anomaly-pulse` 异常徽标 1.6s —— 保留
- `afStageFlash` 画布边框闪 1.2s —— 保留 + **新增用途**：点击 context 行节点名时给对应节点也加一次类似 flash

### 11.2 新增动效

| 动画 | 时长 | 缓动 | 用在 |
|---|---|---|---|
| `afBadgePulse` | 1.8s infinite | ease-in-out | 执行中状态徽章 opacity 0.6↔1.0 |
| `afBindPop` | 200ms once | ease-out | 节点刚被绑定到会话时 scale 1→1.04→1 |
| 抽屉滑入滑出 | 220ms | ease | `.af-node-inspect` transform translateX |
| 触发自卡反馈 | 150ms | ease-out | 单击节点卡触发抽屉时，节点卡 scale 1→0.97→1（给「被点开」反馈） |

### 11.3 reduced motion

```css
@media (prefers-reduced-motion: reduce) {
    .af-nodebox-badge,
    .af-nodebox,
    .af-node-inspect,
    .af-chat,
    .af-nodebox.just-bound,
    * {
        animation: none !important;
        transition: none !important;
    }
}
```

---

## 12. 实施分阶段建议（给团队经理参考）

| 优先级 | 内容 | 验收锚点 |
|---|---|---|
| **P0** | 支柱 3 · 右侧面板三态 + resizer + Tab + context 行 | UC-A1-A8 / UC-B1-B8 |
| **P0** | 支柱 1 · 节点卡头重构（头像/副标题/模型徽章/状态徽章） | UC-N1-N?（节点视觉） |
| **P1** | 支柱 2 · 连线箭头+贝塞尔+状态着色 / toolbar 布局切换器 / autoLayout 分层 | UC-F1-F? |
| **P1** | 支柱 4 · 观察抽屉 + 3 Tab + 列表 + 快捷操作 | UC-I1-I? |
| **P2** | 触发区视觉反馈 / afBindPop 动效 / 状态徽章脉冲精细化 | 视觉细节 |
| **P3** | 移动端状态徽章单字符缩写 / 工具栏 emoji-only 压缩 | 移动适配 |

---

## 13. 给前端工程师的注意事项

1. **`hidden` 属性兜底**：flow 页照搬 chat 页加一行 `[hidden] { display: none !important; }`——一次性 alert / context 行都用 `hidden` 控制显隐，避免 class 切换闪烁。
2. **保留 `.af-chat.open` 兼容**：旧代码 / 旧测试可能依赖 `.open` class。建议展开态时**同时**加 `.open` + `data-state="expanded"`，作为 1-2 个版本内的过渡。
3. **`paintChatBoundNode` 不再依赖 `.open`**：改为读取 `data-state` 是否为 `expanded` 或 `collapsed`（即非 `hidden`），并检查 nodeKey 是否存在。
4. **CSS 变量挂载位置**：`--af-chat-w` 挂在 `.af-app` 根节点上，方便 JS 一处更新、多处生效。
5. **媒体查询归并**：删除/合并既有 `@media (max-width: 900px)` 中的 `.af-chat` 规则；按四档重写。**注意：900 是既有侧栏汉堡断点，不能动**。
6. **拖拽 resizer 时不要触发节点拖拽**：`.af-chat-resizer` `mousedown` 时 `stopPropagation` + `preventDefault`，防止 stage 的全局 mousemove 监听器误判。
7. **拖拽期间禁 transition**：mousemove 时给 `.af-app` 加 `.af-resizing` class 禁用所有 `transition`（避免拖动卡顿）+ `user-select:none` 防止文本被选中。鼠标松开移除。
8. **节点卡头部重构不动事件**：`buildNodeCard` 头部 DOM 生成可以改，但**事件绑定（拖拽/双击/展开/按钮）保持现状**——避免破坏既有交互。
9. **状态徽章与 `.af-nodebox-status` 并存**：旧 `.af-nodebox-status` 字符可以 `hidden` 或视觉淡化保留，**不要删除 DOM**——它可能仍被 is-live-running 判定逻辑使用。
10. **执行中脉冲迁移**：把脉冲动画从 `.af-nodebox.is-live-running` 的边框转移到 `.af-nodebox-badge.st-running` 的 opacity；但**保留 is-live-running 的边框高亮**（去除动画，仅保留静态 border）。
11. **单击 vs 双击判定**：卡头中央触发区单击 → 250ms 延迟开抽屉；若 250ms 内发生第二次点击则视为双击，取消抽屉 + 触发 expanded。**推荐方案**：限定触发区域，避开操作按钮/输入框/caret/状态徽章等已有交互点。
12. **观察抽屉打开时不要阻止画布交互**：抽屉 fixed 右侧，左侧画布仍应可点击/拖拽。抽屉遮罩仅在 ≤1023px 显示。
13. **dark theme only**：本页无 light theme 切换，所有颜色硬编码到 token，不做媒体查询 `prefers-color-scheme`。
14. **reduced motion**：所有新增动画（`afBadgePulse` / `afBindPop` / 抽屉滑动）必须放在 `@media (prefers-reduced-motion: reduce)` 媒体查询禁用列表里。
15. **观察抽屉数据源**：sessions/deliverables/runs 三个接口前端拉取后按 node_key 客户端过滤——后端契约不变。
16. **toolbar 切换器**：新增加在 `.af-spacer` 后，与既有「体检/AI 生成/自动排列/复制/导出/导入/分享/链接安装/产物管理」按钮同一行（toolbar 已 flex-wrap，宽度不够自然换行）。

---

## 14. 验收映射速查

| ACCEPTANCE 用例段 | 本设计稿章节 |
|---|---|
| A · 布局与默认状态（面板） | §1.1 / §5.1 / §5.6 / §5.7 |
| B · mode Tab 与切换 | §5.3 / §5.4 / §5.5 |
| C · 会话行为 | §5.2 内部布局（沿用既有） |
| D · 边界与异常 | §6.1 / §8 矩阵 |
| E · 响应式断点 | §8 矩阵 |
| F · 兼容与回归 | §13 注意事项 |
| N · 节点卡视觉（新增） | §3 |
| F · 流向分层（新增） | §4 |
| I · 节点观察抽屉（新增） | §6 |
| R · 旧功能零删减回归 | §0 / §13 |

---

**文档结束。** 工程实施时如有视觉模糊点，请先回看本稿 §2 的 token 表 + §7 的类命名清单，再对照 PRD §4 四大支柱的元素清单，最后才是自由发挥。零删减红线是全篇最高优先级。
