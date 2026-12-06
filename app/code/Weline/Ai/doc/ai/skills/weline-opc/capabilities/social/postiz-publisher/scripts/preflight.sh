#!/usr/bin/env bash
# 站点预检：只检查“有没有配”，绝不输出密钥值。
set -u

SKILL_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SITES_DIR="$SKILL_DIR/sites"

slug="${1:-}"
if [ -z "$slug" ]; then
  echo "用法: preflight.sh <slug>"
  echo "已登记站点:"
  ls "$SITES_DIR" 2>/dev/null | grep -v '^_' | sed 's/\.env$//' | sed 's/^/  - /'
  exit 2
fi

reg="$SITES_DIR/$slug.env"
if [ ! -f "$reg" ]; then
  echo "[FAIL] 站点未登记: $reg"
  echo "      先复制 sites/_template.env 为 sites/$slug.env，或运行 scripts/new-site.sh $slug"
  exit 2
fi

set -a
# shellcheck disable=SC1090
if ! . "$reg"; then
  set +a
  echo "[FAIL] 站点登记文件语法错误: $reg"
  echo "       值含空格或引号时用双引号包裹，例如 SITE_NAME=\"长安汉服 Chang'an Hanfu\""
  exit 2
fi
set +a
POSTIZ_URL="${POSTIZ_URL:-}"
POSTIZ_API_URL="${POSTIZ_API_URL:-}"
POSTIZ_ENV_FILE="${POSTIZ_ENV_FILE:-}"
POSTIZ_COMPOSE_FILE="${POSTIZ_COMPOSE_FILE:-}"
POSTIZ_API_KEY_FILE="${POSTIZ_API_KEY_FILE:-}"
PLATFORMS="${PLATFORMS:-}"

fail=0
missing=""

ok()      { echo "[OK]   $*"; }
bad()     { echo "[FAIL] $*"; fail=1; }
warnmsg() { echo "[WARN] $*"; }

env_get() {
  sed -n "s/^[[:space:]]*$1=//p" "$POSTIZ_ENV_FILE" 2>/dev/null | tail -1 | tr -d '"' | tr -d "'"
}

has_var() {
  grep -qE "^[[:space:]]*$1=[\"']?[^\"']+" "$POSTIZ_ENV_FILE" 2>/dev/null
}

add_missing() {
  case " $missing " in
    *" $1 "*) ;;
    *) missing="$missing $1" ;;
  esac
}

platform_vars() {
  case "$1" in
    x)                echo "X_API_KEY X_API_SECRET" ;;
    linkedin|linkedin-page) echo "LINKEDIN_CLIENT_ID LINKEDIN_CLIENT_SECRET" ;;
    facebook|instagram)     echo "FACEBOOK_APP_ID FACEBOOK_APP_SECRET" ;;
    threads)          echo "THREADS_APP_ID THREADS_APP_SECRET" ;;
    youtube)          echo "YOUTUBE_CLIENT_ID YOUTUBE_CLIENT_SECRET" ;;
    tiktok)           echo "TIKTOK_CLIENT_ID TIKTOK_CLIENT_SECRET" ;;
    tiktok-business)  echo "TIKTOK_BUSINESS_CLIENT_ID TIKTOK_BUSINESS_CLIENT_SECRET" ;;
    pinterest)        echo "PINTEREST_CLIENT_ID PINTEREST_CLIENT_SECRET" ;;
    reddit)           echo "REDDIT_CLIENT_ID REDDIT_CLIENT_SECRET" ;;
    discord)          echo "DISCORD_CLIENT_ID DISCORD_CLIENT_SECRET DISCORD_BOT_TOKEN_ID" ;;
    slack)            echo "SLACK_ID SLACK_SECRET SLACK_SIGNING_SECRET" ;;
    mastodon)         echo "MASTODON_URL MASTODON_CLIENT_ID MASTODON_CLIENT_SECRET" ;;
    tumblr)           echo "TUMBLR_CLIENT_ID TUMBLR_CLIENT_SECRET" ;;
    dribbble)         echo "DRIBBBLE_CLIENT_ID DRIBBBLE_CLIENT_SECRET" ;;
    github)           echo "GITHUB_CLIENT_ID GITHUB_CLIENT_SECRET" ;;
    bluesky)          echo "" ;;
    *)                echo "" ;;
  esac
}

platform_url() {
  case "$1" in
    x)                echo "https://developer.x.com/en/portal/dashboard" ;;
    linkedin|linkedin-page) echo "https://www.linkedin.com/developers/apps" ;;
    facebook|instagram|threads) echo "https://developers.facebook.com/apps" ;;
    youtube)          echo "https://console.cloud.google.com/apis/credentials" ;;
    tiktok|tiktok-business) echo "https://developers.tiktok.com/" ;;
    pinterest)        echo "https://developers.pinterest.com/apps/" ;;
    reddit)           echo "https://www.reddit.com/prefs/apps" ;;
    discord)          echo "https://discord.com/developers/applications" ;;
    slack)            echo "https://api.slack.com/apps" ;;
    mastodon)         echo "https://<你的实例>/settings/applications" ;;
    tumblr)           echo "https://www.tumblr.com/oauth/apps" ;;
    dribbble)         echo "https://dribbble.com/account/applications" ;;
    github)           echo "https://github.com/settings/developers" ;;
    bluesky)          echo "https://bsky.app/settings/app-passwords" ;;
    *)                echo "" ;;
  esac
}

echo "== 预检站点: ${SITE_NAME:-$slug} ($slug) =="

if [ -n "${POSTIZ_ENV_FILE:-}" ] && [ -f "$POSTIZ_ENV_FILE" ]; then
  ok "env 文件存在: $POSTIZ_ENV_FILE"
else
  bad "env 文件不存在: ${POSTIZ_ENV_FILE:-<未设置 POSTIZ_ENV_FILE>}"
fi

if [ -f "${POSTIZ_ENV_FILE:-/nonexistent}" ]; then
  for v in DATABASE_URL REDIS_URL JWT_SECRET FRONTEND_URL NEXT_PUBLIC_BACKEND_URL BACKEND_INTERNAL_URL STORAGE_PROVIDER; do
    if has_var "$v"; then
      ok "$v"
    else
      bad "$v 未配置"
      add_missing "$v"
    fi
  done

  frontend_url="$(env_get FRONTEND_URL)"
  frontend_url="${frontend_url:-${POSTIZ_URL:-}}"

  platforms="${PLATFORMS:-}"
  if [ -n "$platforms" ]; then
    old_ifs="$IFS"; IFS=','
    for p in $platforms; do
      p="$(echo "$p" | tr -d ' ')"
      [ -z "$p" ] && continue
      vars="$(platform_vars "$p")"
      if [ -z "$vars" ]; then
        ok "${p}（无需平台密钥）"
        continue
      fi
      miss_p=""
      for v in $vars; do
        if ! has_var "$v"; then miss_p="$miss_p $v"; add_missing "$v"; fi
      done
      if [ -z "$miss_p" ]; then
        ok "$p 凭证齐全"
      else
        bad "$p 缺少:$miss_p"
        echo "       申请: $(platform_url "$p")"
        echo "       回调: ${frontend_url}/integrations/social/$p"
      fi
    done
    IFS="$old_ifs"
  else
    warnmsg "PLATFORMS 未设置，跳过平台凭证检查"
  fi
fi

# Postiz 组织 API Key
if [ -n "${POSTIZ_API_KEY_FILE:-}" ] && [ -f "$POSTIZ_API_KEY_FILE" ]; then
  if grep -qE '^POSTIZ_API_KEY=.+' "$POSTIZ_API_KEY_FILE" 2>/dev/null; then
    ok "Postiz API Key 已配置（${POSTIZ_API_KEY_FILE}）"
    # shellcheck disable=SC1090
    set -a; . "$POSTIZ_API_KEY_FILE"; set +a
  else
    bad "Postiz API Key 为空: $POSTIZ_API_KEY_FILE"
    add_missing "POSTIZ_API_KEY"
  fi
else
  bad "Postiz API Key 文件不存在: ${POSTIZ_API_KEY_FILE:-<未设置>}"
  echo "       获取: $POSTIZ_URL → Settings → Public API 页面复制"
  add_missing "POSTIZ_API_KEY"
fi

# 服务可达性
if [ -n "${POSTIZ_URL:-}" ]; then
  code="$(curl -s -o /dev/null -m 5 -w '%{http_code}' "$POSTIZ_URL" 2>/dev/null)" || code="000"
  [ -z "$code" ] && code="000"
  if [ "$code" != "000" ]; then
    ok "Postiz 前端可达 ($POSTIZ_URL → $code)"
  else
    bad "Postiz 前端不可达: $POSTIZ_URL"
  fi
fi

# 容器状态（docker 模式）
if [ -n "${POSTIZ_COMPOSE_FILE:-}" ] && [ -f "$POSTIZ_COMPOSE_FILE" ]; then
  running="$(docker compose -f "$POSTIZ_COMPOSE_FILE" ps --status running --format '{{.Name}}' 2>/dev/null | wc -l | tr -d ' ')"
  if [ "${running:-0}" -ge 1 ]; then
    ok "compose 运行中容器数: $running"
  else
    bad "compose 无运行中容器: $POSTIZ_COMPOSE_FILE"
  fi
fi

# 已连接渠道（有 Key 才查）
if [ -n "${POSTIZ_API_KEY:-}" ] && [ -n "${POSTIZ_API_URL:-}" ]; then
  body="$(curl -s -m 10 -H "Authorization: $POSTIZ_API_KEY" "$POSTIZ_API_URL/public/v1/integrations" 2>/dev/null || true)"
  if echo "$body" | grep -q '"id"'; then
    ids="$(echo "$body" | grep -o '"identifier":"[^"]*"' | sed 's/.*:"//;s/"//' | sort -u | tr '\n' ' ')"
    ok "已连接渠道: ${ids:-无}"
    if [ -n "${PLATFORMS:-}" ]; then
      old_ifs="$IFS"; IFS=','
      for p in $PLATFORMS; do
        p="$(echo "$p" | tr -d ' ')"
        [ -z "$p" ] && continue
        case " $ids " in
          *" $p "*) ;;
          *) warnmsg "平台 $p 尚未连接渠道，去 $POSTIZ_URL 添加" ;;
        esac
      done
      IFS="$old_ifs"
    fi
  elif echo "$body" | grep -q 'Invalid API key\|No API Key'; then
    bad "Postiz API Key 无效"
  else
    warnmsg "渠道接口无有效返回: $(echo "$body" | head -c 120)"
  fi
fi

echo
if [ "$fail" -eq 0 ]; then
  echo "PASS"
  exit 0
fi

echo "MISSING:${missing}"
echo "处理: 把缺失项填入 ${POSTIZ_ENV_FILE:-该站 .env}，Postiz API Key 填入 ${POSTIZ_API_KEY_FILE:-~/.config/local-social-ops/<slug>.env}，然后重启该站。"
exit 1
