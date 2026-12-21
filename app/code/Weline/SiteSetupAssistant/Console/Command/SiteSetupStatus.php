<?php

declare(strict_types=1);

namespace Weline\SiteSetupAssistant\Console\Command;

use Weline\Framework\Console\CommandAbstract;
use Weline\Framework\Console\CommandInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\SiteSetupAssistant\Service\SetupTaskGate;

/**
 * 建站助手待办：站点相关 AI 操作前查状态、按优先级汇报。
 *
 * 用法：
 *   php bin/w site:setup:status
 *   php bin/w site:setup:status --website=2
 *   php bin/w site:setup:status --json
 *   php bin/w site:setup:status --auto-only
 */
class SiteSetupStatus extends CommandAbstract implements CommandInterface
{
    public function tip(): string
    {
        return __('建站助手待办：按优先级列出站点未完成任务与可自动执行的命令');
    }

    /** @return array<int, string> */
    public function aliases(): array
    {
        return ['site:setup:status'];
    }

    /** @return array|string */
    public function help(): array|string
    {
        return [
            __('用法: php bin/w site:setup:status [选项]'),
            __(''),
            __('选项:'),
            __('  --website=<id>   站点 ID（默认 0 = 默认站）'),
            __('  --json           机器可读输出（AI 会话用）'),
            __('  --auto-only      只列可自动完成（auto_cli）的任务'),
            __(''),
            __('本地开发（deploy 模式 dev/local）整体豁免，输出 exempt 状态。'),
            __('自动动作只认任务 Provider 声明的 automation.command，未声明一律人工。'),
        ];
    }

    /**
     * @param array $args
     * @param array $data
     * @return mixed|void
     */
    public function execute(array $args = [], array $data = [])
    {
        $websiteId = (int)($args['website'] ?? 0);
        $json = isset($args['json']) || \in_array('--json', $args, true);
        $autoOnly = isset($args['auto-only']) || \in_array('--auto-only', $args, true);

        /** @var SetupTaskGate $gate */
        $gate = ObjectManager::getInstance(SetupTaskGate::class);
        $exempt = $gate->isExempt();
        $deployMode = $gate->deployMode();
        $pending = $exempt ? [] : $gate->pendingForSite($websiteId);
        if ($autoOnly) {
            $pending = \array_values(\array_filter(
                $pending,
                static fn(array $task): bool => (($task['automation']['kind'] ?? 'manual') === 'auto_cli')
            ));
        }

        if ($json) {
            $this->printer->printing(\json_encode([
                'schema_version' => 'site-setup-status.v1',
                'website_id' => $websiteId,
                'deploy_mode' => $deployMode,
                'exempt' => $exempt,
                'pending_count' => \count($pending),
                'summary' => $gate->summaryLine($pending),
                'tasks' => \array_map(static fn(array $task): array => [
                    'code' => (string)($task['code'] ?? ''),
                    'title' => (string)($task['title'] ?? ''),
                    'status' => (string)($task['status'] ?? 'todo'),
                    'group' => (string)($task['group'] ?? ''),
                    'sort' => (int)($task['sort'] ?? 100),
                    'module' => (string)($task['module'] ?? ''),
                    'href' => (string)($task['href'] ?? ''),
                    'automation' => $task['automation'] ?? ['kind' => 'manual', 'command' => '', 'note' => ''],
                ], $pending),
            ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

            return;
        }

        if ($exempt) {
            $this->printer->note(__('本地开发（deploy=%{1}）豁免建站任务汇报。', [$deployMode]));

            return;
        }
        if ($pending === []) {
            $this->printer->success(__('站点 #%{1} 建站任务全部完成。', [(string)$websiteId]));

            return;
        }
        $this->printer->warning($gate->summaryLine($pending));
        foreach ($pending as $task) {
            $automation = is_array($task['automation'] ?? null) ? $task['automation'] : ['kind' => 'manual'];
            $kind = (string)($automation['kind'] ?? 'manual');
            $line = '[' . $kind . '] ' . (string)($task['title'] ?? '') . ' (' . (string)($task['code'] ?? '') . ')';
            if ($kind === 'auto_cli') {
                $line .= ' → ' . (string)($automation['command'] ?? '');
            }
            $this->printer->note($line);
        }
    }
}
