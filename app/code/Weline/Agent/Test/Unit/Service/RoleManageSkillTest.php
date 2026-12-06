<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Skill\RoleManageSkill;

/**
 * RoleManageSkill 参数面契约（2026-11-26）：
 * 建团链路角色必须具备授权能力——skills 只是工具面，permissions 才是放行闸；
 * 实测测试工程师连撞 Permission denied 根因=role.manage 根本没有 permissions 参数。
 */
final class RoleManageSkillTest extends TestCase
{
    public function testImplementsSkillInterface(): void
    {
        $this->assertInstanceOf(SkillInterface::class, new RoleManageSkill());
    }

    public function testPermissionsParameterExists(): void
    {
        $skill = new RoleManageSkill();
        $params = $skill->getParameters();
        $this->assertArrayHasKey('permissions', $params['properties']);
        $this->assertSame('array', $params['properties']['permissions']['type']);
    }
}
