#!/usr/bin/env bash
# 打开某站点所需平台的开发者后台，并打印每个平台要填的变量与回调地址。
# 只打开页面 + 打印清单；不登录、不点击、不读取任何密钥。
set -u

SKILL_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
slug="${1:-}"
if [ -z "$slug" ]; then
  echo "用法: open-dev-consoles.sh <slug>"
  exit 2
fi

reg="$SKILL_DIR/sites/$slug.env"
[ -f "$reg" ] || { echo "站点未登记: $reg"; exit 2; }

set -a
# shellcheck disable=SC1090
if ! . "$reg"; then
  set +a
  echo "站点登记文件语法错误: $reg"
  exit 2
fi
set +a

ENV_FILE="${POSTIZ_ENV_FILE:-}"
FRONTEND_URL="$(sed -n 's/^[[:space:]]*FRONTEND_URL=//p' "$ENV_FILE" 2>/dev/null | tail -1 | tr -d '"' | tr -d "'")"
FRONTEND_URL="${FRONTEND_URL:-${POSTIZ_URL:-http://localhost}}"

has_var() {
  grep -qE "^[[:space:]]*$1=[\"']?[^\"']+" "$ENV_FILE" 2>/dev/null
}

console_url() {
  case "$1" in
    x)                       echo "https://developer.x.com/en/portal/dashboard" ;;
    linkedin|linkedin-page)  echo "https://www.linkedin.com/developers/apps" ;;
    facebook|instagram|threads) echo "https://developers.facebook.com/apps" ;;
    youtube)                 echo "https://console.cloud.google.com/apis/credentials" ;;
    tiktok|tiktok-business)  echo "https://developers.tiktok.com/" ;;
    pinterest)               echo "https://developers.pinterest.com/apps/" ;;
    reddit)                  echo "https://www.reddit.com/prefs/apps" ;;
    discord)                 echo "https://discord.com/developers/applications" ;;
    slack)                   echo "https://api.slack.com/apps" ;;
    mastodon)                echo "https://mastodon.social/settings/applications" ;;
    tumblr)                  echo "https://www.tumblr.com/oauth/apps" ;;
    dribbble)                echo "https://dribbble.com/account/applications" ;;
    github)                  echo "https://github.com/settings/developers" ;;
    bluesky)                 echo "https://bsky.app/settings/app-passwords" ;;
    *)                       echo "" ;;
  esac
}

platform_vars() {
  case "$1" in
    x)                       echo "X_API_KEY X_API_SECRET" ;;
    linkedin|linkedin-page)  echo "LINKEDIN_CLIENT_ID LINKEDIN_CLIENT_SECRET" ;;
    facebook|instagram)      echo "FACEBOOK_APP_ID FACEBOOK_APP_SECRET" ;;
    threads)                 echo "THREADS_APP_ID THREADS_APP_SECRET" ;;
    youtube)                 echo "YOUTUBE_CLIENT_ID YOUTUBE_CLIENT_SECRET" ;;
    tiktok)                  echo "TIKTOK_CLIENT_ID TIKTOK_CLIENT_SECRET" ;;
    tiktok-business)         echo "TIKTOK_BUSINESS_CLIENT_ID TIKTOK_BUSINESS_CLIENT_SECRET" ;;
    pinterest)               echo "PINTEREST_CLIENT_ID PINTEREST_CLIENT_SECRET" ;;
    reddit)                  echo "REDDIT_CLIENT_ID REDDIT_CLIENT_SECRET" ;;
    discord)                 echo "DISCORD_CLIENT_ID DISCORD_CLIENT_SECRET DISCORD_BOT_TOKEN_ID" ;;
    slack)                   echo "SLACK_ID SLACK_SECRET SLACK_SIGNING_SECRET" ;;
    mastodon)                echo "MASTODON_URL MASTODON_CLIENT_ID MASTODON_CLIENT_SECRET" ;;
    tumblr)                  echo "TUMBLR_CLIENT_ID TUMBLR_CLIENT_SECRET" ;;
    dribbble)                echo "DRIBBBLE_CLIENT_ID DRIBBBLE_CLIENT_SECRET" ;;
    github)                  echo "GITHUB_CLIENT_ID GITHUB_CLIENT_SECRET" ;;
    bluesky)                 echo "" ;;
    *)                       echo "" ;;
  esac
}

echo "站点: ${SITE_NAME:-$slug}"
echo "env : ${ENV_FILE:-<未设置>}"
echo

opened=""
IFS=','
for p in ${PLATFORMS:-}; do
  p="$(echo "$p" | tr -d ' ')"
  [ -z "$p" ] && continue
  url="$(console_url "$p")"
  vars="$(platform_vars "$p")"

  echo "── $p ──"
  if [ -z "$vars" ]; then
    echo "  无需开发者应用；在 Postiz 里连接时填账号/App Password 即可。"
    [ -n "$url" ] && echo "  入口: $url"
  else
    echo "  后台: ${url:-<无>}"
    echo "  回调: ${FRONTEND_URL}/integrations/social/$p"
    echo "  变量:"
    for v in $vars; do
      if has_var "$v"; then
        echo "    [已填] $v"
      else
        echo "    [待填] $v"
      fi
    done
  fi
  echo

  case " $opened " in
    *" $url "*) ;;
    *) [ -n "$url" ] && opened="$opened $url" ;;
  esac
done
IFS=' '

if [ "${OPEN:-1}" = "1" ] && command -v open >/dev/null 2>&1; then
  for url in $opened; do
    open "$url"
    sleep 0.4
  done
  echo "已用默认浏览器打开 ${#opened} 个后台页面（可用 OPEN=0 只打印不打开）。"
else
  echo "未打开浏览器（OPEN=0）。"
fi

echo
echo "下一步：登录品牌官方账号 → 建应用 → 回调填上面每个平台的地址 → 把密钥填进 $ENV_FILE"
echo "填完运行: bash $SKILL_DIR/scripts/preflight.sh $slug"
