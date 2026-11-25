<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentUsageRecord;
use Weline\Ai\Model\AiModel;
use Weline\Framework\Manager\ObjectManager;

/**
 * 智能体用量记账服务
 *
 * AgentEngine 每次模型调用写一条 AgentUsageRecord：
 * project/role/model 维度的 tokens（启发式估算，与 AiService::estimateTokens 同口径）、
 * cost（按 w_ai_model 单价，未配价=0）、耗时与成败。
 * 记账失败只记日志，绝不影响主调用链路。
 */
class AgentUsageService
{
    /** @var array<string,?AiModel> model_code => 模型行缓存（本请求内） */
    private array $modelCache = [];

    /**
     * @param array<string,mixed> $data
     *   必填：project_id/role_id/ref_type；可选：agent_code/session_id/ref_id/model_code/
     *   prompt_tokens/completion_tokens/duration_ms/status/error/supplier
     */
    public function record(array $data): void
    {
        try {
            $modelCode = trim((string)($data['model_code'] ?? ''));
            $promptTokens = max(0, (int)($data['prompt_tokens'] ?? 0));
            $completionTokens = max(0, (int)($data['completion_tokens'] ?? 0));
            $totalTokens = $promptTokens + $completionTokens;

            $cost = 0.0;
            $supplier = trim((string)($data['supplier'] ?? ''));
            if ($modelCode !== '') {
                $model = $this->findModel($modelCode);
                if ($model !== null) {
                    if ($supplier === '') {
                        $supplier = (string)$model->getData(AiModel::schema_fields_SUPPLIER);
                    }
                    $cost = $this->calculateCost($model, $promptTokens, $completionTokens);
                }
            }

            $record = ObjectManager::getInstance(AgentUsageRecord::class)->clearData();
            $record->setData(AgentUsageRecord::schema_fields_PROJECT_ID, (int)($data['project_id'] ?? 0));
            $record->setData(AgentUsageRecord::schema_fields_ROLE_ID, (int)($data['role_id'] ?? 0));
            $record->setData(AgentUsageRecord::schema_fields_AGENT_CODE, mb_substr((string)($data['agent_code'] ?? ''), 0, 64));
            $record->setData(AgentUsageRecord::schema_fields_SESSION_ID, (int)($data['session_id'] ?? 0) ?: null);
            $record->setData(AgentUsageRecord::schema_fields_REF_TYPE, mb_substr((string)($data['ref_type'] ?? 'chat_turn'), 0, 32));
            $record->setData(AgentUsageRecord::schema_fields_REF_ID, (int)($data['ref_id'] ?? 0) ?: null);
            $record->setData(AgentUsageRecord::schema_fields_MODEL_CODE, mb_substr($modelCode, 0, 128));
            $record->setData(AgentUsageRecord::schema_fields_SUPPLIER, mb_substr($supplier, 0, 64));
            $record->setData(AgentUsageRecord::schema_fields_PROMPT_TOKENS, $promptTokens);
            $record->setData(AgentUsageRecord::schema_fields_COMPLETION_TOKENS, $completionTokens);
            $record->setData(AgentUsageRecord::schema_fields_TOTAL_TOKENS, $totalTokens);
            $record->setData(AgentUsageRecord::schema_fields_COST, $cost);
            $record->setData(AgentUsageRecord::schema_fields_DURATION_MS, (int)($data['duration_ms'] ?? 0));
            $record->setData(AgentUsageRecord::schema_fields_STATUS, ($data['status'] ?? '') === AgentUsageRecord::STATUS_FAILED ? AgentUsageRecord::STATUS_FAILED : AgentUsageRecord::STATUS_SUCCESS);
            $record->setData(AgentUsageRecord::schema_fields_ERROR, mb_substr((string)($data['error'] ?? ''), 0, 500));
            $record->save();

            $sessionId = (int)($data['session_id'] ?? 0);
            if ($sessionId > 0 && $totalTokens > 0) {
                $this->bumpSessionTokens($sessionId, $totalTokens);
            }
        } catch (\Throwable $e) {
            w_log_error('AgentUsageService::record failed: ' . $e->getMessage());
        }
    }

    /**
     * 与 AiService::estimateTokens 同口径：中文字符×2、英文字母×1、其余×1
     */
    public function estimateTokens(string $text): int
    {
        if ($text === '') {
            return 0;
        }
        $chineseChars = (int)preg_match_all('/[\x{4e00}-\x{9fa5}]/u', $text);
        $englishChars = (int)preg_match_all('/[a-zA-Z]/', $text);
        $otherChars = max(0, mb_strlen($text, 'UTF-8') - $chineseChars - $englishChars);

        return $chineseChars * 2 + $englishChars + $otherChars;
    }

    /** 估算整段 messages 的输入 token（system+user+assistant+tool 全部计入） */
    public function estimateMessagesTokens(array $messages): int
    {
        $total = 0;
        foreach ($messages as $message) {
            $content = $message['content'] ?? '';
            if (is_string($content)) {
                $total += $this->estimateTokens($content);
            } elseif (is_array($content)) {
                $total += $this->estimateTokens((string)json_encode($content, JSON_UNESCAPED_UNICODE));
            }
        }
        return $total;
    }

    /** 会话 total_tokens 累加（与 usage_record 同口径；失败也兜底不影响主链路） */
    private function bumpSessionTokens(int $sessionId, int $tokens): void
    {
        try {
            $session = (clone ObjectManager::getInstance(AgentChatSession::class))->clearData()->load($sessionId);
            if (!$session->getId()) {
                return;
            }
            $session->setData(
                AgentChatSession::schema_fields_TOTAL_TOKENS,
                (int)$session->getData(AgentChatSession::schema_fields_TOTAL_TOKENS) + $tokens
            );
            $session->save();
        } catch (\Throwable) {
        }
    }

    private function findModel(string $modelCode): ?AiModel
    {
        if (array_key_exists($modelCode, $this->modelCache)) {
            return $this->modelCache[$modelCode];
        }
        $model = null;
        try {
            $prototype = ObjectManager::getInstance(AiModel::class);
            $row = clone $prototype;
            $row->reset()->clearQuery()
                ->where(AiModel::schema_fields_MODEL_CODE, $modelCode)
                ->find()->fetch();
            if ($row->getId()) {
                $model = $row;
            }
        } catch (\Throwable) {
            $model = null;
        }
        $this->modelCache[$modelCode] = $model;
        return $model;
    }

    private function calculateCost(AiModel $model, int $inputTokens, int $outputTokens): float
    {
        // 单价单位：每 1K tokens（与 AiService::calculateCost / logUsage 口径一致）
        return ($inputTokens * $model->getTokenPriceInput() + $outputTokens * $model->getTokenPriceOutput()) / 1000;
    }
}
