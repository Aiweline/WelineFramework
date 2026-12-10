<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\Ai\Api\ToolInterface;
use Weline\Framework\Manager\ObjectManager;

/**
 * 寻客技能薄壳：把 AiAcquisition 的 ToolInterface 工具包成 Agent Skill。
 *
 * 执行层经 SkillContext（detached 帧或 runTurn 工具循环）统一走 SkillResult
 * 语义——工具自身 execute(array):mixed 的 error 键映射为 SkillResult::error。
 */
abstract class AbstractAcqToolSkill implements SkillInterface
{
    /** @return class-string<ToolInterface> 被包装的工具类 */
    abstract protected function toolClass(): string;

    public function getCategory(): string
    {
        return 'api';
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
        $tool = $this->tool();
        return $tool !== null && $tool->isEnabled();
    }

    public function getParameters(): array
    {
        $tool = $this->tool();
        return $tool !== null ? $tool->getParameters() : ['type' => 'object', 'properties' => new \stdClass()];
    }

    public function execute(array $args, SkillContext $context): SkillResult
    {
        $tool = $this->tool();
        if ($tool === null) {
            return SkillResult::error('工具不可用：' . $this->getCode());
        }
        try {
            $result = $tool->execute($args);
        } catch (\Throwable $e) {
            return SkillResult::error(mb_substr($e->getMessage(), 0, 300));
        }
        if (is_array($result) && isset($result['error'])) {
            return SkillResult::error((string)$result['error'], $result);
        }
        return SkillResult::success($result);
    }

    private function tool(): ?ToolInterface
    {
        $class = $this->toolClass();
        if (!class_exists($class)) {
            return null;
        }
        $instance = ObjectManager::getInstance($class);
        return $instance instanceof ToolInterface ? $instance : null;
    }
}
