<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Setup\Kernel;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Setup\Kernel\StagePipeline;
use Weline\Framework\Setup\Kernel\StageResult;
use Weline\Framework\Setup\Kernel\UpgradeSession;
use Weline\Framework\Setup\Kernel\UpgradeStageInterface;

final class StagePipelineTest extends TestCase
{
    private string $runRoot = '';

    protected function setUp(): void
    {
        $this->runRoot = \sys_get_temp_dir() . '/weline-stage-pipeline-' . \bin2hex(\random_bytes(6));
    }

    protected function tearDown(): void
    {
        $dir = $this->runRoot;
        if (\is_dir($dir)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
            }
            \rmdir($dir);
        }
    }

    private function makeStage(string $key, array $requires, callable $run): UpgradeStageInterface
    {
        return new class($key, $requires, $run) implements UpgradeStageInterface {
            public function __construct(private string $k, private array $r, private $fn)
            {
            }

            public function key(): string
            {
                return $this->k;
            }

            public function requires(): array
            {
                return $this->r;
            }

            public function shouldRun(): bool
            {
                return true;
            }

            public function run(): StageResult
            {
                return ($this->fn)();
            }
        };
    }

    public function testStageDurationIsMeasuredAndPersistedToReport(): void
    {
        $session = new UpgradeSession('pipeline-timing', $this->runRoot);
        $session->begin();
        $pipeline = new StagePipeline($session);
        $pipeline->add($this->makeStage('slow', [], static function (): StageResult {
            \usleep(20_000);
            return new StageResult(StageResult::OK, '', ['k' => 'v']);
        }));
        $pipeline->add($this->makeStage('fast', ['slow'], static fn (): StageResult => new StageResult(StageResult::OK)));

        self::assertSame(0, $pipeline->run());

        $report = \json_decode((string)\file_get_contents($session->reportPath()), true);
        self::assertIsArray($report);
        self::assertSame(['slow', 'fast'], \array_column($report['stages'], 'key'));
        self::assertGreaterThanOrEqual(15.0, $report['stages'][0]['duration_ms']);
        self::assertSame(['k' => 'v'], $report['stages'][0]['meta']);
        self::assertGreaterThanOrEqual(0.0, $report['stages'][1]['duration_ms']);
        self::assertIsFloat($report['stages'][1]['duration_ms']);
        self::assertArrayHasKey('metrics', $report);
    }

    public function testMetricsRoundTripThroughProgressAndReport(): void
    {
        $session = new UpgradeSession('pipeline-metrics', $this->runRoot);
        $session->begin();
        $session->recordMetrics(['total_ms' => 1234.5, 'phases_ms' => ['a' => 10.0]]);

        $loaded = UpgradeSession::load($this->runRoot . '/pipeline-metrics');
        self::assertNotNull($loaded);
        // JSON 往返会把 10.0 还原为整数 10，按数值比较
        self::assertEquals(['total_ms' => 1234.5, 'phases_ms' => ['a' => 10.0]], $loaded->metrics());

        self::assertSame(0, $session->closeout(true));
        $report = \json_decode((string)\file_get_contents($session->reportPath()), true);
        self::assertEquals(['total_ms' => 1234.5, 'phases_ms' => ['a' => 10.0]], $report['metrics']);
    }

    public function testSessionWithoutMetricsKeepsEmptyObjectShape(): void
    {
        $session = new UpgradeSession('pipeline-empty', $this->runRoot);
        $session->begin();
        self::assertSame(0, $session->closeout(true));
        $report = \json_decode((string)\file_get_contents($session->reportPath()), true);
        self::assertArrayHasKey('metrics', $report);
        self::assertSame([], $report['metrics']);
    }
}
