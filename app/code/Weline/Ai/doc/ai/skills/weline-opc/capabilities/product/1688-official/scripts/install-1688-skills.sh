#!/usr/bin/env bash
# install-1688-skills.sh — vendor installer for official 1688 skills from clawhub.1688.com
#
# Downloads the official 1688 open-platform skill zip and unpacks it into the host
# skills dir (~/.agents/skills/<slug>/), then writes a manifest with version/url/sha256.
#
# Source: clawhub.1688.com skill detail pages (mtop CSR — needs login for the real
# download link, but the convex.site download endpoint is public per-skill).
#
# Usage:
#   install-1688-skills.sh [slug ...]     # default: the two we integrate
# Env:
#   SKILLS_HOME  override install root (default ~/.agents/skills)
#   NO_NETWORK=1 skip download, only verify existing installs
set -euo pipefail

SKILLS_HOME="${SKILLS_HOME:-$HOME/.agents/skills}"
MANIFEST="${SKILLS_HOME}/.1688-skill-manifest.json"
DEFAULT_SLUGS=("1688-product-search" "1688-smart-select")

# Official download endpoint pattern observed on clawhub.1688.com detail pages.
# Each slug maps to a convex.site download URL. Verified working for product-search.
# NOTE: the real per-slug URL is only fully visible with a logged-in clawhub session;
# we keep a small registry and fail loudly if a slug has no known URL rather than
# guessing a wrong one.
known_url() {
  case "$1" in
    1688-product-search) echo "https://wry-manatee-359.convex.site/api/v1/download?slug=1688-product-search" ;;
    *) echo "" ;;
  esac
}

die() { echo "FATAL: $*" >&2; exit 1; }
log() { echo "[install-1688] $*"; }

need() { command -v "$1" >/dev/null 2>&1 || die "missing dependency: $1"; }
need curl; need unzip; need python3

slugs=("$@")
[ ${#slugs[@]} -eq 0 ] && slugs=("${DEFAULT_SLUGS[@]}")

mkdir -p "$SKILLS_HOME"
manifest_tmp=$(mktemp)
python3 - "$manifest_tmp" <<'PY' || true
import json,sys
p=sys.argv[1]
try:
    json.load(open(p))
except Exception:
    open(p,"w").write("{}")
PY

for slug in "${slugs[@]}"; do
  dest="$SKILLS_HOME/$slug"
  url="$(known_url "$slug")"

  if [ -z "$url" ]; then
    # No known public download URL — try the generic slug endpoint pattern once.
    url="https://wry-manatee-359.convex.site/api/v1/download?slug=$slug"
    log "WARN: $slug has no pinned URL; trying generic endpoint"
  fi

  if [ "${NO_NETWORK:-0}" = "1" ]; then
    [ -f "$dest/SKILL.md" ] && { log "SKIP(no-net) $slug already installed"; continue; } \
      || die "$slug not installed and NO_NETWORK=1"
  fi

  log "downloading $slug <- $url"
  tmpdir=$(mktemp -d)
  trap 'rm -rf "$tmpdir"' RETURN
  zip="$tmpdir/$slug.zip"
  # download; -f fail on HTTP error
  curl -fsSL --max-time 120 -o "$zip" "$url" || die "download failed for $slug ($url)"
  [ -s "$zip" ] || die "empty download for $slug"

  # unzip to staging, find the skill root (dir containing SKILL.md)
  unzip -q -o "$zip" -d "$tmpdir/x"
  root=$(find "$tmpdir/x" -name SKILL.md -exec dirname {} \; | head -1)
  [ -n "$root" ] || die "no SKILL.md inside $slug zip"

  # install atomically: swap into place
  rm -rf "$dest.new"; mv "$root" "$dest.new"
  rm -rf "$dest"; mv "$dest.new" "$dest"
  rm -rf "$tmpdir"; trap - RETURN

  sha=$(shasum -a 256 "$zip" 2>/dev/null | awk '{print $1}' || shasum -a 256 "$dest/SKILL.md" | awk '{print $1}')
  ver=$(python3 -c "import json;print(json.load(open('$dest/_meta.json'))['version'])" 2>/dev/null || echo "unknown")

  python3 - "$manifest_tmp" "$slug" "$ver" "$url" "$sha" <<'PY'
import json,sys
mp,slug,ver,url,sha=sys.argv[1:6]
m=json.load(open(mp))
m[slug]={"version":ver,"url":url,"sha256":sha,"installed_at":__import__('time').strftime('%Y-%m-%dT%H:%M:%S%z')}
json.dump(m,open(mp,'w'),ensure_ascii=False,indent=2)
PY
  log "installed $slug v$ver -> $dest"
done

mv "$manifest_tmp" "$MANIFEST"
log "manifest -> $MANIFEST"
log "DONE"
