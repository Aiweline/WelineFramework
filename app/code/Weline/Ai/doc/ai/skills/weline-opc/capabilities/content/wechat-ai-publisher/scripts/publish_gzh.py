#!/usr/bin/env python3
"""
排版 HTML → 微信公众号草稿（publish_gzh）

接收外部排版器输出的 HTML（<section>…</section> 干净片段），
自动压缩上传封面、扫描并上传替换正文图（本地路径 / http 外链 → 微信素材 url），
调用 create_draft 建草稿并归档。支持 --dry-run 预演（不联网、不发草稿）。

用法：
  python3 publish_gzh.py \
    --html  文章_排版_摸鱼绿.html \
    --cover cover.png \
    --title "文章标题" \
    --author "作者名" \
    --digest "摘要（≤50字）" \
    [--out-dir articles/published] \
    [--dry-run] \
    [--app_id ... --app_secret ...]
"""
import os
import re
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

import json
import argparse
import tempfile
from datetime import datetime
from pathlib import Path

SCRIPT_DIR = Path(__file__).parent.resolve()
sys.path.insert(0, str(SCRIPT_DIR))

# 依赖自检 —— 缺库时给可照做的提示，而不是抛一句 ModuleNotFoundError
for _mod, _pkg in (("requests", "requests"), ("PIL", "Pillow")):
    try:
        __import__(_mod)
    except ImportError:
        print(f"错误：缺少依赖 {_pkg}。请先安装：", file=sys.stderr)
        print(f"  pip install -r {SCRIPT_DIR.parent / 'requirements.txt'}", file=sys.stderr)
        sys.exit(1)

import config
import compress_image
import upload_material
import create_draft

try:
    import requests
except ImportError:
    requests = None

APP_ID = ''
APP_SECRET = ''
WECHAT_WX_DOMAINS = ('mmbiz.qpic.cn', 'qpic.cn')


def _load_config(args):
    global APP_ID, APP_SECRET
    cfg = config.get_wechat_config()
    APP_ID = args.app_id or cfg.get('app_id', '')
    APP_SECRET = args.app_secret or cfg.get('app_secret', '')
    # 兜底：读用户全局微信凭证
    if not APP_ID or not APP_SECRET:
        alt = Path(os.path.expanduser(os.environ.get('WECHAT_ENV_FILE', '~/.workbuddy/wechat-publisher.env')))
        if alt.exists():
            with open(alt, 'r', encoding='utf-8') as f:
                for line in f:
                    line = line.strip()
                    if line and not line.startswith('#') and '=' in line:
                        k, v = line.split('=', 1)
                        if k.strip() == 'WECHAT_APP_ID':
                            APP_ID = APP_ID or v.strip()
                        elif k.strip() == 'WECHAT_APP_SECRET':
                            APP_SECRET = APP_SECRET or v.strip()
    if not APP_ID or not APP_SECRET:
        print("错误: 缺少微信公众号配置（在本 skill 目录放 .env，或用 --app_id/--app_secret 传入，"
              "或放置 ~/.workbuddy/wechat-publisher.env）", file=sys.stderr)
        sys.exit(1)


def _resolve_image(src):
    """返回可上传的本地文件路径；微信域返回 None（保留）；无法处理返回 None。"""
    if any(d in src for d in WECHAT_WX_DOMAINS):
        return None
    if src.startswith('http://') or src.startswith('https://'):
        if requests is None:
            print(f"⚠️ 缺少 requests，无法下载外链图：{src}", file=sys.stderr)
            return None
        try:
            r = requests.get(src, timeout=30)
            r.raise_for_status()
            ext = os.path.splitext(src.split('?')[0])[1] or '.jpg'
            if not ext.startswith('.'):
                ext = '.jpg'
            tmp = tempfile.NamedTemporaryFile(suffix=ext, delete=False)
            tmp.write(r.content)
            tmp.close()
            return tmp.name
        except Exception as e:
            print(f"⚠️ 外链图下载失败，跳过：{src} ({e})", file=sys.stderr)
            return None
    p = os.path.expanduser(src)
    if os.path.isfile(p):
        return p
    print(f"⚠️ 图片不存在且非微信域，跳过：{src}", file=sys.stderr)
    return None


def process_images(html):
    """扫描 HTML 中的 <img src>，上传并替换为微信 url。返回 (新html, 处理清单)。"""
    srcs = re.findall(r'<img[^>]+src="([^"]+)"', html)
    report = []
    seen = set()
    for src in srcs:
        if src in seen:
            continue
        seen.add(src)
        if any(d in src for d in WECHAT_WX_DOMAINS):
            report.append((src, '微信域,保留'))
            continue
        local = _resolve_image(src)
        if not local:
            report.append((src, '跳过(无法处理)'))
            continue
        try:
            res = upload_material.upload_material(APP_ID, APP_SECRET, local)
        except Exception as e:
            report.append((src, f'上传失败:{e}'))
            continue
        url = res.get('url')
        if not url:
            report.append((src, '上传无url,跳过'))
            continue
        html = html.replace(f'src="{src}"', f'src="{url}"')
        report.append((src, '已替换为微信url'))
    return html, report


def _unique_imgs(html):
    srcs = re.findall(r'<img[^>]+src="([^"]+)"', html)
    out = []
    for s in srcs:
        if s not in out:
            out.append(s)
    return out


def main():
    parser = argparse.ArgumentParser(
        description="排版 HTML → 公众号草稿（压缩封面→上传→正文图替换→建草稿→归档）",
        formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--html', required=True, help='排版好的 HTML 文件路径')
    parser.add_argument('--cover', required=True, help='封面图路径')
    parser.add_argument('--title', required=True, help='文章标题')
    parser.add_argument('--author', default='', help='作者名（留空则不设置）')
    parser.add_argument('--digest', default=None, help='摘要（≤50字，可选）')
    parser.add_argument('--out-dir', default=str(SCRIPT_DIR.parent / 'articles' / 'published'),
                        help='归档目录（默认 <skill>/articles/published）')
    parser.add_argument('--dry-run', action='store_true',
                        help='预演：不压缩上传、不建草稿，仅打印图片处理清单与将提交的参数')
    parser.add_argument('--app-id', '--app_id', '--WECHAT_APP_ID', dest='app_id',
                        default=None, help='AppID（覆盖 .env）。三种写法都认')
    parser.add_argument('--app-secret', '--app_secret', '--WECHAT_APP_SECRET', dest='app_secret',
                        default=None, help='AppSecret（覆盖 .env）。三种写法都认')
    args = parser.parse_args()

    if not os.path.isfile(args.html):
        print(f"错误: HTML 不存在：{args.html}", file=sys.stderr)
        sys.exit(1)
    with open(args.html, 'r', encoding='utf-8') as f:
        html = f.read()

    unique_srcs = _unique_imgs(html)
    print(f"📄 HTML 读取完成，正文长度 {len(html)} 字符，检测到 {len(unique_srcs)} 张图片", file=sys.stderr)

    if args.dry_run:
        print("🔍 DRY-RUN 模式（不联网、不建草稿）", file=sys.stderr)
        for s in unique_srcs:
            tag = '微信域,保留' if any(d in s for d in WECHAT_WX_DOMAINS) else '将上传替换(本地/外链)'
            print(f"   · {s[:80]} → {tag}", file=sys.stderr)
        print(f"📝 将建草稿：title={args.title}  author={args.author}  cover={args.cover}", file=sys.stderr)
        print("✅ DRY-RUN 完成，未执行任何微信 API 调用", file=sys.stderr)
        return

    _load_config(args)

    # 1. 压缩封面
    cover_out = os.path.join(tempfile.gettempdir(), f"gzh_cover_{os.getpid()}.jpg")
    compress_image.compress_image(args.cover, cover_out, max_size_kb=800)
    print(f"📦 封面已压缩：{cover_out}", file=sys.stderr)

    # 2. 封面上传
    cover_res = upload_material.upload_material(APP_ID, APP_SECRET, cover_out)
    thumb_media_id = cover_res.get('thumb_media_id')
    if not thumb_media_id:
        print(f"错误: 封面上传失败：{cover_res}", file=sys.stderr)
        sys.exit(1)
    print(f"🖼️ 封面上传成功 thumb_media_id={thumb_media_id}", file=sys.stderr)

    # 3. 正文图处理
    html, report = process_images(html)
    for src, status in report:
        print(f"   · 图片 {status}", file=sys.stderr)

    # 4. 建草稿
    result = create_draft.create_draft(
        app_id=APP_ID, app_secret=APP_SECRET,
        title=args.title, content=html,
        thumb_media_id=thumb_media_id,
        author=args.author, digest=args.digest,
    )
    if result.get('status') != 'success':
        print(f"错误: 建草稿失败：{result}", file=sys.stderr)
        sys.exit(1)
    media_id = result.get('media_id')
    print(f"📝 草稿已创建 media_id={media_id}", file=sys.stderr)

    # 5. 归档
    out_dir = Path(args.out_dir)
    out_dir.mkdir(parents=True, exist_ok=True)
    date = datetime.now().strftime('%Y%m%d')
    stem = re.sub(r'[\\/:*?"<>|]', '', args.title).strip()[:40] or 'article'
    html_dst = out_dir / f"{date}_{stem}.html"
    meta_dst = out_dir / f"{date}_{stem}_meta.json"
    with open(html_dst, 'w', encoding='utf-8') as f:
        f.write(html)
    with open(meta_dst, 'w', encoding='utf-8') as f:
        json.dump({
            'title': args.title,
            'media_id': media_id,
            'thumb_media_id': thumb_media_id,
            'source_html': os.path.abspath(args.html),
            'theme': 'custom-html',
            'created_at': datetime.now().isoformat(),
        }, f, ensure_ascii=False, indent=2)
    print(f"📁 已归档：{html_dst}", file=sys.stderr)
    print(f"\n✅ 完成！草稿 media_id={media_id}（默认仅存草稿，群发请在公众号后台确认）")


if __name__ == '__main__':
    main()
