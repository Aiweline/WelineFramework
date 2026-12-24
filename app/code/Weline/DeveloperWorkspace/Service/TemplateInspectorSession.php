<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Service;

use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Http\Response;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\View\TemplateSourceMarker;
use Weline\I18n\Service\InlineEdit\InlineEditSession;

/**
 * 模板来源标记会话：签发与清除浏览器 Cookie。是否生效由 {@see TemplateSourceMarker::isActive()} 判定。
 */
class TemplateInspectorSession
{
    public function start(): void
    {
        $cookies = WelineEnv::inboundCookieHeader();
        // 重复开启时沿用首次记录的归属，避免把自己签发的穿章误认成别人的。
        $ownsPierce = TemplateSourceMarker::readSession($cookies)['owns_pierce']
            ?? !FpcPierceStamp::isValidRequest($cookies, []);
        $expiresAt = \time() + TemplateSourceMarker::TTL_SECONDS;

        // 穿章让标记页绕过整页缓存（含 Nginx 直出），既不读旧页也不写入带标记的页面。
        $this->setCookie(FpcPierceStamp::COOKIE_NAME, FpcPierceStamp::ensureSecret(), $expiresAt);
        $this->setCookie(
            TemplateSourceMarker::COOKIE_NAME,
            TemplateSourceMarker::buildSessionValue($expiresAt, $ownsPierce),
            $expiresAt
        );
    }

    public function stop(): void
    {
        $cookies = WelineEnv::inboundCookieHeader();
        $session = TemplateSourceMarker::readSession($cookies);
        $this->setCookie(TemplateSourceMarker::COOKIE_NAME, '', \time() - 3600);

        // 在线翻译也依赖穿章，仍在进行时不能清除。
        if (($session['owns_pierce'] ?? false) && !\str_contains($cookies, InlineEditSession::COOKIE_NAME)) {
            $this->setCookie(FpcPierceStamp::COOKIE_NAME, '', \time() - 3600);
        }
    }

    private function setCookie(string $name, string $value, int $expiresAt): void
    {
        $https = \strtolower((string)WelineEnv::serverOrGlobal('HTTPS', ''));

        // Response 是请求级对象，常驻 Worker 下必须在执行时获取。
        ObjectManager::getInstance(Response::class)->setCookie(
            $name,
            $value,
            $expiresAt,
            '/',
            '',
            $https !== '' && $https !== 'off',
            true,
            'Lax'
        );
    }
}
