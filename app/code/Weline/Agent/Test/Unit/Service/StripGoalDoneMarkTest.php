<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\AgentEngine;

/**
 * BUG-146 「目标达成」信标净化：非 goal 回合内部终止协议不得外露进用户可见回复。
 * 只剥独占行的信标；正文里引用该词的合法叙述不误伤。
 * stripGoalDoneMark 是 private——经反射直测契约（纯文本变换，无引擎依赖）。
 */
class StripGoalDoneMarkTest extends TestCase
{
    private \ReflectionMethod $method;
    private object $engine;

    protected function setUp(): void
    {
        $ref = new \ReflectionClass(AgentEngine::class);
        $this->engine = $ref->newInstanceWithoutConstructor();
        $this->method = $ref->getMethod('stripGoalDoneMark');
        $this->method->setAccessible(true);
    }

    private function strip(string $content): string
    {
        return (string)$this->method->invoke($this->engine, $content);
    }

    public function testBeaconAtEndStripped(): void
    {
        $this->assertSame('2+2等于4。', $this->strip("2+2等于4。\n\n目标达成"));
    }

    public function testBeaconWithTrailingSpacesStripped(): void
    {
        $this->assertSame('答案是42。', $this->strip("答案是42。\n目标达成  "));
    }

    public function testBeaconMidTextOnOwnLineStripped(): void
    {
        $out = $this->strip("第一段。\n目标达成\n第二段继续。");
        $this->assertStringNotContainsString('目标达成', $out);
        $this->assertStringContainsString('第一段。', $out);
        $this->assertStringContainsString('第二段继续。', $out);
    }

    public function testInlineMentionNotStripped(): void
    {
        // 正文内引用该词（非独占行）属合法叙述——不得误伤
        $text = '当用户写「目标达成」时循环终止。';
        $this->assertSame($text, $this->strip($text));
    }

    public function testNoBeaconUnchanged(): void
    {
        $text = "普通回答，没有任何信标。";
        $this->assertSame($text, $this->strip($text));
    }

    public function testBeaconOnlyContentBecomesEmpty(): void
    {
        $this->assertSame('', $this->strip('目标达成'));
    }
}
