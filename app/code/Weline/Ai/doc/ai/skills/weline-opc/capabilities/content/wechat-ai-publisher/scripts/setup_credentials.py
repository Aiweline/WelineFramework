#!/usr/bin/env python3
"""
公众号凭证配置助手

微信发布要在配置里填 AppID / AppSecret —— 这是新手最容易卡住的一步，
而且填完还常撞上「IP 不在白名单」这类错误，报错只有一串数字。

这个脚本帮你：检测现有配置 → 引导填入 → 联网验证 → 写回配置，并把错误码翻译成人话。

用法：
  python3 setup_credentials.py                       # 交互式引导（推荐）
  python3 setup_credentials.py --check               # 只检查现有配置能不能用
  python3 setup_credentials.py --app-id wx... --app-secret ...    # 直接给参数
  python3 setup_credentials.py --dry-run             # 只验证，不写文件

零依赖：只用 Python 标准库（不要求装 requests）。

⚠️ 验证会真实调用微信接口获取一次 access_token。若你正跑着定时发布任务，
   建议错开时间 —— 新 token 会使旧的失效。
"""
import argparse
import getpass
import json
import os
import re
import shutil
import sys
# Windows 控制台兼容：中文版 cmd 默认 GBK 代码页，输出 emoji 会抛 UnicodeEncodeError
if sys.platform == 'win32':
    def _fix_console_encoding():
        for _s in (sys.stdout, sys.stderr):
            try:
                _s.reconfigure(encoding='utf-8', errors='replace')
            except Exception:
                pass
    _fix_console_encoding()

import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

TOKEN_API = "https://api.weixin.qq.com/cgi-bin/token"
SKILL_DIR = Path(__file__).resolve().parent.parent
DEFAULT_ENV = SKILL_DIR / ".env"

ERRCODE_HINT = {
    40013: "AppID 无效。检查是否复制完整 —— 通常是 wx 开头加 16 位字符。",
    40125: "AppSecret 无效。AppSecret 只在生成时显示一次，若重置过要同步更新这里。",
    40164: "调用方 IP 不在白名单。到公众号后台「开发 → 基本配置 → IP 白名单」"
           "把下面这个 IP 加进去，再重跑本脚本。",
    45009: "接口调用超过当日限额，明天再试。",
    48001: "该接口未授权 —— 确认这个公众号是「服务号」且已认证（订阅号部分接口不可用）。",
    -1: "微信侧系统繁忙，稍后重试。",
}


def env_path():
    return Path(os.environ.get("WECHAT_ENV_FILE", DEFAULT_ENV))


def parse_env_file(path):
    cfg = {}
    if not path.exists():
        return cfg
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, v = line.split("=", 1)
        cfg[k.strip()] = v.strip()
    return cfg


def detect_existing():
    """按优先级找现有凭证：环境变量 > WECHAT_ENV_FILE > skill 目录 .env"""
    found = {}
    for k in ("WECHAT_APP_ID", "WECHAT_APP_SECRET"):
        if os.environ.get(k):
            found[k] = (os.environ[k], "环境变量")
    if not found:
        p = env_path()
        cfg = parse_env_file(p)
        for k in ("WECHAT_APP_ID", "WECHAT_APP_SECRET"):
            if cfg.get(k) and not cfg[k].startswith("wx你的"):
                found[k] = (cfg[k], str(p))
    return found


def mask(secret):
    if not secret or len(secret) < 8:
        return "****"
    return f"{secret[:4]}…{secret[-4:]}（共 {len(secret)} 位）"


def verify(app_id, app_secret, timeout=15):
    """返回 (ok, 信息)。成功时信息是 access_token。"""
    qs = urllib.parse.urlencode({
        "grant_type": "client_credential",
        "appid": app_id,
        "secret": app_secret,
    })
    try:
        with urllib.request.urlopen(f"{TOKEN_API}?{qs}", timeout=timeout) as r:
            data = json.loads(r.read().decode("utf-8"))
    except urllib.error.URLError as e:
        return False, f"网络请求失败：{e.reason}。检查网络或代理后重试。"
    except Exception as e:
        return False, f"请求异常：{e}"

    if data.get("access_token"):
        return True, data["access_token"]

    code = data.get("errcode")
    msg = data.get("errmsg", "")
    hint = ERRCODE_HINT.get(code, msg or "未知错误")
    extra = ""
    if code == 40164:
        ip = re.search(r"invalid ip ([0-9a-fA-F:.]+)", msg)
        if ip:
            extra = f"\n      需要加入白名单的 IP：{ip.group(1)}"
    return False, f"errcode {code}：{hint}{extra}"


def write_env(path, app_id, app_secret):
    """写入/更新 .env，保留其它字段，写前备份。"""
    lines = []
    if path.exists():
        for line in path.read_text(encoding="utf-8").splitlines():
            s = line.strip()
            if s.startswith("WECHAT_APP_ID=") or s.startswith("WECHAT_APP_SECRET="):
                continue
            lines.append(line)
        shutil.copy2(path, str(path) + ".bak")
        print(f"  已备份原配置 → {path.name}.bak")

    lines.append(f"WECHAT_APP_ID={app_id}")
    lines.append(f"WECHAT_APP_SECRET={app_secret}")
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text("\n".join(lines).rstrip() + "\n", encoding="utf-8")
    if os.name != "nt":
        os.chmod(path, 0o600)
        perm = "（权限已设为仅本人可读）"
    else:
        perm = "（Windows 下请自行确认该文件的访问权限）"
    print(f"  已写入 {path}{perm}")


def main():
    p = argparse.ArgumentParser(
        description="公众号凭证配置助手（检测 / 引导 / 验证 / 写回）",
        formatter_class=argparse.RawDescriptionHelpFormatter,
        epilog="AppID 在公众号后台「开发 → 基本配置」里；AppSecret 需点「重置」才显示，只显示一次。")
    p.add_argument("--check", action="store_true", help="只检查现有配置是否可用")
    p.add_argument("--app-id", help="AppID（不给则交互输入）")
    p.add_argument("--app-secret", help="AppSecret（不给则交互输入，输入时不回显）")
    p.add_argument("--dry-run", action="store_true", help="只验证，不写配置文件")
    args = p.parse_args()

    print("公众号凭证配置助手")
    print("=" * 56)

    # ---- 检测现状 ----
    existing = detect_existing()
    if existing:
        print("检测到现有配置：")
        for k, (v, src) in existing.items():
            shown = mask(v) if "SECRET" in k else v
            print(f"  {k:<20} {shown}  来源：{src}")
    else:
        print("未检测到现有配置。")
    print()

    app_id = args.app_id or (existing.get("WECHAT_APP_ID", (None,))[0])
    secret = args.app_secret or (existing.get("WECHAT_APP_SECRET", (None,))[0])

    # ---- 只检查模式 ----
    if args.check:
        if not app_id or not secret:
            print("结论：配置不完整，无法验证。")
            print("      跑一次 python3 setup_credentials.py 进入引导配置。")
            sys.exit(1)
        print("正在验证（会真实调用微信接口）…")
        ok, info = verify(app_id, secret)
        if ok:
            print("结论：凭证可用 ✓（已成功获取 access_token）")
            sys.exit(0)
        print(f"结论：验证失败 —— {info}")
        sys.exit(2)

    # ---- 引导输入 ----
    if not app_id:
        print("【第 1 步】AppID")
        print("  在公众号后台「开发 → 基本配置」里，形如 wx 开头的一串。")
        app_id = input("  AppID：").strip()
    if not secret:
        print("\n【第 2 步】AppSecret")
        print("  同一页面点「重置」才显示，只显示一次，务必当场复制。")
        secret = getpass.getpass("  AppSecret（输入时不回显）：").strip()

    if not app_id or not secret:
        print("错误：AppID 和 AppSecret 都不能为空。", file=sys.stderr)
        sys.exit(1)

    # ---- 验证 ----
    print("\n【第 3 步】联网验证")
    print("  正在调用微信接口…（会获取一次 access_token）")
    ok, info = verify(app_id, secret)
    if ok:
        print("  验证通过 ✓ 凭证可用")
    else:
        print(f"  验证失败 ✗")
        print(f"      {info}")
        print()
        ans = input("  仍然写入配置吗？(y/N)：").strip().lower()
        if ans != "y":
            print("已取消，未写入任何文件。")
            sys.exit(2)

    # ---- 写入 ----
    if args.dry_run:
        print("\n--dry-run：不写文件。验证结果如上。")
        return

    print("\n【第 4 步】写入配置")
    path = env_path()
    write_env(path, app_id, secret)

    print()
    print("完成。下一步：")
    print(f"  1. 验证一次：python3 {Path(__file__).name} --check")
    print("  2. 检查环境是否齐全：python3 check_env.py")
    print("  3. 首次发布建议带 --dry-run 预演，确认无误再去掉")
    if not ok:
        print()
        print("⚠️ 凭证未通过验证，发布时会失败。请先按上面的提示解决。")


if __name__ == "__main__":
    main()
