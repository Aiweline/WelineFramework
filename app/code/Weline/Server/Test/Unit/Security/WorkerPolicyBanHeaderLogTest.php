<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Security;

use PHPUnit\Framework\TestCase;
use Weline\Server\Security\WorkerPolicyKernel;
use Weline\Server\Service\AttackLogService;

/**
 * Ban/deny must persist a safe request-header snapshot so operators can
 * tell scanners from real browsers. Secrets stay out of both logs.
 */
final class WorkerPolicyBanHeaderLogTest extends TestCase
{
    private string $errorLogFile = '';

    private string $previousErrorLog = '';

    protected function setUp(): void
    {
        AttackLogService::reset();
        $this->previousErrorLog = (string)\ini_get('error_log');
        $this->errorLogFile = \sys_get_temp_dir() . '/wls-deny-header-' . \bin2hex(\random_bytes(6)) . '.log';
        \ini_set('error_log', $this->errorLogFile);
    }

    protected function tearDown(): void
    {
        \ini_set('error_log', $this->previousErrorLog);
        if ($this->errorLogFile !== '' && \is_file($this->errorLogFile)) {
            \unlink($this->errorLogFile);
        }
        AttackLogService::reset();
    }

    public function testDenyAndAttackLogsKeepBrowserHeadersAndDropSecrets(): void
    {
        $kernel = WorkerPolicyKernel::instance();
        $ip = '203.0.113.77';
        $kernel->clearSecurityBans($ip, false);

        $raw = "GET /%ef%bc%5f HTTP/1.1\r\n"
            . "Host: p05113ef3.test.weline.com\r\n"
            . "User-Agent: Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36\r\n"
            . "Accept: text/html,application/xhtml+xml\r\n"
            . "Accept-Language: zh-CN,zh;q=0.9\r\n"
            . "Referer: https://www.changanhanfu.com/zh_Hans_CN/\r\n"
            . "Sec-Fetch-Site: same-origin\r\n"
            . "Sec-Fetch-Mode: navigate\r\n"
            . "Sec-Fetch-Dest: document\r\n"
            . "Cookie: sid=secret-cookie\r\n"
            . "Authorization: Bearer secret-token\r\n"
            . "\r\n";
        $decision = $kernel->evaluate($raw, $ip);
        self::assertFalse($decision->allowed);
        self::assertSame('request_shape:invalid_path', $decision->reason);

        $deny = $this->lastDenyLog();
        self::assertSame('wls.policy.deny', $deny['channel'] ?? null);
        self::assertSame($ip, $deny['peer'] ?? null);
        self::assertStringContainsString('Chrome/131.0.0.0', (string)($deny['user_agent'] ?? ''));
        $denyHeaders = \is_array($deny['headers'] ?? null) ? $deny['headers'] : [];
        self::assertSame('https://www.changanhanfu.com/zh_Hans_CN/', $denyHeaders['referer'] ?? null);
        self::assertSame('zh-CN,zh;q=0.9', $denyHeaders['accept-language'] ?? null);
        self::assertSame('navigate', $denyHeaders['sec-fetch-mode'] ?? null);
        self::assertArrayNotHasKey('cookie', $denyHeaders);
        self::assertArrayNotHasKey('authorization', $denyHeaders);
        self::assertStringNotContainsString('secret-cookie', \json_encode($deny) ?: '');
        self::assertStringNotContainsString('secret-token', \json_encode($deny) ?: '');

        $attack = $this->latestBufferedAttack();
        $attackHeaders = \is_array($attack['extra_data']['headers'] ?? null)
            ? $attack['extra_data']['headers']
            : [];
        self::assertSame('https://www.changanhanfu.com/zh_Hans_CN/', $attackHeaders['referer'] ?? null);
        self::assertSame('document', $attackHeaders['sec-fetch-dest'] ?? null);
        self::assertArrayNotHasKey('cookie', $attackHeaders);
        self::assertArrayNotHasKey('authorization', $attackHeaders);
    }

    /** @return array<string, mixed> */
    private function lastDenyLog(): array
    {
        self::assertFileExists($this->errorLogFile);
        $lines = \file($this->errorLogFile, \FILE_IGNORE_NEW_LINES) ?: [];
        for ($i = \count($lines) - 1; $i >= 0; $i--) {
            $line = (string)$lines[$i];
            $jsonStart = \strpos($line, '{');
            if ($jsonStart === false) {
                continue;
            }
            $decoded = \json_decode(\substr($line, $jsonStart), true);
            if (\is_array($decoded) && ($decoded['channel'] ?? '') === 'wls.policy.deny') {
                return $decoded;
            }
        }
        self::fail('wls.policy.deny JSON was not written to error_log');
    }

    /** @return array<string, mixed> */
    private function latestBufferedAttack(): array
    {
        $ref = new \ReflectionClass(AttackLogService::class);
        $bufferProp = $ref->getProperty('buffer');
        $headProp = $ref->getProperty('bufferHead');
        $countProp = $ref->getProperty('bufferCount');
        $maxProp = $ref->getProperty('maxBufferSize');
        $buffer = $bufferProp->getValue();
        $head = (int)$headProp->getValue();
        $count = (int)$countProp->getValue();
        $max = (int)$maxProp->getValue();
        self::assertGreaterThan(0, $count, 'attack log buffer should contain the deny');
        self::assertIsArray($buffer);
        $index = ($head + $count - 1) % \max(1, $max);
        $row = $buffer[$index] ?? null;
        self::assertIsArray($row);
        return $row;
    }
}
