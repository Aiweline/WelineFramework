<?php

declare(strict_types=1);

namespace Weline\Agent\Exception;

/**
 * 推理预算烧干型空响应分类异常（BUG-234，2026-12-01 R124）：
 * 推理模型 CoT 烧干 max_tokens 后零正文。code=2001 供 catch 方不经消息串
 * 即可判定类别；不可同参重试，出路在 failover 级联换模型。
 */
class EmptyBudgetRuntimeException extends \RuntimeException
{
    /** @var array<string, int>|null BUG-145：200 响应真实 usage 随异常携带（prompt 已烧） */
    public ?array $realUsage = null;
}
