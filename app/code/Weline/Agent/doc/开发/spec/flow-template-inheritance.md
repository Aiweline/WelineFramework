# 流程模板继承（flow-template-inheritance）开发规格

> 需求背景：OPC 一人公司场景下，系统预置多套流程模板（如选品-上架-引流工作流、日更博客生产线等），用户新建流程时不应从零开始，而应能从系统模板库中选择模板继承生成自己的流程。继承过程自动完成 OPC 角色/技能绑定、`{变量}` 占位符扫描与补全，并在运行前校验变量是否已填。

## 1. 目标与范围

- **系统流程模板库**：预置 7 套 OPC `tpl.yaml` 转换为系统级 `AgentFlowTemplate` 记录，支持分类、推荐、版本管理。
- **智能体推荐**：基于用户上下文（商业模式、变现方式、意图关键词、数据授权状态）对模板库打分推荐，top-N 返回。
- **继承生成**：用户选择模板后，系统自动物化为新 `AgentFlow` 实例，复制节点拓扑、OPC 角色/技能绑定，记录 `source_template_id`/`template_version`/`inherited_at`。
- **变量补全**：模板中 `{var_name}` 占位符在继承时提取为变量清单，用户通过向导逐个填值；支持循环引用防护。
- **运行前校验**：流程含未解析变量时禁止运行，前端/后端双闸拦截。
- **禁止手动复制**：带 `source_template_id` 的流程禁止通过 `postDuplicate` 复制，只能通过智能体继承生成。

## 2. 数据模型

### 2.1 `weline_agent_flow_template`（新表）

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | int PK | 自增主键 |
| `code` | varchar(64) | 模板唯一编码，如 `opc-product-launch` |
| `name` | varchar(255) | 模板名称 |
| `description` | text | 模板描述 |
| `template_json` | longtext | 模板图 JSON（nodes/edges/roles/skills） |
| `layer` | varchar(32) | 模板层级：`system`/`org`/`user` |
| `owner_org` | int | 所属组织 ID（system=0） |
| `version` | varchar(20) | 版本号，如 `1.0.0` |
| `status` | tinyint | 1=启用 0=禁用 |
| `is_system` | tinyint | 1=系统模板（不可修改/删除） |
| `source_opc_tpl` | varchar(128) | 来源 OPC `tpl.yaml` 路径 |

### 2.2 `weline_agent_flow` 扩展字段

| 字段 | 类型 | 说明 |
|---|---|---|
| `source_template_id` | int | 来源模板 ID（0=非继承） |
| `template_version` | varchar(20) | 继承时模板版本 |
| `has_unresolved_vars` | tinyint | 1=仍有未解析 `{var}` |
| `vars_json` | longtext | 变量键值对 JSON |
| `inherited_at` | datetime | 继承时间 |

## 3. 核心服务

### 3.1 `FlowTemplateService`

- `listTemplates($layer, $status)`：模板列表，system 模板对所有用户可见。
- `getTemplate($id)` / `getTemplateByCode($code)`：单条查询。
- `validateTemplate($json)`：节点 key 唯一、`node_type` 合法、`{var}` 引用检查、edges 拓扑校验。
- `createTemplate($data)` / `updateTemplate($id, $data)`：system 模板禁止修改。
- `deleteTemplate($id)`：system 模板禁止删除。
- `recommendTemplates($context, $limit)`：打分推荐引擎。
- `instantiate($templateId, $vars, $flowName)`：物化模板为新流程。
- `resolveFlowVariables($flowId, $vars)`：补全变量并更新 `has_unresolved_vars`。

### 3.2 `FlowTemplateVariableResolver`

- `extractVariables($text)`：正则提取 `{var_name}`。
- `resolve($vars, $resolver)`：循环引用防护，支持嵌套变量。
- `scanGraphForUnresolvedVars($graph)`：扫描节点 prompt/label 中的未解析变量。

### 3.3 推荐打分规则

| 维度 | 权重 | 说明 |
|---|---|---|
| `business_type` 匹配 | +30 | 模板适用商业模式与用户一致 |
| `money_model` 匹配 | +25 | 变现模式匹配 |
| `intent` 关键词 | +20 | 用户意图关键词命中模板标签 |
| `requires_data` 缺口 | -10 | 用户缺失必需数据源 |
| 授权状态 | +15 | 用户已授权模板所需数据源 |
| `is_system` | +5 | 系统模板基础分 |

score ≤ 0 的模板不返回；按 score 降序取 top-N（默认 5）。

## 4. API 端点

`Controller/Api/V1/FlowTemplate.php`（extends `FrontendController`）：

| Method | Path | 说明 |
|---|---|---|
| GET | `/agent/api/v1/flow-template/list` | 模板列表（分页/过滤） |
| GET | `/agent/api/v1/flow-template/get?id=` | 单条模板详情 |
| POST | `/agent/api/v1/flow-template/recommend` | 推荐模板（body: context） |
| POST | `/agent/api/v1/flow-template/instantiate` | 继承生成流程（body: template_id, vars, name） |
| POST | `/agent/api/v1/flow-template/resolve-vars` | 补全变量（body: flow_id, vars） |
| POST | `/agent/api/v1/flow-template/save` | 保存模板（管理员） |
| POST | `/agent/api/v1/flow-template/delete` | 删除模板（管理员） |

## 5. 前端交互

### 5.1 新建流程入口

`agent-flow.js` 中「新建流程」按钮不再直接创建空白流程，而是：

1. 调 `POST /flow-template/recommend` 获取推荐模板。
2. 若有推荐 → 弹出模板选择器（`showTemplatePicker`），展示推荐列表 + 「从空白开始」选项。
3. 用户选择模板 → 调 `POST /flow-template/instantiate` 继承生成。
4. 若模板含 `{var}` → 弹出变量补全向导（`showVariableWizard`）。

### 5.2 变量补全向导

- 扫描继承后流程 graph 中所有 `{var_name}`。
- 按出现顺序展示变量表单，每个变量含：变量名、默认值（若模板定义）、描述、是否必填。
- 用户可「稍后填写」跳过，流程标记 `has_unresolved_vars=1`。
- 提交后调 `POST /flow-template/resolve-vars` 更新 `vars_json` 并重新扫描。

### 5.3 模板徽标与禁用复制

- 继承生成的流程卡片显示「模板来源」徽标（`paintTemplateBadge`）。
- `source_template_id > 0` 的流程：
  - 前端隐藏/禁用「复制」按钮。
  - 后端 `Flow.php postDuplicate` 对 `source_template_id>0` 返回失败。

### 5.4 运行前校验

- `agent-flow.js runFlow()` 前置检查 `hasUnresolvedVars`，若为 true 弹出提示「仍有未解析变量」并阻止运行。
- `Flow.php postRun` 后端二次校验 `has_unresolved_vars`，未补全返回 400。
- `FlowRunSkill::execute()` 同样拦截 `has_unresolved_vars=1` 的流程。

## 6. 智能体技能集成

`Skill/FlowCanvasSkill.php` 新增 action：

| action | 说明 |
|---|---|
| `recommend_template` | 按上下文推荐模板（调 `FlowTemplateService::recommendTemplates`） |
| `inherit_template` | 继承模板生成流程（调 `FlowTemplateService::instantiate`） |
| `resolve_vars` | 补全流程变量（调 `FlowTemplateService::resolveFlowVariables`） |

`Skill/FlowRunSkill.php` `execute()` 增加 `has_unresolved_vars` 拦截逻辑。

## 7. OPC 模板种子

`Setup/FlowTemplateSeeder.php`：

- 扫描 `app/code/Weline/Ai/doc/ai/skills/weline-opc/references/flow-templates/*.tpl.yaml`（6 套可选模板；`_base` 骨架仅作继承基线不导入）。
- 用**零依赖** `Service/OpcFlowTemplateYamlParser`（框架无 symfony/yaml、无 yaml 扩展）忠实解析 YAML：
  嵌套映射/序列、行内 `{..}`/`[..]`、引号含冒号/逗号/`#`、行尾注释、标量类型推断。
  解析结果与 Ruby YAML 基准逐模板字节一致。
- `convertOpcTemplate` 映射：`workflows[]→nodes[]+串行 edges`、`roles[]→结构化角色(code/inherits_role)`、
  `params{}→默认值`、`vars{}`、`applies_when{}`（结构化数组）、`produces/override_points/requires_gaps/governance`（原样保留）。
- 写入 `weline_agent_flow_template`，`is_system=1`，`layer='system'`，`source_opc_tpl` 记源文件。
- **幂等 + 刷新**：按转换后 JSON 的 `_source_hash` 判断；已存在且 system、源内容变化 → 直更 `template_json/name/version`（绕过 system 保护，因是框架重新播种而非用户编辑）。OPC 模板改版后升级即可自动跟上。
- `Upgrade.php` `FLOW_TEMPLATE_VERSION = '2.19.0'` 触发种子（含根路径修复与结构化导入）。

## 8. 测试覆盖

| 测试文件 | 覆盖点 |
|---|---|
| `FlowTemplateServiceTest` | CRUD、validateTemplate、recommendTemplates、instantiate、resolveFlowVariables |
| `FlowTemplateVariableResolverTest` | extractVariables、resolve（循环引用）、scanGraphForUnresolvedVars |
| `FlowTemplateControllerTest` | API 结构断言（方法存在/继承关系） |
| `FlowTemplateSeederTest` | YAML→JSON 转换、种子写入 |
| `FlowCanvasSkillTest` | recommend_template/inherit_template/resolve_vars action |
| `FlowRunSkillTest` | has_unresolved_vars 拦截 |

## 9. 已知限制

- 模板 YAML 解析器为**受控子集**（覆盖流程模板实际用到的结构）；不支持块标量 `|`/`>`、锚点别名、多文档——遇到会抛异常而非静默错值。
- 变量补全仅支持扁平 `{var}`，不支持嵌套表达式。
- 推荐引擎为规则打分，非机器学习；冷启动用户（无上下文）返回系统模板默认列表。
- `postDuplicate` 禁用仅对 `source_template_id>0` 生效，手动 JSON 复制无法拦截。
