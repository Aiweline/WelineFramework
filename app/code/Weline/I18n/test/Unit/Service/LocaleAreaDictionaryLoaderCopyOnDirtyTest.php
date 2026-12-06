<?php
declare(strict_types=1);
namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\I18n\Service\LocaleAreaDictionaryLoader;

/**
 * BUG-208 copy-on-dirty 契约：generated 袋机器产出天然合规，
 * includeBag 全净零拷贝返回 include 本体；脏词袋退化为旧过滤语义，逐字节等价。
 */
final class LocaleAreaDictionaryLoaderCopyOnDirtyTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/weline-bagcop-' . bin2hex(random_bytes(6)) . '/';
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '*.php') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    private function writeBag(string $name, array $words): string
    {
        $path = $this->dir . $name . '.php';
        file_put_contents($path, '<?php return ' . var_export($words, true) . ';');
        return $path;
    }

    /** @return array<string, string> */
    private function includeBag(string $path): array
    {
        $m = new \ReflectionMethod(LocaleAreaDictionaryLoader::class, 'includeBag');
        $m->setAccessible(true);
        return (array)$m->invoke(null, $path);
    }

    public function testCleanBagVerbatimSemantics(): void
    {
        $words = ['alpha' => 'A', 'beta' => 'B', 'gamma' => 'Γ'];
        $path = $this->writeBag('clean', $words);
        self::assertSame($words, $this->includeBag($path));
    }

    public function testDirtyBagMatchesLegacyFilterExactly(): void
    {
        // 脏项三形态：空键、空译文、非字符串值
        $mixed = [
            'valid1' => 'V1',
            '' => 'empty-key',
            'valid2' => 'V2',
            'emptyval' => '',
            'valid3' => 'V3',
            7 => 'numeric-key',
        ];
        $path = $this->writeBag('dirty', $mixed);
        // 参照实现：旧过滤循环
        $raw = (array)include $path;
        $legacy = [];
        foreach ($raw as $w => $t) {
            if (is_string($w) && is_string($t) && $w !== '' && $t !== '') {
                $legacy[$w] = $t;
            }
        }
        self::assertSame($legacy, $this->includeBag($path));
        self::assertSame(['valid1' => 'V1', 'valid2' => 'V2', 'valid3' => 'V3'], $this->includeBag($path));
    }

    public function testCleanBagZeroCopyMemoryDelta(): void
    {
        // 2 万词条大袋：copy-on-dirty 全净路径不得比裸 include 多占整袋内存。
        $big = [];
        for ($i = 0; $i < 20000; $i++) {
            $big['word_' . $i . '_padding_padding'] = 'translation_value_' . $i . '_padding_padding';
        }
        $path = $this->writeBag('bigclean', $big);
        // 预热 opcache/编译：先裸 include 一次
        (array)include $path;
        gc_collect_cycles();
        $before = memory_get_usage();
        $baseline = (array)include $path;
        $includeDelta = memory_get_usage() - $before;
        unset($baseline);
        gc_collect_cycles();

        $before2 = memory_get_usage();
        $bag = $this->includeBag($path);
        $bagDelta = memory_get_usage() - $before2;
        unset($bag);
        gc_collect_cycles();

        // 旧实现 bagDelta ≈ 2×includeDelta（include 本体 + 过滤重建）；
        // copy-on-dirty 全净：bagDelta ≈ includeDelta（容忍 25% 记账抖动）。
        self::assertGreaterThan(1024 * 1024, $includeDelta, 'fixture too small to be meaningful');
        self::assertLessThan(
            (int)($includeDelta * 1.25),
            $bagDelta,
            "clean bag must be zero-copy: include {$includeDelta} vs bag {$bagDelta}"
        );
    }

    public function testMissingFileReturnsEmpty(): void
    {
        self::assertSame([], $this->includeBag($this->dir . 'nonexistent.php'));
    }
}
