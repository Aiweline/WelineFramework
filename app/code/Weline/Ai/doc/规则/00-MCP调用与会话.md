# 规则 00 · MCP 调用与会话

> 分册正文。上位索引 [AI硬规则索引.md](../AI硬规则索引.md)。本册定义：这一回合**走不走 MCP**、技能从哪来、宿主规则文件谁写、Codex 什么时候委派、学习知识冲突怎么处理、模块 doc 能放什么。
>
> **规则级别序（2026-10-30 用户指定）**：`P0 最高级` > `严重` > `强制` > `硬`（分条约束）。P0 只用于「丢失他人 / 用户工作且不可挽回」类，当前唯一落点 = §7 `preserve_dirty_workspace` + §7b `concurrent_session_commit_hygiene`；与任何下级规则冲突时 P0 胜，违反即停工。

## 1. MCP 调用范围（`mcp_call_scope`）

MCP 是**知识面**（技能索引 / 代码地图 / 领域硬规则下发），**没有写仓工具**；编码一律用**宿主原生编辑**。

| 类别 | 是否调用 MCP | 说明 |
|------|--------------|------|
| 纯闲聊 / 身份问答 / 与本仓改码无关 | **通常跳过** | 不必 ensure，不必 prepare |
| **内容运营技能**（`content_ops_skills_skip_mcp`） | **跳过** | 见 §2 |
| 打招呼 `hi`/`你好`/`hello`（无编码任务） | 可 `prepare_project` / `resolve_skill(list_all=true)` | **仅列**技能+指令，不开始写码（`greeting_lists_mcp_skills_and_commands`） |
| 指令「提取技能」 | 同上 | 同上 |
| **编码/工程** | **强制** | ensure（若需）→ `prepare_project` → **读并遵守** `agent_guidance.hard_constraints` → 宿主原生编辑；按需 `resolve_task_context` / `search_project_knowledge` / `get_skill` |

### HC-SL 三层硬规则面（`form=symbol`）

| 层 | 内容 | 通道 |
|----|------|------|
| 热路径 | `formula` ∧ `gloss_zh` ∧ `legend` | `prepare_project` → `hard_constraints`（默认；无长 `summary`） |
| 冷路径 Expand | 全文 `summary` | **仅** `resolve_task_context` 入参 `hard_constraint_ids[]` → `hard_constraint_bodies` |
| 全文权威 | Catalog `rules()` / `mcpOperationalRules()` | `packageFull()` / 本索引与分册；**禁止** `get_indexed_document` 冒充 Expand |

符号约定：`□`必须 / `◇`允许 / `¬∧∨→∀∃` / `⊥`禁入结局。Agent 凭公式+短义执行强制/否决；不解时再 expand。

**规则增删改（`hc_sl_rule_lifecycle_gate`）**：语言结构表 `app/code/Weline/Ai/Mcp/schemas/hc-sl.language.v1.json`；技能 `hc_sl_rule_lifecycle`；指令 `dev/ai-command/ai/HC-SL硬规则生命周期.md`。  
- **add**：summary + formula/gloss + 新原子入 legend  
- **update**：summary∧formula∧gloss 同波；原子变 → 映射表+全部引用同波  
- **delete**：Catalog + overrides + legend 孤儿 + 引用面齐清  
禁止只删/改描述而留下逻辑符号（脏改）。改后 `validateCatalogConsistency()` + `hard-constraints-symbol-dsl` 测。

**上下文丢失**：长对话压缩后若看不到 `hard_constraints`，**必须重新** `prepare_project`；不得凭记忆编造规则。

**MCP 挂不上＝先自装，再谈降级（`mcp_call_scope` SELF-INSTALL）**：ensure 报 `host_install_needed` / `host_repair_needed` / `primary_ready=false` / `primary_host=unknown` 时，**Agent 必须按自己宿主的机制给自己装上 MCP**——读 `host_mcp_install.hosts[<宿主>].install.steps`（未知宿主读 `.registration` + `known_targets`），把注册（command/args/env）写进该宿主的 MCP 配置（仅当语义上不等价时才写），在宿主内启用服务，新开一个会话，确认 `mcp_required_tool` 全部可见后再 `prepare_project`。禁止让用户去 Settings 手改、禁止 Reload Window、禁止手写编辑器规则文件（`.cursor/rules`、`CLAUDE.md` 等只能由 MCP 生成器产出）。宿主不在支持表内≠无事可做，而是让 Agent 自己定位该宿主的 MCP 配置。
**只有证明本机装不上**（如宿主以不可修改的 MCP 白名单拉起 Agent——Qoder 桌面 GUI 的 `--strict-mcp-config` 即此类）才允许降级：宿主 Read [AI硬规则索引.md](../AI硬规则索引.md) + 对应分册继续开发，并如实说明尝试过哪条安装路径、为何失败。不得假装已遵守 MCP，不得借此绕过 `blocked`、`dev` 分支、文档/响应式/真实运行验收或部署权限门禁。

**多数 AI IDE 自动安装（`detected_hosts`）**：ensure 输出 `host_mcp_install.detected_hosts` 列出本机检测到的 AI IDE（Cursor / Claude Code / VS Code / Codex / Zed / WorkBuddy / Windsurf / Trae / Qoder / Kiro / OpenCode / Cline / Roo / Dsh）及其注册状态；`installed=true` 且 `registered=false` 的宿主按 `host_mcp_install.hosts.<host>.install.steps` 直接写入并启用（能自动检测到就装），然后新开会话验证 `mcp_required_tool` 全可见。**WorkBuddy 免点信任**：ensure 自动写 `~/.workbuddy-ai/mcp-approvals.json` 信任记录（key=`<sha256(trustMaterial)>::weline_project_intelligence`，与界面点「信任」同一条；`scripts/ensure-workbuddy-mcp-trust.php` 可单独重跑；`hosts.workbuddy.host.trusted=false` / `reason=trust_pending` 即未授信），重启 WorkBuddy 后新开会话生效。

**weline：挂载验收标志（`weline_reply_marker`）**：weline-mcp 已挂载并在本会话使用后，**会话回复以 `weline：` 开头**（如 `weline：已加载硬规则…`）——这是 weline-mcp 真用上的验收标志；未挂载时不得输出该标志（先自装再新开会话验证）。

**同回合混合任务**：既有内容运营又有框架 Theme/PHP 编码时，**只有编码切片**走 MCP；内容运营切片仍只读仓内技能/指令。

## 1a0. 意图车道路由（`intent_lane_router`）

本地有多套团队/技能时，每条用户需求**先**判车道再进队——禁止未路由就进工程或 OPC。

| `lane` | 含义 | handoff |
|--------|------|---------|
| `engineering` | 技术/工程团队 | 插件 `weline-engineering-team` + `prepare_project` |
| `opc_obc` | OPC/OBC 运营 | 插件 `my-opc-os`；改框架须 `R_obc_pm` 交接工程 |
| `content_ops` | 内容运营技能族 | `content_ops_skills_skip_mcp`（跳过 prepare） |
| `website_ops` | 站柜部署/主题媒体 | `weline-website-deploy`；产品内发布归工程「发布」席 |
| `chat` | 闲聊/概念、不改仓 | 可跳过 MCP |

权威目录：[意图路由.md](../../../dev/ai-command/ai/意图路由.md)；宿主插件 `~/.cursor/plugins/local/weline-lane-router/`（`/lane-route`，技能包 `references/lanes.yaml`）。  
误把会改码的需求标成 chat/opc → **必须重判 engineering**。其后仍跑 §1a `request_grade`。  
宿主常带：`~/.cursor/rules/intent-lane-router.mdc`（`global_rules_dual_write_mcp_and_host`）。

## 1a. 需求工程分级（`requirement_engineering_grade_gate`）

每条用户需求提出后（**车道已判**），再用专业工程视角（归属、扩展点、爆炸半径、耦合、验收面）判定 `request_grade`，**禁止**只看表面措辞直接当补丁下手：

| `request_grade` | 含义 | 后续 |
|-----------------|------|------|
| `engineering` | 将改框架/模块代码、耐久模块文档、本仓诊断评审、部署规划、功能验收收口 | 强制 MCP 工程主链 + **架构级参与**（`architecture_first_for_requirements` / `architecture_design_structured` / `architecture_grade_change_only`）；禁止「想怎么写就怎么写」贴补丁 |
| `content_ops` | 内容运营技能族（产品优化/详情优化/翻译优化/主图优化/新建文章/规格修复等） | `content_ops_skills_skip_mcp` |
| `chat` | 纯闲聊 / 身份与概念问答、不改仓 | 可跳过 MCP |

**误判门禁**：只要会改码或改耐久文档，却被标成 `chat`/`content_ops` → **必须重判为 `engineering`**。`engineering` 之后再跑 `work_kind=feature|non_feature`（`requirement_feature_kind_gate`）。

宿主常带：`~/.cursor/rules/requirement-engineering-grade-gate.mdc`（与 MCP 双写，见 `global_rules_dual_write_mcp_and_host`）。细则：[规则/10 §2](./10-工程流程与验收.md)。

## 1a′. 需求扫码顺带架构隐患（`requirement_scan_architecture_smell_gate`）

工程需求**讨论/分析**与为此进行的**代码扫描**时（`request_grade=engineering`）：

2. **扫码顺带分级**：为完成需求而扫描的文件/周边逻辑，同时判定是**架构级隐患**还是**补丁级写法**（如绕开 Taglib、Runtime 业务硬编码、未文档化事件、跨模块 new Service/Model、归属错位等）——不只扫主路径。
3. **疑点对照模块 doc 索引**：发现可能不合理处，须调 Weline MCP（`resolve_task_context` / `search_project_knowledge` / `get_indexed_document`）读模块 `doc/` 与框架索引，对比正确做法并记下证据路径。
4. **汇报由用户裁决**：分析收口必须含「**架构隐患/周边发现**」小节（无则写「无」）；**是否顺带处理由用户决定**——禁止擅自扩大实现范围、静默顺手修周边。

EXEMPT：内容运营与纯闲聊。宿主常带：`~/.cursor/rules/requirement-scan-architecture-smell-gate.mdc`。细则：[规则/10 §2](./10-工程流程与验收.md)。



| 面 | 负责 | 不负责 |
|----|------|--------|






## 1c. 整机共享态须工作区范围（`machine_shared_side_effects_require_workspace_scope`，严重）

本机多仓并存时，**系统钥匙串**与 **宿主 `~/.cursor/mcp.json`** 是整机一份共享态。会话只能服务**当前打开的仓库根**；禁止「做兄弟仓的事」却改坏当前仓的 HTTPS / MCP。

### 共享态范围

| 类 | 典型动作 | 范围门禁 |
|----|----------|----------|
| Local CA 信任 | `security add-trusted-cert` / `delete-certificate`；写入 System / login keychain | 仅允许**当前仓** `var/server/_local_ca/rootCA.pem`，且用户**本回合明示**「信任本仓 CA / 修钥匙串」。**WLS 运行时**亦同：`delete-certificate` 只许删本仓 `retired_sha1_fingerprints.txt` 登记**且**本仓 `local_ca_provenance.json` 记为 `origin=generated`/`shared=false`、并有本仓数据库/叶证签发证据的指纹；继承整机共享目录、已共享给兄弟项目、来源不明的 CA 一律保留；禁止按同名 CN 清掉兄弟仓 CA |

### 允许

| 允许 |
|------|
| 读写本仓 `var/server/_local_ca/**`、`app/etc/ssl/**`、本仓 hosts / `*.test.weline.com` 域名 |
| 兄弟仓在自己目录起服务、用自己域名、维护自己树内证书文件（不碰整机信任） |
| 用户明示后，仅信任**当前仓** rootCA；或明示「改绑 MCP 到某某仓」后按该仓 ensure |

### 禁止

| 禁止 |
|------|
| 把**非本仓**的 `rootCA.pem` / `.trust-*.pem` 装进 System/login keychain |
| 假定「CN 都叫 Weline Local Development CA」就能共用一把钥——**必须核对指纹**等于当前仓 `rootCA.pem` |
| 钥匙串已有同名但指纹不同的 CA 时**静默替换/删除**（会破坏其他仓 HTTPS）——Agent 须停手说明影响；WLS 启动同步**禁止**把非本仓 retired 名单内的同名 CA 当 stale 删除 |
| 未明示就 `add-trusted-cert`；或为修兄弟仓 HTTPS 而污染当前仓信任链 |

### 与已有规则关系

- 补齐 MCP `RepositoryScope` / `LEARNING_MCP_BOUND_REPOSITORY`：服务端拒越界**拦不住** Agent 先改 host `mcp.json`。
- **不**替代 `preserve_dirty_workspace`（Git 脏树）——本条只管钥匙串与 MCP 绑定。

**EXEMPT**：纯闲聊；内容运营（`content_ops_skills_skip_mcp`）；用户本回合点名「修系统 CA / 改绑 MCP 到指定仓」。

权威：`HardConstraintsCatalog::mcpOperationalRules()` → `machine_shared_side_effects_require_workspace_scope`。

## 1d. hosts 写入先查后写（`hosts_write_precheck_no_repeat_prompt`，强制）

`/etc/hosts` 是整机共享态，**写一次就要用户输一次管理员密码**。所以「要不要写」必须先判定，不许靠反复弹窗试。

### 先查后写

| 做 | 怎么做 |
|----|--------|
| 只读自检 | `grep -qxF "127.0.0.1 <域名>" /etc/hosts`；或直接走 `HostsFileManager::addDomain()`——它内部先 `inspectSatisfiedAddStatus()` 只读判定，已满足就不进授权路径 |
| 命中即复用 | 域名+地址已在 hosts（无论是否在 WLS 托管块内、是否本项目写的）→ 判 `already_exists` / `external_satisfied`，**到此结束** |
| 免写优先 | `*.weline.localhost` 由 macOS 原生回环解析，**不需要 hosts**；其次才是 `*.test.weline.com` + hosts |
| 一次授权 | 先把本次要写的域名清单算齐，一次写入/一次授权 |

### 禁止

| 禁止 |
|------|
| 把「本次还没写过」当「未满足」，对已存在的映射再走 `osascript` / sudo 授权弹窗 |
| 每次重试就换一个一次性随机域（`local-demo-<random>`、`ai-test-<random>`）——每换一次就多一次密码弹窗 |
| 循环逐域触发弹窗；单任务授权弹窗超过 1 次 |
| 用户已拒绝授权后，换个命令 / 换个入口再试 |
| 对「已经写入却仍弹窗」点「好」硬推——这属于缺陷，须保留现场（弹窗截图 + 当时命令 + `grep` 结果）并报告 |

**EXEMPT**：纯闲聊；用户本回合明确要求「把某域写进 hosts」。

权威：`HardConstraintsCatalog::mcpOperationalRules()` → `hosts_write_precheck_no_repeat_prompt`；宿主镜像 `~/.dsh/AGENTS.md`「本机 hosts 写入先查后写」。

## 1e. 站点本地域名用语义 code（`local_site_domain_semantic_code`，强制）

**2026-10-29 用户指定**：某个站的本地演示 / 验收域名，一律用**站点语义 code** 拼，不要各种随机/哈希域；申请好必须回写站点柜，避免下次再申请一遍。

### 域名口径

| 项 | 规则 |
|----|------|
| 命名 | `{site_code}.test.weline.com`，`site_code` 取 `w_weline_websites_website.code`（`php bin/w website:listing`）。例：code `amayum` → `https://amayum.test.weline.com` |
| 禁止 | 把 `p05113ef3…`（项目哈希）、`local-demo-<random>`、`ai-test-<random>`、池子随机域当**某个具名站**的主验收 Host；每换一次就是一次新申请=一次管理员弹窗 |
| 豁免 | 默认站继续用 `{project_hash}.test.weline.com`；语义域与既有冲突/不可用时才用池域，且必须在柜子里写明原因 |
| 能免写就免写 | 先试 `{site_code}.test.weline.localhost`（macOS 原生回环，无需 hosts）；要 `*.test.weline.com` 才走 hosts，并遵守 §1d 先查后写 |

### 申请与绑定顺序（一次做完，只允许一次系统授权）

1. `php bin/w website:listing` 取该站 `code` 与 `website_id`；
2. 确保 `w_weline_websites_website_domain` 有该域行（`domain`、`is_primary`、`status=active`、`https_enabled=1`）；
3. `AiSiteLocalDomainReadinessService::prepare($domain, true)` 落 hosts + 通配证书（未授权返回 `TEST_DOMAIN_HOSTS_AUTHORIZATION_PENDING`；按 §1d 先只读查一遍再决定是否弹窗）；
4. `php bin/w cache:clear --no-warm`；Worker 仍认旧站时 `php bin/w server:reload`；
5. 自证：带章 `curl --max-time 5` / 浏览器打开该域，`x-wls-fpc-status: MISS` 才算可交付；
6. **回写站点柜**（缺一不可，见下）。

### 回写站点柜（HARD，缺一步算没做完）

| 落点 | 写什么 |
|------|--------|
| `websites/README.md` 全集表该站「本地演示站（默认验收面）」列 | 完整 URL + Website id |
| `websites/<site>/server.md`「本地演示站」行 | URL、Website id、绑定/解析状态（hosts 是否已写、证书是否就绪）、日期 |

**下次先读柜子**：`websites/README.md` + 该站 `server.md` 已有登记 → 直接复用，**禁止**再申请新域。未登记才按上面顺序申请，并当场补齐登记。

**EXEMPT**：纯闲聊；查线上生产域名（非本地演示面）。

权威：`HardConstraintsCatalog::mcpOperationalRules()` → `local_site_domain_semantic_code`；宿主镜像 `~/.dsh/AGENTS.md`「站点本地域名用语义 code」。

## 2. 内容运营技能跳过 MCP（`content_ops_skills_skip_mcp`）

命中下列任一即属此类：产品优化 / 商品优化 / 详情优化 / 商详优化 / 翻译优化 / 商品翻译 / 主图优化 / 规格图优化 / 修主图 / 新建文章 / 写博客 / 审查文章 / 文章可行性 / 精写文章 / blog article / 规格修复（或宿主/仓内技能 `ecommerce-product-optimize`、`ecommerce-detail-suite`、`ecommerce-product-image`、`ecommerce-product-i18n`、`weline-blog-article`）。

| 允许 | 禁止 |
|------|------|
| 宿主 Read 匹配的 `dev/ai-command/**` + `app/code/*/doc/ai/skills/**/SKILL.md`（宿主 Store 镜像仅薄指针） | 调 `prepare_project` / `resolve_skill` / `get_skill` / `search_project_knowledge` / `resolve_task_context` 或拉全量索引包 |
| 同回合另有框架编码切片时，仅该切片按 §1 走 MCP | 为「以防万一」拉无关 MCP 技能或 `hard_constraints` 正文 |

内容运营任务明细见 [规则/50-内容运营.md](./50-内容运营.md)。

## 3. MCP 技能来源（`mcp_skills_fetch_from_mcp`）

> **强引导（P0 · 用户指定 2026-11-02：本地 weline-mcp 是真技能点/权威，宿主技能只是薄壳）**
> - **真技能点与规则权威在本地 weline-mcp**（`mcp_skills_fetch_from_mcp`）与仓内 `app/code/Weline/Ai/doc/**`、`dev/ai-command/**`。宿主 `~/.agents/skills/**` 只是薄壳/路由提示。
> - 每个工程会话必须 `ensure → prepare_project → hard_constraints → get_skill/resolve_task_context`；**上下文压缩/长跑后规则失效必须重新 prepare_project**，不得凭记忆或仅凭宿主技能正文。
> - 子智能体/工程团队成员必须挂载并调用本地 MCP；只传宿主技能或摘要不算到位。
> - **冲突裁决**：仓内 `hard_constraints` / `AI硬规则索引.md` / 分册 > 宿主技能正文 / 宿主 `.mdc`；冲突以本地 MCP 为准。

| 允许 | 禁止 |
|------|------|
| **编码/工程**技能正文由 MCP `mcp-skills.v1` 提供：`prepare_project.agent_guidance.mcp_skills` → `resolve_skill` → `get_skill` | 把 Cursor/Codex 本地 `SKILL.md` 当作高于 MCP 的权威（工程技能） |
| **内容运营**：仓内 `doc/ai/skills/*/SKILL.md` + `dev/ai-command` 即为权威 | 对产品优化/文章创建等任务仍走 prepare / get_skill / 拉全量索引 |
| 宿主 Agent Skills 对工程技能仅作**可选薄壳**（提醒去调 MCP） | 恢复 `knowledge.auto_generate_skills` / 仓库内 Skill 投影 |
| 工程任务文档片段继续用 `resolve_task_context` | 用静态技能文件替代工程 workflow surfaces / 硬约束 |

常用别名（工程 `get_skill(skill_id=…)`）：`weline-theme-development`、`local-browser-urls`、`weline-taglib-first`（映射到对应 surface id）。

模块 doc 技能：`doc/ai/INDEX.json` + `doc/ai/skills/*/SKILL.md` 随仓；内容运营直接宿主 Read；工程侧可由 MCP 只读提取。全量列表：`resolve_skill(list_all=true)` 或指令「提取技能」。

## 4. 宿主编辑器规则（`host_editor_rules_mcp_generated_only`，强制）

| 允许 | 禁止 |
|------|------|
| 规则权威维护在 MCP `hard-constraints.v1` 与 `Ai` / `Framework` / 模块 `doc/` | Agent **手写/直接编辑** 项目内 `.cursor/rules/*.mdc`、`.cursorrules`、`CLAUDE.md`、`.codex/*`、`.github/copilot-instructions.md` 等作为规则源 |
| 由 **MCP**（ensure / `HostEditorRulesGenerator`、`HostCursorHooksGenerator`）写出宿主编辑器规则产物（含 `.cursor/rules/weline-mcp-coldstart.mdc`、`.cursor/hooks.json`） | 把编辑器私有规则文件当成高于 `prepare_project.hard_constraints` 的权威 |
| `AGENTS.md` 仅作 MCP 接通指针 | 换项目后仍依赖本机/他仓残留的 Cursor/Codex 私有规则 |

原因：换项目后编辑器私有规则会丢失或分叉；只有 MCP + 仓库文档可随项目带走。

### 4.1 全局规则双写（`global_rules_dual_write_mcp_and_host`，强制）

用户要求改 **全局规则**（跨会话 alwaysApply / 「全局」口径）时，**必须同时改两侧**，禁止只改一边：

| 侧 | 落点 | 作用 |
|----|------|------|
| **AI MCP 权威** | `HardConstraintsCatalog` 规则 id + `AI硬规则索引.md` / 对应 `规则/*.md` + `开发日志.md`（必要时契约断言） | 随仓带走；`prepare_project.hard_constraints` 下发 |
| **宿主全局常带** | `~/.cursor/rules/{slug}.mdc`（`alwaysApply: true`；可选个人 Agent Store 薄镜像） | 新会话立即常带提醒 |

**禁止**：只写 `~/.cursor/rules` 不进 Catalog；或只改 Catalog 不写宿主全局。  
**仍禁止**：把手写项目内 `.cursor/rules` 当规则源（coldstart 仍只由 MCP 生成）。  
**冲突裁决**：仓内 `hard_constraints` / 文档 > 宿主全局 `.mdc`。  
示例：`user_utterance_commit_ships_dev_and_sites` ↔ `user-utterance-commit-ships-dev-and-sites.mdc`；`requirement_acceptance_always` ↔ `acceptance-before-user-report.mdc`；`plan_review_requires_code_evidence` ↔ `plan-review-requires-code-probe.mdc`；`plan_review_requires_impact_surface` ↔ `plan-review-requires-impact-surface.mdc`；`plan_complete_self_review_then_implement` ↔ `plan-complete-self-review-then-implement.mdc`；`user_facing_verdict_last` ↔ `user-facing-verdict-last.mdc`；`user_facing_brief_plain_report` ↔ `user-facing-brief-plain-report.mdc`；`browser_tab_group_identity` ↔ `browser-tab-group-identity.mdc`；`google_chrome_reuse_before_connect` ↔ `google-chrome-reuse-before-connect.mdc`；`browser_operator_non_preemptive` ↔ `browser-operator-non-preemptive.mdc`；`e2e_ai_record_into_module_formal_path` ↔ `e2e-ai-record-formal-path.mdc`；`full_release_requires_commerce_pathway_e2e` ↔ `full-release-commerce-e2e.mdc`；`automation_test_report_durable_evidence` ↔ `automation-test-report-evidence.mdc`；`theme_inverse_raised_paper_ink_pin` ↔ `theme-inverse-raised-paper-ink.mdc`；`theme_frontend_must_obey_tokens_and_surface_roles` ↔ `theme-frontend-obey-tokens-and-surfaces.mdc`；`business_forbids_sql_dialect` ↔ `business-forbids-sql-dialect.mdc`；`framework_demos_live_in_weline_demo` ↔ `framework-demos-live-in-weline-demo.mdc`；`theme_update_matches_site_cabinet` ↔ `theme-update-matches-site-cabinet.mdc`；`social_scope_mailbox_for_platform_register` ↔ `social-scope-mailbox-register.mdc`；`no_script_batch_replace` ↔ 宿主全局镜（本机为 `~/.dsh/AGENTS.md`「禁止脚本批量替换」；`.cursor/rules/*.mdc` 停用时不再手写）。

### 4.1b 用户参数/风格调整写回对应分类（`user_param_adjust_rule_writeback`，强制 · 2026-10-29 用户指定）

用户对参数、风格、口径提出的任何调整（「一定要高对比度的主题」「字号再大一档」「每页 20 条」「超时 5s」「备份只留 1 份」……）都是**长期标准**，不是一次性补丁；本回合执行完**必须回写到全局规则中对应的既有分类**。

| 允许 / 必须 | 禁止 |
|------|------|
| 先按主题定位既有分类（如 `主题/前端对比度`、`交付地址与缓存签章穿透`、`备份目录`、`浏览器操作默认 ego`、`小步提交`），在该分类下按「HARD · 日期 · 用户指定」追加条目 | 另起一个平行分类；散落到不相干段落；只在本回合执行不回写 |
| 写**用户原话关键词 + 可执行数值/阈值**（正文 ≥4.5:1 目标 7:1；20 条/页；5s） | 只写「更好 / 优化 / 提高」等形容词而无判定口径 |
| 先读该分类现状：等价条款**原地更新**并追加日期；冲突以**最新用户原话**为准，旧条标 superseded 并保留历史 | 重复堆叠同类条款；删除历史条款 |
| 只改该分类；改后重读目标片段确认只含本次调整 | 顺手改其他分类 / 扩大范围 |
| 收尾给出文件路径 + 行号 + 原文片段；未回写 = 未完成 | 报「已记录」但不给证据 |

宿主常带：`~/.dsh/AGENTS.md`「用户参数/风格调整写回全局规则」（本机 `~/.cursor/rules/` 已停用，不再手写 `.mdc`）。

### 4.2 面向用户结论置尾（`user_facing_verdict_last`，强制）

用户问了需要**明确结论**的问题，或要求给出判定时：面向用户的回复须**先写依据/过程/解释，最后一行（或末段）给出对应形式的结论**。

| 允许 / 必须 | 禁止 |
|------|------|
| 证据与解释在前；**全文末尾**给出与问法对应的答案（是/不是、能/不能、通过/不通过、已完成/未完成、选哪项等） | 中段先答「是/否」再大段解释，迫使用户翻上去找答案 |
| 开篇可点题，但**不得**把决定性结论只放在开头 | 开篇给结论、正文再解释却不再在末尾复述结论 |
| 计划审查的「是否通过置尾」是本规则的特化（见 `plan_review_requires_code_evidence`） | 把过程进度句当成最终结论却不再收口 |

**豁免**：无决定性结论的闲聊；中途进度汇报（该回合最终收口仍须末尾给结论）。

宿主常带：`~/.cursor/rules/user-facing-verdict-last.mdc`（与 MCP 双写，见 §4.1）。

### 4.3b 汇报只给重点与建议（`user_facing_key_points_and_suggestions_only`，强制）

**用户原话（2026-10-30）：以后 AI 汇报只用汇报重点和建议，除非用户要求。**

面向用户的任何回复，默认只有两块：

```text
重点：<改变状态的事实——结论/数字/失败项/阻塞，一行一条，≤5 行>
建议：<下一步 / 需拍板的选项，一行一条，≤3 行>
```

| 必须 | 禁止 |
|------|------|
| 只写事实与选项，可裁决 | 流水账「我先…然后…」、工具名与路径清单、多级小标题 |
| 证据自存（`dev/debug/<bug>/ladder.md`、`dev/session/`、提交说明） | 默认贴证据表 / 逐条命令回显 / 大段 diff |
| 未验证就写「未验证」 | 用「简述」当借口跳过验证或谎称已完成 |
| 结论置尾（§4.2） | 用反问把格式决策甩回用户 |

**与其它条的关系**：与 §4.3 同向且更严，是其默认形态；§4.5 的伪代码块**只在用户要求或算法确实未理清时**输出，不作为默认汇报项。

**豁免**：用户明确要求详细 / 证据 / 全量 diff / 复盘；安全或数据事故的现场说明。

### 4.3 面向用户简述汇报（`user_facing_brief_plain_report`，强制）

面向用户的**全部**进度 / 收口 / 计划 / 状态说明：聊天里只给**明确、简短、可裁决**的**简述**汇报（与 §4.2 结论置尾配套）。「简述」「只要简述」「说简述」「说人话」触发立即按模板总结**本次计划/会话**。**注意：「减速」≠「简述」，禁止把二者当同义词。**

**与真机验收的优先级（硬，冲突裁决）**：`Accept` / `real_machine_usecases_not_unit_tests` / WB-OP ≻ 简述长度预算。简述**只约束聊天怎么写**，**绝不豁免**真机闭环。未测完时 `结论：` **只能**写「未完成」；**禁止**为赶 ≤5 行 / ≤180 字而跳过真机，却写「已完成 / 通过 / PASS」。通过后简述里最多一句「真机已跑」；证据表仍自存（`automation_test_report_durable_evidence`）。公式：`Closeout→□Brief∧(¬Accept→¬ReportDone)`。

**固定模板（默认且唯一）**：

```text
问题：……（≤2 短句，白话）
改动：…… / 已做：……（≤2 短句）
需你确认：……（仅当必须用户拍板时一行）
结论：已完成 | 未完成 | 通过 | 不通过 | 需你拍板
```

| 允许 / 必须 | 禁止 |
|------|------|
| 行数预算：默认收口 ≤5 行（另可附一行「待提交：…」）；超长先自压缩再发 | 流程复述、工具名堆砌、路径/规则 id 当主叙事 |
| 用词具体、可裁决；结论置尾 | 半截黑话、证据表、流水账「我先…然后…」 |
| 详细技术/证据 **Agent 自存**（Agent Store / `dev/session/`）；用户要「证据/深挖」再贴 | 默认把证据整表贴进聊天；**为简述跳过真机** |
| 未测 → `结论：未完成`（可配「代码已改，验收未完成」） | 未测却 `结论：已完成/通过` |
| 用户口糊「汇报怎么写」→ Agent **自行补全**清晰/短/自存，禁止反问「要简述还是详细」 | 用反问把格式决策甩回用户 |

**豁免**：纯闲聊；用户明确要求技术深挖、完整证据或完整 diff；中途一句进度（该回合最终收口仍须模板 + 结论置尾）。

配套：`requirement_acceptance_always`（先测后报）、`automation_test_report_durable_evidence`（证据仍须采集并持久化，默认不堆进聊天）。

宿主常带：`~/.cursor/rules/user-facing-brief-plain-report.mdc`（与 MCP 双写，见 §4.1）。

### 4.4 禁止脚本批量替换（`no_script_batch_replace`，强制 · 2026-10-28 用户指定）

**改文件必须亲力亲为：一个文件、一次定点编辑；不论规模多大，禁止任何「脚本 / 命令批量替换、批量改写」。**

| 允许 / 必须 | 禁止 |
|------|------|
| 逐文件循环：宿主 `Read` 当前磁盘文件 → 定点编辑工具（Edit / Write / ApplyPatch）改**这一个**文件 → 立即重读复核 → 下一个；文件多时分批推进、逐批汇报 | `sed -i` / `awk` 就地改写、`perl -pi`、`xargs` + 编辑命令、`find … -exec` 改写、`grep -rl … | xargs sed`、`php -r` / `python -c` 遍历重写、一次性生成再批量落盘的迁移脚本、replace-all 宏、编辑器全局查找替换代跑批量改动 |
| `grep` / `rg` / `find` / `diff` 做**查找、统计、验收比对**（只读） | 把「先 grep 出清单再一条命令改完」当捷径——命中后要动手改仍须回到逐文件定点编辑 |
| 例外（缺一不可）：用户本回合原话**明确点名**允许脚本批量操作 → 先把**全部**目标备份到 `<项目根>/dev/backup/<相对路径>.<时间戳>` → 单文件试运行并贴 diff 给用户过目 → 确认后才扩量 → 结束逐文件抽查复核并列出受影响文件清单 | 未经点名授权自行「优化成脚本批量改」；用 git 回滚掩盖批量误改 |

**为什么**：正则匹配面不可控，一个错误模式会同时损坏成百上千个文件（误删内容、破坏编码与换行、夹带他会话在飞的修改，见 `preserve_dirty_workspace`），且往往当时看不出、事后才暴雷；逐文件改错只伤一个、随时可发现可还原。

**违规定性**：用脚本批量替换改了文件——即使结果碰巧正确——也算违规：立即停手、保留现场，在收尾汇报单列「批量替换违规记录」（受影响文件 + 是否已备份 + 处置）。

配套：`preserve_dirty_workspace`（shell 写入绕过 CAS）、`concurrent_session_commit_hygiene`、`global_rules_dual_write_mcp_and_host`。

宿主常带：`~/.dsh/AGENTS.md`「禁止脚本批量替换」镜（与 MCP 双写，见 §4.1；个人 Agent 全局镜按本机实际存在的宿主镜落点）。

### 4.4b 图片禁止进入会话上下文（`no_inline_images_in_context`，强制 · 2026-11-05 用户指定）

**用户原话：「图片不允许存在会话里面，图片最好放在 tmp 这种缓存目录。否则很快就满了。全局 weline-mcp 规则限定死」。**

**图片字节一律不得进入会话 / 线程上下文；要产出图片时先落 tmp 缓存目录，只按路径引用。**

| 允许 / 必须 | 禁止 |
|------|------|
| 图片先**落盘到临时缓存目录**：`$TMPDIR`、仓库 `var/tmp/`、`dev/tmp/`（一次性工作资料归 `dev/`，见 `module_doc_forbids_ephemeral_work_artifacts`），汇报时给**绝对路径 + `ls -l` 字节数** | 用 `read_file` / 视图 / 打开 / 附件 的方式把任何图片（jpg/jpeg/png/webp/gif/bmp/tiff）送进会话；把截图、生成图、素材图、验收图贴进消息流 |
| 交付物图片走 FileAsset / `pub/static` / 站点柜 / 主题静态资源，**同样只给路径** | 把 base64、`data:image/...` URI 贴进提示词、文档、代码、注释、日志、提交信息、规则正文 |
| 确需看像素时才看图，且**先缩略**：`sips -Z 512 -s format png <src> --out <tmp>`；一次会话最多 1–2 张缩略图 | 一次读多张大图；把 `read_file` 当「打开图片查看器」用 |
| 能用非图片证据就说清楚：DOM 文本、尺寸/时序 metrics、`文件:行号`、HTTP 状态 + 响应头 | 用「我看过了截图」当验收证据 |
| 收尾证据写「图片落盘路径 + 字节数 + 会话体积增长」 | 用正文内联图片充当验收凭据 |

**为什么是硬规则（2026-11-05 实测，全部已验证）**

1. **单图放大 16.5 倍**：本地 `ref1.jpg` 300,567B，进入线程后同一张图变成 4,958,616B。三层放大 = JPG→PNG 重编码 **5.92 倍**（`sips -s format png` 实测 300,567→1,778,670B）+ PNG→base64 **1.33 倍** + 同一条 `tool_result` **存两份**（`content[0]` 与 `output` 各一份）= 2 倍。
2. **会话体积由图片决定，不是文本**：Zed 线程库 `~/Library/Application Support/Zed/threads/threads.db`（zstd）两个汉服会话解压后 26.76MB / 22.13MB，其中图片 base64 占 24.43MB / 19.92MB，**全部文本只有 1.65MB / 1.52MB**。
3. **后果是会话卡死，不是变慢**：图片把请求体顶过网关上限（`Zed.log` 里 `request body exceeds 8MB limit` 共 18 次，其中 **8 次是 `Manual compaction failed`**）。压缩本身也要重发整段上下文，所以**自动压缩同样跑不起来**——会话既发不出请求、又压不下去，无法自愈。
4. **换模型没用**：线程记录 `request_token_usage.input_tokens=200000`，Zed 实际窗口 168000（`200000 - 32000`），不是 token 超窗。换 1M 上下文模型不解决问题；`.webp` 也不解决问题（编辑器一律转 PNG），**唯一有效杠杆是像素尺寸与图片数量**（同一张图 1200→768→512 的 PNG 分别 1,778,670 / 861,010 / 417,936B）。

**配套**：`preserve_dirty_workspace`（脏改不可丢弃）、`no_script_batch_replace`（逐文件改）、`module_doc_forbids_ephemeral_work_artifacts`（临时资料落 `dev/`）。

宿主常带：仓根 `AGENTS.md`「图片禁止进入会话上下文」镜 + `~/.dsh/AGENTS.md` 同名镜（与 MCP 双写，见 §4.1）。

### 4.5 算法理解与伪代码汇报（`algorithm_understanding_pseudocode_report`，强制 · 2026-10-29 用户指定）

**用户原话：算法没理清楚，以及汇报的时候涉及到修改算法，就用伪代码、文字示意图等方式汇报理解。**

**触发（命中任一即强制）**：① **算法没理清**——分支 / 边界条件 / 数据来源 / 执行时序 / 失败路径 / 并发与缓存交互，任一处不确定；② **汇报涉及算法或逻辑改动**（改分支、改判定、改顺序、改状态机、改计算方式、改缓存准入）。

| 允许 / 必须 | 禁止 |
|------|------|
| 动码前先给**语言无关伪代码**：`输入 → 输出`、每个分支谓词、边界用例、失败/降级路径 | 只用自然语言糊过去（「大概是这样」「先判断再返回」）就开写 |
| 结构与时序用**文字示意图**：ASCII 流程图 / 状态流转箭头 / 数据流箭头 / 步骤表 | 依赖图床、截图或浏览器渲染才能表达的「示意图」 |
| 汇报固定四段：`改动前伪代码` → `改动后伪代码` → `变化点清单`（哪个分支/条件/顺序/状态变了）→ `边界用例表`（输入 → 期望输出） | 只写「优化了算法 / 逻辑更清晰 / 应该没问题」等形容词当汇报 |
| 伪代码与落盘代码**逐分支对账**，关键分支标 `文件:行号`；不一致时以代码为准并重写伪代码 | 留一份与实现不符的示意图（说了等于没说，且误导后续会话） |
| 伪代码/示意图块不受 `user_facing_brief_plain_report` 的 ≤5 行 / ≤180 字预算约束；散文部分仍简述、结论仍置尾 | 以「简述」为由砍掉伪代码或示意图；把伪代码塞进结论位导致结论不在末尾 |

**豁免**：纯闲聊；不含算法/逻辑内容的简单文案或配置值调整。

公式：`(AlgoUnclear∨AlgoChg)→□(Pseudo∧Diag)`（`AlgoUnclear` / `AlgoChg` / `Pseudo` / `Diag` 为公式局部内置原子）。

配套：`user_facing_brief_plain_report`（简述只管散文）、`user_facing_verdict_last`（结论置尾）、`requirement_acceptance_always`（先测后报）。

宿主常带：`~/.dsh/AGENTS.md`「算法理解与伪代码汇报」镜（与 MCP 双写，见 §4.1；本机 `~/.cursor/rules/` 已停用，不手写 `.mdc`）。

## 5. Codex CLI 宿主委派（`host_delegate_explore_plan_review_to_codex_cli`，**用户显式 opt-in**）

| 允许 / 必须 | 禁止 |
|------|------|
| **默认**：用户本回合**未提及** Codex/codex/Codex CLI → 宿主自行探索、Plan Mode 写详细计划、编码后自审 | **因 PATH/`CODEX_CLI_PATH` 有 `codex` 就自动委派** |
| 用户显式提及 Codex（触发词：`Codex` / `codex` / `Codex CLI` / `用 Codex` / `委派 Codex` / `codex exec` / `codex review`）且宿主非 Codex：探测 CLI；可用则用 **`codex exec`（只读）** 探索并写详细计划，编码后 **`codex review --uncommitted`** | Opt-in 且 CLI 可用时 Cursor 自行写笼统计划、跳过 Codex 探索/审查 |
| Opt-in 时计划正文仅 **背景 / 方案 / 细节**（`plan_content_focus_only`）；细节须含文件、符号/规则 id、测试断言、验收与 fallback | Opt-in 时另起第二套与 Codex 计划冲突或空泛的计划 |
| Opt-in 时 Cursor **只按 Codex 计划做编码**；Plan Mode 仅作审批/展示容器 | Opt-in 时把 Plan Mode 当成第二个计划作者 |
| 使用 Codex CLI **默认最新模型**；命令模板见 `agent_guidance.host_codex_delegation` | 写死 `-m` / `--model` 钉旧模型 |
| **用户可见状态（仅 opt-in 且启动委派时强制）**：启动 `codex` 前聊天明示「Codex 正在工作：{阶段}…」；完成写「Codex 已完成」；回退写「Codex 不可用，已回退宿主：{原因}」 | 静默跑 `codex`，界面上看起来仍是宿主自己在干活 |
| 与嵌套 MCP planner（`knowledge.codex.enabled` / `CodexInvoker`）**解耦**；不依赖该开关 | 因 `knowledge.codex.enabled=false` 就跳过已 opt-in 的宿主委派 |
| 当前宿主已是 Codex：原生完成探索/计划/审查 | Codex 宿主再 shell 嵌套 `codex exec`/`codex review`（递归） |
| Opt-in 但 CLI 缺失/不可执行/鉴权失败/超时/输出不合规：回退宿主 Plan Mode 并**记录原因**（同时发回退可见提示） | Opt-in 失败却静默跳过探索计划门禁 |
| 内容运营（`content_ops_skills_skip_mcp`）与闲聊豁免 | 对产品优化/写博客等仍强制委派 Codex |

权威：`HardConstraintsCatalog::hostCodexDelegation()` → `prepare_project.agent_guidance.host_codex_delegation`（含 `opt_in`）。

## 6. 会话学习知识库与冲突门禁（`session_learning_knowledge_conflict_gate`，强制）

| 允许 / 必须 | 禁止 |
|------|------|
| 把**可复用、应约束后续工作**的用户立场判为 **知识（学习意图）**；一次性交付任务判为 **需求**；改框架架构/策略的需求落地后可再沉淀为知识候选 | 把所有闲聊当知识，或把明确的长期规矩当一次性需求后忘掉 |
| Cursor/Codex 学习 Hook 写入 Learning SQLite；`prepare_project.agent_guidance.learning_conflicts` 与 `resolve_task_context.rules`（validated / contested / contradiction）视为项目记忆 | 静默覆盖已 validated / contested 知识或未关闭 contradiction |
| 改动将与既有知识冲突时：**停工汇报**并等用户决策 | 未汇报、未决策就按新说法改掉旧知识 |
| 用户确认知识后用 `learningctl` 记录证据；用户取代时标 contested/revised 并等决策后再动 | 把内容运营技能回合也当成可静默覆盖知识的借口 |

### 6.1 冲突汇报必须让人能裁决（硬 · 裁决可读）

SessionStart / `prepare_project.agent_guidance.learning_conflicts` 出现 `user_decision_required`，或 Agent 需要用户拍板知识冲突时，**每一条**冲突面向用户必须用白话写清，读完就能选，不必自己查库。

**每条必含：**

1. **争议主题**（一句）  
2. **甲方主张**：经验标题 + `reusable_rule` 白话（可附 experience_id）  
3. **乙方主张**：同上  
4. **为何被标成冲突**：真对立 / 近重复误配 / 与当前任务相撞  
5. **选 A / B 的影响**  
6. **≥2 个可执行选项 + 推荐**

**禁止：**

- 只丢 `contradiction_id` / `experience_id`  
- 只报计数（如「contested=2, open_contradictions=2」）  
- 只写「有冲突，请裁决」却不说争什么  

`learning_conflicts` 载荷里已有 `left_title` / `left_rule` / `right_title` / `right_rule`（及 `user_facing_report_schema`），汇报时必须展开给人看，不得原样甩 JSON 给用户。

### 6.2 规则提取必须抽象（`learning_rule_extraction_must_be_abstract`，强制）

会话学习 / 知识候选 / 升格硬规则时：**`reusable_rule` 必须是抽象机制（通则）**，能约束一类情况；**禁止把特例写成规则正文**。

**「具体当规则」主义（盯死）**：把某个**特例**当成全局规则——例如：

- 某个**部件**的私有 CSS / 布局写法 → 升格成「全站都要这样写」的硬规则  
- 某一页、某一 Provider、某一站/主题名、某一绝对路径上的一次性修法 → 原样写进 `reusable_rule`

特例只能当**例子**，规则要升到机制层（Token / 归属 / 门禁 / 同类表面共同约束）。

| 字段 | 写什么 |
|------|--------|
| **`reusable_rule`** | 抽象机制（可复用于同类部件/页面/模块） |
| **`positive_example` / `negative_example`** | **仅**特例（某部件 CSS、某站、某路径、某次对话措辞） |
| **`title`** | 短标签 |

**错误 vs 正确：**

| 错误（特例当规则） | 正确（抽象规则 + 特例例子） |
|------|------|
| 「`widgets/foo.css` 必须 `display:flex; gap:8px`」当规则 | 规则：部件外观须走主题 Token/约定布局壳；例子：foo 部件曾私写 gap |
| 「登录页布局只能由 Theme 内嵌」当规则 | 规则：业务布局归拥有模块，Theme 只提供机制；例子：登录仅为举例（`theme_mechanism_not_foreign_content`） |

另禁：`reusable_rule`=title/example、用户原话/问句整段当规则、「Verify this user-reported…」包装句当规则。

提取器与 `LearningReusableRuleGate` 拒收特例伪装；Agent 手写知识同样遵守。宿主常带：`~/.cursor/rules/learning-rule-extraction-abstract.mdc`。

权威：`HardConstraintsCatalog` → `session_learning_knowledge_conflict_gate` / `learning_rule_extraction_must_be_abstract`。

### 6.3 经验台账与自我进化（`session_learning_knowledge_conflict_gate` 的扩展，强制）

| 允许 / 必须 | 禁止 |
|---|---|
| 开工先加载经验：Weline 仓内以 MCP 学习库为准（`prepare_project.agent_guidance.learning_conflicts`、`resolve_task_context.rules`、`learningctl`）；跨项目工作法读宿主台账 `~/.dsh/learnings/<project>.jsonl`（`php ~/.dsh/bin/learning.php check --project=<p>`） | 不查经验直接开工；把宿主台账当成项目知识权威 |
| 收尾/纠偏后记录：`add --rule --evidence`（MCP 用 `learningctl evidence/outcome`）；只记可复用、可被违反、有证据的通则 | 记一次性事实、原样聊天、未验证猜测；把特例写成规则（见 §6.2） |
| 冲突：新证据 `supersede --id --by --reason`（MCP 标 contested/revised 并等用户裁决），历史保留 | 静默覆盖 validated 知识；手改他人台账行 |
| 重大不符合：需求违反 active 经验（P0/P1、发布、安全、并发）时，先警告「经验 id + 具体风险 + 替代方案」，用户裁决后再做 | 明知违反仍静默执行 |
| 用户指定方案：最高权威，`add --source=user` 并 supersede 冲突项（自我进化），后续按新方案执行 | 口头答应但不更新经验，下个会话又回到旧规则 |

- 宿主全局规则：`~/.dsh/AGENTS.md`「自我进化」节；双写镜像 `~/.cursor/rules/learning-ledger-self-evolution.mdc`。
- 并发安全：append-only + `flock`；不同会话各自追加，冲突用 supersede 表达。

## 7. 工作区不可丢弃（`preserve_dirty_workspace`，**P0 最高级** · 2026-10-30 升级）

**级别：P0，本套硬规则中的最高级。** 同一工作区常年多会话并行落盘（多 chat / 子智能体 / MCP 自愈刷新），**丢弃他人的修改 = 不可挽回的代码丢失**。本条优先于本索引其余全部规则，也优先于任务速度、交付期限与任何「先跑起来 / 先对齐 HEAD / 先清场」的理由；下级规则与本条冲突时本条胜。

MCP 的自愈、宿主重载、插件代次刷新、验证回滚和崩溃恢复，以及普通宿主编辑，都必须保留任务开始前已经存在的 tracked、staged、untracked 与 ignored 脏改。

**宿主 Agent / Shell 同等禁止（硬）**：不得为「对齐 HEAD / 清场 / 方便重做编辑」而对工作区执行 `git checkout -- <path>`、`git restore`、`git reset`、`git clean`、`git stash` 或任何等价擦脏。

**脏改区 dirty-load（硬）**：任何 Write / StrReplace / ApplyPatch 之前，必须先宿主 Read **当前磁盘**工作区文件；所有修改必须在该**已存在的脏改内容**上继续编辑。禁止拿 HEAD、索引、对话历史里的旧缓冲、其它会话快照、agent-transcript 摘录或任何更旧基线来当「原文件」再写回——这会导致**会话间相互覆盖**。多 Agent / 多聊天并行时，不得用本会话持有的旧版本覆盖其它会话正在推进的脏文件。Hash 漂移只能 fail-closed 保留磁盘现场，禁止「先还原旧版再覆盖」。丢代码风险优先于操作便利。

**证据（硬）**：每个被改文件在改动前后各取一次 `shasum -a 256`（+ `stat -f '%Sm %z'`），两个值与重读片段一起进收尾汇报；缺 hash 证据 = 本条未执行。

**违规处置（P0，硬）**：① 立即停手；② 保留现场（禁止用 `git checkout` / `restore` / `reset` / `clean` / `stash` 掩盖）；③ 当回合如实报出受影响文件与被覆盖内容；④ 记入经验台账；⑤ **同一会话再犯 → 停止本会话全部文件写入**，只做只读排查，等用户裁决。

MCP 子进程只允许只读 Git 检查，禁止上述全部 Git 写操作，禁止 config/helper/pager 命令注入及 force/discard 变体。分支切换只能由工作区所有者显式执行。

## 7b. 共享脏树的提交范围（`concurrent_session_commit_hygiene`，**P0 最高级** · 2026-10-30 升级）

多 Agent / 多聊天 / MCP 自愈刷新可能共用**同一棵脏工作树**；§7 `preserve_dirty_workspace` 管「不许擦」，本节管「**提交时不许夹带**」。

**归属判据（先判再动）**：① 是否落在本回合**声明改动集**内；② 文件 mtime 是否落在本会话动作窗口、而 diff 主题与本回合任务无关 → 判他人在飞；③ 生成物（MCP 目录/i18n 导出/主题编译 tpl/`var/**`）默认**不算自己**。

**暂存纪律（硬）**：只 `git add -- <显式路径>...`；**禁止** `git add -A`、`git add .`、`git commit -a` 等扫全树写法。

**提交前对账（硬）**：`git diff --cached --name-only`（或 `--stat`）必须**逐项等于**声明集；多出的路径只能 `git restore --staged <多余路径>` 撤出索引——**只动索引、不碰工作区**（这是本规则唯一允许的 un-stage）；`git restore <path>`（工作区）仍属禁止。

**共享树禁部分暂存（硬）**：`.git/index` 是**整个 checkout 的单例**，不是按会话隔离——任何**跨会话停留**的"半暂存"都会被对方的**无路径 `git commit`** 一起卷走（反向夹带），反之亦然；若在 `git diff` 与 `git apply --cached` 之间对方重写了同一文件，暂存进去的会是**对方更新后的内容**（竞态，不是丢数据，但会把他在飞内容挂到你的提交信息下）。因此：① 只**整文件**暂存**独占**路径，并在同一动作内提交完毕；② **共写文件**（同文件含他会话改动）**禁止** `git add -p` / 交互式挑 hunk / `git apply --cached` 部分暂存；确需自己落地共写文件时，改用 **`git worktree`（各自独立 index，本仓已有先例）** 或与他会话**合并提交**；③ 撤出误加只允许索引级 `git restore --staged <path>`，且须**立即**提交完毕，不留残局。注：其它会话的写入是**按路径落磁盘**，索引不参与文件寻址，故暂存**不会**导致对方"写错文件"——真实风险是**共享索引的双向夹带**与上述竞态。

**重叠文件（硬）**：dirty-load 磁盘现版，并用 `git diff -- <file>` **逐 hunk** 确认索引里只含自己的语义；归属不明 → **停工问用户**，不替他会话裁决、不顺手「清理」。

**收口汇报（硬）**：必须列出「本回合提交的路径」与「**故意未提交的他会话脏改路径**」。

**写入纪律（硬）**：工作区文件只用宿主 `edit` / `write`（平台 CAS 闸门：**读后被外部改写即 fail-closed 拒绝**，实测 `Error: … file changed since it was read`；未读先写同样被拒）。**禁止**用 `>`、`sed -i`、`patch`、`tee` 等 shell 写入绕过闸门。**共写文件优先定向 `edit`，禁止整文件 `write`**——`edit` 只替换目标片段，天然保留他会话在其它行区的改动。**残余口子**（CAS 覆盖不到，须靠隔离或审查兜底）：① 读→写窗口内并发双写；② shell 写入；③ 区域级冲突无感知（CAS 只看整文件是否变过）。

**并行与共写隔离（硬）**：① 只写**独占**文件时可在共享树继续；② 凡触碰**共写文件**（同文件含他会话改动）或不确知归属的文件，改用 `git worktree add`（**独立工作树 + 独立 index**，本仓已有先例）或与他会话合并提交，**禁止**在共享树里裸改裸提交。可选机械化：声明集落 `dev/session/{slug}/commit-scope.txt`，配 pre-commit 钩子校验 `git diff --cached --name-only ⊆ 声明集`。

**合并须审查（硬）**：跨会话 / 跨 worktree / 跨分支的合并**必须审查合并**，禁止盲合并与自动丢一侧：① 先 `git diff <base>...<branch>` **逐文件、逐 hunk** 审查，再 `git merge --no-commit` 停下看 `git diff --cached`；② **禁止** `-X ours` / `-X theirs` / `-s ours` 等自动丢弃一侧的解析（冲突只能人工合，且必须两边语义都在）；③ 合并后**双方对账复验**：`git grep` 确认两边新增的 id / 函数 / 片段**都还在**（例如两条硬规则 id 同时在 `mcpOperationalRules()` 与索引中出现）；④ 证据**双落点**：本地工作记录写 `dev/session/{slug}.md`，但**该目录被 `.gitignore` 忽略、不入库**——可入库的合并证据必须同时写进拥有模块的 `doc/开发日志.md`（合并范围、逐文件审查结论、对账命令与输出、被排除文件），否则事后无据可查；**禁止**把「合并成功 / exit 0」当成审查通过。

权威：`HardConstraintsCatalog::mcpOperationalRules()` → `concurrent_session_commit_hygiene`。

**口令豁免**：用户把「提交」当作发船口令时，本节选择性暂存让位，改为一次提交全部非忽略工作区变更。用户把「发布」当作发船口令时，同样提交全部非忽略变更，但按功能分成多次 commit，禁止揉成一次。否定（先别提交 / 不要提交 / 先别发布 / 不要发布）与正在定义该词时不豁免。单独「发布主题」不豁免。豁免仍禁止 `stash` / `checkout --` / `clean` / `reset`。

## 7c. 口令「提交」= 全量提交并更新各生产站（`user_utterance_commit_ships_dev_and_sites`，强制）

用户消息把「提交」当作发船口令（含「确认提交」「提交吧」）时，按顺序做完，不得停在本地 commit：

| 步 | 动作 |
|----|------|
| 1 | 一次提交工作区全部非忽略变更。无变更不空提交。密钥/凭证文件停手报告，不提交该路径。 |
| 2 | 该提交落在分支 `dev`。当前已在 `dev` 则留在 `dev`；否则合并进本地 `dev`，禁止 force，禁止丢掉另一分支。 |
| 3 | 把 `dev` 推到本仓声明的 **Gitee 与 GitHub 两个远程**（`git remote -v` 核对；站柜惯例是 `origin` + `github`）。禁止写死 URL，禁止 `--force`，禁止跳过 hooks。 |
| 4 | 任一生产 SSH 写入之前：`php bin/w e2e:run --suite=commerce-release` 必须全 PASS。失败则停在推送之后，不上机。 |
| 5 | 当回合读 `websites/README.md`、各站柜 `README.md` 与 **`关系.md`**。只更新**写明了生产主用 SSH Host 且写明了应用根**的站柜。无生产 Host 或应用根未核验的站柜跳过。软链/别名站柜只算一次。同一 Host、不同应用根分开更新，禁止按 IP 合并。禁止把主机、IP、目录、主题名写进本规则。 |
| 6 | 对每个这样的站柜：SSH 到其主用 Host，进入其应用根，然后 `maintenance:enable` → `php bin/w core:update -b dev` → `php bin/w setup:upgrade`（系统更新）→ `server:reload -r` → `maintenance:disable`（中途失败也要关维护）→ `php bin/w theme:update`（主题更新；主题名以该站柜绑定为准，未写则跑已绑定范围）。`-b` 必须是字面 `dev`。**主题更新是世代切换（构建新代次→校验→翻指针），不得放进维护窗，也不得为它单独开关维护模式。** |
| 7 | 设计主题不进 Git。本步的 `theme:update` 只重新发布**该应用根上已有**的主题。用户没有另外要求上传主题文件时，禁止顺手把本机 `app/design` 传上去。另说「主题更新 / 更新某主题 / 发布主题 / 发布某主题」时走 `theme_update_matches_site_cabinet`（先按 `关系.md` 拷贝再更新），不要用本步代替那次上传。 |
| 8 | 仅当该站柜写明这次升级会动数据库时才备份库。禁止做站柜明确禁止的整站/代码/主题备份。 |
| 9 | 更新后探活走 SSH 上的 `127.0.0.1` + `Host` 头。禁止从 Agent 本机 curl 公网域名。 |

**不触发**：先别提交、不要提交、别提交、不用提交、先不提交、不要 commit；只是在讨论或定义「提交」这个词；Agent 自己写的「待提交」提醒。

本口令不豁免：脏工作区不可擦除、hooks、禁止 force、生产用户数据与 `env.php` 保护。

宿主常带：`~/.cursor/rules/user-utterance-commit-ships-dev-and-sites.mdc`。

## 7d. 口令「发布」= 按功能提交、推两仓，并在有服务器的站做核心/系统/主题更新（含发布主题）（`user_utterance_publish_branch_to_sites`，强制）

用户消息把「发布」当作独立口令（含「确认发布」「发布吧」）时，按顺序做完。这不是口令「提交」（那条是一次提交并固定 `-b dev`）。单独说「发布主题」时**不要**走本条。

| 步 | 动作 |
|----|------|
| 1 | 分支默认是**当前检出分支**。同一句里写了分支名则用那个分支。禁止把站名、主题名或截断的 `-b de` 当分支。 |
| 2 | **按功能提交**全部非忽略本地变更：一个功能一次 commit，禁止揉成一次大提交。没有变更不空提交。密钥/凭证文件停手报告，不提交该路径。 |
| 3 | 把该分支推到本仓声明的 **Gitee 与 GitHub** 两个远程（`git remote -v` 核对）。禁止 `--force`，禁止跳过 hooks。推送被拒则停在上机之前。 |
| 4 | 任一生产 SSH 写入之前：`php bin/w e2e:run --suite=commerce-release` 必须全 PASS。失败则不上机。 |
| 5 | 当回合读 `websites/README.md`、各站柜 `README.md` 与 `关系.md`。只更新写明了生产主用 SSH Host **且**写明了应用根的站柜。没有服务器或应用根未核验的跳过。软链/别名只算一次。同一 Host、不同应用根分开更新。禁止把主机、IP、目录、主题名写进本规则。 |
| 6 | 对每个这样的站柜：SSH 到其主用 Host，进入其应用根，然后 `maintenance:enable` → `php bin/w core:update -b <所选分支>` → `php bin/w setup:upgrade`（系统更新）→ `server:reload -r` → `maintenance:disable`（中途失败也要关维护）→ **发布主题**（关系卡写明了主题才拷贝该主题目录，无 `--delete`）→ `php bin/w theme:update`（站柜写了主题名就 `-t`，没写主题名则只跑已绑定范围、不猜拷）。**主题更新不得放进维护窗；它是世代切换，不需要维护模式。** |
| 7 | 仅当该站柜写明这次升级会动数据库时才备份库。探活用 SSH 上的 `127.0.0.1` + `Host` 头。禁止从 Agent 本机 curl 公网域名。 |

**只说「发布主题 / 发布某主题 / 更新主题 / 主题更新」**：只做那一张关系卡的主题拷贝和 `theme:update`（不开关维护模式），不提交、不推两仓、不做核心更新。

**不触发**：先别发布、不要发布、别发布、不用发布、先不发布；只是在讨论或定义「发布」这个词；口令「提交」。

本口令不豁免：脏工作区不可擦除、hooks、禁止 force、生产用户数据与 `env.php` 保护。

宿主常带：`~/.cursor/rules/user-utterance-publish-branch-to-sites.mdc`。

## 8. 运行/状态查询默认本机（`runtime_status_query_local_first`，强制）

| 默认 | 禁止 |
|------|------|
| cron / 队列 / AI·i18n 定时翻译进度 / 日志 / DB 计数 /「还在跑吗」等**运行状态查询默认查本机**工作区库与进程 | 用户未明示时 SSH/查生产或预发；把历史会话里的「线上」当成默认 |
| 仅当用户明示「线上 / 生产 / ssh weline / aiweline.com / 预发」才查对应远端 | 把 SSH MCP **默认 profile=`weline`** 误读成「默认查生产」；发明「翻译相关必须查线上」特例 |

SSH 主机映射只解决「要连生产时连哪台」，不改变查询目标默认值。

## 8a. 生产公网 HTTP 探活禁 Agent 本机 curl（`production_http_probe_forbids_agent_local_curl`，强制）

| 必须 | 禁止 |
|------|------|
| 用户已授权线上/生产时，探活公网店面：SSH 到站柜 **主用 SSH Host**，在远端对 `127.0.0.1`（或本机 loopback）带 `Host:` / SNI 做 curl；或等价 SSH MCP | 从 Cursor/Agent **本机**对生产公网 FQDN（含 apex/www、CDN 前）`curl`/`wget`/`httpie`/裸 `fetch` 做连通性/状态/抽 HTML |
| 命中 `shared_ban` / 浏览器 Forbidden：在目标机 `php bin/w server:security:unblock --ip=…` 或 `--clear-all`（按运维判断） | 用更多本机公网 curl「再试一次」解封；把非浏览器 UA 探活当成浏览器验收 |
| 生产店面 HTML / robots / sitemap 验收：在同一 SSH 命令内从 `generated/framework/fpc_pierce_secret` 读取安装级穿章，请求 URL 追加 `w_fpc_pierce=<secret>`；secret 只进 shell 变量，禁止打印、落日志、写文档 | 不带穿章直接探活；把维护页或旧 FPC 内容当成真实页面 |

**豁免（互补）**：本机验收 Host（`*.test.weline.com`、项目 `127.0.0.1`/`localhost` 端口）仍按 `browser_operator_fail_closed_release` 允许打开 Browser 前 curl 探活；宿主 Browser WB-OP（真实浏览器 UA）不走本条封禁路径。

**穿章（生产 HTML 验收强制）**：SSH 到生产后执行，例如：

```bash
secret=$(cat generated/framework/fpc_pierce_secret)
curl -sS -m 10 -H 'Host: www.example.com' \
  "http://127.0.0.1/robots.txt?w_fpc_pierce=$secret"
```

穿章只打穿 FPC，不替代 Host/SNI，也不等于允许本机直连公网 FQDN。

**本地交付地址的章（HARD · 2026-10-28 用户指定 · 与生产段互补不冲突）**：本机 `*.test.weline.com` 交付 / 汇报链接里的 `w_fpc_pierce=` **必须内联已解析的真实值**——占位符（`<PIERCE>` / `<install_secret>` / `PIERCE`）链接 = **未交付地址**：点开送出字面量，边缘 `fpc-pierce.map.conf` 匹配不上，仍是 FPC HIT。取法 `FpcPierceStamp::ensureSecret()`：**env `wls.fpc_pierce_secret` 优先**，`generated/framework/fpc_pierce_secret` 兜底；两者不一致时**以 env 与 `var/server/nginx/conf/fpc-pierce.map.conf` 为准**（用兜底值会「看着带章、实际仍 HIT」，2026-10-28 实测踩过）。交付前必须自证：同一 URL 带章 `x-wls-fpc-status: MISS` + `cache-control: … no-store`，不带章 `HIT`；两者都 HIT = 章未生效，先修密钥源再交，不得照发。以上仅限**本地开发章**（用户明确：本地章与线上章不是一个，开发期不算机密）；**生产段仍严格禁止打印/落日志/写文档**，本机文档与规则正文也只写取法不写死值。

**为何**：WLS `attack_guard` / `path_scan` 可对非浏览器 UA 写入 `shared_ban`，封的是共享出口 IP——会连带操作员本机浏览器 Forbidden。

技能：`production_http_probe` / `weline-production-http-probe`。宿主双写：`~/.cursor/rules/production-http-probe-forbids-agent-local-curl.mdc`。

### websites 站点柜 → SSH Host（防误绑）

本机 `websites/<site>/`（不进 Git）是各公网站点的**生产主机事实柜**。做该站线上/生产/部署前必须 Read 对应 `README.md`。

| 站点柜 | 主用 SSH Host | 禁止 |
|--------|---------------|------|
| `websites/changanhanfu.com/` | **`changanhanfu`**（IP `199.102.216.204`） | `hanfu` / `daocharms` / `47.251.242.124` / `weline` / 库 `www_aiweline_com` |
| `websites/daocharms.com/` | **`daocharms`**（IP `47.251.242.124`；兼容 `hanfu` 仅同机进机） | `changanhanfu` / `199.102.216.204` / `weline` / 汉服 wwwroot / 库 `changanhanfu` |
| （无柜）www.aiweline.com | **`weline`** | `weline-saas` 当默认生产；汉服机当官方站 |

索引：本机 `websites/README.md`。Cursor alwaysApply 镜像：`.cursor/rules/ssh-weline-host.mdc`（本机生成/维护，不进 Git）。

## 8b. 浏览器操作默认 ego（`browser_automation_uses_ego`，强制）

| 必须 | 禁止 |
|------|------|
| 打开网站、点选、填表、截图、抓页面、UI/交互验收：默认用 **ego lite**。DSH 宿主用 `dsh-ego-browser` 工具：先 `ego_doctor` 探代次，再 `ego_recall`（已知站点）→ `ego_run`（一次任务一段脚本）→ `ego_learn`（跑通后固化）→ `ego_site_run`（下次直接调）；需要真人时 `ego_handoff` | 用 Chrome / puppeteer / Playwright / headless chromium 做**探索、点选、截图、UI 验收**；为「省事」新开自动化浏览器 |
| 工具未加载时按 `ego-browser` 技能用 CLI：`ego-browser skill` 读本机代次指南，再用 `ego-browser nodejs` 跑整段任务；装在 `~/.dsh/profiles/<profile>` 后需重启 DSH 才注册工具 | 把「插件未重启」当成回退到 Chrome/Playwright 的理由 |
| 仓库正式 e2e 仍走 `php bin/w e2e:run`（`e2e_playwright_formal_runner_only`）；ego 用于真机交互与验收取证 | 用 ego 脚本冒充仓库 e2e 套件；用 Playwright 冒充 WB-OP 交互验收 |
| 用户明确点名「用 Chrome / Chrome 扩展 / Weline profile」时才走 Chrome 契约（`google_chrome_reuse_before_connect` / `browser_tab_group_identity`） | 默认把外部 Chrome 当浏览器入口 |
| 验收仍须遵守 `browser_operator_self_test` / `browser_cache_disabled_on_open` / `browser_operator_fail_closed_release`（禁缓存、穿章、探活、卡死释放） | 因换了 ego 就跳过缓存禁用、穿章、截图/审图证据 |
| **用毕收口（`ego_browser_tab_closeout_after_use`，HARD · 2026-10-29 用户指定）**：**用完之后当回合就关掉正在用的标签页**——中间页 `await page.close()`，任务收尾 `task.finish({ keep: [] })`（技能 CLI）或 `completeTaskSpace(name, { keep: false })`（DSH 工具），默认关光本任务开过的标签页；会话首次用 ego 前 `listTaskSpaces()` 盘点，回收不属于在飞任务的 `ownership === "agent"` 滞留空间；收尾汇报附收口实测（ego 进程数 + 空间清单） | 任务结束不收口、把用过的页面 `keep` 留着、每步新建 taskSpace、循环 `newPage()` 叠标签（单任务并发 ≤3）；出错或等用户接管时调 `finish()`（该情形禁止 finish） |

### 8b.1 ego 脚本编写层（2026-11-06 实测，写脚本前先对一遍）

| 必须 | 禁止 |
|------|------|
| CLI 用 stdin 整段脚本：`ego-browser nodejs <<'EOF' … EOF` | 先把脚本落盘再 `node dev/tmp/x.js` 跑（报 `ReferenceError: takeOverTaskSpace is not defined`） |
| 页面代码只写在 `page.evaluate(...)` 内；脚本层只做编排 | 脚本顶层写 `document.querySelector` / `window.*`（Node 里没有 `document`，报 `ReferenceError: document is not defined`） |
| 路径一律绝对（含被读写的本地文件，用 `await import("node:fs/promises")`） | 依赖 shell 的 cwd / 环境变量（ego 脚本不继承，相对路径直接失效） |
| 读表单值要递归穿透 shadow root（`if (el.shadowRoot) walk(el.shadowRoot)`），再读 `value` / `value.length` | 只用 `document.querySelector` 判「有没有填进去」（登录框常在 shadow DOM 内，恒返回 `null` → 把「已填好」误判成「填失败」） |
| 选择器限定到唯一目标（如 `css:div[role="textbox"][name="body"]`） | 用会命中 2+ 元素的宽选择器（如 `css:[name="body"]`），`fill` / `setInputFiles` 报 `ElementResolutionError: matched 2 elements` |
| 要清登录态只按 origin 清：`page.cdp("Storage.clearDataForOrigin", { origin, storageTypes: "cookies" })` | 用 `Network.clearBrowserCookies` 清整个 profile（所有站点一起掉登录、不可恢复） |

安装（DSH）：`dsh plugin --profile <name> add -w @dshworks/dsh-ego-browser`，重启 DSH；工具面 = `ego_doctor` / `ego_recall` / `ego_run` / `ego_site_run` / `ego_learn` / `ego_forget` / `ego_handoff`。ego lite 本体与 `ego-browser` 命令需先装好并完成引导（<https://lite.ego.app/>）。

**为什么收口是硬规则**：ego 的任务空间与标签页是全机共享资源。事故实录（2026-10-29 00:30，本机实测）：AI 会话开完不关，ego lite 泄漏 61 进程 / 8GB RSS（12 个 Renderer 中 4 个存活 11 小时以上 = 浏览器开机时长），叠加 swap 打满（10.5GB/11.25GB），load 冲到 76.88（10 核）；回收滞留空间后 ego 降到 22 进程 / ~2GB。僵尸进程（`<defunct>`）另案：那是父进程不 wait（本机为 verge-mihomo、AI Work 助手），与 ego 无关、不占 CPU，处置法是重启父应用。

索引：本机 `~/.dsh/AGENTS.md`「浏览器操作默认 ego · 用毕收口」；宿主镜像由 MCP 生成，禁止手写。

## 8c. MCP 换代次是自动的（`mcp_runtime_generation_self_reload`，强制 · 2026-11-06 用户指定）

需求来源：用户原话「让每个会话都能正常启动 mcp」。此前 `MCP_RUNTIME_STALE` 会在源码一改就把全部活跃会话打死，只能人工重启宿主；现在的口径如下。

| 必须 | 禁止 |
|------|------|
| 改完 `bin/` 或 `src/` 后什么都不用做：运行中的 STDIO 子进程在空闲 tick（≤1s）自检代次，stale 就原地 `pcntl_exec` 换代（**pid 与 stdio 管道不变**，无需重新 initialize，宿主句柄继续有效） | 把「重启宿主 / Reload Window / 新开会话」当成改完 MCP 源码的标准步骤 |
| 判断现状看响应里的 `result.structuredContent._weline_mcp_runtime`：`pid` / `loaded_generation` / `current_generation` / `source_current`（`loaded_generation` 是构造期只读快照，同 pid 下它变了 = 真的换代了） | 用 `result._weline_mcp_runtime`（路径错，取不到）；用「进程还在」推断「代码是新的」 |
| 指纹只覆盖**运行时会加载的代码**：`bin/` + `src/` 的 `require_once` 链。`scripts/`、`tests/`、安装元数据属一次性工具，改它们**不应**触发 stale | 往指纹里加 `scripts/` 或安装元数据（2026-11-06 根因：一次 `scripts/project-guidance-mcp-install.php` 编辑把所有活会话打成 stale，而服务端代码根本没变） |
| 只有「早于本机制启动」的老进程需要一次性让宿主重租（新会话/新窗口）；这是引导代价，不是复发问题 | 对健康进程 SIGTERM 来「刷新代码」（撕裂当前会话管道，仓内 `scripts/project-guidance-reload-policy.php` 明令禁止；`WELINE_MCP_FORCE_BOUNCE=1` 仅用于 transport 已死） |
| 探活/复验要走真工具（`prepare_project` / `project_index_status`），`health` 是唯一豁免 stale 拒绝的工具 | 用 `health` 能返回就当「门禁已解除」 |

权威实现：`app/code/Weline/Ai/Mcp/src/ToolService.php`（`sourceGeneration` / `runtimeGenerationStale`）+ `src/McpServer.php`（`waitForInput` / `reloadStaleRuntime`），运维口径见 `app/code/Weline/Ai/Mcp/docs/OPERATIONS.md`「Runtime generation and in-place reload」。

## 9. 模块 doc 禁放一次性工作资料（`module_doc_forbids_ephemeral_work_artifacts`，强制）

| 允许写入模块 `app/code/*/doc/` | 禁止写入模块 `doc/`（改写到仓库根 `dev/`；`dev/` 默认 gitignore） |
|------|------|
| 三文档契约：`需求.md` / `功能现状.md` / `开发日志.md`、README | SESSION 总控、`plan.md` / `task.md` / `*-plan.md` / `*-task.md`、team roster/channel/meetings、停工汇报波次文件 |
| 耐久指南 / API / 架构说明、`doc/ai/skills/**` | 一次性 ops brief、scratch、临时调查/排查笔记（含性能 timing 五阶段稿）、可弃验收/烟测日志 |
| 耐久功能规格：`doc/开发/spec/{slug}.md`；已沉淀为产品知识的长期章程 | 一次性「\*修复\*.md」会话笔记；把临时操作文件「归档」进模块 doc 冒充耐久文档 |

权威路径：`dev/session/{slug}.md`（含工程计划与任务勾选）、`dev/team/{slug}/`、抛掷物 `dev/tmp/`。  
**禁止**再写模块 `doc/开发/plan.md` / `doc/开发/task.md`——旧交付流程若仍出现该路径，以本条与 `requirement_session_dashboard` 为准。  
耐久结论可**摘要**进归属模块 `doc/开发日志.md`；**禁止**把整份排查/计划稿留在模块 `doc/开发/`。  
历史已落在模块 `doc/开发/team|session` 的文件可只读延续；**新建写入必须进 `dev/`**。

> **禁止迁移历史 team/session 纪要（血泪教训）**：`doc/开发/team|session` 下**已入库**的历史纪要属「只读延续」豁免——**保持原地不动**（勿批量迁进 `dev/` 让已入库纪要脱版本控制）。
> - **例外（用户明示 / 本条纠偏批次）**：`doc/开发/` **根级**误放的一次性资料（`plan.md`/`task.md`/`*排查*`/一次性`*修复*`等）**应当**迁到 `dev/session/` 或 `dev/tmp/` 并从 Git 取消跟踪；**禁止**在模块内改名归档（如 `doc/开发/纪要/`）。
> - 动 `dev/` 前必须先 `git check-ignore` / `git ls-files` 验证目标目录是否受版本控制。

工程团队路径见 [工程团队.md](../../../../../../dev/ai-command/ai/工程团队.md)。

## 10. MCP 编译（权威落点）

| 产物 | 位置 | 职责 |
|------|------|------|
| `hard-constraints.v1` | `prepare_project.agent_guidance.hard_constraints` + MCP `instructions` preamble | 全局硬约束（由硬规则索引与各分册编译） |
| `host-codex-delegation.v1` | `agent_guidance.host_codex_delegation`（亦挂在 hard_constraints 包内） | Cursor↔Codex CLI 宿主分工 |
| `mcp-skills.v1` | `agent_guidance.mcp_skills` + `resolve_skill` / `get_skill` | 按任务可拉取的工程技能正文 |
| `session_startup_notices` | 同上 `agent_guidance` | **只指路**，不复制细则 |
| `workflow_contract.v1` surfaces | `resolve_task_context` | 按任务下发 Taglib/Theme/Hook 等细则 |
| 宿主 `AGENTS.md` / ensure | 仓库根 / 脚本 | 只负责接通 MCP，不写框架法 |

实现类：`app/code/Weline/Ai/Mcp/src/HardConstraintsCatalog.php`、`McpSkillCatalog.php`、`GuidanceWorkflowCatalog.php`。**改本册 / 索引 / 交付流程 / 目录后，必须跑**：

```bash
php app/code/Weline/Ai/Mcp/tests/guidance-workflow-contract.php
php app/code/Weline/Ai/Mcp/tests/mcp-skills-catalog.php
php app/code/Weline/Ai/Mcp/tests/host-mcp-registration-contract.php
```

## 相关

- [AI硬规则索引.md](../AI硬规则索引.md) · [规则/10 工程流程与验收](./10-工程流程与验收.md) · [AI工程交付流程.md](../AI工程交付流程.md) · [AI开发治理.md](../AI开发治理.md)
