<?php
declare(strict_types=1);
/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 作者：Admin
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 * 日期：2022/12/29 22:34:35
 */
namespace Weline\I18n\Model\Locale;
use Weline\Framework\App\Exception;
use Weline\Framework\Database\Model;
use Weline\Framework\Database\Transaction\Exception\UnsupportedAsyncTransactionConnectionException;
use Weline\Framework\Database\Transaction\TransactionCoordinatorInterface;
use Weline\Framework\Database\TransactionContext;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;
use Weline\I18n\Api\Translation\DictionaryEntry;
use Weline\I18n\Api\Translation\DictionaryRepositoryInterface;
use Weline\I18n\Model\Dictionary as WordDictionary;
use Weline\I18n\Service\I18nResourceChangePublisher;
#[Table(comment: '地区词典')]
#[Index(name: 'idx_code', columns: ['locale_code'], comment: '区码索引')]
#[Index(name: 'idx_locale_module', columns: ['locale_code', 'source_module'], comment: '地区模块词典索引')]
#[Index(name: 'idx_locale_word', columns: ['locale_code', 'word'], comment: '语种待译反连接索引')]
// 部分覆盖索引 idx_locale_null_source_covering（NULL/'' source_module + INCLUDE word,translate）
// 由 Setup/Upgrade 在 PostgreSQL 上创建；Attribute Index 不支持 WHERE/INCLUDE。
class Dictionary extends Model implements DictionaryRepositoryInterface
{
    public const schema_table = 'i18n_locale_dictionary';
    public const schema_primary_key = 'md5';
    #[Col('varchar', 128, primaryKey: true, nullable: false, comment: 'MD5指纹')]
    public const schema_fields_ID = 'md5';
    #[Col('varchar', 128, primaryKey: true, nullable: false, comment: 'MD5指纹')]
    public const schema_fields_MD5 = 'md5';
    #[Col('text', nullable: false, comment: '词')]
    public const schema_fields_WORD = 'word';
    #[Col('varchar', 12, nullable: false, comment: '地区码')]
    public const schema_fields_LOCALE_CODE = 'locale_code';
    #[Col('text', nullable: false, comment: '翻译')]
    public const schema_fields_TRANSLATE = 'translate';
    #[Col('int', 1, nullable: false, default: 0, comment: '是否AI翻译')]
    public const schema_fields_IS_AI = 'is_ai';
    #[Col('varchar', 128, nullable: true, comment: '来源模块')]
    public const schema_fields_SOURCE_MODULE = 'source_module';
    #[Col('varchar', 32, nullable: true, comment: '导出时间')]
    public const schema_fields_EXPORTED_AT = 'exported_at';
/**
     * 生成统一的MD5指纹
     * 确保所有地方使用相同的算法生成MD5
     * 
     * @param string $word 词汇
     * @param string $locale_code 语言代码
     * @return string MD5指纹
     */
    public static function generateMd5(string $word, string $locale_code): string
    {
        return md5($word . $locale_code);
    }

    /**
     * 地区码门禁：与 locale_code varchar(12) 对齐，拒绝空串/自然语言/脏采集。
     *
     * @throws Exception
     */
    public static function assertLocaleCode(mixed $localeCode): string
    {
        if (!is_string($localeCode) && !is_int($localeCode)) {
            throw new Exception((string)__('地区码必须是字符串'));
        }
        $localeCode = (string)$localeCode;
        if ($localeCode === '') {
            throw new Exception((string)__('地区码不能为空'));
        }
        if (strlen($localeCode) > 12) {
            throw new Exception((string)__('地区码长度不能超过 12 个字符'));
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{1,11}$/', $localeCode) !== 1) {
            throw new Exception((string)__('地区码格式无效'));
        }

        return $localeCode;
    }

    public function save_before(): void
    {
        $word = $this->getData(self::schema_fields_WORD);
        if ($word !== null) {
            // D-FW-17：地区词典写的是译文不是源词——用译文写入门禁（legacy 换行 key 可覆盖修复）。
            $this->setData(self::schema_fields_WORD, WordDictionary::assertWordForTranslationWrite($word));
        }
        $localeCode = $this->getData(self::schema_fields_LOCALE_CODE);
        if ($localeCode !== null) {
            $this->setData(self::schema_fields_LOCALE_CODE, self::assertLocaleCode($localeCode));
        }
    }
    /**
     * 根据词汇和语言代码获取MD5
     * 
     * @param string $word 词汇
     * @param string $locale_code 语言代码
     * @return string MD5指纹
     */
    public function getMd5(string $word, string $locale_code): string
    {
        return self::generateMd5($word, $locale_code);
    }

    public function getEntry(string $word, string $localeCode): ?DictionaryEntry
    {
        $model = clone $this;
        $rows = $model->clearData()->clearQuery()
            ->where(self::schema_fields_MD5, self::generateMd5($word, $localeCode))
            ->select()
            ->fetchArray();
        if (!\is_array($rows) || $rows === []) {
            return null;
        }

        $row = \is_array($rows[0] ?? null) ? $rows[0] : $rows;
        return $this->entryFromRow($row);
    }

    public function getEntries(array $words, string $localeCode): array
    {
        $words = \array_values(\array_unique(\array_filter(
            \array_map(static fn(mixed $word): string => (string)$word, $words),
            static fn(string $word): bool => $word !== '',
        )));
        if ($words === []) {
            return [];
        }

        $fingerprints = [];
        foreach ($words as $word) {
            $fingerprints[] = self::generateMd5($word, $localeCode);
        }
        $model = clone $this;
        $rows = $model->clearData()->clearQuery()
            ->where(self::schema_fields_MD5, $fingerprints, 'IN')
            ->select()
            ->fetchArray();
        $entries = [];
        foreach ((array)$rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $entry = $this->entryFromRow($row);
            if ($entry instanceof DictionaryEntry) {
                $entries[$entry->word] = $entry;
            }
        }
        return $entries;
    }

    public function listByWordPrefix(string $prefix): array
    {
        $model = clone $this;
        $entries = [];
        foreach ($model->clearData()->clearQuery()
            ->where(self::schema_fields_WORD, $prefix . '%', 'LIKE')
            ->select()
            ->fetchIterator() as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $entry = $this->entryFromRow($row);
            if ($entry instanceof DictionaryEntry) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    public function upsert(string $word, string $localeCode, string $translation): bool
    {
        // D-FW-17：译文写入门禁——legacy 换行 key（门禁上线前写入）可覆盖修复，新 key 准入规则不变。
        $word = WordDictionary::assertWordForTranslationWrite($word);
        $localeCode = self::assertLocaleCode($localeCode);

        return $this->mutateWithChange('dictionary-upsert', $word, $localeCode, function () use ($word, $localeCode, $translation): bool {
            $model = clone $this;
            return (bool)$model->clearData()->clearQuery()
                ->insert([
                    self::schema_fields_MD5 => self::generateMd5($word, $localeCode),
                    self::schema_fields_WORD => $word,
                    self::schema_fields_LOCALE_CODE => $localeCode,
                    self::schema_fields_TRANSLATE => $translation,
                ], self::schema_fields_MD5)
                ->fetch();
        });
    }

    public function deleteEntry(string $word, string $localeCode): bool
    {
        return $this->mutateWithChange('dictionary-delete', $word, $localeCode, function () use ($word, $localeCode): bool {
            $model = clone $this;
            $model->clearData()->clearQuery()->load(self::schema_fields_MD5, self::generateMd5($word, $localeCode), true);
            if (!$model->getId()) {
                return false;
            }
            return (bool)$model->delete()->fetch();
        });
    }

    /** 词典事实与资源变更共用同一连接，外层事务回滚时一并撤销。 */
    private function mutateWithChange(string $action, string $word, string $localeCode, callable $mutation): bool
    {
        $connection = $this->getConnection();
        $publisher = ObjectManager::getInstance(I18nResourceChangePublisher::class);
        if (TransactionContext::logicalConnectionKey($connection->getConnector())
            !== TransactionContext::logicalConnectionKey($publisher->connection()->getConnector())) {
            throw new UnsupportedAsyncTransactionConnectionException(__('词典写入与资源变更必须使用同一逻辑数据库连接'));
        }
        $transactions = ObjectManager::getInstance(TransactionCoordinatorInterface::class);
        return $transactions->run($connection, static function () use ($mutation, $publisher, $action, $word, $localeCode): bool {
            $changed = $mutation();
            if ($changed) {
                $publisher->publishAction($action, ['word' => $word, 'locale_code' => $localeCode], $localeCode);
            }
            return $changed;
        });
    }

    /** @param array<string, mixed> $row */
    private function entryFromRow(array $row): ?DictionaryEntry
    {
        $word = (string)($row[self::schema_fields_WORD] ?? '');
        $localeCode = (string)($row[self::schema_fields_LOCALE_CODE] ?? '');
        if ($word === '' || $localeCode === '') {
            return null;
        }
        return new DictionaryEntry(
            $word,
            $localeCode,
            (string)($row[self::schema_fields_TRANSLATE] ?? ''),
        );
    }
}
