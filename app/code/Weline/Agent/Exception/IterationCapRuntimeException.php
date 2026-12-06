<?php

declare(strict_types=1);

namespace Weline\Agent\Exception;

/**
 * 迭代上限耗尽分类异常（BUG-216）：确定性配置缺陷——同参重试结果不变。
 * code=2002 供 catch 方不经消息串即可判定类别；不可重试。
 */
class IterationCapRuntimeException extends \RuntimeException
{
    /** @var array<string, int>|null BUG-145：真实 usage 随异常携带（防御性，迭代帽通常无此载荷） */
    public ?array $realUsage = null;
}
