<?php

declare(strict_types=1);

namespace LearningMcp\Host;

/**
 * Everything a host adapter needs to plan or apply an installation.
 */
final class HostContext
{
    /**
     * @param list<string> $args
     * @param array<string, string> $env
     */
    public function __construct(
        public readonly string $home,
        public readonly string $repository,
        public readonly string $mcpRoot,
        public readonly string $serverName = 'weline-project-intelligence',
        public readonly string $command = 'php',
        public readonly array $args = [],
        public readonly array $env = [],
        public readonly bool $userScope = true,
    ) {
    }

    /** @return array<string, mixed> */
    public function serverEntry(bool $includeEnv = true): array
    {
        $entry = [
            'type' => 'stdio',
            'command' => $this->command,
            'args' => array_values($this->args),
        ];
        if ($includeEnv && $this->env !== []) {
            $entry['env'] = $this->env;
        }

        return $entry;
    }
}
