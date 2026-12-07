<?php
declare(strict_types=1);

namespace Weline\I18n\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Database\Transaction\TransactionCoordinatorInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\I18n\Model\Dictionary as WordDictionary;
use Weline\I18n\Model\Locale\Dictionary as LocaleDictionary;

/**
 * 系统词典 → generated/language/{locale}.{shared|frontend|backend}.php 唯一写出入口。
 * 三袋互斥：一词只进一区。
 *
 * BUG-253（2026-12-02 立法）：{locale}.php legacy union 并集袋全退役——运行时读路径
 * 数学上全死（persistent worker 硬禁整袋、loader legacy 回退在原子发布下不可达），
 * 唯一活用途（mtime 版本指纹+locale 发现 glob）已迁移到 shared 袋；每次发布无差别
 * 重写 199MB 磁盘 I/O+翻倍构建内存是纯死重。
 *
 * 稀表契约：袋内容 = 模块 CSV 基线 ∪ locale 稀覆盖（DB 后写优先）；
 * 禁止仅依赖整语种 DB 快照。
 */
class AiTranslationPublisher
{
    public function __construct(
        private readonly LocaleDictionary $localeDictionary
    ) {
    }

    /**
     * 返回值语义（D-FW-20 契约）：true ≠ 袋已导出完成。
     * 事务内调用时仅注册 afterCommit 导出即返回 true——真正的导出结果只能在
     * database_transaction 日志（transaction_after_commit_callback_failed，含
     * 回调 key i18n.publish_locale.{locale}）中观察；需要确认落盘的调用方必须
     * 事务外调用或自行做袋级核验。
     *
     * @param array<string, string>|null $areaByWord word => area；批量 republish 时由调用方一次加载传入
     */
    public function publishLocale(string $localeCode, ?array $areaByWord = null): bool
    {
        $localeCode = trim(str_replace('-', '_', $localeCode));
        if ($localeCode === '') {
            return false;
        }

        $transactions = ObjectManager::getInstance(TransactionCoordinatorInterface::class);
        $connection = $this->localeDictionary->getConnection();
        if ($transactions->isActive($connection)) {
            $transactions->afterCommit($connection, 'i18n.publish_locale.' . $localeCode, function () use ($localeCode, $areaByWord): void {
                if (!$this->publishCommittedLocale($localeCode, $areaByWord)) {
                    throw new \RuntimeException('i18n_locale_file_publish_failed');
                }
            });
            return true;
        }

        return $this->publishCommittedLocale($localeCode, $areaByWord);
    }

    /**
     * 批量导出：area 映射只加载一次。
     *
     * @param list<string> $localeCodes
     * @param array<string, string>|null $areaByWord
     * @return array{published: int, unchanged: int, failed: int}
     */
    public function publishLocales(array $localeCodes, ?array $areaByWord = null): array
    {
        $areaByWord ??= $this->loadBaseWordAreas();
        $published = 0;
        $unchanged = 0;
        $failed = 0;
        foreach ($localeCodes as $localeCode) {
            $localeCode = trim(str_replace('-', '_', (string)$localeCode));
            if ($localeCode === '') {
                continue;
            }
            try {
                $before = $this->localeFileFingerprint($localeCode);
                $ok = $this->publishLocale($localeCode, $areaByWord);
                if (!$ok) {
                    ++$failed;
                    continue;
                }
                $after = $this->localeFileFingerprint($localeCode);
                if ($before !== null && $after !== null && $before === $after) {
                    ++$unchanged;
                } else {
                    ++$published;
                }
            } catch (\Throwable $throwable) {
                ++$failed;
                w_log_error(
                    'I18n locale republish failed for ' . $localeCode . ': ' . $throwable->getMessage(),
                    [],
                    'i18n',
                );
            }
        }

        return [
            'published' => $published,
            'unchanged' => $unchanged,
            'failed' => $failed,
        ];
    }

    /**
     * @return array<string, string> word => area
     */
    public function loadBaseWordAreas(): array
    {
        /** @var WordDictionary $base */
        $base = ObjectManager::getInstance(WordDictionary::class);
        $map = [];
        $query = (clone $base)->clear()->reset()->select();
        foreach ($query->fetchIterator() as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $word = (string)($row[WordDictionary::schema_fields_WORD] ?? '');
            if ($word === '') {
                continue;
            }
            $area = (string)($row[WordDictionary::schema_fields_AREA] ?? '');
            $map[$word] = $area === ''
                ? DictionaryAreaPolicy::AREA_SHARED
                : DictionaryAreaPolicy::normalize($area);
        }

        return $map;
    }

    /**
     * @param array<string, string>|null $areaByWord
     */
    private function publishCommittedLocale(string $localeCode, ?array $areaByWord = null): bool
    {
        $this->ensurePublishMemoryCeiling();
        $dir = Env::path_TRANSLATE_FILES_PATH;
        $areaFiles = [
            DictionaryAreaPolicy::AREA_SHARED => $dir . DictionaryAreaPolicy::localeBagBasename($localeCode, DictionaryAreaPolicy::AREA_SHARED),
            DictionaryAreaPolicy::AREA_FRONTEND => $dir . DictionaryAreaPolicy::localeBagBasename($localeCode, DictionaryAreaPolicy::AREA_FRONTEND),
            DictionaryAreaPolicy::AREA_BACKEND => $dir . DictionaryAreaPolicy::localeBagBasename($localeCode, DictionaryAreaPolicy::AREA_BACKEND),
        ];
        /** @var array<string, string|null> $previousByPath */
        $previousByPath = [];
        $mode = 0644;
        $replaced = false;
        $areaByWord ??= $this->loadBaseWordAreas();

        $ok = ObjectManager::getInstance(I18nResourceChangePublisher::class)->publishLocaleFile(
            $localeCode,
            function () use ($localeCode, $areaFiles, $areaByWord, &$previousByPath, &$mode, &$replaced): array {
                foreach (array_values($areaFiles) as $path) {
                    clearstatcache(true, $path);
                    if (is_file($path)) {
                        $prev = file_get_contents($path);
                        if ($prev === false) {
                            throw new \RuntimeException('i18n_locale_file_read_failed');
                        }
                        $previousByPath[$path] = $prev;
                        $mode = fileperms($path) & 0777;
                    } else {
                        $previousByPath[$path] = null;
                    }
                }

                // D-FW-42 谱系继承烘焙：child 无译文时继承 parent 译文为 is_ai=2 行
                // （republish 幂等刷新，is_ai=0/1 行永不覆盖；parent 无译文不继承）。
                // 继承落库后再合并——mergeLocaleBags 稀覆盖查询自然带上继承行，
                // 运行时零谱系查库（袋即真相原则不破）。继承失败 best-effort 不阻塞发布。
                try {
                    $this->hydrateLineageInheritance($localeCode);
                } catch (\Throwable $inheritanceError) {
                    if (function_exists('w_log_warning')) {
                        w_log_warning('I18n lineage inheritance skipped: ' . $inheritanceError->getMessage(), ['locale' => $localeCode], 'i18n');
                    }
                }

                // 稀表契约：袋 = 模块 CSV 基线 ∪ locale 稀覆盖（DB 后写覆盖 CSV）。
                // 禁止把「整语种 DB 快照」当作唯一内容源。
                $bags = $this->mergeLocaleBags($localeCode, $areaByWord);

                $total = count($bags[DictionaryAreaPolicy::AREA_SHARED])
                    + count($bags[DictionaryAreaPolicy::AREA_FRONTEND])
                    + count($bags[DictionaryAreaPolicy::AREA_BACKEND]);
                if ($total === 0 && is_string($previousByPath[$areaFiles[DictionaryAreaPolicy::AREA_SHARED]] ?? null) && $previousByPath[$areaFiles[DictionaryAreaPolicy::AREA_SHARED]] !== '') {
                    w_log_warning('I18n locale publish skipped empty merged bag', [
                        'locale' => $localeCode,
                    ], 'i18n');
                    $replaced = false;

                    return [
                        'content_sha256' => hash('sha256', (string)$previousByPath[$areaFiles[DictionaryAreaPolicy::AREA_SHARED]]),
                        'unchanged' => true,
                    ];
                }

                $hashes = [];
                /** @var array<string, string> $contentsByPath */
                $contentsByPath = [];
                foreach ($bags as $area => $words) {
                    ksort($words, SORT_STRING);
                    $contents = '<?php return ' . var_export($words, true) . ';?>';
                    $hashes[$area] = hash('sha256', $contents);
                    $contentsByPath[$areaFiles[$area]] = $contents;
                }
                $contentSha = hash('sha256', implode('|', $hashes));

                $unchanged = true;
                foreach ($contentsByPath as $path => $contents) {
                    if (($previousByPath[$path] ?? null) !== $contents) {
                        $unchanged = false;
                        break;
                    }
                }
                if ($unchanged) {
                    $replaced = false;

                    return [
                        'content_sha256' => $contentSha,
                        'area_sha256' => $hashes,
                        'unchanged' => true,
                    ];
                }

                foreach ($contentsByPath as $path => $contents) {
                    $this->replaceFile($path, $contents, $mode);
                }
                $replaced = true;

                return [
                    'content_sha256' => $contentSha,
                    'area_sha256' => $hashes,
                    'unchanged' => false,
                ];
            },
            function () use ($areaFiles, &$previousByPath, &$mode, &$replaced): void {
                if (!$replaced) {
                    return;
                }
                foreach (array_values($areaFiles) as $path) {
                    $previous = $previousByPath[$path] ?? null;
                    if (is_string($previous)) {
                        $this->replaceFile($path, $previous, $mode);
                    } elseif (is_file($path) && !unlink($path)) {
                        throw new \RuntimeException('i18n_locale_file_remove_failed');
                    }
                    $this->invalidateFile($path);
                }
            },
        );
        if ($ok) {
            try {
                ObjectManager::getInstance(ClientI18nBagPublisher::class)->publishForLocale($localeCode);
            } catch (\Throwable $e) {
                w_log_error(
                    'ClientI18nBagPublisher failed for ' . $localeCode . ': ' . $e->getMessage(),
                    [],
                    'i18n',
                );
            }
        }

        return $ok;
    }

    private function localeFileFingerprint(string $localeCode): ?string
    {
        $dir = Env::path_TRANSLATE_FILES_PATH;
        $paths = [
            $dir . DictionaryAreaPolicy::localeBagBasename($localeCode, DictionaryAreaPolicy::AREA_SHARED),
            $dir . DictionaryAreaPolicy::localeBagBasename($localeCode, DictionaryAreaPolicy::AREA_FRONTEND),
            $dir . DictionaryAreaPolicy::localeBagBasename($localeCode, DictionaryAreaPolicy::AREA_BACKEND),
        ];
        $parts = [];
        foreach ($paths as $path) {
            clearstatcache(true, $path);
            if (!is_file($path)) {
                $parts[] = 'missing';
                continue;
            }
            $mtime = (string)filemtime($path);
            $size = (string)filesize($path);
            $parts[] = $mtime . ':' . $size;
        }

        return hash('sha256', implode('|', $parts));
    }

    private function replaceFile(string $filename, string $contents, int $mode): void
    {
        $dir = dirname($filename);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('i18n_locale_directory_create_failed');
        }
        $temporary = tempnam($dir, '.i18n-publish-');
        if ($temporary === false) {
            throw new \RuntimeException('i18n_locale_file_create_failed');
        }
        try {
            if (file_put_contents($temporary, $contents, LOCK_EX) !== strlen($contents)
                || !chmod($temporary, $mode)
                || !rename($temporary, $filename)
            ) {
                throw new \RuntimeException('i18n_locale_file_publish_failed');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        $this->invalidateFile($filename);
    }

    private function invalidateFile(string $filename): void
    {
        clearstatcache(true, $filename);
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($filename, true);
        }
    }

    private function ensurePublishMemoryCeiling(): void
    {
        $raw = \trim((string)\ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return;
        }
        $unit = \strtoupper(\substr($raw, -1));
        $number = (float)$raw;
        $bytes = match ($unit) {
            'G' => (int)($number * 1024 * 1024 * 1024),
            'M' => (int)($number * 1024 * 1024),
            'K' => (int)($number * 1024),
            default => (int)$number,
        };
        if ($bytes > 0 && $bytes < 512 * 1024 * 1024) {
            @\ini_set('memory_limit', '512M');
        }
    }

    /**
     * D-FW-42 谱系继承（is_ai=2 语义钉，team-lead 2026-12-07 裁决）：
     *   - child 无译文行 → 继承 parent 译文为 is_ai=2（继承态=待精修队列枚举值）；
     *   - child is_ai=2 行 → parent 译文有更新则刷新（含 parent 译文变化后的 republish）；
     *   - child is_ai=0/1 行 → 永不覆盖（child 一旦有了自己的亲笔/机翻，继承通道关闭）；
     *   - parent 该语种无非空译文 → 继承不发生（谱系只指方向不保证源头有粮）；
     *   - 链式谱系不递归解析（parent 的 parent 不追——单层继承，防环免放大）。
     */
    private function hydrateLineageInheritance(string $localeCode): void
    {
        $pdo = $this->localeDictionary->getConnection()->getConnector()->getWrappedConnection()->getPdo();
        $localeTable = $this->localeDictionary->getTable();
        /** @var \Weline\I18n\Model\KeyLineage $lineage */
        $lineage = ObjectManager::getInstance(\Weline\I18n\Model\KeyLineage::class);
        $lineageTable = $lineage->getTable();

        $pairs = $pdo->query("SELECT child_word, parent_word FROM {$lineageTable}");
        if ($pairs === false) {
            return;
        }
        $selectLocale = $pdo->prepare(
            "SELECT translate, is_ai FROM {$localeTable} WHERE word = ? AND locale_code = ? LIMIT 1"
        );
        $upsert = $pdo->prepare(
            "INSERT INTO {$localeTable} (md5, word, locale_code, translate, is_ai)"
            . ' VALUES (?, ?, ?, ?, 2)'
            . ' ON CONFLICT(md5) DO UPDATE SET translate = excluded.translate, is_ai = 2'
        );
        foreach ($pairs->fetchAll(\PDO::FETCH_ASSOC) as $pair) {
            $child = (string)($pair['child_word'] ?? '');
            $parent = (string)($pair['parent_word'] ?? '');
            if ($child === '' || $parent === '') {
                continue;
            }
            $selectLocale->execute([$parent, $localeCode]);
            $parentRow = $selectLocale->fetch(\PDO::FETCH_ASSOC);
            $parentTranslate = trim((string)($parentRow['translate'] ?? ''));
            if ($parentTranslate === '') {
                continue; // parent 无粮——继承不发生
            }
            $selectLocale->execute([$child, $localeCode]);
            $childRow = $selectLocale->fetch(\PDO::FETCH_ASSOC);
            if (is_array($childRow)) {
                $childIsAi = (int)($childRow['is_ai'] ?? 0);
                $childTranslate = trim((string)($childRow['translate'] ?? ''));
                if ($childIsAi !== 2) {
                    continue; // is_ai=0/1 永不覆盖——继承通道关闭（含 child 行存在但为空译文的亲笔占位）
                }
                if ($childTranslate === $parentTranslate) {
                    continue; // 继承值已同步
                }
            }
            $md5 = LocaleDictionary::generateMd5($child, $localeCode);
            try {
                $upsert->execute([$md5, $child, $localeCode, $parentTranslate]);
            } catch (\Throwable) {
                // MySQL 方言无 ON CONFLICT——退化 REPLACE INTO。
                $pdo->prepare("REPLACE INTO {$localeTable} (md5, word, locale_code, translate, is_ai) VALUES (?, ?, ?, ?, 2)")
                    ->execute([$md5, $child, $localeCode, $parentTranslate]);
            }
        }
    }

    /**
     * @param array<string, string> $areaByWord
     * @return array{
     *   shared: array<string, string>,
     *   frontend: array<string, string>,
     *   backend: array<string, string>
     * }
     */
    private function mergeLocaleBags(string $localeCode, array $areaByWord): array
    {
        $bags = [
            DictionaryAreaPolicy::AREA_SHARED => [],
            DictionaryAreaPolicy::AREA_FRONTEND => [],
            DictionaryAreaPolicy::AREA_BACKEND => [],
        ];

        $put = static function (array &$bags, array $areaByWord, string $word, string $translate): void {
            if ($word === '' || $translate === '' || str_starts_with($word, '@meta::')) {
                return;
            }
            if (I18nCsvCodec::isJunkTranslation($translate) || I18nCsvCodec::isGarbledText($word) || I18nCsvCodec::isGarbledText($translate)) {
                return;
            }
            $area = $areaByWord[$word] ?? DictionaryAreaPolicy::AREA_SHARED;
            if (!isset($bags[$area])) {
                $area = DictionaryAreaPolicy::AREA_SHARED;
            }
            $bags[$area][$word] = $translate;
        };

        foreach (Env::getInstance()->getActiveModules() as $module) {
            if (!\is_array($module)) {
                continue;
            }
            $base = \rtrim((string)($module['base_path'] ?? ''), '/\\');
            if ($base === '') {
                continue;
            }
            $csvFile = $base . DIRECTORY_SEPARATOR . 'i18n' . DIRECTORY_SEPARATOR . $localeCode . '.csv';
            foreach (I18nCsvCodec::readWords($csvFile) as $word => $translate) {
                $put($bags, $areaByWord, (string)$word, (string)$translate);
            }
        }

        // 稀覆盖后写覆盖 CSV（真 AI/人工译文）。
        $query = (clone $this->localeDictionary)->clear()->reset()
            ->where(LocaleDictionary::schema_fields_LOCALE_CODE, $localeCode)
            ->select();
        foreach ($query->fetchIterator() as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $word = (string)($row[LocaleDictionary::schema_fields_WORD] ?? '');
            $translate = (string)($row[LocaleDictionary::schema_fields_TRANSLATE] ?? '');
            $put($bags, $areaByWord, $word, $translate);
        }

        return $bags;
    }
}
