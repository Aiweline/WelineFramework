<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentIntegration;
use Weline\Agent\Model\AgentProject;
use Weline\Framework\Manager\ObjectManager;

/**
 * 项目仓库服务：
 *  - ensureLocalRepo：workdir 内 git init + 基线提交 + remote 同步
 *  - provisionGitlab：经 GitLab CE API 建 namespace/project 并回写 repo 字段
 *  - bindRemote：绑定 GitHub/Gitee 等远程（git remote add + 可选 push）
 */
class GitService
{
    public function __construct(
        private readonly IntegrationService $integrations,
    ) {}

    /** 项目 workdir 绝对路径（空时返回 null） */
    public function workdir(AgentProject $project): ?string
    {
        $dir = trim((string)$project->getData(AgentProject::schema_fields_WORKDIR));
        if ($dir === '') {
            return null;
        }
        $base = defined('BP') ? (string)BP : (getcwd() ?: '');
        return str_starts_with($dir, '/') ? $dir : rtrim($base, '/') . '/' . ltrim($dir, '/');
    }

    /**
     * 确保 workdir 是 git 仓库并具备 remote 配置；返回执行摘要。
     * @return array{ok:bool,msg:string,repo:string}
     */
    public function ensureLocalRepo(AgentProject $project): array
    {
        $dir = $this->workdir($project);
        if ($dir === null) {
            return ['ok' => false, 'msg' => '项目未配置 workdir', 'repo' => ''];
        }
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true)) {
                return ['ok' => false, 'msg' => 'workdir 创建失败：' . $dir, 'repo' => $dir];
            }
        }

        // 仅当 workdir 自身是仓库根时才算已初始化；
        // 位于父仓库内部的子目录必须 git init 出独立仓库，避免 remote/提交污染父仓库。
        $top = $this->git($dir, ['rev-parse', '--show-toplevel']);
        $isOwnRepo = $top['ok'] && rtrim($top['out'], '/') === rtrim($dir, '/');
        if (!$isOwnRepo) {
            $init = $this->git($dir, ['init', '-b', 'main']);
            if (!$init['ok']) {
                return ['ok' => false, 'msg' => 'git init 失败：' . $init['err'], 'repo' => $dir];
            }
        }
        // 基线提交（空仓库才提交）
        $hasCommit = $this->git($dir, ['rev-parse', '--verify', 'HEAD']);
        if (!$hasCommit['ok']) {
            $this->git($dir, ['config', 'user.name', 'Weline Agent']);
            $this->git($dir, ['config', 'user.email', 'agent@weline.local']);
            file_put_contents($dir . '/.gitignore', "/.agent-state/\n*.log\n");
            $this->git($dir, ['add', '-A']);
            $this->git($dir, ['commit', '-m', 'chore: initial commit']);
        }

        // remote 同步：origin = repo_url（非 local 模式）
        $repoUrl = trim((string)$project->getData(AgentProject::schema_fields_REPO_URL));
        $mode = (string)$project->getData(AgentProject::schema_fields_REPO_MODE);
        if ($repoUrl !== '' && $mode !== AgentProject::REPO_LOCAL) {
            $this->setRemote($dir, 'origin', $repoUrl);
        }
        // 绑定远程：github/gitee
        foreach ($project->getRemotes() as $name => $remote) {
            $url = is_array($remote) ? trim((string)($remote['url'] ?? '')) : trim((string)$remote);
            if ($url !== '') {
                $this->setRemote($dir, (string)$name, $url);
            }
        }
        return ['ok' => true, 'msg' => '仓库就绪：' . $dir, 'repo' => $dir];
    }

    /**
     * GitLab CE 开通：建 namespace(group) + project，回写项目 repo 字段并配好本地 remote。
     * @return array{ok:bool,msg:string,repo_url:string,repo_path:string}
     */
    public function provisionGitlab(AgentProject $project): array
    {
        $cfg = $this->integrations->get(AgentIntegration::KEY_GITLAB);
        $client = $cfg ? GitlabClient::fromConfig($cfg) : null;
        if ($client === null) {
            return ['ok' => false, 'msg' => 'GitLab 集成未配置（integration=gitlab 需 base_url+token）', 'repo_url' => '', 'repo_path' => ''];
        }

        $ns = trim((string)($cfg['default_namespace'] ?? 'weline-agent'));
        if ($ns === '' || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{1,62}$/', $ns)) {
            $ns = 'weline-agent';
        }
        $groupId = $client->ensureGroup($ns, 'Weline Agent Projects');
        if ($groupId === null) {
            return ['ok' => false, 'msg' => 'GitLab group 创建失败：' . $ns, 'repo_url' => '', 'repo_path' => ''];
        }

        $key = (string)$project->getData(AgentProject::schema_fields_PROJECT_KEY);
        $name = (string)$project->getData(AgentProject::schema_fields_NAME);
        $path = preg_replace('/[^a-zA-Z0-9_.-]+/', '-', $key) ?: ('p' . $project->getId());
        $fullPath = $ns . '/' . $path;

        $existing = $client->findProject($fullPath);
        $repo = $existing ?? $client->createProject($groupId, $name, $path);
        if (!is_array($repo)) {
            return ['ok' => false, 'msg' => 'GitLab project 创建失败：' . $fullPath, 'repo_url' => '', 'repo_path' => ''];
        }

        $httpUrl = (string)($repo['http_url_to_repo'] ?? '');
        $sshUrl = (string)($repo['ssh_url_to_repo'] ?? '');
        $repoUrl = $sshUrl !== '' ? $sshUrl : $httpUrl;

        $project->setData(AgentProject::schema_fields_REPO_MODE, AgentProject::REPO_GITLAB);
        $project->setData(AgentProject::schema_fields_REPO_URL, $repoUrl);
        $project->setData(AgentProject::schema_fields_REPO_PATH, $fullPath);
        $project->save();

        $local = $this->ensureLocalRepo($project);
        return [
            'ok' => $local['ok'],
            'msg' => $local['ok']
                ? 'GitLab 已开通：' . $fullPath . '（' . $repoUrl . '）'
                : 'GitLab 已开通但本地仓库同步失败：' . $local['msg'],
            'repo_url' => $repoUrl,
            'repo_path' => $fullPath,
        ];
    }

    /**
     * 绑定/更新远程（github|gitee|自定义名）。
     * @return array{ok:bool,msg:string}
     */
    public function bindRemote(AgentProject $project, string $name, string $url, string $branch = ''): array
    {
        $name = strtolower(trim($name));
        $url = trim($url);
        if ($name === '' || $url === '' || !preg_match('/^(github|gitee|[a-z][a-z0-9_-]{0,30})$/', $name)) {
            return ['ok' => false, 'msg' => 'remote 名称或 URL 非法'];
        }
        if (!preg_match('#^(https?://|git@|ssh://)#', $url)) {
            return ['ok' => false, 'msg' => 'remote URL 需 http(s)/ssh 协议'];
        }
        $remotes = $project->getRemotes();
        $remotes[$name] = ['url' => $url];
        if ($branch !== '') {
            $remotes[$name]['branch'] = $branch;
        }
        $project->setData(AgentProject::schema_fields_REMOTES_JSON, $remotes);
        $project->save();

        $dir = $this->workdir($project);
        if ($dir !== null && is_dir($dir)) {
            $this->ensureLocalRepo($project);
        }
        return ['ok' => true, 'msg' => "已绑定远程 {$name} → {$url}"];
    }

    /** 解绑远程 */
    public function unbindRemote(AgentProject $project, string $name): array
    {
        $remotes = $project->getRemotes();
        unset($remotes[strtolower(trim($name))]);
        $project->setData(AgentProject::schema_fields_REMOTES_JSON, $remotes);
        $project->save();
        return ['ok' => true, 'msg' => '已解绑 ' . $name];
    }

    private function setRemote(string $dir, string $name, string $url): void
    {
        $this->git($dir, ['remote', 'remove', $name]);
        $this->git($dir, ['remote', 'add', $name, $url]);
    }

    /** @return array{ok:bool,out:string,err:string} */
    private function git(string $dir, array $args): array
    {
        $cmd = 'git -C ' . escapeshellarg($dir) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        $out = [];
        $code = 0;
        exec($cmd, $out, $code);
        return ['ok' => $code === 0, 'out' => implode("\n", $out), 'err' => $code === 0 ? '' : implode("\n", $out)];
    }
}
