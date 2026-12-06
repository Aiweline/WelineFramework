<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Agent\Service\PermissionValidator;
use Weline\Agent\Service\SkillPackageManager;

/**
 * PermissionValidator 契约测试
 *
 * 锁定文档化授权格式 <type>.<action>:<scope> 的语义：
 *   - Install.php 默认角色种子：['fs.read:/app/*','fs.read:/var/*','fs.write:/var/*','http.request:*']
 *   - RoleConfigAssistant 模板/inferPermissionsBySkills：'fs.read:/app/*','fs.write:/var/*',
 *     'shell.execute:*','http.request:*','db.read:*'
 *   - 技能 permission_required：['fs.read'],['fs.write'],['shell.execute'],['http.request'],['db.read']
 */
final class PermissionValidatorTest extends TestCase
{
    private const SKILL_CODE = 'test.skill';

    /**
     * @param list<string> $requiredPermissions
     * @param list<string> $grantedPermissions
     */
    private function validateWith(array $requiredPermissions, array $grantedPermissions, array $params, bool $skillExists = true): bool
    {
        // 每次调用重建 mock：同一测试方法内多次 validateOne 时，
        // PHPUnit 会保留首次 ->method() 配置，复用 setUp 的 mock 会串数据。
        $skillManager = $this->getMockBuilder(SkillPackageManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getSkill'])
            ->getMock();

        $skill = null;
        if ($skillExists) {
            $skill = $this->createMock(AgentSkill::class);
            $skill->method('getPermissionRequired')->willReturn($requiredPermissions);
        }

        $skillManager
            ->method('getSkill')
            ->with(self::SKILL_CODE)
            ->willReturn($skill);

        $role = $this->createMock(AgentRole::class);
        $role->method('getPermissions')->willReturn($grantedPermissions);

        $validator = new PermissionValidator($skillManager);

        return $validator->validate(self::SKILL_CODE, $params, $role);
    }

    private function validateOne(string $required, array $granted, array $params): bool
    {
        return $this->validateWith([$required], $granted, $params);
    }

    public function testDocumentedFsScopeFormatMatchesPathUnderScope(): void
    {
        // 文档格式 fs.read:/var/* 必须能授权 /var/tmp/x
        $this->assertTrue($this->validateOne(
            'fs.read',
            ['fs.read:/var/*'],
            ['path' => '/var/tmp/x']
        ));

        // 同一授权不应覆盖范围外路径
        $this->assertFalse($this->validateOne(
            'fs.read',
            ['fs.read:/var/*'],
            ['path' => '/etc/x']
        ));
    }

    public function testFsScopeStarGrantsAnyPath(): void
    {
        $this->assertTrue($this->validateOne(
            'fs.read',
            ['fs.read:*'],
            ['path' => '/anywhere/deep/file.txt']
        ));
    }

    public function testHttpScopeStarGrantsAnyUrl(): void
    {
        $this->assertTrue($this->validateOne(
            'http.request',
            ['http.request:*'],
            ['url' => 'https://anything.example.org/api']
        ));
    }

    public function testHttpScopeExactHostOnly(): void
    {
        $this->assertTrue($this->validateOne(
            'http.request',
            ['http.request:api.example.com'],
            ['url' => 'https://api.example.com/v1']
        ));

        $this->assertFalse($this->validateOne(
            'http.request',
            ['http.request:api.example.com'],
            ['url' => 'https://other.example.com/v1']
        ));

        // 精确 host 不应命中子域
        $this->assertFalse($this->validateOne(
            'http.request',
            ['http.request:api.example.com'],
            ['url' => 'https://sub.api.example.com/v1']
        ));
    }

    public function testHttpScopeWildcardSubdomain(): void
    {
        $this->assertTrue($this->validateOne(
            'http.request',
            ['http.request:*.example.com'],
            ['url' => 'https://api.example.com/v1']
        ));

        // 段边界：notexample.com 不得命中 *.example.com
        $this->assertFalse($this->validateOne(
            'http.request',
            ['http.request:*.example.com'],
            ['url' => 'https://notexample.com/v1']
        ));

        $this->assertFalse($this->validateOne(
            'http.request',
            ['http.request:*.example.com'],
            ['url' => 'https://example.com.evil.org/v1']
        ));
    }

    public function testShellScopeMatchesCommandName(): void
    {
        $this->assertTrue($this->validateOne(
            'shell.execute',
            ['shell.execute:ls'],
            ['command' => 'ls -la /var']
        ));

        $this->assertFalse($this->validateOne(
            'shell.execute',
            ['shell.execute:ls'],
            ['command' => 'rm -rf /']
        ));
    }

    public function testShellScopeStarGrantsAnyCommand(): void
    {
        $this->assertTrue($this->validateOne(
            'shell.execute',
            ['shell.execute:*'],
            ['command' => 'rm -rf /tmp/x']
        ));
    }

    public function testDbScopeMatchesTableName(): void
    {
        $this->assertTrue($this->validateOne(
            'db.read',
            ['db.read:users'],
            ['sql' => 'SELECT * FROM users WHERE id = 1']
        ));

        $this->assertFalse($this->validateOne(
            'db.read',
            ['db.read:users'],
            ['sql' => 'SELECT * FROM posts']
        ));

        $this->assertTrue($this->validateOne(
            'db.read',
            ['db.read:user*'],
            ['sql' => 'SELECT * FROM users']
        ));
    }

    public function testActionIsolationBetweenReadAndWrite(): void
    {
        // fs.write:/var/* 不得授予 fs.read
        $this->assertFalse($this->validateOne(
            'fs.read',
            ['fs.write:/var/*'],
            ['path' => '/var/tmp/x']
        ));

        // 反向同样成立
        $this->assertFalse($this->validateOne(
            'fs.write',
            ['fs.read:/var/*'],
            ['path' => '/var/tmp/x']
        ));

        // fs.* 类型通配覆盖全部 fs action
        $this->assertTrue($this->validateOne(
            'fs.write',
            ['fs.*'],
            ['path' => '/var/tmp/x']
        ));
    }

    public function testFullWildcardStar(): void
    {
        foreach (['fs.read', 'fs.write', 'shell.execute', 'http.request', 'db.read'] as $required) {
            $params = match ($required) {
                'fs.read', 'fs.write' => ['path' => '/x'],
                'shell.execute' => ['command' => 'ls'],
                'http.request' => ['url' => 'https://a.b/c'],
                'db.read' => ['sql' => 'SELECT 1'],
                default => [],
            };
            $this->assertTrue(
                $this->validateOne($required, ['*'], $params),
                "granted '*' should allow {$required}"
            );
        }
    }

    public function testWrongTypeScopeDoesNotGrant(): void
    {
        // db.read:* 不得授予 fs.read
        $this->assertFalse($this->validateOne(
            'fs.read',
            ['db.read:*'],
            ['path' => '/var/tmp/x']
        ));

        // fs.read:* 不得授予 http.request
        $this->assertFalse($this->validateOne(
            'http.request',
            ['fs.read:*'],
            ['url' => 'https://example.com']
        ));
    }

    public function testScopedGrantDoesNotLeakOutsideScope(): void
    {
        $this->assertFalse($this->validateOne(
            'fs.read',
            ['fs.read:/app/*'],
            ['path' => '/var/tmp/x']
        ));

        $this->assertFalse($this->validateOne(
            'http.request',
            ['http.request:api.example.com'],
            ['url' => 'https://evil.example.net']
        ));
    }

    public function testNoScopeGrantAllowsWholeTypeAction(): void
    {
        // 无 scope 的 fs.read 全放行（保持既有行为）
        $this->assertTrue($this->validateOne(
            'fs.read',
            ['fs.read'],
            ['path' => '/any/deep/path']
        ));
    }

    public function testRequiredPermissionWithDefensiveScopeStillParsesAction(): void
    {
        // required 自带 :scope 时 action 提取不得被 ':' 污染
        $this->assertTrue($this->validateOne(
            'fs.read:/var/*',
            ['fs.read'],
            ['path' => '/var/tmp/x']
        ));

        $this->assertFalse($this->validateOne(
            'fs.read:/var/*',
            ['fs.write:/var/*'],
            ['path' => '/var/tmp/x']
        ));
    }

    public function testValidateReturnsFalseWhenSkillMissing(): void
    {
        $this->assertFalse($this->validateWith(
            ['fs.read'],
            ['*'],
            ['path' => '/x'],
            skillExists: false
        ));
    }

    public function testValidateAllowsSkillWithoutPermissionRequirement(): void
    {
        $this->assertTrue($this->validateWith([], [], []));
    }

    public function testMultipleRequiredPermissionsAllMustPass(): void
    {
        // 技能需要 fs.read + http.request，角色只授了 fs.read → 拒绝
        $this->assertFalse($this->validateWith(
            ['fs.read', 'http.request'],
            ['fs.read:*'],
            ['path' => '/x', 'url' => 'https://example.com']
        ));

        // 两者都授予 → 通过
        $this->assertTrue($this->validateWith(
            ['fs.read', 'http.request'],
            ['fs.read:*', 'http.request:*'],
            ['path' => '/x', 'url' => 'https://example.com']
        ));
    }

    /**
     * 文档化授权格式契约：Install.php 默认角色种子 + RoleConfigAssistant
     * 模板/inferPermissionsBySkills 产出的全部 granted 形态，
     * 对各自对应的技能 required + 代表性 params 必须放行；
     * scope 外样本必须拒绝。
     *
     * @return iterable<string, array{0:string,1:string,2:array<string,mixed>,3:bool}>
     *         [grantedPermission, requiredPermission, params, expected]
     */
    public static function documentedGrantProvider(): iterable
    {
        // Install.php createDefaultRole() 的 permissions 种子
        yield 'install fs.read:/app/* in scope' => ['fs.read:/app/*', 'fs.read', ['path' => '/app/index.php'], true];
        yield 'install fs.read:/app/* out of scope' => ['fs.read:/app/*', 'fs.read', ['path' => '/root/x'], false];
        yield 'install fs.read:/var/* in scope' => ['fs.read:/var/*', 'fs.read', ['path' => '/var/tmp/x'], true];
        yield 'install fs.read:/var/* out of scope' => ['fs.read:/var/*', 'fs.read', ['path' => '/app/x'], false];
        yield 'install fs.write:/var/* grants write' => ['fs.write:/var/*', 'fs.write', ['path' => '/var/tmp/x'], true];
        yield 'install fs.write:/var/* denies read' => ['fs.write:/var/*', 'fs.read', ['path' => '/var/tmp/x'], false];
        yield 'install http.request:* any host' => ['http.request:*', 'http.request', ['url' => 'https://a.b.c/d'], true];

        // RoleConfigAssistant 模板（general_assistant/ops/it_ops/seo 等）与 inferPermissionsBySkills
        yield 'template shell.execute:*' => ['shell.execute:*', 'shell.execute', ['command' => 'tail -f /var/log/x'], true];
        yield 'template db.read:*' => ['db.read:*', 'db.read', ['sql' => 'SELECT * FROM weline_agent_role'], true];
        yield 'template fs.read:/app/*' => ['fs.read:/app/*', 'fs.read', ['path' => '/app/code/X.php'], true];
        yield 'template fs.write:/var/*' => ['fs.write:/var/*', 'fs.write', ['path' => '/var/tmp/y'], true];

        // 其它文档化/通配形态
        yield 'fs.read:* any path' => ['fs.read:*', 'fs.read', ['path' => '/etc/hosts'], true];
        yield 'fs.read bare allows all' => ['fs.read', 'fs.read', ['path' => '/etc/hosts'], true];
        yield 'fs.* covers fs.write' => ['fs.*', 'fs.write', ['path' => '/var/tmp/x'], true];
        yield 'http.request:*.example.com subdomain' => ['http.request:*.example.com', 'http.request', ['url' => 'https://v1.example.com'], true];
        yield 'shell.execute:ls prefix args' => ['shell.execute:ls', 'shell.execute', ['command' => 'ls -la'], true];
        yield 'shell.execute:ls rejects rm' => ['shell.execute:ls', 'shell.execute', ['command' => 'rm -rf /'], false];
        yield 'db.read:agent_* glob' => ['db.read:agent_*', 'db.read', ['sql' => 'SELECT * FROM agent_role'], true];
        yield 'star grants db.read' => ['*', 'db.read', ['sql' => 'SELECT * FROM t'], true];
        yield 'type scope rejects other type' => ['db.read:*', 'fs.read', ['path' => '/x'], false];
    }

    #[DataProvider('documentedGrantProvider')]
    public function testDocumentedGrantFormats(string $granted, string $required, array $params, bool $expected): void
    {
        $this->assertSame(
            $expected,
            $this->validateOne($required, [$granted], $params),
            "granted={$granted} required={$required} params=" . json_encode($params)
        );
    }

    /* ---------- canEverUse：工具广告过滤的静态可用性判定（BUG-124） ---------- */

    private function canEverUseWith(array $requiredPermissions, array $grantedPermissions): bool
    {
        $skillManager = $this->getMockBuilder(SkillPackageManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getSkill'])
            ->getMock();

        $skill = $this->createMock(AgentSkill::class);
        $skill->method('getPermissionRequired')->willReturn($requiredPermissions);
        $skillManager->method('getSkill')->willReturn($skill);

        $role = $this->createMock(AgentRole::class);
        $role->method('getPermissions')->willReturn($grantedPermissions);

        return (new PermissionValidator($skillManager))->canEverUse(self::SKILL_CODE, $role);
    }

    public function testCanEverUseRejectsZeroGrantMismatch(): void
    {
        // BUG-124 核心场景：general 角色 skills 广告 shell.execute 但 permissions 无任何 shell 授权
        $this->assertFalse($this->canEverUseWith(
            ['shell.execute'],
            ['fs.read:/app/*', 'fs.write:/var/*', 'http.request:*']
        ));
    }

    public function testCanEverUseAllowsScopedGrant(): void
    {
        // 授权带 scope（窄授权）时保守判定可用——存在参数使命中，执行期 validate 精确裁决
        $this->assertTrue($this->canEverUseWith(
            ['shell.execute'],
            ['shell.execute:ls*']
        ));
        $this->assertTrue($this->canEverUseWith(
            ['fs.write'],
            ['fs.write:/var/*']
        ));
    }

    public function testCanEverUseWildcardAndExactForms(): void
    {
        $this->assertTrue($this->canEverUseWith(['shell.execute'], ['*']));
        $this->assertTrue($this->canEverUseWith(['shell.execute'], ['shell.execute']));
        $this->assertTrue($this->canEverUseWith(['shell.execute'], ['shell.*']));
        $this->assertTrue($this->canEverUseWith(['shell.execute'], ['shell.execute:*']));
        // 类型不匹配不命中
        $this->assertFalse($this->canEverUseWith(['shell.execute'], ['fs.*']));
        // action 不匹配不命中
        $this->assertFalse($this->canEverUseWith(['shell.execute'], ['shell.read']));
    }

    public function testCanEverUseEmptyRequiredAlwaysUsable(): void
    {
        $this->assertTrue($this->canEverUseWith([], []));
        $this->assertTrue($this->canEverUseWith([], ['fs.read']));
    }

    public function testCanEverUseMultiRequiredAllMustPass(): void
    {
        $this->assertFalse($this->canEverUseWith(
            ['fs.read', 'db.read'],
            ['fs.read:/var/*']
        ));
        $this->assertTrue($this->canEverUseWith(
            ['fs.read', 'db.read'],
            ['fs.read:/var/*', 'db.read:*']
        ));
    }

    /* ---------- extraGrants：会话级授权合并（审批「本会话授权」落地通道） ---------- */

    private function validateWithExtra(array $requiredPermissions, array $grantedPermissions, array $params, array $extraGrants, string $workspaceRoot = ''): bool
    {
        $skillManager = $this->getMockBuilder(SkillPackageManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getSkill'])
            ->getMock();
        $skill = $this->createMock(AgentSkill::class);
        $skill->method('getPermissionRequired')->willReturn($requiredPermissions);
        $skillManager->method('getSkill')->willReturn($skill);
        $role = $this->createMock(AgentRole::class);
        $role->method('getPermissions')->willReturn($grantedPermissions);
        return (new PermissionValidator($skillManager))->validate(self::SKILL_CODE, $params, $role, $workspaceRoot, $extraGrants);
    }

    public function testExtraGrantsMergeIntoValidate(): void
    {
        // 角色本身无授权，会话级 extraGrants 放行
        $this->assertTrue($this->validateWithExtra(
            ['fs.read'],
            [],
            ['path' => '/any/file.txt'],
            ['fs.read']
        ));
        // 角色无授权、extraGrants 也没有 → 仍拒绝
        $this->assertFalse($this->validateWithExtra(
            ['fs.read'],
            [],
            ['path' => '/any/file.txt'],
            []
        ));
        // scope 级：extraGrants 带 scope 精确裁决
        $this->assertTrue($this->validateWithExtra(
            ['fs.write'],
            [],
            ['path' => '/ws/out/a.md'],
            ['fs.write:/ws/*'],
            '/ws'
        ));
        $this->assertFalse($this->validateWithExtra(
            ['fs.write'],
            [],
            ['path' => '/other/a.md'],
            ['fs.write:/ws/*'],
            '/ws'
        ));
    }

    public function testCanEverUseMergesExtraGrants(): void
    {
        $skillManager = $this->getMockBuilder(SkillPackageManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getSkill'])
            ->getMock();
        $skill = $this->createMock(AgentSkill::class);
        $skill->method('getPermissionRequired')->willReturn(['shell.execute']);
        $skillManager->method('getSkill')->willReturn($skill);
        $role = $this->createMock(AgentRole::class);
        $role->method('getPermissions')->willReturn([]);
        $validator = new PermissionValidator($skillManager);
        // 角色零授权 → false；合并会话授权 → true
        $this->assertFalse($validator->canEverUse(self::SKILL_CODE, $role));
        $this->assertTrue($validator->canEverUse(self::SKILL_CODE, $role, ['shell.execute:php*']));
    }

    /* ---------- @workspace 符号 scope：可移植工作区授权 ---------- */

    public function testWorkspaceSymbolicScopeMatchesInsideRoot(): void
    {
        // fs.write:@workspace 命中工作区根内文件
        $this->assertTrue($this->validateWithExtra(
            ['fs.write'],
            [],
            ['path' => 'records/out.md'],
            ['fs.write:@workspace'],
            '/ws'
        ));
        // 命中根本身（list 根目录场景）
        $this->assertTrue($this->validateWithExtra(
            ['fs.read'],
            [],
            ['path' => '/ws'],
            ['fs.read:@workspace'],
            '/ws'
        ));
        // 根外路径不命中（fail-closed）
        $this->assertFalse($this->validateWithExtra(
            ['fs.write'],
            [],
            ['path' => '/etc/passwd'],
            ['fs.write:@workspace'],
            '/ws'
        ));
    }

    public function testWorkspaceSymbolicScopeFailsClosedWithoutRoot(): void
    {
        // 无 workspaceRoot 时 @workspace 永不命中
        $this->assertFalse($this->validateWithExtra(
            ['fs.write'],
            [],
            ['path' => '/ws/records/out.md'],
            ['fs.write:@workspace'],
            ''
        ));
    }

    /* ---------- suggestGrant：最小授权串计算 ---------- */

    public function testSuggestGrantFsInsideWorkspaceUsesSymbolicScope(): void
    {
        // 工作区内路径 → 可移植符号授权
        $this->assertSame(
            'fs.write:@workspace',
            PermissionValidator::suggestGrant('fs.write', ['path' => 'records/out.md'], '/ws')
        );
        $this->assertSame(
            'fs.read:@workspace',
            PermissionValidator::suggestGrant('fs.read', ['path' => '/ws/data/x.json'], '/ws')
        );
        // 根本身也在工作区内
        $this->assertSame(
            'fs.read:@workspace',
            PermissionValidator::suggestGrant('fs.read', ['path' => '/ws'], '/ws')
        );
    }

    public function testSuggestGrantFsOutsideWorkspaceUsesDirScope(): void
    {
        // 工作区外文件 → 父目录授权（写场景目标可能尚不存在，按父目录最实用）
        $this->assertSame(
            'fs.write:/var/tmp/*',
            PermissionValidator::suggestGrant('fs.write', ['path' => '/var/tmp/out.md'], '/ws')
        );
        // 目录路径 → 自身前缀授权
        $this->assertSame(
            'fs.read:/var/data/*',
            PermissionValidator::suggestGrant('fs.read', ['path' => '/var/data'], '/ws')
        );
    }

    public function testSuggestGrantShellHttpDb(): void
    {
        $this->assertSame(
            'shell.execute:ls',
            PermissionValidator::suggestGrant('shell.execute', ['command' => 'ls -la /tmp'], '/ws')
        );
        $this->assertSame(
            'shell.execute:php',
            PermissionValidator::suggestGrant('shell.execute', ['command' => '/usr/bin/php bin/w'], '/ws')
        );
        $this->assertSame(
            'http.request:api.example.com',
            PermissionValidator::suggestGrant('http.request', ['url' => 'https://api.example.com/v1/x'], '/ws')
        );
        $this->assertSame(
            'db.read:users',
            PermissionValidator::suggestGrant('db.read', ['sql' => 'SELECT * FROM users'], '/ws')
        );
    }

    public function testSuggestGrantUnknownTypeReturnsBare(): void
    {
        // 未知类型无法计算 scope → 裸授权串（最小可用形态）
        $this->assertSame(
            'custom.action',
            PermissionValidator::suggestGrant('custom.action', [], '/ws')
        );
    }
}
