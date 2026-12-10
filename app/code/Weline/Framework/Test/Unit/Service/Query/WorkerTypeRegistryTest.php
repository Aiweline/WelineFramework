<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Service\Query;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Service\Query\WorkerTypeRegistry;

/**
 * Worker 类型注册表：基座默认类型不变 + 模块声明可发现 + 未知类型拒绝 + TTL 钳制
 */
final class WorkerTypeRegistryTest extends TestCase
{
    public function testDefaultTypeKeepsLegacyBehavior(): void
    {
        $reg = new WorkerTypeRegistry([]);
        $default = $reg->get(WorkerTypeRegistry::DEFAULT_TYPE);
        self::assertNotNull($default);
        self::assertSame(0, $default['ttl'], '默认类型 ttl=0 必须沿用既有会话 TTL');
        self::assertSame('frontend', $default['area']);
    }

    public function testDiscoversAgentDetachedType(): void
    {
        $file = BP . '/app/code/Weline/Agent/etc/worker_types.php';
        self::assertFileExists($file);
        $reg = new WorkerTypeRegistry([$file]);
        $type = $reg->get('agent.detached');
        self::assertNotNull($type);
        self::assertSame(300, $type['ttl']);
        self::assertContains('model_lease', $type['capabilities']);
        self::assertContains('org.route', $type['tool_scopes']);
        self::assertSame(120, $type['lease']['model_ttl']);
        self::assertSame('Weline_Agent', $type['module']);
    }

    public function testUnknownTypeRejected(): void
    {
        $reg = new WorkerTypeRegistry([]);
        $this->expectException(\InvalidArgumentException::class);
        $reg->assertKnown('no.such.type');
    }

    public function testNormalizeCode(): void
    {
        self::assertSame('agent.detached', WorkerTypeRegistry::normalizeCode(' Agent.Detached '));
        self::assertSame('a-b_c.d', WorkerTypeRegistry::normalizeCode('A B_c.d!'));
    }

    public function testTtlIsClampedToMax(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'wtype');
        file_put_contents($tmp, "<?php return ['huge' => ['ttl' => 999999, 'area' => 'weird']];");
        try {
            $reg = new WorkerTypeRegistry([$tmp]);
            $type = $reg->get('huge');
            self::assertNotNull($type);
            self::assertSame(WorkerTypeRegistry::MAX_TTL, $type['ttl']);
            self::assertSame('frontend', $type['area'], '非法 area 回退 frontend');
        } finally {
            @unlink($tmp);
        }
    }

    public function testFirstDeclarationWins(): void
    {
        $a = tempnam(sys_get_temp_dir(), 'wtypea');
        $b = tempnam(sys_get_temp_dir(), 'wtypeb');
        file_put_contents($a, "<?php return ['dup' => ['ttl' => 100]];");
        file_put_contents($b, "<?php return ['dup' => ['ttl' => 200]];");
        try {
            $reg = new WorkerTypeRegistry([$a, $b]);
            self::assertSame(100, $reg->get('dup')['ttl']);
        } finally {
            @unlink($a);
            @unlink($b);
        }
    }
}
