<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Service\FlowCapabilityGate;

/**
 * FlowCapabilityGate 契约测试：流程启动前能力体检
 *
 * 立法背景（2026-12-01）：汉服爆款视频流程跑完零产出——节点角色权限配置病
 * （fs.write scope 不覆盖项目工作区/写权限缺失）在启动前零检测，节点运行时
 * 烧完 token 才撞 Permission denied 终局失败。能力体检把「数学上必死」的
 * 配置病前置到启动门禁：角色缺失/停用、零可用技能、技能零授权、fs.write
 * 授权不覆盖工作区全部 error 级阻断。
 */
final class FlowCapabilityGateTest extends TestCase
{
    /**
     * @param array<int,array{skills:array,permissions:array,status:string}> $rolesById
     */
    private function gate(array $rolesById): FlowCapabilityGate
    {
        // 技能注册解析器：内建技能给真实权限需求，未知名称返回 null（未注册）
        $skillPerms = [
            'filesystem.read' => ['fs.read'],
            'filesystem.write' => ['fs.write'],
            'shell.execute' => ['shell.execute'],
            'http.request' => ['http.request'],
        ];
        return new FlowCapabilityGate(
            static function (int $roleId) use ($rolesById): ?array {
                return $rolesById[$roleId] ?? null;
            },
            static function (string $skillCode) use ($skillPerms): ?array {
                return $skillPerms[$skillCode] ?? null;
            }
        );
    }

    private function graphOneRoleNode(int $roleId, string $nodeKey = 'n1'): array
    {
        return [
            'nodes' => [
                ['node_key' => $nodeKey, 'node_type' => 'role', 'role_id' => $roleId, 'label' => '节点甲'],
            ],
            'edges' => [],
        ];
    }

    /** @param list<array> $issues */
    private function errorsOf(array $issues): array
    {
        return array_values(array_filter($issues, static fn ($i) => ($i['level'] ?? '') === 'error'));
    }

    /** @param list<array> $issues */
    private function warningsOf(array $issues): array
    {
        return array_values(array_filter($issues, static fn ($i) => ($i['level'] ?? '') === 'warning'));
    }

    public function testHealthyRolePasses(): void
    {
        $gate = $this->gate([
            7 => [
                'skills' => ['filesystem.read', 'filesystem.write'],
                'permissions' => ['fs.read', 'fs.write:@workspace'],
                'status' => AgentRole::STATUS_ENABLED,
            ],
        ]);
        $issues = $gate->check($this->graphOneRoleNode(7), '/ws/proj');
        $this->assertSame([], $this->errorsOf($issues));
    }

    public function testMissingRoleIsError(): void
    {
        $gate = $this->gate([]);
        $issues = $gate->check($this->graphOneRoleNode(999), '/ws/proj');
        $errors = $this->errorsOf($issues);
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('不存在', $errors[0]['message']);
    }

    public function testDisabledRoleIsError(): void
    {
        $gate = $this->gate([
            7 => [
                'skills' => ['filesystem.write'],
                'permissions' => ['fs.write:@workspace'],
                'status' => AgentRole::STATUS_DISABLED,
            ],
        ]);
        $errors = $this->errorsOf($gate->check($this->graphOneRoleNode(7), '/ws/proj'));
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('停用', $errors[0]['message']);
    }

    public function testRoleWithNoSkillsIsError(): void
    {
        $gate = $this->gate([
            7 => ['skills' => [], 'permissions' => ['fs.write:@workspace'], 'status' => AgentRole::STATUS_ENABLED],
        ]);
        $errors = $this->errorsOf($gate->check($this->graphOneRoleNode(7), '/ws/proj'));
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('零可用技能', $errors[0]['message']);
    }

    public function testSkillWithZeroGrantIsError(): void
    {
        // 视频制作师标本：配了 filesystem.write 技能但 fs.write 零授权——
        // 工具连广告都不会出现，节点永远写不了任何东西
        $gate = $this->gate([
            7 => [
                'skills' => ['filesystem.write'],
                'permissions' => ['fs.read'],
                'status' => AgentRole::STATUS_ENABLED,
            ],
        ]);
        $errors = $this->errorsOf($gate->check($this->graphOneRoleNode(7), '/ws/proj'));
        $this->assertNotEmpty($errors);
        $found = false;
        foreach ($errors as $e) {
            if (str_contains((string)$e['message'], 'filesystem.write')) {
                $found = true;
            }
        }
        $this->assertTrue($found, 'error 必须点名零授权技能');
    }

    public function testFsWriteScopeNotCoveringWorkdirIsError(): void
    {
        // 有 fs.write 授权但 scope 全部不覆盖项目工作区——写入必撞 Permission denied
        $gate = $this->gate([
            7 => [
                'skills' => ['filesystem.write'],
                'permissions' => ['fs.write:/var/*'],
                'status' => AgentRole::STATUS_ENABLED,
            ],
        ]);
        $errors = $this->errorsOf($gate->check($this->graphOneRoleNode(7), '/ws/proj'));
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('fs.write', $errors[0]['message']);
    }

    public function testFsWriteAbsoluteScopeCoveringWorkdirPasses(): void
    {
        $gate = $this->gate([
            7 => [
                'skills' => ['filesystem.write'],
                'permissions' => ['fs.write:/ws/*'],
                'status' => AgentRole::STATUS_ENABLED,
            ],
        ]);
        $this->assertSame([], $this->errorsOf($gate->check($this->graphOneRoleNode(7), '/ws/proj')));
    }

    public function testFsWriteSymbolicScopePasses(): void
    {
        $gate = $this->gate([
            7 => [
                'skills' => ['filesystem.write'],
                'permissions' => ['fs.write:@workspace'],
                'status' => AgentRole::STATUS_ENABLED,
            ],
        ]);
        $this->assertSame([], $this->errorsOf($gate->check($this->graphOneRoleNode(7), '/ws/proj')));
    }

    public function testFsWriteBareGrantPasses(): void
    {
        $gate = $this->gate([
            7 => [
                'skills' => ['filesystem.write'],
                'permissions' => ['fs.write'],
                'status' => AgentRole::STATUS_ENABLED,
            ],
        ]);
        $this->assertSame([], $this->errorsOf($gate->check($this->graphOneRoleNode(7), '/ws/proj')));
    }

    public function testReadonlyRoleNotFalsePositived(): void
    {
        // 只读角色：没配 filesystem.write 技能 → 不产生 fs.write 覆盖 error
        $gate = $this->gate([
            7 => [
                'skills' => ['filesystem.read'],
                'permissions' => ['fs.read'],
                'status' => AgentRole::STATUS_ENABLED,
            ],
        ]);
        $this->assertSame([], $this->errorsOf($gate->check($this->graphOneRoleNode(7), '/ws/proj')));
    }

    public function testUnregisteredSkillIsWarningNotError(): void
    {
        $gate = $this->gate([
            7 => [
                'skills' => ['hallucinated.nonexist'],
                'permissions' => [],
                'status' => AgentRole::STATUS_ENABLED,
            ],
        ]);
        $issues = $gate->check($this->graphOneRoleNode(7), '/ws/proj');
        // 幻觉技能 → warning；但技能全不可用 → 零可用技能 error 仍在
        $this->assertNotEmpty($this->warningsOf($issues));
        $this->assertNotEmpty($this->errorsOf($issues));
    }

    public function testFixContainsActionableGrant(): void
    {
        // 修复指引必须给出可执行授权串——capability_blocked 清单的灵魂
        $gate = $this->gate([
            7 => [
                'skills' => ['filesystem.write'],
                'permissions' => ['fs.write:/var/*'],
                'status' => AgentRole::STATUS_ENABLED,
            ],
        ]);
        $errors = $this->errorsOf($gate->check($this->graphOneRoleNode(7), '/ws/proj'));
        $this->assertNotEmpty($errors);
        $fix = (string)($errors[0]['fix'] ?? '');
        $this->assertStringContainsString('fs.write:@workspace', $fix);
    }

    public function testNonRoleNodesSkipped(): void
    {
        $gate = $this->gate([]);
        $graph = [
            'nodes' => [
                ['node_key' => 'sub', 'node_type' => 'flow', 'flow_id' => 3],
            ],
            'edges' => [],
        ];
        $this->assertSame([], $gate->check($graph, '/ws/proj'));
    }

    public function testEmptyWorkdirSkipsCoverageAnalysis(): void
    {
        // 组织级流程（无项目工作区）：覆盖分析无从谈起，只留 canEverUse 级 error
        $gate = $this->gate([
            7 => [
                'skills' => ['filesystem.write'],
                'permissions' => ['fs.write:/var/*'],
                'status' => AgentRole::STATUS_ENABLED,
            ],
        ]);
        $this->assertSame([], $this->errorsOf($gate->check($this->graphOneRoleNode(7), '')));
    }
}
