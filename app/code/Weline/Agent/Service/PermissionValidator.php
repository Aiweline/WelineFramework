<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentRole;

/**
 * 权限验证器
 *
 * 验证角色是否有权限执行特定操作
 */
class PermissionValidator
{
    public function __construct(
        private readonly SkillPackageManager $skillManager,
    ) {}

    /**
     * 验证权限
     *
     * @param string $skillCode 技能代码
     * @param array $params 参数
     * @param AgentRole $role 角色
     * @return bool
     */
    public function validate(string $skillCode, array $params, AgentRole $role): bool
    {
        // 获取技能所需权限
        $skill = $this->skillManager->getSkill($skillCode);
        if (!$skill) {
            return false;
        }

        $requiredPermissions = $skill->getPermissionRequired();
        if (empty($requiredPermissions)) {
            return true; // 无权限要求
        }

        // 获取角色已授权的权限
        $grantedPermissions = $role->getPermissions();

        // 检查每个所需权限
        foreach ($requiredPermissions as $required) {
            if (!is_string($required) || trim($required) === '') {
                continue;
            }
            if (!$this->checkPermission($required, $params, $grantedPermissions)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 检查单个权限
     *
     * 权限格式：<type>.<action>[:<scope>]
     *   - '*'：全通配
     *   - 'fs.*' / 'fs.read'：无 scope，授权该 type（+action）全部操作
     *   - 'fs.read:/var/*'：限定 scope（fs=路径、http=host、shell=命令名、db=表名）
     *
     * @param string $required 所需权限（格式：<type>.<action>；action 部分防御性允许携带 :scope）
     * @param array $params 参数
     * @param array $granted 已授权权限（格式：['fs.read:/app/*', 'http.request:*', ...]）
     * @return bool
     */
    private function checkPermission(string $required, array $params, array $granted): bool
    {
        [$reqType, $reqAction, $reqScope] = $this->parsePermission($required);

        // 遍历已授权权限，支持通配符和精确匹配
        foreach ($granted as $grantedPerm) {
            if (!is_string($grantedPerm)) {
                continue;
            }
            $grantedPerm = trim($grantedPerm);
            if ($grantedPerm === '') {
                continue;
            }

            // 完全通配符
            if ($grantedPerm === '*') {
                return true;
            }

            [$grantedType, $grantedAction, $grantedScope] = $this->parsePermission($grantedPerm);

            // 类型不匹配（授权 type='*' 视为任意类型）
            if ($grantedType !== '*' && $grantedType !== $reqType) {
                continue;
            }

            // action 不匹配（授权 action='*' 视为该类型任意 action）
            if ($grantedAction !== '*' && $grantedAction !== $reqAction) {
                continue;
            }

            // 无 scope 的授权 → 该 type+action 全放行
            if ($grantedScope === null) {
                return true;
            }

            // 有 scope → 按类型对实际请求参数做范围匹配
            if ($this->matchScope($reqType, $grantedScope, $reqScope, $params)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 解析权限串 <type>.<action>[:<scope>]
     *
     * 首个 ':' 之后为 scope（scope 内允许再含 ':'，如路径/命令）；
     * 首个 '.' 之后为 action（action 内允许含 '.'）。
     *
     * @return array{0:string,1:string,2:?string} [type, action, scope]
     */
    private function parsePermission(string $permission): array
    {
        $permPart = $permission;
        $scope = null;

        $colonPos = strpos($permission, ':');
        if ($colonPos !== false) {
            $permPart = substr($permission, 0, $colonPos);
            $scope = substr($permission, $colonPos + 1);
            if ($scope === '') {
                $scope = null;
            }
        }

        $dotPos = strpos($permPart, '.');
        if ($dotPos === false) {
            return [$permPart, '', $scope];
        }

        return [
            substr($permPart, 0, $dotPos),
            substr($permPart, $dotPos + 1),
            $scope,
        ];
    }

    /**
     * 匹配授权 scope（仅在授权显式携带 :scope 时调用）
     *
     * @param string $type 权限类型（fs/http/shell/db/其他）
     * @param string $scope 授权方 scope
     * @param string|null $requiredScope 所需权限自带 scope（防御性解析，一般为 null）
     * @param array $params 工具调用参数
     */
    private function matchScope(string $type, string $scope, ?string $requiredScope, array $params): bool
    {
        // '*' scope：该 type+action 不限范围
        if ($scope === '*') {
            return true;
        }

        return match ($type) {
            'fs' => $this->matchFsScope($scope, $params),
            'http' => $this->matchHttpScope($scope, $params),
            'shell' => $this->matchShellScope($scope, $params),
            'db' => $this->matchDbScope($scope, $params),
            // 其它类型无参数约定：仅当所需权限同样声明 scope 时按模式匹配，否则无法验证 → 拒绝
            default => $this->matchPattern((string)($requiredScope ?? ''), $scope),
        };
    }

    /**
     * fs scope：路径模式
     *
     * 支持 '/var/*'（目录前缀）、'*.ext' 等通配与精确路径；
     * '/*' 后缀按路径段边界匹配，'/var/*' 命中 '/var' 及 '/var/' 下任意路径，
     * 但不命中 '/varfoo' 之类的前缀碰撞路径。
     */
    private function matchFsScope(string $scope, array $params): bool
    {
        $path = $params['path'] ?? '';
        if (!is_string($path) || $path === '') {
            return false;
        }

        $path = $this->normalizePath($path);
        $scope = $this->normalizePath($scope);

        if (str_ends_with($scope, '/*')) {
            $prefix = substr($scope, 0, -2);
            if ($prefix === '') {
                return true; // '/*'：任意路径
            }
            return $path === $prefix || str_starts_with($path, $prefix . '/');
        }

        return $this->matchPattern($path, $scope);
    }

    /**
     * http scope：host 模式
     *
     * 支持 '*.example.com'（主域与各级子域）、'example.com' 精确 host，
     * 以及其它含 '*' 的通配（按 matchPattern 兜底）。
     */
    private function matchHttpScope(string $scope, array $params): bool
    {
        $url = $params['url'] ?? '';
        if (!is_string($url) || $url === '') {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }

        $host = strtolower($host);
        $scope = strtolower(trim($scope));

        if (str_starts_with($scope, '*.')) {
            $domain = substr($scope, 2);
            if ($domain === '') {
                return false;
            }
            // '*.example.com'：主域 example.com 与任意子域均放行（段边界，notexample.com 不命中）
            return $host === $domain || str_ends_with($host, '.' . $domain);
        }

        if (str_contains($scope, '*')) {
            return $this->matchPattern($host, $scope);
        }

        return $host === $scope;
    }

    /**
     * shell scope：命令名/模式
     *
     * 对 params.command 首词做 matchPattern（支持 'git*' 前缀式通配）；
     * '/bin/ls -la' 这类带路径命令，scope 写命令名 'ls' 也能命中 basename。
     */
    private function matchShellScope(string $scope, array $params): bool
    {
        $command = $params['command'] ?? '';
        if (!is_string($command) || trim($command) === '') {
            return false;
        }

        $commandName = (string) (preg_split('/\s+/', trim($command))[0] ?? '');
        if ($commandName === '') {
            return false;
        }

        if ($this->matchPattern($commandName, $scope)) {
            return true;
        }

        $baseName = basename(str_replace('\\', '/', $commandName));
        return $baseName !== $commandName && $this->matchPattern($baseName, $scope);
    }

    /**
     * db scope：表名模式
     *
     * 从 SQL 提取首个表名（FROM/JOIN/INTO/UPDATE）后 matchPattern
     */
    private function matchDbScope(string $scope, array $params): bool
    {
        $sql = $params['sql'] ?? '';
        if (!is_string($sql) || trim($sql) === '') {
            return false;
        }

        preg_match('/\b(?:FROM|JOIN|INTO|UPDATE)\s+`?(\w+)`?/i', $sql, $matches);
        $table = $matches[1] ?? '';
        if ($table === '') {
            return false;
        }

        return $this->matchPattern($table, $scope);
    }

    /**
     * 匹配模式
     */
    private function matchPattern(string $value, string $pattern): bool
    {
        if ($pattern === '*') {
            return true;
        }

        // 简单通配符匹配：preg_quote 会把 '*' 转义为 '\*'，需按转义后的字面量替换，
        // 否则 '\*' 会被误替换成 '\.*'（字面点+量词），导致 'user*' 匹配不到 'users'
        if (str_contains($pattern, '*')) {
            $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/';
            return preg_match($regex, $value) === 1;
        }

        return $value === $pattern;
    }

    /**
     * 规范化路径
     */
    private function normalizePath(string $path): string
    {
        // 替换反斜杠为正斜杠
        $path = str_replace('\\', '/', $path);
        // 移除多余的斜杠
        $path = preg_replace('#/+#', '/', $path);
        return $path;
    }
}
