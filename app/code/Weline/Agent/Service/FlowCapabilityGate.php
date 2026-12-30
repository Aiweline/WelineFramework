<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

/**
 * 流程能力体检门（2026-12-01 立法）
 *
 * 背景：汉服爆款视频流程跑完零产出——节点角色权限配置病（fs.write scope
 * 不覆盖项目工作区/写权限缺失）在启动前零检测，节点运行时烧完 token 才撞
 * Permission denied 终局失败。技能与权限是两套独立数据，「配了技能没授权」
 * 「授权 scope 不覆盖工作区」这类配置病数学上必死，必须在启动前拦截。
 *
 * 与 FlowLintService 的分工：FlowLintService 是纯函数（结构+AI 语义），
 * 本门需要 DB（角色/技能注册表）故独立成服务。
 *
 * error 级判据全部是「数学上必死」（零可用技能/工具零授权/写入必拒），
 * 不是猜测——只读角色、无 fs 角色不产生 fs 覆盖 error，不误伤。
 */
class FlowCapabilityGate
{
    /**
     * @param callable|null $roleLoader 测试注入：fn(int $roleId): ?array{skills:array,permissions:array,status:string}
     * @param callable|null $skillPermissionResolver 测试注入：fn(string $code): ?array（null=未注册/停用）
     */
    public function __construct(
        private readonly mixed $roleLoader = null,
        private readonly mixed $skillPermissionResolver = null,
    ) {}

    /**
     * 按流程绑定项目解析工作区根（启动硬闸/预检/体检共用）：
     * 与执行层 ProjectWorkspaceService 同一 resolve 语义——workdir 空/非法回退
     * 框架根（节点运行时的真实根），不是空串跳过覆盖分析。组织级流程
     * （project_id=0）无项目工作区，返回空串（fs 覆盖分析无从谈起，跳过）。
     */
    public static function workdirRootForProjectId(int $projectId): string
    {
        if ($projectId <= 0) {
            return '';
        }
        try {
            $project = clone ObjectManager::getInstance(\Weline\Agent\Model\AgentProject::class);
            $project->clearData()->load($projectId);
            if (!$project->getId()) {
                return '';
            }
            $ws = ObjectManager::getInstance(ProjectWorkspaceService::class)->resolve($project, null);
            return (string)($ws['root'] ?? '');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param array{nodes?:array,edges?:array} $graph
     * @param string $workdirRoot 项目工作区绝对根（空=组织级流程，跳过 fs 覆盖分析）
     * @return list<array{level:string,node_key:string,role_id:int,skill:string,message:string,fix:string}>
     */
    public function check(array $graph, string $workdirRoot = ''): array
    {
        $issues = [];
        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        $workdirRoot = rtrim(str_replace('\\', '/', $workdirRoot), '/');

        foreach ($nodes as $i => $node) {
            if (!is_array($node) || (string)($node['node_type'] ?? 'role') !== 'role') {
                continue;
            }
            $roleId = (int)($node['role_id'] ?? 0);
            if ($roleId <= 0) {
                continue; // 未选角色由 structuralLint 管
            }
            $nodeKey = (string)($node['node_key'] ?? ('node_' . ($i + 1)));
            $label = trim((string)($node['label'] ?? '')) !== '' ? trim((string)$node['label']) : $nodeKey;

            $role = $this->loadRole($roleId);
            if ($role === null) {
                $issues[] = $this->issue('error', $nodeKey, $roleId, '', "节点「{$label}」绑定的角色 #{$roleId} 不存在——节点启动即失败", '在画布重新选择一个存在的角色');
                continue;
            }
            if ((string)($role['status'] ?? '') !== AgentRole::STATUS_ENABLED) {
                $issues[] = $this->issue('error', $nodeKey, $roleId, '', "节点「{$label}」的角色已停用——节点启动即失败", '在角色管理重新启用该角色，或换绑其他角色');
                continue;
            }

            $roleSkills = array_values(array_filter(array_map('strval', (array)($role['skills'] ?? []))));
            $nodeSkills = [];
            if (is_array($node['skill_codes'] ?? null)) {
                foreach ($node['skill_codes'] as $code) {
                    $c = strtolower(trim((string)$code));
                    if ($c !== '' && !in_array($c, $nodeSkills, true)) {
                        $nodeSkills[] = $c;
                    }
                }
            }
            // 节点显式 skill_codes → 覆盖角色清单做体检；空则沿用角色
            $skills = $nodeSkills !== [] ? $nodeSkills : $roleSkills;
            $permissions = array_values(array_filter(array_map('strval', (array)($role['permissions'] ?? []))));

            $usableCount = 0;
            foreach ($skills as $skillCode) {
                $required = $this->skillPermissions($skillCode);
                if ($required === null) {
                    $issues[] = $this->issue('warning', $nodeKey, $roleId, $skillCode,
                        "节点「{$label}」角色的技能 {$skillCode} 未在技能注册表登记或已停用——调用必报 Skill not found",
                        '用 role.manage 从角色技能清单移除该幻觉技能');
                    continue;
                }
                if ($required !== [] && !$this->hasAnyGrantForAny($required, $permissions)) {
                    $issues[] = $this->issue('error', $nodeKey, $roleId, $skillCode,
                        "节点「{$label}」角色的技能 {$skillCode} 没有任何权限授权（type.action 级零授权）——该工具对节点完全不可用，永远不会出现在它的工具清单里",
                        '用 role.manage save 给角色补授权（permissions 参数），或后台角色表单编辑权限');
                    continue;
                }
                $usableCount++;
            }

            if ($skills === [] || $usableCount === 0) {
                $fix = $nodeSkills !== []
                    ? '在画布节点「技能」里勾选可用技能，或清空节点技能覆盖以回退角色默认清单；并确认角色 permissions 覆盖这些技能'
                    : '用 role.manage save 给角色配置 skills（执行岗基线：org.route + todo.write + todo.read + filesystem.read + filesystem.write）并同步补 permissions 授权；也可在画布节点直接勾选技能覆盖';
                $issues[] = $this->issue('error', $nodeKey, $roleId, '',
                    "节点「{$label}」" . ($nodeSkills !== [] ? '节点技能覆盖' : '角色') . "零可用技能——节点拿不到任何工具，只能空谈空转",
                    $fix);
                continue;
            }

            // fs.write 覆盖分析：角色持写技能且授权都在工作区外 → 写入数学上必死
            // （2026-12-01 汉服爆款视频流程零产出标本：视频制作师写不出成片文件）
            if ($workdirRoot !== '' && in_array('filesystem.write', $skills, true)) {
                if (!$this->fsGrantCoversWorkdir($permissions, 'fs.write', $workdirRoot)) {
                    $issues[] = $this->issue('error', $nodeKey, $roleId, 'filesystem.write',
                        "节点「{$label}」角色的 fs.write 授权 scope 都不覆盖项目工作区 {$workdirRoot}——写入文件必撞 Permission denied，产出物永远落不了盘",
                        '用 role.manage save 给角色 permissions 加「fs.write:@workspace」（@workspace 执行期自动解析为本项目工作区，可移植）');
                }
            }
        }

        return $issues;
    }

    /** 是否存在 error 级问题（启动硬闸用） */
    public function hasErrors(array $issues): bool
    {
        foreach ($issues as $issue) {
            if (($issue['level'] ?? '') === 'error') {
                return true;
            }
        }
        return false;
    }

    /** 渲染为逐项修复清单文本（capability_blocked 拒绝文案） */
    public function renderFixList(array $issues): string
    {
        $lines = [];
        $n = 0;
        foreach ($issues as $issue) {
            if (($issue['level'] ?? '') !== 'error') {
                continue;
            }
            $n++;
            $fix = trim((string)($issue['fix'] ?? ''));
            $lines[] = $n . '. ' . (string)$issue['message'] . ($fix !== '' ? "\n   修复：" . $fix : '');
        }
        return implode("\n", $lines);
    }

    /** @return array{level:string,node_key:string,role_id:int,skill:string,message:string,fix:string} */
    private function issue(string $level, string $nodeKey, int $roleId, string $skill, string $message, string $fix): array
    {
        return [
            'level' => $level,
            'node_key' => $nodeKey,
            'role_id' => $roleId,
            'skill' => $skill,
            'message' => $message,
            'fix' => $fix,
        ];
    }

    /** @return array{skills:array,permissions:array,status:string}|null */
    private function loadRole(int $roleId): ?array
    {
        if (is_callable($this->roleLoader)) {
            return ($this->roleLoader)($roleId);
        }
        try {
            $role = clone ObjectManager::getInstance(AgentRole::class);
            $role->clearData()->load($roleId);
            if (!$role->getId()) {
                return null;
            }
            return [
                'skills' => $role->getSkills(),
                'permissions' => $role->getPermissions(),
                'status' => (string)$role->getData(AgentRole::schema_fields_STATUS),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 技能权限需求：null=未注册/已停用；[]=已注册无权限要求；非空数组=所需权限
     * @return list<string>|null
     */
    private function skillPermissions(string $skillCode): ?array
    {
        if (is_callable($this->skillPermissionResolver)) {
            $r = ($this->skillPermissionResolver)($skillCode);
            return is_array($r) ? array_values($r) : null;
        }
        try {
            $manager = ObjectManager::getInstance(SkillPackageManager::class);
            $skill = $manager->getSkill($skillCode);
            if (!$skill) {
                return null;
            }
            return array_values(array_filter(array_map('strval', $skill->getPermissionRequired())));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * type.action 级是否存在任何授权（与 PermissionValidator::hasAnyGrant 同口径，
     * 静态复制避免循环依赖——lint 层只需要判定不需要 scope 裁决）
     * @param list<string> $required
     * @param list<string> $granted
     */
    private function hasAnyGrantForAny(array $required, array $granted): bool
    {
        foreach ($required as $req) {
            if ($this->hasAnyGrant($req, $granted)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $granted */
    private function hasAnyGrant(string $required, array $granted): bool
    {
        [$reqType, $reqAction] = $this->parsePerm($required);
        foreach ($granted as $grant) {
            if ($grant === '*') {
                return true;
            }
            [$gType, $gAction] = $this->parsePerm($grant);
            if ($gType !== '*' && $gType !== $reqType) {
                continue;
            }
            if ($gAction !== '*' && $gAction !== $reqAction) {
                continue;
            }
            return true;
        }
        return false;
    }

    /**
     * fs.<action> 授权是否覆盖工作区（静态可判子集）：
     * - 裸授权（无 scope）/ '*' scope / fs.* / 全通配 '*' → 覆盖
     * - '@workspace' 符号 scope → 覆盖（执行期解析即本工作区）
     * - 绝对路径 scope：workdir 位于 scope 前缀内 → 覆盖
     * 其余（scope 在工作区外/无授权）→ 不覆盖
     *
     * @param list<string> $permissions
     */
    private function fsGrantCoversWorkdir(array $permissions, string $action, string $workdirRoot): bool
    {
        $workdirRoot = rtrim($workdirRoot, '/');
        if ($workdirRoot === '') {
            return true;
        }
        foreach ($permissions as $perm) {
            if ($perm === '*') {
                return true;
            }
            [$type, $act, $scope] = $this->parsePermFull($perm);
            // action 覆盖判定：精确 fs.write / fs.* 通配都算
            $coversAction = ($type === 'fs' && ($act === substr($action, 3) || $act === '*'))
                || ($type === '*' );
            if (!$coversAction) {
                continue;
            }
            if ($scope === null || $scope === '*' || $scope === '@workspace') {
                return true;
            }
            // 绝对路径 scope：<dir>/* 形态取前缀比较
            $scopeNorm = rtrim(str_replace('\\', '/', $scope), '/');
            $prefix = str_ends_with($scopeNorm, '/*') ? substr($scopeNorm, 0, -2) : $scopeNorm;
            if ($prefix === '' || $prefix === '/') {
                return true;
            }
            // workdir 在 scope 内（授权比工作区大）→ 覆盖
            if ($workdirRoot === $prefix || str_starts_with($workdirRoot . '/', $prefix . '/')) {
                return true;
            }
            // scope 在 workdir 内（授权是工作区子目录，如 <workdir>/output/*）→ 部分覆盖，
            // 节点至少能写该子目录——不算必死（产出位置可引导），按覆盖放行
            if (str_starts_with($prefix . '/', $workdirRoot . '/')) {
                return true;
            }
        }
        return false;
    }

    /** @return array{0:string,1:string} [type, action] */
    private function parsePerm(string $perm): array
    {
        [$type, $action] = $this->parsePermFull($perm);
        return [$type, $action];
    }

    /** @return array{0:string,1:string,2:?string} [type, action, scope] */
    private function parsePermFull(string $perm): array
    {
        $permPart = $perm;
        $scope = null;
        $colonPos = strpos($perm, ':');
        if ($colonPos !== false) {
            $permPart = substr($perm, 0, $colonPos);
            $scope = substr($perm, $colonPos + 1);
            if ($scope === '') {
                $scope = null;
            }
        }
        $dotPos = strpos($permPart, '.');
        if ($dotPos === false) {
            return [$permPart, '', $scope];
        }
        return [substr($permPart, 0, $dotPos), substr($permPart, $dotPos + 1), $scope];
    }
}
