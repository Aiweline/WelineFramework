<?php

declare(strict_types=1);

namespace Weline\FileManager\Extends\Module\Weline_DeveloperWorkspace\PageAuditRuleProvider;

use Weline\DeveloperWorkspace\Interface\PageAuditRuleProviderInterface;
use Weline\Framework\View\PublicStaticUrl;

class ImageAuditRuleProvider implements PageAuditRuleProviderInterface
{
    public function getRuleManifests(): array
    {
        $js = PublicStaticUrl::fromModuleSource('Weline_FileManager::panel-audit-rules/images.js');

        return [
            [
                'id' => 'image-explicit-dimensions',
                'group' => 'images',
                'title' => '图片缺少固定宽高 (width/height)',
                'description' => '对标 Lighthouse unsized-images：检查 <img> 是否声明 width/height 属性及 CSS 防位移（width/height 属性 + height:auto/aspect-ratio）',
                'level_when_hit' => 'critical',
                'modes' => ['instant', 'cold'],
                'entry' => ['js' => $js],
            ],
            [
                'id' => 'image-aspect-ratio-mismatch',
                'group' => 'images',
                'title' => '图片宽高比属性失真',
                'description' => 'HTML width/height 比例与自然图比例偏差过大，可能导致拉伸变形',
                'level_when_hit' => 'warning',
                'modes' => ['instant', 'cold'],
                'entry' => ['js' => $js],
            ],
            [
                'id' => 'image-offscreen-lazy',
                'group' => 'images',
                'title' => '首屏外图片未开启懒加载',
                'description' => '对标 Lighthouse offscreen-images：折叠线以下图片建议 loading="lazy"',
                'level_when_hit' => 'warning',
                'modes' => ['instant', 'cold'],
                'entry' => ['js' => $js],
            ],
            [
                'id' => 'image-format-budget',
                'group' => 'images',
                'title' => '图片格式与体积优化 (WebP/AVIF/尺寸)',
                'description' => '对标 Lighthouse modern-image-formats / responsive-images：大图建议 WebP/AVIF 且尺寸匹配展示尺寸',
                'level_when_hit' => 'notice',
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
