<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Api\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env;
use Weline\Server\Api\Runtime\RuntimeNamespaceInvalidationPublisher;
use Weline\Server\Service\Control\BroadcastControlDispatchService;
use Weline\Server\Service\Control\IpcControlGateway;

/**
 * D-FW-18（2026-11-29）翻译热写广播成本契约：
 *
 * 根因实证（dev 探针）：单次 publishAction 890ms = 双 publish（pipeline 的
 * BUMP_NAMESPACES sync effect 与 I18n ResourceChanged observer 各自注册的
 * committed_callback 收到完全相同的 (clock, vector)，重复广播纯冗余）
 * × 单次 ~415ms（实例可控性探针走全量 ServerInstanceInfo 构建——
 * Master IPC 不可达时逐 worker 端口 lsof 解剖 macOS ~66ms/口；
 * 以及 Master 控制循环忙时同步等 accept-ack 100ms+/实例——火忘写成本仅 0.1ms）。
 *
 * 契约：
 * 1. 相同 (clock, vector, instance) 的成功发布在进程内去重——重复通知
 *    直接返回上次结果，不再派发。authority_clock 按事务单调递增，
 *    不同提交永不产生相同指纹，语义无损。
 * 2. 未成功的发布不去重（重发可能补齐未接收实例）。
 * 3. 命名空间失效帧走 fire-and-forget：写完即返回，不等待 Master 的
 *    accept-ack——正确性由数据库权威代次兜底（Worker 每请求重读），
 *    operation_id 发布侧预生成随帧下发，publishAndWait 轮询闭环。
 */
final class NamespaceInvalidationFireAndForgetContractTest extends TestCase
{
    /**
     * Env::set 会持久化写入 app/etc/env.php（不只是进程内覆盖）——
     * 测试必须在 setUp 捕获原值并在 tearDown 精确恢复，
     * 硬编码 false/true 任一值都会污染环境（D-FW-18 实证：teardown 写 false
     * 曾让 dev 环境的发布器整体停用）。
     */
    private mixed $priorPublisherEnabled = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->priorPublisherEnabled = Env::get('cache.namespace.publisher_enabled');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(RuntimeNamespaceInvalidationPublisher::class, 'lastSuccessfulPublish'))
            ->setValue(null, null);
        Env::set('cache.namespace.publisher_enabled', $this->priorPublisherEnabled);
        parent::tearDown();
    }

    public function testIdenticalSuccessfulPublishIsDeduplicatedWithinProcess(): void
    {
        Env::set('cache.namespace.publisher_enabled', true);

        $gateway = new class extends IpcControlGateway {
        };
        $manager = new class extends \Weline\Server\Service\ServerInstanceManager {
        };
        $dispatch = new class($gateway, $manager) extends BroadcastControlDispatchService {
            public int $calls = 0;

            public function cacheNamespaceInvalidateV1(
                int $authorityClock,
                array $changes,
                ?string $instanceName = null,
                string $requestId = '',
            ): array {
                $this->calls++;

                return [
                    'success' => true,
                    'completed' => false,
                    'attempted' => ['test'],
                    'succeeded' => ['test'],
                    'operations_by_instance' => ['test' => 'nsi_' . str_repeat('a', 32)],
                    'failed_by_instance' => [],
                    'skipped_by_instance' => [],
                    'results_by_instance' => [],
                    'elapsed_ms' => 1.0,
                    'message' => 'ok',
                ];
            }
        };

        $publisher = new RuntimeNamespaceInvalidationPublisher($dispatch, $gateway);
        $changes = ['global/i18n/content' => 7, 'global/i18n/zz_ZZ' => 3];

        $first = $publisher->publish(100, $changes);
        $second = $publisher->publish(100, $changes);

        self::assertTrue($first['success']);
        self::assertSame(1, $dispatch->calls, 'identical committed vector must fan out only once');
        self::assertTrue($second['deduplicated'] ?? false, 'repeat notification must be marked deduplicated');
        self::assertTrue($second['success']);
    }

    public function testDistinctVectorsAreNotDeduplicated(): void
    {
        Env::set('cache.namespace.publisher_enabled', true);

        $gateway = new class extends IpcControlGateway {
        };
        $manager = new class extends \Weline\Server\Service\ServerInstanceManager {
        };
        $dispatch = new class($gateway, $manager) extends BroadcastControlDispatchService {
            public int $calls = 0;

            public function cacheNamespaceInvalidateV1(
                int $authorityClock,
                array $changes,
                ?string $instanceName = null,
                string $requestId = '',
            ): array {
                $this->calls++;

                return [
                    'success' => true,
                    'completed' => false,
                    'attempted' => [],
                    'succeeded' => [],
                    'operations_by_instance' => [],
                    'failed_by_instance' => [],
                    'skipped_by_instance' => [],
                    'results_by_instance' => [],
                    'elapsed_ms' => 1.0,
                    'message' => 'ok',
                ];
            }
        };

        $publisher = new RuntimeNamespaceInvalidationPublisher($dispatch, $gateway);

        $publisher->publish(100, ['global/i18n/content' => 7]);
        // 同一 clock 但不同 vector（另一事务观察到的子集不同）不得去重。
        $publisher->publish(100, ['global/i18n/content' => 8]);
        // 同一 vector 但更新的 clock（下一事务）不得去重。
        $publisher->publish(101, ['global/i18n/content' => 8]);
        // 键序不同但 vector 语义相同——canonicalize 后指纹一致，必须去重。
        $publisher->publish(101, ['global/i18n/content' => 8]);

        self::assertSame(3, $dispatch->calls);
    }

    public function testFailedPublishIsNeverDeduplicated(): void
    {
        Env::set('cache.namespace.publisher_enabled', true);

        $gateway = new class extends IpcControlGateway {
        };
        $manager = new class extends \Weline\Server\Service\ServerInstanceManager {
        };
        $dispatch = new class($gateway, $manager) extends BroadcastControlDispatchService {
            public int $calls = 0;

            public function cacheNamespaceInvalidateV1(
                int $authorityClock,
                array $changes,
                ?string $instanceName = null,
                string $requestId = '',
            ): array {
                $this->calls++;

                return [
                    'success' => false,
                    'completed' => false,
                    'attempted' => ['test'],
                    'succeeded' => [],
                    'operations_by_instance' => [],
                    'failed_by_instance' => ['test' => 'accept_timeout'],
                    'skipped_by_instance' => [],
                    'results_by_instance' => [],
                    'elapsed_ms' => 100.0,
                    'message' => 'fail',
                ];
            }
        };

        $publisher = new RuntimeNamespaceInvalidationPublisher($dispatch, $gateway);
        $changes = ['global/i18n/content' => 7];

        $publisher->publish(100, $changes);
        $publisher->publish(100, $changes);

        self::assertSame(2, $dispatch->calls, 'unsuccessful publish must never suppress a retry');
    }

    /**
     * fire-and-forget 传输契约：cacheNamespaceInvalidateV1 必须在读完
     * accept-ack 之前返回成功——源码级钉住，因为行为级需要真实 Master。
     */
    public function testNamespaceInvalidationTransportIsFireAndForgetWithPreGeneratedOperationId(): void
    {
        $source = (string)\file_get_contents(
            (new \ReflectionClass(IpcControlGateway::class))->getFileName(),
        );

        // boundedNamespaceCommand 在 readCommandResult 之前的 fire-and-forget 返回路径。
        self::assertMatchesRegularExpression(
            '/if \(\$fireAndForget\) \{[\s\S]{0,900}return ControlCommandResult::normalize[\s\S]{0,900}\$result = \$this->readCommandResult/',
            $source,
            'fire-and-forget return must precede the accept-ack read',
        );
        // cacheNamespaceInvalidateV1 预生成 operation_id 并以 fire-and-forget 调用。
        self::assertStringContainsString(
            '$operationId ??= $this->namespaceInvalidationProtocol()->newOperationId();',
            $source,
        );
        $method = new \ReflectionMethod(IpcControlGateway::class, 'cacheNamespaceInvalidateV1');
        $start = $method->getStartLine();
        $length = $method->getEndLine() - $start + 1;
        $lines = \array_slice(\explode("\n", $source), $start - 1, $length);
        $body = \implode("\n", $lines);
        self::assertMatchesRegularExpression(
            '/boundedNamespaceCommand\([\s\S]*?true,[\s\S]*?\$operationId,/',
            $body,
            'cacheNamespaceInvalidateV1 must pass fireAndForget=true and the pre-generated operation id',
        );
    }

    /**
     * 实例可控性探针轻量契约：isInstanceIpcControllable 不得构建全量
     * ServerInstanceInfo（逐 worker 端口 lsof 解剖是 D-FW-18 的成本根因之一）。
     */
    public function testInstanceIpcControllabilityProbeAvoidsFullInstanceInfoBuild(): void
    {
        $method = new \ReflectionMethod(
            \Weline\Server\Service\ServerInstanceManager::class,
            'isInstanceIpcControllable',
        );
        $source = (string)\file_get_contents($method->getFileName());
        $lines = \explode("\n", $source);
        $body = \implode("\n", \array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));

        self::assertStringNotContainsString(
            'getPersistedInstanceInfo',
            $body,
            'controllability probe must not build full ServerInstanceInfo (lsof-grade worker port anatomy)',
        );
        self::assertStringContainsString('overlayLiveMasterLease', $body);
        self::assertStringContainsString('isPortInUse', $body);
    }
}
