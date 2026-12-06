#!/usr/bin/env bash
# OPC 站点每日自动运营 · LaunchAgent 管理（install / uninstall / status / list）
#
# 用法:
#   install-site-daily-ops-launchd.sh install   --site <slug> [--time HH:MM] [--mode formal|simulate]
#                                               [--local-path <path>] [--dry-run] [--force]
#   install-site-daily-ops-launchd.sh uninstall --site <slug>
#   install-site-daily-ops-launchd.sh status    --site <slug>
#   install-site-daily-ops-launchd.sh list
#
# install 会：
#   1) 校验/更新 {site}/opc/daily-ops/config.json（--time/--mode 写入 config，单一事实源）
#   2) 同步 runner 到 ~/OPC/scripts/site-daily-ops.sh
#   3) 写 ~/Library/LaunchAgents/com.weline.opc.site-daily-ops.<slug>.plist 并 bootstrap
#   4) 更新运行时注册表 ~/OPC/sites/daily-ops-schedules.json
set -euo pipefail
export PATH="/opt/homebrew/bin:${HOME}/.local/bin:/usr/local/bin:/usr/bin:/bin:${PATH:-}"
export TZ="${TZ:-Asia/Shanghai}"

PLUGIN="${OPC_PLUGIN_ROOT:-$HOME/.cursor/plugins/local/my-opc-os}"
OPC_HOME="${OPC_HOME:-$HOME/OPC}"
RESOLVE_PY="$OPC_HOME/scripts/_opc_resolve_site_root.py"
CFG_PY="$PLUGIN/scripts/daily-ops-config.py"
RUNNER_SRC="$PLUGIN/scripts/site-daily-ops.sh"
RUNNER_DST="$OPC_HOME/scripts/site-daily-ops.sh"
LA_DIR="$HOME/Library/LaunchAgents"
REGISTRY="$OPC_HOME/sites/daily-ops-schedules.json"

CMD="${1:-help}"
[[ $# -gt 0 ]] && shift

SITE=""
LOCAL_PATH=""
TIME_OVERRIDE=""
MODE_OVERRIDE=""
DRY=0

die() { echo "[site-daily-ops-launchd] ERROR: $*" >&2; exit 2; }
info() { echo "[$(date -Iseconds)] [site-daily-ops-launchd] $*"; }

usage() {
  cat <<'USAGE'
OPC 站点每日自动运营 · LaunchAgent 管理
用法:
  install    --site <slug> [--time HH:MM] [--mode formal|simulate] [--local-path <path>] [--dry-run]
  uninstall  --site <slug>
  status     --site <slug>
  list
USAGE
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --site) [[ $# -ge 2 ]] || die "missing value for --site"; SITE="$2"; shift 2 ;;
    --local-path) [[ $# -ge 2 ]] || die "missing value for --local-path"; LOCAL_PATH="$2"; shift 2 ;;
    --time) [[ $# -ge 2 ]] || die "missing value for --time"; TIME_OVERRIDE="$2"; shift 2 ;;
    --mode) [[ $# -ge 2 ]] || die "missing value for --mode"; MODE_OVERRIDE="$2"; shift 2 ;;
    --dry-run) DRY=1; shift ;;
    --force) shift ;;
    -h|--help) usage; exit 0 ;;
    *) die "unknown arg: $1" ;;
  esac
done

resolve_site_root() {
  [[ -n "$SITE" ]] || die "--site is required"
  if [[ -n "$LOCAL_PATH" ]]; then
    [[ -d "$LOCAL_PATH" ]] || die "local-path not a dir: $LOCAL_PATH"
    printf '%s\n' "$LOCAL_PATH"
    return 0
  fi
  [[ -f "$RESOLVE_PY" ]] || die "site resolver missing: $RESOLVE_PY"
  python3 "$RESOLVE_PY" "$SITE" || die "cannot resolve site: $SITE"
}

read_cfg() {
  local config="$1"
  [[ -f "$config" ]] || die "missing config: $config
先按技能 opc-site-autopilot §2（A 段）建 config + playbook。"
  [[ -f "$CFG_PY" ]] || die "config helper missing: $CFG_PY"
  CFG_LINE="$(python3 "$CFG_PY" shell "$config" 2>/dev/null)" || die "cannot read config: $config"
  [[ -n "$CFG_LINE" ]] || die "cannot read config: $config（helper 输出为空）"
  IFS=$'\t' read -r SLUG CFG_SITE CFG_URL CFG_MODE HOUR MINUTE WEEKDAYS POSTS PAIN MIN_WORDS \
    PLAYBOOK WORKSPACE REPORT_DIR CFG_TZ <<<"$CFG_LINE"
  [[ -n "${SLUG:-}" && -n "${CFG_MODE:-}" ]] || die "config missing required fields: $config"
}

validate_time() {
  [[ "$1" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]] || die "--time must be HH:MM (00:00-23:59), got: $1"
}

update_config() {
  local config="$1" time="$2" mode="$3"
  python3 - "$config" "$time" "$mode" <<'PY'
import json, sys
from pathlib import Path

config, time_s, mode = sys.argv[1], sys.argv[2], sys.argv[3]
p = Path(config)
d = json.loads(p.read_text(encoding="utf-8"))
if time_s:
    hh, mm = time_s.split(":")
    d.setdefault("schedule", {})["hour"] = int(hh)
    d["schedule"]["minute"] = int(mm)
if mode:
    d["mode"] = mode
    if mode == "simulate":
        d.setdefault("authorization", {})["daily_blog_publish"] = False
p.write_text(json.dumps(d, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
print("config updated:", p)
PY
}

interval_xml() {
  local weekdays="$1" hour="$2" minute="$3"
  if [[ -z "$weekdays" || "$weekdays" == "1,2,3,4,5,6,7" ]]; then
    printf '  <key>StartCalendarInterval</key>\n  <dict>\n    <key>Hour</key>\n    <integer>%s</integer>\n    <key>Minute</key>\n    <integer>%s</integer>\n  </dict>\n' "$hour" "$minute"
  else
    printf '  <key>StartCalendarInterval</key>\n  <array>\n'
    local wd
    for wd in $(printf '%s' "$weekdays" | tr ',' ' '); do
      printf '    <dict>\n      <key>Weekday</key>\n      <integer>%s</integer>\n      <key>Hour</key>\n      <integer>%s</integer>\n      <key>Minute</key>\n      <integer>%s</integer>\n    </dict>\n' "$wd" "$hour" "$minute"
    done
    printf '  </array>\n'
  fi
}

registry_upsert() {
  local dry="$1" entry_json="$2" slug="$3"
  if [[ "$dry" == "1" ]]; then
    printf '%s\n' "$entry_json"
    return 0
  fi
  python3 - "$REGISTRY" "$slug" "$entry_json" <<'PY'
import json, sys
from datetime import datetime
from pathlib import Path

registry, slug, entry_json = sys.argv[1], sys.argv[2], sys.argv[3]
p = Path(registry)
p.parent.mkdir(parents=True, exist_ok=True)
doc = {"version": 1, "updated": None, "schedules": {}}
if p.is_file():
    try:
        doc = json.loads(p.read_text(encoding="utf-8"))
    except Exception:
        doc = {"version": 1, "schedules": {}}
doc.setdefault("schedules", {})[slug] = json.loads(entry_json)
doc["updated"] = datetime.now().astimezone().isoformat(timespec="seconds")
p.write_text(json.dumps(doc, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
print("registry updated:", p)
PY
}

registry_remove() {
  local slug="$1"
  [[ -f "$REGISTRY" ]] || return 0
  python3 - "$REGISTRY" "$slug" <<'PY'
import json, sys
from datetime import datetime
from pathlib import Path
p = Path(sys.argv[1])
slug = sys.argv[2]
try:
    doc = json.loads(p.read_text(encoding="utf-8"))
except Exception:
    raise SystemExit(0)
if slug in (doc.get("schedules") or {}):
    del doc["schedules"][slug]
    doc["updated"] = datetime.now().astimezone().isoformat(timespec="seconds")
    p.write_text(json.dumps(doc, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print("registry removed:", slug)
PY
}

case "$CMD" in
  help|-h|--help)
    usage
    exit 0
    ;;

  install)
    SITE_ROOT="$(resolve_site_root)"
    CONFIG="$SITE_ROOT/opc/daily-ops/config.json"

    if [[ -n "$TIME_OVERRIDE" || -n "$MODE_OVERRIDE" ]]; then
      [[ -n "$TIME_OVERRIDE" ]] && validate_time "$TIME_OVERRIDE"
      [[ -n "$MODE_OVERRIDE" && "$MODE_OVERRIDE" != "formal" && "$MODE_OVERRIDE" != "simulate" ]] \
        && die "--mode must be formal|simulate, got: $MODE_OVERRIDE"
      if [[ "$DRY" == "1" ]]; then
        info "dry-run: would update config --time ${TIME_OVERRIDE:-（不变）} --mode ${MODE_OVERRIDE:-（不变）}"
      else
        update_config "$CONFIG" "$TIME_OVERRIDE" "$MODE_OVERRIDE"
      fi
    fi

    read_cfg "$CONFIG"
    SYS_TZ="$(readlink /etc/localtime 2>/dev/null | sed 's#.*zoneinfo/##')"
    if [[ -n "$SYS_TZ" && -n "${CFG_TZ:-}" && "$SYS_TZ" != "$CFG_TZ" ]]; then
      info "WARN: 系统时区=$SYS_TZ 与 config.timezone=$CFG_TZ 不一致；launchd StartCalendarInterval 按系统时区触发"
    fi
    # dry-run 不写 config，但预览必须用覆盖后的值（与真实安装一致）
    if [[ "$DRY" == "1" ]]; then
      if [[ -n "$TIME_OVERRIDE" ]]; then
        IFS=: read -r HOUR MINUTE <<< "$TIME_OVERRIDE"
      fi
      if [[ -n "$MODE_OVERRIDE" ]]; then
        CFG_MODE="$MODE_OVERRIDE"
      fi
    fi
    PUBLISH_AUTH="$(python3 -c "import json,sys;d=json.load(open(sys.argv[1]));print(str((d.get('authorization') or {}).get('daily_blog_publish',False)).lower())" "$CONFIG" 2>/dev/null || echo false)"
    if [[ "$CFG_MODE" == "formal" && "$PUBLISH_AUTH" != "true" ]]; then
      info "WARN: mode=formal 但 config.authorization.daily_blog_publish=false → runner 只产草稿/不改站（fail-closed）"
    fi
    [[ -x "$RUNNER_SRC" || -f "$RUNNER_SRC" ]] || die "runner missing: $RUNNER_SRC"
    [[ -f "$SITE_ROOT/$PLAYBOOK" ]] || info "warn: site playbook missing: $SITE_ROOT/${PLAYBOOK}（agent 会 blocked，请先建）"

    LABEL="com.weline.opc.site-daily-ops.$SLUG"
    PLIST="$LA_DIR/$LABEL.plist"
    HHMM="$(printf '%02d:%02d' "$HOUR" "$MINUTE")"

    PLIST_BODY="$(cat <<EOF
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key>
  <string>${LABEL}</string>
  <key>ProgramArguments</key>
  <array>
    <string>/bin/bash</string>
    <string>${RUNNER_DST}</string>
    <string>--site</string>
    <string>${SLUG}</string>
    <string>--local-path</string>
    <string>${SITE_ROOT}</string>
  </array>
$(interval_xml "$WEEKDAYS" "$HOUR" "$MINUTE")
  <key>StandardOutPath</key>
  <string>${OPC_HOME}/logs/launchd-site-daily-ops-${SLUG}.out.log</string>
  <key>StandardErrorPath</key>
  <string>${OPC_HOME}/logs/launchd-site-daily-ops-${SLUG}.err.log</string>
  <key>EnvironmentVariables</key>
  <dict>
    <key>PATH</key>
    <string>${HOME}/.local/bin:/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin</string>
    <key>HOME</key>
    <string>${HOME}</string>
    <key>TZ</key>
    <string>${TZ}</string>
    <key>OPC_HOME</key>
    <string>${OPC_HOME}</string>
  </dict>
  <key>RunAtLoad</key>
  <false/>
</dict>
</plist>
EOF
)"

    ENTRY_JSON="$(python3 - "$SLUG" "$CFG_SITE" "$CFG_URL" "$HHMM" "$CFG_MODE" "$LABEL" \
      "$SITE_ROOT" "$CONFIG" "$SITE_ROOT/$PLAYBOOK" "$RUNNER_DST" "${CFG_TZ:-Asia/Shanghai}" <<'PY'
import json, sys
from datetime import datetime
slug, site, url, hhmm, mode, label, root, config, playbook, runner, tz = sys.argv[1:12]
print(json.dumps({
    "slug": slug,
    "site": site,
    "url": url,
    "time": hhmm,
    "timezone": tz,
    "mode": mode,
    "label": label,
    "local_path": root,
    "config": config,
    "playbook": playbook,
    "runner": runner,
    "installed_at": datetime.now().astimezone().isoformat(timespec="seconds"),
    "status": "installed",
}, ensure_ascii=False))
PY
)"

    if [[ "$DRY" == "1" ]]; then
      info "dry-run: plist would be written to $PLIST"
      printf '%s\n' "$PLIST_BODY"
      info "dry-run: registry entry would be:"
      registry_upsert 1 "$ENTRY_JSON" "$SLUG"
      exit 0
    fi

    mkdir -p "$LA_DIR" "$OPC_HOME/scripts" "$OPC_HOME/logs" "$(dirname "$REGISTRY")"
    cp "$RUNNER_SRC" "$RUNNER_DST"
    chmod +x "$RUNNER_DST" "$RUNNER_SRC" 2>/dev/null || true
    printf '%s\n' "$PLIST_BODY" > "$PLIST"
    chmod 644 "$PLIST"

    launchctl bootout "gui/$(id -u)/${LABEL}" 2>/dev/null || true
    launchctl bootstrap "gui/$(id -u)" "$PLIST" || die "launchctl bootstrap failed: $PLIST"
    launchctl enable "gui/$(id -u)/${LABEL}" 2>/dev/null || true
    registry_upsert 0 "$ENTRY_JSON" "$SLUG" >/dev/null

    info "installed: $LABEL @ $HHMM ($CFG_MODE)"
    info "plist:    $PLIST"
    info "runner:   $RUNNER_DST"
    info "config:   $CONFIG"
    info "playbook: $SITE_ROOT/$PLAYBOOK"
    info "registry: $REGISTRY"
    info "手动补跑: $RUNNER_DST --site $SLUG"
    info "试跑（不发布，先做）：$RUNNER_DST --site $SLUG --preflight && $RUNNER_DST --site $SLUG --dry-run"
    info "正式首轮（执行前须用户显式确认）: launchctl kickstart -k gui/$(id -u)/$LABEL"
    ;;

  uninstall)
    SITE_ROOT="$(resolve_site_root)"
    CONFIG="$SITE_ROOT/opc/daily-ops/config.json"
    if [[ -f "$CONFIG" ]]; then
      read_cfg "$CONFIG"
    else
      SLUG="$SITE"
      info "config missing; uninstall by --site=$SITE"
    fi
    LABEL="com.weline.opc.site-daily-ops.$SLUG"
    PLIST="$LA_DIR/$LABEL.plist"
    launchctl bootout "gui/$(id -u)/${LABEL}" 2>/dev/null || true
    rm -f "$PLIST"
    registry_remove "$SLUG"
    info "已移除排程；站内 config/playbook/opc 产物一律保留（审计留痕；不自动删内容）"
    info "uninstalled: $LABEL"
    ;;

  status)
    SITE_ROOT="$(resolve_site_root)"
    CONFIG="$SITE_ROOT/opc/daily-ops/config.json"
    read_cfg "$CONFIG"
    LABEL="com.weline.opc.site-daily-ops.$SLUG"
    PLIST="$LA_DIR/$LABEL.plist"
    echo "== $SLUG =="
    [[ -f "$CONFIG" ]] || die "missing config: $CONFIG"
    python3 "$CFG_PY" brief "$CONFIG" || die "cannot read config: $CONFIG"
    if [[ -f "$PLIST" ]]; then
      echo "plist: $PLIST"
    else
      echo "plist: MISSING（未安装，跑 install）"
    fi
    echo "-- launchctl --"
    LC_OUT="$(launchctl print "gui/$(id -u)/${LABEL}" 2>/dev/null | sed -n '1,15p' || true)"
    if [[ -n "$LC_OUT" ]]; then printf '%s\n' "$LC_OUT"; else echo "not loaded"; fi
    echo "-- today status --"
    TODAY_STATUS="$SITE_ROOT/opc/dispatch/daily-ops-$(date +%Y%m%d)/status.json"
    if [[ -f "$TODAY_STATUS" ]]; then
      python3 - "$TODAY_STATUS" <<'PY'
import json, sys
d = json.load(open(sys.argv[1], encoding="utf-8"))
print(f"run_complete={d.get('run_complete')} phases={d.get('phases')}")
print(f"pain_points={d.get('pain_points')} posts={d.get('posts_published')} gate={d.get('evidence_gate')}")
print(f"report={d.get('report_path')} updated={d.get('updated_at')}")
PY
    else
      echo "no status.json for today"
    fi
    echo "-- latest report --"
    REPORT_LIST="$(ls -t "$SITE_ROOT/${CFG_REPORT_DIR:-opc/reports}"/*-daily-ops.md 2>/dev/null | head -3 || true)"
    if [[ -n "$REPORT_LIST" ]]; then printf '%s\n' "$REPORT_LIST"; else echo "none"; fi
    ;;

  list)
    if [[ ! -f "$REGISTRY" ]]; then
      echo "no registry yet: $REGISTRY"
      exit 0
    fi
    python3 - "$REGISTRY" <<'PY'
import json, sys
d = json.load(open(sys.argv[1], encoding="utf-8"))
rows = d.get("schedules") or {}
if not rows:
    print("(empty)")
for slug, v in rows.items():
    print(f"{slug:20s} {v.get('time','?'):5s} {v.get('mode','?'):8s} {v.get('label','?')}  local_path={v.get('local_path','?')}")
PY
    ;;

  *)
    usage
    exit 2
    ;;
esac
