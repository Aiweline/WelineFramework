<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Model\AgentFlowTemplate;

final class AgentFlowTemplateTest extends TestCase
{
    public function testModelConstantsAndTable(): void
    {
        $this->assertSame('weline_agent_flow_template', AgentFlowTemplate::schema_table);
        $this->assertSame('template_id', AgentFlowTemplate::schema_primary_key);
        $this->assertSame('code', AgentFlowTemplate::schema_fields_CODE);
        $this->assertSame('template_json', AgentFlowTemplate::schema_fields_TEMPLATE_JSON);
    }

    public function testGetTemplateJsonDecodesArray(): void
    {
        $model = new AgentFlowTemplate();
        $model->setData(AgentFlowTemplate::schema_fields_TEMPLATE_JSON, json_encode(['nodes' => []]));
        $this->assertSame(['nodes' => []], $model->getTemplateJson());
    }

    public function testGetTemplateJsonReturnsEmptyOnInvalidJson(): void
    {
        $model = new AgentFlowTemplate();
        $model->setData(AgentFlowTemplate::schema_fields_TEMPLATE_JSON, 'invalid{json');
        $this->assertSame([], $model->getTemplateJson());
    }

    public function testIsSystemFlag(): void
    {
        $model = new AgentFlowTemplate();
        $model->setData(AgentFlowTemplate::schema_fields_IS_SYSTEM, 1);
        $this->assertTrue($model->isSystem());

        $model->setData(AgentFlowTemplate::schema_fields_IS_SYSTEM, 0);
        $this->assertFalse($model->isSystem());
    }

    public function testIsActiveFlag(): void
    {
        $model = new AgentFlowTemplate();
        $model->setData(AgentFlowTemplate::schema_fields_STATUS, AgentFlowTemplate::STATUS_ACTIVE);
        $this->assertTrue($model->isActive());

        $model->setData(AgentFlowTemplate::schema_fields_STATUS, AgentFlowTemplate::STATUS_DISABLED);
        $this->assertFalse($model->isActive());
    }
}
