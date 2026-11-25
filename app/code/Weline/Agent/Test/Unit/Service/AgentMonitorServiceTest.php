<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Model\AgentSchedule;
use Weline\Agent\Service\AgentUsageService;

final class AgentMonitorServiceTest extends TestCase
{
    public function testEstimateTokensCountsChineseDoubleAndAsciiSingle(): void
    {
        $service = (new \ReflectionClass(AgentUsageService::class))->newInstanceWithoutConstructor();

        $this->assertSame(0, $service->estimateTokens(''));
        // 4 个汉字 ×2 + 5 个字母 ×1 = 13
        $this->assertSame(13, $service->estimateTokens('汉服运营abcde'));
        // 纯英文按字符数
        $this->assertSame(11, $service->estimateTokens('hello world'));
    }

    public function testEstimateMessagesTokensSumsAllMessageContents(): void
    {
        $service = (new \ReflectionClass(AgentUsageService::class))->newInstanceWithoutConstructor();

        $messages = [
            ['role' => 'system', 'content' => 'abc'],   // 3
            ['role' => 'user', 'content' => '汉字'],     // 4
            ['role' => 'assistant', 'content' => ['type' => 'text', 'text' => 'ok']], // json 估算 >0
        ];
        $total = $service->estimateMessagesTokens($messages);
        $this->assertGreaterThanOrEqual(7, $total);
    }

    public function testParseCronDailyNineAm(): void
    {
        $schedule = (new \ReflectionClass(AgentSchedule::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(AgentSchedule::class, 'parseCronToTimestamp');
        $method->setAccessible(true);

        $before = time();
        $ts = $method->invoke($schedule, '0 9 * * *');

        $this->assertIsInt($ts);
        $this->assertGreaterThan($before, $ts);
        // Asia/Shanghai 时区下必须是 09:00
        $date = new \DateTime('@' . $ts);
        $date->setTimezone(new \DateTimeZone('Asia/Shanghai'));
        $this->assertSame('09:00', $date->format('H:i'));
        // 不超过 24 小时后
        $this->assertLessThanOrEqual($before + 86400, $ts);
    }

    public function testParseCronStepAndWildcard(): void
    {
        $schedule = (new \ReflectionClass(AgentSchedule::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(AgentSchedule::class, 'parseCronToTimestamp');
        $method->setAccessible(true);

        $before = time();
        // 每 5 分钟
        $ts5 = $method->invoke($schedule, '*/5 * * * *');
        $this->assertIsInt($ts5);
        $this->assertGreaterThan($before, $ts5);
        $this->assertLessThanOrEqual($before + 300, $ts5);

        // 每小时第 30 分
        $ts30 = $method->invoke($schedule, '30 * * * *');
        $this->assertIsInt($ts30);
        $this->assertGreaterThan($before, $ts30);
        $this->assertLessThanOrEqual($before + 3600, $ts30);
        $this->assertSame('30', (new \DateTime('@' . $ts30))->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('i'));
    }

    public function testParseCronInvalidFallsBackToFuture(): void
    {
        $schedule = (new \ReflectionClass(AgentSchedule::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(AgentSchedule::class, 'parseCronToTimestamp');
        $method->setAccessible(true);

        $before = time();
        // 非法表达式统一兜底为未来时间戳，不抛异常不返回过去时间
        foreach (['not a cron', '61 * * * *', '0 9 * *', ''] as $bad) {
            $ts = $method->invoke($schedule, $bad);
            $this->assertIsInt($ts, 'cron=' . var_export($bad, true));
            $this->assertGreaterThan($before, $ts, 'cron=' . var_export($bad, true));
        }
    }
}
