<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Warmup;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\Warmup\StorefrontPrewarmMiningService;

/**
 * A3 需求驱动挖掘契约（2026-12-01，team-lead 规格）。
 *
 * 契约钉：
 *  a) RouterPerf 行解析：wait_timeout 结局行提取 uri/ts/total_ms，非结局行/畸形行不入选；
 *  b) 组合前缀拆分与生产键推导同数学（currency 3位大写 / locale xx_YY 形状、顺序无关、
 *     最多两段），归一化只用于族聚合——种子必须保留流量实际到达的 URI 形态（键同构）；
 *  c) 族聚合是核心：exact core 长尾（54 行 40 核实证）下 depth-2 族聚合必须存在且正确；
 *  d) 推荐选择确定性：闸门拒绝核不入选、bare 变体优先、variants_per_core/max_seeds 预算
 *     收敛、族热长尾（单页低 demand 但族热）能进名单；
 *  e) 覆盖率 = 种子变体直接吸收的 wait_timeout 行份额（分子分母同口径，不得超 1）。
 */
final class PrewarmMiningContractTest extends TestCase
{
    /**
     * 形状替身解析器——镜像 State::resolveLocalizationFromPathSegments 的消费数学
     * （顺序无关、最多两段、3位大写 currency / xx_YY locale），但无 OM/DB 依赖。
     *
     * @return array{currency:string,language:string,consumed:int}
     */
    private static function shapeResolver(array $segments): array
    {
        $currency = '';
        $language = '';
        $consumed = 0;
        $index = 0;
        while (isset($segments[$index]) && $consumed < 2) {
            $seg = (string)$segments[$index];
            if ($currency === '' && \strlen($seg) === 3 && \ctype_upper($seg) && \ctype_alpha($seg)) {
                $currency = $seg;
                $index++;
                $consumed++;
                continue;
            }
            if ($language === '' && \preg_match('/^[a-z]{2}_[A-Z]{2}$/', $seg) === 1) {
                $language = $seg;
                $index++;
                $consumed++;
                continue;
            }
            break;
        }

        return [
            'currency' => $currency,
            'language' => $language,
            'consumed' => $consumed,
            'area_offset' => 0,
            'remaining' => \array_slice(\array_values($segments), $consumed),
        ];
    }

    private static function perfLine(string $uri, string $fpc, float $ms = 10000.0, string $ts = '30-Nov-2026 18:11:08 UTC'): string
    {
        return '[' . $ts . '] [RouterPerf] route ' . \json_encode([
            'uri' => $uri,
            'method' => 'GET',
            'fpc' => $fpc,
            'total_ms' => $ms,
        ], \JSON_UNESCAPED_SLASHES);
    }

    // ---------- 契约 a：行解析 ----------

    public function testParsesWaitTimeoutRowsOnly(): void
    {
        $lines = [
            self::perfLine('https://www.changanhanfu.com/NOK/fr_FR/category/hanfu/style', 'wait_timeout', 10290.38),
            self::perfLine('https://www.changanhanfu.com/products', 'hit', 12.0),
            self::perfLine('https://www.changanhanfu.com/products', 'wait_hit', 800.0),
            self::perfLine('https://www.changanhanfu.com/products', 'build_lock', 9300.0),
            'garbage line without marker',
            '[30-Nov-2026 18:11:08 UTC] [RouterPerf] route {broken json',
        ];

        $rows = StorefrontPrewarmMiningService::extractWaitTimeoutRows($lines);

        self::assertCount(1, $rows, '只有 wait_timeout 结局行是重建需求信号——wait_hit/build_lock/hit 都不算');
        self::assertSame('https://www.changanhanfu.com/NOK/fr_FR/category/hanfu/style', $rows[0]['uri']);
        self::assertSame(10290.38, $rows[0]['total_ms']);
        self::assertGreaterThan(0, $rows[0]['ts'], '时间戳必须解析——hours 窗口过滤依赖它');
    }

    public function testSinceWindowFiltersOlderRows(): void
    {
        $lines = [
            self::perfLine('https://h/a', 'wait_timeout', 1.0, '30-Nov-2026 10:00:00 UTC'),
            self::perfLine('https://h/b', 'wait_timeout', 1.0, '30-Nov-2026 18:00:00 UTC'),
        ];
        $noon = \strtotime('30-Nov-2026 12:00:00 UTC');

        $rows = StorefrontPrewarmMiningService::extractWaitTimeoutRows($lines, (int)$noon);

        self::assertCount(1, $rows);
        self::assertSame('https://h/b', $rows[0]['uri']);
    }

    // ---------- 契约 b：前缀拆分 ----------

    public function testSplitComboPrefixForms(): void
    {
        $resolver = self::shapeResolver(...);

        $full = StorefrontPrewarmMiningService::splitComboPrefix('https://h/NOK/fr_FR/category/hanfu/style', $resolver);
        self::assertSame('NOK/fr_FR', $full['combo'], '完整组合=currency/locale 规范序');
        self::assertSame('/category/hanfu/style', $full['core'], '核=剥前缀后路径');
        self::assertSame('NOK', $full['currency']);
        self::assertSame('fr_FR', $full['language']);

        $curOnly = StorefrontPrewarmMiningService::splitComboPrefix('/CNY/blog/ethnic-nu-dress-overview', $resolver);
        self::assertSame('CNY', $curOnly['combo'], 'currency-only 前缀合法（生产实证形态）');
        self::assertSame('/blog/ethnic-nu-dress-overview', $curOnly['core']);

        $bare = StorefrontPrewarmMiningService::splitComboPrefix('/products', $resolver);
        self::assertSame('', $bare['combo'], '裸形态 combo 为空——canonical/默认组合车道');
        self::assertSame('/products', $bare['core']);

        $reversed = StorefrontPrewarmMiningService::splitComboPrefix('/fr_FR/NOK/category/x', $resolver);
        self::assertSame('NOK/fr_FR', $reversed['combo'], '顺序无关消费——规范形态恒 currency 在前');
        self::assertSame('/category/x', $reversed['core']);

        $query = StorefrontPrewarmMiningService::splitComboPrefix('https://h/GBP/pt_BR/products?sale=1', $resolver);
        self::assertSame('/products?sale=1', $query['core_with_query'], 'query 保留进核——查询变体是独立键');
        self::assertSame('sale=1', $query['query']);
    }

    public function testSplitDoesNotEatNonPrefixSegments(): void
    {
        $resolver = self::shapeResolver(...);
        // 'sets' 不是 currency 形状（4位小写），'/category/sets' 不得被吞段。
        $split = StorefrontPrewarmMiningService::splitComboPrefix('/category/sets', $resolver);
        self::assertSame('', $split['combo']);
        self::assertSame('/category/sets', $split['core'], 'slug 形状段不得被消费——误吞=核聚合错位');
    }

    // ---------- 契约 c：聚合 ----------

    public function testAggregateFamiliesAndCombos(): void
    {
        $resolver = self::shapeResolver(...);
        $rows = [
            ['ts' => 1, 'uri' => 'https://h/DKK/es_ES/blog/category/ethnic-cn-xibe', 'total_ms' => 10000.0],
            ['ts' => 2, 'uri' => 'https://h/GBP/es_ES/blog/category/ethnic-cn-manchu', 'total_ms' => 10000.0],
            ['ts' => 3, 'uri' => 'https://h/CNY/blog/category/ethnic-cn-hezhen', 'total_ms' => 11000.0],
            ['ts' => 4, 'uri' => 'https://h/NOK/fr_FR/category/hanfu/style', 'total_ms' => 10290.0],
            ['ts' => 5, 'uri' => 'https://h/category/hanfu/style', 'total_ms' => 9000.0],
        ];

        $agg = StorefrontPrewarmMiningService::aggregate($rows, $resolver);

        self::assertSame(5, $agg['total_rows']);
        self::assertSame(3, $agg['families_depth2']['/blog/category'], '深2族聚合：3 行 blog/category/* 索引页归入同族');
        self::assertSame(3, $agg['families_depth1']['/blog']);
        self::assertSame(2, $agg['cores']['/category/hanfu/style']['demand'], '同核跨组合+bare 合并需求');
        self::assertSame(1, $agg['cores']['/category/hanfu/style']['bare'], 'bare 变体计数独立');
        self::assertArrayHasKey('NOK/fr_FR', $agg['cores']['/category/hanfu/style']['combos']);
    }

    // ---------- 契约 d：推荐选择 ----------

    public function testRecommendationKeepsObservedFormAndRespectsBudgets(): void
    {
        $cores = [
            '/blog/category/ethnic-cn-xibe' => [
                'demand' => 2,
                'combos' => ['DKK/es_ES' => 1, 'GBP/es_ES' => 1],
                'bare' => 0,
                'first_ts' => 0,
                'last_ts' => 0,
                'max_ms' => 10000.0,
                'examples' => [],
            ],
            '/category/hanfu/style' => [
                'demand' => 3,
                'combos' => ['bare' => 2, 'NOK/fr_FR' => 1],
                'bare' => 2,
                'first_ts' => 0,
                'last_ts' => 0,
                'max_ms' => 10290.0,
                'examples' => [],
            ],
            '/search' => [
                'demand' => 5,
                'combos' => ['CNY' => 5],
                'bare' => 0,
                'first_ts' => 0,
                'last_ts' => 0,
                'max_ms' => 9000.0,
                'examples' => [],
            ],
        ];
        $families = ['/blog/category' => 14, '/category/hanfu' => 4, '/search' => 5];
        $gateEval = static fn(string $path): array => \str_starts_with($path, '/search')
            ? ['allow' => false, 'reason' => 'blacklist']
            : ['allow' => true, 'reason' => ''];

        $reco = StorefrontPrewarmMiningService::recommendSeeds($cores, $families, $gateEval, [
            'min_demand' => 2,
            'family_floor' => 4,
            'variants_per_core' => 2,
            'max_seeds' => 10,
        ]);

        $uris = \array_column($reco['seeds'], 'uri');
        self::assertContains('/category/hanfu/style', $uris, 'bare 变体优先保留——默认组合是真实车道');
        self::assertContains('/NOK/fr_FR/category/hanfu/style', $uris, '组合形态按观测原文进种子——键同构');
        self::assertNotContains('/CNY/search', $uris, '闸门拒绝核绝不可进名单——暖 /search=纯浪费');
        self::assertSame('gate:blacklist', $reco['rejected']['/search'] ?? '');
        // 每核变体预算：/category/hanfu/style 有 bare+NOK 两个变体，不得出现第三个。
        $perCore = [];
        foreach ($reco['seeds'] as $s) {
            $perCore[$s['core']] = ($perCore[$s['core']] ?? 0) + 1;
        }
        foreach ($perCore as $count) {
            self::assertLessThanOrEqual(2, $count, 'variants_per_core 预算收敛');
        }
    }

    public function testFamilyHotLongTailEntersBelowExactThreshold(): void
    {
        // 族热长尾：单页 demand=1（低于 min_demand=2）但族 demand=14 ≥ floor——
        // 爬虫逐篇扫索引页的流量形态，按 team-lead 规格必须能进名单。
        $cores = [
            '/blog/category/ethnic-cn-xibe' => [
                'demand' => 1, 'combos' => ['DKK/es_ES' => 1], 'bare' => 0,
                'first_ts' => 0, 'last_ts' => 0, 'max_ms' => 10000.0, 'examples' => [],
            ],
        ];
        $families = ['/blog/category' => 14];
        $gateEval = static fn(string $path): array => ['allow' => true, 'reason' => ''];

        $reco = StorefrontPrewarmMiningService::recommendSeeds($cores, $families, $gateEval, [
            'min_demand' => 2,
            'family_floor' => 4,
            'variants_per_core' => 2,
            'max_seeds' => 10,
        ]);

        self::assertCount(1, $reco['seeds'], '族热长尾必须入选——否则 /blog/category 26% 需求族整体漏暖');
        self::assertSame('family_hot', $reco['seeds'][0]['reason']);
    }

    public function testDeepPathCoreNotTruncated(): void
    {
        // 深路径回归钉：前缀后 >2 段的 URI（/NOK/fr_FR/category/hanfu/style/ming/mamian），
        // 解析器只在 4 段切片上消费——核若在切片上算会丢掉 style/ming/mamian。
        $resolver = self::shapeResolver(...);
        $split = StorefrontPrewarmMiningService::splitComboPrefix('/NOK/fr_FR/category/hanfu/style/ming/mamian', $resolver);
        self::assertSame('/category/hanfu/style/ming/mamian', $split['core'], '深路径核不得截断——截断=族聚合错位+种子暖错车道');
    }

    public function testSeedUsesObservedRawPrefixOrder(): void
    {
        // 键同构钉：反序到达 /fr_FR/NOK/x 与正序 /NOK/fr_FR/x 是两个不同的叶键
        // （fullUri 逐字节进键）。观测形态是反序时，种子必须是反序原文，
        // 用规范序重建=暖一条无人到达的车道。
        $cores = [
            '/category/x' => [
                'demand' => 3,
                'combos' => ['NOK/fr_FR' => 3],
                'raw_forms' => ['NOK/fr_FR' => ['fr_FR/NOK' => 2, 'NOK/fr_FR' => 1]],
                'bare' => 0,
                'first_ts' => 0, 'last_ts' => 0, 'max_ms' => 1.0, 'examples' => [],
            ],
        ];
        $gateEval = static fn(string $path): array => ['allow' => true, 'reason' => ''];

        $reco = StorefrontPrewarmMiningService::recommendSeeds($cores, ['/category/x' => 3], $gateEval, [
            'min_demand' => 1, 'family_floor' => 99, 'variants_per_core' => 1, 'max_seeds' => 10,
        ]);

        self::assertSame('/fr_FR/NOK/category/x', $reco['seeds'][0]['uri'], '种子必须用更高频的观测原文前缀形态——键同构');
    }

    public function testAggregateRecordsRawForms(): void
    {
        $resolver = self::shapeResolver(...);
        $rows = [
            ['ts' => 1, 'uri' => 'https://h/fr_FR/NOK/category/x', 'total_ms' => 1.0],
            ['ts' => 2, 'uri' => 'https://h/fr_FR/NOK/category/x', 'total_ms' => 1.0],
            ['ts' => 3, 'uri' => 'https://h/NOK/fr_FR/category/x', 'total_ms' => 1.0],
        ];
        $agg = StorefrontPrewarmMiningService::aggregate($rows, $resolver);

        $core = $agg['cores']['/category/x'];
        self::assertSame(3, $core['combos']['NOK/fr_FR'], '正反序聚合进同一规范 combo');
        self::assertSame(2, $core['raw_forms']['NOK/fr_FR']['fr_FR/NOK'], '观测原文形态独立计数——种子形态依据');
    }

    // ---------- 契约 e：覆盖率口径 ----------

    public function testCoverageRatioIsBoundedAndExact(): void
    {
        $cores = [
            '/a' => ['demand' => 2, 'combos' => ['CNY' => 2], 'bare' => 0, 'first_ts' => 0, 'last_ts' => 0, 'max_ms' => 1.0, 'examples' => []],
            '/b' => ['demand' => 2, 'combos' => ['CNY' => 2], 'bare' => 0, 'first_ts' => 0, 'last_ts' => 0, 'max_ms' => 1.0, 'examples' => []],
        ];
        $gateEval = static fn(string $path): array => ['allow' => true, 'reason' => ''];

        $reco = StorefrontPrewarmMiningService::recommendSeeds($cores, ['/a' => 2, '/b' => 2], $gateEval, [
            'min_demand' => 1, 'family_floor' => 99, 'variants_per_core' => 1, 'max_seeds' => 10,
        ]);

        self::assertSame(4, $reco['covered_rows'], '每核 1 变体 × 2 需求行 = 4 行被直接吸收');
        self::assertSame(1.0, $reco['coverage_ratio'], '全覆盖=1.0——分子分母同口径不得超 1');
        self::assertLessThanOrEqual(1.0, $reco['coverage_ratio']);
    }

    // ---------- 键同构形态钉 ----------

    public function testExpectedLeafRelativePath(): void
    {
        self::assertSame(
            'www.changanhanfu.com/NOK/fr_FR/category/hanfu/style',
            StorefrontPrewarmMiningService::expectedLeafRelativePath('www.changanhanfu.com', '/NOK/fr_FR/category/hanfu/style'),
            '叶路径=host+URI 路径逐段——pg/{slot}/ 前缀由 store 拼接'
        );
        self::assertSame(
            'www.changanhanfu.com',
            StorefrontPrewarmMiningService::expectedLeafRelativePath('www.changanhanfu.com', '/'),
            '首页叶=host 根'
        );
        $q = StorefrontPrewarmMiningService::expectedLeafRelativePath('www.changanhanfu.com', '/products?sale=1');
        self::assertStringContainsString('/~q/' . \sha1('sale=1'), $q, '查询变体走 ~q/sha1 叶——与 store 同数学');
    }

    public function testNormalizeConfiguredSeedsMatchesSeedMechanism(): void
    {
        // 与 seedHotLaneOffers 同源过滤：JSON 字符串、原生数组、垃圾形状丢弃。
        self::assertSame(
            ['/category/sets', 'https://h/products'],
            StorefrontPrewarmMiningService::normalizeConfiguredSeeds('["/category/sets","https://h/products"]')
        );
        self::assertSame([], StorefrontPrewarmMiningService::normalizeConfiguredSeeds('/products,/x'), '逗号串=运营手滑形态，宁缺毋滥');
        self::assertSame([], StorefrontPrewarmMiningService::normalizeConfiguredSeeds(['relative-no-slash', '']));
    }

    public function testDissectSeedAnnotatesLeafPath(): void
    {
        $dissect = StorefrontPrewarmMiningService::dissectSeed('/zh_CN/category/hanfu', 'www.changanhanfu.com', self::shapeResolver(...));

        self::assertSame('zh_CN', $dissect['combo'], 'zh_CN 前缀必须被识别——死车道审计依赖它');
        self::assertSame('zh_CN', $dissect['language']);
        self::assertSame('/category/hanfu', $dissect['core']);
        self::assertSame('www.changanhanfu.com/zh_CN/category/hanfu', $dissect['leaf_rel'], '叶路径注解=键同构验证输入');
    }
}
