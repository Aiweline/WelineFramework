<?php
declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\PlatformPublishService;

/**
 * 产物平台级发布状态：纯逻辑（无 DB）
 *
 * 跑法：php bin/w phpunit:run --phpunit --name=PlatformPublishServiceTest
 */
final class PlatformPublishServiceTest extends TestCase
{
    public function testNormalizePlatformAliases(): void
    {
        self::assertSame('YouTube', PlatformPublishService::normalizePlatform('youtube'));
        self::assertSame('YouTube', PlatformPublishService::normalizePlatform(' YT '));
        self::assertSame('Instagram', PlatformPublishService::normalizePlatform('IG'));
        self::assertSame('X', PlatformPublishService::normalizePlatform('twitter'));
        self::assertSame('MyBlog', PlatformPublishService::normalizePlatform('MyBlog'));
    }

    public function testNormalizePlatformRejectsEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PlatformPublishService::normalizePlatform('  ');
    }

    public function testPublishedRequiresUrlOrReceipt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PlatformPublishService::validateEvidence('published', []);
    }

    public function testPublishedWithUrlPasses(): void
    {
        PlatformPublishService::validateEvidence('published', ['url' => 'https://youtube.com/shorts/abc']);
        PlatformPublishService::validateEvidence('submitted', ['receipt_id' => '7715011790735707400']);
        $this->expectNotToPerformAssertions();
    }

    public function testFailedRequiresReason(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PlatformPublishService::validateEvidence('failed', ['url' => 'https://x.com/a']);
    }

    public function testBlockedRequiresReasonAndUserStep(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PlatformPublishService::validateEvidence('blocked', ['reason' => 'reCAPTCHA']);
    }

    public function testBlockedWithBothPasses(): void
    {
        PlatformPublishService::validateEvidence('blocked', ['reason' => 'reCAPTCHA', 'user_step' => '在浏览器登录一次']);
        $this->expectNotToPerformAssertions();
    }

    public function testNonHttpUrlRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PlatformPublishService::validateEvidence('published', ['url' => 'ftp://example.com/a']);
    }

    public function testTransitionRules(): void
    {
        self::assertTrue(PlatformPublishService::isLegalTransition(null, 'published'));
        self::assertTrue(PlatformPublishService::isLegalTransition('publishing', 'published'));
        self::assertTrue(PlatformPublishService::isLegalTransition('failed', 'publishing'));
        self::assertTrue(PlatformPublishService::isLegalTransition('published', 'published'));
        self::assertFalse(PlatformPublishService::isLegalTransition('published', 'failed'));
        self::assertTrue(PlatformPublishService::isLegalTransition('published', 'failed', true));
    }

    public function testGatePassesOnlyWhenAllRequiredReached(): void
    {
        $required = ['YouTube', 'Instagram'];
        $fail = PlatformPublishService::evaluateGate($required, ['YouTube' => 'published']);
        self::assertFalse($fail['pass']);
        self::assertSame('Instagram', $fail['missing'][0]['platform']);
        self::assertSame('missing', $fail['missing'][0]['state']);

        $ok = PlatformPublishService::evaluateGate($required, ['youtube' => 'published', 'instagram' => 'submitted']);
        self::assertTrue($ok['pass']);

        $bad = PlatformPublishService::evaluateGate($required, ['YouTube' => 'published', 'Instagram' => 'blocked']);
        self::assertFalse($bad['pass']);

        self::assertTrue(PlatformPublishService::evaluateGate([], ['anything' => 'failed'])['pass']);
    }

    public function testSummarizeDerivesLabelAndCounts(): void
    {
        $dlv = ['publish_state' => 'running', 'publish_platforms' => json_encode(['YouTube', 'Instagram'])];
        $recs = [
            ['platform' => 'YouTube', 'state' => 'published'],
            ['platform' => 'Instagram', 'state' => 'blocked'],
        ];
        $s = PlatformPublishService::summarize($dlv, $recs);
        self::assertSame('running', $s['state']);
        self::assertSame('发布中', $s['label']);
        self::assertSame(1, $s['reached']);
        self::assertSame(2, $s['total']);
        self::assertFalse($s['gate_pass']);
        self::assertSame(['Instagram'], $s['missing']);

        $s2 = PlatformPublishService::summarize(['publish_state' => 'failed', 'publish_platforms' => ''], []);
        self::assertSame('发布失败', $s2['label']);
        self::assertSame(0, $s2['total']);
        self::assertTrue($s2['gate_pass']);
    }
}
