<?php

declare(strict_types=1);

namespace Weline\Theme\Service\Warmup;

use Weline\Framework\App\State;

/**
 * A3 需求驱动挖掘（批后窗口 minimal 形态）：从 RouterPerf wait_timeout 结局行
 * 挖出高频重建车道，产出「人工/半自动确认进 env 种子」的推荐名单。
 *
 * 设计边界（team-lead 规格 2026-12-01）：
 *  - 挖掘只产出推荐+覆盖测算，绝不自动热更新 env——暖垃圾 URL 的防御成本高于收益；
 *  - 组合前缀归一化是核心而非辅助：wait_timeout URI 94% 是组合前缀形态
 *    （/NOK/fr_FR/category/x、/CNY/blog/x），裸形态静态种子的命中率实测 2%；
 *  - FPC 叶键 = unified-fpc:{fullUri}:lang|currency:{method}:policy:{fp}，
 *    种子必须按「流量实际到达的 URI 形态」采集（键同构），归一化只用于族聚合；
 *  - 前缀消费规则与生产键推导同源：State::resolveLocalizationFromPathSegments
 *    （currency 3位大写 / locale xx_YY 形状，顺序无关，最多消费 2 段）。
 *
 * 本服务是纯函数层：不碰 IO/HTTP/Env。控制台命令负责接线（日志读取、
 * 闸门评估、叶存在性、回环探针），契约测试直接锚定本层的数学。
 */
final class StorefrontPrewarmMiningService
{
    /**
     * 解析一行 php_error.log，是 RouterPerf 结局行则返回
     * ['ts'=>unixtime, 'row'=>decoded array]，否则 null。
     * 行格式：[30-Nov-2026 18:11:08 UTC] [RouterPerf] route {json}
     *
     * @return array{ts:int,row:array<string,mixed>}|null
     */
    public static function parseRouterPerfLine(string $line): ?array
    {
        $marker = '[RouterPerf] route ';
        $pos = \strpos($line, $marker);
        if ($pos === false) {
            return null;
        }
        $json = \trim(\substr($line, $pos + \strlen($marker)));
        $row = \json_decode($json, true);
        if (!\is_array($row)) {
            return null;
        }
        $ts = 0;
        if (\preg_match('/^\[(\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2}) (UTC|[^\]]+)\]/', $line, $m) === 1) {
            $tz = $m[2] === 'UTC' ? 'UTC' : 'UTC';
            $parsed = \strtotime($m[1] . ' ' . $tz);
            $ts = \is_int($parsed) ? $parsed : 0;
        }

        return ['ts' => $ts, 'row' => $row];
    }

    /**
     * 从 RouterPerf 行提取 wait_timeout 需求行。
     *
     * @param iterable<string> $lines
     * @param int              $sinceTs 只保留 ts >= sinceTs 的行（0=不限）
     * @return list<array{ts:int,uri:string,total_ms:float}>
     */
    public static function extractWaitTimeoutRows(iterable $lines, int $sinceTs = 0): array
    {
        $out = [];
        foreach ($lines as $line) {
            $parsed = self::parseRouterPerfLine((string)$line);
            if ($parsed === null) {
                continue;
            }
            $row = $parsed['row'];
            if ((string)($row['fpc'] ?? '') !== 'wait_timeout') {
                continue;
            }
            if ($sinceTs > 0 && $parsed['ts'] > 0 && $parsed['ts'] < $sinceTs) {
                continue;
            }
            $uri = \trim((string)($row['uri'] ?? ''));
            if ($uri === '') {
                continue;
            }
            $out[] = [
                'ts' => $parsed['ts'],
                'uri' => $uri,
                'total_ms' => (float)($row['total_ms'] ?? 0.0),
            ];
        }

        return $out;
    }

    /**
     * 拆分 URI 的组合前缀（消费规则镜像生产键推导）。
     *
     * $resolver 可注入测试替身；默认走 State::resolveLocalizationFromPathSegments
     * ——与线上 writeLocalizationHintsFromUri 同一消费数学（顺序无关、最多两段）。
     *
     * @param callable|null $resolver fn(list<string>):array 段解析器
     * @return array{
     *     combo:string,        // 规范组合前缀形态：'EUR/fr_FR'、'CNY'、'fr_FR' 或 ''（bare）
     *     currency:string,
     *     language:string,
     *     core:string,         // 剥前缀后的核路径（不含 query），永远 / 开头
     *     query:string,        // 原始 query（不含 ?）
     *     core_with_query:string,
     * }
     */
    public static function splitComboPrefix(string $uri, ?callable $resolver = null): array
    {
        $path = (string)(\parse_url($uri, \PHP_URL_PATH) ?: '/');
        $query = (string)(\parse_url($uri, \PHP_URL_QUERY) ?: '');
        $path = \trim($path);
        if ($path === '') {
            $path = '/';
        }
        $segments = \array_values(\array_filter(
            \explode('/', \trim($path, '/')),
            static fn(string $s): bool => $s !== ''
        ));

        $localization = ['currency' => '', 'language' => '', 'language_url_segment' => '', 'consumed' => 0];
        if ($segments !== []) {
            if ($resolver !== null) {
                $localization = (array)$resolver(\array_slice($segments, 0, 4)) + $localization;
            } else {
                try {
                    $localization = State::resolveLocalizationFromPathSegments(\array_slice($segments, 0, 4)) + $localization;
                } catch (\Throwable) {
                    // 解析失败按无前缀处理——宁可归一化退化，绝不让挖掘崩掉。
                }
            }
        }

        $consumed = (int)($localization['consumed'] ?? 0);
        $areaOffset = (int)($localization['area_offset'] ?? 0);
        $currency = \strtoupper(\trim((string)($localization['currency'] ?? '')));
        $language = \trim((string)($localization['language'] ?? ''));
        // canonical URL 段保留消费时的原始写法（fr_FR / zh 短码原样）——
        // 前缀形态键按「段原文」重建，不是归一化后的内部 locale。
        // 注意：绝不能用解析器返回的 remaining——它是在前 4 段切片数组上算的，
        // 深路径（前缀后 >2 段）会被截断。核段必须在完整段列表上按同公式自算。
        $coreSegments = \array_slice($segments, $areaOffset + $consumed);
        $prefixSegments = \array_slice($segments, $areaOffset, $consumed);
        $core = '/' . \implode('/', $coreSegments);
        if ($core === '/') {
            $core = '/';
        }

        $comboParts = [];
        foreach ($prefixSegments as $seg) {
            $comboParts[] = $seg;
        }
        // 观测形态：段原文原序——种子必须按它重建（fullUri 进叶键，反序到达
        // 与正序到达是两个不同的键）。规范组合键只用于聚合：currency 段
        // （3位大写）在前，locale 段在后，与消费顺序无关。
        $rawPrefix = \implode('/', $comboParts);
        $curSegs = [];
        $locSegs = [];
        foreach ($comboParts as $seg) {
            if (\strlen($seg) === 3 && \ctype_upper($seg) && \ctype_alpha($seg)) {
                $curSegs[] = \strtoupper($seg);
            } else {
                $locSegs[] = $seg;
            }
        }
        $combo = \implode('/', \array_merge($curSegs, $locSegs));

        return [
            'combo' => $combo,
            'raw_prefix' => $rawPrefix,
            'currency' => $currency,
            'language' => $language,
            'core' => $core,
            'query' => $query,
            'core_with_query' => $core . ($query !== '' ? '?' . $query : ''),
        ];
    }

    /**
     * 需求聚合：按 exact core（剥前缀后路径+query）汇总需求，
     * 记录每核的组合变体分布；另出 depth-1/depth-2 族聚合。
     *
     * @param list<array{ts:int,uri:string,total_ms:float}> $rows
     * @return array{
     *   total_rows:int,
     *   cores:array<string,array{demand:int,combos:array<string,int>,bare:int,first_ts:int,last_ts:int,max_ms:float,examples:list<string>}>,
     *   families_depth1:array<string,int>,
     *   families_depth2:array<string,int>,
     *   combo_forms:array<string,int>,
     * }
     */
    public static function aggregate(array $rows, ?callable $resolver = null): array
    {
        $cores = [];
        $fam1 = [];
        $fam2 = [];
        $comboForms = [];
        foreach ($rows as $row) {
            $split = self::splitComboPrefix((string)$row['uri'], $resolver);
            $coreKey = $split['core_with_query'];
            $combo = $split['combo'];
            $comboForms[$combo] = ($comboForms[$combo] ?? 0) + 1;

            if (!isset($cores[$coreKey])) {
                $cores[$coreKey] = [
                    'demand' => 0,
                    'combos' => [],
                    'raw_forms' => [],
                    'bare' => 0,
                    'first_ts' => 0,
                    'last_ts' => 0,
                    'max_ms' => 0.0,
                    'examples' => [],
                ];
            }
            $c = &$cores[$coreKey];
            $c['demand']++;
            $comboKey = $combo === '' ? 'bare' : $combo;
            $c['combos'][$comboKey] = ($c['combos'][$comboKey] ?? 0) + 1;
            // 观测原文前缀形态计数：正序/反序/短码写法落在同一规范 combo 下时，
            // 种子必须按更高频的观测原文重建——键同构（fullUri 逐字节进叶键）。
            $rawPrefix = (string)$split['raw_prefix'];
            if ($comboKey !== 'bare' && $rawPrefix !== '') {
                $c['raw_forms'][$comboKey][$rawPrefix] = ($c['raw_forms'][$comboKey][$rawPrefix] ?? 0) + 1;
            }
            if ($combo === '') {
                $c['bare']++;
            }
            $ts = (int)$row['ts'];
            if ($ts > 0) {
                if ($c['first_ts'] === 0 || $ts < $c['first_ts']) {
                    $c['first_ts'] = $ts;
                }
                if ($ts > $c['last_ts']) {
                    $c['last_ts'] = $ts;
                }
            }
            $c['max_ms'] = \max($c['max_ms'], (float)$row['total_ms']);
            if (\count($c['examples']) < 3) {
                $c['examples'][] = (string)$row['uri'];
            }
            unset($c);

            $coreSegs = \array_values(\array_filter(\explode('/', \trim($split['core'], '/'))));
            $f1 = '/' . ($coreSegs[0] ?? '');
            $fam1[$f1] = ($fam1[$f1] ?? 0) + 1;
            $f2 = '/' . \implode('/', \array_slice($coreSegs, 0, 2));
            $fam2[$f2] = ($fam2[$f2] ?? 0) + 1;
        }

        \uasort($cores, static fn(array $a, array $b): int => $b['demand'] <=> $a['demand']);
        \arsort($fam1);
        \arsort($fam2);
        \arsort($comboForms);

        return [
            'total_rows' => \count($rows),
            'cores' => $cores,
            'families_depth1' => $fam1,
            'families_depth2' => $fam2,
            'combo_forms' => $comboForms,
        ];
    }

    /**
     * 种子推荐选择（确定性，输入同则输出同）。
     *
     * 规则：
     *  - 候选 = 通过闸门评估的 exact core，按需求降序；
     *  - 入选条件：core demand >= minDemand，或其 depth-2 族 demand >= familyFloor
     *    （族热长尾：爬虫逐篇扫 /blog/category/* 类索引页，单页一次但族很热）；
     *  - 每核取观测组合变体 top variantsPerCore（bare 若观测到恒优先保留——
     *    裸形态是默认组合真实车道）；
     *  - 全局种子预算 maxSeeds，装满即停；
     *  - 种子 URI 形态 = 观测前缀原文 + core 路径（键同构：fullUri 进叶键，
     *    任何「美化」都会暖错车道）。
     *
     * @param array<string,array{demand:int,combos:array<string,int>,bare:int,max_ms:float,examples:list<string>}> $cores
     * @param array<string,int> $familiesDepth2
     * @param callable $gateEval fn(string $path):array{allow:bool,reason:string} 闸门评估（对 core path）
     * @param array{min_demand?:int,family_floor?:int,variants_per_core?:int,max_seeds?:int} $opts
     * @return array{
     *   seeds:list<array{uri:string,core:string,combo:string,demand:int,variant_demand:int,family:string,family_demand:int,max_ms:float,reason:string}>,
     *   rejected:array<string,string>,
     *   covered_rows:int,
     *   coverage_ratio:float,
     * }
     */
    public static function recommendSeeds(array $cores, array $familiesDepth2, callable $gateEval, array $opts = []): array
    {
        $minDemand = \max(1, (int)($opts['min_demand'] ?? 2));
        $familyFloor = \max(2, (int)($opts['family_floor'] ?? 4));
        $variantsPerCore = \max(1, (int)($opts['variants_per_core'] ?? 2));
        $maxSeeds = \max(1, (int)($opts['max_seeds'] ?? 60));

        // 族热排序：族内 core 按族需求降序优先于族外同 demand core——
        // 扫描器流量族的每篇都值得一席，长尾产品页只配 demand 达标者。
        $decorated = [];
        foreach ($cores as $coreKey => $c) {
            $path = (string)(\parse_url('x://h/' . \ltrim($coreKey, '/'), \PHP_URL_PATH) ?: '/');
            $coreSegs = \array_values(\array_filter(\explode('/', \trim($path, '/'))));
            $f2 = '/' . \implode('/', \array_slice($coreSegs, 0, 2));
            $famDemand = (int)($familiesDepth2[$f2] ?? 0);
            $decorated[] = [
                'core' => $coreKey,
                'path' => $path,
                'data' => $c,
                'family' => $f2,
                'family_demand' => $famDemand,
                'eligible' => $c['demand'] >= $minDemand || $famDemand >= $familyFloor,
            ];
        }
        \usort($decorated, static function (array $a, array $b): int {
            // 需求降序 → 族需求降序 → 字典序（确定性 tiebreak）。
            if ($a['data']['demand'] !== $b['data']['demand']) {
                return $b['data']['demand'] <=> $a['data']['demand'];
            }
            if ($a['family_demand'] !== $b['family_demand']) {
                return $b['family_demand'] <=> $a['family_demand'];
            }

            return \strcmp($a['core'], $b['core']);
        });

        $seeds = [];
        $rejected = [];
        $coveredRows = 0;
        foreach ($decorated as $item) {
            if (\count($seeds) >= $maxSeeds) {
                break;
            }
            $coreKey = $item['core'];
            if (!$item['eligible']) {
                $rejected[$coreKey] = 'below_threshold';
                continue;
            }
            $gate = $gateEval($item['path']);
            if (!($gate['allow'] ?? false)) {
                $rejected[$coreKey] = 'gate:' . (string)($gate['reason'] ?? 'deny');
                continue;
            }
            // query 形态：闸门 query_combo 拒绝已过滤；其余 query 变体保留但标注。
            $combos = $item['data']['combos'];
            \arsort($combos);
            // bare 优先（观测到时）——随后按变体需求降序。
            $ordered = [];
            if (isset($combos['bare'])) {
                $ordered['bare'] = $combos['bare'];
                unset($combos['bare']);
            }
            foreach ($combos as $k => $v) {
                $ordered[$k] = $v;
            }
            $taken = 0;
            foreach ($ordered as $combo => $variantDemand) {
                if ($taken >= $variantsPerCore || \count($seeds) >= $maxSeeds) {
                    break;
                }
                // 种子前缀=该规范 combo 下最高频的观测原文形态（无观测记录时退化规范序）。
                $prefix = $combo === 'bare' ? '' : $combo;
                $rawForms = (array)($item['data']['raw_forms'][$combo] ?? []);
                if ($rawForms !== []) {
                    \arsort($rawForms);
                    $prefix = (string)\array_key_first($rawForms);
                }
                $seedUri = ($prefix === '' ? '' : '/' . $prefix) . $item['path'];
                // coreKey 本身可能带 query——append 回种子。
                $qpos = \strpos($coreKey, '?');
                if ($qpos !== false) {
                    $seedUri .= \substr($coreKey, $qpos);
                }
                $seeds[] = [
                    'uri' => $seedUri,
                    'core' => $coreKey,
                    'combo' => $combo,
                    'demand' => $item['data']['demand'],
                    'variant_demand' => $variantDemand,
                    'family' => $item['family'],
                    'family_demand' => $item['family_demand'],
                    'max_ms' => $item['data']['max_ms'],
                    'reason' => $item['data']['demand'] >= $minDemand ? 'exact_demand' : 'family_hot',
                ];
                $taken++;
                $coveredRows += $variantDemand;
            }
            if ($taken === 0) {
                $rejected[$coreKey] = 'no_variant';
            }
        }

        $totalRows = \array_sum(\array_map(static fn(array $c): int => (int)$c['demand'], $cores));

        return [
            'seeds' => $seeds,
            'rejected' => $rejected,
            'covered_rows' => $coveredRows,
            'coverage_ratio' => $totalRows > 0 ? \round($coveredRows / $totalRows, 4) : 0.0,
        ];
    }

    /**
     * 期望叶相对路径（键同构验证注释）：种子 URI 在 html-disk 里的叶位置。
     * pg/{slot}/{host}/{uri-path}/index.html——与 FpcHtmlDiskStore::relativePageDir 同数学，
     * 但这里是纯字符串推导（只读校验用，绝不触发 pageDirectory 的副作用）。
     */
    public static function expectedLeafRelativePath(string $host, string $uriPath): string
    {
        $host = \strtolower(\trim($host));
        $path = \trim($uriPath);
        if ($path === '' || $path === '/') {
            return $host;
        }
        $query = '';
        $qpos = \strpos($path, '?');
        if ($qpos !== false) {
            $query = \substr($path, $qpos + 1);
            $path = \substr($path, 0, $qpos);
        }
        $rel = $host . '/' . \trim($path, '/');
        if ($query !== '') {
            $rel .= '/~q/' . \sha1($query);
        }

        return $rel;
    }

    /**
     * 当前 env 种子名单读取（与 seedHotLaneOffers 同源的过滤数学：
     * 只接受 JSON 数组/原生数组、店面相对路径或绝对 URL）。
     *
     * @param mixed $configured env 原值
     * @return list<string>
     */
    public static function normalizeConfiguredSeeds(mixed $configured): array
    {
        if (\is_string($configured)) {
            $decoded = \json_decode($configured, true);
            $configured = \is_array($decoded) ? $decoded : [];
        }
        $urls = [];
        if (\is_array($configured)) {
            foreach ($configured as $item) {
                if (!\is_scalar($item)) {
                    continue;
                }
                $item = \trim((string)$item);
                if ($item !== '' && ($item[0] === '/' || \preg_match('#^https?://#i', $item) === 1)) {
                    $urls[] = $item;
                }
            }
        }

        return \array_values(\array_unique($urls));
    }

    /**
     * 种子静态解剖：前缀消费 + 闸门形态 + 期望叶路径——验证与探针共用的输入。
     *
     * @return array{seed:string,combo:string,currency:string,language:string,core:string,leaf_rel:string}
     */
    public static function dissectSeed(string $seed, string $host, ?callable $resolver = null): array
    {
        $split = self::splitComboPrefix($seed, $resolver);
        $path = (string)(\parse_url($seed, \PHP_URL_PATH) ?: '/');
        $query = (string)(\parse_url($seed, \PHP_URL_QUERY) ?: '');

        return [
            'seed' => $seed,
            'combo' => $split['combo'],
            'currency' => $split['currency'],
            'language' => $split['language'],
            'core' => $split['core_with_query'],
            'leaf_rel' => self::expectedLeafRelativePath($host, $path . ($query !== '' ? '?' . $query : '')),
        ];
    }
}
