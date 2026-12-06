# Postiz 公共 API 速查

Base：`$POSTIZ_API_URL/public/v1`
认证：`Authorization: <API_KEY>`（原始 Key，**不要**加 `Bearer`）
限流：默认 30 次/小时（`API_LIMIT`）

API Key 获取：Postiz UI → Settings → Public API 页面。存 `~/.config/local-social-ops/<slug>.env`。

## 渠道

```bash
curl -s -H "Authorization: $POSTIZ_API_KEY" \
  "$POSTIZ_API_URL/public/v1/integrations"
```

返回数组，每项含 `id`、`name`、`identifier`（provider，如 `x`、`linkedin`）、`disabled`、`profile`。
`id` 就是发帖时要填的 integration id。

## 查帖子

```bash
curl -s -H "Authorization: $POSTIZ_API_KEY" \
  "$POSTIZ_API_URL/public/v1/posts"
```

## 发帖 / 草稿 / 排期

```bash
curl -s -X POST "$POSTIZ_API_URL/public/v1/posts" \
  -H "Authorization: $POSTIZ_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "type": "draft",
    "date": "2026-11-01T10:00:00.000Z",
    "shortLink": false,
    "posts": [
      {
        "integration": { "id": "<integration-id>" },
        "value": [ { "content": "文案内容", "image": [] } ],
        "settings": {}
      }
    ]
  }'
```

- `type`：`draft` | `schedule` | `now` | `update`
- `date`：ISO 时间；`now` 时也必须给
- `posts[].value[].image`：`[{ "id": "...", "path": "..." }]`，来自上传接口
- `settings`：基础平台可传 `{}`；带额外选项的平台（如 YouTube 标题/隐私、X 投票）需按平台填
- 先 `draft` 让用户确认；用户明确说“直接发”再用 `now`

## 上传媒体

```bash
curl -s -X POST "$POSTIZ_API_URL/public/v1/upload" \
  -H "Authorization: $POSTIZ_API_KEY" \
  -F "file=@/path/to/image.png"
```

返回含 `id` 与 `path`，直接放进 `value[].image`。

也可用 URL：

```bash
curl -s -X POST "$POSTIZ_API_URL/public/v1/upload-from-url" \
  -H "Authorization: $POSTIZ_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"url":"https://example.com/a.jpg"}'
```

## 找空档

```bash
curl -s -H "Authorization: $POSTIZ_API_KEY" \
  "$POSTIZ_API_URL/public/v1/find-slot/<integration-id>"
```

返回 `{ "date": "..." }`。

## 删除

```bash
curl -s -X DELETE -H "Authorization: $POSTIZ_API_KEY" \
  "$POSTIZ_API_URL/public/v1/posts/<post-id>"
```

## 未配置时的表现

- 没有 Key：`401 {"msg":"No API Key found"}`
- Key 错误：`401 {"msg":"Invalid API key"}`
- 平台凭证缺失：连接渠道时会跳转失败或回调报错；先在 `.env` 补齐并重启
