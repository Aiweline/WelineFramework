<?php

declare(strict_types=1);

namespace Weline\Framework\App\Env;

use Weline\Framework\Compilation\CompiledPhpRegistry;

/**
 * 已编译命令表读取（无状态）。
 *
 * 单一职责：给定命令表文件，回答命令列表；不持有 Env 状态。
 */
final class Commands
{
    public function __construct(private readonly string $commandsFile)
    {
    }

    /** @return array<int|string, mixed> */
    public function all(): array
    {
        $commands = [];
        if (\file_exists($this->commandsFile)) {
            // Process-once via CompiledPhpRegistry — CLI may call this many times.
            $loaded = CompiledPhpRegistry::load($this->commandsFile);
            $commands = \is_array($loaded) ? $loaded : [];
        }
        if (isset($commands[0]) && $commands[0] === 1) {
            return [];
        }

        return $commands;
    }
}
