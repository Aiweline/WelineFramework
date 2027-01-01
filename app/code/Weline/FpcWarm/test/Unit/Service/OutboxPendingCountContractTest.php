<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmAssistService;
use Weline\FpcWarm\Service\FpcWarmAssistWatchService;
use Weline\FpcWarm\Service\FpcWarmSenderService;

/**
 * 边烤边传计数与拉起契约（2026-12-28）：
 *
 *  - outboxPending 必须 ORM COUNT，禁止无界 fetchArray（>10000 行会 Unbounded SELECT，
 *    旧 catch 返 0 → UI 待传假 0、巡检不拉 push）。
 *  - 禁止 catch Throwable 后静默返 0（掩盖根因）。
 *  - warm 后台启动必须并行拉起 push（wait_for_renderer）。
 *  - 巡检 push 命令必须带 --wait-for-renderer。
 *  - SSH lane 在 wait 模式下不得先空等 marker 再传（须先消费 pending）。
 */
final class OutboxPendingCountContractTest extends TestCase
{
    private static function assistSource(): string
    {
        $ref = new \ReflectionClass(FpcWarmAssistService::class);

        return (string)\file_get_contents((string)$ref->getFileName());
    }

    private static function watchSource(): string
    {
        $ref = new \ReflectionClass(FpcWarmAssistWatchService::class);

        return (string)\file_get_contents((string)$ref->getFileName());
    }

    private static function senderSource(): string
    {
        $ref = new \ReflectionClass(FpcWarmSenderService::class);

        return (string)\file_get_contents((string)$ref->getFileName());
    }

    public function testOutboxPendingUsesCountNotFetchArray(): void
    {
        $src = self::assistSource();
        $pos = \strpos($src, 'function outboxPending');
        self::assertNotFalse($pos);
        $chunk = \substr($src, $pos, 900);
        self::assertStringContainsString('->count()', $chunk);
        self::assertStringNotContainsString('fetchArray()', $chunk);
        self::assertStringNotContainsString('catch (\Throwable)', $chunk);
    }

    public function testWarmSpawnStartsPipelinePush(): void
    {
        $src = self::assistSource();
        self::assertStringContainsString("spawnBackground(\$assistId, 'push'", $src);
        self::assertStringContainsString("'wait_for_renderer' => 1", $src);
        self::assertStringContainsString('pipeline_push', $src);
    }

    public function testPartialPushedKeepsAssistRunning(): void
    {
        $src = self::assistSource();
        self::assertStringContainsString("\$reason === 'partial_pushed'", $src);
        self::assertMatchesRegularExpression(
            "/partial_pushed[\s\S]{0,400}STATUS_RUNNING/",
            $src
        );
    }

    public function testWatchPushWaitsForRenderer(): void
    {
        $spawn = $this->methodSource(FpcWarmAssistWatchService::class, 'spawn');
        // 巡检 spawn 为独立后台拉起（watch-*.log 命名为巡检特有，不走 spawnBackground）；
        // 行为契约不变：warm 动作必须并行拉起带 --wait-for-renderer 的 push（边烤边传）。
        self::assertStringContainsString('ACTION_WARM', $spawn);
        self::assertStringContainsString('--wait-for-renderer', $spawn);
        self::assertStringContainsString("2>&1 &'", $spawn);
        $bg = $this->methodSource(FpcWarmAssistService::class, 'spawnBackground');
        self::assertStringContainsString('--wait-for-renderer', $bg);
        self::assertStringContainsString('createDetachedPhpArgv', $bg);
    }

    public function testSshLaneDoesNotIdleWaitForMarkerBeforeDrain(): void
    {
        $src = self::senderSource();
        $pos = \strpos($src, 'function pushViaSshLane');
        self::assertNotFalse($pos);
        $end = \strpos($src, 'function gcPayloads', $pos);
        $chunk = \substr($src, $pos, ($end !== false ? $end : $pos + 12000) - $pos);
        // 旧实现：wait 时 while (!is_file($markerPath)) sleep——禁止回归。
        self::assertStringNotContainsString('while (!\\is_file($markerPath))', $chunk);
        self::assertStringContainsString('waiting for renderer/outbox', $chunk);
        self::assertStringContainsString("'partial_pushed'", $chunk);
        self::assertStringContainsString('while (true)', $chunk);
        self::assertStringContainsString('fetchPendingOutboxRows', $chunk);
        self::assertStringNotContainsString('limit(500000)', $chunk);
        $fetch = $this->methodSource(FpcWarmSenderService::class, 'fetchPendingOutboxRows');
        self::assertStringContainsString('SSH_SHIP_BATCH', self::senderSource());
        self::assertStringContainsString('limit($limit)', $fetch);
        self::assertStringNotContainsString('$all = []', $fetch);
    }

    public function testPushPipelinesWhileRendererIncomplete(): void
    {
        $push = $this->methodSource(FpcWarmAssistService::class, 'push');
        self::assertStringContainsString('hasRenderComplete', $push);
        self::assertStringContainsString('isSiteBusy', $push);
        self::assertStringContainsString('$waitForRenderer = true', $push);
        $spawn = $this->methodSource(FpcWarmAssistService::class, 'spawnBackground');
        self::assertStringContainsString('hasRenderComplete', $spawn);
        self::assertStringContainsString('--wait-for-renderer', $spawn);
        self::assertStringContainsString('rejected_pack_rewarming', (string)\file_get_contents(
            (new \ReflectionClass(\Weline\FpcWarm\Service\FpcWarmAssistWatchService::class))->getFileName()
        ));
        self::assertStringContainsString('isBakePackRejected', $push);
        self::assertStringContainsString('sleep(10)', $push);
        $setJob = $this->methodSource(FpcWarmSenderService::class, 'setJobStatus');
        self::assertStringContainsString('find()->fetch()', $setJob);
        self::assertStringContainsString('$fresh->save()', $setJob);
        self::assertStringNotContainsString('$job->save()', $setJob);
    }

    public function testActiveDeployPrefersWarmStateOverOldestOutbox(): void
    {
        $src = self::senderSource();
        self::assertStringContainsString('function resolveActiveDeployId', $src);
        $pos = \strpos($src, 'function resolveActiveDeployId');
        self::assertNotFalse($pos);
        $chunk = \substr($src, $pos, 2800);
        // warm-state 必须先于 outbox ASC peek。
        $statePos = \strpos($chunk, 'statePath');
        $peekPos = \strpos($chunk, 'FpcWarmOutbox::schema_fields_ID');
        self::assertNotFalse($statePos, 'resolveActiveDeployId must read warm-state');
        self::assertNotFalse($peekPos, 'resolveActiveDeployId must fall back to outbox peek');
        self::assertLessThan($peekPos, $statePos);
        // 只认最新任务；旧 rendering/pushing 残留不得抢走当前 pending deploy。
        self::assertStringContainsString('STATUS_RENDERING', $chunk);
        self::assertStringContainsString('STATUS_PUSHING', $chunk);
        self::assertStringNotContainsString("], 'IN')", $chunk);
        self::assertStringContainsString('schema_fields_ID, \'DESC\'', $chunk);
    }

    public function testSshLaneActivatesOnlyAfterCurrentDeployDrain(): void
    {
        $lane = $this->methodSource(FpcWarmSenderService::class, 'pushViaSshLane');
        self::assertStringContainsString('countPendingOutbox', $lane);
        self::assertStringContainsString('sshLaneDrainReady', $lane);
        self::assertStringContainsString('$activateNow = $drainReady && $pendingLeft <= \\count($rows)', $lane);
        self::assertStringContainsString('$shipIdentity, 4, $activateNow)', $lane);
        self::assertStringNotContainsString('$renderComplete = \\is_file($markerPath);', $lane);
        self::assertStringContainsString('!$waitForRenderer && !$drainReady', $lane);
        $count = $this->methodSource(FpcWarmSenderService::class, 'countPendingOutbox');
        self::assertStringContainsString('->count()', $count);
        self::assertStringNotContainsString('fetchArray()', $count);
        $ready = $this->methodSource(FpcWarmSenderService::class, 'sshLaneDrainReady');
        self::assertStringContainsString('STATUS_ACTIVATED', $ready);
        $src = self::senderSource();
        self::assertStringContainsString('activateExistingPackage', $src);
        self::assertStringContainsString('outbox drained, activating last package', $src);
        $lane = (string)\file_get_contents((new \ReflectionClass(\Weline\FpcWarm\Service\FpcWarmSshLaneService::class))->getFileName());
        self::assertStringContainsString('function activateExistingPackage', $lane);
        self::assertStringContainsString("'fpc:warm', 'activate'", $lane);
    }

    public function testPurgeStaleOutboxKeepsActiveDeploy(): void
    {
        $src = self::senderSource();
        self::assertStringContainsString('function purgeStaleOutbox', $src);
        $pos = \strpos($src, 'function purgeStaleOutbox');
        self::assertNotFalse($pos);
        $end = \strpos($src, 'function removeDirRecursive', $pos);
        $chunk = \substr($src, $pos, ($end !== false ? $end : $pos + 4000) - $pos);
        self::assertStringContainsString('resolveActiveDeployId', $chunk);
        self::assertStringContainsString("'removed_deploys'", $chunk);
        // 必须按 deploy 删除，且跳过 keep。
        self::assertStringContainsString('if ($deploy === \'\' || $deploy === $keep)', $chunk);
        $assist = self::assistSource();
        self::assertStringContainsString('function purgeStaleOutbox', $assist);
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new \ReflectionMethod($class, $method);
        $lines = \file((string)$ref->getFileName());
        self::assertIsArray($lines);

        return \implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }
}
