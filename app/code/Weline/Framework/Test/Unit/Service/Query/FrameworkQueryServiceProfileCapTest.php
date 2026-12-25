<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Service\Query;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Service\Query\FrameworkQueryService;

/**
 * Regression: unbounded per-request query service profile steps exhausted
 * worker memory at FrameworkQueryService.php (RequestContext::set of the
 * growing profile array) on heavy pages like /en_US/blog_category.
 */
final class FrameworkQueryServiceProfileCapTest extends TestCase
{
    public function testServiceProfileStepsAreCappedPerRequest(): void
    {
        $service = (new \ReflectionClass(FrameworkQueryService::class))->newInstanceWithoutConstructor();
        $record = new \ReflectionMethod(FrameworkQueryService::class, 'recordQueryServiceStep');
        $record->setAccessible(true);
        $max = (new \ReflectionClassConstant(FrameworkQueryService::class, 'SERVICE_PROFILE_MAX_STEPS'))->getValue();

        try {
            for ($i = 0; $i < $max + 300; $i++) {
                $record->invoke($service, 'provider_execute', \microtime(true), ['i' => $i]);
            }
            $profile = RequestContext::get('query_bin.service_profile');
            self::assertIsArray($profile);
            self::assertCount($max, $profile, 'profile steps must never exceed the cap');
            self::assertSame($max + 299, (int)($profile[\count($profile) - 1]['meta']['i'] ?? -1),
                'the newest step must be retained (oldest are dropped)');
        } finally {
            RequestContext::set('query_bin.service_profile', []);
        }
    }
}
