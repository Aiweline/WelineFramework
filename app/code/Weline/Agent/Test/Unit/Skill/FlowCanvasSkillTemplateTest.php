<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Skill;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Skill\FlowCanvasSkill;

final class FlowCanvasSkillTemplateTest extends TestCase
{
    public function testFlowCanvasSkillHasTemplateActions(): void
    {
        $skill = new FlowCanvasSkill();
        $params = $skill->getParameters();
        $enum = $params['properties']['action']['enum'] ?? [];
        $this->assertContains('recommend_template', $enum);
        $this->assertContains('inherit_template', $enum);
        $this->assertContains('resolve_vars', $enum);
    }

    public function testFlowCanvasSkillGetCode(): void
    {
        $skill = new FlowCanvasSkill();
        $this->assertSame('flow.canvas', $skill->getCode());
    }
}
