<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\RoleLearningService;

final class RoleLearningServiceTest extends TestCase
{
    public function testAbstractCandidateKeepsMethodLevelLesson(): void
    {
        $lesson = RoleLearningService::abstractCandidate('遇到外部资料不可用时要先验证路径和权限，再决定是否继续批量执行。');
        $this->assertSame('遇到外部资料不可用时要先验证路径和权限，再决定是否继续批量执行。', $lesson);
    }

    public function testAbstractCandidateRejectsConcreteOperation(): void
    {
        $this->assertSame('', RoleLearningService::abstractCandidate('把 /tmp/a.php 第 30 行改成 on/60 并重启服务'));
        $this->assertSame('', RoleLearningService::abstractCandidate('访问 https://example.com/a 后点击按钮'));
    }

    public function testAppendLessonDedupesAndCapsNotes(): void
    {
        $notes = [];
        $this->assertTrue(RoleLearningService::appendToNotes($notes, '先验证工具可用性再批量执行', 'run-1'));
        $this->assertFalse(RoleLearningService::appendToNotes($notes, '先验证工具可用性再批量执行', 'run-2'));
        $this->assertCount(1, $notes);

        for ($i = 0; $i < 25; $i++) {
            RoleLearningService::appendToNotes($notes, '方法经验' . $i, 'run-x');
        }
        $this->assertLessThanOrEqual(RoleLearningService::NOTES_CAP, count($notes));
    }

    public function testPromptBlockRequiresEnabledAndLessons(): void
    {
        $this->assertSame('', RoleLearningService::promptBlock(false, [['lesson' => 'x']]));
        $this->assertSame('', RoleLearningService::promptBlock(true, []));
        $block = RoleLearningService::promptBlock(true, [['lesson' => '先验证再执行']]);
        $this->assertStringContainsString('【本角色经验教训·方法级】', $block);
        $this->assertStringContainsString('- 先验证再执行', $block);
    }

    public function testToolFailureLessonsAreMethodLevel(): void
    {
        $this->assertSame(
            '遇到共享浏览器工作空间归属冲突时，必须先检查归属并换用独立空间或请求授权，禁止抢占。',
            RoleLearningService::lessonFromToolFailure('browser.ego', 'Error: taskSpace: A task space named "x" already exists and belongs to the user')
        );
        $this->assertSame(
            '遇到外部文件访问被拒时，必须先确认资料已显式授权并只读引用，禁止绕过工作区边界。',
            RoleLearningService::lessonFromToolFailure('filesystem.read', '路径越界：外部文件必须在节点/任务中通过 @资料 显式指定')
        );
        $this->assertSame('', RoleLearningService::lessonFromToolFailure('filesystem.read', 'File not found: one-off.md'));
    }
}
