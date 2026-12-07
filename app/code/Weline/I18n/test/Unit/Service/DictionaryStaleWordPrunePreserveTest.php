<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Weline\Framework\Database\Connection\Adapter\Sqlite\Connector;
use Weline\Framework\Database\Connection\Api\ConnectorInterface;
use Weline\Framework\Database\ConnectionFactory;
use Weline\Framework\Database\DbManager\ConfigProvider;
use Weline\I18n\Model\Dictionary as WordDictionary;
use Weline\I18n\Model\Locale\Dictionary as LocaleDictionary;
use Weline\I18n\Service\DictionaryStaleWordPruneService;

/**
 * D-FW-42 第一刀契约：prune 译文灭失修补。
 *
 * 缺陷原貌（team-lead 三阶裁决定罪）：pruneNotCurrentBatch 把非本批 stale 键
 * 连同其全部语种译文行一起删除——数据毁灭性行为，比漂移孤儿更毒（孤儿至少
 * 译文还在只是键不命中；prune 是连译文尸体都不留）。is_ai=0 亲笔译文灭失
 * 尤甚。
 *
 * 修复契约：删除前过滤——任一语种有非空译文的 stale 键跳过不删（base+locale
 * 双侧都保留），结果新增 preserved_translated 计数；无译文（或全语种译文
 * 皆空串）的 stale 键照旧删除。alive 闸/批次口径/@meta:: 排除全部不变。
 */
final class DictionaryStaleWordPrunePreserveTest extends TestCase
{
    private string $file;
    private Connector $connector;
    private PruneFixtureConnection $connection;
    private DictionaryStaleWordPruneService $service;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'weline-i18n-prune-');
        $config = new ConfigProvider(['type' => 'sqlite', 'database' => '', 'path' => $this->file, 'persistent' => false]);
        $this->connector = new Connector($config);
        $this->connection = new PruneFixtureConnection($this->connector);
        $this->connector->query('CREATE TABLE i18n_dictionary (word TEXT PRIMARY KEY, is_backend INTEGER NOT NULL DEFAULT 0, area TEXT, module TEXT, collect_batch INTEGER NOT NULL DEFAULT 0)')->fetch();
        $this->connector->query('CREATE TABLE i18n_locale_dictionary (md5 TEXT PRIMARY KEY, word TEXT NOT NULL, locale_code TEXT NOT NULL, translate TEXT NOT NULL, is_ai INTEGER NOT NULL DEFAULT 0, source_module TEXT, exported_at TEXT)')->fetch();

        $wordDictionary = (new ReflectionClass(WordDictionary::class))->newInstanceWithoutConstructor();
        $wordDictionary->setConnection($this->connection);
        $localeDictionary = (new ReflectionClass(LocaleDictionary::class))->newInstanceWithoutConstructor();
        $localeDictionary->setConnection($this->connection);
        $this->service = new DictionaryStaleWordPruneService($localeDictionary, $wordDictionary);
    }

    protected function tearDown(): void
    {
        try {
            $this->connector->close();
        } catch (\Throwable) {
        }
        @unlink($this->file);
    }

    private function insertBase(string $word, int $batch): void
    {
        $stmt = $this->connector->getLink()->prepare('INSERT INTO i18n_dictionary (word, is_backend, area, module, collect_batch) VALUES (?, 0, ?, ?, ?)');
        $stmt->execute([$word, 'frontend', 'Weline_Theme', $batch]);
    }

    private function insertLocale(string $word, string $locale, string $translate, int $isAi): void
    {
        $stmt = $this->connector->getLink()->prepare('INSERT INTO i18n_locale_dictionary (md5, word, locale_code, translate, is_ai) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([LocaleDictionary::generateMd5($word, $locale), $word, $locale, $translate, $isAi]);
    }

    /** alive 闸：minAlive=max(500, 50%)——夹具需要 ≥500 本批活词才能让 prune 进入删除路径。 */
    private function seedAliveWords(int $batch, int $count = 500): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->insertBase('alive-word-' . $i, $batch);
        }
    }

    private function baseHas(string $word): bool
    {
        $stmt = $this->connector->getLink()->prepare('SELECT COUNT(*) FROM i18n_dictionary WHERE word = ?');
        $stmt->execute([$word]);

        return (int)$stmt->fetchColumn() > 0;
    }

    private function localeHas(string $word, string $locale): bool
    {
        $stmt = $this->connector->getLink()->prepare('SELECT COUNT(*) FROM i18n_locale_dictionary WHERE md5 = ?');
        $stmt->execute([LocaleDictionary::generateMd5($word, $locale)]);

        return (int)$stmt->fetchColumn() > 0;
    }

    /** 核心验收①：有亲笔译文（is_ai=0）的 stale 键 base+locale 双侧保留。 */
    public function testStaleWordWithHumanTranslationIsPreserved(): void
    {
        $this->seedAliveWords(7);
        $this->insertBase('在本站搜索商品、搭配灵感与帮助指南。', 3);
        $this->insertLocale('在本站搜索商品、搭配灵感与帮助指南。', 'vi_VN', 'Tìm kiếm sản phẩm', 0);

        $result = $this->service->pruneNotCurrentBatch(7, true);

        self::assertTrue($result['applied'], json_encode($result, JSON_UNESCAPED_UNICODE));
        self::assertTrue($this->baseHas('在本站搜索商品、搭配灵感与帮助指南。'), '有译 stale 键 base 行必须保留');
        self::assertTrue($this->localeHas('在本站搜索商品、搭配灵感与帮助指南。', 'vi_VN'), '有译 stale 键 locale 行必须保留');
        self::assertSame(1, $result['preserved_translated'] ?? 0, 'preserved_translated 计数缺失或不正确: ' . json_encode($result, JSON_UNESCAPED_UNICODE));
    }

    /** 核心验收②：有机翻译文（is_ai=1）同样保留——机翻也是资产，重跑要花钱。 */
    public function testStaleWordWithAiTranslationIsPreserved(): void
    {
        $this->seedAliveWords(7);
        $this->insertBase('漂移孤儿键', 2);
        $this->insertLocale('漂移孤儿键', 'ru_RU', 'K', 1);

        $result = $this->service->pruneNotCurrentBatch(7, true);

        self::assertTrue($this->baseHas('漂移孤儿键'));
        self::assertTrue($this->localeHas('漂移孤儿键', 'ru_RU'));
    }

    /** 核心验收③：零译文 stale 键照旧删除（base+locale 双清）——保护语义不误伤。 */
    public function testStaleWordWithoutTranslationStillDeleted(): void
    {
        $this->seedAliveWords(7);
        $this->insertBase('从未翻译的旧键', 2);
        $this->insertBase('另一个无译旧键', 2);

        $result = $this->service->pruneNotCurrentBatch(7, true);

        self::assertTrue($result['applied']);
        self::assertFalse($this->baseHas('从未翻译的旧键'), '零译文 stale 键必须照旧删除');
        self::assertFalse($this->baseHas('另一个无译旧键'));
        self::assertSame(2, $result['deleted_base']);
    }

    /** 核心验收④：译文行存在但全语种皆空串=无粮——照常删除（空串不算译文资产）。 */
    public function testStaleWordWithOnlyEmptyTranslationsStillDeleted(): void
    {
        $this->seedAliveWords(7);
        $this->insertBase('空串译文旧键', 2);
        $this->insertLocale('空串译文旧键', 'vi_VN', '', 1);
        $this->insertLocale('空串译文旧键', 'ru_RU', '', 1);

        $result = $this->service->pruneNotCurrentBatch(7, true);

        self::assertFalse($this->baseHas('空串译文旧键'), '全空串译文不算资产，必须照旧删除');
        self::assertFalse($this->localeHas('空串译文旧键', 'vi_VN'));
    }

    /** 核心验收⑤：混合批——部分有译部分无译，各自分治，计数精确。 */
    public function testMixedStaleBatchSplitsCorrectly(): void
    {
        $this->seedAliveWords(7);
        $this->insertBase('有译旧键甲', 2);
        $this->insertLocale('有译旧键甲', 'th_TH', 'แปล', 0);
        $this->insertBase('有译旧键乙', 2);
        $this->insertLocale('有译旧键乙', 'vi_VN', 'dịch', 1);
        $this->insertBase('无译旧键丙', 2);
        $this->insertBase('无译旧键丁', 2);

        $result = $this->service->pruneNotCurrentBatch(7, true);

        self::assertTrue($this->baseHas('有译旧键甲'));
        self::assertTrue($this->baseHas('有译旧键乙'));
        self::assertFalse($this->baseHas('无译旧键丙'));
        self::assertFalse($this->baseHas('无译旧键丁'));
        self::assertSame(2, $result['preserved_translated'] ?? 0);
        self::assertSame(2, $result['deleted_base']);
    }
}

/** 与 I18nRepublishSyncNamespaceBumpTest 同源的连接夹具。 */
final class PruneFixtureConnection extends ConnectionFactory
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
