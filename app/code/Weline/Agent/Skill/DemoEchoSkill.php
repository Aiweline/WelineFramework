<?php

declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;

if (class_exists(DemoEchoSkill::class, false)) {
    return;
}

/**
 * demo.echo —— #[Skill] 属性一行注册的验收样例。
 * 无 seeder：agent:sync 扫描属性自动入库。
 */
#[Skill(
    code: 'demo.echo',
    name: '回声',
    description: '原样返回输入文本（属性注册机制验收样例）',
    parameters: [
        'type' => 'object',
        'properties' => [
            'text' => ['type' => 'string', 'description' => '要回显的文本'],
        ],
        'required' => ['text'],
    ]
)]
class DemoEchoSkill implements SkillInterface
{
    public function getCode(): string
    {
        return 'demo.echo';
    }

    public function getName(): string
    {
        return '回声';
    }

    public function getDescription(): string
    {
        return '原样返回输入文本';
    }

    public function getCategory(): string
    {
        return 'agent';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'text' => ['type' => 'string', 'description' => '要回显的文本'],
            ],
            'required' => ['text'],
        ];
    }

    public function getPermissionRequired(): array
    {
        return [];
    }

    public function isDangerous(): bool
    {
        return false;
    }

    public function requiresConfirmation(): bool
    {
        return false;
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function execute(array $args, SkillContext $context): SkillResult
    {
        return SkillResult::success(['echo' => (string)($args['text'] ?? '')]);
    }
}
