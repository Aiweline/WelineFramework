# OPC · WB-OP 截图落盘（硬）

权威绑定：验收席 / 监督员核验；配套 `supervisor-5min.md` · `owner-operate-ship-accept.md`。

## 问题

席位只在回复里「声称」截图路径，目录未 `mkdir`、文件未写入 → 宿主核验 fail（例：`artifacts/wb-op-10-14/` 失踪）。

## 约定路径（唯一）

```text
{opc_root}/dispatch/<run_id>/artifacts/wb-op/<page_id>/
（站=`{local_path}/opc`；框架仓=`{framework_repo}/dev/opc`；禁仓库根 `opc/`）
  live.webp          # 或 live.png — 本机 Browser 真截图
  meta.json          # {page_id, url, taken_at, seat, notes}
```

- `<page_id>`：与票面页 id 一致（如 `ui-14-error-404`、`p10-about`）。
- **禁止**只写 Agent Store / 临时 `/tmp` 当唯一证据；Store 可作副本，dispatch 树才是核验 SoT。
- **禁止**在报告里引用尚不存在的目录。

## Intake（开票当刻）

```bash
~/.cursor/plugins/local/my-opc-os/scripts/ensure-wbop-artifacts.sh \
  "{opc_root}/dispatch/<run_id>" \
  ui-01-home ui-02-plp …   # 本票全部 page_id
```

脚本只 `mkdir -p` + 写 `.gitkeep`；不造假图。

## 席位（硬）

1. Browser `take_screenshot` 后 **立即** 复制/写入上述 `live.webp|png`。
2. 同写 `meta.json`（至少 `page_id` + `url` + `taken_at` ISO8601）。
3. 报告路径必须与磁盘一致。

## 核验（硬 · fail-closed）

宿主 / `R_supervisor`：对票面每个 `page_id`：

- `artifacts/wb-op/<page_id>/` 存在
- `live.webp` 或 `live.png` 存在且 size > 0
- 否则该页 **不得** `pass`；记 gap `wb-op artifact missing:<page_id>`

## not_to_do

- 口头「截图在席位回复里」冒充落盘
- 把截图只留在 Cursor Agent Store
- 手改 `pub/errors` 当 404 SoT（那是 Theme bake 问题，见 Theme README）
