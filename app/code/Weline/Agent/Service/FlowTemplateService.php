<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowTemplate;
use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * 流程模板服务：模板 CRUD、验证、推荐、继承物化
 */
class FlowTemplateService
{
    /** 列出模板（默认只返回 active） */
    public function listTemplates(int $layer = 0, bool $activeOnly = true): array
    {
        try {
            $model = ObjectManager::getInstance(AgentFlowTemplate::class);
        } catch (\Throwable) {
            return [];
        }

        try {
            $query = clone $model;
            $query->reset()->clearQuery();

            if ($activeOnly) {
                $query->where(AgentFlowTemplate::schema_fields_STATUS, AgentFlowTemplate::STATUS_ACTIVE);
            }
            if ($layer > 0) {
                $layerMap = [1 => 'system', 2 => 'org', 3 => 'project'];
                if (isset($layerMap[$layer])) {
                    $query->where(AgentFlowTemplate::schema_fields_LAYER, $layerMap[$layer]);
                }
            }

            $rows = $query->limit(200)->select()->fetchArray();
            if (!is_array($rows)) {
                return [];
            }

            return array_map(fn($row) => $this->rowToArray($row), $rows);
        } catch (\Throwable) {
            // 数据库表不存在或查询失败时返回空数组
            return [];
        }
    }

    /** 获取模板详情 */
    public function getTemplate(int $templateId): ?array
    {
        if ($templateId <= 0) {
            return null;
        }
        try {
            $model = ObjectManager::getInstance(AgentFlowTemplate::class);
        } catch (\Throwable) {
            return null;
        }
        $model->clearData()->load($templateId)->fetch();
        if (!$model->getId()) {
            return null;
        }
        return $this->rowToArray($model->getData());
    }

    /** 按 code 获取模板 */
    public function getTemplateByCode(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        try {
            $model = ObjectManager::getInstance(AgentFlowTemplate::class);
        } catch (\Throwable) {
            return null;
        }
        $rows = (clone $model)->reset()->clearQuery()
            ->where(AgentFlowTemplate::schema_fields_CODE, $code)
            ->limit(1)->select()->fetchArray();
        $row = is_array($rows[0] ?? null) ? $rows[0] : null;
        return $row ? $this->rowToArray($row) : null;
    }

    /** 验证模板 JSON 结构 */
    public function validateTemplate(array $json): array
    {
        $errors = [];

        if (empty($json['name'])) {
            $errors[] = '缺少 name';
        }

        $nodes = $json['nodes'] ?? [];
        if (!is_array($nodes) || count($nodes) === 0) {
            $errors[] = '缺少 nodes 或 nodes 为空';
        } else {
            $keys = [];
            foreach ($nodes as $i => $node) {
                $key = $node['node_key'] ?? '';
                if ($key === '') {
                    $errors[] = "节点 #{$i} 缺少 node_key";
                    continue;
                }
                if (isset($keys[$key])) {
                    $errors[] = "节点 key 重复: {$key}";
                }
                $keys[$key] = true;

                $type = $node['node_type'] ?? 'role';
                if (!in_array($type, ['role', 'flow'], true)) {
                    $errors[] = "节点 {$key} 的 node_type 非法: {$type}";
                }

                // 变量引用检查：prompt_override/output_contract 中的 {var} 必须在 vars 或 params 中定义
                $this->checkVariablesInNode($node, $json, $errors);
            }
        }

        // edges 校验：from/to 必须指向已存在节点
        $edges = $json['edges'] ?? [];
        if (is_array($edges)) {
            $nodeKeys = array_column($nodes, 'node_key');
            foreach ($edges as $i => $edge) {
                $from = $edge['from_node_key'] ?? '';
                $to = $edge['to_node_key'] ?? '';
                if ($from !== '' && !in_array($from, $nodeKeys, true)) {
                    $errors[] = "边 #{$i} 的 from_node_key 不存在: {$from}";
                }
                if ($to !== '' && !in_array($to, $nodeKeys, true)) {
                    $errors[] = "边 #{$i} 的 to_node_key 不存在: {$to}";
                }
            }
        }

        return [
            'valid' => count($errors) === 0,
            'errors' => $errors,
        ];
    }

    /** 创建模板 */
    public function createTemplate(array $data): int
    {
        $json = $data['template_json'] ?? [];
        $validation = $this->validateTemplate($json);
        if (!$validation['valid']) {
            throw new \InvalidArgumentException('模板验证失败: ' . implode('; ', $validation['errors']));
        }

        try {
            $model = ObjectManager::getInstance(AgentFlowTemplate::class);
        } catch (\Throwable $e) {
            throw new \RuntimeException('模板模型不可用: ' . $e->getMessage());
        }

        $model->clearData();
        $model->setData(AgentFlowTemplate::schema_fields_CODE, $data['code'] ?? $this->generateCode($json['name'] ?? 'tpl'));
        $model->setData(AgentFlowTemplate::schema_fields_NAME, $json['name'] ?? '未命名模板');
        $model->setData(AgentFlowTemplate::schema_fields_DESCRIPTION, $json['description'] ?? '');
        $model->setTemplateJson($json);
        $model->setData(AgentFlowTemplate::schema_fields_LAYER, $data['layer'] ?? AgentFlowTemplate::LAYER_SYSTEM);
        $model->setData(AgentFlowTemplate::schema_fields_OWNER_ORG, $data['owner_org'] ?? 'weline');
        $model->setData(AgentFlowTemplate::schema_fields_VERSION, $data['version'] ?? 1);
        $model->setData(AgentFlowTemplate::schema_fields_STATUS, $data['status'] ?? AgentFlowTemplate::STATUS_ACTIVE);
        $model->setData(AgentFlowTemplate::schema_fields_IS_SYSTEM, $data['is_system'] ?? 0);
        $model->setData(AgentFlowTemplate::schema_fields_SOURCE_OPC_TPL, $data['source_opc_tpl'] ?? null);
        $model->save();

        return (int) $model->getId();
    }

    /** 更新模板（system 模板禁止） */
    public function updateTemplate(int $templateId, array $data): bool
    {
        $tpl = $this->getTemplate($templateId);
        if (!$tpl) {
            return false;
        }
        if ($tpl['is_system']) {
            throw new \RuntimeException('系统模板禁止修改');
        }

        try {
            $model = ObjectManager::getInstance(AgentFlowTemplate::class);
        } catch (\Throwable) {
            return false;
        }
        $model->clearData()->load($templateId)->fetch();
        if (!$model->getId()) {
            return false;
        }

        if (isset($data['template_json'])) {
            $validation = $this->validateTemplate($data['template_json']);
            if (!$validation['valid']) {
                throw new \InvalidArgumentException('模板验证失败: ' . implode('; ', $validation['errors']));
            }
            $model->setTemplateJson($data['template_json']);
        }
        if (isset($data['name'])) {
            $model->setData(AgentFlowTemplate::schema_fields_NAME, $data['name']);
        }
        if (isset($data['description'])) {
            $model->setData(AgentFlowTemplate::schema_fields_DESCRIPTION, $data['description']);
        }
        if (isset($data['status'])) {
            $model->setData(AgentFlowTemplate::schema_fields_STATUS, $data['status']);
        }
        if (isset($data['version'])) {
            $model->setData(AgentFlowTemplate::schema_fields_VERSION, (int) $data['version']);
        }

        $model->save();
        return true;
    }

    /** 删除模板（system 模板禁止） */
    public function deleteTemplate(int $templateId): bool
    {
        $tpl = $this->getTemplate($templateId);
        if (!$tpl) {
            return false;
        }
        if ($tpl['is_system']) {
            throw new \RuntimeException('系统模板禁止删除');
        }

        try {
            $model = ObjectManager::getInstance(AgentFlowTemplate::class);
        } catch (\Throwable) {
            return false;
        }
        $model->clearData()->load($templateId)->fetch();
        if (!$model->getId()) {
            return false;
        }
        $model->delete();
        return true;
    }

    /** 检查节点中的变量引用是否已定义 */
    private function checkVariablesInNode(array $node, array $templateJson, array &$errors): void
    {
        $definedVars = array_merge(
            array_keys($templateJson['vars'] ?? []),
            array_keys($templateJson['params'] ?? [])
        );

        $fields = ['prompt_override', 'output_contract', 'description'];
        foreach ($fields as $field) {
            $text = $node[$field] ?? '';
            if (!is_string($text) || $text === '') {
                continue;
            }
            preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_.-]*)\}/', $text, $matches);
            foreach ($matches[1] as $varName) {
                if (!in_array($varName, $definedVars, true)) {
                    $errors[] = "节点 {$node['node_key']} 的 {$field} 引用了未定义变量: {{$varName}}";
                }
            }
        }
    }

    /** 生成模板 code */
    private function generateCode(string $name): string
    {
        $code = preg_replace('/[^a-z0-9]+/', '-', strtolower($name));
        $code = trim($code, '-');
        return $code !== '' ? $code : 'tpl-' . time();
    }

    /** 数据行转数组 */
    private function rowToArray(array $row): array
    {
        $templateJson = $row[AgentFlowTemplate::schema_fields_TEMPLATE_JSON] ?? '{}';
        if (is_string($templateJson)) {
            $decoded = json_decode($templateJson, true);
            $row[AgentFlowTemplate::schema_fields_TEMPLATE_JSON] = is_array($decoded) ? $decoded : [];
        }
        return $row;
    }

    /**
     * 推荐模板：按上下文信号打分，返回 top-N
     *
     * @param array<string,mixed> $context {business_type, money_model, has_authorization, requires_data, intent, project_id}
     * @return array<int,array{template_id:int,code:string,name:string,score:int,why:string,gaps:array<string>,fit:string}>
     */
    public function recommendTemplates(array $context, int $limit = 3): array
    {
        $templates = $this->listTemplates(0, true); // 全部 active
        if (empty($templates)) {
            return [];
        }

        $scored = [];
        foreach ($templates as $tpl) {
            $json = $tpl['template_json'] ?? [];
            $appliesWhen = $this->normalizeAppliesWhen($json['applies_when'] ?? []);
            $score = 0;
            $why = [];

            // business_type 匹配
            $businessType = $context['business_type'] ?? '';
            if ($businessType !== '' && in_array($businessType, $appliesWhen['business_type'] ?? [], true)) {
                $score += 30;
                $why[] = "业务类型匹配: {$businessType}";
            }

            // money_model 匹配
            $moneyModel = $context['money_model'] ?? '';
            if ($moneyModel !== '' && in_array($moneyModel, $appliesWhen['money_model'] ?? [], true)) {
                $score += 25;
                $why[] = "钱模型匹配: {$moneyModel}";
            }

            // intent 关键词匹配（部分匹配）
            $intent = $context['intent'] ?? '';
            if ($intent !== '') {
                foreach ($appliesWhen['intent'] ?? [] as $keyword) {
                    if (mb_strpos($intent, $keyword) !== false) {
                        $score += 20;
                        $why[] = "意图关键词命中: {$keyword}";
                        break;
                    }
                }
            }

            // has_authorization 匹配
            $auth = $context['has_authorization'] ?? [];
            if (is_array($auth)) {
                foreach ($auth as $a) {
                    if (in_array($a, $appliesWhen['has_authorization'] ?? [], true)) {
                        $score += 15;
                        $why[] = "授权匹配: {$a}";
                        break;
                    }
                }
            }

            // requires_data 缺口检查（缺数据降权）
            $requiresData = $appliesWhen['requires_data'] ?? [];
            $contextData = $context['available_data'] ?? [];
            if (!is_array($contextData)) {
                $contextData = [];
            }
            $missingData = array_diff($requiresData, $contextData);
            if (!empty($missingData)) {
                $score -= count($missingData) * 10;
                $why[] = '缺数据: ' . implode(',', $missingData);
            }

            // system 模板基础分
            if (($tpl['layer'] ?? '') === 'system') {
                $score += 5;
            }

            if ($score <= 0) {
                continue; // 无匹配信号的模板不推荐
            }

            $fit = 'simulate'; // 默认模拟
            if (empty($missingData) && !empty($requiresData)) {
                $fit = 'formal_if_authorized';
            }

            $scored[] = [
                'template_id' => (int) $tpl['template_id'],
                'code' => $tpl['code'],
                'name' => $tpl['name'],
                'score' => $score,
                'why' => implode('; ', $why),
                'gaps' => array_values($missingData),
                'fit' => $fit,
                'template_json' => $json, // 内部用，不返回前端
            ];
        }

        // 按 score 降序，取 top-N
        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
        $top = array_slice($scored, 0, $limit);

        // 移除 template_json（内部字段）
        return array_map(function ($item) {
            unset($item['template_json']);
            return $item;
        }, $top);
    }

    /**
     * 归一化 applies_when：OPC YAML 提取的值是 "[a, b, c]" 字符串格式，
     * 需要解析为真正的数组供 in_array/array_diff 使用。
     *
     * @param array<string,mixed> $appliesWhen
     * @return array<string,array<int,string>>
     */
    private function normalizeAppliesWhen(array $appliesWhen): array
    {
        $normalized = [];
        foreach ($appliesWhen as $key => $value) {
            if (is_array($value)) {
                $normalized[$key] = $value;
                continue;
            }
            if (!is_string($value)) {
                $normalized[$key] = [];
                continue;
            }
            // "[a, b, c]" → ['a','b','c']；"a,b,c" → ['a','b','c']
            $trimmed = trim($value);
            if (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')) {
                $trimmed = substr($trimmed, 1, -1);
            }
            // 去掉行内注释（# 后内容）
            $trimmed = preg_replace('/#.*$/', '', $trimmed);
            $items = array_map('trim', explode(',', $trimmed));
            $normalized[$key] = array_values(array_filter($items, fn($v) => $v !== '' && $v !== ' '));
        }
        return $normalized;
    }

    /**
     * 继承模板生成用户流程
     *
     * @param int $templateId 模板ID
     * @param array<string,mixed> $options {
     *   project_id: int,
     *   name: string,
     *   user_vars: array<string,mixed>,  // 用户手动填写的变量
     *   context: array<string,mixed>,    // 自动上下文（project/domain 等）
     *   mode: string                     // simulate|formal
     * }
     * @return array{flow_id:int,unresolved_vars:string[],created_roles:int[],warnings:string[]}
     */
    public function instantiate(int $templateId, array $options): array
    {
        $tpl = $this->getTemplate($templateId);
        if (!$tpl) {
            throw new \InvalidArgumentException("模板不存在: {$templateId}");
        }

        $json = $tpl['template_json'];
        $projectId = (int) ($options['project_id'] ?? 0);
        $flowName = $options['name'] ?? ($json['name'] ?? '未命名流程');
        $userVars = $options['user_vars'] ?? [];
        $context = array_merge($options['context'] ?? [], $userVars);

        // 1. 解析变量
        $resolver = new FlowTemplateVariableResolver();
        $varsDef = $json['vars'] ?? [];
        $paramsDef = $json['params'] ?? [];

        // params 默认值合并
        $allVars = array_merge($paramsDef, $varsDef);
        $resolved = $resolver->resolve($allVars, $context);

        // 2. 构建 graph_json（模板 nodes/edges → AgentFlow graph）
        $graph = $this->buildGraphFromTemplate($json, $resolved['values']);

        // 3. 检查未解析变量：graph 占位符 + 模板声明 vars/params 中仍缺值的键。
        //    OPC 种子模板的 {var} 定义在 vars/params 段、不进节点 prompt——只扫 graph
        //    会漏掉全部声明变量，has_unresolved_vars 恒 0、变量向导永不弹出。
        $unresolvedVars = $this->unresolvedVarsFor($graph, $resolved['values'], $allVars);

        // 4. 创建 AgentFlow（草稿态）
        $flow = $this->createFlowFromTemplate($projectId, $flowName, $graph, $templateId, $tpl['version'], $resolved['values'], !empty($unresolvedVars));

        // 5. 按需创建角色（模板 roles[] 声明的角色）
        $createdRoles = $this->ensureRolesFromTemplate($json['roles'] ?? [], $projectId);

        // 6. 更新 graph 中的 role_id（角色创建后回填）
        if (!empty($createdRoles)) {
            $this->updateGraphRoleIds($flow, $createdRoles);
        }

        return [
            'flow_id' => (int) $flow->getId(),
            'unresolved_vars' => $unresolvedVars,
            'created_roles' => $createdRoles,
            'warnings' => $resolved['missing'] ?? [],
        ];
    }

    /** 从模板 JSON 构建 AgentFlow graph */
    private function buildGraphFromTemplate(array $templateJson, array $resolvedVars): array
    {
        $nodes = [];
        $edges = [];

        foreach ($templateJson['nodes'] ?? [] as $node) {
            $graphNode = [
                'node_key' => $node['node_key'] ?? '',
                'node_type' => $node['node_type'] ?? 'role',
                'label' => $node['label'] ?? $node['node_key'] ?? '',
                'role_id' => 0, // 后续回填
                'role_code' => $node['role_code'] ?? '', // 模板用 role_code，物化后转 role_id
                'flow_id' => 0,
                'agent_code' => $node['agent_code'] ?? '',
                'model_code' => $node['model_code'] ?? '',
                'prompt_override' => $this->interpolateVars($node['prompt_override'] ?? '', $resolvedVars),
                'output_contract' => $this->interpolateVars($node['output_contract'] ?? '', $resolvedVars),
                'description' => $this->interpolateVars($node['description'] ?? '', $resolvedVars),
            ];
            $nodes[] = $graphNode;
        }

        foreach ($templateJson['edges'] ?? [] as $edge) {
            $edges[] = [
                'from_node_key' => $edge['from_node_key'] ?? '',
                'to_node_key' => $edge['to_node_key'] ?? '',
                'data_type' => $edge['data_type'] ?? 'any',
            ];
        }

        return [
            'nodes' => $nodes,
            'edges' => $edges,
            'entry_node_key' => $templateJson['entry_node_key'] ?? ($nodes[0]['node_key'] ?? null),
        ];
    }

    /** 字符串变量插值 */
    private function interpolateVars(string $text, array $vars): string
    {
        if ($text === '' || empty($vars)) {
            return $text;
        }
        return preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_.-]*)\}/',
            function ($m) use ($vars) {
                $key = $m[1];
                return isset($vars[$key]) ? (string) $vars[$key] : $m[0];
            },
            $text
        );
    }

    /** 创建 AgentFlow 实例 */
    private function createFlowFromTemplate(int $projectId, string $name, array $graph, int $templateId, int $templateVersion, array $vars, bool $hasUnresolved): AgentFlow
    {
        try {
            $flow = ObjectManager::getInstance(AgentFlow::class);
        } catch (\Throwable $e) {
            throw new \RuntimeException('流程模型不可用: ' . $e->getMessage());
        }

        $flow->clearData();
        $flow->setData(AgentFlow::schema_fields_PROJECT_ID, $projectId);
        $flow->setData(AgentFlow::schema_fields_NAME, $name);
        $flow->setData(AgentFlow::schema_fields_DESCRIPTION, '继承自模板 #' . $templateId);
        $flow->setGraph($graph);
        $flow->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_DRAFT);
        $flow->setData(AgentFlow::schema_fields_VERSION, 1);
        $flow->setData(AgentFlow::schema_fields_SOURCE_TEMPLATE_ID, $templateId);
        $flow->setData(AgentFlow::schema_fields_TEMPLATE_VERSION, $templateVersion);
        $flow->setVarsJson($vars);
        $flow->setHasUnresolvedVars($hasUnresolved);
        $flow->setData(AgentFlow::schema_fields_INHERITED_AT, time());
        $flow->save();

        return $flow;
    }

    /** 按需创建角色 */
    private function ensureRolesFromTemplate(array $rolesDef, int $projectId): array
    {
        $created = [];
        if (empty($rolesDef)) {
            return $created;
        }

        try {
            $roleModel = ObjectManager::getInstance(AgentRole::class);
        } catch (\Throwable) {
            return $created;
        }

        foreach ($rolesDef as $roleDef) {
            $code = $roleDef['code'] ?? $roleDef['inherits_role'] ?? '';
            if ($code === '') {
                continue;
            }

            // 检查是否已存在（全局或项目级）
            $existing = (clone $roleModel)->reset()->clearQuery()
                ->where(AgentRole::schema_fields_CODE, $code)
                ->where(AgentRole::schema_fields_PROJECT_ID, $projectId)
                ->limit(1)->select()->fetchArray();

            if (!empty($existing)) {
                $created[$code] = (int) ($existing[0][AgentRole::schema_fields_ROLE_ID] ?? 0);
                continue;
            }

            // 不存在则创建（从 role-tree 或默认模板）
            $newRole = clone $roleModel;
            $newRole->clearData();
            $newRole->setData(AgentRole::schema_fields_CODE, $code);
            $newRole->setData(AgentRole::schema_fields_NAME, $roleDef['name'] ?? $code);
            $newRole->setData(AgentRole::schema_fields_SYSTEM_PROMPT, $roleDef['prompt'] ?? '');
            $newRole->setData(AgentRole::schema_fields_SKILLS, json_encode($roleDef['skills'] ?? [], JSON_UNESCAPED_UNICODE));
            $newRole->setData(AgentRole::schema_fields_PERMISSIONS, json_encode($roleDef['permissions'] ?? [], JSON_UNESCAPED_UNICODE));
            $newRole->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
            $newRole->setData(AgentRole::schema_fields_PROJECT_ID, $projectId);
            $newRole->setData(AgentRole::schema_fields_IS_SYSTEM, 0);
            $newRole->save();

            $created[$code] = (int) $newRole->getId();
        }

        return $created;
    }

    /** 更新 graph 中的 role_id（角色创建后回填） */
    private function updateGraphRoleIds(AgentFlow $flow, array $roleCodeToId): void
    {
        $graph = $flow->getGraph();
        $nodes = $graph['nodes'] ?? [];
        $changed = false;

        foreach ($nodes as &$node) {
            $roleCode = $node['role_code'] ?? '';
            if ($roleCode !== '' && isset($roleCodeToId[$roleCode])) {
                $node['role_id'] = $roleCodeToId[$roleCode];
                unset($node['role_code']); // 清理临时字段
                $changed = true;
            }
        }

        if ($changed) {
            $graph['nodes'] = $nodes;
            $flow->setGraph($graph);
            $flow->save();
        }
    }

    /**
     * 补全流程变量（用户填写后调用）
     *
     * @param int $flowId 流程ID
     * @param array<string,mixed> $userVars 用户填写的变量
     * @return array{resolved:bool,missing:string[],flow_id:int}
     */
    public function resolveFlowVariables(int $flowId, array $userVars): array
    {
        $flow = ObjectManager::getInstance(AgentFlow::class);
        $flow->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            throw new \InvalidArgumentException("流程不存在: {$flowId}");
        }

        // 合并现有变量 + 新变量
        $existingVars = $flow->getVarsJson();
        $mergedVars = array_merge($existingVars, $userVars);

        // vars_json 内的字符串值也做插值：opc_root={local_path}/opc 这类派生变量
        // 在 local_path 补全后必须展开，否则永远残留 {local_path} 字面量。
        foreach ($mergedVars as $k => $v) {
            if (is_string($v) && $v !== '') {
                $mergedVars[$k] = $this->interpolateVars($v, $mergedVars);
            }
        }

        // 用合并后的变量重新插值 graph 中的 prompt_override/output_contract/description
        $graph = $flow->getGraph();
        foreach ($graph['nodes'] ?? [] as $ni => $node) {
            foreach (['prompt_override', 'output_contract', 'description', 'label'] as $field) {
                if (!empty($node[$field]) && is_string($node[$field])) {
                    $graph['nodes'][$ni][$field] = $this->interpolateVars($node[$field], $mergedVars);
                }
            }
        }

        // 未解析变量 = graph 占位符 ∪ 模板声明 vars/params 中仍缺值的键
        $resolver = new FlowTemplateVariableResolver();
        $unresolved = $this->unresolvedVarsFor($graph, $mergedVars, $this->declaredVarsForFlow($flow));

        // 更新 flow
        $flow->setGraph($graph);
        $flow->setVarsJson($mergedVars);
        $flow->setHasUnresolvedVars(!empty($unresolved));
        $flow->save();

        return [
            'resolved' => empty($unresolved),
            'missing' => $unresolved,
            'flow_id' => $flowId,
        ];
    }

    /**
     * 计算未解析变量清单：graph 文本占位符 ∪ 声明变量中仍缺值的键。
     * 声明变量判定：values 中无该键、值为空串、或字符串值仍含 {var} 占位符。
     *
     * @param array<string,mixed> $graph
     * @param array<string,mixed> $values 已解析/已合并的变量值
     * @param array<string,mixed> $declaredVars 模板声明的 vars+params（key=>def）
     * @return string[]
     */
    private function unresolvedVarsFor(array $graph, array $values, array $declaredVars): array
    {
        $resolver = new FlowTemplateVariableResolver();
        $unresolved = $resolver->scanGraphForUnresolvedVars($graph, $values);

        foreach (array_keys($declaredVars) as $key) {
            if ($this->isVarResolved($values[$key] ?? null)) {
                continue;
            }
            $unresolved[] = $key;
        }

        return array_values(array_unique($unresolved));
    }

    /** 单个变量值是否已落实：存在、非空串、字符串内不再含 {var} 占位符 */
    private function isVarResolved(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_string($value)) {
            if (trim($value) === '') {
                return false;
            }
            return !preg_match('/\{[a-zA-Z_][a-zA-Z0-9_.-]*\}/', $value);
        }
        return true;
    }

    /**
     * 取某 flow 的模板声明变量（vars+params 键）。非模板实例或模板已删返回 []。
     *
     * @return array<string,mixed>
     */
    private function declaredVarsForFlow(AgentFlow $flow): array
    {
        $tplId = (int) $flow->getData(AgentFlow::schema_fields_SOURCE_TEMPLATE_ID);
        if ($tplId <= 0) {
            return [];
        }
        $tpl = $this->getTemplate($tplId);
        if (!$tpl) {
            return [];
        }
        $json = $tpl['template_json'] ?? [];
        return array_merge($json['params'] ?? [], $json['vars'] ?? []);
    }

    /**
     * 供 controller/前端取某 flow 当前未解析变量名单（与 resolveFlowVariables 同口径）。
     *
     * @return string[]
     */
    public function unresolvedVarsForFlow(AgentFlow $flow): array
    {
        // 先对 vars_json 做一轮插值，让 opc_root={local_path}/opc 在 local_path
        // 已有值时报已展开再判定，避免误报。
        $mergedVars = $flow->getVarsJson();
        foreach ($mergedVars as $k => $v) {
            if (is_string($v) && $v !== '') {
                $mergedVars[$k] = $this->interpolateVars($v, $mergedVars);
            }
        }
        return $this->unresolvedVarsFor($flow->getGraph(), $mergedVars, $this->declaredVarsForFlow($flow));
    }
}
