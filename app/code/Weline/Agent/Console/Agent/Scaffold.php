<?php

declare(strict_types=1);

namespace Weline\Agent\Console\Agent;

use Weline\Framework\Console\CommandInterface;

/**
 * agent:scaffold —— 一行生成目录范式智能体骨架。
 * php bin/w agent:scaffold <code> [--module=Weline_Agent]
 */
class Scaffold implements CommandInterface
{
    public function tip(): string
    {
        return (string)__('agent:scaffold 生成目录范式智能体骨架');
    }

    public function help(): array|string
    {
        return \Weline\Framework\Console\CommandHelper::formatHelp(
            'agent:scaffold <code>',
            $this->tip(),
            ['--module=Vendor_Module' => (string)__('目标模块（默认 Weline_Agent）')],
            ['php bin/w agent:scaffold my_scribe --module=Weline_Agent' => (string)__('生成 agents/my_scribe/ 骨架')],
            [(string)__('生成后编辑 agent.md/agent.json/extends/*.md，再跑 php bin/w agent:sync 即得可用智能体')]
        );
    }

    public function execute(array $args = [], array $data = [])
    {
        // positional 参数解析：原始 argv 最可靠——命令名之后第一个裸词即 code
        $code = '';
        $argv = $_SERVER['argv'] ?? [];
        foreach ($argv as $i => $av) {
            if ($i > 0 && str_contains((string)$av, 'agent:scaffold')) {
                $next = (string)($argv[$i + 1] ?? '');
                if (preg_match('/^[a-z0-9_]+$/', $next)) {
                    $code = $next;
                }
                break;
            }
        }
        if ($code === '' && isset($data[0]) && is_string($data[0]) && preg_match('/^[a-z0-9_]+$/', $data[0])) {
            $code = $data[0];
        }
        $module = 'Weline_Agent';
        foreach ($args as $k => $v) {
            if ($k === 'module' && is_string($v) && $v !== '') {
                $module = $v;
            }
            if (is_string($v) && str_starts_with($v, '--module=')) {
                $module = substr($v, 9);
            }
        }
        if ($code === '' || !preg_match('/^[a-z0-9_]+$/', $code)) {
            echo "✗ " . (string)__('用法: php bin/w agent:scaffold <code> [--module=Vendor_Module]（code 小写字母数字下划线）') . "\n";
            return;
        }
        $parts = explode('_', $module, 2);
        if (count($parts) !== 2) {
            echo "✗ " . (string)__('module 形如 Vendor_Module') . "\n";
            return;
        }
        $base = (defined('BP') ? BP : dirname(__DIR__, 6)) . '/app/code/' . $parts[0] . '/' . $parts[1] . '/agents/' . $code;
        if (is_dir($base)) {
            echo "✗ " . sprintf((string)__('目录已存在: %s'), $base) . "\n";
            return;
        }
        mkdir($base . '/extends', 0775, true);
        mkdir($base . '/knowledge', 0775, true);

        file_put_contents($base . '/agent.md', <<<MD
# {$code}

你是 {$code} 智能体。在这里写清：你是谁、你的职责边界、你的工作风格、
你面对请求时的决策顺序。extends/ 下的流程文档会在相关时被自动检索注入，
你应严格遵循其中的步骤开展工作。
MD);
        file_put_contents($base . '/agent.json', json_encode([
            'name' => $code,
            'description' => $code . ' 智能体',
            'icon' => 'mdi-robot',
            'skills' => [],
            'plugins' => [],
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        file_put_contents($base . '/extends/10-main-flow.md', <<<MD
# 主流程文档（按需检索注入）

当用户请求进入你的职责范围时，按以下步骤执行：

1. 先澄清目标与约束（信息不足时用 chat.ask 提问，禁止猜测关键参数）
2. 拆解为可执行步骤，逐步调工具落地
3. 完成后汇报结果与产物位置

> 文档即流程：改这个文件就改了智能体的行为，再跑 `php bin/w agent:sync` 生效。
MD);
        file_put_contents($base . '/knowledge/README.md', <<<MD
# 知识目录

把领域知识文件（md/txt）放这里，sync 时自动索引进本智能体命名空间 RAG，
对话中按相关性自动检索注入。删除此文件不影响功能。
MD);

        echo "✓ " . sprintf((string)__('骨架已生成: %s'), $base) . "\n";
        echo "  " . (string)__('下一步: 编辑 agent.md / agent.json / extends/*.md，然后执行') . " php bin/w agent:sync\n";
    }
}
