#!/usr/bin/env bash
# install.sh — 把框架 Weline_Ai 模块的 doc/ai/skills/（技能基础来源）安装到宿主技能目录。
#
# 模型：
#   源（source of truth）：<framework>/app/code/Weline/Ai/doc/ai/skills/<skill>/
#   安装位（installed）：  ~/.agents/skills/<skill>/
# 安装后 agent 直接读本地副本，**不再回源查找**；只有升级/新装时才重跑本脚本。
#
# 用法：
#   install.sh                # 全量安装/同步所有源技能
#   install.sh weline-opc     # 只装指定技能（可多参数）
#   install.sh --check        # 只报告漂移，不写文件（exit 1 = 有差异）
#   install.sh --uninstall weline-opc   # 删除本地安装副本（源不动）
#
# 环境变量：
#   WELINE_FRAMEWORK_ROOT  框架仓路径（默认自动探测，见 detect_framework_root）
#   AGENTS_SKILLS_HOME     安装根（默认 ~/.agents/skills）
set -euo pipefail

SKILLS_HOME="${AGENTS_SKILLS_HOME:-$HOME/.agents/skills}"
SRC_SUBPATH="app/code/Weline/Ai/doc/ai/skills"

log() { printf '[skill-install] %s\n' "$*"; }
die() { printf '[skill-install] ERROR: %s\n' "$*" >&2; exit 1; }

detect_framework_root() {
    if [[ -n "${WELINE_FRAMEWORK_ROOT:-}" ]]; then
        [[ -d "$WELINE_FRAMEWORK_ROOT/$SRC_SUBPATH" ]] || die "WELINE_FRAMEWORK_ROOT 无效: $WELINE_FRAMEWORK_ROOT"
        printf '%s' "$WELINE_FRAMEWORK_ROOT"; return
    fi
    # 常见候选：当前工作区向上找含 app/code/Weline/Ai 的 git 根
    local d="$PWD"
    while [[ "$d" != "/" ]]; do
        [[ -d "$d/$SRC_SUBPATH" ]] && { printf '%s' "$d"; return; }
        d="$(dirname "$d")"
    done
    # 兜底：本机已知框架仓
    for c in "$HOME/Project/Official/框架" "$HOME/Project/框架"; do
        [[ -d "$c/$SRC_SUBPATH" ]] && { printf '%s' "$c"; return; }
    done
    die "找不到框架技能源（${SRC_SUBPATH}）。设 WELINE_FRAMEWORK_ROOT=<框架仓路径>"
}

FRAMEWORK_ROOT="$(detect_framework_root)"
SRC_ROOT="$FRAMEWORK_ROOT/$SRC_SUBPATH"
SRC_GIT_REV="$(git -C "$FRAMEWORK_ROOT" rev-parse --short HEAD 2>/dev/null || echo unknown)"

MODE="install"; SKILLS=()
while [[ $# -gt 0 ]]; do
    case "$1" in
        --check) MODE="check"; shift ;;
        --uninstall) MODE="uninstall"; shift ;;
        -h|--help) sed -n '2,20p' "$0"; exit 0 ;;
        *) SKILLS+=("$1"); shift ;;
    esac
done

if [[ ${#SKILLS[@]} -eq 0 ]]; then
    while IFS= read -r d; do SKILLS+=("$(basename "$d")"); done \
        < <(find "$SRC_ROOT" -mindepth 1 -maxdepth 1 -type d | sort)
fi

[[ -d "$SKILLS_HOME" ]] || mkdir -p "$SKILLS_HOME"

manifest_for() { printf '%s/.skill-install.json' "$SKILLS_HOME/$1"; }

case "$MODE" in
check)
    drift=0
    for s in "${SKILLS[@]}"; do
        src="$SRC_ROOT/$s"; dst="$SKILLS_HOME/$s"
        [[ -d "$src" ]] || { log "SKIP ${s}（源不存在）"; continue; }
        if [[ ! -d "$dst" ]]; then log "MISSING ${s}（未安装）"; drift=1; continue; fi
        # 内容漂移：源有而本地缺/不同（本地独有资产不算漂移）
        n="$(diff -rq "$src" "$dst" 2>/dev/null | grep -cv "^Only in $dst" || true)"
        if [[ "$n" -eq 0 ]]; then log "OK      $s"; else log "DRIFT   $s ($n 处源→本地差异)"; drift=1; fi
    done
    exit "$drift" ;;
uninstall)
    for s in "${SKILLS[@]}"; do
        [[ -d "$SKILLS_HOME/$s" ]] || { log "SKIP ${s}（本地不存在）"; continue; }
        rm -rf "${SKILLS_HOME:?}/$s"
        log "REMOVED $s"
    done ;;
install)
    for s in "${SKILLS[@]}"; do
        src="$SRC_ROOT/$s"; dst="$SKILLS_HOME/$s"
        [[ -d "$src" ]] || { log "SKIP ${s}（源不存在）"; continue; }
        # rsync 无 --delete：保留本地独有资产（如 examples 图片）；要严格镜像用 --delete-extra 另议
        rsync -a --exclude='.skill-install.json' "$src/" "$dst/"
        cat > "$(manifest_for "$s")" <<EOF
{
  "skill": "$s",
  "source_root": "$SRC_ROOT",
  "framework_root": "$FRAMEWORK_ROOT",
  "framework_git_rev": "$SRC_GIT_REV",
  "installed_at": "$(date -u +%Y-%m-%dT%H:%M:%SZ)",
  "note": "installed copy — agent reads local files only; rerun install.sh to upgrade"
}
EOF
        log "INSTALLED $s → $dst"
    done ;;
esac
log "done (source: $SRC_ROOT @ $SRC_GIT_REV)"
