<?php

declare(strict_types=1);

namespace Weline\Server\Extends\Module\Weline_DeveloperWorkspace\PageAuditRuleProvider;

use Weline\DeveloperWorkspace\Interface\PageAuditRuleProviderInterface;
use Weline\Framework\View\PublicStaticUrl;

class ServerEvidenceRuleProvider implements PageAuditRuleProviderInterface
{
    public function getRuleManifests(): array
    {
        return [
            [
                'id' => 'server-fpc-context',
                'group' => 'server',
                'title' => '服务端口径与 Trace 状态 (FPC / 运行时)',
                'description' => '展示当前测速口径（访客缓存态 vs 穿章穿透态）及后端运行时、可用服务端 Trace 概况',
                'level_when_hit' => 'notice',
                'modes' => ['instant', 'cold'],
                'entry' => ['js' => PublicStaticUrl::fromModuleSource('Weline_Server::panel-audit-rules/server-evidence.js')],
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        return \class_exists(\Weline\Framework\Runtime\Runtime::class);
    }
}
