# 公众号自动化助手 · wechat-ai-publisher

微信公众号内容的**采集 → 选题 → 撰写 → 去 AI 味 → 排版 → 发布草稿 → 归档**全链路 skill。
把「素材 / 选题 / 链接」变成一篇排版好的文章，压缩配图、上传微信素材库、转微信 HTML、存入指定公众号草稿箱。

## 适用场景

- 自动写公众号文章并存草稿箱
- 有一批素材，想按固定模板批量产出
- 不知道写什么，要按四维打分挑选题
- 做一张图配文发布
- 发布流水线（写作环节可插拔）

## 完整流水线（9 步）

| # | 环节 | 用到的文件 |
|---|---|---|
| 1 | **素材采集** | `references/collection-guide.md` |
| 2 | **选题决策** | `references/topic-scoring.md` + `scripts/score_topic.py` |
| 3 | **撰写**（按模板） | `templates/` 4 套模板 |
| 4 | **去 AI 味 + 标题 + 质检** | `references/writing-quality.md` + `scripts/check_quality.py` |
| 5 | **配图处理** | `scripts/compress_image.py` + `scripts/upload_material.py` |
| 6 | **转微信 HTML** | `scripts/markdown_to_wechat_doocs.py` |
| 7 | **建草稿** | `scripts/create_draft.py` |
| 8 | **归档** | 随脚本自动完成 |
| 9 | **一键串联** | `scripts/run_pipeline.py` / `scripts/publish_gzh.py` |

> 环节 1–4 是内容生产，由 Agent 按上述参考文件在对话里完成；环节 5–9 是机械流程，由脚本接管。

## 安装

```bash
# 1. 解压到 skills 目录
unzip wechat-ai-publisher.zip -d ~/.workbuddy/skills/

# 2. 安装依赖
pip install -r ~/.workbuddy/skills/wechat-ai-publisher/requirements.txt

# 3. 配置凭证（三选一，见下节）
cp ~/.workbuddy/skills/wechat-ai-publisher/.env.example ~/.workbuddy/skills/wechat-ai-publisher/.env
# 编辑 .env 填入 WECHAT_APP_ID / WECHAT_APP_SECRET
```

## 配置

| 变量 | 说明 |
|------|------|
| `WECHAT_APP_ID` | 公众号 AppID（必填） |
| `WECHAT_APP_SECRET` | 公众号 AppSecret（必填） |
| `MARKDOWN_CONVERTER` | 转换器，默认 doocs |
| `MARKDOWN_THEME` | 主题：default/green/purple/orange/cyan，留空则按内容自动选 |
| `WECHAT_ENV_FILE` | 可选，指定外部凭证文件路径（默认 `~/.workbuddy/wechat-publisher.env`） |

> **参数写法**：命令行三种写法都认 —— `--app-id`、`--app_id`、`--WECHAT_APP_ID`，效果完全一样，不用记区别。
>
> **凭证三个来源，优先级从高到低**：CLI 参数 → 本 skill 目录的 `.env` → `WECHAT_ENV_FILE` 指定的文件（或默认 `~/.workbuddy/wechat-publisher.env`）。

## 写作模板（4 套）

放 `templates/`，按内容形态选：

| 模板 | 适合 | 结构 |
|---|---|---|
| `01-news-digest.md` | 资讯速递 | 结论前置 + 分条快讯 + 一句点评 |
| `02-deep-dive.md` | 深度解读 | 现象 → 原因 → 影响 → 怎么办 |
| `03-tool-review.md` | 工具实测 | 结论 → 实测过程 → 数据 → 适用/不适用 |
| `04-opinion-column.md` | 观点专栏 | 立论 → 反方 → 论据 → 立场 |

每套模板含：结构骨架、字数分配、每节写作要求、示例开头、自检项。

## 选题评分（四维）

`references/topic-scoring.md` 给出四维定义与打分标准；`scripts/score_topic.py` 直接算出排序：

```bash
python3 scripts/score_topic.py --input topics.json
# topics.json: [{"title":"...","timeliness":4,"practicality":5,"controversy":2,"novelty":3}, ...]
# 输出：加权得分排序表 + 建议首选
```

四维默认权重：时效 0.3 / 实用 0.3 / 争议 0.2 / 新奇 0.2（可用 `--weights` 覆盖）。

## 素材采集

`references/collection-guide.md` 说明如何按信源清单采集当日素材：信源分层（官方一手 / 行业媒体 / 垂类 KOL）、采集频率、去重与时效判断、以及"抓不到时怎么退化为关键词检索"。

## 一键发布

### 方式一：run_pipeline（Markdown 路线）

```bash
PYTHON=python3
SCRIPTS=~/.workbuddy/skills/wechat-ai-publisher/scripts

$PYTHON $SCRIPTS/run_pipeline.py \
  --article article.md \
  --cover   cover.png \
  --title   "文章标题" \
  --author  "作者名" \
  --digest  "摘要（≤50字）" \
  --theme   cyan \
  --body-images img1.png,img2.png
```

自动完成：压缩封面 → 上传封面拿 thumb_media_id → 上传正文图并替换本地路径 → MD 转 HTML → 建草稿 → 归档。

### 方式二：publish_gzh（已有排版 HTML 路线）

若排版已由外部排版器产出 `<section>…</section>` 干净片段，**跳过 Markdown 转换**，直接发布：

```bash
$PYTHON $SCRIPTS/publish_gzh.py \
  --html  article_formatted.html \
  --cover cover.png \
  --title "文章标题" \
  --author "作者名" \
  --digest "摘要（≤50字）" \
  --dry-run
```

自动完成：压缩上传封面 → 扫描 HTML 内 `<img>`（本地路径/http 外链自动下载上传替换，微信域保留）→ 建草稿 → 归档。
`--dry-run` 先预演（不联网、不建草稿），确认图片清单与参数无误后去掉即真实建草稿。

## 依赖

- requests >= 2.28.0
- markdown >= 3.4.0
- Pillow >= 10.0.0

## 跨平台

macOS / Windows / Linux 都能跑。Windows 用户注意：

| 事项 | macOS / Linux | Windows |
|---|---|---|
| Python 命令 | `python3` | `python`（通常没有 `python3` 别名） |
| venv 内的 pip | `<venv>/bin/pip` | `<venv>\Scripts\pip` |
| 给脚本执行权限 | `chmod +x scripts/*.py`（可选） | 不适用，统一用 `python scripts\xxx.py` |
| 控制台编码 | 默认 UTF-8 | 脚本已内置 UTF-8 兜底，中文与符号不会乱码或报错 |

**已处理的兼容点**：控制台编码兜底（中文版 cmd 的 GBK 代码页下输出 emoji 不会抛
`UnicodeEncodeError`）、路径统一用 `pathlib`、无任何硬编码平台路径、zip 内文件名按 UTF-8 编码。

## 能力边界与限制

- **图片大小**：微信素材图片上限 **2MB**（超了报 `40006`/`45001`）。封面建议 ≤800KB（脚本自动处理）；正文图也需 ≤2MB。
- **正文图外链**：微信草稿正文**不支持外链图片**，必须用微信素材库返回的 `url`（`run_pipeline.py --body-images` 与 `publish_gzh.py` 自动处理）。
- **正文图数量**：单篇建议 ≤20 张。
- **文章长度**：草稿正文无硬性字数上限，建议单篇 ≤5 万字；超长可正常转换，必要时拆分。
- **配图**：本 skill 负责**压缩与上传**，不内置图像生成；封面请自备或用其他图像工具产出。
- **网络**：需稳定访问 `api.weixin.qq.com`；网络抖动脚本**自动重试 3 次**（指数退避）。
- **API 配额**：公众号按等级有每日调用额度，超限返回对应 errcode，请稍后重试。
- **群发**：本 skill 只建草稿**不群发**（安全设计），群发需到公众号后台人工确认。

## 重试与故障排查

内置网络自动重试（`scripts/retry_util.py`，3 次指数退避），仅重试网络异常/5xx，不重试 4xx 业务错误。

| 现象 | 原因 | 处理 |
|---|---|---|
| 40001 / 40125 | app_id / app_secret 错误 | 检查 `.env` 或 CLI 参数 |
| 40006 / 45001 | 图片超过 2MB | 压缩封面/正文图 |
| 40007 | thumb_media_id 无效 | 确认封面上传返回的 media_id |
| 网络超时 | 网络不稳/代理 | 自动重试；仍失败检查防火墙 |

## 目录结构

```
wechat-ai-publisher/
├── SKILL.md                          # skill 定义
├── README.md
├── requirements.txt
├── .env.example                      # 凭证模板
├── references/
│   ├── writing-quality.md            # 反翻译腔 L4 终检 + 14 型标题公式
│   ├── topic-scoring.md              # 四维选题评分标准
│   ├── collection-guide.md           # 素材采集指南
│   └── troubleshooting.md            # 按症状分类的排障手册
├── templates/
│   ├── 01-news-digest.md             # 资讯速递
│   ├── 02-deep-dive.md               # 深度解读
│   ├── 03-tool-review.md             # 工具实测
│   └── 04-opinion-column.md          # 观点专栏
└── scripts/
    ├── config.py                     # 读凭证 + 按内容选主题（计分制）
    ├── setup_credentials.py          # 凭证配置助手（引导 + 验证 + 写回）
    ├── retry_util.py                 # 网络请求自动重试
    ├── upload_material.py            # 上传图片素材（带重试）
    ├── markdown_to_wechat_doocs.py   # MD → 微信 HTML（5 主题）
    ├── create_draft.py               # 建草稿（带重试）
    ├── compress_image.py             # 图片压缩
    ├── score_topic.py                # 四维选题打分排序
    ├── check_quality.py              # 发文前质量检查（4 类 9 项）
    ├── run_pipeline.py               # 一键串联（Markdown 路线）
    └── publish_gzh.py                # 一键直发（排版 HTML 路线）
```

## 安全说明

- 脚本仅调用微信公众号官方 API + 本地 Pillow 图片处理
- 凭证走 `.env` / 环境变量 / CLI 参数，**不硬编码、不外发**
- 打包已排除 `.env`（真实密钥），仅含 `.env.example` 模板
- AppSecret 不进日志/文章/prompt
- 默认只建草稿，群发需人工确认

## 变更记录

**v3.3.0**

- **参数名三种写法都认**（`--app-id` / `--app_id` / `--WECHAT_APP_ID`），
  不再要求用户区分「命令行怎么写、.env 怎么写」
- SKILL.md 新增「**照着说就行：8 句开场白**」+「三个不用管」，
  解决"看完文档还是不知道从哪句话开始"
- 补充 macOS 执行权限说明：统一用 `python3 xxx.py` 调用即可，无需额外授权
- `check_quality.py` 优化：翻译腔词表扩 9 个高频直译词（落地/对齐/赋能/颗粒度等）；
  段落节奏阈值由「连续 3 句 ±5 字」收紧为「连续 4 句 ±3 字」，明显减少误报

**v3.2.0**

- 新增 `scripts/setup_credentials.py` 凭证配置助手：检测 → 引导填入 → 联网验证 → 写回并备份，
  错误码翻译成人话（`40164` 会直接给出需要加白的 IP）
- 新增 `references/troubleshooting.md`：按症状分类的排障手册（凭证 / 图片 / 排版 / 发布 / 环境）
- SKILL.md 新增「什么时候用我 / 什么时候别用我」对号入座表 + 触发关键词
- `run_pipeline.py` 增加**参数预检**：文件缺失时一次列全，且不消耗 API 配额
- `config.py` 主题选择改为**计分制**：跨领域文章平局时回落 `default`，不再硬判首个命中
- 正文图上传失败增加**汇总提示**，避免「草稿建好了但缺图」被忽略
- 入口脚本增加**依赖自检**，缺库时给出可照做的安装命令

**v3.1.0**

- 新增 `templates/` 4 套写作模板（资讯速递 / 深度解读 / 工具实测 / 观点专栏）
- 新增 `references/topic-scoring.md` + `scripts/score_topic.py`，补齐四维选题决策
- 新增 `references/collection-guide.md`，补齐素材采集环节
- 新增 `scripts/check_quality.py`：**质量检查自动化**，把 `writing-quality.md` 的规范变成可跑校验
  （禁用词 / 绝对化用词 / 模糊数量 / 翻译腔 4 类 / 段落与标题），退出码可接流水线
- 正式纳入 `scripts/publish_gzh.py`：排版 HTML 直达草稿箱，支持 `--dry-run`
- 凭证兜底路径改为 `~/.workbuddy/wechat-publisher.env`，并支持 `WECHAT_ENV_FILE` 覆盖
- 清理文档与脚本中的个人路径与署名

**v1.1.0** — 六步流水线 + `run_pipeline.py` 一键串联 + 5 主题排版

## License

MIT
