/**
 * Customer service float widget boot (Weline_CustomerService).
 * Replaces the two inline <script> blocks in
 * view/templates/frontend/widgets/customer-service-float.phtml:
 *   - builds window.customerServiceConfig from the widget root data-* URLs
 *     plus the non-executable JSON block #cs-float-config
 *   - lazily loads js/customer-service.js after page load (3s) with a Weline.load
 *     path and a plain <script> fallback
 * Registered as module `customerServiceFloat`; the widget root declares data-weline-load.
 */
(function () {
    'use strict';

    var root = document.getElementById('customer-service-widget');
    var CONFIG = (function () {
        var el = document.getElementById('cs-float-config');
        if (!el) { return {}; }
        try { return JSON.parse(el.textContent || '{}') || {}; } catch (e) { return {}; }
    }());
    var data = root ? root.dataset : {};

    window.customerServiceConfig = {
        chatUrl: data.csChatUrl || '',
        bindUrl: data.csBindUrl || '',
        bindCaptchaEnabled: CONFIG.bindCaptchaEnabled === true,
        bindCaptchaChallengeUrl: data.csCaptchaUrl || '',
        html2canvasUrl: CONFIG.html2canvasUrl || '',
        modernScreenshotUrl: CONFIG.modernScreenshotUrl || '',
        customerId: CONFIG.customerId == null ? null : CONFIG.customerId,
        isLoggedIn: CONFIG.isLoggedIn === true,
        showGuestBindPrompt: CONFIG.showGuestBindPrompt === true,
        defaultCustomerLocale: CONFIG.defaultCustomerLocale || '',
        storefrontLocale: CONFIG.storefrontLocale || '',
        supportedLocales: CONFIG.supportedLocales || {},
        widgetTranslations: CONFIG.widgetTranslations || {}
    };

    function initCustomerServiceWidget() {
        if (typeof CustomerServiceWidget === 'undefined') {
            setTimeout(initCustomerServiceWidget, 100);
            return;
        }
        try {
            CustomerServiceWidget.init(window.customerServiceConfig);
        } catch (error) {
            console.error('[CustomerService] 初始化失败', error);
        }
    }

    var customerServiceJsVersion = CONFIG.jsVersion || '';
    var customerServiceJsHref = CONFIG.jsHref || '';
    var customerServiceScriptLoading = false;
    var customerServiceOpenAfterLoad = false;

    function waitForWelineLoad(attemptsLeft) {
        attemptsLeft = typeof attemptsLeft === 'number' ? attemptsLeft : 80;
        if (window.Weline && typeof window.Weline.load === 'function') {
            return Promise.resolve(window.Weline);
        }
        if (attemptsLeft <= 0) {
            return Promise.reject(new Error('[CustomerService] Weline.load unavailable'));
        }
        return new Promise(function (resolve, reject) {
            window.setTimeout(function () {
                waitForWelineLoad(attemptsLeft - 1).then(resolve).catch(reject);
            }, 50);
        });
    }

    function loadCustomerServiceScriptFallback() {
        return new Promise(function (resolve, reject) {
            var existing = document.querySelector('script[data-weline-cs-fallback="1"]');
            if (existing) {
                resolve();
                return;
            }
            var script = document.createElement('script');
            script.async = true;
            script.dataset.welineCsFallback = '1';
            script.src = customerServiceJsHref
                + (customerServiceJsHref.indexOf('?') >= 0 ? '&' : '?')
                + 'v=' + encodeURIComponent(customerServiceJsVersion);
            script.onload = function () { resolve(); };
            script.onerror = function () {
                reject(new Error('[CustomerService] fallback script load failed'));
            };
            document.head.appendChild(script);
        });
    }

    function loadCustomerServiceWidget(openAfterLoad) {
        customerServiceOpenAfterLoad = customerServiceOpenAfterLoad || Boolean(openAfterLoad);
        if (typeof CustomerServiceWidget !== 'undefined' && window.CustomerServiceWidget) {
            initCustomerServiceWidget();
            if (customerServiceOpenAfterLoad && typeof CustomerServiceWidget.toggleChat === 'function') {
                customerServiceOpenAfterLoad = false;
                CustomerServiceWidget.toggleChat();
            }
            return;
        }
        if (customerServiceScriptLoading) {
            return;
        }
        customerServiceScriptLoading = true;
        var afterLoad = function () {
            customerServiceScriptLoading = false;
            initCustomerServiceWidget();
            if (customerServiceOpenAfterLoad && typeof CustomerServiceWidget !== 'undefined'
                && typeof CustomerServiceWidget.toggleChat === 'function') {
                customerServiceOpenAfterLoad = false;
                CustomerServiceWidget.toggleChat();
            }
        };
        waitForWelineLoad()
            .then(function (weline) {
                return weline.load(
                    'customerService',
                    'Weline_CustomerService::js/customer-service.js?v=' + encodeURIComponent(customerServiceJsVersion)
                );
            })
            .catch(function () {
                return loadCustomerServiceScriptFallback();
            })
            .then(afterLoad)
            .catch(function (error) {
                customerServiceScriptLoading = false;
                console.error('[CustomerService] 模块加载失败', error);
            });
    }

    // 等网页完整 load 后再延迟加载，避免与正文抢带宽/主线程。
    var CS_POST_LOAD_DELAY_MS = CONFIG.postLoadDelayMs || 3000;

    function scheduleCustomerServiceWidget() {
        window.setTimeout(function () {
            loadCustomerServiceWidget(false);
        }, CS_POST_LOAD_DELAY_MS);
    }

    window.__WelineLoadCustomerServiceWidget = loadCustomerServiceWidget;

    /* 聊天窗向上开：底边锚在悬浮球上方、高度固定 ~600px。页底悬浮购买条
     * + 页尾抬升会把浮层（及球）抬高，窗顶超出视口被裁掉（客服标题栏消失）。
     * 这里按「窗底到视口顶」的实时剩余空间回写 max-height，窗口永远完整可见；
     * z-index 侧 widget.is-open=1033 已在浮层(1000)>header(100) 之上，无需再抬。 */
    var csFitBound = false;
    function syncChatWindowFit() {
        var widget = document.getElementById('customer-service-widget');
        var win = document.getElementById('cs-chat-window');
        if (!widget || !win) { return; }
        if (!widget.classList.contains('is-open')) {
            if (win.style.maxHeight) { win.style.maxHeight = ''; }
            return;
        }
        var rect = win.getBoundingClientRect();
        if (!rect.height) { return; }
        var topMargin = 12; /* 与视口顶留小缝，避开刘海/状态栏 */
        var avail = Math.floor(rect.bottom - topMargin);
        var floor = 160; /* 低于此高度聊天不可用，宁可允许轻微裁剪 */
        if (avail < floor) { avail = floor; }
        var next = avail + 'px';
        if (win.style.maxHeight !== next) { win.style.maxHeight = next; }
    }
    function bindChatWindowFit() {
        if (csFitBound) { return; }
        csFitBound = true;
        var widget = document.getElementById('customer-service-widget');
        if (widget && typeof MutationObserver === 'function') {
            new MutationObserver(syncChatWindowFit)
                .observe(widget, { attributes: true, attributeFilter: ['class'] });
        }
        window.addEventListener('resize', syncChatWindowFit, { passive: true });
        /* 滚动时浮层 bottom / 页尾抬升会变，capture 拿所有 scroll */
        window.addEventListener('scroll', syncChatWindowFit, { passive: true, capture: true });
        /* 悬浮层高度变化（sticky 购买条 clearance、页尾 lift）→ 球位置变 */
        var layer = document.getElementById('w-storefront-float-layer');
        if (layer && typeof ResizeObserver === 'function') {
            new ResizeObserver(syncChatWindowFit).observe(layer);
        }
        /* 字体/图片加载导致的二次布局 */
        if (typeof requestAnimationFrame === 'function') {
            requestAnimationFrame(function () { requestAnimationFrame(syncChatWindowFit); });
        }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bindChatWindowFit);
    } else {
        bindChatWindowFit();
    }

    var customerServiceChatButton = document.querySelector('[data-cs-toggle-chat]');
    if (customerServiceChatButton) {
        customerServiceChatButton.addEventListener('click', function (event) {
            if (typeof CustomerServiceWidget === 'undefined') {
                event.preventDefault();
                loadCustomerServiceWidget(true);
            }
        }, true);
    }

    if (document.readyState === 'complete') {
        scheduleCustomerServiceWidget();
    } else {
        window.addEventListener('load', scheduleCustomerServiceWidget, { once: true });
    }
}());
