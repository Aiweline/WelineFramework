<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Server\Security;

/**
 * 路由权威门禁的 ban 阶梯纯决策（2026-12-14 用户架构裁决）。
 *
 * 「不合法马上就 404 并且事件告知 wls，wls 会计数。如果这个 ip 还在肆无忌惮
 *  的访问，就会被临时 ban。还在疯狂刷新，被 ban 三次就会永久 lock」
 *
 * 本类不做任何 I/O：计数、ban、永久封禁由调用方（RouteAuthorityGuard）执行，
 * 决策可穷举单测。
 */
final class RouteAuthorityLadder
{
    public const ACTION_COUNT = 'count';       // 未过阈值：只记不动
    public const ACTION_BAN = 'ban';           // 超阈值：临时封禁
    public const ACTION_PERMANENT = 'permanent'; // 第 N 次重犯：永久封禁
    public const ACTION_EXEMPT = 'exempt';     // 正规爬虫：豁免（仅审计）
    public const ACTION_SKIP = 'skip';         // 不可封禁 IP / observe 模式：不动

    /** 前缀类（确定性攻击：白名单外的形似段）默认阈值。 */
    public const DEFAULT_PREFIX_RULES = ['limit' => 5, 'window' => 60, 'block_duration' => 300];
    /** 路由 404 类默认阈值（更宽：陈旧死链/被删商品也是 404）。 */
    public const DEFAULT_UNKNOWN_ROUTE_RULES = ['limit' => 20, 'window' => 60, 'block_duration' => 300];
    public const DEFAULT_PERMANENT_AFTER_BANS = 3;

    /**
     * @param string   $kind                bad_currency_prefix|bad_language_prefix|unknown_route
     * @param bool     $violationsOverLimit 计数窗口内已超阈值（调用方用限流器判定）
     * @param int      $strikes             ban 前自增后的重犯计数（第 3 次 ban 时 = 3）
     * @param bool     $exempt              rDNS 双向验证通过的正规爬虫
     * @param bool     $nonBanable         环回 / CF 边缘等基础设施 IP
     * @param string   $mode                observe|enforce（事件载荷携带）
     * @param array<string,mixed> $rules    route_authority_gate 规则段
     */
    public static function decide(
        string $kind,
        bool $violationsOverLimit,
        int $strikes,
        bool $exempt,
        bool $nonBanable,
        string $mode,
        array $rules,
    ): string {
        if ($exempt) {
            return self::ACTION_EXEMPT;
        }
        if ($nonBanable || self::isObserveMode($mode)) {
            return $violationsOverLimit ? self::ACTION_COUNT : self::ACTION_SKIP;
        }
        if (!$violationsOverLimit) {
            return self::ACTION_COUNT;
        }
        if ($strikes >= self::permanentAfterBans($rules)) {
            return self::ACTION_PERMANENT;
        }
        return self::ACTION_BAN;
    }

    /**
     * @param array<string,mixed> $rules
     * @return array{limit:int,window:int,block_duration:int}
     */
    public static function resolveKindRules(string $kind, array $rules): array
    {
        $section = $kind === 'unknown_route' ? 'unknown_route' : 'prefix';
        $defaults = $section === 'unknown_route' ? self::DEFAULT_UNKNOWN_ROUTE_RULES : self::DEFAULT_PREFIX_RULES;
        $configured = $rules[$section] ?? [];
        if (!\is_array($configured)) {
            $configured = [];
        }
        return [
            'limit' => \max(1, (int)($configured['limit'] ?? $defaults['limit'])),
            'window' => \max(1, (int)($configured['window'] ?? $defaults['window'])),
            'block_duration' => \max(1, (int)($configured['block_duration'] ?? $defaults['block_duration'])),
        ];
    }

    /** @param array<string,mixed> $rules */
    public static function permanentAfterBans(array $rules): int
    {
        return \max(1, (int)($rules['permanent_after_bans'] ?? self::DEFAULT_PERMANENT_AFTER_BANS));
    }

    public static function isObserveMode(string $mode): bool
    {
        return \strtolower(\trim($mode)) === 'observe';
    }
}
