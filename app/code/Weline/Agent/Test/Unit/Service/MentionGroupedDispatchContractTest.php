<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentMention;
use Weline\Agent\Model\AgentTask;
use Weline\Agent\Queue\AgentTaskDispatchQueue;
use Weline\Agent\Service\MentionAuditService;
use Weline\Agent\Service\RoleAgentResolver;
use Weline\Agent\Service\SessionOpsService;
use Weline\Agent\Service\TeamDispatchService;

/**
 * mention-grouped-dispatch（REQ-005）契约测试：
 * 树形 @提及（组织/项目/角色/智能体实例）+ queue/interrupt/guide 三模式 + 全量审计。
 */
final class MentionGroupedDispatchContractTest extends TestCase
{
    private const ROOT = '/Users/weline/Project/Official/框架/app/code/Weline/Agent';

    public function testAllMentionGroupedDispatchContractsPass(): void
    {
        $failures = [];
        foreach ($this->contractChecks() as $name => $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                $failures[] = $name . ': ' . $e->getMessage();
            }
        }
        self::assertSame([], $failures, implode("\n", $failures));
    }

    /** @return array<string, callable(): void> */
    private function contractChecks(): array
    {
        return [
            'AgentMention::audit_table_fields' => function () {
                $src = $this->src('Model/AgentMention.php');
                foreach (['actor_role_id', 'target_role_id', 'target_agent_code', 'delivery_mode',
                    'task_id', 'queue_id', 'instance_session_id', 'prompt_sha256', 'status',
                    'interrupted_task_ids', 'mention_depth'] as $f) {
                    self::assertStringContainsString($f, $src);
                }
            },
            'AgentTask::dispatch_columns' => function () {
                $src = $this->src('Model/AgentTask.php');
                foreach (['delivery_mode', 'interrupt_at', 'instance_session_id', 'mention_depth'] as $f) {
                    self::assertStringContainsString($f, $src);
                }
            },
            'ChatSessionManager::instance_session_factory' => function () {
                $src = $this->src('Service/ChatSessionManager.php');
                self::assertStringContainsString('getOrCreateInstanceSession', $src);
                self::assertStringContainsString('agent_instance:', $src);
                self::assertTrue(defined(AgentChatSession::class . '::CHANNEL_AGENT'));
            },
            'RoleAgentResolver::leader_and_catalog_resolution' => function () {
                $src = $this->src('Service/RoleAgentResolver.php');
                foreach (['agentsOfRole', 'resolveDispatchTarget', 'resolveLeaderTarget', 'is_leader'] as $f) {
                    self::assertStringContainsString($f, $src);
                }
            },
            'TeamDispatchService::three_delivery_modes' => function () {
                $src = $this->src('Service/TeamDispatchService.php');
                foreach (['DELIVERY_SYNC', 'DELIVERY_QUEUE', 'DELIVERY_INTERRUPT', 'DELIVERY_GUIDE',
                    'dispatchMention', 'interruptTarget', 'guideInstance', 'runQueuedTask',
                    'MAX_MENTION_DEPTH'] as $f) {
                    self::assertStringContainsString($f, $src);
                }
                // interrupt：同实例 running 任务置 interrupt_at，心跳边界中止
                self::assertStringContainsString('interrupt_at', $src);
                self::assertStringContainsString('agent_task_interrupted', $src);
                // queue：IdempotentQueueAdmission + AgentTaskDispatchQueue
                self::assertStringContainsString('IdempotentQueueAdmission', $src);
                self::assertStringContainsString(AgentTaskDispatchQueue::class, $src);
            },
            'AgentTaskDispatchQueue::consumer_contract' => function () {
                self::assertTrue(is_a(AgentTaskDispatchQueue::class, \Weline\Queue\Api\QueueConsumerInterface::class, true));
                $src = $this->src('Queue/AgentTaskDispatchQueue.php');
                self::assertStringContainsString('runQueuedTask', $src);
                self::assertStringContainsString('delivery_mode', $src);
            },
            'MentionAuditService::record_and_query' => function () {
                $src = $this->src('Service/MentionAuditService.php');
                foreach (['record', 'markStatus', 'query', 'instance_session_id'] as $f) {
                    self::assertStringContainsString($f, $src);
                }
            },
            'SessionOpsService::mention_tree' => function () {
                $src = $this->src('Service/SessionOpsService.php');
                self::assertStringContainsString('mentionTree', $src);
                self::assertStringContainsString('mentionTreeRoleNode', $src);
                self::assertStringContainsString('CHANNEL_AGENT', $src);
                self::assertStringContainsString('agent_instance:', $src);
            },
            'AgentRuntimeService::structured_mentions_dispatch' => function () {
                $src = $this->src('Service/AgentRuntimeService.php');
                self::assertStringContainsString('dispatchMention', $src);
                self::assertStringContainsString('mention_depth', $src);
                self::assertStringContainsString('DELIVERY_SYNC', $src);
                // 结构化 mentions 写入 message_meta 供审计追溯
                self::assertStringContainsString("meta_json", $src);
            },
            'OutsideOrgMention::needs_context_reply_contract' => function () {
                // 组织外 @ 应答：角色智能体只能在组织（项目）下工作，
                // 无项目上下文时由被 @ 角色回 needs_context 应答而非静默丢弃
                $mention = $this->src('Model/AgentMention.php');
                self::assertStringContainsString('STATUS_NEEDS_CONTEXT', $mention);
                self::assertStringContainsString('needs_context', $mention);

                $audit = $this->src('Service/MentionAuditService.php');
                self::assertStringContainsString('STATUS_NEEDS_CONTEXT', $audit);

                $dispatch = $this->src('Service/TeamDispatchService.php');
                foreach (['resolveDispatchProject', 'projectIsActive', 'outsideOrgReply',
                    'outsideOrgReplyText', 'context_reply', 'project_unavailable'] as $f) {
                    self::assertStringContainsString($f, $dispatch);
                }
                self::assertStringContainsString('STATUS_NEEDS_CONTEXT', $dispatch);

                $runtime = $this->src('Service/AgentRuntimeService.php');
                foreach (['flushMentionContextReplies', 'mention_reply',
                    'mention_context_reply', 'contextReplies'] as $f) {
                    self::assertStringContainsString($f, $runtime);
                }

                $js = (string) file_get_contents(self::ROOT . '/view/statics/js/agent-chat.js');
                self::assertStringContainsString('mention_reply', $js);
            },
            'MentionNearest::plain_at_and_role_tree' => function () {
                // 文本 @名称 就近解析：SessionOpsService 候选评分 + AgentRuntimeService 纯文本 @词派单
                $ops = $this->src('Service/SessionOpsService.php');
                foreach (['resolveMentionNearest', 'mentionNearestCandidates', 'mentionMatchScore'] as $f) {
                    self::assertStringContainsString($f, $ops);
                }
                $rt = $this->src('Service/AgentRuntimeService.php');
                foreach (['plainMentionTokens', 'resolveMentionNearest', 'coveredLabels'] as $f) {
                    self::assertStringContainsString($f, $rt);
                }
                // 项目内角色树形化 + 会话就近展开：前端 nestRoles/findRolePath/当前标记
                $js = (string) file_get_contents(self::ROOT . '/view/statics/js/agent-chat.js');
                foreach (['nestRoles', 'findRolePath', 'parent_role_id'] as $f) {
                    self::assertStringContainsString($f, $js);
                }
            },
            'Chat::tree_and_audit_endpoints' => function () {
                $src = $this->src('Controller/Api/V1/Chat.php');
                foreach (['getMentionTree', 'getMentions', 'getMentionCandidates', 'mentionCandidateGroups'] as $f) {
                    self::assertStringContainsString($f, $src);
                }
            },
            'Frontend::tree_popup_mode_pick_and_chip' => function () {
                $src = (string) file_get_contents(self::ROOT . '/view/statics/js/agent-chat.js');
                foreach (['mention-tree', 'MENTION_MODES', 'insertAtMention', 'renderMentionStrip',
                    'onMentionStripClick', 'buildMentionTree', 'nodeMention', 'delivery'] as $f) {
                    self::assertStringContainsString($f, $src);
                }
                // 模式三选：queue/interrupt/guide
                self::assertStringContainsString("'queue'", $src);
                self::assertStringContainsString("'interrupt'", $src);
                self::assertStringContainsString("'guide'", $src);
            },
            'Task::list_exposes_dispatch_fields' => function () {
                $src = $this->src('Controller/Api/V1/Task.php');
                foreach (['delivery_mode', 'instance_session_id'] as $f) {
                    self::assertStringContainsString($f, $src);
                }
            },
        ];
    }

    private function src(string $rel): string
    {
        $path = self::ROOT . '/' . $rel;
        self::assertFileExists($path);
        return (string) file_get_contents($path);
    }
}
