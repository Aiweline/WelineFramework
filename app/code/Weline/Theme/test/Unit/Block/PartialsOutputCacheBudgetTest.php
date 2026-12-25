<?php
declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Block;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Block\Partials;

/**
 * Process-local partial HTML bag must honour its own byte/entry budget;
 * 12-24 the worker was OOM-killed on /ar_SA/policy/accessibility while the
 * deep scan reported Partials::$partialOutputCache far above its 2MB budget.
 */
final class PartialsOutputCacheBudgetTest extends TestCase
{
    public function testRememberPartialOutputHonoursByteAndEntryBudget(): void
    {
        $partials = (new \ReflectionClass(Partials::class))->newInstanceWithoutConstructor();
        $remember = new \ReflectionMethod(Partials::class, 'rememberPartialOutput');
        $remember->setAccessible(true);

        $maxBytes = (new \ReflectionClassConstant(Partials::class, 'PARTIAL_OUTPUT_CACHE_MAX_BYTES'))->getValue();
        $maxEntries = (new \ReflectionClassConstant(Partials::class, 'PARTIAL_OUTPUT_CACHE_MAX'))->getValue();
        $entryMax = (new \ReflectionClassConstant(Partials::class, 'PARTIAL_OUTPUT_CACHE_ENTRY_MAX_BYTES'))->getValue();

        $cacheProp = new \ReflectionProperty(Partials::class, 'partialOutputCache');
        $cacheProp->setAccessible(true);
        $bytesProp = new \ReflectionProperty(Partials::class, 'partialOutputCacheBytes');
        $bytesProp->setAccessible(true);

        try {
            Partials::clearOutputCache();
            $html = \str_repeat('x', 100_000);
            for ($i = 0; $i < 200; $i++) {
                $remember->invoke($partials, 'k' . $i, $html, 'fresh', 300);
            }

            $cache = (array)$cacheProp->getValue();
            self::assertLessThanOrEqual($maxEntries, \count($cache));
            self::assertLessThanOrEqual($maxBytes, (int)$bytesProp->getValue());
            foreach ($cache as $entry) {
                self::assertLessThanOrEqual($entryMax, \strlen((string)($entry['html'] ?? '')));
            }
        } finally {
            Partials::clearOutputCache();
        }
    }

    public function testOversizedFragmentIsNeverStoredInProcessBag(): void
    {
        $partials = (new \ReflectionClass(Partials::class))->newInstanceWithoutConstructor();
        $remember = new \ReflectionMethod(Partials::class, 'rememberPartialOutput');
        $remember->setAccessible(true);
        $entryMax = (new \ReflectionClassConstant(Partials::class, 'PARTIAL_OUTPUT_CACHE_ENTRY_MAX_BYTES'))->getValue();
        $cacheProp = new \ReflectionProperty(Partials::class, 'partialOutputCache');
        $cacheProp->setAccessible(true);

        try {
            Partials::clearOutputCache();
            $remember->invoke($partials, 'huge', \str_repeat('y', $entryMax + 1), 'fresh', 300);
            self::assertArrayNotHasKey('huge', (array)$cacheProp->getValue());
        } finally {
            Partials::clearOutputCache();
        }
    }
}
