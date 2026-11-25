<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentProject;
use Weline\Framework\Manager\ObjectManager;

/**
 * 项目级沙盒工作区解析
 *
 * 职责：
 * - resolve()：把「项目 workdir/sandbox」或「个人会话 metadata.sandbox」解析为统一 workspace
 * - 路径围栏：resolvePath/resolveCwd/canonicalize，沙盒开启时拒绝根目录外访问
 * - OS 级沙盒：wrapCommand/seatbeltProfile（macOS Seatbelt；非 Darwin 降级为仅路径围栏）
 *
 * 语义对齐 OPS src/OPS/sandbox.py：
 * - 项目会话：根目录 = AgentProject.workdir（空=回退框架根 BP），沙盒 = AgentProject.sandbox，
 *   成员会话不可自行切换（「衍生 Agent 根目录锁定」）。
 * - 个人会话：根目录 = BP，沙盒读会话 metadata.sandbox（缺省开；用户显式关闭=强力放开）。
 */
class ProjectWorkspaceService
{
    /** @var array<int, ?AgentProject> 请求级项目缓存（workdir/sandbox 同请求内不变） */
    private array $projectCache = [];

    /**
     * 解析本回合工作区
     *
     * @return array{root:string,sandbox:bool,workdir:string,project_id:int,source:string}
     */
    public function resolve(?AgentProject $project, ?AgentChatSession $session): array
    {
        // 会话绑定项目但未显式传 project 时，按 session.project_id 兜底加载
        if (($project === null || !$project->getId()) && $session !== null) {
            $sessionProjectId = $this->sessionProjectId($session);
            if ($sessionProjectId > 0) {
                $project = $this->loadProject($sessionProjectId);
            }
        }

        if ($project !== null && $project->getId()) {
            $workdir = trim((string)$project->getData(AgentProject::schema_fields_WORKDIR));
            return [
                'root' => $this->rootFromWorkdir($workdir),
                'sandbox' => (int)$project->getData(AgentProject::schema_fields_SANDBOX) !== 0,
                'workdir' => $workdir,
                'project_id' => (int)$project->getId(),
                'source' => 'project',
            ];
        }

        // 个人会话（含项目加载失败的兜底）：root=BP，sandbox 读会话 metadata，默认开
        $sandbox = true;
        if ($session !== null) {
            $meta = $session->getMetadata();
            if (is_array($meta) && array_key_exists('sandbox', $meta)) {
                $sandbox = $this->toBool($meta['sandbox']);
            }
        }

        return [
            'root' => $this->defaultRoot(),
            'sandbox' => $sandbox,
            'workdir' => '',
            'project_id' => 0,
            'source' => $session !== null ? 'session' : 'default',
        ];
    }

    /** 仅按会话解析（技能执行等无显式 project 的场景） */
    public function resolveForSession(AgentChatSession $session): array
    {
        return $this->resolve(null, $session);
    }

    /**
     * 从 SkillContext 取 workspace：优先引擎注入的 extra['workspace']，
     * 缺失时按会话兜底解析；解析失败时 fail-closed（root=BP + 沙盒开）。
     *
     * @return array{root:string,sandbox:bool,workdir:string,project_id:int,source:string}
     */
    public static function fromContext(SkillContext $context): array
    {
        $ws = $context->getExtra('workspace');
        if (is_array($ws)) {
            $root = (string)($ws['root'] ?? '');
            if ($root !== '') {
                return [
                    'root' => $root,
                    'sandbox' => array_key_exists('sandbox', $ws) ? self::toBoolStatic($ws['sandbox']) : true,
                    'workdir' => (string)($ws['workdir'] ?? ''),
                    'project_id' => (int)($ws['project_id'] ?? 0),
                    'source' => (string)($ws['source'] ?? 'context'),
                ];
            }
        }
        try {
            return ObjectManager::getInstance(self::class)->resolveForSession($context->getSession());
        } catch (\Throwable) {
            return self::fallbackWorkspace();
        }
    }

    /** 服务不可用时的兜底：围栏到框架根（fail-closed） */
    public static function fallbackWorkspace(): array
    {
        return [
            'root' => self::defaultRootStatic(),
            'sandbox' => true,
            'workdir' => '',
            'project_id' => 0,
            'source' => 'fallback',
        ];
    }

    /**
     * 路径围栏：把入参路径归一化为绝对规范路径。
     * - 相对路径一律以 root 为基准；
     * - sandboxOn=true 时结果必须位于 root 内（含符号链接解析），否则返回 null；
     * - sandboxOn=false 时根目录外路径放行（用户显式授权场景）。
     */
    public static function resolvePath(string $root, string $path, bool $sandboxOn): ?string
    {
        $rootReal = realpath($root);
        if ($rootReal === false) {
            return null;
        }
        $rootReal = rtrim($rootReal, '/');
        if ($rootReal === '') {
            $rootReal = '/';
        }

        $path = trim($path);
        if ($path === '') {
            return null;
        }
        $path = self::expandHome($path);

        // 模型常沿用 /workspace 前缀指代工作区根，统一映射回 root 相对路径
        if ($path === '/workspace') {
            $path = '';
        } elseif (str_starts_with($path, '/workspace/')) {
            $path = substr($path, strlen('/workspace/'));
        }
        if ($path === '') {
            return null;
        }

        $candidate = self::isAbsolutePath($path)
            ? $path
            : $rootReal . '/' . $path;

        $canonical = self::canonicalize($candidate);
        if ($canonical === null) {
            return null;
        }

        if ($sandboxOn && !self::isInsideRoot($rootReal, $canonical)) {
            return null;
        }

        return $canonical;
    }

    /**
     * shell cwd 解析：缺省回落 root；越界/非目录返回 error。
     *
     * @return array{cwd:?string,error:?string}
     */
    public static function resolveCwd(string $root, ?string $cwd, bool $sandboxOn): array
    {
        $rootReal = realpath($root);
        if ($rootReal === false) {
            return ['cwd' => null, 'error' => 'workspace root is not accessible: ' . $root];
        }
        $rootReal = rtrim($rootReal, '/');
        if ($rootReal === '') {
            $rootReal = '/';
        }

        if ($cwd === null || trim($cwd) === '') {
            return ['cwd' => $rootReal, 'error' => null];
        }

        $resolved = self::resolvePath($rootReal, $cwd, $sandboxOn);
        if ($resolved === null) {
            return [
                'cwd' => null,
                'error' => $sandboxOn
                    ? "cwd is outside the sandbox root: {$rootReal}"
                    : "cwd cannot be resolved: {$cwd}",
            ];
        }
        if (!is_dir($resolved)) {
            return ['cwd' => null, 'error' => "cwd is not a directory: {$resolved}"];
        }

        return ['cwd' => $resolved, 'error' => null];
    }

    /**
     * 严格校验 workdir（管理端写入用）：
     * 返回规范化绝对路径；空串表示清除（回退 BP）；null 表示非法。
     */
    public static function normalizeWorkdir(string $path): ?string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        $path = self::expandHome($path);
        if (!self::isAbsolutePath($path)) {
            return null;
        }
        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            return null;
        }
        return rtrim($real, '/');
    }

    /**
     * macOS Seatbelt 包裹：工作目录外禁写 + 敏感目录禁读写。
     * 不可用（非 Darwin / 无 sandbox-exec / root 不可解析）返回 null，由调用方降级。
     */
    public static function wrapCommand(string $command, string $root): ?string
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            return null;
        }
        $exe = '/usr/bin/sandbox-exec';
        if (!is_executable($exe)) {
            return null;
        }
        $rootReal = realpath($root);
        if ($rootReal === false) {
            return null;
        }
        $profile = self::seatbeltProfile(rtrim($rootReal, '/'));
        return $exe . ' -p ' . escapeshellarg($profile) . ' /bin/bash -c ' . escapeshellarg($command);
    }

    /** 生成 Seatbelt profile（语义对齐 OPS _seatbelt_profile，敏感目录追加禁写） */
    public static function seatbeltProfile(string $root): string
    {
        // 规范化根路径（/var → /private/var 等符号链接），保证 subpath 匹配真实路径
        $real = realpath($root);
        $root = is_string($real) && $real !== '' ? $real : $root;
        $root = rtrim($root, '/');
        if ($root === '') {
            $root = '/';
        }
        $home = self::expandHome('~');
        $homeReal = $home !== '' ? realpath($home) : false;
        $homeReal = is_string($homeReal) && $homeReal !== '' ? rtrim($homeReal, '/') : '';

        // 允许写：工作区 + 系统临时区（对齐 OPS allowed_w）
        $allowedWrite = [$root, '/tmp', '/private/tmp', '/private/var/folders', '/dev'];

        $lines = [
            '(version 1)',
            '(allow default)',
            '(deny file-write*',
            '  (require-all',
        ];
        foreach ($allowedWrite as $p) {
            $lines[] = '    (require-not (subpath ' . self::sbplString($p) . '))';
        }
        $lines[] = '  )';
        $lines[] = ')';

        // 敏感目录：home 下命中即禁读+禁写（require-all = home ∧ sensitive 子树）
        if ($homeReal !== '') {
            $sensitive = [
                $homeReal . '/.ssh',
                $homeReal . '/.aws',
                $homeReal . '/.gnupg',
                $homeReal . '/.kube',
                $homeReal . '/.docker',
                $homeReal . '/Library/Keychains',
            ];
            foreach ($sensitive as $sub) {
                $lines[] = '(deny file-read* file-write*';
                $lines[] = '  (require-all';
                $lines[] = '    (subpath ' . self::sbplString($homeReal) . ')';
                $lines[] = '    (subpath ' . self::sbplString($sub) . ')';
                $lines[] = '  )';
                $lines[] = ')';
            }
        }

        return implode("\n", $lines);
    }

    /* ---------------- 内部工具 ---------------- */

    private function sessionProjectId(AgentChatSession $session): int
    {
        try {
            return (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function loadProject(int $projectId): ?AgentProject
    {
        if (array_key_exists($projectId, $this->projectCache)) {
            return $this->projectCache[$projectId];
        }
        try {
            $prototype = ObjectManager::getInstance(AgentProject::class);
            $project = clone $prototype;
            $project->load($projectId);
            $loaded = $project->getId() ? $project : null;
        } catch (\Throwable) {
            $loaded = null;
        }
        $this->projectCache[$projectId] = $loaded;
        return $loaded;
    }

    /** workdir → root：合法目录取 realpath；空/非法回退 BP（沙盒仍生效） */
    private function rootFromWorkdir(string $workdir): string
    {
        if ($workdir !== '') {
            $expanded = self::expandHome($workdir);
            if (!self::isAbsolutePath($expanded)) {
                $expanded = self::defaultRootStatic() . '/' . $expanded;
            }
            $real = realpath($expanded);
            if ($real !== false && is_dir($real)) {
                $r = rtrim($real, '/');
                return $r === '' ? '/' : $r;
            }
        }
        return $this->defaultRoot();
    }

    private function defaultRoot(): string
    {
        return self::defaultRootStatic();
    }

    private static function defaultRootStatic(): string
    {
        $base = defined('BP') ? (string)BP : (getcwd() ?: '');
        $real = $base !== '' ? realpath($base) : false;
        if (is_string($real) && $real !== '') {
            $r = rtrim($real, '/');
            return $r === '' ? '/' : $r;
        }
        return $base !== '' ? rtrim($base, '/') : '/';
    }

    private function toBool(mixed $value): bool
    {
        return self::toBoolStatic($value);
    }

    private static function toBoolStatic(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            return !in_array(strtolower(trim($value)), ['', '0', 'false', 'off', 'no'], true);
        }
        return (bool)$value;
    }

    private static function expandHome(string $path): string
    {
        if ($path === '~') {
            return (string)(getenv('HOME') ?: '');
        }
        if (str_starts_with($path, '~/')) {
            $home = getenv('HOME');
            return is_string($home) && $home !== '' ? $home . substr($path, 1) : $path;
        }
        return $path;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;
    }

    /**
     * 规范化为真实绝对路径：先词法折叠 . / ..，再对最近存在祖先取 realpath
     * （解析符号链接），尾部不存在段原样拼回。保证越界判定不受链接欺骗。
     */
    private static function canonicalize(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        $isUnc = str_starts_with($path, '//');
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }
        $abs = '/' . implode('/', $parts);
        if ($isUnc && count($parts) > 0) {
            $abs = '//' . implode('/', $parts);
        }

        // 最近存在祖先 realpath + 尾部拼接
        $probe = $abs;
        $tail = [];
        $guard = 0;
        while ($probe !== '/' && $probe !== '' && !file_exists($probe) && $guard++ < 128) {
            $tail[] = basename($probe);
            $probe = dirname($probe);
        }
        $real = realpath($probe === '' ? '/' : $probe);
        if ($real === false) {
            return null;
        }
        $real = rtrim($real, '/');
        foreach (array_reverse($tail) as $seg) {
            $real .= '/' . $seg;
        }
        if ($real === '') {
            $real = '/';
        }
        return $real;
    }

    private static function isInsideRoot(string $rootReal, string $canonical): bool
    {
        if ($rootReal === '/') {
            return true;
        }
        return $canonical === $rootReal || str_starts_with($canonical, $rootReal . '/');
    }

    private static function sbplString(string $path): string
    {
        return '"' . addcslashes($path, "\"\\") . '"';
    }
}
