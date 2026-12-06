<?php

declare(strict_types=1);

namespace Weline\Agent\Exception;

/**
 * 假完成型空响应分类异常（BUG-254，2026-12-01 R147）：
 * 上游 200 但 content 空且零 tool_calls。code=2003 供 catch 方不经消息串
 * 即可判定类别；不可同参重试，出路在 failover 级联换模型。
 */
class EmptySuccessRuntimeException extends \RuntimeException
{
    /** @var array<string, int>|null BUG-145：200 响应真实 usage 随异常携带（prompt 已烧） */
    public ?array $realUsage = null;
}
