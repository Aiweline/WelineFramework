<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Model\FpcWarmAssist;

/**
 * 强制预热契约（2026-12-19 需求）：
 *
 *  - 强制预热 = 忽略已预热/TTL/断点，全量重烤，并在激活时跳过线上版本断言；
 *  - 来源两条：CLI `--force`，或后台「临时强制预热」窗口（force_until，到期自动失效）；
 *  - 窗口状态落在 assist 行，预热与回传都读同一处，不靠调用方各传一份。
 *
 * 本测试只锁「代码路径仍在」；真机行为由生产验收覆盖。
 */
final class ForcePrewarmContractTest extends TestCase
{
    private function source(string $class): string
    {
        return (string)\file_get_contents((string)(new \ReflectionClass($class))->getFileName());
    }

    public function testAssistModelCarriesTemporaryForceWindow(): void
    {
        $src = $this->source(FpcWarmAssist::class);
        self::assertStringContainsString("schema_fields_FORCE_UNTIL = 'force_until'", $src);
        self::assertStringContainsString('public function isForceActive(', $src);
        self::assertStringContainsString('> ($now ?? \\time())', $src);
    }

    public function testSenderForcesFullRerenderAndBypassesResumeState(): void
    {
        $src = $this->source(\Weline\FpcWarm\Service\FpcWarmSenderService::class);
        self::assertStringContainsString('$this->force = !empty($target[\'force\']);', $src);
        self::assertStringContainsString("\$scope = 'all';", $src);
        self::assertStringContainsString("\$target['fresh'] = 1;", $src);
        self::assertStringContainsString("'force' => \$this->force ? '1' : '0'", $src);
    }

    public function testReceiverSkipsVersionAssertionsOnlyWhenForced(): void
    {
        $src = $this->source(\Weline\FpcWarm\Service\FpcWarmReceiverService::class);
        self::assertStringContainsString('$force = !empty($expected[\'force\']);', $src);
        self::assertStringContainsString('if (!$force && $currentCommit', $src);
        self::assertStringContainsString('if (!$force && $currentTheme', $src);
        self::assertStringContainsString('if (!$force && $expectedCount', $src);
    }

    public function testAssistServiceReadsWindowForBothWarmAndPush(): void
    {
        $src = $this->source(\Weline\FpcWarm\Service\FpcWarmAssistService::class);
        self::assertStringContainsString('public function setForceWindow(', $src);
        self::assertSame(2, \substr_count($src, '$force = !empty($options[\'force\']) || $assist->isForceActive();'), '预热与回传都必须读同一处强制窗口');    }

    public function testCliExposesForceFlag(): void
    {
        $src = $this->source(\Weline\FpcWarm\Console\Fpc\Warm::class);
        self::assertStringContainsString("\\in_array('--force', \$args, true)", $src);
    }
}
