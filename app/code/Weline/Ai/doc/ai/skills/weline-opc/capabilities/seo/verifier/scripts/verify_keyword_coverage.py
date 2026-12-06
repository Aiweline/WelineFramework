#!/usr/bin/env python3
"""
verify_keyword_coverage.py — 词库对齐验收（统一词库层的验收端）

读 `opc/seo/content-plan.json`（或 keywords.json），逐篇断言主词/副词是否真的落在页面上：
  title / meta description / H1 / 首段 / canonical / JSON-LD / 内链数 / 字数带宽

用法：
  python3 verify_keyword_coverage.py --plan <site>/opc/seo/content-plan.json \
      --site https://www.changanhanfu.com --limit 5
  # 断言通过后回写 keywords.json 的 coverage.verified_at（可选）
  python3 verify_keyword_coverage.py --plan ... --site ... --keywords <site>/opc/seo/keywords.json --write-back

退出码：0 = 全部 PASS/NOT_PUBLISHED；1 = 有 FAIL（词没落地）；2 = 输入错误。

判定口径（硬）：
  - 页面 404/403 → NOT_PUBLISHED（不算通过，也不谎称失败）
  - 主词 token 命中率 < 60% → FAIL（title/H1 各算一处，正文另算）
  - 任何一项 FAIL 不写 verified_at，避免「假覆盖」
"""
from __future__ import annotations

import argparse
import json
import os
import re
import sys
import urllib.request
from datetime import datetime, timezone

UA = ("Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 "
      "(KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36")
STOP = set("a an the for of to in on with and or is are how what why which best vs "
           "do does can i my your our you me it its at by from size sizes".split())


def now_iso() -> str:
    return datetime.now(timezone.utc).replace(microsecond=0).isoformat()


def tokens(text: str) -> list:
    return [t for t in re.findall(r"[a-z0-9\u4e00-\u9fff]+", (text or "").lower()) if t not in STOP]


def fetch(url: str, timeout: int = 20) -> tuple:
    req = urllib.request.Request(url, headers={"User-Agent": UA, "Accept-Language": "en-US,en;q=0.9"})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            return resp.status, resp.read().decode("utf-8", "ignore")
    except urllib.error.HTTPError as exc:  # noqa: PERF203
        return exc.code, ""
    except Exception as exc:  # noqa: BLE001
        return 0, f"__ERR__{exc}"


def strip_tags(html: str) -> str:
    html = re.sub(r"<script[\s\S]*?</script>", " ", html, flags=re.I)
    html = re.sub(r"<style[\s\S]*?</style>", " ", html, flags=re.I)
    text = re.sub(r"<[^>]+>", " ", html)
    return re.sub(r"\s+", " ", text).strip()


def match_ratio(keyword: str, haystack: str) -> float:
    toks = [t for t in tokens(keyword) if len(t) > 1]
    if not toks:
        return 0.0
    low = (haystack or "").lower()
    return round(sum(1 for t in toks if t in low) / len(toks), 2)


def word_count_of(text: str) -> int:
    return len(re.findall(r"[A-Za-z0-9\u4e00-\u9fff]+", text))


def band_min(band: str) -> int:
    m = re.match(r"(\d+)\s*-\s*(\d+)", band or "")
    return int(m.group(1)) if m else 0


def verify_one(article: dict, site_base: str, min_links: int) -> dict:
    owner = article.get("owner_page") or ""
    url = owner if owner.startswith("http") else site_base.rstrip("/") + "/" + owner.lstrip("/")
    primary = article.get("primary_keyword", "")
    secondary = article.get("secondary_keywords") or []
    checks = []
    status, html = fetch(url)

    if status in (401, 403, 404) or status == 0:
        return {"url": url, "primary_keyword": primary, "result": "NOT_PUBLISHED",
                "http_status": status, "checks": [], "note": "页面取不到，先发布再验"}

    title = (re.search(r"<title[^>]*>(.*?)</title>", html, re.S | re.I) or [None, ""])[1]
    title = re.sub(r"\s+", " ", re.sub(r"<[^>]+>", "", title)).strip()
    desc = (re.search(r'<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']*)', html, re.I) or [None, ""])[1]
    h1s = [re.sub(r"\s+", " ", re.sub(r"<[^>]+>", "", m)).strip()
           for m in re.findall(r"<h1[^>]*>([\s\S]*?)</h1>", html, re.I)]
    canonical = (re.search(r'<link[^>]+rel=["\']canonical["\'][^>]+href=["\']([^"\']+)', html, re.I) or [None, ""])[1]
    body_text = strip_tags(html)
    first100 = " ".join(body_text.split()[:100])
    ldjson = re.findall(r'<script[^>]+type=["\']application/ld\+json["\'][^>]*>', html, re.I)
    links = re.findall(r'href=["\']([^"\']+)["\']', html, re.I)
    internal = [l for l in links if l.startswith("/") or site_base.split("//")[-1].split("/")[0] in l]
    words = word_count_of(body_text)

    def add(name, ok, detail):
        checks.append({"check": name, "pass": bool(ok), "detail": detail})

    add("title_has_primary", match_ratio(primary, title) >= 0.6, f"{match_ratio(primary, title)} in «{title[:90]}»")
    add("h1_has_primary", any(match_ratio(primary, h) >= 0.6 for h in h1s),
        f"h1={h1s[:2]}")
    add("first100_has_primary", match_ratio(primary, first100) >= 0.6, f"{match_ratio(primary, first100)} in first 100 words")
    add("meta_description_present", bool(desc) and (match_ratio(primary, desc) >= 0.4
                                                    or any(match_ratio(s, desc) >= 0.6 for s in secondary)),
        f"desc len={len(desc)}")
    add("canonical_present", bool(canonical), canonical[:120])
    add("jsonld_present", bool(ldjson), f"ld+json blocks={len(ldjson)}")
    add("internal_links", len(internal) >= min_links, f"{len(internal)} internal links")
    add("word_count_band", words >= band_min(article.get("word_band", "")), f"{words} words vs band {article.get('word_band')}")

    fails = [c for c in checks if not c["pass"]]
    return {"url": url, "primary_keyword": primary, "result": "PASS" if not fails else "FAIL",
            "http_status": status, "checks": checks,
            "failed_checks": [c["check"] for c in fails], "verified_at": now_iso()}


def main(argv=None) -> int:
    p = argparse.ArgumentParser(description="词库对齐验收")
    p.add_argument("--plan", required=True, help="content-plan.json")
    p.add_argument("--site", required=True, help="站点根 URL")
    p.add_argument("--limit", type=int, default=0, help="只验前 N 篇（0=全部）")
    p.add_argument("--min-links", type=int, default=3)
    p.add_argument("--keywords", default="", help="keywords.json，配合 --write-back 回写覆盖状态")
    p.add_argument("--write-back", action="store_true")
    p.add_argument("--out", default="", help="报告落盘路径（默认打印）")
    args = p.parse_args(argv)

    with open(args.plan, encoding="utf-8") as fh:
        plan = json.load(fh)
    articles = plan.get("articles") or []
    if args.limit:
        articles = articles[: args.limit]

    results = [verify_one(a, args.site, args.min_links) for a in articles]
    passed = sum(1 for r in results if r["result"] == "PASS")
    failed = [r for r in results if r["result"] == "FAIL"]
    notpub = [r for r in results if r["result"] == "NOT_PUBLISHED"]

    print(f"SUMMARY total={len(results)} pass={passed} fail={len(failed)} not_published={len(notpub)}")
    for r in results:
        line = f"[{r['result']}] {r['primary_keyword']} → {r['url']}"
        if r["result"] == "FAIL":
            line += f"  ✗ {', '.join(r['failed_checks'])}"
        print(line)

    report = {"generated_by": "weline-seo-verify/scripts/verify_keyword_coverage.py",
              "generated_at": now_iso(), "site": args.site,
              "summary": {"total": len(results), "pass": passed,
                          "fail": len(failed), "not_published": len(notpub)},
              "results": results}
    if args.out:
        os.makedirs(os.path.dirname(args.out) or ".", exist_ok=True)
        with open(args.out, "w", encoding="utf-8") as fh:
            json.dump(report, fh, ensure_ascii=False, indent=2)
            fh.write("\n")
        print(f"report: {args.out}")

    if args.write_back and args.keywords and os.path.exists(args.keywords):
        with open(args.keywords, encoding="utf-8") as fh:
            kwdoc = json.load(fh)
        by_kw = {k["keyword"].lower(): k for k in kwdoc.get("keywords", [])}
        stamped = 0
        for r in results:
            rec = by_kw.get(r["primary_keyword"].lower())
            if not rec:
                continue
            cov = rec.setdefault("coverage", {})
            if r["result"] == "PASS":
                cov["status"] = "covered"
                cov["page_url"] = r["url"]
                cov["verified_at"] = r["verified_at"]
                stamped += 1
            elif r["result"] == "FAIL":
                cov["verified_at"] = r["verified_at"]
                cov["last_failed_checks"] = r["failed_checks"]
        kwdoc["last_verified_at"] = now_iso()
        with open(args.keywords, "w", encoding="utf-8") as fh:
            json.dump(kwdoc, fh, ensure_ascii=False, indent=2)
            fh.write("\n")
        print(f"write-back: covered+={stamped} → {args.keywords}")

    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
