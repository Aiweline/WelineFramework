#!/usr/bin/env python3
"""1688-api-to-harvest.py — map official 1688 open-platform API detail JSON to
harvest_row JSONL, the input contract of dev/team/mro-consumables-import importer.

It does NOT re-implement the 1688 signing/auth — it imports the official
`1688-product-search` skill installed under ~/.agents/skills/ and calls its
`product_detail()` (and optionally `keyword_search()`). One source of truth for
the wire protocol; when Alibaba changes the API only the vendor skill updates.

Usage:
  1688-api-to-harvest.py --offer-ids 123,456 --out candidates/x.jsonl \
      --media-dir harvest/media [--country en] [--download-media]
  1688-api-to-harvest.py --keyword "silicone seal" --page-size 20 \
      --out candidates/x.jsonl --media-dir harvest/media

Env (credentials, never hardcode):
  ALI1688_APP_KEY / ALI1688_APP_SECRET / ALI1688_REFRESH_TOKEN (or _ACCESS_TOKEN)

Output contract (channel/import.md): each JSONL row carries
  item_id, title, specs{...}, price_cny, media_files[], source_url,
  supplier_name, supplier_years, supplier_certs, mro_unit, skus[], images[],
  harvested_at.
"""
import argparse, json, os, re, sys, time
import urllib.request, urllib.error
from pathlib import Path

SKILL_DIR = Path(os.environ.get(
    "SKILL_1688_DIR",
    Path.home() / ".agents" / "skills" / "1688-product-search"))

def _import_official():
    """Import the vendor skill's product_search module. Fails loudly if absent."""
    if not (SKILL_DIR / "scripts" / "product_search.py").exists():
        sys.exit(
            "FATAL: official skill not installed at "
            f"{SKILL_DIR}. Run scripts/install-1688-skills.sh first, or set "
            "SKILL_1688_DIR. Credentials are also required (ALI1688_* env)."
        )
    sys.path.insert(0, str(SKILL_DIR))
    try:
        from scripts import product_search as ps  # vendor module
    except Exception as e:
        sys.exit(f"FATAL: cannot import vendor product_search: {e}")
    return ps

# ---------- field extraction helpers (tolerant, no silent fabrication) ----------

def _dig(obj, *paths):
    """Return first non-empty value found along candidate key-paths."""
    for path in paths:
        cur = obj
        ok = True
        for k in path:
            if isinstance(cur, dict) and k in cur:
                cur = cur[k]
            elif isinstance(cur, list) and k.isdigit() and int(k) < len(cur):
                cur = cur[int(k)]
            else:
                ok = False
                break
        if ok and cur not in (None, "", [], {}):
            return cur
    return None

def _to_num(v):
    try:
        f = float(re.sub(r"[^\d.]", "", str(v)))
        return f if f == f else None  # NaN guard
    except Exception:
        return None

def _cny(v):
    """price -> CNY yuan float; fen->yuan handled by caller sanity."""
    n = _to_num(v)
    return n

def _specs_from(detail):
    """Build {zh_key: value} from sku/attribute arrays."""
    specs = {}
    attrs = _dig(detail, ("attributes",), ("productAttributes",), ("props",),
                 ("skuAttributes",), ("saleProp",))
    def add(name, value):
        if name and value not in (None, ""):
            specs[str(name)] = str(value)
    if isinstance(attrs, dict):
        for k, v in attrs.items():
            if isinstance(v, dict):
                add(v.get("name") or k, v.get("value"))
            else:
                add(k, v)
    elif isinstance(attrs, list):
        for a in attrs:
            if isinstance(a, dict):
                add(a.get("name") or a.get("attrName") or a.get("propName"),
                    a.get("value") or a.get("attrValue") or a.get("propValue"))
    # SKU-level props often carry the real variants
    skus = _dig(detail, ("skus",), ("skuList",), ("skuInfos",)) or []
    for s in skus if isinstance(skus, list) else []:
        if not isinstance(s, dict):
            continue
        for pv in s.get("props") or s.get("skuAttributes") or []:
            if isinstance(pv, dict):
                add(pv.get("name") or pv.get("attrName"),
                    pv.get("value") or pv.get("attrValue"))
    return specs

def _images_from(detail, offer_id):
    """Collect image URLs; prefer main+detail, strip size suffix for spec-src."""
    urls = []
    for path in [
        ("images",), ("mainImages",), ("productImages",),
        ("detailImages",), ("imageList",), ("pics",),
    ]:
        arr = _dig(detail, *path)
        if isinstance(arr, list):
            for it in arr:
                u = it.get("url") or it.get("imageUrl") or it.get("fullPathUrl") \
                    if isinstance(it, dict) else (it if isinstance(it, str) else None)
                if u:
                    urls.append(u)
    # dedupe preserve order
    seen, out = set(), []
    for u in urls:
        if u not in seen:
            seen.add(u); out.append(u)
    return out

def _supplier_from(detail):
    sup = {}
    s = _dig(detail, ("supplier",), ("seller",), ("shop",), ("company",)) or {}
    if isinstance(s, dict):
        sup["supplier_name"] = s.get("name") or s.get("companyName") or s.get("nick")
        sup["supplier_years"] = s.get("years") or s.get("shopYears") or s.get("establishedYears")
        certs = s.get("certs") or s.get("certificates") or s.get("qualifications")
        sup["supplier_certs"] = certs if isinstance(certs, list) else ([certs] if certs else [])
        sup["supplier_open_id"] = s.get("sellerOpenId") or s.get("openId") or s.get("userId")
    return {k: v for k, v in sup.items() if v not in (None, "", [])}

def _price_cny(detail):
    """Lowest available CNY price across candidate fields (yuan)."""
    cands = []
    for path in [
        ("price",), ("priceInfo", "price"), ("skuPrice",), ("minPrice",),
        ("priceRange", "min"), ("priceTiers", 0, "price"),
        ("quantityPrices", 0, "price"), ("ladderPrices", 0, "price"),
    ]:
        v = _dig(detail, *path)
        n = _cny(v)
        if n:
            cands.append(n)
    # nested sku prices
    skus = _dig(detail, ("skus",), ("skuList",), ("skuInfos",)) or []
    for s in skus if isinstance(skus, list) else []:
        if isinstance(s, dict):
            for k in ("price", "salePrice", "discountPrice", "priceRange"):
                n = _cny(s.get(k))
                if n:
                    cands.append(n)
    return min(cands) if cands else None

def _download(url, dest: Path):
    try:
        req = urllib.request.Request(url, headers={"User-Agent": "weline-opc/1.0"})
        with urllib.request.urlopen(req, timeout=30) as r, open(dest, "wb") as f:
            f.write(r.read())
        return dest.stat().st_size > 0
    except Exception:
        return False

def detail_to_row(detail, offer_id, media_dir: Path, download_media: bool):
    """Map one product-detail dict -> harvest_row dict (or None if unusable)."""
    if not isinstance(detail, dict):
        return None
    title = _dig(detail, ("title",), ("subject",), ("name",), ("productName",))
    offer = str(_dig(detail, ("offerId",), ("id",)) or offer_id)
    if not title:
        return None
    specs = _specs_from(detail)
    price = _price_cny(detail)
    imgs = _images_from(detail, offer)
    sup = _supplier_from(detail)
    skus = _dig(detail, ("skus",), ("skuList",), ("skuInfos",)) or []

    row = {
        "item_id": offer,
        "offer_id": offer,
        "title": str(title),
        "specs": specs,
        "price_cny": price,
        "source_url": f"https://detail.1688.com/offer/{offer}.html",
        "supplier_name": sup.get("supplier_name"),
        "supplier_years": sup.get("supplier_years"),
        "supplier_certs": sup.get("supplier_certs") or [],
        "supplier_open_id": sup.get("supplier_open_id"),
        "skus": skus if isinstance(skus, list) else [],
        "images": imgs,
        "harvested_at": time.strftime("%Y-%m-%dT%H:%M:%S%z"),
        "source": "1688-openapi",
    }

    # media: download originals into media/{item_id}/NN.ext
    media_files = []
    if download_media and imgs:
        mdir = media_dir / offer
        mdir.mkdir(parents=True, exist_ok=True)
        for i, u in enumerate(imgs[:20]):  # cap to avoid runaway
            ext = os.path.splitext(urllib.request.urlparse(u).path)[1] or ".jpg"
            dest = mdir / f"{i:02d}{ext}"
            if _download(u, dest):
                media_files.append(str(dest.relative_to(media_dir.parent if media_dir.name=='media' else media_dir)))
    row["media_files"] = media_files
    return row

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--offer-ids", help="comma-separated 1688 offer ids")
    ap.add_argument("--keyword", help="keyword search to discover offers")
    ap.add_argument("--page-size", type=int, default=20)
    ap.add_argument("--country", default="en")
    ap.add_argument("--out", required=True, help="output JSONL path")
    ap.add_argument("--media-dir", default="harvest/media")
    ap.add_argument("--download-media", action="store_true",
                    help="download original images to media-dir")
    args = ap.parse_args()

    ps = _import_official()
    media_dir = Path(args.media_dir)
    media_dir.mkdir(parents=True, exist_ok=True)
    Path(args.out).parent.mkdir(parents=True, exist_ok=True)

    offer_ids = []
    if args.keyword:
        res = ps.keyword_search(args.keyword, country=args.country,
                                page_size=args.page_size)
        # extract offer ids from search result (tolerant)
        def _ids(obj):
            out = []
            if isinstance(obj, dict):
                for k in ("offerId", "offer_id", "id"):
                    if k in obj and str(obj[k]).isdigit():
                        out.append(str(obj[k]))
                for v in obj.values():
                    out += _ids(v)
            elif isinstance(obj, list):
                for v in obj:
                    out += _ids(v)
            return out
        offer_ids = list(dict.fromkeys(_ids(res)))[:args.page_size]
        print(f"[1688] keyword '{args.keyword}' -> {len(offer_ids)} offers", file=sys.stderr)
    elif args.offer_ids:
        offer_ids = [x.strip() for x in args.offer_ids.split(",") if x.strip()]
    else:
        sys.exit("FATAL: need --offer-ids or --keyword")

    n_ok = n_skip = 0
    with open(args.out, "w", encoding="utf-8") as f:
        for oid in offer_ids:
            try:
                detail = ps.product_detail(oid, country=args.country)
                # vendor returns {result:{result:{...}}} or similar — unwrap
                inner = detail
                for _ in range(4):
                    if isinstance(inner, dict) and "result" in inner and isinstance(inner["result"], (dict, list)):
                        inner = inner["result"]
                    else:
                        break
                row = detail_to_row(inner if isinstance(inner, dict) else detail,
                                    oid, media_dir, args.download_media)
                if row:
                    f.write(json.dumps(row, ensure_ascii=False) + "\n")
                    n_ok += 1
                else:
                    n_skip += 1
                    print(f"[1688] skip {oid}: no title/detail", file=sys.stderr)
            except Exception as e:
                n_skip += 1
                print(f"[1688] error {oid}: {e}", file=sys.stderr)
    print(f"[1688] wrote {n_ok} rows, {n_skip} skipped -> {args.out}", file=sys.stderr)

if __name__ == "__main__":
    main()
