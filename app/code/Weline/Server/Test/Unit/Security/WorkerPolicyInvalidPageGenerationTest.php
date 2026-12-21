<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Security;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;
use Weline\Server\Security\WorkerPolicyKernel;

/**
 * 错误 w_pg 三振出局：窗口外/畸形版本记 1 次，第 3 次封 IP 600 秒。
 */
final class WorkerPolicyInvalidPageGenerationTest extends TestCase
{
    private const HOST = 'p05113ef3.test.weline.com:9555';

    private function rawGet(string $target): string
    {
        return 'GET ' . $target . " HTTP/1.1\r\nHost: " . self::HOST
            . "\r\nUser-Agent: Mozilla/5.0 Chrome/130.0\r\nAccept: text/html\r\n\r\n";
    }

    public function testWrongHexTokenAllowsTwiceThenBansOnThird(): void
    {
        $kernel = WorkerPolicyKernel::instance();
        $ip = '203.0.113.231';
        $kernel->clearSecurityBans($ip, false);

        for ($i = 1; $i <= 2; $i++) {
            $decision = $kernel->evaluate($this->rawGet('/?w_pg=deadbeefdeadbeef'), $ip);
            self::assertStringNotContainsString(
                'invalid_page_generation',
                (string)$decision->reason,
                "第 {$i} 次错误 w_pg 不得封禁，got: {$decision->reason}",
            );
            self::assertStringNotContainsString('shared_ban', (string)$decision->reason);
        }

        $third = $kernel->evaluate($this->rawGet('/?w_pg=deadbeefdeadbeef'), $ip);
        self::assertFalse($third->allowed, '第 3 次错误 w_pg 必须拒绝');
        self::assertSame('invalid_page_generation', $third->reason);

        $after = $kernel->evaluate($this->rawGet('/'), $ip);
        self::assertFalse($after->allowed, '封禁后干净请求也必须被拦');
        self::assertStringContainsString('shared_ban', (string)$after->reason);

        $kernel->clearSecurityBans($ip, false);
    }

    public function testMalformedTokenCountsAsStrike(): void
    {
        $kernel = WorkerPolicyKernel::instance();
        $ip = '203.0.113.232';
        $kernel->clearSecurityBans($ip, false);

        $kernel->evaluate($this->rawGet('/?w_pg=xyz'), $ip);
        $kernel->evaluate($this->rawGet('/?w_pg=xyz'), $ip);
        $third = $kernel->evaluate($this->rawGet('/?w_pg=xyz'), $ip);

        self::assertFalse($third->allowed, '畸形 w_pg 第 3 次必须拒绝');
        self::assertSame('invalid_page_generation', $third->reason);

        $kernel->clearSecurityBans($ip, false);
    }

    public function testCurrentTokenNeverStrikes(): void
    {
        $kernel = WorkerPolicyKernel::instance();
        $ip = '203.0.113.233';
        $kernel->clearSecurityBans($ip, false);
        $token = FpcHtmlDiskStore::pageGenerationToken();

        for ($i = 1; $i <= 3; $i++) {
            $decision = $kernel->evaluate($this->rawGet('/?w_pg=' . $token), $ip);
            self::assertStringNotContainsString(
                'invalid_page_generation',
                (string)$decision->reason,
                "当前版本 token 第 {$i} 次不得计错，got: {$decision->reason}",
            );
        }

        $kernel->clearSecurityBans($ip, false);
    }
}
