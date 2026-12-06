<?php
declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Service\FileLockService;
use Weline\Agent\Service\ProjectWorkspaceService;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;

// 幂等保护：worker 中该文件偶发被二次 include（根因排查中），避免 Cannot redeclare FATAL
if (class_exists(FilesystemSkill::class, false)) {
    return;
}

/**
 * 文件系统技能
 *
 * 提供文件读写能力
 */
class FilesystemSkill implements SkillInterface
{
    public function getCode(): string
    {
        return 'filesystem.read'; // 默认返回第一个技能代码，实际执行由 action 参数决定
    }

    /**
     * 获取所有子技能代码
     */
    public function getSubSkills(): array
    {
        return [
            'filesystem.read',
            'filesystem.write',
            'filesystem.list',
            'filesystem.delete',
            'filesystem.exists',
        ];
    }

    public function getName(): string
    {
        return __('文件系统');
    }

    public function getDescription(): string
    {
        return __('文件读写操作');
    }

    public function getCategory(): string
    {
        return 'filesystem';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => ['read', 'write', 'list', 'delete', 'exists'],
                    'description' => __('操作类型'),
                ],
                'path' => [
                    'type' => 'string',
                    'description' => __('文件路径'),
                ],
                'content' => [
                    'type' => 'string',
                    'description' => __('写入内容（仅 write 操作）'),
                ],
                'mode' => [
                    'type' => 'string',
                    'enum' => ['write', 'append'],
                    'default' => 'write',
                    'description' => __('写入模式'),
                ],
                'encoding' => [
                    'type' => 'string',
                    'default' => 'utf-8',
                    'description' => __('文件编码'),
                ],
            ],
            'required' => ['action', 'path'],
        ];
    }

    public function getPermissionRequired(): array
    {
        return ['fs.read', 'fs.write'];
    }

    /**
     * per-code schema 收窄（BUG-147）：五个子码共用一类，超集 schema 让
     * read 暴露 content/mode、write 暴露 action 枚举，wire 白烧。
     * 收窄原则：read 仅 path+encoding（encoding 影响读取转码是真参数）；
     * write 去 action/encoding（writeFile 从不消费 encoding——schema 广告
     * 假参数会骗模型编造）；list/delete/exists 仅 path。
     * 执行层按参数形态分流（无 action 时有 content=write 否则 read），
     * 与收窄后 schema 对齐；模型按 write schema 传 {path,content} 即正确分流。
     */
    public function getParametersForCode(string $code): array
    {
        return match ($code) {
            'filesystem.read' => [
                'type' => 'object',
                'properties' => [
                    'path' => ['type' => 'string', 'description' => (string)__('文件路径')],
                    'encoding' => ['type' => 'string', 'default' => 'utf-8', 'description' => (string)__('文件编码')],
                    // BUG-248：spill 信封引导模型「分段读取」但 read 根本没有分段参数——
                    // 承诺与能力断裂（sess2693 实证：模型遵嘱读 spill 文件→64KB 截断→
                    // 误以为又截断→转向 file:// URL 幻觉调用，白烧 3 迭代）
                    'offset' => ['type' => 'integer', 'default' => 0, 'description' => (string)__('字节偏移——从第 N 字节开始读（分段读大文件用）')],
                    'limit' => ['type' => 'integer', 'default' => 65536, 'description' => (string)__('最多读取字节数（默认 65536；分段读时按需求调小）')],
                ],
                'required' => ['path'],
            ],
            'filesystem.write' => [
                'type' => 'object',
                'properties' => [
                    'path' => ['type' => 'string', 'description' => (string)__('文件路径')],
                    'content' => ['type' => 'string', 'description' => (string)__('写入内容')],
                    'mode' => ['type' => 'string', 'enum' => ['write', 'append'], 'default' => 'write', 'description' => (string)__('写入模式')],
                ],
                'required' => ['path', 'content'],
            ],
            'filesystem.list', 'filesystem.delete', 'filesystem.exists' => [
                'type' => 'object',
                'properties' => [
                    'path' => ['type' => 'string', 'description' => (string)__('文件路径')],
                ],
                'required' => ['path'],
            ],
            default => $this->getParameters(),
        };
    }

    public function execute(array $params, SkillContext $context): SkillResult
    {
        $action = $params['action'] ?? '';
        // BUG-330（2026-12-03）：invoked code 是动作语义的最高优先来源——
        // filesystem.exists/list/delete 的 schema 无 action 参数，模型只能传
        // {path}，此前缺省推断（无 content=read）把 exists 执行成 read：
        // 对目录报「Cannot read directory as file」假失败、对文件返回全文
        // 而非布尔——语义与 schema 承诺完全断裂。引擎分发点透传
        // invoked_skill_code，码内动作词对齐 schema 隐含承诺。
        if ($action === '') {
            $invoked = (string)$context->getExtra('invoked_skill_code', '');
            $codeActionMap = [
                'filesystem.read' => 'read',
                'filesystem.write' => 'write',
                'filesystem.list' => 'list',
                'filesystem.delete' => 'delete',
                'filesystem.exists' => 'exists',
                // 裸 filesystem 码按参数形态推断
            ];
            if (isset($codeActionMap[$invoked])) {
                $action = $codeActionMap[$invoked];
            }
        }
        // filesystem.write 工具的入参 schema 不含 action（写即隐含 write），
        // 模型按 schema 只传 {path,content,mode}——缺省时按参数形态推断，
        // 否则该工具对模型永远不可用（Unknown action: 空）
        if ($action === '') {
            $action = array_key_exists('content', $params) ? 'write' : 'read';
        }
        $path = $params['path'] ?? '';

        if (empty($path)) {
            return SkillResult::error('Path is required');
        }

        // 沙盒围栏：相对路径以工作区根为基准；沙盒开启时拒绝根目录外访问
        $workspace = ProjectWorkspaceService::fromContext($context);
        $resolved = ProjectWorkspaceService::resolvePath(
            (string)$workspace['root'],
            $path,
            (bool)($workspace['sandbox'] ?? true)
        );
        if ($resolved === null) {
            // 显式 @资料 授权的外部 file 资料只读白名单：只允许 read/list/exists；
            // write/delete 无论是否在白名单都继续拒绝（引用资料只读）。
            $allowedReadPaths = is_array($workspace['allowed_read_paths'] ?? null) ? $workspace['allowed_read_paths'] : [];
            if (
                ProjectWorkspaceService::isWriteActionAllowedByMaterialWhitelist((string)$action)
                && ProjectWorkspaceService::isPathAllowedForRead((string)$path, $allowedReadPaths)
            ) {
                $resolved = ProjectWorkspaceService::resolvePath((string)$workspace['root'], (string)$path, false);
            }
        }
        // 运营流程可写白名单：站点柜等显式授权的目录允许读写（与只读 @资料 分离）。
        // 流程运营需在站柜 dispatch/ 落草稿与报告，站柜在 workdir 外，故单独授权可写。
        $allowedWritePaths = is_array($workspace['allowed_write_paths'] ?? null) ? $workspace['allowed_write_paths'] : [];
        if ($resolved === null && $allowedWritePaths !== [] && in_array((string)$action, ['read', 'list', 'exists', 'write', 'delete'], true)
            && ProjectWorkspaceService::isPathAllowedForRead((string)$path, $allowedWritePaths)) {
            $resolved = ProjectWorkspaceService::resolvePath((string)$workspace['root'], (string)$path, false);
        }
        if ($resolved === null) {
            // BUG-346（2026-12-03 R218）：区分「词法越界」与「符号链接逃逸」。
            // 生产实证 .venv/bin/python 两次被拒——词法在沙盒内，realpath 解析
            // 到 homebrew 解释器。旧文案一律甩「@资料白名单」教学，对 venv 探针
            // 是完全错误的出路（工具链二进制不是资料）。语义分层：
            // · exists/list 是纯元数据探针，零内容泄露面——词法在界内即放行
            //   报真相（file_exists/scandir 自会跟随链接得到真实答案）；
            // · read/write/delete 内容通道维持 realpath 墙（防自建链接把
            //   沙盒外敏感文件借道读进上下文），但教学改写为正确出路。
            $lexical = ProjectWorkspaceService::resolveLexicalPath(
                (string)$workspace['root'],
                $path
            );
            if ($lexical !== null && in_array($action, ['exists', 'list'], true)) {
                $resolved = $lexical;
            } elseif ($lexical !== null) {
                return SkillResult::error(
                    '符号链接逃逸：' . mb_substr((string)$path, 0, 200) . ' 词法位于工作区内，但其符号链接解析指向沙盒外'
                    . '（典型如 .venv/bin/python → 系统解释器）。内容读/写/删被围墙拒绝——这是正确行为。'
                    . '出路：工具链/解释器请用 shell.execute 直接执行（shell 沙盒本就允许），不要 filesystem 读它；'
                    . 'filesystem.exists / filesystem.list 元数据探针不受此限。'
                );
            } else {
                return SkillResult::error(
                    '路径越界：沙盒仅允许访问工作目录 ' . ($workspace['root'] ?? '') . ' 内的文件；'
                    . '外部文件必须在节点/任务中通过 @资料:material_key 显式指定，且仅只读；写/删资料一律拒绝'
                );
            }
        }
        if (
            (bool)($workspace['sandbox'] ?? true)
            && in_array($action, ['write', 'delete'], true)
            && !ProjectWorkspaceService::resolvePath((string)$workspace['root'], (string)$path, true)
            && !($allowedWritePaths !== [] && ProjectWorkspaceService::isPathAllowedForRead((string)$path, $allowedWritePaths))
        ) {
            return SkillResult::error('权限拒绝：外部资料只读，禁止写入或删除；如需变更请向资料所有者提出修订建议。');
        }
        $path = $resolved;

        // BUG-348（2026-12-03 R220）：成功复读死亡螺旋熔断——BUG-220 只熔断
        // 失败重复，成功复读零防线。node347（run139 n1）实证尸检：压缩/截断
        // 使 playbook 指令反复掉出上下文，模型头部复读 playbook×6+config×9
        // （每次 limit 换花样但 offset 全 0——内容 99% 重叠），20+ 迭代烧在
        // 「重新认识世界」上，真实工作零推进撞顶死亡。键=session|path|offset：
        // 同 offset 复读才是病灶（分段推进 offset 递增天然不命中）；limit 不入键
        // （换 limit 重读头部正是螺旋形态）。写/删同路径即清零（文件变了复读合理）。
        // 第 2 次警告、第 3 次熔断拒绝——与 BUG-220 同构节奏。
        if ($action === 'read') {
            $rereadBlock = $this->rereadCircuitCheck($path, $params, $context);
            if ($rereadBlock !== null) {
                return $rereadBlock;
            }
        }
        if (in_array($action, ['write', 'delete'], true)) {
            $this->rereadLedgerClear($path);
        }

        return match ($action) {
            'read' => $this->readFile($path, $params['encoding'] ?? 'utf-8', $params),
            'write' => $this->withFileLock($context, $path, fn() => $this->writeFile($path, $params['content'] ?? '', $params['mode'] ?? 'write')),
            'list' => $this->listFiles($path),
            'delete' => $this->withFileLock($context, $path, fn() => $this->deleteFile($path)),
            'exists' => $this->fileExists($path),
            default => SkillResult::error('Unknown action: ' . $action . '（合法值：read、write、list、delete、exists）'),
        };
    }

    /**
     * 文件锁（OPS filelocks.py 对齐）：write/delete 前先 acquire，
     * 持锁到回合结束由 AgentEngine finally 统一强制释放；
     * 无回合上下文时用临时 token，动作结束即释放防泄漏。
     */
    private function withFileLock(SkillContext $context, string $path, callable $fn): SkillResult
    {
        $ctx = $context->extra['file_lock'] ?? null;
        if (!is_array($ctx) || (string)($ctx['token'] ?? '') === '') {
            $token = 'adhoc-' . getmypid() . '-' . bin2hex(random_bytes(6));
            try {
                FileLockService::acquire($path, [
                    'token' => $token,
                    'session_id' => (int)$context->session->getId(),
                ]);
                return $fn();
            } finally {
                FileLockService::releaseAll($token);
            }
        }
        FileLockService::acquire($path, $ctx);
        return $fn();
    }

    public function isDangerous(): bool
    {
        return false;
    }

    public function requiresConfirmation(): bool
    {
        return false;
    }

    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * BUG-348 成功复读熔断账——session|path|offset 为键。进程级静态账跨回合共享
     * （与 BUG-220 ShellSkill 命令熔断、BUG-225 HttpSkill 主机熔断同构）。
     * @var array<string, int>
     */
    private static array $rereadLedger = [];

    /** 熔断阈值：第 2 次复读警告，达到此次数下一次拒绝执行 */
    private const REREAD_CIRCUIT = 3;

    /** 账本上界：防长寿命 worker 内存膨胀 */
    private const REREAD_LEDGER_MAX = 2000;

    /**
     * 复读熔断检查：返回阻断/警告结果或 null（放行）。
     * 警告以「成功但带前导语」形态下发不阻断本次读取——结果内容已在手，
     * 阻断式报错反而逼模型换 limit 再试一次。
     */
    private function rereadCircuitCheck(string $path, array $params, SkillContext $context): ?SkillResult
    {
        $offset = max(0, (int)($params['offset'] ?? 0));
        $sessionId = 0;
        try {
            $sessionId = (int)$context->getSession()->getId();
        } catch (\Throwable) {
        }
        $key = $sessionId . '|' . $path . '|' . $offset;
        $count = (int)(self::$rereadLedger[$key] ?? 0) + 1;
        self::$rereadLedger[$key] = $count;
        if (count(self::$rereadLedger) > self::REREAD_LEDGER_MAX) {
            self::$rereadLedger = [$key => $count];
        }
        if ($count >= self::REREAD_CIRCUIT) {
            return SkillResult::error(
                '复读熔断：本会话已对 ' . mb_substr($path, -120) . ' 的相同位置（offset=' . $offset . '）重复读取 ' . $count . ' 次——'
                . '内容没有变化，重复读取零新增信息。这是终局性拒绝。'
                . '病灶自查：你很可能因压缩/截断丢失了此前读取的内容而在「重新认识世界」——'
                . '出路：①用 shell.execute 的 grep/sed/python 按需精确提取所需片段（不落全文入对话，不怕压缩丢失）；'
                . '②把关键结论立即写入工作目录的笔记文件（结论比原文耐压缩）；'
                . '③若确需原文，用此前没用过的 offset 分段续读。'
            );
        }
        return null;
    }

    /** 写/删后清零该路径全部复读账（内容已变，复读合理） */
    private function rereadLedgerClear(string $path): void
    {
        foreach (array_keys(self::$rereadLedger) as $key) {
            if (str_contains((string)$key, '|' . $path . '|')) {
                unset(self::$rereadLedger[$key]);
            }
        }
    }

    /**
     * 读取文件（BUG-248：offset/limit 分段参数——spill 信封承诺的「分段读取」必须有
     * 真实能力承接；否则模型遵嘱读 spill 文件=64KB 截断头段反复循环，白烧迭代）
     */
    private function readFile(string $path, string $encoding, array $params = []): SkillResult
    {
        if (!file_exists($path)) {
            return SkillResult::error($this->fileNotFoundMessage($path));
        }

        // BUG-261：read 命中目录时 fopen/stream_get_contents 撞 errno=21 Is a directory，
        // 裸「Failed to read file」不给任何出路——模型换拼法重试空转。目录内容本身就是
        // 教学现场：列出清单并指明 filesystem.list 才是正确动作。
        if (is_dir($path)) {
            return SkillResult::error($this->directoryReadMessage($path));
        }

        if (!is_readable($path)) {
            return SkillResult::error("File is not readable: {$path}");
        }

        $offset = max(0, (int)($params['offset'] ?? 0));
        $limit = (int)($params['limit'] ?? 65536);
        // 硬上限钳制：单次读取不得超 256KB（读 API 配额语义——防模型 limit=999999999 绕闸）
        $limit = max(1, min(262144, $limit));

        // 字节级分段读取：offset 命中文件中部时不整读（大文件内存友好）
        $content = '';
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return SkillResult::error("Failed to read file: {$path}");
        }
        $fullSize = (int)(fstat($fp)['size'] ?? 0);
        if ($offset > 0) {
            @fseek($fp, $offset);
        }
        $chunk = $offset >= $fullSize ? '' : (string)stream_get_contents($fp, $limit);
        fclose($fp);
        if ($chunk === false) {
            return SkillResult::error("Failed to read file: {$path}");
        }
        $content = $chunk;

        // 转换编码（如果需要）
        if ($encoding !== 'utf-8') {
            $content = mb_convert_encoding($content, 'utf-8', $encoding);
        }

        // 字节边界可能切断多字节字符——修剪尾部不完整序列防乱码。
        // 退化防护：病理小 limit（<4 字节）命中多字节文件时修剪可能掏空整段，
        // 掏空则 next_offset 不再前进=模型分段循环死锁——此时放弃修剪按原长前进
        // （字节零丢失，边缘乱码是可接受的极端态）。
        $trimmed = mb_strcut($content, 0, strlen($content), 'UTF-8');
        if ($trimmed !== '' || $content === '') {
            $content = $trimmed;
        }

        $endPos = $offset + strlen($content);
        $truncated = $endPos < $fullSize;
        $isPartial = $offset > 0 || $truncated;

        $result = [
            'path' => $path,
            'content' => $content,
            'size' => strlen($content),
        ];
        if ($isPartial) {
            $result['offset'] = $offset;
            $result['original_size'] = $fullSize;
        }
        if ($truncated) {
            $result['truncated'] = true;
            $result['next_offset'] = $endPos;
            $result['note'] = '本次读取到字节 ' . $endPos . '/' . $fullSize . '。读取后续内容请再次调用并传 offset=' . $endPos
                . '（分段读完为止）；或按关键词用 shell.execute 的 grep -C 提取目标上下文，避免全量入对话。';
        } elseif ($offset > 0) {
            // BUG-317（2026-12-03 R195）：EOF/末段无信号——offset 越界读到空串或恰好读到
            // 文件尾时，success+空内容对模型是语义黑洞（node347 实证：offset=24000 越界
            // 空读成功后模型无所适从，回头 offset=0 头部重读加入死亡螺旋）。明确告知
            // 文件已读完+实际大小，终结「读完了还是没读到」的不确定性。
            $result['eof'] = true;
            $result['note'] = '已读到文件末尾（offset=' . $offset . '，文件总大小 ' . $fullSize . ' 字节）——'
                . ($content === '' ? '本次读取为空：offset 已超出或恰好触及文件尾，文件内容已全部在此前的读取中。' : '这是文件的最后一段。')
                . '不要再用更大 offset 重读；如需复核请用 offset=0 重读或 shell.execute grep 定位。';
        }
        return SkillResult::success($result);
    }

    /**
     * 写入文件
     */
    private function writeFile(string $path, string $content, string $mode): SkillResult
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true)) {
                return SkillResult::error("Failed to create directory: {$dir}");
            }
        }

        $flags = $mode === 'append' ? FILE_APPEND : 0;
        $result = file_put_contents($path, $content, $flags);

        if ($result === false) {
            return SkillResult::error("Failed to write file: {$path}");
        }

        return SkillResult::success([
            'path' => $path,
            'bytes_written' => $result,
            'mode' => $mode,
        ], __('文件写入成功'));
    }

    /**
     * 列出文件
     */
    private function listFiles(string $path): SkillResult
    {
        if (!is_dir($path)) {
            return SkillResult::error("Directory not found: {$path}");
        }

        $items = scandir($path);
        if ($items === false) {
            return SkillResult::error("Failed to list directory: {$path}");
        }

        // 过滤 . 和 ..
        $items = array_filter($items, fn($item) => !in_array($item, ['.', '..']));

        // 载荷经济性（flow49 run138 n3 实测立法）：每项不再携带 path——
        // path 是「目录根 + name」的纯冗余拼接，30 条把整体撑到 4266B，
        // 越过引擎 spill 阈值 4096 → 会话消息只剩 2400B 预览 → videos/scripts
        // 落在截断后段模型永远看不到 → 误判「列不出来」→ 同参 filesystem.list
        // 6 连 → 烧穿 30 迭代预算判 iteration_cap 死。name 即本目录项，消费方
        // 自行拼接绝对路径即可（无任何代码消费 item.path）。
        $files = [];
        foreach ($items as $item) {
            $fullPath = $path . DIRECTORY_SEPARATOR . $item;
            $files[] = [
                'name' => $item,
                'type' => is_dir($fullPath) ? 'directory' : 'file',
                'size' => is_file($fullPath) ? filesize($fullPath) : 0,
            ];
        }

        return SkillResult::success([
            'path' => $path,
            'items' => $files,
            'count' => count($files),
        ]);
    }

    /**
     * 删除文件
     */
    private function deleteFile(string $path): SkillResult
    {
        if (!file_exists($path)) {
            return SkillResult::error($this->fileNotFoundMessage($path));
        }

        if (is_dir($path)) {
            return SkillResult::error("Cannot delete directory with this action");
        }

        if (!unlink($path)) {
            return SkillResult::error("Failed to delete file: {$path}");
        }

        return SkillResult::success([
            'path' => $path,
            'deleted' => true,
        ], __('文件删除成功'));
    }

    /**
     * 检查文件是否存在
     */
    private function fileExists(string $path): SkillResult
    {
        return SkillResult::success([
            'path' => $path,
            'exists' => file_exists($path),
            'is_file' => is_file($path),
            'is_dir' => is_dir($path),
        ]);
    }

    /**
     * BUG-261（2026-12-02）：目录被 read 是「动作选型错误」而非「文件坏」——
     * 模型想读目录内容时本能用 read（语义直觉），裸 errno=21 故障文案零矫正，
     * 下一迭代换拼法/换路径再撞。列真实清单+明示正确动作=断言失败现场教学。
     */
    private function directoryReadMessage(string $path): string
    {
        $entries = @scandir($path) ?: [];
        $entries = array_values(array_filter($entries, static fn ($e) => $e !== '.' && $e !== '..'));
        $names = array_slice($entries, 0, 20);
        $listing = implode('、', $names);
        $more = count($entries) > 20 ? ' …共' . count($entries) . '项' : '';
        if ($listing === '') {
            return "Cannot read directory as file: {$path}（这是目录且为空——"
                . '查看目录内容请用 filesystem.list；读取文件请指明目录内的具体文件名）';
        }
        return "Cannot read directory as file: {$path}（这是目录，真实内容：{$listing}{$more}——"
            . '查看目录内容请用 filesystem.list；要读取其中某个文件，请把文件名拼全后再用 read）';
    }

    /**
     * BUG-159（2026-11-30）：File not found 裸错误是幻觉路径的自我强化循环——
     * 74 例/周实证中 60 例父目录本身不存在（模型凭空拼接/记忆过期路径），
     * 裸错误不给任何地面真相，模型下一迭代换个拼法再撞。矫正信号分层：
     * 父目录不存在=路径本身幻觉（明示勿再拼）；父存在=文件名幻觉（附目录
     * 真实清单让模型照着选）。断言失败本身是最好的教学现场。
     */
    private function fileNotFoundMessage(string $path): string
    {
        $parent = dirname($path);
        if (!is_dir($parent)) {
            return "File not found: {$path}（父目录 {$parent} 也不存在——路径系凭空拼接或已迁移，"
                . '不要换拼法重试；先用 filesystem.list 从工作区根逐层核实真实目录结构）';
        }
        $entries = @scandir($parent) ?: [];
        $entries = array_values(array_filter($entries, static fn ($e) => $e !== '.' && $e !== '..'));
        $names = array_slice($entries, 0, 20);
        $listing = implode('、', $names);
        $more = count($entries) > 20 ? ' …共' . count($entries) . '项' : '';
        if ($listing === '') {
            return "File not found: {$path}（父目录存在但为空——该文件从未生成，"
                . '请核实上游环节是否真正产出，勿假设文件存在）';
        }
        return "File not found: {$path}（父目录真实内容：{$listing}{$more}——"
            . '文件名系幻觉或已改名，请从以上清单选择真实文件，勿再猜测）';
    }

    /**
     * 清理路径（安全措施）
     *
     * @deprecated 沙盒围栏已由 ProjectWorkspaceService::resolvePath 接管，本方法保留备用
     */
    private function sanitizePath(string $path): string
    {
        // 规范化路径
        $path = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $path);

        // 移除路径中的 .. 和连续的斜杠
        $path = preg_replace('#/\.\.(/|$)#', '/', $path);
        $path = preg_replace('#/+#', '/', $path);

        return $path;
    }
}
