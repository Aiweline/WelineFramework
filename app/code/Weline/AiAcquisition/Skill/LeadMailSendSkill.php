<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\AiAcquisition\Model\Lead;
use Weline\Framework\Manager\ObjectManager;
use Weline\Mail\Api\MailAccountDirectoryInterface;
use Weline\Mail\Api\MailCompositionInterface;
use Weline\SystemConfig\Api\ConfigReader;

/**
 * lead.mail.send —— 给客户发邮件（复用邮局发送链：MailCompositionInterface
 * → Smtp → mail_message_sent 事件 + MailMessage 台账）。
 *
 * 硬约束：AI 代发不得报价/MOQ/交期/库存——由角色 system_prompt 兜底，
 * 技能层只做发送与结果上报。
 */
#[Skill(
    code: 'lead.mail.send',
    name: '发送客户邮件',
    description: '向线索客户发送跟进邮件（经站点邮局）。subject/body 为纯文本正文；收件人默认取会话绑定线索的邮箱。',
    parameters: [
        'type' => 'object',
        'properties' => [
            'subject' => ['type' => 'string', 'description' => '邮件主题'],
            'body' => ['type' => 'string', 'description' => '邮件正文（纯文本）'],
            'to' => ['type' => 'string', 'description' => '收件邮箱（缺省取会话绑定线索的邮箱）'],
            'lead_id' => ['type' => 'integer', 'description' => '线索ID（缺省用会话绑定）'],
        ],
        'required' => ['subject', 'body'],
    ]
)]
class LeadMailSendSkill extends AbstractLeadSkill
{
    private const MODULE = 'Weline_AiAcquisition';
    private const MAIL_SOURCE = 'ai_acquisition_lead';

    public function getCode(): string
    {
        return 'lead.mail.send';
    }

    public function getName(): string
    {
        return '发送客户邮件';
    }

    public function getDescription(): string
    {
        return '经站点邮局向线索客户发送跟进邮件';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'subject' => ['type' => 'string', 'description' => '邮件主题'],
                'body' => ['type' => 'string', 'description' => '邮件正文（纯文本）'],
                'to' => ['type' => 'string', 'description' => '收件邮箱（缺省取会话绑定线索的邮箱）'],
                'lead_id' => ['type' => 'integer', 'description' => '线索ID（缺省用会话绑定）'],
            ],
            'required' => ['subject', 'body'],
        ];
    }

    public function execute(array $args, SkillContext $context): SkillResult
    {
        $subject = trim((string)($args['subject'] ?? ''));
        $body = trim((string)($args['body'] ?? ''));
        if ($subject === '' || $body === '') {
            return SkillResult::error('subject/body 不能为空');
        }
        $leadId = $this->resolveLeadId($args, $context);
        $lead = $this->loadLead($leadId);
        $to = strtolower(trim((string)($args['to'] ?? '')));
        if ($to === '' && $lead !== null) {
            $to = strtolower(trim((string)$lead->getData(Lead::schema_fields_EMAIL)));
        }
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return SkillResult::error('收件邮箱无效：' . ($to !== '' ? $to : '（空）'));
        }

        $accountId = $this->resolveOutboundAccountId();
        if ($accountId <= 0) {
            return SkillResult::error('未配置发件账户（ai_acquisition/outreach/mail_account_id 或 default_account_email）');
        }

        try {
            $result = ObjectManager::getInstance(MailCompositionInterface::class)->send(
                $accountId,
                $to,
                $subject,
                $body,
                self::MAIL_SOURCE,
                $leadId
            );
        } catch (\Throwable $e) {
            return SkillResult::error('发送异常：' . mb_substr($e->getMessage(), 0, 200));
        }
        if (empty($result['success'])) {
            return SkillResult::error((string)($result['message'] ?? '发送失败'));
        }

        // 首次外联推进 lead：new/qualified → contacted
        if ($lead !== null) {
            $status = (string)$lead->getData(Lead::schema_fields_STATUS);
            if (in_array($status, [Lead::STATUS_NEW, Lead::STATUS_QUALIFIED], true)) {
                $lead->setData(Lead::schema_fields_STATUS, Lead::STATUS_CONTACTED)->save();
            }
        }
        return SkillResult::success(['sent' => true, 'to' => $to, 'account_id' => $accountId]);
    }

    private function resolveOutboundAccountId(): int
    {
        $reader = ObjectManager::getInstance(ConfigReader::class);
        $configured = (int)$reader->get('ai_acquisition/outreach/mail_account_id', self::MODULE, ConfigReader::area_BACKEND, 0);
        if ($configured > 0) {
            return $configured;
        }
        $defaultEmail = trim((string)$reader->get('ai_acquisition/outreach/default_account_email', self::MODULE, ConfigReader::area_BACKEND, ''));
        if ($defaultEmail === '') {
            return 0;
        }
        return ObjectManager::getInstance(MailAccountDirectoryInterface::class)
            ->activeAccountIdByEmail($defaultEmail);
    }
}
