# 流程模板 schema（template-schema · v1 · 权威）

> `references/flow-templates/*.tpl.yaml`、org 级、project 级模板都遵循本 schema。
> 继承合并规则与物化细则见 `instantiate-protocol.md`。字段只增不删；改 schema 升 `tpl_schema` 并同步本文件。

## 顶层字段

| 字段 | 必填 | 说明 |
|---|---|---|
| `tpl_schema` | ✅ | schema 版本（当前 1） |
| `tpl_id` | ✅ | 模板 id（kebab-case，项目内唯一；= 文件名去 `.tpl.yaml`） |
| `title` | ✅ | 人读标题 |
| `layer` | ✅ | `system` \| `org` \| `project`（决定落盘位置与继承深度） |
| `inherits` | ✅ | `null`（system 底层）\| `system/<id>` \| `org/<org>/<id>` |
| `owner_org` | ✅ | 归属组织（system=weline；org/project 填接入组织） |
| `version` | ✅ | 模板版本（int，改模板递增） |
| `workflows[]` | ✅ | 引用的工作流树（见下） |
| `roles[]` | ⬜ | 角色/席位（继承 role-tree；可声明自定义） |
| `params` | ⬜ | 暴露给集成方的可调旋钮 |
| `vars` | ⬜ | 物化时替换的变量（`{domain}` `{local_path}` 等） |
| `produces[]` | ⬜ | 产出的台账槽位（状态机检查用） |
| `applies_when` | ⬜ | 推荐引擎打分信号 |
| `override_points` | ⬜ | 给继承方的「安全改动白名单」 |
| `requires_gaps` | ⬜ | 落地前集成方必须补的缺口 |
| `governance` | ⬜ | 证据/发版纪律（一般不改） |

## workflows[]

```yaml
workflows:
  - id: marketing-cycle            # 对应 references/workflows/<id>.yaml
    path: references/workflows/marketing-cycle.yaml   # 相对 SKILL.md 根；validate 会校验可解析
    mode: formal                   # simulate | formal | formal_if_authorized | read_only
    role_override: {}              # 节点角色覆写 {原角色: 新角色}（可选）
    note: ""                       # 人类说明
```
**硬**：`path` 必须解析到真实文件（`validate` 检查）；模板**不内联**工作流定义。

## roles[]

```yaml
roles:
  - id: R_growth_planner          # 本模板内角色 id（可直接用 role-tree 的 id，或自定义）
    inherits_role: R_growth_planner  # 继承 role-tree.yaml 的角色（省略=自定义角色）
    enabled: true
    skills_override: []           # 覆写该角色的技能集（可选）
    notes: ""
```

## params（参数旋钮）

```yaml
params:
  daily_posts: {type: int, default: 5, min: 1}
  mode: {type: enum, values: [simulate, formal], default: simulate}
  timezone: {type: string, default: "Asia/Shanghai"}
```
`type ∈ {int, string, bool, enum, list}`。物化时 `--set k=v` 覆写。

## applies_when（推荐信号 · 硬结构）

```yaml
applies_when:
  business_type: [dtc-ecommerce, b2b-manufacturer, content-publisher]
  money_model: [seo-content-ecommerce]
  has_authorization: [daily_blog_publish]
  requires_data: [gsc]
  intent: [营销计划, 增长计划]      # 用户意图关键词
```
推荐引擎按 `/references/recommendation.md` 打分。

## override_points（安全改动白名单）

```yaml
override_points:
  - param: north_star           # 改参数
  - role: R6_seo                # 替换角色
  - node: SD_P2_WRITE           # 覆写某工作流节点的角色/技能
  - add_step: {title: 客户合规审核, role: R_obc_pm, after: "SD_P2_REVIEW"}   # 插步骤
```
**改白名单以外的东西 = fork（新建新 tpl_id），不许偷偷改**——防组织间互相误伤。

## produces[]（台账槽位）

```yaml
produces:
  - {path: "{ledger_root}plan.yaml", kind: file, required: true}
  - {path: "{ledger_root}weeks/", kind: dir, required: true}
```
物化后状态机据此判断「该流程是否已建/是否新鲜」。

## 继承语义（摘要，详见 instantiate-protocol.md）

- **标量**（params 值、mode 等）：子覆父；未写取父。
- **映射**（params/governance）：深合并，子键覆父键。
- **列表**（workflows/roles/produces/applies_when）：**按 id/键合并**——同 id 子覆父，新 id 追加；用 `remove: [id]` 显式删除。
- **override_points**：子级可追加自己的白名单项；不可缩减父级白名单（安全）。
