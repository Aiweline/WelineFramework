#!/usr/bin/env bash
# 为一个站点生成独立 Postiz 项目脚手架（只写文件，不启动任何服务）。
set -euo pipefail

SLUG="${1:-}"
if ! echo "$SLUG" | grep -qE '^[a-z0-9][a-z0-9-]{1,30}$'; then
  echo "用法: new-site.sh <slug>"
  echo "slug 只能是小写字母、数字、短横线，2-31 位"
  exit 2
fi

SKILL_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SITE_ROOT="${POSTIZ_SITE_ROOT:-$HOME/Project/Official/框架/dev/postiz-sites}"
SITE_DIR="$SITE_ROOT/$SLUG"
KEY_DIR="$HOME/.config/local-social-ops"
KEY_FILE="$KEY_DIR/$SLUG.env"

if [ -e "$SITE_DIR" ]; then
  echo "目录已存在: $SITE_DIR"
  exit 2
fi
if [ -e "$SKILL_DIR/sites/$SLUG.env" ]; then
  echo "站点已登记: $SKILL_DIR/sites/$SLUG.env"
  exit 2
fi

# 选一个空闲端口
PORT=4210
while [ "$PORT" -lt 4300 ]; do
  if ! lsof -nP -iTCP:"$PORT" -sTCP:LISTEN >/dev/null 2>&1 \
     && ! grep -rq "localhost:$PORT" "$SKILL_DIR/sites" 2>/dev/null; then
    break
  fi
  PORT=$((PORT + 1))
done
if [ "$PORT" -ge 4300 ]; then
  echo "4210-4299 无可用端口"
  exit 1
fi

JWT="$(openssl rand -hex 32)"
mkdir -p "$SITE_DIR" "$KEY_DIR"
chmod 700 "$KEY_DIR"

cat > "$SITE_DIR/.env" <<EOF
# $SLUG 专用 Postiz 配置（本文件已被 gitignore；不要提交）
MAIN_URL="http://localhost:$PORT"
FRONTEND_URL="http://localhost:$PORT"
NEXT_PUBLIC_BACKEND_URL="http://localhost:$PORT/api"
BACKEND_INTERNAL_URL="http://localhost:3000"

DATABASE_URL="postgresql://postiz-local:postiz-local-pwd@postgres:5432/postiz-db-local"
REDIS_URL="redis://redis:6379"
JWT_SECRET="$JWT"

TEMPORAL_ADDRESS="host.docker.internal:7233"
TEMPORAL_NAMESPACE="postiz-$SLUG"

IS_GENERAL="true"
STORAGE_PROVIDER="local"
UPLOAD_DIRECTORY="/uploads"
NEXT_PUBLIC_UPLOAD_STATIC_DIRECTORY="/uploads"
NEXT_PUBLIC_UPLOAD_DIRECTORY="/uploads"
API_LIMIT=30
FEE_AMOUNT=0.05
NX_ADD_PLUGINS=false
EOF
chmod 600 "$SITE_DIR/.env"

sed "s/__SLUG__/$SLUG/g; s/__PORT__/$PORT/g" \
  "$SKILL_DIR/templates/docker-compose.site.yaml" > "$SITE_DIR/docker-compose.yaml"

cat > "$SKILL_DIR/sites/$SLUG.env" <<EOF
SITE_NAME=$SLUG
SITE_SLUG=$SLUG
SITE_DOMAIN=

POSTIZ_DIR=$SITE_DIR
POSTIZ_ENV_FILE=$SITE_DIR/.env
POSTIZ_COMPOSE_FILE=$SITE_DIR/docker-compose.yaml
POSTIZ_URL=http://localhost:$PORT
POSTIZ_API_URL=http://localhost:$PORT/api

POSTIZ_API_KEY_FILE=$KEY_FILE

PLATFORMS=
EOF

if [ ! -f "$KEY_FILE" ]; then
  printf 'POSTIZ_API_KEY=\n' > "$KEY_FILE"
fi
chmod 600 "$KEY_FILE"

cat <<EOF
已生成（未启动）：
  站点目录   $SITE_DIR
  站点登记   $SKILL_DIR/sites/$SLUG.env
  API Key    $KEY_FILE

下一步：
1. 填平台密钥：编辑 $SITE_DIR/.env（变量清单见 references/platform-credentials.md）
2. 填要运营的平台：编辑 $SKILL_DIR/sites/$SLUG.env 的 PLATFORMS=
3. 确保共享 Temporal 在跑，并创建本命名空间：
   docker run --rm --network temporal-network -e TEMPORAL_ADDRESS=temporal:7233 \\
     temporalio/admin-tools:1.28.1-tctl-1.18.4-cli-1.4.1 \\
     temporal operator namespace create --namespace postiz-$SLUG
4. 启动：docker compose -f $SITE_DIR/docker-compose.yaml up -d
5. 打开 http://localhost:$PORT 注册账号
6. Postiz → Settings → Public API 复制 Key，写入 $KEY_FILE
7. 预检：bash $SKILL_DIR/scripts/preflight.sh $SLUG
EOF
