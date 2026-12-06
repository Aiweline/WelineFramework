#!/usr/bin/env python3
"""
seoops.py — SEO 词库引擎（无钥优先 / keyless-first）

一个站点从「没有词」到「有词表 + 文章布局」的确定性流水线。
所有产出写进站点目录 `<site>/opc/seo/`，并遵循 references/output-contract.md 的 schema。

子命令（按顺序跑）：
  probe        能力探测：哪些数据通道真能通（写 capability.json）
  inventory    站内资产盘点：sitemap → inventory.json（URL/类型/语言/slug/title）
  suggest      Google Autocomplete 扩词（无钥）→ candidates.json 追加
  serp-ingest  吃浏览器抓的 SERP 证据（top10 / related / PAA）→ candidates.json 追加
  brief        汇总打分 → keywords.json + content-plan.json + content-plan.md

用法：
  python3 seoops.py probe     --site https://www.changanhanfu.com --out <dir>
  python3 seoops.py inventory --site https://www.changanhanfu.com --locale en-us --out <dir>
  python3 seoops.py suggest   --seed "hanfu" --seed "hanfu dress" --locale en-us --out <dir>
  python3 seoops.py serp-ingest --out <dir> --file evidence/serp-hanfu.json
  python3 seoops.py brief     --out <dir> --market en-US --max-articles 5

证据纪律（硬要求）：
  - 只有通道真的返回了数据，才允许标 label=Measured；
  - 搜量/难度没有付费源时留 null + label=Unknown，禁止估算填数；
  - 任何数值都要带 source / observed_at 才能进 keywords.json。
"""
from __future__ import annotations

import argparse
import json
import os
import re
import sys
import time
import urllib.parse
import urllib.request
from datetime import datetime, timedelta, timezone

UA = ("Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 "
      "(KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36")
VERSION = 1

# ---------------------------------------------------------------- 基础设施


def now_iso() -> str:
    return datetime.now(timezone.utc).replace(microsecond=0).isoformat()


def log(msg: str) -> None:
    print(msg, flush=True)


def http_get(url: str, timeout: int = 15, ua: str = UA, retries: int = 0,
             max_bytes: int = 3_000_000, deadline: float = 40.0) -> bytes:
    """带字节上限与总耗时上限的 GET：CF 慢速流式响应会把 resp.read() 拖死，必须封顶。"""
    last = None
    started = time.time()
    for attempt in range(retries + 1):
        try:
            req = urllib.request.Request(
                url, headers={"User-Agent": ua, "Accept-Language": "en-US,en;q=0.9"})
            with urllib.request.urlopen(req, timeout=timeout) as resp:
                chunks = []
                total = 0
                while total < max_bytes:
                    if time.time() - started > deadline:
                        raise TimeoutError(f"wall-clock deadline {deadline}s exceeded")
                    chunk = resp.read(65536)
                    if not chunk:
                        break
                    chunks.append(chunk)
                    total += len(chunk)
                return b"".join(chunks)
        except Exception as exc:  # noqa: BLE001
            last = exc
            if attempt < retries:
                time.sleep(1.5 * (attempt + 1))
    raise last  # type: ignore[misc]


def write_json(path: str, data) -> None:
    os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as fh:
        json.dump(data, fh, ensure_ascii=False, indent=2)
        fh.write("\n")
    os.replace(tmp, path)


def read_json(path: str, default=None):
    if not os.path.exists(path):
        return default
    with open(path, encoding="utf-8") as fh:
        return json.load(fh)


def out_dir(args) -> str:
    os.makedirs(args.out, exist_ok=True)
    return args.out


def p_out(d: str, name: str) -> str:
    return os.path.join(d, name)


def locale_args(locale: str):
    """en-us → (hl=en, gl=us)"""
    loc = (locale or "en-us").lower().replace("_", "-")
    parts = loc.split("-")
    hl = parts[0] if parts else "en"
    gl = parts[1] if len(parts) > 1 else "us"
    return loc, hl, gl


# ---------------------------------------------------------------- probe


def cmd_probe(args) -> int:
    d = out_dir(args)
    site = (args.site or "").rstrip("/")
    channels = {}

    # 1) Google Autocomplete（无钥）
    try:
        raw = http_get(
            "https://suggestqueries.google.com/complete/search?client=firefox&hl=en&gl=us&q="
            + urllib.parse.quote("seo")
        )
        ok = raw[:1] == b"["
        channels["google_autocomplete"] = {
            "available": ok,
            "needs_key": False,
            "checked_at": now_iso(),
            "note": "https://suggestqueries.google.com/complete/search?client=firefox",
        }
    except Exception as exc:  # noqa: BLE001
        channels["google_autocomplete"] = {
            "available": False, "needs_key": False, "checked_at": now_iso(), "error": str(exc)
        }

    # 2) 站点 sitemap（无钥）
    if site:
        try:
            raw = http_get(site + "/sitemap.xml")
            head = raw[:200].lower()
            is_xml = b"<urlset" in raw[:2000].lower() or b"<sitemapindex" in raw[:2000].lower()
            channels["site_sitemap"] = {
                "available": bool(is_xml), "needs_key": False, "checked_at": now_iso(),
                "url": site + "/sitemap.xml", "bytes": len(raw),
                "note": "" if is_xml else "返回非 XML（可能是 403/挑战页），改用浏览器通道",
            }
        except Exception as exc:  # noqa: BLE001
            channels["site_sitemap"] = {
                "available": False, "needs_key": False, "checked_at": now_iso(),
                "url": site + "/sitemap.xml", "error": str(exc),
                "note": "curl 被挡时用 ego 浏览器取 sitemap，再 seoops.py inventory --file <本地 xml>",
            }
    # 3) 付费/需钥通道：只探测环境变量，不存在就是不可用（禁止假装有数据）
    for key, envs in (
        ("dataforseo", ["DATAFORSEO_LOGIN", "DATAFORSEO_PASSWORD"]),
        ("firecrawl", ["FIRECRAWL_API_KEY"]),
        ("serpapi", ["SERPAPI_KEY", "SERPAPI_API_KEY"]),
    ):
        have = all(os.environ.get(e) for e in envs)
        channels[key] = {
            "available": have, "needs_key": True, "checked_at": now_iso(),
            "env": envs, "note": "" if have else "无钥 → 该通道本轮禁用，搜量/难度标 Unknown",
        }

    # 4) 浏览器通道（ego）：脚本无法自证登录态，只能标记为「需人工确认，用 ego_doctor/ego_run 验」
    channels["browser_serp"] = {
        "available": "manual_check", "needs_key": False, "checked_at": now_iso(),
        "note": "用 ego_run 打开 google.com/search?q=… 抓 top10/related/PAA，落 evidence/serp-*.json；"
                "能抓到就是可用（Label=Measured）",
    }
    channels["gsc"] = {
        "available": "manual_check", "needs_key": False, "checked_at": now_iso(),
        "note": "用 ego 浏览器登录 search.google.com/search-console 取 28 天 queries；"
                "拿不到就标 n/a，禁止用估算值代替",
    }

    cap = {
        "generated_by": "seo-geo/scripts/seoops.py probe",
        "generated_at": now_iso(),
        "site": site or None,
        "version": VERSION,
        "channels": channels,
        "usable_now": sorted(k for k, v in channels.items() if v.get("available") is True),
        "usable_after_browser_check": sorted(
            k for k, v in channels.items() if v.get("available") == "manual_check"
        ),
        "blocked": sorted(k for k, v in channels.items() if v.get("available") is False),
    }
    write_json(p_out(d, "capability.json"), cap)
    log(json.dumps({k: cap[k] for k in ("usable_now", "usable_after_browser_check", "blocked")},
                   ensure_ascii=False))
    return 0


# ---------------------------------------------------------------- inventory

SITEMAP_TYPE_HINTS = [
    # Weline 站
    ("blog-article", "blog"), ("weline-blog", "blog"), ("product-category", "category"),
    ("product", "product"), ("faq", "faq"), ("promotion", "promotion"), ("index", "home"),
    # WordPress 核心 / Yoast / RankMath（post-sitemap.xml / page-sitemap.xml / product-sitemap.xml）
    ("post-sitemap", "blog"), ("post", "blog"), ("page-sitemap", "page"), ("page", "page"),
    ("category-sitemap", "category"), ("attachment", "other"),
]


def guess_type(sitemap_url: str) -> str:
    name = sitemap_url.rsplit("/", 1)[-1].lower()
    for hint, typ in SITEMAP_TYPE_HINTS:
        if hint in name:
            return typ
    return "other"


def guess_locale_from_sitemap(sitemap_url: str) -> str:
    m = re.search(r"_([a-z]{2})-([a-z]{2})_", sitemap_url.lower())
    if m:
        return f"{m.group(1)}-{m.group(2)}"
    return "default"


def parse_sitemap(xml: str):
    locs = re.findall(r"<loc>\s*([^<\s]+)\s*</loc>", xml)
    is_index = "<sitemapindex" in xml[:3000].lower()
    return is_index, locs


TYPE_PRIORITY = {"category": 0, "product": 1, "faq": 2, "home": 3, "blog": 4}


def fetch_titles(entries, limit: int, delay: float = 0.2) -> None:
    """category > product > faq > blog：先抓最能代表业务身份的页，再抓文章。"""
    fetched = 0
    ordered = sorted(entries, key=lambda e: TYPE_PRIORITY.get(e.get("type"), 9))
    for entry in ordered:
        if fetched >= limit:
            break
        if entry.get("type") == "static":
            continue
        try:
            html = http_get(entry["url"], timeout=10, deadline=18).decode("utf-8", "ignore")
            m = re.search(r"<title[^>]*>(.*?)</title>", html, re.S | re.I)
            if m:
                entry["title"] = re.sub(r"\s+", " ", re.sub(r"<[^>]+>", "", m.group(1))).strip()
            m = re.search(r'<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']*)', html, re.I)
            if m:
                entry["meta_description"] = m.group(1).strip()
            h1 = re.search(r"<h1[^>]*>(.*?)</h1>", html, re.S | re.I)
            if h1:
                entry["h1"] = re.sub(r"\s+", " ", re.sub(r"<[^>]+>", "", h1.group(1))).strip()
            entry["fetched_at"] = now_iso()
            fetched += 1
            time.sleep(delay)
        except Exception as exc:  # noqa: BLE001
            entry["fetch_error"] = str(exc)[:200]


def cmd_inventory(args) -> int:
    d = out_dir(args)
    site = (args.site or "").rstrip("/")
    if not site and not args.file:
        log("error: 需要 --site 或 --file <本地 sitemap.xml>")
        return 2

    entries = []
    seen = set()
    source_note = ""

    if args.file:
        xml = open(args.file, encoding="utf-8", errors="ignore").read()
        source_note = f"file:{args.file}"
        is_index, locs = parse_sitemap(xml)
        if is_index:
            child_urls = locs
        else:
            child_urls = []
            for u in locs:
                if u not in seen:
                    seen.add(u)
                    entries.append({"url": u, "type": guess_type(u), "locale": guess_locale_from_sitemap(u)})
    else:
        xml = http_get(site + "/sitemap.xml").decode("utf-8", "ignore")
        source_note = site + "/sitemap.xml"
        is_index, locs = parse_sitemap(xml)
        if not is_index:
            child_urls = []
            for u in locs:
                if u not in seen:
                    seen.add(u)
                    entries.append({"url": u, "type": guess_type(u), "locale": guess_locale_from_sitemap(u)})
        else:
            child_urls = locs

    # 展开 sitemap index（只取目标 locale 的子表，避免 9 语言 × 全量）
    if child_urls:
        want = (args.locale or "").lower()
        picked = [u for u in child_urls if not want or want in u.lower()]
        if not picked:
            picked = child_urls
        log(f"sitemap index: {len(child_urls)} 子表 → 取 {len(picked)} 个（locale={want or 'all'}）")
        for child in picked[:80]:
            try:
                cxml = http_get(child, timeout=20, retries=2, deadline=40).decode("utf-8", "ignore")
                _, urls = parse_sitemap(cxml)
                typ = guess_type(child)
                loc = guess_locale_from_sitemap(child)
                for u in urls:
                    if u in seen:
                        continue
                    seen.add(u)
                    entries.append({"url": u, "type": typ, "locale": loc, "sitemap": child})
            except Exception as exc:  # noqa: BLE001
                log(f"  skip {child}: {exc}")

    for e in entries:
        path = urllib.parse.urlparse(e["url"]).path.rstrip("/")
        e["slug"] = path.rsplit("/", 1)[-1] if path else "/"
        e.setdefault("type", "other")
        e.setdefault("locale", guess_locale_from_sitemap(e["url"]))

    if args.fetch_titles:
        todo = [e for e in entries if e["type"] in ("blog", "product", "category", "faq")]
        log(f"取标题：{min(len(todo), args.fetch_titles)} / {len(todo)} 页")
        fetch_titles(todo, args.fetch_titles)
    inv = {
        "generated_by": "seo-geo/scripts/seoops.py inventory",
        "generated_at": now_iso(),
        "version": VERSION,
        "site": site or None,
        "source": source_note,
        "locale_filter": args.locale,
        "count": len(entries),
        "by_type": {},
        "pages": entries,
    }
    for e in entries:
        inv["by_type"][e["type"]] = inv["by_type"].get(e["type"], 0) + 1
    write_json(p_out(d, "inventory.json"), inv)
    log(json.dumps({"count": len(entries), "by_type": inv["by_type"]}, ensure_ascii=False))
    return 0


# ---------------------------------------------------------------- suggest

QUESTION_PREFIXES = ["how to", "what is", "why", "which", "where to buy", "can i", "is",
                     "are", "do", "does", "best", "cheap", "wholesale", "custom", "vs"]
ALPHA = list("abcdefghijklmnopqrstuvwxyz")


def gsuggest(query: str, hl: str, gl: str) -> list:
    url = ("https://suggestqueries.google.com/complete/search?client=firefox"
           f"&hl={hl}&gl={gl}&q={urllib.parse.quote(query)}")
    raw = http_get(url, timeout=10)
    data = json.loads(raw.decode("utf-8", "ignore"))
    return [s for s in data[1] if isinstance(s, str)]


def norm_token(t: str) -> str:
    """粗归一：hanfus → hanfu（只做复数，不做完整词干还原，避免过度合并）。"""
    t = t.lower()
    if len(t) > 3 and t.endswith("s") and not t.endswith("ss"):
        return t[:-1]
    return t


def norm_phrase(text: str) -> str:
    return " ".join(norm_token(t) for t in tokens(text))


CJK_RE = re.compile(r"[\u3400-\u4dbf\u4e00-\u9fff\uf900-\ufaff]")


def is_domestic_script(keyword: str) -> bool:
    """CJK 字样词 = 国内供给侧用词（淘宝/1688 下拉、中文站内词）。
    跨境站的词表是给境外买家看的：除 locale 明确 zh-* 外，命中即判 off_topic，
    只允许出现在 1688 选品参考里，不进 demand/competition 打分（见 SKILL.md 判据/错法）。"""
    return bool(CJK_RE.search(keyword or ""))


def seed_token_set(seeds: list) -> list:
    """归一后的种子短语列表（用于相关性过滤，而不是单个 token——单 token 会把 noise 放进来）。"""
    return [norm_phrase(s) for s in seeds if norm_phrase(s)]


def relevant_to_seeds(keyword: str, seed_phrases: list) -> bool:
    """autocomplete 会返回同音/邻域噪声（salad dressing、hindus…）。
    判据：关键词归一后必须包含某个种子短语（hanfus → hanfu 由 norm_token 处理）。"""
    if not seed_phrases:
        return True
    kw = norm_phrase(keyword)
    return any(p in kw for p in seed_phrases)


def load_candidates(d: str) -> list:
    return read_json(p_out(d, "candidates.json"), {"records": []})["records"] if True else []


def save_candidates(d: str, records: list) -> None:
    write_json(p_out(d, "candidates.json"), {
        "generated_by": "seo-geo/scripts/seoops.py",
        "generated_at": now_iso(),
        "version": VERSION,
        "count": len(records),
        "records": records,
    })


def cmd_suggest(args) -> int:
    d = out_dir(args)
    locale, hl, gl = locale_args(args.locale)
    records = load_candidates(d)
    index = {r["keyword"].lower(): r for r in records}
    added = 0
    queries = 0
    seeds = list(args.seed or [])
    if args.seeds_file:
        for line in open(args.seeds_file, encoding="utf-8"):
            line = line.strip()
            if line and not line.startswith("#"):
                seeds.append(line)
    if not seeds:
        log("error: 至少给一个 --seed")
        return 2

    # 种子词落盘：brief 在没显式 --seed 时复用这一份，避免从空标题里瞎猜
    seeds_path = p_out(d, "seeds.json")
    seeds_doc = read_json(seeds_path, {"seeds": []})
    merged_seeds = list(dict.fromkeys(
        [s.strip() for s in seeds_doc.get("seeds", []) if s.strip()] + [s.strip() for s in seeds if s.strip()]))
    write_json(seeds_path, {
        "generated_by": "seo-geo/scripts/seoops.py suggest",
        "updated_at": now_iso(), "locale": locale, "seeds": merged_seeds,
    })

    plan = []
    for seed in seeds:
        plan.append((seed, "seed"))
        if args.questions:
            for q in QUESTION_PREFIXES:
                plan.append((f"{q} {seed}", "question"))
        if args.modifiers:
            for m in args.modifiers:
                plan.append((f"{seed} {m}", "modifier"))
        if args.alpha:
            for ch in ALPHA:
                plan.append((f"{seed} {ch}", "alpha"))

    max_requests = args.max_requests
    seed_toks = seed_token_set(seeds)
    skipped_irrelevant = 0
    skipped_domestic = 0
    for query, strategy in plan:
        if queries >= max_requests:
            break
        try:
            suggestions = gsuggest(query, hl, gl)
        except Exception as exc:  # noqa: BLE001
            log(f"  skip {query!r}: {exc}")
            continue
        queries += 1
        for s in suggestions:
            key = s.strip().lower()
            if not key:
                continue
            # 跨境闸门：非 zh-* locale 下，CJK 词是国内供给侧用词，不进境外需求词库
            if not locale.startswith("zh") and is_domestic_script(s):
                skipped_domestic += 1
                continue
            if not relevant_to_seeds(s, seed_toks):
                skipped_irrelevant += 1
                continue
            if key in index:
                r = index[key]
                if strategy not in r["strategies"]:
                    r["strategies"].append(strategy)
                r["seen_count"] = r.get("seen_count", 1) + 1
                continue
            rec = {
                "keyword": s.strip(),
                "locale": locale,
                "strategies": [strategy],
                "seen_count": 1,
                "evidence": {
                    "label": "Measured",
                    "source": "google-autocomplete",
                    "observed_at": now_iso(),
                    "ref": query,
                },
                "metrics": {"volume": None, "difficulty": None, "cpc": None,
                            "volume_label": "Unknown",
                            "note": "autocomplete 不提供搜量；接 DataForSEO 后再回填"},
                "serp": None,
            }
            index[key] = rec
            records.append(rec)
            added += 1
        time.sleep(args.delay)

    save_candidates(d, records)
    log(json.dumps({"queries": queries, "added": added, "total": len(records),
                    "skipped_irrelevant": skipped_irrelevant,
                    "skipped_domestic": skipped_domestic}, ensure_ascii=False))
    return 0


# ---------------------------------------------------------------- prune


def cmd_prune(args) -> int:
    """清词库噪声：默认删掉非 zh-* locale 下的 CJK 候选（国内供给侧词，不该进境外需求词库）。

    跨境站词表只服务境外买家；国内下拉/中文站内词只允许留在 1688 选品参考里（不在本词库）。
    要保留 CJK 词（国内站 / 纯参考）显式 --keep-domestic 或 --locale zh-cn。
    """
    d = out_dir(args)
    locale, _, _ = locale_args(args.locale)
    records = load_candidates(d)
    keep, dropped = [], []
    for r in records:
        bad = (not locale.startswith("zh") and not args.keep_domestic
               and is_domestic_script(r.get("keyword") or ""))
        (dropped if bad else keep).append(r)
    save_candidates(d, keep)
    log(json.dumps({"dropped": len(dropped), "remaining": len(keep),
                    "sample": [r.get("keyword") for r in dropped[:10]]}, ensure_ascii=False))
    return 0


# ---------------------------------------------------------------- serp-ingest

def cmd_serp_ingest(args) -> int:
    d = out_dir(args)
    files = args.file or []
    if not files:
        log("error: 需要 --file evidence/serp-*.json（ego 抓的 SERP 证据）")
        return 2
    records = load_candidates(d)
    index = {r["keyword"].lower(): r for r in records}
    ingested = 0
    for path in files:
        payload = read_json(path)
        if payload is None:
            log(f"  skip 缺失文件 {path}")
            continue
        items = payload if isinstance(payload, list) else [payload]
        for item in items:
            kw = (item.get("keyword") or "").strip()
            if not kw:
                continue
            serp = {
                "top_domains": item.get("top_domains") or [],
                "top_urls": item.get("top_urls") or [],
                "our_position": item.get("our_position"),
                "features": item.get("features") or [],
                "related": item.get("related") or [],
                "paa": item.get("paa") or [],
                "captured_at": item.get("captured_at") or now_iso(),
                "source": item.get("source") or "ego-browser-google",
            }
            key = kw.lower()
            if key in index:
                index[key]["serp"] = serp
            else:
                index[key] = {
                    "keyword": kw, "locale": item.get("locale") or "en-us",
                    "strategies": ["serp"], "seen_count": 1,
                    "evidence": {"label": "Measured", "source": "serp",
                                 "observed_at": serp["captured_at"], "ref": os.path.basename(path)},
                    "metrics": {"volume": None, "difficulty": None, "cpc": None,
                                "volume_label": "Unknown"},
                    "serp": serp,
                }
                records.append(index[key])
            # PAA / related 也是真实长尾来源，一并入库
            for extra in (serp["paa"] + serp["related"]):
                ekey = extra.strip().lower()
                if not ekey:
                    continue
                if ekey in index:
                    continue
                rec = {
                    "keyword": extra.strip(), "locale": index[key]["locale"],
                    "strategies": ["paa" if extra in serp["paa"] else "related"],
                    "seen_count": 1,
                    "evidence": {"label": "Measured", "source": "serp-paa-related",
                                 "observed_at": serp["captured_at"], "ref": kw},
                    "metrics": {"volume": None, "difficulty": None, "cpc": None,
                                "volume_label": "Unknown"},
                    "serp": None,
                }
                index[ekey] = rec
                records.append(rec)
            ingested += 1
    save_candidates(d, records)
    log(json.dumps({"ingested_serps": ingested, "total_candidates": len(records)}, ensure_ascii=False))
    return 0


# ---------------------------------------------------------------- metrics（免费真实指标采集）

# 全部免费、无需 API key；每个通道都要写 source + observed_at，拿不到就 null，不许估算。
BIG_BRANDS = ("amazon.", "wikipedia.org", "etsy.", "walmart.", "aliexpress.", "ebay.",
              "temu.", "shein.", "reddit.", "youtube.", "pinterest.")
# 类目错配探测：SERP 被另一类业务占满时，我们再怎么写也拿不到点击（真实案例：汉服词 SERP 全是旅游预订）
CATEGORY_SETS = {
    "travel": ("klook.", "getyourguide.", "trip.com", "viator.", "marriott.", "expedia.",
               "booking.com", "airbnb.", "ctrip.", "tripadvisor."),
    "marketplace": ("amazon.", "etsy.", "ebay.", "walmart.", "aliexpress.", "temu.", "shein."),
    "media": ("wikipedia.org", "reddit.", "youtube.", "pinterest.", "quora."),
}
# 品牌词：词本身带品牌名（adidas hanfu skirt / shein chinese jacket）→ 商标风险 + 意图是买该品牌，
# 不是买我们的货；即使 SERP 没采到，也不许进排产（实测踩过：hanfu adidas skirt 被当成 hanfu skirt 簇主词）。
BRAND_TOKENS = ("adidas", "zara", "shein", "nike", "uniqlo", "gucci", "chanel", "dior", "asos",
                "temu", "aliexpress", "amazon", "ebay", "walmart", "primark", "puma", "reebok",
                "burberry", "versace", "prada", "fendi", "balenciaga", "hm", "h&m", "target")
BRAND_TOKEN_RE = re.compile(r"(?<![a-z])(" + "|".join(re.escape(b) for b in BRAND_TOKENS) + r")(?![a-z])", re.I)


def has_brand_token(keyword: str) -> bool:
    """关键词里出现品牌名 → 品牌意图词，不排产（有 SERP 证据时用 _brand_lock 判，无证据时用本函数兜底）。"""
    return bool(BRAND_TOKEN_RE.search(keyword or ""))


def _json_get(url: str, timeout: int = 6):
    """免费通道都是小 JSON：短超时、不重试（失败就标 Unknown，别把整轮拖死）。"""
    raw = http_get(url, timeout=timeout, deadline=8, retries=0)
    return json.loads(raw.decode("utf-8", "ignore"))


def suggest_google(kw: str, hl: str, gl: str) -> list:
    d = _json_get("https://suggestqueries.google.com/complete/search?client=firefox"
                  f"&hl={hl}&gl={gl}&q={urllib.parse.quote(kw)}")
    return [s for s in d[1] if isinstance(s, str)]


def suggest_bing(kw: str, hl: str, gl: str) -> list:
    d = _json_get("https://api.bing.com/osjson.aspx?query=" + urllib.parse.quote(kw))
    return [s for s in d[1] if isinstance(s, str)]


def suggest_youtube(kw: str, hl: str, gl: str) -> list:
    d = _json_get("https://suggestqueries.google.com/complete/search?client=firefox&ds=yt"
                  f"&hl={hl}&gl={gl}&q={urllib.parse.quote(kw)}")
    return [s for s in d[1] if isinstance(s, str)]


def suggest_amazon(kw: str) -> list:
    d = _json_get("https://completion.amazon.com/api/2017/suggestions?mid=ATVPDKIKX0DER"
                  f"&alias=aps&prefix={urllib.parse.quote(kw)}&suggestion-type=WIDGET")
    return [s.get("value") for s in d.get("suggestions", []) if s.get("value")]


ENGINES = {
    "google": suggest_google,
    "bing": suggest_bing,
    "youtube": suggest_youtube,
    "amazon": lambda kw, hl, gl: suggest_amazon(kw),
}


def engine_stat(suggestions: list, keyword: str) -> dict:
    """该引擎对这条词的「需求证据」：是否被补全命中 + 补全广度（越多=搜索面越宽）。"""
    nk = norm_phrase(keyword)
    rank = None
    for i, s in enumerate(suggestions, 1):
        if nk and nk in norm_phrase(s):
            rank = i
            break
    return {"breadth": len(suggestions), "hit": rank is not None, "rank": rank,
            "sample": suggestions[:6]}


def wikipedia_views(term: str) -> dict | None:
    """维基百科月浏览量：免费、可复现的「话题关注度」代理指标（不是搜索量）。"""
    if not term:
        return None
    now = datetime.now(timezone.utc)
    start = (now.replace(day=1) - timedelta(days=365)).replace(day=1)
    end = now.replace(day=1)
    url = ("https://wikimedia.org/api/rest_v1/metrics/pageviews/per-article/en.wikipedia/"
           f"all-access/user/{urllib.parse.quote(term.replace(' ', '_'))}/monthly/"
           f"{start.strftime('%Y%m%d')}00/{end.strftime('%Y%m%d')}00")
    try:
        d = _json_get(url)
    except Exception:  # noqa: BLE001
        return None
    items = d.get("items") or []
    views = [i.get("views", 0) for i in items]
    if not views:
        return None
    return {"term": term, "months": len(views), "total": sum(views),
            "avg": round(sum(views) / len(views)), "last_month": views[-1],
            "observed_at": now_iso(), "source": "wikimedia-pageviews"}


def merge_browser_metrics(d: str, browser: dict) -> dict:
    """把浏览器抓到的 trends / serp / gsc 指标并进 metrics.json（同一词按字段合并）。"""
    path = p_out(d, os.path.join("evidence", "metrics.json"))
    doc = read_json(path, {"generated_by": "seo-geo/scripts/seoops.py", "keywords": {}, "channels": {}})
    for kw, payload in (browser or {}).items():
        if not kw or kw.startswith("_"):      # _meta / _meta_batch2 是说明块，不是关键词
            continue
        rec = doc["keywords"].setdefault(kw, {})
        rec.update(payload)
        rec["merged_at"] = now_iso()
    doc["browser_merged_at"] = now_iso()
    write_json(path, doc)
    return doc


def cmd_enrich(args) -> int:
    """给候选词补真实免费指标：4 引擎补全证明 + 维基关注度；浏览器指标（trends/SERP/GSC）另并。"""
    d = out_dir(args)
    cands = read_json(p_out(d, "candidates.json"), {"records": []})["records"]
    if not cands:
        log("error: candidates.json 为空，先跑 suggest")
        return 2
    locale, hl, gl = locale_args(args.locale)
    engines = args.engines or list(ENGINES)
    pool = [r for r in cands if not r.get("off_topic")]
    pool.sort(key=lambda r: (-r.get("seen_count", 1), -len(r.get("strategies", []))))
    # 种子词本身也必须补指标：长尾没有自己的指标时靠它继承同簇 trends（brief 里做）
    seed_list = read_json(p_out(d, "seeds.json"), {"seeds": []}).get("seeds", [])
    existing_kw = {r["keyword"].lower() for r in pool}
    seed_recs = [{"keyword": s, "seen_count": 99, "strategies": ["seed"]}
                 for s in seed_list if s.lower() not in existing_kw]
    pool = seed_recs + pool
    # 指定词优先（第二轮补采：SERP 采样过的词要补引擎指标；或 --top-keywords 取计划前 N）
    if args.top_keywords:
        kdoc = read_json(p_out(d, "keywords.json"), {"keywords": []})
        ranked = [k["keyword"] for k in (kdoc.get("keywords") or [])
                  if not k.get("off_topic") and (k.get("priority") or {}).get("band") != "low-demand"]
        picked = ranked[: args.top_keywords]
        names = set(picked)
        pool = [r for r in pool if r["keyword"] in names] + \
               [{"keyword": kw, "seen_count": 1, "strategies": ["top"]} for kw in picked
                if kw.lower() not in existing_kw and kw.lower() not in {r["keyword"].lower() for r in pool}]
    if args.keywords:
        wanted = {k.lower() for k in args.keywords}
        have = {r["keyword"].lower() for r in pool}
        pool = [r for r in pool if r["keyword"].lower() in wanted] + \
               [{"keyword": k, "seen_count": 1, "strategies": ["cli"]} for k in args.keywords
                if k.lower() not in have]
    if args.limit:
        pool = pool[: args.limit]

    # 断点续跑：已有 metrics.json 里 24h 内测过的词直接复用（免费源会被限流，别重复打）
    old_path = p_out(d, os.path.join("evidence", "metrics.json"))
    old = read_json(old_path, {"keywords": {}})
    fresh_cut = time.time() - args.max_age_hours * 3600

    def _recent(item: dict) -> bool:
        try:
            ts = datetime.fromisoformat((item or {}).get("observed_at", "").replace("Z", "+00:00")).timestamp()
        except Exception:  # noqa: BLE001
            return False
        return ts >= fresh_cut

    metrics = {"generated_at": now_iso(), "locale": locale,
               "engines": engines, "channels": {}, "keywords": dict(old.get("keywords") or {})}
    ok = {e: 0 for e in engines}
    wiki_ok = 0
    # 维基词条默认取「种子词里出现最多的实词」= 业务头词。
    # 只用候选池会选出修饰词（实测踩过：fcdc 选出 "pro"，把关注度算到 "Pro" 上）
    df = {}
    seed_toks = {t for s in seed_list for t in tokens(s) if len(t) > 2}
    for r in pool:
        for t in set(t for t in tokens(r["keyword"]) if len(t) > 2):
            if seed_toks and t not in seed_toks:
                continue
            df[t] = df.get(t, 0) + 1
    if not df:   # 没有种子就退回候选池
        for r in pool:
            for t in set(t for t in tokens(r["keyword"]) if len(t) > 2):
                df[t] = df.get(t, 0) + 1
    head_default = max(df, key=df.get) if df else None
    head = args.wiki_term or head_default
    log(f"wiki head term: {head}")

    wiki_cache = wikipedia_views(head.title()) if head else None

    def measure(kw: str) -> dict:
        item = {"keyword": kw, "observed_at": now_iso()}
        for name in engines:
            try:
                sugg = ENGINES[name](kw, hl, gl)
                item[name] = engine_stat(sugg, kw)
                item[name]["source"] = f"{name}-suggest"
                item[name]["label"] = "Measured"
            except Exception as exc:  # noqa: BLE001
                item[name] = {"error": str(exc)[:120], "label": "Unknown"}
        item["wikipedia"] = wiki_cache
        return item

    todo = [r["keyword"] for r in pool if not (_recent((old.get("keywords") or {}).get(r["keyword"])))]
    log(f"enrich: total_pool={len(pool)} todo={len(todo)} reuse={len(pool)-len(todo)}")
    done = 0
    if todo:
        from concurrent.futures import ThreadPoolExecutor
        with ThreadPoolExecutor(max_workers=max(1, args.concurrency)) as ex:
            for kw, item in zip(todo, ex.map(measure, todo)):
                # 关键：合并而不是覆盖——已经并入的 trends / SERP / GSC 不能被这轮引擎指标冲掉
                merged = dict(metrics["keywords"].get(kw) or {})
                merged.update(item)
                metrics["keywords"][kw] = merged
                done += 1
                if done % 10 == 0:
                    write_json(old_path, metrics)
                    log(f"  {done}/{len(todo)} …")

    for kw, item in (metrics["keywords"] or {}).items():
        for name in engines:
            if (item.get(name) or {}).get("label") == "Measured":
                ok[name] += 1
        if item.get("wikipedia"):
            wiki_ok += 1

    metrics["channels"] = {
        "google_suggest": {"available": ok.get("google", 0) > 0, "needs_key": False},
        "bing_suggest": {"available": ok.get("bing", 0) > 0, "needs_key": False},
        "youtube_suggest": {"available": ok.get("youtube", 0) > 0, "needs_key": False},
        "amazon_suggest": {"available": ok.get("amazon", 0) > 0, "needs_key": False},
        "wikipedia_pageviews": {"available": wiki_ok > 0, "needs_key": False},
        "google_trends": {"available": "browser", "needs_key": False,
                          "note": "需 ego 浏览器在 trends.google.com 页面内 fetch（见 tool-ladder §4）"},
        "gsc": {"available": "login", "needs_key": False, "note": "需 Google 登录态"},
    }
    write_json(old_path, metrics)
    if args.browser:
        doc = merge_browser_metrics(d, read_json(args.browser, {}) or {})
        log(f"browser metrics merged: {len(doc['keywords'])} keywords")
    log(json.dumps({"keywords_total": len(metrics["keywords"]), "measured_now": done,
                    "engines_ok": ok, "wiki_ok": wiki_ok}, ensure_ascii=False))
    return 0


def cmd_metrics_ingest(args) -> int:
    d = out_dir(args)
    total = 0
    for f in args.file or []:
        payload = read_json(f, {}) or {}
        if not payload:
            log(f"  skip 空文件 {f}")
            continue
        if isinstance(payload, list):
            # SERP 证据文件（serp-batch 格式）：每条带 keyword → 并成 metrics 的 serp 字段
            merged = {}
            for item in payload:
                kw = (item.get("keyword") or "").strip()
                if not kw:
                    continue
                merged[kw] = {"serp": item}
            merge_browser_metrics(d, merged)
            total += len(merged)
        else:
            doc = merge_browser_metrics(d, payload)
            total += len(payload)
    log(json.dumps({"merged_records": total}, ensure_ascii=False))
    return 0


# ---------------------------------------------------------------- brief

INTENT_RULES = [
    # 交易意图：动作明确、有下单对象
    ("transactional", r"\b(buy now|purchase|order now|add to cart|checkout|coupon|discount code)\b"),
    # 商业调研：选型阶段（含 B2B 采购调研，注意 "where to buy" 属于调研不属于下单）
    ("commercial", r"\b(where to buy|for sale|online shop|shop online|supplier|suppliers|manufacturer|"
                   r"factory|wholesale|bulk|moq|best|top|vs|versus|review|reviews|alternative|"
                   r"compare|comparison|worth it|price|prices|pricing|cost|cheap)\b"),
    ("navigational", r"\b(login|sign in|official site|official website|contact us|download|app)\b"),
]
STOP = set("a an the for of to in on with and or is are how what why which best vs "
           "do does can i my your our you me it its at by from size sizes".split())


def classify_intent(kw: str) -> str:
    low = kw.lower()
    for intent, pat in INTENT_RULES:
        if re.search(pat, low):
            return intent
    if low.startswith(("how ", "what ", "why ", "guide", "tutorial")):
        return "informational"
    return "informational"


def tokens(kw: str) -> list:
    return [t for t in re.findall(r"[a-z0-9\u4e00-\u9fff]+", kw.lower()) if t not in STOP]


def cluster_of(kw: str, seeds: list):
    """按归一 token 重合度归簇；同分时更长的种子赢（hanfu dress 胜过 hanfu），避免全站挤进一个大簇。"""
    ktoks = {norm_token(t) for t in tokens(kw)}
    if not ktoks:
        return "misc", 0.0
    best, best_key = "misc", (0.0, 0, 0)
    for seed in seeds:
        stoks = {norm_token(t) for t in tokens(seed)}
        if not stoks:
            continue
        matched = len(ktoks & stoks)
        ratio = matched / len(stoks)
        key = (round(ratio, 4), matched, len(stoks))
        if key > best_key:
            best, best_key = seed, key
    return best, round(best_key[0], 2)


def coverage_of(kw: str, pages: list):
    ktoks = [t for t in tokens(kw) if len(t) > 2]
    if not ktoks:
        return {"status": "missing", "page_url": None, "matched": 0}
    best = None
    for p in pages:
        hay = " ".join(filter(None, [p.get("title", ""), p.get("h1", ""), p.get("slug", ""),
                                     p.get("meta_description", "")])).lower()
        if not hay:
            continue
        hit = sum(1 for t in ktoks if t in hay)
        if hit and (best is None or hit > best[0]):
            best = (hit, p)
    if not best:
        return {"status": "missing", "page_url": None, "matched": 0}
    hit, page = best
    ratio = hit / len(ktoks)
    # 阈值宁严勿松：半相关页算 missing，别把「站里有个含这个词的页」当已覆盖
    if ratio >= 0.85:
        status = "covered"
    elif ratio >= 0.65:
        status = "partial"
    elif ratio >= 0.45:
        status = "thin"
    else:
        return {"status": "missing", "page_url": None, "matched": round(ratio, 2)}
    return {"status": status, "page_url": page["url"], "page_title": page.get("title"),
            "matched": round(ratio, 2)}


INTENT_WEIGHT = {"transactional": 3.0, "commercial": 2.2, "informational": 1.4, "navigational": 0.6}
GAP_FACTOR = {"missing": 1.35, "partial": 1.15, "thin": 1.0, "covered": 0.85}
BAND_QUICK, BAND_GROWTH, BAND_LOW = 6.5, 4.5, None


def _norm01(x, scale: float) -> float:
    if x is None:
        return 0.0
    return max(0.0, min(float(x) / scale, 1.0))


def engine_demand(stat: dict | None) -> float | None:
    """把「补全命中/排名/广度」折成 0-1 需求信号。
    命中排名靠前=该词本身就是被搜索的补全（强需求）；只有广度没命中=只是可扩展，不算需求。"""
    if not stat or stat.get("error"):
        return None
    if stat.get("hit"):
        rank = stat.get("rank") or 99
        if rank <= 3:
            return 1.0
        if rank <= 6:
            return 0.75
        return 0.5
    return 0.25 if (stat.get("breadth") or 0) > 0 else 0.0


def demand_of(m: dict | None):
    """需求强度 0-1：只用真实免费通道；返回 (demand, used[], missing[])。
    权重：trends 0.30 / google 0.18 / amazon 0.12 / youtube 0.08 / bing 0.08 / wiki 0.24。
    注意：trends 若是从种子词继承来的（长尾自己没有 Trends 数据），权重要减半——不能拿头词热度冒充长尾需求。"""
    used, missing = [], []
    parts = []
    if not m:
        return None, used, ["all"]
    inherited = bool(m.get("inherited_from"))
    trends = m.get("trends") or {}
    tr = trends.get("avg")
    # 被污染的 Trends（品牌词撞上同名异业词，如 BSE=印度股票交易所 / kayo=英语单词）不能当需求证据
    if trends.get("contaminated"):
        missing.append("trends(contaminated)")
    elif tr is not None:
        parts.append((0.12 if inherited else 0.30, _norm01(tr, 100)))
        used.append("trends(inherited)" if inherited else "trends")
    else:
        missing.append("trends")
    for name, w in (("google", 0.18), ("amazon", 0.12), ("youtube", 0.08), ("bing", 0.08)):
        val = engine_demand(m.get(name))
        if val is not None:
            parts.append((w, val))
            used.append(name)
        else:
            missing.append(name)
    wk = (m.get("wikipedia") or {}).get("avg")
    if wk:
        parts.append((0.24, _norm01(wk, 50000)))
        used.append("wikipedia")
    else:
        missing.append("wikipedia")
    if not parts:
        return None, used, missing
    total_w = sum(w for w, _ in parts)
    demand = sum(w * v for w, v in parts) / total_w
    # GSC 是自有站实测需求，权重最高：有就与代理指标五五开
    gsc_impr = (m.get("gsc") or {}).get("impressions")
    if gsc_impr is not None:
        demand = 0.5 * demand + 0.5 * _norm01(gsc_impr, 2000)
        used.append("gsc")
    return round(demand, 3), used, missing


def _brand_lock(domains: list, related: list) -> list:
    """品牌锁死探测：related 查询里 ≥50% 都带同一个品牌域名主机名 → 该词是品牌爆款词。
    实测：chinese new year jacket 的 related 8/8 带 adidas，risings 274600/107350 全是 adidas 款。
    品牌词有商标风险且承接页不是我们的品类 → category=brand，按最差竞争处理，不进排产。"""
    rel = []
    for r in (related or []):
        rel.append(str((r or {}).get("q") if isinstance(r, dict) else r).lower())
    rel = [r for r in rel if r]
    if not rel:
        return []
    hit = []
    for d in domains:
        low = str(d).lower()
        if not low or "." not in low:
            continue                      # 抓取噪声（如 "25.3k+"）不是域名
        if any(b in low for b in BIG_BRANDS):
            continue                      # 平台/媒体站不算品牌锁死
        if any(any(x in low for x in marks) for marks in CATEGORY_SETS.values()):
            continue
        host = low.split(".")[0]
        if len(host) < 4:
            continue
        if sum(1 for r in rel if host in r) / len(rel) >= 0.5:
            hit.append(host)
    return hit


def competition_of(m: dict | None):
    """竞争强度 0-1（越低越好）：SERP 域名数、大站占比、广告位；并识别类目错配（SERP 被别的行业占满）。
    返回 (competition, sources, category)。无 SERP 证据返回 (None, [], None)。"""
    serp = (m or {}).get("serp") or {}
    domains = serp.get("top_domains") or []
    if not domains:
        return None, [], None
    low = [d.lower() for d in domains]
    big = sum(1 for d in low if any(b in d for b in BIG_BRANDS))
    ads = len(serp.get("ads") or [])
    comp = min(1.0, 0.5 * (big / len(domains)) + 0.3 * _norm01(len(domains), 10) + 0.2 * _norm01(ads, 4))
    # 类目错配：同一类目域名占 ≥60% 且不是电商（如全是旅游/预订站）→ 我们按商品文章打不进去，按最差竞争处理
    category = None
    for cat, marks in CATEGORY_SETS.items():
        share = sum(1 for d in low if any(x in d for x in marks)) / len(domains)
        if share >= 0.6:
            category = cat
            if cat == "travel":          # 旅游/体验 SERP：与商品站承接类型不一致
                comp = max(comp, 0.9)
            break
    # 品牌锁死：SERP 头部是品牌 + related 全带该品牌 → 商标风险 + 承接类型不匹配，按最差竞争处理
    brand = _brand_lock(domains, serp.get("related") or [])
    if brand:
        category = "brand"
        comp = max(comp, 0.9)
    return round(comp, 3), ["serp"] + (["brand"] if brand else []), category


def score_kw(rec, cluster_match, cov, metrics: dict | None):
    """价值打分 v2：真实指标优先，无指标时降级且计入 data_gap，禁止假装有数据。"""
    kw = rec["keyword"]
    intent = classify_intent(kw)
    words = len(tokens(kw))
    m = metrics or {}
    demand, used, missing = demand_of(m)
    comp, comp_src, serp_category = competition_of(m)
    trend = (m.get("trends") or {}).get("avg")
    gsc_impr = (m.get("gsc") or {}).get("impressions")

    if demand is None:
        # 无引擎/Trends 指标 → 按结构化先验打分；但 SERP 竞争证据有就要用（别浪费已采数据）
        prior = INTENT_WEIGHT[intent] + (0.8 if words >= 3 else 0) + cluster_match * 1.5
        if comp is not None:
            prior *= (0.45 + 0.55 * (1 - comp))
        score = round(prior, 2)
        band = band_of(score)
        reason = (f"NO-DEMAND-DATA prior: intent={intent} longtail={words>=3} "
                  f"competition={comp} (src={','.join(comp_src) or '-'}) serp_category={serp_category}")
        return score, intent, band, {"demand": None, "competition": comp, "serp_category": serp_category,
                                     "used": comp_src, "missing": missing,
                                     "data_gap": True, "reason": reason}

    comp_f = comp if comp is not None else 0.6     # 无 SERP：按中等竞争（并记 missing）
    base = 0.5 + 0.5 * demand
    score = (INTENT_WEIGHT[intent] / 3.0) * 10 * base * (0.4 + 0.6 * (1 - comp_f))
    score *= GAP_FACTOR.get(cov["status"], 1.0)
    score *= 1.1 if words >= 3 else 1.0
    score = round(score, 2)

    # 需求接近零（如 trends 长期均值 <5 且无 GSC 曝光）→ 低需求，不进排产
    if (trend is not None and trend < 5 and not gsc_impr) or (demand is not None and demand < 0.04):
        band = "low-demand"
    else:
        band = band_of(score)
    reason = (f"intent={intent} demand={demand} (src={','.join(used) or '-'}) "
              f"competition={comp} (src={','.join(comp_src) or '-'}) serp_category={serp_category} coverage={cov['status']} "
              f"trend_avg={trend} gsc_impr={gsc_impr} missing={','.join(missing) or '-'}")
    return score, intent, band, {"demand": demand, "competition": comp, "serp_category": serp_category, "used": used,
                                 "missing": missing, "data_gap": bool(missing),
                                 "reason": reason}


def band_of(score: float) -> str:
    if score >= BAND_QUICK:
        return "quick-win"
    if score >= BAND_GROWTH:
        return "growth"
    return "long-term"


FORMAT_BY_INTENT = {
    "informational": ("guide", "1200-1800"),
    "commercial": ("comparison-or-buying-guide", "1500-2200"),
    "transactional": ("collection-or-product", "600-900"),
    "navigational": ("support-page", "400-700"),
}
B2B_RE = re.compile(r"\b(wholesale|supplier|suppliers|manufacturer|factory|bulk|moq|oem|odm)\b", re.I)


def format_of(intent: str, keyword: str):
    """页面格式：B2B 采购词给 supplier 页，其余按意图；格式决定 H2 骨架和字数带宽。"""
    if intent == "commercial" and B2B_RE.search(keyword):
        return "b2b-supplier-page", "900-1400"
    return FORMAT_BY_INTENT[intent]


QUESTION_START = re.compile(r"^(are|is|do|does|can|should|will|was|were|why|how|what|which|who|where)\b", re.I)


def sentence_case(text: str) -> str:
    text = (text or "").strip()
    return text[:1].upper() + text[1:] if text else text


def h2_outline(primary: str, fmt: str, intent: str, serp: dict | None, secondary: list) -> list:
    """文章布局：优先用真实 PAA/related 问句做小节，没有就按格式模板，禁止凭空编事实段。"""
    questions = []
    if serp:
        questions = [q for q in (serp.get("paa") or []) + (serp.get("related") or [])
                     if q.strip().lower() != primary.lower()]
    head = primary.strip()
    # 疑问式关键词不要再套 "What is X"（会变成 "What is are hanfus..."）
    opener = (f"Direct answer（首段 40-60 词直答：{head}）"
              if QUESTION_START.match(head) else f"What is {head}（首段 40-60 词直答，answer-first）")
    if fmt == "guide":
        return [opener, f"Types / styles of {head}"] + questions[:4] + [
                "How to choose（材质 / 尺码 / 场景，须与站点规格一致）",
                "FAQ（3 条，用 PAA 原问句）"]
    if fmt == "comparison-or-buying-guide":
        return [f"{head} — 结论先行（谁适合 / 谁不适合）",
                "对比维度表（价格区间 / 材质 / 尺码 / 交期，数字必须有来源）"] + questions[:3] + [
                "购买渠道与验货要点（本站可承接的环节写清）",
                "FAQ（3 条，用 PAA 原问句）"]
    if fmt == "b2b-supplier-page":
        return [f"{head} — 采购结论先行（MOQ / 交期 / 定制范围，须与站点事实一致）",
                "供应商对比表（自有工厂 vs 贸易商 vs 平台，仅写可核实项）"] + questions[:3] + [
                "打样与批量流程",
                "FAQ（B2B 买家常问：MOQ / 交期 / 定制 / 认证）"]
    if fmt == "collection-or-product":
        return [f"{head} 产品要点（规格表：材质 / 尺码 / 交期）",
                "MOQ / 交期 / 定制说明（须与站点事实一致）",
                "FAQ"]
    return ["问题说明", "解决步骤", "FAQ"]


def cmd_brief(args) -> int:
    d = out_dir(args)
    cands = read_json(p_out(d, "candidates.json"), {"records": []})["records"]
    inv = read_json(p_out(d, "inventory.json"), {"pages": []})
    cap = read_json(p_out(d, "capability.json"), {})
    if not cands:
        log("error: candidates.json 为空，先跑 suggest / serp-ingest")
        return 2

    seeds = list(args.seed or [])
    seeds_src = "cli"
    if not seeds:
        saved = read_json(p_out(d, "seeds.json"), {"seeds": []}).get("seeds", [])
        if saved:
            seeds, seeds_src = saved, "seeds.json"
    if not seeds:
        # 从站点资产里推种子：优先分类/产品标题，其次分类 slug（空标题时也能给出业务身份）
        freq = {}
        for p in inv["pages"]:
            if p["type"] in ("category", "product", "home") and p.get("title"):
                for t in tokens(p["title"]):
                    if len(t) > 2:
                        freq[t] = freq.get(t, 0) + 1
        seeds = [w for w, c in sorted(freq.items(), key=lambda kv: -kv[1])[:6]]
        seeds_src = "inventory-titles"
    if not seeds:
        log("error: 没有种子词，用 --seed 指定（或先跑 suggest 落 seeds.json）")
        return 2
    log(f"seeds[{seeds_src}]: {seeds}")

    pages = inv["pages"]
    seed_toks = seed_token_set(seeds)
    off_topic = 0
    # 真实指标（数据分析师产出）：evidence/metrics.json，按关键词精确匹配
    metrics_doc = read_json(p_out(d, os.path.join("evidence", "metrics.json")), {"keywords": {}})
    metrics_by_kw = {k.lower(): v for k, v in (metrics_doc.get("keywords") or {}).items()}
    for rec in cands:
        cluster, match = cluster_of(rec["keyword"], seeds)
        cov = coverage_of(rec["keyword"], pages)
        m = metrics_by_kw.get(rec["keyword"].lower())
        own_metrics = m is not None
        if m is None:
            # 长尾没有自己的指标时继承同簇种子词的 trends/SERP（取「最长匹配」= 最具体的种子，
            # 否则 "Wholesale hanfu near me" 会错继承 "hanfu" 的 56，而不是 "wholesale hanfu" 的 2）
            nk = norm_phrase(rec["keyword"])
            for seed in sorted(seeds, key=len, reverse=True):
                ns = norm_phrase(seed)
                sm = metrics_by_kw.get(seed.lower())
                if ns and ns in nk and sm:
                    m = {"trends": sm.get("trends"), "serp": sm.get("serp"),
                         "inherited_from": seed}
                    break
        score, intent, band, value = score_kw(rec, match, cov, m)
        rec["cluster"] = cluster
        rec["intent"] = intent
        rec["coverage"] = cov
        rec["value"] = value
        rec["priority"] = {"score": score, "band": band, "reason": value["reason"]}
        if m:
            rec["metrics"] = {
                "volume": None, "volume_label": "Unknown",
                "note": "免费通道不提供绝对搜索量；用 demand/competition 代理指标排序",
                "inherited_from": m.get("inherited_from"),
                "demand": value["demand"], "competition": value["competition"],
                "serp_category": value.get("serp_category"),
                "trend_avg": (m.get("trends") or {}).get("avg"),
                "trend_direction_pct": (m.get("trends") or {}).get("trend_direction_pct"),
                "wiki_views_avg": (m.get("wikipedia") or {}).get("avg"),
                "suggest_breadth": {e: (m.get(e) or {}).get("breadth")
                                    for e in ("google", "bing", "youtube", "amazon")},
                "gsc": m.get("gsc"),
                "sources": value["used"], "missing": value["missing"],
            }
        rec["long_tail"] = len(tokens(rec["keyword"])) >= 3
        rec["funnel"] = {"informational": "awareness", "commercial": "consideration",
                         "transactional": "decision", "navigational": "decision"}[intent]
        # 与种子无关的 autocomplete 噪声（邻域同音词）标 off_topic，不进文章布局
        # 品牌陷阱：SERP 头部品牌 + related 全带品牌（实测 adidas/chinese new year jacket）→ 不排产
        # 跨境闸门（纵深防御）：非 zh-* locale 下 CJK 词一律 off_topic，不管它从哪个通道进来
        if (rec.get("value") or {}).get("serp_category") == "brand":
            rec["off_topic"] = True
            rec["off_topic_reason"] = "brand-trap"
            rec["brand_trap"] = True
            off_topic += 1
        elif has_brand_token(rec["keyword"]):
            rec["off_topic"] = True
            rec["off_topic_reason"] = "brand-token"
            rec["brand_trap"] = True
            off_topic += 1
        elif is_domestic_script(rec["keyword"]) and not args.locale.lower().startswith("zh"):
            rec["off_topic"] = True
            rec["off_topic_reason"] = "domestic-script"
            off_topic += 1
        elif not relevant_to_seeds(rec["keyword"], seed_toks) or (cluster == "misc" and match < 0.5):
            rec["off_topic"] = True
            off_topic += 1

    cands.sort(key=lambda r: -r["priority"]["score"])

    data_coverage = {
        "keywords_with_metrics": sum(1 for r in cands if r.get("metrics")),
        "keywords_with_own_metrics": sum(1 for r in cands
                                         if (r.get("metrics") or {}).get("inherited_from") is None
                                         and r.get("metrics")),
        "keywords_inherited_metrics": sum(1 for r in cands
                                          if (r.get("metrics") or {}).get("inherited_from")),
        "keywords_total": len(cands),
        "with_trends": sum(1 for r in cands if (r.get("metrics") or {}).get("trend_avg") is not None),
        "with_gsc": sum(1 for r in cands if (r.get("metrics") or {}).get("gsc")),
        "with_serp": sum(1 for r in cands if (r.get("metrics") or {}).get("competition") is not None),
        "ratio": round(sum(1 for r in cands if (r.get("metrics") or {}).get("inherited_from") is None
                           and r.get("metrics")) / max(len(cands), 1), 3),
    }

    # 一页一主词：同 cluster 内得分最高的当 pillar，其余为支持词；同词只留一条
    seen = set()
    clusters = {}
    for rec in cands:
        if rec.get("off_topic"):
            continue
        if (rec.get("priority") or {}).get("band") == "low-demand":
            continue      # 数据判低需求（trends 均值 <5 且无 GSC 曝光）：不进文章布局
        kw = rec["keyword"].lower()
        if kw in seen:
            continue
        seen.add(kw)
        clusters.setdefault(rec["cluster"], []).append(rec)

    plan_articles = []
    # 站点 slug 前缀：Weline 多语言站是 /en_US/blog/xxx，proposed owner 必须带上前缀，否则 404
    def _prefix_of(url: str) -> str:
        parts = [s for s in urllib.parse.urlparse(url or "").path.split("/") if s]
        return "/" + "/".join(parts[:2]) + "/" if len(parts) >= 3 else ""

    url_prefix = ""
    blog_prefix = ""
    counts = {}
    root_level_blog = False   # WordPress 常见：文章就在根级 /slug/（实测 fcdcmotor）
    for p in pages:
        if p.get("type") not in ("blog", "category", "product"):
            continue
        if p.get("type") == "blog":
            segs = [s for s in urllib.parse.urlparse(p.get("url") or "").path.split("/") if s]
            if len(segs) == 1:
                root_level_blog = True
        pref = _prefix_of(p.get("url", ""))
        if not pref:
            continue
        counts[pref] = counts.get(pref, 0) + 1
        if p.get("type") == "blog" and not blog_prefix:
            blog_prefix = pref
    if root_level_blog:
        url_prefix = "/"
    else:
        url_prefix = blog_prefix or (max(counts, key=counts.get) if counts else "/")
    for cluster, recs in clusters.items():
        recs.sort(key=lambda r: -r["priority"]["score"])
        primary = recs[0]
        intent = primary["intent"]
        fmt, word_band = format_of(intent, primary["keyword"])
        secondary = [r["keyword"] for r in recs[1:9]]
        # 内链候选：站内同 cluster 已有页面（必须命中 cluster 头两个实词，最多 3 条真实 URL）
        head_tokens = [t for t in tokens(cluster) if len(t) > 2][:2]
        internal = []
        for p in pages:
            if len(internal) >= 3:
                break
            hay = " ".join(filter(None, [p.get("title", ""), p.get("slug", "")])).lower()
            if head_tokens and all(t in hay for t in head_tokens) and p["url"] not in internal:
                internal.append(p["url"])
        slug_base = re.sub(r"[^a-z0-9]+", "-", primary["keyword"].lower()).strip("-")
        owner = primary["coverage"].get("page_url") or f"{url_prefix}{slug_base}"
        draft_title = primary["keyword"].title() + (f" — {args.brand}" if args.brand else "")
        plan_articles.append({
            "cluster": cluster,
            "primary_keyword": primary["keyword"],
            "secondary_keywords": secondary,
            "intent": intent,
            "funnel": primary["funnel"],
            "format": fmt,
            "word_band": word_band,
            "title": draft_title,
            "h1": sentence_case(primary["keyword"]),
            "h2_outline": h2_outline(primary["keyword"], fmt, intent, primary.get("serp"), secondary),
            "internal_links": internal,
            "owner_page": owner,
            "coverage_status": primary["coverage"]["status"],
            "priority_score": primary["priority"]["score"],
            "band": primary["priority"]["band"],
            "value": primary.get("value"),
            "metrics": primary.get("metrics"),
            "evidence": {
                "label": primary["evidence"]["label"],
                "source": primary["evidence"]["source"],
                "observed_at": primary["evidence"]["observed_at"],
                "volume": None, "difficulty": None,
                "note": "搜量/难度无付费源，禁止写估算数字进正文",
            },
            "serp": {
                "sampled": bool(primary.get("serp")),
                "our_position": (primary.get("serp") or {}).get("our_position"),
                "our_position_note": "null = 抓取结果里没有本站（未进前排），不是排名 0，也不是没测",
                "top_domains": (primary.get("serp") or {}).get("top_domains", [])[:10],
                "features": (primary.get("serp") or {}).get("features", []),
            },
            "gap_type": {"missing": "coverage-gap（缺页）",
                         "partial": "intent-gap（有页但意图/角度不匹配）",
                         "thin": "depth-gap（有页但内容薄）",
                         "covered": "refresh（已覆盖，做更新/内链）"}[primary["coverage"]["status"]],
        })
    plan_articles.sort(key=lambda a: -a["priority_score"])

    # cannibalization 检查
    primaries = {}
    cannibal = []
    for a in plan_articles:
        key = a["cluster"]
        if key in primaries:
            cannibal.append({"cluster": key, "a": primaries[key], "b": a["primary_keyword"]})
        else:
            primaries[key] = a["primary_keyword"]

    keywords_doc = {
        "version": VERSION,
        "generated_by": "seo-geo/scripts/seoops.py brief",
        "generated_at": now_iso(),
        "site": args.site or inv.get("site"),
        "market": args.market,
        "locale": args.locale,
        "seeds": seeds,
        "channels": cap.get("channels", {}),
        "evidence_policy": {
            "Measured": "通道真实返回（autocomplete / SERP / GSC）",
            "Estimated": "由实测派生（如词族规模、季节方向），必须在 evidence.note 写推导方式",
            "Unknown": "无数据源，metric 留 null；禁止用经验值填数字",
        },
        "stats": {
            "keywords": len(cands),
            "long_tail": sum(1 for r in cands if r["long_tail"]),
            "off_topic": off_topic,
            "clusters": len(clusters),
            "coverage": {s: sum(1 for r in cands if r["coverage"]["status"] == s)
                         for s in ("covered", "thin", "partial", "missing")},
            "bands": {b: sum(1 for r in cands if r["priority"]["band"] == b)
                      for b in ("quick-win", "growth", "long-term", "low-demand")},
            "serp_sampled": sum(1 for r in cands if r.get("serp")),
            "brand_trap": sum(1 for r in cands if r.get("brand_trap")),
            "domestic_script": sum(1 for r in cands if r.get("off_topic_reason") == "domestic-script"),
            "data_coverage": data_coverage,
        },
        "metrics_channels": metrics_doc.get("channels", {}),
        "keywords": cands,
    }
    write_json(p_out(d, "keywords.json"), keywords_doc)

    plan_doc = {
        "version": VERSION,
        "generated_by": "seo-geo/scripts/seoops.py brief",
        "generated_at": now_iso(),
        "site": args.site or inv.get("site"),
        "market": args.market,
        "locale": args.locale,
        "rules": [
            "一页一主词（one owner per cluster）：同 cluster 不得两篇文章抢同一主词",
            "排序按 priority.score 降序，取前 N 篇进入本轮写作",
            "标题/H2 里的数字与规格必须在站点事实或证据文件里存在，禁止编造",
        ],
        "articles": plan_articles[: args.max_articles],
        "cannibalization": cannibal,
        "all_clusters": [{"cluster": c, "primary": a["primary_keyword"], "band": a["band"]}
                         for c, a in ((a["cluster"], a) for a in plan_articles)],
    }
    write_json(p_out(d, "content-plan.json"), plan_doc)

    lines = [f"# {args.site or inv.get('site')} · SEO 词库与文章布局", "",
             f"> 生成：{keywords_doc['generated_at']} ｜ 通道：{', '.join(cap.get('usable_now', [])) or '无'}"
             f" ｜ market={args.market} locale={args.locale}", "",
             "## 词库概况", "",
             f"- 候选词 {keywords_doc['stats']['keywords']}（长尾 {keywords_doc['stats']['long_tail']}）",
             f"- 待覆盖：missing {keywords_doc['stats']['coverage']['missing']} / "
             f"partial {keywords_doc['stats']['coverage']['partial']} / "
             f"thin {keywords_doc['stats']['coverage']['thin']} / "
             f"covered {keywords_doc['stats']['coverage']['covered']}",
             f"- 分档：quick-win {keywords_doc['stats']['bands']['quick-win']} / "
             f"growth {keywords_doc['stats']['bands']['growth']} / "
             f"long-term {keywords_doc['stats']['bands']['long-term']} / "
             f"low-demand {keywords_doc['stats']['bands']['low-demand']}（不排产）",
             f"- SERP 已采样：{keywords_doc['stats']['serp_sampled']} 个词", "",
             f"- 品牌陷阱剔除：{keywords_doc['stats']['brand_trap']} 个词（品牌爆款，有商标风险，不排产） ｜ "
             f"国内脚本剔除：{keywords_doc['stats']['domestic_script']} 个（跨境站只认境外需求侧）", "",
             "## 文章布局（本轮）", ""]
    for i, a in enumerate(plan_doc["articles"], 1):
        lines.append(f"### {i}. [{a['band']} {a['priority_score']}] {a['primary_keyword']}")
        lines.append("")
        lines.append(f"- cluster `{a['cluster']}` ｜ intent {a['intent']} ｜ 格式 {a['format']} ｜ 字数 {a['word_band']}")
        lines.append(f"- 现有承接页：{a['owner_page']}（coverage={a['coverage_status']}）")
        lines.append(f"- 副词：{', '.join(a['secondary_keywords'][:6]) or '—'}")
        lines.append(f"- 内链：{', '.join(a['internal_links']) or '（站内暂无同簇页，先建 pillar）'}")
        lines.append("- H2 布局：")
        for h in a["h2_outline"]:
            lines.append(f"  - {h}")
        lines.append("")
    if cannibal:
        lines.append("## 词食（cannibalization）警告")
        lines.append("")
        for c in cannibal:
            lines.append(f"- cluster `{c['cluster']}`：`{c['a']}` 与 `{c['b']}` 抢同簇，选一个当 pillar")
        lines.append("")
    lines.append("## 下一步（运营交接）")
    lines.append("")
    lines.append("1. 从 `content-plan.json` 取前 N 篇 → 写作（weline-blog-article / content-writer）")
    lines.append("2. 发布后用 weline-seo-verify 逐篇断言词位（title/meta/H1/JSON-LD）")
    lines.append("3. 28 天后回填 keywords.json 的 coverage / GSC 表现，再跑一次 brief 迭代")
    with open(p_out(d, "content-plan.md"), "w", encoding="utf-8") as fh:
        fh.write("\n".join(lines) + "\n")

    log(json.dumps({"keywords": len(cands), "articles": len(plan_doc["articles"]),
                    "cannibalization": len(cannibal)}, ensure_ascii=False))
    return 0


# ---------------------------------------------------------------- cli


def main(argv=None) -> int:
    p = argparse.ArgumentParser(description="SEO 词库引擎（无钥优先）")
    sub = p.add_subparsers(dest="cmd", required=True)

    def add_common(sp):
        sp.add_argument("--out", required=True, help="站点 opc/seo 目录")

    sp = sub.add_parser("probe", help="能力探测")
    add_common(sp)
    sp.add_argument("--site", default="", help="站点根 URL")
    sp.set_defaults(func=cmd_probe)

    sp = sub.add_parser("inventory", help="站内资产盘点")
    add_common(sp)
    sp.add_argument("--site", default="")
    sp.add_argument("--file", default="", help="本地 sitemap.xml（浏览器取到的）")
    sp.add_argument("--locale", default="en-us")
    sp.add_argument("--fetch-titles", type=int, default=0, help="抓多少页的 title/meta/h1（默认 0）")
    sp.set_defaults(func=cmd_inventory)

    sp = sub.add_parser("suggest", help="Autocomplete 扩词")
    add_common(sp)
    sp.add_argument("--seed", action="append", default=[])
    sp.add_argument("--seeds-file", default="")
    sp.add_argument("--locale", default="en-us")
    sp.add_argument("--alpha", action="store_true", help="seed + a..z 展开")
    sp.add_argument("--questions", action="store_true", help="疑问/商业前缀展开")
    sp.add_argument("--modifiers", nargs="*", default=[], help="seed + 自定义后缀")
    sp.add_argument("--max-requests", type=int, default=120)
    sp.add_argument("--delay", type=float, default=0.15)
    sp.set_defaults(func=cmd_suggest)

    sp = sub.add_parser("prune", help="清词库噪声（默认删非 zh locale 的 CJK 国内词）")
    add_common(sp)
    sp.add_argument("--locale", default="en-us")
    sp.add_argument("--keep-domestic", action="store_true", help="保留 CJK 词（仅国内站或纯参考时）")
    sp.set_defaults(func=cmd_prune)

    sp = sub.add_parser("serp-ingest", help="吃 SERP 证据")
    add_common(sp)
    sp.add_argument("--file", action="append", default=[])
    sp.set_defaults(func=cmd_serp_ingest)

    sp = sub.add_parser("enrich", help="补真实免费指标（4 引擎补全 + 维基关注度，可并浏览器指标）")
    add_common(sp)
    sp.add_argument("--locale", default="en-us")
    sp.add_argument("--limit", type=int, default=40, help="给前 N 个候选补指标（默认 40，别一次全跑）")
    sp.add_argument("--engines", nargs="*", default=None,
                    choices=list(ENGINES), help="只跑指定引擎（默认全部）")
    sp.add_argument("--wiki-term", default="", help="维基词条名（默认取关键词最后一个实词，首字母大写）")
    sp.add_argument("--keywords", nargs="*", default=None, help="只补这些关键词（第二轮补采用）")
    sp.add_argument("--top-keywords", type=int, default=0,
                    help="读 keywords.json，给当前排名前 N 的词补指标（迭代打分用）")
    sp.add_argument("--browser", default="", help="浏览器抓的 trends/serp/gsc JSON，顺带并进 metrics.json")
    sp.add_argument("--concurrency", type=int, default=4, help="并发数（免费源别超过 4）")
    sp.add_argument("--max-age-hours", type=int, default=24, help="24h 内测过的词直接复用（断点续跑）")
    sp.add_argument("--delay", type=float, default=0.2)
    sp.set_defaults(func=cmd_enrich)

    sp = sub.add_parser("metrics-ingest", help="并入浏览器抓的真实指标（trends/SERP/GSC）")
    add_common(sp)
    sp.add_argument("--file", action="append", default=[])
    sp.set_defaults(func=cmd_metrics_ingest)

    sp = sub.add_parser("brief", help="词表 + 文章布局")
    add_common(sp)
    sp.add_argument("--seed", action="append", default=[])
    sp.add_argument("--market", default="en-US")
    sp.add_argument("--locale", default="en-us")
    sp.add_argument("--site", default="")
    sp.add_argument("--max-articles", type=int, default=5)
    sp.add_argument("--brand", default="", help="草稿标题的后缀品牌名（可选）")
    sp.set_defaults(func=cmd_brief)

    args = p.parse_args(argv)
    return args.func(args)


if __name__ == "__main__":
    sys.exit(main())
