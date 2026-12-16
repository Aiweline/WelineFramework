<?php
declare(strict_types=1);
/**
 * 线上首次触达探针：在目标站安装内开启 auto_enabled，建探针线索触发自动触达，
 * 断言 sent 落库与状态推进，输出 JSON 证据，清理探针行（开关保持开启）。
 * 收件人缺省取同域名另一启用账户，取不到则自寄发件账户本身（站内测试邮件）。
 * 全程走模型查询（不写死表名/前缀，兼容各站 DB 配置差异）。
 * 运行（站根目录）：ACQ_WEBSITE_ID=<id> php -d opcache.enable_cli=0 tests/acq_outreach_prod_probe.php
 */
$root = getenv('ACQ_SITE_ROOT') ?: dirname(__DIR__);
require $root . '/app/bootstrap.php';

use Weline\AiAcquisition\Model\Lead;
use Weline\AiAcquisition\Model\LeadConversation;
use Weline\AiAcquisition\Service\Lead\LeadService;
use Weline\AiAcquisition\Setup\AcquisitionRoleSeeder;
use Weline\AiAcquisition\Setup\CareRoleSeeder;
use Weline\Framework\Manager\ObjectManager;
use Weline\Mail\Model\MailAccount;
use Weline\Mail\Model\MailDomain;
use Weline\Mail\Model\MailMessage;
use Weline\SystemConfig\Api\ConfigReader;
use Weline\SystemConfig\Model\SystemConfig;
use Weline\Websites\Model\WebsiteDomain;

$out = ['site_root' => $root, 'at' => date('c')];
$fail = static function (string $step, string $reason) use (&$out): never {
    $out['verdict'] = 'FAIL';
    $out['fail_step'] = $step;
    $out['fail_reason'] = $reason;
    echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\nPROBE FAIL\n";
    exit(1);
};
$fetchRows = static function (string $class, callable $build): array {
    try {
        $model = (clone ObjectManager::getInstance($class))->reset()->clearQuery();
        $outRows = $build($model);
        return is_array($outRows) ? $outRows : [];
    } catch (\Throwable) {
        return [];
    }
};

// ── 盘点：网站域名、邮局域名、邮箱账户 ──
$websiteDomains = $fetchRows(WebsiteDomain::class, static fn($m) => $m
    ->order(WebsiteDomain::schema_fields_WEBSITE_ID, 'ASC')
    ->order(WebsiteDomain::schema_fields_IS_PRIMARY, 'DESC')
    ->limit(50)->select()->fetchArray());
$mailDomains = $fetchRows(MailDomain::class, static fn($m) => $m
    ->order(MailDomain::schema_fields_ID, 'ASC')
    ->limit(50)->select()->fetchArray());
$accounts = $fetchRows(MailAccount::class, static fn($m) => $m
    ->order(MailAccount::schema_fields_ID, 'ASC')
    ->limit(100)->select()->fetchArray());
$out['website_domains'] = array_map(static fn($r) => [
    'website_id' => (int)($r[WebsiteDomain::schema_fields_WEBSITE_ID] ?? 0),
    'domain' => (string)($r[WebsiteDomain::schema_fields_DOMAIN] ?? ''),
    'is_primary' => (int)($r[WebsiteDomain::schema_fields_IS_PRIMARY] ?? 0),
], $websiteDomains);
$out['mail_domains'] = array_map(static fn($r) => [
    'domain_id' => (int)($r[MailDomain::schema_fields_ID] ?? 0),
    'domain_name' => (string)($r[MailDomain::schema_fields_DOMAIN_NAME] ?? ''),
    'engine' => (string)($r[MailDomain::schema_fields_ENGINE] ?? ''),
    'status' => (string)($r[MailDomain::schema_fields_STATUS] ?? ''),
    'default_smtp_account_id' => (int)($r[MailDomain::schema_fields_DEFAULT_SMTP_ACCOUNT_ID] ?? 0),
], $mailDomains);
$out['accounts'] = array_map(static fn($r) => [
    'account_id' => (int)($r[MailAccount::schema_fields_ID] ?? 0),
    'domain_id' => (int)($r[MailAccount::schema_fields_DOMAIN_ID] ?? 0),
    'email' => (string)($r[MailAccount::schema_fields_EMAIL] ?? ''),
    'status' => (string)($r[MailAccount::schema_fields_STATUS] ?? ''),
    'is_system' => (int)($r[MailAccount::schema_fields_IS_SYSTEM] ?? 0),
], $accounts);

$websiteId = getenv('ACQ_WEBSITE_ID') !== false && getenv('ACQ_WEBSITE_ID') !== '' ? (int)getenv('ACQ_WEBSITE_ID') : -1;
if ($websiteId < 0) {
    foreach ($websiteDomains as $wd) {
        $cand = strtolower(trim((string)($wd[WebsiteDomain::schema_fields_DOMAIN] ?? ''), ' .'));
        foreach (array_values(array_unique([$cand, preg_replace('/^www\./', '', $cand)])) as $candidate) {
            foreach ($mailDomains as $md) {
                if (strcasecmp((string)($md[MailDomain::schema_fields_DOMAIN_NAME] ?? ''), $candidate) === 0) {
                    $websiteId = (int)($wd[WebsiteDomain::schema_fields_WEBSITE_ID] ?? 0);
                    break 3;
                }
            }
        }
    }
}
if ($websiteId < 0) {
    $fail('discover', '未找到网站主域名与邮局域名匹配的网站，请显式传 ACQ_WEBSITE_ID');
}
$out['website_id'] = $websiteId;

// ── 开关：全局开启 + 角色种子 ──
$configModel = ObjectManager::getInstance(SystemConfig::class);
$configModel->setConfig('ai_acquisition/outreach/auto_enabled', '1', 'Weline_AiAcquisition', ConfigReader::area_BACKEND);
$configModel->setConfig('ai_acquisition/care/enabled', '1', 'Weline_AiAcquisition', ConfigReader::area_BACKEND);
ObjectManager::getInstance(CareRoleSeeder::class)->ensure();
ObjectManager::getInstance(AcquisitionRoleSeeder::class)->ensure();
$out['auto_enabled'] = (int)(new ConfigReader())->get('ai_acquisition/outreach/auto_enabled', 'Weline_AiAcquisition', ConfigReader::area_BACKEND, 0);
if ($out['auto_enabled'] !== 1) {
    $fail('config', 'auto_enabled 未生效');
}

// ── 收件人：优先同域名另一启用账户，其次发件账户本身 ──
$wdRows = $fetchRows(WebsiteDomain::class, static fn($m) => $m
    ->where(WebsiteDomain::schema_fields_WEBSITE_ID, $websiteId)
    ->order(WebsiteDomain::schema_fields_IS_PRIMARY, 'DESC')
    ->limit(5)->select()->fetchArray());
$domainName = '';
$mdRow = null;
foreach ($wdRows as $wdRow) {
    $candidate = strtolower(trim((string)($wdRow[WebsiteDomain::schema_fields_DOMAIN] ?? ''), ' .'));
    foreach (array_values(array_unique([$candidate, preg_replace('/^www\./', '', $candidate)])) as $cand) {
        foreach ($mailDomains as $md) {
            if (strcasecmp((string)($md[MailDomain::schema_fields_DOMAIN_NAME] ?? ''), $cand) === 0) {
                $mdRow = $md;
                $domainName = $cand;
                break 2;
            }
        }
    }
    if ($mdRow !== null) {
        break;
    }
}
$mailDomainId = (int)($mdRow[MailDomain::schema_fields_ID] ?? 0);
$defaultAccountId = (int)($mdRow[MailDomain::schema_fields_DEFAULT_SMTP_ACCOUNT_ID] ?? 0);
$senderEmail = '';
foreach ($accounts as $acc) {
    if ((int)$acc[MailAccount::schema_fields_ID] === $defaultAccountId) {
        $senderEmail = (string)$acc[MailAccount::schema_fields_EMAIL];
        break;
    }
}
if ($senderEmail === '' && $mailDomainId > 0) {
    foreach ($accounts as $acc) {
        if ((int)($acc[MailAccount::schema_fields_DOMAIN_ID] ?? 0) === $mailDomainId
            && (int)($acc[MailAccount::schema_fields_IS_SYSTEM] ?? 0) === 1
            && ($acc[MailAccount::schema_fields_STATUS] ?? '') === 'active') {
            $senderEmail = (string)$acc[MailAccount::schema_fields_EMAIL];
            break;
        }
    }
}
$recipient = trim((string)(getenv('ACQ_RECIPIENT') ?: ''));
if ($recipient === '' && $mailDomainId > 0) {
    foreach ($accounts as $acc) {
        if ((int)($acc[MailAccount::schema_fields_DOMAIN_ID] ?? 0) === $mailDomainId
            && ($acc[MailAccount::schema_fields_STATUS] ?? '') === 'active'
            && strcasecmp((string)$acc[MailAccount::schema_fields_EMAIL], $senderEmail) !== 0) {
            $recipient = (string)$acc[MailAccount::schema_fields_EMAIL];
            break;
        }
    }
}
if ($recipient === '') {
    $recipient = $senderEmail;
}
if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
    $fail('recipient', '无可用站内收件人 sender=' . $senderEmail . ' domain=' . $domainName);
}
$out['expected_sender'] = $senderEmail;
$out['recipient'] = $recipient;

// ── 建探针线索触发自动触达 ──
$leadService = ObjectManager::getInstance(LeadService::class);
$saved = $leadService->save([
    Lead::schema_fields_WEBSITE_ID => $websiteId,
    Lead::schema_fields_COMPANY_NAME => 'ACQ Prod Probe Co',
    Lead::schema_fields_COMPANY_DOMAIN => 'acq-prod-probe.example.com',
    Lead::schema_fields_COUNTRY_CODE => 'US',
    Lead::schema_fields_COUNTRY_NAME => 'United States',
    Lead::schema_fields_EMAIL => $recipient,
    Lead::schema_fields_LEAD_TYPE => 'retailer',
    Lead::schema_fields_OUTREACH_TARGET => 1,
    Lead::schema_fields_AI_AUTO_REPLY => 1,
    Lead::schema_fields_STATUS => Lead::STATUS_NEW,
    Lead::schema_fields_SOURCE_URL => 'https://example.com/acq-prod-probe',
    Lead::schema_fields_SOURCE_EXCERPT => 'ACQ outreach prod probe',
]);
$leadId = (int)($saved['lead']['id'] ?? $saved['id'] ?? 0);
if ($leadId <= 0) {
    $fail('create', '建线索失败: ' . json_encode($saved));
}
$out['lead_id'] = $leadId;
$leadRow = $leadService->find($leadId);
$out['lead_status'] = (string)($leadRow[Lead::schema_fields_STATUS] ?? '');
$convRows = $fetchRows(LeadConversation::class, static fn($m) => $m
    ->where(LeadConversation::schema_fields_LEAD_ID, $leadId)
    ->where(LeadConversation::schema_fields_DIRECTION, LeadConversation::DIRECTION_OUT)
    ->order(LeadConversation::schema_fields_ID, 'DESC')
    ->limit(1)->select()->fetchArray());
$conv = $convRows[0] ?? null;
$out['out_conversation'] = $conv ? [
    'id' => (int)($conv[LeadConversation::schema_fields_ID] ?? 0),
    'role' => (string)($conv[LeadConversation::schema_fields_ROLE] ?? ''),
    'mail_message_id' => (int)($conv[LeadConversation::schema_fields_MAIL_MESSAGE_ID] ?? 0),
] : null;
$mailRows = $fetchRows(MailMessage::class, static fn($m) => $m
    ->where(MailMessage::schema_fields_SOURCE, LeadConversation::MAIL_SOURCE)
    ->where(MailMessage::schema_fields_SOURCE_ID, $leadId)
    ->order(MailMessage::schema_fields_ID, 'ASC')
    ->limit(10)->select()->fetchArray());
$out['mail_rows'] = array_map(static fn($r) => [
    'message_id' => (int)($r[MailMessage::schema_fields_ID] ?? 0),
    'from_email' => (string)($r[MailMessage::schema_fields_FROM_EMAIL] ?? ''),
    'to_email' => (string)($r[MailMessage::schema_fields_TO_EMAIL] ?? ''),
    'folder' => (string)($r[MailMessage::schema_fields_FOLDER] ?? ''),
    'subject' => (string)($r[MailMessage::schema_fields_SUBJECT] ?? ''),
], $mailRows);
$pass = ($leadRow[Lead::schema_fields_STATUS] ?? '') === Lead::STATUS_CONTACTED
    && $conv !== null && (int)($conv[LeadConversation::schema_fields_MAIL_MESSAGE_ID] ?? 0) > 0
    && !empty($mailRows);

// ── 清理探针行（开关保持开启） ──
try {
    (clone ObjectManager::getInstance(LeadConversation::class))->reset()->clearQuery()
        ->where(LeadConversation::schema_fields_LEAD_ID, $leadId)->delete();
} catch (\Throwable) {
}
try {
    (clone ObjectManager::getInstance(MailMessage::class))->reset()->clearQuery()
        ->where(MailMessage::schema_fields_SOURCE, LeadConversation::MAIL_SOURCE)
        ->where(MailMessage::schema_fields_SOURCE_ID, $leadId)->delete();
} catch (\Throwable) {
}
$leadService->delete($leadId);
$out['cleaned'] = ['lead_left' => $leadService->find($leadId) === null ? 0 : 1];

if (!$pass) {
    $out['verdict'] = 'FAIL';
    echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\nPROBE FAIL\n";
    exit(1);
}
$out['verdict'] = 'PASS';
echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\nPROBE PASS\n";
