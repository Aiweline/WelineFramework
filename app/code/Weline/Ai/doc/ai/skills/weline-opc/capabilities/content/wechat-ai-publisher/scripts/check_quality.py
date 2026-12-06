#!/usr/bin/env python3
"""
发文前质量检查（把 writing-quality.md 的规范变成可跑的校验）

检查 4 类共 9 项：
  反翻译腔：物理动作隐喻 / 「形容词+冒号」起手式 / 未翻译英文词 / 段落节奏
  标题：    字数区间 / 情绪词数量
  排版：    段落过长（手机端基线）
  红线：    禁用词 / 绝对化用词 / 模糊数量词

用法：
  python3 check_quality.py article.md
  python3 check_quality.py article.md --json
  python3 check_quality.py article.md --banned-file my_banned.txt
  python3 check_quality.py article.md --title-chars 18,32

退出码：0=通过  1=有警告  2=有错误
零依赖，仅用标准库。
"""
import argparse
import json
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

from pathlib import Path

# ---- 默认词表（可用 --banned-file 追加/覆盖） ----
DEFAULT_BANNED = [
    "震惊", "震撼", "重磅", "炸裂", "炸了", "逆天", "惊呆",
    "必看", "一定要看", "不看后悔", "错过后悔",
    "一文读懂", "保姆级", "万字长文", "超全攻略", "全网最全",
    "刷屏", "沸腾", "疯传", "火爆",
]
ABSOLUTE_WORDS = ["唯一", "首创", "颠覆", "登顶", "最强", "绝无仅有", "史无前例", "第一品牌"]
VAGUE_NUMBERS = ["多个", "一系列", "若干", "一些", "大量", "许多", "各种各样的"]

# 物理动作隐喻直译 → 中文常态说法
ACTION_METAPHOR = {
    "接住": "收到 / 采纳", "击穿": "推翻", "打穿": "突破", "拆解": "分析",
    "撑不住": "难以支撑", "收口": "收尾 / 总结", "扛住": "顶住",
    "推开": "拒绝", "收紧": "缩减", "抓手": "切入点", "闭环": "完整流程",
    # 高频直译词：英文都有对应动词，中文日常另有自然说法
    "落地": "实施 / 执行", "对齐": "达成一致", "赋能": "帮助 / 支持",
    "沉淀": "积累", "链路": "流程 / 环节", "颗粒度": "细致程度",
    "底层逻辑": "根本原因", "心智": "认知", "范式": "模式",
}
# 未翻译英文词（有统一中文译法的）
EN_LEFTOVER = [
    "context", "state", "cache", "claim", "insight", "leverage",
    "mindset", "paradigm", "align", "workflow",
    "scenario", "roadmap", "deliverable", "baseline", "feedback", "feature",
]
# 「形容词+冒号」起手式
COLON_OPENERS = ["很清晰", "很直接", "很简单", "很明显", "很重要", "很关键", "很现实"]

PARA_MAX_CHARS = 100          # 手机端约 4 行的字数上限
RHYTHM_MIN_SENTENCES = 4      # 连续几句才算节奏雷同（3 句太常见，容易误报）
RHYTHM_TOLERANCE = 3          # 句长差异容忍（字），越小越严格、越少误报

ERR, WARN, INFO = "error", "warn", "info"


def load_banned(path):
    if not path:
        return DEFAULT_BANNED
    p = Path(path)
    if not p.exists():
        print(f"错误：找不到禁用词文件 {path}", file=sys.stderr)
        sys.exit(1)
    words = [ln.strip() for ln in p.read_text(encoding="utf-8").splitlines()
             if ln.strip() and not ln.startswith("#")]
    return words or DEFAULT_BANNED


def strip_markup(text):
    """去掉 Markdown 标记，保留正文。代码块替换为等量换行以保持行号对齐。"""
    def _blank(m):
        return '\n' * m.group(0).count('\n')
    t = re.sub(r'```.*?```', _blank, text, flags=re.S)
    t = re.sub(r'`[^`]*`', '', t)
    t = re.sub(r'!?\[([^\]]*)\]\([^)]*\)', r'\1', t)
    t = re.sub(r'^>\s?', '', t, flags=re.M)
    return t


def paragraphs(text):
    """返回 [(段号, 段文本, 起始行号)]"""
    out = []
    lines = text.splitlines()
    buf, start = [], None
    idx = 0
    for i, ln in enumerate(lines, 1):
        s = ln.strip()
        if not s or s.startswith('#') or s.startswith('---'):
            if buf:
                idx += 1
                out.append((idx, ' '.join(buf), start))
                buf = []
            start = None
            continue
        if start is None:
            start = i
        buf.append(s)
    if buf:
        idx += 1
        out.append((idx, ' '.join(buf), start))
    return out


def split_sentences(para):
    return [s for s in re.split(r'[。！？；!?;]', para) if s.strip()]


def check(text, banned, title_chars):
    body = strip_markup(text)
    issues = []

    def add(level, kind, detail, line=None):
        issues.append({"level": level, "kind": kind, "detail": detail, "line": line})

    # ---- 1. 禁用词（红线，错误） ----
    for w in banned:
        for m in re.finditer(re.escape(w), body):
            line = body[:m.start()].count('\n') + 1
            add(ERR, "禁用词", f"出现「{w}」，在禁用词表内，建议替换或删除", line)

    # ---- 2. 绝对化用词（警告） ----
    for w in ABSOLUTE_WORDS:
        for m in re.finditer(re.escape(w), body):
            add(WARN, "绝对化用词", f"「{w}」能落地才用，否则删（广告法与平台规范都在看）",
                body[:m.start()].count('\n') + 1)

    # ---- 3. 模糊数量词（警告） ----
    for w in VAGUE_NUMBERS:
        for m in re.finditer(re.escape(w), body):
            add(WARN, "模糊数量", f"「{w}」太模糊，标题与正文的数字要具体",
                body[:m.start()].count('\n') + 1)

    # ---- 4. 翻译腔：物理动作隐喻（警告） ----
    for w, better in ACTION_METAPHOR.items():
        for m in re.finditer(re.escape(w), body):
            add(WARN, "翻译腔·动作隐喻", f"「{w}」多为英文直译，中文常说「{better}」",
                body[:m.start()].count('\n') + 1)

    # ---- 5. 翻译腔：形容词+冒号起手式（警告） ----
    for w in COLON_OPENERS:
        if re.search(re.escape(w) + r'[：:]', body):
            add(WARN, "翻译腔·起手式", f"「{w}：」是 The answer is clear 式直译，删掉形容词只留事实")

    # ---- 6. 翻译腔：未翻译英文词（提示） ----
    lowered = body.lower()
    for w in EN_LEFTOVER:
        if re.search(r'\b' + re.escape(w) + r'\b', lowered):
            add(INFO, "未翻译英文词", f"「{w}」有统一中文译法，建议翻译（prompt/embedding/tokenizer 等除外）")

    # ---- 7. 段落过长（提示） ----
    paras = paragraphs(body)
    for idx, p, line in paras:
        n = len(re.sub(r'\s', '', p))
        if n > PARA_MAX_CHARS:
            add(INFO, "段落过长", f"第 {idx} 段 {n} 字，超过手机端 {PARA_MAX_CHARS} 字基线，建议拆段")

    # ---- 8. 段落节奏（提示） ----
    for idx, p, line in paras:
        sents = split_sentences(p)
        if len(sents) < RHYTHM_MIN_SENTENCES:
            continue
        lens = [len(re.sub(r'\s', '', s)) for s in sents]
        run = 1
        worst = 1
        for a, b in zip(lens, lens[1:]):
            if abs(a - b) <= RHYTHM_TOLERANCE:
                run += 1
                worst = max(worst, run)
            else:
                run = 1
        if worst >= RHYTHM_MIN_SENTENCES:
            add(INFO, "段落节奏", f"第 {idx} 段连续 {worst} 句字数接近，像打字机，建议拆长句或合短句")

    # ---- 9. 标题字数（警告） ----
    title = None
    for ln in text.splitlines():
        m = re.match(r'^#{1,2}\s+(.+)$', ln.strip())
        if m:
            title = m.group(1).strip()
            break
    if title:
        vis = len(re.sub(r'\s', '', title))
        lo, hi = title_chars
        if vis < lo or vis > hi:
            add(WARN, "标题字数", f"标题 {vis} 字，超出建议区间 {lo}–{hi} 字（手机端易截断）")
        strong = len(re.findall(r'[！!]', title))
        if strong > 1:
            add(WARN, "标题情绪", f"标题用了 {strong} 个感叹号，建议最多 1 个")
    else:
        add(INFO, "标题缺失", "未找到 Markdown 标题（# / ##），无法检查标题规范")

    return issues, title, paras


def render(issues, title, paras, text, as_json):
    errs = [i for i in issues if i["level"] == ERR]
    warns = [i for i in issues if i["level"] == WARN]
    infos = [i for i in issues if i["level"] == INFO]

    if as_json:
        print(json.dumps({
            "title": title,
            "chars": len(re.sub(r'\s', '', strip_markup(text))),
            "paragraphs": len(paras),
            "counts": {"error": len(errs), "warn": len(warns), "info": len(infos)},
            "issues": issues,
            "verdict": "fail" if errs else ("warn" if warns else "pass"),
        }, ensure_ascii=False, indent=2))
        return

    label = {ERR: "[错误]", WARN: "[警告]", INFO: "[提示]"}
    body_len = len(re.sub(r'\s', '', strip_markup(text)))
    print("质量检查报告")
    print("=" * 46)
    if title:
        print(f"标题：{title}")
    print(f"正文：约 {body_len} 字 / {len(paras)} 段")
    print()

    if not issues:
        print("未发现问题，可以发。")
    for group, items in ((ERR, errs), (WARN, warns), (INFO, infos)):
        if not items:
            continue
        print(f"{label[group]} 共 {len(items)} 条")
        for it in items:
            loc = f"（第 {it['line']} 行）" if it.get('line') else ""
            print(f"  · [{it['kind']}]{loc} {it['detail']}")
        print()

    if errs:
        print(f"结论：{len(errs)} 错误 / {len(warns)} 警告 / {len(infos)} 提示 —— 错误必须改完再发")
    elif warns:
        print(f"结论：{len(warns)} 警告 / {len(infos)} 提示 —— 无硬伤，警告项建议过一遍")
    elif infos:
        print(f"结论：{len(infos)} 提示 —— 可发，提示项按需优化")
    else:
        print("结论：全部通过")


def main():
    p = argparse.ArgumentParser(
        description="发文前质量检查（反翻译腔 + 标题 + 排版 + 红线）",
        formatter_class=argparse.RawDescriptionHelpFormatter,
        epilog="退出码：0=通过 1=有警告 2=有错误")
    p.add_argument("article", help="Markdown 文章路径")
    p.add_argument("--banned-file", help="自定义禁用词表（每行一个，# 开头为注释）")
    p.add_argument("--title-chars", default="13,20", help="标题字数区间，默认 13,20")
    p.add_argument("--json", action="store_true", help="输出机器可读 JSON")
    args = p.parse_args()

    path = Path(args.article)
    if not path.exists():
        print(f"错误：找不到文件 {args.article}", file=sys.stderr)
        sys.exit(2)

    try:
        lo, hi = [int(x) for x in args.title_chars.split(",")]
    except ValueError:
        print("错误：--title-chars 格式应为 13,20", file=sys.stderr)
        sys.exit(2)

    text = path.read_text(encoding="utf-8")
    banned = load_banned(args.banned_file)
    issues, title, paras = check(text, banned, (lo, hi))
    render(issues, title, paras, text, args.json)

    if any(i["level"] == ERR for i in issues):
        sys.exit(2)
    if any(i["level"] == WARN for i in issues):
        sys.exit(1)
    sys.exit(0)


if __name__ == "__main__":
    main()
