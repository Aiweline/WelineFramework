<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Extends\Module\Weline_Framework\Query;

use Weline\DeveloperWorkspace\Api\Rest\V1\Db;
use Weline\DeveloperWorkspace\Api\Rest\V1\Document;
use Weline\DeveloperWorkspace\Api\Rest\V1\Routes;
use Weline\DeveloperWorkspace\Api\Rest\V1\Trace;
use Weline\DeveloperWorkspace\Observer\DevToolPanelObserver;
use Weline\DeveloperWorkspace\Service\Panel\PanelTabProviderRegistry;
use Weline\DeveloperWorkspace\Service\PanelAccessService;
use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\Service\Query\AdminControllerBridge;
use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;

/**
 * Weline 面板壳核心操作（Provider 驱动）：
 * - 汇总各模块 PanelTabProvider 的 manifest；
 * - 穿章严格预检（verifyPierce）；
 * - 按需渲染纯壳 HTML（不缓存）；
 * - 为壳内建三件套（耗时统计/框架/文档）提供显式命名的数据操作，废弃 URL 字符串白名单桥。
 */
class PanelCoreQueryProvider extends AbstractPanelQueryProvider
{
    public function getProviderName(): string
    {
        return 'panel_core';
    }

    protected function getProviderTitle(): string
    {
        return 'Weline 面板核心接口';
    }

    protected function getProviderModule(): string
    {
        return 'Weline_DeveloperWorkspace';
    }

    protected function panelOperations(): array
    {
        return [
            'manifests' => ['description' => 'Tab manifests from module providers', 'mode' => 'read', 'params' => []],
            'verifyPierce' => [
                'description' => 'Verify pierce stamp candidate',
                'mode' => 'read',
                'params' => [['name' => 'candidate', 'type' => 'string', 'required' => false]],
            ],
            'panelShell' => ['description' => 'Render panel shell HTML on demand', 'mode' => 'read', 'params' => []],
            'panelRoutes' => [
                'description' => 'List routes grouped by module',
                'mode' => 'read',
                'params' => [['name' => 'type', 'type' => 'string', 'required' => false, 'default' => 'frontend']],
            ],
            'panelRoutesSearch' => [
                'description' => 'Search routes',
                'mode' => 'read',
                'params' => [
                    ['name' => 'keyword', 'type' => 'string', 'required' => false],
                    ['name' => 'type', 'type' => 'string', 'required' => false],
                ],
            ],
            'panelDocModules' => ['description' => 'Document modules', 'mode' => 'read', 'params' => []],
            'panelDocSearch' => [
                'description' => 'Search documents',
                'mode' => 'read',
                'params' => [
                    ['name' => 'keyword', 'type' => 'string', 'required' => false],
                    ['name' => 'module', 'type' => 'string', 'required' => false],
                    ['name' => 'page', 'type' => 'int', 'required' => false, 'default' => 1],
                    ['name' => 'size', 'type' => 'int', 'required' => false, 'default' => 20],
                ],
            ],
            'panelDocDetail' => [
                'description' => 'Document detail',
                'mode' => 'read',
                'params' => [['name' => 'id', 'type' => 'int', 'required' => true]],
            ],
            'panelDocCatalogs' => ['description' => 'Document catalogs', 'mode' => 'read', 'params' => []],
            'panelTrace' => [
                'description' => 'Read trace payload by request id',
                'mode' => 'read',
                'params' => [['name' => 'id', 'type' => 'string', 'required' => true]],
            ],
            'panelTraceRecent' => [
                'description' => 'Recent traces',
                'mode' => 'read',
                'params' => [
                    ['name' => 'limit', 'type' => 'int', 'required' => false, 'default' => 30],
                    ['name' => 'document_id', 'type' => 'string', 'required' => false],
                ],
            ],
            'panelTraceToggle' => [
                'description' => 'Enable or disable trace recording',
                'mode' => 'write',
                'params' => [['name' => 'enabled', 'type' => 'bool', 'required' => false]],
            ],
            'panelTplPerfToggle' => [
                'description' => 'Enable or disable template perf overlay',
                'mode' => 'write',
                'params' => [['name' => 'enabled', 'type' => 'bool', 'required' => false]],
            ],
            'panelDbExplain' => [
                'description' => 'EXPLAIN SELECT query (DEV)',
                'mode' => 'write',
                'params' => [['name' => 'sql', 'type' => 'string', 'required' => true]],
            ],
        ];
    }

    protected function handlePanelOperation(string $operation, array $params): mixed
    {
        switch ($operation) {
            case 'manifests':
                $request = ObjectManager::getInstance(Request::class);
                $isBackend = (bool)$request->isBackend();
                $area = $isBackend ? 'backend' : 'frontend';
                try {
                    $locale = (string)\Weline\Framework\App\Env::get('system.default_locale', 'zh_Hans_CN');
                } catch (\Throwable) {
                    $locale = 'zh_Hans_CN';
                }
                $manifests = ObjectManager::getInstance(PanelTabProviderRegistry::class)
                    ->listManifests(['area' => $area, 'locale' => $locale, 'is_backend' => $isBackend]);

                return ['success' => true, 'manifests' => $manifests, 'area' => $area];

            case 'verifyPierce':
                $candidate = isset($params['candidate']) ? (string)$params['candidate'] : '';
                $access = new PanelAccessService();
                if ($candidate !== '') {
                    $ok = $access->verifyPierceSecret($candidate);
                    return $ok
                        ? ['success' => true, 'valid' => true]
                        : ['success' => false, 'valid' => false, 'code' => 'panel_pierce_invalid', 'message' => (string)__('穿章无效，请核对后重试')];
                }
                if ($access->isDeveloperMode()) {
                    return ['success' => true, 'valid' => true, 'dev' => true];
                }

                return ['success' => false, 'valid' => false, 'code' => 'panel_pierce_invalid', 'message' => (string)__('请输入穿章')];

            case 'panelShell':
                $request = ObjectManager::getInstance(Request::class);
                $html = (new DevToolPanelObserver($request))->renderPanelShell();

                return [
                    'success' => $html !== '',
                    'html' => $html,
                    'request_id' => TraceGate::ensureRequestId(),
                    'is_backend' => (bool)$request->isBackend(),
                    'panel_type' => $request->isBackend() ? 'backend' : 'frontend',
                ];

            case 'panelRoutes':
                return $this->invokeRest(Routes::class, 'getIndex', 'GET', [
                    'type' => (string)($params['type'] ?? 'frontend'),
                ]);

            case 'panelRoutesSearch':
                return $this->invokeRest(Routes::class, 'getSearch', 'GET', [
                    'keyword' => (string)($params['keyword'] ?? ''),
                    'type' => (string)($params['type'] ?? 'frontend'),
                ]);

            case 'panelDocModules':
                return $this->invokeRest(Document::class, 'getModules', 'GET', []);

            case 'panelDocSearch':
                return $this->invokeRest(Document::class, 'getSearch', 'GET', [
                    'keyword' => (string)($params['keyword'] ?? ''),
                    'module' => (string)($params['module'] ?? ''),
                    'page' => (int)($params['page'] ?? 1),
                    'size' => (int)($params['size'] ?? 20),
                ]);

            case 'panelDocDetail':
                return $this->invokeRest(Document::class, 'getDetail', 'GET', [
                    'id' => (int)($params['id'] ?? 0),
                ]);

            case 'panelDocCatalogs':
                return $this->invokeRest(Document::class, 'getCatalogs', 'GET', []);

            case 'panelTrace':
                return $this->invokeRest(Trace::class, 'getIndex', 'GET', [
                    'id' => (string)($params['id'] ?? ''),
                ]);

            case 'panelTraceRecent':
                $q = ['limit' => (int)($params['limit'] ?? 30)];
                if (!empty($params['document_id'])) {
                    $q['document_id'] = (string)$params['document_id'];
                }
                return $this->invokeRest(Trace::class, 'getRecent', 'GET', $q);

            case 'panelTraceToggle':
                return $this->invokeRest(Trace::class, 'postPanel', 'POST', [], [
                    'enabled' => !empty($params['enabled']),
                ]);

            case 'panelTplPerfToggle':
                return $this->invokeRest(Trace::class, 'postTplPerf', 'POST', [], [
                    'enabled' => !empty($params['enabled']),
                ]);

            case 'panelDbExplain':
                return $this->invokeRest(Db::class, 'postExplain', 'POST', [], [
                    'sql' => (string)($params['sql'] ?? ''),
                ]);
        }

        return ['success' => false, 'code' => 400, 'message' => 'Unsupported operation'];
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     */
    private function invokeRest(string $controller, string $action, string $method, array $query, array $body = []): array
    {
        // 控制器内部 isAllowed() 也会读 Request query/Cookie：把已验证的外层 query 穿章一并放入内存合成请求。
        $secret = FpcPierceStamp::readSecret();
        if ($secret !== '' && !isset($query['w_fpc_pierce'])) {
            $query['w_fpc_pierce'] = $secret;
        }
        $rawBody = $body === [] ? '' : (string)\json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body !== []) {
            $rawBody = (string)\json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $result = AdminControllerBridge::invoke($controller, [$action], $query, $body, $method, $rawBody);
        if (\is_array($result)) {
            return $result;
        }
        if (\is_object($result) && \method_exists($result, 'getBody')) {
            $decoded = \json_decode((string)$result->getBody(), true);
            if (\is_array($decoded)) {
                return $decoded;
            }
        }
        if (\is_string($result)) {
            $decoded = \json_decode($result, true);
            if (\is_array($decoded)) {
                return $decoded;
            }
        }

        return ['success' => false, 'code' => 500, 'message' => 'Panel core bridge returned non-array'];
    }
}
