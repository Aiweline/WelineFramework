<?php

declare(strict_types=1);

namespace Weline\App\Controller\Frontend;

use Weline\App\Service\Pwa\PwaManifestBuilder;
use Weline\Framework\App\Env;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\App\State;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Response;
use Weline\Framework\Manager\ObjectManager;
use Weline\Websites\Data\WebsiteData;

/**
 * 店面 PWA 三件套（manifest / service worker / 图标）。
 *
 * 路由：/manifest.webmanifest、/sw.js、/pwa-icon-192.png、/pwa-icon-512.png
 * （由 App\Controller\Router 拥有，App\Observer\ProcessAppUriBefore 只做事件适配）
 *
 * manifest 数据面由 PwaManifestBuilder 从 Website 品牌 + 当前 lang/currency 生成；
 * head 标签由 App 的 Theme hook 注入，随页面进入 FPC，不再写死站点主题文件。
 */
class Pwa extends FrontendController
{
    public function manifest(): Response
    {
        $websiteId = $this->resolveWebsiteId();
        $lang = $this->resolveLang();
        $currency = $this->resolveCurrency();
        $builder = ObjectManager::getInstance(PwaManifestBuilder::class);
        $payload = $builder->build($websiteId, $lang, $currency, $this->origin());

        $response = Response::text(
            (string)\json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
            200,
            'application/manifest+json; charset=utf-8'
        );
        $response->setHeader('Cache-Control', 'public, max-age=3600, stale-while-revalidate=86400');
        $response->setHeader('Vary', 'Accept-Language');
        $response->setHeader('X-Content-Type-Options', 'nosniff');
        $this->request->getResponse()->setHeader('Content-Type', 'application/manifest+json; charset=utf-8');
        if ($lang !== '') {
            $response->setHeader('Content-Language', \str_replace('_', '-', $lang));
        }

        return $response;
    }

    public function sw(): Response
    {
        $js = <<<'JS'
// v5（2026-11-30）： bump 代际以驱逐旧 cache-first SW 沉淀的毒缓存
// （v4 及之前 cache-first 策略把静态资产永久钉在旧字节上，activate 时
// 异名缓存全删正好清毒）；同时给资产缓存加上限——network-first 路径对
// 每个 GET 资产都 cache.put 且版本号轮换后旧条目永不复用，单用户数日
// 即沉淀 1700+ 条（上百 MB），超限触发浏览器整源 storage 核 eviction。
const CACHE = 'weline-shell-v5';
const CACHE_MAX_ENTRIES = 200;
// Do not precache manifest: lang/currency query variants + CF edge must stay fresh,
// otherwise mixed-content http:// icon src from an old shell cache fails BP audits.
const PRECACHE = ['/pwa-icon-192.png'];
// keys() 按插入序返回，超出上限时驱逐最老条目。
function trimCache(cache) {
  return cache.keys().then((keys) => {
    if (keys.length <= CACHE_MAX_ENTRIES) return;
    const excess = keys.slice(0, keys.length - CACHE_MAX_ENTRIES);
    return Promise.all(excess.map((k) => cache.delete(k)));
  }).catch(() => {});
}
function cachePut(req, res) {
  caches.open(CACHE).then((c) =>
    c.put(req, res).then(() => trimCache(c))
  ).catch(() => {});
}
self.addEventListener('install', (e) => {
  self.skipWaiting();
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll(PRECACHE).catch(() => {})));
});
self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});
self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  // Always network for manifests so PWA icon scheme fixes publish immediately.
  if (url.pathname === '/manifest.webmanifest' || url.pathname === '/site.webmanifest') {
    e.respondWith(fetch(req, { cache: 'no-store' }).catch(() => caches.match(req)));
    return;
  }
  const isAsset = /\.(?:css|js|mjs|png|jpe?g|webp|avif|svg|ico|woff2?|ttf|otf)(?:$|\?)/i.test(url.pathname);
  if (isAsset) {
    // 静态资源：网络优先（带条件校验），断网回缓存。
    // 站点静态资源 URL 不带内容指纹（_weline_dev 不随文件改动变化），
    // 旧策略「缓存优先」会把改过的 CSS/JS 永久钉在旧字节上；
    // cache:'no-cache' 让每次请求都与服务端 ETag/Last-Modified 校验，
    // 未改动时是 304，改动后立即拿到新内容。
    e.respondWith(
      fetch(req, { cache: 'no-cache' }).then((res) => {
        if (res && res.ok) {
          cachePut(req, res.clone());
        }
        return res;
      }).catch(() => caches.match(req).then((hit) => hit || Response.error()))
    );
    return;
  }
  // 页面：断网回缓存（不缓存后台/API）。
  // 仅离线兜底：在线时绝不 respondWith 重新 fetch 导航请求。
  // SW 里 fetch(req) 发出的请求 Sec-Fetch-Dest 会塌缩为 empty，
  // 后台页面凭证（backend attestation）据此拒绝铸造，主题编辑器等
  // auth=backend 接口会全部 403（「不满足操作授权要求」）。在线导航
  // 直接放行给浏览器原生处理，凭证正常铸造；断网时才回缓存。
  const isNavigation = req.mode === 'navigate'
    || (req.headers.get('accept') || '').includes('text/html');
  if (isNavigation && navigator.onLine === false) {
    e.respondWith(
      fetch(req).then((res) => {
        cachePut(req, res.clone());
        return res;
      }).catch(() => caches.match(req).then((hit) => hit || caches.match('/')))
    );
  }
});
JS;
        $response = Response::text($js, 200, 'application/javascript; charset=utf-8');
        $response->setHeader('Service-Worker-Allowed', '/');
        $response->setHeader('Cache-Control', 'no-cache, must-revalidate');
        $response->setHeader('X-Content-Type-Options', 'nosniff');
        $this->request->getResponse()->setHeader('Content-Type', 'application/javascript; charset=utf-8');

        return $response;
    }

    public function icon192(): Response
    {
        return $this->icon('icon-192.png');
    }

    public function icon512(): Response
    {
        return $this->icon('icon-512.png');
    }

    private function icon(string $file): Response
    {
        $path = BP . 'app/code/Weline/App/view/statics/pwa/' . $file;
        if (!is_file($path)) {
            return Response::text('not found', 404, 'text/plain; charset=utf-8');
        }
        $response = Response::text((string)file_get_contents($path), 200, 'image/png');
        $response->setHeader('Cache-Control', 'public, max-age=604800');
        $this->request->getResponse()->setHeader('Content-Type', 'image/png');

        return $response;
    }

    private function origin(): string
    {
        // CF Flexible / satellite :80 often makes isSecure() false while the
        // public surface is HTTPS. Prefer forwarded proto, then force https for
        // public storefront hosts so PWA icon src never emits mixed content.
        $forwarded = \strtolower(\trim((string)(
            $this->request->getServer('HTTP_X_FORWARDED_PROTO')
            ?: $this->request->getServer('HTTP_X_FORWARDED_SCHEME')
            ?: ''
        )));
        if (\str_contains($forwarded, ',')) {
            $forwarded = \trim(\explode(',', $forwarded, 2)[0]);
        }
        $scheme = $forwarded === 'https' || $forwarded === 'http'
            ? $forwarded
            : ($this->request->isSecure() ? 'https' : 'http');
        $host = (string)(
            $this->request->getServer('HTTP_HOST')
            ?: $this->request->getServer('SERVER_NAME')
            ?: 'localhost'
        );
        $hostLower = \strtolower(\preg_replace('/:\d+$/', '', $host) ?? $host);
        if ($scheme !== 'https' && $this->shouldForceHttps($hostLower)) {
            $scheme = 'https';
        }

        return $scheme . '://' . $host;
    }

    /**
     * CF Flexible / 反代场景下需要强制 https 的主机后缀。
     *
     * 站点域名不写死在代码里：由 env.php 的 pwa.force_https_host_suffixes 提供
     * （数组或逗号分隔字符串）。未配置时不强制，交给 forwarded proto / isSecure 判定。
     */
    private function shouldForceHttps(string $hostLower): bool
    {
        $configured = Env::get('pwa.force_https_host_suffixes', []);
        if (\is_string($configured)) {
            $configured = \explode(',', $configured);
        }
        if (!\is_array($configured)) {
            return false;
        }

        foreach ($configured as $suffix) {
            $suffix = \strtolower(\trim((string)$suffix));
            if ($suffix !== '' && \str_ends_with($hostLower, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private function resolveWebsiteId(): int
    {
        try {
            $websiteId = WelineEnv::getWebsiteId();
            if ($websiteId !== null) {
                return $websiteId;
            }
        } catch (\Throwable) {
        }
        try {
            return (int)(WebsiteData::getWebsiteId() ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function resolveLang(): string
    {
        $candidate = \trim((string)($this->request->getParam('lang', $this->request->getParam('locale', '')) ?? ''));
        if ($candidate !== '') {
            try {
                $normalized = State::normalizeLanguageCode($candidate);
                if ($normalized !== '' && State::isAllowedLanguageCode($normalized)) {
                    return $normalized;
                }
            } catch (\Throwable) {
            }
        }

        try {
            $lang = \trim((string)WelineEnv::getLang());
            if ($lang !== '') {
                return $lang;
            }
        } catch (\Throwable) {
        }
        try {
            return State::resolveAreaDefaultLanguage();
        } catch (\Throwable) {
            return '';
        }
    }

    private function resolveCurrency(): string
    {
        $candidate = \strtoupper(\trim((string)($this->request->getParam('currency', '') ?? '')));
        if ($candidate !== '') {
            try {
                if (State::isAllowedCurrencyCode($candidate)) {
                    return $candidate;
                }
            } catch (\Throwable) {
            }
        }

        try {
            $currency = \strtoupper(\trim((string)WelineEnv::getCurrency()));
            if ($currency !== '') {
                return $currency;
            }
        } catch (\Throwable) {
        }
        try {
            return State::resolveWebsiteDefaultCurrency();
        } catch (\Throwable) {
            return '';
        }
    }
}
