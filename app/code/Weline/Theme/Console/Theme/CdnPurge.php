<?php

declare(strict_types=1);

namespace Weline\Theme\Console\Theme;

use Weline\Framework\Console\CommandInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Output\Cli\Printing;
use Weline\Theme\Service\Cdn\BudgetedPurgeAdapter;
use Weline\Theme\Service\Cdn\CurlCdnPurgeTransport;
use Weline\Theme\Service\Cdn\GlobalRegionImpactResolver;
use Weline\Theme\Service\Cdn\HttpCdnPurgeAdapter;
use Weline\Theme\Service\Cdn\LogPurgeObserver;
use Weline\Theme\Service\Cdn\PurgeBatchPlanner;
use Weline\Theme\Service\Cdn\PurgeBudgetGate;
use Weline\Theme\Service\Cdn\PurgeWarmup;

/**
 * 一次「变更 → 失效 → 预热」的完整编排。
 *
 * 默认 **dry-run**：只打印影响面、分批计划、预热 URL，不发任何请求。
 * 只有显式 `--live` 且站点配置里配好 zone（endpoint/token）才会真的打 CDN；
 * 没配置时按失败处理并留下续跑点，绝不假装成功。
 */
class CdnPurge implements CommandInterface
{
    public const ALIASES = ['theme:cdn-purge'];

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
        return __('按变更文件执行 CDN 渐进失效（默认 dry-run；--live 才真发请求）');
    }

    public function help(): array
    {
        return [
            'usage' => [
                'php bin/w theme:cdn-purge <path…> --sites=a.test,b.test [--live] [--batch-size=100] [--budget=10]',
            ],
            'note' => __('--live 需要站点配置 cdn.purge.zones 里对应 host 的 endpoint/token'),
        ];
    }

    public function execute(array $args = [], array $options = []): void
    {
        $sitesOption = \trim((string)($options['sites'] ?? ($args['sites'] ?? '')));
        $paths = [];
        foreach ($args as $key => $value) {
            if ($key === 'command' || $key === 'sites' || \is_array($value)) {
                continue;
            }
            $candidate = \trim((string)$value);
            if ($candidate === ''
                || \str_starts_with($candidate, '--')
                || !\str_contains($candidate, '/')
                || \in_array($candidate, self::ALIASES, true)
                || \in_array($candidate, ['live', 'dry-run', 'dry'], true)
                || ($sitesOption !== '' && $candidate === $sitesOption)
            ) {
                continue;
            }
            $paths[] = $candidate;
        }

        if ($paths === []) {
            $this->printing->warning(__('请给出至少一个变更文件路径'));

            return;
        }
        $zones = \array_values(\array_filter(\array_map('trim', \explode(',', $sitesOption))));
        if ($zones === []) {
            // 未显式给 --sites 时自动取 CDN Domain 注册表里所有启用域
            // （CDN Domain 是 purge 通道的权威注册表——通道可不可用由它决定，
            // 不该让操作员再手工报一遍站点名）。
            $zones = $this->enabledCdnDomains();
        }
        if ($zones === []) {
            $this->printing->warning(__('请用 --sites=a.test,b.test 给出目标站点（CDN Domain 注册表为空或未启用任何域）'));

            return;
        }

        // --live 可能进 $options['live']，也可能作为裸 token 出现在 $args 里，两种都认。
        $live = !empty($options['live'])
            || !empty($args['live'])
            || \in_array('live', \array_map(
                static fn($v): string => \strtolower(\trim((string)$v)),
                \array_filter($args, 'is_string'),
            ), true);
        $batchSize = (int)($options['batch-size'] ?? PurgeBatchPlanner::DEFAULT_BATCH_SIZE);
        $budget = (int)($options['budget'] ?? 10);

        /** @var GlobalRegionImpactResolver $resolver */
        $resolver = ObjectManager::getInstance(GlobalRegionImpactResolver::class);
        $impact = $resolver->resolve($paths);
        /** @var PurgeBatchPlanner $planner */
        $planner = ObjectManager::getInstance(PurgeBatchPlanner::class);
        /** @var PurgeWarmup $warmup */
        $warmup = ObjectManager::getInstance(PurgeWarmup::class);

        $scope = $impact['shared']
            ? __('共享失效（全站）')
            : ($impact['exact'] !== [] ? __('精确失效：' . \implode(', ', $impact['exact'])) : __('无需 HTML 失效'));
        $this->printing->note(__('影响面：') . $scope);
        $this->printing->note(__('模式：') . ($live ? __('LIVE（会真的打 CDN）') : __('dry-run（不发请求）')));

        $plan = $planner->plan($impact, $zones, $batchSize);
        if ($plan === []) {
            $this->printing->note(__('无需 purge（无 HTML 失效目标且无静态 URL 目标）'));
        } else {
            $rows = [];
            foreach ($plan as $index => $batch) {
                $rows[] = [
                    (string)$index,
                    $batch['zone'],
                    $batch['mode'],
                    (string)\count($batch['targets']),
                    \implode(' ', \array_slice($batch['targets'], 0, 3)),
                ];
            }
            $this->printing->table([__('批次'), __('zone'), __('模式'), __('目标数'), __('示例目标')], $rows);
        }

        $warmUrls = $warmup->urlsFor($impact, $zones);
        if ($warmUrls !== []) {
            $this->printing->note(__('预热 URL：') . \count($warmUrls));
            foreach (\array_slice($warmUrls, 0, 5) as $url) {
                $this->printing->printing($url);
            }
        }

        if (!$live) {
            $this->printing->note(__('dry-run 结束：加 --live 才会真正执行 purge'));

            return;
        }
        if ($plan === []) {
            return;
        }

        /** @var LogPurgeObserver $observer */
        $observer = ObjectManager::getInstance(LogPurgeObserver::class);
        $observer->record([
            'stage' => 'impact',
            'reason' => $impact['shared'] ? 'shared' : 'exact',
            'count' => \count($paths),
        ]);

        $zonesConfig = $this->zoneConfig();
        // 哑弹防线（2026-12-03 生产实证）：zone 无 env 配置时 runGuarded 不报错，
        // 只打印「已完成批次：0」，操作员误以为 purge 成功而 HTML 在边缘永生。
        // 2026-12-04 消歧：env 没配不等于清不了——Weline_Cdn 的 Domain/Account
        // 体系（zone_id + 账户凭据，后台已配）是活通道，优先降级到它；
        // 两边都没有才中止/点名。
        $zonesInPlan = \array_values(\array_unique(\array_map(
            static fn(array $batch): string => (string)$batch['zone'],
            $plan,
        )));
        $hasConfig = static fn(string $zone): bool => isset($zonesConfig[$zone])
            && \is_array($zonesConfig[$zone])
            && !empty($zonesConfig[$zone]['endpoint'])
            && !empty($zonesConfig[$zone]['token']);
        $fallback = new \Weline\Theme\Service\Cdn\CachePurgerFallbackAdapter();
        $deadZones = [];
        $fallbackZones = [];
        foreach ($zonesInPlan as $zone) {
            if ($hasConfig($zone)) {
                continue;
            }
            if ($fallback->isUsable($zone)) {
                $fallbackZones[] = $zone;
            } else {
                $deadZones[] = $zone;
            }
        }
        if ($zonesInPlan !== [] && \count($deadZones) === \count($zonesInPlan)) {
            $this->printing->error(\__(
                '中止：目标 zone（%{}）既无 cdn/purge/zones 配置也无 CDN Domain/账户凭据——继续执行只会得到「已完成批次：0」哑弹。',
                \implode(', ', $deadZones),
            ));

            return;
        }
        foreach ($deadZones as $dead) {
            $this->printing->warning(\__('zone %{} 无任何可用 purge 通道（无 env 配置、无 CDN Domain 凭据），该 zone 的批次将被跳过（不是成功）', $dead));
        }
        // 降级通道（CDN Domain/账户凭据）是默认自适应行为，不逐 zone 提示；
        // 只有两通道皆无的 dead zone 才点名（上面的 warning/中止）。
        $adapter = new class(new HttpCdnPurgeAdapter(new CurlCdnPurgeTransport(), $zonesConfig), $fallback, $zonesConfig) implements \Weline\Theme\Service\Cdn\CdnPurgeAdapterInterface {
            public function __construct(
                private readonly \Weline\Theme\Service\Cdn\HttpCdnPurgeAdapter $primary,
                private readonly \Weline\Theme\Service\Cdn\CachePurgerFallbackAdapter $fallback,
                private readonly array $zonesConfig,
            ) {
            }

            public function purge(string $zone, array $targets): bool
            {
                $config = $this->zonesConfig[$zone] ?? null;
                if (\is_array($config) && !empty($config['endpoint']) && !empty($config['token'])) {
                    return $this->primary->purge($zone, $targets);
                }

                return $this->fallback->purge($zone, $targets);
            }
        };
        if ($budget > 0) {
            $adapter = new BudgetedPurgeAdapter($adapter, new PurgeBudgetGate($budget, 60));
        }

        $result = $planner->runGuarded($plan, $adapter);
        foreach ($result['log'] as $entry) {
            $observer->record([
                'stage' => 'purge',
                'zone' => $entry['zone'],
                'mode' => $entry['mode'],
                'reason' => $entry['reason'],
                'count' => 1,
                'extra' => ['index' => $entry['index'], 'ok' => $entry['ok']],
            ]);
        }

        $this->printing->note(__('已完成批次：') . (string)$result['done']);
        if ($result['circuitOpen']) {
            $this->printing->warning(__('熔断：连续失败达阈值，已停止；续跑点 = ') . (string)$result['resumeFrom']);
        } elseif ($result['failed'] !== null) {
            $this->printing->warning(__('失败批次：') . (string)$result['failed'] . __('；续跑点 = ') . (string)$result['resumeFrom']);
        }
    }

    /** @return array<string, array{endpoint:string,token:string,field?:string}> */
    private function zoneConfig(): array
    {
        try {
            $config = \Weline\Framework\App\Env::getInstance()->getConfig('cdn/purge/zones', []);
        } catch (\Throwable) {
            $config = [];
        }

        return \is_array($config) ? $config : [];
    }

    /**
     * CDN Domain 注册表里启用的域名清单（去 www 名归一为裸域——zone 语义）。
     *
     * @return list<string>
     */
    private function enabledCdnDomains(): array
    {
        try {
            /** @var \Weline\Cdn\Model\Domain $model */
            $model = clone ObjectManager::getInstance(\Weline\Cdn\Model\Domain::class);
            $rows = (array)$model->reset()
                ->where(\Weline\Cdn\Model\Domain::schema_fields_ENABLED, 1)
                ->select()
                ->fetchArray();
            $zones = [];
            foreach ($rows as $row) {
                $name = \strtolower(\trim((string)($row[\Weline\Cdn\Model\Domain::schema_fields_DOMAIN_NAME] ?? '')));
                if ($name === '') {
                    continue;
                }
                // zone 语义归一：www.x.com 与 x.com 同一 zone，按裸域去重。
                $zones[] = \str_starts_with($name, 'www.') ? \substr($name, 4) : $name;
            }

            return \array_values(\array_unique($zones));
        } catch (\Throwable) {
            return [];
        }
    }
}
