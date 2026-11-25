<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Ai\Agent\AgentResult;
use Weline\Agent\Model\AgentMemoryNode;
use Weline\Agent\Model\AgentMemoryEdge;
use Weline\Agent\Model\AgentChatSession;
use Weline\Ai\Service\AiService;
use Weline\Framework\Manager\ObjectManager;

/**
 * 记忆服务
 *
 * 管理 AI 的长期记忆，支持：
 * - 记忆提取（从对话中提取关键信息）
 * - 记忆存储（知识图谱节点和边）
 * - 记忆检索（语义搜索 + 关键词匹配）
 * - 记忆遗忘（时间衰减 + 低重要性清理）
 */
class MemoryService
{
    // 记忆类型
    public const TYPE_FACT = 'fact';
    public const TYPE_PREFERENCE = 'preference';
    public const TYPE_ENTITY = 'entity';
    public const TYPE_EVENT = 'event';

    public function __construct(
        private readonly AgentMemoryNode $memoryNode,
        private readonly AgentMemoryEdge $memoryEdge,
        private readonly AiService $aiService,
    ) {}

    /**
     * 从对话结果中提取并保存记忆
     */
    public function extractAndSave(AgentResult $result, AgentChatSession $session): void
    {
        if (empty($result->content) || !$result->success) {
            return;
        }

        // 获取对话内容
        $conversationText = $this->buildConversationText($result);

        // 使用 AI 提取关键信息
        $extractionPrompt = $this->buildExtractionPrompt($conversationText);

        try {
            $extractionResult = $this->aiService->generate($extractionPrompt);

            // 解析提取结果
            $extractions = $this->parseExtractionResult($extractionResult);

            // 保存记忆节点
            foreach ($extractions as $extraction) {
                $this->saveMemoryNode(
                    $extraction['type'],
                    $extraction['key'],
                    $extraction['value'],
                    $extraction['importance'] ?? 0.5,
                    $session
                );
            }

        } catch (\Throwable $e) {
            // 提取失败不影响主流程
        }
    }

    /**
     * 获取相关记忆
     *
     * @param string $contextId 上下文 ID
     * @param int $limit 最大数量
     * @return array
     */
    public function getRelevantMemories(string $contextId, int $limit = 10): array
    {
        // 按重要性和访问时间排序
        $memories = $this->memoryNode->reset()
            ->where(AgentMemoryNode::schema_fields_STATUS, AgentMemoryNode::STATUS_ACTIVE)
            ->order(AgentMemoryNode::schema_fields_IMPORTANCE, 'DESC')
            ->order(AgentMemoryNode::schema_fields_LAST_ACCESSED, 'DESC')
            ->limit($limit * 2) // 多取一些，后面过滤
            ->select()
            ->fetch();

        // 需要 isExpired()/incrementAccess()/save()，必须对象化。
        $items = $memories->toModels();

        // 过滤过期记忆
        $validMemories = [];
        foreach ($items as $memory) {
            if (!$memory->isExpired() && !$memory->shouldForget()) {
                // toModels() 行模型 _primary_key 为空，save() 不会命中行（写入静默丢失）；
                // 参考TeamDispatchService::interruptTarget范式：按主键重载后再改再存
                $this->saveAccessedNode($memory);
                $validMemories[] = $memory;
            }

            if (count($validMemories) >= $limit) {
                break;
            }
        }

        return $validMemories;
    }

    /**
     * 搜索记忆
     */
    public function search(string $query, int $limit = 10): array
    {
        // 简单的关键词搜索
        $memories = $this->memoryNode->reset()
            ->where(AgentMemoryNode::schema_fields_STATUS, AgentMemoryNode::STATUS_ACTIVE)
            // 框架无 whereLike() API（魔法 __call 兜底返回 false，链式后续 order() 在 false 上调用即 fatal）；
            // QueryAst::where(field, value, condition) 第三参支持 'LIKE'（concat_like() 同款写法，已实测通过）
            ->where(AgentMemoryNode::schema_fields_NODE_VALUE, "%{$query}%", 'LIKE')
            ->order(AgentMemoryNode::schema_fields_IMPORTANCE, 'DESC')
            ->limit($limit)
            ->select()
            ->fetch();

        // 需要 incrementAccess()/save()，必须对象化。
        $items = $memories->toModels();

        // 更新访问计数
        foreach ($items as $memory) {
            // toModels() 行模型 _primary_key 为空，save() 不会命中行（写入静默丢失）；
            // 参考TeamDispatchService::interruptTarget范式：按主键重载后再改再存
            $this->saveAccessedNode($memory);
        }

        return $items;
    }

    /**
     * 按主键重载记忆节点，应用 incrementAccess() 后落库。
     *
     * toModels() 行模型未带主键上下文（_primary_key=''，getId()=0），
     * 直接 save() 既不 UPDATE 也不 INSERT 且无报错——写入被静默丢弃。
     * 主键字段为 node_id（AgentMemoryNode::schema_fields_NODE_ID）。
     */
    private function saveAccessedNode(AgentMemoryNode $row): void
    {
        $nodeId = (int)$row->getData(AgentMemoryNode::schema_fields_NODE_ID);
        if ($nodeId <= 0) {
            return;
        }
        $fresh = clone ObjectManager::getInstance(AgentMemoryNode::class);
        $fresh->clearData()->load($nodeId);
        if (!$fresh->getId()) {
            return;
        }
        $fresh->incrementAccess();
        $fresh->save();
    }

    /**
     * 保存记忆节点
     */
    public function saveMemoryNode(
        string $type,
        string $key,
        string $value,
        float $importance = 0.5,
        ?AgentChatSession $session = null
    ): AgentMemoryNode {
        // 检查是否已存在相同 key 的记忆
        $existing = $this->memoryNode->reset()
            ->where(AgentMemoryNode::schema_fields_NODE_KEY, $key)
            ->find()
            ->fetch();

        if ($existing->getId()) {
            // 更新现有记忆
            $existing->setData(AgentMemoryNode::schema_fields_NODE_VALUE, $value);
            // 更新重要性（取最大值）
            $currentImportance = (float) $existing->getData(AgentMemoryNode::schema_fields_IMPORTANCE);
            $existing->setData(AgentMemoryNode::schema_fields_IMPORTANCE, max($currentImportance, $importance));
            $existing->incrementAccess();
            $existing->save();
            return $existing;
        }

        // 创建新记忆
        $node = $this->memoryNode;
        $node->setData(AgentMemoryNode::schema_fields_NODE_TYPE, $type);
        $node->setData(AgentMemoryNode::schema_fields_NODE_KEY, $key);
        $node->setData(AgentMemoryNode::schema_fields_NODE_VALUE, $value);
        $node->setData(AgentMemoryNode::schema_fields_IMPORTANCE, $importance);
        $node->setData(AgentMemoryNode::schema_fields_STATUS, AgentMemoryNode::STATUS_ACTIVE);

        if ($session) {
            $node->setData(AgentMemoryNode::schema_fields_SESSION_ID, $session->getId());
        }

        $node->save();
        return $node;
    }

    /**
     * 创建记忆关系
     */
    public function createEdge(
        int $sourceNodeId,
        int $targetNodeId,
        string $relationType,
        float $weight = 1.0
    ): AgentMemoryEdge {
        $edge = $this->memoryEdge;
        $edge->setData(AgentMemoryEdge::schema_fields_SOURCE_NODE_ID, $sourceNodeId);
        $edge->setData(AgentMemoryEdge::schema_fields_TARGET_NODE_ID, $targetNodeId);
        $edge->setData(AgentMemoryEdge::schema_fields_RELATION_TYPE, $relationType);
        $edge->setData(AgentMemoryEdge::schema_fields_WEIGHT, $weight);
        $edge->save();

        return $edge;
    }

    /**
     * 清理过期和低价值记忆
     */
    public function cleanup(int $batchSize = 100): int
    {
        $cleaned = 0;

        // 查找需要遗忘的记忆
        $memories = $this->memoryNode->reset()
            ->where(AgentMemoryNode::schema_fields_STATUS, AgentMemoryNode::STATUS_ACTIVE)
            ->limit($batchSize)
            ->select()
            ->fetch();

        // 需要 shouldForget()/setData()->save()，必须对象化。
        foreach ($memories->toModels() as $memory) {
            if ($memory->shouldForget()) {
                // toModels() 行模型 _primary_key 为空，save() 不会命中行（写入静默丢失）；
                // 参考TeamDispatchService::interruptTarget范式：按主键重载后再改再存
                $nodeId = (int)$memory->getData(AgentMemoryNode::schema_fields_NODE_ID);
                if ($nodeId <= 0) {
                    continue;
                }
                $fresh = clone ObjectManager::getInstance(AgentMemoryNode::class);
                $fresh->clearData()->load($nodeId);
                if (!$fresh->getId()) {
                    continue;
                }
                $fresh->setData(AgentMemoryNode::schema_fields_STATUS, AgentMemoryNode::STATUS_FORGETTING);
                $fresh->save();
                $cleaned++;
            }
        }

        return $cleaned;
    }

    /**
     * 获取用户偏好
     */
    public function getUserPreferences(string $contextId): array
    {
        // 只读字段，取数组行；对 $this->memoryNode 调 getItems() 恒为空。
        $preferences = $this->memoryNode->reset()
            ->where(AgentMemoryNode::schema_fields_NODE_TYPE, self::TYPE_PREFERENCE)
            ->where(AgentMemoryNode::schema_fields_STATUS, AgentMemoryNode::STATUS_ACTIVE)
            ->order(AgentMemoryNode::schema_fields_IMPORTANCE, 'DESC')
            ->limit(20)
            ->select()
            ->fetchArray();

        $result = [];
        foreach ($preferences as $pref) {
            $key = $pref[AgentMemoryNode::schema_fields_NODE_KEY] ?? null;
            $value = $pref[AgentMemoryNode::schema_fields_NODE_VALUE] ?? null;
            $result[$key] = $value;
        }

        return $result;
    }

    /**
     * 构建对话文本
     */
    private function buildConversationText(AgentResult $result): string
    {
        $text = '';
        foreach ($result->messages as $msg) {
            $role = $msg['role'] ?? 'unknown';
            $content = $msg['content'] ?? '';
            $text .= "[{$role}]: {$content}\n";
        }
        return $text;
    }

    /**
     * 构建提取提示词
     */
    private function buildExtractionPrompt(string $conversationText): string
    {
        return <<<PROMPT
分析以下对话，提取关键信息。请以 JSON 格式返回，包含以下字段：
- type: 信息类型（fact/preference/entity/event）
- key: 唯一标识键
- value: 具体内容
- importance: 重要程度（0-1）

只提取真正有价值的信息，忽略普通的寒暄和无关内容。

对话内容：
{$conversationText}

请返回 JSON 数组格式，例如：
[
  {"type": "preference", "key": "language", "value": "用户偏好使用中文交流", "importance": 0.7},
  {"type": "fact", "key": "project_name", "value": "项目名称是 Weline", "importance": 0.8}
]

如果没有有价值的信息，返回空数组 []。
PROMPT;
    }

    /**
     * 解析提取结果
     */
    private function parseExtractionResult(string $result): array
    {
        // 尝试从结果中提取 JSON
        if (preg_match('/\[[\s\S]*\]/m', $result, $matches)) {
            $decoded = json_decode($matches[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }
}
