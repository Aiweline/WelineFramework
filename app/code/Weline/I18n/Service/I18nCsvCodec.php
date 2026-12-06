<?php

declare(strict_types=1);

namespace Weline\I18n\Service;

/**
 * Unified UTF-8 CSV codec for module i18n/{locale}.csv files.
 *
 * Contract:
 * - Encoding is UTF-8.
 * - At most one leading file-level UTF-8 BOM may be written (Excel-friendly).
 * - BOM / U+FFFD must never become part of a translation key or value.
 * - Garbled rows (key or value contains BOM bytes, U+FEFF, or U+FFFD) are dropped
 *   one-by-one — never abort the whole batch/file rewrite because of a single bad row;
 *   missing words can be translated again on the next run.
 * - Writers normalize clean keys, dedupe (last value wins), then rewrite the file.
 */
final class I18nCsvCodec
{
    public const UTF8_BOM = "\xEF\xBB\xBF";

    /**
     * 官方框架模块 Git 瘦身基线：允许落盘的 locale CSV。
     * 其它语种默认进系统词典，避免多 locale CSV 撑爆框架仓。
     * 这不是「非框架/第三方模块禁止其它 locale CSV」——见 I18n/doc/模块翻译CSV规范.md。
     */
    public const MODULE_CSV_LOCALES = ['zh_Hans_CN', 'en_US'];

    /**
     * 是否属于官方框架模块写回门禁允许的 locale（中英基线）。
     * 用于本仓官方模块 AI/工具写回路径；非框架模块交付约定可自备其它 locale CSV。
     */
    public static function isModuleCsvLocale(string $localeCode): bool
    {
        $normalized = trim(str_replace('-', '_', $localeCode));

        return in_array($normalized, self::MODULE_CSV_LOCALES, true);
    }

    /**
     * True when the raw cell is unsafe to persist (BOM pollution or replacement chars).
     */
    public static function isGarbledText(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        if (str_contains($value, self::UTF8_BOM) || str_contains($value, "\u{FEFF}") || str_contains($value, "\u{FFFD}")) {
            return true;
        }

        return false;
    }

    /**
     * True when a stored/AI translation is structural garbage (e.g. truncated JSON "["),
     * not real locale copy. Empty string is not junk — callers treat empty separately.
     */
    public static function isJunkTranslation(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }

        if (preg_match('/^[\[\]\{\}\s,",\'\\\\]+$/u', $value) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Locale → 语言主标签（en_US→en，zh_Hans_CN→zh）。用于跨语种「回声」判定。
     */
    public static function localeLanguageTag(string $locale): string
    {
        $locale = str_replace('-', '_', trim($locale));
        if ($locale === '') {
            return '';
        }
        $parts = explode('_', $locale);
        $lang = strtolower((string)($parts[0] ?? ''));

        return $lang;
    }

    /**
     * D-FW-16（2026-11-28）混语沙拉检测：译文残缺翻译的典型形态。
     *
     * 2026-09 大批次退化实证：
     * - es 系 `Coincidir AI estilo by brief`、`Transaction número is faltante in callback datos`
     *   （英文功能词骨架 + 目标语词汇的皮囊）；
     * - 非 CJK 目标语产出中文残块（ar_SA 的 check→查看、de_DE 的 puzzle→谜）。
     *
     * 精度优先设计（宁缺勿滥——误判拒译的代价是重跑，误放污染是用户可见事故）：
     * 1. CJK 残留规则只在「目标语非 CJK 系」时启用，且先剥离占位符 %{n}/
     *    {{var}} 与类路径字面量（含 / 或 .php/.md 的片段）——NOV 批次实证这些
     *    是合法残留（`{站点}`、`智能体(Agent)增强计划.md`）。≥2 个汉字才算残块，
     *    单字容忍（专有名词/借词）。
     * 2. 拉丁系目标（非英语）英文功能词规则：≥2 个**不同**严格功能词整词命中。
     *    集合刻意收窄到在主流拉丁语言里几乎不成常用词的高 discriminator
     *    （is/are/was/were/the/with/from/that/this/by 之外的全部剔除；
     *    and/or/for/of 在丹麦语/法语等是合法常用词，不入集）。by 本身在丹麦语
     *    合法，但「by + 另一功能词共现」在丹麦语正常文本里概率极低，精度可接受。
     * 3. en/目标语为英语或 CJK 目标时不启用规则 2。
     */
    public static function isMixedLanguageSalad(string $translation, string $targetLocale): bool
    {
        $translation = trim($translation);
        if ($translation === '') {
            return false;
        }
        $lang = self::localeLanguageTag($targetLocale);
        if ($lang === '') {
            return false;
        }

        // 规则 1：非 CJK 目标语的 CJK 残块。
        if (!in_array($lang, ['zh', 'ja', 'ko'], true)) {
            $scrubbed = (string)preg_replace('/%\{\d+\}|\{\{[^}]*\}\}|\{\%[^%]*\%\}/u', ' ', $translation);
            // D-FW-17（2026-11-29）：含 CJK 的尖括号段同档剥离（与 %{n}/{{var}} 同待遇）。
            // AiTranslationService::tokenPatterns 要求 `<\/?[A-Za-z][^>]*>` 原样保留——
            // `<WLS端口>` 这类「ASCII 起头 + CJK 内容」占位符在译文里必带 ≥2 汉字，
            // 不剥离则同一字节序列被占位符门和沙拉门互相否决（结构性死锁，retranslate
            // 批 es/de 多词实证：任何译文都无法落库）。`<分支名>` 这类 CJK 起头的伪
            // 占位符不被 token 门钉死，但后端文档串的合法译文普遍原样保留——同理豁免。
            // 只剥「含 CJK 的 <…> 段」：纯 ASCII 标签/占位符本就不贡献汉字计数无需处理；
            // 尖括号内的 CJK 只能是占位符/标签属性材料，永远不是沙拉证据——括号外
            // 的 CJK 残块召回不受影响。
            $scrubbed = (string)preg_replace(
                '/<[^>]*[\x{4e00}-\x{9fff}][^>]*>/u',
                ' ',
                (string)$scrubbed
            );
            // 剥离类路径/文件名字面量（含目录分隔或扩展名），它们合法携带源语言片段。
            $scrubbed = (string)preg_replace('/[^\s\/]*(?:\/[^\s]+)+(?:\.\w+)?/u', ' ', $scrubbed);
            $scrubbed = (string)preg_replace('/\S+\.(?:php|md|phtml|js|css|csv|json)\b/iu', ' ', $scrubbed);
            if (preg_match_all('/[\x{4e00}-\x{9fff}]/u', (string)$scrubbed) >= 2) {
                return true;
            }
        }

        // 规则 2：拉丁系非英目标的英文功能词骨架。
        // 双命中即捕；单命中要求 ≥4 个拉丁词的多词环境（单词/二词 UI 标签容忍）。
        // 逐词退化翻译的真实形态多是「目标语词汇 + 英文功能词/内容词」——主停用词
        // 只有一个也足以定罪（实证：Proyecto dominio is inválido / Transaction
        // número is faltante in callback datos）。
        // 北欧语调谐：da/nb/sv 里 is（冰/冰淇淋）、by（城市）是合法常用词，剔除。
        if ($lang !== 'en' && !in_array($lang, ['zh', 'ja', 'ko'], true)) {
            // D-FW-16 二轮（2026-11-28）：CLI flag 字面量先剥离再扫描。
            // `--from`/`--to`/`--instance` 里的 from/to 是命令行开关字面量而非英语文本，
            // 合法译文引用 CLI 用法（后台文档串）时 \bfrom\b 命中即误杀——重翻批实证
            // pt_BR「É obrigatório fornecer --domain, --from, --to e o --instance ...」被永久拒收。
            // 真污染召回不受影响：退化批的功能词骨架从不以 flag 形态出现。
            $translation = (string)preg_replace('/(?<![\w-])--[A-Za-z][A-Za-z0-9_-]*|(?<![\w-])-[A-Za-z](?![\w-])/', ' ', $translation);
            // D-FW-19（2026-11-29）：引号包裹的逐字引用段先剥离再扫描。
            // de/fr 战役清理轮实证：「Sur la même page Default Application (Sandbox)...
            // « Log in with PayPal » : cochez puis cliquez sur Manage / Advanced Settings...」
            // 被拒——引号内 verbatim UI 标签（with）+ Manage/Advanced Settings/Sandbox/Return URL
            // 等界面英文名把拉丁词计数推过 ≥4 阈值，单命中+多词环境即定罪。
            // 与 CLI flag/路径剥离同一哲学：真污染（英文骨架+目标语皮囊）从不在引号内。
            // 设计要点：
            // 1. 只剥「含拉丁字母」的引号段——纯 CJK 引号段不剥（避免误伤中文引用）；
            // 2. 括号外文本照扫——退化译文不带引号，召回无损；
            // 3. 整句被引号包裹剥完为空=无命中=放行——整句逐字引用本来就是合法操作；
            // 4. 直单引号必须带词边界哨兵：否则 fr 的 l'option 'X' 会跨 apostrophe
            //    误剥（'option '），d'accord 类双 apostrophe 组合被哨兵排除。
            // 引号对覆盖：「」、“”、《》、«»、„“（德语低引号，de 批实证在用）、直双引号、直单引号。
            $latinLetter = 'A-Za-z\x{00c0}-\x{024f}';
            $translation = (string)preg_replace(
                '/「[^」]*[' . $latinLetter . '][^」]*」'
                . '|“[^”]*[' . $latinLetter . '][^”]*”'
                . '|《[^》]*[' . $latinLetter . '][^》]*》'
                . '|«[^»]*[' . $latinLetter . '][^»]*»'
                . '|„[^“]*[' . $latinLetter . '][^“]*“'
                . '|"[^"\n]*[' . $latinLetter . '][^"\n]*"'
                . '|(?<![\w' . $latinLetter . '])\'[^\'\n]*[' . $latinLetter . '][^\'\n]*\'(?![\w' . $latinLetter . '])'
                . '/u',
                ' ',
                $translation
            );
            $strict = ['is', 'are', 'was', 'were', 'the', 'with', 'from', 'that', 'this', 'by'];
            // 合法词碰撞矩阵（NOV 批次 mass-scan 实证）：
            // - da/nb/nn/sv：is（冰/冰淇淋）、by（城市）是常用词；
            // - ga（爱尔兰）：is 是系动词（Is maith liom）；
            // - hu（匈牙利）：is = 「也」；
            // - mt（马耳他）：is- 是连字符定冠词前缀（is-sistema），\b 必误中；
            // - ro（罗马尼亚）：are = 「有」（el/ea are）。
            $collisions = [
                'da' => ['is', 'by'], 'nb' => ['is', 'by'], 'nn' => ['is', 'by'], 'sv' => ['is', 'by'],
                'ga' => ['is'], 'hu' => ['is'], 'mt' => ['is'],
                'ro' => ['are'],
            ];
            if (isset($collisions[$lang])) {
                $strict = array_values(array_diff($strict, $collisions[$lang]));
            }
            $hits = [];
            foreach ($strict as $stop) {
                // /iu 双修饰缺一不可：无 /u 时 \b 在多字节 UTF-8 序列内部错位
                // （identitásadatai 内的 that、bakvinnusvæðis 内的 is 误中——
                // NOV 批次 mass-scan 实证的全是这类假阳性）。
                // D-FW-19：逐命中审阅而非一次 boolean——嵌入专名序列的小写功能词
                // 不计入。de 批实证：「Instagram API with Instagram Login」是产品名
                // 逐字引用（不带引号），with 夹在两个首字母大写/全大写词之间必命中，
                // 两次 retry 仍拒收。判定：停用词前后紧邻词（仅隔空白）都以大写开头
                // （[A-ZÀ-ž] 大写类或全大写词）即视为专名材料豁免——真污染的功能词
                // 骨架处于小写行文环境（Proyecto dominio is inválido：dominio/inválido
                // 皆小写）不受影响。
                if (preg_match_all('/\b' . $stop . '\b/iu', $translation, $stopMatches, PREG_OFFSET_CAPTURE) > 0) {
                    foreach ($stopMatches[0] as [$matched, $byteOffset]) {
                        if (!self::isProperNounEmbeddedStopWord($translation, (int)$byteOffset, strlen((string)$matched))) {
                            $hits[$stop] = true;
                            break;
                        }
                    }
                }
            }
            $hitCount = count($hits);
            if ($hitCount >= 2) {
                return true;
            }
            if ($hitCount === 1) {
                $latinWords = preg_match_all('/[A-Za-z\x{00c0}-\x{024f}]{2,}/u', $translation);
                if ($latinWords >= 4) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * D-FW-19：判定停用词命中是否嵌入专名序列（前后紧邻词均以大写开头）。
     *
     * 只向前/后跳过空白寻找紧邻词；邻近词必须是拉丁字母开头且首字母大写
     * （含带音符大写 À-ž 与全大写词如 API）。任一侧缺失/小写/非拉丁即不算专名。
     * $byteOffset/$byteLength 来自 preg_match_all(PREG_OFFSET_CAPTURE) 的字节偏移，
     * 与 substr 同单位。
     */
    private static function isProperNounEmbeddedStopWord(string $text, int $byteOffset, int $byteLength): bool
    {
        // \p{Lu} 只命中大写字母（含 À-Ž 等带音符大写），CJK 属 Lo 永不误中；
        // 后续字母限定拉丁系，避免跨文字混排污染判定。
        $capitalizedWord = '\p{Lu}[A-Za-z\x{00c0}-\x{024f}]*';

        $before = substr($text, 0, $byteOffset);
        if (preg_match('/(' . $capitalizedWord . ')\s+$/u', $before) !== 1) {
            return false;
        }

        $after = substr($text, $byteOffset + $byteLength);
        if (preg_match('/^\s+(' . $capitalizedWord . ')/u', $after) !== 1) {
            return false;
        }

        return true;
    }

    /**
     * 跨语种却与原文完全相同 → 视为 AI 未真正翻译（回声），不可当可用译文落库/确认。
     * 同语言主标签（如 en_US↔en_GB）允许相同（品牌名等）。
     */
    public static function isUntranslatedEcho(
        string $word,
        string $translation,
        string $sourceLocale,
        string $targetLocale,
    ): bool {
        $word = trim($word);
        $translation = trim($translation);
        if ($word === '' || $translation === '') {
            return false;
        }

        $same = function_exists('mb_strtolower')
            ? (mb_strtolower($word, 'UTF-8') === mb_strtolower($translation, 'UTF-8'))
            : (strtolower($word) === strtolower($translation));
        if (!$same) {
            return false;
        }

        $sourceLang = self::localeLanguageTag($sourceLocale);
        $targetLang = self::localeLanguageTag($targetLocale);
        if ($sourceLang === '' || $targetLang === '') {
            return false;
        }

        return $sourceLang !== $targetLang;
    }

    public static function stripBom(string $value): string
    {
        while ($value !== '' && str_starts_with($value, self::UTF8_BOM)) {
            $value = substr($value, strlen(self::UTF8_BOM));
        }

        $stripped = preg_replace('/^\x{FEFF}+/u', '', $value);

        return is_string($stripped) ? $stripped : $value;
    }

    /**
     * Returns a clean word, or '' when the input is garbled / empty (caller must skip).
     */
    public static function normalizeWord(string $word): string
    {
        if (self::isGarbledText($word)) {
            return '';
        }

        return trim($word);
    }

    /**
     * Returns a clean translation, or '' when the input is garbled (caller may skip the row).
     */
    public static function normalizeTranslation(string $translation): string
    {
        if (self::isGarbledText($translation) || self::isJunkTranslation($translation)) {
            return '';
        }

        return trim($translation);
    }

    /**
     * @param array<string, string> $translations
     * @return array<string, string>
     */
    public static function normalizeMap(array $translations): array
    {
        $normalized = [];
        foreach ($translations as $word => $translation) {
            if (self::isGarbledText((string)$word) || self::isGarbledText((string)$translation)) {
                continue;
            }
            $cleanWord = trim((string)$word);
            if ($cleanWord === '') {
                continue;
            }
            $normalized[$cleanWord] = trim((string)$translation);
        }

        return $normalized;
    }

    /**
     * @return array<string, string>
     */
    public static function readWords(string $csvFile): array
    {
        if ($csvFile === '' || !is_file($csvFile)) {
            return [];
        }

        $handle = fopen($csvFile, 'rb');
        if ($handle === false) {
            return [];
        }

        // Skip a single file-level BOM only; do not treat it as part of the first key.
        $bom = fread($handle, 3);
        if ($bom !== self::UTF8_BOM) {
            rewind($handle);
        }

        $words = [];
        while (($row = fgetcsv($handle, 100000, ',', '"', '\\')) !== false) {
            if (!is_array($row)) {
                continue;
            }
            $rawWord = (string)($row[0] ?? '');
            $rawTranslation = (string)($row[1] ?? '');
            // Drop garbled rows entirely — do not strip-and-keep.
            if (self::isGarbledText($rawWord) || self::isGarbledText($rawTranslation)) {
                continue;
            }
            $word = trim($rawWord);
            if ($word === '') {
                continue;
            }
            $words[$word] = trim($rawTranslation);
        }
        fclose($handle);

        return $words;
    }

    /**
     * @param array<string, string> $translations
     */
    public static function writeWords(string $csvFile, array $translations, bool $withFileBom = true): void
    {
        $dir = dirname($csvFile);
        if ($dir !== '' && !is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException((string)__('无法创建目录：%{1}', [$dir]));
        }

        $normalized = self::normalizeMap($translations);
        $handle = fopen($csvFile, 'wb');
        if ($handle === false) {
            throw new \RuntimeException((string)__('无法写入文件：%{1}', [$csvFile]));
        }

        if ($normalized !== []) {
            if ($withFileBom) {
                fwrite($handle, self::UTF8_BOM);
            }
            foreach ($normalized as $word => $translation) {
                fputcsv($handle, [$word, $translation], ',', '"', '\\');
            }
        }
        fclose($handle);
    }

    /**
     * Rewrite a CSV through read→drop-garbled→write so polluted rows are removed, not salvaged.
     *
     * @return array{words:int, changed:bool, dropped:int}
     */
    public static function sanitizeFile(string $csvFile, bool $withFileBom = true): array
    {
        if ($csvFile === '' || !is_file($csvFile)) {
            return ['words' => 0, 'changed' => false, 'dropped' => 0];
        }

        $before = file_get_contents($csvFile);
        $rawCount = self::countRawDataRows($csvFile);
        $words = self::readWords($csvFile);
        self::writeWords($csvFile, $words, $withFileBom);
        $after = file_get_contents($csvFile);
        $kept = count($words);

        return [
            'words' => $kept,
            'changed' => $before !== $after,
            'dropped' => max(0, $rawCount - $kept),
        ];
    }

    /**
     * Count non-empty CSV rows before garbled filtering (for sanitize stats).
     */
    private static function countRawDataRows(string $csvFile): int
    {
        $handle = fopen($csvFile, 'rb');
        if ($handle === false) {
            return 0;
        }

        $bom = fread($handle, 3);
        if ($bom !== self::UTF8_BOM) {
            rewind($handle);
        }

        $count = 0;
        while (($row = fgetcsv($handle, 100000, ',', '"', '\\')) !== false) {
            if (!is_array($row)) {
                continue;
            }
            if (trim((string)($row[0] ?? '')) === '' && trim((string)($row[1] ?? '')) === '') {
                continue;
            }
            $count++;
        }
        fclose($handle);

        return $count;
    }
}
