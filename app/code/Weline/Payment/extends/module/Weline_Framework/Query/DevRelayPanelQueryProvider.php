<?php

declare(strict_types=1);

namespace Weline\Payment\Extends\Module\Weline_Framework\Query;

use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Framework\Service\Query\AdminControllerBridge;
use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;
use Weline\Payment\Controller\Frontend\DevRelay;
use Weline\Payment\Service\DevRelayGateService;
use Weline\Payment\Service\DevRelayLocalConnectService;

/**
 * weline 面板「高级维护 → DevRelay 中继」BinQuery Provider。
 */
final class DevRelayPanelQueryProvider extends AbstractPanelQueryProvider
{
    private const LOG_FILE = 'var/log/payment-dev-relay.log';
    private const MAX_LOG_WINDOW_BYTES = 65536;
    private const MAX_INCREMENTAL_BYTES = 262144;

    public function getProviderName(): string
    {
        return 'dev_relay_panel';
    }

    protected function getProviderTitle(): string
    {
        return (string)__('weline 面板 DevRelay 中继');
    }

    protected function getProviderModule(): string
    {
        return 'Weline_Payment';
    }

    protected function panelOperations(): array
    {
        return [
            'status' => [
                'description' => (string)__('获取本机 DevRelay worker 状态与 Provider Webhook 列表'),
                'mode' => 'read',
                'params' => [],
            ],
            'probe' => [
                'description' => (string)__('保活本机 worker 并代发线上探针'),
                'mode' => 'write',
                'params' => [
                    ['name' => 'marker', 'type' => 'string', 'required' => false, 'default' => ''],
                    ['name' => 'online_base_url', 'type' => 'string', 'required' => false, 'default' => ''],
                    ['name' => 'user_token', 'type' => 'string', 'required' => false, 'default' => ''],
                ],
            ],
            'stop' => [
                'description' => (string)__('停止本机静默 worker（保留已记住凭证）'),
                'mode' => 'write',
                'params' => [],
            ],
            'logs' => [
                'description' => (string)__('按字节游标拉取 worker 日志增量与本机重放状态'),
                'mode' => 'read',
                'params' => [
                    ['name' => 'cursor', 'type' => 'string', 'required' => false, 'default' => ''],
                    ['name' => 'since', 'type' => 'string', 'required' => false, 'default' => ''],
                    ['name' => 'limit', 'type' => 'int', 'required' => false, 'default' => 80],
                ],
            ],
        ];
    }

    protected function handlePanelOperation(string $operation, array $params): mixed
    {
        return match ($operation) {
            'status' => $this->fetchStatusPayload(),
            'probe' => $this->runProbe($params),
            'stop' => $this->runStop(),
            'logs' => $this->fetchLogs($params),
            default => ['success' => false, 'message' => 'Unsupported operation'],
        };
    }

    private function gate(): DevRelayGateService
    {
        return ObjectManager::getInstance(DevRelayGateService::class);
    }

    private function localWorker(): DevRelayLocalConnectService
    {
        return ObjectManager::getInstance(DevRelayLocalConnectService::class);
    }

    /**
     * 复用原控制器 workerStatus 完整输出（含 provider_webhooks 与 examples）。
     */
    private function fetchStatusPayload(): array
    {
        $gate = $this->gate();
        $localWorker = $this->localWorker();
        if (!$gate->isLocalEnvironment()) {
            $status = $localWorker->status();
            unset($status['relay_token']);

            return [
                'success' => false,
                'message' => (string)__('仅本地可查询静默 worker 状态。'),
                'status' => $status,
            ];
        }

        try {
            $query = [];
            $secret = FpcPierceStamp::readSecret();
            if ($secret !== '') {
                $query['w_fpc_pierce'] = $secret;
            }
            $result = AdminControllerBridge::invoke(DevRelay::class, ['workerStatus'], $query, [], 'GET', '');
            if (\is_array($result) && isset($result['status'])) {
                return $result;
            }
        } catch (\Throwable) {
            // 桥接异常时回退直接读取本机 Service，保证面板可用。
        }

        $status = $localWorker->status();
        unset($status['relay_token']);
        $cfg = $gate->config();

        return [
            'success' => true,
            'status' => $status,
            'config' => [
                'enabled' => !empty($cfg['enabled']),
                'online_base_url' => (string)($cfg['online_base_url'] ?? ''),
                'outbound_mode' => (string)($cfg['outbound_mode'] ?? 'local_direct'),
            ],
        ];
    }

    private function runProbe(array $params): array
    {
        $gate = $this->gate();
        if (!$gate->isLocalEnvironment()) {
            return ['success' => false, 'message' => (string)__('仅本地面板可代发探针。')];
        }
        if (!$gate->canOpenUi()) {
            return ['success' => false, 'message' => (string)__('请先启用 DevRelay。')];
        }

        $online = rtrim(trim((string)($params['online_base_url'] ?? '')), '/');
        $token = trim((string)($params['user_token'] ?? ''));
        $marker = trim((string)($params['marker'] ?? ''));
        $localWorker = $this->localWorker();

        try {
            $beforeOk = (int)($localWorker->status()['relayed_ok'] ?? 0);
            $status = $localWorker->ensureRunning($online !== '' ? $online : null, $token !== '' ? $token : null);
            $probe = $localWorker->probeOnline($marker, $online !== '' ? $online : null, $token !== '' ? $token : null);

            // 等本机 SSE 重放结果落到 recent_events（与原 panelProbe 控制器一致）。
            $expectedCode = (string)(($probe['data']['event'] ?? [])['event_code'] ?? '');
            $deadline = time() + 10;
            $after = $localWorker->status();
            while (time() < $deadline) {
                $after = $localWorker->status();
                if ((int)($after['relayed_ok'] ?? 0) > $beforeOk
                    || ($expectedCode !== '' && (string)($after['last_event_code'] ?? '') === $expectedCode)
                ) {
                    break;
                }
                SchedulerSystem::usleep(400_000);
            }

            return [
                'success' => !empty($probe['success']),
                'message' => (string)($probe['message'] ?? ''),
                'data' => $probe['data'] ?? null,
                'http_status' => (int)($probe['http_status'] ?? 0),
                'marker' => (string)($probe['marker'] ?? $marker),
                'probe_url' => (string)($probe['probe_url'] ?? ''),
                'status_before' => $status,
                'status' => $after,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'status' => $localWorker->status(),
            ];
        }
    }

    private function runStop(): array
    {
        if (!$this->gate()->isLocalEnvironment()) {
            return ['success' => false, 'message' => (string)__('仅本地可停止静默 worker。')];
        }

        $localWorker = $this->localWorker();
        try {
            return ['success' => true, 'status' => $localWorker->stop()];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'status' => $localWorker->status(),
            ];
        }
    }

    private function fetchLogs(array $params): array
    {
        $cursor = trim((string)($params['cursor'] ?? ''));
        if ($cursor === '') {
            $cursor = trim((string)($params['since'] ?? ''));
        }
        $limit = (int)($params['limit'] ?? 80);
        $slice = $this->readLogSlice($cursor, $limit);
        $status = $this->localWorker()->status();
        unset($status['relay_token']);

        return [
            'success' => true,
            'status' => $status,
            'recent_events' => \is_array($status['recent_events'] ?? null) ? $status['recent_events'] : [],
            'lines' => $slice['lines'],
            'cursor' => $slice['cursor'],
            'reset' => $slice['reset'],
            'server_time' => date('c'),
        ];
    }

    /**
     * 读取 var/log/payment-dev-relay.log 的游标增量；游标失效/首次加载时回退尾部快照。
     *
     * @return array{lines: list<array{at:string, text:string}>, cursor:string, reset:bool}
     */
    private function readLogSlice(string $cursorRaw, int $limit): array
    {
        $limit = max(1, min(200, $limit));
        $cursor = ($cursorRaw !== '' && ctype_digit($cursorRaw)) ? (int)$cursorRaw : 0;
        $path = BP . self::LOG_FILE;
        if (!is_file($path)) {
            return ['lines' => [], 'cursor' => '0', 'reset' => $cursor !== 0];
        }

        $size = (int)@filesize($path);
        $fromOffset = $cursor;
        $reset = false;
        if ($cursor <= 0 || $cursor > $size || ($size - $cursor) > self::MAX_INCREMENTAL_BYTES) {
            $fromOffset = max(0, $size - self::MAX_LOG_WINDOW_BYTES);
            $reset = true;
        }

        $length = min(max(0, $size - $fromOffset), self::MAX_INCREMENTAL_BYTES);
        $raw = '';
        if ($length > 0) {
            $fp = @fopen($path, 'rb');
            if ($fp !== false) {
                try {
                    if (@fseek($fp, $fromOffset) === 0) {
                        $raw = (string)@stream_get_contents($fp, $length);
                    }
                } finally {
                    @fclose($fp);
                }
            }
        }

        $rawLines = explode("\n", str_replace("\r\n", "\n", $raw));
        if ($fromOffset > 0 && $reset && \count($rawLines) > 1) {
            array_shift($rawLines); // 丢弃尾部窗口切割的首行残片
        }

        $entries = [];
        foreach ($rawLines as $line) {
            $line = trim((string)$line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^\[([^\]]+)\]\s*(.*)$/s', $line, $m) === 1) {
                $entries[] = ['at' => (string)$m[1], 'text' => (string)$m[2]];
            } else {
                $entries[] = ['at' => '', 'text' => $line];
            }
        }
        if (\count($entries) > $limit) {
            $entries = \array_slice($entries, -$limit);
        }

        return [
            'lines' => array_values($entries),
            'cursor' => (string)$size,
            'reset' => $reset,
        ];
    }
}
