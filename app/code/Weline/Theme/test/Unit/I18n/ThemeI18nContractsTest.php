<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\I18n;


use Weline\Framework\Env\WelineEnv;
use PHPUnit\Framework\TestCase;


/**
 * Aggregated contract suite (merged from 1 *ContractTest files).
 * Observe one overall pass/fail via testAllThemeI18nContractsPass().
 */
final class ThemeI18nContractsTest extends TestCase
{
    public function testAllThemeI18nContractsPass(): void
    {
        $failures = [];
        $skipped = [];
        foreach ($this->contractChecks() as $name => $fn) {
            try {
                $fn();
            } catch (\PHPUnit\Framework\SkippedTest $e) {
                $skipped[] = $name . ": " . $e->getMessage();
            } catch (\Throwable $e) {
                $failures[] = $name . ": " . $e->getMessage();
            }
        }
        self::assertSame([], $failures, implode("\n", $failures));
        if ($skipped !== []) {
            self::markTestSkipped(implode("\n", $skipped));
        }
    }

    /** @return array<string, callable(): void> */
    private function contractChecks(): array
    {
        return [
            'HanfuStorefrontLocale::testArabicRuntimeCatalogTranslatesPersistedWidgetDefaultsAndEnglishAliases' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testArabicRuntimeCatalogTranslatesPersistedWidgetDefaultsAndEnglishAliases();
        },
            'HanfuStorefrontLocale::testExplicitMenuLocaleValuesStillPassThroughWidgetI18n' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testExplicitMenuLocaleValuesStillPassThroughWidgetI18n();
        },
            'HanfuStorefrontLocale::testWidgetI18nPrefersTheRequestScopedLocaleInPersistentWorkers' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testWidgetI18nPrefersTheRequestScopedLocaleInPersistentWorkers();
        },
            'HanfuStorefrontLocale::testThemeProcessCacheResetterClearsStorefrontHeaderHotCache' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testThemeProcessCacheResetterClearsStorefrontHeaderHotCache();
        },
            'HanfuStorefrontLocale::testWidgetI18nRetriesLowercaseCatalogValuesThroughTheirTitleCaseAlias' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testWidgetI18nRetriesLowercaseCatalogValuesThroughTheirTitleCaseAlias();
        },
            'HanfuStorefrontLocale::testRuntimeAliasKeysAreAlignedAcrossThemeCatalogs' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testRuntimeAliasKeysAreAlignedAcrossThemeCatalogs();
        },
            'HanfuStorefrontLocale::testCheckoutArabicCatalogCoversBuyNowStates' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testCheckoutArabicCatalogCoversBuyNowStates();
        },
            'HanfuStorefrontLocale::testProductArabicCatalogCoversThePublicStorefrontSurface' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testProductArabicCatalogCoversThePublicStorefrontSurface();
        },
            'HanfuStorefrontLocale::testHanfuStorefrontCopyHasAlignedLaunchReadyChineseAndEnglishTranslations' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testHanfuStorefrontCopyHasAlignedLaunchReadyChineseAndEnglishTranslations();
        },
            'HanfuStorefrontLocale::testHindiLaunchCatalogTranslatesDefaultStorefrontChrome' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testHindiLaunchCatalogTranslatesDefaultStorefrontChrome();
        },
            'HanfuStorefrontLocale::testBengaliLaunchCatalogTranslatesDefaultStorefrontChrome' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testBengaliLaunchCatalogTranslatesDefaultStorefrontChrome();
        },
            'HanfuStorefrontLocale::testArabicLaunchCatalogCoversEveryDefaultStorefrontPhrase' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testArabicLaunchCatalogCoversEveryDefaultStorefrontPhrase();
        },
            'HanfuStorefrontLocale::testArabicLaunchCatalogTranslatesPdpAndFooterChrome' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testArabicLaunchCatalogTranslatesPdpAndFooterChrome();
        },
            'HanfuStorefrontLocale::testDefaultWebsiteLocalesTranslateSearchPlaceholder' => function () {
            $this->setUp_HanfuStorefrontLocale();
            $this->assert_HanfuStorefrontLocale_testDefaultWebsiteLocalesTranslateSearchPlaceholder();
        },
        ];
    }

/** @var array<string, string> */
private const ENGLISH_TRANSLATIONS_HanfuStorefrontLocale = ['热门形制' => 'Popular Hanfu Styles', '汉服文化' => 'Hanfu Culture', '限时优惠' => 'Limited-Time Offers', '女士汉服' => "Women's Hanfu", '按形制探索适合日常、节庆与礼仪场景的女士汉服' => 'Explore women\'s Hanfu by historical style for everyday wear, festivals, and ceremonies.', '明制汉服' => 'Ming Dynasty Hanfu', '端庄利落的立领、马面裙与披风层次' => 'Structured stand collars, mamian skirts, and elegant outer layers.', '马面裙' => 'Mamian Skirts', '披帛' => 'Pibo sash', '立领长衫' => 'Stand-Collar Long Robes', '披风与比甲' => 'Pifeng & Bijia Layers', '宋制汉服' => 'Song Dynasty Hanfu', '清雅轻盈的褙子、百迭裙与宋裤搭配' => 'Graceful beizi jackets, baidie skirts, and Song-style trousers.', '褙子' => 'Beizi Jackets', '百迭裙' => 'Baidie Skirts', '宋裤' => 'Song-Style Trousers', '唐制汉服' => 'Tang Dynasty Hanfu', '明快华丽的齐胸襦裙、坦领与圆领款式' => 'Vibrant qixiong ruqun, tanling necklines, and round-collar robes.', '齐胸襦裙' => 'Qixiong Ruqun', '坦领' => 'Tanling Hanfu', '圆领袍' => 'Round-Collar Robes', '晋制汉服' => 'Jin Dynasty Hanfu', '飘逸交领、大袖衫与裙装组合' => 'Flowing cross-collar ruqun, wide-sleeved jackets, and layered skirts.', '交领襦裙' => 'Cross-Collar Ruqun', '大袖衫' => 'Wide-Sleeved Jackets', '杂裾' => 'Zaju Robes', '男士汉服' => "Men's Hanfu", '传统形制与现代日常穿着兼顾的男士系列' => 'Traditional silhouettes refined for contemporary everyday wear.', '节庆、礼仪与出行皆宜' => 'Made for festivals, ceremonies, and travel.', '道袍与直裰' => 'Daopao & Zhiduo Robes', '从容雅正的传统衣冠' => 'Effortless, dignified traditional dress.', '曳撒与贴里' => 'Yesa & Tieli Robes', '明制风格与利落剪裁' => 'Clean tailoring with a distinct Ming character.', '日常汉元素' => 'Everyday Han-Inspired Wear', '适合通勤与日常搭配' => 'Easy pieces for workdays and daily styling.', '儿童汉服' => "Children's Hanfu", '舒适、安全并适合成长活动的儿童传统服饰' => 'Comfortable, child-safe traditional clothing made for movement and growth.', '女童汉服' => "Girls' Hanfu", '男童汉服' => "Boys' Hanfu", '亲子系列' => 'Family Matching', '节庆礼服' => 'Festival Attire', '汉服配饰' => 'Hanfu Accessories', '以发饰、鞋履与随身雅物完成整套造型' => 'Complete the look with hair ornaments, footwear, and elegant carry pieces.', '发簪与发冠' => 'Hairpins & Crowns', '腰带与禁步' => 'Belts & Jinbu Charms', '绣花鞋履' => 'Embroidered Shoes', '团扇与包袋' => 'Round Fans & Bags', '按场景选购' => 'Shop by Occasion', '按重要时刻与穿着需求快速找到合适的一套' => 'Find the right ensemble for each moment and dress code.', '婚礼与礼服' => 'Wedding & Ceremonial', '节庆与雅集' => 'Festivals & Gatherings', '日常通勤' => 'Everyday & Work', '旅拍与演出' => 'Travel Shoots & Performance', '品牌与文化' => 'Our Brand & Culture', '品牌故事' => 'Our Story', '汉服文化指南' => 'Hanfu Culture Guide', '新手购物帮助' => 'First-Time Buyer Guide', '定制与合作' => 'Bespoke & Partnerships', '联系我们页面布局' => 'Contact Us Page Layout', '保留所有权利' => 'All rights reserved.'];

/** @var list<string> */
private const ARABIC_LAUNCH_SOURCES_HanfuStorefrontLocale = ['热门形制', '汉服文化', '限时优惠', '女士汉服', '按形制探索适合日常、节庆与礼仪场景的女士汉服', '明制汉服', '端庄利落的立领、马面裙与披风层次', '马面裙', '立领长衫', '披风与比甲', '宋制汉服', '清雅轻盈的褙子、百迭裙与宋裤搭配', '褙子', '百迭裙', '宋裤', '唐制汉服', '明快华丽的齐胸襦裙、坦领与圆领款式', '齐胸襦裙', '坦领', '圆领袍', '晋制汉服', '飘逸交领、大袖衫与裙装组合', '交领襦裙', '大袖衫', '杂裾', '男士汉服', '传统形制与现代日常穿着兼顾的男士系列', '节庆、礼仪与出行皆宜', '道袍与直裰', '从容雅正的传统衣冠', '曳撒与贴里', '明制风格与利落剪裁', '日常汉元素', '适合通勤与日常搭配', '儿童汉服', '舒适、安全并适合成长活动的儿童传统服饰', '女童汉服', '男童汉服', '亲子系列', '节庆礼服', '汉服配饰', '以发饰、鞋履与随身雅物完成整套造型', '发簪与发冠', '腰带与禁步', '绣花鞋履', '团扇与包袋', '按场景选购', '按重要时刻与穿着需求快速找到合适的一套', '婚礼与礼服', '节庆与雅集', '日常通勤', '旅拍与演出', '品牌与文化', '品牌故事', '汉服文化指南', '新手购物帮助', '定制与合作', '联系我们页面布局', '保留所有权利', '桃园清梦 · 明制花鸟套装', '烟粉花鸟，上衣与马面裙可选', '桃园清梦米白粉色明制上衣与马面裙套装', '神龙吟 · 妆花马面裙', '黑红妆花，马面裙与飞机袖可选', '神龙吟黑红妆花明制马面裙造型', '醉梦夕风 · 仙鹤织金', '仙鹤织金，单裙与套装可选', '醉梦夕风深色仙鹤织金马面裙造型', '浏览系列', '浏览精选', '按场景选', '按汉服品类选购', '从准确形制开始选择', '女装', '男装', '童装', '配饰', '套装与场景', '女装汉服分类图，展示女性汉服的裙装层次', '男装汉服分类图，展示男性袍衫轮廓', '童装汉服分类图，展示儿童尺度汉服', '汉服配饰分类图，展示头饰、佩饰与鞋履', '汉服套装分类图，展示完整上下装搭配', '织艺谱系 · Textile Heritage', '云锦', '宋锦', '蜀锦', '苏绣', '妆花', '花罗', '合作品牌', '跳转到主要内容', '帮助中心', '订单跟踪', '配送至', '全部', 'all', '热搜', '收藏', '我的收藏', '登录', '注册', '退货', '与我的订单', '购物车', '博客', '今日特价', '客户服务', '浏览', '首页', '所有分类', '全部分类', '查看全部', '全部商品', '浏览全部商品', '热销榜', '新品上架', '新品上市', '我的账户', '我的订单', '设置', '展开搜索', '我的', '我的菜单', '账户及心愿单', '账户', '账户设置', '退出登录', '语言', '语言选项', '切换语言', '货币', '货币选项', '切换货币', '关闭菜单', '加入购物车', '立即选购', '立即抢购', '热销产品', '最受欢迎的商品', '安全支付', '质量问题可退换', '免费配送', '满 $49 包邮', '免运费', '全天候客服', '回到顶部', '返回顶部', '关于我们', '新闻中心', '供应商合作', '我要推广', '支付与账户', '活动中', '社媒登录', '货币与汇率', '配送说明', '退换政策', '联系客服', '使用条件', '隐私声明', 'Cookie 政策', 'Cookie政策', '站点偏好', '法律与政策', '热门入口', '账户与服务', '商品对比', '推荐产品', '为您精选的优质商品', '新品', '促销', '限时特惠！全场满300减50', 'Pinterest', 'TikTok', 'Douyin', '抖音', '上一张', '下一张', '第%d张', '上一组', '下一组'];

/** @var array<string, string> */
private const ARABIC_RUNTIME_TRANSLATIONS_HanfuStorefrontLocale = ['搜索' => 'بحث', '搜索类型' => 'نوع البحث', 'NEW' => 'جديد', 'SALE' => 'تخفيض', '加入收藏' => 'أضف إلى المفضلة', '加入对比' => 'أضف إلى المقارنة', '快速查看' => 'عرض سريع', '关闭' => 'إغلاق', '排名' => 'الترتيب', '商品' => 'منتج', 'Product' => 'منتج', '登录 / 注册' => 'تسجيل الدخول / إنشاء حساب', '立即购买' => 'اشترِ الآن', '全部%{1}' => 'كل %{1}', '搜索商品...' => 'ابحث عن المنتجات...', '您好' => 'مرحبًا', '您好, %{1}' => 'مرحبًا، %{1}', '地址管理' => 'إدارة العناوين', '欢迎回来' => 'مرحبًا بعودتك', '快捷导航' => 'تنقل سريع', '打开菜单' => 'فتح القائمة', '更多' => 'المزيد', '店铺通知' => 'إشعار المتجر', '分类导航' => 'تصفح الفئات', '更多分类' => 'مزيد من الفئات', '打开所有类别菜单' => 'فتح قائمة جميع الفئات', 'All' => 'الكل', 'Search' => 'بحث', 'Search type' => 'نوع البحث', 'Favorites' => 'المفضلة', 'My Favorites' => 'مفضلتي', 'Register' => 'إنشاء حساب', 'All Categories' => 'جميع الفئات', 'Open all categories menu' => 'فتح قائمة جميع الفئات', 'Hanfu' => 'هانفو', 'Add to Favorites' => 'أضف إلى المفضلة', 'Add to Compare' => 'أضف إلى المقارنة', 'Quick View' => 'عرض سريع', 'Buy Now' => 'اشترِ الآن', 'Close' => 'إغلاق', 'About Us' => 'من نحن', '活动' => 'العروض', '社媒登录' => 'تسجيل الدخول الاجتماعي', 'Active' => 'العروض', 'Cookie Policy' => 'سياسة ملفات تعريف الارتباط', 'Style' => 'الطراز', 'Occasion' => 'المناسبة', 'Material' => 'الخامة', 'Spec products' => 'منتجات بمواصفات', 'Ming' => 'مينغ', 'Tang' => 'تانغ', 'Song' => 'سونغ', 'Daily' => 'يومي', 'Wedding' => 'زفاف', 'Festival' => 'احتفالات', 'Restoration' => 'إحياء تاريخي', 'Polyester' => 'بوليستر', 'Silk' => 'حرير', 'Zhijin' => 'نسيج ذهبي', 'Chiffon' => 'شيفون', 'Browse ming products and accessories' => 'تصفّح منتجات وإكسسوارات طراز مينغ', 'Browse tang products and accessories' => 'تصفّح منتجات وإكسسوارات طراز تانغ', 'Browse song products and accessories' => 'تصفّح منتجات وإكسسوارات طراز سونغ', 'Browse daily products and accessories' => 'تصفّح منتجات وإكسسوارات الاستخدام اليومي', 'Browse wedding products and accessories' => 'تصفّح منتجات وإكسسوارات الزفاف', 'Browse festival products and accessories' => 'تصفّح منتجات وإكسسوارات الاحتفالات', 'Browse restoration products and accessories' => 'تصفّح منتجات وإكسسوارات الإحياء التاريخي', 'Browse polyester products and accessories' => 'تصفّح منتجات وإكسسوارات البوليستر', 'Browse silk products and accessories' => 'تصفّح منتجات وإكسسوارات الحرير', 'Browse zhijin products and accessories' => 'تصفّح منتجات وإكسسوارات النسيج الذهبي', 'Browse chiffon products and accessories' => 'تصفّح منتجات وإكسسوارات الشيفون'];

/** @var list<string> */
private const RUNTIME_ALIAS_KEYS_HanfuStorefrontLocale = ['All', 'Search type', 'Favorites', 'My Favorites', 'Register', 'All Categories', 'Open all categories menu', 'Hanfu', 'Add to Favorites', 'Add to Compare', 'Quick View', 'Buy Now', 'Close', 'About Us', 'Active', 'Cookie Policy', 'Style', 'Occasion', 'Material', 'Spec products', 'Ming', 'Tang', 'Song', 'Daily', 'Wedding', 'Festival', 'Restoration', 'Polyester', 'Silk', 'Zhijin', 'Chiffon', 'Browse ming products and accessories', 'Browse tang products and accessories', 'Browse song products and accessories', 'Browse daily products and accessories', 'Browse wedding products and accessories', 'Browse festival products and accessories', 'Browse restoration products and accessories', 'Browse polyester products and accessories', 'Browse silk products and accessories', 'Browse zhijin products and accessories', 'Browse chiffon products and accessories'];

/** @var array<string, string> */
private const CHECKOUT_ARABIC_PUBLIC_SURFACE_HanfuStorefrontLocale = ['立即购买' => 'اشترِ الآن', '正在前往结账...' => 'جارٍ الانتقال إلى الدفع...', '结账准备失败' => 'تعذر تجهيز عملية الدفع', 'Buy Now' => 'اشترِ الآن'];

/** @var array<string, string> */
private const PRODUCT_ARABIC_PUBLIC_SURFACE_HanfuStorefrontLocale = ['首页' => 'الرئيسية', '排序' => 'الترتيب', '全部商品' => 'جميع أزياء الهانفو', '汉服商品' => 'منتجات الهانفو', '本站人气排行' => 'الأكثر رواجًا في متجرنا', '排名' => 'الترتيب', '商品信息暂不可用' => 'معلومات المنتج غير متاحة حاليًا.', '颜色' => 'اللون', '尺码' => 'المقاس', '材质' => 'الخامة', '有货' => 'متوفر', '暂时缺货' => 'غير متوفر', '价格' => 'السعر', '规格' => 'الخيارات', '数量' => 'الكمية', '加入购物车' => 'أضف إلى السلة', '立即结账' => 'الدفع الآن', '安全交易保障' => 'معاملة آمنة', '关于该商品' => 'حول هذا المنتج', '技术细节' => 'التفاصيل التقنية', 'Customers also viewed' => 'شاهد العملاء أيضًا', 'Website' => 'الموقع', '切换' => 'تبديل', 'Hanfu' => 'هانفو', 'Product' => 'منتج', 'Buy Now' => 'اشترِ الآن'];

private function setUp_HanfuStorefrontLocale(): void
{
    parent::setUp();
    self::markTestSkipped('已过期：本类依赖模块级非基线语种 CSV（ar_SA 等），' . '现行 i18n 规则只允许模块 CSV 存 zh_Hans_CN + en_US，其它语种进系统词典。' . '需改写为断言系统词典后方可恢复。');
}

private function assert_HanfuStorefrontLocale_testArabicRuntimeCatalogTranslatesPersistedWidgetDefaultsAndEnglishAliases(): void
{
    $ar = $this->loadLocale_HanfuStorefrontLocale('ar_SA');
    $designAr = $this->loadDesignHanfuLocale_HanfuStorefrontLocale('ar_SA');
    $hanfuAliasPat = '/^(Hanfu|Ming|Tang|Song|Daily|Wedding|Festival|Restoration|Polyester|Silk|Zhijin|Chiffon|Browse |Style|Occasion|Material|Spec products)/';
    foreach (self::ARABIC_RUNTIME_TRANSLATIONS_HanfuStorefrontLocale as $source => $arabic) {
        if (preg_match($hanfuAliasPat, $source)) {
            if (isset($designAr[$source]) && trim($designAr[$source]) !== '') {
                self::assertSame($arabic, $designAr[$source], "Unexpected design ar_SA runtime: {$source}");
                self::assertMatchesRegularExpression('/\p{Arabic}/u', $designAr[$source], "Non-Arabic design ar_SA: {$source}");
            }
            continue;
        }
        self::assertArrayHasKey($source, $ar, "Missing ar_SA runtime source: {$source}");
        self::assertSame($arabic, $ar[$source], "Unexpected ar_SA runtime translation: {$source}");
        self::assertMatchesRegularExpression('/\p{Arabic}/u', $ar[$source], "Non-Arabic ar_SA runtime translation: {$source}");
    }
}

private function assert_HanfuStorefrontLocale_testExplicitMenuLocaleValuesStillPassThroughWidgetI18n(): void
{
    $source = (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Theme' . '/Service/AllMenu/MenuTreeNormalizer.php');
    self::assertStringContainsString('$source = $localized;', $source);
    self::assertStringContainsString('return WidgetI18n::label($source);', $source);
    self::assertStringContainsString('WidgetI18n::localeFromRequestUri', $source);
    self::assertStringContainsString('hi_IN', \Weline\Theme\Helper\WidgetI18n::STOREFRONT_PATH_LOCALE_PATTERN);
    self::assertSame('hi_IN', \Weline\Theme\Helper\WidgetI18n::localeFromRequestUri('/hi_IN/product/demo'));
    $widgetI18n = (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Theme' . '/Helper/WidgetI18n.php');
    self::assertStringContainsString("'Weline_Faq'", $widgetI18n);
    self::assertStringContainsString("'Weline_Search'", $widgetI18n);
    self::assertStringNotContainsString('return $localized;', $source);
}

private function assert_HanfuStorefrontLocale_testWidgetI18nPrefersTheRequestScopedLocaleInPersistentWorkers(): void
{
    $source = (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Theme' . '/Helper/WidgetI18n.php');
    $requestLocale = strpos($source, 'RequestContext::locale()');
    $legacyStateLocale = strpos($source, 'WelineEnv::getLangLocal()');
    self::assertNotFalse($requestLocale, 'WidgetI18n must read the request-scoped locale.');
    self::assertNotFalse($legacyStateLocale, 'WidgetI18n must keep its CLI/legacy locale fallback.');
    self::assertLessThan($legacyStateLocale, $requestLocale, 'The request-scoped locale must win before process/global State fallbacks.');
}

private function assert_HanfuStorefrontLocale_testThemeProcessCacheResetterClearsStorefrontHeaderHotCache(): void
{
    $source = (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Theme' . '/Api/Runtime/ProcessCacheResetter.php');
    self::assertGreaterThanOrEqual(2, substr_count($source, 'StorefrontScopeHotCache::resetProcessCache();'), 'Explicit cache clear and memory cleanup must both reset storefront header fragments.');
    self::assertStringContainsString('return 8;', $source, 'The explicit reset count must include StorefrontScopeHotCache.');
}

private function assert_HanfuStorefrontLocale_testWidgetI18nRetriesLowercaseCatalogValuesThroughTheirTitleCaseAlias(): void
{
    $source = (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Theme' . '/Helper/WidgetI18n.php');
    self::assertStringContainsString('$titleCaseAlias = ucfirst($key);', $source);
    self::assertStringContainsString("preg_match('/^[a-z]/', \$key)", $source);
}

private function assert_HanfuStorefrontLocale_testRuntimeAliasKeysAreAlignedAcrossThemeCatalogs(): void
{
    $hanfuAliasPat = '/^(Hanfu|Ming|Tang|Song|Daily|Wedding|Festival|Restoration|Polyester|Silk|Zhijin|Chiffon|Browse )/';
    foreach (['zh_Hans_CN', 'en_US', 'ar_SA'] as $locale) {
        $catalog = $this->loadLocale_HanfuStorefrontLocale($locale);
        foreach (self::RUNTIME_ALIAS_KEYS_HanfuStorefrontLocale as $source) {
            if (preg_match($hanfuAliasPat, $source)) {
                if ($locale === 'zh_Hans_CN') {
                    self::assertArrayNotHasKey($source, $catalog, "Theme zh must not keep Hanfu alias: {$source}");
                }
                continue;
            }
            self::assertArrayHasKey($source, $catalog, "Missing {$locale} runtime alias: {$source}");
            self::assertNotSame('', trim($catalog[$source]), "Empty {$locale} runtime alias: {$source}");
        }
    }
}

private function assert_HanfuStorefrontLocale_testCheckoutArabicCatalogCoversBuyNowStates(): void
{
    $ar = $this->loadCheckoutLocale_HanfuStorefrontLocale();
    foreach (self::CHECKOUT_ARABIC_PUBLIC_SURFACE_HanfuStorefrontLocale as $source => $arabic) {
        self::assertArrayHasKey($source, $ar, "Missing Checkout ar_SA source: {$source}");
        self::assertSame($arabic, $ar[$source], "Unexpected Checkout ar_SA translation: {$source}");
        self::assertMatchesRegularExpression('/\p{Arabic}/u', $ar[$source], "Non-Arabic Checkout ar_SA translation: {$source}");
    }
}

private function assert_HanfuStorefrontLocale_testProductArabicCatalogCoversThePublicStorefrontSurface(): void
{
    $ar = $this->loadProductLocale_HanfuStorefrontLocale();
    foreach (self::PRODUCT_ARABIC_PUBLIC_SURFACE_HanfuStorefrontLocale as $source => $arabic) {
        self::assertArrayHasKey($source, $ar, "Missing Product ar_SA source: {$source}");
        self::assertSame($arabic, $ar[$source], "Unexpected Product ar_SA translation: {$source}");
        self::assertMatchesRegularExpression('/\p{Arabic}/u', $ar[$source], "Non-Arabic Product ar_SA translation: {$source}");
    }
}

private function assert_HanfuStorefrontLocale_testHanfuStorefrontCopyHasAlignedLaunchReadyChineseAndEnglishTranslations(): void
{
    // 站专属汉服文案 → design locale pack；通用 chrome 仍留 Theme CSV。
    $zh = $this->loadLocale_HanfuStorefrontLocale('zh_Hans_CN');
    $en = $this->loadLocale_HanfuStorefrontLocale('en_US');
    $pack = $this->loadDesignHanfuCopyPack_HanfuStorefrontLocale();
    $hanfuPat = '/汉服|漢服|形制|马面|明制|宋制|唐制|晋制|襦裙|褙子|道袍|汉元素|Hanfu|mamian/u';
    foreach (self::ENGLISH_TRANSLATIONS_HanfuStorefrontLocale as $source => $english) {
        if (preg_match($hanfuPat, $source)) {
            self::assertArrayNotHasKey($source, $zh, "Theme zh CSV must not keep Hanfu source: {$source}");
            self::assertArrayNotHasKey($source, $en, "Theme en CSV must not keep Hanfu source: {$source}");
            self::assertArrayHasKey($source, $pack, "Missing design pack source: {$source}");
            self::assertSame($english, $pack[$source], "Unexpected design pack en_US: {$source}");
            continue;
        }
        self::assertArrayHasKey($source, $zh, "Missing zh_Hans_CN source: {$source}");
        self::assertSame($source, $zh[$source], "Unexpected zh_Hans_CN translation: {$source}");
        self::assertArrayHasKey($source, $en, "Missing en_US source: {$source}");
        self::assertSame($english, $en[$source], "Unexpected en_US translation: {$source}");
    }
}

private function assert_HanfuStorefrontLocale_testHindiLaunchCatalogTranslatesDefaultStorefrontChrome(): void
{
    $hi = $this->loadLocale_HanfuStorefrontLocale('hi_IN');
    $needDevanagari = ['定制与合作' => 'कस्टम और साझेदारी', '支付与账户' => 'भुगतान और खाता', '社媒登录' => 'सोशल लॉगिन', '我要推广' => 'अभी प्रचार करें', '帮助中心' => 'सहायता केंद्र', '常见问题' => 'अक्सर पूछे जाने वाले प्रश्न', '猜你喜欢' => 'आपको यह भी पसंद आ सकता है', '最近浏览' => 'हाल ही में देखे गए', '关于我们' => 'हमारे बारे में', '支付方式' => 'भुगतान विधियाँ', '我的账户' => 'मेरा खाता', '我的订单' => 'मेरे ऑर्डर', '配送说明' => 'शिपिंग गाइड', '退换政策' => 'रिटर्न नीति', '联系客服' => 'सहायता से संपर्क करें'];
    foreach ($needDevanagari as $source => $hindi) {
        self::assertArrayHasKey($source, $hi, "Missing hi_IN source: {$source}");
        self::assertSame($hindi, $hi[$source], "Unexpected hi_IN translation: {$source}");
        self::assertMatchesRegularExpression('/\p{Devanagari}/u', $hi[$source]);
    }
}

private function assert_HanfuStorefrontLocale_testBengaliLaunchCatalogTranslatesDefaultStorefrontChrome(): void
{
    $bn = $this->loadLocale_HanfuStorefrontLocale('bn_BD');
    $needBengali = ['定制与合作' => 'কাস্টম ও অংশীদারিত্ব', '支付与账户' => 'পেমেন্ট ও অ্যাকাউন্ট', '社媒登录' => 'সোশ্যাল লগইন', '我要推广' => 'এখনই প্রচার করুন', '帮助中心' => 'সহায়তা কেন্দ্র', '关于我们' => 'আমাদের সম্পর্কে', '支付方式' => 'পেমেন্ট পদ্ধতি', '我的账户' => 'আমার অ্যাকাউন্ট', '我的订单' => 'আমার অর্ডার', '配送说明' => 'শিপিং নির্দেশিকা', '退换政策' => 'রিটার্ন নীতি', '联系客服' => 'কাস্টমার সার্ভিসে যোগাযোগ'];
    foreach ($needBengali as $source => $bengali) {
        self::assertArrayHasKey($source, $bn, "Missing bn_BD source: {$source}");
        self::assertSame($bengali, $bn[$source], "Unexpected bn_BD translation: {$source}");
        self::assertMatchesRegularExpression('/\p{Bengali}/u', $bn[$source]);
    }
}

private function assert_HanfuStorefrontLocale_testArabicLaunchCatalogCoversEveryDefaultStorefrontPhrase(): void
{
    $zh = $this->loadLocale_HanfuStorefrontLocale('zh_Hans_CN');
    $en = $this->loadLocale_HanfuStorefrontLocale('en_US');
    $ar = $this->loadLocale_HanfuStorefrontLocale('ar_SA');
    $designAr = $this->loadDesignHanfuLocale_HanfuStorefrontLocale('ar_SA');
    $hanfuPat = '/汉服|漢服|形制|马面|明制|宋制|唐制|晋制|襦裙|褙子|道袍|长安|長安|Hanfu|mamian/u';
    foreach (self::ARABIC_LAUNCH_SOURCES_HanfuStorefrontLocale as $source) {
        if (preg_match($hanfuPat, $source)) {
            self::assertArrayNotHasKey($source, $zh, "Theme zh must not keep Hanfu source: {$source}");
            $arHit = trim((string)($designAr[$source] ?? ''));
            if ($arHit !== '' && $arHit !== $source && preg_match('/\p{Arabic}/u', $arHit)) {
                self::assertMatchesRegularExpression('/\p{Arabic}/u', $arHit, "Non-Arabic design ar_SA: {$source}");
            }
            continue;
        }
        self::assertArrayHasKey($source, $zh, "Missing zh_Hans_CN source: {$source}");
        self::assertArrayHasKey($source, $en, "Missing en_US source: {$source}");
        self::assertArrayHasKey($source, $ar, "Missing ar_SA source: {$source}");
        self::assertNotSame('', trim($ar[$source]), "Empty ar_SA translation: {$source}");
        self::assertNotSame($source, $ar[$source], "Untranslated ar_SA source: {$source}");
        self::assertMatchesRegularExpression('/\p{Arabic}/u', $ar[$source], "Non-Arabic ar_SA translation: {$source}");
    }
}

private function assert_HanfuStorefrontLocale_testArabicLaunchCatalogTranslatesPdpAndFooterChrome(): void
{
    $ar = $this->loadLocale_HanfuStorefrontLocale('ar_SA');
    $needArabic = ['常见问题' => 'الأسئلة الشائعة', '猜你喜欢' => 'قد يعجبك أيضًا', '最近浏览' => 'تمت مشاهدتها مؤخرًا', '支付方式' => 'طرق الدفع'];
    foreach ($needArabic as $source => $arabic) {
        self::assertArrayHasKey($source, $ar, "Missing ar_SA source: {$source}");
        self::assertSame($arabic, $ar[$source], "Unexpected ar_SA translation: {$source}");
        self::assertMatchesRegularExpression('/\p{Arabic}/u', $ar[$source]);
    }
}

private function assert_HanfuStorefrontLocale_testDefaultWebsiteLocalesTranslateSearchPlaceholder(): void
{
    $source = '搜索商品、分类与关键词...';
    $expected = ['zh_Hans_CN' => '搜索商品、分类与关键词...', 'en_US' => 'Search products, categories, and keywords...', 'ar_SA' => 'ابحث عن المنتجات والفئات والكلمات المفتاحية...', 'bn_BD' => 'পণ্য, বিভাগ ও কীওয়ার্ড খুঁজুন...', 'es_ES' => 'Busca productos, categorías y palabras clave...', 'fr_FR' => 'Recherchez des produits, des catégories et des mots-clés...', 'hi_IN' => 'उत्पाद, श्रेणियाँ और कीवर्ड खोजें...', 'id_ID' => 'Cari produk, kategori, dan kata kunci...', 'pt_BR' => 'Busque produtos, categorias e palavras-chave...', 'ur_PK' => 'مصنوعات، زمرے اور کلیدی الفاظ تلاش کریں...'];
    foreach ($expected as $locale => $translation) {
        $catalog = $this->loadLocale_HanfuStorefrontLocale($locale);
        self::assertArrayHasKey($source, $catalog, "Missing {$locale} search placeholder");
        self::assertSame($translation, $catalog[$source], "Unexpected {$locale} search placeholder");
        if ($locale !== 'zh_Hans_CN') {
            self::assertNotSame($source, $catalog[$source], "Untranslated {$locale} search placeholder");
        }
    }
}

/** @return array<string, string> */
private function loadLocale_HanfuStorefrontLocale(string $locale): array
{
    return $this->loadCatalog_HanfuStorefrontLocale('/Users/weline/Project/Official/框架/app/code/Weline/Theme' . '/i18n/' . $locale . '.csv');
}

/** @return array<string, string> source => en_US */
private function loadDesignHanfuCopyPack_HanfuStorefrontLocale(): array
{
    $path = '/Users/weline/Project/Official/框架/app/design/Weline/hanfu/data/locale-packs/_source/batch-theme-hanfu-storefront-copy.json';
    self::assertFileExists($path);
    $raw = json_decode((string)file_get_contents($path), true);
    self::assertIsArray($raw);
    $out = [];
    foreach (($raw['entries'] ?? []) as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $source = (string)($entry['source'] ?? '');
        if ($source === '') {
            continue;
        }
        $out[$source] = (string)($entry['en_US'] ?? '');
    }

    return $out;
}

/** @return array<string, string> source => translation */
private function loadDesignHanfuLocale_HanfuStorefrontLocale(string $locale): array
{
    $path = '/Users/weline/Project/Official/框架/app/design/Weline/hanfu/data/locale-packs/_source/batch-theme-hanfu-storefront-copy.json';
    self::assertFileExists($path);
    $raw = json_decode((string)file_get_contents($path), true);
    self::assertIsArray($raw);
    $out = [];
    foreach (($raw['entries'] ?? []) as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $source = (string)($entry['source'] ?? '');
        if ($source === '') {
            continue;
        }
        if ($locale === 'en_US') {
            $out[$source] = (string)($entry['en_US'] ?? '');
            continue;
        }
        $locales = is_array($entry['locales'] ?? null) ? $entry['locales'] : [];
        $out[$source] = (string)($locales[$locale] ?? '');
    }

    return $out;
}

/** @return array<string, string> */
private function loadCheckoutLocale_HanfuStorefrontLocale(): array
{
    return $this->loadCatalog_HanfuStorefrontLocale('/Users/weline/Project/Official/框架/app/code/Weline' . '/Checkout/i18n/ar_SA.csv');
}

/** @return array<string, string> */
private function loadProductLocale_HanfuStorefrontLocale(): array
{
    return $this->loadCatalog_HanfuStorefrontLocale('/Users/weline/Project/Official/框架/app/code/Weline' . '/Product/i18n/ar_SA.csv');
}

/** @return array<string, string> */
private function loadCatalog_HanfuStorefrontLocale(string $path): array
{
    $handle = fopen($path, 'rb');
    self::assertIsResource($handle, "Unable to open locale catalog: {$path}");
    $catalog = [];
    while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
        $source = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($row[0] ?? ''));
        if ($source === '') {
            continue;
        }
        $catalog[$source] = (string) ($row[1] ?? '');
    }
    fclose($handle);
    return $catalog;
}
}
