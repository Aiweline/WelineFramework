<?php

declare(strict_types=1);

namespace Weline\I18n\Service;

use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Database\ConnectionFactory;
use Weline\Framework\Database\Transaction\TransactionCoordinatorInterface;
use Weline\Framework\Event\ResourceChange\ResourceChange;
use Weline\Framework\Event\ResourceChange\ResourceChangeFactory;
use Weline\Framework\Event\ResourceChange\ResourceRevisionService;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Phrase\DictionaryCacheNamespace;
use Weline\I18n\Model\Locale\Dictionary as LocaleDictionary;

final class I18nResourceChangePublisher
{
    public function __construct(
        private readonly LocaleDictionary $dictionary,
        private readonly ResourceRevisionService $revisions,
        private readonly ResourceChangeFactory $changes,
        private readonly NamespacePath $namespacePath,
    ) {
    }

    public function connection(): ConnectionFactory
    {
        return $this->dictionary->getConnection();
    }

    /**
     * @param array<string,mixed> $payload
     * @param ?string $persistedLocale Actual target from the persistence owner;
     *        leave null for legacy actions whose request payload is not authority.
     */
    public function publishAction(string $action, array $payload, ?string $persistedLocale = null): ResourceChange
    {
        $transactions = ObjectManager::getInstance(TransactionCoordinatorInterface::class);
        $connection = $this->connection();
        // Join an already-open lifecycle transaction instead of opening a second
        // coordinator run on the same logical connection (parallel-txn LogicException).
        if ($transactions->isActive($connection)) {
            return $this->publishInTransaction($action, $payload, null, $persistedLocale);
        }

        return $transactions->run(
            $connection,
            fn(): ResourceChange => $this->publishInTransaction($action, $payload, null, $persistedLocale),
        );
    }

    /**
     * 同语言文件投影复用资源修订行锁。读取词典、替换文件、changed 必须在锁内完成。
     *
     * @param callable():array<string,mixed> $publishFile
     * @param callable():void $restoreFile
     */
    public function publishLocaleFile(string $localeCode, callable $publishFile, callable $restoreFile): bool
    {
        $transactions = ObjectManager::getInstance(TransactionCoordinatorInterface::class);
        $connection = $this->connection();
        if ($transactions->isActive($connection)) {
            throw new \LogicException('i18n_file_publication_requires_committed_dictionary');
        }
        return $transactions->run($connection, function () use ($localeCode, $publishFile, $restoreFile, $connection, $transactions): bool {
            // 先锁行不推进版本；内容相同则 no-op（不写盘、不 bump revision、不广播）。
            $this->revisions->lockForUpdate('i18n_pack', $localeCode);
            try {
                $payload = $publishFile();
                $payload['locale_code'] = $localeCode;
                if (($payload['unchanged'] ?? false) === true) {
                    return true;
                }
                $revision = $this->revisions->next('i18n_pack', $localeCode);

                // D-FW-37：代次 bump 内建于发布事务——修复前 bump 只挂在
                // ResourceChanged async observer 链上（异步消费滞后/积压/不可用时
                // 验证链无变化可感知；直 SQL 波次 republish 后必须手动 bump 补链，
                // b3w11 定罪一）。同步提交与文件原子发布同事务：回滚则代次写一并
                // 回滚，绝不出现「文件回滚但代次已 bump」的撕裂。fail-closed 口径：
                // 代次权威与发布共用同一逻辑连接（assertConnectionAffinity），bump
                // 失败即发布失败——事务内任何语句异常都会被协调器标记 rollback-only
                // （PG 服务端更是直接中止整事务），「事务内 fail-open」在框架语义下
                // 不存在；且代次通道故障时发布 DML 同样必死，fail-open 无幸存场景。
                // 命名空间集与 observer affectedNamespaces 同计算（translationNamespaces
                // 对 i18n_pack+locale 是恒等映射）——content+叶双 bump 与军规口径一致。
                // 广播经 afterCommit 注册（committed 语义，替代 async observer 的
                // committed 回调）；事件 after 袋打 namespaces_committed 标记，
                // observer 侧据此去重，不双 bump。
                $bumpResult = $this->bumpNamespacesInTransaction(
                    $this->translationNamespaces('i18n_pack', $localeCode),
                    $connection,
                    $transactions,
                );
                $this->publishInTransaction('dictionary-file-publish', $payload, $revision, $localeCode, $bumpResult !== null);
                return true;
            } catch (\Throwable $failure) {
                // 先恢复文件再让事务协调器回滚，避免释放行锁后覆盖后继发布者。
                try {
                    $restoreFile();
                } catch (\Throwable $restoreFailure) {
                    throw new \RuntimeException(
                        'i18n_locale_file_restore_failed: ' . $restoreFailure->getMessage(),
                        0,
                        $failure,
                    );
                }
                throw $failure;
            }
        });
    }

    /**
     * D-FW-37：在发布事务内同步 bump 命名空间代次并注册提交后广播。
     * fail-closed：bump 失败向外抛——回滚连同文件写/修订写一并撤销，原子不撕裂。
     *
     * @param list<string> $namespaces
     * @return array{authority_clock:int,changes:array<string,int>}|null null=无命名空间可 bump（理论不可达）
     */
    private function bumpNamespacesInTransaction(
        array $namespaces,
        ConnectionFactory $connection,
        TransactionCoordinatorInterface $transactions,
    ): ?array {
        if ($namespaces === []) {
            return null;
        }
        $repository = ObjectManager::getInstance(\Weline\Framework\Cache\Namespace\NamespaceGenerationRepository::class);
        $repository->assertConnectionAffinity($connection);
        $result = $repository->bumpMany($namespaces);
        $authorityClock = (int)($result['authority_clock'] ?? 0);
        $changes = (array)($result['changes'] ?? []);
        if ($changes === []) {
            return null;
        }
        // 广播必须是 committed 语义：挂到本事务 afterCommit，提交失败/回滚不广播。
        $transactions->afterCommit(
            $connection,
            'i18n.namespace_broadcast.' . implode(',', array_keys($changes)),
            static function () use ($authorityClock, $changes): void {
                try {
                    ObjectManager::getInstance(RuntimeCacheBroadcaster::class)
                        ->broadcastCommitted($authorityClock, $changes);
                } catch (\Throwable) {
                    // best-effort 推送：懒验证（@clock 重读）是权威兜底。
                }
            },
        );
        return $result;
    }

    /** @param array<string,mixed> $payload */
    private function publishInTransaction(
        string $action,
        array $payload,
        ?int $revision = null,
        ?string $persistedLocale = null,
        bool $namespacesCommitted = false,
    ): ResourceChange {
        if ($persistedLocale !== null) {
            $payload['locale_code'] = $persistedLocale;
        }
        [$resourceType, $resourceId] = $this->identity($action, $payload);
        $locale = $this->locale($payload);
        $summary = [
            'action' => $action,
            'locale' => $locale,
            'word_sha256' => isset($payload['word'])
                ? hash('sha256', (string)$payload['word'])
                : '',
            'item_count' => $this->itemCount($payload),
            'payload_keys' => $this->safePayloadKeys($payload),
        ];
        if ($action === 'dictionary-file-publish') {
            $summary['content_sha256'] = (string)($payload['content_sha256'] ?? '');
            // D-FW-37：代次已在发布事务内同步提交时置真——observer 据此去重不双 bump。
            // 标记放 after 摘要袋而非 impact：impact 是封闭 schema（factory 归一化白名单
            // + ResourceChange::fromArray assertObjectKeys 校验），after 是开放元数据袋
            // （action/locale/content_sha256 同例），加键不改事件契约。
            $summary['namespaces_committed'] = $namespacesCommitted;
        }
        $revision ??= $this->revisions->next($resourceType, $resourceId);
        $change = $this->changes->create(
            resourceType: $resourceType,
            resourceId: $resourceId,
            action: 'upsert',
            revision: $revision,
            websiteId: 0,
            websiteCode: 'default',
            before: [],
            after: $summary,
            changedFields: $summary['payload_keys'],
            impact: [
                'namespaces' => $this->translationNamespaces($resourceType, $persistedLocale),
            ],
            origin: ['entry' => 'i18n.admin.' . $action],
        );
        w_changed($change);
        return $change;
    }

    /** @return list<string> */
    private function translationNamespaces(string $resourceType, ?string $persistedLocale): array
    {
        $root = DictionaryCacheNamespace::NAMESPACE;
        if ($persistedLocale === null || !in_array($resourceType, ['i18n_dictionary', 'i18n_pack'], true)) {
            return [$root];
        }
        $paths = DictionaryCacheNamespace::namespacePaths([$persistedLocale]);
        if (in_array($root, $paths, true)
            || in_array(DictionaryCacheNamespace::CONTENT_NAMESPACE, $paths, true)) {
            return [$root];
        }
        return [DictionaryCacheNamespace::CONTENT_NAMESPACE, ...$paths];
    }

    /** @param array<string,mixed> $payload @return array{0:string,1:string} */
    private function identity(string $action, array $payload): array
    {
        $locale = $this->locale($payload);
        if (str_starts_with($action, 'country-')) {
            return ['i18n_country', $this->codeOrBatch($payload, 'code', $action)];
        }
        if (str_starts_with($action, 'locale-') || str_starts_with($action, 'localization-')) {
            return ['i18n_locale', $this->codeOrBatch($payload, 'code', $action)];
        }
        if (in_array($action, [
            'dictionary-import',
            'dictionary-clear-locale',
            'dictionary-clear-all',
            'dictionary-collect',
            'ai-export-modules',
            'dictionary-file-publish',
        ], true)) {
            return ['i18n_pack', $locale];
        }
        $word = (string)($payload['word'] ?? $payload['md5'] ?? 'batch');
        return ['i18n_dictionary', $locale . '|' . hash('sha256', $word)];
    }

    /** @param array<string,mixed> $payload */
    private function locale(array $payload): string
    {
        $locale = trim((string)($payload['locale_code'] ?? $payload['locale'] ?? $payload['target_code'] ?? 'default'));
        return $locale !== '' ? str_replace('-', '_', $locale) : 'default';
    }

    /** @param array<string,mixed> $payload */
    private function codeOrBatch(array $payload, string $key, string $action): string
    {
        $code = trim((string)($payload[$key] ?? $payload['locale_code'] ?? ''));
        if ($code !== '') {
            return $code;
        }
        return 'batch:' . hash('sha256', $action . '|' . json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string,mixed> $payload */
    private function itemCount(array $payload): int
    {
        foreach (['items', 'codes', 'words', 'modules'] as $key) {
            if (is_array($payload[$key] ?? null)) {
                return count($payload[$key]);
            }
        }
        return 1;
    }

    /** @param array<string,mixed> $payload @return list<string> */
    private function safePayloadKeys(array $payload): array
    {
        $blocked = ['password', 'secret', 'token', 'api_key', 'translate', 'translation', 'content', 'csv_content'];
        $keys = [];
        foreach (array_keys($payload) as $key) {
            $key = strtolower(trim((string)$key));
            if ($key !== '' && !in_array($key, $blocked, true)) {
                $keys[$key] = $key;
            }
        }
        $keys = array_values($keys);
        sort($keys, SORT_STRING);
        return $keys === [] ? ['action'] : $keys;
    }
}
