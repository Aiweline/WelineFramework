<?php
declare(strict_types=1);

namespace Weline\Ai\Cron;

use Weline\Ai\Service\Provider\LocalProviderDiscoveryService;
use Weline\Cron\CronTaskInterface;
use Weline\Framework\Manager\ObjectManager;

/**
 * 本地/内网 AI 供应商自动发现（每日）
 *
 * 探测 presets + OPS conf.yaml providers，存活端点自动登记供应商/账户/模型，
 * 让本机 magpie/ollama/workbuddy 等模型持续出现在 AI 模块可选列表。
 */
class LocalProviderScan implements CronTaskInterface
{
    public function name(): string
    {
        return '本地AI供应商自动发现';
    }

    public function execute_name(): string
    {
        return 'ai_local_provider_scan';
    }

    public function tip(): string
    {
        return '扫描本地/内网 AI 端点（magpie/ollama/lmstudio 等）并自动注入可选模型';
    }

    public function cron_time(): string
    {
        // 每天 04:20 执行（错开 ai_model_sync 03:30）
        return '20 4 * * *';
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return $minute;
    }

    public function execute(): string
    {
        try {
            $service = ObjectManager::getInstance(LocalProviderDiscoveryService::class);
            $results = $service->scan(['timeout' => 5]);

            $registered = 0;
            $models = 0;
            $needsKey = [];
            foreach ($results as $r) {
                if (($r['status'] ?? '') === 'registered') {
                    $registered++;
                    $models += (int)($r['models'] ?? 0);
                } elseif (($r['status'] ?? '') === 'needs_key') {
                    $needsKey[] = (string)($r['code'] ?? '?');
                }
            }
            $msg = sprintf('本地供应商扫描：注册 %d 个，共 %d 个模型', $registered, $models);
            if ($needsKey !== []) {
                $msg .= '；待配Key: ' . implode(',', $needsKey);
            }
            return $msg;
        } catch (\Throwable $e) {
            return '本地供应商扫描失败: ' . $e->getMessage();
        }
    }
}
