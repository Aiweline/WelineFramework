<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Model\AgentFlow;

final class AgentFlowTemplateLinkTest extends TestCase
{
    public function testNewFieldsExist(): void
    {
        $this->assertSame('source_template_id', AgentFlow::schema_fields_SOURCE_TEMPLATE_ID);
        $this->assertSame('has_unresolved_vars', AgentFlow::schema_fields_HAS_UNRESOLVED_VARS);
        $this->assertSame('vars_json', AgentFlow::schema_fields_VARS_JSON);
    }

    public function testGetVarsJsonDecodesArray(): void
    {
        $flow = new AgentFlow();
        $flow->setData(AgentFlow::schema_fields_VARS_JSON, json_encode(['domain' => 'example.com']));
        $this->assertSame(['domain' => 'example.com'], $flow->getVarsJson());
    }

    public function testGetVarsJsonReturnsEmptyOnInvalidJson(): void
    {
        $flow = new AgentFlow();
        $flow->setData(AgentFlow::schema_fields_VARS_JSON, 'invalid{json');
        $this->assertSame([], $flow->getVarsJson());
    }

    public function testHasUnresolvedVarsFlag(): void
    {
        $flow = new AgentFlow();
        $flow->setData(AgentFlow::schema_fields_HAS_UNRESOLVED_VARS, 1);
        $this->assertTrue($flow->hasUnresolvedVars());

        $flow->setData(AgentFlow::schema_fields_HAS_UNRESOLVED_VARS, 0);
        $this->assertFalse($flow->hasUnresolvedVars());
    }

    public function testSetVarsJsonEncodes(): void
    {
        $flow = new AgentFlow();
        $flow->setVarsJson(['domain' => 'example.com']);
        $this->assertSame('{"domain":"example.com"}', $flow->getData(AgentFlow::schema_fields_VARS_JSON));
    }
}
