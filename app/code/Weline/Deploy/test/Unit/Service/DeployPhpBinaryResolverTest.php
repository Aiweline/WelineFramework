<?php

declare(strict_types=1);

namespace Weline\Deploy\Test\Unit\Service;

\defined('BP') || \define('BP', \dirname(__DIR__, 7) . \DIRECTORY_SEPARATOR);
\defined('DS') || \define('DS', \DIRECTORY_SEPARATOR);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('VENDOR_PATH') || \define('VENDOR_PATH', BP . 'vendor' . DS);
\defined('PUB') || \define('PUB', PUB);
\defined('DEV') || \define('DEV', false);
\defined('DEBUG') || \define('DEBUG', false);
\defined('SANDBOX') || \define('SANDBOX', false);
require_once APP_CODE_PATH . 'Weline/Framework/Common/functions.php';

use PHPUnit\Framework\TestCase;
use Weline\Deploy\Service\DeployCoreUpdateService;
use Weline\Deploy\Service\DeployPhpBinaryResolver;

final class DeployPhpBinaryResolverTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $tempRoots = [];

    protected function tearDown(): void
    {
        foreach ($this->tempRoots as $root) {
            $this->removeTree($root);
        }
        $this->tempRoots = [];
        parent::tearDown();
    }

    public function testResolvePrefersPinnedPhpBinary(): void
    {
        $root = $this->makeTempRoot();
        $pinned = $root . '/custom/bin/php';
        $bundled = $root . '/extend/server/php/bin/php';
        $this->writeExecutable($pinned);
        $this->writeExecutable($bundled);
        $this->writePin($root, $pinned);

        self::assertSame($pinned, DeployPhpBinaryResolver::resolve($root));
    }

    public function testResolveFallsBackToBundledPhpWhenPinMissing(): void
    {
        $root = $this->makeTempRoot();
        $bundled = $root . '/extend/server/php/bin/php';
        $this->writeExecutable($bundled);

        self::assertSame($bundled, DeployPhpBinaryResolver::resolve($root));
    }

    public function testRewriteCommandAnchorsEveryPhpSegment(): void
    {
        $root = $this->makeTempRoot();
        $bundled = $root . '/extend/server/php/bin/php';
        $this->writeExecutable($bundled);
        $quoted = escapeshellarg($bundled);

        self::assertSame(
            $quoted . ' bin/w setup:upgrade -f --keep-maintenance && ' . $quoted . ' bin/w server:reload -r 2>&1',
            DeployPhpBinaryResolver::rewriteCommand(
                'php bin/w setup:upgrade -f --keep-maintenance && php bin/w server:reload -r 2>&1',
                $root
            )
        );
    }

    public function testRewriteCommandKeepsNonLeadingPhpTokens(): void
    {
        $root = $this->makeTempRoot();
        $bundled = $root . '/extend/server/php/bin/php';
        $this->writeExecutable($bundled);
        $quoted = escapeshellarg($bundled);

        self::assertSame(
            $quoted . ' bin/w setup:upgrade --route=php',
            DeployPhpBinaryResolver::rewriteCommand('php bin/w setup:upgrade --route=php', $root)
        );
    }

    public function testCoreUpdateChainUsesResolvedBinary(): void
    {
        $root = $this->makeTempRoot();
        $bundled = $root . '/extend/server/php/bin/php';
        $this->writeExecutable($bundled);
        $quoted = escapeshellarg($bundled);

        $method = new \ReflectionMethod(DeployCoreUpdateService::class, 'buildCommandChain');
        $chain = $method->invoke(null, $root, 'dev');

        self::assertStringContainsString($quoted . ' bin/w update:core -b ' . escapeshellarg('dev') . ' 2>&1', $chain['update']);
        self::assertStringContainsString($quoted . ' bin/w setup:upgrade -f --from-core-update 2>&1', $chain['setup']);
        self::assertStringContainsString($quoted . ' bin/w server:reload -r 2>&1', $chain['reload']);
    }

    private function makeTempRoot(): string
    {
        $root = sys_get_temp_dir() . '/weline-deploy-php-' . bin2hex(random_bytes(6));
        mkdir($root, 0755, true);
        $this->tempRoots[] = $root;

        return $root;
    }

    private function writeExecutable(string $path): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($path, "#!/bin/sh\nexit 0\n");
        chmod($path, 0755);
    }

    private function writePin(string $root, string $binary): void
    {
        $pinPath = $root . '/var/server/php-binary.pin';
        $dir = dirname($pinPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        file_put_contents($pinPath, $binary . "\n");
    }

    private function removeTree(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->removeTree($path . DIRECTORY_SEPARATOR . $entry);
        }
        @rmdir($path);
    }
}
