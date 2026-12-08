<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentFlowTemplate;
use Weline\Agent\Service\FlowTemplateService;
use Weline\Agent\Service\OpcFlowTemplateYamlParser;
use Weline\Framework\Manager\ObjectManager;

/**
 * 流程模板种子：将 OPC flow-templates（权威声明式模板）导入为系统级 AgentFlowTemplate。
 *
 * 设计要点：
 * - 用零依赖 OpcFlowTemplateYamlParser 忠实解析 YAML（框架无 symfony/yaml）。
 * - 幂等：按源内容 hash 判断是否变更；system 模板源更新时刷新 template_json/name/version，
 *   存量旧模板（首次导入或 OPC 模板改版后）都会跟上。
 * - 单个模板失败不影响其它；缺文件跳过（OPC 技能未安装）。
 */
class FlowTemplateSeeder
{
    /** OPC 模板目录（相对框架根） */
    private const OPC_TEMPLATE_DIR = 'app/code/Weline/Ai/doc/ai/skills/weline-opc/references/flow-templates';

    /** OPC 模板文件名 → 模板 code（_base 骨架不导入为可选模板，仅作继承基线） */
    private const OPC_TEMPLATES = [
        'marketing-cycle.tpl.yaml' => 'marketing-cycle',
        'site-daily-ops.tpl.yaml' => 'site-daily-ops',
        'weekly-ops.tpl.yaml' => 'weekly-ops',
        'project-run-through.tpl.yaml' => 'project-run-through',
        'product-analysis.tpl.yaml' => 'product-analysis',
        'sentiment-watch.tpl.yaml' => 'sentiment-watch',
    ];

    public function ensure(): void
    {
        $svc = ObjectManager::getInstance(FlowTemplateService::class);
        $parser = new OpcFlowTemplateYamlParser();

        foreach (self::OPC_TEMPLATES as $file => $code) {
            $this->ensureTemplate($svc, $parser, $file, $code);
        }
    }

    private function ensureTemplate(FlowTemplateService $svc, OpcFlowTemplateYamlParser $parser, string $file, string $code): void
    {
        $yamlPath = $this->resolveYamlPath($file);
        if ($yamlPath === null) {
            return;
        }

        $yamlContent = file_get_contents($yamlPath);
        if ($yamlContent === false || trim($yamlContent) === '') {
            return;
        }

        try {
            $parsed = $parser->parse($yamlContent);
            $templateJson = $this->convertOpcTemplate($parsed, $code);
        } catch (\Throwable) {
            return; // 解析失败：跳过本模板，不影响其它
        }
        if (empty($templateJson)) {
            return;
        }

        $sourceHash = hash('sha256', (string) json_encode($templateJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $templateJson['_source_hash'] = $sourceHash;
        $templateJson['_source_file'] = self::OPC_TEMPLATE_DIR . '/' . $file;

        $existing = $svc->getTemplateByCode($code);
        if ($existing) {
            // 已存在：system 模板且源内容变化 → 刷新（用模型直更，绕过 updateTemplate 的 system 保护，
            // 因这是框架从权威源重新播种，不是用户编辑）。
            if ((int) ($existing['is_system'] ?? 0) === 1) {
                $existingHash = $existing['template_json']['_source_hash'] ?? null;
                if ($existingHash !== $sourceHash) {
                    $this->refreshSystemTemplate((int) $existing['template_id'], $templateJson, $code);
                }
            }
            return;
        }

        try {
            $svc->createTemplate([
                'code' => $code,
                'template_json' => $templateJson,
                'layer' => AgentFlowTemplate::LAYER_SYSTEM,
                'owner_org' => 'weline',
                'is_system' => 1,
                'source_opc_tpl' => $templateJson['_source_file'],
            ]);
        } catch (\Throwable) {
            // 单个模板失败不影响其它
        }
    }

    /**
     * 从 OPC 模板目录解析真实文件绝对路径。
     * __DIR__ = .../app/code/Weline/Agent/Setup
     *   1→.../Agent  2→.../Weline  3→.../code  4→.../app  5→框架根
     */
    private function resolveYamlPath(string $file): ?string
    {
        $root = dirname(__DIR__, 5);
        $path = $root . '/' . self::OPC_TEMPLATE_DIR . '/' . $file;
        return is_file($path) ? $path : null;
    }

    /** 刷新已存在的 system 模板（源内容变化时） */
    private function refreshSystemTemplate(int $templateId, array $templateJson, string $code): void
    {
        try {
            $model = ObjectManager::getInstance(AgentFlowTemplate::class);
        } catch (\Throwable) {
            return;
        }
        $model->clearData()->load($templateId)->fetch();
        if (!$model->getId()) {
            return;
        }
        $model->setTemplateJson($templateJson);
        $model->setData(AgentFlowTemplate::schema_fields_NAME, $templateJson['name'] ?? $code);
        $model->setData(AgentFlowTemplate::schema_fields_DESCRIPTION, $templateJson['description'] ?? '');
        $model->setData(AgentFlowTemplate::schema_fields_VERSION, (int) ($model->getData(AgentFlowTemplate::schema_fields_VERSION) ?: 1) + 1);
        $model->setData(AgentFlowTemplate::schema_fields_SOURCE_OPC_TPL, $templateJson['_source_file'] ?? $code);
        $model->save();
    }

    /**
     * OPC 解析结构 → AgentFlowTemplate template_json。
     *
     * 映射：
     * - workflows[] → nodes[]（每个工作流一个 role 节点）+ 串行 edges
     * - roles[] → 规范化 roles（补 code=id|inherits_role，供 instantiate 建角色）
     * - params{} → 取每个参数 default 值（供变量插值/补全）
     * - vars{} → 变量默认值
     * - applies_when{} → 推荐信号（已是结构化数组）
     * - produces/override_points/requires_gaps/governance → 原样保留（未来消费）
     */
    private function convertOpcTemplate(array $tpl, string $code): array
    {
        $title = $this->asString($tpl['title'] ?? null) ?: $code;

        $nodes = [];
        $edges = [];
        $prevKey = null;
        foreach (array_values($this->asList($tpl['workflows'] ?? [])) as $i => $wf) {
            $wf = is_array($wf) ? $wf : [];
            $wfId = $this->asString($wf['id'] ?? null) ?: ('workflow_' . $i);
            $key = 'wf_' . $wfId;
            $nodes[] = [
                'node_key' => $key,
                'node_type' => 'role',
                'label' => $wfId,
                'role_code' => '',
                'prompt_override' => '',
                'output_contract' => '',
                'description' => $this->asString($wf['note'] ?? null) ?: '',
                'flow_ref' => $this->asString($wf['path'] ?? null) ?: '',
                'mode' => $this->asString($wf['mode'] ?? null) ?: 'simulate',
            ];
            if ($prevKey !== null) {
                $edges[] = ['from_node_key' => $prevKey, 'to_node_key' => $key, 'data_type' => 'any'];
            }
            $prevKey = $key;
        }

        if (empty($nodes)) {
            $nodes[] = [
                'node_key' => 'default',
                'node_type' => 'role',
                'label' => $title,
                'role_code' => 'general',
                'prompt_override' => '',
                'output_contract' => '',
            ];
        }

        $roles = [];
        foreach ($this->asList($tpl['roles'] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $rid = $this->asString($r['id'] ?? null) ?: $this->asString($r['inherits_role'] ?? null);
            if ($rid === '') {
                continue;
            }
            $roles[] = [
                'id' => $rid,
                'code' => $this->asString($r['code'] ?? null) ?: $rid,
                'inherits_role' => $this->asString($r['inherits_role'] ?? null) ?: $rid,
                'name' => $this->asString($r['name'] ?? null) ?: $rid,
                'enabled' => $r['enabled'] ?? true,
                'notes' => $this->asString($r['notes'] ?? null) ?: '',
            ];
        }

        $params = [];
        foreach ($this->asMap($tpl['params'] ?? []) as $pk => $pv) {
            $params[$pk] = is_array($pv) ? ($pv['default'] ?? null) : $pv;
        }

        $vars = $this->asMap($tpl['vars'] ?? []);

        return [
            'name' => $title,
            'description' => 'OPC 系统模板: ' . $code . '（tpl_id=' . ($this->asString($tpl['tpl_id'] ?? null) ?: $code) . '）',
            'nodes' => $nodes,
            'edges' => $edges,
            'entry_node_key' => $nodes[0]['node_key'] ?? null,
            'roles' => $roles,
            'vars' => $vars,
            'params' => $params,
            'applies_when' => $this->asMap($tpl['applies_when'] ?? []),
            // —— 保留声明式字段，供未来消费；不影响现有 graph/推荐 ——
            'tpl_id' => $this->asString($tpl['tpl_id'] ?? null) ?: $code,
            'tpl_layer' => $this->asString($tpl['layer'] ?? null) ?: 'system',
            'tpl_inherits' => $tpl['inherits'] ?? null,
            'tpl_version' => $tpl['version'] ?? 1,
            'workflows' => $this->asList($tpl['workflows'] ?? []),
            'produces' => $this->asList($tpl['produces'] ?? []),
            'override_points' => $this->asList($tpl['override_points'] ?? []),
            'requires_gaps' => $this->asList($tpl['requires_gaps'] ?? []),
            'governance' => $this->asMap($tpl['governance'] ?? []),
        ];
    }

    private function asString(mixed $v): string
    {
        return is_scalar($v) ? trim((string) $v) : '';
    }

    /** @return array<int,mixed> */
    private function asList(mixed $v): array
    {
        return is_array($v) ? array_values(array_filter($v, static fn($x) => $x !== null)) : [];
    }

    /** @return array<string,mixed> */
    private function asMap(mixed $v): array
    {
        return is_array($v) ? $v : [];
    }
}
