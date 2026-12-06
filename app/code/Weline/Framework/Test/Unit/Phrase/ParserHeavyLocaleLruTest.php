<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Phrase;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Weline\Framework\Phrase\Parser;

final class ParserHeavyLocaleLruTest extends TestCase
{
    protected function setUp(): void
    {
        Parser::clearWorkerCaches();
    }

    protected function tearDown(): void
    {
        Parser::clearWorkerCaches();
    }

    public function testHeavyLocaleResidentCapEvictsBeyondResidentMax(): void
    {
        // BUG-204：默认上限 1→4（双语交替下 max=1 每请求互逐全量重载，CPU 绞肉机）。
        self::assertSame(4, $this->invoke('heavyLocaleResidentMax'));

        $localeCache = new ReflectionProperty(Parser::class, 'workerLocaleWordsCache');
        $globalCache = new ReflectionProperty(Parser::class, 'workerGlobalDictionaryWordsCache');

        $seed = static function (string $locale) use ($localeCache, $globalCache): void {
            $localeCache->setValue(null, \array_merge($localeCache->getValue(), [
                'fp|' . $locale . '|heavy' => ['hello' => 'world'],
            ]));
            $globalCache->setValue(null, \array_merge($globalCache->getValue(), [
                'fp|' . $locale . '|scope' => ['hello' => 'world'],
            ]));
        };

        foreach (['aa_AA', 'bb_BB', 'cc_CC'] as $locale) {
            $seed($locale);
            $this->invoke('touchHeavyLocaleResident', $locale);
        }

        // 上限 4：三个 locale 全部驻留，不驱逐。
        self::assertSame(['aa_AA', 'bb_BB', 'cc_CC'], $this->invoke('heavyLocaleResidents'));
        self::assertArrayHasKey('fp|aa_AA|heavy', $localeCache->getValue());
        self::assertArrayHasKey('fp|cc_CC|heavy', $localeCache->getValue());

        // 第 4 个仍驻留；第 5 个触发最冷驱逐。
        $seed('dd_DD');
        $this->invoke('touchHeavyLocaleResident', 'dd_DD');
        self::assertSame(['aa_AA', 'bb_BB', 'cc_CC', 'dd_DD'], $this->invoke('heavyLocaleResidents'));

        $seed('ee_EE');
        $this->invoke('touchHeavyLocaleResident', 'ee_EE');
        self::assertSame(['bb_BB', 'cc_CC', 'dd_DD', 'ee_EE'], $this->invoke('heavyLocaleResidents'));
        self::assertArrayNotHasKey('fp|aa_AA|heavy', $localeCache->getValue());
        self::assertArrayHasKey('fp|ee_EE|heavy', $localeCache->getValue());
    }

    public function testClearWorkerCachesResetsHeavyLocaleLru(): void
    {
        $this->invoke('touchHeavyLocaleResident', 'zh_Hans_CN');
        $this->invoke('touchHeavyLocaleResident', 'en_US');
        self::assertNotSame([], $this->invoke('heavyLocaleResidents'));
        Parser::clearWorkerCaches();
        self::assertSame([], $this->invoke('heavyLocaleResidents'));
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        $reflection = new ReflectionMethod(Parser::class, $method);

        return $reflection->invoke(null, ...$args);
    }
}
