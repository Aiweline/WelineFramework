<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Router;

/**
 * 店面非法路由信号（2026-12-14 用户架构裁决）。
 *
 * 当路径前缀段形似货币/语言但被站点白名单拒绝时，本对象组装事件
 * `Weline_Framework::storefront_route_invalid` 的载荷：
 *
 *  - 框架侧：请求快速失败（404，不进渲染管线），
 *  - WLS 侧：监听事件按 client_ip 计数 → 临时 ban → 多次重犯永久封禁，
 *    对通过 rDNS 双向验证的正规爬虫豁免（爬死链是它们的索引职责）。
 *
 * 纯值对象：不做 I/O、不查库，可在任意进程（worker/CLI/测试）安全构造。
 */
final readonly class StorefrontRouteInvalidSignal
{
    public const EVENT_NAME = 'Weline_Framework::storefront_route_invalid';

    public const KIND_BAD_CURRENCY = 'bad_currency_prefix';
    public const KIND_BAD_LANGUAGE = 'bad_language_prefix';

    public const MODE_OBSERVE = 'observe';
    public const MODE_ENFORCE = 'enforce';

    /** URI 进 payload 前的截断长度：事件是计数凭据，不需要完整超长路径。 */
    private const URI_MAX_LENGTH = 512;

    private function __construct(
        private string $kind,
        private string $segment,
        private string $uri,
        private string $host,
        private string $clientIp,
        private string $mode,
        private string $rejectedCurrency,
        private string $rejectedLanguage,
        private int $ts,
    ) {
    }

    /**
     * 从 App::synchronizeParsedLocalization 的拒绝结论组装信号。
     *
     * 双拒绝时报首段（货币）——路径前缀顺序固定为货币在前、语言在后。
     */
    public static function fromRejection(
        string $rejectedCurrency,
        string $rejectedLanguage,
        string $uri,
        string $host,
        string $clientIp,
        string $mode = self::MODE_ENFORCE,
    ): ?self {
        $rejectedCurrency = \trim($rejectedCurrency);
        $rejectedLanguage = \trim($rejectedLanguage);
        if ($rejectedCurrency === '' && $rejectedLanguage === '') {
            return null;
        }
        if ($rejectedCurrency !== '') {
            $kind = self::KIND_BAD_CURRENCY;
            $segment = $rejectedCurrency;
        } else {
            $kind = self::KIND_BAD_LANGUAGE;
            $segment = $rejectedLanguage;
        }
        if (\strlen($uri) > self::URI_MAX_LENGTH) {
            $uri = \substr($uri, 0, self::URI_MAX_LENGTH);
        }

        return new self(
            $kind,
            $segment,
            $uri,
            $host,
            $clientIp,
            $mode === self::MODE_OBSERVE ? self::MODE_OBSERVE : self::MODE_ENFORCE,
            $rejectedCurrency,
            $rejectedLanguage,
            \time(),
        );
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function segment(): string
    {
        return $this->segment;
    }

    public function isEnforceMode(): bool
    {
        return $this->mode === self::MODE_ENFORCE;
    }

    /**
     * @return array{kind:string,segment:string,uri:string,host:string,client_ip:string,mode:string,rejected_currency:string,rejected_language:string,ts:int}
     */
    public function payload(): array
    {
        return [
            'kind' => $this->kind,
            'segment' => $this->segment,
            'uri' => $this->uri,
            'host' => $this->host,
            'client_ip' => $this->clientIp,
            'mode' => $this->mode,
            'rejected_currency' => $this->rejectedCurrency,
            'rejected_language' => $this->rejectedLanguage,
            'ts' => $this->ts,
        ];
    }
}
