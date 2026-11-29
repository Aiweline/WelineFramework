<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Worker;

use PHPUnit\Framework\TestCase;


/**
 * Aggregated contract suite (merged from 1 *ContractTest files).
 * Observe one overall pass/fail via testAllServerWorkerContractsPass().
 */
final class ServerWorkerContractsTest extends TestCase
{
    public function testAllServerWorkerContractsPass(): void
    {
        $failures = [];
        foreach ($this->contractChecks() as $name => $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                $failures[] = $name . ": " . $e->getMessage();
            }
        }
        self::assertSame([], $failures, implode("\n", $failures));
    }

    /** @return array<string, callable(): void> */
    private function contractChecks(): array
    {
        return [
            'GatewayFallbackWorkerListenerTransition::testFallbackDrainUsesTheReversibleBranchWithoutClosingTheListener' => function () {
            $this->assert_GatewayFallbackWorkerListenerTransition_testFallbackDrainUsesTheReversibleBranchWithoutClosingTheListener();
        },
            'GatewayFallbackWorkerListenerTransition::testFallbackUndrainRequiresTheAcknowledgedExactPredecessor' => function () {
            $this->assert_GatewayFallbackWorkerListenerTransition_testFallbackUndrainRequiresTheAcknowledgedExactPredecessor();
        },
            'GatewayFallbackWorkerListenerTransition::testDrainingListenerConsumesABoundedAcceptBatchWithoutAdmission' => function () {
            $this->assert_GatewayFallbackWorkerListenerTransition_testDrainingListenerConsumesABoundedAcceptBatchWithoutAdmission();
        },
            'GatewayFallbackWorkerListenerTransition::testFallbackGracefulExitReportsItsExactRole' => function () {
            $this->assert_GatewayFallbackWorkerListenerTransition_testFallbackGracefulExitReportsItsExactRole();
        },
        ];
    }

private function assert_GatewayFallbackWorkerListenerTransition_testFallbackDrainUsesTheReversibleBranchWithoutClosingTheListener(): void
{
    $source = $this->source_GatewayFallbackWorkerListenerTransition();
    self::assertStringContainsString('--gateway-master-launch-id=', $source);
    self::assertStringContainsString('$gatewayFallbackListenerState', $source);
    self::assertStringContainsString('validateGatewayFallbackListenerTransition(', $source);
    self::assertStringContainsString('wlsGatewayFallbackTransitionIdentityMatches(', $source);
    self::assertStringContainsString('wlsApplyGatewayFallbackListenerTransition(', $source);
    $handler = $this->region_GatewayFallbackWorkerListenerTransition($source, 'case \Weline\Server\IPC\ControlMessage::TYPE_DRAIN:', 'case \Weline\Server\IPC\ControlMessage::TYPE_SET_MAINTENANCE_MODE:');
    // 边界必须是 fallback 分支自身的 break：分支与终态 DRAIN 路径之间插入了
    // 内存压力在途归零段（2026-10-29 架构评审引入），该段合法引用 $ipcDraining/
    // $maxDrainTime——以「// 排水模式」注释为终界会把邻段卷进提取，
    // 使「fallback 分支不得触碰终态机器」的断言虚假失败（腐烂提取，非生产回退）。
    $fallbackBranch = $this->region_GatewayFallbackWorkerListenerTransition($handler, 'if ($isGatewayFallbackWorker', 'break;');
    self::assertStringContainsString('GATEWAY_FALLBACK_LISTENER_PROTOCOL', $fallbackBranch);
    self::assertStringContainsString('\hash_equals(', $fallbackBranch);
    self::assertStringContainsString('validateGatewayFallbackListenerTransition(', $fallbackBranch);
    self::assertStringContainsString('wlsApplyGatewayFallbackListenerTransition(', $fallbackBranch);
    self::assertStringContainsString('wlsSendGatewayFallbackListenerAck(', $fallbackBranch);
    self::assertStringNotContainsString('$ipcDraining', $fallbackBranch);
    self::assertStringNotContainsString('$drainStartTime', $fallbackBranch);
    self::assertStringNotContainsString('$maxDrainTime', $fallbackBranch);
    self::assertStringNotContainsString('$shouldExit = true;', $fallbackBranch);
    self::assertStringNotContainsString('@\fclose($socket);', $fallbackBranch);
    self::assertStringNotContainsString('beginDrain(', $fallbackBranch);
    self::assertStringNotContainsString('initiateGoaway(', $fallbackBranch);
    self::assertStringNotContainsString('drainingComplete(', $fallbackBranch);
    $stateMachine = $this->region_GatewayFallbackWorkerListenerTransition($source, 'function wlsApplyGatewayFallbackListenerTransition(', 'function wlsSendGatewayFallbackListenerAck(');
    self::assertStringContainsString('GATEWAY_FALLBACK_LISTENER_ACTION_DRAIN', $stateMachine);
    self::assertStringContainsString('$listenerDraining = true;', $stateMachine);
    self::assertStringContainsString('$listenerDraining = false;', $stateMachine);
    self::assertStringNotContainsString('$ipcDraining', $stateMachine);
    // Generic DRAIN remains terminal for every non-fallback worker.
    self::assertStringContainsString('$shouldExit = true;', $handler);
    self::assertStringContainsString('$ipcDraining = true;', $handler);
    self::assertStringContainsString('@\fclose($socket);', $handler);
    self::assertLessThan(\strpos($handler, '$shouldExit = true;'), \strpos($handler, 'break;', \strpos($handler, 'if ($isGatewayFallbackWorker')), 'The reversible branch must return before the generic terminal DRAIN path.');
}

private function assert_GatewayFallbackWorkerListenerTransition_testFallbackUndrainRequiresTheAcknowledgedExactPredecessor(): void
{
    $source = $this->source_GatewayFallbackWorkerListenerTransition();
    $handler = $this->region_GatewayFallbackWorkerListenerTransition($source, 'case \Weline\Server\IPC\ControlMessage::TYPE_UNDRAIN:', 'case \Weline\Server\IPC\ControlMessage::TYPE_SET_MAINTENANCE_MODE:');
    self::assertStringContainsString('$gatewayFallbackDrainAcknowledged', $handler);
    self::assertStringContainsString('wlsGatewayFallbackTlsContextIsUsable(', $handler);
    self::assertStringContainsString('$gatewayFallbackListenerDraining = false;', $handler);
    self::assertStringContainsString('wlsSendGatewayFallbackListenerAck(', $handler);
    self::assertStringContainsString("!\$ackDelivery['enqueued']", $handler);
    self::assertStringContainsString("\$ackDelivery['flushed']", $handler);
    self::assertStringContainsString('$ipcReceivedShutdown', $handler);
    self::assertStringContainsString('$shouldExit', $handler);
    self::assertStringNotContainsString('$ipcDraining', $handler);
    self::assertStringNotContainsString('$drainStartTime', $handler);
    self::assertStringNotContainsString('$maxDrainTime', $handler);
    $rollback = $this->region_GatewayFallbackWorkerListenerTransition($handler, "if (\$result['success']\n                            && !\$ackDelivery['enqueued']", "if (\$result['success'] && \$ackDelivery['enqueued'])");
    self::assertStringContainsString("!\$ackDelivery['enqueued']", $rollback);
    self::assertStringNotContainsString("!\$ackDelivery['flushed']", $rollback);
    $stateMachine = $this->region_GatewayFallbackWorkerListenerTransition($source, 'function wlsApplyGatewayFallbackListenerTransition(', 'function wlsSendGatewayFallbackListenerAck(');
    self::assertStringContainsString('predecessor_action_digest', $stateMachine);
    self::assertStringContainsString('wlsGatewayFallbackTransitionIdentityMatches(', $stateMachine);
    self::assertStringContainsString('$drainAcknowledged', $stateMachine);
    self::assertStringContainsString('$undrainAllowed', $stateMachine);
    self::assertStringContainsString('undrain_tls_context_unavailable', $stateMachine);
    self::assertStringContainsString('drain_transition_conflict', $stateMachine);
    self::assertStringContainsString('drain_transition_replay', $stateMachine);
    self::assertStringContainsString('undrain_transition_replay', $stateMachine);
    self::assertStringContainsString('isset($retiredTransitions[$transitionId])', $stateMachine);
    self::assertStringContainsString('transition_history_exhausted', $stateMachine);
    self::assertStringNotContainsString('\array_shift($retiredTransitions)', $stateMachine);
    $tlsFence = $this->region_GatewayFallbackWorkerListenerTransition($source, 'function wlsGatewayFallbackTlsContextIsUsable(', 'function wlsApplyGatewayFallbackListenerTransition(');
    self::assertStringContainsString('ProjectCertificateGenerationStore', $tlsFence);
    self::assertStringContainsString('->active($domain, $deadline, $trustProfile)', $tlsFence);
    self::assertStringContainsString("['certificate_generation']", $tlsFence);
    self::assertStringContainsString("['certificate_source_digest']", $tlsFence);
    self::assertStringContainsString("['leaf_fingerprint_sha256']", $tlsFence);
    self::assertStringContainsString("['cert_path']", $tlsFence);
    self::assertStringContainsString("['key_path']", $tlsFence);
    $ackHelper = $this->region_GatewayFallbackWorkerListenerTransition($source, 'function wlsSendGatewayFallbackListenerAck(', 'function wlsServingManifestContextIdentitySet(');
    self::assertStringContainsString("'enqueued' => \$enqueued", $ackHelper);
    self::assertStringContainsString("'flushed' => \$enqueued &&", $ackHelper);
}

private function assert_GatewayFallbackWorkerListenerTransition_testDrainingListenerConsumesABoundedAcceptBatchWithoutAdmission(): void
{
    $source = $this->source_GatewayFallbackWorkerListenerTransition();
    $acceptor = $this->region_GatewayFallbackWorkerListenerTransition($source, 'function wlsSslAcceptNewConnections(', 'function wlsSslTuneAcceptedStream(');
    self::assertStringContainsString('$rejectWithoutAdmission', $acceptor);
    self::assertStringContainsString('$accepted < $maxAcceptPerLoop', $acceptor);
    self::assertStringContainsString('safeCloseStream($conn);', $acceptor);
    self::assertStringContainsString('continue;', $acceptor);
    $call = $this->region_GatewayFallbackWorkerListenerTransition($source, '$admittedConnections = wlsSslAcceptNewConnections(', 'if ($darwinSharedAcceptCooldownEnabled && $admittedConnections > 0)');
    self::assertStringContainsString('$gatewayFallbackListenerDraining', $call);
    self::assertStringContainsString('rejectWithoutAdmission:', $call);
}

private function assert_GatewayFallbackWorkerListenerTransition_testFallbackGracefulExitReportsItsExactRole(): void
{
    $source = $this->source_GatewayFallbackWorkerListenerTransition();
    self::assertMatchesRegularExpression('/\$gracefulExit\s*=\s*function\s*\([^)]*\)\s*use\s*\([^)]*' . '\$isGatewayFallbackWorker[^)]*\)/s', $source, 'The graceful-exit closure must capture the fallback role selector it reads.');
}

private function source_GatewayFallbackWorkerListenerTransition(): string
{
    $source = \file_get_contents('/Users/weline/Project/Official/框架' . '/app/code/Weline/Server/bin/worker_ssl.php');
    self::assertIsString($source);
    return $source;
}

private function region_GatewayFallbackWorkerListenerTransition(string $source, string $startMarker, string $endMarker): string
{
    $start = \strpos($source, $startMarker);
    self::assertNotFalse($start, 'Missing source marker: ' . $startMarker);
    $end = \strpos($source, $endMarker, (int) $start + \strlen($startMarker));
    self::assertNotFalse($end, 'Missing source marker: ' . $endMarker);
    return \substr($source, (int) $start, (int) $end - (int) $start);
}
}
