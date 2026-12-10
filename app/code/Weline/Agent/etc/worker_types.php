<?php
declare(strict_types=1);

/**
 * Agent 模块的 worker 类型声明（由 Framework\Service\Query\WorkerTypeRegistry 发现）
 *
 * weline-worker 基座不变；这里是 Agent 自己的「脱壳 worker」类型：
 * 短期 TTL + 模型租约 + 工具 RPC + 检查点能力。
 * 前端默认 worker 不受影响（默认类型 ttl=0 沿用既有行为）。
 */
return [
    'agent.detached' => [
        'area' => 'frontend',
        'ttl' => 300,
        'capabilities' => ['model_lease', 'tool_rpc', 'checkpoint'],
        'tool_scopes' => ['org.route', 'skill:*'],
        'lease' => ['model_ttl' => 120, 'tool_ttl' => 120],
    ],
];
