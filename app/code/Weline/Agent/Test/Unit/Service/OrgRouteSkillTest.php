<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Service\RoleHierarchyService;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\Agent\Skill\OrgRouteSkill;

/**
 * OrgRouteSkill 组织路由边界单测（无 DB）：
 * - dispatch 只允许直属下属，平级/上级/无关角色一律拒绝并引导 escalate
 * - escalate 只发给直属上级；顶层无上级时报错请用户决策
 * - 下属合法目标放行到 TeamDispatchService（服务层失败≠边界拒绝）
 */
final class OrgRouteSkillTest extends TestCase
{
    private function role(int $id, string $code, string $name = '', int $parentId = 0): AgentRole
    {
        $role = (new \ReflectionClass(AgentRole::class))->newInstanceWithoutConstructor();
        $role->setData(AgentRole::schema_fields_ROLE_ID, $id);
        $role->setData(AgentRole::schema_fields_CODE, $code);
        $role->setData(AgentRole::schema_fields_NAME, $name !== '' ? $name : $code);
        $role->setData(AgentRole::schema_fields_PARENT_ROLE_ID, $parentId);
        return $role;
    }

    private function session(int $id = 1, int $projectId = 0): AgentChatSession
    {
        $session = (new \ReflectionClass(AgentChatSession::class))->newInstanceWithoutConstructor();
        $session->setData('session_id', $id);
        $session->setData(AgentChatSession::schema_fields_PROJECT_ID, $projectId);
        return $session;
    }

    private function context(AgentRole $role): SkillContext
    {
        return new SkillContext($role, $this->session());
    }

    /** 伪层级：manager(5) → 下属 seo_assistant(1)/general(2)；上级 director(4) */
    private function fakeHierarchy(?AgentRole $parent, array $reports): RoleHierarchyService
    {
        return new class($parent, $reports) extends RoleHierarchyService {
            public function __construct(private $p, private $r) {}
            public function parentOf(int $roleId): ?AgentRole { return $this->p; }
            public function chain(int $roleId): array { return []; }
            public function directReports(int $roleId): array { return $this->r; }
            public function reportLineText(int $roleId): string { return '你 → 上级'; }
        };
    }

    private function reports(): array
    {
        return [
            ['role_id' => 1, 'code' => 'seo_assistant', 'name' => 'SEO 助手'],
            ['role_id' => 2, 'code' => 'general', 'name' => '通用助手'],
        ];
    }

    private function skill(RoleHierarchyService $h): OrgRouteSkill
    {
        return new OrgRouteSkill($h);
    }

    public function testUnknownActionReturnsError(): void
    {
        $skill = new OrgRouteSkill($this->fakeHierarchy(null, []));
        $this->assertInstanceOf(SkillInterface::class, $skill);
        $result = $skill->execute(['action' => 'nope'], $this->context($this->role(5, 'manager')));
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('未知 action', (string)$result->error);
    }

    public function testDispatchRejectsNonDirectReport(): void
    {
        // 平级 director(4)：不在 manager 的下属列表 → 必须拒绝并引导 escalate
        $skill = $this->skill($this->fakeHierarchy($this->role(4, 'director'), $this->reports()));
        $result = $skill->execute(
            ['action' => 'dispatch', 'role_code' => 'director', 'prompt' => '做架构评审'],
            $this->context($this->role(5, 'manager'))
        );
        $this->assertFalse($result->isSuccess());
        $err = (string)$result->error;
        $this->assertStringContainsString('不是你的直属下属', $err);
        $this->assertStringContainsString('escalate', $err);
    }

    public function testDispatchRejectsMissingParams(): void
    {
        $skill = $this->skill($this->fakeHierarchy(null, $this->reports()));
        $result = $skill->execute(
            ['action' => 'dispatch', 'role_code' => 'seo_assistant'],
            $this->context($this->role(5, 'manager'))
        );
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('prompt', (string)$result->error);
    }

    public function testDispatchAllowsDirectReportAndReachesService(): void
    {
        // 目标是直属下属 → 过边界校验，进入 TeamDispatchService；
        // 单测无会话/DB，服务层返回失败——错误必须是「dispatch 失败」而非边界拒绝
        $skill = $this->skill($this->fakeHierarchy(null, $this->reports()));
        $result = $skill->execute(
            ['action' => 'dispatch', 'role_code' => 'seo_assistant', 'prompt' => '调研 SEO 关键词'],
            $this->context($this->role(5, 'manager'))
        );
        $this->assertFalse($result->isSuccess());
        $err = (string)$result->error;
        $this->assertStringContainsString('dispatch 失败', $err);
        $this->assertStringNotContainsString('不是你的直属下属', $err);
    }

    public function testEscalateGoesToDirectParentOnly(): void
    {
        $director = $this->role(4, 'director', '总监');
        $skill = $this->skill($this->fakeHierarchy($director, []));
        $result = $skill->execute(
            ['action' => 'escalate', 'request' => '需要架构师角色评估方案'],
            $this->context($this->role(5, 'manager'))
        );
        // 过了 parent 校验进入 dispatch；服务层失败仍是 escalate 失败而非边界错
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('escalate 失败', (string)$result->error);
    }

    public function testEscalateAtTopLevelTellsUserToDecide(): void
    {
        // 顶层（无上级）→ 不允许再向上，提示向用户说明缺口
        $skill = $this->skill($this->fakeHierarchy(null, []));
        $result = $skill->execute(
            ['action' => 'escalate', 'request' => '需要新能力'],
            $this->context($this->role(6, 'ops_controller'))
        );
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('组织顶层', (string)$result->error);
    }

    public function testChartReturnsReportsAndParent(): void
    {
        $director = $this->role(4, 'director', '总监');
        $skill = $this->skill($this->fakeHierarchy($director, $this->reports()));
        $result = $skill->execute(['action' => 'chart'], $this->context($this->role(5, 'manager', '主管')));
        $this->assertTrue($result->isSuccess());
        $data = $result->getData();
        $this->assertSame('manager', $data['self']['code']);
        $this->assertFalse($data['is_top']);
        $this->assertSame('director', $data['parent']['code']);
        $this->assertCount(2, $data['direct_reports']);
    }
}
