<?php

declare(strict_types=1);

namespace Weline\SiteSetupAssistant\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Manager\ObjectManager;

/**
 * 建站任务门禁：站点相关 AI 操作前查待办、按优先级汇报。
 *
 * - 本地开发（deploy 模式 dev/local）整套豁免；
 * - 自动动作只认 Provider 声明的 `automation.kind=auto_cli` 命令；
 * - 其余一律人工，反复汇报直到完成（不阻断业务操作）。
 */
class SetupTaskGate
{
    /** 本地开发豁免的部署模式。 */
    public const EXEMPT_MODES = ['dev', 'local'];

    public function isExempt(?string $deployMode = null): bool
    {
        $mode = strtolower(trim((string)($deployMode ?? $this->deployMode())));

        return in_array($mode, self::EXEMPT_MODES, true);
    }

    /** 当前部署模式（env.php system.deploy；缺省 prod）。 */
    public function deployMode(): string
    {
        $mode = strtolower(trim((string)Env::system('deploy', '')));

        return $mode !== '' ? $mode : 'prod';
    }

    /**
     * 当前站点待办（已排序、带 automation）；豁免模式返回空。
     *
     * @return list<array<string, mixed>>
     */
    public function pendingForSite(int $websiteId): array
    {
        if ($this->isExempt()) {
            return [];
        }

        /** @var SetupTaskCollector $collector */
        $collector = ObjectManager::getInstance(SetupTaskCollector::class);

        return $collector->pendingTasks(['website_id' => $websiteId]);
    }

    /**
     * 一回合顶部摘要：`建站待办 N 项：最高优先 <title>（<automation>）`；无待办返回 ''。
     *
     * @param list<array<string, mixed>> $pending
     */
    public function summaryLine(array $pending): string
    {
        if ($pending === []) {
            return '';
        }
        $top = $pending[0];
        $automation = is_array($top['automation'] ?? null) ? $top['automation'] : ['kind' => 'manual'];
        $kind = (string)($automation['kind'] ?? 'manual');

        return (string)__('建站待办 %{1} 项：最高优先 %{2}（%{3}）', [
            (string)count($pending),
            (string)($top['title'] ?? $top['code'] ?? ''),
            $kind,
        ]);
    }
}
