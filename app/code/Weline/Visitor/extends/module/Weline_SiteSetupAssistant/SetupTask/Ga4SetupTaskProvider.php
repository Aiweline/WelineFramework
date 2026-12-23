<?php

declare(strict_types=1);

namespace Weline\Visitor\Extends\Module\Weline_SiteSetupAssistant\SetupTask;

use Weline\SiteSetupAssistant\Api\AbstractSetupTaskProvider;

/**
 * 建站任务：GA4（Google Analytics 4）站点级配置。
 *
 * 完成判据：站点范围能解析到合法 Measurement ID（G-XXXX）且 GA4 开启，
 * 且未被 GTM 直连互斥项顶掉。
 */
class Ga4SetupTaskProvider extends AbstractSetupTaskProvider
{
    private const MODULE = 'Weline_Visitor';
    private const AREA = 'backend';
    private const KEY_MEASUREMENT_ID = 'visitor/tracking/ga4_measurement_id';
    private const KEY_ENABLED = 'visitor/tracking/ga4_enabled';
    private const KEY_GTM_CONTAINER = 'visitor/tracking/gtm_container_id';
    private const KEY_GTM_ENABLED = 'visitor/tracking/gtm_enabled';

    public function provideTasks(array $context = []): array
    {
        $scope = $this->resolveStorageScope($context);
        $measurementId = strtoupper($this->configString(self::MODULE, self::AREA, self::KEY_MEASUREMENT_ID, $scope));
        $configured = preg_match('/^G-[A-Z0-9]{4,20}$/', $measurementId) === 1;
        $enabled = $this->isEffectivelyEnabled(self::MODULE, self::AREA, self::KEY_ENABLED, $scope);
        $gtmConfigured = $this->anyConfigFilled(self::MODULE, self::AREA, [self::KEY_GTM_CONTAINER], $scope)
            && $this->isEffectivelyEnabled(self::MODULE, self::AREA, self::KEY_GTM_ENABLED, $scope);
        $done = $configured && $enabled && !$gtmConfigured;

        $tip = match (true) {
            $gtmConfigured => (string)__('已启用 GTM 直连，GA4 gtag 直发按互斥规则关闭；如需 GA4 直发请先关闭 GTM。'),
            !$configured => (string)__('未配置有效的 GA4 Measurement ID（G-XXXX）。'),
            !$enabled => (string)__('已填 Measurement ID 但 GA4 开关未开启。'),
            default => (string)__('GA4 已在站点范围配置并启用。'),
        };

        return $this->tasks([[
            'code' => 'ga4',
            'sort' => 135,
            'category' => (string)__('基建'),
            'module' => self::MODULE,
            'title' => (string)__('GA4（Google Analytics 4）'),
            'tip' => $tip,
            'status' => $done ? 'done' : 'todo',
            'href' => $this->systemConfigPath(self::MODULE, self::AREA, self::KEY_MEASUREMENT_ID, 'GA4'),
            'scenarios' => ['new', 'migrate'],
            'meta' => [
                'configured' => $configured,
                'enabled' => $enabled,
                'disabled_by_gtm' => $gtmConfigured,
                'measurement_id' => $measurementId,
                'automation' => [
                    'kind' => 'manual',
                    'command' => '',
                    'note' => (string)__('需要 GA4 后台（数据流）权限取得 Measurement ID，并在后台保存。'),
                ],
            ],
        ]]);
    }
}
