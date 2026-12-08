<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\FlowTemplateService;

final class FlowTemplateServiceTest extends TestCase
{
    public function testValidateTemplateRequiresNodes(): void
    {
        $svc = new FlowTemplateService();
        $result = $svc->validateTemplate(['name' => 'test']);
        $this->assertFalse($result['valid']);
        $this->assertContains('缺少 nodes 或 nodes 为空', $result['errors']);
    }

    public function testValidateTemplateAcceptsMinimalValid(): void
    {
        $svc = new FlowTemplateService();
        $result = $svc->validateTemplate([
            'name' => '测试流程',
            'nodes' => [['node_key' => 'n1', 'node_type' => 'role', 'role_code' => 'general']],
            'edges' => [],
        ]);
        $this->assertTrue($result['valid']);
        $this->assertSame([], $result['errors']);
    }

    public function testValidateTemplateRejectsDuplicateNodeKeys(): void
    {
        $svc = new FlowTemplateService();
        $result = $svc->validateTemplate([
            'name' => '测试',
            'nodes' => [
                ['node_key' => 'n1', 'node_type' => 'role'],
                ['node_key' => 'n1', 'node_type' => 'role'],
            ],
            'edges' => [],
        ]);
        $this->assertFalse($result['valid']);
        $this->assertNotEmpty($result['errors']);
    }

    public function testValidateTemplateRejectsInvalidNodeType(): void
    {
        $svc = new FlowTemplateService();
        $result = $svc->validateTemplate([
            'name' => '测试',
            'nodes' => [['node_key' => 'n1', 'node_type' => 'invalid']],
            'edges' => [],
        ]);
        $this->assertFalse($result['valid']);
    }

    public function testValidateTemplateChecksVariableReferences(): void
    {
        $svc = new FlowTemplateService();
        $result = $svc->validateTemplate([
            'name' => '测试',
            'nodes' => [
                ['node_key' => 'n1', 'node_type' => 'role', 'prompt_override' => '请处理 {domain}'],
            ],
            'edges' => [],
            'vars' => ['domain' => '{domain}'], // domain 已定义
        ]);
        // domain 在 vars 中定义，应该通过
        $this->assertTrue($result['valid']);
    }

    public function testValidateTemplateRejectsUndefinedVariable(): void
    {
        $svc = new FlowTemplateService();
        $result = $svc->validateTemplate([
            'name' => '测试',
            'nodes' => [
                ['node_key' => 'n1', 'node_type' => 'role', 'prompt_override' => '请处理 {undefined_var}'],
            ],
            'edges' => [],
        ]);
        $this->assertFalse($result['valid']);
        $this->assertNotEmpty($result['errors']);
    }

    public function testListTemplatesReturnsArray(): void
    {
        $svc = new FlowTemplateService();
        // 数据库表可能不存在，listTemplates 应返回空数组而非抛异常
        $result = $svc->listTemplates();
        $this->assertIsArray($result);
    }

    public function testGetTemplateReturnsNullForInvalidId(): void
    {
        $svc = new FlowTemplateService();
        $this->assertNull($svc->getTemplate(0));
        $this->assertNull($svc->getTemplate(-1));
    }

    public function testGetTemplateByCodeReturnsNullForEmpty(): void
    {
        $svc = new FlowTemplateService();
        $this->assertNull($svc->getTemplateByCode(''));
        $this->assertNull($svc->getTemplateByCode('   '));
    }
}
