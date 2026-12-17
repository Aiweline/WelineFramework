<?php
declare(strict_types=1);

namespace Weline\Framework\Runtime;

use Weline\Framework\App\Env;
use Weline\Framework\Context;

final class PostResponseTaskQueue
{
    /**
     * @var array<string, array{
     *   task: callable,
     *   context: ?WlsFiberContext,
     *   scope: ?array,
     *   mode: PostResponseCaptureMode,
     *   not_before: float,
     *   shared_request_id: ?string
     * }>
     */
    private static array $tasks = [];
    private static bool $draining = false;

    /** @var array<string, array{context: WlsFiberContext, refs: int}> */
    private static array $sharedFullByRequestId = [];

    private const DEFAULT_MAX_PENDING = 1024;

    /** 队列满时丢弃的任务数（只增不减，供诊断）。 */
    private static int $droppedTasks = 0;

    private static ?int $maxPendingTasks = null;

    public static function enqueue(
        string $key,
        callable $task,
        float $notBefore = 0.0,
        PostResponseCaptureMode $mode = PostResponseCaptureMode::Full,
    ): void {
        if ($key === '' || isset(self::$tasks[$key])) {
            return;
        }

        if (\count(self::$tasks) >= self::maxPendingTasks()) {
            self::$droppedTasks++;
            if (self::$droppedTasks === 1 || self::$droppedTasks % 100 === 0) {
                Env::log_warning(
                    'runtime/post_response_task',
                    'Dropped post-response task: queue full, pending=' . \count(self::$tasks)
                    . ' max=' . self::maxPendingTasks() . ' dropped_total=' . self::$droppedTasks
                );
            }

            return;
        }

        $context = null;
        $scope = null;
        $sharedRequestId = null;
        $sharedHit = false;
        $memoryBeforeCapture = \memory_get_usage(true);

        if (Runtime::isPersistent()) {
            try {
                if ($mode === PostResponseCaptureMode::None) {
                    // Closure must carry all dependencies.
                } elseif ($mode === PostResponseCaptureMode::Scope) {
                    $scope = self::captureScopeSnapshot();
                } else {
                    $requestId = RequestContext::getId();
                    if (\is_string($requestId) && $requestId !== '') {
                        $sharedRequestId = $requestId;
                        if (isset(self::$sharedFullByRequestId[$requestId])) {
                            $context = self::$sharedFullByRequestId[$requestId]['context'];
                            self::$sharedFullByRequestId[$requestId]['refs']++;
                            $sharedHit = true;
                        } else {
                            $captured = WlsFiberContext::captureForPostResponse();
                            self::$sharedFullByRequestId[$requestId] = [
                                'context' => $captured,
                                'refs' => 1,
                            ];
                            $context = $captured;
                        }
                    } else {
                        $context = WlsFiberContext::captureForPostResponse();
                    }
                }
            } catch (\Throwable) {
                $context = null;
                $scope = null;
                $sharedRequestId = null;
                $sharedHit = false;
            }
        }

        self::$tasks[$key] = [
            'task' => $task,
            'context' => $context,
            'scope' => $scope,
            'mode' => $mode,
            'not_before' => max(0.0, $notBefore),
            'shared_request_id' => $sharedRequestId,
        ];
        if ((string)\getenv('WELINE_DIAG_MEMORY') === '1') {
            \error_log('[MemoryProbe] ' . \json_encode([
                'component' => 'PostResponseTaskQueue',
                'phase' => 'enqueue',
                'key' => \substr($key, 0, 120),
                'pending' => \count(self::$tasks),
                'mode' => $mode->value,
                'shared_hit' => $sharedHit,
                'context_captured' => $context instanceof WlsFiberContext,
                'scope_captured' => \is_array($scope),
                'capture_delta' => \memory_get_usage(true) - $memoryBeforeCapture,
                'usage' => \memory_get_usage(true),
                'peak' => \memory_get_peak_usage(true),
            ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * @param float $budgetMs 单任务恒完整执行（预算在任务完成后才校验）；
     *                        成本语义为「预算 + 最慢单任务一次超支」。
     * @param int|null $maxTasks 计数与预算均只量度「实际执行的任务」。
     * @param string|null $keyPrefix D-FW-26 键前缀过滤：非空时只执行键以该前缀
     *                               开头的任务，其余任务保持挂起（不 unset、
     *                               不计数、不影响预算）。非匹配键的遍历成本
     *                               是纯内存比较，不进入成本语义。
     */
    public static function drain(float $budgetMs = 8.0, ?int $maxTasks = null, ?string $keyPrefix = null): int
    {
        if (self::$tasks === [] || self::$draining) {
            return 0;
        }

        self::$draining = true;
        try {
            $previousContext = Context::getCurrent();
            self::memoryProbe('drain_start', null, null);
            $startedAt = \microtime(true);
            $slowTaskMs = (float)(Env::get('wls.post_response_task_slow_ms', \max(25.0, $budgetMs)) ?: \max(25.0, $budgetMs));
            $taskLimit = $maxTasks === null ? PHP_INT_MAX : \max(1, $maxTasks);
            $processed = 0;
            foreach (\array_keys(self::$tasks) as $key) {
                if ($keyPrefix !== null && $keyPrefix !== '' && !\str_starts_with($key, $keyPrefix)) {
                    continue;
                }
                $task = self::$tasks[$key] ?? null;
                if (\is_array($task) && (float)($task['not_before'] ?? 0.0) > \microtime(true)) {
                    continue;
                }
                unset(self::$tasks[$key]);
                if (!\is_array($task) || !\is_callable($task['task'] ?? null)) {
                    self::releaseSharedFull($task['shared_request_id'] ?? null);
                    continue;
                }

                try {
                    self::memoryProbe('task_start', $key, \count(self::$tasks));
                    $mode = $task['mode'] ?? PostResponseCaptureMode::Full;
                    if (!$mode instanceof PostResponseCaptureMode) {
                        $mode = PostResponseCaptureMode::Full;
                    }
                    $context = $task['context'] ?? null;
                    if ($mode === PostResponseCaptureMode::Full && $context instanceof WlsFiberContext) {
                        $context->restore(false);
                    } elseif ($mode === PostResponseCaptureMode::Scope && \is_array($task['scope'] ?? null)) {
                        // Scope restore mutates Context::getCurrent() in place. On the
                        // worker main loop that is the shared main Context, so without
                        // isolation the previous task's frozen ScopeIdentity survives
                        // and the next task's installScopeIdentity() is rejected —
                        // the task then runs under the wrong site/store/channel.
                        // Enter a per-task Context so cleanupRestoredContext() resets
                        // and discards it like a Full-mode restore.
                        Context::enter(new Context());
                        self::restoreScopeSnapshot($task['scope']);
                    }
                    $taskStartedAt = \microtime(true);
                    ($task['task'])();
                    $taskElapsedMs = (\microtime(true) - $taskStartedAt) * 1000;
                    self::memoryProbe('task_after_callable', $key, \count(self::$tasks));
                    if ($slowTaskMs > 0 && $taskElapsedMs >= $slowTaskMs) {
                        Env::log_warning(
                            'runtime/post_response_task',
                            'Slow post-response task: key=' . self::formatTaskKey($key)
                            . ' elapsed_ms=' . \round($taskElapsedMs, 2)
                        );
                    }
                } catch (\Throwable $throwable) {
                    Env::log_error('runtime/post_response_task', $throwable->getMessage());
                } finally {
                    $processed++;
                    self::releaseSharedFull($task['shared_request_id'] ?? null);
                    try {
                        self::cleanupRestoredContext($previousContext);
                    } catch (\Throwable $cleanupError) {
                        Env::log_error(
                            'runtime/post_response_task',
                            'post-response cleanup failed: ' . $cleanupError->getMessage()
                        );
                    }
                    self::memoryProbe('task_after_cleanup', $key, \count(self::$tasks));
                }

                if ($processed >= $taskLimit) {
                    break;
                }

                if ($budgetMs > 0 && ((\microtime(true) - $startedAt) * 1000) >= $budgetMs) {
                    break;
                }
            }

            // Full 模式任务恢复的 $_SERVER 快照（含 HTTP_COOKIE/Authorization 等请求头）
            // 不得滞留到下一个请求重建之前；仅在 drain 跑在无宿主 Context 的主循环上时摘除，
            // 嵌在某个 Context 内被调用时归属方负责自己的收尾。
            if ($previousContext === null) {
                Context::detachRequestGlobals();
            }

            self::memoryProbe('drain_end', null, \count(self::$tasks));
            return $processed;
        } finally {
            self::$draining = false;
        }
    }

    private static function maxPendingTasks(): int
    {
        if (self::$maxPendingTasks !== null) {
            return self::$maxPendingTasks;
        }
        $configured = Env::get('wls.post_response_task_max_pending', self::DEFAULT_MAX_PENDING);
        $max = \is_numeric($configured) ? (int)$configured : self::DEFAULT_MAX_PENDING;

        return self::$maxPendingTasks = \max(64, \min(8192, $max));
    }

    public static function getDroppedTaskCount(): int
    {
        return self::$droppedTasks;
    }

    private static function memoryProbe(string $phase, ?string $key, ?int $pending): void
    {
        if ((string)\getenv('WELINE_DIAG_MEMORY') !== '1') {
            return;
        }

        \error_log('[MemoryProbe] ' . \json_encode([
            'component' => 'PostResponseTaskQueue',
            'phase' => $phase,
            'key' => $key === null ? null : \substr($key, 0, 120),
            'pending' => $pending,
            'usage' => \memory_get_usage(true),
            'peak' => \memory_get_peak_usage(true),
        ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }

    public static function pendingCount(): int
    {
        return \count(self::$tasks);
    }

    /**
     * D-FW-21：该键的任务是否仍挂起。enqueue 对队列满/同键重复是静默丢弃
     * （不抛异常、无返回值），调用方无法分辨「已入队」与「被丢弃」——
     * 需要区分两者的写侧（如 FPC publish-in-flight 标记的生命周期）用
     * 此方法做入队确认：未入队则不得维持任何以任务必将执行为前提的状态。
     */
    public static function hasPending(string $key): bool
    {
        return $key !== '' && isset(self::$tasks[$key]);
    }

    /**
     * 只读汇总到期状态，不暴露任务键、回调或请求上下文。
     *
     * next_due_ms：空队列为 null；已有到期任务为 0；否则为最近到期的剩余毫秒。
     *
     * @return array{
     *   pending:int,
     *   ready:int,
     *   delayed:int,
     *   next_due_ms:?float,
     *   draining:bool,
     *   capture_full:int,
     *   capture_scope:int,
     *   capture_none:int
     * }
     */
    public static function getRuntimeDiagnostics(): array
    {
        $now = \microtime(true);
        $ready = 0;
        $delayed = 0;
        $nextDue = null;
        $captureFull = 0;
        $captureScope = 0;
        $captureNone = 0;
        foreach (self::$tasks as $task) {
            $notBefore = (float)($task['not_before'] ?? 0.0);
            if ($notBefore > $now) {
                $delayed++;
            } else {
                $ready++;
            }
            $nextDue = $nextDue === null ? $notBefore : \min($nextDue, $notBefore);
            $mode = $task['mode'] ?? PostResponseCaptureMode::Full;
            if ($mode === PostResponseCaptureMode::None) {
                $captureNone++;
            } elseif ($mode === PostResponseCaptureMode::Scope) {
                $captureScope++;
            } else {
                $captureFull++;
            }
        }

        return [
            'pending' => \count(self::$tasks),
            'ready' => $ready,
            'delayed' => $delayed,
            'next_due_ms' => $nextDue === null ? null : \round(\max(0.0, ($nextDue - $now) * 1000), 3),
            'draining' => self::$draining,
            'capture_full' => $captureFull,
            'capture_scope' => $captureScope,
            'capture_none' => $captureNone,
            'dropped' => self::$droppedTasks,
            'max_pending' => self::maxPendingTasks(),
        ];
    }

    /**
     * Report whether the queue is currently executing post-response work.
     *
     * Cache writers use this to execute a refresh write immediately while a
     * deferred task is draining, instead of enqueueing the same write again.
     */
    public static function isDraining(): bool
    {
        return self::$draining;
    }

    /** @internal test/diagnostics */
    public static function sharedFullSnapshotCount(): int
    {
        return \count(self::$sharedFullByRequestId);
    }

    /** @internal test helper — inspect pending task bag without exposing production API surface. */
    public static function debugPeekTask(string $key): ?array
    {
        return self::$tasks[$key] ?? null;
    }

    private static function formatTaskKey(string $key): string
    {
        if (\strlen($key) <= 160) {
            return $key;
        }

        return \substr($key, 0, 157) . '...';
    }

    /**
     * @return array{
     *   envelope: array<string, mixed>,
     *   language: string,
     *   currency: string,
     *   area: string,
     *   host: string,
     *   scheme: string,
     *   website_url: string
     * }
     */
    private static function captureScopeSnapshot(): array
    {
        $envelope = ScopeEnvelope::capture()->toArray();
        $language = RequestContext::getWelineUserLang();
        $currency = RequestContext::getWelineUserCurrency();
        $area = RequestContext::getWelineArea();
        $websiteUrl = RequestContext::getWelineWebsiteUrl();
        $host = '';
        $scheme = '';
        try {
            $context = Context::getCurrent();
            if ($context !== null) {
                $host = \trim((string)$context->get('input.host', ''));
                $scheme = \trim((string)$context->get('input.scheme', ''));
            }
        } catch (\Throwable) {
        }
        if ($host === '') {
            $host = \trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
        }
        if ($scheme === '') {
            $scheme = \trim((string)($_SERVER['REQUEST_SCHEME'] ?? 'http'));
        }
        if ($scheme === '') {
            $scheme = 'http';
        }

        return [
            'envelope' => $envelope,
            'language' => $language,
            'currency' => $currency !== '' ? $currency : 'CNY',
            'area' => $area !== '' ? $area : RequestContext::AREA_FRONTEND,
            'host' => $host,
            'scheme' => $scheme,
            'website_url' => $websiteUrl,
            'theme_contexts' => self::captureThemeApplicationContexts(),
        ];
    }

    /**
     * 后响应任务（FPC 发布等）需要在任务作用域内重算主题代次——
     * ThemeApplicationContext 不属于 ScopeEnvelope，必须显式随快照携带。
     *
     * @return array<string, array<string,mixed>> `{area}.{purpose}` → ctx->toArray()
     */
    private static function captureThemeApplicationContexts(): array
    {
        $contexts = [];
        foreach (['frontend', 'backend'] as $area) {
            foreach (['runtime', 'editor', 'preview', 'asset'] as $purpose) {
                try {
                    $ctx = ThemeApplicationContext::current($area, $purpose);
                } catch (\Throwable) {
                    $ctx = null;
                }
                if ($ctx instanceof ThemeApplicationContext) {
                    $contexts[$area . '.' . $purpose] = $ctx->toArray();
                }
            }
        }

        return $contexts;
    }

    /**
     * @param array{
     *   envelope?: array<string, mixed>,
     *   language?: string,
     *   currency?: string,
     *   area?: string,
     *   host?: string,
     *   scheme?: string,
     *   website_url?: string
     * } $snapshot
     */
    private static function restoreScopeSnapshot(array $snapshot): void
    {
        $envelopeData = $snapshot['envelope'] ?? null;
        if (!\is_array($envelopeData)) {
            return;
        }

        try {
            $envelope = ScopeEnvelope::fromArray($envelopeData);
            RequestContext::installScopeIdentity($envelope->scope);
            // 清掉残留的冻结上下文：其 lang/currency 可能与还原身份不一致（如残留 CNY），
            // 不清会让发布任务复用旧 variant → 发布键与读侧键不一致（T5.0b 实测）。
            RequestContext::remove('framework.cache.storefront_key_context.v2');
        } catch (\Throwable $restoreError) {
            // Scope restore is best-effort for post-response writers.
            \error_log('[PostResponseTaskQueue] scope restore failed: ' . $restoreError->getMessage());
        }

        $language = (string)($snapshot['language'] ?? '');
        if ($language !== '') {
            try {
                RequestContext::setWelineUserLang($language);
            } catch (\Throwable) {
            }
        }
        $currency = (string)($snapshot['currency'] ?? '');
        if ($currency !== '') {
            try {
                RequestContext::setWelineUserCurrency($currency);
            } catch (\Throwable $currencyError) {
                $_SERVER['WELINE_USER_CURRENCY'] = $currency;
                \error_log('[PostResponseTaskQueue] currency set failed: ' . $currencyError->getMessage());
            }
        }

        $area = \trim((string)($snapshot['area'] ?? ''));
        if ($area !== '') {
            try {
                RequestContext::setWelineArea($area);
            } catch (\Throwable) {
            }
        }
        $websiteUrl = \trim((string)($snapshot['website_url'] ?? ''));
        if ($websiteUrl !== '') {
            try {
                RequestContext::setWelineWebsiteUrl($websiteUrl);
            } catch (\Throwable) {
            }
        }

        self::restoreScopeOriginPins(
            \trim((string)($snapshot['host'] ?? '')),
            \trim((string)($snapshot['scheme'] ?? '')),
        );

        self::restoreThemeApplicationContexts($snapshot['theme_contexts'] ?? null);
    }

    /** 还原主题应用上下文；install() 顺带完成 GenerationRegistry 预热。逐槽 best-effort。 */
    private static function restoreThemeApplicationContexts(mixed $contexts): void
    {
        if (!\is_array($contexts)) {
            return;
        }
        foreach ($contexts as $data) {
            if (!\is_array($data)) {
                continue;
            }
            try {
                ThemeApplicationContext::fromArray($data)->install();
            } catch (\Throwable) {
                // 槽位冲突或数据不完整不阻断发布任务
            }
        }
    }

    private static function restoreScopeOriginPins(string $host, string $scheme): void
    {
        if ($host === '' && $scheme === '') {
            return;
        }

        try {
            $context = Context::getCurrent();
            if ($context === null) {
                if ($host !== '') {
                    $_SERVER['HTTP_HOST'] = $host;
                }
                if ($scheme !== '') {
                    $_SERVER['REQUEST_SCHEME'] = $scheme;
                }
                return;
            }

            $server = $context->get('input.server');
            $server = \is_array($server) ? $server : [];
            if ($host !== '') {
                $context->set('input.host', $host);
                $server['HTTP_HOST'] = $host;
                $_SERVER['HTTP_HOST'] = $host;
            }
            if ($scheme !== '') {
                $context->set('input.scheme', $scheme);
                $server['REQUEST_SCHEME'] = $scheme;
                $_SERVER['REQUEST_SCHEME'] = $scheme;
            }
            $context->set('input.server', $server);
        } catch (\Throwable) {
            if ($host !== '') {
                $_SERVER['HTTP_HOST'] = $host;
            }
            if ($scheme !== '') {
                $_SERVER['REQUEST_SCHEME'] = $scheme;
            }
        }
    }

    private static function releaseSharedFull(?string $requestId): void
    {
        if ($requestId === null || $requestId === '' || !isset(self::$sharedFullByRequestId[$requestId])) {
            return;
        }
        self::$sharedFullByRequestId[$requestId]['refs']--;
        if (self::$sharedFullByRequestId[$requestId]['refs'] <= 0) {
            unset(self::$sharedFullByRequestId[$requestId]);
        }
    }

    private static function cleanupRestoredContext(?Context $previousContext): void
    {
        $failures = [];
        $current = Context::getCurrent();
        $enteredOwnContext = $previousContext === null || $current !== $previousContext;
        if ($enteredOwnContext) {
            try {
                StateManager::reset();
            } catch (\Throwable $e) {
                RequestResetException::append($failures, 'state_manager', $e);
            }
        }
        // drain 在 worker 主循环（无 fiber）跑，restore(false) + 任务执行期的 URL 解析
        // 全部落在 live statics 上；此处不清会让上一请求的语/币/站事实滞留到
        // 下一请求重建之前——后置任务 parser 无 fiber 隔离，是主态唯一写入通道。
        try {
            if (\class_exists(\Weline\Framework\Http\Url::class, false)) {
                \Weline\Framework\Http\Url::resetParserRequestCaches();
            }
        } catch (\Throwable $e) {
            RequestResetException::append($failures, 'url_parser_scratch', $e);
        }
        if ($previousContext !== null) {
            if (Context::getCurrent() !== $previousContext) {
                try {
                    Context::enter($previousContext);
                } catch (\Throwable $e) {
                    RequestResetException::append($failures, 'context_restore', $e);
                }
            }
        } elseif (Context::getCurrent() !== null) {
            try {
                Context::leave();
            } catch (\Throwable $e) {
                RequestResetException::append($failures, 'context_leave', $e);
            }
        }
        if ($failures !== []) {
            throw new RequestResetException('post_response_task', $failures);
        }
    }
}
