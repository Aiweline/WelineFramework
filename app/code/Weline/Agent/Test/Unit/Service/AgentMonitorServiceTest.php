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

    /* ============ BUG-336：失败率告警迟滞门 + 主犯归因 ============ */

    /** 构造迟滞文件替身服务（私有方法经反射调用） */
    private function makeGateService(string $tmpFile): object
    {
        return new class($tmpFile) extends \Weline\Agent\Service\AgentMonitorService {
            public function __construct(private readonly string $tmpFile)
            {
            }

            protected function alertHysteresisFile(): string
            {
                return $this->tmpFile;
            }
        };
    }

    /** @return array{fire:bool,reason:string,note:string} */
    private function invokeGate(object $svc, float $rate, array $models): array
    {
        $m = new \ReflectionMethod(\Weline\Agent\Service\AgentMonitorService::class, 'failureRateAlertGate');
        $m->setAccessible(true);
        return $m->invoke($svc, $rate, $models);
    }

    public function testFailureRateGateFirstActivationFires(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'hyst_');
        $svc = $this->makeGateService($tmp);
        $r = $this->invokeGate($svc, 31.4, ['grok/grok-4.7']);
        $this->assertTrue($r['fire']);
        $this->assertSame('activation', $r['reason']);
        unlink($tmp);
    }

    public function testFailureRateGateStaticDuplicateSuppressed(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'hyst_');
        $svc = $this->makeGateService($tmp);
        $this->invokeGate($svc, 31.4, ['grok/grok-4.7']);
        // 同比率同主犯：静态重复压制（实证原型 12-01~12-03 三连噪音）
        $r2 = $this->invokeGate($svc, 31.4, ['grok/grok-4.7']);
        $this->assertFalse($r2['fire']);
        $this->assertSame('static_duplicate', $r2['reason']);
        // 轻微波动（<3 点）同样压制
        $r3 = $this->invokeGate($svc, 32.9, ['grok/grok-4.7']);
        $this->assertFalse($r3['fire']);
        unlink($tmp);
    }

    public function testFailureRateGateWorsenedEscalationFires(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'hyst_');
        $svc = $this->makeGateService($tmp);
        $this->invokeGate($svc, 25.0, ['grok/grok-4.7']);
        $r = $this->invokeGate($svc, 28.5, ['grok/grok-4.7']);
        $this->assertTrue($r['fire']);
        $this->assertSame('worsened', $r['reason']);
        $this->assertStringContainsString('恶化', $r['note']);
        unlink($tmp);
    }

    public function testFailureRateGateDominantShiftFires(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'hyst_');
        $svc = $this->makeGateService($tmp);
        $this->invokeGate($svc, 25.0, ['grok/grok-4.7']);
        // 比率未恶化但主犯换血——新失败源必须可见
        $r = $this->invokeGate($svc, 25.5, ['auto/glm-5.3-flash', 'grok/grok-4.7']);
        $this->assertTrue($r['fire']);
        $this->assertSame('dominant_shift', $r['reason']);
        unlink($tmp);
    }

    public function testDominantFailingModelsAttribution(): void
    {
        $svc = (new \ReflectionClass(\Weline\Agent\Service\AgentMonitorService::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod(\Weline\Agent\Service\AgentMonitorService::class, 'dominantFailingModels');
        $m->setAccessible(true);

        $failed = \Weline\Agent\Model\AgentUsageRecord::STATUS_FAILED;
        $rows = [];
        // grok：66 败/66 调（connect 类）
        for ($i = 0; $i < 66; $i++) {
            $rows[] = ['model_code' => 'grok/grok-4.7', 'supplier' => 'grok', 'status' => $failed, 'error' => 'Failed to connect to api.x.ai'];
        }
        // glm：10 败/20 调=50%（边界入选，timeout 类）
        for ($i = 0; $i < 10; $i++) {
            $rows[] = ['model_code' => 'auto/glm-5.3-flash', 'supplier' => 'magpie', 'status' => $failed, 'error' => 'AI请求超时（timeout）'];
            $rows[] = ['model_code' => 'auto/glm-5.3-flash', 'supplier' => 'magpie', 'status' => 'success', 'error' => ''];
        }
        // 低失败率模型不应入选（2 败/20 调=10%）
        for ($i = 0; $i < 2; $i++) {
            $rows[] = ['model_code' => 'cline/x', 'supplier' => 'cline', 'status' => $failed, 'error' => 'whatever'];
        }
        for ($i = 0; $i < 18; $i++) {
            $rows[] = ['model_code' => 'cline/x', 'supplier' => 'cline', 'status' => 'success', 'error' => ''];
        }
        // circuit_open 行必须被排除（BUG-314 口径）
        for ($i = 0; $i < 50; $i++) {
            $rows[] = ['model_code' => 'grok/grok-4.7', 'supplier' => 'grok', 'status' => $failed, 'error' => 'circuit_open quota: skip'];
        }
        // 样本量不足（<5 real_calls）不入选
        for ($i = 0; $i < 3; $i++) {
            $rows[] = ['model_code' => 'rare/model', 'supplier' => 'x', 'status' => $failed, 'error' => 'boom'];
        }

        $out = $m->invoke($svc, $rows);
        $this->assertNotEmpty($out);
        $this->assertSame('grok/grok-4.7', $out[0]['model']);
        $this->assertSame(100.0, $out[0]['rate']);
        $this->assertSame('connect', $out[0]['error_class']);
        $codes = array_column($out, 'model');
        $this->assertContains('auto/glm-5.3-flash', $codes);
        $this->assertNotContains('cline/x', $codes);
        $this->assertNotContains('rare/model', $codes);
        // circuit skips 不计入 real_calls：grok real_calls 必须是 66 不是 116
        $this->assertSame(66, $out[0]['real_calls']);
    }
}
