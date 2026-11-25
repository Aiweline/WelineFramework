(function (global) {
  'use strict';

  var COOKIE_BASE = 'weline_recently_viewed';
  var MAX_ITEMS = 24;
  var MAX_AGE = 60 * 60 * 24 * 180;

  function cookiePairs() {
    return String(document.cookie || '').split(';').map(function (part) {
      var idx = part.indexOf('=');
      if (idx < 0) {
        return { name: part.trim(), value: '' };
      }
      return {
        name: part.slice(0, idx).trim(),
        value: part.slice(idx + 1).trim(),
      };
    });
  }

  /**
   * Current-website CookieScope wire name + mount path only.
   * Never pick the first weline_recently_viewed_* in the jar — sibling
   * websites on the same host (e.g. /daocharms) must not bleed MRU ids.
   */
  function resolveCookieScope(scope) {
    var root = (scope || document).querySelector(
      '.weline-recently-viewed[data-wrv-cookie-name], [data-wrv-cookie-name]'
    );
    if (root) {
      var wired = String(root.getAttribute('data-wrv-cookie-name') || '').trim();
      var wiredPath = String(root.getAttribute('data-wrv-cookie-path') || '').trim();
      if (wired) {
        return {
          name: wired,
          path: wiredPath || '/',
        };
      }
    }
    var el = (scope || document).querySelector('[data-website-id]');
    var websiteId = el ? parseInt(el.getAttribute('data-website-id') || '', 10) : NaN;
    var mount = el ? String(el.getAttribute('data-website-mount') || '').trim() : '';
    var name = COOKIE_BASE;
    if (Number.isFinite(websiteId) && websiteId >= 0) {
      name = COOKIE_BASE + '_w' + websiteId;
    }
    var path = '/';
    if (mount && mount !== '/') {
      path = mount.charAt(0) === '/' ? mount.replace(/\/+$/, '') : '/' + mount.replace(/^\/+|\/+$/g, '');
      if (path === '') {
        path = '/';
      }
    }
    return { name: name, path: path };
  }

  function readIds(name) {
    var pairs = cookiePairs();
    var raw = '';
    var i;
    for (i = 0; i < pairs.length; i += 1) {
      if (pairs[i].name === name) {
        raw = pairs[i].value;
        break;
      }
    }
    if (!raw) {
      return [];
    }
    try {
      var decoded = JSON.parse(decodeURIComponent(raw));
      if (!Array.isArray(decoded)) {
        return [];
      }
      return decoded
        .map(function (id) { return parseInt(id, 10) || 0; })
        .filter(function (id) { return id > 0; });
    } catch (e) {
      return [];
    }
  }

  function writeIds(name, path, ids) {
    var secure = location.protocol === 'https:' ? '; Secure' : '';
    var cookiePath = path && path.charAt(0) === '/' ? path : '/';
    document.cookie = name
      + '='
      + encodeURIComponent(JSON.stringify(ids))
      + '; Path='
      + cookiePath
      + '; Max-Age='
      + MAX_AGE
      + '; SameSite=Lax'
      + secure;
  }

  function recordProductId(productId, scope) {
    productId = parseInt(productId, 10) || 0;
    if (productId <= 0) {
      return;
    }
    var cookieScope = resolveCookieScope(scope);
    var ids = readIds(cookieScope.name).filter(function (id) { return id !== productId; });
    ids.unshift(productId);
    if (ids.length > MAX_ITEMS) {
      ids = ids.slice(0, MAX_ITEMS);
    }
    writeIds(cookieScope.name, cookieScope.path, ids);
  }

  function recordFromDocument(scope) {
    var root = (scope || document).querySelector(
      '.product-native-detail--classic[data-product-id], [data-wrv-record-product-id]'
    );
    if (!root) {
      return;
    }
    var productId = root.getAttribute('data-product-id')
      || root.getAttribute('data-wrv-record-product-id')
      || '0';
    recordProductId(productId, scope);
  }

  function esc(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function unwrapCards(result) {
    if (Array.isArray(result)) {
      return result;
    }
    if (!result || typeof result !== 'object') {
      return [];
    }
    if (Array.isArray(result.cards)) {
      return result.cards;
    }
    if (Array.isArray(result.data)) {
      return result.data;
    }
    if (result.data && Array.isArray(result.data.cards)) {
      return result.data.cards;
    }
    return [];
  }

  // Glyph authority is server-side ProductCardRenderer / CurrencySymbol only.
  // Never invent a client currency symbol table here.
  function formatCardPrice(card) {
    return card && card.formatted_price != null
      ? String(card.formatted_price).trim()
      : '';
  }

  // Markup mirrors the canonical server card (Weline_Product partials/product-card.phtml):
  // the widget bundle only styles that structure — diverging classes render
  // unstyled (natural-size images overflow the track, 2026-11-25 prod).
  function cardHtml(card) {
    var id = parseInt(card && (card.id || card.product_id), 10) || 0;
    if (id <= 0) {
      return '';
    }
    var url = String((card && card.url) || ('/product/' + id));
    var name = String((card && card.name) || '');
    var image = String((card && (card.image || card.thumbnail)) || '');
    var fallback = String((card && card.image_fallback) || '');
    var priceLabel = formatCardPrice(card);
    var priceHtml = priceLabel !== ''
      ? '<div class="wpc-price"><span class="wpc-price-now">' + esc(priceLabel) + '</span></div>'
      : '';
    var imageHtml = image !== ''
      ? '<img src="' + esc(image) + '" alt="' + esc(name) + '" class="wpc-image" width="800" height="800" loading="lazy" decoding="async" data-storefront-img' +
        (fallback !== '' ? ' data-fallback="' + esc(fallback) + '"' : '') + '>'
      : '';
    return (
      '<article class="weline-product-card product-card density-standard wrv-card wrv-hydrate-card" data-product-id="' + id + '">' +
        '<div class="wpc-media w-frame" data-ratio="1" data-fit="cover">' +
          '<a class="wpc-media-link" href="' + esc(url) + '" aria-label="' + esc(name) + '">' +
            imageHtml +
          '</a>' +
        '</div>' +
        '<div class="wpc-body">' +
          '<h3 class="wpc-title w-lines" data-lines="2"><a href="' + esc(url) + '">' + esc(name) + '</a></h3>' +
          priceHtml +
        '</div>' +
      '</article>'
    );
  }

  async function waitForApi() {
    if (global.Weline && global.Weline.Api && typeof global.Weline.Api.resource === 'function') {
      return global.Weline.Api;
    }
    if (global.Weline && typeof global.Weline.load === 'function') {
      await global.Weline.load('api');
    } else if (global.Weline && typeof global.Weline.use === 'function') {
      await global.Weline.use('api');
    }
    if (!global.Weline || !global.Weline.Api || typeof global.Weline.Api.resource !== 'function') {
      throw new Error('Weline.Api unavailable');
    }
    return global.Weline.Api;
  }

  function isTransientHydrateError(error) {
    if (!error) {
      return false;
    }
    var status = Number(error.status || error.statusCode || error.code || 0) || 0;
    if (status === 502 || status === 503 || status === 504) {
      return true;
    }
    var msg = String(error.message || error || '');
    return /service_unavailable|502|503|504|Bad Gateway|temporarily unavailable/i.test(msg);
  }

  function sleep(ms) {
    return new Promise(function (resolve) {
      global.setTimeout(resolve, ms);
    });
  }

  async function fetchCards(root) {
    var provider = root.getAttribute('data-hydrate-provider') || 'product_storefront';
    var operation = root.getAttribute('data-hydrate-operation') || 'recentlyViewedCards';
    var excludeId = parseInt(root.getAttribute('data-exclude-product-id') || '0', 10) || 0;
    var limit = parseInt(root.getAttribute('data-limit') || '6', 10) || 6;
    var api = await waitForApi();
    var resource = await api.resource(provider);
    if (!resource || typeof resource[operation] !== 'function') {
      throw new Error('hydrate_op_unavailable:' + operation);
    }
    var result = await resource[operation]({
      exclude_product_id: excludeId,
      limit: limit,
    }, { silent: true });
    return unwrapCards(result);
  }

  async function hydrate(root) {
    if (!root || root.getAttribute('data-weline-hydrate') !== '1') {
      return;
    }
    if (root.getAttribute('data-pdp-hydrated') === '1') {
      return;
    }
    if (root.getAttribute('data-pdp-hydrating') === '1') {
      return;
    }

    var track = root.querySelector('[data-pdp-lazy-track], [data-wrv-track]');
    if (!track) {
      return;
    }

    root.setAttribute('data-pdp-hydrating', '1');
    root.classList.remove('is-hydrate-failed');
    root.setAttribute('aria-busy', 'true');

    var attempt = 0;
    var maxAttempts = 3;
    try {
      while (attempt < maxAttempts) {
        attempt += 1;
        try {
          var cards = await fetchCards(root);
          if (!cards.length) {
            track.innerHTML = '';
            track.classList.remove('is-skeleton');
            root.classList.remove('is-deferred');
            root.classList.add('is-empty');
            root.setAttribute('hidden', '');
            root.setAttribute('aria-hidden', 'true');
            root.setAttribute('data-pdp-hydrated', '1');
            return;
          }
          track.innerHTML = cards.map(cardHtml).join('');
          track.classList.remove('is-skeleton');
          root.classList.remove('is-deferred');
          root.removeAttribute('hidden');
          root.removeAttribute('aria-hidden');
          root.setAttribute('data-testid', 'storefront-recently-viewed');
          root.setAttribute('data-pdp-hydrated', '1');
          return;
        } catch (error) {
          if (!isTransientHydrateError(error) || attempt >= maxAttempts) {
            throw error;
          }
          await sleep(400 * attempt);
        }
      }
    } catch (error) {
      root.classList.add('is-hydrate-failed');
      root.removeAttribute('data-pdp-hydrate-scheduled');
    } finally {
      root.removeAttribute('data-pdp-hydrating');
      root.removeAttribute('aria-busy');
    }
  }

  function init(root) {
    if (!root || root.getAttribute('data-wrv-ready') === '1') {
      return;
    }
    if (root.getAttribute('data-layout') !== 'carousel') {
      root.setAttribute('data-wrv-ready', '1');
      return;
    }

    var viewport = root.querySelector('[data-wrv-viewport]');
    var track = root.querySelector('[data-wrv-track]');
    var prev = root.querySelector('[data-wrv-prev]');
    var next = root.querySelector('[data-wrv-next]');
    if (!viewport || !track) {
      return;
    }

    function step() {
      var card = track.querySelector('.wrv-card');
      if (!card) {
        return Math.max(200, viewport.clientWidth * 0.8);
      }
      var styles = window.getComputedStyle(track);
      var gap = parseFloat(styles.columnGap || styles.gap || '0') || 0;
      return card.getBoundingClientRect().width + gap;
    }

    function sync() {
      var max = Math.max(0, track.scrollWidth - viewport.clientWidth - 2);
      if (prev) {
        prev.disabled = track.scrollLeft <= 2;
      }
      if (next) {
        next.disabled = track.scrollLeft >= max;
      }
    }

    if (prev) {
      prev.addEventListener('click', function () {
        track.scrollBy({ left: -step(), behavior: 'smooth' });
      });
    }
    if (next) {
      next.addEventListener('click', function () {
        track.scrollBy({ left: step(), behavior: 'smooth' });
      });
    }
    track.addEventListener('scroll', sync, { passive: true });
    window.addEventListener('resize', sync);
    sync();
    root.setAttribute('data-wrv-ready', '1');
  }

  /**
   * Lazy shell stays skeleton until the widget script loads.
   * Visible-gated data-weline-load already waited for near-viewport — hydrate
   * immediately on boot. IO only for data-weline-load-when="idle".
   */
  function scheduleHydrate(root) {
    if (!root) {
      return;
    }
    var run = function () {
      if (root.getAttribute('data-pdp-hydrate-scheduled') === '1') {
        return;
      }
      if (root.getAttribute('data-pdp-hydrated') === '1') {
        return;
      }
      root.setAttribute('data-pdp-hydrate-scheduled', '1');
      hydrate(root).finally(function () {
        init(root);
        if (root.getAttribute('data-pdp-hydrated') === '1') {
          return;
        }
        var waves = parseInt(root.getAttribute('data-pdp-hydrate-waves') || '0', 10) || 0;
        if (waves >= 2) {
          return;
        }
        root.setAttribute('data-pdp-hydrate-waves', String(waves + 1));
        global.setTimeout(function () {
          if (root.getAttribute('data-pdp-hydrated') === '1') {
            return;
          }
          root.removeAttribute('data-pdp-hydrate-scheduled');
          scheduleHydrate(root);
        }, 1600);
      });
    };

    if (root.getAttribute('data-weline-hydrate') !== '1') {
      init(root);
      return;
    }
    var when = String(root.getAttribute('data-weline-load-when') || 'visible').toLowerCase();
    if (when !== 'idle') {
      // Stagger after you-may-like so scroll-into-view does not dual-storm query-bin.
      global.setTimeout(run, 280);
      return;
    }
    if (typeof global.IntersectionObserver !== 'function') {
      run();
      return;
    }
    var io = new global.IntersectionObserver(function (entries) {
      for (var i = 0; i < entries.length; i += 1) {
        if (!entries[i].isIntersecting) {
          continue;
        }
        io.disconnect();
        run();
        break;
      }
    }, { root: null, rootMargin: '200px 0px', threshold: 0 });
    io.observe(root);
  }

  function boot(scope) {
    recordFromDocument(scope || document);
    var roots = (scope || document).querySelectorAll('.weline-recently-viewed[data-js-ns]');
    roots.forEach(scheduleHydrate);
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
})(typeof window !== 'undefined' ? window : this);
