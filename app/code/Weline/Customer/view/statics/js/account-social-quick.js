/**
 * Social quick-auth bootstrap: Google One Tap + Facebook FedCM prompt.
 * No silent auto-login: user must click the prompt/chip (or Logo OAuth).
 * Safe to include once from login widget and/or global body-end hook.
 */
(function (window, document) {
  'use strict';

  // Do not abort the whole IIFE when already booted — mount/scan must remain available.

  function parseBootstrap(root) {
    // Prefer <script type="application/json"> — FPC/HTML rewriters often empty
    // data-* attributes that contain JSON (&quot; entities).
    try {
      var script = root.querySelector('script[type="application/json"][data-social-quick-config]');
      if (!script) {
        var next = root.nextElementSibling;
        if (next && next.matches && next.matches('script[type="application/json"][data-social-quick-config]')) {
          script = next;
        }
      }
      if (script && script.textContent) {
        return JSON.parse(String(script.textContent));
      }
    } catch (e) { /* fall through */ }
    var raw = root.getAttribute('data-social-quick');
    if (!raw || raw === '1') return null;
    try {
      return JSON.parse(raw);
    } catch (e2) {
      return null;
    }
  }

  function postForm(url, fields) {
    var body = new URLSearchParams();
    Object.keys(fields).forEach(function (key) {
      if (fields[key] != null && fields[key] !== '') {
        body.set(key, String(fields[key]));
      }
    });
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
        Accept: 'application/json'
      },
      body: body.toString()
    }).then(function (res) {
      return res.json().catch(function () {
        return { ok: false, message: 'invalid_json' };
      });
    });
  }

  function currentStorefrontPath() {
    try {
      return String(window.location.pathname || '/')
        + String(window.location.search || '')
        + String(window.location.hash || '');
    } catch (e) {
      return '/';
    }
  }

  function storefrontLocalePrefixFromPath(pathname) {
    var segs = String(pathname || '').split('/').filter(Boolean);
    var prefix = [];
    var i = 0;
    while (i < segs.length && prefix.length < 2) {
      var seg = segs[i];
      if (/^[A-Z]{3}$/.test(seg) || /^[a-z]{2}_[A-Za-z0-9_]+$/.test(seg)) {
        prefix.push(seg);
        i += 1;
        continue;
      }
      break;
    }
    return prefix.length ? '/' + prefix.join('/') : '';
  }

  function stripStorefrontLocalePrefix(pathname) {
    var prefix = storefrontLocalePrefixFromPath(pathname);
    if (!prefix) {
      return pathname || '/';
    }
    var path = String(pathname || '/');
    if (path === prefix) {
      return '/';
    }
    if (path.indexOf(prefix + '/') === 0) {
      return path.slice(prefix.length) || '/';
    }
    return path;
  }

  function ensureReturnUrlParam(path, returnUrl) {
    var target = String(path || '');
    var ret = String(returnUrl || '').trim();
    if (!target || !ret) {
      return target;
    }
    try {
      var url = new URL(target, window.location.origin);
      if (!url.searchParams.get('return_url') && !url.searchParams.get('redirect_url')) {
        url.searchParams.set('return_url', ret);
      }
      if (target.indexOf('://') === -1) {
        return url.pathname + url.search + url.hash;
      }
      return url.toString();
    } catch (eUrl) {
      return target;
    }
  }

  /**
   * Google must hit a locale-free start URL (redirect_uri is fixed in Google Cloud).
   * Locale is carried only via return_url → OAuth state → forceLocalizationPrefix.
   */
  function resolveProviderOauthStart(cfg, provider, returnUrlHint) {
    var oauthUrl = '';
    try {
      oauthUrl = String((cfg.oauth && cfg.oauth[provider]) || '').trim();
    } catch (eOauth) { oauthUrl = ''; }
    var ret = String(returnUrlHint || '').trim()
      || (typeof resolveReturnUrl === 'function' ? resolveReturnUrl(cfg) : '')
      || currentStorefrontPath();
    if (!oauthUrl) {
      oauthUrl = '/customer/account/social-login/start?provider=' + encodeURIComponent(provider);
    }
    if (String(provider || '').toLowerCase() === 'google') {
      try {
        var gUrl = new URL(oauthUrl, window.location.origin);
        gUrl.pathname = stripStorefrontLocalePrefix(gUrl.pathname || '/');
        oauthUrl = (oauthUrl.indexOf('://') === -1)
          ? (gUrl.pathname + gUrl.search + gUrl.hash)
          : gUrl.toString();
      } catch (eStrip) { /* keep oauthUrl */ }
      return ensureReturnUrlParam(oauthUrl, ret);
    }
    if (oauthUrl.indexOf('return_url=') === -1 && oauthUrl.indexOf('redirect_url=') === -1 && ret) {
      oauthUrl += (oauthUrl.indexOf('?') === -1 ? '?' : '&') + 'return_url=' + encodeURIComponent(ret);
    }
    return withStorefrontLocalePrefix(oauthUrl, cfg);
  }

  function withStorefrontLocalePrefix(path, cfg) {
    var target = String(path || '');
    if (!target) {
      return target;
    }
    // Live page path wins over bootstrap.locale_prefix — QueryBin worker URLs have no
    // /{locale}/ and can stamp the wrong language onto oauth.start links.
    var pagePrefix = '';
    try {
      pagePrefix = storefrontLocalePrefixFromPath(window.location.pathname || '');
    } catch (eLoc) { pagePrefix = ''; }
    var cfgPrefix = '';
    try {
      cfgPrefix = String((cfg && cfg.locale_prefix) || '').trim();
    } catch (ePrefix) { cfgPrefix = ''; }
    var prefix = pagePrefix || cfgPrefix;
    if (prefix && prefix.charAt(0) !== '/') {
      prefix = '/' + prefix;
    }
    prefix = String(prefix || '').replace(/\/$/, '');
    if (!prefix) {
      return target;
    }
    var url;
    try {
      url = new URL(target, window.location.origin);
    } catch (eUrl) {
      return target;
    }
    var bare = stripStorefrontLocalePrefix(url.pathname || '/');
    url.pathname = prefix + (bare === '/' ? '' : bare);
    if (target.indexOf('://') === -1) {
      return url.pathname + url.search + url.hash;
    }
    return url.toString();
  }

  function isAuthRoutePath(path) {
    var bare = String(path || '').split('?')[0].split('#')[0].toLowerCase();
    return /(^|\/)customer\/account\/(login|register|forgot-password|challenge|logout|social-login)(\/|$)/.test(bare);
  }

  function isAccountHomePath(path) {
    var bare = String(path || '').split('?')[0].split('#')[0].replace(/\/+$/, '').toLowerCase();
    return /(^|\/)customer\/account$/.test(bare)
      || /(^|\/)customer\/account\/index$/.test(bare);
  }

  function escapeHtml(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (ch) {
      return ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;'
      })[ch] || ch;
    });
  }

  function i18nLabel(cfg, key, fallback) {
    var pack = cfg && cfg.i18n && typeof cfg.i18n === 'object' ? cfg.i18n : {};
    var value = String(pack[key] || '').trim();
    return escapeHtml(value || fallback);
  }

  function withAuthRefresh(path) {
    try {
      var url = new URL(String(path || '/'), window.location.origin);
      url.searchParams.set('w_auth', '1');
      return url.pathname + url.search + url.hash;
    } catch (e) {
      var base = String(path || '/');
      return base.indexOf('?') >= 0 ? (base + '&w_auth=1') : (base + '?w_auth=1');
    }
  }

  function resolveReturnUrl(cfg) {
    var fromCfg = String((cfg && cfg.return_url) || '').trim();
    try {
      var root = document.querySelector('[data-w-auth-return]');
      var fromDom = root ? String(root.getAttribute('data-w-auth-return') || '').trim() : '';
      if (fromDom && !isAuthRoutePath(fromDom)) {
        return fromDom.charAt(0) === '/' ? fromDom : ('/' + fromDom);
      }
    } catch (e) { /* ignore */ }
    try {
      var params = new URLSearchParams(window.location.search || '');
      var fromQuery = String(
        params.get('redirect_url')
        || params.get('redirect')
        || params.get('return_url')
        || ''
      ).trim();
      if (fromQuery && !isAuthRoutePath(fromQuery)) {
        return fromQuery.charAt(0) === '/' || /^https?:\/\//i.test(fromQuery)
          ? fromQuery
          : ('/' + fromQuery);
      }
    } catch (e) { /* ignore */ }
    if (fromCfg && !isAuthRoutePath(fromCfg)) {
      return fromCfg.charAt(0) === '/' || /^https?:\/\//i.test(fromCfg)
        ? fromCfg
        : ('/' + fromCfg);
    }
    var here = currentStorefrontPath();
    return isAuthRoutePath(here) ? '' : here;
  }

  function hydrateAuthReturnTargets(returnUrl) {
    if (!returnUrl) return;
    try {
      document.querySelectorAll('input[name="redirect_url"]').forEach(function (input) {
        if (input instanceof HTMLInputElement && !String(input.value || '').trim()) {
          input.value = returnUrl;
        }
      });
      document.querySelectorAll('a[href*="customer/account/social-login/start"]').forEach(function (link) {
        if (!(link instanceof HTMLAnchorElement) || !link.href) return;
        try {
          var url = new URL(link.href, window.location.origin);
          if (!url.searchParams.get('return_url') && !url.searchParams.get('redirect_url')) {
            url.searchParams.set('return_url', returnUrl);
            link.href = url.toString();
          }
        } catch (e) { /* ignore */ }
      });
    } catch (e) { /* ignore */ }
  }

  function go(redirect, preferredReturnUrl) {
    var target = String(redirect || '').trim();
    var preferred = String(preferredReturnUrl || '').trim();
    if (preferred && !isAuthRoutePath(preferred) && (!target || isAccountHomePath(target))) {
      target = withAuthRefresh(preferred.charAt(0) === '/' || /^https?:\/\//i.test(preferred)
        ? preferred
        : ('/' + preferred));
    }
    if (!target) {
      return;
    }
    // Already on the destination (ignoring w_auth): soft reload signal only.
    try {
      var next = new URL(target, window.location.origin);
      var cur = new URL(window.location.href);
      if (next.origin === cur.origin
        && next.pathname === cur.pathname
        && next.hash === cur.hash) {
        var sameQuery = next.searchParams.get('w_auth') === '1'
          || (cur.searchParams.get('w_auth') === '1' && next.searchParams.get('w_auth') == null);
        if (sameQuery || next.search === cur.search) {
          cur.searchParams.set('w_auth', '1');
          window.history.replaceState({}, '', cur.pathname + cur.search + cur.hash);
          window.location.reload();
          return;
        }
      }
    } catch (e) { /* fall through */ }
    window.location.assign(target);
  }

  function loadScript(src, id) {
    return new Promise(function (resolve, reject) {
      var existing = id ? document.getElementById(id) : null;
      if (existing) {
        // Another boot may have inserted the tag; wait for real load, do not
        // resolve early while window.google / FB is still undefined.
        if (existing.getAttribute('data-weline-script-ready') === '1') {
          resolve();
          return;
        }
        existing.addEventListener('load', function () { resolve(); });
        existing.addEventListener('error', function () {
          reject(new Error('script_load_failed'));
        });
        return;
      }
      var s = document.createElement('script');
      if (id) s.id = id;
      s.async = true;
      // Identity SDKs (GSI / FB) must not use crossOrigin=anonymous — CORS can
      // fire onload without executing, leaving window.google undefined and
      // skipping One Tap for Facebook fallback.
      s.src = src;
      s.onload = function () {
        try { s.setAttribute('data-weline-script-ready', '1'); } catch (e) { /* ignore */ }
        resolve();
      };
      s.onerror = function () { reject(new Error('script_load_failed')); };
      document.head.appendChild(s);
    });
  }

  function whenReady(check, attempts, delayMs) {
    return new Promise(function (resolve) {
      var left = attempts || 20;
      var wait = delayMs || 50;
      function tick() {
        if (check()) {
          resolve(true);
          return;
        }
        left -= 1;
        if (left <= 0) {
          resolve(false);
          return;
        }
        setTimeout(tick, wait);
      }
      tick();
    });
  }

  function ensurePromptRoot(cfg) {
    var root = document.querySelector('[data-w-component="social-login-quick-prompt"]');
    if (!root) {
      root = document.createElement('div');
      root.hidden = true;
      root.setAttribute('data-w-component', 'social-login-quick-prompt');
      root.setAttribute('data-social-quick', '1');
      root.setAttribute('data-testid', 'social-login-quick-prompt');
      (document.body || document.documentElement).appendChild(root);
    }
    if (cfg && typeof cfg === 'object') {
      var script = root.querySelector('script[type="application/json"][data-social-quick-config]');
      if (!script) {
        script = document.createElement('script');
        script.type = 'application/json';
        script.setAttribute('data-social-quick-config', '');
        root.appendChild(script);
      }
      try {
        script.textContent = JSON.stringify(cfg);
      } catch (e) { /* ignore */ }
    }
    return root;
  }

  function init(root, presetCfg, options) {
    var opts = options || {};
    var cfg = presetCfg || parseBootstrap(root);
    if (!cfg) {
      return;
    }
    // Prefer live account.current unless the caller (account JS) already gated guest.
    function startPrompt() {
      if (window.__welineSocialQuickBooted && !opts.force) {
        revealVisibleFallback();
        return;
      }
      // Force CTA: allow a second pass and re-open a dismissed chooser.
      if (opts.force) {
        try { window.__welineSocialQuickBooted = false; } catch (_rf) { /* ignore */ }
      }
      window.__welineSocialQuickBooted = true;

      var settled = false;
      var returnUrl = resolveReturnUrl(cfg);
      var googlePromptReason = '';
      hydrateAuthReturnTargets(returnUrl);
      var endpoints = cfg.endpoints || {};

      function markSettled() {
        settled = true;
        try {
          var bar = document.querySelector('[data-w-social-quick-fallback-ui]');
          if (bar) {
            bar.hidden = true;
          }
        } catch (eHide) { /* ignore */ }
      }

      function finishGoogle(credential) {
        if (settled || !credential) return;
        markSettled();
        postForm(endpoints.google, {
          credential: credential,
          return_url: returnUrl || currentStorefrontPath()
        }).then(function (data) {
          if (data && data.ok && data.redirect) {
            go(data.redirect, returnUrl || currentStorefrontPath());
            return;
          }
          settled = false;
          maybeFacebook();
        }).catch(function () {
          settled = false;
          maybeFacebook();
        });
      }

      function finishFacebook(accessToken) {
        if (settled || !accessToken) return;
        markSettled();
        root.setAttribute('data-social-quick-status', 'facebook_connected');
        postForm(endpoints.facebook, {
          access_token: accessToken,
          return_url: returnUrl || currentStorefrontPath()
        }).then(function (data) {
          if (data && data.ok && data.redirect) {
            go(data.redirect, returnUrl || currentStorefrontPath());
          }
        }).catch(function () { /* keep logo fallback */ });
      }

      function takeFacebookAuth(response) {
        var token = response
          && response.authResponse
          && response.authResponse.accessToken;
        if (token) {
          finishFacebook(token);
        }
      }

      function maybeFacebook() {
        // Legacy no-op: chooser UI only — do not open native FedCM chips.
        if (settled) return;
        showVisibleFallback(googlePromptReason || 'chooser_only');
      }

      function ensureFallbackStyles() {
        if (document.getElementById('weline-social-quick-fallback-style')) {
          return;
        }
        var style = document.createElement('style');
        style.id = 'weline-social-quick-fallback-style';
        style.textContent = [
          /* 面板走水墨/主题 Token；Google/Facebook 钮保留官方识别色（OAuth 约定） */
          '.weline-social-quick-bar{position:fixed;z-index:2147483000;right:var(--weline-space-4,16px);bottom:var(--weline-space-4,16px);',
          'box-sizing:border-box;width:min(280px,calc(100vw - 32px));',
          'background:var(--color-bg-dark,var(--weline-chrome-bg-dark,#1f2124));',
          'color:var(--color-text-on-dark,var(--color-text-light,#f7f4ef));',
          'border:1px solid var(--color-border-strong,rgba(212,207,197,.28));',
          'border-radius:var(--weline-radius-lg,12px);',
          'box-shadow:var(--weline-theme-shadow-lg,0 12px 28px rgba(28,28,28,.22));',
          'padding:var(--weline-space-3,12px);',
          'font:600 13px/1.35 var(--weline-layout-font-family-body,system-ui,-apple-system,Segoe UI,sans-serif)}',
          '.weline-social-quick-bar[hidden]{display:none!important}',
          '.weline-social-quick-bar__title{margin:0 32px 10px 2px;font-weight:600;letter-spacing:.01em;',
          'color:var(--color-text-on-dark,inherit)}',
          '.weline-social-quick-bar__actions{display:flex;flex-direction:column;gap:var(--w-social-quick-actions-gap,8px);width:100%;align-items:stretch}',
          '.weline-social-quick-bar__btn{appearance:none;display:flex;align-items:center;justify-content:flex-start;',
          'gap:12px;width:100%;box-sizing:border-box;',
          'min-height:var(--w-social-quick-btn-min-height,2.75rem);',
          'padding:var(--w-social-quick-btn-padding-block,.625rem) var(--w-social-quick-btn-padding-inline,.875rem);',
          'border-radius:var(--weline-radius-md,10px);',
          'cursor:pointer;font-size:var(--w-social-quick-btn-font-size,.875rem);line-height:1.2;text-align:left}',
          '.weline-social-quick-bar__btn-icon{flex:0 0 var(--w-social-quick-icon-size,1.25rem);',
          'width:var(--w-social-quick-icon-size,1.25rem);height:var(--w-social-quick-icon-size,1.25rem);display:inline-flex;',
          'align-items:center;justify-content:center}',
          '.weline-social-quick-bar__btn-icon svg{width:var(--w-social-quick-icon-size,1.25rem);',
          'height:var(--w-social-quick-icon-size,1.25rem);display:block}',
          '.weline-social-quick-bar__btn-label{flex:1 1 auto;min-width:0}',
          '.weline-social-quick-bar__btn--google{background:var(--color-bg-primary,#fffefa);color:var(--color-text,#1c1c1c);',
          'border:1px solid var(--color-border-default,#d4cfc5)}',
          '.weline-social-quick-bar__btn--google:hover{background:var(--color-surface-hover,#f0ebe3)}',
          /* 2026-10-30 无障碍：官方 Facebook 蓝 #1877f2 压白字实测仅 4.23:1，低于正文 4.5:1 门槛。
             保留「品牌蓝」识别感，但把底色压深到 #12529e（7.70:1）；hover 用 #1565d8（5.41:1），
             两者都在门槛之上，不再用 filter:brightness() 以免悬停时跌破阈值。 */
          '.weline-social-quick-bar__btn--facebook{background:#12529e;color:#fff;border:1px solid #12529e}',
          '.weline-social-quick-bar__btn--facebook:hover{background:#1565d8;border-color:#1565d8}',
          '.weline-social-quick-bar__close{position:absolute;top:8px;right:8px;width:28px;height:28px;border:0;',
          'border-radius:var(--weline-radius-sm,6px);background:transparent;',
          'color:var(--color-text-on-dark-muted,#d4cfc5);cursor:pointer;font-size:18px;line-height:1}',
          '.weline-social-quick-bar__close:hover{color:var(--color-text-on-dark,#f7f4ef);background:rgba(255,255,255,.08)}',
          '@media (max-width:640px){.weline-social-quick-bar{left:12px;right:12px;bottom:12px;width:auto}}',
          '.weline-social-quick-inline{box-sizing:border-box;width:100%;',
          'background:var(--color-bg-secondary,var(--weline-theme-surface-subtle,#ede9e1));',
          'color:var(--color-text-primary,var(--weline-theme-text,#1c1c1c));',
          'border:1px solid var(--color-border-light,var(--weline-theme-border-color,#e8e4dc));',
          'border-radius:var(--weline-theme-radius-md,10px);padding:12px;',
          'font:600 13px/1.35 var(--weline-layout-font-family-body,system-ui,-apple-system,Segoe UI,sans-serif)}',
          '.weline-social-quick-inline--flush{background:transparent;border:0;border-radius:0;padding:0;',
          'box-shadow:none}',
          '.weline-social-quick-inline__title{margin:0 0 10px;font-weight:700;',
          'color:var(--color-text-primary,inherit)}',
          '.weline-social-quick-inline .weline-social-quick-bar__actions{display:flex;',
          'flex-direction:column;gap:var(--w-social-quick-actions-gap,8px);width:100%;align-items:stretch}'
        ].join('');
        document.head.appendChild(style);
      }

      function resolveOauthStart(provider) {
        return resolveProviderOauthStart(cfg, provider, returnUrl || currentStorefrontPath());
      }

      function providerIconSvg(kind) {
        if (kind === 'google') {
          return '<svg viewBox="0 0 24 24" width="20" height="20" focusable="false" aria-hidden="true">'
            + '<path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"/>'
            + '<path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/>'
            + '<path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z"/>'
            + '<path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z"/>'
            + '</svg>';
        }
        // White glyph so it stays visible on the Facebook blue fill.
        return '<svg viewBox="0 0 24 24" width="20" height="20" focusable="false" aria-hidden="true">'
          + '<path fill="#fff" d="M24 12.073C24 5.405 18.627 0 12 0S0 5.405 0 12.073C0 18.1 4.388 23.094 10.125 24v-8.437H7.078v-3.49h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.49h-2.796V24C19.612 23.094 24 18.1 24 12.073z"/>'
          + '</svg>';
      }

      function providerButtonHtml(kind, label) {
        return '<button type="button" class="weline-social-quick-bar__btn weline-social-quick-bar__btn--'
          + kind + '" data-w-social-quick-' + (kind === 'google' ? 'google' : 'fb') + '-btn'
          + ' data-provider="' + kind + '">'
          + '<span class="weline-social-quick-bar__btn-icon">' + providerIconSvg(kind) + '</span>'
          + '<span class="weline-social-quick-bar__btn-label">' + label + '</span>'
          + '</button>';
      }

      /**
       * Explicit isomorphic chooser: matching icon+label buttons (no GSI renderButton).
       * Both providers use the same OAuth start URL as login-page Logos.
       */
      function showVisibleFallback(reason, ignorePending) {
        if (settled) return;
        var existingBar = document.querySelector('[data-w-social-quick-fallback-ui]');
        if (!opts.force && floatingSuppressedByMount()) {
          // An inline mount already owns the chooser — never stack the bar.
          if (existingBar) {
            existingBar.hidden = true;
          }
          return;
        }
        if (!ignorePending && !opts.force && !existingBar && floatingPendingByMount()) {
          // Async owner mount still in flight (global-region fragment or
          // pending host): wait it out, then re-decide — creating the bar now
          // would flash a second chooser until the inline mount lands.
          deferFallbackUntilMountSettles(reason);
          return;
        }
        if (existingBar) {
          // Explicit CTA (e.g. B2B「本页登录」) must re-open a dismissed chooser.
          existingBar.hidden = false;
          return;
        }
        ensureFallbackStyles();
        var bar = document.createElement('div');
        bar.className = 'weline-social-quick-bar';
        bar.setAttribute('data-w-social-quick-fallback-ui', '1');
        bar.setAttribute('data-testid', 'social-login-quick-fallback');
        bar.setAttribute('role', 'dialog');
        bar.setAttribute('aria-label', i18nLabel(cfg, 'title', '快捷登录'));
        var title = i18nLabel(cfg, 'title', '快捷登录');
        var closeLabel = i18nLabel(cfg, 'close', '关闭');
        var actions = '';
        if (cfg.google && cfg.google.client_id) {
          actions += providerButtonHtml('google', i18nLabel(cfg, 'google', '使用 Google 登录'));
        }
        if (cfg.facebook && cfg.facebook.app_id) {
          actions += providerButtonHtml('facebook', i18nLabel(cfg, 'facebook', '使用 Facebook 登录'));
        }
        bar.innerHTML = ''
          + '<button type="button" class="weline-social-quick-bar__close" data-w-social-quick-dismiss aria-label="'
          + closeLabel + '">&times;</button>'
          + '<p class="weline-social-quick-bar__title">' + title + '</p>'
          + '<div class="weline-social-quick-bar__actions">' + actions + '</div>';
        (document.body || document.documentElement).appendChild(bar);
        root.setAttribute(
          'data-social-quick-status',
          (googlePromptReason || reason || 'fallback') + ';visible_fallback'
        );

        var closeBtn = bar.querySelector('[data-w-social-quick-dismiss]');
        if (closeBtn) {
          closeBtn.addEventListener('click', function () {
            bar.hidden = true;
            root.setAttribute('data-social-quick-status', 'fallback_dismissed');
          });
        }

        bar.querySelectorAll('[data-provider]').forEach(function (btn) {
          btn.addEventListener('click', function () {
            var provider = String(btn.getAttribute('data-provider') || '').trim();
            if (!provider) return;
            window.location.href = resolveOauthStart(provider);
          });
        });
      }

      var deferredFallbackTimer = null;

      function deferFallbackUntilMountSettles(reason) {
        if (deferredFallbackTimer) {
          return;
        }
        var tries = 0;
        deferredFallbackTimer = setInterval(function () {
          tries += 1;
          if (settled) {
            clearInterval(deferredFallbackTimer);
            deferredFallbackTimer = null;
            return;
          }
          if (tries > 80) {
            // Mount never settled (~20s): hydration is dead — fall through and
            // let the bar stand in as the only chooser rather than wait forever.
            clearInterval(deferredFallbackTimer);
            deferredFallbackTimer = null;
            showVisibleFallback(reason, true);
            return;
          }
          if (floatingPendingByMount()) {
            return;
          }
          clearInterval(deferredFallbackTimer);
          deferredFallbackTimer = null;
          showVisibleFallback(reason);
        }, 250);
      }

      function prepareGoogleClient(done) {
        if (!cfg.google || !cfg.google.client_id) {
          done(false);
          return;
        }
        loadScript('https://accounts.google.com/gsi/client', 'google-gsi-client').then(function () {
          return whenReady(function () {
            return !!(window.google && window.google.accounts && window.google.accounts.id);
          }, 40, 50);
        }).then(function (ready) {
          if (!ready || settled) {
            done(false);
            return;
          }
          try {
            window.google.accounts.id.initialize({
              client_id: String(cfg.google.client_id),
              callback: function (response) {
                finishGoogle(response && response.credential);
              },
              auto_select: false,
              cancel_on_tap_outside: true,
              context: 'signin',
              // Never call prompt() — that flashes a top-corner One Tap beside our bar.
              use_fedcm_for_prompt: false
            });
            try {
              if (window.google.accounts.id.cancel) {
                window.google.accounts.id.cancel();
              }
            } catch (eCancel) { /* ignore */ }
            done(true);
          } catch (eInit) {
            done(false);
          }
        }).catch(function () {
          done(false);
        });
      }

      /**
       * Single storefront chooser: bottom-right bar only.
       * Native Google One Tap / Facebook FedCM autoPrompt are disabled here —
       * they flash in the top corner and stack with the bar.
       */
      /**
       * Single storefront chooser: bottom-right bar only.
       * Native Google One Tap / Facebook FedCM autoPrompt are disabled here —
       * they flash in the top corner and stack with the bar.
       */
      function startChooserOnly() {
        if (settled) return;
        // Login/register already render Logo OAuth buttons — do not stack another chooser.
        if (document.querySelector('[data-w-component="account-social-login"]')) {
          root.setAttribute('data-social-quick-status', 'suppressed_login_widget');
          return;
        }
        // Custom isomorphic buttons — no GSI renderButton wait.
        showVisibleFallback('chooser_only');
        root.setAttribute('data-social-quick-status', 'chooser_only');
      }

      startChooserOnly();
    }

    if (opts.skipLoginCheck) {
      startPrompt();
      return;
    }
    try {
      if (window.Weline && Weline.Account && typeof Weline.Account.checkFrontendUserLogin === 'function') {
        Weline.Account.checkFrontendUserLogin().then(function (status) {
          if (status && status.isLogin) {
            window.__welineSocialQuickBooted = true;
            return;
          }
          startPrompt();
        }).catch(function () {
          startPrompt();
        });
        return;
      }
    } catch (e) { /* fall through */ }
    startPrompt();
  }

  function startFromConfig(cfg, options) {
    var opts = options || {};
    var force = !!opts.force;
    var host = opts.host || null;
    if (host) {
      return mountIntoHost(host, cfg, opts);
    }
    if (window.__welineSocialQuickBooted && !force) {
      return false;
    }
    if (force) {
      try { window.__welineSocialQuickBooted = false; } catch (_f) { /* ignore */ }
    }
    if (!cfg || typeof cfg !== 'object') {
      return false;
    }
    if (cfg.logged_in) {
      window.__welineSocialQuickBooted = true;
      return false;
    }
    // Login/register already have Logo buttons — never stack the global chooser.
    if (document.querySelector('[data-w-component="account-social-login"]')) {
      window.__welineSocialQuickBooted = true;
      return false;
    }
    if (!(cfg.google && cfg.google.client_id) && !(cfg.facebook && cfg.facebook.app_id)) {
      return false;
    }
    var root = ensurePromptRoot(cfg);
    init(root, cfg, { skipLoginCheck: true, force: force });
    return true;
  }

  function revealVisibleFallback() {
    var bar = document.querySelector('[data-w-social-quick-fallback-ui]');
    if (!bar) {
      return false;
    }
    if (floatingSuppressedByMount()) {
      bar.hidden = true;
      return false;
    }
    bar.hidden = false;
    return true;
  }

  /** Customer-owned mount id — see doc/挂载面.md */
  var MOUNT_SOCIAL_QUICK = 'customer/social-quick';

  function hasProvider(cfg) {
    return !!(cfg && ((cfg.google && cfg.google.client_id) || (cfg.facebook && cfg.facebook.app_id)));
  }

  function resolveOauthUrl(cfg, provider) {
    return resolveProviderOauthStart(cfg, provider, resolveReturnUrl(cfg) || currentStorefrontPath());
  }

  function providerIconSvgStandalone(kind) {
    if (kind === 'google') {
      return '<svg viewBox="0 0 24 24" width="20" height="20" focusable="false" aria-hidden="true">'
        + '<path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"/>'
        + '<path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/>'
        + '<path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z"/>'
        + '<path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z"/>'
        + '</svg>';
    }
    return '<svg viewBox="0 0 24 24" width="20" height="20" focusable="false" aria-hidden="true">'
      + '<path fill="#fff" d="M24 12.073C24 5.405 18.627 0 12 0S0 5.405 0 12.073C0 18.1 4.388 23.094 10.125 24v-8.437H7.078v-3.49h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.49h-2.796V24C19.612 23.094 24 18.1 24 12.073z"/>'
      + '</svg>';
  }

  function providerButtonHtmlStandalone(kind, label) {
    return '<button type="button" class="weline-social-quick-bar__btn weline-social-quick-bar__btn--'
      + kind + '" data-w-social-quick-' + (kind === 'google' ? 'google' : 'fb') + '-btn'
      + ' data-provider="' + kind + '">'
      + '<span class="weline-social-quick-bar__btn-icon">' + providerIconSvgStandalone(kind) + '</span>'
      + '<span class="weline-social-quick-bar__btn-label">' + label + '</span>'
      + '</button>';
  }

  function ensureInlineStyles() {
    // Reuse floating stylesheet which also defines inline rules.
    var probe = document.createElement('div');
    try {
      // Trigger style injection via a no-op path: create temp floating styles by calling
      // ensureFallbackStyles through a throwaway init is heavy; inject id if missing.
      if (document.getElementById('weline-social-quick-fallback-style')) {
        return;
      }
      var style = document.createElement('style');
      style.id = 'weline-social-quick-fallback-style';
      style.textContent = [
        '.weline-social-quick-bar{position:fixed;z-index:2147483000;right:var(--weline-space-4,16px);bottom:var(--weline-space-4,16px);',
        'box-sizing:border-box;width:min(280px,calc(100vw - 32px));',
        'background:var(--color-bg-dark,var(--weline-chrome-bg-dark,#1f2124));',
        'color:var(--color-text-on-dark,var(--color-text-light,#f7f4ef));',
        'border:1px solid var(--color-border-strong,rgba(212,207,197,.28));',
        'border-radius:var(--weline-radius-lg,12px);',
        'box-shadow:var(--weline-theme-shadow-lg,0 12px 28px rgba(28,28,28,.22));',
        'padding:var(--weline-space-3,12px);',
        'font:600 13px/1.35 var(--weline-layout-font-family-body,system-ui,-apple-system,Segoe UI,sans-serif)}',
        '.weline-social-quick-bar[hidden]{display:none!important}',
        '.weline-social-quick-bar__title{margin:0 32px 10px 2px;font-weight:600;letter-spacing:.01em;',
        'color:var(--color-text-on-dark,inherit)}',
        '.weline-social-quick-bar__actions{display:flex;flex-direction:column;gap:8px;width:100%;align-items:stretch}',
        '.weline-social-quick-bar__btn{appearance:none;display:flex;align-items:center;justify-content:flex-start;',
        'gap:12px;width:100%;min-height:44px;box-sizing:border-box;',
        'border-radius:var(--weline-radius-md,10px);',
        'padding:10px 14px;cursor:pointer;font:600 14px/1.2 inherit;text-align:left}',
        '.weline-social-quick-bar__btn-icon{flex:0 0 20px;width:20px;height:20px;display:inline-flex;',
        'align-items:center;justify-content:center}',
        '.weline-social-quick-bar__btn-icon svg{width:20px;height:20px;display:block}',
        '.weline-social-quick-bar__btn-label{flex:1 1 auto;min-width:0}',
        '.weline-social-quick-bar__btn--google{background:var(--color-bg-primary,#fffefa);color:var(--color-text,#1c1c1c);',
        'border:1px solid var(--color-border-default,#d4cfc5)}',
        '.weline-social-quick-bar__btn--google:hover{background:var(--color-surface-hover,#f0ebe3)}',
        /* 2026-10-30 无障碍：同 :504 的判定——官方 Facebook 蓝 #1877f2 压白字 4.23:1 不达标。
           底色压深到 #12529e（7.70:1），hover #1565d8（5.41:1）。 */
        '.weline-social-quick-bar__btn--facebook{background:#12529e;color:#fff;border:1px solid #12529e}',
        '.weline-social-quick-bar__btn--facebook:hover{background:#1565d8;border-color:#1565d8}',
        '.weline-social-quick-inline{box-sizing:border-box;width:100%;',
        'background:var(--color-bg-secondary,var(--weline-theme-surface-subtle,#ede9e1));',
        'color:var(--color-text-primary,var(--weline-theme-text,#1c1c1c));',
        'border:1px solid var(--color-border-light,var(--weline-theme-border-color,#e8e4dc));',
        'border-radius:var(--weline-theme-radius-md,10px);padding:12px;',
        'font:600 13px/1.35 var(--weline-layout-font-family-body,system-ui,-apple-system,Segoe UI,sans-serif)}',
        '.weline-social-quick-inline--flush{background:transparent;border:0;border-radius:0;padding:0;',
        'box-shadow:none}',
        '.weline-social-quick-inline__title{margin:0 0 10px;font-weight:700}',
        '.weline-social-quick-inline .weline-social-quick-bar__actions{display:flex;flex-direction:column;gap:8px}'
      ].join('');
      document.head.appendChild(style);
    } catch (eStyle) { /* ignore */ }
    try { probe.remove(); } catch (eRem) { /* ignore */ }
  }

  function hostIsCollapsedMode(host) {
    return !!(host && host.getAttribute && host.getAttribute('data-weline-mount-collapsed') === '1');
  }

  function floatingSuppressedByMount() {
    var suppress = false;
    document.querySelectorAll('[data-weline-mount="' + MOUNT_SOCIAL_QUICK + '"]').forEach(function (host) {
      if (suppress) {
        return;
      }
      if (host.getAttribute('data-weline-mount-suppress-floating') !== '1') {
        return;
      }
      if (host.getAttribute('data-weline-mount-state') !== 'ready') {
        return;
      }
      // Collapsed-mode hosts stay visually hidden until the user triggers them,
      // but they still own the chooser — never let the floating bar stack.
      if (host.hidden && !hostIsCollapsedMode(host)) {
        return;
      }
      var drawer = host.closest('[data-w-component="drawer"], [data-b2b-apply-drawer]');
      if (drawer && (drawer.hidden || drawer.getAttribute('data-state') === 'closed'
        || drawer.getAttribute('aria-hidden') === 'true')) {
        return;
      }
      suppress = true;
    });
    return suppress;
  }

  /**
   * Owner mount not decided yet: an async global region is still fetching a
   * suppress-mount host (e.g. base.body_end.marketing.03-quick-login) or a
   * hydrated host is still at mount-state "pending". While pending, the
   * floating bar must neither stack a second chooser nor be skipped forever —
   * {@see showVisibleFallback} defers and re-decides once settled.
   */
  function floatingPendingByMount() {
    if (document.querySelector('[data-global-region-async*="quick-login"]')) {
      return true;
    }
    var pending = false;
    document.querySelectorAll('[data-weline-mount="' + MOUNT_SOCIAL_QUICK + '"]').forEach(function (host) {
      if (host.getAttribute('data-weline-mount-suppress-floating') === '1'
        && host.getAttribute('data-weline-mount-state') === 'pending') {
        pending = true;
      }
    });
    return pending;
  }

  function syncFloatingVisibility() {
    // Multiple owner mounts can each attach an inline chooser (the same async
    // global region delivered into two slots, or a fragment applied twice).
    // Keep the first shown non-drawer card and collapse the rest.
    var inlineCards = Array.prototype.slice.call(
      document.querySelectorAll('[data-w-social-quick-inline-ui]')
    ).filter(function (card) {
      return !card.closest('[data-b2b-apply-drawer], [data-w-component="drawer"]');
    });
    if (inlineCards.length > 1) {
      var keepCard = null;
      inlineCards.forEach(function (card) {
        if (keepCard) {
          return;
        }
        var hidden = false;
        for (var n = card; n && n !== document.body; n = n.parentElement) {
          if (n.hidden || (n.nodeType === 1 && getComputedStyle(n).display === 'none')) {
            hidden = true;
            break;
          }
        }
        if (!hidden) {
          keepCard = card;
        }
      });
      if (!keepCard) {
        keepCard = inlineCards[0];
      }
      inlineCards.forEach(function (card) {
        if (card === keepCard) {
          return;
        }
        var dupHost = card.closest('[data-weline-mount="' + MOUNT_SOCIAL_QUICK + '"]');
        if (dupHost) {
          dupHost.innerHTML = '';
          dupHost.setAttribute('data-weline-mount-state', 'empty');
        } else if (card.parentElement) {
          card.parentElement.removeChild(card);
        }
      });
    }
    var suppress = floatingSuppressedByMount();
    var bar = document.querySelector('[data-w-social-quick-fallback-ui]');
    if (!bar) {
      return;
    }
    if (suppress) {
      bar.setAttribute('data-w-social-quick-suppressed-by-mount', '1');
      bar.hidden = true;
    } else if (bar.getAttribute('data-w-social-quick-suppressed-by-mount') === '1') {
      bar.removeAttribute('data-w-social-quick-suppressed-by-mount');
      // Do not auto-unhide if user dismissed; leave hidden unless status not dismissed.
      var root = document.querySelector('[data-w-component="social-login-quick-prompt"]');
      var status = root && root.getAttribute('data-social-quick-status');
      if (status !== 'fallback_dismissed') {
        bar.hidden = false;
      }
    }
  }

  function bindProviderClicks(container, cfg) {
    container.querySelectorAll('[data-provider]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var provider = String(btn.getAttribute('data-provider') || '').trim();
        if (!provider) return;
        window.location.href = resolveOauthUrl(cfg, provider);
      });
    });
  }

  /**
   * Mount customer/social-quick into a declarative host.
   * Host must declare data-weline-mount="customer/social-quick".
   */
  function mountIntoHost(host, cfg, options) {
    var opts = options || {};
    if (!host || !(host.getAttribute)) {
      return false;
    }
    if (String(host.getAttribute('data-weline-mount') || '') !== MOUNT_SOCIAL_QUICK) {
      return false;
    }
    if (document.querySelector('[data-w-component="account-social-login"]')) {
      host.setAttribute('data-weline-mount-state', 'empty');
      host.innerHTML = '';
      syncFloatingVisibility();
      return false;
    }
    if (!cfg || typeof cfg !== 'object' || cfg.logged_in) {
      host.setAttribute('data-weline-mount-state', 'empty');
      host.innerHTML = '';
      syncFloatingVisibility();
      return false;
    }
    if (!hasProvider(cfg)) {
      host.setAttribute('data-weline-mount-state', 'empty');
      host.innerHTML = '';
      syncFloatingVisibility();
      return false;
    }
    if (!opts.force
      && host.getAttribute('data-weline-mount-state') === 'ready'
      && host.querySelector('[data-provider]')) {
      syncFloatingVisibility();
      return true;
    }
    ensureInlineStyles();
    ensurePromptRoot(cfg);
    hydrateAuthReturnTargets(resolveReturnUrl(cfg));
    var actions = '';
    if (cfg.google && cfg.google.client_id) {
      actions += providerButtonHtmlStandalone('google', i18nLabel(cfg, 'google', '使用 Google 登录'));
    }
    if (cfg.facebook && cfg.facebook.app_id) {
      actions += providerButtonHtmlStandalone('facebook', i18nLabel(cfg, 'facebook', '使用 Facebook 登录'));
    }
    var shell = document.createElement('div');
    shell.className = 'weline-social-quick-inline';
    shell.setAttribute('data-w-social-quick-inline-ui', '1');
    shell.setAttribute('data-testid', 'customer-social-quick-inline');
    // Nested login-panel already shows「快捷登录」— skip duplicate title for inline hosts.
    var skipTitle = host.getAttribute('data-weline-mount-variant') === 'inline'
      || !!host.closest('[data-weline-login-panel]');
    if (skipTitle) {
      shell.className += ' weline-social-quick-inline--flush';
    }
    shell.innerHTML = (skipTitle ? '' : '<p class="weline-social-quick-inline__title">'
      + i18nLabel(cfg, 'title', '快捷登录') + '</p>')
      + '<div class="weline-social-quick-bar__actions">' + actions + '</div>';
    host.innerHTML = '';
    host.appendChild(shell);
    bindProviderClicks(shell, cfg);
    host.setAttribute('data-weline-mount-state', 'ready');
    syncFloatingVisibility();
    return true;
  }

  function hostIsActivatable(host, force) {
    if (!host) {
      return false;
    }
    if (String(host.getAttribute('data-weline-mount') || '') !== MOUNT_SOCIAL_QUICK) {
      return false;
    }
    if (!force) {
      // Collapsed-mode hosts mount while visually hidden — the panel is ready
      // behind the scenes and revealed only when the user clicks the account icon.
      if (host.hidden && !hostIsCollapsedMode(host)) {
        return false;
      }
      var drawer = host.closest('[data-w-component="drawer"], [data-b2b-apply-drawer]');
      if (drawer && (drawer.hidden || drawer.getAttribute('data-state') === 'closed'
        || drawer.getAttribute('aria-hidden') === 'true')) {
        return false;
      }
      if (host.getAttribute('data-weline-mount-state') === 'ready'
        && host.querySelector('[data-provider]')) {
        return false;
      }
    }
    return true;
  }

  function listMountHosts(force) {
    var nodes = document.querySelectorAll('[data-weline-mount="' + MOUNT_SOCIAL_QUICK + '"]');
    var out = [];
    nodes.forEach(function (host) {
      if (hostIsActivatable(host, !!force)) {
        out.push(host);
      }
    });
    return out;
  }

  /**
   * Scan declarative hosts owned by this module (customer/social-quick only).
   * Returns host elements that need Account bootstrap + mount.
   */
  function scanMountHosts(options) {
    var opts = options || {};
    syncFloatingVisibility();
    return listMountHosts(!!opts.force);
  }

  function bootFromDom() {
    if (window.__welineSocialQuickBooted) {
      var revealed = revealVisibleFallback();
      if (revealed) {
        return;
      }
    }
    var root = document.querySelector('[data-w-component="social-login-quick-prompt"]')
      || document.querySelector('[data-w-component="account-social-login"][data-social-quick]')
      || document.querySelector('[data-social-quick]');
    if (root) {
      init(root);
    }
  }

  var api = {
    MOUNT_SOCIAL_QUICK: MOUNT_SOCIAL_QUICK,
    start: startFromConfig,
    boot: bootFromDom,
    reveal: revealVisibleFallback,
    mount: mountIntoHost,
    scanMountHosts: scanMountHosts,
    syncFloatingVisibility: syncFloatingVisibility,
    ensureRoot: ensurePromptRoot,
    __supportsVisibleFallback: true
  };
  window.WelineSocialQuick = api;

  /**
   * Collapsed-mode trigger wiring: the floating quick-login host starts hidden
   * in SSR and is revealed only when the user clicks the header account icon.
   * Handles: click toggle, click-outside dismiss, ESC dismiss, basic focus trap.
   * Logged-in users never see the panel — mount logic empties the host for them.
   */
  var collapsedTriggerState = {
    lastTrigger: null,
    bound: false
  };

  function firstCollapsedHost() {
    var hosts = document.querySelectorAll('[data-weline-mount="' + MOUNT_SOCIAL_QUICK + '"][data-weline-mount-collapsed="1"]');
    return hosts.length ? hosts[0] : null;
  }

  function collapsedHostHasPanel(host) {
    // Only reveal when the host actually carries provider buttons; logged-in
    // users get an empty host and the click should fall through to /customer/account.
    return !!(host && host.querySelector('[data-provider]'));
  }

  function revealCollapsedHost(host, trigger) {
    if (!host) {
      return;
    }
    host.hidden = false;
    host.setAttribute('data-weline-collapsed-open', '1');
    collapsedTriggerState.lastTrigger = trigger || null;
    try {
      var firstBtn = host.querySelector('button[data-provider], button');
      if (firstBtn && typeof firstBtn.focus === 'function') {
        firstBtn.focus({ preventScroll: true });
      }
    } catch (eFocus) { /* ignore */ }
    try { syncFloatingVisibility(); } catch (eSync) { /* ignore */ }
  }

  function dismissCollapsedHost(host, opts) {
    if (!host) {
      return;
    }
    var options = opts || {};
    host.hidden = true;
    host.removeAttribute('data-weline-collapsed-open');
    if (options.restoreFocus && collapsedTriggerState.lastTrigger
      && typeof collapsedTriggerState.lastTrigger.focus === 'function') {
      try {
        collapsedTriggerState.lastTrigger.focus({ preventScroll: true });
      } catch (eF) { /* ignore */ }
    }
    try { syncFloatingVisibility(); } catch (eSync2) { /* ignore */ }
  }

  function bindCollapsedTrigger() {
    if (collapsedTriggerState.bound) {
      return;
    }
    collapsedTriggerState.bound = true;

    document.addEventListener('click', function (event) {
      var host = firstCollapsedHost();
      if (!host) {
        return;
      }
      var target = event.target;
      if (!(target instanceof Element)) {
        return;
      }
      // Toggle: click on the header account icon
      var triggerEl = target.closest('[data-w-header-account="1"]');
      if (triggerEl) {
        if (!collapsedHostHasPanel(host)) {
          return; // fall through to /customer/account navigation
        }
        // Panel exists for guests — intercept so we toggle instead of navigating away.
        event.preventDefault();
        event.stopPropagation();
        if (host.hidden) {
          revealCollapsedHost(host, triggerEl);
        } else {
          dismissCollapsedHost(host, { restoreFocus: true });
        }
        return;
      }
      // Click-outside dismiss: only when open, and not clicking inside the panel
      if (!host.hidden) {
        if (host.contains(target)) {
          return;
        }
        dismissCollapsedHost(host, { restoreFocus: false });
      }
    }, true);

    document.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape' && event.key !== 'Esc') {
        return;
      }
      var host = firstCollapsedHost();
      if (!host || host.hidden) {
        return;
      }
      dismissCollapsedHost(host, { restoreFocus: true });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bindCollapsedTrigger);
  } else {
    bindCollapsedTrigger();
  }

  // Login-page widget may still embed a bootstrap root; skip auto-boot when
  // account JS owns the global guest prompt (header present).
  if (!document.querySelector('[data-w-header-account="1"]')) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', bootFromDom);
    } else {
      bootFromDom();
    }
  }

  document.addEventListener('weline:mount:scan', function () {
    try { syncFloatingVisibility(); } catch (eScan) { /* ignore */ }
  });
  document.addEventListener('weline:mount:ready', function (event) {
    var detail = (event && event.detail) || {};
    if (String(detail.surface || '') !== MOUNT_SOCIAL_QUICK) {
      return;
    }
    try { syncFloatingVisibility(); } catch (eReady) { /* ignore */ }
  });
})(window, document);
