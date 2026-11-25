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
        // DB 持久（best-effort，不阻断）：before 干预结果不落，仅事实类事件落轨迹
        if (!str_ends_with($type, '.before')) {
            try {
                ObjectManager::getInstance(AgentLedgerService::class)->track('event_' . str_replace('.', '_', $type), [
                    'project_id' => (int)($ctx['project_id'] ?? 0),
                    'ref_type' => 'session',
                    'ref_id' => (int)($ctx['session_id'] ?? 0),
                    'summary' => mb_substr((string)($ctx['role_code'] ?? '') . ' ' . (string)($payload['summary'] ?? $payload['error'] ?? $type), 0, 200),
                    'payload' => array_merge($payload, ['session_id' => (int)($ctx['session_id'] ?? 0), 'role_code' => (string)($ctx['role_code'] ?? '')]),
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
