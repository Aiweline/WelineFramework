<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Model\AgentIntegration;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Service\GitService;
use Weline\Agent\Service\IntegrationService;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Session\SessionFactory;

/**
 * 项目与集成 API
 *
 * 路由（自动生成）：
 *   GET  /agent/api/v1/project/projects
 *   POST /agent/api/v1/project/save            {project_id?,name,workdir,sandbox,repo_mode,repo_url,remotes{github,gitee},provision_gitlab?}
 *   POST /agent/api/v1/project/repo-provision  {project_id,provider: local|gitlab}
 *   POST /agent/api/v1/project/remote          {project_id,name,url,branch?}
 *   POST /agent/api/v1/project/remote-remove   {project_id,name}
 *   GET  /agent/api/v1/project/integrations
 *   POST /agent/api/v1/project/integration     {key,name?,config{},status?}
 */
class Project extends FrontendController
{
    public function getProjects()
    {
        try {
            $rows = ObjectManager::getInstance(AgentProject::class)->reset()
                ->order(AgentProject::schema_fields_PROJECT_ID, 'DESC')
                ->limit(200)
                ->select()->fetchArray();
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询项目清单'))]);
        }
        $list = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $list[] = [
                'project_id' => (int)($row[AgentProject::schema_fields_PROJECT_ID] ?? 0),
                'project_key' => (string)($row[AgentProject::schema_fields_PROJECT_KEY] ?? ''),
                'name' => (string)($row[AgentProject::schema_fields_NAME] ?? ''),
                'status' => (string)($row[AgentProject::schema_fields_STATUS] ?? ''),
                'workdir' => (string)($row[AgentProject::schema_fields_WORKDIR] ?? ''),
                'sandbox' => (int)($row[AgentProject::schema_fields_SANDBOX] ?? 1),
                'repo_mode' => (string)($row[AgentProject::schema_fields_REPO_MODE] ?? 'local'),
                'repo_url' => (string)($row[AgentProject::schema_fields_REPO_URL] ?? ''),
                'repo_path' => (string)($row[AgentProject::schema_fields_REPO_PATH] ?? ''),
                'remotes' => $this->decodeJson($row[AgentProject::schema_fields_REMOTES_JSON] ?? ''),
                'config' => $this->decodeJson($row[AgentProject::schema_fields_CONFIG_JSON] ?? ''),
            ];
        }
        return $this->fetchJson(['success' => true, 'data' => ['list' => $list]]);
    }

    public function postSave()
    {
        $data = $this->jsonBody();
        $projectId = (int)($data['project_id'] ?? 0);
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('项目名称不能为空')]);
        }

        try {
            $model = ObjectManager::getInstance(AgentProject::class);
            if ($projectId > 0) {
                $project = $model->clearData()->load($projectId)->fetch();
                if (!$project->getId()) {
                    return $this->fetchJson(['success' => false, 'msg' => __('项目不存在')]);
                }
            } else {
                $project = clone $model;
                $project->clearData();
            }

            $project->setData(AgentProject::schema_fields_NAME, $name);
            if (isset($data['status'])) {
                $project->setData(AgentProject::schema_fields_STATUS, (string)$data['status']);
            }
            if (array_key_exists('workdir', $data)) {
                $project->setData(AgentProject::schema_fields_WORKDIR, trim((string)$data['workdir']));
            }
            if (array_key_exists('sandbox', $data)) {
                $project->setData(AgentProject::schema_fields_SANDBOX, $data['sandbox'] ? 1 : 0);
            }
            if (isset($data['repo_mode'])) {
                $mode = strtolower(trim((string)$data['repo_mode']));
                if (in_array($mode, [AgentProject::REPO_LOCAL, AgentProject::REPO_GITLAB, AgentProject::REPO_MIRROR], true)) {
                    $project->setData(AgentProject::schema_fields_REPO_MODE, $mode);
                }
            }
            if (array_key_exists('repo_url', $data)) {
                $project->setData(AgentProject::schema_fields_REPO_URL, trim((string)$data['repo_url']));
            }
            if (array_key_exists('remotes', $data) && is_array($data['remotes'])) {
                $remotes = [];
                foreach (['github', 'gitee'] as $provider) {
                    $r = $data['remotes'][$provider] ?? null;
                    $url = is_array($r) ? trim((string)($r['url'] ?? '')) : trim((string)$r);
                    if ($url !== '') {
                        $remotes[$provider] = is_array($r) ? $r : ['url' => $url];
                    }
                }
                $project->setData(AgentProject::schema_fields_REMOTES_JSON, $remotes);
            }
            if (isset($data['config']) && is_array($data['config'])) {
                $cfg = $project->getConfig();
                $project->setData(AgentProject::schema_fields_CONFIG_JSON, array_merge($cfg, $data['config']));
            }
            // owner_type/owner_id 为 NOT NULL 列：新建必填（缺省时 save() 抛 SQLSTATE[23502]）。
            // 仅新建分支补写；更新分支不覆盖已有 owner（owner_id 为空才兜底）
            if ($projectId <= 0) {
                $session = ObjectManager::getInstance(SessionFactory::class)->createBackendSession();
                $ownerId = (string)($session->getUserId() ?? '');
                $project->setData(AgentProject::schema_fields_OWNER_TYPE, AgentProject::OWNER_ADMIN);
                $project->setData(AgentProject::schema_fields_OWNER_ID, $ownerId !== '' ? $ownerId : '0');
            } elseif (trim((string)$project->getData(AgentProject::schema_fields_OWNER_ID)) === '') {
                $project->setData(AgentProject::schema_fields_OWNER_TYPE, AgentProject::OWNER_ADMIN);
                $project->setData(AgentProject::schema_fields_OWNER_ID, '0');
            }
            $project->save();
            $newId = (int)$project->getId();

            // 可选：保存后自动 git init / gitlab 开通
            $repoResult = null;
            $git = ObjectManager::getInstance(GitService::class);
            if (!empty($data['ensure_repo'])) {
                $repoResult = $git->ensureLocalRepo($project);
            }
            if (!empty($data['provision_gitlab'])) {
                $repoResult = $git->provisionGitlab($project);
            }
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            // fetchJson 终止控制流原样穿透（ResponseTerminateException extends Error，catch(\Throwable) 会误吞）
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('保存项目'))]);
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'project_id' => $newId,
                'repo' => $repoResult,
            ],
        ]);
    }

    public function postRepoProvision()
    {
        $data = $this->jsonBody();
        $project = $this->loadProject((int)($data['project_id'] ?? 0));
        if (!$project) {
            return $this->fetchJson(['success' => false, 'msg' => __('项目不存在')]);
        }
        $provider = strtolower(trim((string)($data['provider'] ?? 'local')));
        $git = ObjectManager::getInstance(GitService::class);
        $result = $provider === 'gitlab' ? $git->provisionGitlab($project) : $git->ensureLocalRepo($project);
        return $this->fetchJson([
            'success' => (bool)$result['ok'],
            'msg' => (string)$result['msg'],
            'data' => $result,
        ]);
    }

    public function postRemote()
    {
        $data = $this->jsonBody();
        $project = $this->loadProject((int)($data['project_id'] ?? 0));
        if (!$project) {
            return $this->fetchJson(['success' => false, 'msg' => __('项目不存在')]);
        }
        $result = ObjectManager::getInstance(GitService::class)->bindRemote(
            $project,
            (string)($data['name'] ?? ''),
            (string)($data['url'] ?? ''),
            (string)($data['branch'] ?? '')
        );
        return $this->fetchJson(['success' => $result['ok'], 'msg' => $result['msg']]);
    }

    public function postRemoteRemove()
    {
        $data = $this->jsonBody();
        $project = $this->loadProject((int)($data['project_id'] ?? 0));
        if (!$project) {
            return $this->fetchJson(['success' => false, 'msg' => __('项目不存在')]);
        }
        $result = ObjectManager::getInstance(GitService::class)->unbindRemote($project, (string)($data['name'] ?? ''));
        return $this->fetchJson(['success' => $result['ok'], 'msg' => $result['msg']]);
    }

    public function getIntegrations()
    {
        $svc = ObjectManager::getInstance(IntegrationService::class);
        $out = [];
        foreach ([AgentIntegration::KEY_GITLAB, AgentIntegration::KEY_EGO_BROWSER, AgentIntegration::KEY_CHROME_SYNC] as $key) {
            $cfg = $svc->get($key);
            $out[$key] = [
                'configured' => $cfg !== null,
                'config' => $this->maskConfig($key, $cfg ?? []),
            ];
        }
        return $this->fetchJson(['success' => true, 'data' => ['integrations' => $out]]);
    }

    public function postIntegration()
    {
        $data = $this->jsonBody();
        $key = trim((string)($data['key'] ?? ''));
        $config = is_array($data['config'] ?? null) ? $data['config'] : [];
        if ($key === '' || $config === []) {
            return $this->fetchJson(['success' => false, 'msg' => __('key/config 必填')]);
        }
        // token 类字段：未提交（空串）时保留旧值
        $svc = ObjectManager::getInstance(IntegrationService::class);
        $old = $svc->get($key) ?? [];
        foreach ($config as $k => $v) {
            if (is_string($v) && trim($v) === '' && isset($old[$k]) && $this->isSecretKey((string)$k)) {
                $config[$k] = $old[$k];
            }
        }
        $status = ($data['status'] ?? 'active') === 'disabled' ? AgentIntegration::STATUS_DISABLED : AgentIntegration::STATUS_ACTIVE;
        $svc->put($key, trim((string)($data['name'] ?? $key)), $config, $status);
        return $this->fetchJson(['success' => true, 'msg' => __('已保存')]);
    }

    private function loadProject(int $id): ?AgentProject
    {
        if ($id <= 0) {
            return null;
        }
        $project = ObjectManager::getInstance(AgentProject::class)->clearData()->load($id)->fetch();
        return $project->getId() ? $project : null;
    }

    private function jsonBody(): array
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        return is_array($data) ? $data : [];
    }

    private function decodeJson(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            $d = json_decode($raw, true);
            return is_array($d) ? $d : [];
        }
        return [];
    }

    private function isSecretKey(string $key): bool
    {
        return (bool)preg_match('/token|secret|password|key/i', $key);
    }

    /** 返回给前端的配置：secret 字段打码 */
    private function maskConfig(string $integrationKey, array $config): array
    {
        foreach ($config as $k => $v) {
            if (is_string($v) && $this->isSecretKey((string)$k) && $v !== '') {
                $config[$k] = '***' . substr($v, -4);
            }
        }
        return $config;
    }
}
