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
        // BUG-164 配套：单题裸对象形态宽容包装——模型把单题直接放 questions 位
        // （{"prompt":"..."} 顶层单对象，生产实证 sess=2427），数组包一层即可合法
        if (is_array($questions) && !array_is_list($questions)
            && (isset($questions['question']) || isset($questions['prompt']) || isset($questions['text']))) {
            $questions = [$questions];
        }
        if (!is_array($questions) || $questions === []) {
            return SkillResult::error('questions 必填且为非空数组。合法形态：{"questions":[{"question":"问题正文","options":[{"value":"a","label":"选项A"}],"allow_custom":true}]}——单题也必须数组包一层');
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
                // BUG-164：判决级文案——分层病因（无项目绑定 vs 项目缺配置）+合法出路。
                // 生产实证 sess=2523 裸文案下模型下一步转头撞 question 键名幻觉——
                // 错误链连环因为第一层病因根本没被消化（无项目会话 target=report 注定无解）。
                $boundProject = (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID);
                if ($boundProject <= 0) {
                    return SkillResult::error('target=report 不可用：当前会话未绑定项目，汇报会话依附项目存在（终局性拒绝，同参数重试必然同结果）。出路：改用默认 target=current 投当前会话提问');
                }
                return SkillResult::error('target=report 不可用：绑定项目（#' . $boundProject . '）未配置汇报会话，且当前会话 channel 非 web 无法自动绑定。出路：①改用默认 target=current 投当前会话提问；②用户在 web 会话首次调用 target=report 会自动绑定该会话为汇报会话（无需重跑 team.setup——它对已存在项目是破坏性操作：整组覆盖 config.team、重复创建流程草稿并重派 CEO 简报）');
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
            // BUG-164：宽容归一笔记透传——键名幻觉被吸收的实证回执，
            // 模型下次应按真 schema 书写（question/key/value/multi，非 prompt/id/allow_multiple）
            'normalized_notes' => $result['normalized_notes'] ?? null,
            'next' => $replyBack
                ? '问题已投到用户会话；用户回答后答案会作为新任务派单给你，无需等待，继续其他工作'
                : '问题已投递；用户点选/填写提交后答案会出现在会话中，到时按答案继续',
        ], '选择问题已投递（' . count((array)$result['questions']) . ' 题）');
    }

    /**
     * 项目 config.team.report_session_id（会话 project_id → 项目 config）
     *
     * BUG-274 懒绑定：项目手工/种子创建时无 config.team 键，report 通道注定无解。
     * 满足懒绑定条件（channel=web 的交互会话+project_id>0+report_session_id 未配置）
     * 时把当前会话 id 合并写入项目 config——web 会话即用户在场会话，语义与
     * team.setup 的 report_session_id=发起会话 完全一致。合并而非覆盖：
     * 只补 team.report_session_id 单键，绝不整组重建 config.team（重跑
     * team.setup 对有组织项目是破坏性操作，这是「无配置→无路」死路的根源教训）。
     */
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
            $configured = (int)($cfg['team']['report_session_id'] ?? 0);
            if ($configured > 0) {
                return $configured;
            }
            // 懒绑定：交互 web 会话 + 项目未配置 → 本会话即用户会话，可直接当汇报会话
            if ((string)$session->getData(AgentChatSession::schema_fields_CHANNEL) !== AgentChatSession::CHANNEL_WEB) {
                return 0;
            }
            $sessionId = (int)($session->getData(AgentChatSession::schema_fields_SESSION_ID) ?: $session->getId());
            if ($sessionId <= 0) {
                return 0;
            }
            $cfg['team'] = is_array($cfg['team'] ?? null) ? $cfg['team'] : [];
            $cfg['team']['report_session_id'] = $sessionId;
            $project->setData(AgentProject::schema_fields_CONFIG_JSON, $cfg);
            $project->save();
            return $sessionId;
        } catch (\Throwable) {
            return 0;
        }
    }
}
