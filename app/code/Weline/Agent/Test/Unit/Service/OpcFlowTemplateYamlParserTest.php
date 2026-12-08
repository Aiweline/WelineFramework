<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\OpcFlowTemplateYamlParser;

/**
 * OPC 流程模板 YAML 解析器单测：覆盖模板实际用到的结构（嵌套映射/序列/内联集合/引号/注释）。
 */
final class OpcFlowTemplateYamlParserTest extends TestCase
{
    private OpcFlowTemplateYamlParser $parser;

    protected function setUp(): void
    {
        $this->parser = new OpcFlowTemplateYamlParser();
    }

    public function testNestedMapAndSeq(): void
    {
        $yaml = <<<YAML
tpl_id: demo
title: 演示
workflows:
  - id: wf1
    path: references/workflows/demo.yaml
    mode: formal
  - id: wf2
    path: references/workflows/demo2.yaml
roles:
  - id: R_a
    inherits_role: R_a
    notes: 说明
YAML;
        $d = $this->parser->parse($yaml);
        $this->assertSame('demo', $d['tpl_id']);
        $this->assertSame('演示', $d['title']);
        $this->assertCount(2, $d['workflows']);
        $this->assertSame('wf1', $d['workflows'][0]['id']);
        $this->assertSame('references/workflows/demo.yaml', $d['workflows'][0]['path']);
        $this->assertSame('R_a', $d['roles'][0]['id']);
        $this->assertSame('说明', $d['roles'][0]['notes']);
    }

    public function testInlineMapsAndLists(): void
    {
        $yaml = <<<YAML
params:
  mode: {type: enum, values: [simulate, formal], default: simulate}
  slot_set: {type: list, default: [traffic, capture, convert]}
  north_star: {type: string, default: "月询盘数"}
  with_colon: {type: string, default: "0 16 * * 5", note: "周五 16:00"}
YAML;
        $d = $this->parser->parse($yaml);
        $this->assertSame(['type' => 'enum', 'values' => ['simulate', 'formal'], 'default' => 'simulate'], $d['params']['mode']);
        $this->assertSame(['traffic', 'capture', 'convert'], $d['params']['slot_set']['default']);
        $this->assertSame('月询盘数', $d['params']['north_star']['default']);
        $this->assertSame('0 16 * * 5', $d['params']['with_colon']['default']);
        $this->assertSame('周五 16:00', $d['params']['with_colon']['note']);
    }

    public function testInlineListItems(): void
    {
        $yaml = <<<YAML
produces:
  - {path: "{ledger_root}plan.yaml", kind: file, required: true}
  - {path: "{ledger_root}weeks/", kind: dir, required: true}
YAML;
        $d = $this->parser->parse($yaml);
        $this->assertCount(2, $d['produces']);
        $this->assertSame('{ledger_root}plan.yaml', $d['produces'][0]['path']);
        $this->assertTrue($d['produces'][0]['required']);
        $this->assertSame('dir', $d['produces'][1]['kind']);
    }

    public function testCommentsAndQuotedHash(): void
    {
        $yaml = <<<YAML
applies_when:
  business_type: [dtc-ecommerce]      # 注释
  intent: ["含 # 号的字符串", 营销计划]  # 行尾注释
urls:
  - "http://example.com/a#b"
YAML;
        $d = $this->parser->parse($yaml);
        $this->assertSame(['dtc-ecommerce'], $d['applies_when']['business_type']);
        $this->assertSame('含 # 号的字符串', $d['applies_when']['intent'][0]);
        $this->assertSame('http://example.com/a#b', $d['urls'][0]);
    }

    public function testScalarTypes(): void
    {
        $yaml = <<<YAML
a: true
b: false
c: null
d: 90
e: 1.5
f: "123"
g: plain text
YAML;
        $d = $this->parser->parse($yaml);
        $this->assertTrue($d['a']);
        $this->assertFalse($d['b']);
        $this->assertNull($d['c']);
        $this->assertSame(90, $d['d']);
        $this->assertSame(1.5, $d['e']);
        $this->assertSame('123', $d['f']);
        $this->assertSame('plain text', $d['g']);
    }

    public function testNestedAddStepMapInSeq(): void
    {
        $yaml = <<<YAML
override_points:
  - param: north_star
  - add_step: {title: 审核, role: R_obc_pm, after: SD_P2_REVIEW}
YAML;
        $d = $this->parser->parse($yaml);
        $this->assertSame('north_star', $d['override_points'][0]['param']);
        $this->assertSame('SD_P2_REVIEW', $d['override_points'][1]['add_step']['after']);
    }
}
