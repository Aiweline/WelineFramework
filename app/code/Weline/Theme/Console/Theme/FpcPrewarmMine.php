<?php

declare(strict_types=1);

namespace Weline\Theme\Console\Theme;

use Weline\Framework\App\Env;
use Weline\Framework\App\Localization\LocalizationProviderRegistry;
use Weline\Framework\Cache\Service\StorefrontWarmup\StorefrontWarmupExcludeGate;
use Weline\Framework\Cache\Service\StorefrontWarmup\StorefrontWarmupHttpClient;
use Weline\Framework\Console\CommandInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Output\Cli\Printing;
use Weline\Theme\Service\Warmup\StorefrontPrewarmMiningService;

/**
 * A3 需求驱动挖掘（minimal 形态）：从 RouterPerf wait_timeout 结局行挖出
 * 高频重建车道，产出 env fpc_prewarm_hot_urls 的推荐名单与覆盖测算。
 *
 * 只产出推荐——绝不自动改写 env（人工/半自动确认入口）。在生产机执行：
 *   php bin/w theme:fpc-prewarm-mine --hours=24 --probe
 * 探针走回环+Host（与预热管道同通道），探 MISS 会实付一次 SSR——
 * 用 --probe-budget 控制成本上限。
 */
class FpcPrewarmMine implements CommandInterface
{
    public const ALIASES = ['theme:fpc-prewarm-mine'];

    public function __construct(
        private readonly Printing $printing,
    ) {
    }

    public function command(): string
    {
        return self::ALIASES[0];
    }

    public function tip(): string
    {
        return __('挖掘高频重建车道：wait_timeout 需求聚合 → env 预热种子推荐名单');
    }

    public function help(): array
    {
        return [
            'usage' => [
                'php bin/w theme:fpc-prewarm-mine [--log=path] [--hours=24] [--min-demand=2] [--family-floor=4] [--variants-per-core=2] [--max-seeds=60] [--probe] [--probe-budget=40] [--site=host] [--json]',
            ],
            'note' => __('在生产机执行（读 var/log/php_error.log）。--probe 回环实测种子叶温（MISS 实付 SSR，受 probe-budget 约束）。输出末段为可直接粘贴进 env.php 的 fpc_prewarm_hot_urls 名单。'),
        ];
    }

    public function execute(array $args = [], array $options = []): void
    {
        $merged = \array_merge($args, $options);
        $asJson = !empty($merged['json']);

        $logPath = \trim((string)($merged['log'] ?? ''));
        if ($logPath === '') {
            $logPath = \rtrim((string)\constant('BP'), '/\\') . '/var/log/php_error.log';
        }
        if (!\is_file($logPath)) {
            $this->printing->error(__('日志不可读：') . $logPath);

            return;
        }
        $hours = \max(0, (int)($merged['hours'] ?? 0));
        $sinceTs = $hours > 0 ? \time() - $hours * 3600 : 0;

        $host = \trim((string)($merged['site'] ?? ''));
        if ($host === '') {
            $host = $this->defaultHost();
        }

        // ---- 1. 挖掘：wait_timeout 需求行 ----
        $lines = $this->tailLines($logPath, 200000);
        $rows = StorefrontPrewarmMiningService::extractWaitTimeoutRows($lines, $sinceTs);
        $agg = StorefrontPrewarmMiningService::aggregate($rows);

        // ---- 2. 推荐 ----
        $gate = new StorefrontWarmupExcludeGate();
        $gateEval = static fn(string $path): array => $gate->evaluate($path);
        $opts = [
            'min_demand' => \max(1, (int)($merged['min-demand'] ?? 2)),
            'family_floor' => \max(2, (int)($merged['family-floor'] ?? 4)),
            'variants_per_core' => \max(1, (int)($merged['variants-per-core'] ?? 2)),
            'max_seeds' => \max(1, (int)($merged['max-seeds'] ?? 60)),
        ];
        $recommendation = StorefrontPrewarmMiningService::recommendSeeds(
            $agg['cores'],
            $agg['families_depth2'],
            $gateEval,
            $opts
        );

        // ---- 3. 当前 env 种子解剖 + 静态验证 ----
        try {
            $configured = Env::get('wls.performance.fpc_prewarm_hot_urls', []);
        } catch (\Throwable) {
            $configured = [];
        }
        $currentSeeds = StorefrontPrewarmMiningService::normalizeConfiguredSeeds($configured);
        [$activeLangs, $activeCurrencies] = $this->activeLocalesAndCurrencies();

        // ---- 4. 探针（可选） ----
        $probeBudget = \max(0, (int)($merged['probe-budget'] ?? 40));
        $doProbe = !empty($merged['probe']) && $probeBudget > 0 && $host !== '';
        $probeResults = [];
        if ($doProbe) {
            $probeTargets = [];
            foreach ($currentSeeds as $seed) {
                $probeTargets['current:' . $seed] = $seed;
            }
            foreach ($recommendation['seeds'] as $seed) {
                $probeTargets['reco:' . $seed['uri']] = $seed['uri'];
            }
            $probeResults = $this->probeSeeds(\array_slice($probeTargets, 0, $probeBudget, true), $host);
        }

        // ---- 5. 报告组装 ----
        $report = $this->buildReport($agg, $recommendation, $currentSeeds, $activeLangs, $activeCurrencies, $gate, $host, $probeResults, $sinceTs, $hours);

        if ($asJson) {
            $this->printing->printing((string)\json_encode($report, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));

            return;
        }
        $this->printReport($report, $recommendation);
    }

    /**
     * @param array<string,string> $targets key=label, value=seed uri
     * @return array<string,array{verdict:string,status:int,fpc:string,ms:float,detail:string}>
     */
    private function probeSeeds(array $targets, string $host): array
    {
        $client = new StorefrontWarmupHttpClient($host);
        $results = [];
        foreach ($targets as $label => $uri) {
            $started = \microtime(true);
            // getVisitor：不打 pierce/bypass——与真实访客同路径，MISS 即实付 SSR 并发布。
            $first = $client->getVisitor($uri);
            $ms = \round((\microtime(true) - $started) * 1000, 1);
            $hit = \str_contains(\strtoupper((string)($first['fpc'] ?? '')), 'HIT');
            $status = (int)($first['status'] ?? 0);
            $verdict = 'unknown';
            $detail = '';
            if (!$first['ok']) {
                if ($status === 404) {
                    $verdict = 'dead_404';
                } elseif ($status >= 300 && $status < 400) {
                    $verdict = 'redirect';
                } elseif ($status >= 500) {
                    $verdict = 'error_5xx';
                } else {
                    $verdict = 'unreachable';
                }
                $detail = (string)($first['reason'] ?? '');
            } elseif ($hit) {
                $verdict = 'warm_hit';
            } else {
                // 冷车道：第一发已实付 SSR。第二发复测区分「可发布冷」vs「死车道
                // （渲染但不发布——zh_CN 类）」。第二发 HIT=可发布，仍 MISS=不发布。
                $second = $client->getVisitor($uri);
                $secondHit = \str_contains(\strtoupper((string)($second['fpc'] ?? '')), 'HIT');
                $verdict = $secondHit ? 'cold_publishable' : 'no_publish_dead';
                $detail = 'first_status=' . $status;
            }
            $results[$label] = [
                'verdict' => $verdict,
                'status' => $status,
                'fpc' => (string)($first['fpc'] ?? ''),
                'ms' => $ms,
                'detail' => $detail,
            ];
        }

        return $results;
    }

    /**
     * @return array{0:list<string>,1:list<string>}
     */
    private function activeLocalesAndCurrencies(): array
    {
        $langs = [];
        $currencies = [];
        try {
            /** @var LocalizationProviderRegistry $registry */
            $registry = ObjectManager::getInstance(LocalizationProviderRegistry::class);
            foreach ((array)$registry->availableLanguageCodes() as $code) {
                $langs[] = \strtolower((string)$code);
            }
            foreach ((array)$registry->preferredCurrencyCodes() as $code) {
                $currencies[] = \strtoupper((string)$code);
            }
        } catch (\Throwable) {
            // 注册表不可用时退化为「不做静态语种/币种判定」。
        }

        return [$langs, $currencies];
    }

    /**
     * @param array<string,mixed> $agg
     * @param array<string,mixed> $recommendation
     * @param list<string> $currentSeeds
     * @param list<string> $activeLangs
     * @param list<string> $activeCurrencies
     * @param array<string,array<string,mixed>> $probeResults
     * @return array<string,mixed>
     */
    private function buildReport(
        array $agg,
        array $recommendation,
        array $currentSeeds,
        array $activeLangs,
        array $activeCurrencies,
        StorefrontWarmupExcludeGate $gate,
        string $host,
        array $probeResults,
        int $sinceTs,
        int $hours
    ): array {
        // 当前种子审计
        $currentAudit = [];
        foreach ($currentSeeds as $seed) {
            $dissect = StorefrontPrewarmMiningService::dissectSeed($seed, $host);
            $staticNotes = [];
            if ($dissect['language'] !== '' && $activeLangs !== [] && !\in_array(\strtolower($dissect['language']), $activeLangs, true)) {
                $staticNotes[] = 'locale_inactive:' . $dissect['language'];
            }
            if ($dissect['currency'] !== '' && $activeCurrencies !== [] && !\in_array(\strtoupper($dissect['currency']), $activeCurrencies, true)) {
                $staticNotes[] = 'currency_inactive:' . $dissect['currency'];
            }
            $gateEval = $gate->evaluate((string)(\parse_url($seed, \PHP_URL_PATH) ?: $seed));
            if (!($gateEval['allow'] ?? false)) {
                $staticNotes[] = 'gate:' . (string)($gateEval['reason'] ?? 'deny');
            }
            $probe = $probeResults['current:' . $seed] ?? null;
            $currentAudit[] = [
                'seed' => $seed,
                'combo' => $dissect['combo'],
                'core' => $dissect['core'],
                'leaf_rel' => $dissect['leaf_rel'],
                'static_notes' => $staticNotes,
                'probe' => $probe,
            ];
        }

        // 推荐种子注解
        $recoAnnotated = [];
        foreach ((array)$recommendation['seeds'] as $seed) {
            $dissect = StorefrontPrewarmMiningService::dissectSeed((string)$seed['uri'], $host);
            $probe = $probeResults['reco:' . $seed['uri']] ?? null;
            $recoAnnotated[] = $seed + [
                'leaf_rel' => $dissect['leaf_rel'],
                'probe' => $probe,
            ];
        }

        return [
            'window' => [
                'hours' => $hours,
                'since_ts' => $sinceTs,
                'total_wait_timeout_rows' => $agg['total_rows'],
                'distinct_cores' => \count((array)$agg['cores']),
            ],
            'families_depth1' => $agg['families_depth1'],
            'families_depth2' => \array_slice((array)$agg['families_depth2'], 0, 15, true),
            'combo_forms' => \array_slice((array)$agg['combo_forms'], 0, 12, true),
            'recommended_seeds' => $recoAnnotated,
            'rejected' => $recommendation['rejected'],
            'coverage' => [
                'covered_rows' => $recommendation['covered_rows'],
                'coverage_ratio' => $recommendation['coverage_ratio'],
                'note' => '种子直接吸收其 exact URI 车道的 wait_timeout 需求；family 覆盖需人工按族表决策',
            ],
            'current_env_seeds' => $currentAudit,
            'env_php_block' => \array_map(static fn(array $s): string => (string)$s['uri'], (array)$recommendation['seeds']),
        ];
    }

    /**
     * @param array<string,mixed> $report
     * @param array<string,mixed> $recommendation
     */
    private function printReport(array $report, array $recommendation): void
    {
        $w = $report['window'];
        $this->printing->note(\sprintf(
            '挖掘窗口：%s  wait_timeout 行：%d  distinct cores：%d',
            $w['hours'] > 0 ? $w['hours'] . 'h' : '全量日志',
            $w['total_wait_timeout_rows'],
            $w['distinct_cores']
        ));

        $this->printing->note('== depth-2 族需求（前 15） ==');
        foreach ((array)$report['families_depth2'] as $fam => $demand) {
            $this->printing->printing(\sprintf('  %4d  %s', $demand, $fam));
        }

        $this->printing->note('== 组合前缀形态分布（前 12） ==');
        foreach ((array)$report['combo_forms'] as $combo => $count) {
            $this->printing->printing(\sprintf('  %4d  [%s]', $count, $combo === '' ? 'bare' : $combo));
        }

        $this->printing->note('== 当前 env 种子审计 ==');
        foreach ((array)$report['current_env_seeds'] as $audit) {
            $probe = \is_array($audit['probe'] ?? null) ? $audit['probe'] : null;
            $probeText = $probe === null
                ? 'unprobed'
                : \sprintf('%s (status=%d fpc=%s %.0fms)', $probe['verdict'], $probe['status'], (string)($probe['fpc'] ?? ''), $probe['ms']);
            $notes = $audit['static_notes'] !== [] ? ' ⚠ ' . \implode(',', (array)$audit['static_notes']) : '';
            $this->printing->printing(\sprintf('  %-45s core=%-30s probe=%s%s', (string)$audit['seed'], (string)$audit['core'], $probeText, $notes));
        }

        $this->printing->note('== 推荐种子（' . \count((array)$report['recommended_seeds']) . ' 条，覆盖率 '
            . \round((float)$report['coverage']['coverage_ratio'] * 100, 1) . '% wait_timeout 行） ==');
        foreach ((array)$report['recommended_seeds'] as $seed) {
            $probe = \is_array($seed['probe'] ?? null) ? $seed['probe'] : null;
            $probeText = $probe === null ? '' : ' probe=' . $probe['verdict'];
            $this->printing->printing(\sprintf(
                '  %-50s demand=%d(%s) fam=%s×%d max=%.0fms%s',
                (string)$seed['uri'],
                $seed['demand'],
                $seed['reason'],
                $seed['family'],
                $seed['family_demand'],
                $seed['max_ms'],
                $probeText
            ));
        }

        $rejected = (array)$report['rejected'];
        if ($rejected !== []) {
            $this->printing->note('== 被闸门/门槛拒绝的需求核（前 10，暖这些=浪费） ==');
            foreach (\array_slice($rejected, 0, 10, true) as $core => $why) {
                $this->printing->printing(\sprintf('  %-45s %s', $core, $why));
            }
        }

        $this->printing->note('== env.php 粘贴块（wls.performance.fpc_prewarm_hot_urls） ==');
        $this->printing->printing('[');
        foreach ((array)$report['env_php_block'] as $uri) {
            $this->printing->printing("    '" . \str_replace("'", "\\'", (string)$uri) . "',");
        }
        $this->printing->printing(']');
    }

    /**
     * 读日志尾部行（日志可能数 MB，全量读内存可控但截取尾部足够覆盖窗口）。
     *
     * @return list<string>
     */
    private function tailLines(string $path, int $maxLines): array
    {
        $lines = @\file($path, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        if (!\is_array($lines)) {
            return [];
        }
        if (\count($lines) > $maxLines) {
            $lines = \array_slice($lines, -$maxLines);
        }

        return \array_values($lines);
    }

    private function defaultHost(): string
    {
        try {
            $host = \trim((string)Env::get('website.url', ''));
            if ($host !== '') {
                return (string)(\parse_url($host, \PHP_URL_HOST) ?: $host);
            }
        } catch (\Throwable) {
        }

        return '';
    }
}
