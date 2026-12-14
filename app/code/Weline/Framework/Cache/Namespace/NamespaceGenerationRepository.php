<?php

declare(strict_types=1);

namespace Weline\Framework\Cache\Namespace;

use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Database\ConnectionFactory;
use Weline\Framework\Database\Transaction\TransactionCoordinator;
use Weline\Framework\Database\Transaction\TransactionCoordinatorInterface;
use Weline\Framework\Database\TransactionContext;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Model\Cache\NamespaceVersion;
use Weline\Framework\Runtime\ProcessSharedInterface;
use Weline\Framework\Runtime\RequestContext;

/** Database authority for namespace generations and the reserved @clock row. */
final class NamespaceGenerationRepository implements NamespaceGenerationInterface, ProcessSharedInterface
{
    private const MAX_CAS_ATTEMPTS = 8;
    private const TRANSACTION_STATE_KEY = 'framework.cache.namespace_generation_transactions';
    /**
     * 每请求批读备忘：首个代次读取把权威表整表装入请求上下文，后续任意
     * 命名空间向量零查询命中。键内嵌请求向量代次（本地 bump 递增），
     * 读后写天然失效；表缺失/超大/行损坏时不落 complete 备忘，退回按需读。
     */
    private const REQUEST_ROWS_KEY = 'framework.cache.namespace_version.request_rows';
    /** 整表批读硬顶：超过则只批读前 N 行，其余命名空间仍走按需查询。 */
    private const REQUEST_ROWS_MAX = 20000;

    private ?TransactionCoordinatorInterface $transactions;

    public function __construct(
        private readonly NamespaceVersion $generationModel,
        private readonly NamespacePath $path,
        private readonly NamespaceGenerationSnapshot $snapshot,
        private readonly NamespaceKeyDecorator $decorator,
        ?TransactionCoordinatorInterface $transactions = null,
    ) {
        $this->transactions = $transactions;
    }

    public function canonicalize(string $namespace): string
    {
        return $this->path->canonicalize($namespace);
    }

    /**
     * Namespace generations and their business mutation must share one logical
     * connection. Validate before the generation write; an owner transaction
     * then rolls its earlier business DML back on mismatch. Multi-database cache
     * authority requires a separately keyed snapshot/outbox design.
     */
    public function assertConnectionAffinity(ConnectionFactory $connection): void
    {
        if (self::connectionKey($this->generationModel->getConnection())
            !== self::connectionKey($connection)) {
            throw new \LogicException(__('缓存代际与业务写必须使用同一逻辑数据库连接'));
        }
    }

    /** @param list<string> $namespaces @return list<string> */
    public function canonicalizeMany(array $namespaces): array
    {
        return $this->path->canonicalizeMany($namespaces);
    }

    /**
     * Process-level ancestor cache: canonical namespace list => expanded
     * ancestors + memo key. expandAncestors() re-validates every namespace and
     * re-splits its segments on every call (measured 4.2-5.6us), and the SAME
     * handful of namespace lists (content scope, storefront theme, phrase
     * dictionary) is resolved dozens of times per render. The expansion is a
     * pure function of the input list, so it is safe to keep across requests in
     * one worker; an empty result is never cached (so a transient failure is
     * retried instead of being pinned).
     *
     * @var array<string, array{ancestors: list<string>, memo: string}>|null
     */
    private static ?array $ancestorCache = null;

    private const ANCESTOR_CACHE_MAX = 128;

    /**
     * @param list<string> $namespaces
     * @return array{ancestors: list<string>, memo: string}
     */
    private function ancestorExpansion(array $namespaces): array
    {
        $cacheKey = \implode("\0", $namespaces);
        self::$ancestorCache ??= [];
        if (isset(self::$ancestorCache[$cacheKey])) {
            return self::$ancestorCache[$cacheKey];
        }

        $ancestors = $this->path->expandAncestors($namespaces);
        $sorted = $ancestors;
        \sort($sorted, SORT_STRING);
        $entry = [
            'ancestors' => $ancestors,
            // Fingerprint hash is memoised too: the resolution below is on the
            // hot path of every cache read.
            'memo' => 'framework.cache.namespace.vector.v1.'
                . \substr(\hash('sha256', \implode("\0", $sorted)), 0, 32),
        ];
        if ($ancestors !== [] && \count(self::$ancestorCache) < self::ANCESTOR_CACHE_MAX) {
            self::$ancestorCache[$cacheKey] = $entry;
        }

        return $entry;
    }

    /**
     * Resolve every unique ancestor in one first-access batch query.
     *
     * Request memo: the same namespace vector (e.g. storefront theme + phrase +
     * cache pools) is resolved dozens of times per render; every repeat used to
     * re-enter the snapshot resolver and, on a snapshot miss, issue another
     * `namespace_hash IN (...)` read. The memo is request-scoped
     * ({@see RequestContext::shared()}) and its key embeds a generation bumped by
     * every local mutation below, so read-after-bump stays live.
     *
     * @param list<string> $namespaces
     * @return array{authority_clock:int,generations:array<string,int>}
     */
    public function resolveVector(array $namespaces): array
    {
        $expansion = $this->ancestorExpansion($namespaces);
        $ancestors = $expansion['ancestors'];
        $memoKey = $expansion['memo'] . '.g' . self::requestVectorMemoGeneration();
        if (RequestContext::sharedHas($memoKey)) {
            /** @var array{authority_clock:int,generations:array<string,int>} $cached */
            $cached = RequestContext::sharedGet($memoKey);

            return $cached;
        }

        $vector = $this->snapshot->resolve(
            $ancestors,
            fn(array $requested): array => $this->readGenerationValues($requested)
        );
        RequestContext::sharedSet($memoKey, $vector);

        return $vector;
    }

    /**
     * Fallback counter for CLI / tests (no request id). Web requests use the
     * request-shared generation so every Fiber of the SAME request sees the same
     * invalidation point; a process-static counter would also invalidate other
     * concurrent requests' memos (correct but noisy) and does not match the
     * documented request scope.
     */
    private static int $processVectorMemoGeneration = 0;

    private const REQUEST_VECTOR_MEMO_GENERATION_KEY = 'framework.cache.namespace.vector.generation';

    private static function requestVectorMemoGeneration(): int
    {
        if (self::hasRequestIdentity()) {
            return RequestContext::sharedGeneration(self::REQUEST_VECTOR_MEMO_GENERATION_KEY);
        }

        return self::$processVectorMemoGeneration;
    }

    private static function hasRequestIdentity(): bool
    {
        $requestId = RequestContext::getRequestId();

        return \is_string($requestId) && $requestId !== '';
    }

    /** @param list<string> $ancestors */
    private static function requestVectorMemoKey(array $ancestors): string
    {
        $sorted = $ancestors;
        \sort($sorted, SORT_STRING);

        return 'framework.cache.namespace.vector.v1.'
            . \substr(\hash('sha256', \implode("\0", $sorted)), 0, 32)
            . '.g' . self::requestVectorMemoGeneration();
    }

    /** Invalidate request vector memos captured before this write/bump. */
    private static function bumpRequestVectorMemo(): void
    {
        if (self::hasRequestIdentity()) {
            RequestContext::sharedBumpGeneration(self::REQUEST_VECTOR_MEMO_GENERATION_KEY);

            return;
        }
        self::$processVectorMemoGeneration++;
    }

    /**
     * Cron / CLI entry: one `namespace_hash IN (...)` read that seeds the
     * process snapshot so later resolveVector hits skip per-hash loops.
     *
     * @param list<string>|array<int|string, string> $namespaces
     * @return array{authority_clock:int,generations:array<string,int>}
     */
    public function prefetchProcessVector(array $namespaces): array
    {
        $requested = [];
        foreach ($namespaces as $namespace) {
            $namespace = trim((string)$namespace);
            if ($namespace === '') {
                continue;
            }
            $requested[] = $namespace;
        }
        $ancestors = $requested === []
            ? [NamespacePath::AUTHORITY_CLOCK]
            : $this->path->expandAncestors($requested);
        $hashes = array_values(array_unique(array_merge(
            [NamespacePath::AUTHORITY_CLOCK],
            $ancestors,
        )));
        $stored = $this->readStoredRows($hashes);
        $authorityClock = max(0, (int)($stored[NamespacePath::AUTHORITY_CLOCK] ?? 0));
        $generations = [];
        foreach ($ancestors as $namespace) {
            if ($namespace === NamespacePath::AUTHORITY_CLOCK) {
                continue;
            }
            $generations[$namespace] = max(0, (int)($stored[$namespace] ?? 0));
        }
        ksort($generations, SORT_STRING);
        $this->snapshot->replaceProcessSnapshot($authorityClock, $generations);

        return [
            'authority_clock' => $authorityClock,
            'generations' => $generations,
        ];
    }

    /** @param list<string> $namespaces */
    public function fingerprint(array $namespaces): string
    {
        return $this->decorator->fingerprint($this->resolveVector($namespaces)['generations']);
    }

    public function authorityClock(): int
    {
        return $this->readGenerationValues([NamespacePath::AUTHORITY_CLOCK])[NamespacePath::AUTHORITY_CLOCK];
    }

    /** Ensure the reserved authority row exists with a positive initial value. */
    public function ensureAuthorityClock(): int
    {
        self::bumpRequestVectorMemo();
        $stored = $this->readStoredRows([NamespacePath::AUTHORITY_CLOCK]);
        $current = (int)($stored[NamespacePath::AUTHORITY_CLOCK] ?? 0);
        if ($current > 0) {
            return $current;
        }

        $this->newGenerationModel()
            ->insert(
                [
                    NamespaceVersion::schema_fields_HASH => self::hashNamespace(NamespacePath::AUTHORITY_CLOCK),
                    NamespaceVersion::schema_fields_NAMESPACE => NamespacePath::AUTHORITY_CLOCK,
                    NamespaceVersion::schema_fields_GENERATION => 1,
                    NamespaceVersion::schema_fields_UPDATED_AT => date('Y-m-d H:i:s'),
                ],
                [NamespaceVersion::schema_fields_HASH],
                NamespaceVersion::schema_fields_UPDATED_AT,
            )
            ->fetch();
        self::forgetRequestRows();

        for ($attempt = 1; $attempt <= self::MAX_CAS_ATTEMPTS; $attempt++) {
            $stored = $this->readStoredRows([NamespacePath::AUTHORITY_CLOCK]);
            $current = (int)($stored[NamespacePath::AUTHORITY_CLOCK] ?? 0);
            if ($current > 0) {
                return $current;
            }
            $this->newGenerationModel()
                ->where(NamespaceVersion::schema_fields_HASH, self::hashNamespace(NamespacePath::AUTHORITY_CLOCK))
                ->where(NamespaceVersion::schema_fields_NAMESPACE, NamespacePath::AUTHORITY_CLOCK)
                ->where(NamespaceVersion::schema_fields_GENERATION, 0)
                ->update([
                    NamespaceVersion::schema_fields_GENERATION => 1,
                    NamespaceVersion::schema_fields_UPDATED_AT => date('Y-m-d H:i:s'),
                ])
                ->fetch();
            self::forgetRequestRows();
        }

        throw new \RuntimeException(__('无法初始化缓存命名空间权威时钟'));
    }

    /**
     * Reconcile every process-known namespace and @clock from the database.
     *
     * @return array{authority_clock:int,generations:array<string,int>}
     */
    public function reconcileProcessSnapshot(): array
    {
        self::bumpRequestVectorMemo();
        $this->ensureAuthorityClock();
        $known = $this->snapshot->knownNamespaces();
        $requested = \array_values(\array_unique(\array_merge(
            [NamespacePath::AUTHORITY_CLOCK],
            $known,
        )));
        $stored = $this->readGenerationValues($requested);
        $authorityClock = \max(1, (int)$stored[NamespacePath::AUTHORITY_CLOCK]);
        $generations = [];
        foreach ($known as $namespace) {
            $generations[$namespace] = \max(0, (int)($stored[$namespace] ?? 0));
        }
        \ksort($generations, \SORT_STRING);
        $this->snapshot->replaceProcessSnapshot($authorityClock, $generations);

        return $this->snapshot->processSnapshot();
    }

    /**
     * Apply an authoritative IPC delta without clearing any cache pool.
     *
     * @param array<string,int> $changes
     * @return array{authority_clock:int,generations:array<string,int>}
     */
    public function applyAuthorityChanges(int $authorityClock, array $changes): array
    {
        self::bumpRequestVectorMemo();
        if ($authorityClock <= 0) {
            throw new \InvalidArgumentException(__('命名空间权威时钟必须为正数'));
        }
        $normalized = [];
        foreach ($changes as $namespace => $generation) {
            if (!\is_string($namespace) || !\is_int($generation) || $generation <= 0) {
                throw new \InvalidArgumentException(__('命名空间 IPC 代际包含无效成员'));
            }
            $canonical = $this->path->canonicalize($namespace);
            $normalized[$canonical] = \max((int)($normalized[$canonical] ?? 0), $generation);
        }
        if ($normalized === []) {
            throw new \InvalidArgumentException(__('命名空间 IPC 代际不能为空'));
        }
        \ksort($normalized, \SORT_STRING);
        $this->snapshot->advance($authorityClock, $normalized);

        return $this->snapshot->processSnapshot();
    }

    public function beginRequestSnapshot(): void
    {
        $this->snapshot->beginRequest();
    }

    public function endRequestSnapshot(): void
    {
        $this->snapshot->endRequest();
    }

    /** @return array{authority_clock:int,generations:array<string,int>} */
    public function processSnapshot(): array
    {
        return $this->snapshot->processSnapshot();
    }

    /**
     * Atomically bump each exact namespace once per owner transaction and then
     * advance @clock. A parent bump invalidates descendants because readers
     * always include every ancestor in their vector.
     *
     * @param list<string> $namespaces
     * @param array<string,callable(int,array<string,int>):void> $committedCallbacks
     *        Named notifications run once after owner commit with its complete
     *        vector; repeated names keep the first callback. Rollback drops them.
     * @return array{authority_clock:int,changes:array<string,int>}
     */
    public function bumpMany(array $namespaces, array $committedCallbacks = []): array
    {
        self::bumpRequestVectorMemo();
        $canonical = $this->path->canonicalizeMany($namespaces);
        $connection = $this->generationModel->getConnection();
        $transactions = $this->transactionCoordinator();

        return $transactions->run(
            $connection,
            function () use ($canonical, $connection, $transactions, $committedCallbacks): array {
                $connectionKey = self::connectionKey($connection);
                $state = self::transactionState($connectionKey);
                $this->registerTransactionCallbacks($connection, $connectionKey, $state, $transactions);
                $state = self::transactionState($connectionKey);

                if ($committedCallbacks !== []) {
                    // Publication callbacks use the final transaction vector,
                    // never the subset returned by an intermediate bump.
                    $state['committed_callbacks'] += $committedCallbacks;
                    self::storeTransactionState($connectionKey, $state);
                }

                $pending = array_values(array_diff($canonical, array_keys($state['changes'])));
                if ($pending !== []) {
                    $readTargets = $pending;
                    if ($state['authority_clock'] === null) {
                        $readTargets[] = NamespacePath::AUTHORITY_CLOCK;
                    }
                    $stored = $this->readStoredRows($readTargets);

                    foreach ($pending as $namespace) {
                        $state['changes'][$namespace] = $this->bumpStoredValue(
                            $namespace,
                            $stored[$namespace] ?? null
                        );
                    }
                    if ($state['authority_clock'] === null) {
                        $state['authority_clock'] = $this->bumpStoredValue(
                            NamespacePath::AUTHORITY_CLOCK,
                            $stored[NamespacePath::AUTHORITY_CLOCK] ?? null
                        );
                    }
                    ksort($state['changes'], SORT_STRING);
                    self::storeTransactionState($connectionKey, $state);
                }

                $changes = [];
                foreach ($canonical as $namespace) {
                    if (isset($state['changes'][$namespace])) {
                        $changes[$namespace] = $state['changes'][$namespace];
                    }
                }
                ksort($changes, SORT_STRING);
                return [
                    'authority_clock' => max(0, (int)($state['authority_clock'] ?? 0)),
                    'changes' => $changes,
                ];
            }
        );
    }

    /** @return array{authority_clock:int,changes:array<string,int>} */
    public function bump(string $namespace): array
    {
        return $this->bumpMany([$namespace]);
    }

    public function clearSnapshot(): void
    {
        self::bumpRequestVectorMemo();
        $this->snapshot->clear();
    }

    /**
     * @return list<string> stored public namespaces, never @clock
     */
    public function listStoredNamespaces(): array
    {
        try {
            $rows = $this->newGenerationModel()
                ->fields(NamespaceVersion::schema_fields_NAMESPACE)
                ->select()
                ->fetchArray();
        } catch (\Throwable $e) {
            if ($this->isGenerationAuthorityTableMissing($e)) {
                return [];
            }
            throw $e;
        }
        $namespaces = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $namespace = \trim((string)($row[NamespaceVersion::schema_fields_NAMESPACE] ?? ''));
            if ($namespace === '' || $namespace === NamespacePath::AUTHORITY_CLOCK) {
                continue;
            }
            $namespaces[] = $namespace;
        }
        $namespaces = \array_values(\array_unique($namespaces));
        \sort($namespaces, \SORT_STRING);

        return $namespaces;
    }

    /**
     * Delete leftover exact namespace rows. @clock is never forgotten.
     *
     * @param list<string> $namespaces
     */
    public function forgetExact(array $namespaces): int
    {
        self::bumpRequestVectorMemo();
        $canonical = [];
        foreach ($namespaces as $namespace) {
            if (!\is_string($namespace) || \trim($namespace) === '') {
                continue;
            }
            if ($namespace === NamespacePath::AUTHORITY_CLOCK) {
                continue;
            }
            $canonical[] = $this->path->canonicalize($namespace);
        }
        $canonical = \array_values(\array_unique($canonical));
        if ($canonical === []) {
            return 0;
        }
        $hashes = [];
        foreach ($canonical as $namespace) {
            $hashes[] = self::hashNamespace($namespace);
        }
        $this->newGenerationModel()
            ->where(NamespaceVersion::schema_fields_HASH, $hashes, 'IN')
            ->delete()
            ->fetch();
        self::forgetRequestRows();
        $this->snapshot->dropNamespaces($canonical);

        return \count($canonical);
    }

    /**
     * @param list<string> $requested public canonical namespaces plus optional @clock
     * @return array<string,int>
     */
    private function readGenerationValues(array $requested): array
    {
        $stored = $this->readStoredRows($requested);
        $values = [];
        foreach ($requested as $namespace) {
            $values[$namespace] = max(0, (int)($stored[$namespace] ?? 0));
        }
        return $values;
    }

    /**
     * @param list<string> $requested public canonical namespaces plus optional @clock
     * @return array<string,int> only rows that exist
     */
    private function readStoredRows(array $requested): array
    {
        if ($requested === []) {
            return [];
        }

        $batched = $this->requestRowsFromBatch($requested);
        if ($batched !== null) {
            return $batched;
        }

        $expectedByHash = [];
        foreach (array_values(array_unique($requested)) as $namespace) {
            if (!is_string($namespace) || $namespace === '') {
                throw new \InvalidArgumentException(__('命名空间代际查询包含无效名称'));
            }
            if ($namespace !== NamespacePath::AUTHORITY_CLOCK) {
                $this->path->canonicalize($namespace);
            }
            $hash = self::hashNamespace($namespace);
            if (isset($expectedByHash[$hash]) && $expectedByHash[$hash] !== $namespace) {
                throw new \RuntimeException(__('缓存命名空间发生 SHA-256 碰撞'));
            }
            $expectedByHash[$hash] = $namespace;
        }

        try {
            $rows = $this->newGenerationModel()
                ->fields(implode(',', [
                    NamespaceVersion::schema_fields_HASH,
                    NamespaceVersion::schema_fields_NAMESPACE,
                    NamespaceVersion::schema_fields_GENERATION,
                ]))
                ->where(NamespaceVersion::schema_fields_HASH, array_keys($expectedByHash), 'IN')
                ->select()
                ->fetchArray();
        } catch (\Throwable $e) {
            // Fresh install / setup:upgrade：代际表尚未建时 Phrase/CLI 文案会先触达此处。
            // 缺表按「尚无代际行」软退，避免一键安装在建表前因 i18n 缓存查询炸掉。
            if ($this->isGenerationAuthorityTableMissing($e)) {
                return [];
            }
            throw $e;
        }

        $stored = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $hash = (string)($row[NamespaceVersion::schema_fields_HASH] ?? '');
            $namespace = (string)($row[NamespaceVersion::schema_fields_NAMESPACE] ?? '');
            $expected = $expectedByHash[$hash] ?? null;
            if ($expected === null || !hash_equals($hash, self::hashNamespace($namespace)) || $expected !== $namespace) {
                throw new \RuntimeException(__('缓存命名空间哈希与完整名称不一致'));
            }
            $generation = (int)($row[NamespaceVersion::schema_fields_GENERATION] ?? -1);
            if ($generation < 0) {
                throw new \RuntimeException(__('缓存命名空间代际不能为负数'));
            }
            $stored[$namespace] = $generation;
        }
        return $stored;
    }

    /**
     * 每请求整表批读的行过滤：complete 备忘命中时返回请求子集（缺失=不存在），
     * 否则 null 让调用方走原有按需查询。
     *
     * @param list<string> $requested
     * @return array<string,int>|null
     */
    private function requestRowsFromBatch(array $requested): ?array
    {
        if (!self::hasRequestIdentity()) {
            return null;
        }
        // 事务内本进程可能已有未提交代次写：整表批读不能作为读后写的权威。
        if (TransactionContext::activeTransactionConnectionCount() > 0) {
            return null;
        }
        $memo = RequestContext::get(self::REQUEST_ROWS_KEY);
        if (!\is_array($memo) || ($memo['generation'] ?? null) !== self::requestVectorMemoGeneration()) {
            $memo = $this->loadWholeAuthorityRowsForRequest();
        }
        if (!\is_array($memo) || ($memo['complete'] ?? false) !== true) {
            return null;
        }
        $rows = \is_array($memo['rows'] ?? null) ? $memo['rows'] : [];
        $result = [];
        foreach (\array_values(\array_unique($requested)) as $namespace) {
            if (\is_string($namespace) && isset($rows[$namespace])) {
                $result[$namespace] = (int)$rows[$namespace];
            }
        }

        return $result;
    }

    /**
     * 一次 `SELECT namespace_hash, namespace, generation` 装入整表并记忆到请求上下文。
     * 行校验不通过 / 超过硬顶时 complete=false：只省掉后续重复整读，不冒充完整。
     *
     * @return array{generation:int,complete:bool,rows:array<string,int>}|null
     */
    private function loadWholeAuthorityRowsForRequest(): ?array
    {
        $generation = self::requestVectorMemoGeneration();
        try {
            $rows = $this->newGenerationModel()
                ->fields(implode(',', [
                    NamespaceVersion::schema_fields_HASH,
                    NamespaceVersion::schema_fields_NAMESPACE,
                    NamespaceVersion::schema_fields_GENERATION,
                ]))
                ->limit(self::REQUEST_ROWS_MAX + 1)
                ->select()
                ->fetchArray();
        } catch (\Throwable $e) {
            if (!$this->isGenerationAuthorityTableMissing($e)) {
                // 查询失败不钉负缓存：下次读取重试。
                return null;
            }
            $rows = [];
        }

        $byNamespace = [];
        $valid = true;
        foreach ((array)$rows as $row) {
            if (!\is_array($row)) {
                $valid = false;
                break;
            }
            $hash = (string)($row[NamespaceVersion::schema_fields_HASH] ?? '');
            $namespace = (string)($row[NamespaceVersion::schema_fields_NAMESPACE] ?? '');
            $generationValue = $row[NamespaceVersion::schema_fields_GENERATION] ?? null;
            if ($namespace === ''
                || !\hash_equals($hash, self::hashNamespace($namespace))
                || !\is_numeric($generationValue)
                || (int)$generationValue < 0
            ) {
                $valid = false;
                break;
            }
            $byNamespace[$namespace] = (int)$generationValue;
        }

        $memo = [
            'generation' => $generation,
            'complete' => $valid && \count((array)$rows) <= self::REQUEST_ROWS_MAX,
            'rows' => $byNamespace,
        ];
        RequestContext::set(self::REQUEST_ROWS_KEY, $memo);

        return $memo;
    }

    /** 本进程写入权威表后作废请求批读备忘（读后写可见）。 */
    private static function forgetRequestRows(): void
    {
        if (self::hasRequestIdentity()) {
            RequestContext::remove(self::REQUEST_ROWS_KEY);
        }
    }


    /**
     * Detect missing `weline_cache_namespace_version` across PG/MySQL/SQLite.
     * Walks the throwable chain so wrapped Query/PDO errors still match.
     */
    private function isGenerationAuthorityTableMissing(\Throwable $cause): bool
    {
        for ($current = $cause; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();
            $sqlState = '';
            $driverCode = null;
            if ($current instanceof \PDOException) {
                $sqlState = (string)($current->errorInfo[0] ?? $current->getCode());
                $driverCode = $current->errorInfo[1] ?? null;
            }
            if ($sqlState === '42P01'
                || $driverCode === 1146
                || $driverCode === '1146'
                || \str_contains($message, '42P01')
                || \str_contains($message, 'Undefined table')
                || \str_contains($message, 'Base table or view not found')
                || \str_contains($message, 'no such table')
                || (
                    (
                        \str_contains($message, 'weline_cache_namespace_version')
                        || \str_contains($message, NamespaceVersion::schema_table)
                    )
                    && (
                        \str_contains($message, 'does not exist')
                        || \str_contains($message, "doesn't exist")
                        || \str_contains($message, '不存在')
                    )
                )
            ) {
                return true;
            }
        }

        return false;
    }

    private function bumpStoredValue(string $namespace, ?int $expected): int
    {
        for ($attempt = 1; $attempt <= self::MAX_CAS_ATTEMPTS; $attempt++) {
            if ($expected === null) {
                // Cross-database conflict-safe seed: insert generation 0, or
                // update only the timestamp when another writer seeded first.
                // Every caller still performs its own guarded +1 CAS below.
                $this->newGenerationModel()
                    ->insert(
                        [
                            NamespaceVersion::schema_fields_HASH => self::hashNamespace($namespace),
                            NamespaceVersion::schema_fields_NAMESPACE => $namespace,
                            NamespaceVersion::schema_fields_GENERATION => 0,
                            NamespaceVersion::schema_fields_UPDATED_AT => date('Y-m-d H:i:s'),
                        ],
                        [NamespaceVersion::schema_fields_HASH],
                        NamespaceVersion::schema_fields_UPDATED_AT
                    )
                    ->fetch();

                $seeded = $this->readStoredRows([$namespace]);
                if (isset($seeded[$namespace])) {
                    $expected = $seeded[$namespace];
                } else {
                    continue;
                }
            }

            if ($expected >= PHP_INT_MAX) {
                throw new \OverflowException(__('缓存命名空间代际已达到 64 位整数上限'));
            }
            $next = $expected + 1;
            $update = $this->newGenerationModel();
            $update->where(NamespaceVersion::schema_fields_HASH, self::hashNamespace($namespace))
                ->where(NamespaceVersion::schema_fields_NAMESPACE, $namespace)
                ->where(NamespaceVersion::schema_fields_GENERATION, $expected);
            $updated = $update->getQuery()
                ->update([
                    NamespaceVersion::schema_fields_GENERATION => $next,
                    NamespaceVersion::schema_fields_UPDATED_AT => date('Y-m-d H:i:s'),
                ])
                ->fetch();
            if ($this->casUpdatedOneRow($updated)) {
                return $next;
            }

            // Generations never decrease. Orphan leftover rows may be forgotten
        // via forgetExact(); live authority rows are not deleted here. Advancing
            // the expected value avoids a stale repeatable-read snapshot after
            // another transaction wins the CAS (notably MySQL/InnoDB).
            $expected = $next;
        }

        throw new \RuntimeException(
            __('缓存命名空间 %{1} 在 %{2} 次 CAS 后仍有并发冲突', [$namespace, self::MAX_CAS_ATTEMPTS])
        );
    }

    private function casUpdatedOneRow(mixed $result): bool
    {
        if ($result === true || (is_int($result) && $result === 1)) {
            return true;
        }
        if (is_int($result) && $result > 1) {
            throw new \RuntimeException(__('缓存命名空间 CAS 意外更新了多行'));
        }

        $connection = $this->generationModel->getConnection();
        $connector = $connection->getConnector();
        $databaseType = strtolower((string)$connector->getConfigProvider()->getDbType());
        if ($databaseType !== 'sqlite') {
            return false;
        }

        // SQLite's query adapter currently turns an UPDATE result set into
        // `(bool) []`, so a successful guarded write is reported as false.
        // `changes()` is connection-local and must be read immediately after
        // the CAS statement, before any other statement runs on this connector.
        $rows = $connector->query('SELECT changes() AS affected_rows')->fetch();
        $affected = is_array($rows)
            && isset($rows[0])
            && is_array($rows[0])
            && array_key_exists('affected_rows', $rows[0])
            ? $rows[0]['affected_rows']
            : null;
        if (!(is_int($affected)
            || (is_string($affected) && preg_match('/^(?:0|[1-9][0-9]*)$/D', $affected) === 1))) {
            throw new \RuntimeException(__('无法确认 SQLite 缓存命名空间 CAS 影响行数'));
        }
        $affected = (int)$affected;
        if ($affected > 1) {
            throw new \RuntimeException(__('缓存命名空间 CAS 意外更新了多行'));
        }

        return $affected === 1;
    }

    /**
     * @param array{authority_clock:?int,changes:array<string,int>,committed_callbacks:array<string,callable>,callbacks_registered:bool} $state
     */
    private function registerTransactionCallbacks(
        ConnectionFactory $connection,
        string $connectionKey,
        array $state,
        TransactionCoordinatorInterface $transactions,
    ): void {
        if ($state['callbacks_registered']) {
            return;
        }
        $state['callbacks_registered'] = true;
        self::storeTransactionState($connectionKey, $state);

        $transactions->afterRollback(
            $connection,
            'cache_namespace_generation_state',
            static function () use ($connectionKey): void {
                self::forgetTransactionState($connectionKey);
            }
        );
        $snapshot = $this->snapshot;
        $transactions->afterCommit(
            $connection,
            'cache_namespace_generation_snapshot',
            static function () use ($connectionKey, $snapshot): void {
                $committed = self::transactionState($connectionKey);
                self::forgetTransactionState($connectionKey);
                if ($committed['authority_clock'] !== null && $committed['changes'] !== []) {
                    $snapshot->advance($committed['authority_clock'], $committed['changes']);
                    foreach ($committed['committed_callbacks'] as $callback) {
                        $callback($committed['authority_clock'], $committed['changes']);
                    }
                }
            }
        );
    }

    private function newGenerationModel(): NamespaceVersion
    {
        $model = clone $this->generationModel;
        return $model->clearData()->clearQuery();
    }

    private function transactionCoordinator(): TransactionCoordinatorInterface
    {
        if ($this->transactions === null) {
            $this->transactions = ObjectManager::getInstance(TransactionCoordinator::class);
        }
        return $this->transactions;
    }

    private static function hashNamespace(string $namespace): string
    {
        return hash('sha256', $namespace);
    }

    private static function connectionKey(ConnectionFactory $connection): string
    {
        return TransactionContext::logicalConnectionKey($connection->getConnector());
    }

    /** @return array{authority_clock:?int,changes:array<string,int>,committed_callbacks:array<string,callable>,callbacks_registered:bool} */
    private static function transactionState(string $connectionKey): array
    {
        $all = RequestContext::get(self::TRANSACTION_STATE_KEY, []);
        $state = is_array($all) ? ($all[$connectionKey] ?? []) : [];
        $changes = is_array($state['changes'] ?? null) ? $state['changes'] : [];
        return [
            'authority_clock' => isset($state['authority_clock']) && is_int($state['authority_clock'])
                ? $state['authority_clock']
                : null,
            'changes' => $changes,
            'committed_callbacks' => is_array($state['committed_callbacks'] ?? null)
                ? $state['committed_callbacks']
                : [],
            'callbacks_registered' => (bool)($state['callbacks_registered'] ?? false),
        ];
    }

    /** @param array{authority_clock:?int,changes:array<string,int>,committed_callbacks:array<string,callable>,callbacks_registered:bool} $state */
    private static function storeTransactionState(string $connectionKey, array $state): void
    {
        $all = RequestContext::get(self::TRANSACTION_STATE_KEY, []);
        $all = is_array($all) ? $all : [];
        $all[$connectionKey] = $state;
        RequestContext::set(self::TRANSACTION_STATE_KEY, $all);
    }

    private static function forgetTransactionState(string $connectionKey): void
    {
        $all = RequestContext::get(self::TRANSACTION_STATE_KEY, []);
        if (!is_array($all)) {
            return;
        }
        unset($all[$connectionKey]);
        if ($all === []) {
            RequestContext::remove(self::TRANSACTION_STATE_KEY);
            return;
        }
        RequestContext::set(self::TRANSACTION_STATE_KEY, $all);
    }
}
