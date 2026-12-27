<?php

declare(strict_types=1);

namespace Weline\Seo\Extends\Module\Weline_Framework\Query;

use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Service\Query\AdminControllerBridge;
use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;
use Weline\DeveloperWorkspace\Api\Rest\V1\Seo\Crawl;
use Weline\DeveloperWorkspace\Api\Rest\V1\Seo\Gsc;

/**
 * weline 面板「SEO」Tab 的 BinQuery Provider。
 *
 * 收敛原 DeveloperWorkspace seo/gsc/inspect、seo/crawl/start、seo/crawl/result 三个 REST 调用，
 * 由 AbstractPanelQueryProvider 统一校验穿章后转发到对应控制器动作。
 */
class SeoPanelQueryProvider extends AbstractPanelQueryProvider
{
    public function getProviderName(): string
    {
        return 'seo_panel';
    }

    protected function getProviderTitle(): string
    {
        return 'Weline 面板 SEO 诊断接口';
    }

    protected function getProviderModule(): string
    {
        return 'Weline_Seo';
    }

    protected function panelOperations(): array
    {
        return [
            'gscInspect' => [
                'description' => 'Google URL Inspection 查询指定 URL 收录状态',
                'mode' => 'read',
                'params' => [
                    ['name' => 'url', 'type' => 'string', 'required' => false, 'default' => ''],
                ],
            ],
            'crawlStart' => [
                'description' => '启动 SEO 单页或 sitemap 全站抓取审计',
                'mode' => 'write',
                'params' => [
                    ['name' => 'mode', 'type' => 'string', 'required' => false, 'default' => 'sitemap'],
                    ['name' => 'pageUrl', 'type' => 'string', 'required' => false, 'default' => ''],
                    ['name' => 'startUrl', 'type' => 'string', 'required' => false, 'default' => ''],
                    ['name' => 'sitemapUrl', 'type' => 'string', 'required' => false, 'default' => ''],
                    ['name' => 'limit', 'type' => 'int', 'required' => false, 'default' => 100],
                    ['name' => 'timeout', 'type' => 'int', 'required' => false, 'default' => 6],
                    ['name' => 'currentPage', 'type' => 'array', 'required' => false, 'default' => []],
                ],
            ],
            'crawlResult' => [
                'description' => '查询并推进 SEO 抓取审计批次结果',
                'mode' => 'read',
                'params' => [
                    ['name' => 'id', 'type' => 'string', 'required' => false, 'default' => ''],
                ],
            ],
        ];
    }

    protected function handlePanelOperation(string $operation, array $params): mixed
    {
        switch ($operation) {
            case 'gscInspect':
                $result = $this->invokeController(
                    Gsc::class,
                    'postInspect',
                    'POST',
                    [],
                    ['url' => trim((string)($params['url'] ?? ''))]
                );
                return \is_array($result['data'] ?? null) ? $result['data'] : [];

            case 'crawlStart':
                $body = [
                    'mode' => trim((string)($params['mode'] ?? 'sitemap')) ?: 'sitemap',
                    'limit' => (int)($params['limit'] ?? 100),
                    'timeout' => (int)($params['timeout'] ?? 6),
                ];
                foreach (['pageUrl', 'startUrl', 'sitemapUrl'] as $stringKey) {
                    $value = trim((string)($params[$stringKey] ?? ''));
                    if ($value !== '') {
                        $body[$stringKey] = $value;
                    }
                }
                if (isset($params['currentPage']) && \is_array($params['currentPage'])) {
                    $body['currentPage'] = $params['currentPage'];
                }
                $result = $this->invokeController(Crawl::class, 'postStart', 'POST', [], $body);

                return \is_array($result['data'] ?? null) ? $result['data'] : [];

            case 'crawlResult':
                $id = trim((string)($params['id'] ?? ''));
                $query = $id !== '' ? ['id' => $id] : [];
                $result = $this->invokeController(Crawl::class, 'getResult', 'GET', $query, []);

                return \is_array($result['data'] ?? null) ? $result['data'] : [];
        }

        throw new \InvalidArgumentException('Unsupported seo_panel operation: ' . $operation);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function invokeController(
        string $controller,
        string $action,
        string $method,
        array $query,
        array $body
    ): array {
        // 外层已验穿章，但内层控制器的 canAccessApi 仍会读 query/Cookie，这里注入密钥穿章参数。
        $secret = FpcPierceStamp::readSecret();
        if ($secret !== '') {
            $query['w_fpc_pierce'] = $secret;
        }
        $rawBody = $body === [] ? '' : (string)\json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $result = AdminControllerBridge::invoke($controller, [$action], $query, $body, $method, $rawBody);
        if (\is_object($result) && \method_exists($result, 'getBody')) {
            $result = \json_decode((string)$result->getBody(), true);
        } elseif (\is_string($result)) {
            $result = \json_decode($result, true);
        }

        if (!\is_array($result)) {
            throw new \RuntimeException((string)__('SEO 面板接口返回了无效响应。'));
        }
        if (($result['success'] ?? false) !== true) {
            $message = (string)($result['message'] ?? $result['msg'] ?? 'SEO 面板请求失败。');
            throw new \RuntimeException($message);
        }

        return $result;
    }
}
