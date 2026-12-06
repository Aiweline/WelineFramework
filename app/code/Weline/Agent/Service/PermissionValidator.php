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
     * @param string $workspaceRoot 工作区根（BUG-151：fs scope 匹配前相对路径
     *   需按执行层同一语义 resolve 到绝对路径，否则 records/raw/x.md 这类
     *   工作区内相对路径恒不匹配绝对 scope 授权，写操作被误杀）
     * @param array $extraGrants 会话级授权（审批「本会话授权」落地）：
     *   与角色授权合并判定，格式同 <type>.<action>[:<scope>]
     * @return bool
     */
    public function validate(string $skillCode, array $params, AgentRole $role, string $workspaceRoot = '', array $extraGrants = []): bool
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

        // 获取角色已授权的权限 + 会话级授权（审批落地通道）合并判定
        $grantedPermissions = array_merge($role->getPermissions(), $extraGrants);

        // 检查每个所需权限
        foreach ($requiredPermissions as $required) {
            if (!is_string($required) || trim($required) === '') {
                continue;
            }
            if (!$this->checkPermission($required, $params, $grantedPermissions, $workspaceRoot)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 静态可用性判定：角色对该技能是否「存在任何参数组合下可用」的权限。
     *
     * 与 validate() 的差异：不做参数级 scope 匹配，只比对 type.action 层面是否
     * 有任何授权覆盖（含通配）。用于工具广告过滤——角色永不可用的技能不应
     * 出现在 LLM 工具清单里（BUG-124：否则模型会反复调用然后吃 Permission
     * denied 死循环，production 实测单回合 214k prompt 烧在注定失败的调用上）。
     *
     * 授权带 scope（如 shell.execute:ls*）时保守判定为可用——存在参数使命中。
     *
     * @param array $extraGrants 会话级授权（审批「本会话授权」落地）：与角色授权合并
     */
    public function canEverUse(string $skillCode, AgentRole $role, array $extraGrants = []): bool
    {
        $skill = $this->skillManager->getSkill($skillCode);
        if (!$skill) {
            return false;
        }

        $requiredPermissions = $skill->getPermissionRequired();
        if (empty($requiredPermissions)) {
            return true;
        }

        $grantedPermissions = array_merge($role->getPermissions(), $extraGrants);

        foreach ($requiredPermissions as $required) {
            if (!is_string($required) || trim($required) === '') {
                continue;
            }
            if (!$this->hasAnyGrant($required, $grantedPermissions)) {
                return false;
            }
        }

        return true;
    }

    /**
     * type.action 层面是否存在任何授权（忽略 scope 差异，授权带任意 scope 视为覆盖）
     */
    private function hasAnyGrant(string $required, array $granted): bool
    {
        [$reqType, $reqAction] = $this->parsePermission($required);

        foreach ($granted as $grantedPerm) {
            if (!is_string($grantedPerm)) {
                continue;
            }
            $grantedPerm = trim($grantedPerm);
            if ($grantedPerm === '') {
                continue;
            }
            if ($grantedPerm === '*') {
                return true;
            }

            [$grantedType, $grantedAction] = $this->parsePermission($grantedPerm);
            if ($grantedType !== '*' && $grantedType !== $reqType) {
                continue;
            }
            if ($grantedAction !== '*' && $grantedAction !== $reqAction) {
                continue;
            }
            // type+action 命中即视为可用（scope 差异在执行期由 validate() 精确裁决）
            return true;
        }

        return false;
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
     * @param string $workspaceRoot 工作区根（BUG-151：fs 相对路径解析基准）
     * @return bool
     */
    private function checkPermission(string $required, array $params, array $granted, string $workspaceRoot = ''): bool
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
            if ($this->matchScope($reqType, $grantedScope, $reqScope, $params, $workspaceRoot)) {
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
     * @param string $workspaceRoot 工作区根（BUG-151：fs 相对路径解析基准）
     */
    private function matchScope(string $type, string $scope, ?string $requiredScope, array $params, string $workspaceRoot = ''): bool
    {
        // '*' scope：该 type+action 不限范围
        if ($scope === '*') {
            return true;
        }

        return match ($type) {
            'fs' => $this->matchFsScope($scope, $params, $workspaceRoot),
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
     *
     * BUG-151（2026-11-30）：相对路径先按工作区根 resolve——执行层
     * （FilesystemSkill）对相对路径的语义就是「相对工作区根」，校验层若不
     * 做同一 resolve，records/raw/x.md 这类合法工作区内写操作恒不匹配
     * 绝对路径 scope 授权被误杀（verbose denial 实证 records/raw/round-003.md）。
     */
    private function matchFsScope(string $scope, array $params, string $workspaceRoot = ''): bool
    {
        $path = $params['path'] ?? '';
        if (!is_string($path) || $path === '') {
            return false;
        }

        $path = $this->normalizePath($path);

        // @workspace 符号 scope（2026-12-01 立法）：权限是静态数据、项目工作区
        // 是动态的——「按绝对路径拼授权」永不可移植（种子 fs.read:/app/* 对
        // dev/agent-work/<project> 工作区数学上必死）。@workspace 执行期按本回合
        // workspaceRoot 解析为 <root>/* 语义；无 workspaceRoot 时永不命中
        // （fail-closed——宁可拒绝也不把符号塌缩成裸授权）。
        if ($scope === '@workspace') {
            if ($workspaceRoot === '') {
                return false;
            }
            $scope = rtrim($this->normalizePath($workspaceRoot), '/') . '/*';
        }
        $scope = $this->normalizePath($scope);

        // 相对路径按工作区根补齐为绝对路径（与执行层 resolve 语义一致）
        if ($workspaceRoot !== '' && !str_starts_with($path, '/')) {
            $path = rtrim($this->normalizePath($workspaceRoot), '/') . '/' . $path;
        }
        // 折叠 . 与 .. 段：与执行层 resolvePath 同语义——`a/../b` 应解析为 b
        // 再参与 scope 匹配；逃逸型（.. 越过根）自然失配由绝对前缀比较拒绝，
        // 与沙盒执行层的最终防线不冲突（执行层仍会二次拦截）。
        // 只对绝对路径折叠——无工作区上下文时的裸相对路径维持原失配语义。
        if (str_starts_with($path, '/') && (str_contains($path, '..') || str_contains($path, '/./') || str_ends_with($path, '/.'))) {
            $segments = [];
            foreach (explode('/', $path) as $seg) {
                if ($seg === '' || $seg === '.') {
                    continue;
                }
                if ($seg === '..') {
                    array_pop($segments);
                    continue;
                }
                $segments[] = $seg;
            }
            $path = '/' . implode('/', $segments);
        }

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

    /**
     * 计算缺失权限的最小授权串（权限审批卡的授权范围 + 无人值守修复指引共用）
     *
     * 规则：
     * - fs：工作区内路径 → 可移植符号授权 fs.<action>:@workspace；
     *   工作区外 → 目录/无扩展名按 <path>/*，文件（有扩展名）按 <dirname>/*
     *   （写场景目标可能尚不存在，父目录授权最实用）
     * - shell：命令首词 basename
     * - http：URL host
     * - db：SQL 首个表名
     * - 未知类型/参数无法解析 scope → 裸 <type>.<action>（最小可用形态）
     */
    public static function suggestGrant(string $required, array $params, string $workspaceRoot = ''): string
    {
        // 解析 type.action（与 parsePermission 同规则，静态场景独立实现避免实例化）
        $permPart = $required;
        $colonPos = strpos($required, ':');
        if ($colonPos !== false) {
            $permPart = substr($required, 0, $colonPos);
        }
        $dotPos = strpos($permPart, '.');
        $type = $dotPos === false ? $permPart : substr($permPart, 0, $dotPos);
        $action = $dotPos === false ? '' : substr($permPart, $dotPos + 1);
        $bare = $type . ($action !== '' ? '.' . $action : '');

        return match ($type) {
            'fs' => self::suggestFsGrant($bare, $params, $workspaceRoot),
            'shell' => self::suggestShellGrant($bare, $params),
            'http' => self::suggestHttpGrant($bare, $params),
            'db' => self::suggestDbGrant($bare, $params),
            default => $bare,
        };
    }

    private static function suggestFsGrant(string $bare, array $params, string $workspaceRoot): string
    {
        $path = trim((string)($params['path'] ?? ''));
        if ($path === '') {
            return $bare . ':@workspace';
        }
        $normalize = static fn (string $p): string => (string)preg_replace('#/+#', '/', str_replace('\\', '/', $p));

        // 工作区判定：相对路径必在工作区内（执行层 resolve 语义）；绝对路径前缀比较
        $root = trim($normalize($workspaceRoot), '/');
        $absPath = $normalize($path);
        if ($workspaceRoot !== '' && $root !== '') {
            $rooted = '/' . $root;
            $isRelative = !str_starts_with($path, '/') && !str_starts_with($path, '~');
            $effective = $isRelative ? $rooted . '/' . ltrim($absPath, '/') : $absPath;
            if ($effective === $rooted || str_starts_with($effective, $rooted . '/')) {
                return $bare . ':@workspace';
            }
        }
        if (!str_starts_with($absPath, '/')) {
            // 无工作区上下文的相对路径无法定位——给符号授权由执行期裁决
            return $bare . ':@workspace';
        }

        // 工作区外：存在且是目录/无扩展名按 <path>/*，文件按 <dirname>/*
        $isDir = is_dir($absPath);
        $base = basename($absPath);
        $looksFile = !$isDir && str_contains($base, '.') && !str_starts_with($base, '.');
        $dirScope = $isDir || !$looksFile ? $absPath : dirname($absPath);
        $dirScope = rtrim($dirScope, '/');
        if ($dirScope === '') {
            $dirScope = '/';
        }
        return $bare . ':' . $dirScope . '/*';
    }

    private static function suggestShellGrant(string $bare, array $params): string
    {
        $command = trim((string)($params['command'] ?? ''));
        if ($command === '') {
            return $bare;
        }
        $commandName = (string)(preg_split('/\s+/', $command)[0] ?? '');
        if ($commandName === '') {
            return $bare;
        }
        return $bare . ':' . basename(str_replace('\\', '/', $commandName));
    }

    private static function suggestHttpGrant(string $bare, array $params): string
    {
        $url = (string)($params['url'] ?? '');
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return $bare;
        }
        return $bare . ':' . strtolower($host);
    }

    private static function suggestDbGrant(string $bare, array $params): string
    {
        $sql = (string)($params['sql'] ?? '');
        if (trim($sql) === '') {
            return $bare;
        }
        preg_match('/\b(?:FROM|JOIN|INTO|UPDATE)\s+`?(\w+)`?/i', $sql, $matches);
        $table = $matches[1] ?? '';
        return $table !== '' ? $bare . ':' . $table : $bare;
    }
}
