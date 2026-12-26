<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityPageInputDigest;

final class AutoloadO1AndCanonicalizeTest extends TestCase
{
    public function testAutoloaderUsesO1LoadedMapAndRecognizesEnums(): void
    {
        $src = (string) \file_get_contents(\dirname(__DIR__, 7) . '/app/autoload.php');
        self::assertStringNotContainsString('in_array($path, \get_included_files(), true)', $src, '禁止每次 autoload 线性扫描 get_included_files()');
        self::assertStringContainsString('$loadedFiles = \array_fill_keys(\get_included_files(), true)', $src);
        self::assertStringContainsString('$poisoned = isset($loadedFiles[$path]);', $src);
        self::assertStringContainsString('enum_exists($symbol, false)', $src);
        self::assertStringContainsString('require_once $path;', $src);
        self::assertStringContainsString('opcache_invalidate', $src, '部分包含毒化自愈仍需保留');
    }

    public function testCanonicalizeDeterministicAndEquivalentDigest(): void
    {
        $method = new \ReflectionMethod(ThemeLayoutEntityPageInputDigest::class, 'canonicalize');
        $input = [
            'list' => [
                ['b' => 2, 'a' => 1],
                ['a' => 3, 'b' => 0],
                ['a' => 1, 'b' => 1],
            ],
        ];
        $out = $method->invoke(null, $input);
        self::assertSame([
            'a' => 1,
            'b' => 1,
        ], $out['list'][0] === ['a' => 1, 'b' => 1] ? $out['list'][0] : []);
        self::assertSame($method->invoke(null, $input), $out, 'canonicalize 必须幂等确定');

        // 对比参考实现（原比较器语义）输出必须一致
        $ref = static function (mixed $v) use (&$ref): mixed {
            if (!\is_array($v)) return $v;
            if (\array_is_list($v)) {
                $o = [];
                foreach ($v as $x) { $o[] = $ref($x); }
                \usort($o, static fn($a, $b) => \strcmp(\json_encode($a, JSON_UNESCAPED_SLASHES), \json_encode($b, JSON_UNESCAPED_SLASHES)));
                return $o;
            }
            \ksort($v);
            foreach ($v as $k => $x) { $v[$k] = $ref($x); }
            return $v;
        };
        self::assertSame(\json_encode($ref($input)), \json_encode($out));
    }
}
