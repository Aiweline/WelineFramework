# 站点接入检查表（建自动化前必做）

> 配合 `SKILL.md` §2 A 段使用。目标：把「运营某个站点」落成一站一套可回查的
> `config.json` + 站级 playbook + LaunchAgent。

---

## 1. 前置确认（缺一项就停）

| # | 检查 | 命令 / 来源 |
|---|------|-------------|
| 1 | 站点能在 registry 唯一匹配 | `python3 ~/OPC/scripts/_opc_resolve_site_root.py "<站点>"` |
| 2 | `local_path` 存在且 `opc/` 可写 | `test -w "<local_path>/opc"` |
| 3 | 站柜约束已读 | `{local_path}/README.md`、`server.md`、registry `constraints` |
| 4 | 技术栈已确认 | 站柜 README / `server.md`；Weline 站看 `app/code/Weline/Blog` 是否启用 |
| 5 | 发布通道已确认 | 见 §3 适配器表 |
| 6 | GSC/GA4 资源已确认（可用 `missing`） | 见 §4 |
| 7 | 外部 Chrome 已登录且身份符合站规 | 见 §5 |
| 8 | 时间/模式与用户确认（默认 09:00 · formal；registry `default_mode: simulate` 的站必须**先问用户**是否改正式） | 用户口令 + registry |

**禁止**：凭会话记忆绑定域名/主机/后台；禁止猜 local_path；禁止把密码、Cookie、API Key 写进 config 或任何产物。

---

## 2. `{local_path}/opc/daily-ops/config.json`（机器权威）

**优先用脚手架生成**：

```bash
~/.cursor/plugins/local/my-opc-os/scripts/new-site-daily-ops.py \
  --site <slug|域名> --url https://<站点> [--local-path <path>] \
  [--stack weline_blog] [--adapter weline_blog] [--time 09:00] [--mode formal] \
  [--gsc-resource "sc-domain:<域名>"] [--ga4-host <主机>] [--dry-run]
```

字段说明：

| 字段 | 必填 | 说明 |
|------|------|------|
| `version` | ✅ | 固定 `1` |
| `slug` | ✅ | registry 的 slug（小写） |
| `name` | ✅ | 人读站名 |
| `site` | ✅ | 主机（如 `www.changanhanfu.com`） |
| `url` | ✅ | 公网 URL（含 https） |
| `local_path` | ✅ | 站点柜绝对路径 |
| `timezone` | ✅ | 默认 `Asia/Shanghai` |
| `mode` | ✅ | `formal`（默认，用户已授权每日发布；registry=simulate 的站须先经用户确认）或 `simulate`（只草稿+提案，禁发布/禁改站） |
| `schedule` | ✅ | `{hour, minute, weekdays:[1..7]}`；`weekdays` 缺省=每天 |
| `daily` | ✅ | `{pain_points:5, posts:5, min_words:900, languages:"site_defaults"}` |
| `stack` | ✅ | `weline_blog` / `wordpress` / `custom` |
| `publish` | ✅ | `{adapter, entry, identity, notes}`；adapter 见 §3 |
| `data_sources` | ✅ | `{gsc_resource, ga4_property_host, require_browser:true, gsc_lag_days:3, provisional}`；脚手架推导值 `provisional=true`，确认不了写 `null` |
| `authorization` | ✅ | 用户授权范围（见下） |
| `authorization.daily_social_publish` | ✅ | boolean，**默认 `false`**（fail-closed）；只有 `true` 才允许社媒外发，`false` 时社媒工作流只产缺失项清单 |
| `coordination.daily_social_label` | ⬜ | 该站社媒 LaunchAgent label（如 `com.weline.opc.hanfu-daily-social`）；无社媒任务写 `null` |
| `coordination.daily_social_time` | ⬜ | 社媒触发时刻（如 `09:00`）；与本站 `schedule` 抢同一 Chrome 时须错开 |
| `evidence` | ✅ | `{require_gate_before_site_change:true, onsite_first:true, offsite_fallback:true}` |
| `constraints` | ✅ | 站柜硬约束数组（原样抄） |
| `playbook` | ✅ | 站内 playbook 相对路径（默认 `opc/playbooks/site-daily-ops.md`） |
| `agent_workspace` | ✅ | cursor-agent 工作区：Weline 站=框架仓根；其它=站点根 |
| `report_dir` | ✅ | 默认 `opc/reports` |
| `dispatch_dir` | ✅ | 默认 `opc/dispatch` |
| `notify` | ⬜ | 预留（默认关闭，禁止自动私信/邮件） |

示例（示意，字段按实际站点替换）：

```json
{
  "version": 1,
  "slug": "example",
  "name": "Example Site",
  "site": "www.example.com",
  "url": "https://www.example.com",
  "local_path": "/Users/weline/Project/Official/框架/websites/example.com",
  "timezone": "Asia/Shanghai",
  "mode": "formal",
  "schedule": { "hour": 9, "minute": 0, "weekdays": [1, 2, 3, 4, 5, 6, 7] },
  "daily": { "pain_points": 5, "posts": 5, "min_words": 900, "languages": "site_defaults" },
  "stack": "weline_blog",
  "publish": {
    "adapter": "weline_blog",
    "entry": "https://www.example.com/admin",
    "identity": "站点后台管理员（登录态，不落盘）",
    "notes": "BlogPostAdminService；slug 用英文 kebab-case；默认站全部语种"
  },
  "data_sources": {
    "gsc_resource": "sc-domain:example.com",
    "ga4_property_host": "www.example.com",
    "require_browser": true,
    "gsc_lag_days": 3
  },
  "authorization": {
    "daily_blog_publish": true,
    "content_level_optimize_after_gate": true,
    "external_social_email_paid": false,
    "framework_code_changes": "forbidden_opc_handoff_r_obc_pm",
    "user_authorized_at": "2026-10-23",
    "user_quote": "运营某个站点：每天更新 5 个博客；所有修改都需要数据支撑"
  },
  "evidence": { "require_gate_before_site_change": true, "onsite_first": true, "offsite_fallback": true },
  "constraints": ["theme_only", "no_framework_code_from_opc"],
  "playbook": "opc/playbooks/site-daily-ops.md",
  "agent_workspace": "/Users/weline/Project/Official/框架",
  "report_dir": "opc/reports",
  "dispatch_dir": "opc/dispatch",
  "notify": { "enabled": false }
}
```

校验：

```bash
python3 -c "import json;json.load(open('<local_path>/opc/daily-ops/config.json'));print('config.json valid')"
```

### 2.1 社媒配置 `{local_path}/opc/daily-social/config.json`

每日社媒发布（工作流 `site-daily-social`）的机器权威。**只有 `authorization.daily_social_publish === true`
才外发**；否则只产缺失项清单，`status.json` 的 `blocked[]` 写原因。

```json
{
  "version": 1,
  "slug": "example",
  "site": "www.example.com",
  "url": "https://www.example.com",
  "local_path": "/path/to/websites/example.com",
  "mode": "formal",
  "platforms": ["youtube", "x"],
  "provisional": true,
  "schedule": { "time": "09:00", "retry_time": "12:00", "timezone": "Asia/Shanghai" },
  "authorization": {
    "daily_social_publish": true,
    "user_authorized_at": "2026-10-23",
    "user_quote": "<用户授权原话；查不到就写 playbook_v2_authorized_daily_publish>"
  },
  "publish": {
    "adapter": "ego_browser",
    "playbook": "opc/playbooks/daily-social-publish.md",
    "runner": "/Users/weline/OPC/scripts/<slug>-daily-social.sh"
  },
  "credentials_ref": "credentials/social-accounts.md",
  "report_dir": "opc/reports",
  "dispatch_dir": "opc/dispatch"
}
```

| 字段 | 说明 |
|------|------|
| `platforms` | 已核实官方渠道；不确定时只填确定项 + `"provisional": true`，禁编造账号名 |
| `publish.adapter` | `ego_browser`（默认，唯一执行通道：ego 直接操作官方渠道）或 `site_playbook`（站级 playbook 只定内容规范/渠道清单）；`postiz` 已停用（2026-11-02 用户：Postiz 不需要） |
| `publish.runner` | 该站已有 runner 绝对路径；有则复用，**不新开第二套定时** |
| `credentials_ref` | 只写路径，值不入本文件 |
| 运行目录 | `{local_path}/opc/dispatch/daily-social-{yyyymmdd}/`；历史 `hanfu-daily-social-<yyyymmdd>` 存在则复用 |

**禁止**：缺凭证时猜值或以占位符冒充已配置——缺就写 `missing` 并列入 `missing_credentials[]`；
密钥只进 `credentials/`（已 `gitignore`）或 `sites/<slug>.env`，不写进本文件、产物与报告。

校验：

```bash
python3 -c "import json;json.load(open('<local_path>/opc/daily-social/config.json'));print('daily-social config.json valid')"
```

---

## 3. 发布适配器（按站点栈选一个）

| adapter | 适用 | 执行路径 | 验收 |
|---------|------|----------|------|
| `weline_blog` | Weline 框架站（changanhanfu / playinginchina / aiweline / daocharms / grocery） | 必读 `app/code/Weline/Blog/doc/ai/skills/weline-blog-article/SKILL.md` + `dev/ai-command/blog/新建文章.md`；`BlogPostAdminService` 写入；分类 `BlogCategoryAdminService`；默认站全部语种；禁止重图；来源表必落 | 公开 URL `/blog/{slug}` 200 + 标题/正文可见 + canonical 正确 |
| `wordpress` | WordPress 站（如 fcdcmotor） | 优先 WP REST（application password 只从 `credentials/` 读，不落产物）；或已登录后台浏览器；只发文章，不动插件/主题代码 | 公开 permalink 200 + 标题可见；分类/标签正确 |
| `custom` | 其它栈 | 读站柜 `opc/playbooks/` 已有发布手册；没有则建单时标 `publish=missing`，日报只能出草稿 | 同上 |

**通用发布纪律**：

1. 每篇发布前查重（slug/标题/近 7 天已发），同题不重复发。
2. 发布失败 → 写 `blocked` + 具体错误；禁止把草稿当已发布。
3. 5 篇必须分属 P1 的 5 个不同痛点，禁止同题拆 5 篇。
4. 内容质量门禁见 `weline-blog-article`：来源可查、去 AI 套话、无零宽字符、无重图。

---

## 4. 数据源接入（GSC / GA4）

- **GSC 资源**：已登录 Chrome 打开 `https://search.google.com/search-console`，核对资源名与站点主机一致；
  记录为 `sc-domain:<域名>`（域属性）或 `https://<主机>/`（URL 前缀）。多个资源时取与该站匹配的那一个。
- **GA4 资源**：同一 Google 账号；`admin.google.com/analytics` 或 GA4 界面里 host 匹配的媒体资源。
- **日常窗口**（写进 playbook）：昨日（若 GSC 未出，用最近完整日）+ 近 7 天 vs 前 7 天 + 近 28 天基线。
  GSC 有 **2–3 天延迟**，不得把「昨天没数据」当 0；必须标 `gsc_lag_days` 与窗口日期。
- **取不到**：`coverage=missing` + 原因（Chrome 未运行 / 未登录 / 无权限 / 资源不存在），
  优化阶段改走站外取证（`offsite_signals.json`），仍不足 → `need_more_data`。
- **禁止**：把模型记忆当 GSC/GA4 数字；把看板旧截图当本轮数据；编造 UV/CTR/排名。
- `provisional=true` 的推导值只用于建单；首轮必须在浏览器核验资源属于本站，否则改 config 或标 `missing`。

---

## 5. 浏览器预检（外部 Chrome）

1. 外部 Chrome 是否在运行：`pgrep -x "Google Chrome"`（runner 已预检并写入 prompt）。
2. 读 `~/.cursor/chrome-devtools-grant.json`：`owner_pid` 存活 + `socket` 存在 → **只复用** MCP `user-chrome-devtools`；否则用启动器 `chrome-devtools`（MCP 已配置为 `chrome-devtools-reuse.mjs`）。
3. 核验登录身份（页内账号指示）；站规要求特定账号时（如 FCDC 的 Gmail）必须一致。
4. 操作纪律：`select_page(bringToFront=false)`；禁 `osascript activate`；禁 Cookie 读取；失败记 blocker，不改走 CDP。
5. 站点标签页按需新开，结束只关自己开的页；不抢用户当前标签。

---

## 6. 登记与安装

```bash
# 1) 生成 config.json / playbook（本检查表 §2 + SKILL.md §2）
# 2) 安装（先 --dry-run；预览值==真装值，不写 config）
~/.cursor/plugins/local/my-opc-os/scripts/install-site-daily-ops-launchd.sh install --site <slug> --dry-run

# 3) 正式安装（--mode simulate 会同步关闭发布授权；--mode formal 不会自动打开发布权）
~/.cursor/plugins/local/my-opc-os/scripts/install-site-daily-ops-launchd.sh install --site <slug> --time 09:00 --mode formal

# 4) 查看
~/.cursor/plugins/local/my-opc-os/scripts/install-site-daily-ops-launchd.sh status --site <slug>
~/.cursor/plugins/local/my-opc-os/scripts/install-site-daily-ops-launchd.sh list

# 5) 试跑（默认到此为止；不发布、不写 status、不调 agent）
~/OPC/scripts/site-daily-ops.sh --site <slug> --preflight
~/OPC/scripts/site-daily-ops.sh --site <slug> --dry-run

# 6) 正式首轮（仅用户显式确认后）
~/OPC/scripts/site-daily-ops.sh --site <slug>   # 或 launchctl kickstart -k gui/$(id -u)/com.weline.opc.site-daily-ops.<slug>
```

> **2026-10-23 用户明确**：本技能 = 建自动化 + **试跑**；正式首轮（会发布/改站）必须用户显式确认。
> 用户未说明的参数（时间/模式/篇数/语种等）先问、让其选择或填写（SKILL.md §2 A1.5），禁止默认定死后直接正式执行。

安装后检查：

```bash
ls -l ~/Library/LaunchAgents/com.weline.opc.site-daily-ops.<slug>.plist
launchctl print "gui/$(id -u)/com.weline.opc.site-daily-ops.<slug>" | head -20
python3 -c "import json;d=json.load(open('$HOME/OPC/sites/daily-ops-schedules.json'));print(json.dumps(d.get('schedules',{}).get('<slug>'),ensure_ascii=False,indent=2))"
```

---

## 7. 回滚 / 卸载

```bash
# 暂停（保留 plist 时可 launchctl bootout；彻底移除排程用 uninstall）
install-site-daily-ops-launchd.sh uninstall --site <slug>
```

- 卸载只删 plist + 注册表条目；**不删**站内 `opc/` 任何产物（审计留痕）。
- runner 被强杀导致 watch 停在 `paused=true`：`site-daily-ops.sh --site <slug> --resume-watch` 恢复（不跑 agent）。
- 已发布博客由站点后台/数据库自行处理，OPC 不自动删内容。

---

## 8. 多站注意

- 一站一 `config.json`、一 playbook、一 `com.weline.opc.site-daily-ops.<slug>`、一 run 目录；
  禁止多站共用一个 run_id。
- `StartCalendarInterval` 按**系统时区**触发；config.timezone 与系统不一致时 installer 会 WARN。
- runner 单飞锁按 slug 隔离；同站同日只跑一次。
- **同一 Chrome 并发**：日常 runner 不抢月度报告全局锁（`~/OPC/scripts/gsc-chrome-lock.py`），
  以免长任务占锁；多站同时到点时**把时间错开 10–15 分钟**（`install --time HH:MM`）；
  禁止多个 agent 同时操作同一 Chrome。（simulate 也会做只读数据阶段，不能当并发规避手段。）
- 月报（`monthly-site-search-report.sh`）仍按自己的全局锁串行，两者互不代理。
