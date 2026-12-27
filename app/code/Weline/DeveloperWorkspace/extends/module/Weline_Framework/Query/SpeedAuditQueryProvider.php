<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Extends\Module\Weline_Framework\Query;

use Weline\DeveloperWorkspace\Service\DevToolPayloadStore;
use Weline\DeveloperWorkspace\Service\Panel\PageAuditRuleProviderRegistry;
use Weline\Framework\App\Env;
use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\Response;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;

class SpeedAuditQueryProvider extends AbstractPanelQueryProvider
{
    public function getProviderName(): string
    {
        return 'speed_audit';
    }

    protected function getProviderTitle(): string
    {
        return 'Weline 面板速度体检';
    }

    protected function getProviderModule(): string
    {
        return 'Weline_DeveloperWorkspace';
    }

    protected function panelOperations(): array
    {
        return [
            'listRules' => ['description' => 'List PageAuditRuleProvider rules', 'mode' => 'read', 'params' => []],
            'serverEvidence' => ['description' => 'Server FPC and trace evidence for current page', 'mode' => 'read', 'params' => []],
            'prepareColdRun' => [
                'description' => 'Disable trace cookies and purge current page FPC cache before cold reload',
                'mode' => 'write',
                'params' => [['name' => 'targetUrl', 'type' => 'string', 'required' => false, 'default' => '']],
            ],
        ];
    }

    protected function handlePanelOperation(string $operation, array $params): mixed
    {
        $request = ObjectManager::getInstance(Request::class);
        $isBackend = (bool)$request->isBackend();
        switch ($operation) {
            case 'listRules':
                $rules = ObjectManager::getInstance(PageAuditRuleProviderRegistry::class)
                    ->listRules([
                        'area' => $isBackend ? 'backend' : 'frontend',
                        'locale' => (string)(Env::get('system.locale', 'zh_Hans_CN') ?: 'zh_Hans_CN'),
                        'is_backend' => $isBackend,
                    ]);

                return ['success' => true, 'rules' => $rules];

            case 'serverEvidence':
                $requestId = TraceGate::ensureRequestId();
                $trace = null;
                try {
                    $stored = ObjectManager::getInstance(DevToolPayloadStore::class)->get('trace', 'trace:' . $requestId);
                    if (\is_array($stored) && isset($stored['summary']) && \is_array($stored['summary'])) {
                        $trace = [
                            'span_count' => (int)($stored['summary']['span_count'] ?? 0),
                            'request_id' => $requestId,
                        ];
                    }
                } catch (\Throwable) {
                    $trace = null;
                }

                $cookie = (string)$request->getServer('HTTP_COOKIE');
                $query = $request->getQuery();
                $hasPierceOnPage = \in_array((string)($_SERVER['REQUEST_METHOD'] ?? ''), ['GET', 'POST'], true)
                    ? FpcPierceStamp::isValidRequest($cookie, \is_array($query) ? $query : [])
                    : false;
                // 注意：以上 Request 是面板 API 请求；页面口径由前端 URL 是否带 w_fpc_pierce 或浏览器穿章 Cookie 综合判定。
                return [
                    'success' => true,
                    'requestId' => $requestId,
                    'phpVersion' => PHP_VERSION,
                    'runtime' => \Weline\Framework\Runtime\Runtime::getMode(),
                    'isWls' => \Weline\Framework\Runtime\Runtime::isWls(),
                    'traceArmed' => TraceGate::isArmed(),
                    'trace' => $trace,
                    'serverTime' => date('c'),
                    'apiCarriesPierce' => $hasPierceOnPage,
                ];

            case 'prepareColdRun':
                try {
                    $response = ObjectManager::getInstance(Response::class);
                    TraceGate::issuePanelTraceCookie($response, false);
                    TraceGate::issuePanelTplPerfCookie($response, false);
                } catch (\Throwable $e) {
                    return ['success' => false, 'message' => '关闭追踪 Cookie 失败: ' . $e->getMessage()];
                }

                $purged = false;
                $targetUrl = isset($params['targetUrl']) ? trim((string)$params['targetUrl']) : '';
                if ($targetUrl !== '') {
                    $parts = \parse_url($targetUrl);
                    if (\is_array($parts) && !empty($parts['path'])) {
                        $urls = [$targetUrl];
                        if (!empty($parts['scheme']) && !empty($parts['host'])) {
                            $port = isset($parts['port']) ? ':' . $parts['port'] : '';
                            $urls[] = $parts['scheme'] . '://' . $parts['host'] . $port . $parts['path'];
                        } else {
                            $urls[] = $parts['path'];
                        }
                        try {
                            \Weline\Framework\Router\FullPageCacheCoordinator::purgeUrls($urls);
                            $purged = true;
                        } catch (\Throwable) {
                            $purged = false;
                        }
                    }
                }

                return ['success' => true, 'cleared' => true, 'fpcPurged' => $purged];
        }

        return ['success' => false, 'message' => 'Unsupported'];
    }
}
