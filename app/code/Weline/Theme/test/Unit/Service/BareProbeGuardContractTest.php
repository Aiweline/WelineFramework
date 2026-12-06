<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * D-FW-06b 警钟规则契约（2026-11-28 生产实证 e554 全站 500）：
 *
 * probeArmed/probeLog 是 ThemeDirectoryResolver 的后加取证方法。部署快照上的
 * resolver 可能没有它们，此时任何裸调用 `ThemeDirectoryResolver::probeArmed()`
 * / `::probeLog()` 都是 Error 级 fatal——且这些调用点全在店面最热路径
 * （模板解析 / 实体烘焙 / head 资产链），一炸就是全站 500。
 *
 * 规则：凡引用探针体系的文件，所有探针接触必须收敛进 method_exists 守卫的
 * probeEmit 通道，发射本体整体 try/catch。本契约对每个消费文件断言：
 *   1. 存在守卫通道（probeEmit 或 probesAvailable）；
 *   2. 业务代码体内不出现绕过守卫的裸静态调用。
 */
final class BareProbeGuardContractTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string}>
     */
    public static function guardedFiles(): iterable
    {
        yield 'SolidifiedControllerTemplateResolver' => [
            'app/code/Weline/Theme/Service/LayoutEntity/SolidifiedControllerTemplateResolver.php',
        ];
        yield 'ThemeLayoutEntityMaterializer' => [
            'app/code/Weline/Theme/Service/LayoutEntity/ThemeLayoutEntityMaterializer.php',
        ];
        yield 'ThemeHeadChromeCssPack' => [
            'app/code/Weline/Theme/Service/ThemeHeadChromeCssPack.php',
        ];
    }

    /**
     * @dataProvider guardedFiles
     */
    public function testProbeTouchesAreGuarded(string $relativePath): void
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }
        $src = (string)\file_get_contents((string)\BP . $relativePath);
        self::assertNotSame('', $src, $relativePath . ' unreadable');

        // 1. 守卫通道存在：probeEmit 方法体，且以 method_exists 双判定探针方法。
        self::assertStringContainsString('function probeEmit(', $src, $relativePath);
        self::assertStringContainsString("'probeArmed'", $src, $relativePath);
        self::assertStringContainsString("'probeLog'", $src, $relativePath);
        self::assertMatchesRegularExpression(
            '/method_exists\(\s*(?:\\\\?Weline\\\\Theme\\\\Service\\\\)?ThemeDirectoryResolver::class\s*,\s*\'probeArmed\'\s*\)/s',
            $src,
            $relativePath . ' must method_exists-guard probeArmed',
        );

        // 2. probeEmit 发射本体整体 try/catch（方法头后 200 字符内出现 try）。
        self::assertMatchesRegularExpression(
            '/function probeEmit\([^)]*\)[^{]*\{[\s\S]{0,200}?try \{/s',
            $src,
            $relativePath . ' probeEmit body must be try/catch wrapped',
        );

        // 3. 业务代码体内不得有裸探针接触：把 probeEmit/probesAvailable 方法体
        //    从源码中剥离后，不得再出现 ::probeArmed( / ::probeLog( 调用形态。
        $stripped = self::stripMethodBody($src, 'probeEmit');
        $stripped = self::stripMethodBody($stripped, 'probesAvailable');
        self::assertDoesNotMatchRegularExpression(
            '/ThemeDirectoryResolver::probeArmed\s*\(/',
            $stripped,
            $relativePath . ' has bare probeArmed() outside the guarded channel',
        );
        self::assertDoesNotMatchRegularExpression(
            '/ThemeDirectoryResolver::probeLog\s*\(/',
            $stripped,
            $relativePath . ' has bare probeLog() outside the guarded channel',
        );
    }

    /**
     * 删除一个 private static function 的完整方法体（按大括号配平），
     * 供「守卫外无裸调用」断言使用。方法不存在时原样返回。
     */
    private static function stripMethodBody(string $src, string $method): string
    {
        $pos = \strpos($src, 'function ' . $method . '(');
        if ($pos === false) {
            return $src;
        }
        $braceStart = \strpos($src, '{', $pos);
        if ($braceStart === false) {
            return $src;
        }
        $depth = 0;
        $len = \strlen($src);
        for ($i = $braceStart; $i < $len; $i++) {
            if ($src[$i] === '{') {
                $depth++;
            } elseif ($src[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return \substr($src, 0, $pos) . \substr($src, $i + 1);
                }
            }
        }

        return $src;
    }
}
