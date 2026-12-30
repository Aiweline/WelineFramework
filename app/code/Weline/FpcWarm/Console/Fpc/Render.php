<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Console\Fpc;

use Weline\Framework\App;
use Weline\Framework\Console\CommandAbstract;
use Weline\Framework\Console\CommandInterface;
use Weline\Framework\Context;
use Weline\Framework\Http\HeaderCollector;
use Weline\Framework\Http\WlsRequest;

/**
 * 用伪造请求走完整渲染管线，输出单页 HTML（不发 HTTP、不启服务）。
 *
 * 用途：FPC 协助预热的烘焙子进程——bootstrap 已通过 WELINE_ENV_FILE 指向线上
 * 只读库配置，本命令把 Host 设成线上域名，让 DetectWebsite/主题/语言全部按线上
 * 逻辑解析，产出与线上真实请求同一条管线的 HTML。
 *
 *   WELINE_ENV_FILE=var/fpc-warm/amayum.env.php \
 *     php bin/w fpc:render --url=/ --host=amayum.com
 */
final class Render extends CommandAbstract implements CommandInterface
{
    public function tip(): string
    {
        return (string)__('Render one storefront page through the full pipeline with a synthetic request (FPC assist warm child process).');
    }

    public function help(): array|string
    {
        return [
            'php bin/w fpc:render --url=/ --host=amayum.com' => (string)__('Render and print HTML to stdout'),
            '--url=</path?query>' => (string)__('Request path, default /'),
            '--host=<domain>' => (string)__('Host header (the production domain being baked)'),
            '--scheme=https' => (string)__('Request scheme, default https'),
            '--out=<file>' => (string)__('Write HTML to file instead of stdout'),
            '--html-only' => (string)__('Print only the HTML body (no meta lines)'),
            '--serve' => (string)__('Persistent mode: read paths from stdin, emit one JSON result per line (warm pool worker)'),
        ];
    }

    public function execute(array $args = [], array $data = [])
    {
        $host = \trim($this->option($args, $data, 'host', ''));
        $scheme = \strtolower(\trim($this->option($args, $data, 'scheme', 'https')));
        if (!\in_array($scheme, ['http', 'https'], true)) {
            $scheme = 'https';
        }
        if ($host === '') {
            \fwrite(\STDERR, '[fpc:render] --host is required' . \PHP_EOL);

            return 2;
        }
        if (\Weline\Framework\View\Helper\HtmlCacheAdmission::isLocalOrLoopbackHost($host)) {
            \fwrite(\STDERR, '[fpc:render] --host must be target online domain, refusing local/loopback host: ' . $host . \PHP_EOL);

            return 2;
        }
        $this->applyOriginStaticBuildId();

        // 常驻模式：一次 bootstrap 服务多页（同 WLS worker 生命周期），避免每页冷启动。
        if ($this->flagPresent($args, $data, ['serve'])) {
            return $this->serve($host, $scheme);
        }

        $path = $this->option($args, $data, 'url', '/');
        $out = \trim($this->option($args, $data, 'out', ''));
        $htmlOnly = $this->flagPresent($args, $data, ['html-only', 'html_only']);
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }

        $result = $this->renderPath($path, $host, $scheme);
        if (!$result['ok']) {
            \fwrite(\STDERR, '[fpc:render] render failed: ' . $result['error'] . \PHP_EOL);

            return 3;
        }
        $html = $result['html'];
        $status = $result['status'];

        if ($html === '') {
            \fwrite(\STDERR, '[fpc:render] empty body for ' . $scheme . '://' . $host . $path . \PHP_EOL);

            return 4;
        }

        if ($out !== '') {
            $dir = \dirname($out);
            if (!\is_dir($dir) && !@\mkdir($dir, 0775, true) && !\is_dir($dir)) {
                \fwrite(\STDERR, '[fpc:render] cannot create dir: ' . $dir . \PHP_EOL);

                return 5;
            }
            if (@\file_put_contents($out, $html) === false) {
                \fwrite(\STDERR, '[fpc:render] cannot write: ' . $out . \PHP_EOL);

                return 5;
            }
        } else {
            echo $html;
        }

        if (!$htmlOnly) {
            \fwrite(\STDERR, '[fpc:render] ok host=' . $host . ' path=' . $path
                . ' status=' . $status . ' bytes=' . \strlen($html) . \PHP_EOL);
        }

        return $status > 0 && ($status < 200 || $status >= 400) ? 1 : 0;
    }

    /**
     * 常驻渲染循环：stdin 每行一个 path，stdout 每行一个 JSON 结果（成功含 html_b64）。
     * 每页仍走完整请求管线（Context enter/leave + runRaw），只是进程与 bootstrap 复用。
     */
    private function serve(string $host, string $scheme): int
    {
        while (($line = \fgets(\STDIN)) !== false) {
            $path = \trim($line);
            if ($path === '') {
                continue;
            }
            if ($path[0] !== '/') {
                $path = '/' . $path;
            }
            $startedAt = \microtime(true);
            $result = $this->renderPath($path, $host, $scheme);
            $ok = $result['ok'] && $result['html'] !== '';
            $payload = [
                'path' => $path,
                'ok' => $ok,
                'status' => $result['status'],
                'ms' => \round((\microtime(true) - $startedAt) * 1000, 2),
            ];
            if ($ok) {
                $payload['html_b64'] = \base64_encode($result['html']);
            } else {
                $payload['error'] = $result['error'] !== '' ? $result['error'] : 'empty_body';
            }
            echo \json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), "\n";
            \fflush(\STDOUT);
        }

        return 0;
    }

    /**
     * 渲染单页：伪造请求走完整管线，返回 html/status/error。
     *
     * @return array{ok:bool,html:string,status:int,error:string}
     */
    private function renderPath(string $path, string $host, string $scheme, int $hop = 0): array
    {
        $rawRequest = "GET {$path} HTTP/1.1\r\n"
            . "Host: {$host}\r\n"
            . "User-Agent: WelineFpcWarm/1.0\r\n"
            . "Accept: text/html,application/xhtml+xml\r\n"
            . "Accept-Encoding: identity\r\n"
            . "Connection: close\r\n"
            . "X-Fpc-Warm-Render: 1\r\n"
            . "\r\n";

        $serverInfo = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $path,
            'WELINE_ORIGIN_REQUEST_URI' => $path,
            'HTTP_HOST' => $host,
            'SERVER_NAME' => $host,
            'REQUEST_SCHEME' => $scheme,
            'HTTPS' => $scheme === 'https' ? 'on' : '',
            'SERVER_PORT' => $scheme === 'https' ? '443' : '80',
            'REMOTE_ADDR' => '127.0.0.1',
            'WLS_REQUEST_COUNT' => 'fpc-warm',
            'X_FPC_WARM_RENDER' => '1',
            'HTTP_X_FPC_WARM_RENDER' => '1',
        ];

        HeaderCollector::reset();
        // --serve 常驻渲染必须执行与 WLS Worker 完全一致的请求边界重置：
        // 共享 Request 单例、RequestContext 备忘录与 Url 解析缓存不清理时，
        // 第 2 页起会复用第 1 页的 URI/语言渲染结果（曾导致多语言页全串成首页）。
        try {
            \Weline\Framework\Runtime\StateManager::reset();
            if (Context::hasCurrent()) {
                try {
                    \Weline\Framework\Runtime\RequestContext::cleanup();
                } catch (\Throwable) {
                }
            }
            \Weline\Framework\Http\Url::resetParserRequestCaches();
            \Weline\Framework\Http\Sse\SseContext::reset();
            $request = WlsRequest::fromRaw($rawRequest, $serverInfo);
            $context = Context::fromRequest($request, [
                'mode' => 'fpm',
                'type' => 'request',
                'process_tag' => 'FPC_WARM',
            ]);
            Context::enter($context);
            try {
                $html = (string)(new App())->runRaw();
                $status = 0;
                $response = $request->getResponse();
                if ($response !== null && \method_exists($response, 'getStatusCode')) {
                    $status = (int)$response->getStatusCode();
                }
            } finally {
                if (\session_status() === PHP_SESSION_ACTIVE) {
                    @\session_write_close();
                }
                try {
                    \Weline\Framework\Runtime\RequestContext::cleanup();
                } catch (\Throwable) {
                }
                \Weline\Framework\Http\Sse\SseContext::reset();
                Context::leave();
                \Weline\Framework\Manager\ObjectManager::removeInstance(\Weline\Framework\Http\Request::class);
                try {
                    $resolvedClass = \Weline\Framework\Manager\ObjectManager::parserClass(\Weline\Framework\Http\Request::class);
                    if ($resolvedClass !== \Weline\Framework\Http\Request::class) {
                        \Weline\Framework\Manager\ObjectManager::removeInstance($resolvedClass);
                    }
                } catch (\Throwable) {
                }
            }
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            $next = \Weline\FpcWarm\Service\FpcWarmRenderRedirect::nextPath(
                $e->getStatusCode(),
                $e->getHeaders(),
                $path,
                $host
            );
            if ($next !== null && $hop < \Weline\FpcWarm\Service\FpcWarmRenderRedirect::MAX_HOPS) {
                return $this->renderPath($next, $host, $scheme, $hop + 1);
            }

            return ['ok' => false, 'html' => '', 'status' => $e->getStatusCode(), 'error' => $e->getMessage()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'html' => '', 'status' => 0, 'error' => $e->getMessage()];
        }

        if (\in_array($status, [301, 302, 303, 307, 308], true)) {
            $headers = HeaderCollector::getInstance()->getHeaders();
            $next = \Weline\FpcWarm\Service\FpcWarmRenderRedirect::nextPath($status, $headers, $path, $host);
            if ($next !== null && $hop < \Weline\FpcWarm\Service\FpcWarmRenderRedirect::MAX_HOPS) {
                return $this->renderPath($next, $host, $scheme, $hop + 1);
            }
        }

        return ['ok' => true, 'html' => $html, 'status' => $status, 'error' => ''];
    }

    /** 协助烘焙必须使用目标站 StaticBuildId，不能吃协助方本机 pub/static/.build.json。 */
    private function applyOriginStaticBuildId(): void
    {
        $buildId = \trim((string)(\getenv('WELINE_STATIC_BUILD_ID') ?: ''));
        if ($buildId === '') {
            try {
                $buildId = \trim((string)\Weline\Framework\App\Env::get('fpc_warm.theme_build_id', ''));
            } catch (\Throwable) {
                $buildId = '';
            }
        }
        if ($buildId !== '') {
            \Weline\Framework\Deploy\StaticBuildId::override($buildId);
        }
    }

    private function option(array $args, array $data, string $key, string $default): string
    {
        $dashed = \str_replace('_', '-', $key);
        foreach ([$key, $dashed] as $name) {
            if (isset($data[$name]) && \is_scalar($data[$name])) {
                return (string)$data[$name];
            }
        }
        foreach ($args as $arg) {
            if (!\is_string($arg)) {
                continue;
            }
            foreach ([$key, $dashed] as $name) {
                $prefix = '--' . $name . '=';
                if (\str_starts_with($arg, $prefix)) {
                    return \substr($arg, \strlen($prefix));
                }
            }
        }

        return $default;
    }

    /** @param list<string> $names */
    private function flagPresent(array $args, array $data, array $names): bool
    {
        foreach ($names as $name) {
            if (\array_key_exists($name, $data)) {
                $v = $data[$name];
                if ($v === true || $v === 1 || $v === '1' || $v === '' || $v === null) {
                    return true;
                }
            }
            $long = '--' . $name;
            foreach ($args as $arg) {
                if (\is_string($arg) && ($arg === $long || $arg === '-' . $name || \str_starts_with($arg, $long . '='))) {
                    return true;
                }
            }
        }

        return false;
    }
}
