/* Weline UI source: js/language-switcher.js */
function cookieNames(explicitWebsiteId = '') {
    const names = [];
    const add = (name) => {
        const value = String(name || '').trim();
        if (value && !names.includes(value)) names.push(value);
    };
    const websiteId = explicitWebsiteId || window.site?.website_id || window.site?.websiteId || '';
    if (String(websiteId) !== '') add(`WELINE_USER_LANG_w${websiteId}`);
    // Keep already-scoped site cookies in sync when panel is portaled / site id missing.
    String(document.cookie || '').split(';').forEach((part) => {
        const key = String(part.split('=')[0] || '').trim();
        if (/^WELINE_USER_LANG_w\d+$/.test(key)) add(key);
    });
    add('WELINE_USER_LANG');
    return names;
}

function expireCookieVariants(name) {
    const key = String(name || '').trim();
    if (!key) return;
    const past = 'Thu, 01 Jan 1970 00:00:00 GMT';
    const host = String(window.location.hostname || '').trim();
    // Clear host-only and Domain=host copies; Domain cookies are not overwritten by host-only writes.
    document.cookie = `${key}=;expires=${past};path=/;SameSite=Lax`;
    if (host) {
        document.cookie = `${key}=;expires=${past};path=/;domain=${host};SameSite=Lax`;
        if (!host.startsWith('.') && host.includes('.')) {
            document.cookie = `${key}=;expires=${past};path=/;domain=.${host};SameSite=Lax`;
        }
    }
}

function writeLanguagePreference(locale, websiteId = '') {
    try {
        localStorage.removeItem('weline_user_lang');
        localStorage.removeItem('api_doc_locale');
        localStorage.removeItem('WELINE_USER_LANG');
    } catch (_error) {
    }
    // Path-only language: expire legacy cookies; do not write a preference.
    void locale;
    cookieNames(websiteId).forEach((name) => {
        expireCookieVariants(name);
    });
}

function shortLocale(locale) {
    const parts = String(locale || '').replaceAll('-', '_').split('_');
    const language = String(parts[0] || '').toUpperCase();
    const region = String(parts[1] || '').toUpperCase();
    if (language === 'ZH') return region === 'HANT' ? 'TW' : 'ZH';
    return language.slice(0, 2);
}

const LOCALE_PATH_PATTERN = /^[a-z]{2}_[A-Za-z]{2,}(?:_[A-Z]{2})?$/i;
const CURRENCY_PATH_PATTERN = /^[A-Z]{3}$/;
/** Matches ThemeLivePreviewPathMount opaque bearer segment. */
const LIVE_PREVIEW_TOKEN_PATTERN = /^pv_(?:[A-Za-z0-9_-]{43}|[1-9][0-9]{0,18}_[0-9]{9,12}_[a-f0-9]{16})$/;

/**
 * Peel /~preview/{token}/… (and inverted /~site/…/~preview/{token}/…) from a pathname.
 * @returns {{token: string, path: string}}
 */
function peelLivePreviewPathMount(pathname) {
    const parts = String(pathname || '/')
        .split('/')
        .filter(Boolean);
    if (parts.length === 0) {
        return { token: '', path: '/' };
    }
    const previewIdx = parts.indexOf('~preview');
    if (previewIdx >= 0
        && parts[previewIdx + 1]
        && LIVE_PREVIEW_TOKEN_PATTERN.test(String(parts[previewIdx + 1]))
    ) {
        const token = String(parts[previewIdx + 1]);
        const after = parts.slice(previewIdx + 2);
        return {
            token,
            path: after.length === 0 ? '/' : `/${after.join('/')}`,
        };
    }
    return { token: '', path: String(pathname || '/') || '/' };
}

/**
 * Rebuild pathname with a new locale while keeping backend prefix / currency / page.
 * Backend chrome is cached across routes; option.href may point at a stale page
 * (e.g. /dev/tool/docs). Always prefer the live location when swapping language.
 *
 * Live preview: visible path must stay /~preview/{token}/… — never re-stack
 * data-website-mount (/~site/{code}) in front of the preview mount.
 */
function isBackendSwitchContext() {
    try {
        if (typeof document !== 'undefined'
            && String(document.documentElement?.getAttribute?.('data-w-area') || '').toLowerCase() === 'backend') {
            return true;
        }
    } catch (_error) {
    }
    const area = String(
        window.site?.area
        || window.Weline?.config?.area
        || window.__WelineThemeConfig?.area
        || '',
    ).toLowerCase();
    return area === 'backend';
}

function rebuildPathWithLocale(pathname, locale, websiteMount = '') {
    const targetLang = String(locale || '').trim();
    if (!targetLang || !LOCALE_PATH_PATTERN.test(targetLang)) {
        return String(pathname || '/') || '/';
    }
    const live = peelLivePreviewPathMount(pathname);
    const mount = live.token
        ? ''
        : String(websiteMount || '').replace(/^\/+|\/+$/g, '');
    const mountParts = mount === ''
        ? []
        : mount.split('/').filter(Boolean);
    const parts = String(live.path || '/')
        .split('/')
        .filter(Boolean);
    const remain = [];
    let currency = '';
    let index = 0;
    if (mountParts.length > 0
        && parts.length >= mountParts.length
        && mountParts.every((segment, i) => String(parts[i]).toLowerCase() === String(segment).toLowerCase())
    ) {
        index = mountParts.length;
    }
    for (; index < parts.length; index += 1) {
        const part = parts[index];
        if (LOCALE_PATH_PATTERN.test(part)) {
            continue;
        }
        if (CURRENCY_PATH_PATTERN.test(part) && currency === '') {
            currency = part.toUpperCase();
            continue;
        }
        if (part === '~preview' || part === '~site' || LIVE_PREVIEW_TOKEN_PATTERN.test(part)) {
            continue;
        }
        remain.push(part);
    }
    const out = [];
    if (mountParts.length > 0) {
        out.push(...mountParts);
    } else if (remain.length > 0 && isBackendSwitchContext()) {
        const maybeBackend = remain[0];
        // Opaque backend area key (e.g. 32-char random token). Only hoists in backend
        // area — storefront slugs like "fcdc-customization-oem" (21 chars) must never
        // be hoisted ahead of locale, which produced /{slug}/es_ES invalid URLs.
        if (/^[A-Za-z0-9_-]{16,}$/.test(maybeBackend)) {
            out.push(remain.shift());
        }
    }
    if (currency) {
        out.push(currency);
    }
    out.push(targetLang);
    out.push(...remain);
    const rebuilt = `/${out.join('/')}`;
    if (live.token) {
        return `/~preview/${live.token}${rebuilt === '/' ? '' : rebuilt}`;
    }
    return rebuilt;
}

function normalizeLangCode(value) {
    return String(value || '').trim().replace(/-/g, '_');
}

function sameLang(a, b) {
    const left = normalizeLangCode(a).toLowerCase();
    const right = normalizeLangCode(b).toLowerCase();
    return left !== '' && right !== '' && left === right;
}

function pathLocale(pathname) {
    for (const part of String(pathname || '/').split('/').filter(Boolean)) {
        if (LOCALE_PATH_PATTERN.test(part)) {
            return part;
        }
    }
    return '';
}

/**
 * Resolve navigation target for a language option.
 * Prefer window.urlWithLang (backend) / live pathname rebuild over option.href,
 * because chrome partial cache intentionally omits the route from its key.
 */
function resolveLanguageNavigationHref(locale, optionHref, websiteMount = '') {
    const lang = String(locale || '').trim();
    if (!lang) {
        return String(optionHref || '').trim();
    }

    let hrefFromRebuild = '';
    try {
        const rebuiltPath = rebuildPathWithLocale(window.location.pathname, lang, websiteMount);
        hrefFromRebuild = new URL(
            `${rebuiltPath}${window.location.search || ''}`,
            window.location.href,
        ).href;
    } catch (_error) {
    }

    let hrefFromUrlWithLang = '';
    try {
        if (typeof window.urlWithLang === 'function') {
            const built = String(window.urlWithLang(
                `${window.location.pathname}${window.location.search}`,
                lang,
            ) || '').trim();
            if (built) {
                hrefFromUrlWithLang = new URL(built, window.location.href).href;
            }
        }
    } catch (_error) {
    }

    const effectiveLang = pathLocale(window.location.pathname)
        || document.documentElement.getAttribute('data-lang')
        || '';
    const localeChanging = effectiveLang !== '' && !sameLang(effectiveLang, lang);

    if (hrefFromUrlWithLang && hrefFromRebuild && localeChanging) {
        try {
            const omittedPath = new URL(hrefFromUrlWithLang).pathname;
            const explicitPath = new URL(hrefFromRebuild).pathname;
            if (omittedPath !== explicitPath) {
                return hrefFromRebuild;
            }
        } catch (_error) {
        }
    }

    if (hrefFromUrlWithLang) {
        return hrefFromUrlWithLang;
    }
    if (hrefFromRebuild) {
        return hrefFromRebuild;
    }
    return String(optionHref || '').trim();
}

/**
 * Chrome partial cache reuses the topbar across routes, so option.href may still
 * point at an older page. Rewrite live options from the current location before
 * any click/default navigation can leave the page.
 */
/** Shared in-flight / resolved panel catalogs keyed by website|display|current. */
const panelCatalogPromises = new Map();
/** Fail closed: a hung Worker/API must not poison the shared promise map forever. */
const PANEL_CATALOG_TIMEOUT_MS = 18000;
/** Direct HTTP catalog gets its own budget so a slow origin cannot starve the QueryBin fallback. */
const PANEL_CATALOG_HTTP_TIMEOUT_MS = 10000;
/** Cross-page session cache avoids re-paying origin stalls on every navigation. */
const PANEL_CATALOG_SESSION_TTL_MS = 30 * 60 * 1000;

function panelCatalogCacheKey(root) {
    const websiteId = String(root?.dataset?.websiteId || '');
    const display = String(root?.dataset?.i18nDisplayLocale || '');
    const current = String(root?.dataset?.i18nCurrentLocale || '');
    return `${websiteId}|${display}|${current}`;
}

function readSessionCatalogHtml(key) {
    try {
        const raw = window.sessionStorage.getItem(`weline.i18n.switcher.v1:${key}`);
        if (!raw) return '';
        const parsed = JSON.parse(raw);
        if (!parsed || Date.now() - Number(parsed.t || 0) > PANEL_CATALOG_SESSION_TTL_MS) return '';
        return String(parsed.html || '');
    } catch (_error) {
        return '';
    }
}

function writeSessionCatalogHtml(key, html) {
    try {
        window.sessionStorage.setItem(`weline.i18n.switcher.v1:${key}`, JSON.stringify({ t: Date.now(), html }));
    } catch (_error) {
        // sessionStorage may be full or disabled; in-memory cache still applies.
    }
}

async function fetchLanguageSwitcherCatalogHtml(root) {
    const key = panelCatalogCacheKey(root);
    if (panelCatalogPromises.has(key)) {
        return panelCatalogPromises.get(key);
    }
    const cachedHtml = readSessionCatalogHtml(key);
    if (cachedHtml.trim()) {
        const cachedPromise = Promise.resolve(cachedHtml);
        panelCatalogPromises.set(key, cachedPromise);
        return cachedPromise;
    }
    const errorText = root.dataset.i18nPanelErrorText || 'Unable to load languages.';
    const promise = (async () => {
        let timer = 0;
        const timeout = new Promise((_, reject) => {
            timer = window.setTimeout(() => {
                reject(new Error(errorText));
            }, PANEL_CATALOG_TIMEOUT_MS);
        });
        try {
            return await Promise.race([
                (async () => {
                    /*
                     * 公开目录端点优先：语言目录是只读公共数据，
                     * 走 QueryBin 会给每个访客分配 Worker Session，
                     * 量大时出现「工作会话已达上限」。此端点可 HTTP 缓存、无需会话；
                     * 独立超时预算，避免慢 HTTP 把兜底通道一起拖死；失败时再回退到 QueryBin 资源。
                     */
                    const catalogUrl = String(root.getAttribute('data-i18n-catalog-url') || '').trim();
                    if (catalogUrl) {
                        const controller = typeof AbortController === 'function' ? new AbortController() : null;
                        const httpTimer = window.setTimeout(() => {
                            if (controller) controller.abort();
                        }, PANEL_CATALOG_HTTP_TIMEOUT_MS);
                        try {
                            const url = new URL(catalogUrl, window.location.origin);
                            const websiteId = Number(root.dataset.websiteId || 0) || 0;
                            if (websiteId > 0) url.searchParams.set('website_id', String(websiteId));
                            const display = String(root.dataset.i18nDisplayLocale || '').trim();
                            if (display) url.searchParams.set('display_locale_code', display);
                            const current = String(root.dataset.i18nCurrentLocale || '').trim();
                            if (current) url.searchParams.set('current', current);
                            const response = await fetch(url.toString(), {
                                credentials: 'same-origin',
                                headers: { Accept: 'application/json' },
                                ...(controller ? { signal: controller.signal } : {}),
                            });
                            if (response.ok) {
                                const payload = await response.json();
                                const html = String(payload?.data?.html || payload?.html || '');
                                if (html.trim()) {
                                    writeSessionCatalogHtml(key, html);
                                    return html;
                                }
                            }
                        } catch (_catalogError) {
                            // fall through to QueryBin
                        } finally {
                            window.clearTimeout(httpTimer);
                        }
                    }
                    if (typeof window.Weline?.load === 'function') {
                        await window.Weline.load('api');
                    }
                    const resource = await Promise.resolve(window.Weline?.Api?.resource?.('i18n'));
                    if (!resource?.getLanguageSwitcherCatalog) {
                        throw new Error('Weline.Api i18n catalog unavailable.');
                    }
                    const result = await resource.getLanguageSwitcherCatalog({
                        website_id: Number(root.dataset.websiteId || 0) || 0,
                        display_locale_code: String(root.dataset.i18nDisplayLocale || '').trim(),
                        current: String(root.dataset.i18nCurrentLocale || '').trim(),
                    });
                    const html = String(result?.html || result?.data?.html || '');
                    if (!html.trim()) {
                        throw new Error(errorText);
                    }
                    writeSessionCatalogHtml(key, html);
                    return html;
                })(),
                timeout,
            ]);
        } finally {
            if (timer) {
                window.clearTimeout(timer);
            }
        }
    })();
    panelCatalogPromises.set(key, promise);
    try {
        return await promise;
    } catch (error) {
        panelCatalogPromises.delete(key);
        throw error;
    }
}

function shouldShowFlags(root) {
    if (!(root instanceof HTMLElement)) return true;
    return String(root.getAttribute('data-i18n-show-flag') || '1').trim() !== '0';
}

function normalizeMetaLocaleCode(hreflang) {
    const raw = String(hreflang || '').trim().toLowerCase();
    if (!raw || raw === 'x-default' || raw.includes('*')) return '';
    const parts = raw.split('-').filter(Boolean);
    if (!parts.length || !/^[a-z]{2,3}$/.test(parts[0])) return '';
    const normalized = [parts[0]];
    for (let i = 1; i < parts.length; i += 1) {
        const part = parts[i];
        if (part.length === 4 && /^[a-z]{4}$/.test(part)) {
            normalized.push(part[0].toUpperCase() + part.slice(1));
        } else if (/^[a-z]{2}$|^[a-z]{3}$/.test(part) && (i === parts.length - 1 || part.length === 2)) {
            normalized.push(part.toUpperCase());
        } else if (/^\d{3}$/.test(part)) {
            normalized.push(part);
        } else {
            return '';
        }
    }
    return normalized.join('_');
}

function metaLocaleCountryCode(localeCode) {
    const parts = normalizeLangCode(localeCode).split('_').filter(Boolean);
    // Only explicit region segments after language (skip script names like Hans/Hant).
    const regions = parts.slice(1).filter((part) => /^[A-Z]{2}$/.test(part));
    return regions.length ? regions[regions.length - 1].toLowerCase() : '';
}

function safeDisplayOf(names, bcp47, fallback) {
    if (!names) return fallback;
    try {
        const value = String(names.of(bcp47) || '').trim();
        return value || fallback;
    } catch (_error) {
        return fallback;
    }
}

/**
 * Read language codes + per-language page URLs from <head>
 * <link rel="alternate" hreflang="..."> (rendered by Seo HeadRenderer).
 * Zero network — this is the primary panel source; API is fallback only.
 */
function readMetaAlternateLanguages(root) {
    const links = Array.from(document.querySelectorAll('link[rel~="alternate"][hreflang]'));
    const rawDisplayLocale = String(
        root?.dataset?.i18nDisplayLocale
        || document.documentElement?.getAttribute?.('lang')
        || 'en',
    ).trim();
    // Intl.DisplayNames requires BCP-47 tags (zh-Hans-CN), not internal zh_Hans_CN.
    const displayLocale = rawDisplayLocale.replace(/_/g, '-');
    const canIntl = typeof Intl !== 'undefined' && typeof Intl.DisplayNames === 'function';
    let displayNames = null;
    let regionNames = null;
    if (canIntl) {
        try { displayNames = new Intl.DisplayNames([displayLocale], { type: 'language' }); } catch (_error) {}
        try { regionNames = new Intl.DisplayNames([displayLocale], { type: 'region' }); } catch (_error) {}
    }
    const selfNamesCache = new Map();
    const seen = new Set();
    const items = [];

    for (const link of links) {
        if (!(link instanceof HTMLLinkElement)) continue;
        const code = normalizeMetaLocaleCode(link.getAttribute('hreflang'));
        if (!code) continue;
        const key = code.toLowerCase();
        if (seen.has(key)) continue;
        const rawHref = String(link.getAttribute('href') || '').trim();
        if (!rawHref) continue;
        let absoluteHref = '';
        try {
            const parsed = new URL(rawHref, window.location.href);
            if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') continue;
            // Defensive repair: if a malformed meta href ends with its own locale segment
            // after route segments (e.g. /fcdc-customization-oem/es_ES), normalize locale
            // back to canonical prefix position (/es_ES/fcdc-customization-oem).
            const segments = parsed.pathname.split('/').filter(Boolean);
            const lastSegment = normalizeLangCode(segments[segments.length - 1] || '');
            if (segments.length >= 2 && sameLang(lastSegment, code) && LOCALE_PATH_PATTERN.test(lastSegment)) {
                const repairedPath = rebuildPathWithLocale(parsed.pathname, code, root?.dataset?.websiteMount || '');
                parsed.pathname = repairedPath;
            }
            absoluteHref = parsed.href;
        } catch (_error) {
            continue;
        }
        seen.add(key);

        const bcp47 = code.replace(/_/g, '-');
        const name = safeDisplayOf(displayNames, bcp47, code);
        let selfName = name;
        if (canIntl) {
            try {
                if (!selfNamesCache.has(key)) {
                    selfNamesCache.set(key, new Intl.DisplayNames([bcp47], { type: 'language' }));
                }
                selfName = safeDisplayOf(selfNamesCache.get(key), bcp47, name);
            } catch (_error) {
                selfName = name;
            }
        }
        const country = metaLocaleCountryCode(code);
        const countryName = country ? safeDisplayOf(regionNames, country.toUpperCase(), '') : '';
        items.push({
            code,
            href: absoluteHref,
            name,
            selfName,
            country,
            countryName,
        });
    }
    return items;
}

function renderMetaLanguageOptions(root, list) {
    if (!(root instanceof HTMLElement) || !(list instanceof HTMLElement)) return false;
    const items = readMetaAlternateLanguages(root);
    if (!items.length) return false;

    const currentCode = String(root.dataset.i18nCurrentLocale || '').trim();
    const showFlag = shouldShowFlags(root);
    const groups = [];
    const groupIndexByCountry = new Map();
    items.forEach((item) => {
        const key = item.country.toUpperCase();
        if (!groupIndexByCountry.has(key)) {
            groupIndexByCountry.set(key, groups.length);
            groups.push({ country: key, countryName: item.countryName, items: [] });
        }
        groups[groupIndexByCountry.get(key)].items.push(item);
    });

    // Keep parity with server grouping: pin current locale group and item first.
    const currentGroupIndex = groups.findIndex((group) => group.items.some((item) => sameLang(item.code, currentCode)));
    if (currentGroupIndex >= 0) {
        const [currentGroup] = groups.splice(currentGroupIndex, 1);
        const activeIdx = currentGroup.items.findIndex((item) => sameLang(item.code, currentCode));
        if (activeIdx > 0) {
            const [activeItem] = currentGroup.items.splice(activeIdx, 1);
            currentGroup.items.unshift(activeItem);
        }
        groups.unshift(currentGroup);
    }

    const switcherBaseId = String(root.dataset.i18nSwitcherId || 'weline-i18n').trim();
    const groupsNodes = groups.map((group, groupIndex) => {
        const groupEl = document.createElement('div');
        groupEl.className = 'w-language-switcher__group';
        groupEl.setAttribute('role', 'group');
        if (group.country) {
            const groupId = `${switcherBaseId}-meta-group-${groupIndex}`;
            groupEl.setAttribute('aria-labelledby', groupId);
            const header = document.createElement('div');
            header.id = groupId;
            header.className = 'w-menu__header w-language-switcher__group-label';
            const labelSpan = document.createElement('span');
            labelSpan.textContent = group.countryName || group.country;
            const codeSmall = document.createElement('small');
            codeSmall.textContent = group.country;
            header.append(labelSpan, codeSmall);
            groupEl.append(header);
        }

        group.items.forEach((item) => {
            const active = sameLang(item.code, currentCode);
            const option = document.createElement('a');
            option.className = 'w-menu__item w-language-switcher__option';
            option.setAttribute('role', 'menuitemradio');
            option.setAttribute('aria-checked', active ? 'true' : 'false');
            option.dataset.state = active ? 'active' : 'idle';
            option.setAttribute('data-i18n-authoritative-href', '1');
            option.setAttribute('data-i18n-meta-href', '1');
            option.setAttribute('data-language-option', '1');
            option.dataset.lang = item.code;
            option.setAttribute('data-compact-label', shortLocale(item.code));
            option.href = item.href;

            const metaParts = [item.code];
            if (item.selfName && item.selfName !== item.name) metaParts.push(item.selfName);
            if (item.countryName && item.countryName !== item.name && !metaParts.includes(item.countryName)) {
                metaParts.push(item.countryName);
            }
            option.setAttribute('data-w-search', `${item.code} ${item.name} ${item.selfName} ${item.countryName}`.toLocaleLowerCase());

            if (showFlag) {
                const flag = document.createElement('span');
                flag.className = 'w-language-switcher__flag';
                flag.setAttribute('data-country-flag', item.country || '');
                flag.setAttribute('aria-hidden', 'true');
                option.append(flag);
            }

            const copy = document.createElement('span');
            copy.className = 'w-language-switcher__copy';
            const strong = document.createElement('strong');
            strong.textContent = item.name;
            const small = document.createElement('small');
            small.textContent = metaParts.join(' | ');
            copy.append(strong, small);
            option.append(copy);
            groupEl.append(option);
        });
        return groupEl;
    });

    const empty = list.querySelector('[data-w-language-empty]');
    const keepEmpty = empty instanceof HTMLElement ? empty : null;
    list.replaceChildren();
    if (keepEmpty) {
        keepEmpty.hidden = true;
        list.append(keepEmpty);
    }
    groupsNodes.forEach((node) => list.append(node));
    return true;
}

function refreshLanguageOptionHrefs(root, panel) {
    const mount = root instanceof HTMLElement ? (root.dataset.websiteMount || '') : '';
    const scopes = [];
    if (panel instanceof HTMLElement) scopes.push(panel);
    if (root instanceof HTMLElement) scopes.push(root);
    const seen = new Set();
    scopes.forEach((scope) => {
        scope.querySelectorAll('[data-language-option][data-lang]').forEach((option) => {
            if (!(option instanceof HTMLAnchorElement) || seen.has(option)) return;
            seen.add(option);
            // Meta alternate href is already the exact localized URL for this page.
            if (option.getAttribute('data-i18n-meta-href') === '1') return;
            const locale = String(option.dataset.lang || '').trim();
            if (!locale) return;
            const href = resolveLanguageNavigationHref(
                locale,
                option.getAttribute('href') || '',
                mount,
            );
            if (!href) return;
            try {
                const absolute = new URL(href, window.location.href);
                option.setAttribute('href', `${absolute.pathname}${absolute.search}${absolute.hash}`);
            } catch (_error) {
                option.setAttribute('href', href);
            }
        });
    });
}

function trustedFragment(markup) {
    const template = document.createElement('template');
    template.innerHTML = String(markup || '');
    return template.content.cloneNode(true);
}

/**
 * Scripts inserted via innerHTML / template fragments never run. Re-insert
 * server-trusted scripts (captcha / form runtime) so providers can bind.
 */
function activateTrustedScripts(root) {
    if (!(root instanceof HTMLElement)) return;
    root.querySelectorAll('script').forEach((oldScript) => {
        const script = document.createElement('script');
        for (const attribute of oldScript.attributes) {
            script.setAttribute(attribute.name, attribute.value);
        }
        script.textContent = oldScript.textContent || '';
        oldScript.replaceWith(script);
    });
}

function shellMessage(shell, key, fallback) {
    if (!(shell instanceof HTMLElement)) return fallback;
    const value = String(shell.getAttribute(`data-${key}`) || '').trim();
    return value || fallback;
}

function showRequestFeedback(form, message, tone = 'muted') {
    const feedback = form?.querySelector?.('[data-language-request-feedback]');
    if (!(feedback instanceof HTMLElement)) return;
    feedback.textContent = String(message || '');
    feedback.className = 'w-text';
    if (tone === 'error' || tone === 'danger') feedback.dataset.tone = 'danger';
    else if (tone === 'success') feedback.dataset.tone = 'success';
    else feedback.dataset.tone = 'muted';
}

function notifyRequest(UI, message, tone = 'neutral') {
    const text = String(message || '').trim();
    if (!text) return;
    try {
        if (tone === 'success') UI.toast?.success?.(text);
        else if (tone === 'error' || tone === 'danger') UI.toast?.error?.(text);
        else UI.toast?.show?.(text, { tone: 'neutral' });
    } catch (_error) {
    }
}

function collectLocales(form) {
    const data = new FormData(form);
    const fromFields = data.getAll('locales')
        .map((value) => String(value || '').trim())
        .filter(Boolean);
    if (fromFields.length > 0) return fromFields;
    const select = form.querySelector('[data-w-component~="language-select"]');
    const hidden = select?.querySelectorAll?.('input[name="locales"], input[name="locales[]"]');
    if (!hidden?.length) return [];
    return Array.from(hidden)
        .map((input) => String(input.value || '').trim())
        .filter(Boolean);
}

function bindLanguageRequestForm(UI, form, requestDialog) {
    if (!(form instanceof HTMLFormElement) || form.dataset.languageRequestBound === '1') return;
    form.dataset.languageRequestBound = '1';
    const shell = form.closest('[data-language-request-form-shell]') || form;
    const submit = form.querySelector('[type=submit]');
    const maxLocales = Math.max(1, Number.parseInt(String(shell.getAttribute('data-max-locales') || '20'), 10) || 20);

    form.addEventListener('weline:form:verification-error', () => {
        const message = shellMessage(shell, 'msg-captcha-fail', '人机验证加载失败，请稍后重试');
        showRequestFeedback(form, message, 'danger');
        notifyRequest(UI, message, 'error');
        if (submit instanceof HTMLButtonElement) submit.disabled = false;
    });

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        // Captcha providers cancel prepare-submit and set pending, then
        // requestSubmit() after the token lands. Stay out of that first pass.
        if (form.dataset.welineCaptchaPending === '1') return;

        const data = new FormData(form);
        const firstName = String(data.get('first_name') || '').trim();
        const lastName = String(data.get('last_name') || '').trim();
        if (!firstName || !lastName) {
            const message = shellMessage(shell, 'msg-name-required', '请填写名和姓');
            showRequestFeedback(form, message, 'danger');
            notifyRequest(UI, message, 'error');
            return;
        }

        const locales = collectLocales(form);
        if (locales.length < 1 || locales.length > maxLocales) {
            const message = shellMessage(shell, 'msg-locales-required', '请选择 1 到 20 种语言');
            showRequestFeedback(form, message, 'danger');
            notifyRequest(UI, message, 'error');
            return;
        }

        const payload = {
            first_name: firstName,
            last_name: lastName,
            name: [firstName, lastName].filter(Boolean).join(' '),
            email: String(data.get('email') || ''),
            locales,
            captcha_provider: String(data.get('captcha_provider') || ''),
            captcha_token: String(data.get('captcha_token') || ''),
            captcha_response: String(data.get('captcha_response') || ''),
            captcha_action: String(data.get('captcha_action') || ''),
        };

        if (submit instanceof HTMLButtonElement) submit.disabled = true;
        showRequestFeedback(form, shellMessage(shell, 'msg-submitting', '正在提交...'), 'muted');

        Promise.resolve(window.Weline?.load?.('api'))
            .then(() => Promise.resolve(window.Weline?.Api?.resource?.('i18n_language_requests')))
            .then((api) => {
                if (!api?.submitLanguageSupportRequest) {
                    throw new Error('Weline.Api unavailable');
                }
                return api.submitLanguageSupportRequest(payload);
            })
            .then((result) => {
                if (!result || result.success === false) {
                    throw new Error(result?.message || shellMessage(shell, 'msg-fail', '提交失败，请稍后重试'));
                }
                const message = result.message || shellMessage(shell, 'msg-success', '语言支持申请已提交');
                showRequestFeedback(form, message, 'success');
                notifyRequest(UI, message, 'success');
                form.dispatchEvent(new CustomEvent('weline:i18n-language-request:submitted', {
                    bubbles: true,
                    detail: result,
                }));
                if (requestDialog instanceof HTMLDialogElement && result.duplicate !== true) {
                    window.setTimeout(() => {
                        try {
                            UI.dialog?.close?.(requestDialog);
                        } catch (_error) {
                        }
                    }, 1200);
                }
            })
            .catch((error) => {
                delete form.dataset.welineCaptchaVerified;
                const message = error instanceof Error && error.message
                    ? error.message
                    : shellMessage(shell, 'msg-fail', '提交失败，请稍后重试');
                showRequestFeedback(form, message, 'danger');
                notifyRequest(UI, message, 'error');
                if (payload.captcha_provider === 'local_image') {
                    form.dispatchEvent(new CustomEvent('weline:captcha:refresh-requested', {
                        bubbles: true,
                        detail: {
                            first_name: payload.first_name,
                            last_name: payload.last_name,
                            name: payload.name,
                            email: payload.email,
                            locales: payload.locales,
                        },
                    }));
                }
            })
            .finally(() => {
                if (submit instanceof HTMLButtonElement) submit.disabled = false;
            });
    });
}

/**
 * Resolve the switcher root for a language option. Chrome partial cache may
 * clone the same markup into header/sidebar/footer with duplicate ids; portaled
 * menu panels are no longer contained by root.
 */
function resolveSwitcherRootForOption(option) {
    const direct = option.closest('[data-i18n-switcher]');
    if (direct instanceof HTMLElement) {
        return direct;
    }
    const panelEl = option.closest('[data-w-menu-panel]');
    if (!(panelEl instanceof HTMLElement)) {
        return null;
    }
    const toggleId = String(panelEl.getAttribute('aria-labelledby') || '').trim();
    const panelId = String(panelEl.id || '').trim();
    const roots = [...document.querySelectorAll('[data-i18n-switcher]')];

    for (const root of roots) {
        const trigger = root.querySelector('[data-w-menu-trigger]');
        if (!(trigger instanceof HTMLElement)) {
            continue;
        }
        const nestedPanel = root.querySelector('[data-w-menu-panel]');
        if (nestedPanel === panelEl) {
            return root;
        }
        if (toggleId !== ''
            && trigger.id === toggleId
            && panelId !== ''
            && trigger.getAttribute('aria-controls') === panelId
            && trigger.getAttribute('aria-expanded') === 'true') {
            return root;
        }
    }

    if (toggleId === '') {
        return null;
    }

    const candidates = roots.filter((root) => {
        const trigger = root.querySelector('[data-w-menu-trigger]');
        return trigger instanceof HTMLElement && trigger.id === toggleId;
    });
    const openCandidates = candidates.filter((root) => {
        const trigger = root.querySelector('[data-w-menu-trigger]');
        return trigger?.getAttribute('aria-expanded') === 'true';
    });
    if (openCandidates.length === 1) {
        return openCandidates[0];
    }
    if (candidates.length === 1) {
        return candidates[0];
    }
    return null;
}

/**
 * Theme Editor preview iframe: never location.assign away from the canvas.
 * Parent owns locale via postMessage('locale-change') → setActiveConfigLocale.
 */
function traceLocaleSwitch(stage, detail = {}) {
    const entry = {
        t: Date.now(),
        stage: String(stage || ''),
        href: String(window.location.href || ''),
        ...(detail && typeof detail === 'object' ? detail : {}),
    };
    try {
        const bag = window.__WelineLocaleSwitchTrace || (window.__WelineLocaleSwitchTrace = []);
        bag.push(entry);
        if (bag.length > 80) {
            bag.splice(0, bag.length - 80);
        }
    } catch (_error) {
    }
    try {
        if (window.parent && window.parent !== window) {
            const parentBag = window.parent.__WelineLocaleSwitchTrace
                || (window.parent.__WelineLocaleSwitchTrace = []);
            parentBag.push({ ...entry, from: 'iframe' });
            if (parentBag.length > 80) {
                parentBag.splice(0, parentBag.length - 80);
            }
        }
    } catch (_error) {
    }
    try {
        if (window.parent && window.parent !== window) {
            window.parent.postMessage({
                source: 'weline-theme-preview',
                type: 'locale-switch-trace',
                entry,
            }, window.location.origin);
        }
    } catch (_error) {
    }
    try {
        console.info('[WelineLocaleSwitch]', entry.stage, entry);
    } catch (_error) {
    }
}

function isThemeEditorPreviewFrame() {
    try {
        if (window.parent === window) {
            return false;
        }
        const params = new URLSearchParams(window.location.search || '');
        const editorMode = String(params.get('editor_mode') || '').trim().toLowerCase();
        if (editorMode === '1' || editorMode === 'true' || editorMode === 'on') {
            return true;
        }
        const shell = String(params.get('shell') || '').trim().toLowerCase();
        if (shell === 'theme-editor') {
            return true;
        }
        if (params.has('interaction_mode') || params.has('editor_context')) {
            return true;
        }
        const path = String(window.location.pathname || '');
        if (/theme[-_]?preview/i.test(path)) {
            return true;
        }
        const root = document.documentElement;
        if (root?.dataset?.wEditorInteraction) {
            return true;
        }
        if (document.body?.classList?.contains('editor-mode')) {
            return true;
        }
        // Same-origin Theme Editor shell is the strongest signal for live canvas.
        try {
            const parentDoc = window.parent.document;
            if (parentDoc?.getElementById('themeEditor')
                || parentDoc?.getElementById('previewFrame')) {
                return true;
            }
        } catch (_crossOrigin) {
        }
    } catch (_error) {
    }
    return false;
}

function postThemeEditorPreviewLocaleChange(locale) {
    const code = String(locale || '').trim();
    if (!code || window.parent === window) {
        traceLocaleSwitch('post-skip', { locale: code, reason: 'empty-or-top' });
        return;
    }
    try {
        traceLocaleSwitch('post-locale-change', { locale: code });
        window.parent.postMessage({
            source: 'weline-theme-preview',
            type: 'locale-change',
            locale: code,
        }, window.location.origin);
    } catch (error) {
        traceLocaleSwitch('post-error', {
            locale: code,
            error: error instanceof Error ? error.message : String(error),
        });
    }
}

function syncLanguageSwitcherTriggerFlag(root, option) {
    if (!(root instanceof HTMLElement) || !(option instanceof Element)) {
        return;
    }
    if (!shouldShowFlags(root)) {
        return;
    }
    const optionFlag = option.querySelector('[data-country-flag], .w-language-switcher__flag');
    const triggerFlag = root.querySelector('[data-w-menu-trigger] [data-country-flag], [data-w-menu-trigger] .w-language-switcher__flag');
    if (!(optionFlag instanceof HTMLElement) || !(triggerFlag instanceof HTMLElement)) {
        return;
    }
    const country = optionFlag.getAttribute('data-country-flag');
    if (country != null) {
        triggerFlag.setAttribute('data-country-flag', country);
    }
    // Panel options stay empty until open-hydrate. Never wipe a painted trigger with "".
    const optionImg = optionFlag.querySelector('img.w-flag-icon');
    if (optionImg) {
        triggerFlag.replaceChildren(optionImg.cloneNode(true));
        return;
    }
    const code = normalizeCountryFlagCode(country);
    if (!code) {
        return;
    }
    const existing = triggerFlag.querySelector('img.w-flag-icon');
    if (existing && normalizeCountryFlagCode(triggerFlag.getAttribute('data-country-flag')) === code) {
        return;
    }
    triggerFlag.replaceChildren();
    const cached = readFlagCache(code);
    if (cached?.svg) {
        paintCountryFlagSlot(triggerFlag, cached.svg);
        return;
    }
    scheduleCountryFlagHydration([root], { mode: 'trigger' });
}

function navigateLanguageOption(option, root) {
    const locale = String(option.dataset.lang || '').trim();
    if (!locale) {
        return;
    }
    if (isThemeEditorPreviewFrame()) {
        postThemeEditorPreviewLocaleChange(locale);
        return;
    }
    writeLanguagePreference(locale, root.dataset.websiteId || '');
    const panelEl = option.closest('[data-w-menu-panel]');
    refreshLanguageOptionHrefs(
        root,
        panelEl instanceof HTMLElement ? panelEl : root.querySelector('[data-w-menu-panel]'),
    );
    const metaHref = option.getAttribute('data-i18n-meta-href') === '1'
        ? String(option.getAttribute('href') || '').trim()
        : '';
    const href = metaHref || resolveLanguageNavigationHref(
        locale,
        option.getAttribute('href') || '',
        root.dataset.websiteMount || '',
    );
    if (!href) {
        return;
    }
    try {
        const target = new URL(href, window.location.href);
        const currentUrl = new URL(window.location.href);
        if (target.origin === currentUrl.origin
            && target.pathname === currentUrl.pathname
            && target.search === currentUrl.search
            && target.hash === currentUrl.hash) {
            window.location.reload();
            return;
        }
        window.location.assign(target.href);
    } catch (_error) {
        window.location.assign(href);
    }
}

function installGlobalLanguageOptionCapture() {
    if (window.__WelineLanguageOptionCapture) {
        return;
    }
    window.__WelineLanguageOptionCapture = true;
    document.addEventListener('click', (event) => {
        const option = event.target instanceof Element
            ? event.target.closest('[data-language-option][data-lang]')
            : null;
        if (!(option instanceof HTMLAnchorElement)) {
            return;
        }
        const locale = String(option.dataset.lang || '').trim();
        // Editor canvas MUST win before root resolution / default navigation.
        // Portaled menus can make resolveSwitcherRootForOption return null; previously
        // that early-return skipped preventDefault and left the iframe on a bare storefront URL.
        if (isThemeEditorPreviewFrame()) {
            event.preventDefault();
            event.stopPropagation();
            event.stopImmediatePropagation();
            traceLocaleSwitch('capture-editor', {
                locale,
                rootResolved: false,
                target: String(event.target?.nodeName || ''),
            });
            postThemeEditorPreviewLocaleChange(locale);
            return;
        }
        const root = resolveSwitcherRootForOption(option);
        if (!(root instanceof HTMLElement)) {
            traceLocaleSwitch('capture-no-root', { locale });
            return;
        }
        const navigation = String(root.dataset.i18nNavigation || 'path').toLowerCase();
        if (navigation === 'emit') {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        traceLocaleSwitch('capture-navigate', { locale });
        navigateLanguageOption(option, root);
    }, true);
}

const FLAG_CACHE_PREFIX = 'weline.i18n.flag.v1.';
const FLAG_SCOPE_PREFIX = 'weline.i18n.supported-locales.v1.';
const FLAG_GROUP_SIZE = 16;
const FLAG_ASSET_VERSION = 'flag-icons-4x3-v1';
/** Large lipis detail flags (e.g. ES ~81KB) persist in IndexedDB instead of localStorage. */
const FLAG_LOCAL_STORAGE_MAX_BYTES = 12 * 1024;
const FLAG_IDB_NAME = 'weline-i18n-flags-v1';
const FLAG_IDB_STORE = 'flags';
const FLAG_MISSING_CACHE_KEY = 'weline.i18n.flag.missing.v1';
const FLAG_MISSING_CACHE_TTL_MS = 7 * 24 * 60 * 60 * 1000;

/** @type {Map<string, {version: string, svg: string, sha256: string}>} */
const flagMemoryCache = new Map();
/** @type {Map<string, Promise<Record<string, any>>>} */
const flagGroupInflight = new Map();
/** @type {Promise<IDBDatabase|null>|null} */
let flagIdbPromise = null;
let flagHydrateChain = Promise.resolve();

function normalizeCountryFlagCode(code) {
    const value = String(code || '').trim().toLowerCase();
    return /^[a-z]{2}$/.test(value) ? value : '';
}

function splitCsvTokens(raw) {
    return String(raw || '')
        .split(',')
        .map((part) => String(part || '').trim())
        .filter(Boolean);
}

function readSupportedScopeCache(websiteId = '') {
    try {
        const key = FLAG_SCOPE_PREFIX + (String(websiteId || '').trim() || 'global');
        const raw = window.localStorage?.getItem?.(key);
        if (!raw) return null;
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed.locales !== 'string') return null;
        return {
            locales: String(parsed.locales || ''),
            countries: String(parsed.countries || ''),
        };
    } catch (_error) {
        return null;
    }
}

function writeSupportedScopeCache(websiteId, localesCsv, countriesCsv) {
    try {
        const key = FLAG_SCOPE_PREFIX + (String(websiteId || '').trim() || 'global');
        window.localStorage?.setItem?.(key, JSON.stringify({
            locales: String(localesCsv || ''),
            countries: String(countriesCsv || ''),
            version: FLAG_ASSET_VERSION,
            updated_at: Date.now(),
        }));
    } catch (_error) {
    }
}

/**
 * Compare SSR supported-locale tag with browser cache; return newly added country codes.
 * Does not by itself schedule network — callers decide trigger vs panel mode.
 */
function resolveForcedFlagCountries(root) {
    if (!(root instanceof HTMLElement)) {
        return { forced: new Set(), localesCsv: '', countriesCsv: '', changed: false };
    }
    const localesCsv = String(root.getAttribute('data-i18n-supported-locales') || '').trim();
    const countriesCsv = String(root.getAttribute('data-i18n-supported-countries') || '').trim();
    const websiteId = String(root.dataset.websiteId || root.getAttribute('data-website-id') || '');
    const prev = readSupportedScopeCache(websiteId);
    const changed = !prev || prev.locales !== localesCsv;
    const currentCountries = new Set(
        splitCsvTokens(countriesCsv).map(normalizeCountryFlagCode).filter(Boolean),
    );
    const prevCountries = new Set(
        splitCsvTokens(prev?.countries || '').map(normalizeCountryFlagCode).filter(Boolean),
    );
    const forced = new Set();
    if (changed) {
        currentCountries.forEach((code) => {
            if (!prevCountries.has(code)) forced.add(code);
        });
        writeSupportedScopeCache(websiteId, localesCsv, countriesCsv);
    }
    return { forced, localesCsv, countriesCsv, changed };
}

function readFlagCache(code) {
    const mem = flagMemoryCache.get(code);
    if (mem?.svg) return mem;
    try {
        const raw = window.localStorage?.getItem?.(FLAG_CACHE_PREFIX + code);
        if (!raw) return null;
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed.svg !== 'string' || !parsed.svg) return null;
        if (parsed.version && parsed.version !== FLAG_ASSET_VERSION) return null;
        flagMemoryCache.set(code, parsed);
        return parsed;
    } catch (_error) {
        return null;
    }
}

function openFlagIdb() {
    if (flagIdbPromise) return flagIdbPromise;
    flagIdbPromise = new Promise((resolve) => {
        try {
            if (!window.indexedDB) {
                resolve(null);
                return;
            }
            const req = window.indexedDB.open(FLAG_IDB_NAME, 1);
            req.onupgradeneeded = () => {
                const db = req.result;
                if (db && !db.objectStoreNames.contains(FLAG_IDB_STORE)) {
                    db.createObjectStore(FLAG_IDB_STORE);
                }
            };
            req.onsuccess = () => resolve(req.result || null);
            req.onerror = () => resolve(null);
            req.onblocked = () => resolve(null);
        } catch (_error) {
            resolve(null);
        }
    });
    return flagIdbPromise;
}

async function readFlagIdbEntry(code) {
    const db = await openFlagIdb();
    if (!db) return null;
    return new Promise((resolve) => {
        try {
            const req = db.transaction(FLAG_IDB_STORE, 'readonly').objectStore(FLAG_IDB_STORE).get(code);
            req.onsuccess = () => {
                const entry = req.result;
                if (entry && typeof entry.svg === 'string' && entry.svg
                    && (!entry.version || entry.version === FLAG_ASSET_VERSION)) {
                    flagMemoryCache.set(code, entry);
                    resolve(entry);
                    return;
                }
                resolve(null);
            };
            req.onerror = () => resolve(null);
        } catch (_error) {
            resolve(null);
        }
    });
}

async function writeFlagIdbEntry(code, entry) {
    const db = await openFlagIdb();
    if (!db) return;
    try {
        db.transaction(FLAG_IDB_STORE, 'readwrite').objectStore(FLAG_IDB_STORE).put(entry, code);
    } catch (_error) {
        // Quota / private mode — memory cache still serves this tab.
    }
}

function readFlagMissingMap() {
    try {
        const raw = window.localStorage?.getItem?.(FLAG_MISSING_CACHE_KEY);
        const parsed = raw ? JSON.parse(raw) : {};
        return parsed && typeof parsed === 'object' ? parsed : {};
    } catch (_error) {
        return {};
    }
}

function isFlagMissingCached(code) {
    const ts = Number(readFlagMissingMap()[code] || 0);
    return ts > 0 && (Date.now() - ts) < FLAG_MISSING_CACHE_TTL_MS;
}

function markFlagsMissing(codes) {
    const valid = codes.map(normalizeCountryFlagCode).filter(Boolean);
    if (!valid.length) return;
    try {
        const map = readFlagMissingMap();
        const now = Date.now();
        Object.keys(map).forEach((key) => {
            if (now - Number(map[key] || 0) >= FLAG_MISSING_CACHE_TTL_MS) delete map[key];
        });
        valid.forEach((code) => {
            map[code] = now;
        });
        window.localStorage?.setItem?.(FLAG_MISSING_CACHE_KEY, JSON.stringify(map));
    } catch (_error) {
    }
}

function writeFlagCache(code, payload) {
    const entry = {
        version: String(payload?.version || FLAG_ASSET_VERSION),
        svg: String(payload?.svg || ''),
        sha256: String(payload?.sha256 || ''),
    };
    if (!entry.svg) return;
    flagMemoryCache.set(code, entry);
    if (entry.svg.length > FLAG_LOCAL_STORAGE_MAX_BYTES) {
        void writeFlagIdbEntry(code, entry);
        return;
    }
    try {
        window.localStorage?.setItem?.(FLAG_CACHE_PREFIX + code, JSON.stringify(entry));
    } catch (_error) {
        // Quota / private mode — memory cache still serves this tab.
    }
}

function svgToDataUri(svg) {
    return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(String(svg || ''))}`;
}

function paintCountryFlagSlot(slot, svg) {
    if (!(slot instanceof HTMLElement) || !svg) return;
    if (slot.querySelector('img.w-flag-icon')) return;
    const img = document.createElement('img');
    img.className = 'w-flag-icon';
    img.alt = '';
    img.decoding = 'async';
    // Trigger chrome is above the fold; lazy data-URIs can stay blank in some Chromium paths.
    img.loading = 'eager';
    img.width = 24;
    img.height = 18;
    img.src = svgToDataUri(svg);
    slot.replaceChildren(img);
}

function collectFlagSlots(scopes, mode = 'trigger') {
    /** @type {Map<string, HTMLElement[]>} */
    const slotsByCode = new Map();
    const ordered = [];
    let rootForScope = null;

    const acceptSlot = (slot) => {
        if (!(slot instanceof HTMLElement)) return;
        if (mode === 'trigger') {
            // Visible chrome only — never walk the closed menu panel on first paint.
            if (!slot.closest('[data-w-menu-trigger]')) return;
        } else if (mode === 'panel') {
            if (slot.closest('[data-w-menu-trigger]')) return;
        }
        const code = normalizeCountryFlagCode(slot.getAttribute('data-country-flag'));
        if (!code) return;
        if (!slotsByCode.has(code)) {
            slotsByCode.set(code, []);
            ordered.push(code);
        }
        slotsByCode.get(code).push(slot);
    };

    scopes.forEach((scope) => {
        if (!(scope instanceof HTMLElement)) return;
        if (!rootForScope && scope.matches?.('[data-i18n-switcher], [data-w-component~="language-switcher"]')) {
            rootForScope = scope;
        }
        if (mode === 'trigger') {
            scope.querySelectorAll('[data-w-menu-trigger] [data-country-flag]').forEach(acceptSlot);
            return;
        }
        const panel = scope.matches?.('[data-w-menu-panel]')
            ? scope
            : scope.querySelector?.('[data-w-menu-panel]');
        if (panel instanceof HTMLElement) {
            panel.querySelectorAll('[data-country-flag]').forEach(acceptSlot);
        }
        // Root may still hold a nested panel when not portaled.
        if (scope !== panel) {
            scope.querySelectorAll('[data-w-menu-panel] [data-country-flag]').forEach(acceptSlot);
        }
    });

    if (!rootForScope) {
        rootForScope = scopes.find((scope) => (
            scope instanceof HTMLElement
            && scope.matches?.('[data-i18n-switcher], [data-w-component~="language-switcher"]')
        )) || scopes.find((scope) => scope instanceof HTMLElement) || null;
    }

    return { slotsByCode, ordered, rootForScope };
}

async function fetchCountryFlagGroup(codes) {
    const key = codes.slice().sort().join(',');
    const existing = flagGroupInflight.get(key);
    if (existing) return existing;

    const task = (async () => {
        if (typeof window.Weline?.load === 'function') {
            await window.Weline.load('api');
        }
        const resource = await Promise.resolve(window.Weline?.Api?.resource?.('i18n'));
        const operation = window.Weline?.Api?.__backend === true ? 'getBackendCountryFlags' : 'getCountryFlags';
        if (!resource?.[operation]) {
            throw new Error(`i18n.${operation} unavailable`);
        }
        return resource[operation]({
            country_codes: codes,
            ratio: '4x3',
        });
    })().finally(() => {
        flagGroupInflight.delete(key);
    });

    flagGroupInflight.set(key, task);
    return task;
}

async function hydrateCountryFlags(scopes = [], options = {}) {
    const mode = String(options.mode || 'trigger');
    const { slotsByCode, ordered, rootForScope } = collectFlagSlots(scopes, mode);
    const owningRoot = scopes.find((scope) => scope instanceof HTMLElement && (
        scope.matches?.('[data-i18n-switcher], [data-w-component~="language-switcher"]')
        || scope.hasAttribute('data-i18n-show-flag')
    )) || rootForScope;
    if (owningRoot && !shouldShowFlags(owningRoot)) return;
    // Refresh scope fingerprint only — cached flags are never force-refetched.
    resolveForcedFlagCountries(rootForScope);
    if (ordered.length === 0) return;

    const pending = [];
    ordered.forEach((code) => {
        const cached = readFlagCache(code);
        if (cached?.svg) {
            (slotsByCode.get(code) || []).forEach((slot) => paintCountryFlagSlot(slot, cached.svg));
            return;
        }
        if (isFlagMissingCached(code)) return;
        pending.push(code);
    });
    if (pending.length === 0) return;

    // Large flags persisted in IndexedDB: resolve locally before calling API.
    const idbResolved = await Promise.all(pending.map(async (code) => ({
        code,
        entry: await readFlagIdbEntry(code),
    })));
    const missing = [];
    idbResolved.forEach(({ code, entry }) => {
        if (entry?.svg) {
            (slotsByCode.get(code) || []).forEach((slot) => paintCountryFlagSlot(slot, entry.svg));
        } else {
            missing.push(code);
        }
    });
    if (missing.length === 0) return;

    for (let offset = 0; offset < missing.length; offset += FLAG_GROUP_SIZE) {
        const group = missing.slice(offset, offset + FLAG_GROUP_SIZE);
        try {
            const payload = await fetchCountryFlagGroup(group);
            const data = payload?.data && typeof payload.data === 'object' && !payload.flags ? payload.data : payload;
            const flags = data && typeof data === 'object' ? (data.flags || {}) : {};
            const version = String(data?.version || FLAG_ASSET_VERSION);
            const absent = new Set(Array.isArray(data?.missing) ? data.missing : []);
            group.forEach((code) => {
                const entry = flags[code];
                if (!entry || typeof entry.svg !== 'string' || !entry.svg) {
                    absent.add(code);
                    return;
                }
                writeFlagCache(code, { ...entry, version });
                (slotsByCode.get(code) || []).forEach((slot) => paintCountryFlagSlot(slot, entry.svg));
            });
            // Negative-cache nonexistent country codes so they aren't re-requested on every open.
            markFlagsMissing(Array.from(absent));
        } catch (_error) {
            // Soft-fail without negative caching: transient API/CDN errors may succeed next time.
        }
    }
}

function enqueueFlagHydration(scopes = [], options = {}) {
    flagHydrateChain = flagHydrateChain
        .then(() => hydrateCountryFlags(scopes, options))
        .catch(() => {});
    return flagHydrateChain;
}

function scheduleCountryFlagHydration(scopes = [], options = {}) {
    const mode = String(options.mode || 'trigger');
    const run = () => {
        void enqueueFlagHydration(scopes, options);
    };
    // Visible trigger must not wait on idle — empty slot reserves width and looks broken.
    if (mode === 'trigger') {
        queueMicrotask(run);
        return;
    }
    if (typeof window.requestIdleCallback === 'function') {
        window.requestIdleCallback(run, { timeout: 1800 });
        return;
    }
    window.setTimeout(run, 50);
}

export function register(UI) {
    installGlobalLanguageOptionCapture();
    UI.define('language-switcher', ({ element: root, listen, emit }) => {
        const resolvePanel = () => {
            // Prefer the panel nested under this switcher root. Chrome partial cache
            // reuses switcher markup across header/sidebar/footer, so duplicate
            // aria-controls ids would bind every instance to the first panel.
            const nested = root.querySelector('[data-w-menu-panel]');
            if (nested instanceof HTMLElement) {
                return nested;
            }
            const trigger = root.querySelector('[data-w-menu-trigger]');
            const panelId = String(trigger?.getAttribute('aria-controls') || '').trim();
            if (panelId) {
                const byId = document.getElementById(panelId);
                if (byId instanceof HTMLElement) {
                    return byId;
                }
            }
            return null;
        };

        let panel = resolvePanel();
        const current = root.querySelector('.w-language-switcher__current');
        let search = panel?.querySelector?.('[data-w-language-search]') || null;
        let empty = panel?.querySelector?.('[data-w-language-empty]') || null;
        let requestButton = panel?.querySelector?.('[data-language-request-open]') || null;
        const requestDialog = root.querySelector('[data-language-request-modal]')
            || (panel ? panel.querySelector('[data-language-request-modal]') : null);
        const requestBody = root.querySelector('[data-language-request-body]')
            || (panel ? panel.querySelector('[data-language-request-body]') : null)
            || (requestDialog instanceof HTMLElement
                ? requestDialog.querySelector('[data-language-request-body]')
                : null);
        let loaded = false;
        let loading = false;
        let requestGeneration = 0;
        let draft = null;
        let searchBound = false;
        let panelClickBound = false;
        let requestBound = false;
        let flagsHydrated = false;

        const applySearchFilter = (rawTerm = '') => {
            panel = resolvePanel() || panel;
            if (!(panel instanceof HTMLElement)) return;
            empty = panel.querySelector('[data-w-language-empty]');
            requestButton = panel.querySelector('[data-language-request-open]');
            const term = String(rawTerm || '').trim().toLocaleLowerCase();
            let visibleCount = 0;
            panel.querySelectorAll('.w-language-switcher__group').forEach((group) => {
                if (!(group instanceof HTMLElement)) return;
                let groupVisible = 0;
                group.querySelectorAll('[data-language-option]').forEach((option) => {
                    if (!(option instanceof HTMLElement)) return;
                    const haystack = String(
                        option.getAttribute('data-w-search')
                        || option.dataset.wSearch
                        || option.textContent
                        || '',
                    ).toLocaleLowerCase();
                    const match = term === '' || haystack.includes(term);
                    option.hidden = !match;
                    if (match) groupVisible += 1;
                });
                group.hidden = groupVisible === 0;
                visibleCount += groupVisible;
            });
            if (empty instanceof HTMLElement) {
                empty.hidden = term === '' || visibleCount > 0;
            }
            const divider = panel.querySelector('.w-menu__divider');
            const footer = panel.querySelector('.w-language-switcher__footer');
            if (divider instanceof HTMLElement && requestButton instanceof HTMLElement) {
                const hideExtras = visibleCount === 0 && term !== '';
                divider.hidden = hideExtras;
                requestButton.hidden = hideExtras;
                if (footer instanceof HTMLElement) {
                    footer.hidden = hideExtras;
                }
            }
        };

        let boundSearchEl = null;
        const focusSearch = () => {
            panel = resolvePanel() || panel;
            search = panel?.querySelector?.('[data-w-language-search]') || search;
            if (!(search instanceof HTMLInputElement)) return;
            window.setTimeout(() => {
                if (!(search instanceof HTMLInputElement)) return;
                search.focus({ preventScroll: true });
            }, 0);
        };

        const bindSearch = () => {
            panel = resolvePanel() || panel;
            search = panel?.querySelector?.('[data-w-language-search]') || null;
            empty = panel?.querySelector?.('[data-w-language-empty]') || null;
            if (!(search instanceof HTMLInputElement)) return;
            // Panel portal keeps the same node; rebind only when the input instance changes.
            if (searchBound && boundSearchEl === search) return;
            searchBound = true;
            boundSearchEl = search;
            const apply = () => applySearchFilter(search.value);
            listen(search, 'input', apply);
            listen(search, 'search', apply);
            listen(search, 'compositionend', apply);
            listen(search, 'keydown', (event) => {
                if (event.key === 'Escape') {
                    if (search.value) {
                        event.stopPropagation();
                        search.value = '';
                        applySearchFilter('');
                        return;
                    }
                }
                if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
                    event.stopPropagation();
                }
            });
            listen(search, 'pointerdown', (event) => event.stopPropagation());
            listen(search, 'click', (event) => event.stopPropagation());
        };

        const updateSelection = (locale) => {
            panel = resolvePanel() || panel;
            let activeOption = null;
            panel?.querySelectorAll('[data-language-option]').forEach((option) => {
                const active = option.dataset.lang === locale;
                option.setAttribute('aria-checked', String(active));
                option.dataset.state = active ? 'active' : 'idle';
                if (active) {
                    activeOption = option;
                }
            });
            if (current) current.textContent = shortLocale(locale);
            if (activeOption) {
                syncLanguageSwitcherTriggerFlag(root, activeOption);
            }
        };

        const onLanguageClick = (event) => {
            const option = event.target instanceof Element
                ? event.target.closest('[data-language-option]')
                : null;
            if (!(option instanceof HTMLAnchorElement)) return;
            const owningRoot = resolveSwitcherRootForOption(option);
            if (owningRoot !== root) return;
            const locale = String(option.dataset.lang || '').trim();
            if (!locale) return;
            const navigation = String(root.dataset.i18nNavigation || 'path').toLowerCase();

            if (isThemeEditorPreviewFrame()) {
                event.preventDefault();
                event.stopImmediatePropagation();
                traceLocaleSwitch('panel-click-editor', { locale });
                postThemeEditorPreviewLocaleChange(locale);
                return;
            }

            if (navigation === 'emit') {
                event.preventDefault();
                event.stopImmediatePropagation();
                updateSelection(locale);
                emit('change', { locale, navigation: 'emit' }, false);
                root.dispatchEvent(new CustomEvent('weline:i18n:locale-change', {
                    bubbles: true,
                    detail: { locale },
                }));
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();
            navigateLanguageOption(option, root);
        };

        const restoreDraft = () => {
            if (!draft || !(requestBody instanceof HTMLElement)) return;
            for (const name of ['first_name', 'last_name', 'name', 'email']) {
                const field = requestBody.querySelector(`[name="${name}"]`);
                if (field instanceof HTMLInputElement) field.value = String(draft[name] || '');
            }
            const languageSelect = requestBody.querySelector('[data-w-component~="language-select"]');
            const component = languageSelect ? UI.get(languageSelect, 'language-select') : null;
            component?.setValues?.(Array.isArray(draft.locales) ? draft.locales : []);
            draft = null;
        };

        const renderStatus = (message, tone = 'muted', retry = false) => {
            if (!(requestBody instanceof HTMLElement)) return;
            const stack = document.createElement('div');
            stack.className = 'w-stack';
            const text = document.createElement('p');
            text.className = 'w-text';
            text.dataset.tone = tone;
            text.setAttribute('role', tone === 'danger' ? 'alert' : 'status');
            text.textContent = message;
            stack.append(text);
            if (retry) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'w-button';
                button.textContent = requestDialog?.dataset.retryText || 'Retry';
                button.addEventListener('click', () => loadRequestForm(true), { once: true });
                stack.append(button);
            }
            requestBody.replaceChildren(stack);
        };

        const loadRequestForm = async (force = false) => {
            if (!(requestBody instanceof HTMLElement) || (loaded && !force) || loading) return;
            const generation = ++requestGeneration;
            loading = true;
            loaded = false;
            renderStatus(requestDialog?.dataset.loadingText || 'Loading…');
            try {
                if (typeof window.Weline?.load === 'function') await window.Weline.load('api');
                const resource = await Promise.resolve(window.Weline?.Api?.resource?.('i18n_language_requests'));
                if (!resource?.getLanguageSupportRequestForm) throw new Error('Weline.Api is unavailable.');
                const result = await resource.getLanguageSupportRequestForm({});
                if (generation !== requestGeneration) return;
                const markup = String(result?.html || result?.data?.html || '');
                if (!markup) throw new Error(requestDialog?.dataset.loadFailText || 'Unable to load the form.');
                UI.unmount(requestBody);
                requestBody.replaceChildren(trustedFragment(markup));
                // Captcha / form bootstrap scripts must be re-inserted to run.
                activateTrustedScripts(requestBody);
                UI.mount(requestBody);
                const form = requestBody.querySelector('form[data-weline-form], form.weline-language-request-form, form');
                if (form instanceof HTMLFormElement) {
                    window.Weline?.Form?.mount?.(form);
                    bindLanguageRequestForm(UI, form, requestDialog);
                }
                loaded = true;
                queueMicrotask(restoreDraft);
            } catch (error) {
                if (generation !== requestGeneration) return;
                renderStatus(
                    error instanceof Error ? error.message : requestDialog?.dataset.errorText || 'Unable to load.',
                    'danger',
                    true,
                );
            } finally {
                if (generation === requestGeneration) loading = false;
            }
        };

        const bindPanelClick = () => {
            panel = resolvePanel() || panel;
            if (!(panel instanceof HTMLElement) || panelClickBound) return;
            panelClickBound = true;
            listen(panel, 'click', onLanguageClick);
        };

        const bindRequest = () => {
            panel = resolvePanel() || panel;
            requestButton = panel?.querySelector?.('[data-language-request-open]') || null;
            if (!(requestButton instanceof HTMLButtonElement)
                || !(requestDialog instanceof HTMLDialogElement)
                || requestBound) {
                return;
            }
            requestBound = true;
            listen(requestButton, 'click', (event) => {
                event.preventDefault();
                event.stopPropagation();
                const menu = UI.get(root, 'menu');
                if (typeof menu?.close === 'function') {
                    menu.close(false, 'language-request');
                }
                UI.dialog.open(requestDialog);
                loadRequestForm();
            });
            listen(requestDialog, 'weline:captcha:refresh-requested', (event) => {
                draft = event.detail && typeof event.detail === 'object' ? event.detail : null;
                loadRequestForm(true);
            });
        };

        let panelCatalogLoaded = root.getAttribute('data-i18n-panel-lazy') !== '1';
        let panelCatalogRetried = false;
        let panelCatalogLoading = false;
        let panelCatalogGeneration = 0;

        const renderPanelStatus = (message, tone = 'muted', retry = false) => {
            panel = resolvePanel() || panel;
            const list = panel?.querySelector?.('[data-w-language-list]');
            if (!(list instanceof HTMLElement)) return;
            const empty = list.querySelector('[data-w-language-empty]');
            const keepEmpty = empty instanceof HTMLElement ? empty : null;
            list.replaceChildren();
            if (keepEmpty) {
                keepEmpty.hidden = true;
                list.append(keepEmpty);
            }
            const status = document.createElement('p');
            status.className = 'w-text w-language-switcher__panel-status';
            status.dataset.tone = tone;
            status.setAttribute('data-i18n-panel-status', '');
            status.setAttribute('role', tone === 'danger' ? 'alert' : 'status');
            status.textContent = message;
            list.append(status);
            if (retry) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'w-button';
                button.dataset.size = 'sm';
                button.textContent = root.dataset.i18nPanelRetryText || 'Retry';
                button.addEventListener('click', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    panelCatalogLoaded = false;
                    panelCatalogRetried = false;
                    void loadPanelCatalog(true);
                }, { once: true });
                list.append(button);
            }
            list.setAttribute('data-i18n-panel-pending', '1');
        };

        const renderMetaPanel = () => {
            if (root.getAttribute('data-i18n-panel-lazy') !== '1') return false;
            panel = resolvePanel() || panel;
            const list = panel?.querySelector?.('[data-w-language-list]');
            if (!(list instanceof HTMLElement)) return false;
            if (!renderMetaLanguageOptions(root, list)) return false;
            list.removeAttribute('data-i18n-panel-pending');
            panelCatalogLoaded = true;
            panelCatalogRetried = false;
            refreshLanguageOptionHrefs(root, panel);
            bindPanelClick();
            bindSearch();
            search = panel?.querySelector?.('[data-w-language-search]') || search;
            applySearchFilter(search instanceof HTMLInputElement ? search.value : '');
            return true;
        };

        const loadPanelCatalog = async (force = false) => {
            if (root.getAttribute('data-i18n-panel-lazy') !== '1') return;
            if ((panelCatalogLoaded && !force) || panelCatalogLoading) return;
            // Meta <link rel="alternate" hreflang> carries language codes + exact page URLs:
            // render locally with zero API request. API catalog is fallback only.
            if (renderMetaPanel()) return;
            panel = resolvePanel() || panel;
            const list = panel?.querySelector?.('[data-w-language-list]');
            if (!(list instanceof HTMLElement)) return;
            const generation = ++panelCatalogGeneration;
            panelCatalogLoading = true;
            renderPanelStatus(root.dataset.i18nPanelLoadingText || 'Loading…');
            try {
                const html = await fetchLanguageSwitcherCatalogHtml(root);
                if (generation !== panelCatalogGeneration) return;
                const empty = list.querySelector('[data-w-language-empty]');
                const keepEmpty = empty instanceof HTMLElement ? empty : null;
                list.replaceChildren();
                if (keepEmpty) {
                    keepEmpty.hidden = true;
                    list.append(keepEmpty);
                }
                list.append(trustedFragment(html));
                if (!shouldShowFlags(root)) {
                    list.querySelectorAll('.w-language-switcher__flag').forEach((slot) => slot.remove());
                }
                list.removeAttribute('data-i18n-panel-pending');
                panelCatalogLoaded = true;
                refreshLanguageOptionHrefs(root, panel);
                bindPanelClick();
                bindSearch();
                search = panel?.querySelector?.('[data-w-language-search]') || search;
                applySearchFilter(search instanceof HTMLInputElement ? search.value : '');
                flagsHydrated = true;
                void enqueueFlagHydration([root, panel].filter(Boolean), { mode: 'panel' });
            } catch (error) {
                if (generation !== panelCatalogGeneration) return;
                panelCatalogLoaded = false;
                /*
                 * 后端 5xx（含 Worker 容量打满）对客户不可见：
                 * 显示中性文案并自动重试一次；仍失败才给出可操作的重试按钮，
                 * 永远不把「工作会话已达上限」这类内部文案透给店面用户。
                 */
                const rawMessage = error instanceof Error ? error.message : '';
                const transient = /worker_capacity|503|500|502|504|Failed to fetch|NetworkError|load failed|Loading failed|timed out|timeout/i
                    .test(rawMessage) || rawMessage === (root.dataset.i18nPanelErrorText || '');
                if (transient && !panelCatalogRetried) {
                    panelCatalogRetried = true;
                    panelCatalogPromises.delete(panelCatalogCacheKey(root));
                    renderPanelStatus(
                        root.dataset.i18nPanelLoadingText || 'Loading…',
                        'muted',
                        false,
                    );
                    window.setTimeout(() => {
                        if (generation === panelCatalogGeneration) {
                            void loadPanelCatalog(true);
                        }
                    }, 1500);
                } else {
                    renderPanelStatus(
                        root.dataset.i18nPanelErrorText || 'Unable to load.',
                        'danger',
                        true,
                    );
                }
            } finally {
                if (generation === panelCatalogGeneration) {
                    panelCatalogLoading = false;
                }
            }
        };

        bindPanelClick();
        bindSearch();
        bindRequest();
        // Render meta-derived options immediately so the menu opens with zero API latency.
        renderMetaPanel();
        scheduleCountryFlagHydration([root], { mode: 'trigger' });
        if (root.getAttribute('data-i18n-surface') === 'dialog') {
            const dialog = root.closest('dialog');
            if (dialog instanceof HTMLDialogElement && !dialog.open && typeof dialog.showModal === 'function') {
                dialog.showModal();
            }
            flagsHydrated = true;
            void enqueueFlagHydration([root, panel].filter(Boolean), { mode: 'panel' });
            focusSearch();
        }

        listen(root, 'weline:ui:menu:open', () => {
            bindPanelClick();
            bindSearch();
            bindRequest();
            panel = resolvePanel() || panel;
            void loadPanelCatalog();
            refreshLanguageOptionHrefs(root, panel);
            search = panel?.querySelector?.('[data-w-language-search]') || search;
            applySearchFilter(search instanceof HTMLInputElement ? search.value : '');
            focusSearch();
            if (panelCatalogLoaded) {
                if (!flagsHydrated) {
                    flagsHydrated = true;
                    void enqueueFlagHydration([root, panel].filter(Boolean), { mode: 'panel' });
                } else {
                    scheduleCountryFlagHydration([root, panel].filter(Boolean), { mode: 'panel' });
                }
            }
        });
        listen(root, 'weline:ui:menu:close', () => {
            panel = resolvePanel() || panel;
            search = panel?.querySelector?.('[data-w-language-search]') || search;
            if (search instanceof HTMLInputElement && search.value) {
                search.value = '';
                applySearchFilter('');
            }
        });

        // Menu can open before this lazy component finishes mounting — catch up.
        const openTrigger = root.querySelector('[data-w-menu-trigger]');
        if (openTrigger?.getAttribute('aria-expanded') === 'true') {
            panel = resolvePanel() || panel;
            void loadPanelCatalog();
        }

        return {
            element: root,
            writeLanguagePreference: (locale) => writeLanguagePreference(locale, root.dataset.websiteId || ''),
            destroy() {
                requestGeneration += 1;
                if (requestBody instanceof HTMLElement) UI.unmount(requestBody);
            },
        };
    });
}
