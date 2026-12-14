<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Server\Security;

use Weline\Server\Service\Contract\MemoryStateFacadeInterface;
use Weline\Server\Service\Security\SecurityPolicyStateStore;

/**
 * 路由权威门禁的 ban 执行器（2026-12-14 用户架构裁决）。
 *
 * 消费框架事件 {@see \Weline\Framework\Router\StorefrontRouteInvalidSignal::EVENT_NAME}
 * 与 `Weline_Framework::storefront_route_not_found` 的载荷：
 *
 *  1. 正规爬虫（rDNS 双向验证）→ 豁免（只审计，不计数不封）；
 *  2. 不可封禁 IP（环回 / CF 边缘）→ 不计数不封；
 *  3. 计数窗口内超阈值 → 临时 ban；
 *  4. ban 累计达阈值（默认 3）→ 永久封禁（文件态 + 立即生效的长封）。
 *
 * 决策在 {@see RouteAuthorityLadder}（纯函数、可穷举单测）；本类只做 I/O。
 */
final class RouteAuthorityGuard
{
    public const RULE_KEY = 'route_authority_gate';
    public const STRIKE_NAMESPACE = 'route_authority_strikes';
    private const STRIKE_TTL = 86400;
    /** 永久封禁的运行时 TTL：一年，实际解除只走面板。 */
    private const PERMANENT_BAN_TTL = 31536000;

    /**
     * @param array<string, mixed> $rules route_authority_gate 规则段
     */
    public function __construct(
        private readonly GlobalRateLimiter $limiter,
        private readonly ?MemoryStateFacadeInterface $state,
        private readonly SecurityPolicyStateStore $permanentBanStore,
        private readonly CrawlerIdentityVerifier $crawlerVerifier,
        private readonly array $rules,
    ) {
    }

    /**
     * 从规则文件组装（规则缺失时用代码默认值：保护默认开启）。
     */
    public static function fromRulesStore(
        GlobalRateLimiter $limiter,
        ?MemoryStateFacadeInterface $state,
        CrawlerIdentityVerifier $crawlerVerifier,
    ): self {
        $store = new SecurityPolicyStateStore();
        $rules = [];
        try {
            $rulesState = $store->readRulesState() ?? [];
            $rules = (array)($rulesState[self::RULE_KEY] ?? []);
        } catch (\Throwable) {
        }

        return new self($limiter, $state, $store, $crawlerVerifier, $rules);
    }

    /**
     * @param array<string, mixed> $payload 事件载荷（client_ip/kind/mode/uri/host…）
     * @return array{action:string,ip:string,kind:string,exempt:bool}
     */
    public function handle(array $payload, string $userAgent): array
    {
        $kind = (string)($payload['kind'] ?? '');
        $ip = GlobalRateLimiter::normalizeClientIp((string)($payload['client_ip'] ?? ''));
        $result = ['action' => RouteAuthorityLadder::ACTION_SKIP, 'ip' => $ip, 'kind' => $kind, 'exempt' => false];
        if ($ip === '' || ($this->rules['enabled'] ?? true) !== true) {
            return $result;
        }
        // 已被封禁的 IP 不重复计数/不升级：真实链路里被封 IP 在 WLS 内核层即被
        // 拦截，事件只会在解封后再次出现——每次「解封后再犯」才是一次新的 ban。
        if ($this->limiter->isBanned($ip)) {
            return $result;
        }

        $nonBanable = GlobalRateLimiter::isNonBanableClientIp($ip);
        $exempt = !$nonBanable && $this->crawlerVerifier->isVerifiedCrawler($ip, $userAgent);
        $result['exempt'] = $exempt;

        $kindRules = RouteAuthorityLadder::resolveKindRules($kind, $this->rules);
        $overLimit = false;
        if (!$exempt && !$nonBanable) {
            $scope = 'route_authority_' . ($kind === 'unknown_route' ? 'unknown_route' : 'prefix');
            $overLimit = !$this->limiter->allow($scope, $ip, $kindRules['limit'], $kindRules['window']);
        }

        $strikes = 0;
        $observeMode = RouteAuthorityLadder::isObserveMode((string)($payload['mode'] ?? 'enforce'));
        if ($overLimit && $this->state !== null && !$observeMode) {
            try {
                $strikes = (int)($this->state->incr(self::STRIKE_NAMESPACE, $ip, 1, self::STRIKE_TTL) ?? 0);
            } catch (\Throwable) {
                $strikes = 0;
            }
        }

        $action = RouteAuthorityLadder::decide(
            $kind,
            $overLimit,
            $strikes,
            $exempt,
            $nonBanable,
            (string)($payload['mode'] ?? 'enforce'),
            $this->rules,
        );
        $result['action'] = $action;

        if ($action === RouteAuthorityLadder::ACTION_BAN) {
            $this->limiter->ban($ip, $kindRules['block_duration']);
        } elseif ($action === RouteAuthorityLadder::ACTION_PERMANENT) {
            try {
                $this->permanentBanStore->addPermanentBan($ip);
            } catch (\Throwable) {
                // 文件态失败不阻断运行时长封：即时防护优先，审计可事后补。
            }
            $this->limiter->ban($ip, self::PERMANENT_BAN_TTL);
        }

        return $result;
    }
}
