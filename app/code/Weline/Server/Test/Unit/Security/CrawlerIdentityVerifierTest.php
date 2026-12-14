<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Security;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 6), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);

use PHPUnit\Framework\TestCase;
use Weline\Server\Security\CrawlerIdentityVerifier;

/**
 * 爬虫身份合法性检测（2026-12-14 用户架构裁决）：
 *
 *  - UA 自称爬虫只是「申请豁免」，不是豁免本身；
 *  - 豁免必须 rDNS 双向验证：PTR 反解 → 域名归属严格白名单 → 正解回同一 IP；
 *  - googleusercontent.com（GCP 客户机默认 PTR）绝不在白名单——任何人可免费获得；
 *  - 无 PTR / PTR 不在白名单 / 正解不一致 → 一律视为伪装者，不豁免。
 */
final class CrawlerIdentityVerifierTest extends TestCase
{
    /** @var list<string> */
    private array $reverseCalls = [];
    /** @var list<string> */
    private array $forwardCalls = [];

    private function verifier(array $ptrMap, array $forwardMap): CrawlerIdentityVerifier
    {
        $this->reverseCalls = [];
        $this->forwardCalls = [];
        return new CrawlerIdentityVerifier(
            reverseResolver: function (string $ip) use ($ptrMap): string {
                $this->reverseCalls[] = $ip;
                return $ptrMap[$ip] ?? '';
            },
            forwardResolver: function (string $host) use ($forwardMap): array {
                $this->forwardCalls[] = $host;
                return $forwardMap[$host] ?? [];
            },
        );
    }

    private const GOOGLEBOT_UA = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    public function testNonCrawlerUaIsNeverExemptAndSkipsDns(): void
    {
        $v = $this->verifier([], []);
        self::assertFalse($v->isVerifiedCrawler('66.249.66.1', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)'));
        self::assertSame([], $this->reverseCalls, '非爬虫 UA 不得触发任何 DNS 查询');
    }

    public function testEmptyUaIsNeverExempt(): void
    {
        $v = $this->verifier([], []);
        self::assertFalse($v->isVerifiedCrawler('66.249.66.1', ''));
    }

    public function testMissingPtrIsNotExempt(): void
    {
        $v = $this->verifier([], []);
        self::assertFalse($v->isVerifiedCrawler('213.209.159.133', self::GOOGLEBOT_UA));
        self::assertSame([], $this->forwardCalls, '无 PTR 不得做正解');
    }

    public function testPtrOutsideWhitelistIsNotExempt(): void
    {
        // 实测判例：34.22.237.205 → bc.googleusercontent.com（GCP 客户机，双向可匹配）
        $v = $this->verifier(
            ['34.22.237.205' => '205.237.22.34.bc.googleusercontent.com'],
            ['205.237.22.34.bc.googleusercontent.com' => ['34.22.237.205']],
        );
        self::assertFalse($v->isVerifiedCrawler('34.22.237.205', self::GOOGLEBOT_UA), 'googleusercontent.com 是伪装者温床，不得豁免');
    }

    public function testForwardMismatchIsNotExempt(): void
    {
        // PTR 声称 googlebot，但正解不回同一 IP = 伪造 PTR
        $v = $this->verifier(
            ['1.2.3.4' => 'crawl-1-2-3-4.googlebot.com'],
            ['crawl-1-2-3-4.googlebot.com' => ['5.6.7.8']],
        );
        self::assertFalse($v->isVerifiedCrawler('1.2.3.4', self::GOOGLEBOT_UA));
    }

    public function testDoubleVerifiedGooglebotIsExempt(): void
    {
        $v = $this->verifier(
            ['66.249.66.1' => 'crawl-66-249-66-1.googlebot.com'],
            ['crawl-66-249-66-1.googlebot.com' => ['66.249.66.1']],
        );
        self::assertTrue($v->isVerifiedCrawler('66.249.66.1', self::GOOGLEBOT_UA));
    }

    public function testDoubleVerifiedBingbotIsExempt(): void
    {
        $v = $this->verifier(
            ['40.77.167.1' => 'msnbot-40-77-167-1.search.msn.com'],
            ['msnbot-40-77-167-1.search.msn.com' => ['40.77.167.1']],
        );
        self::assertTrue($v->isVerifiedCrawler('40.77.167.1', 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)'));
    }

    public function testPtrSuffixMatchingIsLabelBoundary(): void
    {
        // evilgooglebot.com 不得因为「包含 googlebot.com」而通过
        $v = $this->verifier(
            ['1.2.3.4' => 'crawl.evilgooglebot.com'],
            ['crawl.evilgooglebot.com' => ['1.2.3.4']],
        );
        self::assertFalse($v->isVerifiedCrawler('1.2.3.4', self::GOOGLEBOT_UA));
    }

    public function testTrailingDotAndCaseAreNormalized(): void
    {
        $v = $this->verifier(
            ['66.249.66.1' => 'Crawl-66-249-66-1.GoogleBot.com.'],
            ['crawl-66-249-66-1.googlebot.com' => ['66.249.66.1']],
        );
        self::assertTrue($v->isVerifiedCrawler('66.249.66.1', self::GOOGLEBOT_UA));
    }

    public function testCustomWhitelistDomainsAreHonored(): void
    {
        $v = new CrawlerIdentityVerifier(
            reverseResolver: fn(string $ip): string => 'monet-25.crawler.deepfield.net',
            forwardResolver: fn(string $host): array => ['62.210.142.61'],
            whitelistDomains: ['.deepfield.net'],
        );
        self::assertTrue($v->isVerifiedCrawler('62.210.142.61', 'Mozilla/5.0 (compatible; DeepfieldCrawler/1.0)'));
    }

    public function testUaCrawlerDetection(): void
    {
        self::assertTrue(CrawlerIdentityVerifier::claimsCrawler(self::GOOGLEBOT_UA));
        self::assertTrue(CrawlerIdentityVerifier::claimsCrawler('Mozilla/5.0 (compatible; bingbot/2.0)'));
        self::assertTrue(CrawlerIdentityVerifier::claimsCrawler('SomeBot/1.0 (+http://example.com)'));
        self::assertTrue(CrawlerIdentityVerifier::claimsCrawler('Mozilla/5.0 (compatible; YandexBot/3.0)'));
        self::assertFalse(CrawlerIdentityVerifier::claimsCrawler('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36'));
        self::assertFalse(CrawlerIdentityVerifier::claimsCrawler('curl/8.7.1'));
        self::assertFalse(CrawlerIdentityVerifier::claimsCrawler(''));
    }
}
