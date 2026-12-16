<?php
declare(strict_types=1);
/**
 * AiAcquisition 内置触达流程 E2E（本地模拟）：
 * 开 auto_enabled → LeadService::save 建线索（观察者自动触达，fake 域模拟）
 * → 幂等复触拒绝 → 模拟回信回绑 → Care 入队 → 转客户 → 清理夹具并恢复开关。
 * 运行：php -d opcache.enable_cli=0 tests/acq_outreach_e2e.php
 */
require dirname(__DIR__) . '/app/bootstrap.php';

use Weline\AiAcquisition\Model\InboundLeadMailBinder;
use Weline\AiAcquisition\Model\Lead;
use Weline\AiAcquisition\Model\LeadConversation;
use Weline\AiAcquisition\Service\Care\CareOrchestrator;
use Weline\AiAcquisition\Service\Customer\LeadConverter;
use Weline\AiAcquisition\Service\Lead\LeadService;
use Weline\AiAcquisition\Service\Outreach\OutreachService;
use Weline\AiAcquisition\Setup\AcquisitionRoleSeeder;
use Weline\AiAcquisition\Setup\CareRoleSeeder;
use Weline\Framework\Database\ConnectionFactory;
use Weline\Framework\Manager\ObjectManager;
use Weline\Mail\Model\MailAccount;
use Weline\Mail\Model\MailMessage;
use Weline\Mail\Service\MailSmtpAccountService;
use Weline\SystemConfig\Api\ConfigReader;
use Weline\SystemConfig\Model\SystemConfig;

const E2E_DEDUPE = 'acq-e2e-outreach-fixed-0001';
const E2E_EMAIL = 'acq-e2e-buyer@example.com';
const E2E_COMPANY = 'ACQ E2E Outreach Co';

$fail = static function (string $step, string $reason): never {
    echo "[FAIL] {$step}: {$reason}\nE2E FAIL\n";
    exit(1);
};
$pass = static function (string $step, string $note, array $ev = []): void {
    echo "[PASS] {$step} {$note} " . ($ev ? json_encode($ev, JSON_UNESCAPED_SLASHES) : '') . "\n";
};
$pdo = static fn(): PDO => ConnectionFactory::getInstance()->getConnector()->getWrappedConnection()->getPdo();
$q1 = static function (string $sql, array $p = []) use ($pdo): ?array {
    $st = $pdo()->prepare($sql);
    $st->execute($p);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
};

// ── S1 配置：开自动触达 + Care；发件账户用既有 fake 域账户（本地模拟） ──
$configModel = ObjectManager::getInstance(SystemConfig::class);
$configModel->setConfig('ai_acquisition/outreach/auto_enabled', '1', 'Weline_AiAcquisition', ConfigReader::area_BACKEND);
$configModel->setConfig('ai_acquisition/outreach/mail_account_id', '1', 'Weline_AiAcquisition', ConfigReader::area_BACKEND);
$configModel->setConfig('ai_acquisition/care/enabled', '1', 'Weline_AiAcquisition', ConfigReader::area_BACKEND);
ObjectManager::getInstance(CareRoleSeeder::class)->ensure();
ObjectManager::getInstance(AcquisitionRoleSeeder::class)->ensure();
$smtp = ObjectManager::getInstance(MailSmtpAccountService::class);
$acctCfg = $smtp->getAccountConfig(1);
if (!$acctCfg || empty($acctCfg['is_fake'])) {
    $fail('S1', '账户 1 非 fake 域，本地 E2E 拒绝在非模拟账户上运行: ' . json_encode($acctCfg));
}
$reader = new ConfigReader();
if ((int)$reader->get('ai_acquisition/outreach/auto_enabled', 'Weline_AiAcquisition', ConfigReader::area_BACKEND, 0) !== 1) {
    $fail('S1', 'auto_enabled 写入后读回失败');
}
$pass('S1', '开关已开，发件账户=' . $acctCfg['email'] . ' (fake 模拟域)', ['account_id' => 1]);

// ── S2 建线索 → 观察者自动触达 ─────────────────────────────────────
$leadService = ObjectManager::getInstance(LeadService::class);
$saved = $leadService->save([
    Lead::schema_fields_WEBSITE_ID => 0,
    Lead::schema_fields_COMPANY_NAME => E2E_COMPANY,
    Lead::schema_fields_COMPANY_DOMAIN => 'acq-e2e.example.com',
    Lead::schema_fields_COUNTRY_CODE => 'US',
    Lead::schema_fields_COUNTRY_NAME => 'United States',
    Lead::schema_fields_EMAIL => E2E_EMAIL,
    Lead::schema_fields_LEAD_TYPE => 'retailer',
    Lead::schema_fields_OUTREACH_TARGET => 1,
    Lead::schema_fields_AI_AUTO_REPLY => 1,
    Lead::schema_fields_STATUS => Lead::STATUS_NEW,
    Lead::schema_fields_SOURCE_URL => 'https://example.com/acq-e2e',
    Lead::schema_fields_SOURCE_EXCERPT => 'E2E outreach fixture evidence',
    Lead::schema_fields_DEDUPE_HASH => E2E_DEDUPE,
]);
$leadId = (int)($saved['lead']['id'] ?? $saved['id'] ?? $saved['lead_id'] ?? 0);
if ($leadId <= 0) {
    $row = $q1("SELECT id FROM w_ai_acquisition_lead WHERE email=:e ORDER BY id DESC LIMIT 1", ['e' => E2E_EMAIL]);
    $leadId = (int)($row['id'] ?? 0);
}
if ($leadId <= 0) {
    $fail('S2', '建线索失败: ' . json_encode($saved));
}
$leadRow = $q1("SELECT status FROM w_ai_acquisition_lead WHERE id=:id", ['id' => $leadId]);
if (($leadRow['status'] ?? '') !== Lead::STATUS_CONTACTED) {
    $fail('S2', '自动触达未推进 status→contacted，实际=' . ($leadRow['status'] ?? 'null') . ' saved=' . json_encode($saved));
}
$convOut = $q1("SELECT id,role,mail_message_id,content FROM w_ai_acquisition_conversation WHERE lead_id=:id AND direction='out' ORDER BY id DESC LIMIT 1", ['id' => $leadId]);
if (!$convOut || $convOut['role'] !== LeadConversation::ROLE_AGENT || (int)$convOut['mail_message_id'] <= 0) {
    $fail('S2', 'out 会话行断言失败: ' . json_encode($convOut));
}
$mailOut = $q1("SELECT message_id,from_email,to_email,folder,subject FROM w_weline_mail_message WHERE message_id=:mid", ['mid' => (int)$convOut['mail_message_id']]);
if (!$mailOut || $mailOut['from_email'] !== 'support@quote-test.invalid' || $mailOut['to_email'] !== E2E_EMAIL) {
    $fail('S2', 'sent 邮件行断言失败: ' . json_encode($mailOut));
}
if (str_contains((string)$mailOut['subject'], '%1') || !str_contains((string)$mailOut['subject'], E2E_COMPANY)) {
    $fail('S2', '主题占位符未替换: ' . $mailOut['subject']);
}
$pass('S2', '自动触达发出并落库(fake模拟)', ['lead_id' => $leadId, 'conv_out_id' => (int)$convOut['id'], 'mail_out_id' => (int)$mailOut['message_id'], 'subject' => $mailOut['subject']]);

// ── S3 幂等：status 回拨 new 后显式复触必须被 already_touched 拒绝 ──
$pdo()->prepare("UPDATE w_ai_acquisition_lead SET status='new' WHERE id=:id")->execute(['id' => $leadId]);
$lead = (clone ObjectManager::getInstance(Lead::class))->load($leadId);
$again = ObjectManager::getInstance(OutreachService::class)->touchLead($lead, false);
if (($again['skipped'] ?? '') !== 'already_touched') {
    $fail('S3', '复触未被幂等拒绝: ' . json_encode($again));
}
$pdo()->prepare("UPDATE w_ai_acquisition_lead SET status='contacted' WHERE id=:id")->execute(['id' => $leadId]);
$pass('S3', '幂等复触被拒 already_touched', $again);

// ── S4 模拟回信 → binder 回绑 → replied ───────────────────────────
$reply = ObjectManager::getInstance(MailMessage::class);
$reply->clearData()->reset()->setData([
    MailMessage::schema_fields_ACCOUNT_ID => 1,
    MailMessage::schema_fields_FOLDER => 'inbox',
    MailMessage::schema_fields_FROM_EMAIL => E2E_EMAIL,
    MailMessage::schema_fields_TO_EMAIL => 'support@quote-test.invalid',
    MailMessage::schema_fields_SUBJECT => 'Re: ' . $mailOut['subject'],
    MailMessage::schema_fields_BODY => "Thanks for reaching out.\r\nPlease share your catalog.\r\n\r\n--\r\nE2E Buyer",
    MailMessage::schema_fields_SOURCE => 'ai_acquisition_lead',
    MailMessage::schema_fields_SOURCE_ID => $leadId,
])->save();
$replyId = (int)$reply->getId();
if ($replyId <= 0) {
    $fail('S4', '回信落库失败');
}
$bindResult = ObjectManager::getInstance(InboundLeadMailBinder::class)->bind($reply);
if (empty($bindResult['bound']) || (int)($bindResult['lead_id'] ?? 0) !== $leadId) {
    $fail('S4', 'bind 未回绑: ' . json_encode($bindResult));
}
$lead = (clone ObjectManager::getInstance(Lead::class))->load($leadId);
if ((string)$lead->getData(Lead::schema_fields_STATUS) !== Lead::STATUS_REPLIED) {
    $fail('S4', 'status 未流转 replied，实际=' . $lead->getData(Lead::schema_fields_STATUS));
}
$pass('S4', '回信回绑 + replied', ['mail_in_id' => $replyId]);

// ── S5 Care 入队（AI 回合生成本身需模型，未验证项单独标注） ────────
$care = ObjectManager::getInstance(CareOrchestrator::class)->enqueueInbound($lead, 'email', 'Please share your catalog.', ['mail_message_id' => $replyId]);
$careSkip = (string)($care['skipped'] ?? '');
if (in_array($careSkip, ['care_disabled', 'no_role', 'lead_auto_reply_off', 'status_not_eligible', 'empty_content'], true)) {
    $fail('S5', 'Care 入队被闸门拒绝: ' . json_encode($care));
}
$pass('S5', 'Care 入队受理(detached回合排队/或server回合)', $care);

// ── S6 转客户 ──────────────────────────────────────────────────────
$lead = (clone ObjectManager::getInstance(Lead::class))->load($leadId);
$converted = ObjectManager::getInstance(LeadConverter::class)->convert($lead);
$customerId = (int)($converted['customer_id'] ?? 0);
$customer = $customerId > 0 ? $q1("SELECT customer_id,email,customer_type,is_anonymous FROM w_customer WHERE customer_id=:id", ['id' => $customerId]) : null;
if (!$customer || $customer['customer_type'] !== 'ai_acquisition' || (int)$customer['is_anonymous'] !== 1) {
    $fail('S6', '转化断言失败: ' . json_encode($customer) . ' convert=' . json_encode($converted));
}
$pass('S6', '转匿名客户完成', ['customer_id' => $customerId, 'convert' => $converted]);

// ── 清理夹具并恢复开关 ─────────────────────────────────────────────
$pdo()->prepare("DELETE FROM w_ai_acquisition_conversation WHERE lead_id=:id")->execute(['id' => $leadId]);
$pdo()->prepare("DELETE FROM w_weline_mail_message WHERE source='ai_acquisition_lead' AND source_id=:id")->execute(['id' => $leadId]);
$leadService->delete($leadId);
$pdo()->prepare("DELETE FROM w_customer WHERE customer_id=:id AND email=:e")->execute(['id' => $customerId, 'e' => E2E_EMAIL]);
$configModel->setConfig('ai_acquisition/outreach/auto_enabled', '0', 'Weline_AiAcquisition', ConfigReader::area_BACKEND);
$leftLead = $q1("SELECT count(*) AS c FROM w_ai_acquisition_lead WHERE id=:id", ['id' => $leadId])['c'] ?? 0;
$leftCust = $q1("SELECT count(*) AS c FROM w_customer WHERE email=:e", ['e' => E2E_EMAIL])['c'] ?? 0;
$pass('CLEANUP', '夹具已清、auto_enabled 已恢复关闭', ['lead_left' => (int)$leftLead, 'customer_left' => (int)$leftCust]);
if ((int)$leftLead !== 0 || (int)$leftCust !== 0) {
    $fail('CLEANUP', '清理未净');
}

echo "E2E PASS\n";
