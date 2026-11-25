<?php
declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;

if (class_exists(TodoSkill::class, false)) {
    return;
}

/**
 * 任务清单技能（OPS plugins/todo.py 对齐：Claude Code TodoWrite）
 *
 * todo.write  全量替换本会话任务清单 [{content, status}]
 * todo.read   读取当前清单
 *
 * 清单持久化在会话 metadata.todos——跨工具调用/回合保留，
 * 前端经 tool_result 事件实时渲染进度面板，重开会话由 metadata 恢复。
 */
class TodoSkill implements SkillInterface
{
    private const STATUSES = ['pending', 'in_progress', 'completed'];
    private const META_KEY = 'todos';

    public function getCode(): string
    {
        return 'todo.write';
    }

    public function getName(): string
    {
        return '任务清单';
    }

    public function getDescription(): string
    {
        return '管理本会话任务清单：todo.write 全量替换 [{content,status}]，todo.read 读取当前清单；多步任务先拆解列出，每完成一步更新状态';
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
                'todos' => [
                    'type' => 'array',
                    'description' => '全量任务清单（覆盖旧清单）',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'content' => ['type' => 'string', 'description' => '任务描述'],
                            'status' => ['type' => 'string', 'enum' => self::STATUSES, 'description' => 'pending/in_progress/completed'],
                        ],
                        'required' => ['content', 'status'],
                    ],
                ],
            ],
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

    public function execute(array $params, SkillContext $context): SkillResult
    {
        // todo.write 入参含 todos 数组；todo.read 无参——按参数形态推断（同 FilesystemSkill 口径）
        if (array_key_exists('todos', $params)) {
            return $this->write($params['todos'], $context);
        }
        return $this->read($context);
    }

    private function read(SkillContext $context): SkillResult
    {
        $items = $this->load($context);
        if (!$items) {
            return SkillResult::success(['todos' => [], 'summary' => '当前没有任务清单。']);
        }
        $lines = ['当前任务清单：'];
        foreach ($items as $t) {
            $mark = ['pending' => '☐', 'in_progress' => '▶', 'completed' => '☑'][$t['status']] ?? '☐';
            $lines[] = $mark . ' ' . $t['content'];
        }
        return SkillResult::success([
            'todos' => $items,
            'summary' => implode("\n", $lines),
        ]);
    }

    private function write(mixed $todos, SkillContext $context): SkillResult
    {
        if (!is_array($todos)) {
            return SkillResult::error('todos 必须是数组');
        }
        $items = [];
        foreach ($todos as $i => $t) {
            if (!is_array($t)) {
                return SkillResult::error("todos[{$i}] 必须是对象");
            }
            $content = trim((string)($t['content'] ?? ''));
            if ($content === '') {
                return SkillResult::error("todos[{$i}].content 不能为空");
            }
            $status = (string)($t['status'] ?? 'pending');
            if (!in_array($status, self::STATUSES, true)) {
                return SkillResult::error("todos[{$i}].status 只能是 " . implode('/', self::STATUSES));
            }
            $items[] = ['content' => mb_substr($content, 0, 200), 'status' => $status];
        }

        $session = $context->session;
        $meta = $session->getMetadata();
        $meta[self::META_KEY] = $items;
        $session->setMetadata($meta);
        $session->save();

        $done = count(array_filter($items, fn($t) => $t['status'] === 'completed'));
        $doing = count(array_filter($items, fn($t) => $t['status'] === 'in_progress'));
        $summary = "任务清单已更新：共 " . count($items) . " 项，进行中 {$doing}，已完成 {$done}。继续按清单推进，每完成一步用 todo.write 更新状态。";

        return SkillResult::success([
            'todos' => $items,
            'summary' => $summary,
        ], $summary);
    }

    /** @return list<array{content:string,status:string}> */
    private function load(SkillContext $context): array
    {
        $meta = $context->session->getMetadata();
        $todos = $meta[self::META_KEY] ?? [];
        return is_array($todos) ? $todos : [];
    }
}
