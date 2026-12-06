<?php
declare(strict_types=1);

namespace Weline\Agent\Extends\Module\Weline_Ai\Agent;

use Weline\Ai\Api\AgentInterface;
use Weline\Ai\Interface\ToolInterface;
use Weline\Ai\Api\AgentResult;
use Weline\Ai\Api\AiModel;
use Weline\Framework\Manager\ObjectManager;
use Weline\Agent\Service\CodingAgent\Tool\ReadFileTool;
use Weline\Agent\Service\CodingAgent\Tool\SearchReplaceTool;
use Weline\Agent\Service\CodingAgent\Tool\GrepTool;
use Weline\Agent\Service\CodingAgent\Tool\CodebaseSearchTool;
use Weline\Agent\Service\CodingAgent\Tool\ListDirTool;
use Weline\Agent\Service\CodingAgent\Tool\GlobFileSearchTool;
use Weline\Agent\Service\CodingAgent\Tool\RunTerminalTool;

/**
 * 编码智能体
 *
 * 专为代码编写、编辑、分析设计的智能体，参考 Cursor 工具能力。
 * 继承 Weline_Ai Agent 扩展点，提供 read_file、search_replace、grep 等编码工具。
 */
class CodingAgent implements AgentInterface
{
    private const MAX_ITERATIONS = 7;

    /** @var ToolInterface[]|null */
    private ?array $tools = null;

    public function getCode(): string
    {
        return 'coding_agent';
    }

    public function getName(): string
    {
        return __('编码智能体');
    }

    public function getDescription(): string
    {
        return __('专为代码编写、编辑、分析设计的智能体。支持读取文件、搜索替换、grep 搜索、目录浏览、glob 查找、执行终端命令等工具。');
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getScenarios(): array
    {
        return ['coding', 'code_generation', 'code_edit'];
    }

    public function getTools(): array
    {
        if ($this->tools === null) {
            $this->tools = [
                ObjectManager::getInstance(ReadFileTool::class),
                ObjectManager::getInstance(SearchReplaceTool::class),
                ObjectManager::getInstance(GrepTool::class),
                ObjectManager::getInstance(CodebaseSearchTool::class),
                ObjectManager::getInstance(ListDirTool::class),
                ObjectManager::getInstance(GlobFileSearchTool::class),
                ObjectManager::getInstance(RunTerminalTool::class),
            ];
        }
        return $this->tools;
    }

    public function getSystemPrompt(array $context = []): string
    {
        // BUG-207 配套（2026-12-01）：system_prompt/system_prompt_override 注入通道
        // 与 ChatAgent 对齐——goal loop 系统块与 FlowRunner 节点纪律经此进入。
        // 合并语义为「基础提示词 + 注入块」而非整体替换：编码工具说明是本智能体
        // 的能力根基，整体替换会让模型失去工具使用纪律。
        $injected = trim((string)($context['system_prompt'] ?? $context['system_prompt_override'] ?? ''));
        $base = $this->baseSystemPrompt();
        return $injected !== '' ? $base . "\n\n" . $injected : $base;
    }

    private function baseSystemPrompt(): string
    {
        return <<<'PROMPT'
You are an expert coding assistant. You can read files, search and replace text, grep for patterns, list directories, find files by glob, and run terminal commands.

【可用工具】
- read_file: Read file contents (path, optional offset/limit)
- search_replace: Replace exact string in file (path, old_string, new_string)
- grep: Search for exact pattern in files (pattern, path, glob, max_results)
- codebase_search: Semantic/vector search over codebase (query, type, module, limit). Use for "find where X is implemented", "class that handles Y". Falls back to grep if vector index not available.
- list_dir: List directory contents
- glob_file_search: Find files matching glob (e.g. **/*.php)
- run_terminal_cmd: Execute safe commands (git, npm, php, grep, etc)

【规则】
1. Paths are relative to project root unless absolute
2. search_replace: old_string must match exactly (including whitespace)
3. Use grep to explore codebase before editing
4. Use read_file to inspect before search_replace
5. Keep edits minimal and precise
6. Avoid destructive operations; ask user for confirmation if unsure
PROMPT;
    }

    public function execute(
        string $prompt,
        AiModel $model,
        array $params = [],
        ?callable $streamCallback = null
    ): AgentResult {
        $tools = $this->getTools();
        $enabledTools = array_filter($tools, fn(ToolInterface $t) => $t->isEnabled());

        // BUG-209（2026-12-01 立法）：执行档位工具面必须穿透到任务型智能体——
        // 引擎路径 ask=零工具/plan=禁写禁执行，此路径此前零消费，用户切「问答」
        // 档芯片选 coding_agent 照样被改文件跑命令（芯片亮行为悖=BUG-206 同族
        // 谎言式 UX）。口径镜像引擎：ask 全灭；plan 只留只读（read/grep/search/
        // list/glob），写操作（search_replace）与任意执行（run_terminal_cmd）剔除。
        $execTier = strtolower(trim((string)($params['exec_tier'] ?? 'code')));
        if ($execTier === 'ask') {
            $enabledTools = [];
        } elseif ($execTier === 'plan') {
            $planAllowed = ['read_file', 'grep', 'codebase_search', 'list_dir', 'glob_file_search'];
            $enabledTools = array_filter(
                $enabledTools,
                fn(ToolInterface $t) => \in_array($t->getName(), $planAllowed, true)
            );
        }

        $toolDefs = array_map(fn(ToolInterface $t) => [
            'name' => $t->getName(),
            'description' => $t->getDescription(),
            'parameters' => $t->getParameters(),
        ], array_values($enabledTools));

        $toolMap = [];
        foreach ($enabledTools as $t) {
            $toolMap[$t->getName()] = $t;
        }

        // BUG-207（2026-12-01 立法）：此前 messages 只含 system+当前 prompt，
        // history_messages 参数被完全无视——多轮对话每轮零记忆，模型对「接着改」
        // 「刚才那个文件」类指代全灭，goal loop 轮间反思也无素材。与 ChatAgent
        // 同口径消费 runTaskAgentTurn 传入的会话历史。
        $systemPrompt = $this->getSystemPrompt($params);
        // BUG-209 配套：工具面被档位裁剪后，基础提示词里的工具广告必须同步修正，
        // 否则模型照广告幻觉调用不存在的工具（ask 档全灭时尤甚）。
        if ($execTier === 'ask') {
            $systemPrompt .= "\n\n【当前执行档位：问答】本轮不附带任何工具。不要尝试调用工具或输出工具调用格式，直接用已有知识回答；需要读文件/执行命令才能确认的内容，明说无法在当前档位验证。";
        } elseif ($execTier === 'plan') {
            $systemPrompt .= "\n\n【当前执行档位：计划】本轮只有只读工具（read_file/grep/codebase_search/list_dir/glob_file_search）。禁止尝试 search_replace/run_terminal_cmd——它们本轮不存在；产出分析或计划，不要修改任何文件。";
        }

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];
        $history = $params['history_messages'] ?? [];
        if (is_array($history)) {
            foreach ($history as $msg) {
                if (!is_array($msg)) {
                    continue;
                }
                $role = (string)($msg['role'] ?? '');
                $content = (string)($msg['content'] ?? '');
                if (!in_array($role, ['user', 'assistant'], true) || $content === '') {
                    continue;
                }
                $messages[] = ['role' => $role, 'content' => $content];
            }
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];

        // 优先 ProviderRuntime 桥（接受 Api\AiModel 快照、内部水合实体）；
        // 直连原始 factory 只收实体模型，对快照会 TypeError
        $provider = null;
        $providerRuntime = $params['provider_runtime'] ?? null;
        if (\is_object($providerRuntime) && \method_exists($providerRuntime, 'getProvider')) {
            try {
                $provider = $providerRuntime->getProvider($model);
            } catch (\Throwable) {
                $provider = null;
            }
        }
        if ($provider === null) {
            $provider = ObjectManager::getInstance(\Weline\Ai\Service\Provider\ProviderRuntime::class)->getProvider($model);
        }

        $iteration = 0;
        $allToolCalls = [];
        $finalContent = '';
        $aiContent = '';
        $useStreamFull = method_exists($provider, 'generateStreamFull');

        while ($iteration < self::MAX_ITERATIONS) {
            $currentIteration = $iteration + 1;
            if ($streamCallback) {
                $streamCallback('iteration', ['iteration' => $currentIteration, 'max' => self::MAX_ITERATIONS]);
            }

            try {
                if ($streamCallback) {
                    $streamCallback('agent_status', ['status' => 'calling_ai', 'message' => __('正在调用 AI...')]);
                }

                if ($useStreamFull) {
                    $response = $provider->generateStreamFull($model, '', [
                        'messages' => $messages,
                        'tools' => $toolDefs,
                        'temperature' => (float) ($params['temperature'] ?? 0.3),
                        'max_tokens' => (int) ($params['max_tokens'] ?? 16000),
                        'timeout' => (int) ($params['timeout'] ?? 180),
                    ]);
                } else {
                    $response = $provider->generate($model, '', [
                        'messages' => $messages,
                        'tools' => $toolDefs,
                        'temperature' => (float) ($params['temperature'] ?? 0.3),
                        'max_tokens' => (int) ($params['max_tokens'] ?? 16000),
                    ]);
                }

                $aiContent = $response['content'] ?? '';

                if (empty($response['tool_calls'])) {
                    $finalContent = $aiContent;
                    break;
                }

                $assistantMsg = $response['assistant_message'] ?? [
                    'role' => 'assistant',
                    'content' => $aiContent,
                    'tool_calls' => $response['tool_calls'],
                ];
                $messages[] = $assistantMsg;

                foreach ($response['tool_calls'] as $tc) {
                    $name = $tc['name'] ?? $tc['function']['name'] ?? '';
                    $args = $tc['arguments'] ?? $tc['function']['arguments'] ?? [];
                    $toolCallId = $tc['id'] ?? uniqid('tc_');

                    if (is_string($args)) {
                        $args = json_decode($args, true) ?? [];
                    }

                    $tool = $toolMap[$name] ?? null;
                    $result = ['error' => __('未找到工具：%{1}', [$name])];
                    if ($tool) {
                        try {
                            $result = $tool->execute($args);
                        } catch (\Throwable $e) {
                            $result = ['error' => $e->getMessage()];
                        }
                    }

                    $resultStr = is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_UNICODE);
                    $allToolCalls[] = ['name' => $name, 'arguments' => $args];

                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $toolCallId,
                        'content' => $resultStr,
                    ];
                }

                $iteration++;
            } catch (\Throwable $e) {
                $finalContent = __('执行失败: %{1}', [$e->getMessage()]);
                break;
            }
        }

        if ($finalContent === '' && $aiContent !== '') {
            $finalContent = $aiContent;
        }

        $agentResult = new AgentResult();
        $agentResult->success = true;
        $agentResult->content = $finalContent;
        $agentResult->toolCalls = $allToolCalls;
        return $agentResult;
    }

    public function supportsModel(string $modelCode): bool
    {
        return true;
    }

    public function getMaxIterations(): int
    {
        return self::MAX_ITERATIONS;
    }
}
