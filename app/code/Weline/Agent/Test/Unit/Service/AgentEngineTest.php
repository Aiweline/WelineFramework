<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Weline\Ai\Agent\AgentResult;
use Weline\Ai\Service\AiService;
use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Agent\Model\AgentToolCall;
use Weline\Agent\Service\AgentEngine;
use Weline\Agent\Service\ChatSessionManager;
use Weline\Agent\Service\ContextBuilder;
use Weline\Agent\Service\MemoryService;
use Weline\Agent\Service\PermissionValidator;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillPackageManager;
use Weline\Agent\Service\SkillResult;

final class AgentEngineTestSkill implements SkillInterface
{
    public function getCode(): string
    {
        return 'demo.skill';
    }

    public function getName(): string
    {
        return 'Demo Skill';
    }

    public function getDescription(): string
    {
        return 'Test helper skill.';
    }

    public function getCategory(): string
    {
        return 'api';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'value' => ['type' => 'integer'],
            ],
        ];
    }

    public function getPermissionRequired(): array
    {
        return [];
    }

    public function execute(array $params, SkillContext $context): SkillResult
    {
        return SkillResult::success([
            'handled' => true,
            'value' => $params['value'] ?? null,
            'session_id' => $context->session->getId(),
        ]);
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
}

final class AgentEngineTest extends TestCase
{
    /** @var AiService&MockObject */
    private AiService $aiService;

    /** @var ChatSessionManager&MockObject */
    private ChatSessionManager $sessionManager;

    /** @var MemoryService&MockObject */
    private MemoryService $memoryService;

    /** @var SkillPackageManager&MockObject */
    private SkillPackageManager $skillManager;

    /** @var PermissionValidator&MockObject */
    private PermissionValidator $permissionValidator;

    /** @var ContextBuilder&MockObject */
    private ContextBuilder $contextBuilder;

    /** @var AgentToolCall&MockObject */
    private AgentToolCall $toolCallModel;

    private AgentEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->aiService = $this->getMockBuilder(AiService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['generateStructured'])
            ->getMock();

        $this->sessionManager = $this->getMockBuilder(ChatSessionManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['createSession', 'addMessage'])
            ->getMock();

        $this->memoryService = $this->getMockBuilder(MemoryService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getRelevantMemories', 'extractAndSave'])
            ->getMock();

        // BUG-148：getAllSkills 必须列入替身方法——executeTools 的幻觉名
        // 归一化兜底会调它读启用技能集；漏替身时未 mock 的原方法走构造禁用
        // 路径炸「skillModel accessed before initialization」，把 Skill not
        // found 验收断言打成 TypeError。默认空表=无归一化命中=原有规格不变。
        $this->skillManager = $this->getMockBuilder(SkillPackageManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getToolsForRole', 'getSkill', 'getAllSkills'])
            ->getMock();
        $this->skillManager->method('getAllSkills')->willReturn([]);

        $this->permissionValidator = $this->getMockBuilder(PermissionValidator::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['validate'])
            ->getMock();

        $this->contextBuilder = $this->getMockBuilder(ContextBuilder::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['build'])
            ->getMock();

        $this->toolCallModel = $this->getMockBuilder(AgentToolCall::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['setData', 'setArguments', 'save', 'markRunning', 'markSuccess', 'markFailed'])
            ->getMock();

        $this->toolCallModel->method('setData')->willReturnSelf();
        $this->toolCallModel->method('setArguments')->willReturnSelf();
        $this->toolCallModel->method('save')->willReturn(true);
        $this->toolCallModel->method('markRunning')->willReturnSelf();
        $this->toolCallModel->method('markSuccess')->willReturnSelf();
        $this->toolCallModel->method('markFailed')->willReturnSelf();

        $this->engine = new AgentEngine(
            aiService: $this->aiService,
            sessionManager: $this->sessionManager,
            memoryService: $this->memoryService,
            skillManager: $this->skillManager,
            permissionValidator: $this->permissionValidator,
            contextBuilder: $this->contextBuilder,
            toolCallModel: $this->toolCallModel,
        );
    }

    public function testExecuteReturnsAssistantContentWithoutToolCalls(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $messages = [
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'old'],
        ];
        $tools = [
            [
                'name' => 'demo.read',
                'description' => 'Read data',
                'parameters' => ['type' => 'object', 'properties' => []],
            ],
        ];

        $capturedWrites = [];

        $this->memoryService
            ->expects($this->once())
            ->method('getRelevantMemories')
            ->with('ctx-1', 5)
            ->willReturn([]);

        $this->contextBuilder
            ->expects($this->once())
            ->method('build')
            ->with($session, $role)
            ->willReturn($messages);

        $this->skillManager
            ->expects($this->once())
            ->method('getToolsForRole')
            ->with($role)
            ->willReturn($tools);

        $this->sessionManager
            ->expects($this->exactly(2))
            ->method('addMessage')
            ->willReturnCallback(function (
                AgentChatSession $passedSession,
                string $messageRole,
                string $content,
                array $toolCalls = [],
                string $toolName = '',
                string $toolCallId = ''
            ) use (&$capturedWrites, $messageRecord) {
                $capturedWrites[] = [
                    'role' => $messageRole,
                    'content' => $content,
                    'tool_calls' => $toolCalls,
                    'tool_name' => $toolName,
                    'tool_call_id' => $toolCallId,
                ];

                return $messageRecord;
            });

        $this->aiService
            ->expects($this->once())
            ->method('generateStructured')
            ->with(
                '',
                null,
                'agent',
                $this->callback(function (array $params) use ($tools): bool {
                    $this->assertSame($tools, $params['tools']);
                    $this->assertSame(0.25, $params['temperature']);
                    $this->assertSame(2048, $params['max_tokens']);
                    $this->assertTrue($params['is_backend']);
                    $this->assertCount(2, $params['messages']);
                    $this->assertSame('system', $params['messages'][0]['role']);
                    $this->assertSame('user', $params['messages'][1]['role']);
                    $this->assertStringContainsString('Original prompt', $params['messages'][1]['content']);
                    return true;
                })
            )
            ->willReturn([
                'content' => 'Final reply',
                'tool_calls' => [],
                'model' => 'mock-model',
            ]);

        $this->memoryService
            ->expects($this->once())
            ->method('extractAndSave')
            ->with($this->isInstanceOf(AgentResult::class), $session);

        $result = $this->engine->execute('Original prompt', $role, $session);

        $this->assertTrue($result->success, (string)$result->error);
        $this->assertSame('Final reply', $result->content);
        $this->assertSame('role-code', $result->agentCode);
        $this->assertSame('mock-model', $result->modelCode);
        $this->assertCount(2, $capturedWrites);
        $this->assertSame(AgentChatMessage::ROLE_USER, $capturedWrites[0]['role']);
        $this->assertSame('Original prompt', $capturedWrites[0]['content']);
        $this->assertSame(AgentChatMessage::ROLE_ASSISTANT, $capturedWrites[1]['role']);
        $this->assertSame('Final reply', $capturedWrites[1]['content']);
    }

    public function testExecuteProcessesToolLoopAndPersistsAssistantToolRequest(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $skillModel = $this->createMock(AgentSkill::class);
        $tools = [
            [
                'name' => 'demo.skill',
                'description' => 'Demo skill',
                'parameters' => ['type' => 'object', 'properties' => ['value' => ['type' => 'integer']]],
            ],
        ];
        $assistantToolCalls = [[
            'id' => 'tool-call-1',
            'type' => 'function',
            'function' => [
                'name' => 'demo.skill',
                'arguments' => '{"value":42}',
            ],
        ]];
        $capturedWrites = [];
        $buildInvocation = 0;
        $aiInvocation = 0;

        $this->memoryService
            ->expects($this->once())
            ->method('getRelevantMemories')
            ->with('ctx-1', 5)
            ->willReturn([]);

        $this->contextBuilder
            ->expects($this->exactly(2))
            ->method('build')
            ->willReturnCallback(function () use (&$buildInvocation, $assistantToolCalls): array {
                $buildInvocation++;

                if ($buildInvocation === 1) {
                    return [
                        ['role' => 'system', 'content' => 'sys'],
                        ['role' => 'user', 'content' => 'old'],
                    ];
                }

                return [
                    ['role' => 'system', 'content' => 'sys'],
                    ['role' => 'user', 'content' => 'Adapted'],
                    ['role' => 'assistant', 'content' => '', 'tool_calls' => $assistantToolCalls],
                    ['role' => 'tool', 'content' => '{"handled":true,"value":42}', 'tool_call_id' => 'tool-call-1'],
                ];
            });

        $this->skillManager
            ->expects($this->exactly(2))
            ->method('getToolsForRole')
            ->with($role)
            ->willReturn($tools);

        $skillModel
            ->method('getData')
            ->willReturnCallback(static function (string $field): mixed {
                if ($field === AgentSkill::schema_fields_CLASS_NAME) {
                    return AgentEngineTestSkill::class;
                }

                return null;
            });

        $this->skillManager
            ->expects($this->once())
            ->method('getSkill')
            ->with('demo.skill')
            ->willReturn($skillModel);

        $this->permissionValidator
            ->expects($this->once())
            ->method('validate')
            ->with('demo.skill', ['value' => 42], $role)
            ->willReturn(true);

        $this->sessionManager
            ->expects($this->exactly(4))
            ->method('addMessage')
            ->willReturnCallback(function (
                AgentChatSession $passedSession,
                string $messageRole,
                string $content,
                array $toolCalls = [],
                string $toolName = '',
                string $toolCallId = ''
            ) use (&$capturedWrites, $messageRecord) {
                $capturedWrites[] = [
                    'role' => $messageRole,
                    'content' => $content,
                    'tool_calls' => $toolCalls,
                    'tool_name' => $toolName,
                    'tool_call_id' => $toolCallId,
                ];

                return $messageRecord;
            });

        $this->aiService
            ->expects($this->exactly(2))
            ->method('generateStructured')
            ->willReturnCallback(function (
                string $prompt,
                ?string $modelCode,
                ?string $scenarioCode,
                array $params
            ) use (&$aiInvocation, $tools, $assistantToolCalls): array {
                $aiInvocation++;
                $this->assertSame('', $prompt);
                $this->assertNull($modelCode);
                $this->assertSame('agent', $scenarioCode);
                $this->assertSame($tools, $params['tools']);

                if ($aiInvocation === 1) {
                    $this->assertCount(2, $params['messages']);
                    return [
                        'content' => '',
                        'tool_calls' => [[
                            'id' => 'tool-call-1',
                            'name' => 'demo.skill',
                            'arguments' => ['value' => 42],
                        ]],
                        'assistant_message' => [
                            'role' => 'assistant',
                            'content' => '',
                            'tool_calls' => $assistantToolCalls,
                        ],
                    ];
                }

                $this->assertCount(4, $params['messages']);
                $this->assertSame('tool', $params['messages'][3]['role']);
                return [
                    'content' => 'Tool loop final reply',
                    'tool_calls' => [],
                    'assistant_message' => [
                        'role' => 'assistant',
                        'content' => 'Tool loop final reply',
                    ],
                ];
            });

        $this->memoryService
            ->expects($this->once())
            ->method('extractAndSave')
            ->with($this->callback(static function (AgentResult $result): bool {
                return $result->content === 'Tool loop final reply' && $result->iterations === 1;
            }), $session);

        $result = $this->engine->execute('Need a tool', $role, $session);

        $this->assertTrue($result->success, (string)$result->error);
        $this->assertSame('Tool loop final reply', $result->content);
        $this->assertSame(1, $result->iterations);
        $this->assertCount(4, $capturedWrites);
        $this->assertSame(AgentChatMessage::ROLE_USER, $capturedWrites[0]['role']);
        $this->assertSame(AgentChatMessage::ROLE_ASSISTANT, $capturedWrites[1]['role']);
        $this->assertSame($assistantToolCalls, $capturedWrites[1]['tool_calls']);
        $this->assertSame(AgentChatMessage::ROLE_TOOL, $capturedWrites[2]['role']);
        $this->assertSame('demo.skill', $capturedWrites[2]['tool_name']);
        $this->assertSame('tool-call-1', $capturedWrites[2]['tool_call_id']);
        $this->assertStringContainsString('"handled":true', $capturedWrites[2]['content']);
        $this->assertSame(AgentChatMessage::ROLE_ASSISTANT, $capturedWrites[3]['role']);
        $this->assertSame('Tool loop final reply', $capturedWrites[3]['content']);
    }

    public function testExecuteHumanizesInternalContractErrors(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);

        $this->memoryService
            ->expects($this->once())
            ->method('getRelevantMemories')
            ->willReturn([]);

        $this->contextBuilder
            ->expects($this->once())
            ->method('build')
            ->willReturn([
                ['role' => 'system', 'content' => 'sys'],
                ['role' => 'user', 'content' => 'old'],
            ]);

        $this->skillManager
            ->expects($this->once())
            ->method('getToolsForRole')
            ->with($role)
            ->willReturn([]);

        // BUG-61 后语义：失败回合除 user 行外追加一行失败留痕 assistant
        // （meta finish=error，内容带 ⚠ 回合失败前缀）——回合不蒸发。
        $capturedWrites = [];
        $this->sessionManager
            ->expects($this->exactly(2))
            ->method('addMessage')
            ->willReturnCallback(function (
                AgentChatSession $passedSession,
                string $messageRole,
                string $content,
                array $toolCalls = [],
                string $toolName = '',
                string $toolCallId = '',
                array $meta = []
            ) use (&$capturedWrites, $messageRecord) {
                $capturedWrites[] = [
                    'role' => $messageRole,
                    'content' => $content,
                    'meta' => $meta,
                ];
                return $messageRecord;
            });

        $this->aiService
            ->expects($this->once())
            ->method('generateStructured')
            ->willThrowException(new RuntimeException('QueryProviderInterface mismatch in legacy executeAgent() path'));

        $this->memoryService
            ->expects($this->never())
            ->method('extractAndSave');

        $result = $this->engine->execute('提示词', $role, $session);

        $this->assertFalse($result->success);
        $this->assertSame(
            'The AI assistant is not fully configured yet. Please configure an AI model and provider account first.',
            $result->error
        );
        $this->assertCount(2, $capturedWrites);
        $this->assertSame(AgentChatMessage::ROLE_USER, $capturedWrites[0]['role']);
        $this->assertSame('提示词', $capturedWrites[0]['content']);
        $this->assertSame(AgentChatMessage::ROLE_ASSISTANT, $capturedWrites[1]['role']);
        $this->assertStringStartsWith('⚠ 回合失败：', $capturedWrites[1]['content']);
        $metaJson = $capturedWrites[1]['meta']['meta_json'] ?? [];
        $this->assertSame('error', $metaJson['finish'] ?? null);
    }

    public function testExecuteSkipsPersistenceWhenSuccessContentIsEmpty(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);

        $this->memoryService
            ->expects($this->once())
            ->method('getRelevantMemories')
            ->willReturn([]);

        $this->contextBuilder
            ->expects($this->once())
            ->method('build')
            ->willReturn([
                ['role' => 'system', 'content' => 'sys'],
                ['role' => 'user', 'content' => 'old'],
            ]);

        $this->skillManager
            ->expects($this->once())
            ->method('getToolsForRole')
            ->with($role)
            ->willReturn([]);

        // BUG-61 端到端语义：provider 空响应 → assertNonEmptyResponse 拦截 →
        // resilience 退避重试与 failover 级联（mock 下无候选）→ 耗尽失败 →
        // 失败留痕行（⚠ 回合失败：empty_success…，meta finish=error）。
        // 账本永无「空字面 assistant 幽灵行」——失败是显式可读说明。
        $capturedWrites = [];
        $this->sessionManager
            ->method('addMessage')
            ->willReturnCallback(function (
                AgentChatSession $passedSession,
                string $messageRole,
                string $content,
                array $toolCalls = [],
                string $toolName = '',
                string $toolCallId = '',
                array $meta = []
            ) use (&$capturedWrites, $messageRecord) {
                $capturedWrites[] = ['role' => $messageRole, 'content' => $content, 'meta' => $meta];
                return $messageRecord;
            });

        $this->aiService
            ->method('generateStructured')
            ->willReturn([
                'content' => '',
                'tool_calls' => [],
                'model' => 'mock-model',
            ]);

        $result = $this->engine->execute('提示词', $role, $session);

        $assistantWrites = array_values(array_filter(
            $capturedWrites,
            static fn(array $w): bool => $w['role'] === AgentChatMessage::ROLE_ASSISTANT
        ));
        // 空字面行绝笔：任何 assistant 行都必须非空（失败留痕说明或真实内容）
        foreach ($assistantWrites as $w) {
            $this->assertNotSame('', trim($w['content']), 'empty-content assistant row must not be persisted');
        }
        if (!$result->success) {
            // 级联耗尽失败：留痕行必须存在且带错误前缀+finish=error meta
            $this->assertCount(1, $assistantWrites);
            $this->assertStringStartsWith('⚠ 回合失败：', $assistantWrites[0]['content']);
            $this->assertSame('error', ($assistantWrites[0]['meta']['meta_json'] ?? [])['finish'] ?? null);
        }
        $this->assertSame(AgentChatMessage::ROLE_USER, $capturedWrites[0]['role']);
    }

    public function testExecuteDegradesWhenToolCallCannotBeCompleted(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $tools = [[
            'name' => 'demo.skill',
            'description' => 'Demo skill',
            'parameters' => ['type' => 'object', 'properties' => []],
        ]];
        $assistantToolCalls = [[
            'id' => 'tool-call-fail',
            'type' => 'function',
            'function' => [
                'name' => 'demo.skill',
                'arguments' => '{"value":7}',
            ],
        ]];
        $capturedWrites = [];

        $this->memoryService
            ->expects($this->once())
            ->method('getRelevantMemories')
            ->willReturn([]);

        $this->contextBuilder
            ->expects($this->exactly(2))
            ->method('build')
            ->willReturn([
                ['role' => 'system', 'content' => 'sys'],
                ['role' => 'user', 'content' => 'old'],
            ]);

        $this->skillManager
            ->expects($this->exactly(2))
            ->method('getToolsForRole')
            ->with($role)
            ->willReturn($tools);

        $this->skillManager
            ->expects($this->once())
            ->method('getSkill')
            ->with('demo.skill')
            ->willReturn(null);

        $this->permissionValidator
            ->expects($this->never())
            ->method('validate');

        $this->sessionManager
            ->expects($this->exactly(4))
            ->method('addMessage')
            ->willReturnCallback(function (
                AgentChatSession $passedSession,
                string $messageRole,
                string $content,
                array $toolCalls = [],
                string $toolName = '',
                string $toolCallId = ''
            ) use (&$capturedWrites, $messageRecord) {
                $capturedWrites[] = [
                    'role' => $messageRole,
                    'content' => $content,
                    'tool_calls' => $toolCalls,
                    'tool_name' => $toolName,
                    'tool_call_id' => $toolCallId,
                ];

                return $messageRecord;
            });

        $this->aiService
            ->expects($this->exactly(2))
            ->method('generateStructured')
            ->willReturnOnConsecutiveCalls(
                [
                    'content' => '',
                    'tool_calls' => [[
                        'id' => 'tool-call-fail',
                        'name' => 'demo.skill',
                        'arguments' => ['value' => 7],
                    ]],
                    'assistant_message' => [
                        'role' => 'assistant',
                        'content' => '',
                        'tool_calls' => $assistantToolCalls,
                    ],
                ],
                [
                    'content' => '没有找到该工具，我用已有能力回答。',
                    'tool_calls' => [],
                    'assistant_message' => [
                        'role' => 'assistant',
                        'content' => '没有找到该工具，我用已有能力回答。',
                    ],
                ]
            );

        $this->memoryService
            ->expects($this->once())
            ->method('extractAndSave');

        $result = $this->engine->execute('Need unavailable tool', $role, $session);

        // 新行为规格（REQ-045）：工具缺失同样回喂续跑，审计链完整
        $this->assertTrue($result->success);
        $this->assertSame('没有找到该工具，我用已有能力回答。', $result->content);
        $this->assertCount(4, $capturedWrites);
        $this->assertSame(AgentChatMessage::ROLE_USER, $capturedWrites[0]['role']);
        $this->assertSame(AgentChatMessage::ROLE_ASSISTANT, $capturedWrites[1]['role']);
        $this->assertSame(AgentChatMessage::ROLE_TOOL, $capturedWrites[2]['role']);
        $this->assertStringContainsString('Skill not found', $capturedWrites[2]['content']);
        $this->assertSame(AgentChatMessage::ROLE_ASSISTANT, $capturedWrites[3]['role']);
    }

    public function testExecuteDegradesWhenPermissionValidatorRejectsToolCall(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $skillModel = $this->createMock(AgentSkill::class);
        $tools = [[
            'name' => 'demo.skill',
            'description' => 'Demo skill',
            'parameters' => ['type' => 'object', 'properties' => []],
        ]];
        $assistantToolCalls = [[
            'id' => 'tool-call-denied',
            'type' => 'function',
            'function' => [
                'name' => 'demo.skill',
                'arguments' => '{"value":99}',
            ],
        ]];
        $capturedWrites = [];

        $this->memoryService
            ->expects($this->once())
            ->method('getRelevantMemories')
            ->willReturn([]);

        $this->contextBuilder
            ->expects($this->exactly(2))
            ->method('build')
            ->willReturn([
                ['role' => 'system', 'content' => 'sys'],
                ['role' => 'user', 'content' => 'old'],
            ]);

        $this->skillManager
            ->expects($this->exactly(2))
            ->method('getToolsForRole')
            ->with($role)
            ->willReturn($tools);

        $this->skillManager
            ->expects($this->once())
            ->method('getSkill')
            ->with('demo.skill')
            ->willReturn($skillModel);

        $this->permissionValidator
            ->expects($this->once())
            ->method('validate')
            ->with('demo.skill', ['value' => 99], $role)
            ->willReturn(false);

        $this->sessionManager
            ->expects($this->exactly(4))
            ->method('addMessage')
            ->willReturnCallback(function (
                AgentChatSession $passedSession,
                string $messageRole,
                string $content,
                array $toolCalls = [],
                string $toolName = '',
                string $toolCallId = ''
            ) use (&$capturedWrites, $messageRecord) {
                $capturedWrites[] = [
                    'role' => $messageRole,
                    'content' => $content,
                    'tool_calls' => $toolCalls,
                    'tool_name' => $toolName,
                    'tool_call_id' => $toolCallId,
                ];

                return $messageRecord;
            });

        $this->aiService
            ->expects($this->exactly(2))
            ->method('generateStructured')
            ->willReturnOnConsecutiveCalls(
                [
                    'content' => '',
                    'tool_calls' => [[
                        'id' => 'tool-call-denied',
                        'name' => 'demo.skill',
                        'arguments' => ['value' => 99],
                    ]],
                    'assistant_message' => [
                        'role' => 'assistant',
                        'content' => '',
                        'tool_calls' => $assistantToolCalls,
                    ],
                ],
                [
                    'content' => '该工具没有权限，我换个方式帮你。',
                    'tool_calls' => [],
                    'assistant_message' => [
                        'role' => 'assistant',
                        'content' => '该工具没有权限，我换个方式帮你。',
                    ],
                ]
            );

        $this->memoryService
            ->expects($this->once())
            ->method('extractAndSave');

        // 权限审批链立法后（2026-12-01）：web 交互会话 validate 失败先进授权询问链——
        // partial-mock 替身审批 DB 落行与 120s 轮询（用户「拒绝」立即返回），
        // 否则真实审批行写入 + 轮询会把单测拖进两分钟死等。
        $engine = $this->getMockBuilder(AgentEngine::class)
            ->setConstructorArgs([
                $this->aiService,
                $this->sessionManager,
                $this->memoryService,
                $this->skillManager,
                $this->permissionValidator,
                $this->contextBuilder,
                $this->toolCallModel,
            ])
            ->onlyMethods(['insertApprovalRow', 'awaitApprovalDecision'])
            ->getMock();
        $engine->method('insertApprovalRow')->willReturn(true);
        $engine->method('awaitApprovalDecision')->willReturn('denied');

        $result = $engine->execute('Need denied tool', $role, $session);

        // 新行为规格（REQ-045）：工具被拒不再灭回合——错误作为 tool 结果回喂，
        // 模型续跑给出解释性回答；审计链完整（user/assistant载体/tool行/最终回答）
        $this->assertTrue($result->success);
        $this->assertSame('该工具没有权限，我换个方式帮你。', $result->content);
        $this->assertCount(4, $capturedWrites);
        $this->assertSame(AgentChatMessage::ROLE_USER, $capturedWrites[0]['role']);
        $this->assertSame(AgentChatMessage::ROLE_ASSISTANT, $capturedWrites[1]['role']);
        $this->assertSame($assistantToolCalls, $capturedWrites[1]['tool_calls']);
        $this->assertSame(AgentChatMessage::ROLE_TOOL, $capturedWrites[2]['role']);
        $this->assertSame('demo.skill', $capturedWrites[2]['tool_name']);
        $this->assertSame('tool-call-denied', $capturedWrites[2]['tool_call_id']);
        $this->assertStringContainsString('Permission denied', $capturedWrites[2]['content']);
        $this->assertSame(AgentChatMessage::ROLE_ASSISTANT, $capturedWrites[3]['role']);
    }

    public function testExecuteFailsWhenToolLoopExceedsMaximumIterations(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $skillModel = $this->createMock(AgentSkill::class);
        $toolCalls = [[
            'id' => 'loop-tool-call',
            'type' => 'function',
            'function' => [
                'name' => 'demo.skill',
                'arguments' => '{"value":1}',
            ],
        ]];

        $this->memoryService
            ->expects($this->once())
            ->method('getRelevantMemories')
            ->willReturn([]);

        $this->contextBuilder
            ->expects($this->exactly(6))
            ->method('build')
            ->willReturn([
                ['role' => 'system', 'content' => 'sys'],
                ['role' => 'user', 'content' => 'loop'],
            ]);

        $this->skillManager
            ->expects($this->exactly(6))
            ->method('getToolsForRole')
            ->with($role)
            ->willReturn([[
                'name' => 'demo.skill',
                'description' => 'Demo skill',
                'parameters' => ['type' => 'object', 'properties' => ['value' => ['type' => 'integer']]],
            ]]);

        $skillModel
            ->method('getData')
            ->willReturnCallback(static function (string $field): mixed {
                if ($field === AgentSkill::schema_fields_CLASS_NAME) {
                    return AgentEngineTestSkill::class;
                }

                return null;
            });

        $this->skillManager
            ->expects($this->exactly(5))
            ->method('getSkill')
            ->with('demo.skill')
            ->willReturn($skillModel);

        $this->permissionValidator
            ->expects($this->exactly(5))
            ->method('validate')
            ->with('demo.skill', ['value' => 1], $role)
            ->willReturn(true);

        $this->sessionManager
            ->expects($this->exactly(11))
            ->method('addMessage')
            ->willReturn($messageRecord);

        $this->aiService
            ->expects($this->exactly(6))
            ->method('generateStructured')
            ->willReturn([
                'content' => '',
                'tool_calls' => [[
                    'id' => 'loop-tool-call',
                    'name' => 'demo.skill',
                    'arguments' => ['value' => 1],
                ]],
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => $toolCalls,
                ],
            ]);

        $this->memoryService
            ->expects($this->never())
            ->method('extractAndSave');

        $result = $this->engine->execute('Loop forever', $role, $session);

        $this->assertFalse($result->success);
        $this->assertSame(
            \Weline\Agent\Service\AgentEngine::ERR_MSG_ITERATION_CAP,
            $result->error
        );
    }

    /**
     * BUG-218（2026-12-01 R108）：簿记批次迭代豁免——todo.write/todo.read 纯记账
     * 调用不消耗迭代预算。flow49 n1 实证 30 迭代中 21 次被 todo 记账吃掉，真正
     * 干活只剩 ~9 次。记账→干活→记账交替场景：仅 demo.skill 批计 1 次迭代，
     * 两个 todo 批均豁免（work batch 清零连豁免计数，第二个 todo 重新享受豁免）。
     */
    public function testBookkeepingOnlyBatchesAreExemptFromIterationCount(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'work'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([[
            'name' => 'demo.skill',
            'description' => 'Demo skill',
            'parameters' => ['type' => 'object', 'properties' => ['value' => ['type' => 'integer']]],
        ]]);
        // 技能执行与否不影响批次组成判定——宽松 mock（找不到技能也回喂错误继续循环）
        $this->skillManager->method('getSkill')->willReturn(null);
        $this->permissionValidator->method('validate')->willReturn(true);
        $this->sessionManager->method('addMessage')->willReturn($messageRecord);
        
        // 剧本：todo.write（豁免）→ demo.skill（计 1）→ todo.write（streak 已清零，豁免）→ 收尾
        $script = [
            [['id' => 'tc-todo-1', 'name' => 'todo.write', 'arguments' => ['todos' => []]]],
            [['id' => 'tc-work-1', 'name' => 'demo.skill', 'arguments' => ['value' => 1]]],
            [['id' => 'tc-todo-2', 'name' => 'todo.write', 'arguments' => ['todos' => []]]],
            [], // 无工具=终稿
        ];
        $round = 0;
        $this->aiService
            ->expects($this->exactly(4))
            ->method('generateStructured')
            ->willReturnCallback(function () use (&$round, $script): array {
                $toolCalls = $script[$round];
                $round++;
                $isFinal = $toolCalls === [];
                return [
                    'content' => $isFinal ? 'All done' : '',
                    'tool_calls' => $toolCalls,
                    'assistant_message' => [
                        'role' => 'assistant',
                        'content' => $isFinal ? 'All done' : '',
                        'tool_calls' => array_map(static function (array $tc): array {
                            return [
                                'id' => $tc['id'],
                                'type' => 'function',
                                'function' => [
                                    'name' => $tc['name'],
                                    'arguments' => json_encode($tc['arguments']),
                                ],
                            ];
                        }, $toolCalls),
                    ],
                ];
            });

        $result = $this->engine->execute('Do work with todo bookkeeping', $role, $session);

        $this->assertTrue($result->success, (string)$result->error);
        // 3 轮工具调用（todo/demo/todo）只计 1 次迭代——两个 todo 批均豁免
        $this->assertSame(1, $result->iterations);
    }

    /**
     * BUG-218 死循环防护契约：连续簿记豁免上限 2——纯 todo 死循环第 3 连起
     * 照常计数，最终仍烧到 maxIterations 终止（防纯记账循环永不触顶）。
     * max=5 默认下：批 1/2 豁免，批 3-7 各计 1 次 → 8 次 LLM 调用后以
     * iteration-cap 失败收尾（无豁免时只需 6 次调用，差值 2 即豁免额度）。
     */
    public function testConsecutiveBookkeepingBatchesCappedByStreakLimit(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'loop'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([]);
        $this->skillManager->method('getSkill')->willReturn(null);
        $this->permissionValidator->method('validate')->willReturn(true);
        $this->sessionManager->method('addMessage')->willReturn($messageRecord);
        $this->memoryService->expects($this->never())->method('extractAndSave');

        $this->aiService
            ->expects($this->exactly(8)) // 首发 + 7 轮簿记批（2 豁免 + 5 计数触顶）
            ->method('generateStructured')
            ->willReturn([
                'content' => '',
                'tool_calls' => [[
                    'id' => 'tc-todo-loop',
                    'name' => 'todo.write',
                    'arguments' => ['todos' => []],
                ]],
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [[
                        'id' => 'tc-todo-loop',
                        'type' => 'function',
                        'function' => [
                            'name' => 'todo.write',
                            'arguments' => '{"todos":[]}',
                        ],
                    ]],
                ],
            ]);

        $result = $this->engine->execute('Todo loop forever', $role, $session);

        $this->assertFalse($result->success);
        $this->assertSame(
            \Weline\Agent\Service\AgentEngine::ERR_MSG_ITERATION_CAP,
            $result->error
        );
        $this->assertSame(5, $result->iterations);
    }

    /**
     * BUG-218 混合批次契约：批次含任何实质工具即 work batch——todo+demo 混合
     * 批照常计迭代且清零连豁免计数（防「干活工具搭簿记便车」稀释语义）。
     */
    public function testMixedBatchCountsAsWorkIteration(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'work'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([]);
        $this->skillManager->method('getSkill')->willReturn(null);
        $this->permissionValidator->method('validate')->willReturn(true);
        $this->sessionManager->method('addMessage')->willReturn($messageRecord);
        
        $script = [
            // 混合批：todo.write + demo.skill 同批
            [
                ['id' => 'tc-mix-todo', 'name' => 'todo.write', 'arguments' => ['todos' => []]],
                ['id' => 'tc-mix-work', 'name' => 'demo.skill', 'arguments' => ['value' => 1]],
            ],
            [], // 终稿
        ];
        $round = 0;
        $this->aiService
            ->expects($this->exactly(2))
            ->method('generateStructured')
            ->willReturnCallback(function () use (&$round, $script): array {
                $toolCalls = $script[$round];
                $round++;
                $isFinal = $toolCalls === [];
                return [
                    'content' => $isFinal ? 'done' : '',
                    'tool_calls' => $toolCalls,
                    'assistant_message' => [
                        'role' => 'assistant',
                        'content' => $isFinal ? 'done' : '',
                        'tool_calls' => array_map(static function (array $tc): array {
                            return [
                                'id' => $tc['id'],
                                'type' => 'function',
                                'function' => [
                                    'name' => $tc['name'],
                                    'arguments' => json_encode($tc['arguments']),
                                ],
                            ];
                        }, $toolCalls),
                    ],
                ];
            });

        $result = $this->engine->execute('Mixed batch', $role, $session);

        $this->assertTrue($result->success, (string)$result->error);
        $this->assertSame(1, $result->iterations, '混合批含实质工具必须计迭代——簿记不得搭便车');
    }

    /**
     * BUG-132：max-iteration 失败保留最佳部分成果——循环期最长非幻觉正文回填 content。
     */
    public function testMaxIterationFailurePreservesBestPartialContent(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $skillModel = $this->createMock(AgentSkill::class);
        $toolCalls = [[
            'id' => 'loop-tool-call',
            'type' => 'function',
            'function' => [
                'name' => 'demo.skill',
                'arguments' => '{"value":1}',
            ],
        ]];

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'loop'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([[
            'name' => 'demo.skill',
            'description' => 'Demo skill',
            'parameters' => ['type' => 'object', 'properties' => ['value' => ['type' => 'integer']]],
        ]]);
        $skillModel->method('getData')->willReturnCallback(static function (string $field): mixed {
            return $field === AgentSkill::schema_fields_CLASS_NAME ? AgentEngineTestSkill::class : null;
        });
        $this->skillManager->method('getSkill')->willReturn($skillModel);
        $this->permissionValidator->method('validate')->willReturn(true);
        $this->sessionManager->method('addMessage')->willReturn($messageRecord);
        $this->memoryService->expects($this->never())->method('extractAndSave');

        // 逐轮回吐：各轮伴生叙述不同长度——最长者应被保留为部分成果
        $commentaries = [
            '开始处理',
            '第一步完成：已生成框架结构，包含三个章节的骨架与全部素材清单，接下来继续填充细节内容',
            '继续',
            '收尾中',
            '还差一步',
            '最后',
        ];
        $round = 0;
        $this->aiService->method('generateStructured')->willReturnCallback(function () use (&$round, $commentaries, $toolCalls) {
            $content = $commentaries[$round % count($commentaries)];
            $round++;
            return [
                'content' => $content,
                'tool_calls' => [[
                    'id' => 'loop-tool-call',
                    'name' => 'demo.skill',
                    'arguments' => ['value' => 1],
                ]],
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => $content,
                    'tool_calls' => $toolCalls,
                ],
            ];
        });

        $result = $this->engine->execute('Loop forever', $role, $session);

        $this->assertFalse($result->success);
        $this->assertSame(
            \Weline\Agent\Service\AgentEngine::ERR_MSG_ITERATION_CAP,
            $result->error
        );
        // 最长伴生叙述被保留为部分成果（content 不再是真空）
        $this->assertSame(
            '第一步完成：已生成框架结构，包含三个章节的骨架与全部素材清单，接下来继续填充细节内容',
            $result->content
        );
    }

    /**
     * BUG-132 反向锁定：幻觉仿写正文不得作为部分成果保留（防污染下游）。
     */
    public function testMaxIterationSkipsHallucinatedPartialContent(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $skillModel = $this->createMock(AgentSkill::class);
        $toolCalls = [[
            'id' => 'loop-tool-call',
            'type' => 'function',
            'function' => [
                'name' => 'demo.skill',
                'arguments' => '{"value":1}',
            ],
        ]];

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'loop'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([[
            'name' => 'demo.skill',
            'description' => 'Demo skill',
            'parameters' => ['type' => 'object', 'properties' => ['value' => ['type' => 'integer']]],
        ]]);
        $skillModel->method('getData')->willReturnCallback(static function (string $field): mixed {
            return $field === AgentSkill::schema_fields_CLASS_NAME ? AgentEngineTestSkill::class : null;
        });
        $this->skillManager->method('getSkill')->willReturn($skillModel);
        $this->permissionValidator->method('validate')->willReturn(true);
        $this->sessionManager->method('addMessage')->willReturn($messageRecord);
        $this->memoryService->expects($this->never())->method('extractAndSave');

        // 唯一伴生正文是信封碎片幻觉（BUG-129 特征）——不得保留
        $hallucContent = '好的"}}{"action":"completion';
        $this->aiService->method('generateStructured')->willReturn([
            'content' => $hallucContent,
            'tool_calls' => [[
                'id' => 'loop-tool-call',
                'name' => 'demo.skill',
                'arguments' => ['value' => 1],
            ]],
            'assistant_message' => [
                'role' => 'assistant',
                'content' => $hallucContent,
                'tool_calls' => $toolCalls,
            ],
        ]);

        $result = $this->engine->execute('Loop forever', $role, $session);

        $this->assertFalse($result->success);
        $this->assertSame('', $result->content);
    }

    public function testExecuteStreamYieldsSingleFinalChunk(): void
    {
        $engine = $this->getMockBuilder(AgentEngine::class)
            ->setConstructorArgs([
                $this->aiService,
                $this->sessionManager,
                $this->memoryService,
                $this->skillManager,
                $this->permissionValidator,
                $this->contextBuilder,
                $this->toolCallModel,
            ])
            ->onlyMethods(['execute'])
            ->getMock();

        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $streamed = [];

        $engine
            ->expects($this->once())
            ->method('execute')
            ->with('Stream prompt', $role, $session)
            ->willReturn(new AgentResult(
                content: 'streamed-once',
                success: true
            ));

        $chunks = iterator_to_array($engine->executeStream('Stream prompt', $role, $session, function (string $chunk) use (&$streamed): void {
            $streamed[] = $chunk;
        }));

        $this->assertSame(['streamed-once'], $chunks);
        $this->assertSame(['streamed-once'], $streamed);
    }

    public function testExecuteStreamYieldsErrorChunkForFailedExecution(): void
    {
        $engine = $this->getMockBuilder(AgentEngine::class)
            ->setConstructorArgs([
                $this->aiService,
                $this->sessionManager,
                $this->memoryService,
                $this->skillManager,
                $this->permissionValidator,
                $this->contextBuilder,
                $this->toolCallModel,
            ])
            ->onlyMethods(['execute'])
            ->getMock();

        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $streamed = [];

        $engine
            ->expects($this->once())
            ->method('execute')
            ->with('Stream prompt', $role, $session)
            ->willReturn(new AgentResult(
                content: '',
                success: false,
                error: 'Permission denied'
            ));

        $chunks = iterator_to_array($engine->executeStream('Stream prompt', $role, $session, function (string $chunk) use (&$streamed): void {
            $streamed[] = $chunk;
        }));

        $this->assertSame(['[ERROR] Permission denied'], $chunks);
        $this->assertSame(['[ERROR] Permission denied'], $streamed);
    }

    /* ---------- BUG-129 幻觉仿写熔断判据契约（isHallucinatedToolContent） ---------- */

    private function invokeHallucDetection(string $content): bool
    {
        $ref = new \ReflectionMethod(AgentEngine::class, 'isHallucinatedToolContent');
        $ref->setAccessible(true);
        return (bool)$ref->invoke($this->engine, $content);
    }

    public function testHallucDetectsTruncatedEnvelopeFragment(): void
    {
        // BUG-129 实证原型：flow run126 p1 节点原始产出——截断信封碎片穿透旧判据
        $this->assertTrue($this->invokeHallucDetection('好的"}}{"action":"completion'));
    }

    public function testHallucDetectsSmashedEnvelopeConcatenation(): void
    {
        // 对象连击签名：两个 JSON 对象无分隔黏连
        $this->assertTrue($this->invokeHallucDetection('{"content":"好的"}}{"action":"completion"}'));
    }

    public function testHallucDetectsContinueEnvelopeValue(): void
    {
        $this->assertTrue($this->invokeHallucDetection('正文前缀{"action":"continue","args":{}}'));
    }

    public function testHallucIgnoresPlainContent(): void
    {
        // 纯文本问答不误伤
        $this->assertFalse($this->invokeHallucDetection('好的'));
        $this->assertFalse($this->invokeHallucDetection('这是一份完整的茶饮行业分析报告，包含市场规模等五个章节。'));
    }

    public function testHallucIgnoresLegitimateJsonProse(): void
    {
        // 正文讲解 JSON 但无协议信封形态不误伤
        $this->assertFalse($this->invokeHallucDetection('接口返回格式是 {"code":0,"data":{}} 这样的对象'));
        $this->assertFalse($this->invokeHallucDetection('动作字段写作 action，取值示例见文档'));
    }

    /**
     * BUG-148（2026-11-30）：模型把点号技能名改写为下划线形态（demo_skill）
     * 时，归一化容错映射到真实注册码 demo.skill 正常执行，且 tool 回执
     * content 前置纠错信号（错误名→正确名）——wire 里模型只见到自己编的
     * 错误名，无纠错信号则下一迭代照犯。多义前缀（demo）不得错派。
     */
    public function testHallucinatedSkillNameResolvesFuzzyAndFeedsCorrectionBack(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $capturedWrites = [];

        // 启用技能集：demo.skill（demo_skill 的归一化目标）
        $skillModel = $this->createMock(AgentSkill::class);
        $skillModel->method('getData')->willReturnCallback(static function (string $field): mixed {
            return match ($field) {
                AgentSkill::schema_fields_CLASS_NAME => AgentEngineTestSkill::class,
                AgentSkill::schema_fields_CODE => 'demo.skill',
                default => null,
            };
        });

        // 专用 skillManager：getSkill 只认注册码（幻觉名首次查询返回 null 触发容错），
        // getAllSkills 供给归一化候选集
        $skillManager = $this->getMockBuilder(SkillPackageManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getToolsForRole', 'getSkill', 'getAllSkills'])
            ->getMock();
        $skillManager->method('getToolsForRole')->willReturn([[
            'name' => 'demo.skill',
            'description' => 'Demo skill',
            'parameters' => ['type' => 'object', 'properties' => []],
        ]]);
        $skillManager->method('getAllSkills')->willReturn([$skillModel]);
        $skillManager->method('getSkill')->willReturnCallback(static function (string $code) use ($skillModel) {
            return $code === 'demo.skill' ? $skillModel : null;
        });

        $engine = new AgentEngine(
            aiService: $this->aiService,
            sessionManager: $this->sessionManager,
            memoryService: $this->memoryService,
            skillManager: $skillManager,
            permissionValidator: $this->permissionValidator,
            contextBuilder: $this->contextBuilder,
            toolCallModel: $this->toolCallModel,
        );

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'old'],
        ]);
        $this->permissionValidator->method('validate')->willReturn(true);
        $this->sessionManager->method('addMessage')
            ->willReturnCallback(function (
                AgentChatSession $passedSession,
                string $messageRole,
                string $content
            ) use (&$capturedWrites, $messageRecord) {
                $capturedWrites[] = ['role' => $messageRole, 'content' => $content];
                return $messageRecord;
            });
        $this->memoryService->method('extractAndSave');

        // 模型第一轮幻觉调用下划线形态 demo_skill
        $this->aiService->method('generateStructured')->willReturnOnConsecutiveCalls(
            [
                'content' => '',
                'tool_calls' => [[
                    'id' => 'halluc-tool-call',
                    'name' => 'demo_skill',
                    'arguments' => ['value' => 42],
                ]],
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [[
                        'id' => 'halluc-tool-call',
                        'type' => 'function',
                        'function' => ['name' => 'demo_skill', 'arguments' => '{"value":42}'],
                    ]],
                ],
            ],
            [
                'content' => '工具执行完毕。',
                'tool_calls' => [],
                'assistant_message' => ['role' => 'assistant', 'content' => '工具执行完毕。'],
            ]
        );

        $result = $engine->execute('Run the tool', $role, $session);

        $this->assertTrue($result->success);
        // tool 消息：幻觉名已纠正执行，回执带纠错信号
        $toolWrites = array_values(array_filter($capturedWrites, static fn ($w) => $w['role'] === AgentChatMessage::ROLE_TOOL));
        $this->assertCount(1, $toolWrites);
        $this->assertStringContainsString('demo_skill', $toolWrites[0]['content']);
        $this->assertStringContainsString('demo.skill', $toolWrites[0]['content']);
        $this->assertStringContainsString('纠正', $toolWrites[0]['content']);
        // 技能真实执行：结果载荷里 handled=true/value=42 透传
        $this->assertStringContainsString('"handled":true', $toolWrites[0]['content']);
        $this->assertStringContainsString('"value":42', $toolWrites[0]['content']);
    }

    /**
     * BUG-148 反向锁定：完全不存在且不接近任何技能码的名字，仍然诚实
     * Skill not found——归一化容错不得把无关名错派给真实技能。
     */
    public function testUnresolvableSkillNameStillReportsNotFound(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $capturedWrites = [];

        $skillModel = $this->createMock(AgentSkill::class);
        $skillModel->method('getData')->willReturnCallback(static function (string $field): mixed {
            return match ($field) {
                AgentSkill::schema_fields_CLASS_NAME => AgentEngineTestSkill::class,
                AgentSkill::schema_fields_CODE => 'demo.skill',
                default => null,
            };
        });

        $skillManager = $this->getMockBuilder(SkillPackageManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getToolsForRole', 'getSkill', 'getAllSkills'])
            ->getMock();
        $skillManager->method('getToolsForRole')->willReturn([[
            'name' => 'demo.skill',
            'description' => 'Demo skill',
            'parameters' => ['type' => 'object', 'properties' => []],
        ]]);
        $skillManager->method('getAllSkills')->willReturn([$skillModel]);
        $skillManager->method('getSkill')->willReturnCallback(static function (string $code) use ($skillModel) {
            return $code === 'demo.skill' ? $skillModel : null;
        });

        $engine = new AgentEngine(
            aiService: $this->aiService,
            sessionManager: $this->sessionManager,
            memoryService: $this->memoryService,
            skillManager: $skillManager,
            permissionValidator: $this->permissionValidator,
            contextBuilder: $this->contextBuilder,
            toolCallModel: $this->toolCallModel,
        );

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'old'],
        ]);
        // 无执行面：权限校验不该被触达
        $this->permissionValidator->expects($this->never())->method('validate');
        $this->sessionManager->method('addMessage')
            ->willReturnCallback(function (
                AgentChatSession $passedSession,
                string $messageRole,
                string $content
            ) use (&$capturedWrites, $messageRecord) {
                $capturedWrites[] = ['role' => $messageRole, 'content' => $content];
                return $messageRecord;
            });
        $this->memoryService->method('extractAndSave');

        $this->aiService->method('generateStructured')->willReturnOnConsecutiveCalls(
            [
                'content' => '',
                'tool_calls' => [[
                    'id' => 'ghost-call',
                    'name' => 'teleport_xyz',
                    'arguments' => [],
                ]],
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [[
                        'id' => 'ghost-call',
                        'type' => 'function',
                        'function' => ['name' => 'teleport_xyz', 'arguments' => '{}'],
                    ]],
                ],
            ],
            [
                'content' => '没有该工具，如实告知。',
                'tool_calls' => [],
                'assistant_message' => ['role' => 'assistant', 'content' => '没有该工具，如实告知。'],
            ]
        );

        $result = $engine->execute('Run ghost tool', $role, $session);

        $this->assertTrue($result->success);
        $toolWrites = array_values(array_filter($capturedWrites, static fn ($w) => $w['role'] === AgentChatMessage::ROLE_TOOL));
        $this->assertCount(1, $toolWrites);
        $this->assertStringContainsString('Skill not found', $toolWrites[0]['content']);
        // 未纠正标记：不含纠错信号、不含真实技能执行载荷
        $this->assertStringNotContainsString('纠正', $toolWrites[0]['content']);
        $this->assertStringNotContainsString('"handled":true', $toolWrites[0]['content']);
    }

    /* ---------- 权限审批链契约（2026-12-01 立法：智能体要授权没询问） ---------- */

    /**
     * 部分替身引擎：审批 DB 落行成功 + 轮询立即返回指定决定。
     * 真实审批链是「落行 → SSE 事件 → 120s 轮询」——单测不烧两分钟等超时，
     * 决定由替身直接供给；事件发射留在引擎本体（正是要验收的对象）。
     */
    private function buildApprovalEngine(string $awaitDecision = 'denied'): AgentEngine
    {
        $engine = $this->getMockBuilder(AgentEngine::class)
            ->setConstructorArgs([
                $this->aiService,
                $this->sessionManager,
                $this->memoryService,
                $this->skillManager,
                $this->permissionValidator,
                $this->contextBuilder,
                $this->toolCallModel,
            ])
            ->onlyMethods(['insertApprovalRow', 'awaitApprovalDecision'])
            ->getMock();
        $engine->method('insertApprovalRow')->willReturn(true);
        $engine->method('awaitApprovalDecision')->willReturn($awaitDecision);
        return $engine;
    }

    /** fs 系技能模型替身：filesystem.read 注册权限 fs.read */
    private function createFsSkillModel(): AgentSkill
    {
        $skillModel = $this->createMock(AgentSkill::class);
        $skillModel->method('getPermissionRequired')->willReturn(['fs.read']);
        $skillModel->method('getData')->willReturnCallback(static function (string $field): mixed {
            if ($field === AgentSkill::schema_fields_CLASS_NAME) {
                return AgentEngineTestSkill::class;
            }
            return null;
        });
        return $skillModel;
    }

    /**
     * 交互回合（channel=web 非 unattended）权限拒绝必须发起授权询问：
     * approval_request 事件 kind=permission 且 missing_grants 带建议授权串——
     * 这正是报障「智能体要授权没询问」的修复对象。用户拒绝后终局文案
     * 明示「用户已拒绝」（区别于无人值守的修复指引）。
     */
    public function testInteractivePermissionDenialEmitsPermissionApprovalRequest(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $skillModel = $this->createFsSkillModel();
        $events = [];
        $capturedWrites = [];

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'old'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([[
            'name' => 'filesystem.read',
            'description' => 'Read files',
            'parameters' => ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]],
        ]]);
        $this->skillManager->method('getSkill')->with('filesystem.read')->willReturn($skillModel);
        $this->permissionValidator->method('validate')->willReturn(false);
        $this->sessionManager->method('addMessage')
            ->willReturnCallback(function (
                AgentChatSession $passedSession,
                string $messageRole,
                string $content
            ) use (&$capturedWrites, $messageRecord) {
                $capturedWrites[] = ['role' => $messageRole, 'content' => $content];
                return $messageRecord;
            });
        $this->memoryService->method('extractAndSave');

        $this->aiService->method('generateStructured')->willReturnOnConsecutiveCalls(
            [
                'content' => '',
                'tool_calls' => [[
                    'id' => 'perm-call-1',
                    'name' => 'filesystem.read',
                    'arguments' => ['path' => 'articles/draft.md'],
                ]],
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [[
                        'id' => 'perm-call-1',
                        'type' => 'function',
                        'function' => ['name' => 'filesystem.read', 'arguments' => '{"path":"articles/draft.md"}'],
                    ]],
                ],
            ],
            [
                'content' => '用户拒绝了授权，我无法读取该文件。',
                'tool_calls' => [],
                'assistant_message' => ['role' => 'assistant', 'content' => '用户拒绝了授权，我无法读取该文件。'],
            ]
        );

        $engine = $this->buildApprovalEngine('denied');
        $result = $engine->execute('读取草稿', $role, $session, null, [
            'workspace' => ['root' => '/ws/proj'],
            'on_event' => static function (string $type, array $data) use (&$events): void {
                $events[] = ['type' => $type, 'data' => $data];
            },
        ]);

        $this->assertTrue($result->success, (string)$result->error);

        // 核心断言：approval_request 事件必须带 kind=permission + missing_grants 建议授权串
        $approvalRequests = array_values(array_filter($events, static fn ($e) => $e['type'] === 'approval_request'));
        $this->assertCount(1, $approvalRequests, '交互权限拒绝必须发起一次授权询问事件');
        $payload = $approvalRequests[0]['data'];
        $this->assertSame('permission', $payload['kind'] ?? '', '审批卡必须按 permission 分支渲染');
        $this->assertNotEmpty($payload['missing_grants'] ?? [], 'missing_grants 不能为空——审批卡的授权范围灵魂');
        $this->assertSame('fs.read:@workspace', $payload['missing_grants'][0] ?? '', '工作区内路径应建议 @workspace 符号授权');

        // 用户拒绝：tool 回执文案明示「用户已拒绝」，不诱导重试
        $toolWrites = array_values(array_filter($capturedWrites, static fn ($w) => $w['role'] === AgentChatMessage::ROLE_TOOL));
        $this->assertCount(1, $toolWrites);
        $this->assertStringContainsString('用户已在授权询问中拒绝', $toolWrites[0]['content']);
    }

    /**
     * 无人值守回合（流程节点）：对端无人，不得发起审批——零 approval_request 事件，
     * 终局文案是精确修复指引（缺失权限 + 建议授权串 + role.manage 修复路径），
     * 替代旧版「找管理员授权」死文案。
     */
    public function testUnattendedPermissionDenialGivesFixGuidanceWithoutApproval(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $skillModel = $this->createFsSkillModel();
        $events = [];
        $capturedWrites = [];

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'old'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([[
            'name' => 'filesystem.read',
            'description' => 'Read files',
            'parameters' => ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]],
        ]]);
        $this->skillManager->method('getSkill')->with('filesystem.read')->willReturn($skillModel);
        $this->permissionValidator->method('validate')->willReturn(false);
        $this->sessionManager->method('addMessage')
            ->willReturnCallback(function (
                AgentChatSession $passedSession,
                string $messageRole,
                string $content
            ) use (&$capturedWrites, $messageRecord) {
                $capturedWrites[] = ['role' => $messageRole, 'content' => $content];
                return $messageRecord;
            });
        $this->memoryService->method('extractAndSave');

        $this->aiService->method('generateStructured')->willReturnOnConsecutiveCalls(
            [
                'content' => '',
                'tool_calls' => [[
                    'id' => 'perm-call-u1',
                    'name' => 'filesystem.read',
                    'arguments' => ['path' => 'articles/draft.md'],
                ]],
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [[
                        'id' => 'perm-call-u1',
                        'type' => 'function',
                        'function' => ['name' => 'filesystem.read', 'arguments' => '{"path":"articles/draft.md"}'],
                    ]],
                ],
            ],
            [
                'content' => '权限不足，请按指引修复。',
                'tool_calls' => [],
                'assistant_message' => ['role' => 'assistant', 'content' => '权限不足，请按指引修复。'],
            ]
        );

        // 审批基础设施替身监控：无人值守不得触碰落行与轮询
        $engine = $this->getMockBuilder(AgentEngine::class)
            ->setConstructorArgs([
                $this->aiService,
                $this->sessionManager,
                $this->memoryService,
                $this->skillManager,
                $this->permissionValidator,
                $this->contextBuilder,
                $this->toolCallModel,
            ])
            ->onlyMethods(['insertApprovalRow', 'awaitApprovalDecision'])
            ->getMock();
        $engine->expects($this->never())->method('insertApprovalRow');
        $engine->expects($this->never())->method('awaitApprovalDecision');

        $result = $engine->execute('读取草稿', $role, $session, null, [
            'workspace' => ['root' => '/ws/proj'],
            'unattended' => true,
            'on_event' => static function (string $type, array $data) use (&$events): void {
                $events[] = ['type' => $type, 'data' => $data];
            },
        ]);

        $this->assertTrue($result->success, (string)$result->error);

        // 零授权询问：无人值守对端无人，发起审批只会 120s 死等
        $approvalRequests = array_values(array_filter($events, static fn ($e) => $e['type'] === 'approval_request'));
        $this->assertCount(0, $approvalRequests, '无人值守回合不得发起授权询问');

        // 修复指引文案：缺失权限点名 + 建议授权串 + role.manage 修复路径
        $toolWrites = array_values(array_filter($capturedWrites, static fn ($w) => $w['role'] === AgentChatMessage::ROLE_TOOL));
        $this->assertCount(1, $toolWrites);
        $this->assertStringContainsString('fs.read:@workspace', $toolWrites[0]['content'], '终局文案必须给出建议授权串');
        $this->assertStringContainsString('role.manage', $toolWrites[0]['content'], '终局文案必须指出修复路径');
    }

    /**
     * BUG-228 unattended 记忆提取豁免契约：无人值守回合（巡检/调度/流程节点）
     * 没有任何人类说话，用户事实/偏好数学上不可能产生——提取出来的全是当次
     * 运营状态快照与错误信念固化（实证 active 池 33% 污染源），必须零提取调用。
     * attended 基准见 testExecuteReturnsAssistantContentWithoutToolCalls（once 契约）。
     */
    public function testUnattendedTurnSkipsMemoryExtraction(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'patrol'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([]);
        $this->permissionValidator->method('validate')->willReturn(true);
        $this->sessionManager->method('addMessage')->willReturn($messageRecord);
        $this->memoryService->expects($this->never())->method('extractAndSave');

        $this->aiService->method('generateStructured')->willReturn([
            'content' => '巡检完成：一切正常。',
            'tool_calls' => [],
            'assistant_message' => ['role' => 'assistant', 'content' => '巡检完成：一切正常。'],
        ]);

        $result = $this->engine->execute('【团队巡检】检查下属活动状态', $role, $session, null, [
            'unattended' => true,
        ]);

        $this->assertTrue($result->success, (string)$result->error);
    }

    /**
     * 用户批准（approved）：本次调用跳过 validate 直接执行——技能真实跑通，
     * 结果载荷透传（批准语义=授权一次，不留痕）。
     */
    public function testApprovedPermissionDecisionExecutesSkill(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $skillModel = $this->createFsSkillModel();
        $capturedWrites = [];

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'old'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([[
            'name' => 'filesystem.read',
            'description' => 'Read files',
            'parameters' => ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]],
        ]]);
        $this->skillManager->method('getSkill')->with('filesystem.read')->willReturn($skillModel);
        $this->permissionValidator->method('validate')->willReturn(false);
        $this->sessionManager->method('addMessage')
            ->willReturnCallback(function (
                AgentChatSession $passedSession,
                string $messageRole,
                string $content
            ) use (&$capturedWrites, $messageRecord) {
                $capturedWrites[] = ['role' => $messageRole, 'content' => $content];
                return $messageRecord;
            });
        $this->memoryService->method('extractAndSave');

        $this->aiService->method('generateStructured')->willReturnOnConsecutiveCalls(
            [
                'content' => '',
                'tool_calls' => [[
                    'id' => 'perm-call-a1',
                    'name' => 'filesystem.read',
                    'arguments' => ['path' => 'articles/draft.md'],
                ]],
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [[
                        'id' => 'perm-call-a1',
                        'type' => 'function',
                        'function' => ['name' => 'filesystem.read', 'arguments' => '{"path":"articles/draft.md"}'],
                    ]],
                ],
            ],
            [
                'content' => '已读取文件内容。',
                'tool_calls' => [],
                'assistant_message' => ['role' => 'assistant', 'content' => '已读取文件内容。'],
            ]
        );

        $engine = $this->buildApprovalEngine('approved');
        $result = $engine->execute('读取草稿', $role, $session, null, [
            'workspace' => ['root' => '/ws/proj'],
        ]);

        $this->assertTrue($result->success, (string)$result->error);
        // 批准后技能真实执行：AgentEngineTestSkill 结果载荷透传（handled=true）
        $toolWrites = array_values(array_filter($capturedWrites, static fn ($w) => $w['role'] === AgentChatMessage::ROLE_TOOL));
        $this->assertCount(1, $toolWrites);
        $this->assertStringContainsString('"handled":true', $toolWrites[0]['content']);
    }

    /**
     * 会话级授权合并（「本会话授权」落地）：会话 metadata.granted_permissions
     * 必须并入 validate 第 5 参与 canEverUse 广告面判定——用户批准 always 后
     * 同轮后续调用与后续迭代广告面同步转正（mid-turn 生效）。
     */
    public function testSessionGrantedPermissionsMergeIntoValidateAndAdverts(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);
        $skillModel = $this->createFsSkillModel();
        $validateExtraGrants = [];
        $canEverUseExtraGrants = [];

        // 会话配置替身：granted_permissions 已落地（用户先前点了「本会话授权」）
        $sessionManager = $this->getMockBuilder(ChatSessionManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['createSession', 'addMessage', 'getSession', 'getSessionConfig'])
            ->getMock();
        $sessionManager->method('addMessage')->willReturn($messageRecord);
        $sessionManager->method('getSession')->willReturn($session);
        $sessionManager->method('getSessionConfig')->willReturn(['granted_permissions' => ['fs.read:@workspace']]);

        // validate 捕获第 5 参（extraGrants）并按授权合并语义放行
        $permissionValidator = $this->getMockBuilder(PermissionValidator::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['validate', 'canEverUse'])
            ->getMock();
        $permissionValidator->method('validate')
            ->willReturnCallback(static function (string $skill, array $params, AgentRole $r, string $ws = '', array $extraGrants = []) use (&$validateExtraGrants): bool {
                $validateExtraGrants[] = $extraGrants;
                return in_array('fs.read:@workspace', $extraGrants, true);
            });
        $permissionValidator->method('canEverUse')
            ->willReturnCallback(static function (string $skill, AgentRole $r, array $extraGrants = []) use (&$canEverUseExtraGrants): bool {
                $canEverUseExtraGrants[] = $extraGrants;
                return true;
            });

        $engine = new AgentEngine(
            aiService: $this->aiService,
            sessionManager: $sessionManager,
            memoryService: $this->memoryService,
            skillManager: $this->skillManager,
            permissionValidator: $permissionValidator,
            contextBuilder: $this->contextBuilder,
            toolCallModel: $this->toolCallModel,
        );

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'old'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([[
            'name' => 'filesystem.read',
            'description' => 'Read files',
            'parameters' => ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]],
        ]]);
        $this->skillManager->method('getSkill')->with('filesystem.read')->willReturn($skillModel);
        $this->memoryService->method('extractAndSave');

        $this->aiService->method('generateStructured')->willReturnOnConsecutiveCalls(
            [
                'content' => '',
                'tool_calls' => [[
                    'id' => 'perm-call-g1',
                    'name' => 'filesystem.read',
                    'arguments' => ['path' => 'articles/draft.md'],
                ]],
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [[
                        'id' => 'perm-call-g1',
                        'type' => 'function',
                        'function' => ['name' => 'filesystem.read', 'arguments' => '{"path":"articles/draft.md"}'],
                    ]],
                ],
            ],
            [
                'content' => '读取完成。',
                'tool_calls' => [],
                'assistant_message' => ['role' => 'assistant', 'content' => '读取完成。'],
            ]
        );

        $result = $engine->execute('读取草稿', $role, $session, null, [
            'workspace' => ['root' => '/ws/proj'],
        ]);

        $this->assertTrue($result->success, (string)$result->error);
        // validate 收到会话授权合并（第 5 参），技能直放执行零审批
        $this->assertNotEmpty($validateExtraGrants, 'validate 必须被调用');
        $this->assertContains('fs.read:@workspace', $validateExtraGrants[0], '会话 granted_permissions 必须并入 validate');
        // 广告面（canEverUse）同口径合并——always 批准后后续迭代工具不消失
        $this->assertNotEmpty($canEverUseExtraGrants, '广告面 canEverUse 必须收到 extraGrants');
        $this->assertContains('fs.read:@workspace', $canEverUseExtraGrants[0]);
    }

    /**
     * run#174-n5 截断伪完成拒收契约（2026-12-09）：无人值守交付回合末轮
     * finish_reason=length 且零待办工具时，正文是物理截断物非自然完成的
     * 交付物——必须判失败携带 output_truncated 签名（FlowRunner 据此续跑），
     * 截断原文保留进 content 供 BUG-132 式审计。实证：n5 发布节点末轮
     * 「Let me re-run…」半句收尾零发布被记 done，下游「待发布」真相丢失。
     */
    public function testUnattendedTruncatedFinalTurnRejectedAsFailure(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'publish'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([]);
        $this->permissionValidator->method('validate')->willReturn(true);
        $this->sessionManager->method('addMessage')->willReturn($messageRecord);

        // 末轮：非空正文但 finish_reason=length（物理截断），零 tool_calls
        $this->aiService->method('generateStructured')->willReturn([
            'content' => "That's odd — the directory appears empty?! Let me re-run with explicit find.",
            'tool_calls' => [],
            'finish_reason' => 'length',
            'assistant_message' => ['role' => 'assistant', 'content' => 'truncated'],
        ]);

        $result = $this->engine->execute('发布视频到全渠道并回执链接', $role, $session, null, [
            'unattended' => true,
        ]);

        $this->assertFalse($result->success, '截断伪完成必须判失败');
        $this->assertStringContainsString('output_truncated', (string)$result->error, '失败必须携带截断签名供续跑判定');
        $this->assertStringContainsString('Let me re-run', (string)$result->content, '截断原文必须保留进 content 供审计');
    }

    /**
     * 截断拒收的交互豁免对照：attended 回合用户可「继续」补全，不阻断；
     * 同一份 finish_reason=length 响应在交互语义下按成功收尾。
     */
    public function testAttendedTruncatedFinalTurnStillSucceeds(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'chat'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([]);
        $this->sessionManager->method('addMessage')->willReturn($messageRecord);

        $this->aiService->method('generateStructured')->willReturn([
            'content' => '这是一段被 max_tokens 截断的长回复……',
            'tool_calls' => [],
            'finish_reason' => 'length',
        ]);

        $result = $this->engine->execute('讲个长故事', $role, $session, null, []);

        $this->assertTrue($result->success, '交互回合截断不阻断（用户可继续）');
    }

    /**
     * 截断拒收的 finish_reason=stop 对照：无人值守但自然完成的交付照常成功——
     * 拒收只钉截断证据，不误伤正常交付。
     */
    public function testUnattendedNaturalStopStillSucceeds(): void
    {
        $role = $this->createRoleDouble();
        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'patrol'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([]);
        $this->sessionManager->method('addMessage')->willReturn($messageRecord);

        $this->aiService->method('generateStructured')->willReturn([
            'content' => '发布完成：6 渠道全部成功，链接清单如下……',
            'tool_calls' => [],
            'finish_reason' => 'stop',
        ]);

        $result = $this->engine->execute('发布并回执', $role, $session, null, [
            'unattended' => true,
        ]);

        $this->assertTrue($result->success, '自然完成的交付不得被截断闸误伤: ' . (string)$result->error);
    }

    /**
     * 模态护栏（2026-12-16 生产定罪回潮）：角色被绑到 primary_modality=text2image
     * 的模型时，resolveModelCode 必须拒绝直用并落回场景默认解析——
     * 生产实证 general/assistant 绑 gemini-2.5-flash-image 导致全部文本回合 circuit_open 全灭。
     */
    public function testResolveModelCodeFallsBackWhenBoundModelIsNotTextToText(): void
    {
        $aiModelPrototype = $this->createMock(\Weline\Ai\Model\AiModel::class);
        $aiModelPrototype->method('load')->willReturnSelf();
        $aiModelPrototype->method('getId')->willReturn(14);
        $aiModelPrototype->method('getPrimaryModality')->willReturn('text2image');
        $aiModelPrototype->method('supportsPrimaryModality')->willReturnCallback(
            static fn (string $m): bool => $m !== \Weline\Ai\Model\AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT
        );
        $aiModelPrototype->method('getData')->willReturnCallback(static function (string $field): mixed {
            return match ($field) {
                \Weline\Ai\Model\AiModel::schema_fields_MODEL_CODE => 'gemini-2.5-flash-image',
                \Weline\Ai\Model\AiModel::schema_fields_PRIMARY_MODALITY => 'text2image',
                default => null,
            };
        });

        $aiService = $this->getMockBuilder(AiService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['generateStructured', 'resolveModel'])
            ->getMock();
        // 场景默认解析出 text2text 模型——护栏验证点在 generateStructured 的 modelCode 入参：
        // 护栏缺席时将是 gemini-2.5-flash-image（text2image 直杀文本回合）
        $aiService->method('resolveModel')->willReturn(['model_code' => 'deepseek-chat', 'code' => 'deepseek-chat']);
        $aiService->method('generateStructured')->willReturn([
            'content' => 'ok',
            'tool_calls' => [],
            'finish_reason' => 'stop',
        ]);

        $engine = new AgentEngine(
            aiService: $aiService,
            sessionManager: $this->sessionManager,
            memoryService: $this->memoryService,
            skillManager: $this->skillManager,
            permissionValidator: $this->permissionValidator,
            contextBuilder: $this->contextBuilder,
            toolCallModel: $this->toolCallModel,
            aiModel: $aiModelPrototype,
        );

        $role = $this->createMock(AgentRole::class);
        $role->method('getId')->willReturn(7);
        $role->method('getSkills')->willReturn([]);
        $role->method('getPermissions')->willReturn(['*']);
        $role->method('getModelConfig')->willReturn(['temperature' => 0.25, 'max_tokens' => 2048]);
        $role->method('getData')->willReturnCallback(static function (string $field): mixed {
            return match ($field) {
                AgentRole::schema_fields_CODE => 'general',
                AgentRole::schema_fields_NAME => '通用助手',
                AgentRole::schema_fields_SCENARIO_ADAPTER_CODE => '',
                AgentRole::schema_fields_MODEL_ID => 14,
                default => null,
            };
        });

        $session = $this->createSessionDouble();
        $messageRecord = $this->createStub(AgentChatMessage::class);

        $this->memoryService->method('getRelevantMemories')->willReturn([]);
        $this->contextBuilder->method('build')->willReturn([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'hello'],
        ]);
        $this->skillManager->method('getToolsForRole')->willReturn([]);
        $this->sessionManager->method('addMessage')->willReturn($messageRecord);

        $capturedModelCode = null;
        $aiService->method('generateStructured')->willReturnCallback(
            function (string $prompt, ?string $modelCode) use (&$capturedModelCode): array {
                $capturedModelCode = $modelCode;
                return ['content' => 'ok', 'tool_calls' => [], 'finish_reason' => 'stop'];
            }
        );

        $result = $engine->execute('hello', $role, $session);

        $this->assertTrue($result->success, (string)$result->error);
        $this->assertSame(
            'deepseek-chat',
            $capturedModelCode,
            'text2image 绑定模型必须落回场景默认解析，不得直用（生产全灭病灶回潮防护）'
        );
    }

    private function createRoleDouble(): AgentRole
    {
        $role = $this->createMock(AgentRole::class);
        $role->method('getId')->willReturn(7);
        $role->method('getSkills')->willReturn(['demo.skill']);
        $role->method('getPermissions')->willReturn(['*']);
        $role->method('getModelConfig')->willReturn([
            'temperature' => 0.25,
            'max_tokens' => 2048,
        ]);
        $role->method('getData')->willReturnCallback(static function (string $field): mixed {
            return match ($field) {
                AgentRole::schema_fields_CODE => 'role-code',
                AgentRole::schema_fields_NAME => '角色名称',
                AgentRole::schema_fields_SCENARIO_ADAPTER_CODE => '',
                AgentRole::schema_fields_MODEL_ID => 0,
                default => null,
            };
        });

        return $role;
    }

    private function createSessionDouble(): AgentChatSession
    {
        $session = $this->createMock(AgentChatSession::class);
        $session->method('getId')->willReturn(11);
        $session->method('getData')->willReturnCallback(static function (string $field): mixed {
            return match ($field) {
                AgentChatSession::schema_fields_CONTEXT_ID => 'ctx-1',
                AgentChatSession::schema_fields_CHANNEL => AgentChatSession::CHANNEL_WEB,
                default => null,
            };
        });

        return $session;
    }
}
