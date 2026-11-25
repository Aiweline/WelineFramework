<?php

declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Service\ChoiceQuestionService;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\Framework\Manager\ObjectManager;

/**
 * 聊天选择问题技能（chat.ask）——向用户抛出结构化选项卡，用户点选或自定义回答。
 *
 * 什么时候用：
 * - 需要用户确认/决策的关键信息（团队规模、方案取舍、是否继续……）——不要纯文本逐条追问；
 * - 一次最多 6 题、每题最多 8 选项；没有合适选项的开放题设 allow_custom 让用户自由填；
 * - target=current（默认）投当前会话；target=report 投项目汇报会话（牵头人异步向用户提问），
 *   reply_back=true 时用户答案会作为任务派单回你（异步回路）。
 *
 * 回答路由：交互场景（当前会话）用户提交后驱动会话正常回合；reply_back 场景答案经
 * POST /chat/answer 派回提问角色，不打断用户手头会话。
 */
class ChatAskSkill implements SkillInterface
{
    public function __construct(
        private ?ChoiceQuestionService $choiceService = null,
    ) {
    }

    public function getCode(): string
    {
        return 'chat.ask';
    }

    public function getName(): string
    {
        return (string)__('聊天选择问题');
    }

    public function getDescription(): string
    {
        return (string)__('向用户抛出结构化选择问题卡（点选或自定义回答）：需要用户确认关键信息/决策时使用，一次 1-6 题每题最多 8 选项；target=report+reply_back 可异步向用户提问并把答案派单回本角色');
    }

    public function getCategory(): string
    {
        return 'agent';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'questions' => [
                    'type' => 'array',
                    'description' => (string)__('问题集（必填，1-6 题）：每项 {key?, question(必填), options?: [{value,label,hint?}](最多8个), allow_custom?: bool(默认true), required?: bool(默认true)}；无选项的开放题务必 allow_custom=true'),
                    'items' => ['type' => 'object'],
                ],
                'target' => [
                    'type' => 'string',
                    'enum' => ['current', 'report'],
                    'description' => (string)__('投递目标：current=当前会话（默认）；report=项目汇报会话（牵头人异步向用户提问）'),
                ],
                'reply_back' => [
                    'type' => 'boolean',
                    'description' => (string)__('true=用户答案作为任务派单回本角色（异步回路，配合 target=report 使用）；false=答案在用户会话内驱动正常回合（默认）'),
                ],
            ],
            'required' => ['questions'],
        ];
    }

    public function getPermissionRequired(): array
    {
        return [];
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

    public function execute(array $params, SkillContext $context): SkillResult
    {
        $questions = $params['questions'] ?? null;
        // 宽容解析：LLM 偶尔把数组序列化成 JSON 字符串
        if (is_string($questions)) {
            $decoded = json_decode($questions, true);
            if (is_array($decoded)) {
                $questions = $decoded;
            }
        }
        if (!is_array($questions) || $questions === []) {
            return SkillResult::error('questions 必填且为非空数组（每项至少含 question 文本）');
        }

        $session = $context->getSession();
        $sessionId = (int)($session->getData(AgentChatSession::schema_fields_SESSION_ID) ?: $session->getId());
        $target = strtolower(trim((string)($params['target'] ?? 'current')));
        if (!in_array($target, ['current', 'report'], true)) {
            $target = 'current';
        }
        $replyBack = (bool)($params['reply_back'] ?? false);

        // 解析目标会话
        $targetSessionId = $sessionId;
        if ($target === 'report') {
            $reportSessionId = $this->resolveReportSessionId($session);
            if ($reportSessionId <= 0) {
                return SkillResult::error('target=report 但项目未配置汇报会话（config.team.report_session_id）——本项目可能非 team.setup 创建');
            }
            $targetSessionId = $reportSessionId;
        }

        $role = $context->getRole();
        $asker = [
            'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
            'role_name' => (string)($role->getData(AgentRole::schema_fields_NAME) ?: $role->getData(AgentRole::schema_fields_CODE)),
        ];
        $replyTo = null;
        if ($replyBack) {
            // fail-fast：答案回路靠项目派单（dispatch 强制 project-bound），
            // 无项目会话开了 reply_back 注定转达失败——与其让用户答完才报「转达失败」，不如提问时就拒绝
            $askerProjectId = (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID);
            if ($askerProjectId <= 0) {
                return SkillResult::error('reply_back=true 需要当前会话绑定项目（答案经项目派单回路返回）；非项目会话请用默认的交互式回答（reply_back=false）');
            }
            $replyTo = [
                'role_code' => $asker['role_code'],
                'role_id' => (int)($role->getData(AgentRole::schema_fields_ROLE_ID) ?: $role->getId()),
                'project_id' => $askerProjectId,
            ];
        }

        $service = $this->choiceService ?? ObjectManager::getInstance(ChoiceQuestionService::class);
        [$ok, $result] = $service->ask($targetSessionId, $questions, [
            'asker' => $asker,
            'reply_to' => $replyTo,
        ]);
        if (!$ok) {
            return SkillResult::error((string)$result);
        }

        return SkillResult::success([
            'message_id' => $result['message_id'],
            'question_id' => $result['question_id'],
            'questions' => $result['questions'],
            'target_session_id' => $result['target_session_id'],
            'asker' => $asker,
            'reply_back' => $replyBack,
            'next' => $replyBack
                ? '问题已投到用户会话；用户回答后答案会作为新任务派单给你，无需等待，继续其他工作'
                : '问题已投递；用户点选/填写提交后答案会出现在会话中，到时按答案继续',
        ], '选择问题已投递（' . count((array)$result['questions']) . ' 题）');
    }

    /** 项目 config.team.report_session_id（会话 project_id → 项目 config） */
    private function resolveReportSessionId(AgentChatSession $session): int
    {
        $projectId = (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID);
        if ($projectId <= 0) {
            return 0;
        }
        try {
            $proto = ObjectManager::getInstance(AgentProject::class);
            $project = (clone $proto)->reset()->clearQuery()
                ->where(AgentProject::schema_fields_PROJECT_ID, $projectId)
                ->find()->fetch();
            if (!$project || !$project->getId()) {
                return 0;
            }
            $cfg = $project->getConfig();
            return (int)($cfg['team']['report_session_id'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }
}
