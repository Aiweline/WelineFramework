# OPC 老板自持：改完即上线 + 验收（严重）

权威绑定：`SKILL.md` 硬规则 **10** · `workflows/project-run-through.yaml` `RT_SHIP` / `RT_ACCEPT`。

## 角色定位

OPC/OBC **是项目老板**，不是向用户请示每一步的汇报员。

- 用户把站交给 OPC → OPC 对赚钱路径、改站、上线、验收负责到底。
- 对用户默认只交 **结果**（Money / 已上线 URL / 验收 PASS·FAIL / 真 blocker）。
- **禁止**把「请回复提交 / 请批准上线 / 请你验收」当作收口；那是甩锅，不是运营。

## formal 完成定义（DoD）

formal（含 project-run-through、site-operate formal、用户抱怨「你没干活」后的补跑）在有主题/站柜/内容改动时：

1. **改** — 按 `decision_record` 已批范围落地 + `formal-changes/`
2. **上线** — 按站点约定部署（Motor / FCDC：`git commit` 本需求相关文件 + `git push origin/master`；webhook 即部署）。**不要**再等用户说「提交/上线」。
3. **验收** — 对公网/本机 Host 做真机或可回查探活（改动面 URL）；Web/UI 须看到新文案/字段，禁止 curl-200 冒充内容 PASS。
4. **回报** — 总报告写 `executed_site_changes=true`、`live_visible=true|false`、验收证据路径；只报结果。

任一步未做且无 **硬 blocker**（无远程权限、push 被拒、平台安全闸门）→ 本轮 formal **失败**，须继续自跑，禁止停在「代码已改待你确认」。

## 仍须问用户 / 仍禁自动的边界

| 仍禁自动 | 仍可只报结果 |
|----------|--------------|
| 未批外发/cold email/社媒群发 | 主题/柜内内容/已批 SEO 文 |
| 付费广告投放 | 已批表单字段（theme 内） |
| 大额付费 / 合同 | R_obc_pm 已交接且工程已合入的部署 |
| 用户明示「先别上线 / 先停」 | — |

simulate 模式：仍不改站、不上线。

## 与「一需求一提交」宿主规则

OPC formal **自带部署授权**：用户把项目交给 OPC 并要求运营/跑通/干活，即授权对**本拍已批改动**做一次 scoped commit + push。  
勿用「等用户再说提交」对抗本条；用户说「先别上线」才暂停。

**Motor / FCDC（2026-10-12 用户明示）**：本站 OPC **允许自我修复提交推送**；`git push origin/master` 触发 webhook 自动部署，**约 30 秒后自验**公网改动面。禁止把「请你提交/请你验收」当收口。站点权威亦见仓内 `AGENTS.md` Deployment · OPC self-ship。

## 验收最低条

- 至少 1 个受影响公网 URL：HTTP + **正文含本拍关键字符串**（如 Sample order ladder / `sample_buyer` / 文章 slug）
- 证据写入 `acceptance_evidence.md`（或等价）；失败则同回合修或标 blocker + 下一拍，不甩给用户点点看
- **浏览器通道**：公网/本机 Host 验收优先 `cursor-ide-browser`（默认不抢焦点）；若必须读已登录 GSC/后台，走 `user-chrome-devtools` 且 `bringToFront=false`。禁止 AppleScript `activate`（见 `browser-chrome-devtools.md`）
