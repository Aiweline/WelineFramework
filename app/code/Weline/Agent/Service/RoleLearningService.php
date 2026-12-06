<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * 角色自优化学习：把运行踩坑沉淀为方法级经验，追加到角色并注入后续提示。
 * 只存方法抽象，不存一次性具体操作流水账。
 */
class RoleLearningService
{
    public const NOTES_CAP = 20;

    public static function abstractCandidate(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '' || mb_strlen($text) < 6) {
            return '';
        }
        // 明显一次性操作/具体坐标不沉淀为角色方法：路径、URL、行号、命令片段。
        if (preg_match('~(?:https?://|/[^\s]+\.(?:php|py|js|ts|sql|log|md)|第\s*\d+\s*行|`[^`]+`)~u', $text)) {
            return '';
        }
        // 方法级经验通常带有原则/顺序/禁区；没有这些信号时不硬学，避免流水账污染角色。
        if (!preg_match('/(先|再|必须|禁止|不要|遇到|验证|复验|抽象|优先|拒绝|确认|兜底|降级|检查)/u', $text)) {
            return '';
        }
        return mb_substr($text, 0, 120);
    }

    /** @param array<int,array<string,mixed>> $notes */
    public static function appendToNotes(array &$notes, string $lesson, string $source = ''): bool
    {
        $lesson = trim(preg_replace('/\s+/u', ' ', $lesson) ?? '');
        if (mb_strlen($lesson) < 6) {
            return false;
        }
        $lesson = mb_substr($lesson, 0, 160);
        foreach ($notes as $note) {
            if (($note['lesson'] ?? '') === $lesson) {
                return false;
            }
        }
        $notes[] = [
            'lesson' => $lesson,
            'source' => mb_substr($source, 0, 120),
            'at' => time(),
        ];
        if (count($notes) > self::NOTES_CAP) {
            $notes = array_slice($notes, -self::NOTES_CAP);
        }
        return true;
    }

    /** @param array<int,array<string,mixed>> $notes */
    public static function promptBlock(bool $enabled, array $notes, int $limit = 10): string
    {
        if (!$enabled || $notes === []) {
            return '';
        }
        $lines = [];
        foreach (array_slice($notes, -$limit) as $note) {
            $lesson = trim((string)($note['lesson'] ?? ''));
            if ($lesson !== '') {
                $lines[] = '- ' . $lesson;
            }
        }
        if ($lines === []) {
            return '';
        }
        return "【本角色经验教训·方法级】（运行中自学习累积，优先遵守）\n" . implode("\n", $lines);
    }

    /** 从 REFLECT/SOP 候选文本学习；返回是否追加。失败静默不阻塞主流程。 */
    public function learnFromReflection(int $roleId, string $kind, string $content, string $source): bool
    {
        if ($roleId <= 0) {
            return false;
        }
        $lesson = self::abstractCandidate($content);
        if ($lesson === '') {
            return false;
        }
        return $this->appendLearnedLesson($roleId, $lesson, $kind . ':' . $source);
    }

    /** 工具失败 → 方法级经验。只覆盖可泛化的受控失败模式；未知错误不硬学。 */
    public static function lessonFromToolFailure(string $skillCode, string $error): string
    {
        $error = trim(preg_replace('/\s+/u', ' ', $error) ?? '');
        if ($error === '') {
            return '';
        }
        if (str_contains($error, 'taskSpace') && (str_contains($error, 'already exists') || str_contains($error, 'belongs to the user'))) {
            return '遇到共享浏览器工作空间归属冲突时，必须先检查归属并换用独立空间或请求授权，禁止抢占。';
        }
        if (str_contains($error, '路径越界') || str_contains($error, '外部文件必须') || str_contains($error, '外部资料只读')) {
            return '遇到外部文件访问被拒时，必须先确认资料已显式授权并只读引用，禁止绕过工作区边界。';
        }
        if (str_contains($error, '命令不在白名单') || str_contains($error, 'Permission denied') || str_contains($error, '权限拒绝')) {
            return '遇到工具或命令权限受限时，必须先改用已授权工具或申请授权，禁止寻找绕过路径。';
        }
        return '';
    }

    /** 从工具失败学习；返回是否追加。失败静默不阻塞主流程。 */
    public function learnFromToolFailure(int $roleId, string $skillCode, string $error, string $source): bool
    {
        $lesson = self::lessonFromToolFailure($skillCode, $error);
        if ($lesson === '') {
            return false;
        }
        return $this->appendLearnedLesson($roleId, $lesson, 'tool_failure:' . $source);
    }

    private function appendLearnedLesson(int $roleId, string $lesson, string $source): bool
    {
        try {
            $role = ObjectManager::getInstance(AgentRole::class)->clearData()->load($roleId);
            if (!$role->getId()) {
                return false;
            }
            if (!(bool)$role->getData(AgentRole::schema_fields_SELF_OPTIMIZE_ENABLED)) {
                return false;
            }
            $notes = $this->decodeNotes((string)$role->getData(AgentRole::schema_fields_LEARNING_NOTES));
            if (!self::appendToNotes($notes, $lesson, $source)) {
                return false;
            }
            $role->setData(AgentRole::schema_fields_LEARNING_NOTES, json_encode($notes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $role->save();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** 供 ContextBuilder 注入角色经验。 */
    public function promptBlockForRole(AgentRole $role): string
    {
        try {
            $enabled = (bool)$role->getData(AgentRole::schema_fields_SELF_OPTIMIZE_ENABLED);
            $notes = $this->decodeNotes((string)$role->getData(AgentRole::schema_fields_LEARNING_NOTES));
            return self::promptBlock($enabled, $notes);
        } catch (\Throwable) {
            return '';
        }
    }

    /** @return array<int,array<string,mixed>> */
    private function decodeNotes(string $raw): array
    {
        $decoded = json_decode($raw ?: '[]', true);
        return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
    }
}
