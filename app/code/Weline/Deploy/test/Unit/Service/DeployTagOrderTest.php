<?php

declare(strict_types=1);

namespace Weline\Deploy\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Deploy\Service\DeployWebhookExpectWatchService;

final class DeployTagOrderTest extends TestCase
{
    public function testDatedReleaseTagBeatsLegacyPaddedTags(): void
    {
        $tags = [
            'release-99999999999999999999999999-b16028ebab',
            'release-999999999999-aaad97aae7',
            'release-b8a144bcbd',
            'release-202701021630-abc123def4',
        ];
        \usort($tags, [DeployWebhookExpectWatchService::class, 'compareTags']);

        self::assertSame('release-202701021630-abc123def4', \end($tags));
    }

    public function testNewerDatedTagWins(): void
    {
        self::assertLessThan(
            0,
            DeployWebhookExpectWatchService::compareTags(
                'release-202701021630-abc123def4',
                'release-202701031015-ffeeddccbb',
            ),
        );
    }

    public function testLegacyPaddedTagStillOrdersAmongItself(): void
    {
        self::assertLessThan(
            0,
            DeployWebhookExpectWatchService::compareTags(
                'release-999999999999-aaad97aae7',
                'release-99999999999999999999999999-b16028ebab',
            ),
        );
    }
}
