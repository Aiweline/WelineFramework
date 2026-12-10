<?php

declare(strict_types=1);

namespace Weline\Mail\Service\Mailbox;

use Weline\Framework\Event\EventsManager;
use Weline\Framework\Manager\ObjectManager;
use Weline\Mail\Model\MailAccount;
use Weline\Mail\Model\MailMessage;

/**
 * 收信拉取：把外部信箱里的未读来信落到 MailMessage 台账并派发
 * `Weline_Mail::mail_inbound` 事件（业务侧回绑线索/入站编排由订阅方处理）。
 *
 * - fake 引擎：来信本身就是 weline_mail_message 行（folder=inbox, is_read=0），
 *   直接 setSeen 标记已读后派发事件，免重复处理。
 * - Stalwart 引擎：来信在 JMAP 端，不落本地表；用 var/mail/inbound-pulled.json
 *   记录已处理的 jmap id 去重，落 MailMessage(source=mail_inbound) 后派发。
 *
 * 去重口径：拉取只扫未读，处理完即标已读——同一条消息两轮拉取只入一次事件。
 * 账户循环内单条失败不阻塞其余消息。
 */
final class MailInboundPullService
{
    /** 入站 MailMessage 行的业务来源标识（与业务无关的中性值）。 */
    private const INBOUND_SOURCE = 'mail_inbound';
    private const STATE_FILE_REL = 'var/mail/inbound-pulled.json';
    private const STATE_KEEP_PER_ACCOUNT = 500;
    private const LIST_LIMIT = 50;

    public function __construct(
        private readonly ?MailboxOpsService $mailboxOps = null,
    ) {
    }

    private function mailboxOps(): MailboxOpsService
    {
        return $this->mailboxOps ?? ObjectManager::getInstance(MailboxOpsService::class);
    }

    /**
     * 拉取全部 active 账号（或指定账号）的未读来信。
     *
     * @return array{accounts:int,messages:int,dispatched:int,errors:list<string>}
     */
    public function pullAll(int $onlyAccountId = 0, bool $verbose = false): array
    {
        $accounts = $this->listActiveAccounts($onlyAccountId);
        $stats = ['accounts' => 0, 'messages' => 0, 'dispatched' => 0, 'errors' => []];
        foreach ($accounts as $accountId) {
            $stats['accounts']++;
            try {
                $result = $this->pullAccount($accountId);
                $stats['messages'] += $result['messages'];
                $stats['dispatched'] += $result['dispatched'];
                $stats['errors'] = array_merge($stats['errors'], $result['errors']);
            } catch (\Throwable $e) {
                $stats['errors'][] = 'account#' . $accountId . ': ' . mb_substr($e->getMessage(), 0, 200);
            }
        }
        return $stats;
    }

    /**
     * @return array{messages:int,dispatched:int,errors:list<string>}
     */
    public function pullAccount(int $accountId): array
    {
        $ctx = $this->mailboxOps()->resolveAccount($accountId);
        /** @var MailAccount $account */
        $account = $ctx['account'];
        /** @var MailboxClientInterface $client */
        $client = $ctx['client'];
        $mailbox = (string)$ctx['mailbox'];
        $isFake = (bool)$ctx['is_fake'];

        $rows = $client->listMessages($mailbox, MailboxFolder::INBOX, self::LIST_LIMIT, true);
        $seen = $isFake ? null : $this->loadSeenSet($accountId);
        $stats = ['messages' => 0, 'dispatched' => 0, 'errors' => []];

        foreach ($rows as $row) {
            $remoteId = trim((string)($row['id'] ?? ''));
            if ($remoteId === '') {
                continue;
            }
            if ($seen !== null && isset($seen[$remoteId])) {
                // 已在台账里的历史信（用户手动标回未读时不重复入站）
                continue;
            }

            try {
                $full = $client->getMessage($mailbox, $remoteId) ?? $row;
                $payload = $this->buildPayload($account, $mailbox, $full, $remoteId);

                $messageId = $remoteId;
                if (!$isFake) {
                    $messageId = (string)$this->persistInbound($accountId, $payload);
                }

                // 先标已读再派发：处理过的消息下一轮不再被拉到。
                // setSeen 失败时本轮不派发（下轮未读仍会拉到，幂等安全）。
                $client->setSeen($mailbox, [$remoteId], true);
                $payload['message_id'] = $messageId;

                $data = $payload;
                ObjectManager::getInstance(EventsManager::class)
                    ->dispatch('Weline_Mail::mail_inbound', $data);
                if ($seen !== null) {
                    $seen[$remoteId] = time();
                }
                $stats['messages']++;
                $stats['dispatched']++;
            } catch (\Throwable $e) {
                $stats['errors'][] = $mailbox . '/' . $remoteId . ': ' . mb_substr($e->getMessage(), 0, 200);
            }
        }

        if ($seen !== null) {
            $this->saveSeenSet($accountId, $seen);
        }
        return $stats;
    }

    /**
     * @return list<int>
     */
    private function listActiveAccounts(int $onlyAccountId): array
    {
        $model = clone ObjectManager::getInstance(MailAccount::class);
        $query = $model->clear()->reset()
            ->where(MailAccount::schema_fields_STATUS, 'active');
        if ($onlyAccountId > 0) {
            $query->where(MailAccount::schema_fields_ID, $onlyAccountId);
        }
        $rows = $query->fields(MailAccount::schema_fields_ID)->select()->fetchArray();
        $ids = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = (int)($row[MailAccount::schema_fields_ID] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * 标准化入站载荷（fake/Stalwart 归一化行同构）。
     *
     * @return array{account_id:int,mailbox:string,remote_id:string,message_id:string,
     *   folder:string,from_email:string,from_name:string,to:string,subject:string,
     *   body:string,received_at:string}
     */
    private function buildPayload(MailAccount $account, string $mailbox, array $full, string $remoteId): array
    {
        [$fromEmail, $fromName] = $this->splitFrom((string)($full['from'] ?? ''));
        $body = trim((string)($full['body'] ?? ''));
        if ($body === '') {
            $body = trim(strip_tags((string)($full['html_body'] ?? '')));
        }
        return [
            'account_id' => (int)$account->getId(),
            'mailbox' => $mailbox,
            'remote_id' => $remoteId,
            'message_id' => $remoteId, // fake=MailMessage id；Stalwart=JMAP id（落库后回填自增 id）
            'folder' => MailboxFolder::INBOX,
            'from_email' => $fromEmail,
            'from_name' => $fromName,
            'to' => (string)($full['to'] ?? $mailbox),
            'subject' => (string)($full['subject'] ?? ''),
            'body' => $body,
            'received_at' => (string)($full['received_at'] ?? ''),
        ];
    }

    /**
     * 从 "Name <a@b.c>" / "a@b.c" / "a@b.c, x@y.z" 形态提取主发件邮箱。
     *
     * @return array{0:string,1:string} [email, name]
     */
    private function splitFrom(string $raw): array
    {
        $raw = trim($raw);
        $name = '';
        if (preg_match('/^"?([^"<]*)"?\s*<([^>]+)>/', $raw, $m)) {
            $name = trim($m[1]);
            $email = strtolower(trim($m[2]));
        } else {
            preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $raw, $m);
            $email = strtolower(trim((string)($m[0][0] ?? '')));
        }
        return [$email, $name];
    }

    /**
     * Stalwart 来信落 MailMessage 台账，返回自增 message_id。
     */
    private function persistInbound(int $accountId, array $payload): int
    {
        $model = clone ObjectManager::getInstance(MailMessage::class);
        $model->clearData()->reset();
        $model->setData(MailMessage::schema_fields_ACCOUNT_ID, $accountId)
            ->setData(MailMessage::schema_fields_FOLDER, MailboxFolder::INBOX)
            ->setData(MailMessage::schema_fields_FROM_EMAIL, $payload['from_email'] !== '' ? $payload['from_email'] : $payload['from_name'])
            ->setData(MailMessage::schema_fields_TO_EMAIL, $payload['to'])
            ->setData(MailMessage::schema_fields_SUBJECT, mb_substr($payload['subject'], 0, 180))
            ->setData(MailMessage::schema_fields_BODY, $payload['body'])
            ->setData(MailMessage::schema_fields_IS_READ, 1)
            ->setData(MailMessage::schema_fields_DELIVERY_STATUS, 'delivered')
            ->setData(MailMessage::schema_fields_SOURCE, self::INBOUND_SOURCE)
            ->setData(MailMessage::schema_fields_SOURCE_ID, 0)
            ->setData(MailMessage::schema_fields_CREATED_AT, date('Y-m-d H:i:s'))
            ->save();
        return (int)$model->getId();
    }

    // ---- Stalwart 去重状态文件 ----

    /**
     * @return array<string,int> remote_id => 处理时间戳
     */
    private function loadSeenSet(int $accountId): array
    {
        $all = $this->loadStateFile();
        $rows = $all[(string)$accountId] ?? [];
        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<string,int> $seen
     */
    private function saveSeenSet(int $accountId, array $seen): void
    {
        arsort($seen);
        $seen = array_slice($seen, 0, self::STATE_KEEP_PER_ACCOUNT, true);
        $all = $this->loadStateFile();
        $all[(string)$accountId] = $seen;
        $path = $this->statePath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($path, json_encode($all, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array<string,array<string,int>>
     */
    private function loadStateFile(): array
    {
        $path = $this->statePath();
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string)file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    private function statePath(): string
    {
        return rtrim((string)BP, '/\\') . DIRECTORY_SEPARATOR . self::STATE_FILE_REL;
    }
}
