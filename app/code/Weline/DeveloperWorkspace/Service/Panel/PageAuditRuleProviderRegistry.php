<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Service\Panel;

use Weline\DeveloperWorkspace\Interface\PageAuditRuleProviderInterface;
use Weline\Framework\Extends\ExtendsData;
use Weline\Framework\Manager\ObjectManager;

class PageAuditRuleProviderRegistry
{
    /** @var list<PageAuditRuleProviderInterface>|null */
    private ?array $instances = null;

    public function listRules(array $context): array
    {
        $rules = [];
        $seen = [];
        foreach ($this->providers() as $provider) {
            try {
                if (!$provider->isAvailable($context)) {
                    continue;
                }
                $items = $provider->getRuleManifests();
            } catch (\Throwable $e) {
                \w_log_error('PageAuditRuleProvider failed: ' . $e->getMessage(), ['class' => $provider::class], 'developer_workspace');
                continue;
            }
            foreach ($items as $item) {
                if (!\is_array($item)) {
                    continue;
                }
                $id = trim((string)($item['id'] ?? ''));
                $js = (string)($item['entry']['js'] ?? '');
                if ($id === '' || $js === '' || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $rules[] = [
                    'id' => $id,
                    'group' => (string)($item['group'] ?? 'general'),
                    'title' => (string)($item['title'] ?? $id),
                    'description' => (string)($item['description'] ?? ''),
                    'level_when_hit' => (string)($item['level_when_hit'] ?? 'warning'),
                    'modes' => array_values(array_map('strval', (array)($item['modes'] ?? ['instant', 'cold']))),
                    'entry' => ['js' => $js],
                    'labels' => \is_array($item['labels'] ?? null) ? $item['labels'] : new \stdClass(),
                ];
            }
        }
        usort($rules, static fn(array $a, array $b): int => strcmp((string)$a['group'] . '.' . $a['id'], (string)$b['group'] . '.' . $b['id']));

        return $rules;
    }

    /**
     * @return list<PageAuditRuleProviderInterface>
     */
    public function providers(): array
    {
        if ($this->instances !== null) {
            return $this->instances;
        }
        $instances = [];
        try {
            $rows = ExtendsData::getExtendedBy('Weline_DeveloperWorkspace');
        } catch (\Throwable) {
            $rows = [];
        }
        foreach ($rows as $extensions) {
            if (!\is_array($extensions)) {
                continue;
            }
            foreach ($extensions as $extension) {
                if (!\is_array($extension)) {
                    continue;
                }
                if (($extension['source_module_status'] ?? true) !== true) {
                    continue;
                }
                $rel = str_replace('\\', '/', (string)($extension['file_path'] ?? ''));
                if ($rel === '' || !str_starts_with($rel, 'PageAuditRuleProvider/')) {
                    continue;
                }
                $class = trim((string)($extension['class_name'] ?? ''));
                $sourceFile = (string)($extension['source_file'] ?? '');
                if ($class === '' && $sourceFile !== '') {
                    $class = self::classFromFile($sourceFile) ?? '';
                }
                if ($class === '') {
                    continue;
                }
                if (!\class_exists($class) && $sourceFile !== '' && \is_file($sourceFile)) {
                    require_once $sourceFile;
                }
                if (!\class_exists($class)) {
                    continue;
                }
                try {
                    $instance = ObjectManager::getInstance($class);
                } catch (\Throwable) {
                    continue;
                }
                if ($instance instanceof PageAuditRuleProviderInterface) {
                    $instances[] = $instance;
                }
            }
        }

        $this->instances = $instances;
        return $instances;
    }

    private static function classFromFile(string $sourceFile): ?string
    {
        if (!\is_file($sourceFile)) {
            return null;
        }
        $content = (string)\file_get_contents($sourceFile);
        if (\preg_match('/^\s*namespace\s+([^;]+);/m', $content, $ns) !== 1) {
            return null;
        }
        if (\preg_match('/^\s*(?:final\s+)?class\s+(\w+)/m', $content, $cls) !== 1) {
            return null;
        }

        return \trim($ns[1]) . '\\' . \trim($cls[1]);
    }
}
