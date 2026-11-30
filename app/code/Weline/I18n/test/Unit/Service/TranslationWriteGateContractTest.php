<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\I18n\Model\Dictionary as WordDictionary;
use Weline\I18n\Service\AiTranslationService;

/**
 * D-FW-17（2026-11-29）译文写入门禁契约：
 *
 * retranslate 批实证的三类结构性死锁：
 *   1. 换行 key 永久不可写——assertWord 拦新 key 准入是对的，但门禁上线前
 *      CSV/旧管线写入的 legacy 换行 key（系统消息模板类，运行时精确命中参与
 *      后台输出）连覆盖修复旧机翻都不可能。祖父条款：译文写入门禁
 *      assertWordForTranslationWrite 对「词典源表已存在」的换行/引号失控 key 放行；
 *      新 key 准入规则不变（采集路径仍用 assertWord）。
 *   2. BOM-in-key 误诊——validateTranslation 把源词 BOM 当作「译文乱码」拒收；
 *      乱码判定只查译文。BOM key 本身不祖父（投影层 mergeLocaleBags 按 isGarbledText
 *      丢 BOM key，写入是死重，正确治理是 key 迁移）。
 *   3. CJK 尖括号占位符双门互否——由 I18nCsvCodecTest::testIsMixedLanguageSaladScrubsAngleBracketTokens 覆盖。
 *
 * 双向契约同样重要：采集路径（CollectTranslations/DictionaryRegisterObserver/
 * I18nQueryProvider）必须保持严格 assertWord——新文档长文/失控串不得再进词典。
 */
final class TranslationWriteGateContractTest extends TestCase
{
    public function testStrictGateUnchangedForCollectionPaths(): void
    {
        // 结构门禁全集不变：新 key 准入侧一行都不许松。
        foreach ([
            '',
            '@meta::user.name',
            "\u{FEFF}长安汉服",
            "bom-in-middle\xEF\xBB\xBFkey",
            "多行\n词",
            "回车\r词",
            '引号失控""""串',
        ] as $badWord) {
            $thrown = false;
            try {
                WordDictionary::assertWord($badWord);
            } catch (\Throwable) {
                $thrown = true;
            }
            self::assertTrue($thrown, "strict assertWord must reject: " . json_encode($badWord, JSON_UNESCAPED_UNICODE));
        }
        self::assertSame('干净词', WordDictionary::assertWord('干净词'));
    }

    public function testTranslationWriteGateNeverGrandfathersStructuralViolations(): void
    {
        // BOM/空/@meta/超长 一律不祖父——与词典源表内容无关，无条件成立。
        foreach ([
            '',
            '@meta::user.name',
            "\u{FEFF}长安汉服",
            "bom-in-middle\xEF\xBB\xBFkey",
            str_repeat('长', WordDictionary::MAX_WORD_LENGTH + 1),
        ] as $badWord) {
            $thrown = false;
            try {
                WordDictionary::assertWordForTranslationWrite($badWord);
            } catch (\Throwable) {
                $thrown = true;
            }
            self::assertTrue($thrown, "write gate must never grandfather: " . json_encode(mb_substr($badWord, 0, 20), JSON_UNESCAPED_UNICODE));
        }
    }

    public function testTranslationWriteGatePassesCleanWords(): void
    {
        self::assertSame('干净词', WordDictionary::assertWordForTranslationWrite('干净词'));
        self::assertSame('Hello world', WordDictionary::assertWordForTranslationWrite('Hello world'));
    }

    public function testNonLegacyNewlineWordIsRejected(): void
    {
        // 词典源表不存在的换行 key：无论 DB 可用与否都必须拒绝——
        // 不存在即非 legacy，祖父条款无权放行（新文档长文不得借译文通道进词典）。
        $probe = "dfw17-nonlegacy-probe\n绝不存在的探测词";
        $thrown = false;
        try {
            WordDictionary::assertWordForTranslationWrite($probe);
        } catch (\Throwable) {
            $thrown = true;
        }
        self::assertTrue($thrown, 'non-legacy newline word must stay rejected');
    }

    public function testLegacyWritabilityBehaviorLivesInSqliteFixture(): void
    {
        // 行为级「种子→放行/拒绝」端到端覆盖在 DictionaryWriteTransactionTest 的
        // legacy-newline-upsert / nonlegacy-newline-upsert / ai-legacy-newline /
        // bom-word-upsert 场景（sqlite fixture：词典源表种子可控）。
        // phpunit bootstrap 的 dev 库上下文模型层读路径不回填新插入行（探测实证
        // 连普通 key 都查不到），不能做种子式行为测试——此处钉住该分工防止回写。
        self::assertTrue(
            \method_exists(DictionaryWriteTransactionTest::class, 'testLegacyNewlineWordUpsertIsWritableWhenSeededInSourceDictionary'),
            'sqlite fixture behavioral coverage must exist'
        );
    }

    public function testValidateTranslationIgnoresSourceWordBom(): void
    {
        // D-FW-17 死锁 2：源词含 U+FEFF 不得把合格译文误标「译文乱码」。
        $ref = new \ReflectionClass(AiTranslationService::class);
        $instance = $ref->newInstanceWithoutConstructor();
        $method = $ref->getMethod('validateTranslation');
        $method->setAccessible(true);

        $verdict = $method->invoke($instance, "\u{FEFF}长安汉服", 'Chang’an Hanfu attire', 'es_ES');
        self::assertNull($verdict, 'source-word BOM must not mark the translation garbled');

        // 译文侧乱码仍然拒收。
        $verdict = $method->invoke($instance, '干净词', "bad\u{FFFD}translation", 'es_ES');
        self::assertIsString($verdict, 'garbled translation must still be rejected');

        // 占位符缺失仍然拒收。
        $verdict = $method->invoke($instance, '共 %{1} 条', 'sin marcador', 'es_ES');
        self::assertIsString($verdict, 'missing token must still be rejected');
    }

    public function testWritePathsUseGrandfatheredGateContract(): void
    {
        // 静态契约：译文写入通道全部走 assertWordForTranslationWrite；
        // 采集/注册通道保持 assertWord。防后续漂移回退。
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }
        $writePaths = [
            'app/code/Weline/I18n/Service/AiTranslationService.php',
            'app/code/Weline/I18n/Service/DictionaryEntryAiTranslateService.php',
            'app/code/Weline/I18n/Controller/Backend/Dictionary.php',
            'app/code/Weline/I18n/Model/Locale/Dictionary.php',
        ];
        foreach ($writePaths as $rel) {
            $src = (string)\file_get_contents((string)\BP . $rel);
            self::assertStringContainsString('assertWordForTranslationWrite', $src, "$rel must use the grandfathered write gate");
        }
        $collectPaths = [
            'app/code/Weline/I18n/Observer/CollectTranslations.php',
            'app/code/Weline/I18n/Observer/DictionaryRegisterObserver.php',
        ];
        foreach ($collectPaths as $rel) {
            $src = (string)\file_get_contents((string)\BP . $rel);
            self::assertStringNotContainsString('assertWordForTranslationWrite', $src, "$rel must stay on the strict gate — new keys must never be grandfathered");
        }
    }
}
