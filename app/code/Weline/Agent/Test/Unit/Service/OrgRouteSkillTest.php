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
    /* ============ report 动作（2026-11-26 完工汇报） ============ */

    public function testReportRequiresContent(): void
    {
        $skill = $this->skill($this->fakeHierarchy($this->role(4, 'director'), []));
        $result = $skill->execute(
            ['action' => 'report'],
            $this->context($this->role(5, 'manager'))
        );
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('report', (string)$result->error);
    }

    public function testReportRejectsTopRole(): void
    {
        // 顶层（无上级）report 必须报错并引导直接向用户汇报
        $skill = $this->skill($this->fakeHierarchy(null, []));
        $result = $skill->execute(
            ['action' => 'report', 'summary' => '测试完成，全部通过'],
            $this->context($this->role(5, 'manager'))
        );
        $this->assertFalse($result->isSuccess());
        $err = (string)$result->error;
        $this->assertStringContainsString('顶层', $err);
    }

    public function testReportInEnumAndParameters(): void
    {
        $skill = new OrgRouteSkill($this->fakeHierarchy(null, []));
        $params = $skill->getParameters();
        $enum = $params['properties']['action']['enum'];
        $this->assertContains('report', $enum);
        $this->assertArrayHasKey('summary', $params['properties']);
    }

    /* ============ deliverable_register 角色归因 ============ */

    public function testDeliverableRegisterCarriesRoleAttribution(): void
    {
        // 伪 DeliverableService：捕获 register() 收到的 data
        $captured = [];
        $fakeDeliverables = new class($captured) extends \Weline\Agent\Service\DeliverableService {
            public array $captured = [];
            public function register(int $projectId, string $refType, string $refId, array $data): ?\Weline\Agent\Model\AgentDeliverable
            {
                $this->captured = $data;
                return null; // 返回 null 即可——本测试只关心 data 归因字段
            }
        };
        $role = $this->role(40, 'xinglan_tester', '测试工程师');
        $session = $this->session(7, 19); // 绑定项目 19
        $ctx = new SkillContext($role, $session);
        $skill = new OrgRouteSkill($this->fakeHierarchy(null, []), null, $fakeDeliverables);
        $skill->execute(
            ['action' => 'deliverable_register', 'name' => '聊天页可用性测试报告', 'type' => 'report', 'content' => 'x'],
            $ctx
        );
        $this->assertSame('role', $fakeDeliverables->captured['origin_type'] ?? null);
        $label = (string)($fakeDeliverables->captured['origin_label'] ?? '');
        $this->assertStringContainsString('测试工程师', $label);
        $this->assertStringContainsString('xinglan_tester', $label);
    }

    /* ============ deliverable_set_status（2026-11-26 组织运转涌现需求） ============ */

    public function testDeliverableSetStatusInEnum(): void
    {
        $skill = new OrgRouteSkill($this->fakeHierarchy(null, []));
        $params = $skill->getParameters();
        $this->assertContains('deliverable_set_status', $params['properties']['action']['enum']);
    }

    public function testDeliverableSetStatusRequiresIdAndStatus(): void
    {
        $skill = new OrgRouteSkill($this->fakeHierarchy(null, []));
        $r1 = $skill->execute(['action' => 'deliverable_set_status'], $this->context($this->role(5, 'manager')));
        $this->assertFalse($r1->isSuccess());
        $r2 = $skill->execute(['action' => 'deliverable_set_status', 'deliverable_id' => 3], $this->context($this->role(5, 'manager')));
        $this->assertFalse($r2->isSuccess());
        // 非法状态值拒绝
        $r3 = $skill->execute(
            ['action' => 'deliverable_set_status', 'deliverable_id' => 3, 'status' => 'nonsense'],
            $this->context($this->role(5, 'manager'))
        );
        $this->assertFalse($r3->isSuccess());
    }

    /* ============ deliverable_register 同名异源提示（2026-11-26 PM 验收：跨会话重复登记 #73/#74/#76） ============ */

    public function testDeliverableRegisterWarnsOnCrossRefDuplicate(): void
    {
        // 伪 DeliverableService：register 返回带 ID 的模型；findByName 返回一条异源同名行
        $fakeDeliverables = new class extends \Weline\Agent\Service\DeliverableService {
            public function register(int $projectId, string $refType, string $refId, array $data): ?\Weline\Agent\Model\AgentDeliverable
            {
                $m = (new \ReflectionClass(\Weline\Agent\Model\AgentDeliverable::class))->newInstanceWithoutConstructor();
                $m->setData(\Weline\Agent\Model\AgentDeliverable::schema_fields_DELIVERABLE_ID, 76);
                $m->setData(\Weline\Agent\Model\AgentDeliverable::schema_fields_VERSION, 'v1');
                $m->setData(\Weline\Agent\Model\AgentDeliverable::schema_fields_STATUS, 'draft');
                return $m;
            }
            public function findByName(int $projectId, string $name): array
            {
                return [
                    ['deliverable_id' => 74, 'version' => 'v1', 'origin_label' => '测试工程师(xinglan_tester)', 'ref_id' => '2137'],
                    ['deliverable_id' => 76, 'version' => 'v1', 'origin_label' => '测试工程师(xinglan_tester)', 'ref_id' => '2138'],
                ];
            }
        };
        $role = $this->role(40, 'xinglan_tester', '测试工程师');
        $session = $this->session(7, 19);
        $ctx = new SkillContext($role, $session);
        $skill = new OrgRouteSkill($this->fakeHierarchy(null, []), null, $fakeDeliverables);
        $r = $skill->execute(
            ['action' => 'deliverable_register', 'name' => '聊天页探活报告', 'type' => 'report', 'content' => 'x'],
            $ctx
        );
        $this->assertTrue($r->isSuccess());
        $data = $r->getData();
        // 同名异源（#74，ref 2138 之外）应出现在 duplicate_notice；自身 #76 排除
        $this->assertArrayHasKey('duplicate_notice', $data, '跨会话同名登记必须带提示');
        $notice = (string)$data['duplicate_notice'];
        $this->assertStringContainsString('74', $notice);
        $this->assertStringNotContainsString('#76', $notice);
    }

    /* ============ tasks 工作现场检查（2026-11-26 REQ-088 日志挖矿：巡逻角色无任务/轨迹检查能力，
       被迫遍历全部项目 deliverable_list 空转，且自认「我无直接节点轨迹工具」——巡逻前提空心化） ============ */

    /** 伪 tasks 数据源：子类化 skill 覆盖 fetchRecentTasks */
    private function tasksSkill(array $rows): OrgRouteSkill
    {
        return new class($this->fakeHierarchy(null, []), $rows) extends OrgRouteSkill {
            public function __construct($h, private array $rows) { parent::__construct($h); }
            protected function fetchRecentTasks(?int $projectId, string $status, int $limit): array
            {
                return $this->rows;
            }
        };
    }

    public function testTasksInEnumAndDescription(): void
    {
        $skill = new OrgRouteSkill($this->fakeHierarchy(null, []));
        $params = $skill->getParameters();
        $this->assertContains('tasks', $params['properties']['action']['enum'], 'org.route 必须有 tasks 动作——巡逻靠它看工作现场');
    }

    public function testTasksRowsCarryStuckFlags(): void
    {
        $now = time();
        $rows = [
            // 卡死：running 超过 30 分钟
            ['task_id' => 10, 'project_id' => 19, 'status' => 'running', 'assignee_role_id' => 40,
             'prompt' => '测试聊天页', 'created_time' => $now - 4000, 'started_time' => $now - 3900, 'finished_time' => 0],
            // 正常：running 但刚起步
            ['task_id' => 11, 'project_id' => 19, 'status' => 'running', 'assignee_role_id' => 40,
             'prompt' => '短任务', 'created_time' => $now - 100, 'started_time' => $now - 90, 'finished_time' => 0],
            // 卡死：queued 超过 10 分钟未消费
            ['task_id' => 12, 'project_id' => 20, 'status' => 'queued', 'assignee_role_id' => 41,
             'prompt' => '排队任务', 'created_time' => $now - 900, 'started_time' => 0, 'finished_time' => 0],
            // 完工不标卡
            ['task_id' => 13, 'project_id' => 20, 'status' => 'done', 'assignee_role_id' => 41,
             'prompt' => '完工任务', 'created_time' => $now - 5000, 'started_time' => $now - 4900, 'finished_time' => $now - 100],
        ];
        $skill = $this->tasksSkill($rows);
        $r = $skill->execute(['action' => 'tasks'], $this->context($this->role(24, 'writer_acc', '验收文档工程师')));
        $this->assertTrue($r->isSuccess(), 'tasks 必须成功：' . json_encode($r->getData(), JSON_UNESCAPED_UNICODE));
        $data = $r->getData();
        $this->assertArrayHasKey('tasks', $data);
        $tasks = $data['tasks'];
        $this->assertCount(4, $tasks);
        $byId = [];
        foreach ($tasks as $t) {
            $byId[(int)$t['task_id']] = $t;
        }
        // running 超 30min → stuck
        $this->assertNotEmpty($byId[10]['stuck'] ?? '', 'running 超 30 分钟必须标 stuck');
        // running 刚起步 → 不卡
        $this->assertEmpty($byId[11]['stuck'] ?? '', 'running 刚起步不能误标 stuck');
        // queued 超 10min → stuck
        $this->assertNotEmpty($byId[12]['stuck'] ?? '', 'queued 超 10 分钟必须标 stuck');
        // done → 永不卡
        $this->assertEmpty($byId[13]['stuck'] ?? '', 'done 不能标 stuck');
    }

    public function testTasksUnboundSessionDoesNotError(): void
    {
        // 巡逻会话常未绑定项目：tasks 与 deliverable_list 不同——跨项目扫描是合法主路径，
        // 不得报「无法确定项目ID」逼角色逐项目遍历（空转根源）
        $skill = $this->tasksSkill([]);
        // context() 默认 session project_id=0（未绑定）
        $r = $skill->execute(['action' => 'tasks'], $this->context($this->role(24, 'writer_acc')));
        $this->assertTrue($r->isSuccess(), '未绑定项目的会话调 tasks 不得报错——跨项目扫描是巡逻主路径');
        $data = $r->getData();
        $this->assertArrayHasKey('tasks', $data);
        $this->assertArrayHasKey('scope', $data, '必须明示扫描范围（project/cross_project）让角色理解数据边界');
        $this->assertSame('cross_project', $data['scope']);
    }

    public function testTasksBoundSessionScopesToProject(): void
    {
        $skill = $this->tasksSkill([]);
        $role = $this->role(24, 'writer_acc');
        $session = $this->session(7, 19);
        $ctx = new SkillContext($role, $session);
        $r = $skill->execute(['action' => 'tasks'], $ctx);
        $this->assertTrue($r->isSuccess());
        $data = $r->getData();
        $this->assertSame('project', $data['scope']);
        $this->assertSame(19, (int)$data['project_id']);
    }
}
