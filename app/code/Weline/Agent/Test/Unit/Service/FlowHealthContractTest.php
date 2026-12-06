<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\AgentHealthService;
use Weline\Agent\Service\FlowStatsService;

/**
 * flow-health-patrol 契约测试：
 * 定时健康巡检（僵尸收割 + disabled 级联 + token 告警）
 * 与流程页统计/产物/手风琴运行记录的数据链契约。
 */
final class FlowHealthContractTest extends TestCase
{
    private const ROOT = '/Users/weline/Project/Official/框架/app/code/Weline/Agent';

    public function testAllFlowHealthContractsPass(): void
    {
        $failures = [];
        foreach ($this->contractChecks() as $name => $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                $failures[] = $name . ': ' . $e->getMessage();
            }
        }
        self::assertSame([], $failures, implode("\n", $failures));
    }

    /** @return array<string, callable(): void> */
    private function contractChecks(): array
    {
        return [
            'AgentHealthService::sweep_entry' => function () {
                $src = $this->src('Service/AgentHealthService.php');
                foreach (['function sweep(', 'reapStaleFlowRuns', 'reapOrphanNodeRuns',
                    'reapStaleQueuedTasks', 'sweepDisabledFlowRuns', 'sweepDisabledFlowPatrols',
                    'detectTokenAnomalies'] as $needle) {
                    self::assertStringContainsString($needle, $src);
                }
            },
            'AgentHealthService::cascade_semantics' => function () {
                $src = $this->src('Service/AgentHealthService.php');
                // run 收割→failed/cancelled 终态 + finished_time + result_json.reaped
                foreach (['STATUS_FAILED', 'STATUS_CANCELLED', 'FINISHED_TIME',
                    'reaped_reason', 'cascadeRunChildren', 'INTERRUPT_AT', 'STATUS_SKIPPED'] as $needle) {
                    self::assertStringContainsString($needle, $src);
                }
            },
            'AgentHealthService::patrol_reclaim' => function () {
                $src = $this->src('Service/AgentHealthService.php');
                // disabled/draft 流程节点巡检置 disabled（ref_id '{flow_id}:{node_key}' 前缀解析）
                self::assertStringContainsString('SCOPE_NODE', $src);
                self::assertStringContainsString("'disabled'", $src);
                self::assertStringContainsString('AgentFlow::STATUS_ACTIVE', $src);
            },
            'AgentHealthService::token_alert' => function () {
                $src = $this->src('Service/AgentHealthService.php');
                foreach (['REF_NODE_RUN', 'monitor_alert', 'flow_token_spike',
                    'global_token_spike', 'TOTAL_TOKENS'] as $needle) {
                    self::assertStringContainsString($needle, $src);
                }
            },
            'AgentHealthRunner::cron_contract' => function () {
                $src = $this->src('Cron/AgentHealthRunner.php');
                self::assertStringContainsString('CronTaskInterface', $src);
                self::assertStringContainsString("'*/5 * * * *'", $src);
                self::assertStringContainsString('agent_health_runner', $src);
                self::assertStringContainsString('AgentHealthService', $src);
            },
            'Flow::postSave_disabled_cascade' => function () {
                $src = $this->src('Controller/Api/V1/Flow.php');
                self::assertStringContainsString('sweepDisabledFlowRuns', $src);
                self::assertStringContainsString('sweepDisabledFlowPatrols', $src);
                self::assertStringContainsString('STATUS_DISABLED', $src);
            },
            'Flow::deliverables_endpoint' => function () {
                $src = $this->src('Controller/Api/V1/Flow.php');
                self::assertStringContainsString('function getDeliverables', $src);
                self::assertStringContainsString('FlowStatsService', $src);
            },
            'FlowStatsService::aggregation_chains' => function () {
                $src = $this->src('Service/FlowStatsService.php');
                foreach (['statsForFlows', 'deliverablesForFlow', 'sessionIdForRun',
                    'statsForRuns', 'REF_NODE_RUN', 'REF_NODE', 'flow_run_',
                    'TOTAL_TOKENS', 'run_count', 'deliverable_count', 'total_tokens'] as $needle) {
                    self::assertStringContainsString($needle, $src);
                }
            },
            'FlowStatsService::ref_id_parsing' => function () {
                $src = $this->src('Service/FlowStatsService.php');
                // deliverable ref_id '{run_id}:{node_key}' 前缀解析
                self::assertStringContainsString("strstr(", $src);
            },
            'frontend::accordion_and_stats' => function () {
                $src = file_get_contents(self::ROOT . '/view/statics/js/agent-flow.js');
                // REQ-075 OPS 模式重构：统计从侧栏 statLink/af-flow-stats 变为行内 af-mg-chip
                // （data-act=acc/deliverables 接线在 onManageClick），手风琴契约不变
                foreach (['_accOpen', 'toggleFlowAcc', 'fillAccRuns', 'runRow',
                    'openRunCanvas', 'openRunSession', 'af-mg-chip', 'openDeliverablesFor'] as $needle) {
                    self::assertStringContainsString($needle, $src);
                }
                // 牵头人会话深链参数（chat 页已内置 ?session=）
                self::assertStringContainsString('/agent/frontend/chat?session=', $src);
            },
            'frontend::deliverables_drawer' => function () {
                $js = file_get_contents(self::ROOT . '/view/statics/js/agent-flow.js');
                foreach (['openDeliverablesFor', 'loadDeliverables', 'deliverableItem',
                    'af-del-item', '/deliverables?flow_id='] as $needle) {
                    self::assertStringContainsString($needle, $js);
                }
                $phtml = file_get_contents(self::ROOT . '/view/templates/frontend/flow/index.phtml');
                foreach (['afDeliverables', 'flowDeliverablesBtn', 'afDelList', '产物管理'] as $needle) {
                    self::assertStringContainsString($needle, $phtml);
                }
            },
            'chat::session_deeplink_exists' => function () {
                $src = file_get_contents(self::ROOT . '/view/statics/js/agent-chat.js');
                self::assertStringContainsString("sp.get('session')", $src);
                self::assertStringContainsString('openSession(deepSid)', $src);
            },
        ];
    }

    private function src(string $rel): string
    {
        $path = self::ROOT . '/' . $rel;
        self::assertFileExists($path, 'missing ' . $rel);
        return (string)file_get_contents($path);
    }
}
