<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmAssistService;
use Weline\FpcWarm\Service\FpcWarmReceiverService;
use Weline\FpcWarm\Service\FpcWarmSenderService;
use Weline\FpcWarm\Service\FpcWarmSshLaneService;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateAutoService;

/**
 * 主题代次沿用门禁（按构建输入摘要收敛，不再每次全量编译）：
 *  - 协助方 `theme:update site` 不带 -f：输入未变零编译，变了才增量建新代次；
 *  - 页面烘焙所在代次（批次号 + 世代 + 输入摘要）随包写入 manifest.theme_batches；
 *  - 目标站 stage 沿用同一代次（已是则零编译；落后一代且输入一致才构建），其余拒绝；
 *  - 代次变化的渲染不能续进旧部署。
 */
final class ThemeBatchAdoptionContractTest extends TestCase
{
    public function testAssistConvergesWithoutForceFlag(): void
    {
        $body = $this->methodSource(FpcWarmAssistService::class, 'compileSiteThemesInEnv');
        self::assertStringContainsString("'--site=' . \$websiteCode,", $body);
        self::assertStringNotContainsString("'-f'", $body, '协助预热不得强制全量编译');
    }

    public function testAssistPassesCompiledBatchesToSender(): void
    {
        $body = $this->methodSource(FpcWarmAssistService::class, 'warmWithRenderEnv');
        self::assertStringContainsString("\$digest = (string)(\$t['source_digest'] ?? '');", $body);
        self::assertStringContainsString("'source_digest' => \$digest", $body);
        self::assertStringContainsString("'theme_batches' => \$themeBatches", $body);
    }

    public function testEveryManifestPathCarriesBatches(): void
    {
        foreach (['buildChunkBody', 'pushChunk', 'pushViaSshLane'] as $method) {
            self::assertStringContainsString(
                "'theme_batches' => \$this->deployThemeBatches(\$deployId)",
                $this->methodSource(FpcWarmSenderService::class, $method),
                $method . ' 的包元数据必须带代次'
            );
        }
        self::assertStringContainsString(
            "'theme_batches' => (array)(\$identity['theme_batches'] ?? [])",
            (string)\file_get_contents((string)(new \ReflectionClass(FpcWarmSshLaneService::class))->getFileName())
        );
    }

    public function testStageAdoptsBatchBeforeImport(): void
    {
        $stage = $this->methodSource(FpcWarmReceiverService::class, 'stage');
        $gate = \strpos($stage, '$this->adoptThemeBatches(');
        $begin = \strpos($stage, 'beginStagingGeneration(');
        self::assertNotFalse($gate);
        self::assertNotFalse($begin);
        self::assertLessThan($begin, $gate, '代次沿用必须先于开暂存世代/导入');
        self::assertStringContainsString(
            '->adoptForWebsite($websiteCode, $expected)',
            $this->methodSource(FpcWarmReceiverService::class, 'adoptThemeBatches')
        );
    }

    public function testAdoptRefusesGapAndSourceMismatch(): void
    {
        $adopt = $this->methodSource(ThemeUpdateAutoService::class, 'adopt');
        self::assertStringContainsString("\$state['epoch'] + 1 !== \$expectedEpoch", $adopt, '只允许恰好落后一代');
        self::assertStringContainsString("'source_mismatch'", $adopt, '输入摘要不一致必须拒绝');
        self::assertStringContainsString("'aligned'", $adopt, '已是该代次零编译');
        self::assertLessThan(
            \strpos($adopt, '->promote($batchId)'),
            \strpos($adopt, "'adopt_verify_failed'"),
            '校验失败不得切换'
        );
    }

    public function testConvergeSkipsWhenDigestUnchanged(): void
    {
        $converge = $this->methodSource(ThemeUpdateAutoService::class, 'converge');
        self::assertStringContainsString('->batchSourceDigest($current)', $converge);
        self::assertStringContainsString('$storedDigest === $digest || $storedDigest === \'\'', $converge);
        self::assertStringContainsString("'unchanged'", $converge);
        self::assertStringContainsString("'materialize' => true", $converge, '本机缺产物只补齐当前代次');
    }

    public function testResumeRejectsDifferentBatchesButPushOnlyKeepsState(): void
    {
        $sender = (new \ReflectionClass(FpcWarmSenderService::class))->newInstanceWithoutConstructor();
        $load = new \ReflectionMethod(FpcWarmSenderService::class, 'loadState');
        $base = ['assist_id' => 1, 'origin' => 'https://a.test', 'host' => 'a.test', 'code_commit' => 'c', 'theme_build_id' => 'b'];
        $a = '{"2":{"batch_id":"tu-a","epoch":9,"source_digest":"d1"}}';
        $b = '{"2":{"batch_id":"tu-b","epoch":10,"source_digest":"d2"}}';
        $path = \tempnam(\sys_get_temp_dir(), 'fw-state-');
        self::assertIsString($path);
        try {
            \file_put_contents($path, (string)\json_encode(['identity' => $base + ['theme_batches' => $a], 'deploy_id' => 'fw-x']));
            self::assertNotNull($load->invoke($sender, $path, $base + ['theme_batches' => $a]), '同代次续跑');
            self::assertNull($load->invoke($sender, $path, $base + ['theme_batches' => $b]), '代次变了必须新开部署');
            self::assertNotNull($load->invoke($sender, $path, $base), '只推送（未编译）沿用已存部署');
        } finally {
            \unlink($path);
        }

        $normalize = new \ReflectionMethod(FpcWarmSenderService::class, 'normalizeThemeBatches');
        self::assertSame(
            [
                '2' => ['batch_id' => 'tu-a', 'epoch' => 9, 'source_digest' => 'd1'],
                '4' => ['batch_id' => '', 'epoch' => 0, 'source_digest' => ''],
            ],
            $normalize->invoke($sender, [
                '4' => ['epoch' => -1],
                '2' => ['batch_id' => 'tu-a', 'epoch' => '9', 'source_digest' => 'd1'],
                '0' => ['epoch' => 5],
                '3' => 'not-an-array',
            ])
        );
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new \ReflectionMethod($class, $method);
        $lines = \file((string)$ref->getFileName());
        self::assertIsArray($lines);

        return \implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }
}
