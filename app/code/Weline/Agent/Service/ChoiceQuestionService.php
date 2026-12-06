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
     * $notes（by-ref）：宽容归一纠正笔记，供成功回执教模型真 schema（BUG-164）。
     */
    public function normalizeQuestions(array $raw, ?array &$notes = null): array
    {
        if ($raw === []) {
            return [false, 'questions 不能为空'];
        }
        // BUG-164（2026-11-30）：键名幻觉宽容归一——生产画像实证模型高频臆造
        // prompt/id/allow_multiple 键（sess=2332 两连烧、sess=2523 三连烧，恢复
        // 链解剖显示模型靠自己历史成功载荷才偶然纠对）。裸拒绝虽能最终纠偏
        // 但每次先烧 1-2 个失败回合；宽容归一+回执 normalized_notes 是
        // 「止血+疫苗」双效：调用即成功，笔记教会真 schema。
        // 注意 single-object 形态（{question:...} 非数组包）在 ChatAskSkill 入口已包。
        $corrections = [];
        if (count($raw) > self::MAX_QUESTIONS) {
            return [false, '一次最多 ' . self::MAX_QUESTIONS . ' 个问题（当前 ' . count($raw) . ' 个）——减少问题数量后重试'];
        }
        $out = [];
        $i = 0;
        foreach ($raw as $q) {
            if (!is_array($q)) {
                return [false, '每个问题必须是对象 {question, options?, allow_custom?}——当前第 ' . ($i + 1) . ' 项不是对象'];
            }
            $i++;
            // 键名别名归一（幻觉高频键 → 真 schema 键）
            if (!isset($q['question'])) {
                foreach (['prompt', 'text', 'title'] as $alias) {
                    if (isset($q[$alias]) && trim((string)$q[$alias]) !== '') {
                        $q['question'] = $q[$alias];
                        $corrections[] = "第{$i}题键名已纠正：{$alias}→question";
                        break;
                    }
                }
            }
            if (!isset($q['key']) && isset($q['id'])) {
                $q['key'] = $q['id'];
                $corrections[] = "第{$i}题键名已纠正：id→key";
            }
            if (!isset($q['multi']) && array_key_exists('allow_multiple', $q)) {
                $q['multi'] = $q['allow_multiple'];
                $corrections[] = "第{$i}题键名已纠正：allow_multiple→multi";
            }
            $text = trim((string)($q['question'] ?? ''));
            if ($text === '') {
                return [false, '第 ' . $i . ' 个问题缺少 question 文本。合法形态：{"key":"q1","question":"问题正文","options":[{"value":"a","label":"选项A"}],"allow_custom":true}——question/options[].value/options[].label 是必填键，prompt/id 等臆造键虽被宽容归一但请按真 schema 书写'];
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
                // 选项键名别名（幻觉实证：{"id":"a","label":"..."}）
                if (!isset($o['value']) && isset($o['id'])) {
                    $o['value'] = $o['id'];
                    if (!in_array("选项键名 id→value", $corrections, true)) {
                        $corrections[] = '选项键名 id→value';
                    }
                }
                if (!isset($o['label']) && isset($o['text'])) {
                    $o['label'] = $o['text'];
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
                // v2 schema：选项描述行 + 推荐标记 + 图标（chat.ask 卡片大卡渲染）
                $desc = trim((string)($o['description'] ?? $o['desc'] ?? ''));
                if ($desc !== '') {
                    $opt['description'] = $desc;
                }
                if (!empty($o['recommended'])) {
                    $opt['recommended'] = true;
                }
                $icon = trim((string)($o['icon'] ?? ''));
                if ($icon !== '') {
                    $opt['icon'] = $icon;
                }
                $options[] = $opt;
            }
            if (count($options) > self::MAX_OPTIONS) {
                return [false, '问题「' . $text . '」选项最多 ' . self::MAX_OPTIONS . ' 个'];
            }
            if ($options === [] && empty($q['allow_custom'])) {
                return [false, '问题「' . $text . '」既无选项也未允许自定义回答。两条出路：①补 options 数组（[{"value":"a","label":"选项A"},...] 最多 8 个）；②开放题加 "allow_custom":true 让用户自由填写'];
            }
            $row = [
                'key' => $key,
                'question' => $text,
                'options' => $options,
                'allow_custom' => array_key_exists('allow_custom', $q) ? (bool)$q['allow_custom'] : true,
                'required' => array_key_exists('required', $q) ? (bool)$q['required'] : true,
                // BUG-164：multi 尊重入参（原硬编码 false 吞掉 allow_multiple 语义）
                'multi' => array_key_exists('multi', $q) ? (bool)$q['multi'] : false,
            ];
            // v2 schema：题目级 Tab 分组 / 图片附件 / 多行自定义输入
            $category = trim((string)($q['category'] ?? ''));
            if ($category !== '') {
                $row['category'] = $category;
            }
            if (!empty($q['allow_attach'])) {
                $row['allow_attach'] = true;
            }
            if (!empty($q['custom_multiline'])) {
                $row['custom_multiline'] = true;
            }
            $out[] = $row;
        }
        $notes = $corrections;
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
        $normNotes = [];
        [$ok, $result] = $this->normalizeQuestions($questions, $normNotes);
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
        // R274：限时询问——expire_at 到期未答则由 ChoiceTimeoutService 按 operation
        // 执行最优解默认动作（用户原话：询问都会有时间限制默认五分钟，过了就智能体
        // 自己按照最优解处理）。operation 同时是「答案即操作」通道：用户作答后服务端
        // 直接按答案执行，不烧 LLM 回合。
        $timeout = (int)($opts['timeout_seconds'] ?? 0);
        if ($timeout > 0) {
            $meta['expire_at'] = time() + $timeout;
            $meta['timeout_seconds'] = $timeout;
        }
        if (is_array($opts['operation'] ?? null)) {
            $meta['operation'] = $opts['operation'];
        }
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
            // BUG-164：宽容归一纠正笔记回执——调用虽成功，模型须知道自己哪些
            // 键名是臆造的、真 schema 怎么写（止血+疫苗双效，防键名幻觉固化）
            'normalized_notes' => $normNotes !== [] ? $normNotes : null,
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

    /**
     * 扫描已过期的 pending 限时问题（R274）。
     * meta_json LIKE 粗筛 + PHP 精确比对 expire_at；返回 [AgentChatMessage,...]。
     */
    public function findExpiredPending(int $limit = 20): array
    {
        $out = [];
        try {
            $proto = $this->messageModel ?? ObjectManager::getInstance(AgentChatMessage::class);
            $rows = (clone $proto)->reset()->clearQuery()
                ->where(AgentChatMessage::schema_fields_META_JSON, '%"status":"pending"%', 'LIKE')
                ->where(AgentChatMessage::schema_fields_META_JSON, '%"expire_at"%', 'LIKE')
                ->order(AgentChatMessage::schema_fields_MESSAGE_ID, 'DESC')
                ->limit(200)
                ->select()->fetchArray();
            $now = time();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $meta = json_decode((string)($row[AgentChatMessage::schema_fields_META_JSON] ?? ''), true);
                if (!is_array($meta) || ($meta['kind'] ?? '') !== self::KIND) {
                    continue;
                }
                if (($meta['status'] ?? '') !== 'pending') {
                    continue;
                }
                $expireAt = (int)($meta['expire_at'] ?? 0);
                if ($expireAt <= 0 || $now < $expireAt) {
                    continue;
                }
                $msg = clone $proto;
                foreach ($row as $k => $v) {
                    $msg->setData((string)$k, $v);
                }
                $out[] = $msg;
                if (count($out) >= $limit) {
                    break;
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /** 回填已答态（重载标记：expired/timeout 处理路径复用） */
    public function markResolved(AgentChatMessage $msg, string $status, array $extra = []): void
    {
        $meta = $this->readMeta($msg);
        $meta['status'] = $status;
        foreach ($extra as $k => $v) {
            $meta[$k] = $v;
        }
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
