<?php
declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service\Detached;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\Detached\DetachedAuthorityService;

/**
 * 脱壳签发权威：租约签名/类型/过期 + 清单签名/有效期（纯逻辑，注入密钥与目录）
 */
final class DetachedAuthorityServiceTest extends TestCase
{
    private string $keyDir;

    protected function setUp(): void
    {
        $this->keyDir = sys_get_temp_dir() . '/weline-detached-test-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->keyDir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->keyDir . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->keyDir);
    }

    private function svc(): DetachedAuthorityService
    {
        return new DetachedAuthorityService('unit-test-secret', $this->keyDir);
    }

    public function testLeaseRoundTrip(): void
    {
        $svc = $this->svc();
        $lease = $svc->issueLease(DetachedAuthorityService::KIND_TOOL, ['pid' => 3], 120);
        $payload = $svc->verifyLease($lease['token'], DetachedAuthorityService::KIND_TOOL);
        self::assertSame(3, $payload['sc']['pid']);
        self::assertGreaterThan(time(), (int)$payload['exp']);
    }

    public function testTamperedLeaseRejected(): void
    {
        $svc = $this->svc();
        $lease = $svc->issueLease(DetachedAuthorityService::KIND_SESSION, ['pid' => 3], 60);
        $this->expectException(\InvalidArgumentException::class);
        $svc->verifyLease($lease['token'] . 'x', DetachedAuthorityService::KIND_SESSION);
    }

    public function testExpiredLeaseRejected(): void
    {
        $svc = $this->svc();
        $lease = $svc->issueLease(DetachedAuthorityService::KIND_MODEL, ['mc' => 'm'], 10, time() - 100);
        $this->expectException(\InvalidArgumentException::class);
        $svc->verifyLease($lease['token'], DetachedAuthorityService::KIND_MODEL);
    }

    public function testWrongKindRejected(): void
    {
        $svc = $this->svc();
        $lease = $svc->issueLease(DetachedAuthorityService::KIND_MODEL, [], 60);
        $this->expectException(\InvalidArgumentException::class);
        $svc->verifyLease($lease['token'], DetachedAuthorityService::KIND_TOOL);
    }

    public function testManifestSignAndVerify(): void
    {
        $svc = $this->svc();
        $signed = $svc->signManifest(['worker_id' => 'agent-detached', 'version' => '1', 'expires_at' => time() + 300]);
        self::assertTrue($svc->verifyManifest($signed['manifest'], $signed['signature'], $signed['public_key']));
        self::assertFalse($svc->verifyManifest($signed['manifest'] . ' ', $signed['signature'], $signed['public_key']), '篡改清单必须验签失败');
        self::assertTrue($svc->verifyManifest($signed['manifest'], $signed['signature'], $svc->manifestPublicKey()), '同一公钥（重新读取）必须验签通过');
    }

    public function testExpiredManifestRejected(): void
    {
        $svc = $this->svc();
        $signed = $svc->signManifest(['worker_id' => 'agent-detached', 'expires_at' => time() - 5]);
        self::assertFalse($svc->verifyManifest($signed['manifest'], $signed['signature'], $signed['public_key']));
    }
}
