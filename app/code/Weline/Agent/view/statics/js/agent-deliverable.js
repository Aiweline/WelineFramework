/* ============================================================
 * agent-deliverable.js — 交付物格式识别 + 预览 + 会话标记（共享）
 * 三端共用：team 产出 tab / flow 产物抽屉 / chat 会话产物抽屉。
 *
 * AgentDeliverableUI.kindOf(d)      → 预览类型 image|audio|video|pdf|html|
 *                                     markdown|json|code|text|file|link|empty
 * AgentDeliverableUI.previewEl(d)   → 预览 DOM（img/audio/video/iframe/pre…）
 * AgentDeliverableUI.sessionChip(d) → 会话标记 <a>（无会话返回 null）
 * AgentDeliverableUI.renderMd(box,t)→ 内置安全 markdown 渲染（可被 opts.mdFn 覆盖）
 * ============================================================ */
(function () {
    'use strict';

    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined && text !== null) e.textContent = text;
        return e;
    }
    function esc(s) { return String(s == null ? '' : s); }

    var EXT_KIND = {
        png: 'image', jpg: 'image', jpeg: 'image', gif: 'image', webp: 'image',
        svg: 'image', bmp: 'image', avif: 'image', ico: 'image',
        mp3: 'audio', wav: 'audio', ogg: 'audio', oga: 'audio', m4a: 'audio',
        aac: 'audio', flac: 'audio', opus: 'audio',
        mp4: 'video', m4v: 'video', webm: 'video', mov: 'video', mkv: 'video', avi: 'video',
        pdf: 'pdf',
        html: 'html', htm: 'html',
    };
    var CODE_EXT = {
        js: 1, mjs: 1, ts: 1, tsx: 1, jsx: 1, vue: 1, py: 1, php: 1, java: 1,
        go: 1, rs: 1, c: 1, h: 1, cpp: 1, cc: 1, sh: 1, bash: 1, zsh: 1,
        sql: 1, rb: 1, swift: 1, kt: 1, lua: 1, toml: 1, ini: 1, conf: 1,
        yaml: 1, yml: 1, css: 1, scss: 1, less: 1, xml: 1, graphql: 1,
    };
    var TEXT_EXT = { txt: 1, log: 1, md: 1, markdown: 1, json: 1, csv: 1 };

    function extOf(s) {
        var m = /\.([a-zA-Z0-9]{1,8})(?:[?#].*)?$/.exec(String(s || '').trim());
        return m ? m[1].toLowerCase() : '';
    }

    /** 预览类型判定：file(实体文件) > content(正文) > url(外链) */
    function kindOf(d) {
        d = d || {};
        var fileUrl = String(d.file_url || '');
        var path = String(d.path || '');
        var url = String(d.url || '');
        var name = String(d.name || '');
        var content = String(d.content || '');
        var hasFile = !!fileUrl || !!path;

        // 1) 有实体文件（file_url 或 path）→ 按扩展名判定
        //    file_url 形如 /deliverable/file?id=N 无扩展名——须回退 path/name 判定
        if (hasFile) {
            var ext = extOf(fileUrl) || extOf(path) || extOf(name);
            if (EXT_KIND[ext]) return EXT_KIND[ext];
            if (ext === 'json') return 'json';
            if (CODE_EXT[ext]) return 'code';
            if (ext === 'md' || ext === 'markdown') return 'markdown';
            if (TEXT_EXT[ext]) return ext === 'json' ? 'json' : 'text';
            // 未知二进制扩展名 → 通用文件卡
            return 'file';
        }
        // 2) 无文件有正文 → 内容嗅探
        if (content.trim() !== '') {
            var head = content.slice(0, 400).toLowerCase();
            if (/<(!doctype|html)[\s>]/.test(head) || /^\s*<html/.test(head)) return 'html';
            if (/^\s*[[{]/.test(content) && looksJson(content)) return 'json';
            var nameExt = extOf(name) || extOf(path);
            if (CODE_EXT[nameExt]) return 'code';
            return 'markdown';
        }
        // 3) 只有外链
        if (url !== '') {
            var uext = extOf(url);
            if (EXT_KIND[uext]) return EXT_KIND[uext]; // 外链直链媒体可预览
            return 'link';
        }
        return 'empty';
    }

    function looksJson(s) {
        try { JSON.parse(s); return true; } catch (e) { return false; }
    }

    /* ---------- 内置安全 markdown（不内联 HTML/脚本，纯 DOM 构建） ---------- */
    function mdInline(text, host) {
        // **bold** *em* `code` [text](url)
        var re = /(\*\*[^*]+\*\*|\*[^*\n]+\*|`[^`]+`|\[[^\]]+\]\([^)\s]+\))/g;
        var last = 0, m;
        while ((m = re.exec(text)) !== null) {
            if (m.index > last) host.appendChild(document.createTextNode(text.slice(last, m.index)));
            var t = m[0];
            if (t[0] === '`') {
                host.appendChild(el('code', 'dlv-code', t.slice(1, -1)));
            } else if (t.slice(0, 2) === '**') {
                host.appendChild(el('strong', null, t.slice(2, -2)));
            } else if (t[0] === '*') {
                host.appendChild(el('em', null, t.slice(1, -1)));
            } else {
                var lm = /^\[([^\]]+)\]\(([^)\s]+)\)$/.exec(t);
                if (lm) {
                    var a = el('a', null, lm[1]);
                    var href = lm[2];
                    if (/^https?:\/\//i.test(href) || href.charAt(0) === '/') {
                        a.href = href; a.target = '_blank'; a.rel = 'noopener';
                    }
                    host.appendChild(a);
                } else {
                    host.appendChild(document.createTextNode(t));
                }
            }
            last = m.index + t.length;
        }
        if (last < text.length) host.appendChild(document.createTextNode(text.slice(last)));
    }

    function renderMd(container, text) {
        container.innerHTML = '';
        container.classList.add('dlv-md');
        var lines = String(text || '').replace(/\r\n?/g, '\n').split('\n');
        var i = 0;
        while (i < lines.length) {
            var line = lines[i];
            // 代码块 ```
            if (/^```/.test(line.trim())) {
                var lang = line.trim().slice(3).trim();
                var buf = [], j = i + 1;
                while (j < lines.length && !/^```\s*$/.test(lines[j].trim())) { buf.push(lines[j]); j++; }
                var pre = el('pre', 'dlv-pre');
                if (lang) pre.appendChild(el('div', 'dlv-pre-lang', lang));
                pre.appendChild(document.createTextNode(buf.join('\n')));
                container.appendChild(pre);
                i = j + 1;
                continue;
            }
            // 标题
            var hm = /^(#{1,4})\s+(.*)$/.exec(line);
            if (hm) {
                var h = el('div', 'dlv-h', '');
                mdInline(hm[2], h);
                container.appendChild(h);
                i++; continue;
            }
            // 无序/有序列表（连续行聚合）
            if (/^\s*[-*+]\s+/.test(line) || /^\s*\d+[.)]\s+/.test(line)) {
                var ordered = /^\s*\d/.test(line);
                var list = el(ordered ? 'ol' : 'ul', 'dlv-list');
                while (i < lines.length && (/^\s*[-*+]\s+/.test(lines[i]) || /^\s*\d+[.)]\s+/.test(lines[i]))) {
                    var li = el('li');
                    mdInline(lines[i].replace(/^\s*(?:[-*+]|\d+[.)])\s+/, ''), li);
                    list.appendChild(li);
                    i++;
                }
                container.appendChild(list);
                continue;
            }
            // 引用
            if (/^>\s?/.test(line)) {
                var q = el('blockquote', 'dlv-quote');
                while (i < lines.length && /^>\s?/.test(lines[i])) {
                    if (q.childNodes.length) q.appendChild(document.createElement('br'));
                    mdInline(lines[i].replace(/^>\s?/, ''), q);
                    i++;
                }
                container.appendChild(q);
                continue;
            }
            // 空行跳过；普通段落聚合到空行
            if (line.trim() === '') { i++; continue; }
            var p = el('p', 'dlv-p');
            var buf2 = [];
            while (i < lines.length && lines[i].trim() !== ''
                && !/^(#{1,4}\s|```|>|\s*[-*+]\s|\s*\d+[.)]\s)/.test(lines[i])) {
                buf2.push(lines[i]); i++;
            }
            mdInline(buf2.join('\n'), p);
            container.appendChild(p);
        }
    }

    /* ---------- 预览 DOM ---------- */
    function fileSrc(d) {
        return String(d.file_url || d.url || '');
    }

    /* 文本类扩展名：path 型产物正文可能未落 content，需要前端经 file 接口取文件内容渲染 */
    function isTextualPath(d) {
        d = d || {};
        var ext = extOf(d.path) || extOf(d.name);
        if (ext === 'md' || ext === 'markdown' || ext === 'json'
            || CODE_EXT[ext] || TEXT_EXT[ext] || ext === 'html' || ext === 'htm') {
            return true;
        }
        return false;
    }

    function previewEl(d, opts) {
        opts = opts || {};
        var kind = kindOf(d);
        var wrap = el('div', 'dlv-prev dlv-prev-' + kind);
        var content = String(d.content || '');
        var textPlaceholder = function () {
            var ph = el('div', 'dlv-prev-loading', '正在读取文件内容…');
            ph.setAttribute('data-dlv-text-placeholder', '1');
            wrap.appendChild(ph);
        };

        switch (kind) {
            case 'image': {
                var imgSrc = fileSrc(d);
                if (!imgSrc) { wrap.appendChild(el('div', 'dlv-prev-empty', '无可预览地址')); break; }
                var img = el('img', 'dlv-img');
                img.src = imgSrc; img.alt = d.name || 'image'; img.loading = 'lazy';
                img.addEventListener('click', function () { window.open(imgSrc, '_blank'); });
                wrap.appendChild(img);
                break;
            }
            case 'audio': {
                var auSrc = fileSrc(d);
                if (!auSrc) { wrap.appendChild(el('div', 'dlv-prev-empty', '关联文件不可访问——请下载查看')); break; }
                var au = el('audio', 'dlv-media');
                au.controls = true; au.preload = 'none'; au.src = auSrc;
                wrap.appendChild(au);
                break;
            }
            case 'video': {
                var vdSrc = fileSrc(d);
                if (!vdSrc) { wrap.appendChild(el('div', 'dlv-prev-empty', '关联文件不可访问——请下载查看')); break; }
                var vd = el('video', 'dlv-media dlv-video');
                vd.controls = true; vd.preload = 'metadata'; vd.src = vdSrc;
                wrap.appendChild(vd);
                break;
            }
            case 'pdf': {
                var pfSrc = fileSrc(d);
                if (!pfSrc) { wrap.appendChild(el('div', 'dlv-prev-empty', '关联文件不可访问——请下载查看')); break; }
                var pf = el('iframe', 'dlv-frame');
                pf.src = pfSrc; pf.setAttribute('sandbox', 'allow-same-origin');
                wrap.appendChild(pf);
                break;
            }
            case 'html': {
                var hf = el('iframe', 'dlv-frame');
                hf.setAttribute('sandbox', ''); // 完全沙箱：禁脚本/同源
                if (d.file_url || (d.path && !content.trim())) {
                    hf.src = fileSrc(d) || (d.path ? '' : '');
                } else {
                    hf.srcdoc = content.slice(0, 200000);
                }
                wrap.appendChild(hf);
                break;
            }
            case 'json': {
                if (content.trim() === '' && isTextualPath(d)) { textPlaceholder(); break; }
                var pre = el('pre', 'dlv-pre');
                try {
                    pre.textContent = JSON.stringify(JSON.parse(content), null, 2);
                } catch (e) {
                    pre.textContent = content;
                }
                wrap.appendChild(pre);
                break;
            }
            case 'code':
            case 'text': {
                if (content.trim() === '' && isTextualPath(d)) { textPlaceholder(); break; }
                var cp = el('pre', 'dlv-pre');
                cp.textContent = content || '(文件内容需下载查看)';
                wrap.appendChild(cp);
                break;
            }
            case 'markdown': {
                if (content.trim() === '' && isTextualPath(d)) { textPlaceholder(); break; }
                var md = el('div', 'dlv-mdbox');
                if (opts.mdFn) opts.mdFn(md, content); else renderMd(md, content);
                wrap.appendChild(md);
                break;
            }
            case 'file': {
                var card = el('div', 'dlv-filecard');
                card.appendChild(el('div', 'dlv-filecard-name', d.name || d.path || '文件'));
                if (d.path) card.appendChild(el('div', 'dlv-filecard-path', d.path));
                var dl = el('a', 'dlv-btn', '⬇ 下载文件');
                dl.href = '/agent/api/v1/deliverable/download?id=' + encodeURIComponent(d.deliverable_id);
                card.appendChild(dl);
                wrap.appendChild(card);
                break;
            }
            case 'link': {
                var lc = el('div', 'dlv-linkcard');
                var la = el('a', 'dlv-btn', '打开链接 ↗');
                la.href = d.url; la.target = '_blank'; la.rel = 'noopener';
                lc.appendChild(la);
                lc.appendChild(el('div', 'dlv-linkcard-url', d.url));
                wrap.appendChild(lc);
                break;
            }
            default: {
                wrap.appendChild(el('div', 'dlv-prev-empty', content ? '（无可预览内容）' : '（空产物）'));
            }
        }
        return wrap;
    }

    /* ---------- 会话标记 ---------- */
    function sessionChip(d) {
        var sid = parseInt(d.session_id, 10) || 0;
        if (sid <= 0) return null;
        var a = el('a', 'dlv-session', '💬 ' + (d.session_title || ('会话 #' + sid)));
        a.href = '/agent/frontend/chat?session=' + sid;
        a.title = '打开来源会话：' + (d.session_title || ('#' + sid));
        a.addEventListener('click', function (e) { e.stopPropagation(); });
        return a;
    }

    /* ---------- 标签（按严重程度着色） ---------- */
    var TAG_SEVERITIES = { critical: 1, high: 1, medium: 1, low: 1, info: 1 };
    var TAG_SEVERITY_LABELS = { critical: '严重', high: '高', medium: '中', low: '低', info: '提示' };

    function tagsOf(d) {
        var raw = (d && d.tags != null) ? d.tags : (d && d.tags_raw) ? d.tags_raw : [];
        if (typeof raw === 'string') {
            var text = raw.trim();
            if (!text) return [];
            try {
                raw = JSON.parse(text);
            } catch (e) {
                raw = text.split(/[,，、;；\n]+/);
            }
        }
        if (!Array.isArray(raw)) raw = raw && typeof raw === 'object' ? [raw] : [];
        var out = [], seen = {};
        raw.forEach(function (item) {
            var label = '', severity = 'info', values = [];
            if (typeof item === 'string') {
                label = item.trim();
            } else if (item && typeof item === 'object') {
                label = String(item.label || item.name || item.tag || '').trim();
                severity = String(item.severity || item.level || 'info').toLowerCase();
                values = tagValuesOf(item);
            }
            if (!label) return;
            if (!TAG_SEVERITIES[severity]) severity = 'info';
            var key = label.toLowerCase();
            if (seen[key]) {
                // 同标签合并 values（后到的链接追加，去重）
                var prev = out.filter(function (t) { return t.label.toLowerCase() === key; })[0];
                if (prev) {
                    values.forEach(function (v) {
                        if (!prev.values.some(function (x) { return x.value === v.value; })) prev.values.push(v);
                    });
                }
                return;
            }
            seen[key] = 1;
            if (out.length < 12) out.push({ label: label.slice(0, 32), severity: severity, values: values });
        });
        return out;
    }

    /** 标签数组值：values/links 字段，字符串或 {value,kind} 皆可；URL 白名单 http(s)/ftp */
    function tagValuesOf(item) {
        var raw = item.values || item.links || [];
        if (!Array.isArray(raw)) raw = typeof raw === 'string' && raw.trim() ? [raw] : [];
        var out = [], seen = {};
        raw.forEach(function (v) {
            var value = '', kind = 'text';
            if (typeof v === 'string' || typeof v === 'number') {
                value = String(v).trim();
            } else if (v && typeof v === 'object') {
                value = String(v.value || v.url || v.href || '').trim();
                kind = String(v.kind || 'url').toLowerCase();
            }
            if (!value) return;
            if (/^https?:\/\//i.test(value) || /^ftp:\/\//i.test(value)) kind = 'url';
            else if (kind === 'url') return; // 声明 url 却无白名单协议：丢弃
            if (value.length > 512) return;
            var key = value.toLowerCase();
            if (seen[key]) return;
            seen[key] = 1;
            if (out.length < 8) out.push({ value: value, kind: kind === 'url' ? 'url' : 'text' });
        });
        return out;
    }

    function tagSeverityClass(tag) {
        var label = String(tag.label || '');
        if (/已发布|已核验|已完成|已通过/.test(label)) return 'dlv-tag-published';
        if (/失败|阻塞|错误/.test(label) && tag.severity === 'info') return 'dlv-tag-critical';
        return 'dlv-tag-' + (TAG_SEVERITIES[tag.severity] ? tag.severity : 'info');
    }

    /* ---------- 平台发布标签（R272）：「平台名·状态」canonical ---------- */
    var PLATFORM_TAG_SEP = '·';
    var PLATFORM_TAG_STATES = { '发布中': 1, '已发布': 1, '审核中': 1, '发布失败': 1 };

    /** 解析平台标签，命中返回 {platform, state}，否则 null */
    function parsePlatformTag(label) {
        label = String(label || '').trim();
        var pos = label.lastIndexOf(PLATFORM_TAG_SEP);
        if (pos <= 0) return null;
        var platform = label.slice(0, pos);
        var state = label.slice(pos + 1);
        if (!platform || !PLATFORM_TAG_STATES[state]) return null;
        return { platform: platform, state: state };
    }

    /** 标签 chip 数组（调用方 appendChild 即可）。values 中的 URL 渲染为可点击链接。
        R272：平台标签（平台·状态）渲染为可点击 chip——opts.onPlatformTag(tag, platform)
        回调存在时点击触发定向加发；无回调的平台标签也加悬停提示。 */
    function tagChips(d, opts) {
        opts = opts || {};
        var tags = tagsOf(d);
        var out = [];
        tags.forEach(function (tag) {
            var chip = el('span', 'dlv-tag ' + tagSeverityClass(tag), tag.label);
            chip.title = '标签：' + tag.label + ' · 严重程度：'
                + (TAG_SEVERITY_LABELS[tag.severity] || tag.severity);
            var pt = parsePlatformTag(tag.label);
            if (pt) {
                chip.classList.add('dlv-tag-platform');
                if (pt.state === '发布中') chip.classList.add('dlv-tag-pulsing');
                if (typeof opts.onPlatformTag === 'function') {
                    chip.setAttribute('role', 'button');
                    chip.tabIndex = 0;
                    chip.title = '点击继续发布到「' + pt.platform + '」（重新派单定向发布）';
                    chip.addEventListener('click', function (e) {
                        e.stopPropagation();
                        opts.onPlatformTag(tag, pt.platform);
                    });
                    chip.addEventListener('keydown', function (e) {
                        if (e.key === 'Enter' || e.key === ' ') {
                            e.stopPropagation();
                            e.preventDefault();
                            opts.onPlatformTag(tag, pt.platform);
                        }
                    });
                } else {
                    chip.title = '平台发布标签：' + pt.platform + ' · ' + pt.state;
                }
            }
            out.push(chip);
            (tag.values || []).forEach(function (v, i) {
                if (v.kind !== 'url') return;
                var host = '';
                try { host = new URL(v.value).hostname.replace(/^www\./, ''); } catch (e) { host = v.value.slice(0, 18); }
                var a = el('a', 'dlv-tag-link', (host || ('链接' + (i + 1))));
                a.href = v.value;
                a.target = '_blank';
                a.rel = 'noopener noreferrer';
                a.title = v.value;
                a.addEventListener('click', function (e) { e.stopPropagation(); });
                out.push(a);
            });
        });
        return out;
    }

    /** 标签容器（无标签返回 null）；opts 透传 tagChips（onPlatformTag 等） */
    function tagWrap(d, opts) {
        var chips = tagChips(d, opts);
        if (!chips.length) return null;
        var wrap = el('span', 'dlv-tags');
        chips.forEach(function (c) { wrap.appendChild(c); });
        return wrap;
    }

    /* ---------- 一次性注入样式（幂等） ---------- */
    function ensureCss() {
        if (document.getElementById('dlv-ui-css')) return;
        var s = document.createElement('style');
        s.id = 'dlv-ui-css';
        s.textContent = [
            '.dlv-prev{margin-top:8px;border:1px solid var(--tm-line,#e5e7eb,#333);border-radius:8px;overflow:hidden;background:var(--tm-bg,#fff,#1a1a1a)}',
            '.dlv-prev-empty{padding:14px;color:var(--tm-text-3,#999);font-size:12.5px;text-align:center}',
            '.dlv-prev-loading{padding:14px;color:var(--tm-text-3,#999);font-size:12.5px;text-align:center;opacity:.85}',
            '.dlv-img{display:block;max-width:100%;max-height:340px;margin:0 auto;cursor:zoom-in}',
            '.dlv-media{display:block;width:100%;max-width:560px;margin:0 auto}',
            '.dlv-video{max-height:380px;background:#000}',
            '.dlv-frame{display:block;width:100%;height:480px;border:0;background:#fff}',
            '.dlv-pre{margin:0;padding:12px 14px;font-size:12.5px;line-height:1.6;overflow:auto;max-height:460px;white-space:pre-wrap;word-break:break-word;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;background:var(--tm-bg,#f6f7f9,#161616);color:var(--tm-text,#222,#ddd)}',
            '.dlv-pre-lang{font-size:11px;color:var(--tm-text-3,#999);margin-bottom:4px;font-family:inherit}',
            '.dlv-mdbox{padding:12px 16px;font-size:13px;line-height:1.7;max-height:480px;overflow:auto}',
            '.dlv-md .dlv-h{font-weight:700;margin:10px 0 4px;font-size:14.5px}',
            '.dlv-md .dlv-p{margin:4px 0}',
            '.dlv-md .dlv-list{margin:4px 0;padding-left:20px}',
            '.dlv-md .dlv-quote{margin:6px 0;padding:4px 12px;border-left:3px solid var(--tm-line,#ccc);color:var(--tm-text-2,#555)}',
            '.dlv-md .dlv-code{background:rgba(0,0,0,.06);border-radius:4px;padding:1px 5px;font-size:12px}',
            '.dlv-filecard,.dlv-linkcard{padding:14px;text-align:center}',
            '.dlv-filecard-name{font-weight:600;margin-bottom:4px}',
            '.dlv-filecard-path,.dlv-linkcard-url{font-size:12px;color:var(--tm-text-3,#999);word-break:break-all;margin:4px 0 10px}',
            '.dlv-btn{display:inline-block;padding:6px 14px;border-radius:6px;background:var(--tm-accent,#4f7cff);color:#fff;text-decoration:none;font-size:12.5px}',
            '.dlv-session{display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:10px;background:rgba(79,124,255,.1);color:var(--tm-accent,#4f7cff);font-size:11.5px;text-decoration:none;white-space:nowrap}',
            '.dlv-session:hover{text-decoration:underline}',
            // 产物标签：颜色只由 severity 决定；已发布/已核验等完成态固定绿色
            '.dlv-tags{display:inline-flex;flex-wrap:wrap;gap:4px;vertical-align:middle}',
            '.dlv-tag{display:inline-flex;align-items:center;gap:4px;padding:1px 7px;margin-right:4px;border-radius:9px;border:1px solid transparent;font-size:11px;line-height:17px;white-space:nowrap;font-weight:500}',
            '.dlv-tags .dlv-tag{margin-right:0}',
            // 标签链接值：与 chip 同排，带下划线提示可点击
            '.dlv-tag-link{display:inline-flex;align-items:center;gap:3px;padding:1px 8px;margin-right:0;border-radius:9px;border:1px solid rgba(79,124,255,.3);background:rgba(79,124,255,.08);color:var(--tm-accent,#4f7cff);font-size:11px;line-height:17px;white-space:nowrap;text-decoration:none;cursor:pointer}',
            '.dlv-tag-link::before{content:"↗";font-size:10px;opacity:.75}',
            '.dlv-tag-link:hover{text-decoration:underline;background:rgba(79,124,255,.15)}',
            '.dlv-tag::before{content:"";width:5px;height:5px;border-radius:50%;background:currentColor;display:inline-block}',
            '.dlv-tag-critical{background:rgba(217,48,37,.12);color:#d93025;border-color:rgba(217,48,37,.28)}',
            '.dlv-tag-high{background:rgba(232,113,10,.12);color:#c45f00;border-color:rgba(232,113,10,.28)}',
            '.dlv-tag-medium{background:rgba(176,96,0,.12);color:#8f5a00;border-color:rgba(176,96,0,.26)}',
            '.dlv-tag-low{background:rgba(26,115,232,.1);color:#1a73e8;border-color:rgba(26,115,232,.25)}',
            '.dlv-tag-info{background:rgba(95,99,104,.1);color:#5f6368;border-color:rgba(95,99,104,.22)}',
            '.dlv-tag-published{background:rgba(24,128,56,.12);color:#188038;border-color:rgba(24,128,56,.28)}',
            // R272 平台标签：可点击 + 发布中呼吸脉冲
            '.dlv-tag-platform{cursor:pointer;user-select:none}',
            '.dlv-tag-platform:hover{filter:brightness(1.12);box-shadow:0 0 0 1px currentColor inset}',
            '.dlv-tag-platform:focus-visible{outline:2px solid var(--tm-accent,#4f7cff);outline-offset:1px}',
            '@keyframes dlvTagPulse{0%,100%{opacity:1}50%{opacity:.45}}',
            '.dlv-tag-pulsing{animation:dlvTagPulse 1.6s ease-in-out infinite}',
            '@media (prefers-color-scheme:dark){.dlv-tag-critical{color:#ff7b6f}.dlv-tag-high{color:#ffab5e}.dlv-tag-medium{color:#ffd166}.dlv-tag-low{color:#7fb2ff}.dlv-tag-info{color:#b8bcc4}.dlv-tag-published{color:#6ddc8b}}',
            // team 产出 tab 行内手风琴
            '.dlv-row{cursor:pointer}',
            '.dlv-row-open{background:rgba(79,124,255,.06)}',
            '.dlv-expand-row>td{padding:0 12px 12px;background:var(--tm-bg,#f6f7f9,#141414)}',
            '.dlv-expand-card{border:1px solid var(--tm-line,#e5e7eb,#333);border-radius:10px;overflow:hidden}',
            '.dlv-expand-card .tm-card-h{display:flex;align-items:center;gap:8px;padding:10px 14px;border-bottom:1px solid var(--tm-line,#e5e7eb,#333);font-weight:600;font-size:13.5px}',
            '.dlv-expand-card .tm-card-h .tm-btn{margin-left:auto}',
            '.dlv-expand-card .tm-card-b{padding:12px 14px}',
        ].join('\n');
        document.head.appendChild(s);
    }

    window.AgentDeliverableUI = {
        kindOf: kindOf,
        previewEl: previewEl,
        isTextualPath: isTextualPath,
        sessionChip: sessionChip,
        tagsOf: tagsOf,
        parsePlatformTag: parsePlatformTag,
        tagChips: tagChips,
        tagWrap: tagWrap,
        renderMd: renderMd,
        ensureCss: ensureCss,
    };
    ensureCss();
})();
