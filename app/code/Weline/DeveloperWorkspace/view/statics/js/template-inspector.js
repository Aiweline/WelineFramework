/**
 * 模板来源查看器：读取页面里的 <!--w-tpl:…--> 注释对，悬停时标出当前位置来自哪个模板。
 *
 * 仅在模板来源标记开启的页面输出；weline 面板「开发者」标签通过 window.WelineTemplateInspector 复用。
 */
(function (window, document) {
    'use strict';

    if (window.WelineTemplateInspector) {
        return;
    }

    var labels = document.currentScript.dataset;
    var OPEN = /^w-tpl:([0-9a-f]{8})\|(.*)$/;
    var CLOSE = /^\/w-tpl:([0-9a-f]{8})$/;
    var RESCAN_MS = 2000;

    var roots = [];
    var scannedAt = 0;
    var box = null;
    var label = null;
    var pinnedUntil = 0;
    var pointer = null;
    var frame = 0;

    function describe(encodedPath) {
        var path = decodeURIComponent(encodedPath);
        var owner = path.match(/(?:^|\/)app\/(code|design)\/([^/]+)\/([^/]+)\//)
            || path.match(/^(vendor)\/([^/]+)\/([^/]+)\//);
        var module = '';
        if (owner) {
            module = owner[1] === 'code' ? owner[2] + '_' + owner[3] : owner[1] + ' ' + owner[2] + '/' + owner[3];
        }

        var kind = 'template';
        [['hook', '/hooks/'], ['layout', '/layouts/'], ['partial', '/partials/'], ['widget', '/widgets/']]
            .some(function (rule) {
                if (path.indexOf(rule[1]) === -1) {
                    return false;
                }
                kind = rule[0];
                return true;
            });

        // view/hooks/Weline_Theme/frontend/x.phtml 对应钩子名 Weline_Theme::frontend::x。
        var hook = kind === 'hook' ? path.split('/hooks/').pop().replace(/\.phtml$/, '').split('/').join('::') : '';

        return {
            path: path,
            module: module,
            kind: kind,
            kindLabel: labels['label' + kind.charAt(0).toUpperCase() + kind.slice(1)],
            hook: hook
        };
    }

    function scan() {
        var walker = document.createTreeWalker(document.documentElement, NodeFilter.SHOW_COMMENT);
        var stack = [];
        var match;
        var node;
        roots = [];
        while ((node = walker.nextNode())) {
            if ((match = OPEN.exec(node.data))) {
                var entry = describe(match[2]);
                entry.id = match[1];
                entry.start = node;
                entry.end = null;
                entry.children = [];
                entry.parent = stack[stack.length - 1] || null;
                (entry.parent ? entry.parent.children : roots).push(entry);
                stack.push(entry);
            } else if ((match = CLOSE.exec(node.data))) {
                // 片段可能被脚本移动或拆分，按 id 找回对应的开始标记。
                for (var i = stack.length - 1; i >= 0; i--) {
                    if (stack[i].id === match[1]) {
                        stack[i].end = node;
                        stack.length = i;
                        break;
                    }
                }
            }
        }
        scannedAt = Date.now();

        return roots;
    }

    function contains(entry, element) {
        return !!entry.end
            && (entry.start.compareDocumentPosition(element) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0
            && (entry.end.compareDocumentPosition(element) & Node.DOCUMENT_POSITION_PRECEDING) !== 0;
    }

    function find(element) {
        var found = null;
        var level = roots;
        var next;
        while ((next = level.find(function (entry) { return contains(entry, element); }))) {
            found = next;
            level = next.children;
        }

        return found;
    }

    function chain(entry) {
        var list = [];
        for (var current = entry; current; current = current.parent) {
            list.unshift(current);
        }

        return list;
    }

    function rectOf(entry) {
        if (!entry.end || !entry.start.isConnected || !entry.end.isConnected) {
            return null;
        }
        var range = document.createRange();
        range.setStartAfter(entry.start);
        range.setEndBefore(entry.end);
        var rect = range.getBoundingClientRect();

        return rect.width > 0 && rect.height > 0 ? rect : null;
    }

    function ensureOverlay() {
        if (box) {
            return;
        }
        // 位于页面浮层之上、weline 面板（1200）之下。
        box = document.createElement('div');
        box.style.cssText = 'position:fixed;z-index:1190;pointer-events:none;box-sizing:border-box;border:2px solid #2563eb;background:rgba(37,99,235,.08);display:none';
        label = document.createElement('div');
        label.style.cssText = 'position:fixed;z-index:1191;pointer-events:none;max-width:min(720px,calc(100vw - 16px));padding:6px 8px;border-radius:4px;background:#162033;color:#fff;font:12px/1.5 ui-monospace,Menlo,Consolas,monospace;overflow-wrap:anywhere;display:none';
        box.setAttribute('data-weline-template-overlay', 'box');
        label.setAttribute('data-weline-template-overlay', 'label');
        document.body.append(box, label);
    }

    function hide() {
        if (box) {
            box.style.display = 'none';
            label.style.display = 'none';
        }
    }

    function show(entry, note) {
        var rect = rectOf(entry);
        if (!rect) {
            hide();
            return false;
        }
        ensureOverlay();
        box.style.display = 'block';
        box.style.left = rect.left + 'px';
        box.style.top = rect.top + 'px';
        box.style.width = rect.width + 'px';
        box.style.height = rect.height + 'px';

        label.replaceChildren();
        [
            entry.kindLabel + ' · ' + (entry.module || '-'),
            entry.path,
            entry.hook,
            entry.parent ? '↑ ' + entry.parent.path : '',
            note || labels.labelHint
        ].forEach(function (text) {
            if (text) {
                var line = document.createElement('div');
                line.textContent = text;
                label.append(line);
            }
        });
        label.style.display = 'block';
        var top = rect.top - label.offsetHeight - 4;
        if (top < 4) {
            top = Math.max(4, Math.min(rect.top + 4, window.innerHeight - label.offsetHeight - 4));
        }
        label.style.top = top + 'px';
        label.style.left = Math.max(4, Math.min(rect.left, window.innerWidth - label.offsetWidth - 4)) + 'px';

        return true;
    }

    function locate(entry) {
        var rect = rectOf(entry);
        if (!rect) {
            return false;
        }
        window.scrollBy({ top: rect.top - Math.max(80, (window.innerHeight - rect.height) / 2), behavior: 'instant' });
        pinnedUntil = Date.now() + 4000;
        show(entry);

        return true;
    }

    function copy(text) {
        return navigator.clipboard.writeText(text);
    }

    function entryAt(target) {
        if (!(target instanceof Element)
            || target.closest('#dev-tool-panel, [data-weline-template-overlay]')) {
            return null;
        }
        if (Date.now() - scannedAt > RESCAN_MS) {
            scan();
        }

        return find(target);
    }

    document.addEventListener('mousemove', function (event) {
        pointer = event.target;
        if (frame) {
            return;
        }
        frame = window.requestAnimationFrame(function () {
            frame = 0;
            if (Date.now() < pinnedUntil) {
                return;
            }
            var entry = entryAt(pointer);
            if (entry) {
                show(entry);
            } else {
                hide();
            }
        });
    }, { passive: true });

    window.addEventListener('scroll', function () {
        if (Date.now() >= pinnedUntil) {
            hide();
        }
    }, { passive: true, capture: true });

    document.addEventListener('click', function (event) {
        if (!event.altKey) {
            return;
        }
        var entry = entryAt(event.target);
        if (!entry) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        copy(chain(entry).map(function (item) { return item.path; }).join('\n')).then(function () {
            show(entry, labels.labelCopied);
        }, function () {
            show(entry, labels.labelCopyFailed);
        });
    }, true);

    scan();

    window.WelineTemplateInspector = {
        scan: scan,
        find: find,
        chain: chain,
        isVisible: function (entry) { return rectOf(entry) !== null; },
        locate: locate,
        copy: copy
    };
})(window, document);
