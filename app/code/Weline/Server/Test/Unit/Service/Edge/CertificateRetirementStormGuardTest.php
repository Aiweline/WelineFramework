<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service\Edge;

use PHPUnit\Framework\TestCase;
use Weline\Server\Service\Edge\CertificateMaterialUpdateCoordinator;
use Weline\Server\Service\Edge\Gateway\GatewayClient;
use Weline\Server\Service\Edge\Gateway\GatewayPaths;
use Weline\Server\Service\Edge\Gateway\GatewayProjectStateFilesystem;
use Weline\Server\Service\Edge\Gateway\ProjectCertificateGenerationStore;

/**
 * 防退役重播风暴与空壳网关痕迹误判回归测试。
 *
 * 生产实证（2026-12-27 changanhanfu 宿主机）：
 * - /var/lib/weline-gateway 只是安装中止留下的空目录（无 trust/host-id、无 socket、无 unit、无进程），
 *   hostGatewayTrustObservation 却因 home() 存在抛错 -> gatewayObservationIndeterminate=true，
 *   导致全部站点退役证明集恒 incomplete、runtime_pending 永不收敛（有的卡了 2 个月）。
 * - requested_mode=auto 且已回退 fallback_wls、registration NEVER_ATTEMPTED 的端点被判为网关参与者，
 *   向不存在的网关 submitBuiltRegistration 必抛错，同样卡死退役。
 * - 卡死队列每 15 分钟回放对未变化 manifest 连发多轮 SSL_CERT_RELOAD，把正在慢渲染的忙 Worker
 *   打到 laggard fail-stop。
 */
final class CertificateRetirementStormGuardTest extends TestCase
{
    private string $projectRoot = '';
    private string $gatewayHome = '';
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        $base = \PHP_OS_FAMILY === 'Darwin' ? '/tmp' : \sys_get_temp_dir();
        $this->projectRoot = \realpath($this->makeTempDir($base, 'wls-ret-storm-proj-'));
        $this->makeDir($this->projectRoot . '/app/etc/ssl');

        $this->gatewayHome = $this->makeTempDir(
            \sys_get_temp_dir(),
            'wls-gw-observe-',
        );

        foreach (['WLS_GATEWAY_TEST_MODE', 'WLS_GATEWAY_HOME'] as $name) {
            $this->savedEnv[$name] = \getenv($name);
        }
        \putenv('WLS_GATEWAY_TEST_MODE=1');
        \putenv('WLS_GATEWAY_HOME=' . $this->gatewayHome);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            $value === false ? \putenv($name) : \putenv($name . '=' . $value);
        }
        $this->removeTree($this->projectRoot);
        $this->removeTree($this->gatewayHome);
    }

    public function testMissingGatewayHomeObservedAsAbsent(): void
    {
        $this->removeTree($this->gatewayHome);
        self::assertSame('absent', $this->observeHostGatewayTrust());
    }

    public function testEmptyPlainGatewayHomeDirectoryDoesNotBlockRevocation(): void
    {
        self::assertIsArray(\lstat($this->gatewayHome));
        self::assertSame([], \array_diff((array)\scandir($this->gatewayHome, SCANDIR_SORT_NONE), ['.', '..']));
        self::assertSame('absent', $this->observeHostGatewayTrust());
    }

    public function testNonEmptyGatewayHomeWithoutHostIdStillFailsClosed(): void
    {
        \file_put_contents($this->gatewayHome . '/unexpected-marker', 'x');
        $this->expectRuntimeMessage('Trusted WLS Gateway footprint exists without its host identity.');
        $this->observeHostGatewayTrust();
    }

    public function testSymlinkedHomePointingToNonEmptyDirStillFailsClosed(): void
    {
        $target = \sys_get_temp_dir() . '/wls-gw-link-target-' . \bin2hex(\random_bytes(8));
        $this->makeDir($target);
        $linkPath = $this->gatewayHome . '-link';
        try {
            self::assertTrue(\symlink($target, $linkPath));
            \putenv('WLS_GATEWAY_HOME=' . $linkPath);
            self::assertSame('absent', $this->observeHostGatewayTrust(), '软链指向空目录等价于空 home');
            \file_put_contents($target . '/real-file', '1');
            $this->expectRuntimeMessage('Trusted WLS Gateway footprint exists without its host identity.');
            $this->observeHostGatewayTrust();
        } finally {
            if (\is_link($linkPath)) {
                @\unlink($linkPath);
            }
            $this->removeTree($target);
        }
    }

    public function testSpecificSocketFootprintWithoutHostIdStillFailsClosed(): void
    {
        $paths = new GatewayPaths();
        $socketDir = \dirname($paths->projectSocketFile());
        $this->makeDir($socketDir);
        \file_put_contents($paths->projectSocketFile(), '');
        $this->expectRuntimeMessage('Trusted WLS Gateway footprint exists without its host identity.');
        $this->observeHostGatewayTrust();
    }

    public function testHostIdPresentObservedAsPresent(): void
    {
        $paths = new GatewayPaths();
        $this->makeDir(\dirname($paths->hostIdFile()));
        \file_put_contents($paths->hostIdFile(), 'host-test-id');
        self::assertSame('present', $this->observeHostGatewayTrust());
    }

    public function testCoordinatorRevocationGatesGatewayProofOnConfirmedAbsentHostGateway(): void
    {
        $source = $this->readSource('app/code/Weline/Server/Service/Edge/CertificateMaterialUpdateCoordinator.php');
        self::assertStringContainsString('$hostGatewayRevocationAbsent', $source);
        self::assertStringContainsString('&& !$hostGatewayRevocationAbsent;', $source);
        self::assertStringContainsString('&& !$hostGatewayRevocationAbsent', $source);
        self::assertStringContainsString(
            "} elseif (\\hash_equals('absent', \$finalHostTrust)) {",
            $source,
        );
        self::assertStringContainsString('$finalGatewayRetirementRequired = false;', $source);
        // 空目录不判足迹，但非空与特定工件仍 fail-closed。
        self::assertStringContainsString('$entryCount !== 0', $source);
        self::assertStringNotContainsString("foreach ([\n            \$paths->home(),", $source);
    }

    public function testRuntimeNotifyCooldownSidecarIsolatesDomainsAndPersistsAtomically(): void
    {
        $store = new ProjectCertificateGenerationStore($this->projectRoot);

        self::assertFalse($store->runtimeRetirementNotifyCoolingDown('Example.COM.', 60));
        $store->noteRuntimeRetirementNotifyAt('Example.COM.');

        self::assertTrue($store->runtimeRetirementNotifyCoolingDown('example.com', 60));
        self::assertFalse($store->runtimeRetirementNotifyCoolingDown('other.example.test', 60), '不同域名冷却必须互相隔离');
        self::assertFalse($store->runtimeRetirementNotifyCoolingDown('example.com', 0), '冷却秒数为 0 时不拦截');

        $sidecar = $this->projectRoot . '/app/etc/ssl/.wls-generations/retirement-runtime-notify-at.json';
        self::assertFileExists($sidecar);
        $decoded = \json_decode((string)\file_get_contents($sidecar), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('example.com', $decoded);

        // 异常/非标准历史域名键不得抛 InvalidArgumentException 中断回放。
        $store->noteRuntimeRetirementNotifyAt('weird_host_with_underscore.test');
        self::assertTrue($store->runtimeRetirementNotifyCoolingDown('weird_host_with_underscore.test', 60));
        $store->noteRuntimeRetirementNotifyAt('');
        self::assertFalse($store->runtimeRetirementNotifyCoolingDown('', 60));
    }

    public function testRuntimePendingReplayPerformsSingleNotifyAndDefersWithoutTwelveStepLoop(): void
    {
        $source = $this->readSource('app/code/Weline/Server/Service/SslCertificateService.php');
        self::assertStringContainsString('RETIREMENT_RUNTIME_NOTIFY_COOLDOWN_SECONDS', $source);
        self::assertStringContainsString('deferred_runtime_notify_cooldown', $source);
        self::assertStringContainsString('deferred_runtime_proof_incomplete', $source);
        self::assertStringContainsString('$store->noteRuntimeRetirementNotifyAt($domain, $deadlineMonotonic);', $source);
        self::assertStringContainsString('$deferredItems', $source);
        self::assertStringContainsString('$runtimePendingNotified', $source);
        self::assertStringContainsString('if ($isRuntimePending && $runtimePendingNotified >= 1) {', $source);

        // RUNTIME_PENDING 分支内必须恰好只有 1 次 notify() 调用，且未推进阶段先 deferred 返回。
        $anchor = \strpos($source, "'deferred_runtime_notify_cooldown'");
        self::assertIsInt($anchor);
        $block = \substr($source, $anchor - 200, 2600);
        self::assertSame(1, \substr_count($block, '->notify('), '单次回放每个卡死域名最多广播一次 notify，严禁循环连发');
        $notifyPos = \strpos($block, '->notify(');
        self::assertIsInt($notifyPos);
        $afterNotify = \substr($block, $notifyPos);
        $deferredPos = \strpos($afterNotify, "'deferred' => true");
        $continuePos = \strpos($afterNotify, 'continue;');
        self::assertIsInt($deferredPos);
        self::assertIsInt($continuePos);
        self::assertLessThan($continuePos, $deferredPos, '必须先处理证明未推进 deferred 返回，再允许阶段已推进时 continue');
    }

    public function testManifestStoreSupportsSymlinkedVarOutsideProjectRootButRejectsSymlinkedLeaf(): void
    {
        $base = \PHP_OS_FAMILY === 'Darwin' ? '/tmp' : \sys_get_temp_dir();
        $proj = $this->makeTempDir($base, 'wls-psm-proj-');
        $extVar = $this->makeTempDir($base, 'wls-psm-extvar-');
        $projReal = (string)\realpath($proj);
        $extVarReal = (string)\realpath($extVar);
        try {
            $this->makeDir($extVarReal . '/server');
            self::assertTrue(\symlink($extVarReal, $projReal . '/var'), 'var 软链到外部数据目录必须成功');

            $store = new \Weline\Server\Service\Edge\Gateway\ProjectServingManifestStore($projReal);
            $logicalStoreRoot = $projReal . '/var/server/serving-manifest';
            $expectedStoreRoot = $extVarReal . '/server/serving-manifest';
            $prop = new \ReflectionProperty($store, 'storeRoot');
            self::assertSame($logicalStoreRoot, $prop->getValue($store), 'storeRoot 字符串保持项目内逻辑路径以兼容存量指针');
            self::assertSame($projReal, (new \ReflectionProperty($store, 'projectRoot'))->getValue($store));

            $ensure = new \ReflectionMethod($store, 'ensureStoreDirectories');
            $ensure->invoke($store);
            self::assertDirectoryExists($expectedStoreRoot . '/manifests');
            self::assertFalse(\is_link($expectedStoreRoot));
            self::assertStringStartsWith(
                $logicalStoreRoot . '/current-',
                $store->currentPointerPath('default'),
            );

            // 引用读取与加锁路径（含 publish.lock）也必须在该目录下正常工作。
            $count = $store->withCertificateSnapshotReferences(static fn(array $refs): int => \count($refs));
            self::assertIsInt($count);
            self::assertFileExists($expectedStoreRoot . '/publish.lock');

            // canonicalManifestPathMatches 对同一物理文件，无论传软链前缀字符串还是 realpath 前缀都判真。
            $manifestRel = '/manifests/9-' . \str_repeat('a', 64) . '.json';
            $realFile = $expectedStoreRoot . $manifestRel;
            \file_put_contents($realFile, '{}');
            $cm = new \ReflectionMethod($store, 'canonicalManifestPathMatches');
            self::assertTrue($cm->invoke($store, $logicalStoreRoot . $manifestRel, 9, \str_repeat('a', 64)));
            self::assertTrue($cm->invoke($store, $realFile, 9, \str_repeat('a', 64)));
            self::assertFalse($cm->invoke($store, $logicalStoreRoot . '/manifests/9-' . \str_repeat('b', 64) . '.json', 9, \str_repeat('a', 64)));

            // 安全反向用例：若 serving-manifest 叶子本身被替换为软链，仍然必须拒绝。
            @\unlink($realFile);
            $this->removeTree($expectedStoreRoot);
            self::assertTrue(\symlink($extVarReal, $logicalStoreRoot), '叶子路径建软链');
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('WLS serving manifest 目录不安全。');
            $ensure->invoke($store);
        } finally {
            if (\is_link($projReal . '/var')) {
                @\unlink($projReal . '/var');
            }
            $this->removeTree($proj);
            $this->removeTree($extVar);
        }
    }

    public function testSslReloadReadTimeoutCoversMasterFailStopWindow(): void
    {
        $source = $this->readSource('app/code/Weline/Server/Service/Control/IpcControlGateway.php');
        self::assertStringContainsString('$readTimeout = \\min(45.0, $ackTimeout + 22.0);', $source);
        self::assertStringNotContainsString('$readTimeout = \\min(32.0, $ackTimeout + 6.0);', $source);
    }

    public function testWlsRuntimeAccountsPostPreTelemetryExitStages(): void
    {
        $source = $this->readSource('app/code/Weline/Server/Runtime/WlsRuntime.php');
        self::assertStringContainsString("\$timing['post_headers_ms']", $source);
        self::assertStringContainsString("\$timing['title_probe_ms']", $source);
        self::assertStringContainsString("\$timing['global_regions_ms']", $source);
    }

    public function testUnreadableActiveSnapshotCannotCrashPendingScanOrBlockSupersede(): void
    {
        $domain = 'legacy-active.example.test';
        [$certPath, $keyPath] = $this->createSelfSignedCertFiles($domain);
        $store = new ProjectCertificateGenerationStore($this->projectRoot);
        $active = $store->activate(
            $domain,
            $certPath,
            $keyPath,
            '',
            [],
            null,
            ProjectCertificateGenerationStore::TRUST_PROFILE_TEST,
            ProjectCertificateGenerationStore::PROVIDER_EXTERNAL,
        );
        self::assertIsArray($active);

        // 保存一份 Store 自己产出的合法 active 信封模板，随后停用生成 pending 退役 intent。
        $activeFile = $this->projectRoot . '/app/etc/ssl/.wls-generations/active/'
            . \substr(\hash('sha256', $domain), 0, 32) . '.json';
        $envelope = \json_decode((string)\file_get_contents($activeFile), true, 512, JSON_THROW_ON_ERROR);
        $store->deactivate($domain);
        self::assertCount(1, $store->pendingRetirementIntents());

        // 生产同款病灶：active manifest 还在（generation 不高于 disabled），但它指向的
        // 快照目录 / PEM 文件不存在（旧 readActiveUnlocked 会重读 PEM 并重验摘要而抛异常）。
        $envelope['payload']['generation'] = 1;
        $envelope['payload']['source_digest'] = \str_repeat('b', 64);
        $envelope['sha256'] = \hash('sha256', GatewayClient::canonicalJson($envelope['payload']));
        GatewayProjectStateFilesystem::atomicWrite(
            $activeFile,
            \json_encode($envelope, JSON_UNESCAPED_SLASHES),
            0600,
        );
        self::assertDirectoryDoesNotExist(
            $this->projectRoot . '/app/etc/ssl/.wls-generations/snapshots/' . \str_repeat('b', 64),
        );

        $intent = $store->retirementIntent($domain);
        self::assertIsArray($intent, 'active 快照不可读时不得让 retirementIntent 抛异常崩溃');
        self::assertSame('pending', $intent['state']);
        $pending = $store->pendingRetirementIntents();
        self::assertCount(1, $pending);
        self::assertArrayHasKey($domain, $pending);

        // 更高代 active 指针（即便快照 PEM 缺失）仍能通过轻量指针判定 supersede 并清出 pending 队列。
        $envelope['payload']['generation'] = 5;
        $envelope['payload']['source_digest'] = \str_repeat('c', 64);
        $envelope['sha256'] = \hash('sha256', GatewayClient::canonicalJson($envelope['payload']));
        GatewayProjectStateFilesystem::atomicWrite(
            $activeFile,
            \json_encode($envelope, JSON_UNESCAPED_SLASHES),
            0600,
        );

        $superseded = $store->retirementIntent($domain);
        self::assertIsArray($superseded);
        self::assertSame('superseded', $superseded['state']);
        self::assertSame(5, $superseded['superseded_by_generation']);
        self::assertSame([], $store->pendingRetirementIntents(), '已 supersede 的墓碑必须立即退出回放队列');
    }

    /** @return array{0:string,1:string} */
    private function createSelfSignedCertFiles(string $domain): array
    {
        $dir = $this->projectRoot . '/app/etc/ssl/' . $domain;
        $this->makeDir($dir);
        $configPath = $dir . '/openssl.cnf';
        \file_put_contents($configPath, "[req]\ndistinguished_name = dn\nprompt = no\nreq_extensions = server_ext\nx509_extensions = server_ext\n[dn]\nCN = {$domain}\n[server_ext]\nbasicConstraints = CA:FALSE\nkeyUsage = digitalSignature, keyEncipherment\nextendedKeyUsage = serverAuth\nsubjectAltName = @alt_names\n[alt_names]\nDNS.1 = {$domain}\n");
        $opts = [
            'config' => $configPath,
            'digest_alg' => 'sha256',
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
            'req_extensions' => 'server_ext',
            'x509_extensions' => 'server_ext',
        ];
        $key = \openssl_pkey_new($opts);
        self::assertNotFalse($key);
        $csr = \openssl_csr_new(['commonName' => $domain], $key, $opts);
        self::assertNotFalse($csr);
        $x509 = \openssl_csr_sign($csr, null, $key, 30, $opts);
        self::assertNotFalse($x509);
        self::assertTrue(\openssl_x509_export($x509, $certPem));
        self::assertTrue(\openssl_pkey_export($key, $keyPem, null, $opts));
        $certFile = $dir . '/fullchain.pem';
        $keyFile = $dir . '/privkey.pem';
        \file_put_contents($certFile, $certPem);
        \file_put_contents($keyFile, $keyPem);
        \chmod($certFile, 0600);
        \chmod($keyFile, 0600);
        return [$certFile, $keyFile];
    }

    private function observeHostGatewayTrust(): string
    {
        $coord = new CertificateMaterialUpdateCoordinator();
        $method = new \ReflectionMethod($coord, 'hostGatewayTrustObservation');
        return (string)$method->invoke($coord, null);
    }

    private function expectRuntimeMessage(string $expected): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($expected);
    }

    private function readSource(string $relative): string
    {
        $raw = \file_get_contents((string)\constant('BP') . $relative);
        self::assertIsString($raw);
        return $raw;
    }

    private function makeTempDir(string $base, string $prefix): string
    {
        $dir = \rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $prefix . \bin2hex(\random_bytes(8));
        $this->makeDir($dir);
        return $dir;
    }

    private function makeDir(string $dir): void
    {
        if (!\is_dir($dir)) {
            self::assertTrue(\mkdir($dir, 0700, true), 'Failed to create directory: ' . $dir);
        }
    }

    private function removeTree(string $path): void
    {
        if ($path === '' || !\file_exists($path) || \is_link($path)) {
            if (\is_link($path)) {
                @\unlink($path);
            }
            return;
        }
        $items = \scandir($path, SCANDIR_SORT_NONE);
        if (\is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $child = $path . DIRECTORY_SEPARATOR . $item;
                if (\is_dir($child) && !\is_link($child)) {
                    $this->removeTree($child);
                } else {
                    @\unlink($child);
                }
            }
        }
        @\rmdir($path);
    }
}
