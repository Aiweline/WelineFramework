<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Framework\Manager\ObjectManager;

/**
 * 聊天选择问题服务——「智能体提问、用户点选/自定义回答」的结构化载体。
 *
 * 选择问题 = 一条 system 消息（team_report 同族）：
 *   meta_json.kind=choice_question，含 question_id/questions/reply_to/status/answers；
 *   content 为纯文本版问题清单（降级渲染 + LLM 上下文可读）。
 * 用户回答经 POST /chat/answer：写 user 消息（meta.kind=choice_answer）+
 * markAnswered 回填问题卡，reply_to 存在时答案派单回提问角色。
 */
class ChoiceQuestionService
{
    public const KIND = 'choice_question';
    public const ANSWER_KIND = 'choice_answer';
    public const MAX_QUESTIONS = 6;
    public const MAX_OPTIONS = 8;

    public function __construct(
        private ?ChatSessionManager $sessionManager = null,
        private ?AgentChatMessage $messageModel = null,
        private ?AgentChatSession $sessionModel = null,
    ) {
    }

    /* ================= 纯文本降级渲染 ================= */

    /** 问题集 → 纯文本（content 落库；LLM 上下文/不支持卡片的端可读） */
    public function composeContent(array $questions): string
    {
        $lines = ['【请你确认以下信息】'];
        $i = 0;
        foreach ($questions as $q) {
            $i++;
            $lines[] = $i . '. ' . (string)($q['question'] ?? '');
            $opts = is_array($q['options'] ?? null) ? $q['options'] : [];
            $letters = 'ABCDEFGH';
            foreach (array_values($opts) as $j => $o) {
                $letter = $letters[$j] ?? (string)($j + 1);
                $lines[] = '   ' . $letter . ') ' . (string)($o['label'] ?? $o['value'] ?? '');
            }
            if (!empty($q['allow_custom'])) {
                $lines[] = '   （也可自由填写）';
            }
        }
        $lines[] = '请点选卡片选项或直接回复你的答案。';
        return implode("\n", $lines);
    }

    /* ================= 提问 ================= */

    /**
     * 校验并规范化问题集。返回 [ok, questions|error]——key 缺省自动 q1..qn。
     */
    public function normalizeQuestions(array $raw): array
    {
        if ($raw === []) {
            return [false, 'questions 不能为空'];
        }
        if (count($raw) > self::MAX_QUESTIONS) {
            return [false, '一次最多 ' . self::MAX_QUESTIONS . ' 个问题（当前 ' . count($raw) . ' 个）'];
        }
        $out = [];
        $i = 0;
        foreach ($raw as $q) {
            if (!is_array($q)) {
                return [false, '每个问题必须是对象'];
            }
            $i++;
            $text = trim((string)($q['question'] ?? ''));
            if ($text === '') {
                return [false, '第 ' . $i . ' 个问题缺少 question 文本'];
            }
            $key = trim((string)($q['key'] ?? ''));
            if ($key === '') {
                $key = 'q' . $i;
            }
            $options = [];
            foreach ((array)($q['options'] ?? []) as $o) {
                if (!is_array($o)) {
                    continue;
                }
                $value = trim((string)($o['value'] ?? ''));
                $label = trim((string)($o['label'] ?? ''));
                if ($value === '' && $label === '') {
                    continue;
                }
                if ($value === '') {
                    $value = $label;
                }
                if ($label === '') {
                    $label = $value;
                }
                $opt = ['value' => $value, 'label' => $label];
                $hint = trim((string)($o['hint'] ?? ''));
                if ($hint !== '') {
                    $opt['hint'] = $hint;
                }
                $options[] = $opt;
            }
            if (count($options) > self::MAX_OPTIONS) {
                return [false, '问题「' . $text . '」选项最多 ' . self::MAX_OPTIONS . ' 个'];
            }
            if ($options === [] && empty($q['allow_custom'])) {
                return [false, '问题「' . $text . '」既无选项也未允许自定义回答（allow_custom）'];
            }
            $out[] = [
                'key' => $key,
                'question' => $text,
                'options' => $options,
                'allow_custom' => array_key_exists('allow_custom', $q) ? (bool)$q['allow_custom'] : true,
                'required' => array_key_exists('required', $q) ? (bool)$q['required'] : true,
                'multi' => false,
            ];
        }
        return [true, $out];
    }

    /**
     * 向会话投入选择问题。返回 [ok, payload|error]：
     * payload = {message_id, question_id, questions, target_session_id}
     *
     * $opts: asker(role_code/role_name)、reply_to(array|null)
     */
    public function ask(int $sessionId, array $questions, array $opts = []): array
    {
        [$ok, $result] = $this->normalizeQuestions($questions);
        if (!$ok) {
            return [false, $result];
        }
        $questions = $result;

        $session = $this->loadSession($sessionId);
        if (!$session) {
            return [false, '目标会话不存在: ' . $sessionId];
        }

        $questionId = 'q' . time() . substr(bin2hex(random_bytes(4)), 0, 4);
        $meta = [
            'kind' => self::KIND,
            'question_id' => $questionId,
            'asker' => [
                'role_code' => (string)($opts['asker']['role_code'] ?? ''),
                'role_name' => (string)($opts['asker']['role_name'] ?? ''),
            ],
            'questions' => $questions,
            'reply_to' => is_array($opts['reply_to'] ?? null) ? $opts['reply_to'] : null,
            'target_session_id' => $sessionId,
            'status' => 'pending',
            'answers' => null,
            'created_at' => time(),
        ];
        try {
            $msg = ($this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class))
                ->addMessage(
                    $session,
                    AgentChatMessage::ROLE_SYSTEM,
                    $this->composeContent($questions),
                    [],
                    '',
                    '',
                    ['meta_json' => $meta]
                );
        } catch (\Throwable $e) {
            return [false, '问题消息写入失败: ' . $e->getMessage()];
        }
        return [true, [
            'message_id' => (int)$msg->getId(),
            'question_id' => $questionId,
            'questions' => $questions,
            'target_session_id' => $sessionId,
        ]];
    }

    /* ================= 回答 ================= */

    public function findByQuestionId(string $questionId): ?AgentChatMessage
    {
        $questionId = trim($questionId);
        if ($questionId === '') {
            return null;
        }
        try {
            $proto = $this->messageModel ?? ObjectManager::getInstance(AgentChatMessage::class);
            // meta_json LIKE 足够（question_id 唯一含时间熵）；行数少无性能问题
            $row = (clone $proto)->reset()->clearQuery()
                ->where(AgentChatMessage::schema_fields_META_JSON, '%"question_id":"' . $questionId . '"%', 'LIKE')
                ->find()->fetch();
            return ($row && $row->getId()) ? $row : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** 读消息 meta（数组或空） */
    public function readMeta(AgentChatMessage $msg): array
    {
        $raw = $msg->getData(AgentChatMessage::schema_fields_META_JSON);
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string)$raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /** 回填已答态：status=answered + answers + answered_at + 答案展示文本 */
    public function markAnswered(AgentChatMessage $msg, array $answers, string $displayText): void
    {
        $meta = $this->readMeta($msg);
        $meta['status'] = 'answered';
        $meta['answers'] = $answers;
        $meta['answer_text'] = $displayText;
        $meta['answered_at'] = time();
        $msg->setData(AgentChatMessage::schema_fields_META_JSON, json_encode($meta, JSON_UNESCAPED_UNICODE));
        $msg->save();
    }

    private function loadSession(int $sessionId): ?AgentChatSession
    {
        try {
            $proto = $this->sessionModel ?? ObjectManager::getInstance(AgentChatSession::class);
            $s = (clone $proto)->reset()->clearQuery()
                ->where(AgentChatSession::schema_fields_SESSION_ID, $sessionId)
                ->find()->fetch();
            return ($s && $s->getId()) ? $s : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
