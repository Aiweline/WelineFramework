#!/usr/bin/env python3
"""按 ink-paper-lockup 风格渲染社媒封面 / 横幅（确定性排版，文字不由生图模型生成）。

用法：
  python3 render_brand_banner.py --config <site>/media-social/brand-banner.json
  python3 render_brand_banner.py --config ... --out-dir /tmp/preview --only facebook

配置见 references/brand-banner-style.md。脚本只依赖 Pillow。
"""

from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont

CANON_W, CANON_H = 1640, 624

DEFAULT_FONTS = {
    "cjk": "/System/Library/Fonts/Supplemental/Songti.ttc",
    "cjk_index": 0,
    "latin": "/System/Library/Fonts/Supplemental/Baskerville.ttc",
    "latin_regular": 0,
    "latin_bold": 1,
}

DEFAULT_PALETTE = {
    "paper": "#F7F2E9",
    "red": "#8E2A24",
    "red_deep": "#8E1E1A",
    "ink": "#211D1A",
    "ink_soft": "#443A32",
    "ink_cn": "#605448",
    "gold": "#B08D57",
    "gold_line": "#BFA46A",
    "watermark": "#78604C",
}

TOP_BAR_STOPS = [
    (0.00, "#8E2A24"),
    (0.35, "#962C25"),
    (0.62, "#AC372B"),
    (0.82, "#BF6E29"),
    (1.00, "#C89E27"),
]


def rgb(value: str) -> tuple[int, int, int]:
    value = value.lstrip("#")
    return tuple(int(value[i:i + 2], 16) for i in (0, 2, 4))


def font(path: str, size: int, index: int = 0) -> ImageFont.FreeTypeFont:
    return ImageFont.truetype(path, max(size, 1), index=index)


def text_width(draw: ImageDraw.ImageDraw, text: str, f: ImageFont.FreeTypeFont, tracking: float = 0) -> float:
    if not text:
        return 0
    return sum(draw.textlength(ch, font=f) + tracking for ch in text) - tracking


def draw_tracked(draw, xy, text, f, fill, tracking: float = 0) -> float:
    x, y = xy
    for ch in text:
        draw.text((x, y), ch, font=f, fill=fill)
        x += draw.textlength(ch, font=f) + tracking
    return x


def fit_font(draw, path, index, size, text, tracking, max_w):
    while size > 8:
        f = font(path, size, index)
        if text_width(draw, text, f, tracking) <= max_w:
            return f
        size -= 1
    return font(path, 8, index)


def cover(im: Image.Image, w: int, h: int, anchor_x: float = 1.0, anchor_y: float = 1.0) -> Image.Image:
    src_w, src_h = im.size
    scale = max(w / src_w, h / src_h)
    nw, nh = int(round(src_w * scale)), int(round(src_h * scale))
    resized = im.resize((nw, nh), Image.LANCZOS)
    x0 = int(round((nw - w) * anchor_x))
    y0 = int(round((nh - h) * anchor_y))
    return resized.crop((x0, y0, x0 + w, y0 + h))


def paper_veil(w: int, h: int) -> Image.Image:
    veil = Image.new("L", (w, 1), 0)
    draw = ImageDraw.Draw(veil)
    for x in range(w):
        t = x / max(w - 1, 1)
        if t < 0.5:
            alpha = 235 - int(215 * (t / 0.5))
        elif t < 0.72:
            alpha = 20 - int(20 * ((t - 0.5) / 0.22))
        else:
            alpha = 0
        draw.point((x, 0), alpha)
    return veil.resize((w, h))


def top_bar(w: int, h: int) -> Image.Image:
    bar = Image.new("RGB", (w, h))
    draw = ImageDraw.Draw(bar)
    stops = [(pos, rgb(color)) for pos, color in TOP_BAR_STOPS]
    for x in range(w):
        t = x / max(w - 1, 1)
        for i in range(len(stops) - 1):
            a, ca = stops[i]
            b, cb = stops[i + 1]
            if a <= t <= b:
                k = (t - a) / (b - a)
                color = tuple(int(ca[j] + (cb[j] - ca[j]) * k) for j in range(3))
                draw.line([(x, 0), (x, h)], fill=color)
                break
    return bar


def logo_disc(source: Path, crop_box, size: int) -> tuple[Image.Image, Image.Image]:
    im = Image.open(source).convert("RGB")
    if crop_box:
        im = im.crop(tuple(crop_box))
    im = im.resize((size, size), Image.LANCZOS)
    mask = Image.new("L", (size, size), 0)
    ImageDraw.Draw(mask).ellipse((0, 0, size - 1, size - 1), fill=255)
    return im, mask


def design_layer(cfg: dict) -> Image.Image:
    brand = cfg.get("brand", {})
    copy = cfg.get("copy", {})
    palette = {**DEFAULT_PALETTE, **cfg.get("palette", {})}
    fonts_cfg = {**DEFAULT_FONTS, **cfg.get("fonts", {})}

    font_cjk = fonts_cfg["cjk"]
    idx_cjk = int(fonts_cfg["cjk_index"])
    font_latin = fonts_cfg["latin"]
    idx_regular = int(fonts_cfg["latin_regular"])
    idx_bold = int(fonts_cfg["latin_bold"])

    layer = Image.new("RGBA", (CANON_W, CANON_H), (0, 0, 0, 0))
    draw = ImageDraw.Draw(layer)

    # ---- 左：圆形徽记 + 中文标准字 + 金色饰线 + 英文标准字 ----
    disc_cx, disc_cy, disc_d = 258, 206, 214
    logo_path = Path(cfg["_site_root"]) / brand["logo_source"]
    disc, mask = logo_disc(logo_path, brand.get("logo_crop"), disc_d)
    layer.paste(disc, (disc_cx - disc_d // 2, disc_cy - disc_d // 2), mask)
    draw.ellipse(
        (disc_cx - disc_d // 2, disc_cy - disc_d // 2, disc_cx + disc_d // 2, disc_cy + disc_d // 2),
        outline=(*rgb(palette["gold_line"]), 110),
        width=2,
    )

    wordmark = brand.get("name_cn", "")
    wordmark_font = font(font_cjk, 84, idx_cjk)
    tracking = 6
    wm_w = text_width(draw, wordmark, wordmark_font, tracking)
    draw_tracked(draw, (disc_cx - wm_w / 2, 352), wordmark, wordmark_font,
                 rgb(brand.get("wordmark_color", palette["red_deep"])), tracking)

    rule_y, rule_w = 462, 300
    draw.line([(disc_cx - rule_w / 2, rule_y), (disc_cx - 14, rule_y)], fill=rgb(palette["gold_line"]), width=3)
    draw.line([(disc_cx + 14, rule_y), (disc_cx + rule_w / 2, rule_y)], fill=rgb(palette["gold_line"]), width=3)
    draw.polygon([(disc_cx, rule_y - 5), (disc_cx + 5, rule_y), (disc_cx, rule_y + 5), (disc_cx - 5, rule_y)],
                 fill=rgb(palette["gold"]))

    name_en = brand.get("name_en", "")
    en_font = font(font_latin, 21, idx_regular)
    en_w = text_width(draw, name_en, en_font, 5)
    draw_tracked(draw, (disc_cx - en_w / 2, 480), name_en, en_font,
                 rgb(brand.get("name_en_color", palette["gold"])), 5)

    # ---- 竖向金色分隔线 ----
    draw.rectangle((410, 168, 412, 412), fill=rgb(palette["gold_line"]))

    # ---- 右：英文优先的文字层级 ----
    x = 510
    max_w = CANON_W * 0.80 - x

    eyebrow = copy.get("eyebrow_en", "")
    eyebrow_font = fit_font(draw, font_latin, idx_regular, 22, eyebrow, 4, max_w)
    draw_tracked(draw, (x, 141), eyebrow, eyebrow_font, rgb(palette["red_deep"]), 4)

    draw.line([(x, 181), (x + 352, 181)], fill=rgb(palette["gold_line"]), width=3)

    headline = copy.get("headline_en", "")
    head_font = fit_font(draw, font_latin, idx_bold, 56, headline, 0, max_w)
    draw.text((x - 2, 205), headline, font=head_font, fill=rgb(palette["ink"]))

    sub_en = copy.get("sub_en", "")
    sub_en_font = fit_font(draw, font_latin, idx_regular, 26, sub_en, 0, max_w)
    draw.text((x, 289), sub_en, font=sub_en_font, fill=rgb(palette["ink_soft"]))

    sub_cn = copy.get("sub_cn", "")
    sub_cn_font = fit_font(draw, font_cjk, idx_cjk, 25, sub_cn, 3, max_w)
    draw_tracked(draw, (x, 326), sub_cn, sub_cn_font, rgb(palette["ink_cn"]), 3)

    cta = copy.get("cta", "")
    cta_font = fit_font(draw, font_latin, idx_bold, 36, cta, 0, max_w)
    draw.text((x, 361), cta, font=cta_font, fill=rgb(palette["red_deep"]))

    return layer


def watermark(base: Image.Image, brand: dict, palette: dict, fonts_cfg: dict) -> Image.Image:
    w, h = base.size
    layer = Image.new("RGBA", (w, h), (0, 0, 0, 0))
    draw = ImageDraw.Draw(layer)
    text = brand.get("name_cn", "")
    f = font(fonts_cfg["cjk"], int(h * 0.17), int(fonts_cfg["cjk_index"]))
    tracking = int(h * 0.01)
    text_w = text_width(draw, text, f, tracking)
    color = rgb(palette["watermark"])
    draw_tracked(draw, (w * 0.79, h * 0.32), text, f, (*color, 22), tracking)
    return layer


def render_one(cfg: dict, spec: dict, out_path: Path) -> dict:
    palette = {**DEFAULT_PALETTE, **cfg.get("palette", {})}
    fonts_cfg = {**DEFAULT_FONTS, **cfg.get("fonts", {})}
    brand = cfg.get("brand", {})

    w, h = int(spec["width"]), int(spec["height"])
    bg_path = Path(cfg["_site_root"]) / cfg["backgrounds"][spec["bg"]]
    base = cover(Image.open(bg_path).convert("RGB"), w, h, spec.get("anchor_x", 1.0), spec.get("anchor_y", 1.0))
    base = Image.composite(Image.new("RGB", (w, h), rgb(palette["paper"])), base, paper_veil(w, h))
    base = Image.alpha_composite(base.convert("RGBA"), watermark(base, brand, palette, fonts_cfg)).convert("RGB")

    if spec.get("safe_area"):
        safe_w, safe_h = spec["safe_area"]
        scale = min(safe_w / CANON_W, safe_h / CANON_H)
        left_aligned = False
    else:
        scale = min(w / CANON_W, h / CANON_H)
        left_aligned = True
    layer = design_layer(cfg).resize(
        (int(round(CANON_W * scale)), int(round(CANON_H * scale))), Image.LANCZOS
    )
    ox = 0 if left_aligned else (w - layer.width) // 2
    oy = (h - layer.height) // 2
    base.paste(layer, (ox, oy), layer)

    bar_h = max(6, int(round(8 * scale)))
    base.paste(top_bar(w, bar_h), (0, 0))

    out_path.parent.mkdir(parents=True, exist_ok=True)
    base.save(out_path, optimize=True)
    return {"path": str(out_path), "width": w, "height": h, "bytes": out_path.stat().st_size}


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--config", required=True, help="brand-banner.json 路径")
    parser.add_argument("--site-root", default=None, help="站点根目录（默认取 config 上一级）")
    parser.add_argument("--out-dir", default=None, help="全部输出到此目录（预览用，不写入 dirs）")
    parser.add_argument("--only", default=None, help="只渲染文件名包含该子串的项")
    args = parser.parse_args()

    config_path = Path(args.config).expanduser().resolve()
    cfg = json.loads(config_path.read_text(encoding="utf-8"))
    site_root = Path(args.site_root).resolve() if args.site_root else config_path.parents[1]
    cfg["_site_root"] = str(site_root)

    results = []
    for spec in cfg.get("outputs", []):
        if args.only and args.only not in spec["file"]:
            continue
        if args.out_dir:
            targets = [Path(args.out_dir).expanduser().resolve() / spec["file"]]
        else:
            targets = [site_root / d / spec["file"] for d in spec.get("dirs", ["."])]
        for target in targets:
            results.append(render_one(cfg, spec, target))

    print(json.dumps({"config": str(config_path), "site_root": str(site_root), "outputs": results},
                     ensure_ascii=False, indent=2))
    return 0


if __name__ == "__main__":
    sys.exit(main())
