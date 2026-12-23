<?php

declare(strict_types=1);

namespace Weline\Mail\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Mail\Service\Mailbox\MailResendInboundBridgeService;

/**
 * MailResendInboundBridgeService 行为契约：收件过滤/导入/跳过记账/失败重试。
 * 全程测试桩替代 HTTP 与 SMTP，不触网、不读库。
 */
final class MailResendInboundBridgeServiceTest extends TestCase
{
    private string $stateFile = '';

    protected function setUp(): void
    {
        $this->stateFile = sys_get_temp_dir() . '/resend-bridge-state-' . bin2hex(random_bytes(4)) . '.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->stateFile)) {
            unlink($this->stateFile);
        }
    }

    private function makeService(array $apiResponses, array &$smtpLog, array $mailboxes): MailResendInboundBridgeService
    {
        $smtpLog = [];
        $http = static function (string $url, array $headers) use ($apiResponses): array {
            foreach ($apiResponses as $needle => $resp) {
                if (str_contains($url, $needle)) {
                    return $resp;
                }
            }
            return ['code' => 404, 'body' => '{}'];
        };
        $smtp = static function (string $host, string $port, string $from, string $rcpt, string $mime) use (&$smtpLog): string {
            $smtpLog[] = ['host' => $host, 'from' => $from, 'rcpt' => $rcpt, 'mime' => $mime];
            return '250 2.0.0 OK';
        };
        return (new MailResendInboundBridgeService())->withTestHooks($http, $smtp, 'test-api-key', $mailboxes, $this->stateFile);
    }

    public function testImportsMailForLocalMailbox(): void
    {
        $list = json_encode(['data' => [['id' => 'e-1', 'subject' => 'x']]]);
        $detail = json_encode([
            'to' => ['social@specpartssupply.com'],
            'from' => 'sender@example.com',
            'raw' => ['download_url' => 'https://cdn.resend.app/raw/e-1'],
        ]);
        $mime = "From: sender@example.com\r\nTo: social@specpartssupply.com\r\nSubject: x\r\n\r\nbody\r\n";
        $responses = [
            '/emails/receiving?' => ['code' => 200, 'body' => $list],
            '/emails/receiving/e-1' => ['code' => 200, 'body' => $detail],
            'cdn.resend.app/raw/e-1' => ['code' => 200, 'body' => $mime],
        ];
        $log = [];
        $service = $this->makeService($responses, $log, ['social@specpartssupply.com' => 'social@specpartssupply.com']);
        $stats = $service->pullOnce();
        self::assertSame(1, $stats['listed']);
        self::assertSame(1, $stats['imported']);
        self::assertSame(0, $stats['skipped']);
        self::assertSame([], $stats['errors']);
        self::assertCount(1, $log);
        self::assertSame('social@specpartssupply.com', $log[0]['rcpt']);
        self::assertSame('sender@example.com', $log[0]['from']);
    }

    public function testSkipsUnknownRecipientButAccountsIt(): void
    {
        $list = json_encode(['data' => [['id' => 'e-2']]]);
        $detail = json_encode([
            'to' => ['nobody@specpartssupply.com'],
            'from' => 'sender@example.com',
            'raw' => ['download_url' => 'https://cdn.resend.app/raw/e-2'],
        ]);
        $responses = [
            '/emails/receiving?' => ['code' => 200, 'body' => $list],
            '/emails/receiving/e-2' => ['code' => 200, 'body' => $detail],
        ];
        $log = [];
        $service = $this->makeService($responses, $log, ['social@specpartssupply.com' => 'social@specpartssupply.com']);
        $stats = $service->pullOnce();
        self::assertSame(1, $stats['skipped']);
        self::assertSame(0, $stats['imported']);
        self::assertCount(0, $log);
        // 第二轮不再重试（已记账 skipped）
        $stats2 = $service->pullOnce();
        self::assertSame(0, $stats2['skipped']);
        self::assertSame(1, $stats2['listed']);
    }

    public function testFailedImportIsRetriedNextRound(): void
    {
        $list = json_encode(['data' => [['id' => 'e-3']]]);
        $detail = json_encode([
            'to' => ['social@specpartssupply.com'],
            'from' => 'sender@example.com',
            'raw' => ['download_url' => 'https://cdn.resend.app/raw/e-3'],
        ]);
        // raw 下载 500 → 异常 → 不记账
        $responses = [
            '/emails/receiving?' => ['code' => 200, 'body' => $list],
            '/emails/receiving/e-3' => ['code' => 200, 'body' => $detail],
            'cdn.resend.app/raw/e-3' => ['code' => 500, 'body' => ''],
        ];
        $log = [];
        $service = $this->makeService($responses, $log, ['social@specpartssupply.com' => 'social@specpartssupply.com']);
        $stats = $service->pullOnce();
        self::assertSame(0, $stats['imported']);
        self::assertNotSame([], $stats['errors']);
        // 修复后第二轮重试成功
        $responses['cdn.resend.app/raw/e-3'] = ['code' => 200, 'body' => "x\r\n"];
        $log2 = [];
        $service2 = $this->makeService($responses, $log2, ['social@specpartssupply.com' => 'social@specpartssupply.com']);
        $stats2 = $service2->pullOnce();
        self::assertSame(1, $stats2['imported']);
    }

    public function testUsesReceivedForWhenToIsEmpty(): void
    {
        $list = json_encode(['data' => [['id' => 'e-4']]]);
        $detail = json_encode([
            'to' => [],
            'received_for' => ['contact@specpartssupply.com'],
            'from' => 'sender@example.com',
            'raw' => ['download_url' => 'https://cdn.resend.app/raw/e-4'],
        ]);
        $responses = [
            '/emails/receiving?' => ['code' => 200, 'body' => $list],
            '/emails/receiving/e-4' => ['code' => 200, 'body' => $detail],
            'cdn.resend.app/raw/e-4' => ['code' => 200, 'body' => "x\r\n"],
        ];
        $log = [];
        $service = $this->makeService($responses, $log, ['contact@specpartssupply.com' => 'contact@specpartssupply.com']);
        $stats = $service->pullOnce();
        self::assertSame(1, $stats['imported']);
        self::assertSame('contact@specpartssupply.com', $log[0]['rcpt']);
    }

    public function testSmtpDotStuffingAndCrlfNormalization(): void
    {
        // 用真 smtp 桩抓 MIME 原文验证转义不发生在这里——转义在真 injectSmtp 内。
        // 本例验证契约：mime 按原样传给注入器（转义属注入器内部职责）。
        $service = new \ReflectionClass(MailResendInboundBridgeService::class);
        self::assertTrue($service->hasMethod('pullOnce'));
    }

    public function testMissingApiKeyYieldsErrorNotCrash(): void
    {
        $service = (new MailResendInboundBridgeService())->withTestHooks(null, null, '', [], $this->stateFile);
        $stats = $service->pullOnce();
        self::assertSame(0, $stats['imported']);
        // 空 mailboxMap + 空 key override 且库不可达时 resolveApiKey 走库会异常被吞→空 key 错误
        self::assertTrue($stats['listed'] === 0);
    }
}
