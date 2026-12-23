<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Backend;

use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\Acl\Acl;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Service\AgentAdminService;
use Weline\Agent\Service\ChatSessionManager;

/**
 * 会话管理控制器
 */
#[Acl('Weline_Agent::session', '会话管理', '管理 AI 对话会话', '', parent_source: 'Weline_Agent::agent')]
class Session extends BackendController
{
    use AgentHtmlSafeMutationTrait;

    public function __construct(
        private readonly AgentChatSession $sessionModel,
        private readonly ChatSessionManager $sessionManager,
        private readonly AgentAdminService $adminService,
    ) {}

    #[Acl('Weline_Agent::session_list', '会话列表', '', '查看会话列表')]
    public function getList()
    {
        $status = $this->request->getParam('status', '');
        $channel = $this->request->getParam('channel', '');

        $sessions = $this->sessionModel->reset();

        if ($status) {
            $sessions->where(AgentChatSession::schema_fields_STATUS, $status);
        }
        if ($channel) {
            $sessions->where(AgentChatSession::schema_fields_CHANNEL, $channel);
        }

        // 模板 $get() 兼容数组/对象，取数组行；分页仍在 $sessions 上。
        $rows = $sessions->order(AgentChatSession::schema_fields_UPDATED_AT, 'DESC')
            ->pagination()
            ->select()
            ->fetchArray();

        $this->assign('sessions', $rows);
        $this->assign('pagination', $sessions->getPagination());
        $this->assign('current_status', $status);
        $this->assign('current_channel', $channel);
        return $this->fetch();
    }

    #[Acl('Weline_Agent::session_listing', '会话列表', '', '查看会话列表')]
    public function listing()
    {
        return $this->getList();
    }

    #[Acl('Weline_Agent::session_view', '查看会话', '', '查看会话详情')]
    public function getView()
    {
        $id = (int) $this->request->getParam('id', 0);
        $session = $this->sessionModel->load($id);

        if (!$session->getId()) {
            $this->getMessageManager()->addError(__('会话不存在'));
            return $this->redirect('*/backend/session/listing');
        }

        $messages = $this->sessionManager->getMessageHistory($session, 100);

        // 角色名解析（BUG-60）：模板显示 #id 裸数字对管理员无意义
        $roleName = '';
        $roleId = (int)$session->getData(AgentChatSession::schema_fields_ROLE_ID);
        if ($roleId > 0) {
            try {
                $role = clone \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Agent\Model\AgentRole::class);
                $role->load($roleId);
                if ($role->getId()) {
                    $roleName = (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME);
                }
            } catch (\Throwable) {
            }
        }

        $this->assign('session', $session);
        $this->assign('messages', $messages);
        $this->assign('role_name', $roleName);
        return $this->fetch('view');
    }

    #[Acl('Weline_Agent::session_archive', '归档会话', '', '归档会话')]
    public function postArchive()
    {
        $result = $this->adminService->archiveSession((int) $this->request->getParam('id', 0));
        return $this->respondMutation($result, '*/backend/session/listing');
    }

    #[Acl('Weline_Agent::session_delete', '删除会话', '', '删除会话')]
    public function postDelete()
    {
        $result = $this->adminService->deleteSession((int) $this->request->getParam('id', 0));
        return $this->respondMutation($result, '*/backend/session/listing');
    }
}
