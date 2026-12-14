# ego-browser 硬规则（OPC 唯一浏览器通道）

> **OPC 默认浏览器 = ego lite**。它是 Chrome 的影子，专为智能体设计——能复用用户已登录的会话，同时不抢 OS 焦点。
> 本文件覆盖**账户同步、备份禁令、磁盘卫生**三条硬规则。其它 ego 操作细节看 `~/.agents/skills/ego-browser/SKILL.md` 与 `ego-browser skill` 输出。

---

## 1. 用前必读（硬）

每次开工 ego 任务**第一件事**：

```bash
ego-browser skill
```

或读 `~/.agents/skills/ego-browser/SKILL.md`。**禁止凭印象猜 API**——它跟 Playwright 像但不是。
调用方式：**stdin 喂 JS 脚本**——`echo '<script>' | ego-browser nodejs` 或 `ego-browser nodejs < script.js`。
入口 `const task = await taskSpace("任务名")`，结束 `await task.finish({ keep: [] })`。

---

## 2. Chrome 账户同步规则（用前必同步，但只同步需要的）

### 2.1 同步 = `ego-browser import`

官方机制就是 import 命令。**首次接入 ego / 新增 Chrome 账号后**，跑：

```bash
# 探查可用 profiles
ego-browser import list

# 同步指定 profile（例：Default = zhentianzhidi@gmail.com 主账号）
ego-browser import --browser chrome --profile Default --no-default
```

**关键 flag**：
- `--no-default` —— 不设 ego 为系统默认浏览器（避免污染用户习惯）
- **禁止 `--clear-existing-profiles`** —— 会清空所有已导入 profile，诱发重复 import 暴涨磁盘

### 2.2 同步范围白名单（硬）

**只同步实际运营要用的账号**。OPC 当前授权：

| Chrome profile | 用途 | 同步状态 |
|---|---|---|
| `Default` | zhentianzhidi@gmail.com 主账号 / GSC / GA4 / 主社媒 | **已授权同步** |
| 其它（印度/集光/娟/正江等运营号） | 站点矩阵运营 | **按需逐个点名才同步** |

**禁止**：一次性 `--profile Default "Profile 1" "Profile 10" ...` 全量导入——那是磁盘灾难。

### 2.3 同步时机

- **每任务开工前**：判断本次运营要哪个身份，对照上表确认已同步
- **缺哪个补哪个**：用 `import list` 对照源 Chrome，缺谁补谁
- **不重复同步**：已 import 的 profile 会增量更新，不需要每次跑

---

## 3. 备份禁令（硬 · 防存储暴涨）

### 3.1 现状（2026-11-27 实测）

`~/Library/Application Support/Citro Labs/ego lite/` **已 9.2G**：
```
Profile 16   3.3G   ← 最大
Profile 1    3.2G
Profile 18   1.2G
Profile 1036 606M
Profile 998  509M
```

每个 profile 是完整 Chromium 数据（cookies + 缓存 + 扩展 + 历史 + 下载 + 本地存储）。profile 一多磁盘炸。

### 3.2 三禁

1. **禁止 ego 自动备份**：经查 ego **没有自动备份/云同步机制**（只有 Chromium 内核几 KB 的 Local State 备份 `.offline-scrub-backup` / `.reap-backup`，不占空间）。**但这不等于可以放任**——存储暴涨的真凶是 profile 无序膨胀，不是备份。
2. **禁止 ego-browser 外部复制 profile 当备份**：禁止 `cp -r "Profile X"` 或 tar 打包到 ego 数据目录之外的所谓「备份」——备份了反正没人还原，纯浪费盘。
3. **禁止无限堆积 cache**：每个 profile 的 cache/code_cache/GPUCache 是大头。**每个运营 run 结束**，允许且建议清 cache（保留 cookies/login state）：

```bash
# 在 ego 完全退出后执行
cd ~/Library/Application\ Support/Citro\ Labs/ego\ lite/
find Profile\ * -type d \( -name "Cache" -o -name "Code Cache" -o -name "GPUCache" -o -name "Service Worker/CacheStorage" \) -prune -exec rm -rf {} + 2>/dev/null
```

### 3.3 磁盘水位告警

每周/每运营 run 检查一次：

```bash
du -sh ~/Library/Application\ Support/Citro\ Labs/ego\ lite/
```

- **> 5G** → 触发 cache 清理（如上）
- **> 10G** → 排查是否有闲置 profile 可整目录删除（先核对不再用，再 `rm -rf "Profile N"`）

---

## 4. ego vs chrome-devtools-mcp 分工

| 通道 | 用途 | 何时用 |
|---|---|---|
| **ego-browser** | OPC 默认 | 社媒发布、电商后台、GSC/GA4 操作、SEO 站点仿用户访问、任何需要登录态的自动化 |
| `user-chrome-devtools` MCP | 已弃用为默认 | 仅遗留契约引用（见 `browser-chrome-devtools.md`） |
| `cursor-ide-browser` | 本机 dev | 工程验收，不抢焦点 |

---

## 5. 任务结束收口（硬）

每次 ego 任务结束必须 `finish`：

```js
const task = await taskSpace(SPACE_ID);
await task.finish({ keep: [] });   // 默认全关
// 例外（用户明确要保留某页）：keep: ["p2"]
```

`keep` 滥用会留 tab 积缓存——只在用户明确要 retained page 时才用。

---

## 6. 失败 / 阻塞处理

- ego 未安装 / `skill` 报 unknown → 读 `~/.agents/skills/ego-browser/references/install.md`
- 用户手动接管控件（登录、CAPTCHA、2FA）→ `await task.handOff()`，结束回合，交接用户
- `finish` 后被 claim → 用 `takeOverTaskSpace(SPACE_ID)` 恢复；不要再开新空间
- 禁止 `puppeteer.connect`、禁止直连 `9222`、禁止 AppleScript activate——这些都会抢焦点/弹授权

---

## 7. 在 weline-opc 调度契约中的位置

- `automation.yaml` events：`on: user_says_社媒发布` → `skill: ego-browser` → `workflow: site-daily-social` → `publish_channel: ego_browser`
- `orchestration.md` §2 内容分发状态机第 6 步：ego-browser 发布执行，**必须 human-in-the-loop 显式 yes**
- `role-tree.yaml` R_social_publish：ego_doctor → ego_recall → ego_run → 收口 `keep:false`

---

## 8. 反爬与人味操作（硬 · 2026-12-04 用户指定）

强风控站点（X / Pinterest / Instagram / Bluesky / Facebook）会校验事件是否 `isTrusted`。`page.evaluate()` 里 `el.click()`、`dispatchEvent(new MouseEvent())` 是合成事件，页面上看起来「点了」，平台风控直接判定机器操作——典型症状：按钮点了不启用、视频上传卡 progress=0、提交后无响应。

**必须这样操作：**

1. **点击只走 ego 真实指针 API**：`page.click(selector)` / `page.click("@ref")` / `page.mouse.click(x, y)`。找不到元素先 `page.snapshot()` 取 ref；需要坐标先 `page.screenshot()` 看图再点。
2. **输入只走真实键盘**：`page.fill()`，或先真实 `click` 聚焦再 `keyboard.type()` / `insertText()` / `paste()`。富文本编辑器（Reels / DraftJS / Pinterest 描述）用 click + `ControlOrMeta+a` +（必要时 Backspace）+ insertText。
3. **禁止在 evaluate 里写页面**：不写 `input.value` / `innerText` / `textContent`，不调用 `.click()` / `dispatchEvent()` / `form.submit()`。`page.evaluate()` 只用来**只读取值**（读状态、文本、链接、登录态）。
4. **滚动走 `page.mouse.wheel()`**；`click/fill` 会自动把目标滚入视野，不用 `window.scrollTo`。
5. **动作之间有可见状态就 `waitForSelector` / `waitForFunction`**，不要 0ms 连续点击。
6. **同一元素 evaluate 点击无反应、真实 `page.click()` 能推进** → 判定该站校验 `isTrusted`，改真实点击重试一次；仍失败按 5 种状态记账，不再用 evaluate 硬点。
7. **禁止 `page.cdp("Runtime.enable")`**：ego 的 Page session 默认隐藏 console、站点无法检测 CDP；打开 Runtime 会重新暴露（`egoAutomated.disable` 同）。除 `DOM.setFileInputFiles` 上传文件外不开 raw CDP。
8. **验证码 / 人机挑战 / 二次验证一律停手**：`task.handOff()` 或记「待用户操作」+ 用户需做的一步，不尝试绕过。

---

## 9. ego API 实测口径（2026-12-09 补 · 与 §8 同硬）

1. **`page.waitForEvent` 只支持 `popup` / `download`**：不支持 `filechooser`。文件上传统一 CDP：`DOM.getDocument{depth:-1}` → `DOM.querySelectorAll('input[type=file]')` → 取**最后一个** nodeId → `DOM.setFileInputFiles{nodeId, files:[绝对路径]}`。
2. **选择器语法**：禁逗号分隔多选择器（直接报 Invalid locator）；`:has-text()` 必须末段；优先 `css:<单个选择器>`、`text="..."`；再不行 `page.snapshot()` 取 `@ref`，或 evaluate 读矩形后 `page.mouse.click(x,y)`。
3. **`page.goto` 超时 ≠ 页面不可用**：`PageNavigationTimeoutError` 后 catch，`waitForLoadState('load', {timeout:20000})`，继续操作。
4. **网络取证（不开 `Runtime.enable`）**：`page.cdp("Network.enable")` → 执行真实操作 → `page.events()` 取本轮缓冲 CDP 事件 → 按 URL 找 `Network.responseReceived` → `page.cdp("Network.getResponseBody", {requestId})` 读响应体原文。用于判定「上传/提交到底成没成」。
5. **taskSpace 用名字不用数字 id**（数字 id 会随任务结束失效）；页面 label 用 `task.pages()` 实时取，勿硬编码 `p2`。
6. 各渠道实测配方（Pinterest / Instagram / Bluesky / X 的 2026-12-09 验证结论）见站点 playbook `opc/playbooks/daily-social-publish.md` §7.3 第 9–13 条。
