<?php

declare(strict_types=1);

namespace Weline\Consent\Extends\Module\Weline_Framework\Query;

use Weline\Consent\Api\ConsentVisitorIdentityInterface;
use Weline\Consent\Service\ConsentService;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Service\Query\Provider\QueryProviderInterface;

class ConsentQueryProvider implements QueryProviderInterface
{
    public function __construct(
        private readonly ConsentService $consentService,
        private readonly ConsentVisitorIdentityInterface $visitorIdentity,
    ) {
    }

    public function getProviderName(): string
    {
        return 'consent';
    }

    public function execute(string $operation, array $params = []): mixed
    {
        return match ($operation) {
            'accept' => $this->accept($params),
            'status' => $this->status($params),
            'withdraw' => $this->withdraw($params),
            default => throw new \InvalidArgumentException(
                (string)__('Consent 查询器不支持的操作：%{1}', [$operation])
            ),
        };
    }

    public function getDescriptor(): array
    {
        return [
            'provider' => 'consent',
            'name' => __('Consent'),
            'description' => __('前台 Cookie/同意横幅 accept / withdraw / status'),
            'module' => 'Weline_Consent',
            'operations' => [
                [
                    'name' => 'accept',
                    'description' => __('同意指定类别'),
                    'frontend' => true,
                    'mode' => 'write',
                    'params' => [
                        ['name' => 'categories', 'type' => 'list', 'required' => false],
                        ['name' => 'save_preferences', 'type' => 'bool', 'required' => false],
                    ],
                    'returns' => ['type' => 'array'],
                ],
                [
                    'name' => 'status',
                    'description' => __('读取同意状态'),
                    'frontend' => true,
                    'mode' => 'read',
                    'cache_ttl' => 3600,
                    'params' => [],
                    'returns' => ['type' => 'array'],
                ],
                [
                    'name' => 'withdraw',
                    'description' => __('撤回某一类别同意'),
                    'frontend' => true,
                    'mode' => 'write',
                    'params' => [
                        ['name' => 'category', 'type' => 'string', 'required' => false],
                    ],
                    'returns' => ['type' => 'array'],
                ],
            ],
        ];
    }

    private function accept(array $params): array
    {
        $this->visitorIdentity->assertNoClientOverride($params);
        $websiteId = $this->websiteId();
        $visitor = $this->visitorIdentity->resolveOrIssue();
        $savePreferences = !empty($params['save_preferences']);
        if ($savePreferences) {
            $codes = isset($params['categories']) && \is_array($params['categories'])
                ? \array_values(\array_map('strval', $params['categories']))
                : [];
            $this->consentService->savePreferences($websiteId, $visitor, $codes);
        } else {
            $codes = $params['categories'] ?? ['analytics', 'marketing'];
            if (!\is_array($codes) || $codes === []) {
                $codes = ['analytics', 'marketing'];
            }
            foreach ($codes as $code) {
                $this->consentService->grant($websiteId, $visitor, (string)$code);
            }
            $this->consentService->grant($websiteId, $visitor, 'necessary');
        }

        return [
            'success' => true,
            'show_banner' => $this->consentService->shouldShowBanner($websiteId, $visitor),
            'granted' => $this->grantedMap($websiteId, $visitor),
            'region' => $this->requestRegion(),
        ];
    }

    private function status(array $params): array
    {
        $this->visitorIdentity->assertNoClientOverride($params);
        $websiteId = $this->websiteId();
        $visitor = $this->visitorIdentity->resolveOrIssue();

        return [
            'website_id' => $websiteId,
            'show_banner' => $this->consentService->shouldShowBanner($websiteId, $visitor),
            'categories' => $this->consentService->categories(),
            'granted' => $this->grantedMap($websiteId, $visitor),
            'recording_enabled' => $this->consentService->isRecordingEnabled(),
            // 每访客地区只能走每请求接口下发（不可烘进共享缓存页），前端据此解除 fail-closed。
            'region' => $this->requestRegion(),
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function grantedMap(int $websiteId, string $visitor): array
    {
        $granted = [];
        foreach ($this->consentService->categories() as $cat) {
            $granted[$cat['code']] = $this->consentService->isGranted($websiteId, $visitor, $cat['code']);
        }

        return $granted;
    }

    /**
     * 复用 Weline_Visitor 的地区解析（软依赖：模块缺席时返回 ''，前端维持 fail-closed）。
     */
    private function requestRegion(): string
    {
        try {
            if (\class_exists(\Weline\Visitor\Service\VisitorTrackingConfig::class)) {
                /** @var \Weline\Visitor\Service\VisitorTrackingConfig $tracking */
                $tracking = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Visitor\Service\VisitorTrackingConfig::class);
                return \strtoupper(\trim($tracking->getRequestRegion()));
            }
        } catch (\Throwable) {
        }

        return '';
    }

    private function withdraw(array $params): array
    {
        $this->visitorIdentity->assertNoClientOverride($params);
        $websiteId = $this->websiteId();
        $visitor = $this->visitorIdentity->resolveOrIssue();
        $code = (string)($params['category'] ?? 'analytics');
        $this->consentService->withdraw($websiteId, $visitor, $code);

        return [
            'success' => true,
            'show_banner' => $this->consentService->shouldShowBanner($websiteId, $visitor),
            'granted' => $this->grantedMap($websiteId, $visitor),
            'region' => $this->requestRegion(),
        ];
    }

    private function websiteId(): int
    {
        $id = RequestContext::getWelineWebsiteId();
        return $id >= 0 ? $id : 0;
    }

}
