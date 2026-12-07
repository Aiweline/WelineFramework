<?php

declare(strict_types=1);

namespace Weline\I18n\Service;

use Weline\Framework\Database\ConnectionFactory;
use Weline\I18n\Model\Dictionary as WordDictionary;
use Weline\I18n\Model\Locale\Dictionary as LocaleDictionary;

/**
 * 全量 collect 入库打完当前批次后：短语词 collect_batch != 当前批次（含 0 未标记）视为旧词，
 * 按原词删 base + 全部语种行。排除 @meta::（本轮不打标；meta 生命周期另议）。
 * 不扫 locale DISTINCT 孤儿。当前批次触达过少时拒删。
 */
final class DictionaryStaleWordPruneService
{
    public const META_PREFIX = '@meta::';

    private const DELETE_BATCH = 200;
    private const STALE_FETCH_BATCH = 500;

    public function __construct(
        private readonly LocaleDictionary $localeDictionary,
        private readonly WordDictionary $wordDictionary,
    ) {
    }

    /**
     * @return array{
     *   applied: bool,
     *   aborted_reason: string,
     *   alive: int,
     *   phrase_base: int,
     *   stale_words: int,
     *   deleted_base: int,
     *   deleted_locale: int,
     *   current_batch: int
     * }
     */
    public function pruneNotCurrentBatch(int $currentBatch, bool $apply = true): array
    {
        $currentBatch = max(0, $currentBatch);
        if ($currentBatch < 1) {
            return $this->result(false, 'invalid_current_batch', 0, 0, 0, 0, 0, $currentBatch);
        }

        $baseConn = $this->wordDictionary->getConnection();
        $localeConn = $this->localeDictionary->getConnection();
        $baseTable = $this->wordDictionary->getTable();
        $localeTable = $this->localeDictionary->getTable();
        $batchCol = WordDictionary::schema_fields_COLLECT_BATCH;

        $phraseBaseCount = $this->countPhraseBase($baseConn, $baseTable);
        $aliveCount = $this->countPhraseWithBatch($baseConn, $baseTable, $batchCol, $currentBatch);
        $minAlive = max(500, (int)floor($phraseBaseCount * 0.5));
        if ($aliveCount < $minAlive) {
            return $this->result(
                false,
                'alive_too_small:' . $aliveCount . '<' . $minAlive,
                $aliveCount,
                $phraseBaseCount,
                0,
                0,
                0,
                $currentBatch,
            );
        }

        $stale = $this->collectStaleWordsNotBatch($baseConn, $baseTable, $batchCol, $currentBatch);
        $staleCount = count($stale);
        if ($staleCount === 0 || !$apply) {
            return $this->result(
                false,
                $apply ? '' : 'dry_run_or_disabled',
                $aliveCount,
                $phraseBaseCount,
                $staleCount,
                0,
                0,
                $currentBatch,
            );
        }

        // D-FW-42 第一刀：任一语种有非空译文（trim 后非空——空串/纯空白不算资产）
        // 的 stale 键跳过不删。原行为把译文连同非本批词一起删除，是数据毁灭性
        // 行为：漂移孤儿至少译文还在只是键不命中，prune 灭失是连尸体都不留，
        // is_ai=0 亲笔译文灭失尤甚。
        [$deletable, $preservedCount] = $this->splitStaleByTranslatedPresence($localeConn, $localeTable, $stale);

        $deletedLocale = 0;
        $deletedBase = 0;
        $localeCodes = $this->listLocaleCodes($localeConn, $localeTable);
        foreach (array_chunk($deletable, self::DELETE_BATCH) as $chunk) {
            $deletedLocale += $this->deleteLocaleWordsByMd5($localeConn, $localeTable, $chunk, $localeCodes);
            $deletedBase += $this->deleteWords($baseConn, $baseTable, $chunk);
        }

        return $this->result(
            true,
            '',
            $aliveCount,
            $phraseBaseCount,
            $staleCount,
            $deletedBase,
            $deletedLocale,
            $currentBatch,
            $preservedCount,
        );
    }

    /**
     * @return list<string>
     */
    private function collectStaleWordsNotBatch(
        ConnectionFactory $baseConn,
        string $baseTable,
        string $batchCol,
        int $currentBatch,
    ): array {
        $stale = [];
        $pdo = $baseConn->getConnector()->getWrappedConnection()->getPdo();
        $metaLike = $pdo->quote(self::META_PREFIX . '%');
        $sql = "SELECT word FROM {$baseTable}"
            . " WHERE {$batchCol} <> ?"
            . " AND word NOT LIKE {$metaLike}"
            . ' ORDER BY word'
            . ' LIMIT ' . self::STALE_FETCH_BATCH;
        $stmt = $pdo->prepare($sql);
        $lastWord = '';
        while (true) {
            if ($lastWord === '') {
                $stmt->execute([$currentBatch]);
            } else {
                $paged = $pdo->prepare(
                    "SELECT word FROM {$baseTable}"
                    . " WHERE {$batchCol} <> ?"
                    . " AND word NOT LIKE {$metaLike}"
                    . ' AND word > ?'
                    . ' ORDER BY word'
                    . ' LIMIT ' . self::STALE_FETCH_BATCH
                );
                $paged->execute([$currentBatch, $lastWord]);
                $stmt = $paged;
            }
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $word = (string)($row['word'] ?? '');
                if ($word === '') {
                    continue;
                }
                $stale[] = $word;
                $lastWord = $word;
            }
            if (count($rows) < self::STALE_FETCH_BATCH) {
                break;
            }
        }

        return $stale;
    }

    private function countPhraseWithBatch(
        ConnectionFactory $conn,
        string $table,
        string $batchCol,
        int $batch,
    ): int {
        $pdo = $conn->getConnector()->getWrappedConnection()->getPdo();
        $sql = "SELECT COUNT(*) FROM {$table} WHERE {$batchCol} = ?"
            . ' AND word NOT LIKE ' . $pdo->quote(self::META_PREFIX . '%');
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$batch]);

        return (int)$stmt->fetchColumn();
    }

    private function countPhraseBase(ConnectionFactory $conn, string $table): int
    {
        $pdo = $conn->getConnector()->getWrappedConnection()->getPdo();
        $sql = "SELECT COUNT(*) FROM {$table} WHERE word NOT LIKE "
            . $pdo->quote(self::META_PREFIX . '%');

        return (int)$pdo->query($sql)->fetchColumn();
    }

    /**
     * @param list<string> $words
     */
    private function deleteWords(ConnectionFactory $conn, string $table, array $words): int
    {
        if ($words === []) {
            return 0;
        }
        $pdo = $conn->getConnector()->getWrappedConnection()->getPdo();
        $placeholders = implode(',', array_fill(0, count($words), '?'));
        // base 表 word 为 varchar PK，允许 word IN。
        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE word IN ({$placeholders})");
        $stmt->execute(array_values($words));

        return $stmt->rowCount();
    }

    /**
     * locale 表只按 md5 PK 删；禁止 TEXT word IN。
     *
     * @param list<string> $words
     * @param list<string> $localeCodes
     */
    private function deleteLocaleWordsByMd5(
        ConnectionFactory $conn,
        string $table,
        array $words,
        array $localeCodes,
    ): int {
        if ($words === [] || $localeCodes === []) {
            return 0;
        }
        $fingerprints = [];
        foreach ($words as $word) {
            foreach ($localeCodes as $localeCode) {
                $fingerprints[] = LocaleDictionary::generateMd5((string)$word, (string)$localeCode);
            }
        }
        $pdo = $conn->getConnector()->getWrappedConnection()->getPdo();
        $deleted = 0;
        foreach (array_chunk($fingerprints, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $pdo->prepare("DELETE FROM {$table} WHERE md5 IN ({$placeholders})");
            $stmt->execute(array_values($chunk));
            $deleted += $stmt->rowCount();
        }

        return $deleted;
    }

    /**
     * @return list<string>
     */
    private function listLocaleCodes(ConnectionFactory $conn, string $table): array
    {
        $pdo = $conn->getConnector()->getWrappedConnection()->getPdo();
        $rows = $pdo->query("SELECT DISTINCT locale_code FROM {$table}")->fetchAll(\PDO::FETCH_COLUMN);
        $codes = [];
        foreach ((array)$rows as $code) {
            $code = trim((string)$code);
            if ($code !== '') {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * @return array{
     *   applied: bool,
     *   aborted_reason: string,
     *   alive: int,
     *   phrase_base: int,
     *   stale_words: int,
     *   deleted_base: int,
     *   deleted_locale: int,
     *   current_batch: int
     * }
     */
    /**
     * 按「任一语种是否有非空译文」把 stale 键分为可删/保留两袋。
     * trim 后非空才算译文资产——空串/纯空白行不算（locale 表可能残留导出空行）。
     *
     * @param list<string> $stale
     * @return array{0: list<string>, 1: int} [可删键, 保留计数]
     */
    private function splitStaleByTranslatedPresence(
        ConnectionFactory $localeConn,
        string $localeTable,
        array $stale,
    ): array {
        if ($stale === []) {
            return [[], 0];
        }
        $pdo = $localeConn->getConnector()->getWrappedConnection()->getPdo();
        $translated = [];
        foreach (array_chunk($stale, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            // 一条 GROUP BY 判有粮：TRIM(translate) <> '' 的行存在即保留。
            $stmt = $pdo->prepare(
                "SELECT word FROM {$localeTable}"
                . " WHERE word IN ({$placeholders})"
                . " AND TRIM(translate) <> ''"
                . ' GROUP BY word'
            );
            $stmt->execute(array_values($chunk));
            foreach ((array)$stmt->fetchAll(\PDO::FETCH_COLUMN) as $word) {
                $translated[(string)$word] = true;
            }
        }

        $deletable = [];
        $preserved = 0;
        foreach ($stale as $word) {
            if (isset($translated[$word])) {
                ++$preserved;
                continue;
            }
            $deletable[] = $word;
        }

        return [$deletable, $preserved];
    }

    private function result(
        bool $applied,
        string $abortedReason,
        int $alive,
        int $phraseBase,
        int $staleWords,
        int $deletedBase,
        int $deletedLocale,
        int $currentBatch,
        int $preservedTranslated = 0,
    ): array {
        return [
            'applied' => $applied,
            'aborted_reason' => $abortedReason,
            'alive' => $alive,
            'phrase_base' => $phraseBase,
            'stale_words' => $staleWords,
            'deleted_base' => $deletedBase,
            'deleted_locale' => $deletedLocale,
            'preserved_translated' => $preservedTranslated,
            'current_batch' => $currentBatch,
        ];
    }
}
