<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmAssistService;
use Weline\FpcWarm\Service\FpcWarmReceiverService;
use Weline\FpcWarm\Service\FpcWarmSenderService;
use Weline\FpcWarm\Service\FpcWarmSshLaneService;
use Weline\Theme\Service\ThemeUpdate\ThemeSiteCompileService;

/**
 * 主题切换世代门禁：
 *  - 协助方全量编译后，页面烘焙的世代（`.e{epoch}`）随包写入 manifest.theme_epochs；
 *  - 目标站 stage 全量编译到同一世代才导入，超前或编译后不等即拒绝（不激活）；
 *  - 世代变化的渲染不能续进旧部署。
 */
final class ThemeEpochGateContractTest extends TestCase
{
    public function testSiteCompileReportsPointerEpoch(): void
    {
        self::assertStringContainsString(
            "'epoch' => \$this->batches->pointerEpoch(\$themeId)",
            $this->methodSource(ThemeSiteCompileService::class, 'compileForWebsite')
        );
    }

    public function testAssistPassesCompiledEpochsToSender(): void
    {
        $body = $this->methodSource(FpcWarmAssistService::class, 'warmWithRenderEnv');
        self::assertStringContainsString("\$themeEpochs[(string)(int)\$t['theme_id']] = (int)(\$t['epoch'] ?? 0)", $body);
        self::assertStringContainsString("'theme_epochs' => \$themeEpochs", $body);
    }

    public function testEveryManifestPathCarriesEpochs(): void
    {
        foreach (['buildChunkBody', 'pushChunk', 'pushViaSshLane'] as $method) {
            self::assertStringContainsString(
                "'theme_epochs' => \$this->deployThemeEpochs(\$deployId)",
                $this->methodSource(FpcWarmSenderService::class, $method),
                $method . ' 的包元数据必须带世代'
            );
        }
        self::assertStringContainsString(
            "'theme_epochs' => (array)(\$identity['theme_epochs'] ?? [])",
            (string)\file_get_contents((string)(new \ReflectionClass(FpcWarmSshLaneService::class))->getFileName())
        );
    }

    public function testStageGatesOnEpochBeforeImport(): void
    {
        $stage = $this->methodSource(FpcWarmReceiverService::class, 'stage');
        $gate = \strpos($stage, '$this->alignThemeEpochs(');
        $begin = \strpos($stage, 'beginStagingGeneration(');
        self::assertNotFalse($gate);
        self::assertNotFalse($begin);
        self::assertLessThan($begin, $gate, '世代对齐必须先于开暂存世代/导入');

        $align = $this->methodSource(FpcWarmReceiverService::class, 'alignThemeEpochs');
        self::assertStringContainsString('->compileForWebsite($websiteCode, true)', $align, '目标站必须全量编译');
        self::assertStringContainsString("'theme_epoch_mismatch:target_ahead:'", $align);
        self::assertStringContainsString("'theme_epoch_mismatch:' . \\json_encode(\$after)", $align, '编译后仍不等必须拒绝');
    }

    public function testResumeRejectsDifferentEpochsButPushOnlyKeepsState(): void
    {
        $sender = (new \ReflectionClass(FpcWarmSenderService::class))->newInstanceWithoutConstructor();
        $load = new \ReflectionMethod(FpcWarmSenderService::class, 'loadState');
        $base = ['assist_id' => 1, 'origin' => 'https://a.test', 'host' => 'a.test', 'code_commit' => 'c', 'theme_build_id' => 'b'];
        $path = \tempnam(\sys_get_temp_dir(), 'fw-state-');
        self::assertIsString($path);
        try {
            \file_put_contents($path, (string)\json_encode(['identity' => $base + ['theme_epochs' => '{"2":9}'], 'deploy_id' => 'fw-x']));
            self::assertNotNull($load->invoke($sender, $path, $base + ['theme_epochs' => '{"2":9}']), '同世代续跑');
            self::assertNull($load->invoke($sender, $path, $base + ['theme_epochs' => '{"2":10}']), '世代变了必须新开部署');
            self::assertNotNull($load->invoke($sender, $path, $base), '只推送（未编译）沿用已存部署');
        } finally {
            \unlink($path);
        }

        $normalize = new \ReflectionMethod(FpcWarmSenderService::class, 'normalizeThemeEpochs');
        self::assertSame(['2' => 9, '4' => 0], $normalize->invoke($sender, ['4' => -1, '2' => '9', '0' => 5, 'x' => 3]));
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new \ReflectionMethod($class, $method);
        $lines = \file((string)$ref->getFileName());
        self::assertIsArray($lines);

        return \implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }
}
