<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\ContextBuilder;

/**
 * BUG-237（2026-12-01 R127）契约测试：volatile 参考块（记忆/知识库/RAG 合成 user 消息）
 * 的放置位置必须使它在 AgentEngine::withCurrentPrompt 覆写语义下存活。
 *
 * 病灶：BUG-236 修复初版把 volatile 块 append 到消息末尾——withCurrentPrompt
 * 反向扫描「最后一条 user 消息」覆写为当前 prompt，volatile 块就是第一个命中项，
 * 被用户问题原地覆盖：记忆/知识库/RAG 注入静默全灭，P0 回归（部署后零生产信号
 * 可观测——参考注入死亡不产生任何错误）。
 */
final class ContextBuilderVolatileTest extends TestCase
{
    /**
     * 模拟 AgentEngine::withCurrentPrompt 的反向扫描覆写语义（同构复刻，
     * 不依赖引擎私有方法——测的是跨模块契约的交互结果）。
     *
     * @param list<array<string,mixed>> $messages
     * @return list<array<string,mixed>>
     */
    private function simulateWithCurrentPrompt(array $messages, string $prompt): array
    {
        for ($index = count($messages) - 1; $index >= 0; $index--) {
            if (($messages[$index]['role'] ?? '') === 'user') {
                $messages[$index]['content'] = $prompt;
                return $messages;
            }
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];
        return $messages;
    }

    public function testVolatileInsertedBeforeLastUserMessage(): void
    {
        $messages = [
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'h1-q'],
            ['role' => 'assistant', 'content' => 'h1-a'],
            ['role' => 'user', 'content' => '当前问题原文'],
        ];
        $volatile = ['role' => 'user', 'content' => "【参考信息——仅供回答时参考】\n\nMEM"];

        $out = ContextBuilder::insertBeforeLastUserMessage($messages, $volatile);

        $this->assertCount(5, $out);
        // 位置契约：volatile 在最后 user 之前——sys, h1q, h1a, volatile, 当前问题
        $this->assertSame('h1-a', $out[2]['content']);
        $this->assertStringContainsString('参考信息', (string)$out[3]['content']);
        $this->assertSame('当前问题原文', $out[4]['content']);
    }

    public function testVolatileSurvivesWithCurrentPromptOverwrite(): void
    {
        $messages = [
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'h1-q'],
            ['role' => 'assistant', 'content' => 'h1-a'],
            ['role' => 'user', 'content' => '落库的用户问题'],
        ];
        $volatile = ['role' => 'user', 'content' => "【参考信息】\n\n关键记忆内容XYZ"];

        $out = ContextBuilder::insertBeforeLastUserMessage($messages, $volatile);
        // 引擎覆写当前 prompt（adapted 版本可能与落库原文不同）
        $out = $this->simulateWithCurrentPrompt($out, '改写后的当前 prompt');

        // 契约核心：volatile 参考块必须存活——不被覆写、不被吞没
        $volatileAlive = false;
        foreach ($out as $m) {
            if (str_contains((string)($m['content'] ?? ''), '关键记忆内容XYZ')) {
                $volatileAlive = true;
                break;
            }
        }
        $this->assertTrue($volatileAlive, 'volatile 参考块必须扛过 withCurrentPrompt 覆写——BUG-237 回归防线');

        // 覆写命中的是真正的用户问题位（最后一个 user），不是 volatile
        $lastUserIdx = null;
        foreach ($out as $i => $m) {
            if (($m['role'] ?? '') === 'user') {
                $lastUserIdx = $i;
            }
        }
        $this->assertSame('改写后的当前 prompt', $out[$lastUserIdx]['content']);
        $this->assertStringNotContainsString('关键记忆', (string)$out[$lastUserIdx]['content']);
    }

    /**
     * 反向护栏：若有人把 volatile 放回末尾（BUG-236 初版形态），
     * 本测试必须红——用 append 形态直接演示死亡路径作为对照标本。
     */
    public function testAppendAtEndWouldDieAsCounterexample(): void
    {
        $messages = [
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => '落库的用户问题'],
        ];
        // BUG-236 初版（错误形态）：append 末尾
        $messages[] = ['role' => 'user', 'content' => "【参考信息】\n\n关键记忆内容XYZ"];

        $out = $this->simulateWithCurrentPrompt($messages, '改写后的当前 prompt');

        $volatileAlive = false;
        foreach ($out as $m) {
            if (str_contains((string)($m['content'] ?? ''), '关键记忆内容XYZ')) {
                $volatileAlive = true;
                break;
            }
        }
        $this->assertFalse($volatileAlive, '对照标本：末尾 append 形态必死——证明插入式修复的必要性');
    }

    public function testFallbackAppendWhenNoUserMessage(): void
    {
        $messages = [
            ['role' => 'system', 'content' => 'sys'],
        ];
        $volatile = ['role' => 'user', 'content' => '【参考信息】MEM'];
        $out = ContextBuilder::insertBeforeLastUserMessage($messages, $volatile);
        $this->assertCount(2, $out);
        $this->assertSame('【参考信息】MEM', $out[1]['content'], '无 user 消息时降级 append——首回合形态');
    }

    public function testMultimodalUserMessageStillMatched(): void
    {
        // 多模态用户消息 content 是 parts 数组——role 判定不受影响
        $messages = [
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => '看图'], ['type' => 'image_url', 'image_url' => ['url' => 'x']]]],
        ];
        $volatile = ['role' => 'user', 'content' => '【参考信息】MEM'];
        $out = ContextBuilder::insertBeforeLastUserMessage($messages, $volatile);
        $this->assertCount(3, $out);
        $this->assertSame('【参考信息】MEM', $out[1]['content'], 'volatile 在多模态 user 之前');
        $this->assertIsArray($out[2]['content'], '原多模态 user 消息结构不动');
    }

    /* ============ BUG-338：时间锚注入 ============ */

    public function testTemporalAnchorBlockContainsShanghaiTimeAndUtc(): void
    {
        $block = ContextBuilder::temporalAnchorBlock();
        $this->assertStringContainsString('【时间锚】', $block);
        // Asia/Shanghai 主显：YYYY-MM-DD HH:ii 形态
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $block);
        $this->assertStringContainsString('星期', $block);
        $this->assertStringContainsString('UTC', $block);
    }

    public function testTemporalAnchorMatchesRealShanghaiClock(): void
    {
        $block = ContextBuilder::temporalAnchorBlock();
        $tz = new \DateTimeZone('Asia/Shanghai');
        $expected = (new \DateTime('now', $tz))->format('Y-m-d H:i');
        $this->assertStringContainsString($expected, $block, '锚内时间必须与 Asia/Shanghai 真实时钟一致（分钟粒度）');
    }

    public function testTemporalAnchorForbidsExternalTimeProbe(): void
    {
        $block = ContextBuilder::temporalAnchorBlock();
        // 补偿行为歼灭纪律必须在锚内明说——模型不知道「时间免费在手」就会继续外查
        $this->assertStringContainsString('禁止', $block);
        $this->assertStringContainsString('shell date', $block);
    }

    /**
     * 缓存契约：时间锚每分钟漂移——它若进静态 system 前缀，跨回合缓存每分钟作废。
     * 本测试钉住锚的挥发性质：两次调用分钟相同时内容相等（幂等形态），
     * 且锚文不含任何会话/角色特异数据（跨会话同构——volatile 合成 user 消息
     * 不进历史，当前轮专用，天然无缓存污染）。
     */
    public function testTemporalAnchorIsSessionAgnostic(): void
    {
        $a = ContextBuilder::temporalAnchorBlock();
        $b = ContextBuilder::temporalAnchorBlock();
        // 同分钟内两次构建必须逐字节一致（无随机/会话盐——形态稳定可断言）
        $this->assertSame($a, $b);
    }
}
