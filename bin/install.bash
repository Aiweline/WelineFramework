#!/usr/bin/env bash
# 安装脚本只负责：安装 PHP 主版本（Linux 下编译到 extend/server/php；macOS 下用 Homebrew 安装 PHP 及扩展，依赖可控）、
# 将 extend/server/php/bin 与 extend/server/pgsql/bin 加入 PATH（Linux/Mac 写 shell 配置；Windows 由 install.bat 写用户 PATH），
# 然后交给 run.php 处理其余（php.ini、env、composer、setup 等）。所有系统安装后均配置好 php 与 pgsql 环境变量。
# SOLID：Windows 流程由 install.bat 独立处理；本脚本仅处理 Linux/macOS。
# 用法：由 install.sh 调用，或直接 bash bin/install.bash
# 兼容：Bash 3.2+（macOS 默认）、GNU/BSD grep、常见 Linux 发行版

set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
SERVER_DIR="$ROOT/extend/server"
PHP_SRC_CACHE="${PHP_SRC_CACHE:-$ROOT/var/tmp/php-src-cache}"
VALID_COMPONENTS="php pgsql mysql"

# 默认版本（weline.env 可覆盖）
INSTALL_PGSQL_VERSION="${INSTALL_PGSQL_VERSION:-16}"
INSTALL_MYSQL_VERSION="${INSTALL_MYSQL_VERSION:-8.0}"

# Linux root 安装时使用的项目用户，项目归属及 initdb 均用此用户
WELINE_USER="${WELINE_USER:-weline}"

WELINE_REPO_URL="${WELINE_REPO_URL:-https://gitee.com/aiweline/WelineFramework.git}"

usage() {
  echo "Usage: $0 [--path-only] [--rebuild-php] [--env-file FILE] [-f|--force] [-y|--yes] [-b BRANCH] [php] [pgsql] [mysql]"
  echo "  No args: install php and pgsql (default)."
  echo "  --path-only: only add extend/server/*/bin to PATH, do not download/install."
  echo "  --rebuild-php: on Linux, remove existing extend/server/php and recompile (e.g. to add missing extensions like xsl/brotli)."
  echo "  -f, --force: force reinstall even if env.php exists (will prompt for confirmation)."
  echo "  -y, --yes: when already installed, directly run setup:upgrade without prompting."
  echo "  --env-file FILE: load DB_* and installer settings from a custom env file."
  echo "  --link-system: create symlinks in /usr/local/bin (php, psql, w, weline) for system-wide use (uses sudo when needed)."
  echo "  -b BRANCH: when run.php is missing, clone this branch (default: master)."
  exit 0
}

# 解析参数（保留原始参数用于 root→weline 重执行）
ORIG_ARGS=("$@")
PATH_ONLY=false
REBUILD_PHP=false
BRANCH="master"
FORCE_INSTALL=false
AUTO_UPGRADE=false
LINK_SYSTEM=false
ENV_FILE_ARG=""
COMPONENTS=()
while [[ $# -gt 0 ]]; do
  case "$1" in
    -h|--help) usage ;;
    --path-only) PATH_ONLY=true; shift ;;
    --rebuild-php) REBUILD_PHP=true; shift ;;
    -f|--force) FORCE_INSTALL=true; shift ;;
    -y|--yes) AUTO_UPGRADE=true; shift ;;
    --env-file) [[ -n "${2:-}" ]] && { ENV_FILE_ARG="$2"; shift 2; } || { echo "--env-file requires a file path" >&2; exit 1; } ;;
    --env-file=*) ENV_FILE_ARG="${1#--env-file=}"; shift ;;
    --link-system) LINK_SYSTEM=true; shift ;;
    -b) [[ -n "${2:-}" ]] && { BRANCH="$2"; shift 2; } || shift ;;
    php|pgsql|mysql)
      if [[ " $VALID_COMPONENTS " == *" $1 "* ]]; then
        COMPONENTS+=("$1"); shift
      else
        shift
      fi
      ;;
    *) echo "Unknown component or option: $1" >&2; exit 1 ;;
  esac
done
# 无组件时默认安装 php 和 pgsql
[[ ${#COMPONENTS[@]} -eq 0 ]] && COMPONENTS=(php pgsql)

# 组件意图：mysql 路径跳过强制 pgsql；写入 INSTALL_DB_DRIVER 供 run.php 使用
WANT_MYSQL=false
WANT_PGSQL=false
for _c in "${COMPONENTS[@]}"; do
  [[ "$_c" == mysql ]] && WANT_MYSQL=true
  [[ "$_c" == pgsql ]] && WANT_PGSQL=true
done
unset _c

# 读取 weline.env 并检查配置完整性（与 Windows 一致）
WELINE_ENV_INCOMPLETE=false
ENV_FILE_PATH="$ROOT/weline.env"
if [[ -n "$ENV_FILE_ARG" ]]; then
  case "$ENV_FILE_ARG" in
    /*) ENV_FILE_PATH="$ENV_FILE_ARG" ;;
    [A-Za-z]:*) ENV_FILE_PATH="$ENV_FILE_ARG" ;;
    *) ENV_FILE_PATH="$ROOT/$ENV_FILE_ARG" ;;
  esac
  if [[ ! -f "$ENV_FILE_PATH" ]]; then
    echo "ERROR: env file not found: $ENV_FILE_PATH" >&2
    exit 1
  fi
  export WELINE_ENV_FILE="$ENV_FILE_ARG"
fi
if [[ -f "$ENV_FILE_PATH" ]]; then
  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ "$line" =~ ^[[:space:]]*# ]] && continue
    [[ -z "${line//[[:space:]]/}" ]] && continue
    if [[ "$line" =~ ^([A-Za-z_][A-Za-z0-9_]*)=(.*)$ ]]; then
      export "${BASH_REMATCH[1]}=${BASH_REMATCH[2]}"
    else
      WELINE_ENV_INCOMPLETE=true
    fi
  done < "$ENV_FILE_PATH"
fi
INSTALL_PGSQL_VERSION="${INSTALL_PGSQL_VERSION:-16}"
INSTALL_MYSQL_VERSION="${INSTALL_MYSQL_VERSION:-8.0}"
WELINE_USER="${WELINE_USER:-weline}"

# Upsert KEY=VALUE in project weline.env (idempotent).
upsert_weline_env() {
  local key="$1"
  local val="$2"
  local file="$ROOT/weline.env"
  touch "$file" 2>/dev/null || true
  if [[ ! -f "$file" ]]; then
    echo "${key}=${val}" > "$file" 2>/dev/null || return 1
    return 0
  fi
  if grep -qE "^${key}=" "$file" 2>/dev/null; then
    # Escape sed replacement carefully: val should be simple tokens (mysql/3306).
    sed -i.bak -E "s|^${key}=.*|${key}=${val}|" "$file" 2>/dev/null || \
      sed -i '' -E "s|^${key}=.*|${key}=${val}|" "$file" 2>/dev/null || true
  else
    printf '%s=%s\n' "$key" "$val" >> "$file"
  fi
  # Drop backup noise if present
  rm -f "${file}.bak" 2>/dev/null || true
}

# 从 composer.json 解析 PHP 主版本（兼容 GNU/BSD grep 与 bash 3.x）
get_php_version() {
  local c="$ROOT/composer.json"
  if [[ -f "$c" ]]; then
    local line
    line=$(grep '"php"' "$c" 2>/dev/null | head -1)
    if [[ -n "$line" ]] && [[ "$line" =~ ([0-9]+\.[0-9]+) ]]; then
      echo "${BASH_REMATCH[1]}"
      return
    fi
  fi
  echo "8.4"
}

# PHP 版本：与 Windows 一致，优先 weline.env 的 INSTALL_PHP_VERSION，否则从 composer.json 解析
PHP_VERSION="${INSTALL_PHP_VERSION:-$(get_php_version)}"
[[ "$PHP_VERSION" =~ ^([0-9]+\.[0-9]+) ]] && PHP_VERSION="${BASH_REMATCH[1]}"
mkdir -p "$SERVER_DIR"

# 安装前：weline.env 配置完整性检查（与 Windows 一致）
if [[ "$WELINE_ENV_INCOMPLETE" == true ]]; then
  printf '\033[31m警告: weline.env 存在格式错误（每行须为 KEY=VALUE 或 # 注释）。请检查后重试或选择继续使用默认配置。\033[0m\n'
  read -p "是否继续安装？(y/N) " -r
  [[ ! "$REPLY" =~ ^[yY] ]] && exit 1
fi

# 检测 OS（仅 Linux / Mac；Windows 请使用 bin\install.bat）
OS="$(uname -s)"
case "$OS" in
  Darwin)  PLATFORM="mac" ;;
  Linux)   PLATFORM="linux" ;;
  *)       echo "Unsupported OS: $OS. On Windows use: bin\\install.bat" >&2; exit 1 ;;
esac

# macOS：Homebrew 禁止以 root 运行，必须一开始就退出并提示
if [[ "$PLATFORM" == "mac" ]] && { [[ "${EUID:-$(id -u)}" -eq 0 ]] || [[ -n "${SUDO_UID:-}" ]]; }; then
  echo "ERROR: 请勿使用 sudo 执行安装。Homebrew 禁止以 root 运行。" >&2
  echo "  请以当前用户重新执行，例如：" >&2
  echo "  curl -fsSL https://gitee.com/aiweline/WelineFramework/raw/master/bin/bootstrap.sh | bash -s -- -b server-opt" >&2
  exit 1
fi

# 获取目标用户的 home 目录（安装后实际使用 PATH 的用户）
get_target_home() {
  if [[ "$PLATFORM" == "linux" ]] && [[ -n "${WELINE_USER:-}" ]] && getent passwd "$WELINE_USER" &>/dev/null; then
    getent passwd "$WELINE_USER" | cut -d: -f6
    return
  fi
  echo "${HOME:-}"
}

# 向 PATH 追加（置前，覆盖系统 php）；同时在本 shell 中生效；若需 sudo 写 profile.d 则自动调用
add_to_path() {
  local dir="$1"
  [[ ! -d "$dir" ]] && return
  export PATH="$dir:$PATH"
  local line="export PATH=\"$dir:\$PATH\""
  local target_home
  target_home="$(get_target_home)"
  [[ -z "$target_home" ]] && target_home="${HOME:-}"
  # Linux：优先写目标用户 home 下的 rc；Mac：当前用户
  local rc_files=()
  if [[ -n "$target_home" ]]; then
    rc_files=("$target_home/.bashrc" "$target_home/.profile" "$target_home/.bash_profile" "$target_home/.zshrc" "$target_home/.zprofile")
    [[ "$PLATFORM" == "mac" ]] && rc_files=("$target_home/.zshrc" "$target_home/.zprofile" "$target_home/.bash_profile" "$target_home/.bashrc")
  fi
  for f in "${rc_files[@]}"; do
    [[ -z "$f" ]] || [[ "$f" == /. ]] && continue
    if [[ ! -f "$f" ]]; then
      touch "$f" 2>/dev/null || run_privileged touch "$f" 2>/dev/null || continue
    fi
    if grep -qF "$dir" "$f" 2>/dev/null; then
      continue
    fi
    if { echo "" >> "$f" && echo "# WelineFramework install: $dir" >> "$f" && echo "$line" >> "$f"; } 2>/dev/null; then
      echo "Added to $f: $dir"
    else
      run_privileged bash -c "echo '' >> \"$f\" && echo '# WelineFramework install: $dir' >> \"$f\" && echo '$line' >> \"$f\"" 2>/dev/null && echo "Added to $f (sudo): $dir" || true
    fi
  done
}

# Linux：写入 /etc/profile.d/weline-path.sh，使项目 php/pgsql/bin/w 在登录 shell 中优先于系统
# 需 sudo，确保新终端、SSH、su - 等均使用项目安装的 php
add_to_profile_d() {
  [[ "$PLATFORM" != "linux" ]] && return
  local cmp="$SERVER_DIR"
  local ph="$SERVER_DIR/php/bin"
  local pg="$SERVER_DIR/pgsql/bin"
  local bn="$ROOT/bin"
  local content="# WelineFramework - prepend project php/pgsql/composer/w to PATH (written by install.bash)
# Ensures project PHP takes precedence over system PHP
"
  [[ -d "$cmp" ]] && content="${content}[ -d '$cmp' ] && export PATH='$cmp':\"\$PATH\"
"
  [[ -d "$ph" ]] && content="${content}[ -d '$ph' ] && export PATH='$ph':\"\$PATH\"
"
  [[ -d "$pg" ]] && content="${content}[ -d '$pg' ] && export PATH='$pg':\"\$PATH\"
"
  [[ -d "$bn" ]] && content="${content}[ -d '$bn' ] && export PATH='$bn':\"\$PATH\"
"
  if [[ ! -d "$cmp" ]] && [[ ! -d "$ph" ]] && [[ ! -d "$pg" ]] && [[ ! -d "$bn" ]]; then
    return
  fi
  if run_privileged tee /etc/profile.d/weline-path.sh >/dev/null <<< "$content"; then
    run_privileged chmod 644 /etc/profile.d/weline-path.sh 2>/dev/null || true
    echo "Added /etc/profile.d/weline-path.sh (system-wide, login shells)"
  fi
}

# 需 root 权限的操作统一通过 sudo 执行（含 root 运行时）
run_privileged() {
  if command -v sudo &>/dev/null; then
    sudo "$@"
    return $?
  fi
  if [[ "$(id -u)" -eq 0 ]]; then
    "$@"
    return $?
  fi
  echo "ERROR: sudo not found and current user is not root. Please install dependencies manually." >&2
  return 1
}

# 创建软链：无权限时自动用 sudo 重试（适用于目标在 /usr/bin、/usr/local/bin 等需提权的场景）
# 注意：src 必须为绝对路径；若用相对路径，链接会按“目标所在目录”解析，导致找不到文件
safe_ln_sf() {
  local src="$1"
  local dest="$2"
  # 若 src 为相对路径，基于当前目录转为绝对路径，避免链到 /usr/bin 等目录时解析错误
  [[ "$src" != /* ]] && src="$(cd "$(dirname "$src")" 2>/dev/null && pwd)/$(basename "$src")"
  if ln -sf "$src" "$dest" 2>/dev/null; then
    return 0
  fi
  echo "软链需要更高权限，使用 sudo 重试: ln -sf $src $dest"
  run_privileged ln -sf "$src" "$dest"
}

# 以 weline 用户执行（root 时用 sudo -u weline，非 root 则直接执行）
run_as_weline() {
  if [[ "$PLATFORM" != "linux" ]]; then
    "$@"
    return $?
  fi
  if [[ "$(id -u)" -eq 0 ]]; then
    run_privileged sudo -u "$WELINE_USER" env PATH="$PATH" "$@"
  else
    "$@"
  fi
}

# Linux root 安装时：确保 weline 用户存在并具有 sudo 权限
ensure_weline_user() {
  [[ "$PLATFORM" != "linux" ]] && return 0
  [[ "$(id -u)" -ne 0 ]] && return 0
  if id "$WELINE_USER" &>/dev/null; then
    echo "User $WELINE_USER already exists."
  else
  echo "Creating user $WELINE_USER (project owner, with sudo)..."
  run_privileged useradd -m -s /bin/bash "$WELINE_USER" || return 1
  if getent group wheel &>/dev/null; then
    run_privileged usermod -aG wheel "$WELINE_USER" 2>/dev/null || true
  fi
  if getent group sudo &>/dev/null; then
    run_privileged usermod -aG sudo "$WELINE_USER" 2>/dev/null || true
  fi
  echo "User $WELINE_USER created."
  echo ""
  if [[ -n "${WELINE_USER_PASSWORD:-}" ]]; then
    echo "正在为 $WELINE_USER 设置密码（来自 weline.env 或环境变量 WELINE_USER_PASSWORD）…"
    echo "$WELINE_USER:$WELINE_USER_PASSWORD" | run_privileged chpasswd || {
      echo "自动设置密码失败，请手动输入：" >&2
      run_privileged passwd "$WELINE_USER"
    }
  else
    echo "请为用户 $WELINE_USER 设置登录密码（用于 SSH、sudo 等）："
    run_privileged passwd "$WELINE_USER"
  fi
  fi
  # 配置 weline 免密 sudo，避免 apt/yum 非交互时等待密码导致脚本退出
  if ! run_privileged sudo -u "$WELINE_USER" sudo -n true 2>/dev/null; then
    echo "Configuring passwordless sudo for $WELINE_USER..."
    { echo "Defaults:$WELINE_USER !requiretty"; echo "$WELINE_USER ALL=(ALL) NOPASSWD: ALL"; } | run_privileged tee /etc/sudoers.d/weline >/dev/null
    run_privileged chmod 440 /etc/sudoers.d/weline
  fi
}

# Linux root 安装时：先创建 weline 用户，项目归属及 initdb 均用此用户
[[ "$PLATFORM" == "linux" ]] && ensure_weline_user

# 原则：任何时候都应由 weline 执行安装。root 仅做最小准备后立即切换为 weline 重执行
if [[ "$PLATFORM" == "linux" ]] && [[ "$(id -u)" -eq 0 ]] && [[ "${WELINE_AS_USER:-0}" != "1" ]]; then
  echo "Switching to user $WELINE_USER for all installation steps..."
  run_privileged chown -R "$WELINE_USER":"$WELINE_USER" "$ROOT" 2>/dev/null || true
  [[ -d "$ROOT/.git" ]] && run_privileged sudo -u "$WELINE_USER" git config --global --add safe.directory "$ROOT" 2>/dev/null || true
  # 透传 PHP 编译限流/低内存标志（否则 root→weline 后 WELINE_PHP_* 丢失，易 OOM）。
  # 必须 cd 到项目根：root 启动时 cwd 常为 /root，weline 无权 popd 回去会导致 make install 后脚本中断。
  exec sudo -u "$WELINE_USER" -H env \
    WELINE_AS_USER=1 \
    PATH="$PATH" \
    WELINE_PHP_MAKE_JOBS="${WELINE_PHP_MAKE_JOBS:-}" \
    WELINE_PHP_LOW_MEM="${WELINE_PHP_LOW_MEM:-}" \
    WELINE_PHP_REBUILD_ATTEMPTED="${WELINE_PHP_REBUILD_ATTEMPTED:-}" \
    WELINE_PHP_MYSQL_REBUILD_ATTEMPTED="${WELINE_PHP_MYSQL_REBUILD_ATTEMPTED:-}" \
    bash -c "cd \"$ROOT\" && exec bash \"$SCRIPT_DIR/install.bash\" \"\$@\"" -- "${ORIG_ARGS[@]}"
fi

if [[ "$PLATFORM" == "linux" ]] && [[ "$(id -un 2>/dev/null || true)" != "$WELINE_USER" ]]; then
  echo "ERROR: Linux install must run as $WELINE_USER. Run as root so the script can switch to $WELINE_USER, or switch user first." >&2
  exit 1
fi

# 确保 git 已安装（拉取代码时需要）；按平台自动安装
ensure_git_installed() {
  if command -v git &>/dev/null; then
    return 0
  fi
  echo "Git not found. Installing Git..."
  if [[ "$PLATFORM" == "mac" ]]; then
    if command -v brew &>/dev/null || [[ -x /opt/homebrew/bin/brew ]] || [[ -x /usr/local/bin/brew ]]; then
      ensure_brew_installed || return 1
      brew install git || return 1
    else
      echo "Installing Xcode Command Line Tools (includes Git)..."
      xcode-select --install 2>/dev/null || true
      local wait_clt=600
      echo "请在弹出的窗口中完成「命令行开发者工具」安装。安装完成后脚本将自动继续（最多等待 $((wait_clt/60)) 分钟）。"
      local waited=0
      while [[ $waited -lt $wait_clt ]]; do
        if xcode-select -p &>/dev/null && command -v git &>/dev/null; then
          echo "Xcode 命令行工具已就绪。"
          break
        fi
        sleep 10
        waited=$((waited + 10))
        printf "  已等待 %ds …\n" "$waited"
      done
      if ! command -v git &>/dev/null; then
        echo "ERROR: 等待超时，仍未检测到 Git。请完成安装后重新执行本脚本。" >&2
        return 1
      fi
    fi
  elif [[ "$PLATFORM" == "linux" ]]; then
    if [[ -f /etc/debian_version ]]; then
      run_apt_update_once && run_privileged apt-get install -y git || return 1
    elif [[ -f /etc/redhat-release ]]; then
      if command -v dnf &>/dev/null; then
        run_privileged dnf install -y git || return 1
      elif command -v yum &>/dev/null; then
        run_privileged yum install -y git || return 1
      else
        echo "ERROR: Neither dnf nor yum found. Install git manually." >&2
        return 1
      fi
    elif [[ -f /etc/os-release ]] && grep -qEi "suse|opensuse" /etc/os-release 2>/dev/null; then
      run_privileged zypper install -y git || return 1
    elif [[ -f /etc/alpine-release ]]; then
      run_privileged apk add --no-cache git || return 1
    else
      echo "ERROR: Unsupported Linux distro for auto Git install. Install git manually (apt/dnf/yum/zypper/apk)." >&2
      return 1
    fi
  else
    echo "ERROR: Unsupported platform for Git install: $PLATFORM" >&2
    return 1
  fi
  echo "Git installed."
  return 0
}

# Mac：确保 Homebrew 已安装（未安装则自动安装；需要 sudo 时会提示输入密码）
ensure_brew_installed() {
  if command -v brew &>/dev/null; then
    return 0
  fi
  # 安装后可能未加入当前 shell 的 PATH，先尝试常见路径
  if [[ -x /opt/homebrew/bin/brew ]]; then
    eval "$(/opt/homebrew/bin/brew shellenv)"
    return 0
  fi
  if [[ -x /usr/local/bin/brew ]]; then
    eval "$(/usr/local/bin/brew shellenv)"
    return 0
  fi
  if [[ "$EUID" -eq 0 ]] || [[ -n "${SUDO_UID:-}" ]]; then
    echo "ERROR: 请勿使用 sudo 执行安装。Homebrew 禁止以 root 运行，请以当前用户重新执行（需要权限时会提示输入密码）。" >&2
    return 1
  fi
  echo "Homebrew not found. Installing Homebrew (如需权限，请根据提示输入本机登录密码) ..."
  (unset NONINTERACTIVE; /bin/bash -c "$(curl -fsSL https://raw.githubusercontent.com/Homebrew/install/HEAD/install.sh)") || return 1
  # 安装完成后注入 PATH（Apple Silicon: /opt/homebrew，Intel: /usr/local）
  if [[ -x /opt/homebrew/bin/brew ]]; then
    eval "$(/opt/homebrew/bin/brew shellenv)"
  elif [[ -x /usr/local/bin/brew ]]; then
    eval "$(/usr/local/bin/brew shellenv)"
  else
    echo "ERROR: Homebrew install may have failed. Try: https://brew.sh" >&2
    return 1
  fi
}

# Mac：用 Homebrew 安装 PHP 及扩展（不自行编译，依赖由 brew 管理）
install_php_via_brew() {
  if [[ "${EUID:-$(id -u)}" -eq 0 ]] || [[ -n "${SUDO_UID:-}" ]]; then
    echo "ERROR: Homebrew 禁止以 root 运行，请以当前用户重新执行安装（不要用 sudo）。" >&2
    return 1
  fi
  ensure_brew_installed || return 1
  local formula="php"
  # 指定主版本时使用 php@8.4 等，便于与项目要求一致
  if [[ "$PHP_VERSION" == "8.4" ]]; then
    formula="php@8.4"
  elif [[ "$PHP_VERSION" == "8.3" ]]; then
    formula="php@8.3"
  fi
  echo "Installing PHP via Homebrew ($formula)..."
  brew install "$formula" || return 1
  local php_prefix
  php_prefix="$(brew --prefix "$formula" 2>/dev/null)"
  [[ -z "$php_prefix" ]] && php_prefix="$(brew --prefix php 2>/dev/null)"
  if [[ -n "$php_prefix" ]] && [[ -d "$php_prefix/bin" ]]; then
    add_to_path "$php_prefix/bin"
    echo "PHP (brew $formula) added to PATH: $php_prefix/bin"
    # 在 extend/server/php/bin 做软链，便于框架和 run.php 统一从该路径读取
    mkdir -p "$SERVER_DIR/php/bin"
    safe_ln_sf "$php_prefix/bin/php" "$SERVER_DIR/php/bin/php"
    [[ -x "$php_prefix/bin/php-fpm" ]] && safe_ln_sf "$php_prefix/bin/php-fpm" "$SERVER_DIR/php/bin/php-fpm" 2>/dev/null || true
    echo "Symlink: $SERVER_DIR/php/bin/php -> $php_prefix/bin/php"
  else
    echo "WARNING: Could not get brew PHP path. Ensure \`php\` is in your PATH." >&2
  fi
}

install_php_system_deps() {
  if [[ "$PLATFORM" == "linux" ]]; then
    if [[ -f /etc/debian_version ]]; then
      echo "Installing Linux build dependencies (apt)..."
      run_apt_update_once || true
      run_privileged apt-get install -y \
        build-essential autoconf libtool pkg-config bison re2c \
        libxml2-dev libssl-dev libcurl4-openssl-dev libsqlite3-dev \
        libzip-dev libpng-dev libjpeg-dev libfreetype6-dev libonig-dev libwebp-dev libavif-dev \
        libxslt1-dev libpq-dev libicu-dev zlib1g-dev libgd-dev libsodium-dev \
        libbrotli-dev libevent-dev libffi-dev
      return
    fi
    if [[ -f /etc/redhat-release ]]; then
      echo "Installing Linux build dependencies (dnf/yum)..."
      if command -v dnf &>/dev/null; then
        run_privileged dnf install -y \
          gcc gcc-c++ make autoconf libtool pkgconfig bison re2c \
          libxml2-devel openssl-devel libcurl-devel sqlite-devel \
          libzip-devel libpng-devel libjpeg-turbo-devel libwebp-devel freetype-devel \
          oniguruma-devel libxslt-devel postgresql-devel libicu-devel zlib-devel gd-devel libsodium-devel \
          brotli-devel libevent-devel libffi-devel
      elif command -v yum &>/dev/null; then
        run_privileged yum install -y \
          gcc gcc-c++ make autoconf libtool pkgconfig bison re2c \
          libxml2-devel openssl-devel libcurl-devel sqlite-devel \
          libzip-devel libpng-devel libjpeg-turbo-devel libwebp-devel freetype-devel \
          oniguruma-devel libxslt-devel postgresql-devel libicu-devel zlib-devel gd-devel libsodium-devel \
          brotli-devel libevent-devel libffi-devel
      else
        echo "ERROR: Neither dnf nor yum found. Please install PHP build dependencies manually." >&2
        return 1
      fi
      return
    fi
    echo "ERROR: Unsupported Linux distribution for auto dependency install. Install build deps manually." >&2
    return 1
  fi

  # Mac 不再在此安装依赖，PHP 由 install_php_via_brew 用 brew 安装
  echo "ERROR: Unsupported platform for dependency install: $PLATFORM" >&2
  return 1
}

# 查找 pg_config（优先 PATH，其次常见发行版路径，最后 find 全局搜索）
find_pg_config_bin() {
  export PATH="/usr/bin:/usr/local/bin:${PATH:-}"
  if command -v pg_config &>/dev/null; then
    command -v pg_config
    return 0
  fi
  local candidate
  local -a known_paths=(
    "/usr/lib/postgresql/${INSTALL_PGSQL_VERSION}/bin/pg_config"
    "/usr/pgsql-${INSTALL_PGSQL_VERSION}/bin/pg_config"
    "/usr/local/bin/pg_config"
    "/usr/bin/pg_config"
  )
  for candidate in "${known_paths[@]}"; do
    [[ -x "$candidate" ]] && { echo "$candidate"; return 0; }
  done
  for candidate in /usr/lib/postgresql/*/bin/pg_config /usr/pgsql-*/bin/pg_config; do
    [[ -x "$candidate" ]] && { echo "$candidate"; return 0; }
  done
  candidate="$(find /usr -name 'pg_config' -type f 2>/dev/null | head -1)"
  [[ -n "$candidate" && -x "$candidate" ]] && { echo "$candidate"; return 0; }
  return 1
}

# Linux: 若 PHP 编译包含 pgsql/pdo_pgsql，则自动检测并修复 libpq 构建依赖
ensure_pgsql_build_env_linux() {
  [[ "$PLATFORM" == "linux" ]] || return 0
  local -a configure_args=("$@")
  local needs_pgsql=0
  local arg
  for arg in "${configure_args[@]}"; do
    [[ "$arg" == "--with-pgsql" || "$arg" == "--with-pdo-pgsql" ]] && { needs_pgsql=1; break; }
  done
  [[ "$needs_pgsql" -eq 1 ]] || return 0

  local pg_config_bin=""
  pg_config_bin="$(find_pg_config_bin || true)"
  if [[ -z "$pg_config_bin" ]]; then
    echo "pg_config not found. Installing PostgreSQL development package for PHP build..."
    hash -r 2>/dev/null || true
    local installed=0
    if [[ -f /etc/debian_version ]]; then
      echo "Detected Debian/Ubuntu. Running: sudo apt-get install -y libpq-dev postgresql-client"
      run_apt_update_once || true
      if run_privileged apt-get install -y libpq-dev postgresql-client; then
        installed=1
      else
        echo "apt-get install failed (see above). Trying alternative package names..." >&2
        run_privileged apt-get install -y libpq5-dev 2>/dev/null && installed=1 || true
      fi
    elif [[ -f /etc/redhat-release ]] || [[ -f /etc/rocky-release ]] || [[ -f /etc/almalinux-release ]] || { [[ -f /etc/os-release ]] && grep -qE '^ID="?(centos|rhel|rocky|almalinux|alibaba|tencentos)' /etc/os-release 2>/dev/null; }; then
      echo "Detected RHEL/CentOS/Rocky. Running: sudo dnf/yum install -y postgresql-devel postgresql"
      if command -v dnf &>/dev/null; then
        run_privileged dnf install -y postgresql-devel postgresql && installed=1 || true
      elif command -v yum &>/dev/null; then
        run_privileged yum install -y postgresql-devel postgresql && installed=1 || true
      fi
    elif [[ -f /etc/alpine-release ]]; then
      echo "Detected Alpine. Running: sudo apk add postgresql-dev postgresql-client"
      run_privileged apk add --no-cache postgresql-dev postgresql-client && installed=1 || true
    elif [[ -f /etc/os-release ]] && grep -qE '^ID="?(opensuse|suse)' /etc/os-release 2>/dev/null; then
      echo "Detected OpenSUSE. Running: sudo zypper install -y postgresql-devel"
      run_privileged zypper install -y postgresql-devel postgresql-client && installed=1 || true
    else
      echo "Unknown Linux distro. Cannot auto-install. Checking /etc/os-release..." >&2
      [[ -f /etc/os-release ]] && grep -E '^ID=|^VERSION_ID=' /etc/os-release 2>/dev/null | head -5 >&2 || true
    fi
    hash -r 2>/dev/null || true
    pg_config_bin="$(find_pg_config_bin || true)"
    if [[ -z "$pg_config_bin" && "$installed" -eq 1 ]]; then
      echo "Package installed but pg_config still not found. Searching..." >&2
    fi
  fi

  if [[ -z "$pg_config_bin" ]]; then
    echo "ERROR: pg_config still not found after auto-install attempt." >&2
    echo "  Please run ONE of these commands manually, then re-run: bash bin/install.sh --rebuild-php" >&2
    echo "    Debian/Ubuntu:  sudo apt-get update && sudo apt-get install -y libpq-dev postgresql-client" >&2
    echo "    RHEL/CentOS:    sudo dnf install -y postgresql-devel postgresql" >&2
    echo "    Alpine:         sudo apk add postgresql-dev postgresql-client" >&2
    return 1
  fi

  export PATH="$(dirname "$pg_config_bin"):$PATH"
  local include_dir=""
  local lib_dir=""
  include_dir="$("$pg_config_bin" --includedir 2>/dev/null || true)"
  lib_dir="$("$pg_config_bin" --libdir 2>/dev/null || true)"

  [[ -z "${PGSQL_CFLAGS:-}" && -n "$include_dir" ]] && export PGSQL_CFLAGS="-I$include_dir"
  [[ -z "${PGSQL_LIBS:-}" && -n "$lib_dir" ]] && export PGSQL_LIBS="-L$lib_dir -lpq"

  local header_ok=0
  local lib_ok=0
  [[ -n "$include_dir" && -f "$include_dir/libpq-fe.h" ]] && header_ok=1
  if [[ -n "$lib_dir" ]]; then
    [[ -f "$lib_dir/libpq.so" || -f "$lib_dir/libpq.a" || -f "$lib_dir/libpq.dylib" ]] && lib_ok=1
    if [[ "$lib_ok" -eq 0 ]] && compgen -G "$lib_dir/libpq.so*" >/dev/null 2>&1; then
      lib_ok=1
    fi
  fi

  if [[ "$header_ok" -ne 1 || "$lib_ok" -ne 1 ]]; then
    echo "ERROR: libpq dev files incomplete for PHP build." >&2
    echo "  pg_config: $pg_config_bin" >&2
    echo "  include: ${include_dir:-<empty>}" >&2
    echo "  lib:     ${lib_dir:-<empty>}" >&2
    echo "  Please install PostgreSQL development headers/libraries and retry." >&2
    return 1
  fi

  echo "Detected PostgreSQL build env: pg_config=$pg_config_bin"
  echo "  PGSQL_CFLAGS=${PGSQL_CFLAGS:-<empty>}"
  echo "  PGSQL_LIBS=${PGSQL_LIBS:-<empty>}"
  return 0
}

# 校验是否为有效 gzip 压缩包（避免 404 的 HTML 或损坏文件被当缓存使用）
is_valid_gzip_tarball() {
  local f="$1"
  [[ -f "$f" ]] || return 1
  gzip -t "$f" 2>/dev/null || return 1
  tar -tzf "$f" >/dev/null 2>&1 || return 1
  return 0
}

# composer.json 的 "php": "^8.4.27" 只约束最低补丁。低于该补丁的缓存不能当可用源。
php_patch_floor() {
  local c="$ROOT/composer.json"
  local line=""
  [[ -f "$c" ]] || { echo 0; return; }
  line=$(grep -E '"php"[[:space:]]*:' "$c" 2>/dev/null | head -1)
  if [[ "$line" =~ ([0-9]+)\.([0-9]+)\.([0-9]+) ]] && [[ "${BASH_REMATCH[1]}.${BASH_REMATCH[2]}" == "$PHP_VERSION" ]]; then
    echo "${BASH_REMATCH[3]}"
    return
  fi
  echo 0
}

php_patch_candidates() {
  local floor p
  floor="$(php_patch_floor)"
  [[ "$floor" =~ ^[0-9]+$ ]] || floor=0
  for ((p=60; p>=floor; p--)); do
    printf '%s\n' "$p"
  done
}

download_php_source() {
  local tarball="$1"
  local found=""
  local used_cache=""
  mkdir -p "$PHP_SRC_CACHE"
  # 从高补丁往下找，且不低于 composer.json 写明的最低补丁；使用前必须校验，无效则删除并重新下载
  while IFS= read -r p; do
    local ver="${PHP_VERSION}.${p}"
    local cache_file="$PHP_SRC_CACHE/php-${ver}.tar.gz"
    if [[ -f "$cache_file" ]]; then
      if is_valid_gzip_tarball "$cache_file"; then
        echo "Using cached php-src version: $ver"
        cp -f "$cache_file" "$tarball"
        found="$ver"
        used_cache=1
        break
      else
        echo "Cached file invalid or corrupted, removing: $cache_file"
        rm -f "$cache_file"
      fi
    fi
  done < <(php_patch_candidates)
  if [[ -n "$found" ]]; then
    return 0
  fi
  local base="https://www.php.net"
  local connect_timeout="${PHP_CONNECT_TIMEOUT:-15}"
  local max_time="${PHP_DOWNLOAD_TIMEOUT:-120}"
  while IFS= read -r p; do
    local ver="${PHP_VERSION}.${p}"
    local cache_file="$PHP_SRC_CACHE/php-${ver}.tar.gz"
    local url="${base}/distributions/php-${ver}.tar.gz"
    echo "Trying PHP source ${ver} ..."
    if command -v curl &>/dev/null; then
      if curl -L -f -s -o "$tarball" --connect-timeout "$connect_timeout" --max-time "$max_time" "$url"; then
        if is_valid_gzip_tarball "$tarball"; then
          cp -f "$tarball" "$cache_file"
          found="$ver"
          break
        fi
      fi
    elif command -v wget &>/dev/null; then
      if wget -q -O "$tarball" --connect-timeout="$connect_timeout" --timeout="$max_time" "$url"; then
        if is_valid_gzip_tarball "$tarball"; then
          cp -f "$tarball" "$cache_file"
          found="$ver"
          break
        fi
      fi
    else
      echo "ERROR: curl or wget is required to download php-src." >&2
      return 1
    fi
  done < <(php_patch_candidates)

  if [[ -z "$found" ]]; then
    echo "下载失败，请开启 VPN 或检查网络后重试。" >&2
    return 1
  fi
  [[ -z "$used_cache" ]] && echo "Downloaded php-src version: $found"
  return 0
}

# 从 composer.json 与 Weline Framework requirements.php 动态收集所需 PHP 扩展（去重、小写）
get_required_php_extensions() {
  local exts=""
  if [[ -f "$ROOT/composer.json" ]]; then
    exts=$(grep -oE '"ext-[a-zA-Z0-9_-]+"' "$ROOT/composer.json" 2>/dev/null | sed 's/"ext-//;s/"//g' | tr '[:upper:]' '[:lower:]' | tr '\n' ' ')
  fi
  local req="$ROOT/app/code/Weline/Framework/Env/env/requirements.php"
  if [[ -f "$req" ]]; then
    local fw
    # 只收数组元素，排除键名 'extensions' / 'recommended_extensions' 等被 sed 扫进列表。
    fw=$(sed -n "/'extensions'[[:space:]]*=>[[:space:]]*\[/,/],/p" "$req" 2>/dev/null \
      | grep -oE "'[A-Za-z0-9_]+'" | tr -d "'" | tr '[:upper:]' '[:lower:]' \
      | grep -Ev '^(extensions|recommended_extensions)$' | tr '\n' ' ')
    exts="$exts $fw"
  fi
  # WLS/多进程：即便 requirements 只列了 PDO 等必需项，Linux 编译也必须带上 pcntl（及 opcache）。
  # 否则「有 requirements 就不走下方默认集」会导致 configure 丢掉 --enable-pcntl，server:start 无法 fork。
  # sodium：Mail 管理凭据 / Gateway 包签名硬依赖；漏编会导致线上「扩展不可用」而非可降级提示。
  # brotli：FPC html-disk / Nginx 只认 index.html.br；PECL 扩展（非 configure 内置），安装后必装。
  # event：Linux/macOS WLS auto→Direct 硬依赖（PECL）；ffi：Direct 共享监听 FD 交接（configure --with-ffi）。
  exts="$exts pcntl opcache sodium"
  exts="$exts brotli event ffi"
  # 去重、排序、每行一个
  echo "$exts" | tr ' ' '\n' | grep -v '^$' | sort -u
}

# 根据扩展名输出 PHP configure 选项（每行一个）；不支持的扩展跳过
get_php_configure_flags_for_extensions() {
  local exts
  exts=$(get_required_php_extensions)
  # 无 composer/requirements 时使用默认扩展集，保证框架与 composer 可运行
  [[ -z "$exts" ]] && exts="bcmath curl exif fileinfo gd iconv intl json libxml dom simplexml mbstring opcache pcntl pdo pgsql sockets sqlite3 zip xsl zlib sodium"
  # mysql 组件 / INSTALL_DB_DRIVER=mysql：必须编入 pdo_mysql（mysqlnd，无需客户端开发库）
  local want_mysql_ext=0
  if [[ "${WANT_MYSQL:-false}" == true ]] \
    || [[ "$(echo "${INSTALL_DB_DRIVER:-${DB_TYPE:-}}" | tr '[:upper:]' '[:lower:]')" =~ ^(mysql|mariadb)$ ]]; then
    want_mysql_ext=1
    echo "$exts" | grep -qiw mysql || exts="$exts mysql"
  fi
  local seen_pdo=0 seen_libxml=0 seen_mysql=0
  local ext
  for ext in $exts; do
    case "$ext" in
      bcmath)     echo "--enable-bcmath" ;;
      curl)       echo "--with-curl" ;;
      exif)       echo "--enable-exif" ;;
      fileinfo)   echo "--enable-fileinfo" ;;
      gd)
        # 只编 --enable-gd 时 GD 没有 jpeg/webp/avif codec：imagecreatefromjpeg() 变成未定义函数，
        # /media/image 缩略图直接 500。webp 需要 libwebp 头文件，avif 需要 libavif >= 0.9.1 头文件，
        # 缺头时对应 codec 不编，其余照常。
        # 必须一行一个 configure 参数：调用方按行收集，多参数写成一行会被当成单个 feature name。
        echo "--enable-gd"
        echo "--with-jpeg"
        if [[ -f /usr/include/webp/encode.h || -f /usr/local/include/webp/encode.h ]]; then
          echo "--with-webp"
        fi
        if [[ -f /usr/include/avif/avif.h || -f /usr/local/include/avif/avif.h ]]; then
          echo "--with-avif"
        fi
        ;;
      iconv)      echo "--with-iconv" ;;
      intl)       echo "--enable-intl" ;;
      json)       ;;  # PHP 8 内置
      libxml|dom|simplexml)
        [[ $seen_libxml -eq 0 ]] && { echo "--with-libxml"; seen_libxml=1; } ;;
      mbstring)   echo "--enable-mbstring" ;;
      opcache)    echo "--enable-opcache" ;;
      pcntl)      echo "--enable-pcntl" ;;
      sockets)    echo "--enable-sockets" ;;
      sodium)     echo "--with-sodium" ;;
      ffi)        echo "--with-ffi" ;;
      event|brotli) ;; # PECL：install_php 后 ensure_* 必装
      pdo)
        if [[ $seen_pdo -eq 0 ]]; then
          echo "--with-pdo-pgsql"
          echo "--with-pdo-sqlite"
          [[ $want_mysql_ext -eq 1 ]] && echo "--with-pdo-mysql=mysqlnd"
          seen_pdo=1
        fi
        ;;
      mysql|mysqli|pdo_mysql)
        if [[ $seen_mysql -eq 0 ]]; then
          echo "--with-pdo-mysql=mysqlnd"
          echo "--with-mysqli=mysqlnd"
          seen_mysql=1
        fi
        ;;
      pgsql)      echo "--with-pgsql" ;;
      sqlite3)    echo "--with-sqlite3" ;;
      zip)        echo "--with-zip" ;;
      xsl)        echo "--with-xsl" ;;
      zlib)       echo "--with-zlib" ;;
      *)          ;;
    esac
  done
  # 即使 get_required 未列出 mysql，组件为 mysql 时仍强制编入
  if [[ $want_mysql_ext -eq 1 ]] && [[ $seen_mysql -eq 0 ]] && [[ $seen_pdo -eq 0 ]]; then
    echo "--with-pdo-mysql=mysqlnd"
    echo "--with-mysqli=mysqlnd"
  elif [[ $want_mysql_ext -eq 1 ]] && [[ $seen_mysql -eq 0 ]]; then
    echo "--with-pdo-mysql=mysqlnd"
    echo "--with-mysqli=mysqlnd"
  fi
}

install_php_from_source() {
  local dest="$1"
  local build_root="$ROOT/var/tmp/php-build-${PHP_VERSION}-$$"
  local tarball="$build_root/php-src.tar.gz"
  mkdir -p "$build_root"

  if ! download_php_source "$tarball"; then
    rm -rf "$build_root"
    return 1
  fi

  echo "Extracting php-src ..."
  if ! tar -xzf "$tarball" -C "$build_root"; then
    echo "ERROR: php-src extract failed (invalid or corrupted tarball). Removing bad cache for this version." >&2
    rm -rf "$build_root"
    rm -f "$PHP_SRC_CACHE"/php-"${PHP_VERSION}".*.tar.gz
    return 1
  fi
  local src_dir
  src_dir=$(find "$build_root" -maxdepth 1 -type d -name "php-${PHP_VERSION}.*" | head -1)
  if [[ -z "$src_dir" ]]; then
    src_dir=$(find "$build_root" -maxdepth 1 -type d -name "php-*" | head -1)
  fi
  if [[ -z "$src_dir" ]]; then
    echo "ERROR: php-src extract failed (no php-* directory found)." >&2
    rm -rf "$build_root"
    rm -f "$PHP_SRC_CACHE"/php-"${PHP_VERSION}".*.tar.gz
    return 1
  fi

  local jobs
  jobs=$(nproc 2>/dev/null || sysctl -n hw.ncpu 2>/dev/null || echo 2)
  # FFI/opcache JIT 并行编译易 OOM 小内存 VPS；硬依赖 --with-ffi 时失败=整次安装失败，故限流。
  if [[ -n "${WELINE_PHP_MAKE_JOBS:-}" ]] && [[ "${WELINE_PHP_MAKE_JOBS}" =~ ^[0-9]+$ ]]; then
    jobs="$WELINE_PHP_MAKE_JOBS"
  elif (( jobs > 2 )); then
    jobs=2
  fi
  echo "PHP make -j${jobs} (cap 2 unless WELINE_PHP_MAKE_JOBS set)"

  mkdir -p "$dest"
  pushd "$src_dir" >/dev/null

  local brew_prefix=""
  if [[ "$PLATFORM" == "mac" ]]; then
    ensure_brew_installed || { popd >/dev/null; return 1; }
    brew_prefix="$(brew --prefix)"
    export PATH="$brew_prefix/bin:$brew_prefix/opt/libpq/bin:$PATH"
    # 包含 icu4c、libzip、oniguruma、libsodium 等 opt 公式的 pkgconfig，便于 configure 一次性找到所有依赖
    brew list libsodium &>/dev/null || brew install libsodium || true
    export PKG_CONFIG_PATH="$brew_prefix/lib/pkgconfig:$brew_prefix/opt/icu4c/lib/pkgconfig:$brew_prefix/opt/libzip/lib/pkgconfig:$brew_prefix/opt/oniguruma/lib/pkgconfig:$brew_prefix/opt/libsodium/lib/pkgconfig:${PKG_CONFIG_PATH:-}"
    export CPPFLAGS="-I$brew_prefix/include -I$brew_prefix/opt/icu4c/include -I$brew_prefix/opt/libpq/include -I$brew_prefix/opt/libsodium/include ${CPPFLAGS:-}"
    export LDFLAGS="-L$brew_prefix/lib -L$brew_prefix/opt/icu4c/lib -L$brew_prefix/opt/libpq/lib -L$brew_prefix/opt/libsodium/lib ${LDFLAGS:-}"
  fi

  # 基础选项 + 根据框架与 composer 所需扩展动态生成的 configure 选项
  local -a conf
  conf=(
    "./configure"
    "--prefix=$dest"
    "--with-config-file-path=$dest"
    "--with-config-file-scan-dir=$dest/conf.d"
    "--with-zlib"
    "--with-openssl"
  )
  local required_exts
  required_exts=$(get_required_php_extensions)
  echo "PHP extensions required by framework/composer: ${required_exts:-（使用默认）}"
  while IFS= read -r flag; do
    [[ -n "$flag" ]] && conf+=("$flag")
  done < <(get_php_configure_flags_for_extensions)
  # 固定编译进 PHP：xsl、exif、fileinfo（composer 与框架必需要求）
  conf+=("--with-xsl")
  conf+=("--enable-exif")
  conf+=("--enable-fileinfo")

  if [[ "$PLATFORM" == "mac" && -n "$brew_prefix" ]]; then
    conf+=(
      "--with-openssl=$brew_prefix/opt/openssl"
      "--with-curl=$brew_prefix/opt/curl"
      "--with-zlib=$brew_prefix/opt/zlib"
      "--with-libxml=$brew_prefix/opt/libxml2"
      "--with-xsl=$brew_prefix/opt/libxslt"
      "--with-iconv=$brew_prefix/opt/libiconv"
      "--with-libzip=$brew_prefix/opt/libzip"
      "--with-onig=$brew_prefix/opt/oniguruma"
      "--with-pgsql=$brew_prefix/opt/libpq"
      "--with-sodium=$brew_prefix/opt/libsodium"
    )
  fi

  if [[ "$PLATFORM" != "mac" ]]; then
    if command -v pkg-config &>/dev/null && pkg-config --exists libzip 2>/dev/null; then
      conf+=("--with-zip")
    else
      echo "libzip not found; building PHP without zip extension."
    fi
  fi

  if [[ "$PLATFORM" == "linux" ]]; then
    if ! ensure_pgsql_build_env_linux "${conf[@]}"; then
      popd >/dev/null
      rm -rf "$build_root"
      return 1
    fi
  fi

  # 小内存机：WELINE_PHP_LOW_MEM=1 须在 configure 前设 CFLAGS，make 时再覆盖（防 Makefile 写死 -O2）。
  local make_extra=()
  if [[ "${WELINE_PHP_LOW_MEM:-0}" == "1" ]]; then
    export CFLAGS="${CFLAGS:-} -O0 -g0"
    export CXXFLAGS="${CXXFLAGS:-} -O0 -g0"
    make_extra+=(CFLAGS="-O0 -g0" CXXFLAGS="-O0 -g0")
    echo "WELINE_PHP_LOW_MEM=1: configure+make use -O0 -g0"
  fi
  echo "Configuring php-src ..."
  if [[ "$PLATFORM" == "mac" && -n "$brew_prefix" ]]; then
    (
      export PATH="$brew_prefix/bin:$brew_prefix/opt/libpq/bin:$PATH"
      export PKG_CONFIG_PATH="$brew_prefix/lib/pkgconfig:$brew_prefix/opt/icu4c/lib/pkgconfig:$brew_prefix/opt/libzip/lib/pkgconfig:$brew_prefix/opt/oniguruma/lib/pkgconfig:$brew_prefix/opt/libsodium/lib/pkgconfig:${PKG_CONFIG_PATH:-}"
      export CPPFLAGS="-I$brew_prefix/include -I$brew_prefix/opt/icu4c/include -I$brew_prefix/opt/libpq/include -I$brew_prefix/opt/libsodium/include ${CPPFLAGS:-}"
      export LDFLAGS="-L$brew_prefix/lib -L$brew_prefix/opt/icu4c/lib -L$brew_prefix/opt/libpq/lib -L$brew_prefix/opt/libsodium/lib ${LDFLAGS:-}"
      # 显式指定 ICU，避免 configure 报 icu-uc/icu-io/icu-i18n not found
      export ICU_CFLAGS="-I$brew_prefix/opt/icu4c/include"
      export ICU_LIBS="-L$brew_prefix/opt/icu4c/lib -licuuc -licui18n -licudata"
      # 显式指定 libpq，避免 configure 报 Cannot find libpq-fe.h or pq library
      export PGSQL_CFLAGS="-I$brew_prefix/opt/libpq/include"
      export PGSQL_LIBS="-L$brew_prefix/opt/libpq/lib -lpq"
      "${conf[@]}"
    )
  else
    "${conf[@]}"
  fi
  echo "Building php-src (jobs=$jobs) ..."
  # OOM killer 会把 make 标成 Killed；禁止继续 make install（会装出缺 FFI 的残缺树）。
  if ! make -j"$jobs" "${make_extra[@]}"; then
    echo "ERROR: php-src make failed (exit=$?). Often OOM on opcache JIT — add swap, set WELINE_PHP_MAKE_JOBS=1 WELINE_PHP_LOW_MEM=1, stop WLS, retry." >&2
    popd >/dev/null || true
    return 1
  fi
  echo "Installing php to $dest ..."
  if ! make install "${make_extra[@]}"; then
    echo "ERROR: php-src make install failed." >&2
    popd >/dev/null || true
    return 1
  fi

  popd >/dev/null || true
  rm -rf "$build_root"

  # php-src 的 make install 不会创建 --with-config-file-scan-dir 目录。
  # 缺了 conf.d，brotli/event/opcache 的 ini 就无处写入，PECL 扩展装完也加载不到。
  mkdir -p "$dest/conf.d" || return 1

  # 目录同样带执行位：验证必须排除目录（<prefix>/php/ 是 PEAR man 目录），
  # 否则二进制根本没装上也会误判成功。
  if { [[ ! -x "$dest/bin/php" ]] || [[ -d "$dest/bin/php" ]]; } && { [[ ! -x "$dest/php" ]] || [[ -d "$dest/php" ]]; }; then
    echo "ERROR: PHP install verification failed at $dest." >&2
    return 1
  fi
  echo "PHP installed to $dest."
  return 0
}

# 从已安装的 php 可执行文件获取主次版本（如 8.4.16 -> 8.4），与 Windows install.bat 逻辑一致
get_installed_php_major_minor() {
  local exe="$1"
  [[ -z "$exe" ]] || [[ ! -f "$exe" ]] && echo "" && return
  local out
  out=$("$exe" -v 2>/dev/null) || true
  if [[ "$out" =~ PHP[^0-9]*([0-9]+\.[0-9]+) ]]; then
    echo "${BASH_REMATCH[1]}"
  else
    echo ""
  fi
}


# 把环境依赖写进当前 PHP 真正会读的 ini（opcache / brotli / event / ffi）
optimize_env_php_ini() {
  local php_bin="$1"
  local script="$ROOT/setup/server_installer/optimize_env_php_ini.php"
  [[ -z "$php_bin" || ! -x "$php_bin" || ! -f "$script" ]] && return 0
  echo "Optimizing env dependency ini for $php_bin ..."
  if ! "$php_bin" -d opcache.enable=0 -d opcache.enable_cli=0 "$script"; then
    echo "WARNING: env dependency ini optimize did not fully apply for $php_bin" >&2
    return 1
  fi
  return 0
}

# 配置 WLS 自带 PHP 的 php.ini：启用框架扩展声明、清空运行所需 disable_functions
configure_wls_php_ini() {
  local php_home="$1"
  local php_bin=""
  [[ -x "$php_home/bin/php" && ! -d "$php_home/bin/php" ]] && php_bin="$php_home/bin/php"
  [[ -z "$php_bin" && -x "$php_home/php" && ! -d "$php_home/php" ]] && php_bin="$php_home/php"
  [[ -z "$php_bin" ]] && return 0
  local bootstrap="$ROOT/setup/server_installer/bootstrap_php_ini.php"
  if [[ -f "$bootstrap" ]]; then
    echo "Configuring WLS PHP ini (extensions + disable_functions) at $php_home ..."
    "$php_bin" -d opcache.enable=0 -d opcache.enable_cli=0 "$bootstrap" || {
      echo "WARNING: configure_wls_php_ini via bootstrap_php_ini failed" >&2
    }
    optimize_env_php_ini "$php_bin" || true
    return 0
  fi
  local cfg="$ROOT/setup/server_installer/ConfigurePhpIni.php"
  if [[ -f "$cfg" ]]; then
    echo "Configuring WLS PHP ini via ConfigurePhpIni at $php_home ..."
    "$php_bin" -r 'require $argv[1]; (new ConfigurePhpIni($argv[2], $argv[3]))->apply([]);' \
      "$cfg" "$ROOT" "$php_home" || echo "WARNING: ConfigurePhpIni apply failed" >&2
    optimize_env_php_ini "$php_bin" || true
  fi
  return 0
}

# FPC html-disk 必装：用当前 PHP 的 phpize 编入 PECL brotli；失败阻断安装。
ensure_brotli_extension() {
  local php_bin="$1"
  [[ -z "$php_bin" ]] || [[ ! -x "$php_bin" ]] && return 1
  if "$php_bin" -m 2>/dev/null | grep -qxi '^brotli$' \
    && "$php_bin" -r 'exit(function_exists("brotli_compress") && function_exists("brotli_uncompress") ? 0 : 1);' 2>/dev/null; then
    echo "brotli extension already loaded on $php_bin"
    return 0
  fi
  # 契约目录是 Framework/Env/env/script。旧 checkout 可能仍在小写 env/env/script。
  local script="$ROOT/app/code/Weline/Framework/Env/env/script/install_brotli_extension.php"
  if [[ ! -f "$script" ]]; then
    script="$ROOT/app/code/Weline/Framework/env/env/script/install_brotli_extension.php"
  fi
  if [[ ! -f "$script" ]]; then
    echo "ERROR: missing brotli install script: $script" >&2
    return 1
  fi
  echo "Installing required brotli extension into $php_bin (FPC html-disk)..."
  if ! "$php_bin" -d opcache.enable=0 -d opcache.enable_cli=0 "$script" install; then
    echo "ERROR: brotli extension install failed. FPC html-disk requires brotli_compress." >&2
    echo "  Install libbrotli-dev then re-run, or: $0 --rebuild-php php" >&2
    return 1
  fi
  if ! "$php_bin" -m 2>/dev/null | grep -qxi '^brotli$' \
    || ! "$php_bin" -r 'exit(function_exists("brotli_compress") && function_exists("brotli_uncompress") ? 0 : 1);' 2>/dev/null; then
    echo "ERROR: brotli installed but not loadable on new process ($php_bin -m)." >&2
    echo "  Check conf.d / php.ini for extension=brotli and extension_dir." >&2
    return 1
  fi
  echo "brotli extension verified on $php_bin"
  return 0
}

# Linux/macOS：WLS auto→Direct 硬依赖 ext-event（缺则只能回退 Dispatcher）
ensure_event_extension() {
  local php_bin="$1"
  [[ -z "$php_bin" ]] || [[ ! -x "$php_bin" ]] && return 1
  if [[ "$PLATFORM" == "windows" ]]; then
    return 0
  fi
  if "$php_bin" -m 2>/dev/null | grep -qxi '^event$' \
    && "$php_bin" -r 'exit(extension_loaded("event") && class_exists("EventBase", false) ? 0 : 1);' 2>/dev/null; then
    echo "event extension already loaded on $php_bin"
    return 0
  fi
  local script="$ROOT/app/code/Weline/Server/env/script/install_event_extension.php"
  if [[ ! -f "$script" ]]; then
    echo "ERROR: missing event install script: $script" >&2
    return 1
  fi
  echo "Installing required event extension into $php_bin (WLS Direct)..."
  if ! "$php_bin" -d opcache.enable=0 -d opcache.enable_cli=0 "$script" install; then
    echo "ERROR: event extension install failed. Linux/macOS Direct requires ext-event." >&2
    echo "  Install libevent-dev then re-run, or: php bin/w env:install event -y" >&2
    return 1
  fi
  if ! "$php_bin" -m 2>/dev/null | grep -qxi '^event$' \
    || ! "$php_bin" -r 'exit(extension_loaded("event") && class_exists("EventBase", false) ? 0 : 1);' 2>/dev/null; then
    echo "ERROR: event installed but not loadable on new process ($php_bin -m)." >&2
    echo "  Check conf.d / php.ini for extension=event and extension_dir." >&2
    return 1
  fi
  echo "event extension verified on $php_bin"
  return 0
}

# Linux/macOS：Direct 共享监听 FD 交接需要 FFI（编译期 --with-ffi）
ensure_ffi_extension() {
  local php_bin="$1"
  [[ -z "$php_bin" ]] || [[ ! -x "$php_bin" ]] && return 1
  if [[ "$PLATFORM" == "windows" ]]; then
    return 0
  fi
  if "$php_bin" -m 2>/dev/null | grep -qxi '^ffi$' \
    && "$php_bin" -r 'exit(extension_loaded("ffi") && class_exists("FFI", false) ? 0 : 1);' 2>/dev/null; then
    echo "ffi extension already loaded on $php_bin"
    return 0
  fi
  local script="$ROOT/app/code/Weline/Server/env/script/check_ffi_extension.php"
  if [[ -f "$script" ]]; then
    echo "Enabling FFI on $php_bin (WLS Direct shared-listener handoff)..."
    if "$php_bin" -d opcache.enable=0 -d opcache.enable_cli=0 "$script" install \
      && "$php_bin" -m 2>/dev/null | grep -qxi '^ffi$'; then
      echo "ffi extension verified on $php_bin"
      return 0
    fi
  fi
  echo "ERROR: FFI not available on $php_bin. Rebuild PHP with --with-ffi (libffi-dev):" >&2
  echo "  $0 --rebuild-php php" >&2
  return 1
}

# brotli + event + ffi：安装 PHP 后、启动 WLS 前必须齐（Unix Direct）
ensure_wls_direct_runtime_extensions() {
  local php_bin="$1"
  ensure_brotli_extension "$php_bin" || return 1
  ensure_event_extension "$php_bin" || return 1
  ensure_ffi_extension "$php_bin" || return 1
  optimize_env_php_ini "$php_bin" || true
  return 0
}

# 检测 PHP 是否包含框架所需扩展（含 pdo_pgsql + brotli + Direct 依赖），避免重复编译
php_has_required_extensions() {
  local exe="$1"
  [[ -z "$exe" ]] || [[ ! -x "$exe" ]] && return 1
  local modules
  modules=$("$exe" -m 2>/dev/null | tr '[:upper:]' '[:lower:]' || true)
  [[ -z "$modules" ]] && return 1
  local -a required=(pdo pdo_pgsql sockets mbstring json dom fileinfo intl brotli event ffi)
  local ext
  for ext in "${required[@]}"; do
    echo "$modules" | grep -qE "^${ext}$" || return 1
  done
  "$exe" -r 'exit(function_exists("brotli_compress") && function_exists("brotli_uncompress") ? 0 : 1);' 2>/dev/null || return 1
  "$exe" -r 'exit(extension_loaded("event") && class_exists("EventBase", false) ? 0 : 1);' 2>/dev/null || return 1
  "$exe" -r 'exit(extension_loaded("ffi") && class_exists("FFI", false) ? 0 : 1);' 2>/dev/null || return 1
  return 0
}

# Linux: 查找系统 PHP（PATH、/usr/bin/php、/usr/bin/php8.4 等）
# 排除宝塔 PHP（/www/server/php/），宝塔环境使用项目自编译 PHP
find_system_php_linux() {
  local want_ver="$1"
  local candidate
  for candidate in $(command -v php 2>/dev/null) \
    /usr/bin/php /usr/bin/php-fpm \
    /usr/bin/php"${want_ver}" /usr/bin/php"${want_ver//./}" \
    /usr/local/bin/php; do
    [[ -z "$candidate" ]] && continue
    [[ -x "$candidate" ]] || continue
    [[ "$candidate" == *"/www/server/php/"* ]] && continue
    local ver
    ver=$(get_installed_php_major_minor "$candidate")
    [[ -z "$ver" ]] && continue
    [[ "$ver" == "$want_ver" ]] || continue
    if php_has_required_extensions "$candidate"; then
      echo "$candidate"
      return 0
    fi
  done
  return 1
}


# apt/dpkg 锁占用时返回 0（busy）
# flock 仅在可写锁文件时可信（weline 用户对 /var/lib/dpkg/lock* 常无写权限，
# flock 失败会被误判为 busy）。无写权限时只看真实 apt/dpkg 进程。
# 勿把常驻 unattended-upgrade-shutdown --wait-for-signal 当 busy。
linux_package_manager_busy() {
  local lock
  for lock in /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock /var/cache/apt/archives/lock /var/lib/apt/lists/lock; do
    [[ -e "$lock" ]] || continue
    if command -v flock >/dev/null 2>&1 && [[ -w "$lock" ]]; then
      if ! flock -n "$lock" true 2>/dev/null; then
        return 0
      fi
    fi
  done
  if pgrep -x apt-get >/dev/null 2>&1 || pgrep -x apt >/dev/null 2>&1 || pgrep -x dpkg >/dev/null 2>&1; then
    return 0
  fi
  if pgrep -f "/usr/bin/unattended-upgrade$" >/dev/null 2>&1; then
    return 0
  fi
  return 1
}

restore_php_rebuild_backup() {
  local dest="$1"
  local backup="$2"
  if [[ -d "$backup" ]]; then
    echo "Restoring PHP from rebuild backup: $backup -> $dest" >&2
    rm -rf "$dest" 2>/dev/null || true
    mv "$backup" "$dest" || {
      echo "ERROR: failed to restore PHP backup from $backup" >&2
      return 1
    }
  fi
}

# ---- PHP ----（Linux：检测 extend/server/php 或编译安装；Mac：仅用 Homebrew 安装，不自行编译）
install_php() {
  local dest="$SERVER_DIR/php"
  local php_exe=""

  # Mac：统一用 Homebrew 安装 PHP 及扩展，依赖由 brew 管理，不自行编译
  if [[ "$PLATFORM" == "mac" ]]; then
    echo "========== PHP (Mac, Homebrew) =========="
    if [[ "$PATH_ONLY" == true ]]; then
      local p
      for p in "$(brew --prefix php@8.4 2>/dev/null)/bin" "$(brew --prefix php@8.3 2>/dev/null)/bin" "$(brew --prefix php 2>/dev/null)/bin"; do
        [[ -d "$p" ]] && add_to_path "$p"
      done
      echo "(--path-only) Brew PHP paths added if present."
      return
    fi
    ensure_brew_installed || return 1
    # 尝试从 PATH 或常见 brew 路径获取已有 php
    php_exe="$(command -v php 2>/dev/null)"
    [[ -z "$php_exe" ]] && [[ -x "$(brew --prefix php 2>/dev/null)/bin/php" ]] && php_exe="$(brew --prefix php)/bin/php"
    [[ -z "$php_exe" ]] && [[ -x "$(brew --prefix php@8.4 2>/dev/null)/bin/php" ]] && php_exe="$(brew --prefix php@8.4)/bin/php"
    [[ -z "$php_exe" ]] && [[ -x "$(brew --prefix php@8.3 2>/dev/null)/bin/php" ]] && php_exe="$(brew --prefix php@8.3)/bin/php"
    if [[ -n "$php_exe" ]]; then
      local installed
      installed=$(get_installed_php_major_minor "$php_exe")
      if [[ -n "$installed" ]] && [[ "$installed" == "$PHP_VERSION" ]]; then
        local php_prefix
        php_prefix="$(brew --prefix php@${PHP_VERSION} 2>/dev/null)" || php_prefix="$(brew --prefix php 2>/dev/null)"
        if [[ -n "$php_prefix" ]] && [[ -d "$php_prefix/bin" ]]; then
          add_to_path "$php_prefix/bin"
          mkdir -p "$SERVER_DIR/php/bin"
          safe_ln_sf "$php_prefix/bin/php" "$SERVER_DIR/php/bin/php"
          [[ -x "$php_prefix/bin/php-fpm" ]] && safe_ln_sf "$php_prefix/bin/php-fpm" "$SERVER_DIR/php/bin/php-fpm" 2>/dev/null || true
        fi
        echo "PHP already installed via brew (version $installed). Skipping."
        local brew_php=""
        [[ -x "$SERVER_DIR/php/bin/php" ]] && brew_php="$SERVER_DIR/php/bin/php"
        [[ -z "$brew_php" ]] && brew_php="$(command -v php 2>/dev/null || true)"
        ensure_wls_direct_runtime_extensions "$brew_php" || return 1
        return
      fi
    fi
    install_php_via_brew || return 1
    local brew_php_new=""
    [[ -x "$SERVER_DIR/php/bin/php" ]] && brew_php_new="$SERVER_DIR/php/bin/php"
    [[ -z "$brew_php_new" ]] && brew_php_new="$(command -v php 2>/dev/null || true)"
    ensure_wls_direct_runtime_extensions "$brew_php_new" || return 1
    return
  fi

  # Linux：检测 extend/server/php 或从源码编译
  local php_rebuild_backup=""
  if [[ "$REBUILD_PHP" == true ]] && [[ -d "$dest" ]]; then
    if linux_package_manager_busy; then
      echo "ERROR: apt/dpkg is busy (lock held). Refusing --rebuild-php so the existing PHP at $dest is not deleted while packages cannot install." >&2
      echo "  Wait for apt to finish, then re-run: $0 --rebuild-php php" >&2
      return 1
    fi
    php_rebuild_backup="${dest}.rebuild-bak.$$"
    echo "Moving existing PHP aside for rebuild: $dest -> $php_rebuild_backup"
    rm -rf "$php_rebuild_backup" 2>/dev/null || true
    if ! mv "$dest" "$php_rebuild_backup"; then
      echo "ERROR: failed to move existing PHP aside; aborting --rebuild-php" >&2
      return 1
    fi
    trap 'restore_php_rebuild_backup "'"$dest"'" "'"$php_rebuild_backup"'"' ERR
    php_exe=""
  else
  # bash -x 对目录同样为真，而 PHP 源码安装的 prefix 必有 <prefix>/php/（PEAR man 目录）：
  # 可执行位测试必须排除目录，否则 php_exe 解析成目录，php -m 空输出，
  # pdo_mysql 检查恒假阴性 → 每次安装都触发无谓重编（fcdc 2026-12-14 实证）。
  [[ -x "$dest/php.exe" && ! -d "$dest/php.exe" ]] && php_exe="$dest/php.exe"
  [[ -z "$php_exe" ]] && [[ -x "$dest/php" && ! -d "$dest/php" ]] && php_exe="$dest/php"
  [[ -z "$php_exe" ]] && [[ -x "$dest/bin/php" && ! -d "$dest/bin/php" ]] && php_exe="$dest/bin/php"
  [[ -z "$php_exe" ]] && [[ -x "$dest/bin/php.exe" && ! -d "$dest/bin/php.exe" ]] && php_exe="$dest/bin/php.exe"
  fi
  if [[ -n "$php_exe" ]]; then
    local installed
    installed=$(get_installed_php_major_minor "$php_exe")
    local need_mysql_rebuild=0
    if [[ "${WANT_MYSQL:-false}" == true ]] || [[ "$(echo "${INSTALL_DB_DRIVER:-${DB_TYPE:-}}" | tr '[:upper:]' '[:lower:]')" =~ ^(mysql|mariadb)$ ]]; then
      if ! "$php_exe" -m 2>/dev/null | grep -qxi '^pdo_mysql$'; then
        need_mysql_rebuild=1
      fi
    fi
    if [[ "$need_mysql_rebuild" -eq 1 ]] && [[ "$REBUILD_PHP" != true ]] && [[ "${WELINE_PHP_MYSQL_REBUILD_ATTEMPTED:-0}" != "1" ]]; then
      echo "PHP at $dest lacks pdo_mysql but mysql install was requested; rebuilding with --with-pdo-mysql=mysqlnd ..."
      export WELINE_PHP_MYSQL_REBUILD_ATTEMPTED=1
      REBUILD_PHP=true
      # Recurse once into rebuild path (install_php will move dest aside).
      install_php
      return $?
    fi
    if [[ -n "$installed" ]] && [[ "$installed" == "$PHP_VERSION" ]]; then
      echo "PHP already installed at $dest (version $installed). Skipping build and install."
    elif [[ -n "$installed" ]]; then
      echo "PHP at $dest is $installed (required $PHP_VERSION). Keeping existing; adding to PATH."
    else
      echo "PHP already present at $dest. Adding to PATH."
    fi
    if [[ "$PLATFORM" == "linux" ]] && [[ "$php_exe" == "$dest/php.exe" ]]; then
      mkdir -p "$dest/bin" || return 1
      safe_ln_sf "$php_exe" "$dest/bin/php" || return 1
    fi
    configure_wls_php_ini "$dest"
    local php_for_direct=""
    [[ -x "$dest/bin/php" && ! -d "$dest/bin/php" ]] && php_for_direct="$dest/bin/php"
    [[ -z "$php_for_direct" && -x "$dest/php" && ! -d "$dest/php" ]] && php_for_direct="$dest/php"
    [[ -z "$php_for_direct" && -n "$php_exe" ]] && php_for_direct="$php_exe"
    ensure_wls_direct_runtime_extensions "$php_for_direct" || return 1
    if [[ -n "${php_rebuild_backup:-}" ]] && [[ -d "$php_rebuild_backup" ]]; then
      trap - ERR
      echo "Rebuild succeeded; removing PHP backup $php_rebuild_backup"
      rm -rf "$php_rebuild_backup"
      php_rebuild_backup=""
    fi
    add_to_path "$dest"
    [[ -d "$dest/bin" ]] && add_to_path "$dest/bin"
    return 0
  fi
  if [[ "$PATH_ONLY" == true ]]; then
    echo "(--path-only) PHP not found at $dest; add PATH manually if needed."
    return
  fi
  # 先判断：系统已有 PHP 且版本符合则直接用，不安装
  if [[ "$REBUILD_PHP" != true ]]; then
    local sys_php
    sys_php="$(find_system_php_linux "$PHP_VERSION" 2>/dev/null || true)"
    if [[ -n "$sys_php" ]]; then
      echo "检测到系统已有 PHP $PHP_VERSION (含 pdo_pgsql + brotli/event/ffi)，直接使用，跳过安装：$sys_php"
      mkdir -p "$dest/bin" || return 1
      safe_ln_sf "$sys_php" "$dest/bin/php" || return 1
      [[ -x "$(dirname "$sys_php")/php-fpm" ]] && safe_ln_sf "$(dirname "$sys_php")/php-fpm" "$dest/bin/php-fpm" 2>/dev/null || true
      add_to_path "$dest"
      add_to_path "$dest/bin"
      return 0
    fi
  fi
  echo "Installing PHP $PHP_VERSION from php-src into $dest ..."
  install_php_system_deps || return 1
  # 编译失败必须把旧 PHP 放回去：`|| return 1` 会绕过 ERR trap，
  # 否则 extend/server/php 会一直是空目录，线上站点直接失去 PHP。
  if ! install_php_from_source "$dest"; then
    if [[ -n "${php_rebuild_backup:-}" ]] && [[ -d "$php_rebuild_backup" ]]; then
      trap - ERR
      restore_php_rebuild_backup "$dest" "$php_rebuild_backup"
    fi
    return 1
  fi
  configure_wls_php_ini "$dest"
  local php_new=""
  [[ -x "$dest/bin/php" && ! -d "$dest/bin/php" ]] && php_new="$dest/bin/php"
  [[ -z "$php_new" && -x "$dest/php" && ! -d "$dest/php" ]] && php_new="$dest/php"
  ensure_wls_direct_runtime_extensions "$php_new" || return 1
    if [[ -n "${php_rebuild_backup:-}" ]] && [[ -d "$php_rebuild_backup" ]]; then
      trap - ERR
      echo "Rebuild succeeded; removing PHP backup $php_rebuild_backup"
      rm -rf "$php_rebuild_backup"
      php_rebuild_backup=""
    fi
  add_to_path "$dest"
  [[ -d "$dest/bin" ]] && add_to_path "$dest/bin"
  return 0
}

# Mac：用 Homebrew 安装 PostgreSQL，并在 extend/server/pgsql 做软链（与 Windows 路径一致，初始化逻辑复用 run.php）
install_pgsql_via_brew() {
  ensure_brew_installed || return 1
  local formula="postgresql@${INSTALL_PGSQL_VERSION}"
  echo "Installing PostgreSQL via Homebrew ($formula)..."
  brew install "$formula" || return 1
  brew services start "$formula" 2>/dev/null || true
  local pg_prefix
  pg_prefix="$(brew --prefix "$formula" 2>/dev/null)"
  if [[ -z "$pg_prefix" ]] || [[ ! -d "$pg_prefix/bin" ]]; then
    echo "WARNING: Could not get brew PostgreSQL path." >&2
    return 1
  fi
  mkdir -p "$SERVER_DIR/pgsql"
  rm -rf "$SERVER_DIR/pgsql/bin"
  safe_ln_sf "$pg_prefix/bin" "$SERVER_DIR/pgsql/bin"
  add_to_path "$SERVER_DIR/pgsql/bin"
  echo "PostgreSQL (brew $formula) linked at $SERVER_DIR/pgsql/bin -> $pg_prefix/bin"
}

# 一次安装流程内只执行一次 apt-get update（避免重复更新）
APT_UPDATED=0
run_apt_update_once() {
  [[ "$PLATFORM" != "linux" ]] && return 0
  [[ -f /etc/debian_version ]] || return 0
  [[ "$APT_UPDATED" -eq 1 ]] && return 0
  if run_privileged apt-get update; then
    APT_UPDATED=1
    return 0
  fi
  local id=""
  [[ -f /etc/os-release ]] && { . /etc/os-release; id="${ID:-}"; }
  if [[ "$id" == "kali" ]]; then
    echo "apt-get update 失败，正在恢复 Kali 官方源并重试..."
    restore_kali_official_sources
    if run_privileged apt-get update; then
      APT_UPDATED=1
      return 0
    fi
  fi
  return 1
}

# Kali：若当前源无效（如被误换成 Debian 镜像），恢复为 Kali 官方源
restore_kali_official_sources() {
  run_privileged tee /etc/apt/sources.list >/dev/null <<'KALIEOF'
deb http://http.kali.org/kali kali-rolling main non-free non-free-firmware contrib
KALIEOF
  echo "已恢复 Kali 官方源: http.kali.org"
}

# Linux：用 apt/dnf/apk/zypper 安装 PostgreSQL，并软链到 extend/server/pgsql/bin（与 Mac 一致，run.php 复用）
# 使用 set +e 避免 sudo/dnf 失败时静默退出，确保打印错误信息
install_pgsql_linux() {
  set +e
  local dest="$SERVER_DIR/pgsql"
  local os_id=""
  [[ -f /etc/os-release ]] && . /etc/os-release 2>/dev/null && os_id="${ID:-}"

  # Do not reuse a system PostgreSQL service on 5432. Project installs only link
  # binaries and initialize extend/server/pgsql/data on a project-owned port.

  if [[ -f /etc/debian_version ]]; then
    echo "Installing PostgreSQL ${INSTALL_PGSQL_VERSION} (apt)..."
    if ! run_apt_update_once; then
      echo "apt-get update 失败，请检查 /etc/apt/sources.list 或恢复发行版官方源后重试。" >&2
      return 1
    fi
    if ! run_privileged apt-get install -y "postgresql-${INSTALL_PGSQL_VERSION}" "postgresql-client-${INSTALL_PGSQL_VERSION}" 2>/dev/null; then
      echo "未找到 postgresql-${INSTALL_PGSQL_VERSION}，改为安装发行版默认 PostgreSQL..."
      run_privileged apt-get install -y postgresql postgresql-client || return 1
    fi
  elif [[ -f /etc/redhat-release ]] || [[ -f /etc/rocky-release ]] || [[ -f /etc/almalinux-release ]] || [[ "$os_id" == "amzn" ]] || [[ "$os_id" == "rhel" ]] || [[ "$os_id" == "centos" ]] || [[ "$os_id" == "ol" ]] || [[ "$os_id" == "rocky" ]] || [[ "$os_id" == "almalinux" ]]; then
    echo "Installing PostgreSQL (dnf/yum)..."
    if [[ "$(id -u)" -ne 0 ]] && ! sudo -n true 2>/dev/null; then
      echo "ERROR: 当前用户无免密 sudo，PostgreSQL 安装需要 sudo 权限。" >&2
      echo "  请以 root 执行安装，或运行: echo '$(whoami) ALL=(ALL) NOPASSWD: ALL' | sudo tee /etc/sudoers.d/$(whoami)" >&2
      return 1
    fi
    local pg_installed=0
    if command -v dnf &>/dev/null; then
      run_privileged dnf install -y "postgresql${INSTALL_PGSQL_VERSION}-server" "postgresql${INSTALL_PGSQL_VERSION}" 2>&1 && pg_installed=1 || true
      [[ "$pg_installed" -eq 0 ]] && { echo "尝试发行版默认 postgresql-server postgresql..."; run_privileged dnf install -y postgresql-server postgresql 2>&1 && pg_installed=1; }
    elif command -v yum &>/dev/null; then
      run_privileged yum install -y "postgresql${INSTALL_PGSQL_VERSION}-server" "postgresql${INSTALL_PGSQL_VERSION}" 2>&1 && pg_installed=1 || true
      [[ "$pg_installed" -eq 0 ]] && { echo "尝试发行版默认 postgresql-server postgresql..."; run_privileged yum install -y postgresql-server postgresql 2>&1 && pg_installed=1; }
    fi
    if [[ "$pg_installed" -eq 0 ]]; then
      echo "ERROR: PostgreSQL 安装失败。请检查上方错误信息，或手动执行: sudo dnf install -y postgresql-server postgresql" >&2
      return 1
    fi
  elif [[ -f /etc/alpine-release ]]; then
    echo "Installing PostgreSQL (apk)..."
    run_privileged apk add --no-cache postgresql postgresql-client || return 1
  elif [[ -n "$os_id" ]] && [[ "$os_id" == "opensuse"* || "$os_id" == "sles" ]]; then
    echo "Installing PostgreSQL (zypper)..."
    run_privileged zypper install -y postgresql postgresql-server postgresql-client 2>/dev/null || \
    run_privileged zypper install -y postgresql postgresql-client || return 1
  elif command -v dnf &>/dev/null; then
    echo "Installing PostgreSQL (dnf, detected via package manager)..."
    run_privileged dnf install -y postgresql-server postgresql || return 1
  elif command -v yum &>/dev/null; then
    echo "Installing PostgreSQL (yum, detected via package manager)..."
    run_privileged yum install -y postgresql-server postgresql || return 1
  else
    echo "ERROR: Unsupported Linux distro for auto PostgreSQL install." >&2
    echo "  Detected: os-release ID=${os_id:-<empty>}" >&2
    echo "  Supported: Debian/Ubuntu (apt), RHEL/CentOS/Rocky/Alma/Amazon (dnf/yum), Alpine (apk), OpenSUSE (zypper)" >&2
    echo "  Manual: sudo apt install -y postgresql postgresql-client   # Debian/Ubuntu" >&2
    echo "  Manual: sudo dnf install -y postgresql-server postgresql   # RHEL/CentOS" >&2
    return 1
  fi
  # Debian/Ubuntu put real server tools under /usr/lib/postgresql/<ver>/bin.
  # /usr/bin/psql is only a pg_wrapper shim and must NOT become extend/server/pgsql/bin.
  local pg_bindir=""
  for d in "/usr/lib/postgresql/${INSTALL_PGSQL_VERSION}/bin" "/usr/pgsql-${INSTALL_PGSQL_VERSION}/bin"; do
    if [[ -x "$d/initdb" && -x "$d/postgres" && -x "$d/psql" && -x "$d/pg_ctl" ]]; then
      pg_bindir="$d"
      break
    fi
  done
  if [[ -z "$pg_bindir" ]] && [[ -d /usr/lib/postgresql ]]; then
    for sub in /usr/lib/postgresql/*/bin; do
      if [[ -x "$sub/initdb" && -x "$sub/postgres" && -x "$sub/psql" && -x "$sub/pg_ctl" ]]; then
        pg_bindir="$sub"
        break
      fi
    done
  fi
  if [[ -z "$pg_bindir" ]]; then
    local initdb_path
    initdb_path="$(command -v initdb 2>/dev/null || true)"
    [[ -z "$initdb_path" ]] && initdb_path="$(run_privileged sh -c 'command -v initdb 2>/dev/null' || true)"
    if [[ -n "$initdb_path" && -x "$initdb_path" ]]; then
      local candidate
      candidate="$(dirname "$initdb_path")"
      if [[ -x "$candidate/postgres" && -x "$candidate/psql" && -x "$candidate/pg_ctl" ]]; then
        pg_bindir="$candidate"
      fi
    fi
  fi
  if [[ -z "$pg_bindir" ]] || [[ "$pg_bindir" == "." ]] || [[ ! -x "$pg_bindir/initdb" ]]; then
    echo "ERROR: initdb/postgres/psql/pg_ctl not found in a complete PostgreSQL bindir." >&2
    echo "  Install postgresql-${INSTALL_PGSQL_VERSION} (apt) or postgresql${INSTALL_PGSQL_VERSION}-server (dnf)." >&2
    echo "  On Debian/Ubuntu the complete set is usually /usr/lib/postgresql/<ver>/bin, not /usr/bin." >&2
    return 1
  fi
  mkdir -p "$dest"
  rm -rf "$dest/bin"
  safe_ln_sf "$pg_bindir" "$dest/bin"
  add_to_path "$dest/bin"
  echo "Linked project PostgreSQL binaries: $dest/bin -> $pg_bindir"

  # 数据目录：extend/server/pgsql/data（与 Windows 同目录，var 易被删除不推荐）
  local pgsql_data="$dest/data"
  mkdir -p "$pgsql_data"

  echo "Leaving any system PostgreSQL service untouched; project data will use its own port."

  # Project PostgreSQL ports deliberately avoid 5432.
  project_preferred_pg_port() {
    local min=55432 max=65535 range seed normalized hex
    range=$((max - min + 1))
    normalized="$(printf '%s' "$ROOT" | tr '\\' '/' | tr '[:upper:]' '[:lower:]')"
    if command -v sha256sum >/dev/null 2>&1; then
      hex="$(printf '%s' "$normalized" | sha256sum | awk '{print substr($1,1,8)}')"
      seed=$((16#$hex))
    else
      seed="$(printf '%s' "$normalized" | cksum 2>/dev/null | awk '{print $1}')"
    fi
    [[ -z "$seed" ]] && seed=0
    echo $((min + (seed % range)))
  }
  is_port_in_use() {
    local p="$1"
    (ss -tlnp 2>/dev/null || netstat -tlnp 2>/dev/null) | grep -qE ":${p}([^0-9]|$)" && return 0
    (lsof -i ":${p}" 2>/dev/null) | grep -q LISTEN && return 0
    return 1
  }
  find_available_pg_port() {
    local min=55432 max=65535 p attempts i
    p="$(project_preferred_pg_port)"
    attempts=$((max - min + 1))
    for ((i=0; i<attempts; i++)); do
      if [[ "$p" -ne 5432 ]] && ! is_port_in_use "$p"; then
        echo "$p"
        return 0
      fi
      p=$((p + 1))
      [[ "$p" -gt "$max" ]] && p="$min"
    done
    echo "ERROR: no available project PostgreSQL port in ${min}-${max}" >&2
    return 1
  }
  local pg_port
  pg_port=$(find_available_pg_port) || return 1
  echo "Project PostgreSQL port: $pg_port"
  start_pg_with_retry() {
    local max_attempts=5
    local attempt=1
    local interactive=0
    [[ -t 0 ]] && interactive=1
    while [[ $attempt -le $max_attempts ]]; do
      if run_as_weline env PATH="$pg_bindir:$PATH" "$pg_bindir/pg_ctl" -D "$pgsql_data" -l "$pgsql_data/logfile" start "${pg_ctl_opts[@]}"; then
        return 0
      fi
      echo "" >&2
      echo "ERROR: pg_ctl 启动失败。详细日志:" >&2
      if [[ -d "$pgsql_data/log" ]]; then
        tail -30 "$pgsql_data"/log/postgresql-*.log 2>/dev/null | sed 's/^/  /' >&2
      else
        tail -30 "$pgsql_data/logfile" 2>/dev/null | sed 's/^/  /' >&2
      fi
      echo "" >&2
      if [[ $interactive -eq 1 ]]; then
        echo "  请根据日志处理，完成后按 Enter 重试 (第 $attempt/$max_attempts 次)，或 Ctrl+C 退出" >&2
        read -r
      else
        echo "  非交互模式，5秒后自动重试 (第 $attempt/$max_attempts 次)..." >&2
        sleep 5
      fi
      attempt=$((attempt + 1))
    done
    echo "ERROR: PostgreSQL 启动失败次数过多，请手动排查后执行:" >&2
    echo "  sudo -u $WELINE_USER $pg_bindir/pg_ctl -D $pgsql_data -l $pgsql_data/logfile start ${pg_ctl_opts[*]}" >&2
    return 1
  }

  pg_ctl_opts=(-o "-k $pgsql_data" -o "-p $pg_port")
  update_pg_port_conf() {
    [[ -f "$pgsql_data/postgresql.conf" ]] || return
    grep -qE "^\s*port\s*=\s*$pg_port" "$pgsql_data/postgresql.conf" 2>/dev/null && return
    if grep -qE "^\s*#?\s*port\s*=" "$pgsql_data/postgresql.conf" 2>/dev/null; then
      sed -i.bak -E "s/^#?\s*(port\s*=\s*)[0-9]+/\1$pg_port/" "$pgsql_data/postgresql.conf" 2>/dev/null || true
    else
      printf '\nport = %s\n' "$pg_port" >> "$pgsql_data/postgresql.conf"
    fi
  }
  if [[ -f "$pgsql_data/PG_VERSION" ]]; then
    update_pg_port_conf
    if ! run_as_weline env PATH="$pg_bindir:$PATH" "$pg_bindir/pg_ctl" -D "$pgsql_data" status 2>/dev/null | grep -q "running"; then
      echo "Starting PostgreSQL cluster at $pgsql_data (port $pg_port)..."
      start_pg_with_retry || return 1
    fi
  else
    echo "Initializing PostgreSQL data directory at $pgsql_data (run as $WELINE_USER)..."
    [[ "$(id -u)" -eq 0 ]] && run_privileged chown -R "$WELINE_USER":"$WELINE_USER" "$pgsql_data"
    run_as_weline env PATH="$pg_bindir:$PATH" "$pg_bindir/initdb" -D "$pgsql_data" -E UTF8 -U postgres
    update_pg_port_conf
    echo "Starting PostgreSQL server (port $pg_port)..."
    start_pg_with_retry || return 1
  fi

  echo "PostgreSQL installed and linked at $dest/bin -> $pg_dir, data at $pgsql_data"
  echo "  重启后需手动启动: pg_ctl -D $pgsql_data -l $pgsql_data/logfile start ${pg_ctl_opts[*]}"
  if [[ -f "$ROOT/weline.env" ]]; then
    if grep -qE '^DB_PORT=' "$ROOT/weline.env" 2>/dev/null; then
      sed -i.bak -E "s/^DB_PORT=.*/DB_PORT=$pg_port/" "$ROOT/weline.env"
    else
      echo "DB_PORT=$pg_port" >> "$ROOT/weline.env"
    fi
  else
    echo "DB_PORT=$pg_port" >> "$ROOT/weline.env"
  fi
  echo "  已写入 DB_PORT=$pg_port 到 weline.env（供 run.php 连接数据库）"
  set -e
}

resolve_installer_php_bin() {
  for candidate in "$SERVER_DIR/php/bin/php" "$SERVER_DIR/php/php" "$SERVER_DIR/php/bin/php.exe" "$SERVER_DIR/php/php.exe"; do
    [[ -x "$candidate" ]] && { echo "$candidate"; return 0; }
  done
  command -v php 2>/dev/null || true
}

env_php_pgsql_management_status() {
  local owner_cli="$ROOT/setup/server_installer/pgsql_owner_cli.php"
  [[ -f "$owner_cli" ]] || return 0
  local php_bin
  php_bin="$(resolve_installer_php_bin)"
  [[ -n "$php_bin" ]] || return 0
  "$php_bin" "$owner_cli" server-can-manage
  local rc=$?
  if [[ "$rc" -eq 2 ]]; then
    return 2
  fi
  return "$rc"
}

# ---- PostgreSQL ----（Linux：apt/dnf 自动安装并软链；Mac：Homebrew；初始化由 run.php Step 5b 完成）
install_pgsql() {
  local dest="$SERVER_DIR/pgsql"
  env_php_pgsql_management_status
  local manage_rc=$?
  if [[ "$manage_rc" -eq 2 ]]; then
    echo "env.php is authoritative for another database target; skipping local PostgreSQL install/start."
    return 0
  fi
  if [[ "$manage_rc" -ne 0 ]]; then
    echo "ERROR: env.php PostgreSQL ownership check failed; local PostgreSQL install/start is not safe." >&2
    return "$manage_rc"
  fi
  if [[ -f "$dest/bin/psql" ]] || [[ -f "$dest/bin/postgres" ]]; then
    echo "PostgreSQL already present at $dest."
    add_to_path "$dest/bin"
    return
  fi
  if [[ "$PATH_ONLY" == true ]]; then
    echo "(--path-only) PostgreSQL not found at $dest."
    return
  fi
  if [[ "$PLATFORM" == "mac" ]]; then
    echo "========== PostgreSQL (Mac, Homebrew) =========="
    install_pgsql_via_brew
    return
  fi
  if [[ "$PLATFORM" == "linux" ]]; then
    echo "========== PostgreSQL (Linux) =========="
    install_pgsql_linux
    return
  fi
  echo "PostgreSQL not at $dest. Install manually, then run: $0 --path-only pgsql"
  if [[ -f /etc/debian_version ]]; then
    echo "  e.g. sudo apt install -y postgresql-${INSTALL_PGSQL_VERSION} postgresql-client-${INSTALL_PGSQL_VERSION}"
  elif [[ -f /etc/redhat-release ]]; then
    echo "  e.g. sudo dnf install -y postgresql${INSTALL_PGSQL_VERSION}-server postgresql${INSTALL_PGSQL_VERSION}"
  fi
}

# ---- MySQL/MariaDB ----（显式 mysql 组件时安装/启用服务，并写入 INSTALL_DB_DRIVER=mysql）
install_mysql() {
  echo "========== MySQL/MariaDB =========="
  local dest="$SERVER_DIR/mysql"
  if [[ "$PATH_ONLY" == true ]]; then
    if [[ -f "$dest/bin/mysql" ]] || [[ -f "$dest/bin/mysqld" ]]; then
      echo "MySQL already present at $dest."
      add_to_path "$dest/bin"
    else
      echo "(--path-only) project MySQL not at $dest; system mysql/mariadb may still be used."
    fi
    upsert_weline_env INSTALL_DB_DRIVER mysql
    return
  fi

  if [[ "$PLATFORM" == "linux" ]]; then
    local have_server=0
    if systemctl is-active --quiet mariadb 2>/dev/null || systemctl is-active --quiet mysql 2>/dev/null; then
      have_server=1
      echo "MariaDB/MySQL service already active."
    elif command -v mysql &>/dev/null || command -v mariadb &>/dev/null; then
      have_server=1
      echo "mysql/mariadb client present; ensuring server is running..."
      run_privileged systemctl enable --now mariadb 2>/dev/null \
        || run_privileged systemctl enable --now mysql 2>/dev/null \
        || true
    fi
    if [[ "$have_server" -eq 0 ]]; then
      echo "Installing MariaDB server (preferred) or MySQL..."
      run_apt_update_once || true
      if [[ -f /etc/debian_version ]]; then
        if ! run_privileged DEBIAN_FRONTEND=noninteractive apt-get install -y mariadb-server mariadb-client; then
          run_privileged DEBIAN_FRONTEND=noninteractive apt-get install -y mysql-server mysql-client || true
        fi
      elif [[ -f /etc/redhat-release ]]; then
        if command -v dnf &>/dev/null; then
          run_privileged dnf install -y mariadb-server mariadb || run_privileged dnf install -y mysql-server mysql || true
        else
          run_privileged yum install -y mariadb-server mariadb || true
        fi
      fi
      run_privileged systemctl enable --now mariadb 2>/dev/null \
        || run_privileged systemctl enable --now mysql 2>/dev/null \
        || true
    fi
  elif [[ "$PLATFORM" == "mac" ]]; then
    ensure_brew_installed || true
    if ! command -v mysql &>/dev/null; then
      echo "Installing MySQL via Homebrew..."
      brew install mysql || brew install mariadb || true
    fi
    brew services start mysql 2>/dev/null || brew services start mariadb 2>/dev/null || true
  fi

  upsert_weline_env INSTALL_DB_DRIVER mysql
  # 58550 是项目级 pgsql 默认端口；mysql 路径改为 3306
  if grep -qE '^DB_PORT=58550$' "$ROOT/weline.env" 2>/dev/null \
    || ! grep -qE '^DB_PORT=' "$ROOT/weline.env" 2>/dev/null; then
    upsert_weline_env DB_PORT 3306
    echo "  Wrote INSTALL_DB_DRIVER=mysql and DB_PORT=3306 to weline.env"
  else
    echo "  Wrote INSTALL_DB_DRIVER=mysql to weline.env (DB_PORT left as-is)"
  fi

  if [[ -f "$dest/bin/mysql" ]] || [[ -f "$dest/bin/mysqld" ]]; then
    echo "Project MySQL binaries present at $dest."
    add_to_path "$dest/bin"
  else
    echo "Using system MariaDB/MySQL (no project copy under $dest)."
  fi
}

# 执行安装
echo "WelineFramework install: components=${COMPONENTS[*]}, path-only=$PATH_ONLY, PHP version=$PHP_VERSION, pgsql=$INSTALL_PGSQL_VERSION, mysql=$INSTALL_MYSQL_VERSION"
for c in "${COMPONENTS[@]}"; do
  case "$c" in
    php)
      if ! install_php; then
        echo "ERROR: PHP installation failed. 请开启 VPN 或检查网络后重试。" >&2
        exit 1
      fi
      ;;
    pgsql) install_pgsql ;;
    mysql) install_mysql ;;
  esac
done

echo "========== Composer =========="
composer_phar="$SERVER_DIR/composer.phar"
if [[ -f "$composer_phar" ]] && [[ "$(wc -c < "$composer_phar" 2>/dev/null || echo 0)" -ge 500000 ]]; then
  echo "composer.phar already present at $composer_phar."
else
  if [[ -f "$composer_phar" ]]; then
    echo "composer.phar at $composer_phar is invalid or too small; run.php will replace it."
  else
    echo "composer.phar not at $composer_phar; run.php will download it."
  fi
fi

# 安装后：将 php、pgsql、项目 bin（w 命令）写入环境变量（置前，优先于系统 php）
# Linux 同时写 /etc/profile.d/weline-path.sh，确保登录 shell 使用项目 php
[[ -d "$SERVER_DIR" ]] && add_to_path "$SERVER_DIR"
[[ -d "$SERVER_DIR/php/bin" ]] && add_to_path "$SERVER_DIR/php/bin"
[[ -d "$SERVER_DIR/pgsql/bin" ]] && add_to_path "$SERVER_DIR/pgsql/bin"
add_to_path "$ROOT/bin"
add_to_profile_d

# 安装后：由 setup/server_installer/run.php 执行（与 Windows 一致；无 PHP 则报错退出）
# 优先使用项目自编译 PHP（extend/server/php），宝塔环境下避免使用宝塔 PHP
PHP_EXE=""
if [[ -x "$SERVER_DIR/php/bin/php" ]]; then
  PHP_EXE="$SERVER_DIR/php/bin/php"
elif [[ -x "$SERVER_DIR/php/bin/php.exe" ]]; then
  PHP_EXE="$SERVER_DIR/php/bin/php.exe"
elif [[ -x "$SERVER_DIR/php/php" ]]; then
  PHP_EXE="$SERVER_DIR/php/php"
elif [[ -x "$SERVER_DIR/php/php.exe" ]]; then
  PHP_EXE="$SERVER_DIR/php/php.exe"
elif command -v php &>/dev/null; then
  PHP_EXE="$(command -v php)"
fi
if [[ -z "$PHP_EXE" ]] && [[ "$PLATFORM" == "mac" ]]; then
  for p in "$(brew --prefix php@8.4 2>/dev/null)" "$(brew --prefix php@8.3 2>/dev/null)" "$(brew --prefix php 2>/dev/null)"; do
    [[ -n "$p" ]] && [[ -x "$p/bin/php" ]] && PHP_EXE="$p/bin/php" && break
  done
fi
if [[ -z "$PHP_EXE" ]] || ! "$PHP_EXE" -v &>/dev/null; then
  echo "ERROR: PHP not found. Install to $SERVER_DIR/php or add php to PATH. On Mac: brew install php@$PHP_VERSION" >&2
  exit 1
fi

# 尝试在 php.ini 中启用指定扩展（仅当 .so 已存在时，适用于宝塔等）
# 若 .so 不存在，勿添加 extension=，否则会导致 PHP 启动警告
enable_php_ext_via_ini() {
  local -a exts=("$@")
  [[ ${#exts[@]} -eq 0 ]] && return 0
  local ext_dir
  ext_dir=$("$PHP_EXE" -r "echo ini_get('extension_dir');" 2>/dev/null || true)
  [[ -z "$ext_dir" ]] || [[ ! -d "$ext_dir" ]] && return 1
  local ini_file
  ini_file=$("$PHP_EXE" -r "echo php_ini_loaded_file();" 2>/dev/null || true)
  [[ -z "$ini_file" ]] || [[ ! -f "$ini_file" ]] && return 1
  local content
  content=$(run_privileged cat "$ini_file" 2>/dev/null || cat "$ini_file" 2>/dev/null || true)
  [[ -z "$content" ]] && return 1
  local changed=0
  local ext
  for ext in "${exts[@]}"; do
    if echo "$content" | grep -qE '^[[:space:]]*extension[[:space:]]*=[[:space:]]*'"$ext"'(\.so)?[[:space:]]*$'; then
      continue
    fi
    [[ -f "$ext_dir/${ext}.so" ]] || continue
    run_privileged sh -c "echo 'extension=${ext}' >> \"$ini_file\"" 2>/dev/null && changed=1
  done
  [[ "$changed" -eq 1 ]] && echo "Enabled PHP extensions in $ini_file: ${exts[*]}"
  return 0
}

# PHP 扩展可用性探测：gd 出现在 -m 里只代表扩展已编入，不代表有 jpeg 编解码器
# （缺 libjpeg 时 imagecreatefromjpeg 是未定义函数，/media/image 缩略图会 500）。
php_extension_is_usable() {
  local ext="$1"
  case "$ext" in
    gd)
      "$PHP_EXE" -r 'exit(function_exists("imagecreatefromjpeg") ? 0 : 1);' 2>/dev/null
      ;;
    *)
      "$PHP_EXE" -m 2>/dev/null | grep -qxi "^${ext}$"
      ;;
  esac
}

# 在首次运行 php（run.php）前，确保 Framework 所需 PHP 扩展已安装
# 扩展列表含 composer.json 与 requirements.php 所需；composer 依赖 exif、fileinfo
ensure_framework_php_extensions() {
  local -a needed=(PDO json iconv fileinfo exif xsl dom libxml simplexml intl mbstring sockets openssl curl zip bcmath brotli event ffi gd)
  local -a missing=()
  local ext
  for ext in "${needed[@]}"; do
    php_extension_is_usable "$ext" || missing+=("$ext")
  done
  # brotli 即使已在 -m 列表也须有 compress API（FPC 硬依赖）
  if ! "$PHP_EXE" -r 'exit(function_exists("brotli_compress") && function_exists("brotli_uncompress") ? 0 : 1);' 2>/dev/null; then
    printf '%s\n' "${missing[@]}" | grep -qxi '^brotli$' || missing+=("brotli")
  fi
  if [[ ${#missing[@]} -eq 0 ]]; then
    optimize_env_php_ini "$PHP_EXE" || true
    return 0
  fi

  # 当前使用的是自编译 PHP（extend/server/php）时，apt 包只影响系统 PHP，无法给自编译 PHP 加扩展
  local php_exe_abs
  php_exe_abs="$(cd "$ROOT" 2>/dev/null && cd "$(dirname "$PHP_EXE")" 2>/dev/null && pwd 2>/dev/null)/$(basename "$PHP_EXE")" || true
  local server_php_abs
  server_php_abs="$(cd "$ROOT" 2>/dev/null && cd "$SERVER_DIR/php" 2>/dev/null && pwd 2>/dev/null)" || true
  if [[ -n "$server_php_abs" ]] && [[ -n "$php_exe_abs" ]] && [[ "$php_exe_abs" == "$server_php_abs"* ]]; then
    # brotli/event 可 pecl/phpize；ffi 缺则必须重编 --with-ffi
    if printf '%s\n' "${missing[@]}" | grep -Eiqx '^(brotli|event)$'; then
      ensure_wls_direct_runtime_extensions "$PHP_EXE" || {
        echo "ERROR: WLS PHP missing Direct/FPC runtime extensions (brotli/event/ffi)." >&2
        return 1
      }
      missing=()
      for ext in "${needed[@]}"; do
        php_extension_is_usable "$ext" || missing+=("$ext")
      done
      if ! "$PHP_EXE" -r 'exit(function_exists("brotli_compress") && function_exists("brotli_uncompress") ? 0 : 1);' 2>/dev/null; then
        printf '%s\n' "${missing[@]}" | grep -qxi '^brotli$' || missing+=("brotli")
      fi
      [[ ${#missing[@]} -eq 0 ]] && return 0
    fi
    echo "WARNING: WLS PHP (extend/server/php) missing extensions: ${missing[*]}." >&2
    echo "  apt/dnf cannot fix bundled PHP. Rebuilding with required configure flags..." >&2
    if [[ "${WELINE_PHP_REBUILD_ATTEMPTED:-0}" != "1" ]]; then
      export WELINE_PHP_REBUILD_ATTEMPTED=1
      REBUILD_PHP=true
      # install_php 内部已 ensure_wls_direct_runtime_extensions；失败不得 || true 吞掉。
      if ! install_php; then
        echo "ERROR: rebuild PHP failed while missing: ${missing[*]}" >&2
        return 1
      fi
      configure_wls_php_ini "$SERVER_DIR/php"
      local rebuilt_php=""
      [[ -x "$SERVER_DIR/php/bin/php" ]] && rebuilt_php="$SERVER_DIR/php/bin/php"
      [[ -z "$rebuilt_php" && -x "$SERVER_DIR/php/php" ]] && rebuilt_php="$SERVER_DIR/php/php"
      if [[ -z "$rebuilt_php" ]]; then
        echo "ERROR: rebuilt PHP binary missing under $SERVER_DIR/php" >&2
        return 1
      fi
      ensure_wls_direct_runtime_extensions "$rebuilt_php" || return 1
      PHP_EXE="$rebuilt_php"
      missing=()
      for ext in "${needed[@]}"; do
        php_extension_is_usable "$ext" || missing+=("$ext")
      done
      if ! "$PHP_EXE" -r 'exit(function_exists("brotli_compress") && function_exists("brotli_uncompress") ? 0 : 1);' 2>/dev/null; then
        printf '%s\n' "${missing[@]}" | grep -qxi '^brotli$' || missing+=("brotli")
      fi
      [[ ${#missing[@]} -eq 0 ]] && return 0
    fi
    echo "  Still missing after rebuild: ${missing[*]}. Install build deps then: $0 --rebuild-php php" >&2
    if printf '%s\n' "${missing[@]}" | grep -Eiqx '^(brotli|event|ffi)$'; then
      echo "ERROR: brotli/event/ffi still missing — refusing to continue (FPC + WLS Direct hard requirements)." >&2
      return 1
    fi
    return 0
  fi

  # 宝塔等 /www/server/php/ 下的 PHP：apt 无效；仅当 .so 存在时才启用，否则移除误加的 extension 行以消除启动警告
  if [[ "$php_exe_abs" == *"/www/server/php/"* ]]; then
    local ext_dir
    ext_dir=$("$PHP_EXE" -r "echo ini_get('extension_dir');" 2>/dev/null || true)
    local ini_file
    ini_file=$("$PHP_EXE" -r "echo php_ini_loaded_file();" 2>/dev/null || true)
    if [[ -n "$ext_dir" ]] && [[ -n "$ini_file" ]] && [[ -f "$ini_file" ]]; then
      for ext in exif fileinfo; do
        if [[ ! -f "$ext_dir/${ext}.so" ]]; then
          run_privileged sed -i '/^[[:space:]]*extension[[:space:]]*=[[:space:]]*'"$ext"'[[:space:]]*$/d' "$ini_file" 2>/dev/null || true
          run_privileged sed -i '/^[[:space:]]*extension[[:space:]]*=[[:space:]]*'"$ext"'\.so/d' "$ini_file" 2>/dev/null || true
        fi
      done
    fi
    echo "Detected panel PHP (/www/server/php/). Enabling extensions in php.ini (only if .so exists)..."
    enable_php_ext_via_ini exif fileinfo 2>/dev/null || true
    optimize_env_php_ini "$PHP_EXE" || true
  fi

  echo "Framework requires PHP extensions that are missing: ${missing[*]}. Installing..."
  run_apt_update_once
  local php_ver
  php_ver=$("$PHP_EXE" -r "echo PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;" 2>/dev/null)
  if [[ -z "$php_ver" ]]; then
    php_ver=$("$PHP_EXE" -v 2>/dev/null | grep -Eo '[0-9]+\.[0-9]+' | head -1)
  fi
  if [[ "$PLATFORM" == "linux" ]]; then
    if [[ -f /etc/debian_version ]]; then
      if ! run_privileged apt-get install -y "php${php_ver}-xml" "php${php_ver}-intl" "php${php_ver}-fileinfo" "php${php_ver}-exif" "php${php_ver}-mbstring" 2>/dev/null; then
        run_privileged apt-get install -y "php-xml" "php-intl" "php-fileinfo" "php-exif" "php-mbstring" 2>/dev/null || true
      fi
      run_privileged phpenmod -v "$php_ver" xml intl fileinfo exif mbstring 2>/dev/null || true
    elif [[ -f /etc/redhat-release ]]; then
      if command -v dnf &>/dev/null; then
        run_privileged dnf install -y "php-xml" "php-intl" "php-fileinfo" "php-mbstring" 2>/dev/null || true
      elif command -v yum &>/dev/null; then
        run_privileged yum install -y "php-xml" "php-intl" "php-fileinfo" "php-mbstring" 2>/dev/null || true
      fi
    fi
  elif [[ "$PLATFORM" == "mac" ]]; then
    echo "On macOS ensure Homebrew PHP has xml/intl/fileinfo/exif: brew install php@${php_ver}"
  fi

  # 若仍缺（如宝塔 PHP），再次尝试 php.ini 启用
  missing=()
  for ext in "${needed[@]}"; do
    "$PHP_EXE" -m 2>/dev/null | grep -qxi "^${ext}$" || missing+=("$ext")
  done
  if [[ ${#missing[@]} -gt 0 ]]; then
    local ini_exts=()
    for ext in exif fileinfo; do
      printf '%s\n' "${missing[@]}" | grep -qxi "^${ext}$" && ini_exts+=("$ext")
    done
    [[ ${#ini_exts[@]} -gt 0 ]] && enable_php_ext_via_ini "${ini_exts[@]}" 2>/dev/null || true
  fi

  missing=()
  for ext in "${needed[@]}"; do
    "$PHP_EXE" -m 2>/dev/null | grep -qxi "^${ext}$" || missing+=("$ext")
  done
  if [[ ${#missing[@]} -gt 0 ]]; then
    echo "WARNING: These PHP extensions are still missing: ${missing[*]}. run.php may fail." >&2
    echo "  Debian/Ubuntu: sudo apt install -y php${php_ver}-xml php${php_ver}-intl php${php_ver}-fileinfo php${php_ver}-exif php${php_ver}-mbstring" >&2
    echo "  BT Panel: Enable exif, fileinfo in 软件商店 -> PHP -> 安装扩展" >&2
    if printf '%s\n' "${missing[@]}" | grep -qxi '^brotli$'; then
      echo "ERROR: brotli is required (FPC html-disk). Install libbrotli-dev then: pecl install brotli" >&2
      echo "  or: $0 --rebuild-php php" >&2
      return 1
    fi
  fi
  return 0
}

# 若 setup/server_installer/run.php 不存在，说明代码未安装：按 -b 指定分支拉取，未指定则 master
# 已通过 root→weline 重执行，此处始终由 weline 执行
if [[ ! -f "$ROOT/setup/server_installer/run.php" ]]; then
  ensure_git_installed || { echo "ERROR: Git is required to install code. Install Git and re-run." >&2; exit 1; }
  echo "run.php not found. Installing framework code from gitee (branch: $BRANCH)..."
  if [[ -d "$ROOT/.git" ]]; then
    git -C "$ROOT" fetch origin 2>/dev/null || true
    git -C "$ROOT" checkout "$BRANCH" 2>/dev/null || git -C "$ROOT" pull origin "$BRANCH" 2>/dev/null || true
  else
    tmp_clone=$(mktemp -d 2>/dev/null) || tmp_clone="/tmp/weline-clone-$$"
    if ! git clone -b "$BRANCH" "$WELINE_REPO_URL" "$tmp_clone"; then
      echo "ERROR: Clone failed. Manual: git clone -b $BRANCH $WELINE_REPO_URL ." >&2
      rm -rf "$tmp_clone"
      exit 1
    fi
    if [[ ! -f "$tmp_clone/setup/server_installer/run.php" ]]; then
      echo "ERROR: Branch $BRANCH has no run.php. Try -b master or another branch." >&2
      rm -rf "$tmp_clone"
      exit 1
    fi
    cp -R "$tmp_clone"/. "$ROOT/"
    rm -rf "$tmp_clone"
  fi
  if [[ ! -f "$ROOT/setup/server_installer/run.php" ]]; then
    echo "ERROR: Code install failed. Ensure setup/server_installer/run.php exists." >&2
    exit 1
  fi
  echo "Code installed (branch: $BRANCH)."
fi

# 在运行 run.php 前必须已安装 Framework 声明的 PHP 扩展（避免 Class \"DOMDocument\" not found 等）
ensure_framework_php_extensions

# 将项目目录权限设为 weline（root 时）或当前用户；不允许项目归属 root
fix_project_ownership() {
  local owner_user owner_group
  if [[ "$PLATFORM" == "linux" ]] && [[ "$(id -u)" -eq 0 ]]; then
    owner_user="$WELINE_USER"
    owner_group="$WELINE_USER"
  else
    owner_user="$(whoami)"
    owner_group="$(id -gn)"
  fi
  echo "Setting project directory ownership to $owner_user:$owner_group..."
  if [[ "$PLATFORM" == "linux" ]]; then
    run_privileged chown -R "$owner_user":"$owner_group" "$ROOT" 2>/dev/null || true
  elif [[ "$PLATFORM" == "mac" ]]; then
    # Mac 下需要 sudo 来修改可能由其他用户/root 创建的文件权限
    if sudo -n true 2>/dev/null; then
      sudo chown -R "$owner_user":"$owner_group" "$ROOT" 2>/dev/null || true
    else
      echo "需要 sudo 权限来设置项目目录所有权（如需输入密码请输入本机登录密码）..."
      sudo chown -R "$owner_user":"$owner_group" "$ROOT" 2>/dev/null || {
        echo "WARNING: 无法设置项目目录所有权。如遇权限问题，请手动执行："
        echo "  sudo chown -R $owner_user:$owner_group $ROOT"
      }
    fi
  fi
}
fix_project_ownership

# root 阶段已在重执行前设置 safe.directory，此处无需重复
echo ""
RUN_ARGS=()
[[ "$FORCE_INSTALL" == true ]] && RUN_ARGS+=("-f")
[[ "$AUTO_UPGRADE" == true ]] && RUN_ARGS+=("-y")
[[ -n "$ENV_FILE_ARG" ]] && RUN_ARGS+=("--env-file" "$ENV_FILE_ARG")
# 已通过 root→weline 重执行，此处始终由 weline 执行。
# run.php 另有 root→部署用户自降权与 bin/w 命令包装（防直接 php run.php 以 root 安装污染 crontab/var）。
if [[ -f "$ROOT/setup/server_installer/bootstrap_php_ini.php" ]] && [[ -x "$PHP_EXE" || -f "$PHP_EXE" ]]; then
  echo "Pre-configuring php.ini (opcache file_cache for Windows ASLR)..."
  "$PHP_EXE" -d opcache.enable=0 -d opcache.enable_cli=0 "$ROOT/setup/server_installer/bootstrap_php_ini.php" || {
    echo "WARNING: bootstrap_php_ini failed; run.php may hit Opcache ASLR fatal on Windows." >&2
  }
fi
(cd "$ROOT" && env WELINE_USER="$WELINE_USER" "$PHP_EXE" setup/server_installer/run.php "${RUN_ARGS[@]}") || exit 1
echo ""
cd "$ROOT"

# 全局 `weline` CLI：任意目录执行，等价项目 PHP + bin/w；始终以部署用户（默认 weline）身份跑。
# 写入 /usr/local/bin/weline（实体脚本，内嵌 ROOT/PHP/USER，避免软链丢根路径）。
install_weline_global_cli() {
  local php_bin="$SERVER_DIR/php/bin/php"
  local bin_w="$ROOT/bin/w"
  local deploy_user="${WELINE_USER:-weline}"
  local target="/usr/local/bin/weline"
  local tmp

  if [[ ! -x "$php_bin" ]]; then
    echo "  跳过全局 weline CLI：未找到 $php_bin" >&2
    return 1
  fi
  if [[ ! -f "$bin_w" ]]; then
    echo "  跳过全局 weline CLI：未找到 $bin_w" >&2
    return 1
  fi

  tmp="$(mktemp "${TMPDIR:-/tmp}/weline-cli.XXXXXX")"
  cat >"$tmp" <<EOF
#!/usr/bin/env bash
# Generated by bin/install.bash — global Weline CLI (php bin/w …)
# Example: weline s:up   →   \$PHP \$ROOT/bin/w s:up  (as user ${deploy_user})
set -euo pipefail
ROOT=$(printf '%q' "$ROOT")
PHP=$(printf '%q' "$php_bin")
BIN_W=$(printf '%q' "$bin_w")
DEPLOY_USER=$(printf '%q' "$deploy_user")

if [[ ! -x "\$PHP" ]]; then
  echo "weline: project php missing: \$PHP" >&2
  exit 127
fi
if [[ ! -f "\$BIN_W" ]]; then
  echo "weline: bin/w missing: \$BIN_W" >&2
  exit 127
fi

cd "\$ROOT" || exit 1

current="\$(id -un 2>/dev/null || true)"
if [[ "\$current" == "\$DEPLOY_USER" ]]; then
  exec "\$PHP" "\$BIN_W" "\$@"
fi

if command -v runuser >/dev/null 2>&1; then
  exec runuser -u "\$DEPLOY_USER" -- "\$PHP" "\$BIN_W" "\$@"
fi
if command -v sudo >/dev/null 2>&1; then
  exec sudo -u "\$DEPLOY_USER" -- "\$PHP" "\$BIN_W" "\$@"
fi

echo "weline: cannot switch to user \$DEPLOY_USER (need runuser or sudo)" >&2
exit 1
EOF
  chmod 755 "$tmp"

  # 确保仓内可移植入口可执行（相对项目根解析；全局命令用下方内嵌 ROOT 的副本）
  if [[ -f "$ROOT/bin/weline" ]]; then
    chmod 755 "$ROOT/bin/weline" 2>/dev/null || true
  fi

  if ! sudo -n true 2>/dev/null; then
    echo "安装全局 weline 命令需要 sudo 权限（输入密码后继续）："
    if ! sudo true; then
      rm -f "$tmp"
      echo "  sudo 失败：可用项目内入口: $ROOT/bin/weline …" >&2
      echo "  或手动: sudo install -m 755 $tmp $target" >&2
      return 1
    fi
  fi
  sudo install -m 755 "$tmp" "$target"
  rm -f "$tmp"
  echo "  ✓ $target  (as user $deploy_user → $php_bin bin/w …)"
  return 0
}

# 将项目 php/psql/w 软链到 /usr/local/bin，并安装全局 weline CLI
# 当存在 extend/server/php 时自动执行；或显式传 --link-system 时执行
ensure_system_bin_links() {
  local did_link=0 failed=0
  [[ ! -d /usr/local/bin ]] && { sudo mkdir -p /usr/local/bin || true; }

  # 先测一次 sudo 是否可用（让密码提示正常显示，不吞 stderr）
  if ! sudo -n true 2>/dev/null; then
    echo "创建系统软链需要 sudo 权限（输入密码后继续）："
    if ! sudo true; then
      echo "  sudo 验证失败，无法创建 /usr/local/bin 软链。" >&2
      echo "  请安装完成后手动执行:" >&2
      echo "    sudo ln -sf $SERVER_DIR/php/bin/php /usr/local/bin/php" >&2
      echo "    sudo ln -sf $SERVER_DIR/pgsql/bin/psql /usr/local/bin/psql" >&2
      echo "    sudo ln -sf $ROOT/bin/w /usr/local/bin/w" >&2
      echo "    # 全局 weline：重跑安装或见 install_weline_global_cli" >&2
      return 1
    fi
  fi

  if [[ -x "$SERVER_DIR/php/bin/php" ]]; then
    echo "正在创建软链: /usr/local/bin/php -> $SERVER_DIR/php/bin/php"
    sudo ln -sf "$SERVER_DIR/php/bin/php" "/usr/local/bin/php${PHP_VERSION//./}" && did_link=1
    sudo ln -sf "$SERVER_DIR/php/bin/php" /usr/local/bin/php && did_link=1
  fi
  if [[ -x "$SERVER_DIR/pgsql/bin/psql" ]]; then
    echo "正在创建软链: /usr/local/bin/psql -> $SERVER_DIR/pgsql/bin/psql"
    sudo ln -sf "$SERVER_DIR/pgsql/bin/psql" /usr/local/bin/psql && did_link=1
  fi
  if [[ -x "$ROOT/bin/w" ]]; then
    echo "正在创建软链: /usr/local/bin/w -> $ROOT/bin/w"
    sudo ln -sf "$ROOT/bin/w" /usr/local/bin/w && did_link=1
  fi

  echo "正在安装全局命令: /usr/local/bin/weline"
  if install_weline_global_cli; then
    did_link=1
  else
    failed=1
  fi

  # 验证软链
  if [[ -x "$SERVER_DIR/php/bin/php" ]]; then
    local actual_php expect_php
    actual_php="$(readlink -f /usr/local/bin/php 2>/dev/null || true)"
    expect_php="$(readlink -f "$SERVER_DIR/php/bin/php" 2>/dev/null || echo "$SERVER_DIR/php/bin/php")"
    if [[ "$actual_php" == "$expect_php" ]]; then
      echo "  ✓ /usr/local/bin/php -> $actual_php"
    else
      echo "  ✗ /usr/local/bin/php 指向 ${actual_php:-未知}，期望 $expect_php" >&2
      echo "  请手动执行: sudo ln -sf $SERVER_DIR/php/bin/php /usr/local/bin/php" >&2
      failed=1
    fi
  fi
  if [[ -x /usr/local/bin/weline ]]; then
    echo "  ✓ /usr/local/bin/weline  (try: weline s:up)"
  else
    echo "  ✗ /usr/local/bin/weline 未安装" >&2
    failed=1
  fi
  if [[ $did_link -eq 1 ]] && [[ $failed -eq 0 ]]; then
    echo "已将项目 php/psql/w 软链到 /usr/local/bin，并安装全局 weline CLI"
  fi
}
if [[ "$LINK_SYSTEM" == true ]] || [[ -x "$SERVER_DIR/php/bin/php" ]]; then
  ensure_system_bin_links
fi

# 项目快捷命令：首次安装给项目命名（15 秒无输入自动跳过；已有别名时不重复询问）
if [[ -n "$PHP_EXE" ]] && [[ -x "$PHP_EXE" ]] && [[ -f "$ROOT/bin/w" ]]; then
  echo ""
  echo "项目快捷命令（可选）："
  ( cd "$ROOT" && "$PHP_EXE" "$ROOT/bin/w" shell:alias --ask ) || true
fi

# 验证 PATH 是否添加成功（新登录 shell 中 php/w 是否指向项目安装）
verify_path_added() {
  local ok=1
  local msg=""
  # 直接用 hash -r 清除缓存后检查当前 shell（不嵌套 sudo）
  hash -r 2>/dev/null || true
  local found_php found_w
  found_php="$(command -v php 2>/dev/null || true)"
  found_w="$(command -v w 2>/dev/null || true)"
  if [[ -x "$SERVER_DIR/php/bin/php" ]]; then
    local expect_real
    expect_real="$(readlink -f "$SERVER_DIR/php/bin/php" 2>/dev/null || echo "$SERVER_DIR/php/bin/php")"
    local found_real
    found_real="$(readlink -f "$found_php" 2>/dev/null || echo "$found_php")"
    if [[ -z "$found_php" ]] || [[ "$found_real" != "$expect_real" ]]; then
      ok=0
      msg="php 指向 ${found_php:-未找到}（实际 ${found_real:-未知}），期望 $expect_real"
    fi
  fi
  if [[ -x "$ROOT/bin/w" ]] && [[ -z "$found_w" ]]; then
    ok=0
    msg="${msg:+$msg; }w 命令未找到"
  fi
  local found_weline
  found_weline="$(command -v weline 2>/dev/null || true)"
  if [[ ! -x /usr/local/bin/weline ]] && [[ -z "$found_weline" ]]; then
    ok=0
    msg="${msg:+$msg; }weline 命令未找到"
  fi
  if [[ $ok -eq 0 ]] && [[ -n "$msg" ]]; then
    echo "" >&2
    printf '\033[33mWARNING: PATH 验证未通过 - %s\033[0m\n' "$msg" >&2
    echo "  请手动执行:" >&2
    echo "    sudo ln -sf $SERVER_DIR/php/bin/php /usr/local/bin/php" >&2
    echo "    sudo ln -sf $ROOT/bin/w /usr/local/bin/w" >&2
    echo "    # 全局 weline：重跑 bash bin/install.bash --path-only 或带 --link-system" >&2
    echo "  然后: hash -r  或新开终端" >&2
    echo "" >&2
  else
    echo "PATH 验证通过: php=$(command -v php) -> $(readlink -f "$(command -v php)" 2>/dev/null || echo "?")"
    if [[ -x /usr/local/bin/weline ]]; then
      echo "  weline=$(command -v weline 2>/dev/null || echo /usr/local/bin/weline)  (例: weline s:up)"
    fi
  fi
}
verify_path_added

echo "Done. php, pgsql and bin (w / weline) have been added to PATH (project paths prepended, override system PHP)."
echo "  Linux: ~/.bashrc, ~/.profile, /etc/profile.d/weline-path.sh (login)  |  Mac: ~/.zshrc, ~/.zprofile"
echo "To use in this terminal now:  source ~/.bashrc   (Linux) or source ~/.zshrc   (Mac)"
echo "Or open a new terminal window. Then you can run: weline setup:upgrade   (or: php bin/w setup:upgrade)"
echo "Current directory is now project root: $ROOT"
