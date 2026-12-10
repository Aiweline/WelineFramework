<?php
declare(strict_types=1);

namespace Weline\Framework\Service\Query;

use Weline\Framework\App\Env;

/**
 * Worker 类型注册表（2026-12-10 用户指定）
 *
 * weline-worker 的会话/签名/防重放基座不变；各模块通过 `etc/worker_types.php`
 * 注册"自己的 worker"类型，声明 TTL 与能力。前端默认类型 `default` 不改变任何
 * 历史行为（ttl=0 = 沿用既有会话 TTL）。客户端不能自选类型：类型由服务端按
 * 会话创建方决定，未知类型一律拒绝。
 *
 * 声明文件返回 array<string, array>：
 *   'agent.detached' => [
 *       'area' => 'frontend',            // frontend|backend，默认 frontend
 *       'ttl' => 300,                   // 秒；0/缺省=沿用既有 TTL；上限 7200
 *       'capabilities' => ['model_lease','tool_rpc','checkpoint'],
 *       'tool_scopes' => ['org.route'],
 *       'lease' => ['model_ttl' => 120, 'tool_ttl' => 120],
 *   ]
 */
final class WorkerTypeRegistry
{
    public const DEFAULT_TYPE = 'default';
    public const MAX_TTL = 7200;
    private const FILE_NAME = 'worker_types.php';

    /** @var array<string,array{code:string,module:string,area:string,ttl:int,capabilities:list<string>,tool_scopes:list<string>,lease:array{model_ttl:int,tool_ttl:int}}>|null */
    private ?array $types = null;

    /** @param list<string>|null $configurationFiles Test-only explicit config paths. */
    public function __construct(
        private readonly ?array $configurationFiles = null,
    ) {
    }

    /** @return array<string,array> 全部已注册类型（含 default） */
    public function all(): array
    {
        if ($this->types !== null) {
            return $this->types;
        }
        $types = [
            self::DEFAULT_TYPE => $this->normalize([], self::DEFAULT_TYPE, 'framework'),
        ];
        foreach ($this->discoverConfigurationFiles() as $file) {
            $declared = include $file;
            if (!is_array($declared)) {
                continue;
            }
            foreach ($declared as $code => $definition) {
                if (!is_string($code) || !is_array($definition)) {
                    continue;
                }
                $code = self::normalizeCode($code);
                if ($code === '') {
                    continue;
                }
                // 先到先得：模块不得覆盖别模块已声明的类型（防静默夺权）
                if (isset($types[$code])) {
                    continue;
                }
                $types[$code] = $this->normalize($definition, $code, $this->moduleForConfigurationFile($file));
            }
        }
        $this->types = $types;
        return $this->types;
    }

    /** 查一个类型；未知返回 null（调用方须拒绝未知类型）。 */
    public function get(string $code): ?array
    {
        $code = self::normalizeCode($code);
        if ($code === '') {
            return null;
        }
        return $this->all()[$code] ?? null;
    }

    /**
     * 取类型策略；未知类型抛异常（服务端拒绝，客户端不能自选）。
     *
     * @return array{code:string,module:string,area:string,ttl:int,capabilities:list<string>,tool_scopes:list<string>,lease:array{model_ttl:int,tool_ttl:int}}
     */
    public function assertKnown(string $code): array
    {
        $type = $this->get($code);
        if ($type === null) {
            throw new \InvalidArgumentException(__('未知的 worker 类型：%{1}', [$code]));
        }
        return $type;
    }

    public static function normalizeCode(string $code): string
    {
        $code = strtolower(trim($code));
        $code = preg_replace('/[^a-z0-9._-]+/', '-', $code) ?? '';
        return mb_substr(trim($code, '.-'), 0, 64);
    }

    /** @return list<string> */
    private function discoverConfigurationFiles(): array
    {
        // ObjectManager 会把可选数组参数注成 []：空数组与 null 同义（都走模块发现），
        // 只有显式非空路径列表才覆盖发现（单测注入用）。
        $explicit = $this->configurationFiles ?? [];
        if ($explicit !== []) {
            return array_values(array_filter($explicit, 'is_file'));
        }
        $files = [];
        try {
            foreach (Env::getInstance()->getActiveModules() as $module) {
                $modulePath = is_array($module) ? trim((string)($module['base_path'] ?? '')) : '';
                if ($modulePath === '') {
                    continue;
                }
                $file = rtrim($modulePath, '/\\') . '/etc/' . self::FILE_NAME;
                if (is_file($file)) {
                    $files[] = $file;
                }
            }
        } catch (\Throwable) {
        }
        sort($files, SORT_STRING);
        return $files;
    }

    private function moduleForConfigurationFile(string $file): string
    {
        $normalized = str_replace('\\', '/', $file);
        if (preg_match('#/app/code/([^/]+)/([^/]+)/etc/' . preg_quote(self::FILE_NAME, '#') . '$#', $normalized, $m) === 1) {
            return $m[1] . '_' . $m[2];
        }
        return 'external';
    }

    /** @return array{code:string,module:string,area:string,ttl:int,capabilities:list<string>,tool_scopes:list<string>,lease:array{model_ttl:int,tool_ttl:int}} */
    private function normalize(array $definition, string $code, string $module): array
    {
        $area = strtolower(trim((string)($definition['area'] ?? 'frontend')));
        if (!in_array($area, ['frontend', 'backend'], true)) {
            $area = 'frontend';
        }
        $ttl = max(0, min(self::MAX_TTL, (int)($definition['ttl'] ?? 0)));
        $strList = static function (mixed $v): array {
            $out = [];
            foreach ((array)$v as $item) {
                $item = trim((string)$item);
                if ($item !== '' && !in_array($item, $out, true)) {
                    $out[] = $item;
                }
            }
            return $out;
        };
        $lease = is_array($definition['lease'] ?? null) ? $definition['lease'] : [];
        return [
            'code' => $code,
            'module' => $module,
            'area' => $area,
            'ttl' => $ttl,
            'capabilities' => $strList($definition['capabilities'] ?? []),
            'tool_scopes' => $strList($definition['tool_scopes'] ?? []),
            'lease' => [
                'model_ttl' => max(0, min(self::MAX_TTL, (int)($lease['model_ttl'] ?? 0))),
                'tool_ttl' => max(0, min(self::MAX_TTL, (int)($lease['tool_ttl'] ?? 0))),
            ],
        ];
    }
}
