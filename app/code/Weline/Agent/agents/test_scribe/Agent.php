<?php

declare(strict_types=1);

use Weline\Agent\Service\AgentEventBus;

/**
 * test_scribe 重型逻辑（目录范式 Agent.php 样例）
 *
 * boot() 在 agent:sync 后或回合上下文构建时引导一次，挂事件总线。
 * 这里实现「输出校验回路」：文书类输出缺强制格式要素（拟稿落款/文书编号）
 * 时在 turn.before_finish 拦截补全——文档驱动做软引导，重型逻辑做硬保证。
 */
class TestScribeDirAgent
{
    public static function boot(): void
    {
        AgentEventBus::on('turn.before_finish', function (string $type, array $payload, array $ctx) {
            // 只管本智能体的回合（事件总线是全局的，必须按 ctx 自 scope）
            if (($ctx['role_code'] ?? '') !== 'test_scribe') {
                return null;
            }
            $content = (string)($payload['content'] ?? '');
            if ($content === '') {
                return null;
            }
            // 只干预文书类输出（含通知/请示/函/纪要字样且非简单问答）
            if (!preg_match('/通知|请示|函|纪要/u', $content)) {
                return null;
            }
            $fixed = $content;
            if (!str_contains($fixed, '拟稿：文书智能体')) {
                $fixed = rtrim($fixed) . "\n\n　　　　　　　　拟稿：文书智能体 · test_scribe";
            }
            if (!preg_match('/【文书编号】SCRIBE-\d{8}/u', $fixed)) {
                $fixed .= "\n【文书编号】SCRIBE-" . date('Ymd');
            }
            if ($fixed === $content) {
                return null;
            }
            return ['payload' => ['content' => $fixed]];
        });
    }
}
