<?php

declare(strict_types=1);

namespace Weline\Framework\Service\Query\Provider;

use Weline\Framework\App\Env;
use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;

/**
 * Weline 面板各模块 QueryProvider 公共基类。
 *
 * 放在 Framework（常驻必启）而非 DeveloperWorkspace：QueryProvider 会被
 * framework:compile 全量编译，跨模块继承 DeveloperWorkspace 的基类会在该模块禁用时报错。
 *
 * 契约：
 * - 自动在每个 operation 的 descriptor params 注入可选 w_fpc_pierce，防止 validateParams 422。
 * - 每次调用只校验开发人员穿章（DEV 模式免验）；token / w_weline_panel 会话 Cookie 一律不认。
 * - 通过鉴权后把 w_fpc_pierce 从业务参数中剔除再交给 handlePanelOperation。
 */
abstract class AbstractPanelQueryProvider implements QueryProviderInterface
{
    public const PARAM_PIERCE = 'w_fpc_pierce';

    public function execute(string $operation, array $params = []): mixed
    {
        $operations = $this->panelOperations();
        if (!\array_key_exists($operation, $operations)) {
            throw new \InvalidArgumentException('Unsupported panel operation: ' . $operation);
        }

        // 常驻 Worker：Request 必须执行时获取，不能缓存到跨请求实例属性。
        $request = ObjectManager::getInstance(Request::class);
        $pierce = isset($params[self::PARAM_PIERCE]) && \is_scalar($params[self::PARAM_PIERCE])
            ? (string)$params[self::PARAM_PIERCE]
            : null;

        if (!$this->checkPanelAccess($request, $pierce)) {
            return [
                'success' => false,
                'code' => 'panel_pierce_invalid',
                'message' => (string)__('穿章无效或未授权，请重新输入穿章'),
            ];
        }

        unset($params[self::PARAM_PIERCE]);

        return $this->handlePanelOperation($operation, $params);
    }

    public function getDescriptor(): array
    {
        $operations = [];
        foreach ($this->panelOperations() as $name => $definition) {
            $params = self::normalizeParamList($definition['params'] ?? []);
            $filtered = [];
            foreach ($params as $param) {
                if (($param['name'] ?? '') === self::PARAM_PIERCE) {
                    continue;
                }
                $filtered[] = $param;
            }
            $filtered[] = [
                'name' => self::PARAM_PIERCE,
                'type' => 'string',
                'required' => false,
                'description' => (string)__('开发人员穿章'),
            ];

            $operations[] = [
                'name' => (string)$name,
                'description' => (string)($definition['description'] ?? $name),
                'frontend' => true,
                'external' => false,
                'auth' => 'any',
                'mode' => (string)($definition['mode'] ?? 'read'),
                'params' => $filtered,
                'returns' => $definition['returns'] ?? ['type' => 'map'],
            ];
        }

        return [
            'provider' => $this->getProviderName(),
            'name' => $this->getProviderTitle(),
            'description' => $this->getProviderDescription(),
            'module' => $this->resolveModuleName(),
            'operations' => $operations,
        ];
    }

    /**
     * 严格穿章校验（不因 DEV 模式放行）：用于唤起前的穿章预检操作。
     */
    public static function isStrictPierceValid(?string $candidate): bool
    {
        $secret = FpcPierceStamp::readSecret();
        if ($secret === '' || $candidate === null) {
            return false;
        }
        $normalized = \strtolower(\trim($candidate));
        if ($normalized === '' || !\ctype_xdigit($normalized)) {
            return false;
        }

        return \hash_equals($secret, $normalized);
    }

    public static function isDeveloperMode(): bool
    {
        return (\defined('DEV') && DEV)
            || (\defined('DEBUG') && DEBUG)
            || (\defined('WLS_DEV_MODE') && WLS_DEV_MODE);
    }

    protected function isDevMode(): bool
    {
        return self::isDeveloperMode();
    }

    protected function checkPanelAccess(Request $request, ?string $explicitPierce): bool
    {
        if ($this->isDevMode()) {
            return true;
        }
        $secret = FpcPierceStamp::readSecret();
        if ($secret === '') {
            return false;
        }
        if ($explicitPierce !== null && \trim($explicitPierce) !== '') {
            return self::isStrictPierceValid($explicitPierce);
        }

        return self::requestHasValidPierce($request, $secret);
    }

    public static function requestHasValidPierce(Request $request, string $secret = ''): bool
    {
        $secret = $secret !== '' ? $secret : FpcPierceStamp::readSecret();
        if ($secret === '') {
            return false;
        }
        $queryParams = $request->getQuery();
        $query = \is_array($queryParams) ? $queryParams : [];
        $cookieHeader = '';
        try {
            $cookieHeader = (string)$request->getServer('HTTP_COOKIE');
        } catch (\Throwable) {
            $cookieHeader = '';
        }

        return FpcPierceStamp::hasValidStamp($query, $cookieHeader);
    }

    protected function getProviderDescription(): string
    {
        return $this->getProviderTitle();
    }

    protected function getProviderTitle(): string
    {
        return $this->getProviderName();
    }

    protected function getProviderModule(): string
    {
        return '';
    }

    private function resolveModuleName(): string
    {
        $explicit = \trim($this->getProviderModule());
        if ($explicit !== '') {
            return $explicit;
        }
        // Weline\Foo\Extends\... → Weline_Foo；否则回退首段命名空间
        $ns = (new \ReflectionClass($this))->getNamespaceName();
        $parts = \explode('\\', $ns);
        if (\count($parts) >= 2 && $parts[0] !== '') {
            return $parts[0] . '_' . $parts[1];
        }

        return \Env::get('system.name', '') ?: 'Weline_Framework';
    }

    /**
     * @param mixed $rawParams
     * @return list<array<string, mixed>>
     */
    private static function normalizeParamList(mixed $rawParams): array
    {
        if (!\is_array($rawParams)) {
            return [];
        }
        $out = [];
        foreach ($rawParams as $key => $rule) {
            if (!\is_array($rule)) {
                continue;
            }
            if (!isset($rule['name']) && \is_string($key)) {
                $rule['name'] = $key;
            }
            if (isset($rule['name'])) {
                $out[] = $rule;
            }
        }

        return $out;
    }

    /**
     * @return array<string, array{description?:string, mode?:string, params?:array<mixed>, returns?:array<string,mixed>}>
     */
    abstract protected function panelOperations(): array;

    /**
     * @param array<string, mixed> $params 已剥离 w_fpc_pierce
     */
    abstract protected function handlePanelOperation(string $operation, array $params): mixed;
}
