<?php
declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Skill;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Skill\FilesystemSkill;

/**
 * filesystem.list 载荷经济性回归用例（flow49 run138 n3 实测立法）：
 *
 * 生产实证：工作区根 30 条目录项，旧实现每条带 name+path+type+size —— path
 * 是「目录根 + name」的纯冗余拼接，30 条把整体撑到 4266 字节，越过引擎
 * spill 阈值 4096 → 会话消息只剩 2400 字节预览 → videos/scripts 等条目
 * 落在截断后段，模型永远看不到，误判「列不出来」→ 同参数反复 filesystem.list
 * 6 连 → 烧穿 30 迭代预算判 iteration_cap 死。
 *
 * 契约：
 * 1) 每项只含 name/type/size 三键（path 冗余剔除）；
 * 2) 30 条典型目录整体序列化 < 引擎 spill 阈值 4096，完整清单必然整包送达模型；
 * 3) 目标条目（videos / scripts）在序列化结果里真实可见。
 */
class FilesystemListCompactnessTest extends TestCase
{
    private const SPILL_THRESHOLD_BYTES = 4096;

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/fs-list-compact-' . getmypid() . '-' . uniqid();
        mkdir($this->tmpDir, 0775, true);
        // 30 条典型工作区目录名（含视频线关键目录），复刻 flow49 现场
        $names = [
            '.venv', 'articles', 'artifacts', 'assets', 'changanhanfu', 'changanhanfu-ops',
            'content', 'opc', 'opc-skill', 'output', 'reports', 'scripts', 'tmp', 'videos',
            'work', 'changanhanfu-ops-20261124-n1.md', 'content-inventory.json',
            'content-plan-20261126.md', 'exchange_background.json',
            'node1-dispatch-plan-20261126.md', 'node2-gap-analysis-20261126.md',
            'node3-content-plan-20261126.md', 'node4-seo-plan-20261126.md',
            'node4-seo-plan-20261127.md', 'node6-accept-report-20261126.md',
            'offsite_signals.json', 'ops-decision-flow69-gate-20261126.md',
            'pain-points.json', 'report_n3_final.md', 'status.json',
        ];
        foreach ($names as $i => $name) {
            $p = $this->tmpDir . '/' . $name;
            if ($i < 15) {
                mkdir($p, 0775, true);
            } else {
                file_put_contents($p, str_repeat('x', 4000));
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ((array)glob($this->tmpDir . '/*') as $f) {
            is_dir($f) ? @rmdir($f) : @unlink($f);
        }
        @rmdir($this->tmpDir);
    }

    /** @return array<string,mixed> */
    private function listRoot(): array
    {
        $skill = (new \ReflectionClass(FilesystemSkill::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod(FilesystemSkill::class, 'listFiles');
        $m->setAccessible(true);
        $result = $m->invoke($skill, $this->tmpDir);
        self::assertTrue($result->isSuccess(), (string)$result->error);
        return (array)$result->getData();
    }

    public function testEachItemOmitsRedundantPath(): void
    {
        $data = $this->listRoot();
        self::assertSame(30, $data['count']);
        foreach ($data['items'] as $item) {
            self::assertArrayNotHasKey('path', $item, '每项目录项不得携带冗余 path（目录根+name 重复拼接）');
            self::assertSame(['name', 'type', 'size'], array_keys($item));
        }
    }

    public function testFullListingFitsBelowSpillThreshold(): void
    {
        $data = $this->listRoot();
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertIsString($encoded);
        // 整包必须低于引擎 spill 阈值——否则预览截断后段，模型看不到 videos/scripts
        self::assertLessThan(
            self::SPILL_THRESHOLD_BYTES,
            strlen($encoded),
            '30 条目录整体序列化必须 < spill 阈值 4096，保证完整清单整包送达模型'
        );
    }

    public function testKeyEntriesVisibleInSerializedPayload(): void
    {
        $data = $this->listRoot();
        $encoded = (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('"videos"', $encoded);
        self::assertStringContainsString('"scripts"', $encoded);
    }
}
