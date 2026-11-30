<?php
declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\I18n\Service\TranslationResolver;

/**
 * BOM 回归（2026-11-28 批7杂项）：
 *
 * 几乎所有模块 i18n/{locale}.csv 都被 I18nCsvCodec 写成 BOM 前缀（Excel 友好）。
 * TranslationResolver::moduleWords() 此前不跳 BOM：文件首行 key 会以
 * "\xEF\xBB\xBF\"…\"" 形态落入词袋，永远匹配不到裸 key——首行词条在本
 * resolver 通道内不可达（Parser/I18nCsvCodec 两条主通道早就跳 BOM）。
 *
 * 本测试用 Weline_Mail 的真实 BOM 前缀 CSV 首行做端到端断言：
 *   BOM+"企业邮箱邮件已发送","Work mailbox email sent"
 * 必须能被裸 key「企业邮箱邮件已发送」解析出英文值。
 */
final class TranslationResolverBomHandlingTest extends TestCase
{
    public function testFirstRowOfBomPrefixedModuleCsvIsReachable(): void
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }

        // 前置事实：Weline_Mail en_US.csv 确实是 BOM 前缀，且首行 key 如下。
        $csv = (string)\BP . 'app/code/Weline/Mail/i18n/en_US.csv';
        self::assertFileExists($csv);
        $raw = (string)\file_get_contents($csv);
        self::assertStringStartsWith("\xEF\xBB\xBF", $raw, 'fixture premise: Mail CSV must stay BOM-prefixed');

        $firstLine = \strtok(\substr($raw, 3), "\n");
        self::assertIsString($firstLine);
        [$key, $expected] = \array_pad(\str_getcsv((string)$firstLine, ',', '"', '\\'), 2, '');
        self::assertNotSame('', $key);
        self::assertNotSame('', $expected);
        self::assertNotSame($key, $expected, 'fixture premise: first row must be a real translation, not identity');

        $resolver = new TranslationResolver();
        $actual = $resolver->translate($key, 'en_US', ['Weline_Mail']);

        self::assertSame(
            $expected,
            $actual,
            'first row of a BOM-prefixed module CSV must resolve — regression guard for BOM skip in moduleWords()',
        );
    }

    public function testSourceHasBomSkipContract(): void
    {
        // 源码契约：moduleWords 必须在 fgetcsv 循环前 fread/rewind 跳 BOM。
        $src = (string)\file_get_contents(
            \dirname(__DIR__, 3) . '/Service/TranslationResolver.php'
        );
        $pos = \strpos($src, 'function moduleWords(');
        self::assertNotFalse($pos);
        $body = \substr($src, (int)$pos, (int)((\strpos($src, 'function isUsableModuleTranslation') ?: \strlen($src)) - $pos));
        self::assertStringContainsString('\xEF\xBB\xBF', $body);
        self::assertMatchesRegularExpression('/fread\(\s*\$handle\s*,\s*3\s*\)/', $body);
    }
}
