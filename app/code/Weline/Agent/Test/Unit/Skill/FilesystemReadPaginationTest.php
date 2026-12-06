<?php
declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Skill;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Skill\FilesystemSkill;

/**
 * BUG-248：filesystem.read offset/limit 分段读取能力的回归用例。
 * spill 信封引导模型「分段读取」——承诺必须有真实能力承接。
 * readFile 是私有方法——反射直测分段语义。
 */
class FilesystemReadPaginationTest extends TestCase
{
    private string $tmpFile;

    protected function setUp(): void
    {
        $this->tmpFile = sys_get_temp_dir() . '/fs-read-pagination-' . getmypid() . '.txt';
        // 200 字节标本：A×100 + B×100
        file_put_contents($this->tmpFile, str_repeat('A', 100) . str_repeat('B', 100));
    }

    protected function tearDown(): void
    {
        if (file_exists($this->tmpFile)) {
            unlink($this->tmpFile);
        }
    }

    private function invokeRead(array $params = []): array
    {
        $skill = (new \ReflectionClass(FilesystemSkill::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(FilesystemSkill::class, 'readFile');
        $result = $method->invoke($skill, $this->tmpFile, 'utf-8', $params);
        return $result->getData();
    }

    public function testDefaultReadFullFileWithTruncatedFlag(): void
    {
        $data = $this->invokeRead();
        self::assertSame(200, $data['size']);
        // 200 字节文件一次读完——无截断标记
        self::assertArrayNotHasKey('truncated', $data);
        self::assertSame(str_repeat('A', 100) . str_repeat('B', 100), $data['content']);
    }

    public function testOffsetReadsTailHalf(): void
    {
        $data = $this->invokeRead(['offset' => 100]);
        self::assertSame(100, $data['size']);
        self::assertSame(str_repeat('B', 100), $data['content']);
        self::assertSame(100, $data['offset']);
        self::assertSame(200, $data['original_size']);
    }

    public function testLimitSegmentsAndNextOffsetChain(): void
    {
        // 首段 80 字节
        $first = $this->invokeRead(['limit' => 80]);
        self::assertSame(80, $first['size']);
        self::assertTrue($first['truncated']);
        self::assertSame(80, $first['next_offset']);
        // 用 next_offset 接力第二段——闭环链式协议实证
        $second = $this->invokeRead(['offset' => $first['next_offset'], 'limit' => 80]);
        self::assertSame(80, $second['size']);
        self::assertSame(160, $second['next_offset']);
        // 尾段 40 字节不再 truncated
        $third = $this->invokeRead(['offset' => $second['next_offset'], 'limit' => 80]);
        self::assertSame(40, $third['size']);
        self::assertArrayNotHasKey('truncated', $third);
        // 三段拼接=全文
        self::assertSame(
            str_repeat('A', 100) . str_repeat('B', 100),
            $first['content'] . $second['content'] . $third['content']
        );
    }

    public function testLimitHardCapAt256K(): void
    {
        // limit=999999999 绕闸尝试——钳制到 256KB 上限内（200 字节文件全读）
        $data = $this->invokeRead(['limit' => 999999999]);
        self::assertSame(200, $data['size']);
    }

    public function testOffsetBeyondEofReturnsEmpty(): void
    {
        $data = $this->invokeRead(['offset' => 500]);
        self::assertSame(0, $data['size']);
        self::assertSame('', $data['content']);
    }

    /**
     * 多字节边界实证：中文标本跨段切割——段边界落在汉字中段时，
     * mb_strcut 修剪尾部不完整序列（防乱码），被修剪的字节必须在
     * 下一段重新读到（因为 next_offset 按修剪后的实际长度计算），
     * 拼接后必须与原文逐字节相等——不丢字、不重复。
     */
    public function testMultibyteBoundaryConcatLossless(): void
    {
        // 中文标本：每个汉字 3 字节，构造 300 汉字（900 字节）确保切割必中多字节边界
        $hanzi = str_repeat('汉', 300);
        file_put_contents($this->tmpFile, $hanzi);

        // limit=100 必然在汉字中段下刀（100 非 3 的倍数）
        $segments = [];
        $offset = 0;
        $guard = 0;
        while ($guard++ < 20) {
            $seg = $this->invokeRead(['offset' => $offset, 'limit' => 100]);
            $segments[] = $seg['content'];
            if (!isset($seg['truncated'])) {
                break;
            }
            $offset = $seg['next_offset'];
        }

        $concat = implode('', $segments);
        // 严格字节比较：拼接=原文（trim 修剪掉的尾部字节由下一段接力补回，零丢失）
        self::assertSame($hanzi, $concat);
        // 断言确实发生过跨段（否则用例虚设）
        self::assertGreaterThan(1, count($segments));
    }

    /**
     * BUG-261：read 命中目录必须是矫正性错误而非裸故障——
     * 生产实证（2026-12-01 02:55/10:52/10:57）模型对目录用 read 撞 errno=21，
     * 裸「Failed to read file」零出路换拼法重试空转。契约：
     * ①错误而非吞没成功；②文案指明 filesystem.list 是正确动作；
     * ③目录真实清单入文案（断言失败现场教学）；④不得再触发 PHP 底层 notice。
     */
    public function testReadOnDirectoryReturnsCorrectiveError(): void
    {
        $dir = sys_get_temp_dir() . '/fs-read-dir-' . getmypid();
        @mkdir($dir);
        file_put_contents($dir . '/alpha.txt', 'a');
        file_put_contents($dir . '/beta.txt', 'b');
        try {
            $skill = (new \ReflectionClass(FilesystemSkill::class))->newInstanceWithoutConstructor();
            $method = new \ReflectionMethod(FilesystemSkill::class, 'readFile');
            $result = $method->invoke($skill, $dir, 'utf-8', []);
            self::assertFalse($result->isSuccess(), '目录 read 必须失败而非吞没');
            $message = (string)$result->error;
            self::assertStringContainsString('filesystem.list', $message, '文案必须指明正确动作');
            self::assertStringContainsString('alpha.txt', $message, '文案必须列真实目录内容');
            self::assertStringNotContainsString('Failed to read file', $message, '不得退化回裸故障文案');
        } finally {
            @unlink($dir . '/alpha.txt');
            @unlink($dir . '/beta.txt');
            @rmdir($dir);
        }
    }

    /**
     * 退化防护实证：limit=1 对汉字文件——修剪会掏空整段，
     * 若无防护 next_offset 不再前进=死循环；防护生效后按原长前进，
     * 步进单调递增、有限步内读完全文。
     */
    public function testTinyLimitNeverDeadlocks(): void
    {
        file_put_contents($this->tmpFile, str_repeat('汉', 10)); // 30 字节

        $offset = 0;
        $steps = 0;
        $covered = 0;
        while ($steps++ < 100) {
            $seg = $this->invokeRead(['offset' => $offset, 'limit' => 1]);
            $covered += $seg['size'];
            if (!isset($seg['truncated'])) {
                break;
            }
            // 步进单调前进——死锁即断言失败
            self::assertGreaterThan($offset, $seg['next_offset'], 'next_offset 必须严格前进（死锁防护）');
            $offset = $seg['next_offset'];
        }
        self::assertLessThan(100, $steps, '有限步内必须读完（死锁=100 步打满）');
        // limit=1 每步恰进 1 字节无重叠——字节覆盖总量=全文 30 字节
        self::assertSame(30, $covered);
    }
}
