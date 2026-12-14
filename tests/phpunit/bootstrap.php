<?php

declare(strict_types=1);

/**
 * PHPUnit 专用引导：先走应用原生 bootstrap，再注册测试替身。
 *
 * 生产写入型服务必须隔离——单测（尤其 AgentEngineTest 的负路径 mock 场景）
 * 曾把「QueryProviderInterface mismatch」假错误写进生产 w_weline_agent_usage_record
 * 61 行（BUG-115），监控页失败率/烧费画像被测试噪音污染。
 * 原则：默认静默化一切 DB 写入型服务；需要真实记账的测试自行替换。
 */

require __DIR__ . '/../../app/bootstrap.php';

// AgentUsageService 静音替身：record/估算照常（估算无 DB 副作用），
// record() 不落库——生产用量账本从此免疫测试污染。
if (class_exists(\Weline\Agent\Service\AgentUsageService::class)
    && class_exists(\Weline\Framework\Manager\ObjectManager::class)) {
    try {
        $silentUsage = new class extends \Weline\Agent\Service\AgentUsageService {
            public function record(array $data): void
            {
                // 测试环境静默：不写生产账本
            }
        };
        \Weline\Framework\Manager\ObjectManager::setInstance(
            \Weline\Agent\Service\AgentUsageService::class,
            $silentUsage
        );
    } catch (\Throwable) {
        // 注册失败不阻断测试——引擎层记账本身 best-effort
    }
}

// BUG-118（2026-11-30 R51）：AgentEventBus 事件持久通道同族泄漏——
// AgentLedgerService::track 落 w_weline_agent_trajectory，单测的 turn/llm/tool
// 事件经 bus 真实落库（1300/14012 行测试假事件，含 turn_start/llm_retry/failover
// 全谱系），轨迹账本与监控事件画像同样被污染。同口径静音：
// ledger 写入是纯粹的可观测副作用，单测断言从不读轨迹表（0 处断言依赖）。
if (class_exists(\Weline\Agent\Service\AgentLedgerService::class)
    && class_exists(\Weline\Framework\Manager\ObjectManager::class)) {
    try {
        $silentLedger = new class extends \Weline\Agent\Service\AgentLedgerService {
            public function track(string $kind, array $opts = []): void
            {
                // 测试环境静默：不写生产轨迹账本
            }
        };
        \Weline\Framework\Manager\ObjectManager::setInstance(
            \Weline\Agent\Service\AgentLedgerService::class,
            $silentLedger
        );
    } catch (\Throwable) {
    }
}
