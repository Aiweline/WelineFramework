<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentRole;
use Weline\Ai\Model\AiModel;
use Weline\Framework\Manager\ObjectManager;

/**
 * 目录范式智能体加载器（P3 核心）
 *
 * 约定：任意模块下 `agents/<code>/` 目录即一个智能体——
 *   agents/<code>/agent.md      人设/系统提示词（必需）
 *   agents/<code>/agent.json    配置：name/description/icon/model_id|model/skills[]/plugins[]/work_mode/exec_tier
 *   agents/<code>/extends/*.md  文档驱动流程（按需检索：入 agent 命名空间 RAG，回合按相关性注入）
 *   agents/<code>/knowledge/*   知识文件（同上自动入 RAG）
 *   agents/<code>/Agent.php     可选重型逻辑：类 <code>DirAgent 需实现 boot():void 静态方法，
 *                               在同步后被引导一次（可挂 AgentEventBus 订阅干预事件）
 *
 * sync() 幂等：角色按 code upsert；RAG 以文件内容 hash 为 sopKey，内容变化才重写。
 * 零 seeder 零 SQL——放目录即得智能体。
 */
class DirAgentLoader
{
    /** @var array<string,bool> 进程内已引导的 Agent.php */
    private static array $booted = [];

    /**
     * 扫描并同步全部模块的目录智能体。
     * @return array{agents:array<int,array{code:string,role_id:int,docs:int,knowledge:int,created:bool}>,errors:array<string,string>}
     */
    public function sync(?string $baseDir = null): array
    {
        $base = $baseDir ?: (defined('BP') ? BP . '/app/code' : dirname(__DIR__, 3));
        $report = ['agents' => [], 'errors' => []];

        foreach (glob($base . '/*/*/agents/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $code = basename($dir);
            try {
                $r = $this->syncOne($dir, $code);
                $report['agents'][] = $r;
            } catch (\Throwable $e) {
                $report['errors'][$code] = $e->getMessage();
            }
        }
        return $report;
    }

    /** 同步单个目录智能体 */
    public function syncOne(string $dir, string $code): array
    {
        $agentMd = $dir . '/agent.md';
        if (!is_file($agentMd)) {
            throw new \RuntimeException('缺少 agent.md');
        }
        $persona = trim((string)file_get_contents($agentMd));
        if ($persona === '') {
            throw new \RuntimeException('agent.md 为空');
        }
        $cfg = [];
        if (is_file($dir . '/agent.json')) {
            $cfg = json_decode((string)file_get_contents($dir . '/agent.json'), true) ?: [];
        }

        $payload = [
            'code' => $code,
            'name' => trim((string)($cfg['name'] ?? $code)) ?: $code,
            'system_prompt' => $persona,
            'description' => (string)($cfg['description'] ?? ''),
            'icon' => (string)($cfg['icon'] ?? 'mdi-robot'),
            'skills' => array_values(array_filter((array)($cfg['skills'] ?? []), 'is_string')),
            'plugins' => array_values(array_filter((array)($cfg['plugins'] ?? []), 'is_string')),
            'agent_code' => 'dir:' . $code,
            'status' => (string)($cfg['status'] ?? AgentRole::STATUS_ENABLED),
        ];
        $modelId = $this->resolveModelId($cfg);
        if ($modelId > 0) {
            $payload['model_id'] = $modelId;
        }
        if (!empty($cfg['work_mode'])) {
            $payload['work_mode'] = (string)$cfg['work_mode'];
        }
        if (!empty($cfg['exec_tier'])) {
            $payload['exec_tier'] = (string)$cfg['exec_tier'];
        }

        // 幂等 upsert：按 code 找既有角色传 id（saveRole 拒绝跨 id 重复 code）
        $existing = ObjectManager::getInstance(AgentRole::class)->reset()
            ->where(AgentRole::schema_fields_CODE, $code)
            ->find()->fetch();
        $created = !$existing->getId();
        if (!$created) {
            $payload['id'] = (int)$existing->getId();
        }
        $result = ObjectManager::getInstance(AgentAdminService::class)->saveRole($payload);
        if (empty($result['success'])) {
            throw new \RuntimeException('saveRole: ' . (string)($result['msg'] ?? 'unknown'));
        }
        $roleId = (int)($result['data']['id'] ?? $result['id'] ?? $payload['id'] ?? 0);

        // 文档与知识入 RAG（按需检索的物质基础）；内容 hash 幂等
        $rag = AgentRagService::use($code);
        $docs = 0;
        foreach (glob($dir . '/extends/*.md') ?: [] as $f) {
            if ($rag->indexFile($f, 'note') > 0) {
                $docs++;
            }
        }
        $knowledge = 0;
        foreach (glob($dir . '/knowledge/*') ?: [] as $f) {
            if (is_file($f) && $rag->indexFile($f, 'note') > 0) {
                $knowledge++;
            }
        }

        $this->boot($dir, $code);

        return [
            'code' => $code,
            'role_id' => $roleId,
            'docs' => $docs,
            'knowledge' => $knowledge,
            'created' => $created,
        ];
    }

    /** 引导目录智能体的重型逻辑（进程内一次）：Agent.php 可挂事件总线 */
    public function boot(string $dir, string $code): void
    {
        if (isset(self::$booted[$code])) {
            return;
        }
        $file = $dir . '/Agent.php';
        if (!is_file($file)) {
            self::$booted[$code] = true;
            return;
        }
        $before = get_declared_classes();
        require_once $file;
        $new = array_diff(get_declared_classes(), $before);
        foreach ($new as $class) {
            if (method_exists($class, 'boot')) {
                $class::boot();
            }
        }
        self::$booted[$code] = true;
    }

    /** 仅引导（运行期角色命中目录智能体时确保 Agent.php 已挂载） */
    public function bootByCode(string $code, ?string $baseDir = null): void
    {
        if (isset(self::$booted[$code])) {
            return;
        }
        $base = $baseDir ?: (defined('BP') ? BP . '/app/code' : dirname(__DIR__, 3));
        foreach (glob($base . '/*/*/agents/' . $code, GLOB_ONLYDIR) ?: [] as $dir) {
            $this->boot($dir, $code);
        }
    }

    private function resolveModelId(array $cfg): int
    {
        if ((int)($cfg['model_id'] ?? 0) > 0) {
            return (int)$cfg['model_id'];
        }
        $code = trim((string)($cfg['model'] ?? ''));
        if ($code === '') {
            return 0;
        }
        try {
            $row = ObjectManager::getInstance(AiModel::class)->reset()
                ->where('code', $code)
                ->find()->fetch();
            if ($row->getId()) {
                return (int)$row->getId();
            }
        } catch (\Throwable) {
        }
        return 0;
    }
}
