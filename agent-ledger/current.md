# Agent Ledger — current
# 窗口：最近 7 天 · 更新：2026-12-15

## 在制品

| agent_id | 会话/批次 | 状态 | 开始 | 摘要 |
|---|---|---|---|---|
| opencode-d8a921 | 本会话 | done | 12-15 01:00 | 删除耗材站 mro-demo 的 6 个 demo 产品（本地 + 生产） |
| opencode-ses_d85bdeeb | 本会话 | doing | 12-15 23:25 | 耗材站中英双语产品数据补全：核心字段、option 标签语料、品牌名中文全部清零（en 侧 CJK=0）；导入在飞需周期重跑幂等脚本直至结束 |

## 条目详情

### opencode-d8a921 · 2026-12-15
- **做什么**：删除耗材站 specpartssupply.com（本机 website #1116 / 生产 website_id=1）的 6 个 demo 产品（GSK-SIL-58MM、FLT-PP-5UM-10、NYL-MC-BUSH-40、INS-HS-3TO1-KIT、FST-SS304-M6-100、GSK-EPDM-FF80）
- **打算动**：本地 PG `mig_clone_productcurrent20260810_20260810022347_e07e` 的 `w_product_ws_1116_*`；生产 fcdc `/www/wwwroot/specpartssupply.com`（MySQL `weline_specpartssupply_com` + `pub/media/mro/*.svg`）
- **锁**：无
- **发现**：执行期间本机有另一个进程正在向 mro-demo 持续导入 1688 商品（A2-*，product_id 440+，12-15 01:10 之后仍在新增）——未干预，删除只针对 6 个 demo SKU
- **架构变更**：无
- **进展**：完成。两个环境的产品及占位 SVG 已删；本地搜索文档 438 行、B2B 阶梯价 54 行已清；生产 `server:reload` 尝试失败（surge 64s 未 READY），canonical worker 未被 drain，站点 loopback 探活 200
