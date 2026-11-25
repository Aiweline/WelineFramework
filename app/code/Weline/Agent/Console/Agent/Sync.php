<?php

declare(strict_types=1);

namespace Weline\Agent\Console\Agent;

use Weline\Agent\Service\DirAgentLoader;
use Weline\Agent\Service\SkillAutoRegistrar;
use Weline\Framework\Console\CommandInterface;

/**
 * agent:sync —— 一行同步全部框架智能体资产：
 * 1) 扫描各模块 agents/<code>/ 目录范式智能体 → 自动建/刷角色 + RAG 索引
 * 2) 扫描 #[Skill] 属性技能类 → 自动注册进 agent_skill
 * 零 seeder 零 SQL，目录与注解即真相源。
 */
class Sync implements CommandInterface
{
    public function __construct(
        private DirAgentLoader $loader,
        private SkillAutoRegistrar $registrar
    ) {
    }

    public function tip(): string
    {
        return (string)__('agent:sync 同步目录范式智能体与属性技能');
    }

    public function help(): array|string
    {
        return \Weline\Framework\Console\CommandHelper::formatHelp(
            'agent:sync',
            $this->tip(),
            ['-v, --verbose' => (string)__('显示详细过程')],
            ['php bin/w agent:sync' => (string)__('扫描并同步全部目录智能体与属性技能')],
            [
                (string)__('目录约定：app/code/<Vendor>/<Module>/agents/<code>/{agent.md,agent.json,extends/*.md,knowledge/*,Agent.php}'),
                (string)__('技能约定：实现 SkillInterface 且类上标注 #[\\Weline\\Agent\\Attribute\\Skill]'),
            ]
        );
    }

    public function execute(array $args = [], array $data = [])
    {
        $verbose = isset($args['v']) || isset($args['verbose']);

        echo (string)__('== 目录范式智能体 ==') . "\n";
        $r = $this->loader->sync();
        foreach ($r['agents'] as $a) {
            echo sprintf(
                "  • %s role#%d %s docs:%d knowledge:%d\n",
                $a['code'],
                $a['role_id'],
                $a['created'] ? '(新建)' : '(刷新)',
                $a['docs'],
                $a['knowledge']
            );
        }
        foreach ($r['errors'] as $code => $err) {
            echo "  ✗ {$code}: {$err}\n";
        }
        if ($r['agents'] === [] && $r['errors'] === []) {
            echo "  (无目录智能体)\n";
        }

        echo (string)__('== 属性技能 ==') . "\n";
        $sr = $this->registrar->scanAndRegister();
        foreach ($sr['registered'] as $code) {
            echo "  • {$code}\n";
        }
        if ($verbose) {
            foreach ($sr['errors'] as $file => $err) {
                echo "  ✗ {$file}: {$err}\n";
            }
        }
        echo sprintf(
            (string)__("完成：%d 个目录智能体，%d 个属性技能\n"),
            count($r['agents']),
            count($sr['registered'])
        );
    }
}
