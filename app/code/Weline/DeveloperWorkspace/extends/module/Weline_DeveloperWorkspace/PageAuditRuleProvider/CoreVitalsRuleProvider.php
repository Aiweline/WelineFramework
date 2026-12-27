<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Extends\Module\Weline_DeveloperWorkspace\PageAuditRuleProvider;

use Weline\DeveloperWorkspace\Interface\PageAuditRuleProviderInterface;
use Weline\Framework\View\PublicStaticUrl;

class CoreVitalsRuleProvider implements PageAuditRuleProviderInterface
{
    public function getRuleManifests(): array
    {
        $js = PublicStaticUrl::fromModuleSource('Weline_DeveloperWorkspace::panel-audit-rules/vitals.js');

        return [
            [
                'id' => 'lcp-element',
                'group' => 'vitals',
                'title' => '最大内容绘制 (LCP)',
                'description' => 'Largest Contentful Paint 实测值（阈值：绿 ≤2.5s / 黄 ≤4s / 红 >4s，未模拟节流）',
                'level_when_hit' => 'critical',
                'modes' => ['instant', 'cold'],
                'entry' => ['js' => $js],
                'labels' => ['good' => '≤2.5s 良好', 'warn' => '≤4s 需优化', 'poor' => '>4s 较差'],
            ],
            [
                'id' => 'cls-sources',
                'group' => 'vitals',
                'title' => '累计布局偏移 (CLS) 来源',
                'description' => '布局稳定性（阈值：绿 ≤0.1 / 黄 ≤0.25 / 红 >0.25），列出发生位移的具体元素',
                'level_when_hit' => 'warning',
                'modes' => ['instant', 'cold'],
                'entry' => ['js' => $js],
            ],
            [
                'id' => 'ttfb-fcp-breakdown',
                'group' => 'vitals',
                'title' => '首字节与首屏绘制 (TTFB / FCP)',
                'description' => '导航计时分解（重定向/DNS/TLS/等待/首屏绘制，未模拟网络节流）',
                'level_when_hit' => 'warning',
                'modes' => ['instant', 'cold'],
                'entry' => ['js' => $js],
            ],
            [
                'id' => 'longtask-tbt-estimate',
                'group' => 'vitals',
                'title' => '长任务与阻塞时间估算 (TBT)',
                'description' => '主线程 >50ms 长任务统计（本机未节流估算值，非 Lighthouse 节流产出）',
                'level_when_hit' => 'warning',
                'modes' => ['instant', 'cold'],
                'entry' => ['js' => $js],
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        return true;
    }
}
