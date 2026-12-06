<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Framework\Manager\ObjectManager;

/**
 * 智能体事件总线（P1 · 对标 Claude Code hooks，可观测且可干预）
 *
 * 三条扇出通道：
 *  ①进程内订阅：模块代码 on(type, callable)——before 类事件可干预（block/改写）；
 *  ②SSE 透出：挂接 turnOpts.on_event 桥（桥接器由引擎维护，见 bridge()）；
 *  ③DB 持久：经 AgentLedgerService::track 落轨迹表（跨进程可溯源，队列 worker 事件可查）。
 *
 * 事件命名（统一 `.` 分隔）：
 *  turn.start/turn.end/turn.error
 *  llm.before/llm.after/llm.retry/llm.failover
 *  tool.before/tool.after/tool.error
 *  context.compress
 *  message.persist
 *  turn.iteration
 *
 * 干预契约（before 类事件）：订阅者返回数组 ['block'=>true,'reason'=>...] 阻止执行；
 * 返回 ['payload'=>[...]] 合并改写载荷（llm.before 可改消息、tool.before 可改参数）。
 * 订阅者异常一律吞掉——事件系统永不让业务失败。
 */
class AgentEventBus
{
    /** @var array<string,list<callable>> */
    private static array $subscribers = [];

    /** 订阅（type 精确匹配或 '*' 全部）；返回退订闭包 */
    public static function on(string $type, callable $listener): \Closure
    {
        self::$subscribers[$type] ??= [];
        self::$subscribers[$type][] = $listener;
        return static function () use ($type, $listener): void {
            self::$subscribers[$type] = array_values(array_filter(
                self::$subscribers[$type] ?? [],
                static fn($l) => $l !== $listener
            ));
        };
    }

    /** 测试/隔离用：清空全部订阅 */
    public static function reset(): void
    {
        self::$subscribers = [];
    }

    /** 当前订阅数（测试断言用） */
    public static function listenerCount(string $type = '*'): int
    {
        if ($type !== '*') {
            return count(self::$subscribers[$type] ?? []);
        }
        $n = 0;
        foreach (self::$subscribers as $list) {
            $n += count($list);
        }
        return $n;
    }

    /**
     * BUG-333（2026-12-03 R209）诊断错误截断立法：头尾双保替代纯头截断。
     *
     * 病灶：纯头 mb_substr($error, 0, N) 把「Grok Build couldn't renew the sign-in
     * (grok models ran and left the same to」这类可执行根因拦腰斩断在单词中间——
     * 诊断载荷看似完整句实则残尸，挖矿时误判上游文案原貌。而错误串结构是
     * 「供应商/模型/包装头（可归因上下文）+ 根因尾（可执行情报）」两端各有价值，
     * 纯头截断在必保包装头的情况下把根因整段丢弃。
     *
     * 立法：超长时保留头部 1/3（包装/归因）+ 尾部 2/3（根因），中缝显式 …[截断 N 字]…
     * 标记——读者一眼知悉是截断件而非完整句。短于预算原样返回零开销。
     *
     * @param string $text 原始错误串
     * @param int    $budget 总字符预算（默认 400）
     */
    public static function clip(string $text, int $budget = 400): string
    {
        $len = mb_strlen($text);
        if ($len <= $budget) {
            return $text;
        }
        $head = (int)floor($budget / 3);
        $tail = $budget - $head;
        $omitted = $len - $head - $tail;
        return mb_substr($text, 0, $head)
            . ' …[截断 ' . $omitted . ' 字]… '
            . mb_substr($text, $len - $tail);
    }

    /**
     * 派发事件。
     *
     * @param string $type    事件类型
     * @param array  $payload 载荷（before 类可被订阅者改写）
     * @param array  $ctx     上下文线索（session_id/role_code/model/turn 引用等，用于持久与 SSE）
     * @return array{payload:array,blocked:bool,reason:string}
     */
    public static function dispatch(string $type, array $payload = [], array $ctx = []): array
    {
        $blocked = false;
        $reason = '';
        $listeners = array_merge(
            self::$subscribers[$type] ?? [],
            self::$subscribers['*'] ?? []
        );
        foreach ($listeners as $listener) {
            try {
                $r = $listener($type, $payload, $ctx);
                if (!is_array($r)) {
                    continue;
                }
                if (!empty($r['block'])) {
                    $blocked = true;
                    $reason = (string)($r['reason'] ?? 'blocked by listener');
                }
                if (isset($r['payload']) && is_array($r['payload'])) {
                    $payload = array_merge($payload, $r['payload']);
                }
            } catch (\Throwable) {
                // 订阅者异常吞掉
            }
        }
        // DB 持久（best-effort，不阻断）：before 干预结果不落，仅事实类事件落轨迹。
        // BUG-221（2026-12-01 R110）：ENV_TEST 门禁——PHPUnit 进程与生产同库，
        // 单测触发的引擎事件此前直落轨迹表（role-code/session 11 假数据 71 行
        // 实证：demo.skill/teleport_xyz「Skill not found」测试噪声污染 observability
        // 挖矿面，tool_error 聚类 14% 是测试自产假信号）。测试事件一律不入持久层；
        // 进程内订阅与 SSE 桥不受门禁影响（测试契约所需的 before 干预语义完整保留）。
        // BUG-240（2026-12-01 R129 立法）：内容形状闸——session_id=0 且 role_code='' 的事件
        // 在语义上不可归因（持久化后无任何维度可反查归属），实证全库 342 行此签名 100% 是
        // 测试合成载荷（event_turn_start/llm_retry/tool_after/turn_end 四类），且 12-01 17:58
        // 仍在新增——BUG-221 的 ENV_TEST 门禁依赖测试进程 bootstrap 正确（毒 bootstrap/生成器
        // 残留/异径 runner 任一失守即穿透，BUG-227 修过一轮仍有漏网路径）。形状闸不依赖
        // ENV_TEST 可靠性，是环境无关的第二层纵深；合法事件 ctx 恒携 session_id>0
        // （引擎派发点一律 (int)$session->getId()）或 role_code 非空，形状闸对其零扰动。
        $unattributable = (int)($ctx['session_id'] ?? 0) === 0 && (string)($ctx['role_code'] ?? '') === '';
        if (!str_ends_with($type, '.before') && !(defined('ENV_TEST') && ENV_TEST) && !$unattributable) {
            try {
                // 归因扩展键（node_key/node_run_id/flow_run_id 等标量）随 ctx 透进 payload——
                // FlowRunner 经 bus_ctx_extra 注入，节点级事件时间线因此可按 node_key 反查
                $ctxExtra = [];
                foreach ($ctx as $ck => $cv) {
                    if (in_array($ck, ['session_id', 'role_code', 'project_id', 'sse_bridge'], true)) {
                        continue;
                    }
                    if (is_scalar($cv)) {
                        $ctxExtra[$ck] = $cv;
                    }
                }
                ObjectManager::getInstance(AgentLedgerService::class)->track('event_' . str_replace('.', '_', $type), [
                    'project_id' => (int)($ctx['project_id'] ?? 0),
                    'ref_type' => 'session',
                    'ref_id' => (int)($ctx['session_id'] ?? 0),
                    'summary' => mb_substr((string)($ctx['role_code'] ?? '') . ' ' . (string)($payload['summary'] ?? $payload['error'] ?? $type), 0, 200),
                    'payload' => array_merge($payload, $ctxExtra, ['session_id' => (int)($ctx['session_id'] ?? 0), 'role_code' => (string)($ctx['role_code'] ?? '')]),
                ]);
            } catch (\Throwable) {
            }
        }
        // SSE 桥（best-effort）
        $bridge = $ctx['sse_bridge'] ?? null;
        if (is_callable($bridge)) {
            try {
                $bridge($type, $payload);
            } catch (\Throwable) {
            }
        }
        return ['payload' => $payload, 'blocked' => $blocked, 'reason' => $reason];
    }
}
