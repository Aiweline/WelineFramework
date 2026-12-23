<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Backend;

use Weline\Agent\Model\AgentKnowledgeChunk;
use Weline\Framework\Acl\Acl;
use Weline\Framework\App\Controller\BackendController;

/**
 * 知识库治理控制器（R47）
 *
 * SOP/轨迹/备注知识块此前纯机器写入零人工治理面——烂 SOP 永生、
 * 测试残留污染检索，只能靠 SQL 兜底。此页提供列表/筛选/归档/恢复。
 */
#[Acl('Weline_Agent::knowledge', '知识库管理', '治理智能体项目知识块（SOP/轨迹/备注）', '', parent_source: 'Weline_Agent::agent')]
class Knowledge extends BackendController
{
    public function __construct(
        private readonly AgentKnowledgeChunk $chunkModel,
    ) {}

    #[Acl('Weline_Agent::knowledge_list', '知识块列表', '', '查看知识块列表')]
    public function getList()
    {
        $kind = trim((string)$this->request->getParam('kind', ''));
        $status = trim((string)$this->request->getParam('status', ''));
        $projectId = trim((string)$this->request->getParam('project_id', ''));
        $q = trim((string)$this->request->getParam('q', ''));

        $chunks = $this->chunkModel->reset();
        if ($kind !== '') {
            $chunks->where(AgentKnowledgeChunk::schema_fields_KIND, $kind);
        }
        if ($status !== '') {
            $chunks->where(AgentKnowledgeChunk::schema_fields_STATUS, $status);
        }
        if ($projectId !== '' && ctype_digit($projectId)) {
            $chunks->where(AgentKnowledgeChunk::schema_fields_PROJECT_ID, (int)$projectId);
        }
        if ($q !== '') {
            $chunks->where(AgentKnowledgeChunk::schema_fields_TITLE, '%' . $q . '%', 'LIKE');
        }

        $rows = $chunks->order(AgentKnowledgeChunk::schema_fields_HIT_COUNT, 'DESC')
            ->pagination()
            ->select()
            ->fetchArray();

        $this->assign('chunks', is_array($rows) ? $rows : []);
        $this->assign('pagination', $chunks->getPagination());
        $this->assign('current_kind', $kind);
        $this->assign('current_status', $status);
        $this->assign('current_project_id', $projectId);
        $this->assign('current_q', $q);
        $this->assign('kinds', [
            AgentKnowledgeChunk::KIND_SOP,
            AgentKnowledgeChunk::KIND_TRAJECTORY,
            AgentKnowledgeChunk::KIND_NOTE,
            AgentKnowledgeChunk::KIND_TASK,
        ]);
        $this->assign('statuses', [
            AgentKnowledgeChunk::STATUS_ACTIVE,
            AgentKnowledgeChunk::STATUS_ARCHIVED,
        ]);

        return $this->fetch();
    }

    #[Acl('Weline_Agent::knowledge_listing', '知识块列表', '', '查看知识块列表')]
    public function listing()
    {
        return $this->getList();
    }
}
