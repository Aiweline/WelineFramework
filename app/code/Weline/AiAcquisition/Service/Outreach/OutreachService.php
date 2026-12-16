<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Service\Outreach;

use Weline\AiAcquisition\Model\Lead;
use Weline\AiAcquisition\Model\LeadConversation;
use Weline\Framework\Manager\ObjectManager;
use Weline\Mail\Api\MailAccountDirectoryInterface;
use Weline\Mail\Api\MailCompositionInterface;
use Weline\Mail\Api\MailMessageLookupInterface;
use Weline\Mail\Model\MailAccount;
use Weline\Mail\Model\MailDomain;
use Weline\Mail\Service\MailSmtpAccountService;
use Weline\SystemConfig\Api\ConfigReader;
use Weline\Websites\Model\Website;
use Weline\Websites\Model\WebsiteDomain;

/**
 * 首次触达服务（内置流程的发送段）：线索创建/智能体调用时，
 * 用「该线索所属网站的内置邮箱」发出第一封外联邮件。
 *
 * - 发件账户解析序：线索网站主域名 → 邮局域名默认/系统账户 → 网站作用域配置 → 全局配置（兼容旧链路）。
 * - 本地模拟识别：发件域为 fake 引擎或本地域名（.invalid/.local/.localhost/*.test.weline.com）时
 *   经既有 MailFakeMailboxService/本地邮局落库模拟，不向公网投递；结果中 simulated=true 显式标注。
 * - 幂等：同一线索已有 out 会话只触达一次；自动路径受 ai_acquisition/outreach/auto_enabled 控制（默认关）。
 * - 内容零承诺：模板只填公开证据变量，不报价、不提 MOQ/交期/库存（与 Care 硬约束同口径）。
 */
final class OutreachService
{
    private const MODULE = 'Weline_AiAcquisition';

    /** @var array<int,string> website_id => code 缓存 */
    private array $websiteCodeCache = [];

    public function __construct(
        private readonly ?ConfigReader $configReader = null,
    ) {
    }

    /**
     * @return array<string,mixed> 成功：{sent:true,...}；跳过：{skipped:reason,...}
     */
    public function touchLead(Lead $lead, bool $automatic = true): array
    {
        $leadId = (int)$lead->getId();
        if ($leadId <= 0) {
            return ['skipped' => 'invalid_lead', 'lead_id' => $leadId];
        }
        $scope = $this->websiteScope($lead);
        $email = strtolower(trim((string)$lead->getData(Lead::schema_fields_EMAIL)));
        $alreadyTouched = $this->hasOutConversation($leadId);
        $sentToday = $this->countOutToday();
        $dailyLimit = max(1, (int)$this->config('ai_acquisition/outreach/daily_limit', 50, $scope));

        $skip = self::decide([
            'automatic' => $automatic,
            'auto_enabled' => (int)$this->config('ai_acquisition/outreach/auto_enabled', 0, $scope) === 1,
            'ai_auto_reply' => (int)$lead->getData(Lead::schema_fields_AI_AUTO_REPLY) === 1,
            'outreach_target' => (int)$lead->getData(Lead::schema_fields_OUTREACH_TARGET) === 1,
            'status' => (string)$lead->getData(Lead::schema_fields_STATUS),
            'email_valid' => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
            'already_touched' => $alreadyTouched,
            'sent_today' => $sentToday,
            'daily_limit' => $dailyLimit,
        ]);
        if ($skip !== null) {
            return ['skipped' => $skip, 'lead_id' => $leadId];
        }

        $accountId = $this->resolveAccountId($lead, $scope);
        if ($accountId <= 0) {
            return ['skipped' => 'no_mail_account', 'lead_id' => $leadId];
        }

        $company = trim((string)$lead->getData(Lead::schema_fields_COMPANY_NAME));
        $subject = (string)__('【%{1}】合作跟进', [$company !== '' ? $company : $email]);
        $body = $this->composeBody($lead, $scope);

        try {
            $result = ObjectManager::getInstance(MailCompositionInterface::class)->send(
                $accountId,
                $email,
                $subject,
                $body,
                LeadConversation::MAIL_SOURCE,
                $leadId
            );
        } catch (\Throwable $e) {
            return ['skipped' => 'send_exception', 'lead_id' => $leadId, 'reason' => mb_substr($e->getMessage(), 0, 200)];
        }
        if (empty($result['success'])) {
            return ['skipped' => 'send_failed', 'lead_id' => $leadId, 'reason' => (string)($result['message'] ?? '发送失败')];
        }

        $messageId = (int)($result['message_id'] ?? 0) ?: $this->latestMailMessageId($leadId);
        $conversationId = $this->writeOutConversation($lead, $body, $messageId, $automatic);

        $status = (string)$lead->getData(Lead::schema_fields_STATUS);
        if (in_array($status, [Lead::STATUS_NEW, Lead::STATUS_QUALIFIED], true)) {
            $lead->setData(Lead::schema_fields_STATUS, Lead::STATUS_CONTACTED)->save();
        }

        return [
            'sent' => true,
            'lead_id' => $leadId,
            'to' => $email,
            'account_id' => $accountId,
            'simulated' => $this->isSimulatedAccount($accountId),
            'message_id' => $messageId,
            'conversation_id' => $conversationId,
        ];
    }

    /**
     * 纯判定（无 DB 依赖）：返回跳过原因或 null=放行。与 touchLead 的上下文一一对应。
     *
     * @param array{automatic?:bool,auto_enabled?:bool,ai_auto_reply?:bool,outreach_target?:bool,status?:string,email_valid?:bool,already_touched?:bool,sent_today?:int,daily_limit?:int} $ctx
     */
    public static function decide(array $ctx): ?string
    {
        if (($ctx['automatic'] ?? true) && empty($ctx['auto_enabled'])) {
            return 'auto_disabled';
        }
        if (empty($ctx['ai_auto_reply'])) {
            return 'lead_auto_reply_off';
        }
        if (empty($ctx['outreach_target'])) {
            return 'outreach_target_off';
        }
        if (!in_array((string)($ctx['status'] ?? ''), [Lead::STATUS_NEW, Lead::STATUS_QUALIFIED], true)) {
            return 'status_not_eligible';
        }
        if (empty($ctx['email_valid'])) {
            return 'invalid_email';
        }
        if (!empty($ctx['already_touched'])) {
            return 'already_touched';
        }
        if ((int)($ctx['sent_today'] ?? 0) >= max(1, (int)($ctx['daily_limit'] ?? 50))) {
            return 'daily_limit';
        }
        return null;
    }

    /**
     * 本地模拟识别（纯判定）：fake 引擎或本地域名后缀即模拟，绝不真发公网。
     */
    public static function isSimulatedDomain(string $domainName, bool $isFake = false): bool
    {
        if ($isFake) {
            return true;
        }
        $domain = strtolower(trim($domainName, " \t\n\r\0\x0B."));
        if ($domain === '' || $domain === 'localhost') {
            return true;
        }
        foreach (['.invalid', '.local', '.localhost', '.test.weline.com', 'weline.localhost'] as $suffix) {
            if (str_ends_with($domain, $suffix)) {
                return true;
            }
        }
        return false;
    }

    private function config(string $path, mixed $default, ?string $scope = null): mixed
    {
        $reader = $this->configReader ?? ObjectManager::getInstance(ConfigReader::class);
        return $reader->get($path, self::MODULE, ConfigReader::area_BACKEND, $default, $scope);
    }

    private function websiteScope(Lead $lead): ?string
    {
        $code = $this->websiteCode($lead);
        return $code !== '' ? $code . '.default.default' : null;
    }

    private function websiteCode(Lead $lead): string
    {
        $websiteId = (int)$lead->getData(Lead::schema_fields_WEBSITE_ID);
        if (isset($this->websiteCodeCache[$websiteId])) {
            return $this->websiteCodeCache[$websiteId];
        }
        $code = '';
        try {
            $website = (clone ObjectManager::getInstance(Website::class))
                ->where(Website::schema_fields_ID, $websiteId)->find()->fetch();
            $code = strtolower(trim((string)$website->getData(Website::schema_fields_CODE)));
        } catch (\Throwable) {
            $code = '';
        }
        $this->websiteCodeCache[$websiteId] = $code;
        return $code;
    }

    /**
     * 按线索所属网站解析内置发件账户：网站域名 → 邮局域名默认/系统账户；
     * 失败再走既有配置链（网站作用域 → 全局），保证旧站无网站域名绑定时仍可用。
     */
    private function resolveAccountId(Lead $lead, ?string $scope): int
    {
        $byWebsite = $this->accountIdByWebsite((int)$lead->getData(Lead::schema_fields_WEBSITE_ID));
        if ($byWebsite > 0) {
            return $byWebsite;
        }
        foreach ([$scope, null] as $currentScope) {
            $configured = (int)$this->config('ai_acquisition/outreach/mail_account_id', 0, $currentScope);
            if ($configured > 0 && $this->accountIsActive($configured)) {
                return $configured;
            }
            $defaultEmail = trim((string)$this->config('ai_acquisition/outreach/default_account_email', '', $currentScope));
            if ($defaultEmail !== '') {
                $byEmail = ObjectManager::getInstance(MailAccountDirectoryInterface::class)
                    ->activeAccountIdByEmail($defaultEmail);
                if ($byEmail > 0) {
                    return $byEmail;
                }
            }
        }
        return 0;
    }

    private function accountIdByWebsite(int $websiteId): int
    {
        try {
            $domainRows = (clone ObjectManager::getInstance(WebsiteDomain::class))
                ->reset()->clearQuery()
                ->where(WebsiteDomain::schema_fields_WEBSITE_ID, $websiteId)
                ->order(WebsiteDomain::schema_fields_IS_PRIMARY, 'DESC')
                ->limit(5)
                ->select()->fetchArray();
        } catch (\Throwable) {
            return 0;
        }
        foreach ((array)$domainRows as $row) {
            $domainName = strtolower(trim((string)($row[WebsiteDomain::schema_fields_DOMAIN] ?? ''), ' .'));
            if ($domainName === '') {
                continue;
            }
            // 网站域名常带 www.，邮局域名为裸域：两种形态都尝试匹配
            $candidates = array_values(array_unique([$domainName, preg_replace('/^www\./', '', $domainName)]));
            foreach ($candidates as $candidate) {
                $resolved = $this->accountIdByMailDomain($candidate);
                if ($resolved > 0) {
                    return $resolved;
                }
            }
        }
        return 0;
    }

    private function accountIdByMailDomain(string $domainName): int
    {
        $mailDomainId = 0;
        $defaultAccountId = 0;
        try {
            $mdRows = (clone ObjectManager::getInstance(MailDomain::class))
                ->reset()->clearQuery()
                ->where(MailDomain::schema_fields_DOMAIN_NAME, $domainName)
                ->limit(1)
                ->select()->fetchArray();
            $md = (array)($mdRows[0] ?? []);
            $mailDomainId = (int)($md[MailDomain::schema_fields_ID] ?? 0);
            $defaultAccountId = (int)($md[MailDomain::schema_fields_DEFAULT_SMTP_ACCOUNT_ID] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
        if ($defaultAccountId > 0 && $this->accountIsActive($defaultAccountId)) {
            return $defaultAccountId;
        }
        if ($mailDomainId > 0) {
            try {
                $accounts = (clone ObjectManager::getInstance(MailAccount::class))
                    ->reset()->clearQuery()
                    ->where(MailAccount::schema_fields_DOMAIN_ID, $mailDomainId)
                    ->where(MailAccount::schema_fields_IS_SYSTEM, 1)
                    ->where(MailAccount::schema_fields_STATUS, 'active')
                    ->order(MailAccount::schema_fields_ID, 'ASC')
                    ->limit(1)
                    ->select()->fetchArray();
                $id = (int)(($accounts[0] ?? [])[MailAccount::schema_fields_ID] ?? 0);
                if ($id > 0) {
                    return $id;
                }
            } catch (\Throwable) {
                // 继续尝试下一域名
            }
        }
        return 0;
    }

    private function accountIsActive(int $accountId): bool
    {
        try {
            $cfg = ObjectManager::getInstance(MailSmtpAccountService::class)->getAccountConfig($accountId);
            return $cfg !== null && (int)($cfg['account_id'] ?? 0) === $accountId;
        } catch (\Throwable) {
            return false;
        }
    }

    private function isSimulatedAccount(int $accountId): bool
    {
        try {
            $cfg = ObjectManager::getInstance(MailSmtpAccountService::class)->getAccountConfig($accountId);
            if ($cfg === null) {
                return false;
            }
            return self::isSimulatedDomain((string)($cfg['domain_name'] ?? ''), !empty($cfg['is_fake']));
        } catch (\Throwable) {
            return false;
        }
    }

    private function composeBody(Lead $lead, ?string $scope): string
    {
        $type = trim((string)$lead->getData(Lead::schema_fields_LEAD_TYPE)) ?: Lead::LEAD_TYPE_UNKNOWN;
        $template = trim((string)$this->config('ai_acquisition/outreach/first_touch_body', '', $scope));
        if ($template === '') {
            $template = trim((string)$this->config('ai_acquisition/prompt/' . $type, '', $scope));
        }
        if ($template === '') {
            $template = trim((string)$this->config('ai_acquisition/prompt/default', '', $scope));
        }
        if ($template === '') {
            $template = "Hello {contact} team at {company},\n\n"
                . "I came across {company} ({country}) while researching buyers in this space: {evidence}\n\n"
                . "I work with {site} and would like to introduce what we do. If this is relevant to you, please reply and I will send details.\n\n"
                . "Best regards";
        }
        $company = trim((string)$lead->getData(Lead::schema_fields_COMPANY_NAME));
        $contact = trim((string)$lead->getData(Lead::schema_fields_CONTACT_NAME));
        $websiteName = $this->websiteName($lead);
        return strtr($template, [
            '{company}' => $company,
            '{contact}' => $contact !== '' ? $contact : $company,
            '{country}' => trim((string)$lead->getData(Lead::schema_fields_COUNTRY_NAME)),
            '{type}' => $type,
            '{evidence}' => mb_substr(trim((string)$lead->getData(Lead::schema_fields_SOURCE_EXCERPT)), 0, 300),
            '{site}' => $websiteName,
            '{email}' => trim((string)$lead->getData(Lead::schema_fields_EMAIL)),
        ]);
    }

    private function websiteName(Lead $lead): string
    {
        try {
            $website = (clone ObjectManager::getInstance(Website::class))
                ->where(Website::schema_fields_ID, (int)$lead->getData(Lead::schema_fields_WEBSITE_ID))
                ->find()->fetch();
            return trim((string)$website->getData(Website::schema_fields_NAME));
        } catch (\Throwable) {
            return '';
        }
    }

    private function hasOutConversation(int $leadId): bool
    {
        try {
            $rows = (clone ObjectManager::getInstance(LeadConversation::class))
                ->reset()->clearQuery()
                ->where(LeadConversation::schema_fields_LEAD_ID, $leadId)
                ->where(LeadConversation::schema_fields_DIRECTION, LeadConversation::DIRECTION_OUT)
                ->limit(1)
                ->select()->fetchArray();
            return !empty($rows);
        } catch (\Throwable) {
            return false;
        }
    }

    private function countOutToday(): int
    {
        try {
            $dayStart = strtotime(date('Y-m-d 00:00:00'));
            $rows = (clone ObjectManager::getInstance(LeadConversation::class))
                ->reset()->clearQuery()
                ->where(LeadConversation::schema_fields_DIRECTION, LeadConversation::DIRECTION_OUT)
                ->where(LeadConversation::schema_fields_SENT_AT, $dayStart, '>=')
                ->limit(1001)
                ->select()->fetchArray();
            return count((array)$rows);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function latestMailMessageId(int $leadId): int
    {
        try {
            return ObjectManager::getInstance(MailMessageLookupInterface::class)
                ->latestIdBySource(LeadConversation::MAIL_SOURCE, $leadId);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function writeOutConversation(Lead $lead, string $body, int $messageId, bool $automatic): int
    {
        try {
            $conversation = (clone ObjectManager::getInstance(LeadConversation::class))->clearData()->reset()->setData([
                LeadConversation::schema_fields_LEAD_ID => (int)$lead->getId(),
                LeadConversation::schema_fields_RUN_ID => 0,
                LeadConversation::schema_fields_DIRECTION => LeadConversation::DIRECTION_OUT,
                LeadConversation::schema_fields_CHANNEL => LeadConversation::CHANNEL_EMAIL,
                LeadConversation::schema_fields_MAIL_MESSAGE_ID => $messageId,
                LeadConversation::schema_fields_ROLE => LeadConversation::ROLE_AGENT,
                LeadConversation::schema_fields_CONTENT => $body,
                LeadConversation::schema_fields_TOKENS_IN => 0,
                LeadConversation::schema_fields_TOKENS_OUT => 0,
                LeadConversation::schema_fields_HUMAN_APPROVED => $automatic ? 0 : 1,
                LeadConversation::schema_fields_SENT_AT => time(),
            ])->save();
            return (int)$conversation->getId();
        } catch (\Throwable) {
            return 0;
        }
    }
}
