<?php

declare(strict_types=1);

namespace Weline\Mail\Service\Mailbox;

use Weline\Framework\Manager\ObjectManager;
use Weline\Mail\Model\MailAccount;
use Weline\Mail\Service\MailOutboundRelaySecretService;
use Weline\Smtp\Model\SmtpService;

/**
 * Resend inbound 桥接：云主机封 25 口时，域 MX 指 Resend receiving，
 * 本服务轮询 resend 收件 API 拉 raw MIME，经 stalwart 25 口本地无认证投递
 * 注入到对应企业邮箱，之后由 MailInboundPullService 的 JMAP 管道落台账/派发。
 *
 * 复用凭据：外投共享 SmtpService(host=smtp.resend.com) 的 password_sealed
 * 即 resend API key（resend 的 SMTP 口令与 API key 同值），不另设配置。
 *
 * 去重口径：var/mail/resend-inbound-bridge.json 按 resend email_id 记账，
 * 成功投递才记账——失败的重试，成功的幂等不再碰。
 * 非本域/无本地邮箱的收件人：记账为 skipped（不重试，避免垃圾信死循环冲刷）。
 */
final class MailResendInboundBridgeService
{
    private const STATE_FILE_REL = 'var/mail/resend-inbound-bridge.json';
    private const STATE_KEEP = 1000;
    private const LIST_LIMIT = 30;
    private const API_BASE = 'https://api.resend.com';

    /** @var null|callable(string,array<string,string>):array{code:int,body:string} */
    private $httpGet;
    /** @var null|callable(string,string,string,string):string SMTP 注入器 (host,port,mailFrom,rcptTo,mime)->响应尾行 */
    private $smtpInject;
    private string $apiKeyOverride = '';
    /** @var array<string,string>|null */
    private ?array $mailboxMapOverride = null;
    private string $statePathOverride = '';

    /**
     * 无参构造：框架 ObjectManager 共享单例友好。
     * 测试钩子一律走 withTestHooks() 显式注入——构造带可空 callable/array 参数
     * 会被 DI 容器按类型自动装配出非默认值（空数组），静默改语义（实证踩坑）。
     */
    public function __construct()
    {
    }

    /**
     * 测试钩子：注入 HTTP/SMTP 桩与隔离状态文件。
     *
     * @param null|callable $httpGet    function(string $url, array $headers): array{code:int,body:string}
     * @param null|callable $smtpInject function(string $host,string $port,string $mailFrom,string $rcpt,string $mime): string
     * @param array<string,string>|null $mailboxMapOverride 测试注入本地邮箱表（null=读 MailAccount）
     */
    public function withTestHooks(
        ?callable $httpGet = null,
        ?callable $smtpInject = null,
        string $apiKeyOverride = '',
        ?array $mailboxMapOverride = null,
        string $statePathOverride = ''
    ): static {
        $this->httpGet = $httpGet;
        $this->smtpInject = $smtpInject;
        $this->apiKeyOverride = $apiKeyOverride;
        $this->mailboxMapOverride = $mailboxMapOverride;
        $this->statePathOverride = $statePathOverride;
        return $this;
    }

    /**
     * 主入口：拉一轮。返回统计（accounts 恒 0 占位不需要；保持与 pull 类同构的报告面）。
     *
     * @return array{listed:int,imported:int,skipped:int,errors:list<string>}
     */
    public function pullOnce(bool $verbose = false): array
    {
        $stats = ['listed' => 0, 'imported' => 0, 'skipped' => 0, 'errors' => []];
        try {
            $apiKey = $this->resolveApiKey();
        } catch (\Throwable $e) {
            // 库不可达/表未装时 cron 不炸，报错误行即可
            $stats['errors'][] = 'resend API key 解析异常: ' . mb_substr($e->getMessage(), 0, 120);
            return $stats;
        }
        if ($apiKey === '') {
            $stats['errors'][] = 'resend API key 未配置（无 active 的 smtp.resend.com 外投共享服务）';
            return $stats;
        }

        $list = $this->apiGetJson('/emails/receiving?limit=' . self::LIST_LIMIT, $apiKey);
        if ($list === null) {
            $stats['errors'][] = 'resend receiving list 请求失败';
            return $stats;
        }
        $rows = is_array($list['data'] ?? null) ? $list['data'] : [];
        $stats['listed'] = count($rows);
        if ($rows === []) {
            return $stats;
        }

        $seen = $this->loadState();
        $localMailboxes = $this->mapLocalMailboxes();
        $dirty = false;

        // 列表倒序（旧→新）处理，中断时下次从断点继续
        foreach (array_reverse($rows) as $row) {
            $emailId = trim((string)($row['id'] ?? ''));
            if ($emailId === '' || isset($seen[$emailId])) {
                continue;
            }
            try {
                $outcome = $this->importOne($emailId, $apiKey, $localMailboxes);
                if ($outcome === 'imported') {
                    $stats['imported']++;
                } else {
                    $stats['skipped']++;
                }
                $seen[$emailId] = time() . ':' . $outcome;
                $dirty = true;
            } catch (\Throwable $e) {
                // 不记账——下轮重试
                $stats['errors'][] = $emailId . ': ' . mb_substr($e->getMessage(), 0, 200);
            }
        }

        if ($dirty) {
            $this->saveState($seen);
        }
        return $stats;
    }

    /**
     * 拉单封 raw MIME 并注入 stalwart。
     *
     * @param array<string,string> $localMailboxes 邮箱（小写）=> 邮箱
     * @return string imported|skipped
     */
    private function importOne(string $emailId, string $apiKey, array $localMailboxes): string
    {
        $detail = $this->apiGetJson('/emails/receiving/' . rawurlencode($emailId), $apiKey);
        if ($detail === null) {
            throw new \RuntimeException('receiving detail 请求失败');
        }
        $recipients = [];
        foreach ((array)($detail['to'] ?? []) as $to) {
            $addr = strtolower(trim((string)$to));
            if ($addr !== '') {
                $recipients[] = $addr;
            }
        }
        if ($recipients === []) {
            foreach ((array)($detail['received_for'] ?? []) as $to) {
                $addr = strtolower(trim((string)$to));
                if ($addr !== '') {
                    $recipients[] = $addr;
                }
            }
        }
        $targets = array_values(array_intersect($recipients, array_keys($localMailboxes)));
        if ($targets === []) {
            return 'skipped';
        }

        $rawUrl = (string)($detail['raw']['download_url'] ?? '');
        if ($rawUrl === '') {
            throw new \RuntimeException('raw download_url 缺失');
        }
        $mime = $this->httpGetRaw($rawUrl);
        if ($mime === '') {
            throw new \RuntimeException('raw MIME 下载为空');
        }

        $mailFrom = strtolower(trim((string)($detail['from'] ?? '')));
        if (!preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $mailFrom)) {
            $mailFrom = '';
        }
        foreach ($targets as $rcpt) {
            $this->injectSmtp('127.0.0.1', 25, $mailFrom, $rcpt, $mime);
        }
        return 'imported';
    }

    /**
     * 解出 resend API key：active + external + smtp.resend.com 的共享外投服务密码。
     */
    public function resolveApiKey(): string
    {
        if ($this->apiKeyOverride !== '') {
            return $this->apiKeyOverride;
        }
        /** @var SmtpService $service */
        $service = ObjectManager::getInstance(SmtpService::class);
        $service->clear()->reset()
            ->where(SmtpService::schema_fields_SMTP_HOSTNAME, 'smtp.resend.com')
            ->where(SmtpService::schema_fields_STATUS, 'active')
            ->where(SmtpService::schema_fields_USERNAME, 'resend');
        $row = $service->select()->fetch();
        $sealed = '';
        if ($row) {
            $model = $row->toModels()[0] ?? null;
            if ($model instanceof SmtpService) {
                $sealed = (string)$model->getData(SmtpService::schema_fields_PASSWORD_SEALED);
            } elseif (is_array($row)) {
                $sealed = (string)($row[SmtpService::schema_fields_PASSWORD_SEALED] ?? '');
            }
        }
        if ($sealed === '') {
            return '';
        }
        try {
            /** @var MailOutboundRelaySecretService $secretService */
            $secretService = ObjectManager::getInstance(MailOutboundRelaySecretService::class);
            return trim($secretService->open($sealed));
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * active 企业邮箱全集：email(小写) => email。
     *
     * @return array<string,string>
     */
    private function mapLocalMailboxes(): array
    {
        if ($this->mailboxMapOverride !== null) {
            return $this->mailboxMapOverride;
        }
        /** @var MailAccount $model */
        $model = clone ObjectManager::getInstance(MailAccount::class);
        $rows = $model->clear()->reset()
            ->where(MailAccount::schema_fields_STATUS, 'active')
            ->fields([MailAccount::schema_fields_EMAIL])
            ->select()->fetchArray();
        $map = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $email = strtolower(trim((string)($row[MailAccount::schema_fields_EMAIL] ?? '')));
            if ($email !== '') {
                $map[$email] = $email;
            }
        }
        return $map;
    }

    // ---- resend API ----

    /**
     * @return array<string,mixed>|null
     */
    private function apiGetJson(string $path, string $apiKey): ?array
    {
        $resp = $this->http(self::API_BASE . $path, [
            'Authorization: Bearer ' . $apiKey,
            'Accept: application/json',
        ]);
        if ($resp['code'] < 200 || $resp['code'] >= 300) {
            return null;
        }
        $json = json_decode($resp['body'], true);
        return is_array($json) ? $json : null;
    }

    private function httpGetRaw(string $url): string
    {
        // 签名下载 URL 自带凭据，不带 auth 头
        $resp = $this->http($url, []);
        if ($resp['code'] < 200 || $resp['code'] >= 300) {
            return '';
        }
        return $resp['body'];
    }

    /**
     * @param list<string> $headers
     * @return array{code:int,body:string}
     */
    private function http(string $url, array $headers): array
    {
        if ($this->httpGet !== null) {
            return ($this->httpGet)($url, $headers);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
        ]);
        if ($headers !== []) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($body) ? $body : ''];
    }

    // ---- stalwart SMTP 注入（25 口本地无认证投递）----

    private function injectSmtp(string $host, int $port, string $mailFrom, string $rcpt, string $mime): void
    {
        if ($this->smtpInject !== null) {
            ($this->smtpInject)($host, (string)$port, $mailFrom, $rcpt, $mime);
            return;
        }
        $fp = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 10);
        if (!$fp) {
            throw new \RuntimeException('stalwart 25 连接失败: ' . (string)$errstr);
        }
        stream_set_timeout($fp, 15);
        try {
            $this->smtpRead($fp);
            $this->smtpCmd($fp, 'EHLO resend-bridge.local');
            $this->smtpCmd($fp, 'MAIL FROM:<' . ($mailFrom !== '' ? $mailFrom : 'resend-bridge@localhost') . '>');
            $this->smtpCmd($fp, 'RCPT TO:<' . $rcpt . '>');
            fwrite($fp, "DATA\r\n");
            $this->smtpRead($fp);
            // 规范化行尾 + dot-stuffing，防 MIME 内 . 行截断
            $normalized = preg_replace('/\r\n|\r|\n/', "\r\n", $mime) ?? $mime;
            $stuffed = preg_replace('/^\./m', '..', $normalized) ?? $normalized;
            fwrite($fp, $stuffed . "\r\n.\r\n");
            $accept = $this->smtpRead($fp);
            if (!str_starts_with(trim($accept), '250')) {
                throw new \RuntimeException('stalwart 拒收: ' . trim($accept));
            }
            $this->smtpCmd($fp, 'QUIT');
        } finally {
            fclose($fp);
        }
    }

    private function smtpRead($fp): string
    {
        $out = '';
        while (($line = fgets($fp, 512)) !== false) {
            $out .= $line;
            if (preg_match('/^\d{3} /', $line)) {
                break;
            }
        }
        return $out;
    }

    private function smtpCmd($fp, string $cmd): string
    {
        fwrite($fp, $cmd . "\r\n");
        $resp = $this->smtpRead($fp);
        if (!preg_match('/^[23]\d{2}[ \-]/m', $resp)) {
            throw new \RuntimeException('SMTP ' . strtok($cmd, ' ') . ' 被拒: ' . trim($resp));
        }
        return $resp;
    }

    // ---- 去重状态 ----

    /**
     * @return array<string,string>
     */
    private function loadState(): array
    {
        $path = $this->statePath();
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string)file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string,string> $seen
     */
    private function saveState(array $seen): void
    {
        arsort($seen);
        $seen = array_slice($seen, 0, self::STATE_KEEP, true);
        $path = $this->statePath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($path, json_encode($seen, JSON_UNESCAPED_UNICODE));
    }

    private function statePath(): string
    {
        if ($this->statePathOverride !== '') {
            return $this->statePathOverride;
        }
        return rtrim((string)BP, '/\\') . DIRECTORY_SEPARATOR . self::STATE_FILE_REL;
    }
}
