<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Service\Panel;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\Extends\ExtendsData;
use Weline\Framework\Manager\ObjectManager;

class PanelTabProviderRegistry
{
    /** @var list<PanelTabProviderInterface>|null 请求内 memoize */
    private ?array $instances = null;

    /**
     * @return list<array<string, mixed>> 按 order 排序的一级与二级 manifest 扁平列表
     */
    public function listManifests(array $context): array
    {
        $manifests = [];
        $seen = [];
        foreach ($this->providers() as $provider) {
            try {
                if (!$provider->isAvailable($context)) {
                    continue;
                }
                $manifest = $provider->getManifest();
            } catch (\Throwable $e) {
                \w_log_error('PanelTabProvider failed: ' . $e->getMessage(), ['class' => $provider::class], 'developer_workspace');
                continue;
            }
            $id = trim((string)($manifest['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            if (isset($seen[$id])) {
                throw new \RuntimeException('Duplicate weline panel tab id: ' . $id);
            }
            $seen[$id] = true;

            $areas = $manifest['areas'] ?? ['frontend', 'backend'];
            if (!\is_array($areas)) {
                $areas = ['frontend', 'backend'];
            }
            $area = (string)($context['area'] ?? 'frontend');
            if (!\in_array($area, $areas, true)) {
                continue;
            }

            $entry = \is_array($manifest['entry'] ?? null) ? $manifest['entry'] : [];
            if (empty($entry['js'])) {
                throw new \RuntimeException('PanelTabProvider missing entry.js for tab: ' . $id);
            }

            $parent = $manifest['parent'] ?? null;
            $manifests[] = [
                'id' => $id,
                'parent' => $parent !== null && $parent !== '' ? (string)$parent : null,
                'module' => (string)($manifest['module'] ?? ''),
                'title' => (string)($manifest['title'] ?? $id),
                'icon' => (string)($manifest['icon'] ?? ''),
                'order' => (int)($manifest['order'] ?? 1000),
                'entry' => [
                    'js' => (string)$entry['js'],
                    'css' => isset($entry['css']) ? (string)$entry['css'] : '',
                ],
                'query_provider' => (string)($manifest['query_provider'] ?? ''),
                'allowed_operations' => array_values(array_map('strval', (array)($manifest['allowed_operations'] ?? []))),
                'contract_version' => (string)($manifest['contract_version'] ?? ('weline-panel-' . $id . '/v1')),
                'command' => (string)($manifest['command'] ?? ('weline-panel:' . $id)),
                'builtin_pane' => isset($manifest['builtin_pane']) ? (string)$manifest['builtin_pane'] : null,
                'labels' => \is_array($manifest['labels'] ?? null) ? $manifest['labels'] : new \stdClass(),
            ];
        }

        // 清理孤儿 parent 与循环引用（降级为一级并记日志）
        $knownIds = array_column($manifests, 'id');
        foreach ($manifests as &$m) {
            if ($m['parent'] !== null && ($m['parent'] === $m['id'] || !\in_array($m['parent'], $knownIds, true))) {
                \w_log_warning('Orphan panel sub-tab promoted to root: ' . $m['id'], [], 'developer_workspace');
                $m['parent'] = null;
            }
        }
        unset($m);

        usort($manifests, static function (array $a, array $b): int {
            return ($a['order'] <=> $b['order']) ?: strcmp((string)$a['id'], (string)$b['id']);
        });

        return $manifests;
    }

    /**
     * @return list<PanelTabProviderInterface>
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
                if ($rel === '' || !str_starts_with($rel, 'PanelTabProvider/')) {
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
                if ($instance instanceof PanelTabProviderInterface) {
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
