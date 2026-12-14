<?php

declare(strict_types=1);

namespace Weline\Theme\Service\Warmup;

use Weline\Framework\Service\Warmup\WarmupTaskInterface;
use Weline\Theme\Service\ThemeHeadChromeJsPack;

/**
 * 主题 head chrome JS pack 的启动预热产物（与 CSS pack 同一总线）。
 *
 * build = 完整组装一次，产物 = packCacheKey → {url,path} 索引；
 * apply = 把索引写回主题缓存（长 TTL），worker 启动直接命中。
 */
final class HeadJsPackWarmupTask implements WarmupTaskInterface
{
    public const CACHE_TTL = 86400;

    public function __construct(
        private readonly ThemeHeadChromeJsPack $pack,
        private readonly string $area = 'frontend',
    ) {
    }

    public function name(): string
    {
        return 'theme.head_js_pack.' . $this->area;
    }

    public function key(): string
    {
        $generation = '';
        try {
            $generation = (string)\Weline\Framework\Cache\StorefrontCacheKeyContext::pageGenerationValue();
        } catch (\Throwable) {
            $generation = '';
        }

        return \sha1((string)\json_encode(['v1', $this->area, $generation]));
    }

    public function build(): array
    {
        $this->pack->warmAreaPacks($this->area);

        return $this->pack->drainPublishedPackIndex();
    }

    public function apply(array $artifact): void
    {
        foreach ($artifact as $key => $entry) {
            if (!\is_string($key) || $key === '' || !\is_array($entry)) {
                continue;
            }
            $url = (string)($entry['url'] ?? '');
            $path = (string)($entry['path'] ?? '');
            if ($url === '' || $path === '' || !\is_file($path)) {
                continue;
            }
            try {
                \w_cache('theme')->set($key, ['url' => $url, 'path' => $path], self::CACHE_TTL);
            } catch (\Throwable) {
            }
        }
    }
}
