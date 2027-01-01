<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmBakeIdentity;

final class FpcWarmBakeIdentityTest extends TestCase
{
    public function testHandshakeDriftDetectsThemeBuildChange(): void
    {
        self::assertTrue(FpcWarmBakeIdentity::handshakeDrift(
            'fc6831c9e2',
            '854cfe94f38c',
            'fc6831c9e2',
            '29286669d5db'
        ));
        self::assertFalse(FpcWarmBakeIdentity::handshakeDrift(
            'fc6831c9e2',
            '854cfe94f38c',
            'fc6831c9e2',
            '854cfe94f38c'
        ));
        self::assertTrue(FpcWarmBakeIdentity::bakeDrift(
            'fc6831c9e2',
            '854cfe94f38c',
            'fc6831c9e2',
            '29286669d5db'
        ));
    }

    public function testThemeBatchDriftDetectsEpochOrBatchChange(): void
    {
        $baked = (string)\json_encode([
            '2' => ['batch_id' => 'tu-20261228-075235-9e2d4f', 'epoch' => 105, 'source_digest' => 'aa'],
        ]);
        self::assertTrue(FpcWarmBakeIdentity::themeBatchDrift($baked, [
            '2' => ['batch_id' => 'tu-20261229-141440-03052b', 'epoch' => 106],
        ]));
        self::assertFalse(FpcWarmBakeIdentity::themeBatchDrift($baked, [
            '2' => ['batch_id' => 'tu-20261228-075235-9e2d4f', 'epoch' => 105],
        ]));
        // 恰好领先一代：新批次随包上送，接收端 adoptThemeBatches 以 CAS 推进一代（不判漂移）。
        self::assertFalse(FpcWarmBakeIdentity::themeBatchDrift($baked, [
            '2' => ['batch_id' => 'tu-20261229-141440-03052b', 'epoch' => 104],
        ]));
        // 领先多代：stage 必拒（epoch_gap），必须判漂移重烤。
        self::assertTrue(FpcWarmBakeIdentity::themeBatchDrift($baked, [
            '2' => ['batch_id' => 'tu-20261229-141440-03052b', 'epoch' => 103],
        ]));
        self::assertFalse(FpcWarmBakeIdentity::themeBatchDrift('', ['2' => ['batch_id' => 'tu-x', 'epoch' => 1]]));
    }

    public function testStalePushReasonCoversStageAndActivateGates(): void
    {
        self::assertTrue(FpcWarmBakeIdentity::isStalePushReason(
            'remote_stage_failed:theme_batch_mismatch:theme_compile_failed:4:epoch_gap:115->114'
        ));
        self::assertTrue(FpcWarmBakeIdentity::isStalePushReason(
            'remote_activate_failed:version_mismatch:theme_build_id'
        ));
        self::assertFalse(FpcWarmBakeIdentity::isStalePushReason('payload_transfer_rsync_failed:exit255'));
        self::assertFalse(FpcWarmBakeIdentity::isStalePushReason(''));
        self::assertFalse(FpcWarmBakeIdentity::isStalePushReason(
            'remote_stage_failed:theme_batch_mismatch:source_mismatch'
        ));
        self::assertTrue(FpcWarmBakeIdentity::isRejectedPackReason(
            'remote_stage_failed:theme_batch_mismatch:theme_compile_failed:2:source_mismatch'
        ));
        self::assertFalse(FpcWarmBakeIdentity::isRejectedPackReason(
            'remote_stage_failed:theme_batch_mismatch:theme_compile_failed:4:epoch_gap:115->114'
        ));
        self::assertTrue(FpcWarmBakeIdentity::isRejectedPackReason(
            'remote_stage_failed:package_mixed_theme_epochs'
        ));
        self::assertFalse(FpcWarmBakeIdentity::isStalePushReason(
            'remote_stage_failed:package_mixed_theme_epochs'
        ));
        self::assertFalse(FpcWarmBakeIdentity::isStalePushReason(
            'remote_stage_failed:theme_compile_failed:verify_failed'
        ));
    }
}
