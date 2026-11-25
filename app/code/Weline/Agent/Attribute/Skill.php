<?php

declare(strict_types=1);

namespace Weline\Agent\Attribute;

/**
 * 技能一行注册（P2 框架收口）：类上标注即自动注册进 agent_skill，
 * 终结手写 seeder。
 *
 *   #[Skill(code: 'my.tool', name: '我的工具', description: '...')]
 *   class MyToolSkill implements SkillInterface { ... }
 *
 * 注册由 SkillAutoRegistrar 在 `php bin/w agent:sync` 时扫描完成。
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class Skill
{
    /**
     * @param array<int,array<string,mixed>> $parameters 参数 schema（与 seeder 同构）
     */
    public function __construct(
        public string $code,
        public string $name,
        public string $description = '',
        public array $parameters = [],
        public string $category = 'agent',
        public bool $permissionRequired = false,
        public bool $isDangerous = false,
        public bool $requiresConfirmation = false,
    ) {
    }
}
