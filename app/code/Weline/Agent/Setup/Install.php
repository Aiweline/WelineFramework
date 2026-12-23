<?php
declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Framework\Database\Db\Ddl\Table;
use Weline\Framework\Setup\Data\Setup;
use Weline\Framework\Setup\Data\Context;
use Weline\Framework\Setup\InstallInterface;

/**
 * Weline_Agent 模块安装脚本
 */
class Install implements InstallInterface
{
    /**
     * 安装时创建种子数据
     */
    public function setup(Setup $setup, Context $context): void
    {
        // 若由 Weline_Bot 重命名而来，先迁移旧表与引用
        (new BotToAgentMigrator())->migrate($setup);

        // 数据表由 #[Col] 声明式自动创建；种子数据通过模型 API 初始化
        $this->createDefaultRole();
        $this->createBuiltinSkills();
        $this->registerAgentAdapters();
        (new GeneralRoleSeeder())->ensure();
        // 系统层（总控/OPC 老板/总监/主管 + 全局通用助手角色）与流程生成助手：
        // 全新安装也必须自动具备，不能只靠 Upgrade 的历史版本门。
        (new OrgRoleSeeder())->ensure();
        (new FlowBuilderSeeder())->ensure();
        (new PluginSeeder())->seed();
        // BUG-150：filesystem.list/exists/delete 注册行——createBuiltinSkills 只播
        // read/write 两码，目录操作三码由该 seeder 补齐（幂等，与 Upgrade 2.12.0 同源）
        (new FilesystemOpsSeeder())->ensure();
    }

    /**
     * 创建默认角色
     */
    private function createDefaultRole(): void
    {
        /** @var \Weline\Agent\Model\AgentRole $roleModel */
        $roleModel = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Agent\Model\AgentRole::class);
        $existing = $roleModel->clear()->where('is_default', 1)->find()->fetch();
        if ($existing->getId()) {
            return;
        }

        $modelId = null;
        try {
            /** @var \Weline\Ai\Model\AiModel $aiModel */
            $aiModel = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Ai\Model\AiModel::class);
            $defaultModel = $aiModel->clear()->where('is_default', 1)->where('is_active', 1)->find()->fetch();
            if ($defaultModel->getId()) {
                $modelId = (int) $defaultModel->getId();
            }
        } catch (\Throwable) {
            $modelId = null;
        }

        $now = time();
        $roleModel->clear()
            ->setData([
                'code' => 'general',
                'name' => '通用助手',
                'agent_code' => 'chat_agent',
                'system_prompt' => '你是一个通用智能助手，具备文件操作、Shell执行、网络请求等能力。请根据用户指令安全、高效地完成任务。对于危险操作，请务必先询问用户确认。',
                // 种子权限基线（2026-12-01 立法）：旧种子 /app/*、/var/* 是上古路径，
                // 数学上永不覆盖现代项目工作区 dev/agent-work/<project>——角色「配了
                // fs 技能」却「scope 级必拒」的配置病温床（汉服爆款视频零产出标本）。
                // @workspace 符号授权执行期解析为本项目工作区，角色跨项目复用天然正确。
                // shell.execute 裸授权：seatbelt OS 级写墙 + 危险确认卡 + 无人值守
                // auto_approve 已是纵深（与 http.request:* 同口径）。
                'permissions' => json_encode([
                    'fs.read',
                    'fs.write:@workspace',
                    'fs.write:/tmp/*',
                    'http.request:*',
                    'shell.execute',
                ], JSON_UNESCAPED_UNICODE),
                'skills' => json_encode(['filesystem.read', 'filesystem.write', 'http.request', 'shell.execute'], JSON_UNESCAPED_UNICODE),
                'model_id' => $modelId,
                'scenario_adapter_code' => 'agent',
                'model_config' => json_encode([
                    'temperature' => 0.7,
                    'max_tokens' => 4096,
                ], JSON_UNESCAPED_UNICODE),
                'status' => 'enabled',
                'is_default' => 1,
                'is_system' => 1,
                'description' => '默认通用角色，具备基础文件操作和网络请求能力',
                'icon' => 'mdi-robot',
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->save();
    }


    /**
     * 创建内置技能
     */
    private function createBuiltinSkills(): void
    {
        $now = time();

        $builtinSkills = [
            [
                'code' => 'filesystem.read',
                'name' => '文件读取',
                'description' => '读取指定路径的文件内容',
                'category' => 'filesystem',
                'class_name' => 'Weline\\Agent\\Skill\\FilesystemSkill',
                'parameters' => json_encode([
                    'type' => 'object',
                    'properties' => [
                        'path' => [
                            'type' => 'string',
                            'description' => '文件路径',
                        ],
                        'encoding' => [
                            'type' => 'string',
                            'default' => 'utf-8',
                            'description' => '文件编码',
                        ],
                    ],
                    'required' => ['path'],
                ]),
                'permission_required' => json_encode(['fs.read']),
                'is_dangerous' => 0,
                'requires_confirmation' => 0,
                'module' => 'Weline_Agent',
                'is_active' => 1,
                'is_builtin' => 1,
            ],
            [
                'code' => 'filesystem.write',
                'name' => '文件写入',
                'description' => '向指定路径写入内容',
                'category' => 'filesystem',
                'class_name' => 'Weline\\Agent\\Skill\\FilesystemSkill',
                'parameters' => json_encode([
                    'type' => 'object',
                    'properties' => [
                        'path' => [
                            'type' => 'string',
                            'description' => '文件路径',
                        ],
                        'content' => [
                            'type' => 'string',
                            'description' => '写入内容',
                        ],
                        'mode' => [
                            'type' => 'string',
                            'enum' => ['write', 'append'],
                            'default' => 'write',
                            'description' => '写入模式',
                        ],
                    ],
                    'required' => ['path', 'content'],
                ]),
                'permission_required' => json_encode(['fs.write']),
                // BUG-223（2026-12-01 R113）：write 免审批——沙盒内+可重写恢复
                // 的内容型常态动作，审批闸实证 69% 失败是超时烧回合而非挡威胁；
                // 不可逆的 delete 保留审批闸（见 FilesystemOpsSeeder）。
                'is_dangerous' => 0,
                'requires_confirmation' => 0,
                'module' => 'Weline_Agent',
                'is_active' => 1,
                'is_builtin' => 1,
            ],
            [
                'code' => 'shell.execute',
                'name' => 'Shell 命令执行',
                'description' => '执行 Shell 命令（需白名单）',
                'category' => 'shell',
                'class_name' => 'Weline\\Agent\\Skill\\ShellSkill',
                'parameters' => json_encode([
                    'type' => 'object',
                    'properties' => [
                        'command' => [
                            'type' => 'string',
                            'description' => '要执行的命令',
                        ],
                        'timeout' => [
                            'type' => 'integer',
                            'default' => 30,
                            'description' => '超时时间（秒）',
                        ],
                    ],
                    'required' => ['command'],
                ]),
                'permission_required' => json_encode(['shell.execute']),
                'is_dangerous' => 1,
                'requires_confirmation' => 1,
                'module' => 'Weline_Agent',
                'is_active' => 1,
                'is_builtin' => 1,
            ],
            [
                'code' => 'http.request',
                'name' => 'HTTP 请求',
                'description' => '发送 HTTP 请求',
                'category' => 'api',
                'class_name' => 'Weline\\Agent\\Skill\\HttpSkill',
                'parameters' => json_encode([
                    'type' => 'object',
                    'properties' => [
                        'url' => [
                            'type' => 'string',
                            'description' => '请求 URL',
                        ],
                        'method' => [
                            'type' => 'string',
                            'enum' => ['GET', 'POST', 'PUT', 'DELETE', 'PATCH'],
                            'default' => 'GET',
                        ],
                        'headers' => [
                            'type' => 'object',
                            'description' => '请求头',
                        ],
                        'body' => [
                            'type' => 'object',
                            'description' => '请求体',
                        ],
                    ],
                    'required' => ['url'],
                ]),
                'permission_required' => json_encode(['http.request']),
                'is_dangerous' => 0,
                'requires_confirmation' => 0,
                'module' => 'Weline_Agent',
                'is_active' => 1,
                'is_builtin' => 1,
            ],
            [
                'code' => 'database.query',
                'name' => '数据库查询',
                'description' => '执行数据库查询（只读）',
                'category' => 'database',
                'class_name' => 'Weline\\Agent\\Skill\\DatabaseSkill',
                'parameters' => json_encode([
                    'type' => 'object',
                    'properties' => [
                        'sql' => [
                            'type' => 'string',
                            'description' => 'SQL 查询语句（仅 SELECT）',
                        ],
                        'limit' => [
                            'type' => 'integer',
                            'default' => 100,
                            'description' => '返回行数限制',
                        ],
                    ],
                    'required' => ['sql'],
                ]),
                'permission_required' => json_encode(['db.read']),
                'is_dangerous' => 0,
                'requires_confirmation' => 0,
                'module' => 'Weline_Agent',
                'is_active' => 1,
                'is_builtin' => 1,
            ],
        ];
        
        try {
            /** @var \Weline\Agent\Model\AgentSkill $skillModel */
            $skillModel = \Weline\Framework\Manager\ObjectManager::getInstance(
                \Weline\Agent\Model\AgentSkill::class
            );
        } catch (\Throwable) {
            return;
        }

        foreach ($builtinSkills as $skill) {
            try {
                $existing = $skillModel->clear()
                    ->where(\Weline\Agent\Model\AgentSkill::schema_fields_CODE, $skill['code'])
                    ->find()
                    ->fetch();
                if ($existing->getId()) {
                    continue;
                }

                $skill['created_at'] = $now;
                $skill['updated_at'] = $now;
                $skillModel->clear()->setData($skill)->save();
            } catch (\Throwable) {
                // 单个技能失败不影响其它
                continue;
            }
        }
    }

    /**
     * 注册 智能体场景适配器
     *
     * 原实现是 raw SQL + `return;` 短路，导致三个适配器从未入库，
     * AgentEngine 传 scenario_adapter_code='agent' 时抛「场景适配器不存在」。
     */
    private function registerAgentAdapters(): void
    {
        $adapters = [
            [
                'code' => 'agent',
                'name' => '智能体适配器',
                'description' => '专为智能体设计的场景适配器，支持角色上下文增强、工具调用格式化、记忆注入等能力。',
                'version' => '1.0.0',
                'class_name' => 'Weline\\Agent\\Adapter\\AgentAdapter',
                'file_path' => 'app/code/Weline/Agent/Adapter/AgentAdapter.php',
                'supported_models' => json_encode(['*']),
                'is_active' => 1,
            ],
            [
                'code' => 'agent_it_ops',
                'name' => 'IT 运维助手',
                'description' => '专为 IT 运维场景设计，支持服务器监控、日志分析、故障排查、自动化运维等能力。',
                'version' => '1.0.0',
                'class_name' => 'Weline\\Agent\\Adapter\\ITOpsAdapter',
                'file_path' => 'app/code/Weline/Agent/Adapter/ITOpsAdapter.php',
                'supported_models' => json_encode(['*']),
                'is_active' => 1,
            ],
            [
                'code' => 'agent_seo',
                'name' => 'SEO 优化助手',
                'description' => '专为 SEO 场景设计，支持关键词分析、内容优化建议、Meta 标签生成、结构化数据建议等能力。',
                'version' => '1.0.0',
                'class_name' => 'Weline\\Agent\\Adapter\\SEOAdapter',
                'file_path' => 'app/code/Weline/Agent/Adapter/SEOAdapter.php',
                'supported_models' => json_encode(['*']),
                'is_active' => 1,
            ],
        ];

        try {
            /** @var \Weline\Ai\Model\AiScenarioAdapter $adapterModel */
            $adapterModel = \Weline\Framework\Manager\ObjectManager::getInstance(
                \Weline\Ai\Model\AiScenarioAdapter::class
            );
        } catch (\Throwable) {
            // Weline_Ai 未安装时跳过
            return;
        }

        $now = time();
        foreach ($adapters as $adapter) {
            try {
                $existing = $adapterModel->clear()
                    ->where(\Weline\Ai\Model\AiScenarioAdapter::schema_fields_CODE, $adapter['code'])
                    ->find()
                    ->fetch();
                if ($existing->getId()) {
                    continue;
                }

                $adapter['created_time'] = $now;
                $adapter['updated_time'] = $now;
                $adapterModel->clear()->setData($adapter)->save();
            } catch (\Throwable) {
                // 单个适配器失败不影响其它；表未就绪时由后续升级重试
                continue;
            }
        }
    }
}
