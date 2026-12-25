<?php

declare(strict_types=1);

namespace Weline\Framework\Session\Strategy;

use Weline\Framework\Http\Fpc\SharedFpcSetCookieSuppress;
use Weline\Framework\Runtime\InternalHomepagePrime;
use Weline\Framework\Http\HeaderCollector;
use Weline\Framework\Session\Storage\SessionStorageInterface;

/**
 * WLS 策略实现
 *
 * 适用于 WLS 常驻内存模式，不使用 PHP 原生 session_*() 函数。
 * 直接通过 SessionStorage 读写数据，通过 HeaderCollector 管理 Cookie。
 *
 * 特点：
 * - 避免 session_start() 带来的文件锁问题
 * - 支持跨 Worker 的 Session 共享
 * - 与 WLS 的 HeaderCollector 集成，正确处理响应头
 */
final class WlsStrategy implements SessionStrategyInterface
{
    /** Session 名称 */
    public const SESSION_NAME = 'WELINE_SESSID';

    /** 存储实例 */
    private SessionStorageInterface $storage;

    /** 配置 */
    private array $config;

    /** 默认 TTL */
    private int $defaultTtl;

    /** Cookie 路径 */
    private string $cookiePath;

    /** Cookie 域名 */
    private string $cookieDomain;

    /** Cookie 是否安全 */
    private bool $cookieSecure;

    /** Cookie HttpOnly */
    private bool $cookieHttpOnly;

    /** Cookie SameSite (fallback; final value resolves at Set-Cookie time) */
    private string $cookieSameSite;

    /** Explicit session.cookie_samesite from env (empty = auto) */
    private string $configuredCookieSameSite;

    /** Explicit session.cookie_partitioned from env (null = auto) */
    private mixed $configuredCookiePartitioned;

    /** Cookie 生存时间（秒），0 表示浏览器会话 */
    private int $cookieLifetime;

    /** Session Cookie 基名（客户 / 后台分族） */
    private string $cookieLegacyName;

    /** Session area for candidate Expire */
    private string $sessionArea;

    /**
     * 构造函数
     *
     * @param SessionStorageInterface $storage 存储实例
     * @param array $config 配置项
     */
    public function __construct(SessionStorageInterface $storage, array $config = [])
    {
        $this->storage = $storage;
        $this->config = $config;
        $this->defaultTtl = (int)($config['lifetime'] ?? $config['session_ttl'] ?? 3600);
        $this->cookiePath = $config['cookie_path'] ?? '/';
        $this->cookieDomain = $config['cookie_domain'] ?? '';
        $this->cookieSecure = (bool)($config['cookie_secure'] ?? (w_env('server.https') === 'on'));
        $this->cookieHttpOnly = (bool)($config['cookie_httponly'] ?? true);
        $this->configuredCookieSameSite = \trim((string)($config['cookie_samesite'] ?? ''));
        $this->configuredCookiePartitioned = $config['cookie_partitioned'] ?? null;
        $this->cookieSameSite = $this->configuredCookieSameSite !== '' ? $this->configuredCookieSameSite : 'Lax';
        $this->cookieLifetime = (int)($config['cookie_lifetime'] ?? 86400 * 30);
        $legacy = \trim((string)($config['cookie_legacy_name'] ?? ''));
        $this->cookieLegacyName = $legacy !== ''
            ? $legacy
            : \Weline\Framework\Session\SessionCookieNameResolver::LEGACY_NAME;
        $this->sessionArea = \trim((string)($config['session_area'] ?? ''));
    }

    private function resolveCookiePath(): string
    {
        return \Weline\Framework\Session\SessionCookieNameResolver::resolvePath($this->cookiePath);
    }

    /**
     * @inheritDoc
     */
    public function supports(): bool
    {
        if (\class_exists('Weline\\Framework\\Runtime\\Runtime', false)) {
            return \Weline\Framework\Runtime\Runtime::isPersistent();
        }
        
        return false;
    }

    /**
     * @inheritDoc
     */
    public function getPriority(): int
    {
        return 100;
    }

    /**
     * @inheritDoc
     */
    public function initialize(?string $sessionId, array &$data): string
    {
        if ($this->isInternalHomepageFpcPrimeRequest()) {
            $data = [];
            return '';
        }

        if ($sessionId === null || $sessionId === '') {
            $sessionId = \Weline\Framework\Session\SessionCookieNameResolver::readRequestSessionId(
                null,
                $this->sessionArea !== '' ? $this->sessionArea : null,
            );
        }

        if ($sessionId === '') {
            $sessionId = $this->generateSessionId();
            $data = [];
            $this->setCookie($sessionId, $this->cookieLifetime);
            return $sessionId;
        }

        $data = $this->storage->read($sessionId);
        // Re-assert under the active CookieScope wire name ONLY when the request's
        // resolved session id is not already carried by that wire cookie (e.g. alias
        // migration from unscoped/legacy cookie). Blindly re-emitting Set-Cookie on
        // every session read lets a slow parallel sub-request that started before
        // login/register session rotation overwrite the browser's newer session
        // cookie with its stale session id when the response finishes later.
        $wireCookieName = \Weline\Framework\Session\SessionCookieNameResolver::resolveFor($this->cookieLegacyName);
        $requestCookies = \Weline\Framework\Context::getCurrent()?->get('input.cookie', []);
        $wireCookieValue = \is_array($requestCookies) ? ($requestCookies[$wireCookieName] ?? null) : null;
        if (!\is_string($wireCookieValue) || \trim($wireCookieValue) !== $sessionId) {
            $this->setCookie($sessionId, $this->cookieLifetime);
        }

        return $sessionId;
    }

    /**
     * @inheritDoc
     */
    public function persist(string $sessionId, array $data, int $ttl): bool
    {
        return $this->storage->write($sessionId, $data, $ttl > 0 ? $ttl : $this->defaultTtl);
    }

    /**
     * @inheritDoc
     */
    public function destroy(string $sessionId): bool
    {
        $this->clearCookie();
        
        return $this->storage->destroy($sessionId);
    }

    /**
     * @inheritDoc
     */
    public function regenerate(string $oldSessionId, array $data, bool $deleteOld, int $ttl): string
    {
        if ($this->isInternalHomepageFpcPrimeRequest()) {
            return '';
        }

        $newId = $this->generateSessionId();

        if ($deleteOld && $oldSessionId !== '') {
            $this->storage->destroy($oldSessionId);
        }

        $this->storage->write($newId, $data, $ttl > 0 ? $ttl : $this->defaultTtl);
        $this->setCookie($newId, $this->cookieLifetime);

        return $newId;
    }

    /**
     * @inheritDoc
     * WLS 下 persist 已直接写存储，无需额外关闭。
     */
    public function writeClose(): void
    {
    }

    /**
     * @inheritDoc
     */
    public function setCookie(string $sessionId, int $lifetime = 0): void
    {
        if ($this->isInternalHomepageFpcPrimeRequest()) {
            return;
        }

        $headerCollector = HeaderCollector::getInstance();
        
        $expires = $lifetime > 0 ? \time() + $lifetime : 0;
        // Pass the authority-qualified name only. HeaderCollector applies
        // CookieScope::qualifyName once so Session and website cookies share
        // the same active suffix (e.g. _w0) at emission time.
        $cookieName = \Weline\Framework\Session\SessionCookieNameResolver::resolveUnscopedFor(
            $this->cookieLegacyName
        );
        $secure = $this->resolveCookieSecure();
        $sameSite = $this->resolveCookieSameSite($secure);
        
        $headerCollector->setCookie(
            $cookieName,
            $sessionId,
            $expires,
            $this->resolveCookiePath(),
            $this->cookieDomain,
            $secure,
            $this->cookieHttpOnly,
            $sameSite
        );

        // Remember-me / regenerate may assert WELINE_SESSID_{port} while the
        // browser still holds WELINE_SESSID_{port}_w0 from a scoped request.
        // Leaving the sibling on a destroyed id causes session_rebound logout
        // on the next navigation (SSE matrix expand path).
        $this->expireSiblingSessionCookies($headerCollector, $cookieName, $secure, $sameSite);
    }

    /**
     * Expire Session cookie names that would not resolve to the asserted wire name.
     */
    private function expireSiblingSessionCookies(
        HeaderCollector $headerCollector,
        string $assertedUnscopedName,
        bool $secure,
        string $sameSite,
    ): void {
        $activeWireName = \Weline\Framework\Http\CookieScope::isProtocolCookie($assertedUnscopedName)
            ? $assertedUnscopedName
            : \Weline\Framework\Http\CookieScope::qualifyName($assertedUnscopedName);
        $expire = \time() - 42000;

        foreach (\Weline\Framework\Session\SessionCookieNameResolver::requestCookieCandidates(
            null,
            $this->sessionArea !== '' ? $this->sessionArea : null,
        ) as $name) {
            $name = \trim((string)$name);
            if ($name === '' || $name === $assertedUnscopedName) {
                continue;
            }
            $wire = \Weline\Framework\Http\CookieScope::isProtocolCookie($name)
                ? $name
                : \Weline\Framework\Http\CookieScope::qualifyName($name);
            // When CookieScope is active, unscoped aliases qualify onto the
            // same wire name as the cookie we just set — skip those.
            if ($wire === $activeWireName) {
                continue;
            }

            $headerCollector->setCookie(
                $name,
                '',
                $expire,
                '/',
                $this->cookieDomain,
                $secure,
                $this->cookieHttpOnly,
                $sameSite
            );
        }
    }

    /**
     * 清除 Session Cookie
     */
    private function clearCookie(): void
    {
        $headerCollector = HeaderCollector::getInstance();
        $secure = $this->resolveCookieSecure();
        $sameSite = $this->resolveCookieSameSite($secure);
        $expire = \time() - 42000;

        // Expire under the active CookieScope name; HeaderCollector also expires
        // unscoped aliases when the scope policy asks for it.
        $headerCollector->setCookie(
            \Weline\Framework\Session\SessionCookieNameResolver::resolveUnscopedFor(
                $this->cookieLegacyName
            ),
            '',
            $expire,
            $this->resolveCookiePath(),
            $this->cookieDomain,
            $secure,
            $this->cookieHttpOnly,
            $sameSite
        );

        // Also expire sibling scoped/legacy names still present on the request
        // so logout cannot leave QueryBin logged in. HeaderCollector keeps
        // foreign _wN names exact (no remap→legacy wipe of the admin jar).
        $activeWire = \Weline\Framework\Session\SessionCookieNameResolver::resolve(
            null,
            $this->sessionArea !== '' ? $this->sessionArea : null,
        );
        foreach (\Weline\Framework\Session\SessionCookieNameResolver::requestCookieCandidates(
            null,
            $this->sessionArea !== '' ? $this->sessionArea : null,
        ) as $name) {
            $name = \trim((string)$name);
            if ($name === '' || $name === $activeWire) {
                continue;
            }
            $headerCollector->setCookie(
                $name,
                '',
                $expire,
                '/',
                $this->cookieDomain,
                $secure,
                $this->cookieHttpOnly,
                $sameSite
            );
        }
    }

    private function resolveCookieSecure(): bool
    {
        if ($this->cookieSecure) {
            return true;
        }

        return \function_exists('w_env') && \w_env('server.https') === 'on';
    }

    private function resolveCookieSameSite(bool $secure): string
    {
        return \Weline\Framework\Session\SessionCookieNameResolver::resolveSameSite(
            $secure,
            $this->configuredCookieSameSite !== '' ? $this->configuredCookieSameSite : null,
            $this->configuredCookiePartitioned,
        );
    }

    /**
     * 生成新的 Session ID
     */
    private function generateSessionId(): string
    {
        return \bin2hex(\random_bytes(16));
    }

    /**
     * Shared anonymous FPC shell (homepage prime, HIT serve, or shareable SSR build)
     * must never allocate persistent session state or emit Set-Cookie,
     * including when controller/template code starts Session lazily.
     */
    private function isInternalHomepageFpcPrimeRequest(): bool
    {
        return SharedFpcSetCookieSuppress::isArmed()
            || InternalHomepagePrime::isCurrentRequest();
    }
}
