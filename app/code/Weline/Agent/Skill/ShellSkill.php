<?php
declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Service\ProjectWorkspaceService;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\Framework\System\Process\Processer;

/**
 * Shell 命令执行技能
 *
 * 安全地执行 Shell 命令
 */
class ShellSkill implements SkillInterface
{
    /**
     * 允许的命令白名单
     *
     * 定位声明（BUG-149，2026-11-30）：本白名单是「劝护栏」非安全边界——
     * bash/sh 在列意味着任意命令本就可经 bash -c 执行，真安全边界是
     * Seatbelt 沙盒+cwd 校验+dangerousPatterns。护栏价值在于挡住「注定失败
     * 的调用」少烧迭代，故收录标准=模型高频惯用的无副作用/常规副作用命令，
     * 7 天失败画像实证驱动增补（cd 28 例/curl 11/for 8/sleep 3/rg 2……）。
     */
    private const DEFAULT_WHITELIST = [
        'ls', 'dir', 'pwd', 'whoami', 'date', 'echo', 'cat', 'head', 'tail',
        'grep', 'find', 'wc', 'sort', 'uniq', 'cut', 'tr',
        'git', 'npm', 'node', 'php', 'composer',
        // 媒体生产工具链（2026-11-26 汉服爆款视频生产线实测卡死：视频岗 ffmpeg 被白名单拒，
        // getWhitelist 配置化 TODO 从未实现——先补媒体刚需命令，配置化仍待做）
        'ffmpeg', 'ffprobe', 'ffplay', 'convert', 'magick', 'identify',
        'mkdir', 'cp', 'mv', 'touch', 'which', 'test', 'stat', 'file', 'du', 'df',
        'python3', 'python', 'pip3', 'pip', 'sed', 'awk', 'xargs', 'basename', 'dirname', 'realpath',
        // 脚本执行器与 JSON 查询（生产型节点写脚本执行的惯用路径——OPS 运营规程要求 bash/sh 与 php/python 同口径）
        'bash', 'sh', 'jq', 'diff', 'md5',
        // BUG-149（2026-11-30 画像实证增补）：shell 内建与高频无害惯用——
        // cd 是目录导航零副作用（28 例/周误杀居首）；for/while/if/export/unset
        // 是 bash 流程关键字非外部命令；curl/wget 是 HTTP 刚需（http.request 技能
        // 覆盖不了的流式/分块场景）；sleep 是轮询节奏；rg/printf/tee/tar/zsh/
        // fc-list/mdfind/env 均为观测无副作用或常规用途命令
        'cd', 'for', 'while', 'if', 'export', 'unset', 'source',
        'curl', 'wget', 'sleep', 'rg', 'printf', 'tee', 'tar', 'zsh',
        'fc-list', 'mdfind', 'env', 'true', 'false', 'ln', 'readlink',
        // BUG-249（2026-12-01 R139）：nohup 后台化是生产管线惯用法——sess2689
        // n3 渲染节点 nohup python3 video_pipeline.py 被拒后虽即时改同步执行
        // （未螺旋），但每次拒绝白烧一迭代；nohup 本身无副作用（仅脱离终端
        // 信号），收录门槛与 sleep/tee 同档。pgrep 是进程轮询惯用（生产实证
        // 模型自造 pgrep+sleep 轮询循环——放行免误杀）。
        'nohup', 'pgrep',
        // BUG-372（2026-12-04 R262）：ego-browser 裸命令白名单缺口——生产线
        // n5 playbook 指令「浏览器只用 ego lite(ego-browser CLI)」，角色照令直跑
        // 裸命令必被拒（12-03 16:58/17:08 各烧 1 迭代）。bash 本就在白名单
        // （bash -lc 'ego-browser …' 等价能力本就可达），拒裸命令只是烧迭代
        // 剧院非真实防线；该二进制系本机受控安装，收录门槛与 nohup/pgrep 同档。
        'ego-browser',
    ];

    public function getCode(): string
    {
        return 'shell.execute';
    }

    public function getName(): string
    {
        return __('Shell 命令执行');
    }

    public function getDescription(): string
    {
        return __('执行 Shell 命令（受白名单限制）');
    }

    public function getCategory(): string
    {
        return 'shell';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'command' => [
                    'type' => 'string',
                    // BUG-249：白名单知识前置——schema 是唯一模型必读面，拒绝后才教学
                    // 意味着每个新会话至少白烧一次注定失败的调用（sess2667 安装链 6 连
                    // 试错实证）。前置一句话纪律：覆盖安装链全灭面+常见等价物指路。
                    // 不放完整名单（schema 体积经济学 BUG-147 教训）——拒绝消息里才有。
                    'description' => __('要执行的命令。注意：命令受白名单约束，依赖安装/系统管理类命令（apt/brew/xcode-select/全局 pip 安装/sudo）一律被拒且重试无意义——装包用 python3 -m pip --user，系统工具若缺失应向用户报告而非尝试安装'),
                ],
                'timeout' => [
                    'type' => 'integer',
                    'default' => 30,
                    'description' => __('超时时间（秒）'),
                ],
                'cwd' => [
                    'type' => 'string',
                    'description' => __('工作目录'),
                ],
            ],
            'required' => ['command'],
        ];
    }

    public function getPermissionRequired(): array
    {
        return ['shell.execute'];
    }

    public function execute(array $params, SkillContext $context): SkillResult
    {
        $command = $params['command'] ?? '';
        // BUG-149 配套：timeout 入站即宽收强转——模型常把超时填成字符串
        // "30" 或小数 30.5（schema integer 提示挡不住弱模型），直接透传会
        // 在 executeCommand(int) 类型墙炸 TypeError 白烧一轮（7 天 6 例实证）。
        // BUG-162 同族千年虫语义（2026-11-30）：>600 的值按毫秒折算——模型毫秒
        // 直觉根深蒂固，30000（意为 30s）不折算会被下游钳到 600s 静默错误语义。
        $timeoutRaw = $params['timeout'] ?? 30;
        $timeout = is_numeric($timeoutRaw) ? (int)(float)$timeoutRaw : 30;
        if ($timeout > 600) {
            $timeout = (int)round($timeout / 1000);
        }
        $cwd = $params['cwd'] ?? null;

        if (empty($command)) {
            return SkillResult::error('Command is required');
        }

        // 安全检查
        $securityCheck = $this->checkCommandSecurity($command);
        if (!$securityCheck['safe']) {
            return SkillResult::error($securityCheck['reason']);
        }

        // 沙盒工作区：cwd 限工作区根内；macOS 额外经 Seatbelt 包裹命令
        $workspace = ProjectWorkspaceService::fromContext($context);
        $root = (string)($workspace['root'] ?? '');
        $sandboxOn = (bool)($workspace['sandbox'] ?? true);

        // BUG-153（2026-11-29）：cwd/写墙必须认 allowed_read/write_paths 白名单——
        // FilesystemSkill 早就有白名单绕行（站柜读写是运营流程刚需，FlowRunner
        // 注入 site_cabinet），ShellSkill 一刀切拒 cwd 致同一条站柜路径
        // filesystem.write 能写、shell `ls` 却被拒（21 例/周实证全是流程运行
        // 会话）。cwd 是进程起点非访问控制、写由 seatbelt OS 级兜底，白名单
        // 放行与文件技能同语义；写墙同步扩 allowed_write_paths，否则 cwd 放行
        // 后重定向落盘仍被 OS 哑拒（断层换个面继续存在）。
        $allowedReadPaths = is_array($workspace['allowed_read_paths'] ?? null) ? $workspace['allowed_read_paths'] : [];
        $allowedWritePaths = is_array($workspace['allowed_write_paths'] ?? null) ? $workspace['allowed_write_paths'] : [];
        $cwdAllowedRoots = array_values(array_unique(array_merge($allowedReadPaths, $allowedWritePaths)));

        $cwdResult = ProjectWorkspaceService::resolveCwd($root, $cwd, $sandboxOn, $cwdAllowedRoots);
        if ($cwdResult['error'] !== null || $cwdResult['cwd'] === null) {
            return SkillResult::error(
                $cwdResult['error'] ?? 'Invalid working directory'
            );
        }
        $effectiveCwd = $cwdResult['cwd'];

        // BUG-229（2026-12-01 R120）：宿主工具链 PATH 基线兜底——WLS worker 由
        // launchctl/守护链拉起时继承的 PATH 不含 /opt/homebrew/bin，生产型任务
        // 依赖的 ffmpeg/ffprobe 等系统已装工具在沙箱内「不存在」，角色被迫
        // 伪造交付或死亡循环空转（flow49 run130 实证：ffmpeg 明明装在
        // /opt/homebrew/bin，video_pipeline.py 三连渲染全部 FileNotFoundError，
        // 节点最终拿旧日期目录的交付文本谎报 done，用户端零成片）。
        // 幂等设计：目录已在 PATH 不重复前置（用户环境优先）；目录不存在跳过
        // （Linux/容器无 homebrew 零影响）；export 语义对后续整条命令与子进程生效。
        //
        // 工作区 .venv 优先（flow49 run133 n1 实测立法）：脚本按惯例裸调 `python3`，
        // 而宿主 PATH 首位是 homebrew python（如 3.15，缺 psycopg2/numpy/scipy/PIL），
        // 团队把全部依赖装在 workspace/.venv —— 不前置 venv 则裸 python3 必撞
        // ModuleNotFoundError，模型被迫逐轮探测 .venv 路径（run138 n3 实证：
        // numpy 缺失先报错，摸索到 .venv/bin/python3 才渲染成功，白烧数轮迭代）。
        // 故优先把 $root/.venv/bin 前置（仅当是目录）：裸 python3/pip 落到带
        // 全依赖的解释器；ffmpeg 等系统工具仍由 homebrew 兜底（venv/bin 无这些）。
        $execCommand = self::prependPathPrefixes($command, $root);
        if ($sandboxOn) {
            $wrapped = ProjectWorkspaceService::wrapCommand($execCommand, $root, $allowedWritePaths);
            if ($wrapped !== null) {
                $execCommand = $wrapped;
            }
        }

        // BUG-220（2026-12-01 R109）：同 session 同命令重复失败死亡螺旋熔断——
        // 7 天实证 22 例同 session 同命令重复 3+ 次（date 11 连 Permission denied
        // /product_pick.py 3 连/ffmpeg 4 连/ingest-hanfu 7 连全是确定性失败原样
        // 重烧，node322 直接死因）。进程内指纹账（worker 复用跨回合同 session
        // 命中；多 worker 场景各自计数=熔断更晚触发但不漏单 worker 内主流）：
        // 连失 2 次的命令第 3 次请求直接拒绝执行（确定性失败重跑 N 万次同果，
        // 白烧迭代）；成功一次即清零（flaky 命令不误伤）；命令文本有任何变化
        // 即新指纹不拦（修正后重试永远放行）。指纹=规范化命令全文（折叠空白）。
        $fp = $this->failureFingerprint($context, $command);
        $priorFailures = (int)(self::$repeatFailureCounts[$fp] ?? 0);
        if ($priorFailures >= 2) {
            return SkillResult::error(
                '命令熔断：此命令在本会话已连续失败 ' . $priorFailures . ' 次，原样重复执行被禁止——'
                . '确定性失败重跑结果不变，只会白烧迭代预算。请改变做法：'
                . '分析此前失败输出修正脚本/参数/环境后换新命令（命令文本变化即自动解除熔断），'
                . '或换完全不同的路径达成目标，必要时直接向用户报告阻塞原因。'
            );
        }

        try {
            // 使用 Processer 执行命令
            $result = $this->executeCommand($execCommand, $effectiveCwd, $timeout);

            $failed = $result['exit_code'] !== 0;
            $warn = '';
            if ($failed) {
                $count = (self::$repeatFailureCounts[$fp] ?? 0) + 1;
                self::$repeatFailureCounts[$fp] = $count;
                if (count(self::$repeatFailureCounts) > 2000) {
                    // 上限防护：长尾一次性会话条目整体清空，热 session 重建计数成本可忽略
                    self::$repeatFailureCounts = [$fp => $count];
                }
                if ($count === 2) {
                    $warn = '[警告] 此命令在本会话已连续失败 2 次——下一次原样重复将被熔断禁止。'
                        . '请勿原样重跑：先分析失败原因修正后再试，或换路径。' . "\n";
                }
            } else {
                unset(self::$repeatFailureCounts[$fp]);
            }

            return SkillResult::success([
                'command' => $command,
                'stdout' => $result['stdout'],
                'stderr' => $warn . $result['stderr'],
                'exit_code' => $result['exit_code'],
                'execution_time' => $result['execution_time'],
            ]);

        } catch (\Throwable $e) {
            return SkillResult::error("Command execution failed: {$e->getMessage()}");
        }
    }

    /**
     * BUG-220 重复失败指纹账（worker 进程级）：session×规范化命令 → 连失计数。
     * 静态共享是刻意的——ShellSkill 每调用新建实例，账本必须跨实例存活；
     * worker 复用场景同 session 命中同进程即生效。上限防护：表超 2000 条目
     * 重置为仅含当前指纹（长尾一次性会话条目随换代自然淘汰）。
     */
    private static array $repeatFailureCounts = [];

    /** 失败指纹：session 维度 + 空白折叠的命令全文（cwd 不参与——同命令换目录重试
     *  99% 是同病灶挣扎，cd 拼进命令字符串本身已含目录语义） */
    private function failureFingerprint(SkillContext $context, string $command): string
    {
        $normalized = (string)preg_replace('/\s+/u', ' ', trim($command));
        return $context->session->getId() . '|' . $normalized;
    }

    public function isDangerous(): bool
    {
        return true;
    }

    public function requiresConfirmation(): bool
    {
        return true;
    }

    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * 检查命令安全性
     */
    private function checkCommandSecurity(string $command): array
    {
        // 危险命令检测
        $dangerousPatterns = [
            '/\brm\s+-rf\b/i',
            '/\brm\s+.*\s+\//i',
            '/\bdd\s+if=/i',
            '/\bmkfs\b/i',
            '/\bformat\s+[a-zA-Z]:/i',  // 挡 Windows format c: 格盘；放行 ffmpeg format=yuv420p 滤镜——RUN#58 实测误杀
            '/\bshutdown\b/i',
            '/\breboot\b/i',
            '/\bhalt\b/i',
            '/\binit\s+[06]/i',
            '/\bchmod\s+777\b/i',
            '/\bchown\s+.*:\s*\*/i',
            // BUG-212 同轮潜伏洞修复：原 /\b>\s*\/dev\// 的 \b 在 > 前是
            // 「> 前必须紧邻单词字符」——而 shell 重定向惯用空格分隔
            // （echo evil > /dev/sda），空格使 \b 恒假，写设备防护对空格
            // 形态从未生效过（只有 2>/dev/x 紧贴形态才命中）。重定向本身
            // 就是 > 的语义，\b 纯破坏移除；null/zero/urandom 负向前瞻
            // 保留 2>/dev/null 惯用法放行（RUN#57 立法）。
            '/>\s*\/dev\/(?!null\b|zero\b|urandom\b)/i',  // 挡写设备(/dev/sda)但放行 2>/dev/null 惯用法——RUN#57 实测误杀
            '/\bcurl\s+.*\|\s*bash\b/i',
            '/\bwget\s+.*\|\s*bash\b/i',
            // BUG-212（2026-12-01 R100）：eval/exec/source 三模式删除——
            // 按 BUG-149 定位它们是执行形态剧院非破坏语义：bash/sh/python3
            // 在 whitelist 意味着任意代码执行本就是设计内能力，拦 eval 等
            // 零防护增量；而 source 误杀真实惯用法（venv activate 生产实证
            // 40min 内 1 例），eval/exec 还会误伤 heredoc 内自然语言。
            // BUG-212（2026-12-01 R100）：BUG-158 的点源修复仍未锚准命令位——
            // [\s;&|] 含 \s 意味着任何空格后的独立点 token 都被当点源，
            // find . / ls . / grep -rln x . / jq -e . 这批最高频探查 idioms
            // 全灭（生产 40min 内 21 例危险模式误杀中 11 例是它们，flow69 n5
            // 任务角色探查文件反复被墙烧迭代撞 iteration-cap）。点源真语义
            // 只在语句分隔位（行首/; & | ( 后）：收窄到分隔符锚定，空格不再
            // 独立构成命令位（ls . 的点是目录参数不是命令）。
            '/(?:^[ \t]*|[;&|(]\s*)\.(?=\s)/m',
        ];

        foreach ($dangerousPatterns as $pattern) {
            if (preg_match($pattern, $command)) {
                return [
                    'safe' => false,
                    'reason' => __('检测到危险命令模式，禁止执行'),
                ];
            }
        }

        // 提取命令名
        $commandName = $this->extractCommandName($command);

        // 检查是否在白名单中（可配置）
        $whitelist = $this->getWhitelist();
        $isAllowed = false;
        foreach ($whitelist as $allowed) {
            if ($commandName === $allowed || str_starts_with($commandName, $allowed)) {
                $isAllowed = true;
                break;
            }
        }

        if (!$isAllowed) {
            // BUG-219（2026-12-01 R109）：裸「命令不在白名单中」是 BUG-124 同族
            // 判决级失语——模型不知道什么能用，只能逐命令试错碰运气（session 2667
            // 实证 40min 内 python3.12→pip→xcode-select→brew→apt 安装链试错连烧
            // 6 轮迭代全是注定失败调用）。附完整可用名单+判决级指引：换写法
            // （bash -c 不在劝退面的目的是误导——bash 在白名单内任意命令本就
            // 设计内可经 bash -c 执行，但护栏的意义是「注定失败的调用少烧迭代」，
            // 指引模型用白名单内等价物而非绕过护栏）。
            $reason = __('命令不在白名单中') . ': ' . $commandName
                . '。这是终局性拒绝——换依赖安装/系统管理类写法（apt/brew/pip 全局安装/xcode-select 等）重试无意义。'
                . '当前可用命令白名单：' . implode(', ', $whitelist) . '。'
                . '请改用白名单内等价命令完成（如 pip 装包用 python3 -m pip、脚本报错优先读日志改脚本而非装环境），'
                . '或向用户说明该操作需要管理员扩展白名单。'
                . '若意图是浏览器自动化（ego-browser/chromium/playwright 类）：优先用 browser.ego 技能'
                . '（角色未绑该技能时用 role.manage 补绑或 org.route 派单给持有该技能的角色）；'
                . '确需 CLI 通道（playbook 指定/无人值守）直接 bash -lc \'ego-browser …\' 一次到位——'
                . 'bash 在白名单内系设计内通道，先逐一试探裸命令再包裹纯烧迭代。';
            return [
                'safe' => false,
                'reason' => $reason,
            ];
        }

        return ['safe' => true, 'reason' => ''];
    }

    /**
     * 提取命令名
     *
     * BUG-149 配套：剥除前置环境变量赋值（KEY=value）——`D=/path ls` 这类
     * shell 惯用法的「命令名」是 ls 而非赋值段；赋值 token 后的 `;` 等分隔符
     * 属于值的一部分照常剥离（`D=/path; ls` 真实语义是赋值独立成句、ls 是
     * 后段命令，护栏只管首段是否授权形态——与现状「只验首命令」口径一致）。
     */
    private function extractCommandName(string $command): string
    {
        // 移除前面的空格
        $command = trim($command);

        // 处理管道和重定向
        $parts = preg_split('/[\|>]/', $command);
        $firstPart = trim($parts[0]);

        // 提取命令名
        $words = preg_split('/\s+/', $firstPart);
        $words = $words === false ? [] : array_values(array_filter($words, static fn ($w) => $w !== ''));
        // 循环剥离 KEY=value 前缀赋值（shell 允许连写多个：A=1 B=2 cmd）
        while ($words !== [] && preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', $words[0]) === 1) {
            array_shift($words);
        }
        $name = $words[0] ?? '';
        // BUG-212 同轮：basename 归一化——模型常按 which/venv 真相用全路径调用
        // 解释器（/Users/.../bin/python3、/opt/homebrew/bin/ffmpeg），全路径
        // str_starts_with 白名单永不命中被误杀（生产实证：venv 内 python3 全
        // 路径调用被拦）。护栏定位是劝退非安全边界（BUG-149），basename 归一
        // 不削弱任何防护（Seatbelt+cwd 才是真边界）。
        if (str_contains($name, '/')) {
            $name = basename($name);
        }
        return $name;
    }

    /**
     * 执行命令
     */
    /**
     * 宿主工具链 PATH 前缀（BUG-229 + flow49 venv 实测立法）：
     * 1) 工作区 .venv/bin 最前（团队依赖装这里，裸 python3 必须落到全依赖解释器）；
     * 2) darwin 追加 /opt/homebrew/bin 兜底 ffmpeg 等系统工具。
     * 幂等：已在 PATH 的目录跳过；不存在目录跳过。返回命令原样（无前缀时）。
     */
    public static function prependPathPrefixes(string $command, string $root): string
    {
        $pathPrefixes = [];
        $venvBin = rtrim($root, '/') . '/.venv/bin';
        if ($root !== '' && is_dir($venvBin)) {
            $pathPrefixes[] = $venvBin;
        }
        if (PHP_OS_FAMILY === 'Darwin') {
            $brewBin = '/opt/homebrew/bin';
            if (is_dir($brewBin)) {
                $pathPrefixes[] = $brewBin;
            }
        }
        if ($pathPrefixes === []) {
            return $command;
        }
        $currentPath = (string)getenv('PATH');
        $missing = array_values(array_filter(
            $pathPrefixes,
            static fn(string $p): bool => !str_contains(':' . $currentPath . ':', ':' . $p . ':')
        ));
        if ($missing === []) {
            return $command;
        }
        return 'export PATH=' . escapeshellarg(implode(':', $missing) . ':' . $currentPath) . '; ' . $command;
    }

    private function executeCommand(string $command, string $cwd, int $timeout): array
    {
        $startTime = microtime(true);

        // BUG-89：timeout 参数此前从未被使用——挂死命令（等待输入的 ffmpeg、
        // 无界输出）会永恒冻结流程节点；且顺序裸读 stdout→stderr 是经典管道
        // 死锁（stderr 先写满 64K，子进程阻塞等排空，PHP 阻塞等 stdout EOF，
        // 互相等待永不醒来）。stream_select 轮询循环三件套：并发排空两管道+
        // 超时强制终止+输出钳制防内存炸弹。
        $timeout = max(1, min(600, (int)$timeout));
        $startTime = microtime(true);
        $deadline = $startTime + $timeout;
        // BUG-109（2026-11-30）：输出帽 1MB 对进程内存安全但对 token 经济是灾难——
        // 单条 tool 结果 1MB≈25 万 tokens 直通回合内循环（循环内无钳制，钳制只在
        // 下一回合 build 的最近对豁免之外生效），一次大输出命令即烧穿上下文。
        // 降到 32KB：覆盖绝大多数命令输出取证需求，更长输出模型应落盘+精确提取。
        $outputCap = 32768; // 单管道 32KB，超出截断标注（防内存炸弹+token 烧穿）

        $descriptors = [
            0 => ['pipe', 'r'],  // stdin
            1 => ['pipe', 'w'],  // stdout
            2 => ['pipe', 'w'],  // stderr
        ];

        $process = proc_open($command, $descriptors, $pipes, $cwd);

        if (!is_resource($process)) {
            throw new \RuntimeException('Failed to start process');
        }

        // 关闭 stdin
        fclose($pipes[0]);

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $stdoutTruncated = false;
        $stderrTruncated = false;
        $timedOut = false;
        $openPipes = ['stdout' => $pipes[1], 'stderr' => $pipes[2]];

        while ($openPipes !== []) {
            $now = microtime(true);
            if ($now >= $deadline) {
                $timedOut = true;
                break;
            }
            $read = array_values($openPipes);
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 200000);
            if ($ready === false) {
                break;
            }
            if ($ready === 0) {
                // 无数据可读的间隙：顺手检查进程是否已退出（退出后 EOF 会自然收尾）
                $status = proc_get_status($process);
                if (!$status['running']) {
                    // 排干残余数据后直接关闭
                    foreach ($openPipes as $name => $pipe) {
                        $rest = stream_get_contents($pipe);
                        if ($rest !== false && $rest !== '') {
                            if ($name === 'stdout') {
                                $stdout .= $rest;
                            } else {
                                $stderr .= $rest;
                            }
                        }
                    }
                    break;
                }
                continue;
            }
            foreach ($read as $pipe) {
                $name = $pipe === $pipes[1] ? 'stdout' : 'stderr';
                if (!isset($openPipes[$name])) {
                    $name = $pipe === $openPipes['stdout'] ? 'stdout' : 'stderr';
                }
                $chunk = stream_get_contents($pipe, 65536);
                if ($chunk === false || ($chunk === '' && feof($pipe))) {
                    fclose($pipe);
                    unset($openPipes[$name]);
                    continue;
                }
                if ($name === 'stdout') {
                    if (strlen($stdout) < $outputCap) {
                        $stdout .= $chunk;
                        if (strlen($stdout) > $outputCap) {
                            $stdout = substr($stdout, 0, $outputCap);
                            $stdoutTruncated = true;
                        }
                    } else {
                        $stdoutTruncated = true;
                    }
                } else {
                    if (strlen($stderr) < $outputCap) {
                        $stderr .= $chunk;
                        if (strlen($stderr) > $outputCap) {
                            $stderr = substr($stderr, 0, $outputCap);
                            $stderrTruncated = true;
                        }
                    } else {
                        $stderrTruncated = true;
                    }
                }
                if (feof($pipe)) {
                    fclose($pipe);
                    unset($openPipes[$name]);
                }
            }
        }

        // 超时/异常退出循环后的清理：管道全关+进程强制终止
        foreach ($openPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if ($timedOut) {
            // 先 TERM 后 KILL 的宽限太短会让慢速清理命令变僵尸——直接 KILL，
            // shell 子进程树经 process group 语义由 sandbox-exec/bash 层级兜底
            @proc_terminate($process, 9);
        }

        $exitCode = proc_close($process);
        $executionTime = microtime(true) - $startTime;

        if ($stdoutTruncated) {
            $stdout .= "\n[stdout 超过 32KB 已截断——完整输出请重定向落盘后用 filesystem.read 分段读取，或用 tail/grep/head 精确提取所需部分]";
        }
        if ($stderrTruncated) {
            $stderr .= "\n[stderr 超过 32KB 已截断——完整输出请重定向落盘后用 filesystem.read 分段读取，或用 tail/grep/head 精确提取所需部分]";
        }
        if ($timedOut) {
            $stderr = rtrim($stderr) . "\n[命令执行超过 {$timeout}s 已被强制终止]";
            $exitCode = -1;
        }

        return [
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exit_code' => $exitCode,
            'execution_time' => round($executionTime, 3),
        ];
    }

    /**
     * 获取命令白名单
     */
    private function getWhitelist(): array
    {
        // TODO: 从配置中读取
        return self::DEFAULT_WHITELIST;
    }
}
