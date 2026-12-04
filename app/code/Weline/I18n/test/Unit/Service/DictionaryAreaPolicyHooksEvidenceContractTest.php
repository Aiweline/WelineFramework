<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\I18n\Service\DictionaryAreaPolicy;

/**
 * P0-A R1（2026-12-04，汉服战役）：钩板（view/hooks/<Vendor_Module>/{frontend,backend}/…）
 * 路径证据缺失缺陷的行为钉。
 *
 * 生产实证链：Affiliate `view/hooks/Weline_Product/frontend/product/detail/after-add-to-cart.phtml`
 * 全 13 个分销键扫描出 EVIDENCE_NONE → 无 frontend 证据 → `加载中` 被既有 backend 证据
 * 钉死在 backend 袋 → 全 locale 店面 widget JSON 裸出中文。钩板目录形态
 * （`view/hooks/<ModuleKey>/frontend/`）与 templates/theme 同权，必须计入区证据。
 *
 * 同时钉反例：钩板下的 backend 形态与「非钩板任意目录」不得误判。
 */
final class DictionaryAreaPolicyHooksEvidenceContractTest extends TestCase
{
    public function testHooksFrontendPathYieldsFrontendEvidence(): void
    {
        self::assertSame(
            DictionaryAreaPolicy::AREA_FRONTEND,
            DictionaryAreaPolicy::evidenceFromPath('app/code/Weline/Affiliate/view/hooks/Weline_Product/frontend/product/detail/after-add-to-cart.phtml')
        );
        self::assertSame(
            DictionaryAreaPolicy::AREA_FRONTEND,
            DictionaryAreaPolicy::evidenceFromPath('app/code/Weline/Checkout/view/hooks/Weline_Theme/frontend/partials/product-card/buy-now.phtml')
        );
    }

    public function testHooksBackendPathYieldsBackendEvidence(): void
    {
        self::assertSame(
            DictionaryAreaPolicy::AREA_BACKEND,
            DictionaryAreaPolicy::evidenceFromPath('app/code/Weline/Affiliate/view/hooks/Weline_Affiliate/backend/account/index/affiliate.phtml')
        );
        // 兼容历史 admin 形态
        self::assertSame(
            DictionaryAreaPolicy::AREA_BACKEND,
            DictionaryAreaPolicy::evidenceFromPath('app/code/Weline/X/view/hooks/Weline_Y/admin/panel/a.phtml')
        );
    }

    public function testHooksPathWithoutAreaSegmentYieldsNoEvidence(): void
    {
        // 钩板根/非区目录不得产生证据
        self::assertSame(
            DictionaryAreaPolicy::EVIDENCE_NONE,
            DictionaryAreaPolicy::evidenceFromPath('app/code/Weline/Affiliate/view/hooks/shared/helper.phtml')
        );
        self::assertSame(
            DictionaryAreaPolicy::EVIDENCE_NONE,
            DictionaryAreaPolicy::evidenceFromPath('app/code/Weline/Affiliate/view/hooks/Weline_Product/detail/after-add-to-cart.phtml')
        );
    }

    public function testPreexistingFormsUnaffected(): void
    {
        // 既有四形态证据不回退
        self::assertSame(
            DictionaryAreaPolicy::AREA_FRONTEND,
            DictionaryAreaPolicy::evidenceFromPath('app/code/Weline/X/view/templates/frontend/a.phtml')
        );
        self::assertSame(
            DictionaryAreaPolicy::AREA_BACKEND,
            DictionaryAreaPolicy::evidenceFromPath('app/code/Weline/X/view/templates/backend/a.phtml')
        );
        self::assertSame(
            DictionaryAreaPolicy::EVIDENCE_NONE,
            DictionaryAreaPolicy::evidenceFromPath('app/code/Weline/X/Service/Foo.php')
        );
    }
}
