<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Weline\Framework\Database\Connection\Adapter\Sqlite\Connector;
use Weline\Framework\Database\Connection\Api\ConnectorInterface;
use Weline\Framework\Database\ConnectionFactory;
use Weline\Framework\Database\DbManager\ConfigProvider;
use Weline\Framework\Manager\ObjectManager;
use Weline\I18n\Model\Dictionary as WordDictionary;
use Weline\I18n\Model\KeyLineage;
use Weline\I18n\Model\Locale\Dictionary as LocaleDictionary;
use Weline\I18n\Service\AiTranslationPublisher;
use Weline\I18n\Service\KeyLineageSweepService;

/**
 * D-FW-42 第二刀契约：键谱系继承机制。
 *
 * 裁决语义钉（team-lead 2026-12-07）：
 *   ①规范化指纹去标点/空白/大小写/全半角，中英文同规；繁简不归一；
 *   ②编辑距离分档：短键（<20 字符）距离≤2 或相似度≥90%，长句键≥80%；
 *   ③is_ai=2 继承态：child 无译文继承 parent；is_ai=2 行可随 parent 刷新；
 *     is_ai=0/1 行永不覆盖；parent 无译文不继承；
 *   ④继承烘焙进袋（republish 时）——运行时零谱系查库。
 */
final class KeyLineageInheritanceTest extends TestCase
{
    private array $instances = [];
    private string $file;
    private Connector $connector;
    private LineageFixtureConnection $connection;

    protected function setUp(): void
    {
        $this->instances = ObjectManager::getInstances();
        $this->file = tempnam(sys_get_temp_dir(), 'weline-i18n-lineage-');
        $config = new ConfigProvider(['type' => 'sqlite', 'database' => '', 'path' => $this->file, 'persistent' => false]);
        $this->connector = new Connector($config);
        $this->connection = new LineageFixtureConnection($this->connector);
        $this->connector->query('CREATE TABLE i18n_dictionary (word TEXT PRIMARY KEY, is_backend INTEGER NOT NULL DEFAULT 0, area TEXT, module TEXT, collect_batch INTEGER NOT NULL DEFAULT 0)')->fetch();
        $this->connector->query('CREATE TABLE i18n_locale_dictionary (md5 TEXT PRIMARY KEY, word TEXT NOT NULL, locale_code TEXT NOT NULL, translate TEXT NOT NULL, is_ai INTEGER NOT NULL DEFAULT 0, source_module TEXT, exported_at TEXT)')->fetch();
        $this->connector->query('CREATE TABLE i18n_key_lineage (child_word TEXT PRIMARY KEY, parent_word TEXT NOT NULL, method TEXT NOT NULL, created_at TEXT)')->fetch();

        $lineage = (new ReflectionClass(KeyLineage::class))->newInstanceWithoutConstructor();
        $lineage->setConnection($this->connection);
        ObjectManager::setInstance(KeyLineage::class, $lineage);
    }

    protected function tearDown(): void
    {
        ObjectManager::removeInstance(KeyLineage::class);
        foreach ($this->instances as $class => $instance) {
            ObjectManager::setInstance($class, $instance);
        }
        try {
            $this->connector->close();
        } catch (\Throwable) {
        }
        @unlink($this->file);
    }

    private function sweepService(): KeyLineageSweepService
    {
        $wordDictionary = (new ReflectionClass(WordDictionary::class))->newInstanceWithoutConstructor();
        $wordDictionary->setConnection($this->connection);
        $localeDictionary = (new ReflectionClass(LocaleDictionary::class))->newInstanceWithoutConstructor();
        $localeDictionary->setConnection($this->connection);
        $lineage = (new ReflectionClass(KeyLineage::class))->newInstanceWithoutConstructor();
        $lineage->setConnection($this->connection);

        return new KeyLineageSweepService($wordDictionary, $localeDictionary, $lineage);
    }

    private function insertBase(string $word): void
    {
        $this->connector->getLink()->prepare('INSERT INTO i18n_dictionary (word, is_backend, area, module, collect_batch) VALUES (?, 0, ?, ?, 1)')
            ->execute([$word, 'frontend', 'Weline_Theme']);
    }

    private function insertLocale(string $word, string $locale, string $translate, int $isAi): void
    {
        $this->connector->getLink()->prepare('INSERT OR REPLACE INTO i18n_locale_dictionary (md5, word, locale_code, translate, is_ai) VALUES (?, ?, ?, ?, ?)')
            ->execute([LocaleDictionary::generateMd5($word, $locale), $word, $locale, $translate, $isAi]);
    }

    private function hydrate(string $locale): void
    {
        $localeDictionary = (new ReflectionClass(LocaleDictionary::class))->newInstanceWithoutConstructor();
        $localeDictionary->setConnection($this->connection);
        $publisher = new AiTranslationPublisher($localeDictionary);
        $method = new ReflectionMethod($publisher, 'hydrateLineageInheritance');
        $method->setAccessible(true);
        $method->invoke($publisher, $locale);
    }

    /** @return array{translate:string,is_ai:int}|null */
    private function localeRow(string $word, string $locale): ?array
    {
        $stmt = $this->connector->getLink()->prepare('SELECT translate, is_ai FROM i18n_locale_dictionary WHERE md5 = ?');
        $stmt->execute([LocaleDictionary::generateMd5($word, $locale)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? ['translate' => (string)$row['translate'], 'is_ai' => (int)$row['is_ai']] : null;
    }

    private function writeLineage(string $child, string $parent): void
    {
        $this->connector->getLink()->prepare('INSERT OR REPLACE INTO i18n_key_lineage (child_word, parent_word, method, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$child, $parent, 'sweep', '2026-12-07 00:00:00']);
    }

    public function testFingerprintStripsPunctuationWhitespaceCaseHalfwidth(): void
    {
        self::assertSame(
            KeyLineageSweepService::normalizedFingerprint('搜索本站商品、灵感文章与帮助指南。'),
            KeyLineageSweepService::normalizedFingerprint('搜索本站商品，灵感文章与帮助指南。'),
            '标点差异必须同指纹'
        );
        self::assertSame(
            KeyLineageSweepService::normalizedFingerprint('Add to Cart'),
            KeyLineageSweepService::normalizedFingerprint('add to cart'),
            '大小写必须折叠'
        );
        self::assertSame(
            KeyLineageSweepService::normalizedFingerprint('ＡＢＣ１２３'),
            KeyLineageSweepService::normalizedFingerprint('abc123'),
            '全半角必须归一'
        );
    }

    public function testFingerprintDoesNotUnifyTraditionalSimplified(): void
    {
        self::assertNotSame(
            KeyLineageSweepService::normalizedFingerprint('搜尋商品'),
            KeyLineageSweepService::normalizedFingerprint('搜索商品'),
            '繁简必须不归一——不同文案非漂移（裁决护栏）'
        );
    }

    public function testPairVerdictShortKeyStrictness(): void
    {
        // 短键距离 1 相似度高 → 合格
        self::assertNotNull(KeyLineageSweepService::pairVerdict('保存', '保存 '));
        // 短键两字之差语义全反（保存 vs 取消类）→ 不合格
        self::assertNull(KeyLineageSweepService::pairVerdict('保存', '取消'), '短键大差异必须拒绝（裁决护栏）');
    }

    public function testPairVerdictLongSentenceLeniency(): void
    {
        $parent = '搜索本站商品、灵感文章与帮助指南。';
        $child = '在本站搜索商品、搭配灵感与帮助指南。';
        $verdict = KeyLineageSweepService::pairVerdict($child, $parent);
        self::assertNotNull($verdict, '实证键对（pm 简档）必须被归并探测捕获');
        self::assertGreaterThanOrEqual(0.8, $verdict['similarity']);
    }

    public function testCandidatesFindsPmEvidencePair(): void
    {
        $this->insertBase('在本站搜索商品、搭配灵感与帮助指南。');
        $this->insertBase('搜索本站商品、灵感文章与帮助指南。');
        $this->insertBase('完全无关的另一个键文本');
        $this->insertLocale('搜索本站商品、灵感文章与帮助指南。', 'vi_VN', 'Tìm kiếm', 0);

        $result = $this->sweepService()->candidates(50);
        $found = null;
        foreach ($result['candidates'] as $candidate) {
            if ($candidate['child'] === '在本站搜索商品、搭配灵感与帮助指南。'
                && $candidate['parent'] === '搜索本站商品、灵感文章与帮助指南。') {
                $found = $candidate;
                break;
            }
        }
        self::assertNotNull($found, 'pm 实证键对必须出现在候选清单: ' . json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        self::assertTrue($found['parent_translated'], 'parent 有译文必须置顶收益排序');
    }

    public function testCandidatesRejectsUnrelatedKeys(): void
    {
        $this->insertBase('保存');
        $this->insertBase('取消');
        $this->insertBase('搜索本站商品、灵感文章与帮助指南。');
        $this->insertBase('今日特惠活动现已全面开启欢迎选购');

        $result = $this->sweepService()->candidates(50);
        foreach ($result['candidates'] as $candidate) {
            self::assertFalse(
                ($candidate['child'] === '保存' && $candidate['parent'] === '取消')
                || ($candidate['child'] === '取消' && $candidate['parent'] === '保存'),
                '保存/取消 语义全反对必须不入候选'
            );
        }
    }

    public function testApplyWritesPairsIdempotently(): void
    {
        $service = $this->sweepService();
        $result = $service->apply([
            ['child' => '新措辞键', 'parent' => '旧措辞键'],
            ['child' => '新措辞键', 'parent' => '旧措辞键'],
            ['child' => '自环键', 'parent' => '自环键'],
            ['child' => '', 'parent' => '空child'],
        ]);
        self::assertSame(1, $result['written'], '幂等：同 child 重复行去重后只写一次，自环/空键跳过');
        self::assertSame(3, $result['skipped'], '重复行+自环+空键三行跳过');

        $row = $this->connector->getLink()->query('SELECT parent_word FROM i18n_key_lineage WHERE child_word = ' . $this->connector->getLink()->quote('新措辞键'))->fetch();
        self::assertNotFalse($row);
    }

    public function testHydrationInheritsMissingChildTranslation(): void
    {
        $this->writeLineage('在本站搜索商品、搭配灵感与帮助指南。', '搜索本站商品、灵感文章与帮助指南。');
        $this->insertLocale('搜索本站商品、灵感文章与帮助指南。', 'vi_VN', 'Tìm kiếm sản phẩm', 0);

        $this->hydrate('vi_VN');

        $row = $this->localeRow('在本站搜索商品、搭配灵感与帮助指南。', 'vi_VN');
        self::assertNotNull($row, 'child 必须继承 parent 译文落行');
        self::assertSame('Tìm kiếm sản phẩm', $row['translate']);
        self::assertSame(2, $row['is_ai'], '继承态必须 is_ai=2（待精修队列枚举值）');
    }

    public function testHydrationNeverOverwritesHumanOrAiTranslation(): void
    {
        $this->writeLineage('child键', 'parent键');
        $this->insertLocale('parent键', 'vi_VN', 'parent译文', 0);
        $this->insertLocale('child键', 'vi_VN', 'child亲笔', 0);

        $this->hydrate('vi_VN');
        self::assertSame('child亲笔', $this->localeRow('child键', 'vi_VN')['translate'], 'is_ai=0 永不覆盖');

        $this->insertLocale('child键2', 'vi_VN', 'child机翻', 1);
        $this->writeLineage('child键2', 'parent键');
        $this->hydrate('vi_VN');
        self::assertSame('child机翻', $this->localeRow('child键2', 'vi_VN')['translate'], 'is_ai=1 永不覆盖');
    }

    public function testHydrationRefreshesInheritedRowOnParentUpdate(): void
    {
        $this->writeLineage('child键', 'parent键');
        $this->insertLocale('parent键', 'vi_VN', 'parent旧译', 1);
        $this->hydrate('vi_VN');
        self::assertSame('parent旧译', $this->localeRow('child键', 'vi_VN')['translate']);

        // parent 精修更新 → republish 后 child is_ai=2 行必须刷新
        $this->insertLocale('parent键', 'vi_VN', 'parent新译', 0);
        $this->hydrate('vi_VN');
        self::assertSame('parent新译', $this->localeRow('child键', 'vi_VN')['translate'], 'is_ai=2 行必须随 parent 刷新');
        self::assertSame(2, $this->localeRow('child键', 'vi_VN')['is_ai'], '刷新后仍是继承态');
    }

    public function testHydrationSkipsWhenParentHasNoTranslation(): void
    {
        $this->writeLineage('child键', 'parent键');
        // parent 在 vi_VN 无译文行——谱系只指方向不保证源头有粮
        $this->hydrate('vi_VN');
        self::assertNull($this->localeRow('child键', 'vi_VN'), 'parent 无译文继承不发生');
    }

    public function testHydrationSkipsWhenParentTranslationEmpty(): void
    {
        $this->writeLineage('child键', 'parent键');
        $this->insertLocale('parent键', 'vi_VN', '', 1);
        $this->hydrate('vi_VN');
        self::assertNull($this->localeRow('child键', 'vi_VN'), 'parent 空串译文视同无粮');
    }
}

/** 与 DictionaryStaleWordPrunePreserveTest 同源的连接夹具。 */
final class LineageFixtureConnection extends ConnectionFactory
{
    public function __construct(private ConnectorInterface $fixtureConnector)
    {
    }

    public function getConnector(): ConnectorInterface
    {
        return $this->fixtureConnector;
    }

    public function getConfigProvider(): ConfigProvider
    {
        return $this->fixtureConnector->getConfigProvider();
    }
}
