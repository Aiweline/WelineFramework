<?php

declare(strict_types=1);

namespace Weline\MroParts\Test\Unit;

use PHPUnit\Framework\TestCase;
use Weline\MroParts\Extends\Module\Weline_Product\ProductProvider\MroPartProductProvider;
use Weline\MroParts\Service\MroRouteMap;
use Weline\MroParts\Service\MroUrl;
use Weline\Product\Service\ProductProviderRegistry;

final class MroCoreContractsTest extends TestCase
{
    public function testProductTypeProviderRegistersMroPartType(): void
    {
        $registry = ProductProviderRegistry::forTesting([new MroPartProductProvider()]);
        $provider = $registry->getByType('mro_part');
        self::assertNotNull($provider);
        self::assertInstanceOf(MroPartProductProvider::class, $provider);
        self::assertSame('mro_part', $provider->getDefinition()->code);
        self::assertFalse($provider->getDefinition()->supportsPricing);
        self::assertFalse($provider->getDefinition()->tracksInventory);
    }

    public function testOemPublishValidationRules(): void
    {
        self::assertSame('oem_number_required', MroPartProductProvider::validateOemNumber(''));
        self::assertSame('oem_number_required', MroPartProductProvider::validateOemNumber('   '));
        self::assertSame('oem_number_invalid', MroPartProductProvider::validateOemNumber("RE29107\nRE29104"));
        self::assertNull(MroPartProductProvider::validateOemNumber('RE29107'));
        self::assertNull(MroPartProductProvider::validateOemNumber('69352C1'));
    }

    public function testOemNormalizationAndCanonicalPathsPreserveDigitsAndCase(): void
    {
        self::assertSame('238-6137', MroUrl::normalizeOem('238-6137'));
        self::assertSame('RE29107', MroUrl::normalizeOem(' re29107 '));
        self::assertSame('/parts/RE29107', MroUrl::partPath('RE29107'));
        self::assertSame('/parts/69352C1', MroUrl::partPath('69352C1'));
        self::assertSame('/cross-reference/K962088', MroUrl::crossPath('K962088'));
    }

    public function testPublicPathRecognitionDoesNotStealFrameworkRoutes(): void
    {
        self::assertTrue(MroUrl::isMroPublicPath('/parts/RE29107'));
        self::assertTrue(MroUrl::isMroPublicPath('/en_US/parts/RE29107'));
        self::assertTrue(MroUrl::isMroPublicPath('/zh_Hans_CN/equipment/john-deere-4440'));
        self::assertFalse(MroUrl::isMroPublicPath('/product/123'));
        self::assertFalse(MroUrl::isMroPublicPath('/category/seals'));
        self::assertFalse(MroUrl::isMroPublicPath('/admin/login'));
        self::assertFalse(MroUrl::isMroPublicPath('/'));
    }

    public function testRouteMapMapsToRegisteredControllersAndParams(): void
    {
        self::assertSame(['weline_mroparts/frontend/part', []], MroRouteMap::resolve('/parts'));
        self::assertSame(
            ['weline_mroparts/frontend/part/view', ['oem' => 'RE29107']],
            MroRouteMap::resolve('/parts/RE29107')
        );
        self::assertSame(
            ['weline_mroparts/frontend/part/view', ['oem' => '69352C1']],
            MroRouteMap::resolve('/en_US/parts/69352C1')
        );
        self::assertSame(
            ['weline_mroparts/frontend/cross/view', ['no' => 'K962088']],
            MroRouteMap::resolve('/cross-reference/K962088')
        );
        self::assertSame(
            ['weline_mroparts/frontend/equipment/resolve', ['slug' => 'john-deere-4440']],
            MroRouteMap::resolve('/equipment/john-deere-4440')
        );
        self::assertSame(
            ['weline_mroparts/frontend/equipment/system', ['slug' => 'case-ih-885', 'system' => 'steering-cylinder']],
            MroRouteMap::resolve('/equipment/case-ih-885/steering-cylinder')
        );
        self::assertSame(['weline_mroparts/frontend/rfq', []], MroRouteMap::resolve('/rfq'));
        self::assertSame(['weline_mroparts/frontend/rfq/submit', []], MroRouteMap::resolve('/rfq/submit'));
        self::assertNull(MroRouteMap::resolve('/parts/RE29107/extra/too-deep'));
    }

    public function testSeedDatasetHasExactlyTwentyVerifiedCandidatesWithRequiredFields(): void
    {
        $data = require dirname(__DIR__, 2) . '/Setup/SeedData/seals-20.php';
        $parts = $data['parts'];
        self::assertCount(20, $parts);
        $jd = 0;
        $case = 0;
        $pageTypes = ['direct' => 0, 'quote' => 0, 'custom' => 0];
        foreach ($parts as $p) {
            self::assertNotSame('', trim((string)$p['oem_no']));
            self::assertNotSame('', trim((string)$p['brand']));
            self::assertNotSame('', trim((string)$p['system_slug']));
            self::assertNotEmpty($p['sources'], 'Every candidate must carry source URLs: ' . $p['oem_no']);
            if ($p['brand'] === 'John Deere') { $jd++; }
            if ($p['brand'] === 'Case IH') { $case++; }
            $pageTypes[$p['page_type']]++;
        }
        self::assertSame(10, $jd);
        self::assertSame(10, $case);
        self::assertSame(8, $pageTypes['direct']);
        self::assertSame(8, $pageTypes['quote']);
        self::assertSame(4, $pageTypes['custom']);
    }
}
