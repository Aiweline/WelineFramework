# OPC 证据政策：真实外网 · 禁造数（严重）

适用于 **OPC 能力树下所有情报/决策/探索类技能**（含 `internet-money-domain-explore`、`firecrawl-*`、`analyst-research`、`verifying`、`requesthunt`、`reddit`、`twitter`、决策官赚钱技能等）。

## 必须

1. **外网取证**：涉及「市场热度 / 别人怎么赚钱 / 价带 / 流量 / MRR」时，必须调用真实 Web 工具：  
   - 优先 `firecrawl search … --sources web` + `firecrawl scrape`  
   - 或宿主 **WebSearch** / 公开 URL 只读（`curl` 或 `cursor-ide-browser`，默认不抢焦点）  
   - **GSC / 已登录 Google·社媒·后台**：只能 `user-chrome-devtools`（见 `browser-chrome-devtools.md`）；**禁止** AppleScript `activate`  
2. **可回查**：报告与任务单写明 query、URL、`retrieved_at`；摘录进 `evidence_index` 或柜内 `dispatch/`。  
3. **核数降级**：拿不到一手就标 `unverified` / `cabinet_only` / `blocked`，不得改写为「已验证」。

## 绝对禁止

- 编造或「圆」流量、收入、佣金、排名、「最火」结论  
- 工具失败时用模型记忆冒充本轮搜索结果  
- 把营销标题（「月入10万」）当已核事实  
- simulate 时用空壳 would_do **假装**已经搜过（可声明「将执行的 query」，但不得填写伪造 scrape 正文；若本轮声称 live，则必须真跑）

## 与柜内 docs

站柜竞对文档可用于 **补充**，必须标注 `cabinet`；**不能替代**「开域探索 / 刷新热度」所需的本轮外网检索。  
`internet-money-domain-explore`：**禁止**仅用柜内完成。

## 失败封闭

| 情况 | 正确行为 |
|------|----------|
| Firecrawl key/权限失败 | `--sources web` 重试；仍失败 → blocked + 宿主 WebSearch/公开 URL 只读（勿 activate） |
| 需已登录 Chrome 但 MCP 不可用 | blocked；**禁止**改用 osascript activate 抢焦点凑合 |
| 全部网络不可用 | `need_more_data` / stop；**不产出假路子表** |
| 只有 1 个弱来源 | 表可出，但 `claim_status` 降级，决策官倾向 `need_more_data` |
