<?php

declare(strict_types=1);

namespace Weline\SiteSetupAssistant\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\SiteSetupAssistant\Api\SetupTaskProviderInterface;
use Weline\SiteSetupAssistant\Service\SetupTaskCollector;
use Weline\SiteSetupAssistant\Service\SetupTaskGate;

final class SetupTaskGateTest extends TestCase
{
    public function testDevAndLocalDeployModesAreExempt(): void
    {
        $gate = new SetupTaskGate();
        foreach (['dev', 'local', ' DEV '] as $mode) {
            self::assertTrue($gate->isExempt($mode), $mode . ' 必须豁免');
        }
        foreach (['prod', 'production', 'staging', ''] as $mode) {
            self::assertFalse($gate->isExempt($mode), $mode . ' 不得豁免');
        }
    }

    public function testPendingTasksRankSetupBeforePerformanceAndExposeAutomation(): void
    {
        $collector = new class ([
            new class implements SetupTaskProviderInterface {
                public function provideTasks(array $context = []): array
                {
                    return [
                        ['code' => 'perf', 'title' => '性能', 'status' => 'todo', 'group' => 'performance', 'sort' => 5],
                        ['code' => 'cdn_rules', 'title' => 'CDN 规则', 'status' => 'todo', 'sort' => 10, 'meta' => [
                            'automation' => ['kind' => 'auto_cli', 'command' => 'php bin/w cdn:rules:push:defaults --domain=example.com'],
                        ]],
                        ['code' => 'smtp', 'title' => '邮件', 'status' => 'todo', 'sort' => 30],
                        ['code' => 'done_task', 'title' => '已完成', 'status' => 'done', 'sort' => 1],
                    ];
                }
            },
        ]) extends SetupTaskCollector {
            /** @param list<SetupTaskProviderInterface> $providers */
            public function __construct(private readonly array $providers)
            {
            }

            protected function getProviders(): array
            {
                return $this->providers;
            }
        };

        $pending = $collector->pendingTasks(['website_id' => 0]);
        self::assertSame(['cdn_rules', 'smtp', 'perf'], \array_column($pending, 'code'), 'setup 组先于 performance，组内按 sort');

        $byCode = [];
        foreach ($pending as $task) {
            $byCode[(string)$task['code']] = $task;
        }
        self::assertSame('auto_cli', $byCode['cdn_rules']['automation']['kind']);
        self::assertSame('php bin/w cdn:rules:push:defaults --domain=example.com', $byCode['cdn_rules']['automation']['command']);
        self::assertSame('manual', $byCode['smtp']['automation']['kind'], '未声明 automation 一律按 manual');
        self::assertSame('manual', $byCode['perf']['automation']['kind']);
        self::assertArrayNotHasKey('done_task', $byCode);
    }

    public function testSummaryLineNamesCountTopTaskAndAutomation(): void
    {
        $gate = new SetupTaskGate();
        $line = $gate->summaryLine([
            ['code' => 'cdn_rules', 'title' => 'CDN 规则', 'automation' => ['kind' => 'auto_cli', 'command' => 'php bin/w cdn:rules:push:defaults']],
            ['code' => 'smtp', 'title' => '邮件', 'automation' => ['kind' => 'manual']],
        ]);

        self::assertStringContainsString('2', $line);
        self::assertStringContainsString('CDN 规则', $line);
        self::assertStringContainsString('auto_cli', $line);
        self::assertSame('', $gate->summaryLine([]), '无待办不产出提示');
    }
}
