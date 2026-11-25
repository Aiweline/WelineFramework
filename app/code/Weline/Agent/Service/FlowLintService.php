<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

class FlowLintService
{
    /** 节点默认输出契约：作为下游节点输入上下文的规定输出格式（含交接背景块） */
    public const DEFAULT_OUTPUT_CONTRACT = "输出契约（默认）：①交付物名称；②一句话摘要；③关键数据/链接/文件路径；④完成状态与遗留事项；⑤回复末尾输出【交接背景】块（需求理解/已完成工作与产出物清单/关键结论与数据/遗留事项与风险）。请严格按此结构输出，供下游节点直接消费。";

    /**
     * 结构规则：缺角色/子流程、悬空边、回边（后节点连前节点，上游无输出可消费）、孤立节点
     * @param array{nodes?:array,edges?:array} $graph
     * @return list<array{level:string,node_key:string,edge?:string,message:string}>
     */
    public function structuralLint(array $graph): array
    {
        $issues = [];
        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        $edges = is_array($graph['edges'] ?? null) ? $graph['edges'] : [];
        $byKey = [];
        $order = [];
        foreach ($nodes as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            $key = (string)($node['node_key'] ?? ('node_' . ($i + 1)));
            $byKey[$key] = $node;
            $order[$key] = $i;
            $type = (string)($node['node_type'] ?? 'role');
            if ($type === 'role' && (int)($node['role_id'] ?? 0) <= 0) {
                $issues[] = ['level' => 'error', 'node_key' => $key, 'message' => '角色节点未选择角色'];
            }
            if ($type === 'flow' && (int)($node['flow_id'] ?? 0) <= 0) {
                $issues[] = ['level' => 'error', 'node_key' => $key, 'message' => '子流程节点未选择流程'];
            }
        }

        $hasIncoming = [];
        $hasOutgoing = [];
        foreach ($edges as $edge) {
            if (!is_array($edge)) {
                continue;
            }
            $from = (string)($edge['from_node_key'] ?? '');
            $to = (string)($edge['to_node_key'] ?? '');
            if (!isset($byKey[$from]) || !isset($byKey[$to])) {
                $issues[] = ['level' => 'error', 'edge' => "{$from}→{$to}", 'message' => '连线指向不存在的节点'];
                continue;
            }
            $hasIncoming[$to] = true;
            $hasOutgoing[$from] = true;
            // 回边：目标节点排在源节点之前 → 执行时源节点尚无输出，下游拿不到数据
            if (($order[$to] ?? 0) < ($order[$from] ?? 0)) {
                $issues[] = [
                    'level' => 'warning',
                    'node_key' => $to,
                    'edge' => "{$from}→{$to}",
                    'message' => '回边：' . $from . ' 排在 ' . $to . ' 之后执行，上游输出不可用；如需汇报回环请确认语义',
                ];
            }
        }
        foreach ($byKey as $key => $_) {
            if (!isset($hasIncoming[$key]) && !isset($hasOutgoing[$key]) && count($byKey) > 1) {
                $issues[] = ['level' => 'warning', 'node_key' => $key, 'message' => '孤立节点：未连接任何连线'];
            }
        }
        return $issues;
    }

    /**
     * AI 语义校验：判断每条边「上游输出契约 → 下游节点需求」是否匹配。
     * 模型不可用时返回 []（不阻断，仅结构校验生效）。
     * @return list<array{level:string,edge:string,message:string}>
     */
    public function aiLint(array $graph, string $modelCode = ''): array
    {
        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        $edges = is_array($graph['edges'] ?? null) ? $graph['edges'] : [];
        if ($nodes === [] || $edges === []) {
            return [];
        }
        $byKey = [];
        foreach ($nodes as $node) {
            if (is_array($node)) {
                $byKey[(string)($node['node_key'] ?? '')] = $node;
            }
        }

        $lines = [];
        foreach ($nodes as $node) {
            $key = (string)($node['node_key'] ?? '');
            $label = (string)($node['label'] ?? '') ?: $key;
            $contract = trim((string)($node['output_contract'] ?? ''));
            if ($contract === '') {
                $contract = self::DEFAULT_OUTPUT_CONTRACT;
            }
            $lines[] = "节点[{$key}] {$label}（" . (($node['node_type'] ?? 'role') === 'flow' ? '子流程' : '角色') . "）：输出契约={$contract}";
        }
        foreach ($edges as $edge) {
            if (!is_array($edge)) {
                continue;
            }
            $from = (string)($edge['from_node_key'] ?? '');
            $to = (string)($edge['to_node_key'] ?? '');
            if (isset($byKey[$from], $byKey[$to])) {
                $lines[] = "连线：{$from} → {$to}（数据类型=" . (string)($edge['data_type'] ?? 'text') . '）';
            }
        }

        $prompt = "你是流程编排校验员。下面是一个多智能体流程的节点输出契约与连线。请判断每条连线是否存在「上游产出与下游需求扭头不对马嘴」的问题（例如上游输出是 SEO 诊断报告，下游节点却是数据库迁移脚本）。\n\n"
            . implode("\n", $lines)
            . "\n\n只输出 JSON 数组，不要其他文字。每项格式：{\"edge\":\"from→to\",\"level\":\"warning|error\",\"message\":\"问题说明\"}。没有问题输出 []。";

        try {
            $params = ['prompt' => $prompt];
            if ($modelCode !== '') {
                $params['model_code'] = $modelCode;
            }
            $raw = w_query('ai', 'generateText', $params);
        } catch (\Throwable) {
            return [];
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        // 提取 JSON 数组（容忍 ```json 包裹与前后说明文字）
        if (preg_match('/\[[\s\S]*\]/', $raw, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                $out = [];
                foreach ($decoded as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $out[] = [
                        'level' => in_array(($item['level'] ?? ''), ['warning', 'error'], true) ? (string)$item['level'] : 'warning',
                        'edge' => (string)($item['edge'] ?? ''),
                        'message' => mb_substr((string)($item['message'] ?? ''), 0, 300),
                    ];
                }
                return $out;
            }
        }
        return [];
    }
}
