# 物化协议（instantiate-protocol · 继承合并 + 生成）

> `flow_template.rb instantiate` 与智能体手动物化都遵循本协议。目标是「继承模板 → 生成可运行的项目流程声明」，**只写声明不执行**。

## 1. 继承合并算法

从最底层 `_base` 起，按链 `_base → system/<id> → org/<org>/<id> → project` 逐层合并：

1. **标量字段**（tpl_schema/layer/version/owner_org…）：**子覆父**。
2. **workflows / roles / produces**：**按 id 或 path 合并**——
   - 同 id：子项字段深合并覆父（如改 mode/role_override）；
   - 新 id：追加；
   - `remove: [<id>]`：显式删除（仅 org/project 级允许，且只能删自己加的或 override_points 授权删的）。
3. **params / governance**：**深合并**，子键覆父键。
4. **applies_when**：列表字段**并集**（子级可加信号，不删父信号）。
5. **override_points**：子级**追加**，不可缩减父级白名单。
6. **requires_gaps**：并集（父缺口子继承，子可加自己的）。

**冲突纪律**：子级改了 `override_points` 未授权的字段 → `validate` 报 `error` 并要求晋升为新 tpl_id（fork）。

## 2. instantiate 输出

```
~/.weline-ops/sites/<domain>/flows/<tpl_id>.yaml        # 合并后的项目流程（layer: project）
~/.weline-ops/sites/<domain>/flows/<tpl_id>.README.md   # 人读接入说明
```

`<tpl_id>.yaml` 结构 = 合并结果 + 头部注记：
```yaml
# 由 flow-template 物化生成：<tpl_id> @ <date>
# 继承链: _base → system/<tpl_id> [→ org/<org>/<tpl_id>]
layer: project
inherits: system/<tpl_id>        # 或 org/<org>/<tpl_id>
project: <domain>
instantiated_at: <iso>
instantiated_by: flow-template/<version>
merged: {workflows: [...], roles: [...], params: {...}, vars: {...}, produces: [...], requires_gaps: [...]}
run_hint:                         # 怎么跑（不自动排程）
  command: "OPC → 选并跑 <workflows[].id>（mode=<params.mode>）"
  schedule_suggested: "<params.cycle_cron 或 time>"
  gaps: [<requires_gaps>]
```

`<tpl_id>.README.md` 含：模板用途、怎么跑、参数现状、缺口（找用户要）、覆写点（怎么改成自己的）、再次物化注意（不覆盖已有则报错，`--force` 才覆盖）。

## 3. 物化副作用边界（硬）

| 做 | 不做 |
|---|---|
| 写 `sites/<domain>/flows/<id>.yaml` + `.README.md` | ❌ 改 `references/automation.yaml`（排程须用户确认） |
| 把 `requires_gaps` 并入 `marketing/inputs/gaps.md`（若目录存在） | ❌ 跑工作流树（那是物化之后的执行，由 OPC 调度） |
| 校验 `workflows[].path` 可解析（validate） | ❌ 改 `references/workflows/*.yaml` 权威定义 |
| 记录继承链 + 时间 + 版本（可追溯） | ❌ 自动覆盖已有项目流程（需 `--force`） |

## 4. 幂等 / 覆盖

- 已存在 `flows/<id>.yaml` → 默认**拒绝**，提示「已存在，用 --force 覆盖或换 tpl_id」；
- `--force` 覆盖前把旧文件备份为 `flows/<id>.yaml.bak.<stamp>`；
- `--dry-run`：只打印将写入的内容与差异，不落盘。

## 5. org 级物化（组织给多个项目共用一套定制）

组织定制流程：
1. 先把 system 模板继承成 org 模板：`~/.weline-ops/orgs/<org>/flow-templates/<id>.yaml`（layer: org, inherits: system/<id>，只写差异）；
2. 项目再继承 org 模板：`instantiate --tpl <id> --org <org> --site <domain>` 生成 `inherits: org/<org>/<id>` 的项目实例；
3. 一个组织内多站共享同一 org 模板，改一处（org 级）所有新物化的项目生效；已物化的项目需 `--force` 重新拉。

## 6. 校验清单（validate 必过）

- `tpl_schema` / `tpl_id` / `title` / `layer` / `inherits` / `owner_org` / `version` 齐；
- `workflows[].path` 全部可解析到真实文件；
- `inherits` 链可解开（无环；system 层 inherits 只能是 null 或 system/_base）；
- `params` 每个有 type；`enum` 有 values；
- `applies_when` 字段名合法（business_type/money_model/has_authorization/requires_data/intent）；
- 子级改动未越 `override_points` 白名单。
