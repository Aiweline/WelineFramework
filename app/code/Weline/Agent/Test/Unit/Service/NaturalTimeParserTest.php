<?php
declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\NaturalTimeParser;

/**
 * NaturalTimeParser 多字节正则/切片缺陷回归：
 * - 「每30分钟」「每2小时」间隔表达曾返回 null（? 量词作用于多字节字符尾字节）
 * - 「十一」「二十」中文数字 substr 按字节切片结果错误
 */
class NaturalTimeParserTest extends TestCase
{
    private NaturalTimeParser $parser;

    protected function setUp(): void
    {
        $this->parser = new NaturalTimeParser();
    }

    public function testEveryNMinutesWithoutGe(): void
    {
        $this->assertSame('*/30 * * * *', $this->parser->parse('每30分钟'));
        $this->assertSame('*/5 * * * *', $this->parser->parse('每5分钟'));
    }

    public function testEveryNMinutesWithGe(): void
    {
        $this->assertSame('*/30 * * * *', $this->parser->parse('每隔30分钟'));
    }

    public function testEveryNHoursWithoutGe(): void
    {
        $this->assertSame('0 */2 * * *', $this->parser->parse('每2小时'));
    }

    public function testEveryNHoursWithGe(): void
    {
        $this->assertSame('0 */2 * * *', $this->parser->parse('每隔2小时'));
    }

    public function testBaseFrequenciesUnaffected(): void
    {
        $this->assertSame('* * * * *', $this->parser->parse('每分钟'));
        $this->assertSame('0 * * * *', $this->parser->parse('每小时'));
    }

    public function testDailyClockTime(): void
    {
        $this->assertSame('0 9 * * *', $this->parser->parse('每天早上9点'));
        $this->assertSame('30 14 * * *', $this->parser->parse('每天下午2点30分'));
    }

    public function testChineseNumberTeens(): void
    {
        // 「每天十一点」→ hour 11；原 substr 字节切片会得到 10
        $this->assertSame('0 11 * * *', $this->parser->parse('每天11点'));
        $cn = new \ReflectionMethod(NaturalTimeParser::class, 'parseChineseNumber');
        $cn->setAccessible(true);
        $this->assertSame(11, $cn->invoke($this->parser, '十一'));
        $this->assertSame(15, $cn->invoke($this->parser, '十五'));
    }

    public function testChineseNumberTens(): void
    {
        $cn = new \ReflectionMethod(NaturalTimeParser::class, 'parseChineseNumber');
        $cn->setAccessible(true);
        $this->assertSame(20, $cn->invoke($this->parser, '二十'));
        $this->assertSame(30, $cn->invoke($this->parser, '三十'));
    }
}
