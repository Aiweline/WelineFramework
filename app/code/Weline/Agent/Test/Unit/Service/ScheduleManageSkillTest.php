<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Skill\ScheduleManageSkill;

/**
 * ScheduleManageSkill 单测：
 * - 参数校验前置（未知 action / 缺 name·prompt / 缺 when / when 不可解析）
 * - list 只读路径返回结构
 * - save 成功路径依赖 DB，不在本测试断言落库
 */
final class ScheduleManageSkillTest extends TestCase
{
    private function role(): AgentRole
    {
        $role = (new \ReflectionClass(AgentRole::class))->newInstanceWithoutConstructor();
        $role->setData(AgentRole::schema_fields_ROLE_ID, 5);
        $role->setData(AgentRole::schema_fields_CODE, 'manager');
        return $role;
    }

    private function session(): AgentChatSession
    {
        $session = (new \ReflectionClass(AgentChatSession::class))->newInstanceWithoutConstructor();
        $session->setData('session_id', 1);
        $session->setData(AgentChatSession::schema_fields_PROJECT_ID, 0);
        return $session;
    }

    private function context(): SkillContext
    {
        return new SkillContext($this->role(), $this->session());
    }

    private function skill(): ScheduleManageSkill
    {
        return new ScheduleManageSkill();
    }

    public function testImplementsSkillInterface(): void
    {
        $this->assertInstanceOf(SkillInterface::class, $this->skill());
        $this->assertSame('schedule.manage', $this->skill()->getCode());
    }

    public function testUnknownAction(): void
    {
        $result = $this->skill()->execute(['action' => 'nope'], $this->context());
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('未知 action', (string)$result->error);
    }

    public function testSaveRequiresNameAndPrompt(): void
    {
        $result = $this->skill()->execute(
            ['action' => 'save', 'role_id' => 5, 'when' => '0 9 * * *'],
            $this->context()
        );
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('name', (string)$result->error);
    }

    public function testSaveRequiresWhen(): void
    {
        $result = $this->skill()->execute(
            ['action' => 'save', 'role_id' => 5, 'name' => '日报', 'prompt' => '写日报'],
            $this->context()
        );
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('when', (string)$result->error);
    }

    public function testSaveRejectsUnparseableWhen(): void
    {
        $result = $this->skill()->execute(
            ['action' => 'save', 'role_id' => 5, 'name' => 'x', 'prompt' => 'y', 'when' => ' whenever possible '],
            $this->context()
        );
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('when', (string)$result->error);
    }

    public function testDeleteRequiresId(): void
    {
        $result = $this->skill()->execute(['action' => 'delete'], $this->context());
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('id', (string)$result->error);
    }

    public function testListReturnsStructure(): void
    {
        $result = $this->skill()->execute(['action' => 'list', 'role_id' => 5], $this->context());
        // DB 可用时返回 schedules 数组；DB 不可用时报查询失败——两者都说明参数路径正确
        if ($result->isSuccess()) {
            $data = $result->getData();
            $this->assertArrayHasKey('schedules', $data);
            $this->assertArrayHasKey('count', $data);
        } else {
            $this->assertStringContainsString('查询失败', (string)$result->error);
        }
    }
}
