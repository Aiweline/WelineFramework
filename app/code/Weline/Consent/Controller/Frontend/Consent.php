<?php

declare(strict_types=1);

namespace Weline\Consent\Controller\Frontend;

use Weline\Consent\Api\ConsentVisitorIdentityInterface;
use Weline\Consent\Service\ConsentService;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;

/**
 * Consent accept / withdraw API（前台；浏览器应走 Weline.Api / bin-query，本控制器供 Query 或 http:request 验证）。
 * @Extra type=fpc enabled=false
 */
class Consent extends FrontendController
{
    public function status(): string
    {
        $svc = ObjectManager::getInstance(ConsentService::class);
        $identity = $this->visitorIdentity();
        $websiteId = $this->websiteId();
        $visitor = $identity->resolveOrIssue();
        $granted = [];
        foreach ($svc->categories() as $cat) {
            $granted[$cat['code']] = $svc->isGranted($websiteId, $visitor, $cat['code']);
        }

        return $this->json([
            'website_id' => $websiteId,
            'show_banner' => $svc->shouldShowBanner($websiteId, $visitor),
            'categories' => $svc->categories(),
            'granted' => $granted,
            'recording_enabled' => $svc->isRecordingEnabled(),
            // 每访客地区只能走每请求接口下发（不可烘进共享缓存页），前端据此解除 fail-closed。
            'region' => $this->requestRegion(),
        ]);
    }

    /**
     * 复用 Weline_Visitor 的地区解析（软依赖：模块缺席时返回 ''，前端维持 fail-closed）。
     */
    private function requestRegion(): string
    {
        try {
            if (\class_exists(\Weline\Visitor\Service\VisitorTrackingConfig::class)) {
                /** @var \Weline\Visitor\Service\VisitorTrackingConfig $tracking */
                $tracking = ObjectManager::getInstance(\Weline\Visitor\Service\VisitorTrackingConfig::class);
                return \strtoupper(\trim($tracking->getRequestRegion()));
            }
        } catch (\Throwable) {
        }

        return '';
    }

    public function accept(): string
    {
        $svc = ObjectManager::getInstance(ConsentService::class);
        $identity = $this->visitorIdentity();
        $websiteId = $this->websiteId();
        $visitor = $identity->resolveOrIssue();
        $codes = $this->request->getParam('categories');
        if (!\is_array($codes) || $codes === []) {
            $codes = ['analytics', 'marketing'];
        }
        foreach ($codes as $code) {
            $svc->grant($websiteId, $visitor, (string)$code);
        }
        // necessary always granted
        $svc->grant($websiteId, $visitor, 'necessary');

        return $this->json([
            'success' => true,
            'show_banner' => $svc->shouldShowBanner($websiteId, $visitor),
            'granted' => $this->grantedMap($svc, $websiteId, $visitor),
            'region' => $this->requestRegion(),
        ]);
    }

    public function withdraw(): string
    {
        $svc = ObjectManager::getInstance(ConsentService::class);
        $identity = $this->visitorIdentity();
        $websiteId = $this->websiteId();
        $visitor = $identity->resolveOrIssue();
        $code = (string)$this->request->getParam('category', 'analytics');
        $svc->withdraw($websiteId, $visitor, $code);

        return $this->json([
            'success' => true,
            'show_banner' => $svc->shouldShowBanner($websiteId, $visitor),
            'granted' => $this->grantedMap($svc, $websiteId, $visitor),
            'region' => $this->requestRegion(),
        ]);
    }

    /**
     * @return array<string, bool>
     */
    private function grantedMap(ConsentService $svc, int $websiteId, string $visitor): array
    {
        $granted = [];
        foreach ($svc->categories() as $cat) {
            $granted[$cat['code']] = $svc->isGranted($websiteId, $visitor, $cat['code']);
        }

        return $granted;
    }

    private function websiteId(): int
    {
        $id = RequestContext::getWelineWebsiteId();
        return $id >= 0 ? $id : 0;
    }

    private function visitorIdentity(): ConsentVisitorIdentityInterface
    {
        $identity = ObjectManager::getInstance(ConsentVisitorIdentityInterface::class);
        $override = $this->request->getParam('visitor_key', null);
        $identity->assertNoClientOverride(
            $override === null ? [] : ['visitor_key' => $override],
        );
        return $identity;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data): string
    {
        return \json_encode($data, \JSON_UNESCAPED_UNICODE) ?: '{}';
    }
}
