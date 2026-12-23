(function () {
  var DEFAULT_SRC = (function (d) {
    try {
      var c = JSON.parse((document.getElementById('weline-frontend-runtime-config') || {}).textContent || '{}');
      if (c && c.storefrontPlaceholderUrl) {
        return String(c.storefrontPlaceholderUrl);
      }
      if (c && c.env && c.env.useProductionPublicUrls) {
        var m = String(d).match(/^\/([^/]+)\/([^/]+)\/view\/statics\/(.*)$/);
        if (m) {
          return (c.staticBaseUrl || '/static') + '/' + m[1] + '/' + m[2] + '/' + m[3];
        }
      }
    } catch (e) { /* keep DEV path */ }
    return d;
  })('/Weline/Theme/view/statics/images/storefront-placeholder/default.svg');
  var DEFAULT_PREDICT_MARGIN = '600px 0px';
  var predictObserver = null;

  function theme() {
    window.Weline = window.Weline || {};
    window.Weline.Theme = window.Weline.Theme || {};
    return window.Weline.Theme;
  }

  function policyConfig() {
    var t = theme();
    return {
      autoLazy: t.storefrontAutoLazy !== false,
      predict: t.storefrontPredictPrefetch !== false,
      predictMargin: (typeof t.storefrontPredictRootMargin === 'string' && t.storefrontPredictRootMargin.trim() !== '')
        ? t.storefrontPredictRootMargin.trim()
        : DEFAULT_PREDICT_MARGIN
    };
  }

  function placeholder(/* seed */) {
    var t = theme();
    var configured = t.storefrontPlaceholderSrc;
    if (typeof configured === 'string' && configured.trim() !== '') {
      return configured;
    }
    var urls = t.storefrontPlaceholderUrls || [];
    if (urls.length && typeof urls[0] === 'string' && urls[0].trim() !== '') {
      return urls[0];
    }
    return DEFAULT_SRC;
  }

  function classText(img) {
    if (!img) {
      return '';
    }
    if (typeof img.className === 'string') {
      return img.className;
    }
    if (img.className && typeof img.className.baseVal === 'string') {
      return img.className.baseVal;
    }
    return '';
  }

  function shouldSkipAutoLazy(img) {
    if (!img || img.nodeType !== 1) {
      return true;
    }
    if (img.hasAttribute('loading')) {
      return true;
    }
    var policy = (img.getAttribute('data-loading-policy') || '').toLowerCase();
    if (policy === 'eager' || policy === 'manual' || policy === 'off') {
      return true;
    }
    if (img.getAttribute('data-no-auto-lazy') === '1') {
      return true;
    }
    var fp = (img.getAttribute('fetchpriority') || img.getAttribute('fetchPriority') || '').toLowerCase();
    if (fp === 'high') {
      return true;
    }
    var cls = classText(img);
    if (/\blogo(-image)?\b/i.test(cls) || /\bcentered-header__logo-image\b/i.test(cls) || /captcha/i.test(cls)) {
      return true;
    }
    var src = (img.getAttribute('src') || '').trim();
    if (src.indexOf('data:image/') === 0) {
      return true;
    }
    if (img.hasAttribute('data-account-avatar') || img.hasAttribute('data-site-logo')) {
      return true;
    }
    if (img.closest) {
      if (img.closest('[data-loading-policy="eager"], [data-loading-policy="manual"], [data-no-auto-lazy="1"]')) {
        return true;
      }
      if (img.closest('[data-site-logo], .site-logo, .header-logo')) {
        return true;
      }
    }
    // 2026-10-30（marker: auto-lazy-skip-first-viewport-v1）：**首屏内已可见的图不做自动懒加载**。
    // 实测 PIC 首页 PSI CLS 0.298 里 0.181 来自头部 logo —— 它被 auto-lazy 加了 loading="lazy"，
    // 浏览器推迟到很晚才取图，图到位后头部/hero 跟着位移。首屏图本就该立即取，懒加载只对
    // 视口外的图有意义。用布局矩形判断（未布局时 width=0 不参与）。
    if (typeof window !== 'undefined' && window.innerHeight > 0 && img.getBoundingClientRect) {
      var rect = img.getBoundingClientRect();
      if (rect.width > 0 && rect.height > 0 && rect.top < window.innerHeight && rect.bottom > 0) {
        return true;
      }
    }
    return false;
  }

  function applyAutoLazy(img) {
    if (!policyConfig().autoLazy || shouldSkipAutoLazy(img)) {
      return;
    }
    img.setAttribute('loading', 'lazy');
    if (!img.hasAttribute('decoding')) {
      img.setAttribute('decoding', 'async');
    }
    img.setAttribute('data-auto-lazy', '1');
  }

  function ensurePredictObserver() {
    var cfg = policyConfig();
    if (!cfg.predict || !window.IntersectionObserver) {
      return null;
    }
    if (predictObserver) {
      return predictObserver;
    }
    predictObserver = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) {
          return;
        }
        var img = entry.target;
        predictObserver.unobserve(img);
        if (!img || img.getAttribute('data-predict-prefetch') === '1') {
          return;
        }
        if ((img.getAttribute('loading') || '').toLowerCase() === 'lazy') {
          img.loading = 'eager';
          img.setAttribute('data-predict-prefetch', '1');
        }
        if (typeof img.decode === 'function') {
          try {
            img.decode().catch(function () {});
          } catch (e) {}
        }
      });
    }, {
      root: null,
      rootMargin: cfg.predictMargin,
      threshold: 0.01
    });
    return predictObserver;
  }

  function schedulePredict(img) {
    if (!img || img.nodeType !== 1) {
      return;
    }
    if ((img.getAttribute('loading') || '').toLowerCase() !== 'lazy') {
      return;
    }
    if (img.getAttribute('data-predict-prefetch') === '1') {
      return;
    }
    if (img.complete && img.naturalWidth > 0) {
      return;
    }
    var obs = ensurePredictObserver();
    if (!obs) {
      return;
    }
    obs.observe(img);
  }

  function bindImage(img) {
    if (!img || img.getAttribute('data-storefront-img-ready') === '1') {
      return;
    }
    var fallback = img.getAttribute('data-fallback') || '';
    if (!fallback || fallback.indexOf('data:image/') === 0) {
      fallback = placeholder();
      img.setAttribute('data-fallback', fallback);
    }
    // Never leave a data URI on media src.
    var current = (img.getAttribute('src') || '').trim();
    if (current.indexOf('data:image/') === 0) {
      img.setAttribute('src', fallback);
      current = fallback;
    }
    function useFallback() {
      if (img.getAttribute('data-failed') === '1') {
        return;
      }
      // 换占位前先把真实 src 存档，供入视口一次性自愈重试。
      if (!img.getAttribute('data-orig-src')) {
        var live = (img.getAttribute('src') || '').trim();
        if (live && live !== fallback && live.indexOf('data:image/') !== 0) {
          img.setAttribute('data-orig-src', live);
        }
      }
      img.setAttribute('data-failed', '1');
      img.removeAttribute('srcset');
      img.alt = '';
      img.src = fallback;
      scheduleFallbackRetry(img);
    }
    img.addEventListener('error', useFallback);
    if (!current) {
      useFallback();
    } else if (img.complete && img.naturalWidth === 0) {
      // 竞态守卫：lazy/未解码图 complete=false，此处不会误伤；
      // 但偶发瞬时失败（并发 admission reject/网络抖动）会把 src 永久换成占位图，
      // 原 src 已存 data-fallback-retry，进入视口时有一次自愈重试。
      useFallback();
    }
    img.setAttribute('data-storefront-img-ready', '1');
  }

  var fallbackRetryObserver = null;
  function ensureFallbackRetryObserver() {
    if (fallbackRetryObserver || !window.IntersectionObserver) {
      return fallbackRetryObserver;
    }
    fallbackRetryObserver = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) {
          return;
        }
        var img = entry.target;
        fallbackRetryObserver.unobserve(img);
        var orig = img.getAttribute('data-fallback-retry') || '';
        if (!orig) {
          return;
        }
        img.removeAttribute('data-fallback-retry');
        img.removeAttribute('data-failed');
        // 一次性自愈（2026-12-18 空图闪烁 bug）：重试后若再次失败不得再排第二轮，
        // 否则 error→占位→入视口→换回坏 src→error 无限循环，页面持续闪烁。
        img.setAttribute('data-fallback-retried', '1');
        img.src = orig;
      });
    }, { root: null, rootMargin: '200px 0px', threshold: 0.01 });
    return fallbackRetryObserver;
  }
  function scheduleFallbackRetry(img) {
    // 瞬时失败自愈：占位图入视口后把真实 src 装回重试一次（error 监听仍在，
    // 真失败会再次落占位图；不再排第二轮重试，防环路）。原 src 由 useFallback
    // 在覆盖前存入 data-orig-src。
    var orig = '';
    try {
      orig = img.getAttribute('data-orig-src') || '';
    } catch (e) {}
    if (!orig) {
      return;
    }
    if (img.getAttribute('data-fallback-retried') === '1') {
      return;
    }
    if (img.getAttribute('data-fallback-retry')) {
      return;
    }
    img.setAttribute('data-fallback-retry', orig);
    var obs = ensureFallbackRetryObserver();
    if (obs) {
      obs.observe(img);
    }
  }

  function applyLoadingPolicy(img) {
    applyAutoLazy(img);
    schedulePredict(img);
  }

  function healStuckLooksTile(img) {
    if (!img || img.nodeType !== 1) {
      return;
    }
    if (img.getAttribute('data-looks-healed') === '1') {
      return;
    }
    if (!(img.hasAttribute('data-looks-tile') || (img.closest && img.closest('.weline-site-block.is-looks')))) {
      return;
    }
    var src = (img.getAttribute('src') || '').trim();
    if (!src || src.indexOf('data:image/') === 0) {
      return;
    }
    if (!(img.complete && img.naturalWidth === 0)) {
      return;
    }
    img.setAttribute('data-looks-healed', '1');
    img.loading = 'eager';
    img.removeAttribute('src');
    img.src = src;
  }

  function healStuckLooksTiles(root) {
    var scope = root || document;
    if (!scope.querySelectorAll) {
      return;
    }
    scope.querySelectorAll('.weline-site-block.is-looks img[src], img[data-looks-tile][src]').forEach(healStuckLooksTile);
  }

  function boot(scope) {
    var root = scope || document;
    var nodes = root.querySelectorAll ? root.querySelectorAll('img') : [];
    nodes.forEach(function (img) {
      applyLoadingPolicy(img);
      if (img.hasAttribute('data-storefront-img') || img.hasAttribute('data-fallback')) {
        bindImage(img);
      }
    });
    healStuckLooksTiles(root);
    if (typeof requestAnimationFrame === 'function') {
      requestAnimationFrame(function () { healStuckLooksTiles(root); });
    }
    setTimeout(function () { healStuckLooksTiles(root); }, 400);
  }

  var t = theme();
  t.storefrontImagePlaceholder = placeholder;
  t.bindStorefrontImages = boot;
  t.applyStorefrontImageLoadingPolicy = applyLoadingPolicy;

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { boot(document); });
  } else {
    boot(document);
  }
  document.addEventListener('weline:widget-rendered', function (event) {
    boot(event.target || document);
  });
})();
