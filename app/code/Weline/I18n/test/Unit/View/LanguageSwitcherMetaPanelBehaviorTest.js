'use strict';

/**
 * Behavior tests for storefront language switcher:
 * 1. Panel language codes + exact page URLs come from <head> <link rel="alternate" hreflang> (API is fallback).
 * 2. Meta hrefs are authoritative (never rewritten by generic path rebuild).
 * 3. show-flag=false skips flag slots and flag API entirely.
 * 4. Flags are cached in browser (memory/localStorage/IndexedDB) with negative cache; only missing flags hit API.
 *
 * Run: node --test app/code/Weline/I18n/test/Unit/View/LanguageSwitcherMetaPanelBehaviorTest.js
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const modulePath = path.resolve(__dirname, '../../../../I18n/view/statics/js/language-switcher.js');
const moduleSource = fs.readFileSync(modulePath, 'utf8')
    .replace(/^export\s+function\s+register\b/m, 'function register');

function toKebab(prop) {
    return String(prop).replace(/[A-Z]/g, (ch) => '-' + ch.toLowerCase());
}

function toCamel(attr) {
    return String(attr).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
}

function parseSimpleSelector(sel) {
    const tokens = [];
    const re = /([.#]?[a-zA-Z0-9_-]+|\[[^\]]+\])/g;
    let m;
    while ((m = re.exec(sel)) !== null) {
        tokens.push(m[1]);
    }
    return tokens;
}

function matchSimple(el, sel) {
    if (!(el instanceof FakeElement)) return false;
    for (const token of parseSimpleSelector(sel)) {
        if (token[0] === '.') {
            if (!String(el.className || '').split(/\s+/).includes(token.slice(1))) return false;
        } else if (token[0] === '#') {
            if (el.getAttribute('id') !== token.slice(1)) return false;
        } else if (token[0] === '[') {
            const body = token.slice(1, -1);
            const eq = body.indexOf('=');
            if (eq === -1) {
                if (!el.hasAttribute(body)) return false;
            } else {
                const name = body.slice(0, eq);
                let op = '=';
                let attrName = name;
                if (name.endsWith('~')) {
                    op = '~';
                    attrName = name.slice(0, -1);
                } else if (name.endsWith('*')) {
                    op = '*';
                    attrName = name.slice(0, -1);
                }
                const rawVal = body.slice(eq + 1).replace(/^["']|["']$/g, '');
                if (!el.hasAttribute(attrName)) return false;
                const actual = String(el.getAttribute(attrName) || '');
                if (op === '=' && actual !== rawVal) return false;
                if (op === '~' && !actual.split(/\s+/).includes(rawVal)) return false;
                if (op === '*' && !actual.includes(rawVal)) return false;
            }
        } else if (token !== '*') {
            if (el.tagName.toLowerCase() !== token.toLowerCase()) return false;
        }
    }
    return true;
}

function matchesSelector(el, selector) {
    const groups = String(selector || '').split(',').map((s) => s.trim()).filter(Boolean);
    return groups.some((group) => {
        const parts = group.split(/\s+/).filter(Boolean);
        if (!parts.length || !matchSimple(el, parts[parts.length - 1])) return false;
        let ancestor = el.parentNode;
        let idx = parts.length - 2;
        while (idx >= 0) {
            while (ancestor && !matchSimple(ancestor, parts[idx])) {
                ancestor = ancestor.parentNode;
            }
            if (!ancestor) return false;
            ancestor = ancestor.parentNode;
            idx -= 1;
        }
        return true;
    });
}

function collectDescendants(root, out = []) {
    for (const child of root.children || []) {
        if (child instanceof FakeElement) {
            out.push(child);
            collectDescendants(child, out);
        }
    }
    return out;
}

class FakeTextNode {
    constructor(text) {
        this.nodeType = 3;
        this.nodeValue = String(text || '');
        this.parentNode = null;
        this.children = [];
    }

    get textContent() {
        return this.nodeValue;
    }

    set textContent(value) {
        this.nodeValue = String(value ?? '');
    }
}

class FakeElement {
    constructor(tagName, ownerDocument = null) {
        this.tagName = String(tagName || 'div').toUpperCase();
        this.ownerDocument = ownerDocument;
        this.parentNode = null;
        this.children = [];
        this.attributes = new Map();
        this.className = '';
        this.id = '';
        this.hidden = false;
        const self = this;
        this.dataset = new Proxy({}, {
            get(target, prop) {
                return self.getAttribute('data-' + toKebab(prop)) ?? undefined;
            },
            set(target, prop, value) {
                self.setAttribute('data-' + toKebab(prop), String(value));
                return true;
            },
            deleteProperty(target, prop) {
                self.removeAttribute('data-' + toKebab(prop));
                return true;
            },
        });
    }

    get textContent() {
        return this.children.map((c) => (c instanceof FakeElement ? c.textContent : c.textContent)).join('');
    }

    set textContent(value) {
        this.children = [];
        if (value !== '' && value !== null && value !== undefined) {
            const node = new FakeTextNode(value);
            node.parentNode = this;
            this.children.push(node);
        }
    }

    set href(value) {
        this.setAttribute('href', String(value));
    }

    get href() {
        return String(this.getAttribute('href') || '');
    }

    append(...nodes) {
        nodes.flat(Infinity).forEach((node) => {
            if (node === null || node === undefined) return;
            const item = typeof node === 'string' ? new FakeTextNode(node) : node;
            item.parentNode = this;
            this.children.push(item);
        });
    }

    appendChild(node) {
        this.append(node);
        return node;
    }

    replaceChildren(...nodes) {
        this.children.forEach((c) => {
            c.parentNode = null;
        });
        this.children = [];
        this.append(...nodes);
    }

    remove() {
        if (!this.parentNode) return;
        this.parentNode.children = this.parentNode.children.filter((c) => c !== this);
        this.parentNode = null;
    }

    setAttribute(name, value) {
        const key = String(name);
        this.attributes.set(key, String(value));
        if (key === 'class') this.className = String(value);
        if (key === 'id') this.id = String(value);
    }

    getAttribute(name) {
        const key = String(name);
        if (key === 'class' && this.attributes.has('class')) return this.attributes.get('class');
        if (this.attributes.has(key)) return this.attributes.get(key);
        if (key.startsWith('data-')) {
            const fromDataset = this.attributes.get(key);
            if (fromDataset !== undefined) return fromDataset;
        }
        return this.attributes.has(key) ? this.attributes.get(key) : null;
    }

    hasAttribute(name) {
        return this.attributes.has(String(name));
    }

    removeAttribute(name) {
        this.attributes.delete(String(name));
    }

    matches(selector) {
        return matchesSelector(this, selector);
    }

    closest(selector) {
        let cur = this;
        while (cur) {
            if (cur.matches && cur.matches(selector)) return cur;
            cur = cur.parentNode;
        }
        return null;
    }

    querySelectorAll(selector) {
        return collectDescendants(this).filter((el) => matchesSelector(el, selector));
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] || null;
    }
}

class FakeHTMLLinkElement extends FakeElement {
    constructor(doc) {
        super('link', doc);
    }
}

function createStorage() {
    const map = new Map();
    return {
        getItem(key) {
            return map.has(String(key)) ? map.get(String(key)) : null;
        },
        setItem(key, value) {
            map.set(String(key), String(value));
        },
        removeItem(key) {
            map.delete(String(key));
        },
        clear() {
            map.clear();
        },
        _map: map,
    };
}

function createIndexedDbStub() {
    const records = new Map();
    const makeReq = (handler) => {
        const req = { result: undefined, onsuccess: null, onerror: null };
        queueMicrotask(() => {
            try {
                req.result = handler();
                if (req.onsuccess) req.onsuccess();
            } catch (err) {
                if (req.onerror) req.onerror(err);
            }
        });
        return req;
    };
    return {
        records,
        open() {
            const req = { result: null, onupgradeneeded: null, onsuccess: null, onerror: null, onblocked: null };
            const db = {
                objectStoreNames: { contains: () => true },
                createObjectStore() {},
                transaction() {
                    return {
                        objectStore() {
                            return {
                                get(code) {
                                    return makeReq(() => records.get(code));
                                },
                                put(entry, code) {
                                    records.set(code, entry);
                                    return {};
                                },
                            };
                        },
                    };
                },
            };
            req.result = db;
            queueMicrotask(() => {
                if (req.onupgradeneeded) req.onupgradeneeded();
                if (req.onsuccess) req.onsuccess();
            });
            return req;
        },
    };
}

function createHarness({ metaLinks = [], currentLocale = 'zh_Hans_CN', displayLocale = 'zh_Hans_CN', showFlag = true } = {}) {
    const documentElement = new FakeElement('html');
    documentElement.setAttribute('lang', displayLocale.replace(/_/g, '-'));
    documentElement.setAttribute('data-lang', currentLocale);
    const head = new FakeElement('head');
    const body = new FakeElement('body');
    documentElement.append(head, body);

    for (const item of metaLinks) {
        const link = new FakeHTMLLinkElement(null);
        link.setAttribute('rel', item.rel || 'alternate');
        if (item.hreflang) link.setAttribute('hreflang', item.hreflang);
        link.setAttribute('href', item.href);
        head.append(link);
    }

    const root = new FakeElement('div');
    root.setAttribute('data-i18n-switcher', '');
    root.setAttribute('data-i18n-switcher-id', 'sw-test');
    root.dataset.websiteId = '7';
    root.dataset.i18nDisplayLocale = displayLocale;
    root.dataset.i18nCurrentLocale = currentLocale;
    root.dataset.i18nNavigation = 'path';
    root.setAttribute('data-i18n-show-flag', showFlag ? '1' : '0');
    root.setAttribute('data-i18n-panel-lazy', '1');
    body.append(root);

    const panel = new FakeElement('div');
    panel.setAttribute('data-w-menu-panel', '');
    panel.setAttribute('id', 'sw-test-panel');
    root.append(panel);

    const list = new FakeElement('div');
    list.setAttribute('data-w-language-list', '');
    list.setAttribute('data-i18n-panel-pending', '1');
    const empty = new FakeElement('p');
    empty.setAttribute('data-w-language-empty', '');
    empty.hidden = true;
    list.append(empty);
    panel.append(list);

    const document = {
        documentElement,
        head,
        body,
        createElement(tag) {
            return new FakeElement(tag, document);
        },
        createTextNode(text) {
            return new FakeTextNode(text);
        },
        querySelectorAll(selector) {
            return matchesSelector(documentElement, selector)
                ? [documentElement, ...collectDescendants(documentElement)].filter((el) => matchesSelector(el, selector))
                : collectDescendants(documentElement).filter((el) => matchesSelector(el, selector));
        },
        querySelector(selector) {
            return this.querySelectorAll(selector)[0] || null;
        },
        addEventListener() {},
        cookie: '',
    };

    const localStorage = createStorage();
    const sessionStorage = createStorage();
    const indexedDB = createIndexedDbStub();
    const apiCalls = [];
    const assignedHrefs = [];
    const locationObj = {
        href: 'https://example.com/de/ueber-uns?x=1',
        origin: 'https://example.com',
        pathname: '/de/ueber-uns',
        search: '?x=1',
        hash: '',
        hostname: 'example.com',
        reload() {},
        assign(url) {
            assignedHrefs.push(String(url));
        },
    };

    const sandbox = {
        console: { info() {}, log() {}, warn() {}, error() {} },
        document,
        location: locationObj,
        localStorage,
        sessionStorage,
        indexedDB,
        navigator: { language: displayLocale },
        HTMLElement: FakeElement,
        HTMLAnchorElement: FakeElement,
        HTMLLinkElement: FakeHTMLLinkElement,
        Element: FakeElement,
        CustomEvent: class CustomEvent {},
        FormData: class FormData {},
        URL,
        URLSearchParams,
        Promise,
        Map,
        Set,
        JSON,
        Math,
        Date,
        Object,
        Array,
        String,
        Number,
        Boolean,
        RegExp,
        Error,
        Intl,
        encodeURIComponent,
        decodeURIComponent,
        setTimeout,
        clearTimeout,
        queueMicrotask,
        requestIdleCallback: undefined,
        addEventListener() {},
    };
    sandbox.window = sandbox;
    sandbox.globalThis = sandbox;
    vm.createContext(sandbox);
    vm.runInContext(
        moduleSource
            + '\n;globalThis.__test = { readMetaAlternateLanguages, renderMetaLanguageOptions, refreshLanguageOptionHrefs, navigateLanguageOption, hydrateCountryFlags, readFlagCache, writeFlagCache, shouldShowFlags, normalizeMetaLocaleCode, rebuildPathWithLocale, resolveLanguageNavigationHref, flagMemoryCache };',
        sandbox,
    );

    return { sandbox, api: sandbox.__test, root, panel, list, localStorage, indexedDB, apiCalls, assignedHrefs, locationObj };
}

function mockFlagsApi(h, responder) {
    h.sandbox.Weline = {
        load: async () => {},
        Api: {
            __backend: false,
            resource: async (name) => {
                assert.equal(name, 'i18n');
                return {
                    getCountryFlags: async (params) => {
                        h.apiCalls.push(params.country_codes.slice());
                        return responder(params.country_codes);
                    },
                };
            },
        },
    };
}

function makeFlagSlots(h, codes) {
    const scope = new FakeElement('div');
    scope.setAttribute('data-w-menu-panel', '');
    const slots = {};
    for (const code of codes) {
        const slot = new FakeElement('span');
        slot.setAttribute('data-country-flag', code);
        scope.append(slot);
        slots[code] = slot;
    }
    return { scope, slots };
}

const META_LINKS = [
    { hreflang: 'zh-Hans-CN', href: 'https://example.com/' },
    { hreflang: 'x-default', href: 'https://example.com/' },
    { hreflang: 'en-US', href: 'https://example.com/en/about-us' },
    { hreflang: 'es-ES', href: 'https://example.com/es/sobre-nosotros' },
    { rel: 'alternate', href: 'https://example.com/feed.xml' }, // RSS without hreflang must be ignored
];

test('meta panel reads hreflang links with exact localized URLs and skips x-default', () => {
    const h = createHarness({ metaLinks: META_LINKS, currentLocale: 'en_US', displayLocale: 'zh_Hans_CN' });
    const { api, root, list } = h;

    assert.equal(api.renderMetaLanguageOptions(root, list), true);
    const options = list.querySelectorAll('[data-language-option]');
    assert.equal(options.length, 3, 'zh + en + es options only; x-default and feed excluded');
    assert.equal(options[0].dataset.lang, 'en_US', 'current locale pinned first');
    assert.equal(options[0].getAttribute('href'), 'https://example.com/en/about-us', 'exact meta URL kept');
    assert.equal(options[0].getAttribute('data-i18n-meta-href'), '1');
    assert.equal(options[0].getAttribute('data-i18n-authoritative-href'), '1');
    assert.equal(options[0].getAttribute('data-compact-label'), 'EN');
    assert.ok(options[0].textContent.includes('English') || options[0].textContent.includes('英语'), 'Intl display name rendered');
    const es = options.find((el) => el.dataset.lang === 'es_ES');
    assert.ok(es, 'es-ES maps to internal es_ES');
    assert.equal(es.getAttribute('href'), 'https://example.com/es/sobre-nosotros');
    assert.equal(es.querySelector('[data-country-flag]')?.getAttribute('data-country-flag'), 'es');
    // displayLocale is internal underscore zh_Hans_CN — must be converted to BCP-47 for Intl.DisplayNames.
    const groupLabels = list.querySelectorAll('.w-language-switcher__group-label span').map((el) => el.textContent);
    assert.ok(groupLabels.includes('中国'), 'country group header uses localized country name via BCP-47 Intl tag, got: ' + groupLabels.join(','));
    assert.equal(list.hasAttribute('data-i18n-panel-pending'), true, 'caller owns pending attr cleanup');
});

test('meta options hrefs survive refreshLanguageOptionHrefs and navigateLanguageOption uses meta URL', () => {
    const h = createHarness({ metaLinks: META_LINKS, currentLocale: 'zh_Hans_CN' });
    const { api, root, panel, list, assignedHrefs } = h;
    api.renderMetaLanguageOptions(root, list);
    api.refreshLanguageOptionHrefs(root, panel);

    const es = list.querySelectorAll('[data-language-option]').find((el) => el.dataset.lang === 'es_ES');
    assert.equal(es.getAttribute('href'), 'https://example.com/es/sobre-nosotros', 'not overwritten by /es_ES/de/ueber-uns rebuild');

    api.navigateLanguageOption(es, root);
    assert.deepEqual(assignedHrefs, ['https://example.com/es/sobre-nosotros']);
});

test('long hyphenated storefront slugs never hoist locale into suffix (/slug/es_ES regression)', () => {
    const h = createHarness();
    const { api } = h;
    assert.equal(api.rebuildPathWithLocale('/fcdc-customization-oem', 'es_ES', ''), '/es_ES/fcdc-customization-oem');
    assert.equal(api.rebuildPathWithLocale('/USD/fcdc-customization-oem', 'es_ES', ''), '/USD/es_ES/fcdc-customization-oem');
    assert.equal(api.rebuildPathWithLocale('/fcdc-customization-oem', 'zh_Hans_CN', ''), '/zh_Hans_CN/fcdc-customization-oem');

    // resolveLanguageNavigationHref must not override urlWithLang with /{slug}/es_ES either.
    h.sandbox.window.urlWithLang = (p, lang) => (lang === 'zh_Hans_CN' ? '/fcdc-customization-oem' : `/${lang}/fcdc-customization-oem`);
    h.locationObj.pathname = '/fcdc-customization-oem';
    assert.equal(api.resolveLanguageNavigationHref('es_ES', '', ''), 'https://example.com/es_ES/fcdc-customization-oem');

    // Backend area still hoists opaque area keys.
    h.sandbox.document.documentElement.setAttribute('data-w-area', 'backend');
    assert.equal(
        api.rebuildPathWithLocale('/jRaxfEJaRUyO6ZBOA3wJX8bituje6oqH/cms/page', 'en_US', ''),
        '/jRaxfEJaRUyO6ZBOA3wJX8bituje6oqH/en_US/cms/page',
    );
});

test('malformed meta URL with trailing locale segment is normalized to locale prefix', () => {
    const h = createHarness({
        metaLinks: [
            { hreflang: 'es-ES', href: 'https://example.com/fcdc-customization-oem/es_ES' },
            { hreflang: 'zh-Hans-CN', href: 'https://example.com/fcdc-customization-oem' },
            { hreflang: 'fr-FR', href: 'https://example.com/fr_FR' }, // valid bare locale homepage must stay /fr_FR
        ],
        currentLocale: 'zh_Hans_CN',
    });
    assert.equal(h.api.renderMetaLanguageOptions(h.root, h.list), true);
    const opts = h.list.querySelectorAll('[data-language-option]');
    const es = opts.find((el) => el.dataset.lang === 'es_ES');
    assert.equal(es.getAttribute('href'), 'https://example.com/es_ES/fcdc-customization-oem');
    const fr = opts.find((el) => el.dataset.lang === 'fr_FR');
    assert.equal(fr.getAttribute('href'), 'https://example.com/fr_FR', 'bare /fr_FR language homepage is valid and untouched');
});

test('missing or invalid meta links return false so API fallback can run', () => {
    const h = createHarness({ metaLinks: [{ hreflang: 'x-default', href: 'https://example.com/' }] });
    assert.equal(h.api.renderMetaLanguageOptions(h.root, h.list), false);
    assert.equal(h.api.normalizeMetaLocaleCode('x-default'), '');
    assert.equal(h.api.normalizeMetaLocaleCode('zh-Hans-CN'), 'zh_Hans_CN');
    assert.equal(h.api.normalizeMetaLocaleCode('pt-BR'), 'pt_BR');
});

test('flags fetch missing only once, persist large SVG in IndexedDB, and negative-cache missing codes', async () => {
    const h = createHarness();
    const bigSvg = '<svg xmlns="http://www.w3.org/2000/svg">' + 'x'.repeat(13000) + '</svg>';
    mockFlagsApi(h, (codes) => ({
        flags: {
            ...(codes.includes('us') ? { us: { svg: '<svg id="us"></svg>', sha256: 'a', version: 'flag-icons-4x3-v1' } } : {}),
            ...(codes.includes('es') ? { es: { svg: bigSvg, sha256: 'b', version: 'flag-icons-4x3-v1' } } : {}),
        },
        missing: ['qq'],
        version: 'flag-icons-4x3-v1',
    }));

    const first = makeFlagSlots(h, ['us', 'es', 'qq']);
    await h.api.hydrateCountryFlags([first.scope], { mode: 'panel' });
    assert.equal(h.apiCalls.length, 1, 'single batch for 3 flags');
    assert.deepEqual(Array.from(h.apiCalls[0]).sort(), ['es', 'qq', 'us']);
    assert.ok(first.slots.us.querySelector('img.w-flag-icon'), 'us painted');
    assert.ok(first.slots.es.querySelector('img.w-flag-icon'), 'es painted');
    assert.ok(h.localStorage.getItem('weline.i18n.flag.v1.us'), 'small flag persisted in localStorage');
    assert.equal(h.localStorage.getItem('weline.i18n.flag.v1.es'), null, 'large flag kept out of localStorage');
    await new Promise((resolve) => setTimeout(resolve, 20));
    assert.ok(h.indexedDB.records.has('es'), 'large flag persisted in IndexedDB');
    assert.ok(h.localStorage.getItem('weline.i18n.flag.missing.v1').includes('qq'), 'missing code negative-cached');

    // Simulate next page load (memory cache cleared, browser storage retained).
    h.api.flagMemoryCache.clear();
    const second = makeFlagSlots(h, ['us', 'es', 'qq']);
    await h.api.hydrateCountryFlags([second.scope], { mode: 'panel' });
    assert.equal(h.apiCalls.length, 1, 'zero new API calls when all flags are cached or negative-cached');
    assert.ok(second.slots.us.querySelector('img.w-flag-icon'));
    assert.ok(second.slots.es.querySelector('img.w-flag-icon'), 'es restored from IndexedDB');

    // Only a brand-new country triggers an API request.
    const third = makeFlagSlots(h, ['us', 'fr', 'qq']);
    await h.api.hydrateCountryFlags([third.scope], { mode: 'panel' });
    assert.equal(h.apiCalls.length, 2);
    assert.deepEqual(Array.from(h.apiCalls[1]), ['fr'], 'only uncached country requested');
});

test('flag batching caps groups at API limit 16', async () => {
    const h = createHarness();
    mockFlagsApi(h, (codes) => ({
        flags: Object.fromEntries(codes.map((code) => [code, { svg: `<svg id="${code}"></svg>` }])),
        missing: [],
        version: 'flag-icons-4x3-v1',
    }));
    const letters = 'abcdefghijklmnopqrstuvwxyz';
    const codes = Array.from({ length: 20 }, (_, i) => String.fromCharCode(97 + Math.floor(i / 26)) + letters[i % 26]);
    const { scope } = makeFlagSlots(h, codes);
    await h.api.hydrateCountryFlags([scope], { mode: 'panel' });
    assert.deepEqual(h.apiCalls.map((g) => g.length), [16, 4]);
});

test('show-flag=false emits no flag slots and never calls flag API', async () => {
    const h = createHarness({ metaLinks: META_LINKS, showFlag: false });
    mockFlagsApi(h, () => {
        throw new Error('flag API must not be called when show-flag=0');
    });
    const { api, root, list } = h;
    assert.equal(api.shouldShowFlags(root), false);
    assert.equal(api.renderMetaLanguageOptions(root, list), true);
    assert.equal(list.querySelectorAll('[data-country-flag]').length, 0, 'no flag slots in meta options');

    const { scope } = makeFlagSlots(h, ['us', 'de']);
    await api.hydrateCountryFlags([root, scope], { mode: 'panel' });
    assert.equal(h.apiCalls.length, 0, 'zero flag API calls');
});
