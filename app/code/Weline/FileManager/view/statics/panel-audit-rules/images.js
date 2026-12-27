/**
 * FileManager 图片规范体检规则包。
 */
(function (window, document) {
    'use strict';

    function reg(id, fn) { window.WelinePanelAuditRegistry.defineRule(id, fn); }

    function contentImages(ctx) {
        var list = Array.prototype.slice.call(document.querySelectorAll('img'));
        return list.filter(function (img) {
            if (img.closest(ctx.excludeSelector)) return false;
            if (img.getAttribute('aria-hidden') === 'true' || img.getAttribute('role') === 'presentation') return false;
            var style = window.getComputedStyle(img);
            if (style.display === 'none' || style.visibility === 'hidden') return false;
            var r = img.getBoundingClientRect();
            return r.width > 1 && r.height > 1;
        });
    }

    function cssKeepsRatio(img) {
        try {
            var st = window.getComputedStyle(img);
            return st.height === 'auto' || (st.aspectRatio && st.aspectRatio !== 'auto');
        } catch (e) { return false; }
    }

    reg('image-explicit-dimensions', function (ctx) {
        var imgs = contentImages(ctx);
        var bad = [];
        imgs.forEach(function (img) {
            var w = (img.getAttribute('width') || '').trim();
            var h = (img.getAttribute('height') || '').trim();
            if (!w || !h || !cssKeepsRatio(img)) bad.push(img);
        });
        var items = bad.map(function (img) {
            var missing = [];
            if (!(img.getAttribute('width') || '').trim()) missing.push('width');
            if (!(img.getAttribute('height') || '').trim()) missing.push('height');
            if (!cssKeepsRatio(img)) missing.push('CSS height:auto / aspect-ratio');
            var nw = img.naturalWidth || 0, nh = img.naturalHeight || 0;
            var advice = nw && nh
                ? ('为图片补 width="' + nw + '" height="' + nh + '" 并配 CSS height:auto；Weline 中优先使用 <w:file:image> 传 width/height。')
                : '为图片补明确的 width/height 属性并配 CSS height:auto（或 aspect-ratio）；Weline 中优先使用 <w:file:image>。';
            return ctx.helpers.buildItem('image-explicit-dimensions', 'critical', img,
                '缺少/不稳定项: ' + missing.join(', ') + '（natural ' + nw + '×' + nh + '，渲染 ' + Math.round(img.getBoundingClientRect().width) + '×' + Math.round(img.getBoundingClientRect().height) + '）',
                advice
            );
        });
        return {
            ruleId: 'image-explicit-dimensions',
            status: items.length ? 'fail' : 'pass',
            metrics: [{ label: '可见图片', value: imgs.length + ' 张 / 不合规 ' + bad.length, threshold: '0 不合规', level: items.length ? 'fail' : 'pass' }],
            summary: bad.length ? bad.length + ' 张可见图片缺少固定宽高或防位移 CSS' : (imgs.length ? '全部可见图片均声明了稳定宽高' : '当前视口/文档无可见图片'),
            items: items
        };
    });

    reg('image-aspect-ratio-mismatch', function (ctx) {
        var bad = contentImages(ctx).filter(function (img) {
            var w = parseFloat(img.getAttribute('width')), h = parseFloat(img.getAttribute('height'));
            if (!w || !h || !img.naturalWidth || !img.naturalHeight) return false;
            var st = window.getComputedStyle(img);
            if (st.objectFit && st.objectFit !== 'fill') return false;
            var declared = w / h, natural = img.naturalWidth / img.naturalHeight;
            return Math.abs(declared - natural) / natural > 0.1;
        });
        var items = bad.map(function (img) {
            return ctx.helpers.buildItem('image-aspect-ratio-mismatch', 'warning', img,
                '属性宽高比 ' + img.getAttribute('width') + ':' + img.getAttribute('height') + ' 与自然图 ' + img.naturalWidth + '×' + img.naturalHeight + ' 偏差超过 10%',
                '按图片真实比例设置 width/height，或使用 object-fit: cover 并明确容器尺寸。'
            );
        });
        return { ruleId: 'image-aspect-ratio-mismatch', status: items.length ? 'warn' : 'pass', summary: items.length ? items.length + ' 张图片声明宽高比与实物不符' : '未发现声明宽高比失真', items: items, metrics: [] };
    });

    reg('image-offscreen-lazy', function (ctx) {
        var bad = contentImages(ctx).filter(function (img) {
            var r = img.getBoundingClientRect();
            var top = r.top + (window.scrollY || 0) - (window.scrollY || 0);
            var belowFold = r.top > (window.innerHeight || 800) * 1.2;
            return belowFold && (img.getAttribute('loading') || '').toLowerCase() !== 'lazy';
        });
        var items = bad.slice(0, 30).map(function (img) {
            return ctx.helpers.buildItem('image-offscreen-lazy', 'notice', img,
                '图片位于首屏下方仍非 lazy 加载（当前渲染位置 top=' + Math.round(img.getBoundingClientRect().top) + 'px）',
                '非首屏 LCP 图片加 loading="lazy"（首屏主视觉图不要加 lazy，可设 fetchpriority="high"）。'
            );
        });
        return { ruleId: 'image-offscreen-lazy', status: items.length ? 'info' : 'pass', summary: items.length ? items.length + ' 张首屏外图片未懒加载' : '首屏外图片懒加载配置良好', items: items, metrics: [] };
    });

    reg('image-format-budget', function (ctx) {
        var bad = contentImages(ctx).filter(function (img) {
            var src = String(img.currentSrc || img.src || '').toLowerCase().split('?')[0];
            if (!src || src.indexOf('data:') === 0 || src.indexOf('blob:') === 0) return false;
            var legacy = /\.(png|jpe?g)$/.test(src);
            var oversized = img.naturalWidth > 0 && img.naturalWidth > (img.getBoundingClientRect().width * (window.devicePixelRatio || 1)) * 2;
            return legacy || oversized;
        });
        var items = bad.slice(0, 30).map(function (img) {
            var src = String(img.currentSrc || img.src || '');
            var legacy = /\.(png|jpe?g)(\?|$)/i.test(src.split('?')[0] + ' ');
            return ctx.helpers.buildItem('image-format-budget', 'notice', img,
                (legacy ? '使用传统 PNG/JPG 格式' : '') + (img.naturalWidth > img.getBoundingClientRect().width * 2 * (window.devicePixelRatio || 1) ? ' 原图分辨率远大于展示尺寸（' + img.naturalWidth + 'px vs ' + Math.round(img.getBoundingClientRect().width) + 'px）' : ''),
                '通过媒体库/图片标签输出 WebP 或 AVIF，并生成贴近展示宽度的多尺寸缩略图（srcset/sizes）。'
            );
        });
        return { ruleId: 'image-format-budget', status: items.length ? 'info' : 'pass', summary: items.length ? items.length + ' 张图片可做现代格式或尺寸瘦身' : '图片格式与尺寸良好', items: items, metrics: [] };
    });
})(window, document);
