<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentFlow;
use Weline\Framework\Manager\ObjectManager;

/**
 * 2.17.0 流程韧性数据迁移（2026-12-05）：
 * graph_json 节点 inspect_interval 语义从「缺省/0=不巡检」迁移为三态
 * 「键缺失=自动巡检节奏、显式 0=不巡检、>0=自定义」。
 *
 * 存量节点全是历史默认 0（无任何代码路径写过非 0 缺省）——无法区分
 * 「历史默认 0」与「用户意志 0」，立法裁决：全部按从未配置处理（删键转自动），
 * 用户事后显式设 0 仍可关闭。幂等：已删键的节点重跑无操作。
 */
class FlowResilienceMigrator
{
    public function migrate(): void
    {
        try {
            $proto = ObjectManager::getInstance(AgentFlow::class);
            $rows = (clone $proto)->reset()->clearQuery()
                ->limit(500)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $flowId = (int)($row[AgentFlow::schema_fields_FLOW_ID] ?? 0);
                $raw = (string)($row[AgentFlow::schema_fields_GRAPH_JSON] ?? '');
                if ($flowId <= 0 || $raw === '') {
                    continue;
                }
                $graph = json_decode($raw, true);
                if (!is_array($graph) || !is_array($graph['nodes'] ?? null)) {
                    continue;
                }
                $changed = false;
                foreach ($graph['nodes'] as $i => $node) {
                    if (!is_array($node)) {
                        continue;
                    }
                    // 显式 0（历史默认形态）→ 删键转自动；正数/已缺省不动
                    if (array_key_exists('inspect_interval', $node) && (int)$node['inspect_interval'] === 0) {
                        unset($graph['nodes'][$i]['inspect_interval']);
                        $changed = true;
                    }
                }
                if (!$changed) {
                    continue;
                }
                try {
                    $flow = clone $proto;
                    $flow->clearData()->load($flowId);
                    if (!$flow->getId()) {
                        continue;
                    }
                    $flow->setData(AgentFlow::schema_fields_GRAPH_JSON, json_encode($graph, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    $flow->save();
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable $e) {
            error_log('[weline-agent] FlowResilienceMigrator failed: ' . mb_substr($e->getMessage(), 0, 200));
        }
    }
}
