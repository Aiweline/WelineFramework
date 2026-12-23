<?php

declare(strict_types=1);

namespace Weline\Ai\Controller\Backend;

use Weline\Ai\Service\Plugin\CoreBridge;
use Weline\Framework\Acl\Acl;
use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Security\Token;

/**
 * Weline 插件与 MCP 管理台。
 *
 * Reads the dependency-free weline-mcp core through CoreBridge; this controller
 * owns only framework-side presentation (ACL, tabs, templates, settings writes).
 *
 * @package Weline_Ai
 */
#[Acl('Weline_Ai::ai_plugin', 'Weline 插件', 'mdi-puzzle-outline', 'Weline 插件与 MCP 管理', 'Weline_Backend::ai_group')]
class Plugin extends BackendController
{
    private const TABS = ['overview', 'projects', 'rules', 'hosts', 'updates', 'compliance', 'audit'];

    #[Acl('Weline_Ai::ai_plugin_index', '查看插件管理', 'mdi-view-dashboard-outline', '查看 Weline 插件与 MCP 管理')]
    public function index()
    {
        $tab = (string) ($this->request->getGet('tab') ?? 'overview');
        if (!in_array($tab, self::TABS, true)) {
            $tab = 'overview';
        }
        $bridge = ObjectManager::getInstance(CoreBridge::class);
        $admin = $bridge->admin();
        $overview = $admin->overview();
        $settings = $tab === 'hosts' ? $bridge->settings() : null;
        $severity = $tab === 'compliance' ? (string) ($this->request->getGet('severity') ?? '') : '';
        $findingId = $tab === 'compliance' ? (string) ($this->request->getGet('finding') ?? '') : '';

        $this->assign('activeTab', $tab);
        $this->assign('overview', $overview);
        $this->assign('projects', $tab === 'projects' ? $admin->projects() : []);
        $this->assign('rules', $tab === 'rules' ? $admin->rules(200) : []);
        $this->assign('skills', $tab === 'rules' ? $admin->skills(200) : []);
        $this->assign('hosts', $tab === 'hosts' ? $admin->hosts() : ($overview['hosts'] ?? []));
        $this->assign('tools', $tab === 'hosts' ? $admin->tools() : []);
        $this->assign('updateStatus', $tab === 'updates' ? $admin->updateStatus() : []);
        $this->assign('settings', $settings?->all() ?? []);
        $this->assign('settingsDefinitions', $settings !== null ? \LearningMcp\Plugin\SettingsStore::definitions() : []);
        $this->assign('settingsPath', $settings?->path() ?? '');
        $this->assign('savedCount', (int) ($this->request->getGet('saved') ?? 0));
        $this->assign('auditEntries', $tab === 'audit' ? $bridge->audit()->tail(50) : []);
        if ($tab === 'compliance') {
            $compliance = $admin->compliance(50, $severity, $findingId);
            if (($compliance['available'] ?? false) !== true) {
                // First visit bootstraps the bundled rule packs so the page is
                // never a dead end; scanning still needs a product source.
                $bridge->complianceAdmin()->importBundled($this->actor());
                $compliance = $admin->compliance(50, $severity, $findingId);
            }
            $this->assign('compliance', $compliance);
        } else {
            $this->assign('compliance', []);
        }
        $this->assign('complianceSeverity', $severity);
        $this->assign('complianceNotice', (string) ($this->request->getGet('notice') ?? ''));
        $this->assign('complianceDefaultInput', BP . 'app/code/Weline/Ai/Mcp/compliance/fixtures/products.json');
        $this->assign('csrfToken', in_array($tab, ['hosts', 'compliance'], true) ? Token::create('csrf', 9, 3600) : '');

        return $this->fetch();
    }

    #[Acl('Weline_Ai::ai_plugin_settings', '保存插件设置', 'mdi-content-save', '保存 Weline 插件设置')]
    public function postSaveSettings()
    {
        if (!$this->csrfValid()) {
            return $this->redirect('ai/backend/plugin', ['tab' => 'hosts', 'notice' => 'expired']);
        }
        $posted = $this->request->getPost('settings');
        $saved = ObjectManager::getInstance(CoreBridge::class)
            ->settings()
            ->setMany(is_array($posted) ? $posted : [], $this->actor());

        return $this->redirect('ai/backend/plugin', ['tab' => 'hosts', 'saved' => count($saved)]);
    }

    #[Acl('Weline_Ai::ai_plugin_import', '导入合规规则', 'mdi-import', '导入内置合规规则包')]
    public function postImportRulesets()
    {
        if (!$this->csrfValid()) {
            return $this->redirect('ai/backend/plugin', ['tab' => 'compliance', 'notice' => 'expired']);
        }
        $rows = ObjectManager::getInstance(CoreBridge::class)->complianceAdmin()->importBundled($this->actor());

        return $this->redirect('ai/backend/plugin', ['tab' => 'compliance', 'notice' => 'imported:' . count($rows)]);
    }

    #[Acl('Weline_Ai::ai_plugin_scan', '运行合规扫描', 'mdi-magnify', '对商品 JSON 运行合规扫描')]
    public function postScanProducts()
    {
        if (!$this->csrfValid()) {
            return $this->redirect('ai/backend/plugin', ['tab' => 'compliance', 'notice' => 'expired']);
        }
        $input = trim((string) ($this->request->getPost('input') ?? ''));
        $real = $input !== '' ? realpath($input) : false;
        $root = realpath(BP);
        if ($real === false
            || !is_file($real)
            || $root === false
            || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)
            || strtolower((string) pathinfo($real, PATHINFO_EXTENSION)) !== 'json'
        ) {
            return $this->redirect('ai/backend/plugin', ['tab' => 'compliance', 'notice' => 'invalid_input']);
        }
        $decoded = json_decode((string) file_get_contents($real), true);
        if (!is_array($decoded)) {
            return $this->redirect('ai/backend/plugin', ['tab' => 'compliance', 'notice' => 'invalid_json']);
        }
        $result = ObjectManager::getInstance(CoreBridge::class)
            ->complianceAdmin()
            ->scanFile($real, $this->actor(), 'admin');

        return $this->redirect('ai/backend/plugin', [
            'tab' => 'compliance',
            'notice' => 'scanned:' . (int) ($result['summary']['total'] ?? 0),
        ]);
    }

    #[Acl('Weline_Ai::ai_plugin_waive', '豁免合规问题', 'mdi-shield-check', '豁免合规 finding')]
    public function postWaiveFinding()
    {
        if (!$this->csrfValid()) {
            return $this->redirect('ai/backend/plugin', ['tab' => 'compliance', 'notice' => 'expired']);
        }
        $finding = (string) ($this->request->getPost('finding_id') ?? '');
        $reason = trim((string) ($this->request->getPost('reason') ?? ''));
        $owner = trim((string) ($this->request->getPost('owner') ?? ''));
        $expires = trim((string) ($this->request->getPost('expires_at') ?? ''));
        if ($finding === '' || $reason === '' || $owner === '') {
            return $this->redirect('ai/backend/plugin', ['tab' => 'compliance', 'notice' => 'invalid_waiver']);
        }
        ObjectManager::getInstance(CoreBridge::class)
            ->complianceAdmin()
            ->waive($finding, $reason, $owner, $expires !== '' ? $expires : null);

        return $this->redirect('ai/backend/plugin', ['tab' => 'compliance', 'notice' => 'waived']);
    }

    #[Acl('Weline_Ai::ai_plugin_status', '插件状态数据', 'mdi-code-json', '读取插件管理状态 JSON')]
    public function getStatus()
    {
        $admin = ObjectManager::getInstance(CoreBridge::class)->admin();

        return $this->fetchJson($admin->overview());
    }

    private function csrfValid(): bool
    {
        $posted = (string) ($this->request->getPost('csrf') ?? '');
        $expected = (string) (Token::get('csrf') ?? '');

        return $expected !== '' && hash_equals($expected, $posted);
    }

    private function actor(): string
    {
        $userId = method_exists($this->session, 'getLoginUserID') ? (int) $this->session->getLoginUserID() : 0;

        return 'backend-user:' . $userId;
    }
}
