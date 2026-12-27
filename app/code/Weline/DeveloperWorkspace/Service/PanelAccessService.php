<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Service;

use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\Response;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;

/**
 * Weline 面板访问门禁（纯穿章）。
 *
 * - 开发模式（DEV / DEBUG / WLS_DEV_MODE）：免穿章。
 * - 生产模式：只认开发人员穿章（显式参数、URL query w_fpc_pierce 或 HttpOnly 穿章 Cookie）。
 *   不再支持独立 token、面板会话 Cookie 或额外生产开关。
 */
class PanelAccessService
{
    public function isDeveloperMode(): bool
    {
        return AbstractPanelQueryProvider::isDeveloperMode();
    }

    public function shouldInjectBootstrap(): bool
    {
        if ($this->isDeveloperMode()) {
            return true;
        }

        return FpcPierceStamp::readSecret() !== '';
    }

    public function canAccessPanel(?Request $request = null): bool
    {
        return $this->canAccessApi($request);
    }

    public function canAccessApi(?Request $request = null, ?string $explicitPierce = null): bool
    {
        if ($this->isDeveloperMode()) {
            return true;
        }
        $secret = FpcPierceStamp::readSecret();
        if ($secret === '') {
            return false;
        }
        if ($explicitPierce !== null && \trim($explicitPierce) !== '') {
            return AbstractPanelQueryProvider::isStrictPierceValid($explicitPierce);
        }
        if ($request === null) {
            return false;
        }

        return AbstractPanelQueryProvider::requestHasValidPierce($request, $secret);
    }

    /**
     * 供唤起前预检使用：始终按真实密钥严格校验穿章（即使本机处于 DEV 也能给出真实穿章对错）。
     */
    public function verifyPierceSecret(?string $candidate): bool
    {
        return AbstractPanelQueryProvider::isStrictPierceValid($candidate);
    }

    /**
     * 仅表示请求携带有效穿章 Cookie（不含开发模式恒真），供 DevToolMemoryLimitBootstrap 判断。
     */
    public function hasActivePanelSession(): bool
    {
        try {
            $cookie = (string)$this->currentRequest()->getServer('HTTP_COOKIE');
        } catch (\Throwable) {
            $cookie = '';
        }

        return FpcPierceStamp::hasValidStamp([], $cookie);
    }

    public function canAccessRawHttp(string $rawRequest = ''): bool
    {
        if ($this->isDeveloperMode()) {
            return true;
        }
        if (FpcPierceStamp::readSecret() === '' || $rawRequest === '') {
            return false;
        }

        $cookieHeader = $this->rawHeaderValue($rawRequest, 'Cookie');
        $queryString = '';
        $lines = \preg_split('/\r\n|\n|\r/', $rawRequest) ?: [];
        if (isset($lines[0]) && \preg_match('#^\S+\s+(\S+)#', (string)$lines[0], $match) === 1) {
            $parts = \parse_url((string)$match[1]);
            if (isset($parts['query'])) {
                $queryString = (string)$parts['query'];
            }
        }
        $query = [];
        if ($queryString !== '') {
            \parse_str($queryString, $query);
        }

        return FpcPierceStamp::hasValidStamp($query, $cookieHeader);
    }

    public function hasValidPierceMaterial(string $queryString, string $cookieHeader): bool
    {
        $query = [];
        if (\trim($queryString) !== '') {
            \parse_str($queryString, $query);
        }

        return FpcPierceStamp::hasValidStamp($query, $cookieHeader);
    }

    public function noStore(Response $response): Response
    {
        return $response
            ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->setHeader('Pragma', 'no-cache');
    }

    private function currentRequest(): Request
    {
        return ObjectManager::getInstance(Request::class);
    }

    private function rawHeaderValue(string $rawRequest, string $name): string
    {
        foreach (\preg_split('/\r\n|\n|\r/', $rawRequest) ?: [] as $line) {
            if (!\is_string($line) || !\str_contains($line, ':')) {
                continue;
            }
            [$headerName, $value] = \explode(':', $line, 2);
            if (\strcasecmp(\trim($headerName), $name) === 0) {
                return \trim($value);
            }
        }

        return '';
    }
}
