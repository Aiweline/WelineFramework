<?php
declare(strict_types=1);

/**
 * HTTP 状态回执页渲染器。
 *
 * 统一 FPM / WLS / NoRouter / 异常生产页的自定义错误页加载：
 * - 优先 `pub/errors/{code}.php`
 * - 其次 `pub/errors/default.php`
 * - 最后内置 HTML
 * - 可选事件 `Weline_Framework_Http::error_page_render` 整页覆盖
 */

namespace Weline\Framework\Http;

use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Http\Fpc\StorefrontNotFoundFpcStore;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\FiberOutputBuffer;

final class ErrorPageRenderer
{
    /**
     * @param array{
     *   home_href?: string,
     *   request_id?: string,
     *   prefer_json?: bool,
     *   accept?: string,
     *   detail?: string,
     *   is_dev?: bool
     * } $context
     */
    public static function render(int $statusCode, string $message = '', array $context = []): string
    {
        $statusCode = self::normalizeStatusCode($statusCode);
        $catalog = self::catalogEntry($statusCode);
        $statusText = $catalog['status_text'];
        $message = \trim($message) !== '' ? $message : $statusText;
        $isDev = \array_key_exists('is_dev', $context)
            ? (bool)$context['is_dev']
            : self::detectDevMode();

        if (self::wantsJson($context)) {
            return self::renderJson($statusCode, $statusText, $message, $context);
        }

        // 404 frontend: serve the theme-rendered 404 from the per-language special FPC.
        // skip_static keeps publish / warm passes from re-entering the cache.
        if ($statusCode === 404 && empty($context['skip_static']) && !self::requestAreaIsBackend($context)) {
            $storefrontHtml = self::renderStorefrontNotFound($context);
            if ($storefrontHtml !== null) {
                return $storefrontHtml;
            }
        }

        $vars = [
            'statusCode' => $statusCode,
            'statusText' => $statusText,
            'message' => $message,
            // Catalog copy is Chinese source; translate for storefront locales.
            'pageTitle' => self::translateCatalogCopy((string)$catalog['title']),
            'pageLead' => self::translateCatalogCopy((string)$catalog['lead']),
            'pageHint' => self::translateCatalogCopy((string)$catalog['hint']),
            // D-FW-15b：壳级本地化三件套一并下发——pub/errors/_shell.php 与
            // builtinHtml 共用同一解析，模板缺失时回退中文源码（不劣于现状）。
            'htmlLang' => self::resolveShellHtmlLang(),
            'backHomeLabel' => self::translateCatalogCopy('返回首页'),
            'backPrevLabel' => self::translateCatalogCopy('返回上一页'),
            'homeHref' => self::resolveHomeHref($context),
            'requestId' => self::resolveRequestId($context),
            'detail' => (string)($context['detail'] ?? ''),
            'isDev' => $isDev,
            'accent' => $catalog['accent'],
        ];

        $html = self::dispatchOverride($vars);
        if ($html !== null) {
            return $html;
        }

        $base = \defined('BP') ? (string)BP : '';
        $candidates = [
            $base . 'pub/errors/' . $statusCode . '.php',
            $base . 'pub/errors/default.php',
        ];
        foreach ($candidates as $file) {
            if ($file !== '' && \is_file($file) && \is_readable($file)) {
                $rendered = self::includeTemplate($file, $vars);
                if ($rendered !== '') {
                    return $rendered;
                }
            }
        }

        return self::builtinHtml($vars);
    }

    public static function statusText(int $statusCode): string
    {
        return self::catalogEntry(self::normalizeStatusCode($statusCode))['status_text'];
    }

    /**
     * @return array{status_text: string, title: string, lead: string, hint: string, accent: string}
     */
    public static function catalogEntry(int $statusCode): array
    {
        $statusCode = self::normalizeStatusCode($statusCode);
        $map = [
            400 => [
                'status_text' => 'Bad Request',
                'title' => '请求无效',
                'lead' => '服务器无法理解本次请求。',
                'hint' => '请检查地址与参数后重试。',
                'accent' => 'warn',
            ],
            401 => [
                'status_text' => 'Unauthorized',
                'title' => '需要登录',
                'lead' => '当前页面需要有效身份才能访问。',
                'hint' => '请登录后再试，或返回首页。',
                'accent' => 'warn',
            ],
            403 => [
                'status_text' => 'Forbidden',
                'title' => '无权访问',
                'lead' => '你没有权限查看此内容。',
                'hint' => '如需访问，请联系站点管理员。',
                'accent' => 'warn',
            ],
            404 => [
                'status_text' => 'Not Found',
                'title' => '抱歉，找不到您要的页面',
                'lead' => '您访问的链接可能已失效，或该页面已被移除。',
                'hint' => '请检查网址是否输入正确，或返回首页继续购物。',
                'accent' => 'neutral',
            ],
            405 => [
                'status_text' => 'Method Not Allowed',
                'title' => '方法不被允许',
                'lead' => '当前请求方法不被此地址支持。',
                'hint' => '请改用正确的 HTTP 方法后重试。',
                'accent' => 'warn',
            ],
            410 => [
                'status_text' => 'Gone',
                'title' => '资源已下线',
                'lead' => '该地址对应的内容已永久移除。',
                'hint' => '请返回首页查找可用入口。',
                'accent' => 'neutral',
            ],
            413 => [
                'status_text' => 'Payload Too Large',
                'title' => '请求体过大',
                'lead' => '提交的内容超过服务器允许大小。',
                'hint' => '请减小文件或拆分后再试。',
                'accent' => 'warn',
            ],
            422 => [
                'status_text' => 'Unprocessable Entity',
                'title' => '无法处理请求',
                'lead' => '请求格式正确，但语义无法处理。',
                'hint' => '请核对提交数据后重试。',
                'accent' => 'warn',
            ],
            429 => [
                'status_text' => 'Too Many Requests',
                'title' => '请求过于频繁',
                'lead' => '短时间内请求次数过多，已被限流。',
                'hint' => '请稍候再试。',
                'accent' => 'warn',
            ],
            500 => [
                'status_text' => 'Internal Server Error',
                'title' => '服务器错误',
                'lead' => '处理请求时发生意外错误。',
                'hint' => '我们已记录问题，请稍后重试。',
                'accent' => 'danger',
            ],
            502 => [
                'status_text' => 'Bad Gateway',
                'title' => '网关错误',
                'lead' => '上游服务返回了无效响应。',
                'hint' => '请稍后重试；若持续出现请联系运维。',
                'accent' => 'danger',
            ],
            503 => [
                'status_text' => 'Service Unavailable',
                'title' => '服务暂不可用',
                'lead' => '服务正在维护或暂时过载。',
                'hint' => '请稍后再访问。',
                'accent' => 'warn',
            ],
            504 => [
                'status_text' => 'Gateway Timeout',
                'title' => '网关超时',
                'lead' => '上游服务未能及时响应。',
                'hint' => '请稍后重试。',
                'accent' => 'danger',
            ],
        ];

        if (isset($map[$statusCode])) {
            return $map[$statusCode];
        }

        return [
            'status_text' => 'Error',
            'title' => '请求无法完成',
            'lead' => '服务器返回了状态码 ' . $statusCode . '。',
            'hint' => '请返回首页或稍后重试。',
            'accent' => $statusCode >= 500 ? 'danger' : 'neutral',
        ];
    }

    public static function defaultMessage(int $statusCode): string
    {
        return self::catalogEntry($statusCode)['status_text'];
    }

    private static function normalizeStatusCode(int $statusCode): int
    {
        if ($statusCode < 100 || $statusCode > 599) {
            return 500;
        }

        return $statusCode;
    }

    private static function translateCatalogCopy(string $text): string
    {
        $text = \trim($text);
        if ($text === '') {
            return '';
        }
        // Phrase __() + State/StorefrontRenderContext locale — no Theme WidgetI18n soft-pull.
        try {
            if (\function_exists('__')) {
                return (string)__($text);
            }
        } catch (\Throwable) {
        }

        return $text;
    }

    /**
     * BCP-47 html lang for the fallback shell, resolved the same way the rest of
     * the document is localized (override-aware via WelineEnv::getLang). Falls
     * back to zh-CN only when even the env layer cannot answer (early-boot CLI).
     */
    private static function resolveShellHtmlLang(): string
    {
        try {
            if (\class_exists(WelineEnv::class)) {
                $lang = \trim((string)WelineEnv::getLang());
                if ($lang !== '') {
                    return \str_replace('_', '-', $lang);
                }
            }
        } catch (\Throwable) {
        }

        return 'zh-CN';
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function wantsJson(array $context): bool
    {
        if (\array_key_exists('prefer_json', $context)) {
            return (bool)$context['prefer_json'];
        }

        $accept = \strtolower((string)($context['accept'] ?? ''));
        if ($accept === '' && \class_exists(WelineEnv::class, false)) {
            try {
                $accept = \strtolower((string)WelineEnv::server('HTTP_ACCEPT', ''));
            } catch (\Throwable) {
                $accept = '';
            }
        }

        if ($accept === '') {
            return false;
        }

        if (\str_contains($accept, 'application/json')) {
            return !\str_contains($accept, 'text/html')
                || \strpos($accept, 'application/json') < (\strpos($accept, 'text/html') ?: \PHP_INT_MAX);
        }

        return false;
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function renderJson(int $statusCode, string $statusText, string $message, array $context): string
    {
        $payload = [
            'ok' => false,
            'status' => $statusCode,
            'error' => $statusText,
            'message' => $message,
        ];
        $requestId = self::resolveRequestId($context);
        if ($requestId !== '') {
            $payload['request_id'] = $requestId;
        }
        if (!empty($context['detail']) && self::detectDevMode()) {
            $payload['detail'] = (string)$context['detail'];
        }

        return (string)\json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $vars
     */
    private static function dispatchOverride(array $vars): ?string
    {
        try {
            if (!\class_exists(ObjectManager::class, false) && !\class_exists(ObjectManager::class)) {
                return null;
            }
            /** @var EventsManager $events */
            $events = ObjectManager::getInstance(EventsManager::class);
            $data = new DataObject([
                'status_code' => $vars['statusCode'],
                'status_text' => $vars['statusText'],
                'message' => $vars['message'],
                'page_title' => $vars['pageTitle'],
                'page_lead' => $vars['pageLead'],
                'page_hint' => $vars['pageHint'],
                'home_href' => $vars['homeHref'],
                'request_id' => $vars['requestId'],
                'detail' => $vars['detail'],
                'is_dev' => $vars['isDev'],
                'html' => '',
            ]);
            $events->dispatch('Weline_Framework_Http::error_page_render', $data);
            $html = \trim((string)$data->getData('html'));
            return $html !== '' ? $html : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $vars
     */
    private static function includeTemplate(string $file, array $vars): string
    {
        FiberOutputBuffer::beginCapture();
        try {
            // Expose both camelCase and legacy names for site overrides.
            $statusCode = (int)$vars['statusCode'];
            $statusText = (string)$vars['statusText'];
            $message = (string)$vars['message'];
            $msg = $message;
            $code = $statusCode;
            $pageTitle = (string)$vars['pageTitle'];
            $pageLead = (string)$vars['pageLead'];
            $pageHint = (string)$vars['pageHint'];
            $homeHref = (string)$vars['homeHref'];
            $requestId = (string)$vars['requestId'];
            $detail = (string)$vars['detail'];
            $isDev = (bool)$vars['isDev'];
            $accent = (string)$vars['accent'];
            // D-FW-15b 壳级本地化三件套（模板缺 key 时回退中文源码，不劣于现状）。
            $htmlLang = (string)($vars['htmlLang'] ?? 'zh-CN');
            $backHomeLabel = (string)($vars['backHomeLabel'] ?? '返回首页');
            $backPrevLabel = (string)($vars['backPrevLabel'] ?? '返回上一页');
            include $file;
            return FiberOutputBuffer::endCapture();
        } catch (\Throwable) {
            FiberOutputBuffer::discardCapture();
            return '';
        }
    }

    /**
     * @param array<string, mixed> $vars
     */
    private static function builtinHtml(array $vars): string
    {
        $statusCode = (int)$vars['statusCode'];
        $statusText = \htmlspecialchars((string)$vars['statusText'], ENT_QUOTES, 'UTF-8');
        $pageTitle = \htmlspecialchars((string)$vars['pageTitle'], ENT_QUOTES, 'UTF-8');
        $pageLead = \htmlspecialchars((string)$vars['pageLead'], ENT_QUOTES, 'UTF-8');
        $pageHint = \htmlspecialchars((string)$vars['pageHint'], ENT_QUOTES, 'UTF-8');
        $message = \htmlspecialchars((string)$vars['message'], ENT_QUOTES, 'UTF-8');
        $homeHref = \htmlspecialchars((string)$vars['homeHref'], ENT_QUOTES, 'UTF-8');
        $requestId = \htmlspecialchars((string)$vars['requestId'], ENT_QUOTES, 'UTF-8');
        $detail = \htmlspecialchars((string)$vars['detail'], ENT_QUOTES, 'UTF-8');
        $showDetail = (bool)$vars['isDev'] && $detail !== '';
        $accent = (string)($vars['accent'] ?? 'neutral');
        // D-FW-15b（2026-11-28 生产实证）：兜底壳曾把 lang/按钮文案硬编码中文——
        // en_US 404 叶渲染出 <html lang="zh-CN">+「返回首页/返回上一页」中文按钮，
        // 与已翻译的标题/导语同页混语。壳是**面向访客**的最后防线，必须与
        // translateCatalogCopy 同通道本地化；lang 取当前解析 locale（override 感知），
        // 连 WelineEnv 都不可用时才回退 zh-CN。
        $htmlLang = self::resolveShellHtmlLang();
        $backHomeLabel = \htmlspecialchars(self::translateCatalogCopy('返回首页'), ENT_QUOTES, 'UTF-8');
        $backPrevLabel = \htmlspecialchars(self::translateCatalogCopy('返回上一页'), ENT_QUOTES, 'UTF-8');
        $codeClass = 'w-error-code' . match ($accent) {
            'danger' => ' is-danger',
            'warn' => ' is-warn',
            default => '',
        };
        $requestMeta = $requestId !== ''
            ? '<p class="w-error-meta">Request ID: ' . $requestId . '</p>'
            : '';
        $detailBlock = $showDetail
            ? '<pre class="w-error-detail">' . $detail . '</pre>'
            : '';
        $messageBlock = $message !== '' && $message !== $statusText
            ? '<p class="w-error-msg">' . $message . '</p>'
            : '';
        $homeJs = \json_encode((string)$vars['homeHref'] !== '' ? (string)$vars['homeHref'] : '/', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $fontFaceCss = self::resolveUiFontFaceCss();

        return <<<HTML
<!DOCTYPE html>
<html lang="{$htmlLang}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>{$statusCode} · {$pageTitle}</title>
    <style>
{$fontFaceCss}
        :root { color-scheme: light; --ink:#0f172a; --muted:#64748b; --line:#e2e8f0; --bg:#f8fafc; --card:#fff; --accent:#0f766e; --danger:#b91c1c; --warn:#b45309; }
        * { box-sizing: border-box; }
        body { margin:0; min-height:100vh; display:grid; place-items:center; padding:24px; font-family:"Noto Sans SC","Segoe UI",sans-serif; color:var(--ink); background: radial-gradient(1200px 600px at 10% -10%, #ccfbf1 0%, transparent 55%), radial-gradient(900px 500px at 100% 0%, #e2e8f0 0%, transparent 50%), var(--bg); }
        .w-error { width:min(560px,100%); background:var(--card); border:1px solid var(--line); border-radius:18px; padding:36px 32px; box-shadow:0 18px 50px rgba(15,23,42,.06); }
        .w-error-code { font-family:ui-monospace,monospace; font-size:clamp(3rem,8vw,4.5rem); font-weight:600; letter-spacing:-.04em; line-height:1; color:var(--accent); margin:0 0 12px; }
        .w-error-code.is-danger { color:var(--danger); }
        .w-error-code.is-warn { color:var(--warn); }
        h1 { margin:0 0 10px; font-size:1.5rem; font-weight:650; letter-spacing:-.02em; }
        .w-error-lead,.w-error-hint,.w-error-msg,.w-error-meta { margin:0 0 10px; color:var(--muted); line-height:1.55; }
        .w-error-msg { color:var(--ink); }
        .w-error-actions { display:flex; flex-wrap:wrap; gap:10px; margin-top:22px; }
        .w-error-actions a, .w-error-actions button { appearance:none; border:1px solid var(--line); background:#fff; color:var(--ink); text-decoration:none; border-radius:999px; padding:10px 16px; font:inherit; cursor:pointer; }
        .w-error-actions a.primary { background:var(--ink); border-color:var(--ink); color:#fff; }
        .w-error-detail { margin-top:18px; padding:12px; border-radius:10px; background:#0f172a; color:#e2e8f0; font-size:12px; overflow:auto; max-height:220px; }
    </style>
</head>
<body>
    <main class="w-error" role="alert">
        <p class="{$codeClass}">{$statusCode}</p>
        <h1>{$pageTitle}</h1>
        <p class="w-error-lead">{$pageLead}</p>
        {$messageBlock}
        <p class="w-error-hint">{$pageHint}</p>
        {$requestMeta}
        {$detailBlock}
        <div class="w-error-actions">
            <a class="primary" href="{$homeHref}">{$backHomeLabel}</a>
            <button type="button" data-w-error-back>{$backPrevLabel}</button>
        </div>
    </main>
    <script>
        document.addEventListener('click', function (e) {
            var btn = e.target && e.target.closest && e.target.closest('[data-w-error-back]');
            if (!btn) return;
            if (window.history.length > 1) { window.history.back(); return; }
            window.location.href = {$homeJs};
        });
    </script>
</body>
</html>
HTML;
    }

    private static function resolveUiFontFaceCss(): string
    {
        try {
            if (!\class_exists(ObjectManager::class, false) && !\class_exists(ObjectManager::class)) {
                return '';
            }
            /** @var EventsManager $events */
            $events = ObjectManager::getInstance(EventsManager::class);
            $data = new DataObject([
                'font_face_css' => '',
            ]);
            $events->dispatch('Weline_Framework_Http::error_page_assets', $data);
            $css = \trim((string)$data->getData('font_face_css'));
            if ($css === '' || \str_starts_with($css, '/*')) {
                return '';
            }

            return $css;
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function resolveHomeHref(array $context): string
    {
        $home = \trim((string)($context['home_href'] ?? ''));
        if ($home !== '') {
            return $home;
        }

        return '/';
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function resolveRequestId(array $context): string
    {
        $id = \trim((string)($context['request_id'] ?? ''));
        if ($id !== '') {
            return $id;
        }

        try {
            if (\function_exists('w_env')) {
                $id = \trim((string)\w_env('request.id', ''));
                if ($id !== '') {
                    return $id;
                }
            }
        } catch (\Throwable) {
        }

        return '';
    }

    private static function detectDevMode(): bool
    {
        if (\defined('DEV')) {
            return (bool)DEV;
        }
        try {
            if (\class_exists(\Weline\Framework\App\Env::class, false) || \class_exists(\Weline\Framework\App\Env::class)) {
                return (bool)\Weline\Framework\App\Env::getInstance()->getConfig('debug');
            }
        } catch (\Throwable) {
        }

        return false;
    }

    /**
     * 后台缺页用框架错误页。店面静态 404 只服务前台。
     *
     * @param array<string, mixed> $context
     */
    private static function requestAreaIsBackend(array $context): bool
    {
        $area = \strtolower(\trim((string) ($context['area'] ?? '')));
        if ($area === '') {
            try {
                $area = \strtolower(\trim(WelineEnv::getArea()));
            } catch (\Throwable $throwable) {
                \error_log('ErrorPageRenderer could not read the request area: ' . $throwable->getMessage());

                return false;
            }
        }

        return $area === 'backend' || $area === 'rest_backend';
    }

    /**
     * Frontend 404: serve the theme-rendered 404 from the per-language special FPC.
     * On miss, ask the theme (via event) to render `not_found`, then cache it.
     *
     * @param array<string, mixed> $context
     */
    private static function renderStorefrontNotFound(array $context): ?string
    {
        if (!\class_exists(StorefrontNotFoundFpcStore::class)) {
            return null;
        }

        try {
            [$path, $query, $cookie, $host] = self::resolveNotFoundRequestParts($context);

            $lang = StorefrontLocale::resolveLang($path !== '' ? $path : '/', $query, $cookie);
            $websiteCode = self::resolveWebsiteCode();

            $hit = StorefrontNotFoundFpcStore::read($websiteCode, $lang);
            if ($hit !== null) {
                return $hit['body'];
            }

            return StorefrontNotFoundFpcStore::withBuildLock(
                $websiteCode,
                $lang,
                static function () use ($websiteCode, $lang, $host, $path, $query, $cookie): ?string {
                    $html = self::dispatchStorefrontNotFoundRender([
                        'status_code' => 404,
                        'area' => 'frontend',
                        'website_code' => $websiteCode,
                        'lang' => $lang,
                        'request_host' => $host,
                        'request_path' => $path,
                        'request_query' => $query,
                        'cookie_header' => $cookie,
                    ]);
                    if ($html === null || $html === '') {
                        return null;
                    }
                    StorefrontNotFoundFpcStore::publish($websiteCode, $lang, $html);

                    // Serve the same generationless body later cache HITs serve —
                    // the fresh render's volatile stamps must never reach the wire.
                    return StorefrontNotFoundFpcStore::scrubVolatileGenerationClaims($html);
                }
            );
        } catch (\Throwable $e) {
            if (\function_exists('w_log_warning')) {
                \w_log_warning(
                    '[storefront_not_found] fpc/render path failed: ' . $e->getMessage()
                    . ' @ ' . $e->getFile() . ':' . $e->getLine(),
                    [],
                    'theme_not_found_fpc'
                );
            }

            return null;
        }
    }

    /**
     * @param array<string, mixed> $context
     * @return array{0: string, 1: string, 2: string, 3: string} path, query, cookie, host
     */
    private static function resolveNotFoundRequestParts(array $context): array
    {
        $path = (string)($context['request_path'] ?? '');
        $query = (string)($context['request_query'] ?? '');
        $cookie = (string)($context['cookie_header'] ?? '');
        $host = (string)($context['request_host'] ?? '');

        // The router may strip mount and locale segments from REQUEST_URI.
        if (\class_exists(WelineEnv::class, false)) {
            try {
                $requestUri = (string)(WelineEnv::server('WELINE_ORIGIN_REQUEST_URI', '')
                    ?: WelineEnv::server('REQUEST_URI', ''));
            } catch (\Throwable) {
                $requestUri = '';
            }
            if ($requestUri !== '') {
                $uriPath = (string)(\parse_url($requestUri, \PHP_URL_PATH) ?: '');
                $uriQuery = (string)(\parse_url($requestUri, \PHP_URL_QUERY) ?: '');
                if ($uriPath !== '') {
                    $path = $uriPath;
                }
                if ($query === '' && $uriQuery !== '') {
                    $query = $uriQuery;
                }
            }
        }

        if ($path === '' && \function_exists('w_env')) {
            $path = (string)\w_env('request.path', '/');
        }
        if ($query === '' && \function_exists('w_env')) {
            $query = (string)\w_env('request.query', '');
        }
        if ($cookie === '' && \class_exists(WelineEnv::class, false)) {
            $cookie = (string)WelineEnv::server('HTTP_COOKIE', '');
        }
        if ($host === '' && \class_exists(WelineEnv::class, false)) {
            try {
                $host = (string)WelineEnv::server('HTTP_HOST', '');
            } catch (\Throwable) {
                $host = '';
            }
        }

        return [$path, $query, $cookie, $host];
    }

    private static function resolveWebsiteCode(): string
    {
        try {
            if (\class_exists(\Weline\Framework\Runtime\RequestContext::class)) {
                $code = (string)\Weline\Framework\Runtime\RequestContext::getWelineWebsiteCode();
                if ($code !== '') {
                    return $code;
                }
            }
        } catch (\Throwable) {
        }
        try {
            if (\class_exists(WelineEnv::class, false)) {
                $code = (string)WelineEnv::server('WELINE_WEBSITE_CODE', '');
                if ($code !== '') {
                    return $code;
                }
            }
        } catch (\Throwable) {
        }

        return 'default';
    }

    /**
     * Ask the theme layer to render the storefront 404 body. Returns null when no
     * observer contributes HTML (theme disabled / backend), so the caller falls
     * through to the generic error shell.
     *
     * @param array<string, mixed> $payload
     */
    private static function dispatchStorefrontNotFoundRender(array $payload): ?string
    {
        try {
            if (!\class_exists(ObjectManager::class, false) && !\class_exists(ObjectManager::class)) {
                return null;
            }
            /** @var EventsManager $events */
            $events = ObjectManager::getInstance(EventsManager::class);
            $data = new DataObject($payload + ['html' => '']);
            $events->dispatch('Weline_Framework_Http::storefront_not_found_render', $data);
            $html = \trim((string)$data->getData('html'));

            return $html !== '' ? $html : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
