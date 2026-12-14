<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Security;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 6), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);

use PHPUnit\Framework\TestCase;
use Weline\Server\Security\RouteAuthorityLadder;

/**
 * ban 阶梯纯决策（2026-12-14 用户架构裁决）：
 *
 *  「不合法马上就 404 并且事件告知 wls，wls 会计数。如果这个 ip 还在肆无忌惮
 *   的访问，就会被临时 ban。还在疯狂刷新，被 ban 三次就会永久 lock」
 *
 *  - 计数未超阈值 → 只记不动；
 *  - 超阈值 → 临时 ban；
 *  - ban 事件累计 3 次 → 永久封禁；
 *  - 已永久 → 不再重复决策（幂等）；
 *  - 正规爬虫 / 不可封禁 IP（环回、CF 边缘）→ 永不 ban；
 *  - observe 模式 → 永不 ban（灰度只观测）。
 */
final class RouteAuthorityLadderTest extends TestCase
{
    private const RULES = [
        'prefix' => ['limit' => 5, 'window' => 60, 'block_duration' => 300],
        'unknown_route' => ['limit' => 20, 'window' => 60, 'block_duration' => 300],
        'permanent_after_bans' => 3,
    ];

    public function testUnderThresholdDoesNothing(): void
    {
        self::assertSame(
            RouteAuthorityLadder::ACTION_COUNT,
            RouteAuthorityLadder::decide('bad_currency_prefix', violationsOverLimit: false, strikes: 0, exempt: false, nonBanable: false, mode: 'enforce', rules: self::RULES)
        );
    }

    public function testOverThresholdBans(): void
    {
        self::assertSame(
            RouteAuthorityLadder::ACTION_BAN,
            RouteAuthorityLadder::decide('bad_currency_prefix', violationsOverLimit: true, strikes: 1, exempt: false, nonBanable: false, mode: 'enforce', rules: self::RULES)
        );
    }

    public function testThirdBanIsPermanent(): void
    {
        // strikes 在 ban 前自增：第 3 次 ban 时 strikes=3
        self::assertSame(
            RouteAuthorityLadder::ACTION_PERMANENT,
            RouteAuthorityLadder::decide('bad_currency_prefix', violationsOverLimit: true, strikes: 3, exempt: false, nonBanable: false, mode: 'enforce', rules: self::RULES)
        );
        self::assertSame(
            RouteAuthorityLadder::ACTION_BAN,
            RouteAuthorityLadder::decide('bad_currency_prefix', violationsOverLimit: true, strikes: 2, exempt: false, nonBanable: false, mode: 'enforce', rules: self::RULES)
        );
    }
    public function testExemptCrawlerNeverBanned(): void
    {
        self::assertSame(
            RouteAuthorityLadder::ACTION_EXEMPT,
            RouteAuthorityLadder::decide('unknown_route', violationsOverLimit: true, strikes: 99, exempt: true, nonBanable: false, mode: 'enforce', rules: self::RULES)
        );
    }

    public function testNonBanableIpNeverBanned(): void
    {
        self::assertSame(
            RouteAuthorityLadder::ACTION_COUNT,
            RouteAuthorityLadder::decide('bad_currency_prefix', violationsOverLimit: true, strikes: 99, exempt: false, nonBanable: true, mode: 'enforce', rules: self::RULES)
        );
    }

    public function testObserveModeNeverBans(): void
    {
        self::assertSame(
            RouteAuthorityLadder::ACTION_COUNT,
            RouteAuthorityLadder::decide('bad_currency_prefix', violationsOverLimit: true, strikes: 99, exempt: false, nonBanable: false, mode: 'observe', rules: self::RULES)
        );
    }

    public function testUnknownKindUsesUnknownRouteRule(): void
    {
        $rules = RouteAuthorityLadder::resolveKindRules('unknown_route', self::RULES);
        self::assertSame(20, $rules['limit']);
        $rules = RouteAuthorityLadder::resolveKindRules('bad_language_prefix', self::RULES);
        self::assertSame(5, $rules['limit'], '前缀类（确定性攻击）用更紧的阈值');
    }

    public function testDefaultsMergeWhenRulesMissing(): void
    {
        $rules = RouteAuthorityLadder::resolveKindRules('bad_currency_prefix', []);
        self::assertGreaterThan(0, $rules['limit']);
        self::assertGreaterThan(0, $rules['block_duration']);
        self::assertSame(3, RouteAuthorityLadder::permanentAfterBans([]));
    }
}
