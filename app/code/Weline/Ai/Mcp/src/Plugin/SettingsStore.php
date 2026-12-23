<?php

declare(strict_types=1);

namespace LearningMcp\Plugin;

use LearningMcp\SimpleYaml;

/**
 * Shared settings for weline-plugin host adapters, managed from the Weline
 * backend. The DSH panel and the web admin read the same JSON document.
 */
final class SettingsStore
{
    public const SCHEMA = 'weline-plugin-settings.v1';

    /**
     * @var array<string, array{type: string, default: mixed, group: string, label: string, description: string, min?: int|float, max?: int|float}>
     */
    private const DEFINITIONS = [
        'debugFirst' => [
            'type' => 'bool',
            'default' => true,
            'group' => 'dsh',
            'label' => 'Debug 先定位根因',
            'description' => 'bug 报告必须先诊断到根因再改代码。',
        ],
        'crossSession' => [
            'type' => 'bool',
            'default' => true,
            'group' => 'dsh',
            'label' => '跨会话感知',
            'description' => '启用同项目会话的在场感知、架构通知与邮箱。',
        ],
        'presenceInject' => [
            'type' => 'bool',
            'default' => true,
            'group' => 'dsh',
            'label' => '注入在场信息',
            'description' => '把同项目会话的紧凑在场信息注入提示词。',
        ],
        'planCarry' => [
            'type' => 'bool',
            'default' => true,
            'group' => 'dsh',
            'label' => '携带目标与计划',
            'description' => '把当前目标与计划进度作为尾部注入。',
        ],
        'planCarrySteps' => [
            'type' => 'int',
            'default' => 4,
            'group' => 'dsh',
            'label' => '计划重注周期',
            'description' => '每 N 步重注目标；0 表示只在内容变化时注入。',
            'min' => 0,
            'max' => 20,
        ],
        'truthAudit' => [
            'type' => 'bool',
            'default' => true,
            'group' => 'dsh',
            'label' => 'DONE 真实性审计',
            'description' => '交叉比对完成声明与本轮真实执行证据。',
        ],
        'driftMinCoverage' => [
            'type' => 'ratio',
            'default' => 0.1,
            'group' => 'dsh',
            'label' => '目标覆盖率阈值',
            'description' => '报告对原目标覆盖率低于阈值时判为漂移。',
            'min' => 0.0,
            'max' => 1.0,
        ],
        'updateScan' => [
            'type' => 'bool',
            'default' => true,
            'group' => 'dsh',
            'label' => '后台更新扫描',
            'description' => '后台节流检查插件更新并在落后时提示。',
        ],
        'updateScanHours' => [
            'type' => 'int',
            'default' => 6,
            'group' => 'dsh',
            'label' => '更新扫描间隔（小时）',
            'description' => '两次后台更新检查之间的最小间隔。',
            'min' => 1,
            'max' => 168,
        ],
        'adminUrl' => [
            'type' => 'string',
            'default' => '',
            'group' => 'plugin',
            'label' => 'Web 管理台地址',
            'description' => '各编辑器插件面板统一链接到的 Weline 管理台地址；留空则不显示入口。',
        ],
    ];

    public function __construct(
        private readonly string $path,
        private readonly ?AuditLog $audit = null,
    ) {
    }

    public static function defaultPath(): string
    {
        $configured = getenv('WELINE_PLUGIN_SETTINGS');
        if (is_string($configured) && trim($configured) !== '') {
            return $configured;
        }
        $home = getenv('HOME');

        return rtrim(is_string($home) ? $home : '', '/\\') . '/.weline-plugin/settings.json';
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @return array<string, array<string, mixed>> */
    public static function definitions(): array
    {
        return self::DEFINITIONS;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        $values = [];
        foreach (self::DEFINITIONS as $key => $definition) {
            $values[$key] = $definition['default'];
        }
        foreach ($this->stored() as $key => $value) {
            if (array_key_exists($key, self::DEFINITIONS)) {
                $values[$key] = $this->coerce($key, $value);
            }
        }

        return $values;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function setMany(array $values, string $actor = 'system'): array
    {
        $before = $this->all();
        $next = $before;
        foreach ($values as $key => $value) {
            if (array_key_exists($key, self::DEFINITIONS)) {
                $next[$key] = $this->coerce($key, $value);
            }
        }
        $this->persist($next);
        $this->audit?->append([
            'actor' => $actor,
            'action' => 'settings.save',
            'before' => $before,
            'after' => $next,
        ]);

        return $next;
    }

    /** @return array<string, mixed> */
    public function importFile(string $source, string $actor = 'system'): array
    {
        $body = (string) file_get_contents($source);
        $decoded = json_decode($body, true);
        $document = is_array($decoded) ? $decoded : SimpleYaml::parse($body);
        if (!is_array($document)) {
            throw new \RuntimeException('Unsupported settings document: ' . $source);
        }
        $values = is_array($document['values'] ?? null) ? $document['values'] : $document;
        $before = $this->all();
        $next = $before;
        foreach ($values as $key => $value) {
            if (array_key_exists($key, self::DEFINITIONS)) {
                $next[$key] = $this->coerce($key, $value);
            }
        }
        $this->persist($next);
        $this->audit?->append([
            'actor' => $actor,
            'action' => 'settings.import',
            'source' => $source,
            'before' => $before,
            'after' => $next,
        ]);

        return $next;
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($this->path), true);

        return is_array($decoded) && is_array($decoded['values'] ?? null) ? $decoded['values'] : [];
    }

    /** @param array<string, mixed> $values */
    private function persist(array $values): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create settings directory: ' . $directory);
        }
        $document = [
            'schema' => self::SCHEMA,
            'values' => $values,
            'updated_at' => gmdate('c'),
        ];
        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('Unable to encode settings document.');
        }
        $temporary = $this->path . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($temporary, $json . "\n", LOCK_EX) === false || !rename($temporary, $this->path)) {
            @unlink($temporary);
            throw new \RuntimeException('Unable to persist settings: ' . $this->path);
        }
        @chmod($this->path, 0600);
    }

    private function coerce(string $key, mixed $value): mixed
    {
        $definition = self::DEFINITIONS[$key];

        return match ($definition['type']) {
            'bool' => self::toBool($value, (bool) $definition['default']),
            'int' => max((int) ($definition['min'] ?? PHP_INT_MIN), min((int) ($definition['max'] ?? PHP_INT_MAX), (int) $value)),
            'ratio' => max((float) ($definition['min'] ?? 0.0), min((float) ($definition['max'] ?? 1.0), (float) $value)),
            'string' => is_string($value) ? trim($value) : (string) $definition['default'],
            default => $value,
        };
    }

    private static function toBool(mixed $value, bool $fallback): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'on', 'yes'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'off', 'no', ''], true)) {
                return false;
            }
        }

        return $fallback;
    }
}
