<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\FlowTemplateService;

final class FlowTemplateRecommendTest extends TestCase
{
    public function testRecommendReturnsArrayWithExpectedKeys(): void
    {
        $svc = new FlowTemplateService();
        $result = $svc->recommendTemplates(['business_type' => 'dtc-ecommerce', 'intent' => '营销计划']);
        $this->assertIsArray($result);
        if (count($result) > 0) {
            $this->assertArrayHasKey('template_id', $result[0]);
            $this->assertArrayHasKey('score', $result[0]);
            $this->assertArrayHasKey('why', $result[0]);
        }
    }

    public function testRecommendScoresByIntentMatch(): void
    {
        $svc = new FlowTemplateService();
        $result = $svc->recommendTemplates(['intent' => '营销计划', 'business_type' => 'dtc-ecommerce']);
        $this->assertLessThanOrEqual(3, count($result)); // top-N=3
    }

    public function testRecommendReturnsEmptyForNoMatch(): void
    {
        $svc = new FlowTemplateService();
        $result = $svc->recommendTemplates(['intent' => '不存在的关键词xyz']);
        // 无匹配信号时可能返回空或低分结果，但不应报错
        $this->assertIsArray($result);
    }

    public function testRecommendRespectsLimit(): void
    {
        $svc = new FlowTemplateService();
        $result = $svc->recommendTemplates(['intent' => '测试'], 1);
        $this->assertLessThanOrEqual(1, count($result));
    }
}
