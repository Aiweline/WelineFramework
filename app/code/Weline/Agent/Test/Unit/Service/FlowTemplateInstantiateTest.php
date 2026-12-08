<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\FlowTemplateVariableResolver;
use Weline\Agent\Service\FlowTemplateService;

final class FlowTemplateInstantiateTest extends TestCase
{
    public function testExtractVariablesFindsPlaceholders(): void
    {
        $resolver = new FlowTemplateVariableResolver();
        $vars = $resolver->extractVariables('你好 {domain}，欢迎来到 {project_name}');
        $this->assertSame(['domain', 'project_name'], $vars);
    }

    public function testExtractVariablesIgnoresNonPlaceholders(): void
    {
        $resolver = new FlowTemplateVariableResolver();
        $vars = $resolver->extractVariables('普通文本 {invalid var} 和 {valid_var}');
        $this->assertSame(['valid_var'], $vars);
    }

    public function testExtractVariablesHandlesEmptyString(): void
    {
        $resolver = new FlowTemplateVariableResolver();
        $this->assertSame([], $resolver->extractVariables(''));
        $this->assertSame([], $resolver->extractVariables('no vars here'));
    }

    public function testResolveVariablesFromContext(): void
    {
        $resolver = new FlowTemplateVariableResolver();
        $result = $resolver->resolve(
            ['domain' => '{domain}', 'project_name' => '{project_name}'],
            ['domain' => 'example.com', 'project_name' => '我的项目']
        );
        $this->assertTrue($result['resolved']);
        $this->assertSame('example.com', $result['values']['domain']);
        $this->assertSame('我的项目', $result['values']['project_name']);
    }

    public function testResolveVariablesReportsMissing(): void
    {
        $resolver = new FlowTemplateVariableResolver();
        $result = $resolver->resolve(
            ['domain' => '{domain}', 'keywords' => '{target_keywords}'],
            ['domain' => 'example.com']
        );
        $this->assertFalse($result['resolved']);
        // keywords 变量值为 {target_keywords}，target_keywords 未在 context 中定义
        // 所以 keywords 被标记为 missing（因为它引用的变量不存在）
        $this->assertContains('keywords', $result['missing']);
    }

    public function testResolveVariablesDetectsCircularReference(): void
    {
        $resolver = new FlowTemplateVariableResolver();
        $result = $resolver->resolve(
            ['a' => '{b}', 'b' => '{a}'],
            []
        );
        $this->assertFalse($result['resolved']);
        $this->assertNotEmpty($result['missing']);
    }

    public function testInstantiateMethodExists(): void
    {
        $svc = new FlowTemplateService();
        $this->assertTrue(method_exists($svc, 'instantiate'));
    }

    public function testResolveFlowVariablesMethodExists(): void
    {
        $svc = new FlowTemplateService();
        $this->assertTrue(method_exists($svc, 'resolveFlowVariables'));
    }
}
