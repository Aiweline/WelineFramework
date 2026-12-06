<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\I18n\Service\I18nCsvCodec;

final class I18nCsvCodecTest extends TestCase
{
    public function testIsModuleCsvLocaleOnlyBaselineZhEn(): void
    {
        self::assertTrue(I18nCsvCodec::isModuleCsvLocale('zh_Hans_CN'));
        self::assertTrue(I18nCsvCodec::isModuleCsvLocale('en_US'));
        self::assertTrue(I18nCsvCodec::isModuleCsvLocale('en-US'));
        self::assertFalse(I18nCsvCodec::isModuleCsvLocale('ja_JP'));
        self::assertFalse(I18nCsvCodec::isModuleCsvLocale('hi_IN'));
        self::assertFalse(I18nCsvCodec::isModuleCsvLocale('zh_Hant_TW'));
        self::assertSame(['zh_Hans_CN', 'en_US'], I18nCsvCodec::MODULE_CSV_LOCALES);
    }

    public function testIsGarbledTextDetectsBomAndReplacementChar(): void
    {
        self::assertTrue(I18nCsvCodec::isGarbledText(I18nCsvCodec::UTF8_BOM . '无权限访问重定向前'));
        self::assertTrue(I18nCsvCodec::isGarbledText("坏\u{FFFD}键"));
        self::assertFalse(I18nCsvCodec::isGarbledText('无权限访问重定向前'));
        self::assertSame('', I18nCsvCodec::normalizeWord(I18nCsvCodec::UTF8_BOM . '权限'));
    }

    public function testIsJunkTranslationRejectsIncompleteJsonFragments(): void
    {
        self::assertTrue(I18nCsvCodec::isJunkTranslation('['));
        self::assertTrue(I18nCsvCodec::isJunkTranslation(']'));
        self::assertTrue(I18nCsvCodec::isJunkTranslation('{}'));
        self::assertTrue(I18nCsvCodec::isJunkTranslation('","'));
        self::assertFalse(I18nCsvCodec::isJunkTranslation('VIP0 初级'));
        self::assertFalse(I18nCsvCodec::isJunkTranslation('ভিআইপি০ প্রাথমিক'));
        self::assertFalse(I18nCsvCodec::isJunkTranslation(''));
    }

    public function testIsUntranslatedEchoRejectsCrossLanguageIdentity(): void
    {
        self::assertSame('zh', I18nCsvCodec::localeLanguageTag('zh_Hans_CN'));
        self::assertSame('ga', I18nCsvCodec::localeLanguageTag('ga_IE'));
        self::assertSame('en', I18nCsvCodec::localeLanguageTag('en-US'));

        self::assertTrue(I18nCsvCodec::isUntranslatedEcho(
            '编译后缓存已清理',
            '编译后缓存已清理',
            'zh_Hans_CN',
            'ga_IE',
        ));
        self::assertTrue(I18nCsvCodec::isUntranslatedEcho(
            'Hello',
            'Hello',
            'en_US',
            'fr_FR',
        ));
        // 同语言主标签允许相同（品牌名 / en_US↔en_GB）
        self::assertFalse(I18nCsvCodec::isUntranslatedEcho(
            'Weline',
            'Weline',
            'en_US',
            'en_GB',
        ));
        self::assertFalse(I18nCsvCodec::isUntranslatedEcho(
            '编译后缓存已清理',
            'Compiled cache cleared',
            'zh_Hans_CN',
            'en_US',
        ));
    }

    public function testReadWordsDropsGarbledRowsInsteadOfSalvaging(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'i18n-bom-');
        self::assertNotFalse($tmp);

        // One file-level BOM, then a garbled key row, then a clean row.
        $payload = I18nCsvCodec::UTF8_BOM
            . I18nCsvCodec::UTF8_BOM . "无权限访问重定向前,\"第一次\"\n"
            . str_repeat(I18nCsvCodec::UTF8_BOM, 3) . "无权限访问重定向前,\"第二次\"\n"
            . "按模块筛选,\"Фильтр\"\n";
        file_put_contents($tmp, $payload);

        try {
            $words = I18nCsvCodec::readWords($tmp);
            self::assertArrayNotHasKey('无权限访问重定向前', $words);
            self::assertSame(['按模块筛选' => 'Фильтр'], $words);
        } finally {
            @unlink($tmp);
        }
    }

    public function testWriteWordsDropsGarbledKeysAndDoesNotWriteThem(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'i18n-round-');
        self::assertNotFalse($tmp);

        try {
            $map = [
                I18nCsvCodec::UTF8_BOM . '元数据' => 'Метаданные',
                '按模块筛选' => 'Фильтр по модулям',
            ];
            I18nCsvCodec::writeWords($tmp, $map);
            $raw = (string)file_get_contents($tmp);
            self::assertTrue(str_starts_with($raw, I18nCsvCodec::UTF8_BOM));
            self::assertStringNotContainsString("\n" . I18nCsvCodec::UTF8_BOM, $raw);
            self::assertStringNotContainsString('元数据', $raw);

            $words = I18nCsvCodec::readWords($tmp);
            self::assertSame(['按模块筛选' => 'Фильтр по модулям'], $words);
        } finally {
            @unlink($tmp);
        }
    }

    public function testSanitizeFileDropsGarbledRows(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'i18n-sanitize-');
        self::assertNotFalse($tmp);
        file_put_contents(
            $tmp,
            I18nCsvCodec::UTF8_BOM
            . str_repeat(I18nCsvCodec::UTF8_BOM, 2) . "权限,\"A\"\n"
            . "干净键,\"B\"\n"
            . str_repeat(I18nCsvCodec::UTF8_BOM, 2) . "权限,\"C\"\n"
        );

        try {
            $result = I18nCsvCodec::sanitizeFile($tmp);
            self::assertTrue($result['changed']);
            self::assertSame(1, $result['words']);
            self::assertGreaterThanOrEqual(2, $result['dropped']);
            self::assertSame(['干净键' => 'B'], I18nCsvCodec::readWords($tmp));
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * D-FW-16（2026-11-28）：混语沙拉检测契约。
     *
     * 样本全部取自 2026-09 大批次退化实证与 2026-11 健康批次对照：
     * 残缺翻译（英文功能词骨架 / 非 CJK 目标产出中文残块）必须拒收；
     * 合法译文（含北欧语合法词碰撞、占位符 CJK 字面量）不得误杀。
     */
    public function testIsMixedLanguageSaladCatchesSeptemberDegradation(): void
    {
        $polluted = [
            ['Coincidir AI estilo by brief', 'es_ES'],
            ['Proyecto dominio is inválido.', 'es_ES'],
            ['Tienda environment is incompatible con warehouse modo', 'es_ES'],
            ['Transaction número is faltante in callback datos', 'es_ES'],
            ['Este formulario is protegido by Google reCAPTCHA', 'es_ES'],
            ['Módulo artifact is faltante etc/module.php: %{1}', 'es_ES'],
            ['查看', 'ar_SA'],
            ['اختر مُ适配ر PHP لـ Windows', 'ar_SA'],
            ['官方平台应用商店回声', 'ru_RU'],
        ];
        foreach ($polluted as [$translation, $locale]) {
            self::assertTrue(
                I18nCsvCodec::isMixedLanguageSalad($translation, $locale),
                "polluted row must be rejected: [{$locale}] {$translation}"
            );
        }
    }

    public function testIsMixedLanguageSaladToleratesLegitimateTranslations(): void
    {
        $clean = [
            // 单汉字容忍（借词/专有名词）
            ['谜', 'de_DE'],
            // NOV 实证合法残留：占位符与文件路径里的 CJK 字面量
            ['Previżjoni default: tuża l-qoxra tal-proġett /~site/{站点}, bi', 'mt_MT'],
            // en 目标不启用（源串回声合法场景多）
            ['共 %{1} backup batches.', 'en_US'],
            ['Authoritative docs: app/code/Weline/Ai/doc/智能体(Agent)增强计划.md', 'en_US'],
            // 干净 NOV 批次 es 样本
            ['Contraer capa flotante', 'es_ES'],
            ['Orquestación a pantalla completa: oculta la columna izquierda', 'es_ES'],
            ['Zoom del lienzo (también con Ctrl/⌘ + rueda del mouse)', 'es_ES'],
            // 干净 fr（par/pour 不在严格集）
            ['Saisissez la clé publique DKIM réelle générée par Stalwart', 'fr_FR'],
            ['Resaisissez le nouveau mot de passe pour confirmer', 'fr_FR'],
            ['Saisissez votre adresse', 'fr_FR'],
            // 北欧语合法词碰撞：da 的 by（城市）/ is（冰淇淋）不入集
            ['Besøg byen i morgen', 'da_DK'],
            ['is med chokolade', 'da_DK'],
            // CLI flag 字面量里的 from/to 是开关不是英语（D-FW-16 二轮重翻批实证误杀）
            ['É obrigatório fornecer --domain, --from, --to e o --instance do projeto de destino.', 'pt_BR'],
            ['Alle Versandkanäle sind bereits gebunden. Nutzen Sie --split für ein neues Postfach.', 'de_DE'],
        ];
        foreach ($clean as [$translation, $locale]) {
            self::assertFalse(
                I18nCsvCodec::isMixedLanguageSalad($translation, $locale),
                "legitimate translation must not be rejected: [{$locale}] {$translation}"
            );
        }
    }

    /**
     * /iu 修饰符契约：无 /u 时 \b 在多字节 UTF-8 内部错位，
     * identitásadatai 内的 that、bakvinnusvæðis 内的 is 会误中（NOV mass-scan 实证）。
     */
    public function testIsMixedLanguageSaladRespectsUnicodeWordBoundaries(): void
    {
        self::assertFalse(
            I18nCsvCodec::isMixedLanguageSalad('A(z) %{1} rendszerfiók identitásadatai nem módosíthatók', 'hu_HU'),
            'that inside identitásadatai must not hit'
        );
        self::assertFalse(
            I18nCsvCodec::isMixedLanguageSalad('Útlit bakvinnusvæðis er ákvarðað af kerfisstillingum', 'is_IS'),
            'is inside bakvinnusvæðis must not hit'
        );
    }

    /**
     * D-FW-17（2026-11-29）：尖括号占位符在沙拉检测前剥离——token 门要求
     * `<\/?[A-Za-z][^>]*>` 原样保留，不剥离则 CJK 内容占位符被两门互相否决
     * （结构性死锁：retranslate 批 es/de 多词实证，任何译文都无法落库）。
     */
    public function testIsMixedLanguageSaladScrubsAngleBracketTokens(): void
    {
        // retranslate 批实证死锁词：译文原样保留 <WLS端口> 占位符必须放行。
        self::assertFalse(
            I18nCsvCodec::isMixedLanguageSalad(
                'Complete primero el arranque de WLS y Managed Nginx; si solo prueba el origen interno, debe usar explícitamente -p <WLS端口>.',
                'es_ES',
            ),
            'verbatim <WLS端口> token must not trip the CJK-residue rule'
        );
        self::assertFalse(
            I18nCsvCodec::isMixedLanguageSalad(
                'Bitte geben Sie --owner=<WLS实例名> an; Managed Nginx akzeptiert keine nicht zugeordnete Origin-Übernahme',
                'de_DE',
            ),
            'verbatim <WLS实例名> token must not trip the CJK-residue rule'
        );
        self::assertFalse(
            I18nCsvCodec::isMixedLanguageSalad(
                'Fehler: Branch muss angegeben werden (-b <分支名>) oder branch_default in der Konfiguration gesetzt sein',
                'de_DE',
            ),
            'verbatim <分支名> token must not trip the CJK-residue rule'
        );
        // CJK 残块在占位符之外仍然拒收——剥离只豁免 token 字面量。
        self::assertTrue(
            I18nCsvCodec::isMixedLanguageSalad('Fehler 端口 beim Arranque', 'de_DE'),
            'CJK residue outside tokens must still be rejected'
        );
    }

    /**
     * D-FW-19（2026-11-29）：引号逐字引用段剥离 + 专名嵌入停用词豁免契约。
     *
     * 样本全部取自 de/fr 战役清理轮（02:15）实证：
     * - fr PayPal sandbox 引导句被沙拉门拒收——« Log in with PayPal » 里的 with
     *   + Manage/Advanced Settings/Sandbox/Return URL 界面英文名推过拉丁词阈值；
     * - de Instagram 两条——产品名「Instagram API with Instagram Login」无引号逐字
     *   保留，with 夹在两个大写词之间必命中，两次 retry 仍拒。
     * 对照组（真污染）必须仍然拒收；fr apostrophe 不得被单引号对误剥。
     */
    public function testIsMixedLanguageSaladScrubsQuotedVerbatimSpans(): void
    {
        $pass = [
            // 战役实证 1：fr PayPal sandbox 引导句（team-lead 指定契约样本）。
            ['Sur la même page Default Application (Sandbox), descendez jusqu\'à Features → Add-on services → « Log in with PayPal » : cochez puis cliquez sur Manage / Advanced Settings, et n\'enregistrez dans Return URL que le callback unifié ci-dessous.', 'fr_FR'],
            // 战役实证 2：de Instagram 产品名无引号逐字保留（专名嵌入豁免主样本）。
            ['Instagram API with Instagram Login stellt in der Regel keine E-Mail bereit. Diese Website pflegt die Bindung über eine interne Platzhalter-Adresse.', 'de_DE'],
            // 战役实证 3：de Instagram 后台配置串（第二条契约样本）。
            ['Der Händler muss im Backend Instagram App ID / Secret (Instagram-API mit Instagram-Login) konfigurieren und den Frontend-Einstieg aktivieren.', 'de_DE'],
            // 中文直角引号包裹的 verbatim 标签（源串同款形态）。
            ['Cochez 「Log in with PayPal」 puis cliquez sur Manage.', 'fr_FR'],
            // 德语低引号 „…“（de 批实证在用的引号形态）。
            ['Bitte aktivieren Sie „Log in with PayPal“ und speichern Sie.', 'de_DE'],
            // 整句逐字引用剥完为空 = 放行（语义正确：整句引用本来就是合法操作）。
            ['"Log in with PayPal"', 'fr_FR'],
            // 直单引号对（词边界哨兵内）。
            ['Cochez \'Log in with PayPal\' puis confirmez.', 'fr_FR'],
        ];
        foreach ($pass as [$translation, $locale]) {
            self::assertFalse(
                I18nCsvCodec::isMixedLanguageSalad($translation, $locale),
                "quoted verbatim / proper-noun translation must not be rejected: [{$locale}] {$translation}"
            );
        }

        // 对照组：真污染仍然拒收（team-lead 指定）。
        self::assertTrue(
            I18nCsvCodec::isMixedLanguageSalad('Transaction número is faltante in callback datos', 'es_ES'),
            'control polluted row must still be rejected'
        );
        // 引号外的功能词骨架不豁免——剥离只豁免引号内。
        self::assertTrue(
            I18nCsvCodec::isMixedLanguageSalad('Cochez la case is obligatorio with confirmación', 'es_ES'),
            'function-word skeleton outside quotes must still be rejected'
        );
        // 专名豁免不扩散：只有一侧大写不算专名，小写行文中的 is 仍计罪。
        self::assertTrue(
            I18nCsvCodec::isMixedLanguageSalad('Apple is obligatorio para todos', 'es_ES'),
            'stop word with only one capitalized neighbor must still count'
        );
    }

    /**
     * D-FW-19 边界：fr apostrophe（l'option / d'accord）不得被直单引号对误剥——
     * 误剥会把合法行文掏空甚至错位出假命中；纯 CJK 引号段不剥（中文引用合法）。
     */
    public function testIsMixedLanguageSaladDoesNotStripApostrophesOrCjkQuotes(): void
    {
        // l'option 的 apostrophe 若被当引号对，'option ' 段会被误剥——
        // 本句无命中本该放行，主要验证不引入回归误判或崩溃。
        self::assertFalse(
            I18nCsvCodec::isMixedLanguageSalad('Saisissez l\'adresse de l\'expéditeur pour confirmer', 'fr_FR'),
            'french apostrophes must not be mangled by the quote scrub'
        );
        // 引号内纯 CJK 段按设计不剥（team-lead spec 第 1 条）——它们继续接受
        // 规则 1 的 CJK 残块计数：fr 译文里 4 个汉字即使在引号内也仍是沙拉证据。
        self::assertTrue(
            I18nCsvCodec::isMixedLanguageSalad('Consultez la section 「账户设置」 du panneau', 'fr_FR'),
            'pure-CJK quoted span is intentionally not scrubbed: CJK residue rule still applies'
        );
        // 引号剥离不影响引号外扫描：CJK 引号段之外有英文骨架仍按规则 2 拒收。
        self::assertTrue(
            I18nCsvCodec::isMixedLanguageSalad('Consultez 「设置」 is obligatorio with confirmación', 'fr_FR'),
            'function-word skeleton outside CJK quotes must still be rejected'
        );
    }
}

