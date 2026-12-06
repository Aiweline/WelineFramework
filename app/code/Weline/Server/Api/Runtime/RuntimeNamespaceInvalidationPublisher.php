<?php

declare(strict_types=1);

namespace Weline\Server\Api\Runtime;

use Weline\Framework\App\Env;
use Weline\Framework\Runtime\RuntimeNamespaceInvalidationPublisherInterface;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Server\Service\Control\BroadcastControlDispatchService;
use Weline\Server\Service\Control\IpcControlGateway;

final class RuntimeNamespaceInvalidationPublisher implements RuntimeNamespaceInvalidationPublisherInterface
{
    /**
     * D-FW-18：同一 owner 事务的 committed vector 会被多个独立注册方各发一次
     * （如 ChangedPipeline 的 BUMP_NAMESPACES sync effect 与 I18n ResourceChanged
     * observer 各自注册的 committed_callback），两次调用收到的 (clock, vector)
     * 完全相同——重复广播是纯冗余。
     *
     * 去重语义：authority_clock 按 owner 事务单调递增，不同提交永不产生相同的
     * (clock, vector) 对，因此「同向量重发」只可能是同一提交的重复通知，
     * 直接返回上一次结果在语义上无损。只记住上一次成功派发：未成功时
     * （部分实例未接收）重发仍可能补齐，不得拦截。
     *
     * @var array{fingerprint:string,result:array,monotonic:float}|null
     */
    private static ?array $lastSuccessfulPublish = null;

    /** 进程内去重窗：远超单事务 afterCommit 的连续执行跨度，仅防御极端调度。 */
    private const DEDUP_TTL_SECONDS = 30.0;

    public function __construct(
        private readonly BroadcastControlDispatchService $dispatch,
        private readonly IpcControlGateway $gateway,
    ) {
    }

    public function publish(
        int $authorityClock,
        array $changes,
        ?string $instanceName = null,
        string $requestId = ''
    ): array {
        $deduplicated = $this->deduplicatedResult($authorityClock, $changes, $instanceName);
        if ($deduplicated !== null) {
            return $deduplicated;
        }

        if (!$this->publisherEnabled()) {
            $this->dispatch->observeAuthorityClock($authorityClock, $instanceName);

            return [
                'success' => true,
                'completed' => false,
                'attempted' => [],
                'operations_by_instance' => [],
                'failed_by_instance' => [],
                'skipped_by_instance' => ['*' => 'publisher_disabled'],
                'message' => (string)__('缓存命名空间失效发布器已禁用。'),
            ];
        }

        try {
            $result = $this->dispatch->cacheNamespaceInvalidateV1(
                $authorityClock,
                $changes,
                $instanceName,
                $requestId,
            );
        } catch (\Throwable) {
            $result = [
                'success' => false,
                'completed' => false,
                'attempted' => [],
                'operations_by_instance' => [],
                'failed_by_instance' => ['*' => 'runtime_accept_failed'],
                'skipped_by_instance' => [],
                'message' => (string)__('缓存命名空间失效发布失败。'),
            ];
        }
        if (($result['success'] ?? false) !== true && \function_exists('w_log_error')) {
            \w_log_error(
                'cache_namespace_publish_failed',
                [
                    'instance' => $instanceName ?? '',
                    'error_code' => 'runtime_accept_failed',
                ],
                'wls',
            );
        }

        if (($result['success'] ?? false) === true) {
            self::$lastSuccessfulPublish = [
                'fingerprint' => self::publishFingerprint($authorityClock, $changes, $instanceName),
                'result' => $result,
                'monotonic' => self::monotonicSeconds(),
            ];
        }

        return $result;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function deduplicatedResult(int $authorityClock, array $changes, ?string $instanceName): ?array
    {
        $last = self::$lastSuccessfulPublish;
        if ($last === null) {
            return null;
        }
        if (self::monotonicSeconds() - $last['monotonic'] > self::DEDUP_TTL_SECONDS) {
            self::$lastSuccessfulPublish = null;
            return null;
        }
        if (!\hash_equals(
            $last['fingerprint'],
            self::publishFingerprint($authorityClock, $changes, $instanceName),
        )) {
            return null;
        }

        $result = $last['result'];
        $result['deduplicated'] = true;

        return $result;
    }

    /**
     * changes 的 vector 语义对键序无关：canonicalize 后指纹，避免同一向量
     * 因数组构造顺序差异错过去重。
     */
    private static function publishFingerprint(int $authorityClock, array $changes, ?string $instanceName): string
    {
        $normalized = [];
        foreach ($changes as $namespace => $generation) {
            $normalized[(string)$namespace] = (int)$generation;
        }
        \ksort($normalized, SORT_STRING);

        return \hash('sha256', \json_encode([
            'clock' => $authorityClock,
            'instance' => (string)$instanceName,
            'vector' => $normalized,
        ]) ?: '');
    }

    public function publishAndWait(
        int $authorityClock,
        array $changes,
        ?string $instanceName = null,
        string $requestId = '',
        float $timeout = 5.0
    ): array {
        $timeout = \max(0.2, \min(30.0, $timeout));
        $result = $this->publish($authorityClock, $changes, $instanceName, $requestId);
        if (($result['success'] ?? false) !== true) {
            return $result + ['completed' => false, 'completion_by_instance' => []];
        }
        $pending = [];
        foreach ((array)($result['operations_by_instance'] ?? []) as $instance => $operationId) {
            if (\is_string($instance) && \is_string($operationId) && $operationId !== '') {
                $pending[$instance] = $operationId;
            }
        }
        if ($pending === []) {
            $result['completed'] = true;
            $result['completion_by_instance'] = [];
            return $result;
        }

        $completion = [];
        $deadline = self::monotonicSeconds() + $timeout;
        while ($pending !== [] && self::monotonicSeconds() < $deadline) {
            foreach ($pending as $instance => $operationId) {
                $remaining = $deadline - self::monotonicSeconds();
                if ($remaining <= 0.0) {
                    break 2;
                }
                $status = $this->gateway->cacheNamespaceInvalidationStatusV1(
                    $instance,
                    $operationId,
                    \min(0.1, $remaining),
                );
                if (($status['success'] ?? false) !== true) {
                    continue;
                }
                $operation = \is_array($status['data']['operation'] ?? null)
                    ? $status['data']['operation']
                    : [];
                $state = (string)($operation['state'] ?? '');
                if (!\in_array($state, ['completed', 'failed'], true)) {
                    continue;
                }
                $completion[$instance] = $operation;
                unset($pending[$instance]);
            }
            if ($pending !== []) {
                SchedulerSystem::usleep(20_000);
            }
        }

        foreach ($pending as $instance => $operationId) {
            $completion[$instance] = [
                'id' => $operationId,
                'state' => 'timed_out',
                'success' => false,
                'error_code' => 'ack_timeout',
            ];
        }
        $failed = \array_filter(
            $completion,
            static fn(array $entry): bool => ($entry['success'] ?? false) !== true,
        );
        $completed = $pending === [] && $failed === [];
        $result['success'] = $completed;
        $result['completed'] = $completed;
        $result['completion_by_instance'] = $completion;
        if (!$completed) {
            $result['message'] = (string)__('缓存命名空间失效未在所有目标 Worker 上完成。');
        }

        return $result;
    }

    private function publisherEnabled(): bool
    {
        $moduleEnv = Env::module_env('Weline_Framework');
        $default = \is_array($moduleEnv)
            ? ($moduleEnv['cache']['namespace']['publisher_enabled'] ?? false)
            : false;
        $value = Env::get('cache.namespace.publisher_enabled', $default);
        if (\is_bool($value)) {
            return $value;
        }
        if (\is_int($value)) {
            return $value !== 0;
        }

        return \in_array(\strtolower(\trim((string)$value)), ['1', 'true', 'yes', 'on', 'enabled'], true);
    }

    private static function monotonicSeconds(): float
    {
        return \hrtime(true) / 1_000_000_000;
    }
}
