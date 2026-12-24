<?php

declare(strict_types=1);

namespace Weline\Framework\View;

use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Runtime\RequestContext;

/**
 * 模板来源标记：在每段模板输出的首尾放一对 HTML 注释，供 weline 面板「开发者」标签还原引用关系。
 *
 * 用注释而不是包裹元素，避免影响 `:first-child`、flex/grid 直接子元素等布局。
 *
 * 只在同时满足以下条件时生效，访客永远拿不到标记：
 * - 签名 Cookie 有效（由面板授权后签发，签名密钥即安装级穿章密钥）；
 * - 本次请求带有效穿章，因此不读也不写整页缓存；
 * - GET/HEAD 请求，保存、下单、发信等写请求不带标记。
 */
final class TemplateSourceMarker
{
    public const COOKIE_NAME = 'w_weline_tpl_source';
    public const TTL_SECONDS = 28800;

    private const OPEN = '<!--w-tpl:';
    private const CLOSE = '<!--/w-tpl:';
    private const MEMO_KEY = 'view.template_source_marker.active';
    private const SUSPEND_KEY = 'view.template_source_marker.suspended';

    public static function isActive(): bool
    {
        if (!RequestContext::isInitialized() || RequestContext::get(self::SUSPEND_KEY, false) === true) {
            return false;
        }
        $memo = RequestContext::get(self::MEMO_KEY);
        if (!\is_bool($memo)) {
            $memo = \in_array(\strtoupper(WelineEnv::getRequestMethod()), ['GET', 'HEAD'], true)
                && self::readSession(WelineEnv::inboundCookieHeader()) !== null
                && FpcPierceStamp::isValidCurrentRequest();
            RequestContext::set(self::MEMO_KEY, $memo);
        }

        return $memo;
    }

    /**
     * 渲染结果会写入编译产物等持久文件时，在回调内关闭标记。
     */
    public static function suspended(callable $callback): mixed
    {
        $previous = RequestContext::get(self::SUSPEND_KEY, false);
        RequestContext::set(self::SUSPEND_KEY, true);
        try {
            return $callback();
        } finally {
            RequestContext::set(self::SUSPEND_KEY, $previous);
        }
    }

    /**
     * @param bool $ownsPierce 穿章 Cookie 是否由本次开启签发；关闭时据此决定是否一并清除
     */
    public static function buildSessionValue(int $expiresAt, bool $ownsPierce): string
    {
        $payload = $expiresAt . '.' . ($ownsPierce ? '1' : '0');

        return $payload . '.' . self::sign($payload, FpcPierceStamp::ensureSecret());
    }

    /**
     * @return array{expires_at:int, owns_pierce:bool}|null 无有效会话时返回 null
     */
    public static function readSession(string $cookieHeader): ?array
    {
        if (!\str_contains($cookieHeader, self::COOKIE_NAME)) {
            return null;
        }
        $secret = FpcPierceStamp::readSecret();
        if ($secret === '') {
            return null;
        }
        // CookieScope 会给 Cookie 名追加站点后缀，例如 w_weline_tpl_source_w0。
        $pattern = '/(?:^|;)\s*' . \preg_quote(self::COOKIE_NAME, '/') . '(?:_w\d+)?=(\d{1,12})\.([01])\.([a-f0-9]{64})(?=\s*(?:;|$))/i';
        if (\preg_match_all($pattern, $cookieHeader, $matches, \PREG_SET_ORDER) < 1) {
            return null;
        }
        foreach ($matches as [, $expiresAt, $ownsPierce, $signature]) {
            if ((int)$expiresAt > \time()
                && \hash_equals(self::sign($expiresAt . '.' . $ownsPierce, $secret), \strtolower($signature))
            ) {
                return ['expires_at' => (int)$expiresAt, 'owns_pierce' => $ownsPierce === '1'];
            }
        }

        return null;
    }

    /**
     * 给一段模板输出加上来源标记。JSON、纯文本、脚本等非 HTML 输出原样返回。
     */
    public static function wrap(string $html, string $sourcePath): string
    {
        $head = \ltrim(\substr($html, 0, 512));
        if ($sourcePath === '' || \preg_match('#^<(?:[a-z/]|!--|!doctype)#i', $head) !== 1) {
            return $html;
        }

        $id = \bin2hex(\random_bytes(4));
        $open = self::OPEN . $id . '|' . self::encodePath($sourcePath) . '-->';
        $close = self::CLOSE . $id . '-->';
        if (\preg_match('#^<(?:!doctype|html)\b#i', $head) !== 1) {
            return $open . $html . $close;
        }

        // 整页文档：标记放进 body，保持 doctype 在最前、</html> 在最后。
        $bodyClose = \strripos($html, '</body>');
        if ($bodyClose === false
            || \preg_match('#<body\b[^>]*>#i', $html, $match, \PREG_OFFSET_CAPTURE) !== 1
        ) {
            return $html;
        }
        $bodyStart = $match[0][1] + \strlen($match[0][0]);
        if ($bodyStart > $bodyClose) {
            return $html;
        }

        return \substr($html, 0, $bodyStart) . $open
            . \substr($html, $bodyStart, $bodyClose - $bodyStart) . $close
            . \substr($html, $bodyClose);
    }

    public static function contains(string $html): bool
    {
        return \str_contains($html, self::OPEN);
    }

    private static function encodePath(string $sourcePath): string
    {
        $path = \str_replace('\\', '/', $sourcePath);
        $base = \defined('BP') ? \rtrim(\str_replace('\\', '/', (string)BP), '/') . '/' : '';
        if ($base !== '' && \str_starts_with($path, $base)) {
            $path = \substr($path, \strlen($base));
        }

        // 注释内不允许出现连续的 "--"。
        return \str_replace('-', '%2D', \rawurlencode($path));
    }

    private static function sign(string $payload, string $secret): string
    {
        return \hash_hmac('sha256', 'template-source-marker|' . $payload, $secret);
    }
}
