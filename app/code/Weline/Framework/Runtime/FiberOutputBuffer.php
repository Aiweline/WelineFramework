<?php

declare(strict_types=1);

namespace Weline\Framework\Runtime;

/**
 * Fiber-local output capture for persistent WLS workers.
 *
 * PHP output buffering is process-global, so `ob_start()` around request work is
 * unsafe under fiber interleaving. This class installs a single process-level
 * output handler and routes chunks into the current fiber's logical buffer.
 */
final class FiberOutputBuffer
{
    private const MAX_CAPTURE_BYTES = 16777216;

    private const MIN_MEMORY_HEADROOM_BYTES = 16777216;

    private static bool $installed = false;

    private static int $installedLevel = 0;

    /** @var \WeakMap<\Fiber, list<FiberOutputCaptureFrame>>|null */
    private static ?\WeakMap $fiberBufferStacks = null;

    /** @var list<FiberOutputCaptureFrame> */
    private static array $mainBufferStack = [];

    /** @var list<int> Native output-buffer baselines owned by non-persistent captures. */
    private static array $nonPersistentCaptureBaselines = [];

    /**
     * Native layers left behind by terminated Fibers while a peer Fiber was
     * active. They cannot be popped safely yet (the peer may own layers above),
     * so they stay accounted until {@see drainDeferredNativeBaselines()}.
     *
     * @var list<array{baseline:int, fiber_id:int, reason:string}>
     */
    private static array $deferredNativeBaselines = [];

    /**
     * Persistent captures that must use nested native `ob_start` because a legacy
     * caller buffer (e.g. `<w:form>` compiled `ob_start`) sits above the installed
     * Fiber handler. Echoes never reach {@see handleChunk} until that layer is
     * closed; a fiber frame would stay empty and `Template::ob_file` would return "".
     *
     * Baselines/modes are fiber-local so begin/end stay paired.
     *
     * @var \WeakMap<\Fiber, list<int>>|null
     */
    private static ?\WeakMap $fiberNativeNestedBaselines = null;

    /** @var list<int> */
    private static array $mainNativeNestedBaselines = [];

    /** @var \WeakMap<\Fiber, list<'native'|'fiber'>>|null */
    private static ?\WeakMap $fiberCaptureModes = null;

    /** @var list<'native'|'fiber'> */
    private static array $mainCaptureModes = [];

    private static ?int $memoryLimitBytes = null;

    private static int $missingFrameWarnings = 0;

    /** Depth while inside the process-level OB display handler callback. */
    private static int $inHandlerDepth = 0;

    public static function install(): void
    {
        self::ensureInstalled('install');
    }

    public static function ensureInstalled(string $reason = ''): void
    {
        if (!Runtime::isPersistent()) {
            return;
        }

        if (self::$installed && self::isInstalledBufferActive()) {
            return;
        }

        $wasMarkedInstalled = self::$installed;
        $previousLevel = self::$installedLevel;

        if ($wasMarkedInstalled) {
            self::resetInstalledState(false);
        }

        \ob_start([self::class, 'handleOutputChunk'], 1);
        self::$installed = true;
        self::$installedLevel = \ob_get_level();

        if ($wasMarkedInstalled) {
            self::logRecovered($reason, $previousLevel);
        }
    }

    public static function isActive(): bool
    {
        return Runtime::isPersistent() && self::isInstalledBufferActive();
    }

    public static function handleOutputChunk(string $chunk): string
    {
        return self::handleChunk($chunk);
    }

    public static function uninstall(): void
    {
        if (!self::$installed) {
            return;
        }

        $shouldCloseActiveBuffer = self::isInstalledBufferActive()
            && self::$installedLevel > 0
            && \ob_get_level() === self::$installedLevel;

        self::resetInstalledState(true);

        if ($shouldCloseActiveBuffer) {
            \ob_end_clean();
        }
    }

    public static function beginCapture(): void
    {
        if (!Runtime::isPersistent()) {
            self::$nonPersistentCaptureBaselines[] = \ob_get_level();
            \ob_start();
            return;
        }

        self::ensureInstalled('begin_capture');
        self::flushInstalledBufferIntoCurrentFrame();

        // `<w:form>` / Taglib children buffers open native layers above our handler.
        // Echoes land in that native layer; a logical fiber frame would stay empty
        // and nested Template::fetch would return "" (search type-dropdown, etc.).
        if (self::mustUseNativeNestedCapture()) {
            self::pushCaptureMode('native');
            $baselines =& self::nativeNestedBaselinesRef();
            $baselines[] = \ob_get_level();
            \ob_start();
            return;
        }

        self::pushCaptureMode('fiber');
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            self::$mainBufferStack[] = new FiberOutputCaptureFrame();
            return;
        }

        self::$fiberBufferStacks ??= FiberTeardown::registerStore(new \WeakMap());
        $stack = self::$fiberBufferStacks[$fiber] ?? [];
        $stack[] = new FiberOutputCaptureFrame();
        self::$fiberBufferStacks[$fiber] = $stack;
    }

    /**
     * Page HTML leaves the runtime through this method for every pipeline. The global
     * regions are appended here as the last step, so a page can never be streamed without
     * them whichever renderer (compiled layout, solidified artefact, source fallback)
     * produced the markup.
     */
    public static function endCapture(): string
    {
        return self::withGlobalRegions(self::endCaptureRaw());
    }

    private static function withGlobalRegions(string $html): string
    {
        if (!str_contains($html, '<head') || !str_contains($html, '</body>')) {
            return $html;
        }
        try {
            return \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Framework\Runtime\GlobalRegionInjectorInterface::class)
                ->ensure($html, 'frontend');
        } catch (\Throwable) {
            return $html;
        }
    }

    private static function endCaptureRaw(): string
    {
        if (!Runtime::isPersistent()) {
            return self::endNativeBaselineCapture(self::$nonPersistentCaptureBaselines);
        }

        $mode = self::popCaptureMode();
        if ($mode === 'native') {
            return self::endNativeBaselineCapture(self::nativeNestedBaselinesRef());
        }

        self::flushInstalledBufferIntoCurrentFrame();

        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            if (self::$mainBufferStack === []) {
                self::logMissingFrame('end_capture_main_empty');
                return '';
            }

            return self::finishFrame(\array_pop(self::$mainBufferStack));
        }

        if (self::$fiberBufferStacks === null || !isset(self::$fiberBufferStacks[$fiber])) {
            self::logMissingFrame('end_capture_fiber_missing');
            return '';
        }

        $stack = self::$fiberBufferStacks[$fiber];
        if ($stack === []) {
            unset(self::$fiberBufferStacks[$fiber]);
            self::logMissingFrame('end_capture_fiber_empty');
            return '';
        }

        $frame = \array_pop($stack);
        if ($stack === []) {
            unset(self::$fiberBufferStacks[$fiber]);
        } else {
            self::$fiberBufferStacks[$fiber] = $stack;
        }

        return self::finishFrame($frame);
    }

    public static function discardCapture(): void
    {
        if (!Runtime::isPersistent()) {
            self::discardNativeBaselineCapture(self::$nonPersistentCaptureBaselines);
            RequestContext::notifyCaptureDiscarded();
            return;
        }

        $mode = self::popCaptureMode();
        if ($mode === 'native') {
            self::discardNativeBaselineCapture(self::nativeNestedBaselinesRef());
            RequestContext::notifyCaptureDiscarded();
            return;
        }

        // Drain process-level chunks into the frame we are about to discard so they
        // cannot leak into a sibling fiber's next capture after a mid-render Error.
        self::flushInstalledBufferIntoCurrentFrame();

        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            if (self::$mainBufferStack !== []) {
                \array_pop(self::$mainBufferStack);
            }
            RequestContext::notifyCaptureDiscarded();
            return;
        }

        if (self::$fiberBufferStacks === null || !isset(self::$fiberBufferStacks[$fiber])) {
            RequestContext::notifyCaptureDiscarded();
            return;
        }

        $stack = self::$fiberBufferStacks[$fiber];
        if ($stack !== []) {
            \array_pop($stack);
        }
        if ($stack === []) {
            unset(self::$fiberBufferStacks[$fiber]);
        } else {
            self::$fiberBufferStacks[$fiber] = $stack;
        }
        RequestContext::notifyCaptureDiscarded();
    }

    public static function resetCurrent(): void
    {
        if (!Runtime::isPersistent()) {
            self::discardAllNativeBaselineCaptures(self::$nonPersistentCaptureBaselines);
            return;
        }

        self::discardAllNativeBaselineCaptures(self::nativeNestedBaselinesRef());
        self::clearCaptureModes();

        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            self::$mainBufferStack = [];
            return;
        }

        if (self::$fiberBufferStacks !== null && isset(self::$fiberBufferStacks[$fiber])) {
            unset(self::$fiberBufferStacks[$fiber]);
        }
    }

    /**
     * Explicit teardown for a finished request Fiber while Worker locals may still pin it.
     */
    public static function clearForFiber(\Fiber $fiber): void
    {
        if (!Runtime::isPersistent()) {
            return;
        }

        // Fiber-local baselines must be read before the maps are dropped: a Fiber
        // that died between beginCapture()/endCapture() leaves process-global native
        // layers that would push every later capture into native mode.
        $nativeBaselines = self::$fiberNativeNestedBaselines[$fiber] ?? null;
        $hasNativeLeak = \is_array($nativeBaselines) && $nativeBaselines !== [];

        if (self::$fiberBufferStacks !== null && isset(self::$fiberBufferStacks[$fiber])) {
            unset(self::$fiberBufferStacks[$fiber]);
        }
        if (self::$fiberNativeNestedBaselines !== null && isset(self::$fiberNativeNestedBaselines[$fiber])) {
            unset(self::$fiberNativeNestedBaselines[$fiber]);
        }
        if (self::$fiberCaptureModes !== null && isset(self::$fiberCaptureModes[$fiber])) {
            unset(self::$fiberCaptureModes[$fiber]);
        }

        if ($hasNativeLeak
            && self::$installedLevel > 0
            && WlsConcurrency::canCompactProcessCaches()
        ) {
            self::reclaimNativeLayersAboveInstalledLevel();
        } elseif ($hasNativeLeak && self::$installedLevel > 0) {
            // A peer Fiber is still live and may own layers above ours; popping
            // now would corrupt its capture. Keep the layers accounted instead.
            self::$deferredNativeBaselines[] = [
                'baseline' => (int)($nativeBaselines[\array_key_last($nativeBaselines)] ?? 0),
                'fiber_id' => \spl_object_id($fiber),
                'reason' => 'peer_fiber_active',
            ];
        }
    }

    /**
     * Reclaim native layers deferred while peer Fibers were active.
     *
     * Safe points only: when a peer can still observe the buffer stack this
     * returns 0 and keeps the ledger untouched.
     */
    public static function drainDeferredNativeBaselines(): int
    {
        if (self::$deferredNativeBaselines === []) {
            return 0;
        }
        if (self::$installedLevel <= 0 || !WlsConcurrency::canCompactProcessCaches()) {
            return 0;
        }

        $drained = \count(self::$deferredNativeBaselines);
        self::$deferredNativeBaselines = [];
        self::reclaimNativeLayersAboveInstalledLevel();

        return $drained;
    }

    /** @internal Leak regression tests and runtime diagnostics. */
    public static function deferredNativeBaselineCount(): int
    {
        return \count(self::$deferredNativeBaselines);
    }

    private static function reclaimNativeLayersAboveInstalledLevel(): void
    {
        while (\ob_get_level() > self::$installedLevel) {
            $before = \ob_get_level();
            if (!@\ob_end_clean() || \ob_get_level() >= $before) {
                break;
            }
        }
    }

    public static function flushBeforeYield(): bool
    {
        if (!Runtime::isPersistent()) {
            return true;
        }

        return self::flushInstalledBufferIntoCurrentFrame();
    }

    public static function hasActiveCapture(): bool
    {
        if (!Runtime::isPersistent()) {
            $baseline = self::$nonPersistentCaptureBaselines[\array_key_last(self::$nonPersistentCaptureBaselines)] ?? null;
            return \is_int($baseline) && \ob_get_level() > $baseline;
        }

        $modes = self::captureModesSnapshot();
        if ($modes !== [] && $modes[\array_key_last($modes)] === 'native') {
            $baselines = self::nativeNestedBaselinesSnapshot();
            $baseline = $baselines[\array_key_last($baselines)] ?? null;
            return \is_int($baseline) && \ob_get_level() > $baseline;
        }

        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            return self::$mainBufferStack !== [];
        }

        return self::$fiberBufferStacks !== null
            && isset(self::$fiberBufferStacks[$fiber])
            && self::$fiberBufferStacks[$fiber] !== [];
    }

    public static function debugState(): array
    {
        $fiber = \Fiber::getCurrent();
        $stackDepth = 0;
        $topBytes = 0;
        if ($fiber === null) {
            $stackDepth = \count(self::$mainBufferStack);
            if (self::$mainBufferStack !== []) {
                $topBytes = self::$mainBufferStack[\array_key_last(self::$mainBufferStack)]->bytes;
            }
        } elseif (self::$fiberBufferStacks !== null && isset(self::$fiberBufferStacks[$fiber])) {
            $stack = self::$fiberBufferStacks[$fiber];
            $stackDepth = \count($stack);
            if ($stack !== []) {
                $topBytes = $stack[\array_key_last($stack)]->bytes;
            }
        }

        $statuses = \ob_get_status(true);
        $topStatus = $statuses !== [] ? $statuses[\array_key_last($statuses)] : [];
        $nativeBaselines = self::nativeNestedBaselinesSnapshot();

        return [
            'persistent' => Runtime::isPersistent(),
            'installed' => self::$installed,
            'installed_level' => self::$installedLevel,
            'installed_active' => self::isInstalledBufferActive(),
            'ob_level' => \ob_get_level(),
            'ob_length' => \ob_get_length(),
            'ob_top_name' => \is_array($topStatus) ? (string)($topStatus['name'] ?? '') : '',
            'fiber_id' => $fiber instanceof \Fiber ? \spl_object_id($fiber) : null,
            'stack_depth' => $stackDepth,
            'top_bytes' => $topBytes,
            'main_depth' => \count(self::$mainBufferStack),
            'native_nested_depth' => \count($nativeBaselines),
            'capture_modes' => self::captureModesSnapshot(),
        ];
    }

    private static function handleChunk(string $chunk): string
    {
        if (!Runtime::isPersistent()) {
            return $chunk;
        }

        // Re-entry (error/side-effect path while already in the display handler):
        // never ob_*/echo/log — only mark overflow and drop the chunk.
        if (self::$inHandlerDepth > 0) {
            self::markCurrentFrameOverflowed('handler_reentrancy', \strlen($chunk));
            return '';
        }

        self::$inHandlerDepth++;
        try {
            $fiber = \Fiber::getCurrent();
            if ($fiber === null) {
                if (self::$mainBufferStack !== []) {
                    self::appendToFrame(self::$mainBufferStack[\array_key_last(self::$mainBufferStack)], $chunk);
                }
                return '';
            }

            if (self::$fiberBufferStacks !== null && isset(self::$fiberBufferStacks[$fiber])) {
                $stack = self::$fiberBufferStacks[$fiber];
                if ($stack !== []) {
                    self::appendToFrame($stack[\array_key_last($stack)], $chunk);
                }
            }

            return '';
        } catch (\Throwable) {
            self::markCurrentFrameOverflowed('handler_exception', \strlen($chunk));
            return '';
        } finally {
            self::$inHandlerDepth--;
        }
    }

    private static function flushInstalledBufferIntoCurrentFrame(): bool
    {
        // Never call ob_* from inside the display-handler stack — PHP fatals with
        // "Cannot use output buffering in output buffering display handlers".
        if (self::$inHandlerDepth > 0) {
            return false;
        }

        if (!self::isInstalledBufferActive()) {
            return true;
        }

        // Only flush when our process-level handler is the top buffer. If a
        // legacy native ob_start() is above it, flushing here would drain that
        // caller's private buffer into the wrong template capture.
        if (\ob_get_level() !== self::$installedLevel) {
            return false;
        }

        @\ob_flush();
        return true;
    }

    private static function appendToFrame(FiberOutputCaptureFrame $frame, string $chunk): void
    {
        if ($chunk === '' || $frame->overflowed) {
            return;
        }

        $chunkBytes = \strlen($chunk);
        $overflowContext = self::buildAppendOverflowContext($frame->bytes, $chunkBytes);
        if ($overflowContext !== null) {
            self::markFrameOverflowed($frame, $overflowContext);
            return;
        }

        // Overflow must win before concat; if concat still fails under pressure,
        // convert to a request-boundary OverflowException instead of E_ERROR.
        try {
            $frame->buffer .= $chunk;
            $frame->bytes += $chunkBytes;
        } catch (\Throwable) {
            self::markFrameOverflowed(
                $frame,
                self::buildOverflowContext(
                    'append_exception',
                    $frame->bytes,
                    $chunkBytes,
                    0,
                    self::getMemoryLimitBytes(),
                    $chunkBytes + self::MIN_MEMORY_HEADROOM_BYTES
                )
            );
        }
    }

    /**
     * @param array<string, mixed> $overflowContext
     */
    private static function markFrameOverflowed(FiberOutputCaptureFrame $frame, array $overflowContext): void
    {
        $frame->buffer = '';
        $frame->bytes = 0;
        $frame->overflowed = true;
        $frame->overflowContext = $overflowContext;
    }

    private static function markCurrentFrameOverflowed(string $reason, int $chunkBytes = 0): void
    {
        $frame = self::currentCaptureFrame();
        if ($frame === null || $frame->overflowed) {
            return;
        }

        self::markFrameOverflowed(
            $frame,
            self::buildOverflowContext(
                $reason,
                $frame->bytes,
                $chunkBytes,
                0,
                self::getMemoryLimitBytes(),
                $chunkBytes + self::MIN_MEMORY_HEADROOM_BYTES
            )
        );
    }

    private static function currentCaptureFrame(): ?FiberOutputCaptureFrame
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            if (self::$mainBufferStack === []) {
                return null;
            }

            return self::$mainBufferStack[\array_key_last(self::$mainBufferStack)];
        }

        if (self::$fiberBufferStacks === null || !isset(self::$fiberBufferStacks[$fiber])) {
            return null;
        }

        $stack = self::$fiberBufferStacks[$fiber];
        if ($stack === []) {
            return null;
        }

        return $stack[\array_key_last($stack)];
    }

    private static function finishFrame(FiberOutputCaptureFrame $frame): string
    {
        if ($frame->overflowed) {
            self::logOverflow($frame->overflowContext);
            throw new \OverflowException(
                'WLS output capture exceeded safe memory limits; request output was discarded before it could crash the worker.'
                . self::formatOverflowContext($frame->overflowContext)
            );
        }

        return $frame->buffer;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function buildAppendOverflowContext(int $currentBytes, int $chunkBytes): ?array
    {
        if ($chunkBytes <= 0) {
            return null;
        }

        if ($currentBytes > self::MAX_CAPTURE_BYTES - $chunkBytes) {
            return self::buildOverflowContext(
                'capture_limit',
                $currentBytes,
                $chunkBytes,
                0,
                0,
                0
            );
        }

        $memoryLimit = self::getMemoryLimitBytes();
        if ($memoryLimit <= 0) {
            return null;
        }

        $projectedAppendBytes = $currentBytes + $chunkBytes + self::MIN_MEMORY_HEADROOM_BYTES;
        // Prefer the stricter of emalloc vs real arena usage. Persistent workers
        // often sit near the limit on real pages (e.g. ~511MB/512MB) while emalloc
        // still looks fine — appending then fatals inside the OB display handler.
        $memoryUsage = \memory_get_usage(false);
        $realMemoryUsage = \memory_get_usage(true);
        $guardUsage = \max($memoryUsage, $realMemoryUsage);

        if ($guardUsage + $projectedAppendBytes >= $memoryLimit) {
            return self::buildOverflowContext(
                'memory_headroom',
                $currentBytes,
                $chunkBytes,
                $memoryUsage,
                $memoryLimit,
                $projectedAppendBytes,
                $realMemoryUsage
            );
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildOverflowContext(
        string $reason,
        int $currentBytes,
        int $chunkBytes,
        int $memoryUsage,
        int $memoryLimit,
        int $projectedAppendBytes,
        int $realMemoryUsage = 0
    ): array {
        $fiber = \Fiber::getCurrent();
        $memoryUsage = $memoryUsage > 0 ? $memoryUsage : \memory_get_usage(false);
        $realMemoryUsage = $realMemoryUsage > 0 ? $realMemoryUsage : \memory_get_usage(true);

        return [
            'reason' => $reason,
            'request_id' => (string)(RequestContext::getId() ?? ''),
            'uri' => (string)\Weline\Framework\Env\WelineEnv::server('REQUEST_URI', '(none)'),
            'fiber_id' => $fiber instanceof \Fiber ? \spl_object_id($fiber) : null,
            'current_bytes' => $currentBytes,
            'chunk_bytes' => $chunkBytes,
            'max_capture_bytes' => self::MAX_CAPTURE_BYTES,
            'memory_usage' => $memoryUsage,
            'memory_real_usage' => $realMemoryUsage,
            'memory_limit' => $memoryLimit,
            'min_memory_headroom' => self::MIN_MEMORY_HEADROOM_BYTES,
            'projected_append_bytes' => $projectedAppendBytes,
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function formatOverflowContext(array $context): string
    {
        if ($context === []) {
            return '';
        }

        $fields = [];
        foreach ([
            'reason',
            'current_bytes',
            'chunk_bytes',
            'max_capture_bytes',
            'memory_usage',
            'memory_real_usage',
            'memory_limit',
            'min_memory_headroom',
            'projected_append_bytes',
            'request_id',
            'uri',
        ] as $key) {
            if (!\array_key_exists($key, $context)) {
                continue;
            }
            $value = $context[$key];
            if (\is_scalar($value) || $value === null) {
                $fields[] = $key . '=' . (string)$value;
            }
        }

        return $fields === [] ? '' : ' (' . \implode(', ', $fields) . ')';
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function logOverflow(array $context): void
    {
        $message = '[FiberOutputBufferOverflow] '
            . (\json_encode($context, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}');

        try {
            \w_log_warning($message, [], 'wls');
            return;
        } catch (\Throwable) {
        }

        \error_log($message);
    }

    private static function isInstalledBufferActive(): bool
    {
        if (!self::$installed || self::$installedLevel <= 0) {
            return false;
        }

        if (\ob_get_level() < self::$installedLevel) {
            return false;
        }

        $statuses = \ob_get_status(true);
        $status = $statuses[self::$installedLevel - 1] ?? null;
        if (!\is_array($status)) {
            return false;
        }

        return (string)($status['name'] ?? '') === self::handlerName();
    }

    private static function resetInstalledState(bool $clearCaptureStacks = true): void
    {
        self::$installed = false;
        self::$installedLevel = 0;
        self::$inHandlerDepth = 0;
        if ($clearCaptureStacks) {
            self::$fiberBufferStacks = null;
            self::$mainBufferStack = [];
            self::discardAllNativeBaselineCaptures(self::$mainNativeNestedBaselines);
            self::$fiberNativeNestedBaselines = null;
            self::$mainCaptureModes = [];
            self::$fiberCaptureModes = null;
            self::$deferredNativeBaselines = [];
        }
    }

    /**
     * Only when a real caller buffer sits above the installed Fiber handler.
     * Do not treat "handler temporarily inactive" as native-nest — that forced
     * every template into native mode and broke begin/end pairing.
     */
    private static function mustUseNativeNestedCapture(): bool
    {
        return self::isInstalledBufferActive()
            && \ob_get_level() > self::$installedLevel;
    }

    /**
     * @return list<int>
     */
    private static function &nativeNestedBaselinesRef(): array
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            return self::$mainNativeNestedBaselines;
        }

        self::$fiberNativeNestedBaselines ??= FiberTeardown::registerStore(new \WeakMap());
        if (!isset(self::$fiberNativeNestedBaselines[$fiber])) {
            self::$fiberNativeNestedBaselines[$fiber] = [];
        }
        $baselines =& self::$fiberNativeNestedBaselines[$fiber];

        return $baselines;
    }

    /**
     * @return list<int>
     */
    private static function nativeNestedBaselinesSnapshot(): array
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            return self::$mainNativeNestedBaselines;
        }

        if (self::$fiberNativeNestedBaselines === null || !isset(self::$fiberNativeNestedBaselines[$fiber])) {
            return [];
        }

        return self::$fiberNativeNestedBaselines[$fiber];
    }

    /**
     * @param 'native'|'fiber' $mode
     */
    private static function pushCaptureMode(string $mode): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            self::$mainCaptureModes[] = $mode;
            return;
        }

        self::$fiberCaptureModes ??= FiberTeardown::registerStore(new \WeakMap());
        $modes = self::$fiberCaptureModes[$fiber] ?? [];
        $modes[] = $mode;
        self::$fiberCaptureModes[$fiber] = $modes;
    }

    /**
     * @return 'native'|'fiber'|null
     */
    private static function popCaptureMode(): ?string
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            $mode = \array_pop(self::$mainCaptureModes);

            return \is_string($mode) ? $mode : null;
        }

        if (self::$fiberCaptureModes === null || !isset(self::$fiberCaptureModes[$fiber])) {
            return null;
        }

        $modes = self::$fiberCaptureModes[$fiber];
        $mode = \array_pop($modes);
        if ($modes === []) {
            unset(self::$fiberCaptureModes[$fiber]);
        } else {
            self::$fiberCaptureModes[$fiber] = $modes;
        }

        return \is_string($mode) ? $mode : null;
    }

    /**
     * @return list<'native'|'fiber'>
     */
    private static function captureModesSnapshot(): array
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            return self::$mainCaptureModes;
        }

        if (self::$fiberCaptureModes === null || !isset(self::$fiberCaptureModes[$fiber])) {
            return [];
        }

        return self::$fiberCaptureModes[$fiber];
    }

    private static function clearCaptureModes(): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            self::$mainCaptureModes = [];
            return;
        }

        if (self::$fiberCaptureModes !== null && isset(self::$fiberCaptureModes[$fiber])) {
            unset(self::$fiberCaptureModes[$fiber]);
        }
    }

    /**
     * @param list<int> $baselines
     */
    private static function endNativeBaselineCapture(array &$baselines): string
    {
        $baseline = \array_pop($baselines);
        if (!\is_int($baseline) || \ob_get_level() <= $baseline) {
            return '';
        }

        // A legacy include may leak a nested native buffer. Fold only the
        // layers created above this capture into our owned layer; never
        // consume a caller/PHPUnit/FPM buffer below the recorded baseline.
        while (\ob_get_level() > $baseline + 1) {
            $before = \ob_get_level();
            $nested = \ob_get_clean();
            if (\ob_get_level() >= $before) {
                return '';
            }
            if (\is_string($nested) && $nested !== '') {
                echo $nested;
            }
        }

        return \ob_get_level() === $baseline + 1
            ? (string)\ob_get_clean()
            : '';
    }

    /**
     * @param list<int> $baselines
     */
    private static function discardNativeBaselineCapture(array &$baselines): void
    {
        $baseline = \array_pop($baselines);
        if (!\is_int($baseline)) {
            return;
        }
        while (\ob_get_level() > $baseline) {
            $before = \ob_get_level();
            if (!@\ob_end_clean() || \ob_get_level() >= $before) {
                break;
            }
        }
    }

    /**
     * @param list<int> $baselines
     */
    private static function discardAllNativeBaselineCaptures(array &$baselines): void
    {
        while ($baselines !== []) {
            self::discardNativeBaselineCapture($baselines);
        }
    }

    private static function getMemoryLimitBytes(): int
    {
        if (self::$memoryLimitBytes !== null) {
            return self::$memoryLimitBytes;
        }

        $raw = \trim((string)\ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return self::$memoryLimitBytes = 0;
        }

        $unit = \strtolower($raw[-1]);
        $value = (float)$raw;
        self::$memoryLimitBytes = (int)match ($unit) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };

        return self::$memoryLimitBytes;
    }

    private static function handlerName(): string
    {
        return self::class . '::handleOutputChunk';
    }

    private static function logRecovered(string $reason, int $previousLevel): void
    {
        try {
            \w_log_warning(
                '[FiberOutputBufferRecovered] reason=' . ($reason !== '' ? $reason : 'unknown')
                . ' uri=' . (string)\Weline\Framework\Env\WelineEnv::server('REQUEST_URI', '(none)')
                . ' previous_level=' . $previousLevel
                . ' current_ob_level=' . \ob_get_level()
                . ' new_level=' . self::$installedLevel,
                [],
                'wls',
            );
        } catch (\Throwable) {
            // Recovery must not fail because diagnostics are unavailable.
        }
    }

    private static function logMissingFrame(string $reason): void
    {
        if (self::$missingFrameWarnings >= 50) {
            return;
        }
        self::$missingFrameWarnings++;

        $message = '[FiberOutputBufferMissingFrame] reason=' . $reason
            . ' request_id=' . (string)(RequestContext::getId() ?? '')
            . ' uri=' . (string)\Weline\Framework\Env\WelineEnv::server('REQUEST_URI', '(none)')
            . ' state=' . (\json_encode(self::debugState(), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}');

        try {
            \w_log_warning($message, [], 'wls');
            return;
        } catch (\Throwable) {
        }

        \error_log($message);
    }
}

final class FiberOutputCaptureFrame
{
    public string $buffer = '';

    public int $bytes = 0;

    public bool $overflowed = false;

    /** @var array<string, mixed> */
    public array $overflowContext = [];
}
