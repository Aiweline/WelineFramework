---
name: opc-site-autopilot
description: >-
  站点自动运营 · 定时任务创建器。口令「运营某个站点」/「运营 <站点名|域名|slug>」/
  「自动运营 <站点>」/「每天更新 5 篇博客」/「站点自动运营」：把一个站点接成每天定时的
  OPC 运营任务（launchd + runner + 站级 playbook + config），每日按 site-daily-ops 工作流
  由 OPC 按阶段派真子智能体执行：需求挖掘 5 个用户痛点 → 发布 5 篇博客 → 读浏览器
  GSC/GA4 分析 → 有数据启发才优化 → 当日运营需求复核 vs 站点 → 数据支撑的改站评估 → 报告。
  所有改站必须过证据门禁；禁造数、禁无依据改站、禁自动外部社媒/邮件/付费（站级已授权的每日社媒定时发布除外）。
  Use when user says 运营某个站点, 运营某站, 给网站做自动运营, 建每日运营定时任务,
  daily site autopilot, site daily ops.
---

# 站点自动运营 · 定时任务创建器

> **本技能做三件事**：
> 1. **建站点运营自动化**：把「运营某个站点」变成一个每天定时执行的 OPC 任务（每站一套 config + playbook + LaunchAgent）。
> 2. **建或登记每日社媒发布**：按站级 `opc/daily-social/config.json` 接入（或登记已有 runner/label），
>    社媒走 `site-daily-social` 工作流，不并入站内博客阶段。
> 3. **定义每日跑法**：站内博客按 `site-daily-ops` 工作流、社媒按 `site-daily-social` 工作流，
>    同日由 OPC 分别调度，OPC 全员真子智能体执行：
>    **需求挖掘 → 5 篇博客 → GSC/GA4 分析 → 有据优化 → 当日需求复核 → 数据支撑的改站评估 → 收口**
>    （社媒侧：**当日选题 → 文案/配图 → 按渠道发布 → 公开页核验 → 监督 → 收口**）。
>
> **权威**：本文件 + `references/` + `skills/my-opc-os/references/workflows/site-daily-ops.yaml`
> + `skills/my-opc-os/references/workflows/site-daily-social.yaml`。
> 站级细节以 `{local_path}/opc/playbooks/site-daily-ops.md` 与
> `{local_path}/opc/playbooks/daily-social-publish.md` 为准。

---

## 0. 口令（命中即执行）

用户说以下任一，立即 Read 本文件全文再动（不要跳过）：

- `运营某个站点` / `运营 <站点名|域名|slug>` / `运营这个网站`
- 注意：`mode=simulate` 只产草稿与提案，不发布不改站
- `自动运营 <站点>` / `每天运营 <站点>` / `给 <站点> 建自动化`
- `每天更新 5 篇博客` / `每日 5 篇博客` / `每日博客运营`
- `站点自动运营` / `site autopilot` / `daily site ops`

若未点名站点：先问「哪个站？」（从 `~/OPC/sites/registry.md` 给候选），不要猜。

> **默认语义（2026-10-23 用户明确）**：口令 `运营 <站点>` = **建自动化 + 试跑一次**；
> **试跑 ≠ 正式跑**：试跑只做 `--preflight` / `--dry-run`（+ 只读校验），不发布、不改站、不写 status、不调 agent。
> **正式首轮（会发布/改站）必须用户显式确认**（如「现在正式跑一轮」「明天按说明开始」）；
> 用户未确认 → 只建自动化 + 试跑 + 报告，不得直接 `site-daily-ops.sh --site <slug>` 正式执行。

> **口令范围（2026-11-02）**：`运营某站` = 站内博客闭环 **+**（已授权时）社媒闭环。
> 两个工作流同日由 OPC 调度（站内 = `site-daily-ops`；社媒 = `site-daily-social`），社媒不并入博客阶段；
> 社媒外发权只在 `{local_path}/opc/daily-social/config.json` 的 `authorization.daily_social_publish=true` 时生效，
> 否则只产缺失项清单。接入社媒见 §2 A7。

---

## 1. 动手前硬读（按顺序，不凭记忆）

1. `skills/my-opc-os/SKILL.md`（调度合同）+ `references/workflows/site-daily-ops.yaml`（每日工作流）
2. `references/supervisor-5min.md` + `site-optimize-evidence-gate.md` + `browser-chrome-devtools.md` + `evidence-real-web.md`
   + `my-opc-os/references/site-persona.md`（网站画像模板与生成规范——每日运营 P0 必读）
3. 本技能 `references/site-daily-ops-setup.md`（接入检查表 + 站点适配器 + config 字段）
4. 本技能 `references/site-daily-ops-playbook.md`（站级 playbook 模板）
5. 站柜：`{local_path}/opc/daily-ops/config.json`、`{local_path}/opc/playbooks/site-daily-ops.md`、
   `{local_path}/opc/site-persona.md`（网站画像，缺失则 P0b 生成）、`{local_path}/README.md` 的约束

---

## 2. A 段：建自动化（首次「运营某个站点」）

### A1 解析站点（唯一匹配，不猜）

```bash
python3 ~/OPC/scripts/_opc_resolve_site_root.py "<站点>"
```

- 从 `~/OPC/sites/registry.md` 按 slug / 域名 / local_path 唯一匹配；命中后读出该站 `constraints` / `default_mode` / `url`。
- resolver 失败（如输入带 `www.`）时：按 registry 的 `url` / `slug` / `local_path` **人工唯一匹配**；仍对不上才问用户，禁止猜路径。
- 不在 registry：**停下问用户**要 `local_path` + 发布通道 + 站点约束；登记（`site-operate` 的 `SO_REGISTER`）后再继续。
- 站点约束原样进 config，任何阶段不得违反（如 `theme-only`、`no_framework_code_from_opc`、`chrome_profile_Weline_only`）。
- **registry `default_mode: simulate` 的站（如 playinginchina / fcdcmotor）：禁止直接当 formal 装。**
  必须先问用户：「该站登记为 simulate，是否改为每日正式发布（发 5 篇 + 有据优化）？」
  用户确认后才 `--mode formal`（config 会记 `registry_default_mode_overridden=true`）；
  未确认 → `--mode simulate`（只草稿 + 提案）。

### A1.5 参数确认（用户未说明 = 先问/让用户填，禁止默认定死）

口令通常只给站点名，**下列参数若用户没说明，不得自行决定后直接落盘/安装**；先一次性列给用户（带推荐值）让其选择或填写：

| 参数 | 推荐值（示例） | 说明 |
|------|----------------|------|
| 排程时间 / 时区 | `09:00` · `Asia/Shanghai` | 与既有自动化抢同一 Chrome 时说明冲突并建议错开（如 10:30/15:30） |
| 模式 | `formal`（正式发布）/ `simulate`（只草稿+提案） | registry `default_mode` 只是建议；**正式发布必须用户明确** |
| 每日篇数 / 痛点 | `5` / `5` | 低于 3 篇须用户书面确认 |
| 每篇最小字数 / 语种 | `900` / 站点双语（如 zh_Hans_CN+en_US） | 全语种成本高，先确认范围 |
| 发布通道 | `weline_blog` / `wordpress` / `custom` | 需站柜已证实可用，否则标 `publish=missing` |
| 数据源 | GSC 资源 + GA4 属性 | 取不到写 `missing`，不猜 |
| 站点约束 | registry `constraints` 原样 | 任何阶段不得违反 |
| 首轮 | **试跑**（默认）/ 用户明确要求正式跑 | 未回答按试跑，不正式执行 |

- 用户已说明的参数：**按其说明**，不改写、不"优化"。
- 用户未说明且未回复：只做**只读解析 + `--dry-run` 预览**，不写 config、不装 LaunchAgent、不跑正式。
- 用户明确说「就用默认 / 你定」：才可按推荐值落盘，并在 config `authorization.user_approved_defaults=true` 记录。

### A2 站点接入检查（写 config）

**优先用脚手架（确定性、可复核；会自动读 registry 的 url/constraints 并实例化 playbook）**：

```bash
~/.cursor/plugins/local/my-opc-os/scripts/new-site-daily-ops.py \
  --site <slug|域名> --url https://<站点> \
  [--local-path <path>] [--name "<站名>"] [--mode formal] [--time 09:00] \
  [--stack weline_blog|wordpress|custom] [--adapter <adapter>] \
  [--gsc-resource "sc-domain:<域名>"] [--ga4-host <主机>] \
  [--constraints "a,b"] [--dry-run]
```

它会写 `{local_path}/opc/daily-ops/config.json` + 实例化
`{local_path}/opc/playbooks/site-daily-ops.md`（已无 `{{}}` 残留），并打印下一步命令。
`--dry-run` 只打印；已存在文件默认不覆盖（`--force` 才覆盖）。

脚手架缺省不能替你判断的（会写成 `provisional=true`，**首轮必须在浏览器核验**）：
GSC 资源、GA4 资源、发布适配器细节。也可先按 `references/site-daily-ops-setup.md` §2 手写，
再逐项确认（确认不了的写 `missing`，**禁止编造**）：

| 项 | 怎么取 | 缺了怎么办 |
|----|--------|------------|
| 站点 URL / local_path | registry | 问用户 |
| 技术栈 | 站柜 `README.md` / `server.md`；Weline 还是 WordPress | 默认 `weline_blog` 前先核对 |
| 发布通道 | 见 setup §3 适配器表 | 无通道 → 建单时标 `publish=missing`，日报只产草稿并写原因 |
| GSC 资源 | 已登录 GSC 里该站资源（`sc-domain:` 或 URL 前缀） | `data_sources.gsc_resource=null`（GSC 阶段 blocked，不造数） |
| GA4 资源 | 同一账号里 host 匹配的 GA4 媒体资源 | `ga4_property_host=null` |
| 浏览器身份 | 外部 Chrome 已登录账号；站柜要求的身份 | 身份不符 → 数据阶段 blocked |
| 时间/模式 | 默认 `09:00` `Asia/Shanghai`、`formal` | 用户指定则覆盖；registry=simulate 的站先问（见 A1） |
| agent_workspace | Weline 站=框架仓根（要 `php bin/w`）；其它=站点根 | 运行前 `test -d` 校验 |

**formal 授权范围（写进 config `authorization`，不得越权）**：

- ✅ 站内博客/文章常规发布（用户 2026-10-23 明示「每天更新 5 个博客」）
- ✅ 有 `evidence_gate.verdict=pass` 的**站点内容级**优化（标题/meta/H1/内链/FAQ/alt/摘要）
- ❌ 外部社媒 / 邮件 / 付费广告 / 账号注册 / 大额付费（永不自动）
- ❌ 框架业务码（`app/code/**`）、主题结构/模板/路由：OPC 不写，交 `R_obc_pm` → 工程 Team
- ❌ 无证据门禁的站点/主题/文案改动
- ⚠️ `mode=simulate` 或 `daily_blog_publish=false`：只产草稿 + 提案，**禁发布/禁改站**；
  `status.simulated=true`、`posts_published=0`

**网站画像（A2 必产，与 config 并列）**：`{local_path}/opc/site-persona.md`——
按 `my-opc-os/references/site-persona.md` 模板生成：R2_verify 实抓结构（sitemap/map/样例页）
→ R6_seo 审计缺陷（抓取索引/结构化数据/GEO/UGC 载体）→ OPC 汇写。
每日运营 P1 的社媒挖掘查询种子、需求对齐、UGC 候选全部以画像为基准；缺画像 = 挖掘会漂。

### A2.5 数据源缺失与数据位置登记（硬 · 2026-10-28 用户指定）

站点**线上可访问**但 GA4 / 询盘 / 订单数据拿不到时，按下面走，不要每天重新摸一遍：

0. **先重试**：`ERR_CONNECTION_CLOSED` / 超一类错误常常是瞬时（2026-10-28 FCDC：13:22、13:31 两次失败，14:02 重试即通）。隔几分钟重试一次，仍失败才进入下面的分支；判 blocked 要写清失败时刻与重试次数。
1. **再向用户要数据位置**（一次问清）：GA4 媒体资源名/ID 或导出路径、GSC 资源、询盘/表单/订单导出、OpsDesk 之类只读入口。
2. 用户给了 → 当拍登记到三处，并记 `provided_by` / `provided_at`：
   - `{local_path}/opc/daily-ops/config.json` → `data_sources.<ga4|inquiry>.{status:"ok", property_id|location, access, provided_by, provided_at}`
   - `~/OPC/sites/registry.md` 该站 `notes` 追加一行数据源登记
   - `{local_path}/opc/playbooks/site-daily-ops.md` 头部「数据源」行 + 对应阶段说明
3. 用户暂时给不了 → **不估算、不空转**：改用**站外 web 取证**（SERP / 社区 / 官方页，带 URL + 抓取时间）支撑当日选题与优化判断；报告显式写「analytics=n/a（数据位置未提供），本轮以站外证据支撑」，并**提醒用户**：缺分析数据时该站只能按「开发站 / 未接数据」运营，会话、转化、收入一律判不了。
4. 禁止：拿估算或记忆补 GA4；因缺数据整轮停摆；把「线上有流量」当成「线上有数据」。
5. **凭据只在站柜 secrets 位**：站点后台/控制台的账号密码只存 `{local_path}/opc/credentials/`（目录 0700、文件 0600，且必须被 `.gitignore` 的 `credentials/` 覆盖，写入前 `git check-ignore -v` 复核）；`config.json` / playbook / registry / 日报 / 提交只写 `credentials_ref` 路径，**禁止写密码原文**。只读使用：不改设置、不导出含个人信息的数据。

### A3 落站级 playbook

脚手架（A2）已自动实例化。若手写，则把 `references/site-daily-ops-playbook.md` 模板实例化到
`{local_path}/opc/playbooks/site-daily-ops.md`：

- 替换 `{{SLUG}}` `{{SITE_NAME}}` `{{SITE_URL}}` `{{LOCAL_PATH}}` `{{GSC_RESOURCE}}` `{{GA4_HINT}}`
  `{{STACK}}` `{{PUBLISH_ADAPTER}}` `{{CONSTRAINTS}}` `{{TIME}}` `{{TZ}}` `{{MODE}}` `{{DAILY_POSTS}}`
  `{{MIN_WORDS}}` `{{DAILY_PAIN_POINTS}}` `{{GENERATED_AT}}`。
- 文件头写：生成日期、授权句（用户原话摘要）、config 路径。
- 与站柜已有 playbook（如汉服 `daily-social-publish.md`）互不替代；本文件只管每日站点运营。

### A4 安装定时任务

```bash
~/.cursor/plugins/local/my-opc-os/scripts/install-site-daily-ops-launchd.sh install \
  --site <slug> [--time 09:00] [--mode formal] [--dry-run]
```

脚本行为（可回读）：

- 把 runner 同步到 `~/OPC/scripts/site-daily-ops.sh`；
- 写 `~/Library/LaunchAgents/com.weline.opc.site-daily-ops.<slug>.plist`
  （`StartCalendarInterval`，默认每天 09:00 Asia/Shanghai）；
- `launchctl bootout` 旧实例 → `bootstrap` 新实例（幂等）；
- 更新运行时注册表 `~/OPC/sites/daily-ops-schedules.json`；
- `--dry-run` 只打印将写入的 plist 与注册表条目（用 `--time/--mode` 覆盖后的值），不写 config、不加载；
  预览与真实安装一致。
- 依赖预检由 runner 自动执行（`check-dependencies.sh site-daily-ops`），缺 core 时不派 agent。
- `--mode simulate` 会同时把 `authorization.daily_blog_publish` 置 `false`；
  `--mode formal` **不会**自动打开发布权（保持 fail-closed），需手动改 config；formal 但发布权 false 时 installer 打 WARN。
- `StartCalendarInterval` 按**系统时区**触发；config.timezone 与系统不一致时 installer 会 WARN。

管理命令：`status --site <slug>` / `list` / `uninstall --site <slug>`（见 §3）。

### A5 登记与报告

1. `~/OPC/sites/registry.md` 该站 `notes` 追加一行：
   `Daily autopilot: com.weline.opc.site-daily-ops.<slug> @ HH:MM (mode=formal)；playbook opc/playbooks/site-daily-ops.md；config opc/daily-ops/config.json`。
2. 建单报告写到 `{local_path}/opc/reports/YYYY-MM-DD-site-autopilot-setup.md`：
   config/playbook/plist 路径、时间、模式、授权范围、**试跑命令与结果**、首轮状态（未跑 / 待用户确认 / 已确认正式跑）、回滚命令。
3. 若是框架仓会话（跨站/无站）才写 `{framework_repo}/dev/opc/`；**禁止**写仓库根 `opc/`。

### A6 建完试跑（默认；不得直接正式跑）

> **2026-10-23 用户明确纠正**：本技能 = 建自动化 + 试跑；「建完立即跑首轮」只在用户**显式确认正式跑**后才做。

- 建完 automation 后**默认只做试跑**（不发布、不改站、不写 `status.json`、不调 agent、不挂 watch）：
  ```bash
  ~/OPC/scripts/site-daily-ops.sh --site <slug> --preflight   # 校验 config/playbook/workspace/依赖 + 生成 prompt
  ~/OPC/scripts/site-daily-ops.sh --site <slug> --dry-run     # 额外打印票据路径与交接口令（不调任何外部模型）
  # 可选只读校验
  ~/.cursor/plugins/local/my-opc-os/scripts/install-site-daily-ops-launchd.sh status --site <slug>
  ```
- 试跑后向用户报告：config/playbook/plist/registry 校验结果、票据落点（`~/OPC/inbox/`）与接票口径、Chrome 预检、缺依赖、明日排程时间、**正式跑的影响面**（会发几篇、会不会改站）。
- **正式首轮必须用户显式确认**（如「现在正式跑一轮」「明天按说明开始」「确认发布」）；未确认 → 到此为止。
- 用户确认后，才可：
  `~/OPC/scripts/site-daily-ops.sh --site <slug>`（或 `launchctl kickstart -k gui/$(id -u)/com.weline.opc.site-daily-ops.<slug>`，执行前说明「这会正式执行」）。
- 用户说「先别跑 / 明天开始」→ 跳过试跑或只做 preflight，写入 setup 报告。
- 首轮与以后每日**同一 playbook、同一工作流**，不另开小灶。
- `--force`（补跑/覆盖当日）同样只在用户明确要求时使用。

### A7：每日社媒任务接入（per-site）

**触发**：站柜有 `{local_path}/opc/playbooks/daily-social-publish.md`，或用户说「每天发社媒 / 社媒运营 <站点>」。

步骤（按序，缺一步不算接入）：

1. **读站级社媒配置** `{local_path}/opc/daily-social/config.json`（schema 见
   `references/site-daily-ops-setup.md` §2.1）。缺失则按该 schema 建，`config_status` 如实写
   `created|incomplete|missing`，缺的字段写 `missing`，**禁止猜值**。
2. **看授权**：`authorization.daily_social_publish !== true` → **只列缺失项**（缺哪些平台凭证 / 回调 / 用户授权），
   不建定时、不发布、不调发布通道。密钥只进 `credentials/` 或 `sites/<slug>.env`，不写进 config 与任何产物。
3. **有授权** → 发布通道固定为 **ego lite 直接操作官方渠道**（2026-11-02 用户指定）：
   `publish.adapter` 写 `ego_browser`（默认）；`site_playbook` 只用来提供**内容规范与渠道清单**，动作仍由 ego 完成。
   **Postiz 已停用**（`adapter=postiz` 判 `blocked(adapter_deprecated)`，只提示改 `ego_browser`，不建实例、不装依赖）。
   然后登记 `~/OPC/sites/daily-social-schedules.json`，并**复用该站已有 runner**
   （如汉服的 `~/OPC/scripts/hanfu-daily-social.sh` 与 label `com.weline.opc.hanfu-daily-social`），
   **不新开第二套定时**。
4. **验收**：registry 有该站条目 + `launchctl print gui/$(id -u)/<label>` 可读 +
   `python3 ~/OPC/scripts/lib/ego_probe.py` 返回 `PAGES=<n>`（浏览器通道可用）+
   `HANFU_DAILY_PREFLIGHT=1 ~/OPC/scripts/hanfu-daily-social.sh` 通过（汉服）；
   任一项 FAIL 只能记 `blocked[]` 与缺失项，不得改判成「已接入」。
5. **正式发布须用户显式确认**（沿用 §0 与 §5 规则 12：建自动化 ≠ 正式跑）。

**硬边界**：外部社媒发布只在「用户已授权的站级官方账号 + 定时任务」下发生；未授权 fail-closed；
禁读 Cookie/凭据原文；禁抢 Chrome 焦点（复用已登录实例）。

---

## 3. B 段：日常管理（一句话即可）

| 用户说 | 你做什么 |
|--------|----------|
| 查看运营状态 / 今天跑了没 / 日报 | `install-site-daily-ops-launchd.sh status --site <slug>`；读 `opc/dispatch/daily-ops-<today>/status.json` 与最新 `opc/reports/*-daily-ops.md` |
| 改时间 / 改成每天 8 点 | `install ... --site <slug> --time HH:MM`（重装即生效）+ 更新 playbook 头与 registry notes |
| 暂停 / 先停 | `launchctl bootout gui/$(id -u)/com.weline.opc.site-daily-ops.<slug>`；或 `installer uninstall --site <slug>`（站内产物保留） |
| 恢复 | `install ... --site <slug>`（按 config 时间重装） |
| 试跑（不发布）/ 验证自动化配置 | `~/OPC/scripts/site-daily-ops.sh --site <slug> --preflight` + `--dry-run`；只读，不写 status、不调 agent |
| 立即正式跑一轮 / 补跑（**需用户明确要求**） | `~/OPC/scripts/site-daily-ops.sh --site <slug> --force`（`--force` 才覆盖当日已完成） |
| runner 被强杀 / watch 卡 paused | `~/OPC/scripts/site-daily-ops.sh --site <slug> --resume-watch`（只恢复 watch，不跑 agent） |
| 改每日目标（篇数/语言/字数） | 改 `config.json` + playbook；每站默认 5 篇、5 痛点；低于 3 篇须用户书面确认 |
| 换站点 / 加站 | 对另一站重复 A 段：一站一目录、一 playbook、一 label，互不共享 run 目录 |
| 只看排程 | `install-site-daily-ops-launchd.sh list` |

---

## 4. C 段：每日跑法（摘要，权威在 workflow + 站内 playbook）

完整树：`skills/my-opc-os/references/workflows/site-daily-ops.yaml`。
执行细则：`{local_path}/opc/playbooks/site-daily-ops.md`。
运行目录：`{local_path}/opc/dispatch/daily-ops-YYYYMMDD/`。

| 阶段 | 谁 | 产出（必须落盘） | 硬门禁 |
|------|----|------------------|--------|
| P0 上下文 | OPC | `status.json` 骨架；读 config/playbook/近 7 天日报 | 幂等：`run_complete=true` 直接结束 |
| P1 需求挖掘 | R3_demand + R1_research + R2_verify | `artifacts/pain-points.json`（**恰好 5 个**，每个含真实来源 URL+retrieved_at、需求信号、站内缺口、博客选题、AARRR 阶段） | 真搜真抓；R2 核每一条；禁编造痛点/数字 |
| P2 博客生产与发布 | R7_content + R2_verify | `artifacts/posts-published.json`（**5 篇公开 URL**，逐篇核验 200/可见/标题/语种/来源表） | 发布失败写原因，禁假「已发布」；图片无重图；来源可查 |
| P3 数据检查 | R2_verify（仅浏览器 GSC/GA4） | `evidence/onsite_metrics.json` + `evidence/ga4_metrics.json`（source_urls、窗口、retrieved_at、coverage） | 只走已登录外部 Chrome MCP；不抢焦点；不造数；GSC 有 2–3 天延迟要标注 |
| P4 有数据启发才优化 | R6_seo / R5_site + R_supervisor | `evidence/optimize_rationale.md` → `evidence/evidence_gate.json` → `formal-changes/` | 无 insight 就写「本轮无启发」，不乱改；gate≠pass 禁改站 |
| P5 当日运营需求复核 | R3_demand + R_decision | `decision_record.json`：需求 vs 站点覆盖 → 改/不改/需更多数据，每条引用 P1/P3 数据 | 改站必须有专业运营数据支撑；主题/结构/代码 → `R_obc_pm` 交接 |
| P6 监督与收口 | R_supervisor + OPC + R_obc_pm | `02_invocation_trace.json`（每角色 `subagent_id`）、`99_daily-ops-report.md`、`status.json` `run_complete=true` | Money scorecard 置顶；Metrics 诚实 n/a；OBC `obc_accept=pass` 才 closed |

报告固定结构：**§Money（置顶）→ §Metrics(AARRR) → §需求/5 痛点 → §今日发布 5 篇 → §GSC/GA4 数据 →
§优化与证据 → §改站评估 → §Tech adjustment（无/需 R_obc_pm）→ §Dataflow → §Blocked**。

---

## 5. 硬规则（违反 = 本轮作废）

1. **一角色一真子智能体**：分析/核数/监督/决策/执行各角色必须是真子智能体；`02_invocation_trace.json` 缺 `subagent_id` 即作废。宿主只调度，禁自扮角色。
2. **禁造数**：GSC/GA4/SERP/需求热度/收入，要么真实取回并标 `retrieved_at`+`source_urls`，要么写 `n/a`/`blocked`/`unverified`；禁记忆冒充本轮数据。
3. **所有改站必须有数据支撑**：`evidence_gate.verdict=pass` 才允许改站/改主题/改站柜；本站无数据必须站外取证；仍不足 → `need_more_data`，只出提案。
4. **发布必须核验**：5 篇博客逐篇打开公开 URL 核验（HTTP 200 + 标题/正文可见 + canonical），未核验不得写「已发布」。
5. **GSC/GA4 只走已登录浏览器**：先读 `~/.cursor/chrome-devtools-grant.json`；有效只复用 MCP `user-chrome-devtools`；禁 `puppeteer.connect` / 直连 `9222` / 再 `--autoConnect`；`select_page(bringToFront=false)`；禁 `osascript activate`；禁读 Cookie/凭据。
   宿主只有 **ego lite**（DSH 默认）时按用户级规则用 `ego_run`（同一已登录 profile、同身份、只读、禁新开登录），仍须先核验身份（如 FCDC 必须 `zhentianzhidi@gmail.com`）与站点资源是否就是本站。
6. **外部外发默认永不自动**：社媒/邮件/付费广告/账号注册一律不自动；两处例外且都按站级授权 fail-closed——① 站内博客发布按 §2 `authorization.daily_blog_publish`；② 站级社媒定时发布仅当 `opc/daily-social/config.json#authorization.daily_social_publish=true` 且发布适配器（`postiz` / `site_playbook`）预检通过时由 `R_social_publish` 执行（工作流 `site-daily-social`）。其余仍永不自动。
7. **OPC 不写框架业务码**：需改 `app/code/**`/主题结构/路由 → `R_obc_pm` 出工程需求包 → 工程 Team；OPC 只做站柜内容级动作并自上线自验收。
8. **幂等 + 单飞**：同日 `run_complete=true` 不重跑（`--force` 才覆盖）；runner 有单飞锁；禁一日多跑重复发博客。
9. **日报不能替代周运**：周运营/产品分析仍走 `weekly-ops`/`product-analysis`；本任务只做每日闭环。
10. **只对用户报结果**：中间阻塞自己处理；最终给「今天 5 篇链接 + 数据结论 + 改了什么/为什么 + 明天要什么」。
11. **站点规则优先**：站柜 `README.md` / `constraints` / 站内 playbook 与技能冲突时，以更严格者为准。
12. **建自动化 ≠ 正式跑（2026-10-23 用户明确）**：口令「运营某站」默认只「建自动化 + 试跑」；
    正式首轮（发布/改站/调 agent）必须用户**显式确认**；未说明的参数先问用户选择或填写，
    禁止默认定死后直接正式执行。违反 = 流程违规（即使内容验收通过）。
13. **改站可行性前置判定（gate 之前先做，2026-10-28 教训）**：签 pass / 执行任何"内容级"改动前，先证明**这个值到底由哪一层渲染**：
    - 抓线上页（必须读到源站：`cf-cache-status: MISS`；`HIT` 只是边缘副本，不能用来判断代码是否生效）；
    - 查该字段来源顺序：硬编码映射 / 主题模板 / SEO 插件 / post meta / 产品数据；
    - 来源是**主题或代码** → `owner=R_obc_pm`，本轮只出交接，不写"改了但无效"的迁移；
    - 实例：FCDC 产品页 `<title>` 由主题 `modules/seo/functions.php` 的 `weline_motor_seo_get_known_post_title()` 硬编码表决定，优先于所有 SEO meta，所以只改 meta 的迁移必然无效（2026-10-28 已实测并回滚）。**gate 只授权动作，不认证已生效**；没读源站不得对外说"已改好"。
14. **写手数字必须先落证据文件**：草稿里出现的每个 GSC/SERP 数字，必须能在本轮 `evidence/*.json` 里逐字命中（含 clicks/impressions/position）；监督员会反查，对不上即返工。草稿体检用一行脚本（见 `fcdc-seo-operations/references/gsc-and-publish-recipes.md` §5：词数/h2/品牌串/CTA/破折号），发布前必跑。

---

## 6. 验收（完成判定）

**建自动化（A 段）**：

- [ ] `{local_path}/opc/daily-ops/config.json` 存在且字段完整（缺项显式 `missing`）
- [ ] `{local_path}/opc/playbooks/site-daily-ops.md` 已实例化（无 `{{}}` 残留）
- [ ] `~/Library/LaunchAgents/com.weline.opc.site-daily-ops.<slug>.plist` 存在且 `launchctl print` 可读
- [ ] `~/OPC/sites/daily-ops-schedules.json` 有该站条目；registry notes 已更新
- [ ] `opc/reports/YYYY-MM-DD-site-autopilot-setup.md` 已写（含试跑命令与结果、首轮状态）
- [ ] **试跑已做**（`--preflight` + `--dry-run`）且结果已报用户；**正式首轮已获用户显式确认**（或用户明确「明天开始」）
  —— **不得**把「建完直接正式跑」当作默认已完成项

**每日一轮**：

- [ ] `status.json`：`run_complete=true`，`pain_points=5`、`posts_published=5`（或 blocked 明因）
- [ ] 5 篇公开 URL 可打开且可见；`evidence_gate.json` 有 `verdict` 与引用路径
- [ ] 报告含 Money/Metrics/数据/优化/改站/Tech adjustment/Dataflow
- [ ] `02_invocation_trace.json` 每个角色有 `subagent_id`

---

## 7. 失败处理

| 现象 | 处理 |
|------|------|
| 站点不在 registry / 无 `local_path` | 停，问用户；禁止猜主机与路径 |
| GSC/GA4 打不开 / Chrome 未运行 / 身份不符 | 数据阶段写 `blocked`（含具体原因），不造数；改站评估降级为「提案 + 站外证据」 |
| 发布通道不可用（后台权限/接口失败） | 文章只产草稿到站柜并写「未发布+原因」；日报 `run_complete` 标记 `partial`，不得假称已发 |
| 缺 core 技能 | `check-dependencies.sh site-daily-ops` 输出 `missing_dependencies.json`，对应任务单 `blocked`，不假扮角色 |
| 社媒卡 `blocked_image_gen`（无生图 key） | 把 key 写进 `~/OPC/secrets/gemini-api-key`（`chmod 600`，一行）；无 key 时不生成替代成片，逐渠道记 blocked 并停发 |
| 缺 core 技能 | runner 依赖预检失败会写 `missing_dependencies.json` 并 exit，不派 agent |
| 票据堆积 / `inbox/processed/` 长期不动 | 定时器只出票（见 §7.1 现状更正）；看 `~/OPC/outbox/pending-*.md` 决定是否开会话接票；**不得把「出了票」当「已运营」** |
| simulate 被误当正式 | `MODE_RULE` + playbook 模式分支兜底：只草稿/提案；`posts_published=0` |
| formal 但只出草稿 | 检查 `config.authorization.daily_blog_publish`；installer 对 formal+false 会 WARN（fail-closed） |
| runner 被 SIGKILL → watch 长期 paused | `site-daily-ops.sh --site <slug> --resume-watch` 恢复；再 `--force` 补跑 |
| runner 起不来（429 / 401 / 执行器路径停用） | **当日即刻宿主接管**，见 §7.1；不得只写「今天失败，明天再说」 |
| 证据不足以下结论 | `decision_record.verdict=need_more_data` + 下一轮取证清单 |

### 7.1 宿主接管（runner 起不来 / 执行器不可用）

2026-10-28 实测：09:15 LaunchAgent 起 runner → `codex exec` 经 WB Proxy（glm-5.3-flash）连续两次 HTTP 429 → `exit 1`，dispatch 目录只剩 status 骨架（`run_complete=false`、`runner_active=true`）。当第三方执行器已按用户策略停用时，正确处置是**宿主原生接管当日 run**：

1. **先验现场**：读 runner 日志尾（`~/OPC/logs/site-daily-ops-<slug>-*.log`）+ `dispatch/<run_id>/status.json`，确认是执行器失败（429/401/连接拒），不是内容逻辑失败。
2. **改 status 骨架**：写 `takeover{at, reason, runner_evidence}`，`runner_active=false`，`phases` 逐项给真实状态，不留假 `pending`。
3. **按 §4 派真子智能体**（R1_research / R2_verify / R7_content / R_supervisor / R_decision），产物仍落当日 `dispatch/<run_id>/`。
4. **发布照站规**（FCDC = content-migration + `git push origin master`），逐篇公网核验 200 + 标题 + byline + CTA。
5. **改站动作先过 §5 规则 13**；实测不生效就删掉那条迁移并单独提交回滚，commit message 写明原因，不留"看起来做了"的代码。
6. **trace 诚实**：`02_invocation_trace.json` 填真实 subagent id；宿主自做的调度/核数节点标 `lead (main session)`，不得冒充角色。
7. **报告单列**「起点异常」与「明天要什么」：执行器路径不修，次日同一时间同样失败——这是要交给用户决策的阻塞项，不是静默重试项。

**2026-11-02 现状更正（先看这段再判故障）**：第三方执行器层已删除，runner 只调 `opc_emit_ticket` 出票，
`run_complete=false` + `runner_active=true` 的常见真因**不是"执行器挂了"，而是"票没人接"**。
本机没有可被 launchd 拉起的 headless agent 入口（`dsh` 不在 PATH，`app.asar` 是文件），
所以定时器当前等价于**提醒**，不是自动运营；只有宿主会话真跑完并写出公开 URL 才可在报告里写「已运营」。

- 每天 09:45 / 17:00 由 `com.weline.opc.daily-watch` 跑只读巡检 + 票据日报
  （`opc/evidence/readonly-probe/<date>.json`、`~/OPC/outbox/pending-<stamp>.md`、一条系统通知）；
  接票前先看这份日报，别凭记忆判断「站没问题」。
- 停滞票由 own-loop 自动 `paused`（`OPC_OWN_STALE_HOURS=24`）+ 一张升级票，不再每 5 分钟刷；
  同一 watch 出票去重窗口 `OPC_OWN_TICKET_DEDUPE_SECONDS=3600`。
- 判定「已恢复自动」的唯一标准：`~/OPC/inbox/processed/` 出现被消费的当日票 **且** 当日 `status.json run_complete=true` **且** 有公开 URL 证据。

---

## 8. 文件表

| 路径 | 作用 |
|------|------|
| `skills/opc-site-autopilot/SKILL.md` | 本文件（建自动化 + 每日跑法合同） |
| `skills/opc-site-autopilot/references/site-daily-ops-setup.md` | 接入检查表 + config 字段 + 发布适配器 |
| `skills/opc-site-autopilot/references/site-daily-ops-playbook.md` | 站级 playbook 模板（逐阶段细则） |
| `skills/my-opc-os/references/workflows/site-daily-ops.yaml` | 每日工作流树（OPC 全角色） |
| `scripts/new-site-daily-ops.py` | 建自动化脚手架（config + playbook 实例化，确定性） |
| `scripts/site-daily-ops.sh` | 每日 runner（幂等/单飞/挂监督/生成票据 + 交接状态回写） |
| `scripts/opc-daily-watch.sh` | 只读巡检 + 待接票据日报（launchd `com.weline.opc.daily-watch`，09:45 / 17:00） |
| `scripts/sentiment-watch.sh` | 舆情定期出票（launchd `com.weline.opc.sentiment-watch`，周一 11:00；出票前先预采集） |
| `scripts/opc-sentiment-collect.sh` | 确定性舆情采集（Bing / HN Algolia / Mastodon；免登录只读） |
| `scripts/opc-flow.sh` | 统一入口：`status\\|tickets\\|daily\\|social\\|sentiment\\|collect`（只路由，不复制逻辑） |
| `scripts/opc-browser-profile.sh` | 浏览器登录态：`status\\|pin\\|backup\\|verify\\|restore`（固定 profile、只留 1 份、排除缓存；存 `~/OPC/secrets/browser-profiles`） |
| `scripts/install-site-daily-ops-launchd.sh` | LaunchAgent 安装/查看/卸载 |
| `commands/opc-site-autopilot.md` | 斜杠命令入口 |
| `{local_path}/opc/daily-ops/config.json` | 站级机器配置（每站一份） |
| `{local_path}/opc/playbooks/site-daily-ops.md` | 站级 playbook（实例化后） |
| `~/OPC/sites/daily-ops-schedules.json` | 运行时排程注册表 |
| `~/OPC/logs/site-daily-ops-<slug>-*.log` | 运行日志 |

## 判据（做对 / 做错）

- **做对**：先 `website:listing` 取站点柜事实；每阶段派真子智能体并落证据；改站前过证据门禁。
- **做错**：凭记忆绑域名/主机；跳过阶段直接改站；无产物就写「已运营」。

## 错法

- **先装定时任务再验证流程** → 每天重复失败且难回收 → 先 dry-run 跑通一轮再 install。
- **站点事实靠记忆、无证据改站** → 改错站/结果不可归因 → 先读 `websites/<site>/` 与 `website:listing`，先出分析报告再列改站需求。
