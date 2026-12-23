<?php

declare(strict_types=1);

namespace LearningMcp\Host;

use LearningMcp\Host\Adapters\ClaudeCodeAdapter;
use LearningMcp\Host\Adapters\CodexAdapter;
use LearningMcp\Host\Adapters\CursorAdapter;
use LearningMcp\Host\Adapters\DshAdapter;
use LearningMcp\Host\Adapters\GenericAdapter;
use LearningMcp\Host\Adapters\VscodeAdapter;

final class HostRegistry
{
    /** @var array<string, HostAdapter> */
    private array $adapters = [];

    public static function defaults(): self
    {
        $registry = new self();
        foreach ([
            new CursorAdapter(),
            new ClaudeCodeAdapter(),
            new VscodeAdapter(),
            new CodexAdapter(),
            new DshAdapter(),
            new GenericAdapter(),
        ] as $adapter) {
            $registry->add($adapter);
        }

        return $registry;
    }

    public function add(HostAdapter $adapter): void
    {
        $this->adapters[$adapter->id()] = $adapter;
    }

    /** @return array<string, HostAdapter> */
    public function all(): array
    {
        return $this->adapters;
    }

    public function get(string $id): ?HostAdapter
    {
        return $this->adapters[$id] ?? null;
    }

    /** @return list<array{host: string, confidence: int, evidence: list<string>}> */
    public function detectAll(HostContext $context): array
    {
        $detections = [];
        foreach ($this->adapters as $adapter) {
            $detection = $adapter->detect($context);
            if (is_array($detection)) {
                $detections[] = $detection;
            }
        }
        usort(
            $detections,
            static fn (array $left, array $right): int => [$right['confidence'], $left['host']] <=> [$left['confidence'], $right['host']],
        );

        return $detections;
    }

    /** @return array{host: string, confidence: int, evidence: list<string>}|null */
    public function best(HostContext $context): ?array
    {
        return $this->detectAll($context)[0] ?? null;
    }
}
