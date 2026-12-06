#!/usr/bin/env python3
"""
四维选题打分排序（时效 / 实用 / 争议 / 新奇）

用法：
  python3 score_topic.py --input topics.json
  python3 score_topic.py --input topics.json --weights 0.5,0.2,0.1,0.2
  python3 score_topic.py --input topics.json --top 3 --json
  cat topics.json | python3 score_topic.py

输入格式（JSON 数组，每维 1-5 分，缺项按 3 分计）：
  [
    {"title": "选题标题", "timeliness": 5, "practicality": 4,
     "controversy": 3, "novelty": 4, "note": "可选备注"}
  ]

零依赖，仅用标准库。
"""
import argparse
import json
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


DIMS = [
    ('timeliness', '时效'),
    ('practicality', '实用'),
    ('controversy', '争议'),
    ('novelty', '新奇'),
]
DEFAULT_WEIGHTS = [0.3, 0.3, 0.2, 0.2]
CLOSE_GAP = 0.15


def die(msg):
    print(f"错误：{msg}", file=sys.stderr)
    sys.exit(1)


def load_topics(path):
    try:
        if path:
            with open(path, 'r', encoding='utf-8') as f:
                data = json.load(f)
        else:
            raw = sys.stdin.read().strip()
            if not raw:
                die("没有输入。用 --input 指定 JSON 文件，或从 stdin 传入。")
            data = json.loads(raw)
    except FileNotFoundError:
        die(f"找不到文件：{path}")
    except json.JSONDecodeError as e:
        die(f"JSON 解析失败：{e}")

    if isinstance(data, dict):
        data = data.get('topics', data.get('items', []))
    if not isinstance(data, list) or not data:
        die("输入应为非空的 JSON 数组（或含 topics/items 字段的对象）。")
    return data


def parse_weights(arg):
    if not arg:
        return DEFAULT_WEIGHTS[:]
    try:
        w = [float(x) for x in arg.split(',')]
    except ValueError:
        die("--weights 格式应为逗号分隔的 4 个数，例如 0.3,0.3,0.2,0.2")
    if len(w) != 4:
        die("--weights 需要 4 个数，顺序为 时效,实用,争议,新奇")
    if any(x < 0 for x in w):
        die("--weights 不能有负数")
    total = sum(w)
    if total <= 0:
        die("--weights 之和必须大于 0")
    return [x / total for x in w]


def clamp(v):
    try:
        v = float(v)
    except (TypeError, ValueError):
        return 3.0
    return max(1.0, min(5.0, v))


def score(topics, weights):
    rows = []
    for i, t in enumerate(topics, 1):
        if not isinstance(t, dict):
            die(f"第 {i} 条不是对象（应为 {{\"title\": ...}}）")
        vals = [clamp(t.get(k, 3)) for k, _ in DIMS]
        rows.append({
            'title': str(t.get('title') or f'(未命名 #{i})'),
            'vals': vals,
            'score': round(sum(v * w for v, w in zip(vals, weights)), 4),
            'note': str(t.get('note') or ''),
        })
    rows.sort(key=lambda r: r['score'], reverse=True)
    return rows


def disp_width(s):
    return sum(2 if ord(c) > 127 else 1 for c in s)


def pad(s, width):
    return s + ' ' * max(0, width - disp_width(s))


def render(rows, weights, top, as_json):
    if as_json:
        print(json.dumps({
            'weights': dict(zip([k for k, _ in DIMS], [round(w, 4) for w in weights])),
            'ranking': [
                {'rank': i, 'title': r['title'],
                 'scores': dict(zip([k for k, _ in DIMS], [int(v) for v in r['vals']])),
                 'weighted': r['score'], 'note': r['note']}
                for i, r in enumerate(rows, 1)
            ],
            'recommended': rows[0]['title'] if rows else None,
        }, ensure_ascii=False, indent=2))
        return

    shown = rows[:top] if top else rows
    title_w = max([disp_width(r['title']) for r in shown] + [8])

    header = pad('排名', 6) + pad('选题', title_w + 2) + ''.join(pad(n, 6) for _, n in DIMS) + '加权'
    print(header)
    print('-' * disp_width(header))
    for i, r in enumerate(shown, 1):
        line = pad(str(i), 6) + pad(r['title'], title_w + 2)
        line += ''.join(pad(f'{v:.0f}', 6) for v in r['vals'])
        line += f"{r['score']:.2f}"
        print(line)
        if r['note']:
            print(f"       └ {r['note']}")

    print()
    print('权重：' + '  '.join(f'{n}={w:.2f}' for (_, n), w in zip(DIMS, weights)))

    if not rows:
        return
    best = rows[0]
    print(f"建议首选：{best['title']}（{best['score']:.2f}）")
    if len(rows) > 1:
        gap = best['score'] - rows[1]['score']
        if gap < CLOSE_GAP:
            print(f"提示：与第二名（{rows[1]['title']}）仅差 {gap:.2f}，"
                  f"两者接近，建议按素材是否顺手指哪个。")
    if top and top < len(rows):
        print(f"（共 {len(rows)} 条，仅显示前 {top} 条）")


def main():
    p = argparse.ArgumentParser(
        description='四维选题打分排序（时效/实用/争议/新奇）',
        formatter_class=argparse.RawDescriptionHelpFormatter,
        epilog='示例：python3 score_topic.py --input topics.json --top 3')
    p.add_argument('--input', '-i', help='topics.json 路径；不填则从 stdin 读')
    p.add_argument('--weights', '-w', help='四个权重，逗号分隔，如 0.3,0.3,0.2,0.2')
    p.add_argument('--top', '-t', type=int, default=0, help='只显示前 N 条（0=全部）')
    p.add_argument('--json', action='store_true', help='输出机器可读 JSON')
    args = p.parse_args()

    topics = load_topics(args.input)
    weights = parse_weights(args.weights)
    rows = score(topics, weights)
    render(rows, weights, args.top, args.json)


if __name__ == '__main__':
    main()
