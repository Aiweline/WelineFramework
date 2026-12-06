<?php

declare(strict_types=1);

namespace Weline\Agent\Service\Resumable;

use Weline\Agent\Service\AgentRuntimeService;
use Weline\Framework\Runtime\Resumable\ResumableTaskAccessDeniedException;
use Weline\Framework\Runtime\Resumable\ResumableTaskContextInterface;
use Weline\Framework\Runtime\Resumable\ResumableTaskStartHandlerInterface;
use Weline\Framework\Runtime\Resumable\ResumableTaskStatus;
use Weline\Framework\Runtime\Resumable\TaskCheckpoint;
use Weline\Framework\Runtime\Resumable\TaskEffectState;
use Weline\Framework\Runtime\Resumable\TaskOwner;
use Weline\Framework\Runtime\Resumable\TaskPolicy;
use Weline\Framework\Runtime\Resumable\TaskResult;
use Weline\Framework\Runtime\Resumable\TaskStartRequest;

/**
 * 通用智能体对话回合（detached, replayable）
 *
 * 承载 Weline_Agent 角色会话：session/role/model/project 解析、
 * 项目标记注入、工具循环与统一事件流（agent_info/chunk/tool_call/
 * tool_result/done）全部由 AgentRuntimeService + AgentEngine 完成。
 *
 * 与 ai.chat_generation 的差异：本任务面向「角色化智能体会话」，
 * 消息持久化在 weline_agent_chat_message，前端经事件流增量渲染。
 */
final class AgentChatTurnTaskHandler implements ResumableTaskStartHandlerInterface
{
    private const TYPE_CODE = 'agent.chat_turn';
    private const MAX_MESSAGE_BYTES = 16_384;
    private const MAX_RESPONSE_BYTES = 1_048_576;
    private const EFFECT_KEY = 'agent_chat_turn';

    public function __construct(private readonly AgentRuntimeService $runtime)
    {
    }

    public function typeCode(): string
    {
        return self::TYPE_CODE;
    }

    public function prepareStart(TaskOwner $owner, array $input): TaskStartRequest
    {
        if (!$this->isChatOwner($owner)) {
            throw new ResumableTaskAccessDeniedException('Agent chat turn requires a valid browser owner.');
        }

        $message = $this->requiredString($input, 'message', self::MAX_MESSAGE_BYTES);
        $requestId = $this->requiredIdentifier($input, 'request_id');

        $turn = [
            'prompt' => $message,
            'session_id' => $this->optionalInt($input, 'session_id'),
            'role_id' => $this->optionalInt($input, 'role_id'),
            'role_code' => $this->optionalString($input, 'role_code', 64),
            'model_code' => $this->optionalString($input, 'model_code', 128),
            'project_id' => $this->optionalInt($input, 'project_id'),
            'agent_code' => $this->optionalString($input, 'agent_code', 64),
            'website_id' => $this->optionalInt($input, 'website_id'),
            'mode' => $this->optionalString($input, 'mode', 32),
            'account_id' => $this->optionalInt($input, 'account_id'),
            'demo_mode' => !empty($input['demo_mode']),
            'system_prompt_override' => $this->optionalString($input, 'system_prompt_override', 8192),
            'channel' => $this->optionalString($input, 'channel', 32) ?? 'web',
            'context_id' => $this->optionalString($input, 'context_id', 128),
            'work_mode' => $this->optionalString($input, 'work_mode', 128),
            'exec_tier' => $this->optionalString($input, 'exec_tier', 16),
            'mentions' => $this->optionalArray($input, 'mentions', 20),
            'images' => $this->optionalArray($input, 'images', 8),
            'kb_ids' => $this->optionalArray($input, 'kb_ids', 50),
            // 流程画布 scope：{flow_id,node_key?}，持久化到会话 metadata 供 flow.canvas 技能做写权限隔离
            'flow_scope' => $this->optionalArray($input, 'flow_scope', 5),
        ];
        // 沙盒开关（仅个人会话生效；缺省不下发，沿用会话/项目配置）
        if (array_key_exists('sandbox', $input)) {
            $turn['sandbox'] = (bool)$input['sandbox'];
        }
        // 目标循环（OPS goal_loop 对齐）：多轮推进至「目标达成」/轮数上限
        if (array_key_exists('goal_loop', $input) && !empty($input['goal_loop'])) {
            $turn['goal_loop'] = true;
            $maxRounds = (int)($input['goal_max_rounds'] ?? 0);
            if ($maxRounds > 0) {
                $turn['goal_max_rounds'] = min($maxRounds, 20);
            }
        }
        // BUG-284：choice_answer 流式化——/answer 验证前置后由 runtime_task 驱动回合，
        // 答案 meta（kind/answer_ref/answers）经信服务端验证的输入透传并入用户消息 meta_json。
        // 白名单严格形状校验：客户端不可注入任意 meta 键（污染渲染/结算语义面）。
        $metaExtra = $input['meta_json_extra'] ?? null;
        if (is_string($metaExtra) && $metaExtra !== '') {
            $metaExtra = json_decode($metaExtra, true);
        }
        if (is_array($metaExtra) && ($metaExtra['kind'] ?? '') === 'choice_answer') {
            $answerRef = trim((string)($metaExtra['answer_ref'] ?? ''));
            $answers = $metaExtra['answers'] ?? null;
            if ($answerRef !== '' && strlen($answerRef) <= 128 && is_array($answers) && count($answers) <= 20
                && strlen((string)json_encode($answers)) <= 16384) {
                $turn['meta_json_extra'] = [
                    'kind' => 'choice_answer',
                    'answer_ref' => $answerRef,
                    'answers' => $answers,
                ];
            }
        }

        return new TaskStartRequest(
            input: [
                'turn' => $turn,
                'request_id' => $requestId,
            ],
            businessKey: 'agent.chat:' . hash('sha256', $owner->principal . "\0" . $requestId),
            policy: TaskPolicy::defaults(),
        );
    }

    /** 与 ai.chat_generation 同一浏览器 owner 口径：frontend 会话或 backend 登录主体 */
    private function isChatOwner(TaskOwner $owner): bool
    {
        if ($owner->area === 'backend') {
            return str_starts_with($owner->principal, 'backend:')
                && $owner->sessionId !== null
                && $owner->sessionId !== '';
        }

        if ($owner->area !== 'frontend') {
            return false;
        }

        if (str_starts_with($owner->principal, 'frontend:')) {
            return true;
        }

        $sessionId = $owner->sessionId;
        return $sessionId !== null
            && $sessionId !== ''
            && hash_equals('session:' . $sessionId, $owner->principal);
    }

    public function execute(
        ResumableTaskContextInterface $context,
        array $input,
        ?TaskCheckpoint $checkpoint,
    ): TaskResult {
        $turn = is_array($input['turn'] ?? null) ? $input['turn'] : [];
        $promptHash = hash('sha256', (string)($turn['prompt'] ?? ''));
        // 并发回合护栏：UI 发送走 runtime_task 而非 Chat::postStream——断线/刷新后
        // 旧回合仍在服务端跑完（ignore_user_abort），此时二次发送必须被拦，
        // 否则同会话出现两个交错回合。300s 活性窗口与侧栏色点同口径。
        $turn['guard_concurrent'] = true;

        if ($checkpoint?->cursor === 'generated') {
            $response = (string)($checkpoint->state['response'] ?? '');
            if ($response !== '') {
                return TaskResult::completed([
                    'message' => $response,
                    'recovered_from_checkpoint' => true,
                ]);
            }
        }

        $effect = $context->reserveEffect(self::EFFECT_KEY);
        if ($effect->alreadyExisted) {
            if ($effect->state === TaskEffectState::APPLIED) {
                $response = (string)($effect->result['response'] ?? '');
                if ($response !== '') {
                    $context->saveCheckpoint('generated', [
                        'prompt_hash' => $promptHash,
                        'response' => $response,
                        'effect_key' => self::EFFECT_KEY,
                    ]);
                    return TaskResult::completed([
                        'message' => $response,
                        'recovered_from_effect_ledger' => true,
                    ]);
                }
            }

            $context->markEffectUnknown(self::EFFECT_KEY);
            return new TaskResult(
                ResumableTaskStatus::RECOVERY_UNSAFE,
                [
                    'attempt' => $context->attempt(),
                    'effect_key' => self::EFFECT_KEY,
                    'prompt_hash' => $promptHash,
                ],
                'external_effect_unknown',
                (string)__('智能体回合在确认结果前中断，无法安全重试。'),
            );
        }

        $context->saveCheckpoint('before_turn', [
            'prompt_hash' => $promptHash,
            'effect_key' => self::EFFECT_KEY,
            'request_id' => (string)($input['request_id'] ?? ''),
        ]);

        if ($checkpoint !== null) {
            $context->emit('attempt_reset', [
                'attempt' => $context->attempt(),
                'reason' => 'runner_recovered',
            ]);
        }

        $response = '';
        $resolvedSessionId = 0;
        $turn['on_event'] = function (string $type, array $data = []) use ($context, &$resolvedSessionId): void {
            $context->throwIfStopRequested();
            $context->heartbeat();
            if ($type === 'agent_info' && isset($data['session_id'])) {
                $resolvedSessionId = (int)$data['session_id'];
            }
            // 统一事件协议：type 直接作为事件名，attempt 随包携带
            $context->emit($type, ['attempt' => $context->attempt()] + $data);
        };
        $turn['stream_callback'] = function (string $content) use (&$response, $context): void {
            $context->throwIfStopRequested();
            $context->heartbeat();
            if ($content === '') {
                return;
            }
            if (strlen($response) + strlen($content) > self::MAX_RESPONSE_BYTES) {
                throw new \RuntimeException('Agent chat turn exceeds the resumable runtime response limit.');
            }
            $response .= $content;
            $context->emit('chunk', [
                'attempt' => $context->attempt(),
                'chunk' => $content,
            ]);
        };
        // 长耗时无事件区间（如工具审批轮询 120s）需要主动续约 runner 租约，
        // 否则 runnerLeaseSeconds(15s) 过期会触发围栏失效/任务被回收
        $turn['heartbeat'] = static function () use ($context): void {
            $context->throwIfStopRequested();
            $context->heartbeat();
        };

        try {
            $result = $this->runtime->runTurn($turn);
        } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $e) {
            // BUG-71：协作停止原样上抛——RuntimeTaskRunner 结算 stopped，
            // 回合任务状态如实 cancelled 而非 failed（与 flow_run 同口径）。
            throw $e;
        } catch (\Throwable $e) {
            return TaskResult::failed(
                'agent_turn_failed',
                (string)__('智能体回合执行失败') . (\Weline\Agent\Service\ExceptionHumanizer::detail($e) !== '' ? '：' . \Weline\Agent\Service\ExceptionHumanizer::detail($e) : ''),
            );
        }

        $context->throwIfStopRequested();

        if (!$result->success) {
            return TaskResult::failed(
                'agent_turn_failed',
                (string)($result->error ?: 'Agent turn failed'),
                ['agent_code' => $result->agentCode ?? ''],
            );
        }

        $response = (string)$result->content;
        $context->completeEffect(self::EFFECT_KEY, ['response' => $response]);
        $context->saveCheckpoint('generated', [
            'prompt_hash' => $promptHash,
            'effect_key' => self::EFFECT_KEY,
            'response' => $response,
        ]);
        $context->emit('done', [
            'attempt' => $context->attempt(),
            'response_bytes' => strlen($response),
        ]);

        return TaskResult::completed([
            'message' => $response,
            'session_id' => $resolvedSessionId > 0 ? $resolvedSessionId : $this->extractSessionId($turn),
            'agent_code' => $result->agentCode ?? '',
            'model_code' => $result->modelCode ?? '',
            'goal' => $result->goal,
            'attempt' => $context->attempt(),
        ]);
    }

    /** runTurn 内部会解析/创建会话；从 turn 输入尽力回填 session_id 供前端关联 */
    private function extractSessionId(array $turn): int
    {
        return (int)($turn['session_id'] ?? 0);
    }

    /** @param array<string|int,mixed> $input */
    private function requiredString(array $input, string $key, int $maxBytes): string
    {
        $value = trim((string)($input[$key] ?? ''));
        if ($value === '' || strlen($value) > $maxBytes) {
            throw new \InvalidArgumentException('Invalid agent chat turn input: ' . $key);
        }
        return $value;
    }

    /** @param array<string|int,mixed> $input */
    private function requiredIdentifier(array $input, string $key): string
    {
        $value = trim((string)($input[$key] ?? ''));
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,95}$/', $value) !== 1) {
            throw new \InvalidArgumentException('Invalid agent chat turn input: ' . $key);
        }
        return $value;
    }

    /** @param array<string|int,mixed> $input */
    private function optionalString(array $input, string $key, int $maxBytes): ?string
    {
        $value = trim((string)($input[$key] ?? ''));
        if ($value === '') {
            return null;
        }
        if (strlen($value) > $maxBytes || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException('Invalid agent chat turn input: ' . $key);
        }
        return $value;
    }

    /**
     * @param array<string|int,mixed> $input
     * @return array<int|string,mixed>|null 结构化数组（mentions/images/kb_ids）；
     *   接受数组或 JSON 字符串，超限/非法返回 null
     */
    private function optionalArray(array $input, string $key, int $maxItems): ?array
    {
        $value = $input[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (!is_array($decoded)) {
                return null;
            }
            $value = $decoded;
        }
        if (!is_array($value) || count($value) > $maxItems) {
            return null;
        }
        // 大小兜底：序列化后不超过 512KB（图片 dataURL 在此之前已被前端压缩）
        if (strlen((string)json_encode($value)) > 524288) {
            return null;
        }
        return $value;
    }

    /** @param array<string|int,mixed> $input */
    private function optionalInt(array $input, string $key): int
    {
        $value = $input[$key] ?? 0;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int)$value;
        }
        return 0;
    }
}
