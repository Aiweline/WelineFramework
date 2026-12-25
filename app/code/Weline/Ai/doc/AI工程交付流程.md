# Weline AI 工程交付流程

> 本文是 Weline 框架仓 AI 客户端执行开发任务的**强制工作流**入口。与 [AI开发治理](./AI开发治理.md) 配套：治理定义权威与门禁，本文定义**按什么顺序做**。  
> **压缩脊柱**（去重 + 真机闭环）：[AI流程总览.md](../../../../../dev/ai-command/ai/AI流程总览.md)。冲突时以硬规则 + 总览为准。

## 适用对象

- Codex、Cursor 及其他通过 `weline_project_intelligence` MCP 接入的客户端。
- **非编码**（闲聊、概念解释、与本仓实现无关说明）：通常跳过 MCP（含 ensure / `prepare_project`）。
- **编码/工程**（改代码、修 bug、补测试、模块文档、诊断/评审、部署规划、验收结论）：必须遵循本文完整工作流。

## 核心原则（Vibe Coding 工程化）

1. **先路由，再进队**——`intent_lane_router`（技术 / OBC / 内容运营 / 站柜 / 闲聊）。
2. **先定义问题，再写代码**——目标、非目标、成功标准不明时不执行。
3. **先计划，再执行**——先有需求拆解 / 架构映射 / 验收项，再用宿主原生工具改代码。
4. **闭环=真机验收**——UT/契约只锁正确性；交付必须 WB-OP 和/或正式 e2e 覆盖已冻 UC（`real_machine_usecases_not_unit_tests`）。
5. **AI 不能自证正确**——只信可复现命令、真机证据、diff 与 Browser 读图结果。
6. **用户要固化用例就固化**——落模块正式 e2e 路径，只用 `php bin/w e2e:run`。

## 强制阶段

```text
0a 车道路由（必做）  intent_lane_router → engineering|opc_obc|content_ops|website_ops|chat
0  会话引导（工程）  ensure → prepare_project → 遵守 hard_constraints
1  定位与需求确认    request_grade + 需求.md / 会话笔记
1b 澄清与用例规格    doc/开发/spec/{slug}.md（EARS + UC；feature 硬）
1c 宿主计划模式      Agent 自行 Plan Mode；**简单可 skip**（仍须真机验收）
2  扩展点选型        扩展点选型.md → 文档索引 / doc/event / Query / Hook
3  计划拆解          背景+方案+细节 → 自审通过后切 Agent 开发
3b 工程团队          默认（非 tiny）：一席一智能体；对齐冻结(UC+contracts+deps)→施工→专席复审
                     → UI∥原型过签 → **P6 真机测试闭环** → 文档工程师 → PM 汇审
4  实现              宿主原生编辑 + TDD（红灯可辅助；≠交付）
5  复审              专席合规复审（fail→返工）
6  真机闭环          已冻 UC ×（WB-OP/VIS 和/或正式 e2e）；用户要固化则落模块 e2e
7  收口              文档工程师 + 汇审 + 交付地址 + 真机证据（禁止只报 UT 数）
```


### 0. 会话引导（索引 / 规则 / 技能）

- 工程任务：运行 `php app/code/Weline/Ai/Mcp/scripts/ensure-project-guidance.php`（写出 MCP 生成的冷启动 `.mdc`），再 **必须** `prepare_project`，阅读并遵守 `agent_guidance.hard_constraints`（`hard-constraints.v1`，由 [AI硬规则索引](./AI硬规则索引.md) 编译）。
- **编码仍用宿主原生编辑**；MCP 无写仓工具。MCP 挂不上时**先按 `mcp_call_scope` SELF-INSTALL 给自己宿主装上**（ensure → `host_mcp_install` steps / `known_targets`，启用后新会话验证工具）；只有证明装不上才宿主 Read 权威文档继续，并说明失败原因，不得编造规则。
- `session_startup_notices` 只指路。
- 交付 URL 机器契约：`agent_guidance.feature_delivery_urls`、`closeout_delivery_reminder`。
- 任务细则：按需 `resolve_task_context` → `workflow_contract.v1` surfaces。
- 后续 MCP 工具携带 `readiness_id` + `client_session_id`。禁止借 MCP 状态绕过 `blocked` / `dev` 分支 / 验收。

### 0.5 计划执行护栏（HARD · 用户指定 2026-11-02：逐步细节任务 + 方案背景 + 进度提醒 + 计划外询问）

- **计划 = 方案背景 + 逐步细节任务列表**：`create-plan` 产物头部必须含方案背景（为什么做/现状缺口/选型）；任务必须步骤化分解（`- [ ]` 勾选，TDD 红→绿→重构→验收），每步一个可判结果。
- **系统层提示词时刻带「在开发什么计划 + 进度」**：执行期每一步的工作提示词必须携带计划标识（slug）+ 当前步骤 `x/N` + 剩余未完成项；每完成一步更新进度并写回会话，禁止无计划上下文继续改码。
- **中途遇计划外事情 → 必须询问**：发现计划未覆盖的新需求/文件/架构/越界改动 → 停止，记录现状，先询问用户确认；禁止擅自扩 scope。计划外项归「计划外」待裁决。
- 权威技能：`create-plan`；本约束与 `plan_content_focus_only` / `plan_implementability_checklist` / `plan_complete_self_review_then_implement` 并存。

### 1. 定位与需求确认

- 对照归属模块 `doc/需求.md`（REQ-ID、范围、验收、待确认项）。
- 用户已确认的需求优先于文档推断；临时决定记在会话笔记，**不自动写入** `需求.md`。
- 可用 `resolve_task_context` 取有界证据；禁止凭通用框架经验发明需求或事件名。
- **需求澄清与用例规格（硬门槛，`requirement_clarify_use_case_spec`）**：在架构映射/写码前，必须执行 MCP 指令 [需求澄清与用例规格](../../../../../dev/ai-command/ai/需求澄清与用例规格.md)（或 `get_skill(requirement_clarify_use_case|weline-req-clarify)`）。`work_kind=feature`：落盘归属模块 `doc/开发/spec/{feature-slug}.md`，含澄清记录、用户故事、≥2 条 EARS（WHEN/IF…SHALL）、≥1 用例（主成功路径可映射 `type=e2e` / Browser WB-OP；每条 UC **必须**填写映射 acceptance id），`status` 升至 `ready-for-plan` 后才进入审视与架构。`non_feature` 可 `clarify_status=skipped` + ≥24 字理由。禁止一句话需求直接改 PHP/phtml。
- **用例设计在需求阶段产出（HARD · 用户指定 2026-11-02）**：用例 `UC-*` 必须**在需求澄清阶段完成设计并落盘**（主成功 + 备选/异常），写码/架构落笔前规格已有完整 UC 清单并映射 `covers_use_cases`；禁止「先开发、用例后补」。
- **需求用例闭环验收（硬门槛，`requirement_use_case_closed_loop_acceptance`）**：凡会改变产品行为的用户工程需求（feature / 行为性修 bug / 增强——口径「任何需求都要用例闭环验收」）必须先冻结 `UC-*` 再验收闭环。**闭环一定是实际真机测试闭环**：每条 UC 须由本机 Browser **WB-OP** 和/或正式 Playwright e2e 在真实 Host 上点选/通路验收；禁止仅用 unit/CLI/runtime 探针/curl/CDP evaluate 单独闭环 UC。feature 落归属模块 `doc/开发/spec/{slug}.md`；不能 skip 的行为性 non_feature 亦须最小 UC + `covers_use_cases`。每条 `UC-*`（主成功必计；已写入的备选/异常同样计）必须由计划 `acceptance[].covers_use_cases` 覆盖（非 simple 优先 `type=e2e`；simple + `e2e_skip_rationale` 仍须 `type=browser` WB-OP）。宣称完成 / 汇审前覆盖项须全部 `passed`+真机 evidence。未闭环只能报「代码已改，需求用例闭环验收未完成」——禁止「有任意 e2e/探针 PASS、未真机覆盖 UC」冒充完成。纯文档/门禁/基建 `non_feature` clarify skipped → N/A。
- **需求工程分级（硬门槛，`requirement_engineering_grade_gate`）**：每条用户需求提出后，**先**用专业工程视角判定 `request_grade=engineering|content_ops|chat`（归属、扩展点、爆炸半径、耦合、验收面——禁止只看表面措辞）。`engineering` 必须走架构级参与（mechanism + owning_module + not_to_do），**禁止**当补丁/热修捷径；`content_ops`/`chat` 走既有跳过路径。会改码却误判为非工程 → 必须重判。然后才进入 `work_kind` 与澄清。
- **每条可执行编码/工程用户需求（硬门槛，需求完整工作流（工程行为） + `requirement_engineering_grade_gate` + `requirement_feature_kind_gate` + `requirement_clarify_use_case_spec` + `requirement_implicit_analysis_skill_decision` + `requirement_cross_layer_impact_gate` + `feature_add_requires_current_ui_review` + `feature_ui_keep_simple_top_tabs` + `requirement_framework_scrutiny` + `architecture_first_for_requirements` + `architecture_design_structured` + `framework_decoupled_only`）**：在 `request_grade=engineering` 之后须**立即**先完成上款澄清/用例规格，再分析当前环境**隐形需求**（已有 Taglib/API/Model/Provider 表、映射页、拉取/同步、耦合风险等）写入 `implicit_requirements`，并判定 `work_kind=feature|non_feature`。**若 goal/requirements 命中实体+字段+变更信号**（如「给订单增加类型」）：须填 `plan.impact_surfaces`（`subject` + `layers`：`schema_model`/`service_api`/`admin_ui`/`storefront_ui`/`i18n`/`tests_e2e` 等；`schema_model` 与至少一侧 UI 须 `in_scope`；禁止仅写「无」式隐形需求；`in_scope` 层须在 `dev_tasks` 对齐），优先勾选 `resolve_task_context.framework_candidates.impact_candidates`（`requirement_cross_layer_impact_gate`）。再据分析设 `ui_skill_decision=participate|skip`：**有页面/布局/CSS/主题/.phtml 等视觉信号时 MCP 强制 `participate`（`ui_skill_surface_signal_gate`），禁止错误 skip**；勿把纯后端误判为必须原型。`participate` 时须让 `prototype`+`frontend-design`+`weline-theme-development` 参与并规划 `type=shentu`；`skip` 仅无视觉信号且须写 `ui_skill_rationale`（≥24 字，如纯标签/API/Provider 接线）。**若功能落在既有 Web UI 表面加功能**：设计前必须先打开/截取**当前页**并按 [审图](../../../../../dev/ai-command/theme/审图.md) 审现图再定位置；若现页已乱，须连同现页一并重设计（`feature_add_requires_current_ui_review`），禁止在混乱信息架构上硬塞控件。**功能页一页宜简 / 顶部 Tab**：所有页面分组默认**顶部 Tab**（一屏一个主职责）；进度与配置、列表与字典/设置、表单与列表等不得堆同一长页。原型默认出顶部 Tab IA；仍需同页出现的次要块用**点击展开卡片**（默认收起）。不符合的密页须同需求改成 Tab（`feature_ui_keep_simple_top_tabs`）。再理解意图/范围/非目标/成功标准，并按**框架信息**与 `resolve_task_context.framework_candidates` **审视**合理性：若字面需求不合理（耦合写法、有 Taglib 仍手写控件、发明事件、错误分层、过度设计等），**禁止原样照做**，须给出更合理做法并写入 `plan.requirement_scrutiny`，同时将 `plan.requirements` 改为纠偏后方案（合理则写「合理」/「无调整」）；**即使合理也须填 `plan.scrutiny_basis`**（`checklist`≥2 + `doc_paths`≥1）。再 工程计划记录 建立从**需求分析到验收**的完整会话工作流（`plan.requirements` ≥1 + **`plan.requirement_scrutiny` 必填** + **`plan.scrutiny_basis` 必填** + **`plan.architecture_design` 必填**（`mechanism`/`owning_module`/`reuse`/`invent`/`not_to_do`/`req_map`，优先从 `framework_candidates` 选型）+ **`plan.architecture` 必填**（可由 design 派生；≥40 字；`trivial` 亦必填）+ **`plan.coupling_findings` 必填**（无耦合写「无」/「无耦合」）+ `acceptance` ≥1 + 任务拆解）；**禁止**耦合写法与从需求直接跳到补丁。过程中发现耦合须更新 `coupling_findings`，并向用户汇报时包含「**耦合提示**」小节；有纠偏须包含「**需求纠偏**」小节。**不得**等到写码或 须先完成需求分析与架构映射 才补计划。需求不明时先澄清，禁止边写边猜。非编码任务不进入本阶段。

### 2. 扩展点选型（写代码前硬关）

在改任何业务代码前，必须完成机制选型并记录证据路径：

| 意图 | 优先机制 | 索引入口 |
|------|----------|----------|
| 通知 / 副作用 | Event / Observer | `Framework/doc/event/README.md` |
| 读数据 | Interface / QueryProvider / `w_query()` | 模块 doc / BinQuery 文档 |
| 写 / 命令 | 归属 Interface / Hook / Queue | 模块 doc |
| UI 控件 | Taglib / Hook | 模块 Taglib 文档 |
| 跨模块直调对方 Service/Model | **禁止** | — |

无现成扩展点时：在 TaskContract 中声明「将新建」并补文档，**禁止静默发明事件名**。

Hook 专项：[Hook创建规范.md](../../Hook/doc/Hook创建规范.md)。Event 专项：[事件命名与注册规范.md](../../Framework/doc/3-开发/事件命名与注册规范.md)。Taglib 控件：[场景映射表.md](../../Taglib/doc/场景映射表.md)。

详见 [扩展点选型](../../Framework/doc/3-开发/扩展点选型.md)（路径：`app/code/Weline/Framework/doc/3-开发/扩展点选型.md`）。

### 3. 计划拆解

- **宿主计划模式（硬门槛，`host_plan_mode_for_planning`）**：进入本阶段（澄清规格 `ready-for-plan` 之后、扩展点选型/架构映射/分章计划期间）**默认必须启用宿主 Plan Mode**。Cursor：**Agent 自行** `SwitchMode` → `target_mode_id=plan`（禁止请用户去点计划模式），在 Plan Mode 内完成 `architecture_design`、扩展点、章节/`dev_tasks`、`acceptance`；**禁止**在仍处于计划阶段时改业务 PHP/phtml/CSS。
- **计划正文聚焦（硬门槛，`plan_content_focus_only`）**：计划正文（Plan Mode / 仓库根 `dev/session/{slug}.md` 会话计划笔记；**禁止**模块 `doc/开发/plan.md`）**只写三块**——**(1) 背景**（本题为何、现状缺口）；**(2) 方案**（要做什么、选定做法，mechanism/owning_module/reuse/not_to_do 用短子弹）；**(3) 细节**（怎么做：步骤、章节/`dev_tasks`、路径、验收怎么验）。**禁止**把主题带偏：流程目录散文、无关模块巡礼、愿景/价值主张、整套 MCP 工作流复述、旁支功能推销、不影响构建的装饰性总览。必填结构化字段仍要有，但压成上述三节下的短子弹，不要另开无关章节。
- **计划可实施清单（硬门槛，`plan_implementability_checklist`）**：在三壳内，细节须含可行性/`nfr`/`lld`/`env_ci`/里程碑/发布回滚等短子弹（simple 可 `implementability_simple_skip`≥24）；自审缺项 → 不通过、禁止开工；**禁止**另开企业七阶段成章；**禁止**把缺清单绑死 align-freeze；聊天仍简述。映射：[规则/计划可实施清单.md](./规则/计划可实施清单.md) / [规则/10 §3.2e](./规则/10-工程流程与验收.md)。
- **审查计划须证据（硬门槛，`plan_review_requires_code_evidence`）**：三视角之工程化——审查/批准/驳回/汇审计划时，必须先读计划正文再探测当前磁盘代码（Read/Grep），先写证据再给结论；**「是否通过」放在全文最后**；禁止空想或开篇先下判。证据不足只写「未探测，暂不结论」。
- **任何方案须架构式审查（硬门槛，`scheme_requires_architecture_review`）**：三视角之架构——正式计划与 simple 跳过时的实现方案，在批准/写码前都必须核对 `mechanism` + `owning_module` + `not_to_do`≥1，并判定架构级 vs 补丁级——**禁止**开工「想怎么写就怎么写」式补丁方案；正式计划与代码证据、影响面三联；simple 仍须紧凑 `architecture_review` + 置尾结论。
- **面向用户结论置尾（硬门槛，`user_facing_verdict_last`）**：凡需明确结论的用户问法（是不是/能不能/好了吗/是否通过/选哪项等），依据与过程在前，**对应形式的最终结论放在回复末尾**；禁止中段先答再大段解释。计划审查「是否通过置尾」是本条特化。
- **面向用户简述汇报（硬门槛，`user_facing_brief_plain_report`）**：聊天固定模板 `问题：`→`改动/已做：`→（可选 `需你确认：`）→`结论：`，≤5 行、可裁决用词；「简述」触发；**「减速」≠「简述」**；证据自存；口糊意图自行补全清晰/短格式。
- **很小需求可跳过计划**：同时满足时可记 `plan_complexity=simple` + `plan_skip_rationale`≥24 字并跳过 Plan Mode——单模块、无新建扩展点发明、无多章计划、约 ≤2 小时/单表面、前后端架构无歧义。**跳过计划 ≠ 跳过验收**（`requirement_acceptance_always`），也 **≠ 跳过团队**：`plan_complexity=simple` 只表示可跳过正式计划，不再自动等于监工。**仅 `work_scale=tiny` 才走 `监工:`**（单个归属模块、单个清晰表面、无新扩展点发明、无多章计划、无前后端跨层架构歧义、约 ≤30 分钟可完成）；其余一律 team。
- **前后端范围（硬，`requirement_fe_be_scope_analysis`）**：每条需求须分析并记录 `fe_be_scope=frontend|backend|both|na` 及各侧要点；禁止只做一侧却漏该做的另一侧。
- **验收不可省（硬，`requirement_acceptance_always`）**：宣称完成前必须有真实验收证据。**先测后报**：禁止在验收未跑通前向用户写「已完成 / 已修好 / 可验收 / PASS」；未测只能「代码已改，验收未完成」。触及 Web/UI 时，即使不做 Playwright e2e（仅 simple 豁免），也必须本机 **真机 Web 测试（WB-OP）**：导航 → `browser_click`/`browser_fill` → **`browser_take_screenshot` + 宿主 Read 截图审图**（裁切/溢出/密度；`acceptance_phase_requires_shentu`）；curl / CDP `Runtime.evaluate` / 尺寸 metrics / 截图未 Read / DOM 抽取不能替代；可见裁切须同回合修；禁止甩用户测。feature 另须满足上款 **UC 闭环**（`requirement_use_case_closed_loop_acceptance`）。
- **计划 acceptance 映射 UC**：每条覆盖用例的验收项写 `covers_use_cases: [UC-1, …]`，与规格「映射 acceptance」id 对齐；收口对照规格全部 `UC-*`。
- **布局/人性化/吐槽/审图**：命中时 `ui_skill_decision=participate`，**原型 + frontend-design + design_taste（taste）必须参与并调整**（禁止只点评）。
- 会话级计划落盘：仓库根 **`dev/session/{slug}.md`**（阶段、范围、完成标准、可勾选任务；模板 [requirement-session.md](../../../../../dev/ai-command/ai/templates/requirement-session.md)）。**禁止**再写模块 `doc/开发/plan.md` / `task.md`（`module_doc_forbids_ephemeral_work_artifacts`）。
- **工程计划（行为要求）**：用户每提出可执行需求即须记录工程计划（**`requirements`≥1**、`goal`、`extension_point`、**`requirement_scrutiny` 必填**（`requirement_framework_scrutiny`：合理写「合理」/「无调整」；不合理须写问题+更合理做法并改写 requirements）、**`scrutiny_basis` 必填**（checklist≥2 + doc_paths≥1；仅写「合理」不够）、**`architecture_design` 必填**（`architecture_design_structured`：mechanism/owning_module/reuse/invent/not_to_do/req_map；优先 `resolve_task_context.framework_candidates`）、**`architecture` 必填**（`architecture_first_for_requirements` + `framework_decoupled_only`：按框架/扩展点选型映射为解耦方案；≥40 字；可由 design 派生；含 `trivial`）、**`coupling_findings` 必填**（≥1；无则「无」/「无耦合」）、`dev_tasks`、≥1 条 `acceptance` 且**至少 1 条 `type=unit`**；可选 `scope_paths` / `forbidden` / `risk` / `workflow_phase`）。缺少有效审视/架构字段时须先完成需求分析与架构映射再动手（硬约束 `requirement_framework_scrutiny` / `architecture_first_for_requirements` / `architecture_design_structured` / `framework_decoupled_only`），工作流：需求分析→框架审视纠偏→框架解耦架构→…→TDD 红绿→实际跑测→审查→收口。实现须 **TDD**：先失败测试再最小实现至绿，再亲自执行测试命令；`unit` 的 `passed` evidence 须像真实跑测输出（含 phpunit/PASS 等），否则不可宣称完成。收口汇报须含「**需求纠偏**」（无调整/合理或逐条列出）与「**耦合提示**」（无耦合或逐条列出）。`risk=trivial` 仍须计划与上述必填字段与 unit，且 `scope_paths` ≤3。计划写在 **`dev/session/{slug}.md`**；编码用宿主原生编辑。
- **计划合规自检（工程行为）**：工程计划记录 / 收口自检 须从以下维度判定计划是否合规——**(1) 架构层映射**、**(2) 解耦**、**(3) 电商合规**（触及站店渠/商品/结账/支付等时须写合规要点，并由 **电商顾问** 参与讨论与政策检索；非电商可 N/A）、**(4) 原型设计**（`ui_skill_decision`；participate→prototype+frontend-design+weline-theme-development+shentu；视觉信号强制 participate）、**(5) e2e 用例完整性**（feature→**每章独立完整功能通路 `type=e2e`** + **计划级 `e2e-plan-suite` 组套件**；Agent 自动跑测自行闭环，禁止甩人；收口前须组测整条功能链路 PASS）、**(6) 计划体量是否过大**（单次宜 2–4 小时；过大须拆章节/child）、**(7) 逻辑是否严谨闭环**。原则上 `dev_tasks` **须有章节细节**（id/title 含 `chN`/`章节`/`chapter`）；**每一章必须硬绑定 `acceptance_ids`** 到具体 acceptance（feature 章须含**互不共用**的通路 `type=e2e`；组套件单独一条）；多需求章节计划须 `covers_requirements` 覆盖全部 requirements；**仅当绑定验收全部 `passed`+evidence 后**才允许该章 `done` 并开下一章（至多一个 `in_progress`）；**全部章完成后统一跑计划组套件 e2e 才可 closeout**。收口自检 返回 `compliance_dimensions` + gaps。
- 写码：宿主原生编辑；动手前明确 goal、requirements、known_paths、known_symbols。
- 原子任务：单次变更宜 2–4 小时可验收；过大则拆 child_requests。

### 3b. 工程团队（默认 team，仅很小需求监工）

- **硬门槛（`engineering_team_for_new_requirements`）**：父会话自己选模式，不必等用户开口，**默认 team**。仅 `work_scale=tiny`（很小需求，六条件见 §3「很小需求可跳过计划」）走监工，每句 `监工:`。其余全部进入 team；**父会话仅 `Team:项目经理:`**；其余席位必须是**真实子智能体**（`one_seat_one_agent`），禁止父会话换前缀扮演。**席位按涉及职位配置**：默认最小编制 = 项目经理（父会话）+ 需求分析/领域探查 + 架构师 + 实现席（后端/前端等）+ 测试；涉 UI 加原型+UI+前端+主题开发工程师；涉 REST/Query 加 API；涉支付加支付开发工程师；涉 Visitor/像素加数据分析；涉热路径/缓存加性能检查工程师；涉耐久文档加文档工程师。席间经 `channel/{thread}.md` + resume **互聊**（`peer_talk_via_channel`）；项目经理 = **SESSION 记账 + 计划生命周期主人 + 交换机**（DoD 检查，不替代专席技术复审）。转述子智能体结论时才出现 `Team:架构师:` 等前缀。`plan_complexity=simple` 只表示可跳过正式计划，跳过计划 ≠ 跳过团队、≠ 跳过验收。细则 [工程团队](../../../../../dev/ai-command/ai/工程团队.md)。
- **需求会话总控（`requirement_session_dashboard`）**：立项即建仓库根 `dev/session/{slug}.md`（与归属模块 `doc/开发/spec/{slug}.md` 同 slug；模板 [requirement-session.md](../../../../../dev/ai-command/ai/templates/requirement-session.md)）。集中阶段、计划项进度、未完成清单、审查索引、交付通知日志；仅 PM/监工维护。**禁止**写入模块 `doc/`（`module_doc_forbids_ephemeral_work_artifacts`）。无 SESSION 不得施工；未完成清单非「无」不得宣称完成。
- **项目经理计划生命周期（`pm_plan_lifecycle`）**：审缺口→派人→监控→席位交付必 `notify_pm`→PM DoD 检查并更新 SESSION→按 deps 唤醒（已满足 deps 可并行）→等测试通知→PM 复检→关计划项；发现须开子 `plan_id` 跟到测试+复检闭环；返工记 SESSION 再拉人循环；全部 closed + 汇审通过才汇报。
- **席位专项技能镜（`seat_skill_mirrors`）**：每席子智能体提示 = 通用骨架 + 该席增量；开工前必须 `get_skill` / Read 本席 MCP 技能与权威文档（如前端→`frontend_development`+Taglib/Theme；事件→`event_extension`；**数据分析→`visitor_data_analytics`+技能引用`frontend_development`+`taglib_ui_control`+像素指南（整模块 Visitor 含本模块 event.xml/像素桥接；≠通用事件席·禁产品混岗；GTM/GA4 互斥+去重+字典/链）**；**API→`api_sdk_development`+API接口开发规范+BinQuery Provider开发指南**；**支付→`payment_development`+payment-shell+provider-development（改完必拉测试席真浏览器过触及支付全流程）**；**性能检查→`performance_check`+统一缓存范围与性能优化（设计检查+开发后复审；框架约束内）**；**电商顾问→`ecommerce_advisor`+电商顾问.md（禁写码；联网政策；合并原合规）**；后端→模块开发指南+升版门禁）。禁止只发通用骨架。MCP：`engineering_team_bundle.seat_skill_mirrors`。框架专席含 **API**（只做 REST **或** BinQuery/QueryProvider；归属模块落盘；站内业务走 BinQuery，对外走 REST；见 `api_rest_in_owning_module`）、**支付开发工程师**（万能支付壳/对接/退款/Webhook；见 `payment_engineer_for_payment_work`；**`payment_browser_e2e_closed_loop`：改完拉 `Team:测试:` 真 Browser 过方法全流程才过手**；指令 [支付开发.md](../../../../../dev/ai-command/ai/支付开发.md)）、**数据分析**（`Weline_Visitor` 整模块/像素/报表；见 `analytics_engineer_for_visitor_work`；须前端技能引用）、**性能检查工程师**（热路径/缓存设计检查与开发后复审；见 `performance_engineer_for_design_and_review`；指令 [性能检查.md](../../../../../dev/ai-command/ai/性能检查.md)）与 **电商顾问**（见 `ecommerce_advisor_for_commerce`；指令 [电商顾问.md](../../../../../dev/ai-command/ai/电商顾问.md)）。
- **框架优先**：需求 / 设计 / 施工 / 复审先映射框架机制与组件，再谈业务补丁。
- **全专席双轨**：凡触发专席（扩展点 / 事件 / 数据分析 / Taglib / UI / i18n…）= 施工轨 + 合规复审轨；复审 fail → 返工，禁止带病进验收。
- **流水线流动（`team_flow_on_contracts`）**：立项会后开 **对齐冻结会**（测试主持）——先钉可执行 UC + `contracts.md` + `deps.md`，再技术方案定稿与施工。施工按依赖**唤醒并发**；验收只执行已冻用例。禁止「开发完才补主路径用例」或全员空等终点。
- **组件协商（UI in_scope）**：优先复用 `w-*` / Taglib / Widget；不足须 **原型 ∥ UI**（±主题）**真实子智能体通道互聊**写入 `component-negotiate.md` 后再扩展。
- **验收实质签收 + 先审后测（UI in_scope · `ui_prototype_gate_before_test`）**：**UI** 写 `acceptance-ui.md`、**原型** 写 `acceptance-prototype.md` 亲自对照活页审查开发成果（有否决权）；fail → 项目经理 resume 开发子智能体再审；**两席都 pass 后**测试席才执行验收 e2e/WB；测试 pass → **文档工程师** `documentation_review_pass`（实现变→耐久文档描述同变；`meetings/文档-review.md`）→ 项目经理汇审 → 才可向用户汇报。e2e 全绿不能代替 UI/原型/文档门禁或项目经理汇审。硬规则 `documentation_engineer_for_docs_work`；指令 [文档工程师](../../../../../dev/ai-command/ai/文档工程师.md)。
- **免除**：内容运营（产品优化 / 详情优化 / 翻译优化 / 主图优化 / 新建文章 / 规格修复）两种前缀都不用。
- **本机测试账号（`local_dev_test_accounts_self_serve`）**：开发环境后台默认 **admin / admin**；前台自建测试顾客。禁止向用户索要账号密码或「请你登录验证」。
- **并发**：仅 team 模式，且文件或扩展点不重叠、**contracts + UC 已冻结**、本席依赖已满足，才多个子智能体。
- **上报与停工**：跨轨或硬规则问题必须上报并开会（通道互聊）。无人能拍板或重大架构矛盾 → 停工汇报，确认前禁止改 PHP / 模板 / CSS。停工句也要带 `Team:项目经理:`。
- **发现问题拉起项目经理（`findings_wake_pm`）**：专席一找出问题立刻 escalate + `@项目经理：请立刻组队解决`；项目经理同回合组队解决并落 SESSION 计划项；**不用** Issue 任务列表。
- **纪要**：仅 team 模式写入 `dev/team/{slug}/`（含 `roster.md` / `channel/` / `surfaces.md` / `components.md` / `contracts.md` / `deps.md` / `{席位}-review.md`）。**禁止**写入模块 `doc/开发/team/`。子智能体回报完成不是交付；进度以 SESSION 为准。

### 4. 实现

- 先有需求拆解与架构映射，再宿主原生编辑。
- 只改任务授权范围；保留用户无关工作区改动。
- **根因修复（`no_error_masking_or_patch_workaround`）**：错误必须真实暴露并保留原因链；禁止吞异常、静默降级、删/弱化断言、单站 `if`/白名单/绕扩展点等补丁式修复（细则 [规则/10 §5.1](./规则/10-工程流程与验收.md)）。

### 5. 复审（始终三维 + 每触发专席合规复审）

- 架构：模块边界、扩展点是否正确。
- 缺陷：边界条件、错误路径。
- 安全：凭据、ACL、输入校验、跨站边界。
- **专席合规复审**：事件 / 扩展点 / Taglib / Hook / Provider / UI / i18n / ACL / Setup / 电商顾问 / API 等凡 roster 触发，必须各自 pass；产物 `meetings/{席位}-review.md`（可合并为分节）。任一 fail → 点名返工，不得进入验收。
- **UI 复审**（UI in_scope）：功能在页面上完整可用 + 审美过审图 / 原型标准。
- **i18n 复审**（文案 in_scope）：`@lang` / `__()` / Taglib 用法、源串简中、CSV、`i18n:collect`。
- **废弃清理复审（硬门槛，`no_legacy_code_accumulation_on_change`）**：逐项核对本次替换是否**只加不删**——被取代的旧实现/死代码/不可达分支/新旧**双路径**/废弃类·方法·函数·常量·配置键·DI 注册项/孤儿模板·partial·部件 JSON·Hook·Event·路由·迁移·库列/注释掉的代码/未用 `use`·变量·CSS·JS 声明·i18n 词条/重复平行实现，必须**同一变更集内删除**且**全仓 grep 零引用**（文档/i18n/注册表同回合对齐）；跨模块改契约须迁移孤儿消费方；确实必须保留的旧路径带 `@deprecated` + 原因 + 删除计划并登记。任一未清理且无登记 → 不得进入验收。
- **根因与错误暴露复审（硬门槛，`no_error_masking_or_patch_workaround`）**：核对 diff 无空/静默 `catch`、`catch`→默认值当成功、`@` 抑制、静默降级/假数据/隐藏开关、删·弱化·跳过断言与测试、`--no-verify`；无单站 `if`/白名单绕校验/绕 Provider·Taglib·Event·Service/改 `generated`·`vendor`/复制逻辑的补丁式修复；错误路径有测试或真实运行证据。任一命中 → 不得进入验收。细则见 [规则/10 §5.1](./规则/10-工程流程与验收.md)。
### 6. 分层测试与验收

**自行验证（硬门槛，`agent_self_verify_before_done` + `acceptance_phase_requires_shentu`）**：动手前完成需求拆解与架构映射；实现按 **TDD**（红→绿→重构）；结束后 Agent **必须亲自执行**测试命令并按验收层级验证，再标 acceptance / 向用户宣称完成。禁止「只改代码就收口」。`unit` 的 `passed` evidence 须含可识别的真实跑测输出；否则不可宣称完成。未完成只能报告「代码已改，TDD/测试未跑通」。

| 变更表面 | 最低证据 |
|----------|----------|
| 纯函数 / Service 局部 | 聚焦单测 |
| 命令 / API / 持久化 | 真实命令或 API 结果 + 必要单测 |
| Model / Controller / 注册表 | bump `etc/module.php` version + `setup:upgrade` 或 `--route` 成功（见 [模块版本与升级门禁](../../Framework/doc/3-开发/模块版本与升级门禁.md)） |
| i18n CSV / 新增可翻译文案 | **源串默认简体中文**（禁止模板英文源串）+ `zh_Hans_CN.csv` + `en_US.csv` 对齐；**官方框架模块 Git 瘦身仅中英 CSV**（非框架模块可自备其它 locale CSV）；**用户提到翻译时还须覆盖默认网站已选全部语言（官方模块非中英语种进系统词典）** + 中英改动后 `php bin/w i18n:collect`（见 [模块翻译CSV规范](../../I18n/doc/模块翻译CSV规范.md)；MCP `module_i18n_chinese_source_default` / `user_mentions_translation_all_default_website_locales`） |
| 页面 / 交互 / SSE | 真实 WLS + **当前宿主可用的真实 Browser** 操作员路径（**WB-OP**）；**须截图 + 对照模块 `doc/原型设计.md` 视觉清单（WB-VIS）**；多断点 375 / ≈768 / ≥1024 |
| 文档 / 规则 | Diff、链接、渲染检查；**与实现对照无漂移** |

**分章计划**：原则上每章硬绑定 `acceptance_ids` 对应**一个可完整验收的功能通路闭环**（feature 为独立 e2e，覆盖该章前后端/整体逻辑；Agent 自动跑 Playwright 自行闭环）；绑定验收全部 passed+evidence 且 **UT → RT → WB → DL** 四段全 pass 才开下一章（计划合规自检（工程行为） + `chapter_ut_rt_wb_dl` + `plan_full_pathway_e2e_suite`）；须先 进度自检 标进度再开下一章。含 Web 的章：**WB = WB-OP + WB-VIS**；截图存 `doc/evidence/ch{N}/`；禁止 curl/单测/纯文字替代 Browser 视觉证据。**真实业务通路（硬，`acceptance_real_business_pathway`）**：收口 e2e/WB 必须跑冻结主路径并留下可回查业务证据（如真实 `order_uuid`）；**禁止**仅用空 query 取消页 CTA 文案、账户页不 fatal、模板字符串 UT 冒充功能完成。**需求用例闭环（硬，`requirement_use_case_closed_loop_acceptance`）**：规格全部 `UC-*` 须有 `covers_use_cases` 覆盖且 covering acceptance passed；未闭环只能报「代码已改，需求用例闭环验收未完成」。**测试必须真（硬，`tester_tests_must_be_real`）**：禁止「自造假数据/假响应→再断言假数据→宣称 pass」；证据须经真实业务栈产生且可独立回查，不得只存在于测试进程内存。**Playwright 仅正式 runner（硬，`e2e_playwright_formal_runner_only`）**：`php bin/w e2e:run` 或 `npx playwright test`（仓库 `tests/e2e` 配置）；禁止 `node -e` / 临时 `chromium.launch` 探活（易残留无头浏览器）。**全部章节完成后**：必须再跑计划级 `e2e-plan-suite` 统一组测整条功能链路；组套件未 PASS 禁止宣称计划完成。禁止只完成一部分不测就汇报，禁止请用户手动测用例闭环。

未完成对应层级时，只能报告「代码已改，测试未完成」「WebUI 验收未完成」或「真实通路验收未完成」。

**【硬门槛 · 改动前先本地验证 + 上线后线上复验】**（`local_verify_before_change_and_after_deploy`；**仅代码/功能逻辑改动**，内容运营按各自门禁不适用）：

1. **动手前判定**：本改动是否触及**逻辑**（分支/边界/错误路径/并发/持久化/注册表/接口契约）。触及时按 2→3→4 顺序执行，禁止跳步；纯样式微调/文案/纯文档不触发本门槛（其证据仍按上表）。
2. **本地验证前置**：改动落地后立即在本机对改动逻辑跑真实验证（§6.1 最低证据表：单测真跑 PASS / 真实命令或 API 结果 / 含页面走 WB-OP+WB-VIS），留非空 evidence。**本地未 PASS**：禁止 commit / push 用于发布、禁止部署、禁止向用户宣称完成、禁止把验证推给「上线后再看」/CI/用户。未开始验证只能报「修改已完成，验证未开始」+ 待验证清单。
3. **上线 = 生产操作，须用户明确授权**：仅当用户**明示**线上/生产/预发（线上 / 生产 / ssh weline / aiweline.com / 预发）才执行；且必须先满足第 2 步并确认本机优先、不重置数据库、有回滚路径（`runtime_status_query_local_first`）。**本地未 PASS 不得上线。**
4. **上线后线上复验（deployed ≠ verified）**：发布后在**生产环境**对**同一逻辑通路**再跑一次验证，留可独立回查证据（真实 `order_uuid`/`transaction_no`/生产命令结果；含 UI 再走线上 WB-OP）。**部署退出码=0 不是验证**；不得用「本地已验证过」替代线上复验。复验未完成 / 无权限时只能报「**已上线，线上复验未完成**」+ 阻塞原因。

**验收阶段审图（硬门槛，`acceptance_phase_requires_shentu`）**：**凡 Web/UI/.phtml/CSS/页面改动**（或 `ui_skill_decision=participate`），verify 阶段必须：真机交互后 `browser_take_screenshot` → **宿主 Read 截图** → 执行 [审图](../../../../../dev/ai-command/theme/审图.md)（线稿→原型→UI→主题）；可见裁切/溢出/一字竖排/密度挤压 fail-closed 同回合修。`acceptance` 须含 `type=shentu`（或 WB-VIS 证据含审图/线稿/checklist）；**截图未 Read / 仅 CDP 尺寸** = 弱证据 → `不可宣称完成`。非功能且无 UI 可省略或 `na` 并写明原因。

**结束汇审（硬门槛，`closeout_requires_huishen`）**：宣称完成前必须写 `huishen_notes`（含「汇审」），对照需求/架构/验收/(功能时)原型·UI·审图结论；用户汇报须含「**汇审**」小节。缺汇审则 `收口自检.不可宣称完成`。

**收口高压线（凡含页面/UI）**：

1. AI **必须**用**当前宿主可用的真实 Browser**做**真机 Web 测试**（WB-OP：工具通道真点选 + 截图/快照 Read）；单测 / curl / **仅** `Runtime.evaluate` **不能**替代。
2. **每次打开/导航验收页前必须禁用 HTTP 缓存**（硬，`browser_cache_disabled_on_open`）：Cursor 先 `Network.setCacheDisabled` 再 `browser_navigate`；验收 URL **必须**带安装级 `w_fpc_pierce=`（`FpcPierceStamp::buildQuerySuffix()`）；本回合改过静态资源时还须带 `_wb_nc=` 并抽检正文；**禁止** `browser_cdp` `Page.reload`（会重载整个工作台并杀死全部智能体）；**禁止**仅用 `Runtime.evaluate` 冒充操作员点击；`setCacheDisabled` 被拒则 pierce+`_wb_nc=` 再 navigate 并注明降级。
3. 面向用户的完成/阶段性汇报**末尾必须**有「交付地址」小节（探活过的 http(s) Markdown 链接）；禁止省略。
4. 细则见 [WebUI浏览器验收与交付地址门禁.md](../../Framework/doc/3-开发/WebUI浏览器验收与交付地址门禁.md)。

### 前端开发规范（MCP 写死表面 `frontend_development`）

编辑 `*.phtml`、Theme 部件、布局、partial 时，可选 `resolve_task_context` 的 `workflow_contract.v1` 会附带 **`frontend_development`（前端开发规范）**表面。这是一套 Theme/前端规范，**不是**名为 `weline-code` 的独立技能；section 身份属性只是其中一条硬约束。

**【高压线 · 开发语言默认中文 + 中英 CSV】** 前端开发语言默认**简体中文**：模板 / 菜单 / ACL / `__()` / `@lang` / `<lang>` 用户可见源串必须写中文，禁止英文当默认源串。多语言靠模块 **`i18n/zh_Hans_CN.csv` + `en_US.csv`** 翻译（**不是 CSS**）；官方框架模块为 **Git 瘦身**仅维护这两份（非框架/第三方模块可自备其它 locale CSV）；zh 第二列中文身份、en 第二列真实英文；改文案同回合写齐并 `php bin/w i18n:collect`，抽检当前 locale。未完成双语不得宣称 UI 交付。MCP：`module_i18n_chinese_source_default` / `frontend_ui_requires_zh_en_csv`；权威：`模块翻译CSV规范.md`、Theme 总指南 §4.1。工程团队前端席必须挂 `template_i18n` + `module_i18n_csv`。

**【高压线 · 自研主题 UI】** 所有前台/后台可视化界面**必须**使用 Weline 自研主题体系（**Weline UI 2.0**）：组件类名（`w-field` / `w-input` / `w-button` / `w-select` 等）+ 主题 CSS 变量 Token（`--color-*` / `--weline-theme-*` / spacing·radius·shadow）。**禁止** Bootstrap / Element / Ant Design 等第三方 UI；**禁止**硬编码 `#hex` / `rgb()` / 随意 `px` 间距；地址/地区级联**必须**用 `<w:theme:address>`，禁止手写国家/省/市 input。权威：`Theme开发总指南.md`、`theme-css-variables-only.md`、`Taglib/场景映射表.md`。本条由 MCP `hard-constraints.v1`（`weline_ui_theme_first`）与 `frontend_development` surface 强制下发，不在宿主引导中复述。

**【高压线 · 基础组件只用主题规范变量】** 开发/改主题时，基础组件（`w-button` / `w-input` / `w-select` / `w-textarea` / `w-field` / `w-badge` / `w-alert` / `w-text` / `w-menu` / `w-dialog` / `w-toast` / `w-table` 及 `foundation.css` 同级）**必须**只消费 `--weline-theme-*` / `--color-*` / `--backend-color-*`（及 spacing·radius·shadow）。**禁止**为基础组件私写 hex/rgb 或平行色变量。品牌主题只改 `colors/_*.css` 色盘叶子；默认语义合同继承自 `variables/_colors.css` + `colors/_default.css`。MCP 规则 id：`theme_base_components_token_only`。权威：`theme-semantic-color-matrix.md`。

**【高压线 · 引用 Token 必须有主题盘叶子】** 组件只能消费主题变量，**不能**私造色；但每个被引用的色/字重/描边等**必须**在主题 `variables`/`colors`（含暗色）可解析。`data-tone`/属性有了颜色不生效 = 空壳 FAIL——修法补主题全局叶子，禁止组件 `#hex`。审图按钮色/粗细未按主题生效同判。MCP：`theme_referenced_tokens_must_resolve`。权威：`theme-css-variables-only.md`「禁止空壳」。

**【高压线 · inverse 下 raised 纸面墨钉字面】** 暗顶栏 / `[data-surface=inverse]` 下的浅色 raised 面板须先钉 foundation `#0f1111`/`#565959` 再消费 Token；**禁止** Token 化时把纸面种子改成 `var(--color-text-primary)`（白底浅字）。MCP 规则 id：`theme_inverse_raised_paper_ink_pin`。权威：`theme-css-variables-only.md`「WO-UI-CONTRAST-INVERSE 纸面钉」；`规则/20` §2b。

**【高压线 · 前端必须守变量+表面角色双层】** Token 化/去硬编码前必须挂主题技能、字面量分类（普通→Token；纸面钉/断点→保留）、禁盲 `#hex`→`--color-text-primary`、契约+Browser+bake。MCP 规则 id：`theme_frontend_must_obey_tokens_and_surface_roles`。权威：`规则/20` §2c；`theme-css-variables-only.md` §8b。

**【高压线 · CSS/主题/Token 化必须四技能齐读】** 凡任务/需求提到 **CSS** / **主题/theme** / **Token 化** / **去硬编码**，写样式前**必须**先加载：（1）`frontend-design`；（2）`prototype`；（3）`design_taste`（别名 `taste`，MCP `get_skill`）；（4）`weline-theme-development`（MCP `get_skill`），再跑双层清单。MCP 规则 id：`css_or_theme_requires_ui_prototype_theme_skills`。

**【高压线 · UI 技能必须叠加主题技能】** 凡启用宿主 `frontend-design` / 通用 UI / 审美类技能写本仓前台或后台界面，**必须同时**用 MCP `get_skill(weline-theme-development)`（或 surface `frontend_development`）加载主题技能，并服从主题 Token 文档。主题 CSS Token 与 Weline UI 2.0 **优先于**通用 UI 技能的自造色板；**禁止**按 UI 技能另发明 hex/rgb、px 间距阶梯、圆角阴影套件或平行 design token。UI 技能仅可指导构图、层次与文案。宿主 `SKILL.md` 仅为可选薄壳。MCP 规则 id：`ui_skill_requires_theme_skill` / `mcp_skills_fetch_from_mcp`。

权威总览：`app/code/Weline/Theme/doc/开发/Theme开发总指南.md`。机器可读摘要见 `workflow_contract.v1.frontend_development`（`template_surface_rules` 仅为兼容别名）。

强制要点：

0. **开发语言默认中文 + 中英 CSV（高压线）**：源串简中；双语靠 `zh_Hans_CN.csv`/`en_US.csv`（不是 CSS）；改后 `i18n:collect`；见 §「高压线 · 开发语言默认中文」。
0b. **自研主题 UI 优先（高压线）**：Weline UI 2.0 组件 + 主题 CSS 变量；禁止第三方 UI / 硬编码视觉字面量 / 手写地址级联。提到 CSS/主题时必须齐读 `frontend-design` + `prototype` + `design_taste`（`taste`）+ MCP `get_skill(weline-theme-development)`，不得自造色距。审美判据见 `app/code/Weline/Theme/doc/设计品味.md`（6 问自检）。
1. 先判定改动层：layout / partial / component / widget；禁止直接改 `generated/`、`view/tpl`。
2. **禁止**在 `w:*` / Taglib **标签属性**里写 `<?=`、`<?php`；动态文案用 `@lang`、Hook，或在 PHP 块赋值后再写到 **HTML 元素**属性（须 `htmlspecialchars`）。
3. **禁止**在会经 `data-wslot` 注入的 **部件模板**里写含 `<?=` 的内联 `<script>`；脚本放 `view/statics/js/widgets/{code}.js`，模板用 `@static(...)` + `defer` + `data-no-extract="true"`。
4. **禁止**在 Taglib `callback()` / `runtime_callback()` 返回的 HTML 里写裸 `@static(...)`（不会二次编译，浏览器会 404 `.../@static(Module::css/foo.css)`）；须用 `Template::fetchTagSource(DataInterface::dir_type_STATICS, ...)`，见 [如何自定义Tag.md](../../Taglib/doc/如何自定义Tag.md) §静态资源。
5. **禁止**在布局 slot 的 `<else/>` 写业务/demo 占位 UI；空 slot + 部件 `default_injections` 负责开箱内容。
6. **硬规则（部件放置 / `theme_layout_widget_owner`）**：（1）**同模块**：仅本模块 `layouts/`/`partials` 可用 `<w:widget>` / `fetch(.../widgets/...)` 内嵌本模块部件；已内嵌则 **禁止**再在该部件 JSON 写 `default_injections`（二选一，删 JSON；`placement=layout`）。走注入则布局只留空槽（`placement=injection`）。Customer/Product 等自有布局同理，可内嵌本模块部件。（2）**跨模块**：布局/partial **禁止**互调别的模块部件；外国部件**只能**空 `<w:slot>` + 拥有模块的 JSON `default_injections`。Theme 布局仅可内嵌 `Weline_Theme`。复杂 team 部件相关必须分配 **部件开发工程师**（`widget_development`）。改后跑 `php bin/w frontend:check-theme-layout-widgets`。
7. **必须**为前台字面 `<section>` 与 `w:slot wrapper="section"` 配置非空语义 section 身份（属性名 `weline-code`；部件根节点用 `WidgetUiScope`）；改模板后跑 `php bin/w frontend:check-section-code`。
8. 视觉值优先主题 CSS 变量；浏览器业务请求走 `Weline.Api.*`。
9. **内容区宽度（高压线·统一版心，`frontend_unified_content_container`）**：必须遵守 `theme-layout-content-width.md`——**禁止自写一套页面/模块容器**。已包 `.w-container` 的页面只能 `width:100%` + `padding-inline:0`（禁止再写 `max-width`/`padding-inline`）；未包容器的 checkout/cart 等独立壳须用 `--weline-layout-content-max-width` 与 `--weline-layout-content-padding-inline`（或 `.w-theme-content-width`），禁止 `1440px`/`1200px` fallback 与双重 gutter。特质 Hero/CTA 色可在局部 scope 自定义，宽度无例外。
10. **响应式**：设计阶段纳入平板（≈768）与 PC（≥1024），兼顾 375；验收收集多断点证据。
11. **Taglib / i18n**：写 HTML 控件前读 [场景映射表.md](../../Taglib/doc/场景映射表.md)；前台文案用 `<lang>`/`@lang()`，禁止 HTML 内 `<?= __() ?>`。**`@lang()`/`@lang{}` 源文含逗号须加引号或改用 `<lang>`**（未加引号的逗号会被当成参数分隔，编译成 `<?=__('a', .b)?>` 触发 ParseError）。
12. 专项细则按任务再读：`部件开发指南.md`、`frontend-section-weline-code.md`、`theme-css-variables-only.md`、`theme-layout-content-width.md`。

### 7. 收口

- **SESSION 闭环（硬门槛，`requirement_session_dashboard` + `pm_plan_lifecycle`）**：宣称完成前对照 `dev/session/{slug}.md`——全部计划项 `closed`、未完成清单为「无」、交付通知日志含测试与 PM 复检、汇审通过；否则只能报「代码已改，SESSION/计划未闭环」。
- **规划 + TDD（工程行为）**：先完成需求拆解与 ≥1 `unit` 验收项；红→绿→实际跑测 PASS evidence 才算完。
- **自行验证（硬门槛，`agent_self_verify_before_done`）**：实现后须亲自跑 UT/RT/WB（按表面）；acceptance 无 evidence 不得标 passed，亦不得宣称完成。
- **改动前本地验证 + 上线后线上复验（硬门槛，`local_verify_before_change_and_after_deploy`）**：逻辑改动必须先在本机 PASS 才可提交/交付/发布/部署；涉及线上的变更（仅用户明示授权）走「本地 PASS 留证 → 上线 → 生产环境对同一通路复验（`order_uuid`/生产命令结果；含 UI 走线上 WB-OP）」；部署退出码≠验证，线上复验未完成只能报「已上线，线上复验未完成」。内容运营不适用。
- **废弃清理归零（硬门槛，`no_legacy_code_accumulation_on_change`）**：收口前确认本次替换掉的旧实现/死代码/双路径/孤儿引用已随变更集删除、全仓无残留引用；收口报告必须含「**废弃清理**」小节列出删除的符号与文件路径；必须保留的旧路径带 `@deprecated` + 删除计划并写入 `doc/开发日志.md` 与未完成清单——**禁止**让遗留代码累积，**禁止**用「无」掩盖；也**禁止**借清理删他席/用户未提交脏改、业务数据或无关 TODO（`preserve_dirty_workspace` 优先）。
- **计划 / todo 诚实收口（硬门槛，`plan_todo_evidence_closeout`）**：多 todo 计划不得在未逐项举证时宣称「已完成 / done / 主链路完成」。每个 todo 须有可复核证据（代码路径、DB 行数/表状态、命令输出、Browser）。部分完成必须明确报告「部分完成」并附**未完成清单**；同步写入归属模块 `doc/开发日志.md` 与 SESSION（禁止把 Cursor todo 无证据标为 completed）。虚报完成属硬违规。
- **汇审（硬门槛，`closeout_requires_huishen`）**：收口前写 `huishen_notes` 并在用户汇报含「汇审」小节；缺则不得宣称完成。
- **任务漂移自查 + 真完成核验（硬门槛，`closeout_task_drift_and_genuine_completion_gate`，2026-12-25 用户指定）**：每次向用户汇报完成或阶段性交付前（**即便会话开始未挂载 MCP 也必须直接执行**）必做两项检查并在汇报中写出对应小节：
  1. **「任务漂移自查」**：以用户最初明确目标和最近一次确认的范围为锚，逐一对照本轮实际改动的文件/子系统/工作流。写明 `任务漂移自查：无漂移`，或逐项列出超出原目标的支线改动 + 原因 + 是否获用户明确批准（典型反例：用户要改按钮/主题 CSS，Agent 改去重构 MCP 技能路由或全局硬约束）。**未获用户批准的支线改动不得混入主线成果**，不得借「顺手优化/工程化重构」扩张任务边界；支线只能单独标注为「未请求的额外改动，待用户决定去留」，或经用户同意后撤掉仅属于自己的支线文件（`preserve_dirty_workspace` 优先，严禁误伤他人脏改）。
  2. **「真完成核验」**：把用户原始交付要求拆成逐条清单（含「规范/文档是否同步进技能正文与权威文档」、代码是否已持久化 commit、是否 push/上线），逐项标注 **`已实测完成(附证据)` / `只改代码未实测` / `未做`**。证据须具体可核（测试通过数与所用 bootstrap、真实浏览器计算样式 hover/active 值与 `hover: true`、页面 HTTP 200、commit/push 实际状态）；**写了代码/文档或只有部分本地测试不等于完成**。只要存在任何 `未做` 或 `只改代码未实测` 项，结论**只能写「部分完成」**并附未完成清单与下一步，**严禁写「全部完成 / 已完成」**。
  - 与既有门禁关系：`closeout_requires_huishen`（汇审）、`requirement_use_case_closed_loop_acceptance`（UC 真机闭环）、`plan_todo_evidence_closeout`（部分完成诚实汇报）继续有效；本条专门补上此前缺失的**「跨范围任务漂移（把支线当主线交付）」**检查维度。
- **Browser 自测（硬门槛，含 Web 时）**：按约定用例用**当前宿主可用的真实 Browser**跑完操作员路径；**每次打开/导航前禁用 HTTP 缓存**（`browser_cache_disabled_on_open`）；未跑或宿主无 Browser 只能报「代码已改，WebUI 验收未完成」，禁止宣称完成。见 [WebUI浏览器验收与交付地址门禁.md](../../Framework/doc/3-开发/WebUI浏览器验收与交付地址门禁.md)。
- **交付后关闭 Browser（硬门槛，`browser_release_after_delivery`）**：面向用户写出「交付地址」小节之后，**立即关闭**本回合打开的全部验收 Browser 标签/webview（Cursor：`unlock` 后 `browser_tabs` close；其它宿主结束操作员会话）。禁止留下空转 Renderer。仅当用户明确要求保留时可例外并注明。从未打开过 Browser 记 `N/A`。
- **卡住即 fail-closed（硬门槛，`browser_operator_fail_closed_release`）**：打开前 `curl --max-time 5` 探活（禁止 10/15/30s）；Browser 工具超时/无 tab/锁死时**立即** unlock+关闭本回合验收标签（可选 `php bin/w e2e:cleanup-browsers`），导航重试≤2；禁止无限等待或跨长 shell 持 lock，以免冻住宿主会话。
- **文档对齐（硬门槛，`docs_reconcile_on_closeout` + `documentation_engineer_for_docs_work`）**：复杂 team 由 **文档工程师统一执笔**——测试 pass 后、汇审前对照已验证实现 + 各席 `doc_debt` 改写归属模块 `doc/README.md`、`doc/需求.md`、`doc/功能现状.md`、`doc/开发日志.md` 及本次触及的专题文档——**实现变则文档描述必须同变**；写 `meetings/文档-review.md`。其它开发席**禁止**私改模块耐久 `doc/`，须交 `doc_debt` 由 PM 安排文档工程师。监工模式由父会话兼任同义务。有差异则改文档或 escalate 回改代码，二者必须一致。
- **交付地址清单（硬门槛）**：在面向用户的交付汇报**末尾**列出本功能涉及的全部入口，按表面分组：
  - **前台 / 后台主验收**：每行一条**可直接打开的 http(s) Markdown 链接**，格式 `[名称](http(s)://完整URL)`；链接文字用页面名（如「愿望清单」），**禁止**把 `command:simpleBrowser.api.open` 等宿主私有伪协议当作**唯一/主链**；禁止仅写不可点的「打开」变色字。
  - **本机默认 Host（硬）**：`{project_hash}.test.weline.com`（例：`https://p05113ef3.test.weline.com/...`）。本机交付/汇报 URL **禁止带端口**（含 `:9555`）；无端口探活不通则报阻塞，不得改用带端口地址。**禁止**把 `*.weline.test`（例：`p05113ef3.weline.test`）当作主验收 Host（即使 `/etc/hosts` 也解析）；仅当不存在可用的 `*.test.weline.com` 时才用 `127.0.0.1`。权威：`WebUI浏览器验收与交付地址门禁.md`；MCP：`feature_delivery_urls.default_local_host` / `forbidden_primary_hosts`、`closeout_delivery_reminder`。
  - **API / Query**：`w_query` 资源名、路由或 `php bin/w http:request` 可复现示例。
  - **纯逻辑**：对应表面写 `N/A`，并给出 CLI 命令或接口入口。
  - 禁止臆造路由；交付前须探活；探活失败不得交付可点击死链。
  - 写完本小节后执行 **交付后关闭 Browser**（上条），再结束收口。
- 同步 `doc/开发日志.md`：门禁表、阶段变化、证据路径（含响应式断点证据路径与 URL 清单）。
- 需求变更写入 `需求.md`（需用户确认）。
- commit / push / 部署仅在有明确授权时执行；**且必须先过本地验证**（`local_verify_before_change_and_after_deploy`）；线上变更三步不可省（本地 PASS → 显式授权上线 → 线上复验）。

## MCP 工具映射

| 阶段 | MCP 工具 / 宿主动作 |
|------|----------|
| 0 | **必须** `prepare_project`（工程任务；刷新 hard_constraints） |
| 1–2 | 按需 `resolve_task_context`、`search_project_knowledge`、`get_indexed_document` |
| 3 | 工程计划自检（需求/架构/验收项记录于任务笔记或模块文档）；默认（非 `work_scale=tiny`）按 [工程团队](../../../../../dev/ai-command/ai/工程团队.md) 编制 |
| 3b | `get_skill(engineering_team)`；纪要 `dev/team/{slug}/`；停工则等用户确认 |
| 3–4 | **宿主原生编辑**（按需 MCP 只读检索） |
| 部署计划 | 宿主直接调用 `Weline_Deploy` CLI / 运维文档（MCP 不再提供 deploy 工具） |
| MCP 未挂载 | 宿主 Read `AI硬规则索引.md` 与原生编辑；不得假装已遵守 MCP |

`resolve_task_context` 返回的 `workflow_contract.v1` 为本流程的**机器可读摘要**。编码用宿主原生工具，但工程任务仍须先完成阶段 0。

## 文档索引

快速查找权威文档见 [文档索引](./文档索引.md)。

## 与外部 Vibe Coding 资料的关系

社区 [vibe-coding-cn](https://github.com/tradecatlabs/vibe-coding-cn) 强调：人负责目标与验收，AI 负责执行与证据，机器门禁拦截幻觉。本文将其**收敛为 Weline 仓库的可执行门禁**，不以社区文档替代本仓 `doc/` 权威正文。
