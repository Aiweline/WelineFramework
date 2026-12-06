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
                    'allowed_read_paths' => is_array($ws['allowed_read_paths'] ?? null) ? array_values($ws['allowed_read_paths']) : [],
                    'allowed_write_paths' => is_array($ws['allowed_write_paths'] ?? null) ? array_values($ws['allowed_write_paths']) : [],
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
     * @param array $extraAllowedRoots 额外授权根（BUG-153：allowed_read/write_paths
     *   白名单并入后的 cwd 放行清单）。cwd 是进程起点而非访问控制——读本无限制
     *   （seatbelt 仅 deny 敏感 home 子目录）、写由 seatbelt deny 墙 OS 级兜底，
     *   故 cwd 命中白名单即放行，与 FilesystemSkill 的白名单绕行同语义。
     *   此前一刀切拒绝使站柜 cwd（websites/<site>）必撞
     *   「cwd is outside the sandbox root」，21 例/周烧在注定失败的进程起点上。
     * @return array{cwd:?string,error:?string}
     */
    public static function resolveCwd(string $root, ?string $cwd, bool $sandboxOn, array $extraAllowedRoots = []): array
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
        if ($resolved === null && $sandboxOn && $extraAllowedRoots !== []) {
            // 沙盒内判定失败 → 白名单二次判定：命中则以 sandboxOff 语义规范化该路径
            // （canonicalize 同源，符号链接逃逸仍被最近存在祖先 realpath 拆穿——
            // isPathAllowedForRead 对 canonical 后的双方做前缀比较，伪路径无法命中）
            if (self::isPathAllowedForRead($cwd, $extraAllowedRoots)) {
                $resolved = self::resolvePath($rootReal, $cwd, false);
            }
        }
        if ($resolved === null) {
            // 拒绝文案给纠偏指引：模型拿到 bare 拒绝只会换 cwd 重试（实证同 session
            // 连试 home/框架根/站柜 5 连拒），指明「命令体内绝对路径不受 cwd 限制、
            // 读操作 seatbelt 本就放行」引导其放弃 cwd 执念
            return [
                'cwd' => null,
                'error' => $sandboxOn
                    ? "cwd 越出沙盒根 {$rootReal} 且不在白名单授权目录内。cwd 仅影响进程起点、不是访问控制——"
                      . "请省略 cwd（回落工作区根），命令体内用绝对路径操作目标文件；读取本就沙盒外放行，"
                      . "写入仅工作区与已授权目录可写。"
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
     *
     * @param array $extraWritePaths 额外授权写目录（BUG-153：allowed_write_paths
     *   站柜等）。仅修 cwd 放行不扩写墙是半修复——cwd 进站柜后 shell 重定向/
     *   ffmpeg 落盘仍被 OS 级 deny 哑拒，filesystem.write 能写而 shell 不能写
     *   的同白名单语义断层换了个面继续存在。
     */
    public static function wrapCommand(string $command, string $root, array $extraWritePaths = []): ?string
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
        $profile = self::seatbeltProfile(rtrim($rootReal, '/'), $extraWritePaths);
        return $exe . ' -p ' . escapeshellarg($profile) . ' /bin/bash -c ' . escapeshellarg($command);
    }

    /**
     * 生成 Seatbelt profile（语义对齐 OPS _seatbelt_profile，敏感目录追加禁写）
     *
     * @param array $extraWritePaths 额外授权写目录——canonicalize 后并入写白名单；
     *   敏感 home 子目录（.ssh/.aws/Keychains 等）的独立 deny 墙与写白名单正交，
     *   即使白名单误纳敏感路径仍被 deny 命中，纵深不削弱。
     */
    public static function seatbeltProfile(string $root, array $extraWritePaths = []): string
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

        // 允许写：工作区 + 系统临时区 + 额外授权写目录（对齐 OPS allowed_w）
        $allowedWrite = [$root, '/tmp', '/private/tmp', '/private/var/folders', '/dev'];
        foreach ($extraWritePaths as $extra) {
            $extra = trim((string)$extra);
            if ($extra === '') {
                continue;
            }
            $canonical = self::canonicalize(self::expandHome($extra));
            if ($canonical !== null && $canonical !== '/' && !in_array($canonical, $allowedWrite, true)) {
                $allowedWrite[] = $canonical;
            }
        }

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

    /* ---------------- 资料外部只读白名单 ---------------- */

    /** 判断路径是否位于显式资料只读白名单内。 */
    public static function isPathAllowedForRead(string $path, array $allowedReadPaths): bool
    {
        $canonical = self::canonicalize(self::expandHome($path));
        if ($canonical === null) {
            return false;
        }
        foreach ($allowedReadPaths as $allowed) {
            $allowed = trim((string)$allowed);
            if ($allowed === '') {
                continue;
            }
            $allowedCanonical = self::canonicalize(self::expandHome($allowed));
            if ($allowedCanonical === null) {
                continue;
            }
            if ($canonical === $allowedCanonical || self::isInsideRoot($allowedCanonical, $canonical)) {
                return true;
            }
        }
        return false;
    }

    /** 资料白名单只授权读类动作；写/删永远不得因资料引用而放行。 */
    public static function isWriteActionAllowedByMaterialWhitelist(string $action): bool
    {
        return in_array($action, ['read', 'list', 'exists'], true);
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
     * 纯词法规范化：折叠 . / ..，不触文件系统、不解析符号链接。
     * BUG-346（2026-12-03 R218）：exists/list 元数据探针需要词法层真相——
     * 符号链接逃逸（如 .venv/bin/python→homebrew 解释器）在 realpath 层
     * 被判越界，但「路径上的对象是否存在」的答案应为真。
     */
    public static function canonicalizeLexical(string $path): string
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
        return $abs;
    }

    /**
     * 纯词法路径解析：与 resolvePath 同入参语义，但只折叠 .. / 相对锚定，
     * 不做 realpath 符号链接解析。返回值词法位于 root 内，或 null
     * （root 不可达/词法越界）。BUG-346：供 FilesystemSkill 区分
     * 「词法越界」（真越界拒绝）与「符号链接逃逸」（词法在界内、
     * realpath 在界外——exists/list 元数据探针应放行报真相）。
     */
    public static function resolveLexicalPath(string $root, string $path): ?string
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

        $lexical = self::canonicalizeLexical($candidate);
        if (!self::isInsideRoot($rootReal, $lexical)) {
            return null;
        }
        return $lexical;
    }

    /**
     * 规范化为真实绝对路径：先词法折叠 . / ..，再对最近存在祖先取 realpath
     * （解析符号链接），尾部不存在段原样拼回。保证越界判定不受链接欺骗。
     */
    private static function canonicalize(string $path): ?string
    {
        $abs = self::canonicalizeLexical($path);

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
