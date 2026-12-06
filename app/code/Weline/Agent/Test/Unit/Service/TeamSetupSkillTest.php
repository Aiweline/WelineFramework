<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Skill\TeamSetupSkill;

/**
 * TeamSetupSkill 单测（无 DB）：
 * - 参数前置校验：bootstrap 缺 project_name/ceo_name、status 缺 project 上下文、未知 action
 * - buildBrief 反射断言：简报必须含工具指引（role.manage/flow.canvas/schedule.manage/org.route）、
 *   REPORT 汇报契约、flow_id/project_id 注入
 */
final class TeamSetupSkillTest extends TestCase
{
    private function role(): AgentRole
    {
        $role = (new \ReflectionClass(AgentRole::class))->newInstanceWithoutConstructor();
        $role->setData(AgentRole::schema_fields_ROLE_ID, 2);
        $role->setData(AgentRole::schema_fields_CODE, 'general');
        return $role;
    }

    private function session(int $projectId = 0): AgentChatSession
    {
        $session = (new \ReflectionClass(AgentChatSession::class))->newInstanceWithoutConstructor();
        $session->setData('session_id', 42);
        $session->setData(AgentChatSession::schema_fields_PROJECT_ID, $projectId);
        return $session;
    }

    private function context(int $projectId = 0): SkillContext
    {
        return new SkillContext($this->role(), $this->session($projectId));
    }

    private function skill(): TeamSetupSkill
    {
        return new TeamSetupSkill();
    }

    public function testImplementsSkillInterface(): void
    {
        $skill = $this->skill();
        $this->assertInstanceOf(SkillInterface::class, $skill);
        $this->assertSame('team.setup', $skill->getCode());
    }

    public function testUnknownAction(): void
    {
        $result = $this->skill()->execute(['action' => 'nope'], $this->context());
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('未知 action', (string)$result->error);
    }

    public function testBootstrapRequiresProjectAndLead(): void
    {
        $skill = $this->skill();
        $r1 = $skill->execute(['action' => 'bootstrap', 'lead_name' => '小明'], $this->context());
        $this->assertFalse($r1->isSuccess());
        $this->assertStringContainsString('project_name', (string)$r1->error);

        $r2 = $skill->execute(['action' => 'bootstrap', 'project_name' => 'SEO团队'], $this->context());
        $this->assertFalse($r2->isSuccess());
        $this->assertStringContainsString('ceo_name', (string)$r2->error);
    }

    public function testStatusRequiresProjectContext(): void
    {
        $result = $this->skill()->execute(['action' => 'status'], $this->context(0));
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('project_id', (string)$result->error);
    }

    public function testBuildBriefContainsToolingAndReportContract(): void
    {
        $skill = $this->skill();
        $m = new \ReflectionMethod(TeamSetupSkill::class, 'buildBrief');
        $m->setAccessible(true);
        $brief = (string)$m->invoke($skill,
            ['schedules' => [['name' => '日报', 'assignee' => 'lead', 'when' => '每天早上9点', 'prompt' => '汇总昨日进展']]],
            '长安汉服SEO',
            '做汉服品牌的搜索流量增长',
            '阿福',
            7,
            21,
            'afu_lead',
            33,
            3600
        );

        // 工具指引齐全
        foreach (['role.manage', 'flow.canvas', 'schedule.manage', 'org.route', 'deliverable_register'] as $tool) {
            $this->assertStringContainsString($tool, $brief, "简报缺少工具指引: {$tool}");
        }
        // 上下文注入
        $this->assertStringContainsString('project_id=7', $brief);
        $this->assertStringContainsString('flow_id=33', $brief);
        $this->assertStringContainsString('parent_role_id=21', $brief);
        $this->assertStringContainsString('3600', $brief);
        // REPORT 汇报契约 + 定时任务需求透传
        $this->assertStringContainsString('<!--REPORT-->', $brief);
        $this->assertStringContainsString('每天早上9点', $brief);
        $this->assertStringContainsString('阿福', $brief);
    }

    public function testBuildBriefWithoutSchedules(): void
    {
        $skill = $this->skill();
        $m = new \ReflectionMethod(TeamSetupSkill::class, 'buildBrief');
        $m->setAccessible(true);
        $brief = (string)$m->invoke($skill, [], 'P', 'brief', 'L', 1, 2, 'l', 3, 3600);
        $this->assertStringContainsString('未明确要求定时', $brief);
    }

    /**
     * 执行岗技能基线契约（2026-11-26）：实测星阑团队执行岗零工具无法实操遭投诉，
     * 建团简报必须明文要求执行岗配 filesystem/shell，测试岗另配 http.request，
     * 且完工纪律（deliverable_register + report）写入 system_prompt 要求。
     */
    public function testBuildBriefContainsExecutionBaseline(): void
    {
        $skill = $this->skill();
        $m = new \ReflectionMethod(TeamSetupSkill::class, 'buildBrief');
        $m->setAccessible(true);
        $brief = (string)$m->invoke($skill, [], 'P', 'brief', 'L', 1, 2, 'l', 3, 3600);
        $this->assertStringContainsString('filesystem.read', $brief);
        $this->assertStringContainsString('filesystem.write', $brief);
        $this->assertStringContainsString('shell.execute', $brief);
        $this->assertStringContainsString('http.request', $brief);
        $this->assertStringContainsString('report', $brief);
    }
}
