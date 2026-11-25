# Weline Agent · 内置 GitLab CE

每个 AgentProject 可自动在 GitLab CE 上开通独立仓库（namespace = group，project = 项目 key），并可绑定 GitHub / Gitee 远程镜像。

## 部署

```bash
cd app/code/Weline/Agent/deploy/gitlab
docker compose up -d
```

- Web：http://localhost:8929（首次启动 3-5 分钟）
- SSH：localhost:2224
- 数据持久化：`./data/`（config/logs/data 三个卷）

## 配置（两种方式任选）

1. **聊天页 →「项目」按钮**：打开项目设置弹层 → 填 workdir / 沙盒 / repo_mode，点「开通 GitLab」。
2. **API / 集成配置**：`POST /agent/api/v1/project/integration` 写入 `key=gitlab`：

```json
{
  "key": "gitlab",
  "name": "内置 GitLab",
  "config": {
    "base_url": "http://localhost:8929",
    "token": "<PAT，scope: api>",
    "default_namespace": "weline-agent"
  }
}
```

## 项目仓库链路

- `repo_mode=local`：仅本地 workdir `git init`（默认兜底）。
- `repo_mode=gitlab`：`POST /agent/api/v1/project/repo-provision {provider:"gitlab"}` → GitLabClient 建 group/project → 回写 `repo_url`/`repo_path` → 本地 remote origin。
- `remotes.github` / `remotes.gitee`：项目级远程绑定（保存时同步 `git remote add`），供镜像/双推使用。

## 远程镜像（GitHub/Gitee）

绑定远程 URL 后 Agent 侧 `GitService::bindRemote` 会：
1. 写入 `w_weline_agent_project.remotes_json`；
2. 在项目 workdir 执行 `git remote add <name> <url>`。

如需真正的镜像同步（push --mirror），在节点提示词中要求 Agent 用 `git push <name> --mirror`，或后续接 webhook。
