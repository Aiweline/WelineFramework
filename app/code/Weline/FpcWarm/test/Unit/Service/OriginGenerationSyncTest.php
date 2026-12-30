<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmOriginGenerationSync;
use Weline\Framework\App\Env;

/**
 * warm clone 必须吃到目标站 publish_state / 主题指针，否则 generationUid 会退化成构建号。
 */
final class OriginGenerationSyncTest extends TestCase
{
    private string $cloneEnv = '';
    private string $scope = '';

    protected function setUp(): void
    {
        $dir = \sys_get_temp_dir() . '/fpc-warm-origin-gen-' . \bin2hex(\random_bytes(4));
        \mkdir($dir, 0700, true);
        $this->cloneEnv = $dir . '/playinginchina.warm.env.php';
        \file_put_contents($this->cloneEnv, "<?php\nreturn [];\n");
        $this->scope = Env::stateScopeForFile($this->cloneEnv);
    }

    protected function tearDown(): void
    {
        if ($this->scope !== '') {
            $root = \rtrim((string)BP, '/\\') . '/var/env-scope/' . $this->scope;
            $this->removeTree($root);
        }
        if ($this->cloneEnv !== '' && \is_file($this->cloneEnv)) {
            @\unlink($this->cloneEnv);
            @\rmdir(\dirname($this->cloneEnv));
        }
    }

    public function testWriteCloneGenerationFilesPersistsOriginUidAndPointer(): void
    {
        $sync = new FpcWarmOriginGenerationSync((string)BP);
        $result = $sync->writeCloneGenerationFiles(
            $this->cloneEnv,
            [
                'chains' => [
                    '0|4|frontend' => [
                        'active' => [
                            'generation_uid' => '29286669d5db~playinginchina/v2~tu-20261228-213642-387f3b',
                            'deploy_build' => '29286669d5db',
                        ],
                    ],
                ],
            ],
            [
                'epoch' => 115,
                'map' => [
                    '0|4|frontend' => [
                        'batch_id' => 'tu-20261228-213642-387f3b',
                        'epoch' => 115,
                        'pair_segment' => 'playinginchina/v2',
                    ],
                ],
            ],
        );
        self::assertTrue($result['ok'] ?? false, (string)($result['reason'] ?? ''));
        self::assertSame('29286669d5db~playinginchina/v2~tu-20261228-213642-387f3b', $result['generation_uid'] ?? '');
        $publish = Env::scopedVarPath('deploy/publish_state.json', $this->scope);
        $pointer = Env::scopedVarPath('theme-update/current.json', $this->scope);
        self::assertFileExists($publish);
        self::assertFileExists($pointer);
        $written = \json_decode((string)\file_get_contents($publish), true);
        self::assertSame(
            '29286669d5db~playinginchina/v2~tu-20261228-213642-387f3b',
            (string)($written['chains']['0|4|frontend']['active']['generation_uid'] ?? ''),
        );
    }

    public function testWriteRejectsBuildOnlyGenerationUidMissing(): void
    {
        $sync = new FpcWarmOriginGenerationSync((string)BP);
        $result = $sync->writeCloneGenerationFiles(
            $this->cloneEnv,
            ['chains' => ['0|4|frontend' => ['active' => ['deploy_build' => '29286669d5db']]]],
            ['map' => ['0|4|frontend' => ['batch_id' => 'tu-x']]],
        );
        self::assertFalse($result['ok'] ?? true);
        self::assertSame('origin_generation_uid_missing', $result['reason'] ?? '');
    }

    private function removeTree(string $path): void
    {
        if (!\is_dir($path)) {
            return;
        }
        $items = \scandir($path) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . '/' . $item;
            if (\is_dir($full)) {
                $this->removeTree($full);
            } else {
                @\unlink($full);
            }
        }
        @\rmdir($path);
    }
}
