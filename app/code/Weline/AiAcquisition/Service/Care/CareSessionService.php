<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Service\Care;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Service\ChatSessionManager;
use Weline\AiAcquisition\Model\Lead;
use Weline\Framework\Manager\ObjectManager;
use Weline\SystemConfig\Api\ConfigReader;

/**
 * Care 会话服务：线索 ↔ AgentChatSession 绑定。
 *
 * 一 lead 一 care 会话：channel='care'、context_id='lead:{id}'（幂等按组合查重）。
 * metadata 落 lead_id/lead_type/mail_account_id/channels，供编排与 sink 用。
 */
final class CareSessionService
{
    public const CHANNEL = 'care';
    private const MODULE = 'Weline_AiAcquisition';

    public function __construct(
        private readonly ?ChatSessionManager $sessionManager = null,
        private readonly ?ConfigReader $configReader = null,
    ) {
    }

    private function sessionManager(): ChatSessionManager
    {
        return $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
    }

    private function config(string $path, mixed $default): mixed
    {
        $reader = $this->configReader ?? ObjectManager::getInstance(ConfigReader::class);
        return $reader->get($path, self::MODULE, ConfigReader::area_BACKEND, $default);
    }

    /**
     * 确保线索有 care 会话（幂等）。
     *
     * @return AgentChatSession|null 无可用角色/线索无效时 null
     */
    public function ensureSession(Lead $lead): ?AgentChatSession
    {
        $leadId = (int)$lead->getId();
        if ($leadId <= 0) {
            return null;
        }
        $role = $this->resolveCareRole();
        if ($role === null) {
            return null;
        }
        $contextId = 'lead:' . $leadId;
        $session = $this->sessionManager()->getOrCreateSession($role, self::CHANNEL, $contextId);
        // 会话元数据幂等补齐（getOrCreateSession 不接 metadata，首次创建或缺键时落）
        $meta = $session->getMetadata();
        if ((int)($meta['lead_id'] ?? 0) !== $leadId) {
            $session->setMetadata($meta + $this->metadata($lead));
            $session->save();
        }
        return $session;
    }

    /** 按 lead_id 反查既有 care 会话（不建）。 */
    public function findSession(int $leadId): ?AgentChatSession
    {
        if ($leadId <= 0) {
            return null;
        }
        $m = clone ObjectManager::getInstance(AgentChatSession::class);
        $s = $m->clearData()->reset()
            ->where(AgentChatSession::schema_fields_CHANNEL, self::CHANNEL)
            ->where(AgentChatSession::schema_fields_CONTEXT_ID, 'lead:' . $leadId)
            ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
            ->find()
            ->fetch();
        return ($s && $s->getId()) ? $s : null;
    }

    private function metadata(Lead $lead): array
    {
        return [
            'lead_id' => (int)$lead->getId(),
            'lead_type' => (string)$lead->getData(Lead::schema_fields_LEAD_TYPE),
            'lead_email' => (string)$lead->getData(Lead::schema_fields_EMAIL),
            'lead_company' => (string)$lead->getData(Lead::schema_fields_COMPANY_NAME),
            'mail_account_id' => (int)$this->config('ai_acquisition/outreach/mail_account_id', 0),
            'channels' => ['email', 'cs_chat'],
        ];
    }

    private function resolveCareRole(): ?AgentRole
    {
        $code = trim((string)$this->config('ai_acquisition/agent/care_role_code', 'care'));
        if ($code === '') {
            $code = 'care';
        }
        $m = clone ObjectManager::getInstance(AgentRole::class);
        $role = $m->clearData()->reset()
            ->where(AgentRole::schema_fields_CODE, $code)
            ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
            ->find()
            ->fetch();
        return ($role && $role->getId()) ? $role : null;
    }
}
