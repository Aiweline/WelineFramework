/**
 * PDP sticky purchase dock: show when primary purchase actions leave the viewport,
 * proxy clicks to live Cart/Checkout CTAs, sync selected specs + primary image,
 * and jump-scroll to the variant picker.
 */
(function () {
    'use strict';

    var ROOT_SEL = '[data-testid="storefront-product-detail"]';
    var DOCK_SEL = '[data-sticky-purchase="1"]';
    var ACTIONS_SEL = '.product-native-detail__actions';
    var ADD_SEL = '[data-testid="product-add-to-cart"]';
    var BUY_SEL = '[data-testid="product-buy-now"]';
    var AXES_SEL = '[data-testid="product-variant-axes"]';

    function primaryInActions(root, selector) {
        var actions = root.querySelector(ACTIONS_SEL);
        if (!actions) {
            return root.querySelector(selector);
        }
        return actions.querySelector(selector) || root.querySelector(selector);
    }

    function syncButton(proxy, primary) {
        if (!proxy) {
            return;
        }
        if (!primary || primary.closest('[data-purchase-failsafe]')) {
            proxy.hidden = true;
            proxy.setAttribute('aria-hidden', 'true');
            return;
        }
        proxy.hidden = false;
        proxy.removeAttribute('aria-hidden');
        proxy.disabled = !!primary.disabled;
        // Mirror the LIVE rendered label first: after hydration the variant state
        // machine rewrites primary.textContent (e.g. "Not for sale" -> "Add to cart")
        // but nothing updates data-default-label, which still holds the stale SSR
        // placeholder. Preferring the attribute mirrored that stale value forever
        // (D-P0-14). data-default-label remains the fallback for the pre-hydration
        // window where textContent may be empty.
        var liveText = (primary.textContent || '').trim();
        var label = liveText || (primary.getAttribute('data-default-label') || '').trim();
        if (label) {
            proxy.textContent = label;
        }
        proxy.classList.toggle('is-loading', primary.classList.contains('is-loading'));
    }

    function syncPrice(root, dock) {
        var dest = dock.querySelector('[data-sticky-price]');
        if (!dest) {
            return;
        }
        var src = root.querySelector('.product-native-detail__buybox-price')
            || root.querySelector('.product-native-detail__price-block .product-native-detail__price');
        if (!src) {
            dest.hidden = true;
            return;
        }
        dest.hidden = false;
        dest.innerHTML = src.innerHTML;
    }

    function selectedVariantNodes(axes) {
        var nodes = axes.querySelectorAll(
            '[data-variant-option].is-selected, [data-variant-option][aria-current="true"]'
        );
        if (nodes.length) {
            return Array.prototype.slice.call(nodes);
        }
        return Array.prototype.slice.call(
            axes.querySelectorAll('.product-native-detail__variant-option[aria-current="true"]')
        );
    }

    function buildSpecChip(option) {
        var axis = option.closest('[data-variant-axis]') || option.closest('.product-native-detail__variant-axis');
        var axisLabelNode = axis
            ? axis.querySelector('.product-native-detail__variant-axis-label')
            : null;
        var axisLabel = axisLabelNode
            ? String(axisLabelNode.textContent || '').replace(/:\s*$/, '').trim()
            : '';
        var optionLabel = (
            option.getAttribute('data-variant-label')
            || option.getAttribute('title')
            || option.getAttribute('aria-label')
            || option.textContent
            || ''
        ).trim();
        var img = option.querySelector('.product-native-detail__variant-swatch-image');
        var color = option.querySelector('.product-native-detail__variant-swatch-color');

        var chip = document.createElement('span');
        chip.className = 'product-native-detail__sticky-purchase-chip';
        chip.setAttribute('data-sticky-spec-chip', '1');

        if (img && img.getAttribute('src') && img.complete && img.naturalWidth > 0) {
            var thumb = document.createElement('img');
            thumb.className = 'product-native-detail__sticky-purchase-chip-img';
            thumb.src = img.currentSrc || img.src;
            thumb.alt = '';
            thumb.width = 28;
            thumb.height = 28;
            thumb.loading = 'lazy';
            thumb.onerror = function () { thumb.remove(); };
            chip.appendChild(thumb);
        } else if (color) {
            var swatch = document.createElement('span');
            swatch.className = 'product-native-detail__sticky-purchase-chip-swatch';
            swatch.setAttribute('aria-hidden', 'true');
            var tone = color.style.getPropertyValue('--variant-swatch') || color.style.backgroundColor || '';
            if (tone) {
                swatch.style.setProperty('--variant-swatch', tone);
            }
            chip.appendChild(swatch);
        }

        var text = document.createElement('span');
        text.className = 'product-native-detail__sticky-purchase-chip-text';
        text.textContent = axisLabel && optionLabel
            ? (axisLabel + ' ' + optionLabel)
            : (optionLabel || axisLabel);
        chip.appendChild(text);
        chip.title = text.textContent;
        chip.setAttribute('role', 'button');
        chip.tabIndex = 0;
        chip.setAttribute('data-sticky-jump-trigger', '1');
        return chip;
    }

    function syncSpecs(root, dock) {
        var host = dock.querySelector('[data-sticky-specs]');
        var jump = dock.querySelector('[data-sticky-jump-variants]');
        var axes = root.querySelector(AXES_SEL);
        if (!host) {
            return;
        }
        if (!axes) {
            host.hidden = true;
            host.innerHTML = '';
            if (jump) {
                jump.hidden = true;
            }
            return;
        }
        if (jump) {
            jump.hidden = false;
        }
        host.hidden = false;
        host.innerHTML = '';
        selectedVariantNodes(axes).forEach(function (option) {
            host.appendChild(buildSpecChip(option));
        });
        if (!host.childElementCount) {
            var empty = document.createElement('span');
            empty.className = 'product-native-detail__sticky-purchase-chip-empty';
            empty.textContent = jump
                ? (jump.getAttribute('data-empty-label') || '')
                : '';
            if (empty.textContent) {
                host.appendChild(empty);
            }
        }
    }

    function syncPrimaryImage(root, dock) {
        var media = dock.querySelector('[data-sticky-media]');
        var dest = dock.querySelector('[data-sticky-primary-image]');
        if (!media || !dest) {
            return;
        }
        var src = root.querySelector('.product-native-detail__primary-image');
        if (!src || src.hidden) {
            media.hidden = true;
            return;
        }
        var url = src.currentSrc || src.getAttribute('src') || '';
        if (!url) {
            media.hidden = true;
            return;
        }
        media.hidden = false;
        if (dest.getAttribute('src') !== url) {
            dest.setAttribute('src', url);
        }
        dest.alt = src.getAttribute('alt') || '';
    }

    /* 悬浮购买条高度不固定（规格 chip 换行 / 标题长短 / 窄屏两行 / safe-area），
       CSS 里的固定 rem 预留（6.5rem/7.5rem）在条子变高时会让店面浮层压住条顶。
       实测高度直接写回 --weline-product-sticky-purchase-clearance，浮层 bottom
       与 body padding 同步吃这一个变量，条子多高浮层就抬多高。 */
    function publishClearance(dock) {
        var docEl = document.documentElement;
        if (!docEl) {
            return;
        }
        if (dock.hidden) {
            docEl.style.removeProperty('--weline-product-sticky-purchase-clearance');
            return;
        }
        var h = Math.ceil(dock.getBoundingClientRect().height || 0);
        if (h > 0) {
            docEl.style.setProperty('--weline-product-sticky-purchase-clearance', h + 'px');
        }
    }

    function setDockVisible(dock, root, visible) {
        if (visible) {
            dock.hidden = false;
            dock.setAttribute('aria-hidden', 'false');
            root.classList.add('product-native-detail--sticky-purchase-active');
            document.documentElement.classList.add('has-product-sticky-purchase');
            syncAll(root, dock);
            publishClearance(dock);
        } else {
            dock.hidden = true;
            dock.setAttribute('aria-hidden', 'true');
            root.classList.remove('product-native-detail--sticky-purchase-active');
            document.documentElement.classList.remove('has-product-sticky-purchase');
            publishClearance(dock);
        }
    }

    function bindProxy(dock, root) {
        dock.querySelectorAll('[data-sticky-proxy]').forEach(function (proxy) {
            if (proxy.getAttribute('data-sticky-bound') === '1') {
                return;
            }
            proxy.setAttribute('data-sticky-bound', '1');
            proxy.addEventListener('click', function (event) {
                event.preventDefault();
                var kind = proxy.getAttribute('data-sticky-proxy');
                var primary = kind === 'buy-now'
                    ? primaryInActions(root, BUY_SEL)
                    : primaryInActions(root, ADD_SEL);
                if (!primary || primary.disabled || primary.getAttribute('aria-disabled') === 'true') {
                    return;
                }
                try {
                    primary.dispatchEvent(new MouseEvent('click', {
                        bubbles: true,
                        cancelable: true,
                        view: window
                    }));
                } catch (err) {
                    primary.click();
                }
            });
        });
    }

    function jumpToVariants(root) {
        var axes = root.querySelector(AXES_SEL);
        if (!axes) {
            return;
        }
        try {
            axes.scrollIntoView({ behavior: 'smooth', block: 'center' });
        } catch (err) {
            axes.scrollIntoView(true);
        }
        var first = axes.querySelector('[data-variant-option], .product-native-detail__variant-option');
        if (first && typeof first.focus === 'function') {
            try {
                first.focus({ preventScroll: true });
            } catch (focusErr) {
                first.focus();
            }
        }
    }

    function bindJump(dock, root) {
        if (dock.getAttribute('data-sticky-jump-bound') === '1') {
            return;
        }
        dock.setAttribute('data-sticky-jump-bound', '1');
        dock.addEventListener('click', function (event) {
            var target = event.target;
            if (!target || !target.closest) {
                return;
            }
            if (target.closest('[data-sticky-proxy]')) {
                return;
            }
            var trigger = target.closest('[data-sticky-jump-variants], [data-sticky-jump-trigger], [data-sticky-specs]');
            if (!trigger) {
                return;
            }
            event.preventDefault();
            jumpToVariants(root);
        });
        dock.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' && event.key !== ' ') {
                return;
            }
            var target = event.target;
            if (!target || !target.closest || !target.closest('[data-sticky-jump-trigger]')) {
                return;
            }
            event.preventDefault();
            jumpToVariants(root);
        });
    }

    function syncAll(root, dock) {
        syncButton(dock.querySelector('[data-sticky-proxy="add"]'), primaryInActions(root, ADD_SEL));
        syncButton(dock.querySelector('[data-sticky-proxy="buy-now"]'), primaryInActions(root, BUY_SEL));
        syncPrice(root, dock);
        syncSpecs(root, dock);
        syncPrimaryImage(root, dock);
        syncToggleNeed(dock);
    }

    /* ── 次要购买动作镜像 ──────────────────────────────────────────────
       actions slot 里除 add-to-cart / buy-now 外的 widget（helppay 系：
       selection-share / quick-pay / help-pay …）也要进 sticky bar。
       克隆其第一个交互元素到 data-sticky-extra-actions，click 转发回原
       widget-wrapper 内对应元素；disabled/label 随 MutationObserver 同步。
       放不下时按 data-mirror-priority 从高到低隐藏（最后面的最先收）。 */

    var MIRROR_SKIP_CODES = {
        'product-add-to-cart': true,
        'product-buy-now': true
    };
    var MIRROR_INTERACTIVE_SEL = 'button, a[href], input[type="button"], input[type="submit"]';

    function findMirrorSource(wrapper) {
        /* 返回 widget-wrapper 内第一个可见交互元素；找不到返回 null。 */
        var nodes = wrapper.querySelectorAll(MIRROR_INTERACTIVE_SEL);
        for (var i = 0; i < nodes.length; i++) {
            var el = nodes[i];
            if (el.hidden || el.offsetHeight === 0 || el.disabled) {
                /* disabled 也克隆——让用户看到但不可点，和原站一致 */
            }
            if (el.offsetHeight > 0 || el.tagName === 'A') {
                return el;
            }
        }
        return null;
    }

    function widgetCodeOf(wrapper) {
        return (wrapper.dataset && wrapper.dataset.widgetCode)
            || (wrapper.getAttribute && wrapper.getAttribute('data-widget-code'))
            || '';
    }

    function mirrorPriorityOf(wrapper, index) {
        /* priority 越大越次要：add-to-cart/buy-now 已被跳过，
           第一个次要 widget priority=1，第二个=2 …（越靠后越先收） */
        return index + 1;
    }

    function cloneForMirror(source) {
        var clone = source.cloneNode(true);
        /* 清掉 id 避免文档内重复；保留 class/testid 便于样式与调试 */
        clone.removeAttribute('id');
        clone.setAttribute('data-sticky-mirror', '1');
        clone.setAttribute('aria-hidden', 'false');
        /* 移除表单关联属性，避免克隆 input 提交到原 form */
        clone.removeAttribute('form');
        clone.removeAttribute('formaction');
        clone.removeAttribute('name');
        /* 内联压掉原部件控件最小高：全局点按规则（mro :is 链特异性极高）
           会把价格下小字行顶成 44px。单一展开状态下小字行恒为 inline
           小链接（无清单行设计了），内联 0 是正确终值。 */
        if (clone.style) {
            clone.style.minHeight = '0';
            clone.style.minBlockSize = '0';
        }
        return clone;
    }

    function bindMirrorClick(clone, sourceWrapper, sourceEl) {
        clone.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            var forward = function () {
                /* 转发到原 widget-wrapper 内对应位置的交互元素。
                   优先按 testid 找同名元素（更稳），fallback 用同 tag+class。 */
                var target = null;
                var testid = sourceEl.getAttribute('data-testid');
                if (testid) {
                    target = sourceWrapper.querySelector('[data-testid="' + testid + '"]');
                }
                if (!target) {
                    /* 用 class 列表里第一个匹配的 */
                    var cls = (sourceEl.className || '').split(/\s+/).filter(Boolean)[0];
                    if (cls) {
                        target = sourceWrapper.querySelector('.' + cls);
                    }
                }
                if (!target) {
                    target = sourceEl;
                }
                if (!target || target.disabled || target.getAttribute('aria-disabled') === 'true') {
                    return;
                }
                try {
                    target.dispatchEvent(new MouseEvent('click', {
                        bubbles: true,
                        cancelable: true,
                        view: window
                    }));
                } catch (err) {
                    target.click();
                }
            };
            /* helppay 系 widget 是懒加载模块（data-weline-load="helpPayShare"）：
               模块注册 click handler 之前转发等于死点击——真机实测镜像点了没反应。
               原按钮同样依赖该模块，但用户在主区点原按钮的路径是滚动经过时
               已触发加载；吸底条镜像必须自带加载：先 Weline.load 就绪再转发。 */
            var loaderHost = sourceWrapper.querySelector('[data-weline-load]')
                || (sourceEl.closest ? sourceEl.closest('[data-weline-load]') : null)
                || (sourceWrapper.getAttribute('data-weline-load') ? sourceWrapper : null);
            var loadName = loaderHost ? loaderHost.getAttribute('data-weline-load') : '';
            var modReady = !!(loadName && window.WelineModules && window.WelineModules[loadName]);
            if (loadName && !modReady && window.Weline && typeof window.Weline.load === 'function') {
                try {
                    var pending = window.Weline.load(loadName);
                    if (pending && typeof pending.then === 'function') {
                        pending.then(forward, forward);
                        return;
                    }
                } catch (err) {
                    /* 加载失败时仍转发一次，与原按钮在模块缺失时的行为一致 */
                }
            }
            forward();
        });
    }

    function syncMirrorState(clone, source) {
        /* disabled / aria-disabled / hidden 同步 */
        if (source.disabled) {
            clone.disabled = true;
            clone.setAttribute('aria-disabled', 'true');
        } else {
            clone.disabled = false;
            clone.removeAttribute('aria-disabled');
        }
        /* label 同步：只取最内层文本，避免把子元素 markup 也复制过来 */
        var sourceText = (source.textContent || '').trim();
        var cloneText = (clone.textContent || '').trim();
        if (sourceText && sourceText !== cloneText) {
            /* 保留克隆元素的子结构（图标等），只更新文本节点 */
            var textNodes = [];
            var walker = document.createTreeWalker(clone, NodeFilter.SHOW_TEXT, null);
            var tn;
            while ((tn = walker.nextNode())) {
                if (tn.textContent.trim()) {
                    textNodes.push(tn);
                }
            }
            if (textNodes.length === 1) {
                textNodes[0].textContent = sourceText;
            } else if (textNodes.length > 1) {
                /* 多文本节点（如 icon + text）：更新最后一个非空文本 */
                textNodes[textNodes.length - 1].textContent = sourceText;
            }
        }
        /* hidden 同步：原元素隐藏则克隆也隐藏 */
        var sourceHidden = source.hidden || source.offsetHeight === 0;
        var wrapper = clone.closest('.product-native-detail__sticky-purchase-extra-item');
        if (wrapper) {
            wrapper.hidden = sourceHidden;
        }
    }

    function rebuildMirror(root, dock) {
        var host = dock.querySelector('[data-sticky-extra-actions]');
        if (!host) {
            return;
        }
        var actions = root.querySelector(ACTIONS_SEL);
        if (!actions) {
            host.innerHTML = '';
            return;
        }
        /* 收集次要 widget */
        var secondaries = [];
        var kids = actions.children;
        for (var i = 0; i < kids.length; i++) {
            var w = kids[i];
            var code = widgetCodeOf(w);
            if (MIRROR_SKIP_CODES[code]) {
                continue;
            }
            var source = findMirrorSource(w);
            if (!source) {
                continue;
            }
            secondaries.push({ wrapper: w, source: source, code: code });
        }
        /* 比对现有 mirror 项，避免每次 MutationObserver 都重建（闪烁） */
        var existing = host.querySelectorAll('[data-sticky-mirror]');
        var existingMap = {};
        existing.forEach(function (el) {
            var key = el.getAttribute('data-sticky-mirror-code') || '';
            existingMap[key] = el;
        });
        var wanted = {};
        secondaries.forEach(function (item, idx) {
            var key = item.code || ('_anon_' + idx);
            wanted[key] = { item: item, priority: mirrorPriorityOf(null, idx) };
        });
        /* 移除不再需要的 */
        Object.keys(existingMap).forEach(function (key) {
            if (!wanted[key]) {
                var item = existingMap[key].closest('.product-native-detail__sticky-purchase-extra-item');
                if (item) { item.remove(); } else { existingMap[key].remove(); }
            }
        });
        /* 添加新的 / 更新已有的 */
        secondaries.forEach(function (item, idx) {
            var key = item.code || ('_anon_' + idx);
            var priority = mirrorPriorityOf(null, idx);
            var clone = existingMap[key];
            if (!clone) {
                clone = cloneForMirror(item.source);
                clone.setAttribute('data-sticky-mirror-code', key);
                clone.setAttribute('data-mirror-priority', String(priority));
                bindMirrorClick(clone, item.wrapper, item.source);
                var wrap = document.createElement('span');
                wrap.className = 'product-native-detail__sticky-purchase-extra-item';
                wrap.appendChild(clone);
                host.appendChild(wrap);
            } else {
                /* 更新 priority（widget 顺序可能变） */
                clone.setAttribute('data-mirror-priority', String(priority));
                var wrapExisting = clone.closest('.product-native-detail__sticky-purchase-extra-item');
                if (wrapExisting) {
                    wrapExisting.setAttribute('data-mirror-priority', String(priority));
                }
            }
            syncMirrorState(clone, item.source);
        });
        host.setAttribute('aria-hidden', secondaries.length ? 'false' : 'true');
        host.hidden = secondaries.length === 0;
    }

    function measureActionsOverflow(dock) {
        var actions = dock.querySelector('.product-native-detail__sticky-purchase-actions');
        var extra = dock.querySelector('[data-sticky-extra-actions]');
        if (!actions) {
            return;
        }
        /* overflow:hidden 容器被程序化点击滚动（scrollIntoView）改过 scrollLeft 后，
           整行会偏移出画面（真机实测 Add 被推到 x=-119）。每次量测先复位。 */
        actions.scrollLeft = 0;
        var items = extra ? extra.querySelectorAll('[data-sticky-mirror]') : [];
        /* 单一展开状态：is-collapsed 关闭 = 展开（规格行+全部次要项）。
           次要项溢出隐藏是收起态的自动收纳，没有第二个「更多」展开态。 */
        var isExpanded = !dock.classList.contains('is-collapsed');

        /* 展开态：全部次要项放出（小字行换行），不检测溢出 */
        if (isExpanded) {
            if (extra) { extra.hidden = false; }
            items.forEach(function (el) {
                var wrap = el.closest('.product-native-detail__sticky-purchase-extra-item');
                if (wrap) { wrap.hidden = false; }
                el.hidden = false;
            });
            dock.classList.remove('is-actions-overflow');
            dock.removeAttribute('data-overflow-level');
            actions.scrollLeft = 0;
            syncToggleNeed(dock);
            return;
        }

        /* 条隐藏时 clientWidth=0，量测无意义且会把镜像全藏掉；可见后 RO/MO 会再测 */
        if (!actions.clientWidth) {
            return;
        }

        /* 收起态：先全部显示测溢出 */
        if (extra && items.length) { extra.hidden = false; }
        items.forEach(function (el) {
            var wrap = el.closest('.product-native-detail__sticky-purchase-extra-item');
            if (wrap) { wrap.hidden = false; }
            el.hidden = false;
        });
        /* 没有次要按钮 → 无溢出状态，按当前状态刷新把手可见性 */
        if (!items.length) {
            dock.classList.remove('is-actions-overflow');
            dock.removeAttribute('data-overflow-level');
            actions.scrollLeft = 0;
            syncToggleNeed(dock);
            return;
        }
        /* 溢出：按 priority 从高到低（最次要的先收）隐藏，直到含「更多」在内放得下 */
        var sorted = Array.prototype.slice.call(items).sort(function (a, b) {
            return (parseInt(b.getAttribute('data-mirror-priority'), 10) || 0)
                 - (parseInt(a.getAttribute('data-mirror-priority'), 10) || 0);
        });
        var hiddenCount = 0;
        /* 次要镜像挂在价格 meta 里、收起态 meta 被 CSS 藏起时（≤480），在 display:none
           容器里量宽恒为 0 → 会误判「放得下」把「更多」藏掉，次要动作完全够不到
           （320/375/390/430 真机实测：more 隐藏 15s 不出现）。meta 不可见即视为全收，
           靠「更多」展开时 CSS 恢复 meta 再显示。 */
        var metaHost = extra ? extra.closest('.product-native-detail__sticky-purchase-meta') : null;
        var mirrorsUnreachable = metaHost ? (getComputedStyle(metaHost).display === 'none') : false;
        if (mirrorsUnreachable) {
            items.forEach(function (el) {
                var wrap = el.closest('.product-native-detail__sticky-purchase-extra-item');
                if (wrap) { wrap.hidden = true; }
                el.hidden = true;
            });
            hiddenCount = items.length;
        } else {
            for (var i = 0; i < sorted.length; i++) {
                void actions.offsetWidth;
                /* 镜像区自身也是 overflow:hidden 的可收缩项：actions 不溢出不代表镜像没被裁
                   （500/768 实测 actions.scrollW==clientW，但镜像区内被截、末项在视口外）。
                   两处都放得下才算放得下。 */
                var extraOverflow = extra ? (extra.scrollWidth > extra.clientWidth + 1) : false;
                if (actions.scrollWidth <= actions.clientWidth + 1 && !extraOverflow) {
                    break;
                }
                var el = sorted[i];
                var wrap = el.closest('.product-native-detail__sticky-purchase-extra-item');
                if (wrap) { wrap.hidden = true; }
                el.hidden = true;
                hiddenCount++;
            }
        }
        if (!hiddenCount) {
            dock.classList.remove('is-actions-overflow');
            dock.removeAttribute('data-overflow-level');
        } else {
            dock.classList.add('is-actions-overflow');
            dock.setAttribute('data-overflow-level', String(hiddenCount));
            /* 次要项全收起时空容器还占 flex gap，整容器隐藏把空间还给 meta/按钮行。 */
            if (extra) {
                extra.hidden = hiddenCount >= items.length;
            }
        }
        actions.scrollLeft = 0;
        syncToggleNeed(dock);
    }

    /**
     * 把手只在「展开能看到更多东西」时出现：收起态下规格 chips /「选规格」会被折叠，
     * 次要项溢出时也会被量测收起。任一存在（或当前正展开）→ 显示把手；
     * 全无 → 隐藏并强制收起，避免误导「还能打开」。单一展开状态：把手即唯一开关。
     */
    function syncToggleNeed(dock) {
        var toggle = dock.querySelector('[data-sticky-toggle]');
        if (!toggle) {
            return;
        }
        var specs = dock.querySelector('[data-sticky-specs]');
        var jump = dock.querySelector('[data-sticky-jump-variants]');
        /* 可展开判据看容器存在性，不看当前是否藏了东西：旧判据依赖「次要项被藏」
           这一随收展翻转的状态，RO 回调滞后一拍会把把手藏掉（连点后箭头消失）。
           规格宿主/选规格/次要镜像任一在 DOM 里，把手就常驻。 */
        var hasSpecs = !!specs;
        var hasJump = !!jump;
        var hasExtras = !!dock.querySelector('[data-sticky-mirror]');
        var expandable = hasSpecs || hasJump || hasExtras || !dock.classList.contains('is-collapsed');
        toggle.hidden = !expandable;
        toggle.setAttribute('aria-hidden', expandable ? 'false' : 'true');
        if (!expandable) {
            setCollapsed(dock, true);
        }
    }

    function setCollapsed(dock, collapsed) {
        dock.classList.toggle('is-collapsed', collapsed);
        var toggle = dock.querySelector('[data-sticky-toggle]');
        if (toggle) {
            toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        }
    }

    function bindToggle(dock) {
        var toggle = dock.querySelector('[data-sticky-toggle]');
        if (toggle && toggle.getAttribute('data-sticky-toggle-bound') !== '1') {
            toggle.setAttribute('data-sticky-toggle-bound', '1');
            toggle.addEventListener('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                setCollapsed(dock, !dock.classList.contains('is-collapsed'));
            });
        }
        /* 整条可滑动：上滑展开 / 下滑收起。触发阈值 24px 且纵向为主，
           避开按钮/链接/规格区的点击与横向滚动。 */
        if (dock.getAttribute('data-sticky-swipe-bound') === '1') {
            return;
        }
        dock.setAttribute('data-sticky-swipe-bound', '1');
        var startY = null;
        var startX = null;
        var startScrollY = 0;
        dock.addEventListener('pointerdown', function (event) {
            if (event.pointerType === 'mouse' && event.button !== 0) {
                return;
            }
            if (event.target && event.target.closest
                && event.target.closest('button, a, input, select, textarea, [data-sticky-proxy], [data-sticky-jump-trigger], [data-sticky-specs]')) {
                return;
            }
            startY = event.clientY;
            startX = event.clientX;
            startScrollY = window.scrollY || window.pageYOffset || 0;
        }, { passive: true });
        dock.addEventListener('pointerup', function (event) {
            if (startY === null) {
                return;
            }
            var dy = event.clientY - startY;
            var dx = event.clientX - startX;
            var scrolled = Math.abs((window.scrollY || window.pageYOffset || 0) - startScrollY);
            startY = null;
            startX = null;
            /* 手势期间页面跟着滚了 = 用户在滚页面，不是收展 */
            if (scrolled > 4) {
                return;
            }
            if (Math.abs(dy) < 24 || Math.abs(dy) < Math.abs(dx) * 1.5) {
                return;
            }
            /* 上滑 dy<0 → 展开；下滑 dy>0 → 收起 */
            setCollapsed(dock, dy > 0);
        }, { passive: true });
        dock.addEventListener('pointercancel', function () {
            startY = null;
            startX = null;
        }, { passive: true });
    }

    /* 吸底条只在「主操作区确实放不下」时才出现：主 CTA 一行排得下时，
       actions 滚出视口后用户向上滑即可看到原按钮，吸底条只是重复占屏。
       判定 = actions 容器内可见控件是否落在多于一行（offsetTop 分桶）。
       单行 → 无论滚动位置都不显示；多行 → 保持 IntersectionObserver 语义。
       换行状态随视口/字体/内容变化，用 ResizeObserver + MutationObserver 复测。 */
    function actionsWraps(actions) {
        if (!actions || actions.hidden || !actions.offsetParent && actions.offsetWidth === 0) {
            /* display:none 或脱离布局：没有「换行」可言，视为单行（不显示）。 */
            return false;
        }
        var tops = {};
        var count = 0;
        var nodes = actions.children;
        for (var i = 0; i < nodes.length; i++) {
            var node = nodes[i];
            if (!node || node.hidden || node.offsetHeight === 0) {
                continue;
            }
            /* 子节点自身可能再包一层（widget-wrapper）：取其第一个可见后代或自身 */
            var probe = node;
            if (node.children.length === 1 && node.children[0].offsetHeight > 0) {
                probe = node.children[0];
            }
            var top = Math.round(probe.getBoundingClientRect().top);
            tops[top] = true;
            count++;
            if (count > 1 && Object.keys(tops).length > 1) {
                return true;
            }
        }
        return false;
    }

    function init(dock) {
        if (!dock || dock.getAttribute('data-sticky-ready') === '1') {
            return;
        }
        var root = dock.closest(ROOT_SEL) || document.querySelector(ROOT_SEL);
        if (!root || root.getAttribute('data-quick-add') === '1') {
            dock.remove();
            return;
        }
        var actions = root.querySelector(ACTIONS_SEL);
        if (!actions || typeof IntersectionObserver !== 'function') {
            dock.remove();
            return;
        }

        dock.setAttribute('data-sticky-ready', '1');
        bindProxy(dock, root);
        bindJump(dock, root);
        bindToggle(dock);
        syncAll(root, dock);
        rebuildMirror(root, dock);
        measureActionsOverflow(dock);

        var actionsOutOfView = true;
        var wrapped = actionsWraps(actions);

        var applyVisibility = function () {
            /* 单行布局永远不出吸底条；多行且 actions 滚出视口才出。 */
            setDockVisible(dock, root, wrapped && actionsOutOfView);
        };

        var observer = new IntersectionObserver(function (entries) {
            var entry = entries && entries[0];
            if (!entry) {
                return;
            }
            actionsOutOfView = !entry.isIntersecting;
            applyVisibility();
        }, {
            root: null,
            threshold: 0,
            rootMargin: '0px'
        });
        observer.observe(actions);

        /* 换行状态复测：视口变化、actions 子树变化、字体加载都可能改变行数。
           actionsWraps 是纯读布局，频率由 RO/MO 天然节流。 */
        var remeasure = function () {
            var next = actionsWraps(actions);
            if (next !== wrapped) {
                wrapped = next;
                applyVisibility();
            }
        };
        if (typeof ResizeObserver === 'function') {
            var wrapObserver = new ResizeObserver(remeasure);
            wrapObserver.observe(actions);
            /* actions 宽度不变但按钮文字换行（如水合改 label）时，
               观察 actions 自身尺寸不够——子树 characterData 已由下方 MO 覆盖。 */
        }
        window.addEventListener('resize', remeasure);
        if (typeof document !== 'undefined' && document.fonts && document.fonts.ready) {
            /* 字体切换后文字变宽可能新溢出（量测时机太早会错误判定放得下、藏掉「更多」，
               真机实测 375/430 间歇复现），字体就绪后连溢出量测一起重跑。 */
            document.fonts.ready.then(function () {
                remeasure();
                measureActionsOverflow(dock);
            }).catch(function () {});
        }

        var mo = new MutationObserver(function () {
            syncAll(root, dock);
            remeasure();
            /* actions 子树变化（widget 懒加载/水合/disabled 切换）→ 重建 mirror + 重测溢出 */
            rebuildMirror(root, dock);
            measureActionsOverflow(dock);
        });
        mo.observe(actions, {
            attributes: true,
            childList: true,
            subtree: true,
            characterData: true,
            attributeFilter: ['disabled', 'class', 'hidden', 'data-default-label']
        });
        var buybox = root.querySelector('.product-native-detail__buybox');
        if (buybox) {
            mo.observe(buybox, { childList: true, subtree: true, characterData: true });
        }
        var axes = root.querySelector(AXES_SEL);
        if (axes) {
            mo.observe(axes, {
                attributes: true,
                childList: true,
                subtree: true,
                attributeFilter: ['class', 'aria-current']
            });
        }
        var primaryImage = root.querySelector('.product-native-detail__primary-image');
        if (primaryImage) {
            mo.observe(primaryImage, {
                attributes: true,
                attributeFilter: ['src', 'srcset', 'hidden', 'alt']
            });
            primaryImage.addEventListener('load', function () {
                syncPrimaryImage(root, dock);
            });
        }

        /* 条高会随规格 chip / 视口宽度 / 字体加载变化：持续回写 clearance，
           保证浮层永远贴着条顶而不是压进条内。 */
        if (typeof ResizeObserver === 'function') {
            var clearanceObserver = new ResizeObserver(function () {
                publishClearance(dock);
                measureActionsOverflow(dock);
            });
            clearanceObserver.observe(dock);
            /* actions 容器自身宽度变化（mirror 项增减/换行）也要重测 */
            var actionsBox = dock.querySelector('.product-native-detail__sticky-purchase-actions');
            if (actionsBox) {
                var actionsObserver = new ResizeObserver(function () {
                    measureActionsOverflow(dock);
                });
                actionsObserver.observe(actionsBox);
            }
        }
        window.addEventListener('resize', function () {
            publishClearance(dock);
            remeasure();
            measureActionsOverflow(dock);
        });
        /* 页面 load 后样式/字体/镜像最终定型再量一次，避免首量时机错位把「更多」误藏 */
        window.addEventListener('load', function () {
            measureActionsOverflow(dock);
        });
    }

    function boot(scope) {
        var nodes = (scope || document).querySelectorAll(DOCK_SEL);
        nodes.forEach(init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            boot(document);
        });
    } else {
        boot(document);
    }

    document.addEventListener('weline:widget-rendered', function (event) {
        boot(event.target || document);
    });
})();
