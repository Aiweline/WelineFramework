<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Console\Fpc\Warm;
use Weline\FpcWarm\Service\FpcWarmAssistService;
use Weline\FpcWarm\Service\FpcWarmAssistWatchService;
use Weline\FpcWarm\Service\FpcWarmSenderService;

/**
 * 世代变更必须自动中止旧烤包并重烤（2026-12-28）：
 * status 回告身份、进行中任务可中止、传输失败立即重烤、SSH 拉 pending 不得无界。
 */
final class GenerationChangeRewarmContractTest extends TestCase
{
    public function testStatusRefreshKeepsLiveIdentity(): void
    {
        $src = $this->methodSource(FpcWarmAssistService::class, 'refreshOriginGrantState');
        self::assertStringContainsString('action=status', $src);
        self::assertStringContainsString("'code_commit'", $src);
        self::assertStringContainsString("'theme_build_id'", $src);
        self::assertStringContainsString("'theme_epochs'", $src);
        self::assertStringContainsString('grant_deleted', $src);
        self::assertStringContainsString('ssh_fallback', $src);
        self::assertStringContainsString('invalid_token', $src);
        self::assertStringContainsString('readOriginIdentity', $src);
        self::assertStringContainsString('themeEpochsFromSsh', $src);
        $epochsHelper = $this->methodSource(FpcWarmAssistService::class, 'themeEpochsFromSsh');
        self::assertStringContainsString('readOriginThemeEpochs', $epochsHelper);
        $jsonPos = \strpos($src, 'json_decode');
        $fallbackPos = \strpos($src, 'readOriginIdentity');
        self::assertNotFalse($jsonPos);
        self::assertNotFalse($fallbackPos);
        self::assertGreaterThan($jsonPos, $fallbackPos, 'SSH identity fallback must run after status JSON is parsed, including maintenance JSON');
    }

    public function testStaleCheckUsesBakeStateAndStatusHint(): void
    {
        $src = $this->methodSource(FpcWarmAssistService::class, 'isBakeIdentityStale');
        self::assertStringContainsString('bakedIdentity', $src);
        self::assertStringContainsString('bakeDrift', $src);
        self::assertStringContainsString('themeBatchDrift', $src);
        self::assertStringContainsString('liveHint', $src);
        $live = $this->methodSource(FpcWarmAssistService::class, 'liveIdentity');
        self::assertStringContainsString("empty(\$status['ok'])", $live);
        self::assertStringContainsString('status_failed', $live);
        $statusPos = \strpos($live, 'refreshOriginGrantState');
        $failPos = \strpos($live, "empty(\$status['ok'])");
        $handshakePos = \strpos($live, 'handshake(');
        self::assertNotFalse($statusPos);
        self::assertNotFalse($failPos);
        self::assertNotFalse($handshakePos);
        self::assertLessThan($handshakePos, $failPos, 'status failure must return before register handshake');
    }

    public function testInFlightJobsCanStopOnIdentityDrift(): void
    {
        $warmCli = (string)\file_get_contents((new \ReflectionClass(Warm::class))->getFileName());
        self::assertStringContainsString('identityShouldStop', $warmCli);
        $stop = $this->methodSource(FpcWarmAssistService::class, 'identityShouldStop');
        self::assertStringContainsString('hasIdentityAbort', $stop);
        self::assertStringContainsString('isBakeIdentityStale', $stop);
        self::assertStringContainsString('readOriginGrantSnapshot', $stop);
        self::assertStringContainsString('writeOriginGrantSnapshot', $this->methodSource(FpcWarmAssistService::class, 'refreshOriginGrantState'));
        self::assertStringContainsString('false)', $stop);
        $warm = $this->methodSource(FpcWarmAssistService::class, 'warm');
        self::assertStringContainsString('identityShouldStop', $warm);
        self::assertStringContainsString('syncForAssist', $warm);
        self::assertStringContainsString('applyOriginBakeContract', $warm);
        self::assertStringContainsString('isBakeContractMissing', $warm);
        self::assertStringContainsString('tryAcquireSiteLock', $warm);
        self::assertStringContainsString('identity_stale', $this->methodSource(FpcWarmAssistService::class, 'warmWithRenderEnv'));
        $renderEnv = $this->methodSource(FpcWarmAssistService::class, 'warmWithRenderEnv');
        self::assertStringContainsString('readOriginEpoch', $renderEnv);
        self::assertStringContainsString('origin_theme_epoch_unaligned', $renderEnv);
        $reseedPos = \strrpos($renderEnv, 'seedOriginGenerationState');
        $epochPos = \strpos($renderEnv, 'readOriginEpoch');
        $renderPos = \strpos($renderEnv, '$sender->run(');
        self::assertNotFalse($reseedPos);
        self::assertNotFalse($epochPos);
        self::assertNotFalse($renderPos);
        self::assertLessThan($epochPos, $reseedPos, 'origin epoch must be checked after clone pointer reseed');
        self::assertLessThan($renderPos, $epochPos, 'epoch alignment must fail closed before render');
        $lockPos = \strpos($warm, 'tryAcquireSiteLock');
        $overlayPos = \strpos($warm, 'syncForAssist');
        $clonePos = \strpos($warm, 'openWarmClone');
        self::assertNotFalse($lockPos);
        self::assertNotFalse($overlayPos);
        self::assertNotFalse($clonePos);
        self::assertLessThan($overlayPos, $lockPos, 'warm lock must be held before origin theme overlay rsync');
        self::assertLessThan($clonePos, $lockPos, 'warm lock must be held before cloning');
    }

    public function testPushMismatchSpawnsFreshWarm(): void
    {
        $push = $this->methodSource(FpcWarmAssistService::class, 'push');
        self::assertStringContainsString("spawnBackground(\$assistId, 'warm', ['fresh' => 1])", $push);
        self::assertStringContainsString('requestIdentityAbort', $push);
        self::assertStringContainsString('identity_stale', $push);
        $write = $this->methodSource(FpcWarmAssistService::class, 'writePushResult');
        self::assertStringContainsString('isStalePushReason', $write);
    }

    public function testWatchUsesStatusIdentityAndAbortsBusyStaleJobs(): void
    {
        $tick = $this->methodSource(FpcWarmAssistWatchService::class, 'tickAssist');
        self::assertStringContainsString("originState['code_commit']", $tick);
        self::assertStringContainsString("originState['theme_build_id']", $tick);
        self::assertStringContainsString('stale_bake_aborting', $tick);
        self::assertStringContainsString('rejected_pack', $tick);
        self::assertStringContainsString('isBakePackRejected', $tick);
        self::assertStringContainsString('requestIdentityAbort', $tick);
        self::assertStringContainsString('rejected_pack_rewarming', $tick);
        $spawn = $this->methodSource(FpcWarmAssistWatchService::class, 'spawn');
        self::assertStringContainsString('--wait-for-renderer', $spawn);
        self::assertStringContainsString('ACTION_WARM', $spawn);
    }

    public function testSshLaneFetchesPendingInBoundedBatches(): void
    {
        $src = (string)\file_get_contents((new \ReflectionClass(FpcWarmSenderService::class))->getFileName());
        self::assertStringContainsString('function fetchPendingOutboxRows', $src);
        $fetch = $this->methodSource(FpcWarmSenderService::class, 'fetchPendingOutboxRows');
        self::assertStringContainsString('limit($limit)', $fetch);
        self::assertStringContainsString('SSH_SHIP_BATCH', $src);
        self::assertStringNotContainsString('limit(500000)', $src);
        self::assertStringNotContainsString('$all = []', $fetch);
        $lane = $this->methodSource(FpcWarmSenderService::class, 'pushViaSshLane');
        self::assertStringContainsString('fetchPendingOutboxRows', $lane);
        $run = $this->methodSource(FpcWarmSenderService::class, 'run');
        self::assertStringContainsString('resumeBreakpoint', $run);
    }

    public function testBakeContractMissingForcesFreshRewarm(): void
    {
        $stale = $this->methodSource(FpcWarmAssistService::class, 'isBakeIdentityStale');
        self::assertStringContainsString('isBakeContractMissing', $stale);
        $missing = $this->methodSource(FpcWarmAssistService::class, 'isBakeContractMissing');
        self::assertStringContainsString('has_static_contract', $missing);
        self::assertStringContainsString('bake_contract', $missing);
        $apply = $this->methodSource(FpcWarmAssistService::class, 'applyOriginBakeContract');
        self::assertStringContainsString('readOriginStaticFlagsViaSsh', $apply);
        $compile = $this->methodSource(FpcWarmAssistService::class, 'compileSiteThemesInEnv');
        self::assertStringContainsString('WELINE_STATIC_BUILD_ID', $compile);
        $warmEnv = $this->methodSource(FpcWarmAssistService::class, 'warmWithRenderEnv');
        self::assertStringContainsString('seedOriginGenerationState', $warmEnv);
        $seedPos = \strpos($warmEnv, 'seedOriginGenerationState');
        $compilePos = \strpos($warmEnv, 'compileSiteThemesInEnv');
        $reseedPos = \strrpos($warmEnv, 'seedOriginGenerationState');
        self::assertNotFalse($seedPos);
        self::assertNotFalse($compilePos);
        self::assertNotFalse($reseedPos);
        self::assertLessThan($compilePos, $seedPos, 'origin generation files must be seeded before theme compile');
        self::assertGreaterThan($compilePos, $reseedPos, 'origin generation files must be re-seeded after theme compile');
        $seed = $this->methodSource(FpcWarmAssistService::class, 'seedOriginGenerationState');
        self::assertStringContainsString('FpcWarmOriginGenerationSync', $seed);
        $render = (string)\file_get_contents((new \ReflectionClass(\Weline\FpcWarm\Console\Fpc\Render::class))->getFileName());
        self::assertStringContainsString('applyOriginStaticBuildId', $render);
        $pool = (string)\file_get_contents((new \ReflectionClass(\Weline\FpcWarm\Service\FpcWarmProcessPool::class))->getFileName());
        self::assertStringContainsString('WELINE_STATIC_BUILD_ID', $pool);
        $ssh = $this->methodSource(FpcWarmAssistService::class, 'readOriginStaticFlagsViaSsh');
        self::assertStringContainsString('extend/server/php/bin/php', $ssh);
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new \ReflectionMethod($class, $method);
        $lines = \file((string)$ref->getFileName());
        self::assertIsArray($lines);

        return \implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }
}
