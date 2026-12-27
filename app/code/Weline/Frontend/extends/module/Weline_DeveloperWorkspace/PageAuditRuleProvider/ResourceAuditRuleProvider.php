<?php

declare(strict_types=1);

namespace Weline\Frontend\Extends\Module\Weline_DeveloperWorkspace\PageAuditRuleProvider;

use Weline\DeveloperWorkspace\Interface\PageAuditRuleProviderInterface;
use Weline\Framework\View\PublicStaticUrl;

class ResourceAuditRuleProvider implements PageAuditRuleProviderInterface
{
    public function getRuleManifests(): array
    {
        $js = PublicStaticUrl::fromModuleSource('Weline_Frontend::panel-audit-rules/resources.js');

        return [
            [
                'id' => 'render-blocking-script',
                'group' => 'javascript',
                'title' => '阻塞解析的同步 JS (未 defer/async)',
                'description' => '对标 Lighthouse render-blocking-resources：检查 head/正文内无 defer/async 的外链 script',
                'level_when_hit' => 'critical',
                'modes' => ['instant', 'cold'],
                'entry' => ['js' => $js],
            ],
            [
                'id' => 'render-blocking-stylesheet',
                'group' => 'css',
                'title' => '阻塞渲染的样式表',
                'description' => '检查非 print 等阻塞媒体查询的外链 CSS 与超大 CSS 文件',
                'level_when_hit' => 'warning',
                'modes' => ['instant', 'cold'],
                'entry' => ['js' => $js],
            ],
            [
                'id' => 'large-javascript',
                'group' => 'javascript',
                'title' => '超大 JavaScript 资源 (>260KB)',
                'description' => '基于 Resource Timing 统计大体积 JS（沿用框架原有大 JS 阈值 260KB）',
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
