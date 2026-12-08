<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Controller\Api\V1;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Controller\Api\V1\FlowTemplate;

final class FlowTemplateTest extends TestCase
{
    public function testControllerHasRequiredMethods(): void
    {
        $methods = get_class_methods(FlowTemplate::class);
        $this->assertContains('getList', $methods);
        $this->assertContains('getGet', $methods);
        $this->assertContains('postRecommend', $methods);
        $this->assertContains('postInstantiate', $methods);
        $this->assertContains('postResolveVars', $methods);
        $this->assertContains('postSave', $methods);
        $this->assertContains('postDelete', $methods);
    }

    public function testControllerExtendsFrontendController(): void
    {
        $this->assertTrue(is_subclass_of(FlowTemplate::class, \Weline\Framework\App\Controller\FrontendController::class));
    }
}
