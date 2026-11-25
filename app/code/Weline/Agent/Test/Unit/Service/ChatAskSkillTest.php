<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Service\ChoiceQuestionService;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Skill\ChatAskSkill;

/**
 * ChatAskSkill + ChoiceQuestionService 单测（无 DB 纯逻辑路径）：
 * - normalizeQuestions 校验：空集/超题数/缺题文/无选项且无 allow_custom/选项超编/key 自动生成
 * - composeContent 纯文本降级渲染含题文与选项
 * - ChatAskSkill 前置校验：questions 缺失/非法、JSON 字符串宽容解析失败
 */
final class ChatAskSkillTest extends TestCase
{
    private function service(): ChoiceQuestionService
    {
        return new ChoiceQuestionService();
    }

    private function role(): AgentRole
    {
        $role = (new \ReflectionClass(AgentRole::class))->newInstanceWithoutConstructor();
        $role->setData(AgentRole::schema_fields_ROLE_ID, 2);
        $role->setData(AgentRole::schema_fields_CODE, 'general');
        return $role;
    }

    private function context(): SkillContext
    {
        $session = (new \ReflectionClass(AgentChatSession::class))->newInstanceWithoutConstructor();
        $session->setData('session_id', 42);
        return new SkillContext($this->role(), $session);
    }

    /* ---------- normalizeQuestions ---------- */

    public function testNormalizeRejectsEmpty(): void
    {
        [$ok, $err] = $this->service()->normalizeQuestions([]);
        $this->assertFalse($ok);
        $this->assertStringContainsString('不能为空', (string)$err);
    }

    public function testNormalizeRejectsTooMany(): void
    {
        $qs = [];
        for ($i = 0; $i < 7; $i++) {
            $qs[] = ['question' => '问题' . $i, 'allow_custom' => true];
        }
        [$ok, $err] = $this->service()->normalizeQuestions($qs);
        $this->assertFalse($ok);
        $this->assertStringContainsString('最多', (string)$err);
    }

    public function testNormalizeRejectsMissingText(): void
    {
        [$ok, $err] = $this->service()->normalizeQuestions([['options' => [['value' => 'a', 'label' => 'A']]]]);
        $this->assertFalse($ok);
        $this->assertStringContainsString('question', (string)$err);
    }

    public function testNormalizeRejectsNoOptionsNoCustom(): void
    {
        [$ok, $err] = $this->service()->normalizeQuestions([
            ['question' => '规模？', 'options' => [], 'allow_custom' => false],
        ]);
        $this->assertFalse($ok);
        $this->assertStringContainsString('无选项', (string)$err);
    }

    public function testNormalizeAutoKeysAndDefaults(): void
    {
        [$ok, $qs] = $this->service()->normalizeQuestions([
            ['question' => '团队规模？', 'options' => [
                ['value' => '1-3', 'label' => '1-3 人'],
                ['value' => '4-6', 'label' => '4-6 人'],
            ]],
            ['question' => '项目名？', 'allow_custom' => true],
        ]);
        $this->assertTrue($ok);
        $this->assertCount(2, $qs);
        $this->assertSame('q1', $qs[0]['key']);
        $this->assertSame('q2', $qs[1]['key']);
        // 默认 allow_custom=true / required=true / multi=false
        $this->assertTrue($qs[0]['allow_custom']);
        $this->assertTrue($qs[0]['required']);
        $this->assertFalse($qs[0]['multi']);
        // 选项 value/label 互补
        $this->assertSame('1-3', $qs[0]['options'][0]['value']);
        $this->assertSame('1-3 人', $qs[0]['options'][0]['label']);
    }

    public function testNormalizeRejectsTooManyOptions(): void
    {
        $opts = [];
        for ($i = 0; $i < 9; $i++) {
            $opts[] = ['value' => 'v' . $i, 'label' => 'L' . $i];
        }
        [$ok, $err] = $this->service()->normalizeQuestions([
            ['question' => '选一个', 'options' => $opts],
        ]);
        $this->assertFalse($ok);
        $this->assertStringContainsString('最多', (string)$err);
    }

    /* ---------- composeContent ---------- */

    public function testComposeContentRendersText(): void
    {
        [$ok, $qs] = $this->service()->normalizeQuestions([
            ['question' => '团队规模？', 'options' => [['value' => '1-3', 'label' => '1-3 人']]],
        ]);
        $this->assertTrue($ok);
        $text = $this->service()->composeContent($qs);
        $this->assertStringContainsString('团队规模？', $text);
        $this->assertStringContainsString('1-3 人', $text);
        $this->assertStringContainsString('请你确认', $text);
    }

    /* ---------- ChatAskSkill 前置校验 ---------- */

    public function testSkillInterface(): void
    {
        $skill = new ChatAskSkill();
        $this->assertInstanceOf(SkillInterface::class, $skill);
        $this->assertSame('chat.ask', $skill->getCode());
    }

    public function testExecuteRejectsMissingQuestions(): void
    {
        $result = (new ChatAskSkill())->execute([], $this->context());
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('questions', (string)$result->error);
    }

    public function testExecuteRejectsInvalidJsonString(): void
    {
        $result = (new ChatAskSkill())->execute(['questions' => '{broken json'], $this->context());
        $this->assertFalse($result->isSuccess());
    }

    public function testExecuteRejectsEmptyArray(): void
    {
        $result = (new ChatAskSkill())->execute(['questions' => []], $this->context());
        $this->assertFalse($result->isSuccess());
    }

    /** questions 结构非法（缺题文）在 normalize 阶段报错——不触 DB */
    public function testExecuteRejectsQuestionMissingText(): void
    {
        $result = (new ChatAskSkill())->execute([
            'questions' => [['options' => [['value' => 'a', 'label' => 'A']]]],
        ], $this->context());
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('question', (string)$result->error);
    }

    /** target=report 且会话无项目 → 明确错误不触库崩溃（project_id=0 短路） */
    public function testExecuteReportTargetWithoutProject(): void
    {
        $result = (new ChatAskSkill())->execute([
            'questions' => [['question' => '规模？', 'options' => [['value' => '1-3', 'label' => '1-3 人']]]],
            'target' => 'report',
        ], $this->context());
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('汇报会话', (string)$result->error);
    }

    /** reply_back=true 但会话无项目 → fail-fast（答案回路靠项目派单，无项目注定转达失败） */
    public function testExecuteReplyBackWithoutProjectFailsFast(): void
    {
        $result = (new ChatAskSkill())->execute([
            'questions' => [['question' => '规模？', 'options' => [['value' => '1-3', 'label' => '1-3 人']]]],
            'reply_back' => true,
        ], $this->context());
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('绑定项目', (string)$result->error);
    }
}
