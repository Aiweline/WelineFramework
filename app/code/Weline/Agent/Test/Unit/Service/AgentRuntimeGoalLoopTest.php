<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Service\AgentEngine;
use Weline\Agent\Service\AgentRuntimeService;
use Weline\Ai\Agent\AgentResult;

/**
 * BUG-128 goal loop 终止语义契约测试
 *
 * 病灶（2026-11-30 实证）：goal_loop 终止条件只有「目标达成/空回复/轮数上限」，
 * 琐碎任务（一字答案）首轮即完成但不含终止标记 → 模型无活可干幻觉填充轮次
 * （查知识库/列目录/翻组织），单回合烧 240k+ prompt；末轮失败时正确答案被
 * failure 整体吞掉。
 *
 * 修复三层：
 * ① 首轮零工具+短回答（≤400字符）→ trivial_done 一轮即完成短路；
 * ② 不设零工具熔断——长文生成类以纯文本逐轮推进是 goal loop 合法主干
 *    用例，任何按轮数/连续性的硬熔断都会误杀；漫游成本由 max_rounds 封顶；
 * ③ 末轮失败且已有成果 → tail_error 聚合保留已成功轮内容。
 */
final class AgentRuntimeGoalLoopTest extends TestCase
{
    /**
     * 构造一个按脚本逐轮返回 AgentResult 的 mock 引擎。
     *
     * BUG-146 重裁（2026-11-30）契约迁移：真实引擎对 content 无条件净化
     * 「目标达成」独占行信标（机器协议不外露），并在净化前以宽口径检测
     * 置 goalDoneMark 旗标——循环终止检测读旗标而非文本。mock 须仿真
     * 同一行为，脚本里写含信标的原文即视为「模型原始输出」。
     *
     * @param list<AgentResult> $scriptedResults 每轮 execute 依次返回
     * @param-out list<string> $prompts 记录每轮收到的 prompt（验证轮次推进）
     */
    private function engineReturning(array $scriptedResults, ?array &$prompts = null): AgentEngine
    {
        $engine = $this->getMockBuilder(AgentEngine::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['execute'])
            ->getMock();

        $queue = $scriptedResults;
        $engine->method('execute')
            ->willReturnCallback(function (string $prompt, $role, $session, $cb, $turnOpts) use (&$queue, &$prompts) {
                $prompts[] = $prompt;
                if ($queue === []) {
                    $this->fail('engine->execute called more times than scripted rounds');
                }
                $r = array_shift($queue);
                if ($r->success && !$r->goalDoneMark && str_contains((string)$r->content, AgentRuntimeService::GOAL_DONE_MARK)) {
                    // 仿真引擎：宽口径检测置旗 + 独占行信标净化
                    $r->goalDoneMark = true;
                    $stripped = (string)preg_replace('/\n{1,2}[ \t]*目标达成[ \t]*$/u', '', (string)$r->content);
                    if ($stripped === (string)$r->content) {
                        $stripped = (string)preg_replace('/\n[ \t]*目标达成[ \t]*\n/u', "\n", (string)$r->content);
                    }
                    if (trim($stripped) === '目标达成') {
                        $stripped = '';
                    }
                    $r->content = $stripped;
                }
                return $r;
            });

        return $engine;
    }

    private function invokeGoalLoop(AgentRuntimeService $svc, AgentEngine $engine, int $maxRounds = 8): AgentResult
    {
        $role = $this->createMock(AgentRole::class);
        $session = $this->createMock(AgentChatSession::class);

        $ref = new \ReflectionMethod(AgentRuntimeService::class, 'runGoalLoop');
        $ref->setAccessible(true);

        return $ref->invoke($svc, $engine, '测试目标', $role, $session, null, [], $maxRounds);
    }

    private static function roundResult(string $content, int $iterations = 1, bool $success = true, ?string $error = null): AgentResult
    {
        $r = new AgentResult();
        $r->success = $success;
        $r->error = $error;
        $r->content = $content;
        $r->iterations = $iterations;
        return $r;
    }

    /* ---------- 终止信号：目标达成 ---------- */

    public function testDoneMarkTerminatesLoop(): void
    {
        $engine = $this->engineReturning([
            self::roundResult("干了点活", 1),
            self::roundResult("结题报告\n目标达成", 1),
        ], $prompts);

        $result = $this->invokeGoalLoop(new AgentRuntimeService(), $engine);

        $this->assertTrue($result->success);
        $this->assertSame(2, $result->goal['rounds']);
        $this->assertTrue($result->goal['done']);
        $this->assertSame('done_mark', $result->goal['terminate']);
        // 第二轮 prompt 必须是继续指令而非原 prompt
        $this->assertStringContainsString('目标循环 · 第 2 轮', $prompts[1]);
        // 不应跑第三轮
        $this->assertCount(2, $prompts);
    }

    public function testPureBeaconRoundTerminatesDoneMarkNotEmpty(): void
    {
        // BUG-146 重裁契约：模型整轮只输出信标（无结题正文）——净化后 content
        // 为空，但 goalDoneMark 优先于 empty 判据：terminate=done_mark 而非 empty
        $engine = $this->engineReturning([
            self::roundResult("干了点活先推进", 1),
            self::roundResult('目标达成', 1),
        ], $prompts);

        $result = $this->invokeGoalLoop(new AgentRuntimeService(), $engine);

        $this->assertTrue($result->success);
        $this->assertSame(2, $result->goal['rounds']);
        $this->assertTrue($result->goal['done']);
        $this->assertSame('done_mark', $result->goal['terminate']);
        $this->assertCount(2, $prompts);
    }

    /* ---------- BUG-128①：琐碎任务一轮即完成短路 ---------- */

    public function testTrivialShortToollessFirstRoundTerminates(): void
    {
        // 一字答案场景（实证原型）：首轮零工具(iterations=0)+短回答
        $engine = $this->engineReturning([
            self::roundResult('R', 0),
        ], $prompts);

        $result = $this->invokeGoalLoop(new AgentRuntimeService(), $engine);

        $this->assertTrue($result->success);
        $this->assertSame(1, $result->goal['rounds']);
        $this->assertTrue($result->goal['done']);
        $this->assertSame('trivial_done', $result->goal['terminate']);
        $this->assertSame('R', $result->content);
        // 关键断言：绝不进第二轮（防 240k 幻觉烧费）
        $this->assertCount(1, $prompts);
    }

    public function testTrivialShortAnswerWithToolsStillLoops(): void
    {
        // 首轮用了工具（iterations>0）→ 不是 trivial 判据，继续循环
        $engine = $this->engineReturning([
            self::roundResult('R', 1),
            self::roundResult("补充证据\n目标达成", 1),
        ], $prompts);

        $result = $this->invokeGoalLoop(new AgentRuntimeService(), $engine);

        $this->assertSame(2, $result->goal['rounds']);
        $this->assertSame('done_mark', $result->goal['terminate']);
    }

    public function testLongToollessFirstRoundNotTrivial(): void
    {
        // 首轮零工具但长回答（写作类合法开局）→ 不短路，进入第二轮
        $long = str_repeat('这是一段较长的创作内容。', 30); // ~360字符→超阈值再压满
        $long = str_repeat('段落', 250); // 500 字符
        $engine = $this->engineReturning([
            self::roundResult($long, 0),
            self::roundResult("完善后结题\n目标达成", 1),
        ], $prompts);

        $result = $this->invokeGoalLoop(new AgentRuntimeService(), $engine);

        $this->assertSame(2, $result->goal['rounds']);
        $this->assertSame('done_mark', $result->goal['terminate']);
    }

    /* ---------- BUG-128②（否决设计）：纯文本多轮写作不被误杀 ---------- */

    public function testLongWritingMultiToollessRoundsNotKilled(): void
    {
        // 长文生成合法主干场景：起草/润色/扩写全程零工具——
        // 修复期曾设计「连续 2 轮零工具熔断」，实测会误杀本场景（第二轮即断），
        // 已否决。契约：纯文本逐轮推进必须能跑满轮数直到终止标记。
        $long = str_repeat('创作内容', 150);
        $engine = $this->engineReturning([
            self::roundResult($long, 0),
            self::roundResult(str_repeat('第二段', 100), 0),
            self::roundResult(str_repeat('第三段', 100), 0),
            self::roundResult("结题\n目标达成", 0),
        ], $prompts);

        $result = $this->invokeGoalLoop(new AgentRuntimeService(), $engine);

        $this->assertSame(4, $result->goal['rounds']);
        $this->assertTrue($result->goal['done']);
        $this->assertSame('done_mark', $result->goal['terminate']);
        $this->assertCount(4, $prompts);
    }

    public function testToollessRoundsExhaustMaxRoundsWithoutIdleBreaker(): void
    {
        // 零工具且无终止标记 → 无任何熔断拦截，跑满 max_rounds 自然封顶
        $engine = $this->engineReturning([
            self::roundResult(str_repeat('漫游内容', 150), 0),
            self::roundResult(str_repeat('漫游内容', 150), 0),
            self::roundResult(str_repeat('漫游内容', 150), 0),
        ], $prompts);

        $result = $this->invokeGoalLoop(new AgentRuntimeService(), $engine, 3);

        $this->assertSame(3, $result->goal['rounds']);
        $this->assertSame('max_rounds', $result->goal['terminate']);
        $this->assertCount(3, $prompts);
    }

    /* ---------- BUG-128③：末轮失败保住前功 ---------- */

    public function testTailFailurePreservesPriorRoundContent(): void
    {
        // 首轮产出正确答案（长文防 trivial 短路），末轮失败 → 成果保留+失败尾注
        $goodWork = str_repeat('已完成的重要工作成果。', 40);
        $engine = $this->engineReturning([
            self::roundResult($goodWork, 1),
            self::roundResult('', 0, false, '模型未返回有效内容'),
        ], $prompts);

        $result = $this->invokeGoalLoop(new AgentRuntimeService(), $engine);

        // 整体按成功交付——用户看得到已完成成果
        $this->assertTrue($result->success);
        $this->assertSame('tail_error', $result->goal['terminate']);
        $this->assertSame('模型未返回有效内容', $result->goal['tail_error']);
        $this->assertStringContainsString($goodWork, $result->content);
        $this->assertStringContainsString('⚠ 末轮执行失败', $result->content);
    }

    public function testFirstRoundFailureStillFailsTurn(): void
    {
        // 首轮即失败（零成果）→ 语义不变：整体失败
        $engine = $this->engineReturning([
            self::roundResult('', 0, false, '供应商熔断'),
        ], $prompts);

        $result = $this->invokeGoalLoop(new AgentRuntimeService(), $engine);

        $this->assertFalse($result->success);
        $this->assertStringContainsString('供应商熔断', (string)$result->error);
        $this->assertCount(1, $prompts);
    }

    /* ---------- 边界：空回复 / 轮数上限 ---------- */

    public function testEmptyContentTerminatesNotDone(): void
    {
        $engine = $this->engineReturning([
            self::roundResult('', 1),
        ], $prompts);

        $result = $this->invokeGoalLoop(new AgentRuntimeService(), $engine);

        $this->assertSame('empty', $result->goal['terminate']);
        $this->assertFalse($result->goal['done']);
    }

    public function testMaxRoundsExhaustedTerminates(): void
    {
        // 每轮都用工具（不构成空转熔断）且无终止标记 → 撞轮数上限
        $rounds = [
            self::roundResult('推进1', 1),
            self::roundResult('推进2', 1),
            self::roundResult('推进3', 1),
        ];
        $engine = $this->engineReturning($rounds, $prompts);

        $result = $this->invokeGoalLoop(new AgentRuntimeService(), $engine, 3);

        $this->assertSame(3, $result->goal['rounds']);
        $this->assertSame('max_rounds', $result->goal['terminate']);
        $this->assertFalse($result->goal['done']);
        // 聚合内容含轮次分隔
        $this->assertStringContainsString('▸ 目标循环 · 第 2 轮', $result->content);
    }
}
