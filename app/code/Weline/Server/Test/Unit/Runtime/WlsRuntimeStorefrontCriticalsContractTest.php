<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Server\Runtime\WlsRuntime;

final class WlsRuntimeStorefrontCriticalsContractTest extends TestCase
{
    public function testRuntimeDoesNotHardcodeStorefrontBusinessRoute(): void
    {
        $source = (string)\file_get_contents(
            (string)(new \ReflectionClass(WlsRuntime::class))->getFileName(),
        );

        self::assertStringNotContainsString("'/products'", $source);
        self::assertStringNotContainsString('"/products"', $source);
    }

    public function testProviderPathsChooseCriticalSlotsWithoutBusinessLiteral(): void
    {
        // 真实装配契约（selectCriticalWarmupPaths 纯缝隙）：provider 业务路径
        // 优先占位（目录代表性槽位），'/' 万能首页回退恒尾置；空 provider 只剩 '/'
        self::assertSame(['/'], WlsRuntime::selectCriticalWarmupPaths([]));
        self::assertSame(
            ['/products', '/'],
            WlsRuntime::selectCriticalWarmupPaths(['/products']),
            'Provider path (not a runtime literal) must own the leading critical slots.',
        );
        // 去重与 '/' 排除：provider 重复项收敛一次；provider 面里的 '/' 不抢占业务槽位
        self::assertSame(
            ['/products', '/'],
            WlsRuntime::selectCriticalWarmupPaths(['/', '/products', '/products']),
        );
        // locale 前缀路径是 provider 主权内的合法业务路径——runtime 不做 locale 过滤
        self::assertSame(
            ['/ar_SA/', '/products', '/'],
            WlsRuntime::selectCriticalWarmupPaths(['/ar_SA/', '/products']),
        );
    }
}
