<?php
declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * en_US.csv 卫生契约（2026-11-28 批7杂项大扫后固化）：
 *
 * 任何模块 en_US.csv 中不得再出现「含汉字的恒等拷贝行」（key === value 且 key 含
 * CJK）。这类行是补译欠账：运行时会被各层 isUsable/identity 语义跳过，词条回落到
 * 原中文——在 DB-lite 通道（安装期、维护页、DictionaryCompiler 初始播种）直接漏
 * 中文上 en_US 店面。3761+ 行大扫已清零（生产 DB 译文回填 + 少量手工补译），
 * 本契约防回潮：新词条进 CSV 必须带真译文，或留给 i18n export 管线回填。
 *
 * 注意：非中文恒等行（Hanfu,Hanfu / Silk,Silk 等显式同文翻译）是合法语义，不在禁止之列。
 */
final class EnUsCsvNoHanIdentityContractTest extends TestCase
{
    public function testNoHanIdentityRowsInAnyModuleEnUsCsv(): void
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }

        $violations = [];
        foreach (\glob((string)\BP . 'app/code/*/*/i18n/en_US.csv') ?: [] as $csv) {
            $handle = \fopen($csv, 'r');
            if ($handle === false) {
                continue;
            }
            // Runtime truth: BOM skipped exactly like Parser/I18nCsvCodec/TranslationResolver.
            $bom = \fread($handle, 3);
            if ($bom !== "\xEF\xBB\xBF") {
                \rewind($handle);
            }
            $line = 0;
            while (($row = \fgetcsv($handle, 100000, ',', '"', '\\')) !== false) {
                $line++;
                if (\count($row) < 2) {
                    continue;
                }
                $key = \trim((string)$row[0]);
                $value = \trim((string)$row[1]);
                if ($key !== '' && $key === $value && \preg_match('/[\x{4e00}-\x{9fff}]/u', $key) === 1) {
                    $violations[] = \str_replace((string)\BP, '', $csv) . ':' . $line . ' ' . \mb_substr($key, 0, 60);
                }
            }
            \fclose($handle);
        }

        self::assertSame(
            [],
            $violations,
            "Han identity-copy rows in en_US.csv must stay at zero (supply a real translation or let the export pipeline fill it):\n"
            . \implode("\n", \array_slice($violations, 0, 20)),
        );
    }
}
