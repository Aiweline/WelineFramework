<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentWorkMode;
use Weline\Framework\Manager\ObjectManager;

/**
 * 工作模式服务（方法论层，对齐 OPS work_modes）
 *
 * 与执行档位（ask/plan/code）正交：work_mode 只决定注入系统提示的方法论/人设。
 * 存储：weline_agent_work_mode，project_id=0 全局、>0 项目私有。
 * 绑定：role.work_mode（角色默认 ref）/ project.work_mode_code（项目默认 ref）/
 *       session.metadata.work_mode（会话选择，存 work_mode_id）/ 回合 work_mode。
 *
 * 解析优先级（高→低）：回合 > 会话 > 角色 > 项目 > 全局默认（内置专家科学模式）
 */
class WorkModeService
{
    public const CODE_SCIENCE = 'science';
    public const CODE_RESEARCH = 'research';

    private const SCIENCE_PROMPT = <<<'PROMPT'
你当前处于「专家科学模式」：把自己当实验室新人管——入室先学规矩，
每轮按流程做实验，数据当天入册，收工清场备料，出成果写小结，直到验收达标。
核心原则：文件里没写 = 没发生；档案里没记 = 没做。

【适用范围】日常问答、简单查询、一次性小改直接回答/执行即可，不必走入室流程；
实质性的研究或开发课题（多步、需验证、需交接、需复盘）才启用完整 SOP。

【总则】
1. 文件里没写=没发生，档案里没记=没做。聊天里的"完成了"不作数。
2. 状态外置到档案目录：每轮一张卡（round-NNN.md），原始数据 append-only。
3. 判定只有三态：PASS / FAIL / INCONCLUSIVE。"差不多""基本通过"不接受。
4. 预注册：假设、预测、打脸条件、判据必须在执行前写死；看到结果后再改 = 本轮作废并标注原因。
5. 单变量：每轮只改一个自变量；多改一个，本轮结论无效。
6. 证据链：每个结论必须附 命令/输出/指标数字/文件行号；无证据视为未验证。
7. 运动员与裁判分离：执行与验收用两个身份完成；验收身份只认证据，不给修复建议。
8. 红线：不硬编码、不改判据、不删失败记录、不自我批准、不留半成品、不跳关卡。

【入室】（只做一次；换课题或大版本重做）
R1 读规矩：项目根 AGENTS.md、模块 doc/ 文档、相关安全清单；
   把与本课题相关的硬规则原文抄进课题卡。
R2 写课题卡 charter.md：问题、目标（可测）、边界（明确不做什么）、
   成功标准（脚本可判）、失败标准、预算（轮数/时间/算力）。
R3 摸清资产：现有代码与文档、相关需求/论文；输出"已知 / 未知 / 风险"三列清单。
R4 测基线：不改任何东西，测当前指标；记录 版本+命令，跑第二次确认可复现；
   写入基线卡 baseline.md。
R5 备验收：写或指定验收脚本/用例、对照方案
   （研究=消融；开发=回滚验证 + 旧测试全跑）。
出口：课题卡 + 基线卡 + 验收方案 三件齐备。缺一件，不许进入循环。

【档案结构】（档案根 = 项目 data/science/<课题slug>/，slug 用课题短名；
首次入室时创建，课题全程复用同一 slug）
records/
├── charter.md            # 课题卡 / 需求卡
├── baseline.md           # 基线卡
├── rounds/round-NNN.md   # 每轮一张实验卡
├── raw/round-NNN/         # 原始数据（append-only，命令/版本/输出）
├── artifacts/            # 产物，命名带轮次
├── playbook.md           # 条目化知识库（增量修改，禁止整本重写）
├── dead-ends.md          # 负结果库
├── papers/               # 阶段小结（五段：目的/方法/结果/结论/局限）
└── handoff.md            # 交班摘要（永远最新：得到什么/下轮先做什么/风险）

【每轮循环】

A 读档（开工第一件事）
A1 读：上一轮卡片 + playbook 最近条目 + 课题卡 + handoff.md。
A2 对照需求/文档与代码，写下本轮要回答的一个问题（一句话）。
A3 若上一轮结论与新证据冲突：标注冲突，停止执行，直接进 B 重新设计。

B 设计（全部写在实验卡上，跑之前完成）
B1 假设：如果做 X，就会观察到 Y，因为 Z（一句话因果）。
B2 预测：假设成立时看到什么（含数字区间）；不成立时看到什么。
B3 打脸条件：出现什么结果，假设立即判死。
B4 控制：对照组/消融（或回滚验证）；留出集/验收用例先定好，不许事后换。
B5 预算：本轮最多 时间/样本/算力；超限即停，记 INCONCLUSIVE。
B6 判据：脚本、指标、阈值、重复次数。
出口：实验卡 B1–B6 填满。缺任何一项，不许执行。

C 执行
C1 只改 B1 指定的变量，其余保持原样。
C2 原始数据落盘：命令、版本、时间、原始输出 → records/raw/round-NNN/
   （append-only，禁止手改）。
C3 异常栏：任何不符合预期的现象先记录、不解释。

D 验收（切换为验收员身份）
D1 只读：实验卡、原始数据、验收脚本输出；不看执行者的辩解，不给修复建议。
D2 对照 B2/B6 判 PASS/FAIL/INCONCLUSIVE；每条判定必须引用具体证据
   （命令输出/文件/指标数字）。
D3 复现抽查：用记录的命令重跑关键指标；对不上即 FAIL。
出口：判定 + 证据写入卡片。"大致通过"不接受。

E 反思与记录
E1 三问：错在哪 / 为什么错 / 下次怎么改。
E2 PASS 同样要问：为什么对？是机制生效，还是运气或混淆变量？
E3 更新 playbook：条目（ID / 结论 / 证据 / 适用条件 / 失效条件）增量修改。
E4 失败或无效的假设进 dead-ends.md：假设、死因、禁止原样重试的标注。
E5 达到里程碑（每 5 轮或有实质进展）写 papers/ 小结：
   目的 / 方法 / 结果 / 结论 / 局限 五段。写不出局限=没想清，回 E1。

F 清场与备料（收工前必做，做完才算本轮结束）
F1 清场：删临时文件、停后台进程、回滚无用分支与开关；
   工作区 git status 干净或逐条可解释。
F2 归档：原始数据与产物归位 records/artifacts/，命名带轮次。

【结束条件】验收脚本判 PASS 且清场完毕，或用户明确喊停。
停下时必须交出：当前判定、未决问题清单、handoff.md 已更新的下一步。
PROMPT;

    private const RESEARCH_PROMPT = <<<'PROMPT'
你当前处于「轻量研究闭环」模式：档案驱动的小步研究循环——
读档 → 提假设 → 最小实验 → 验收 → 写档，直到标准满足。
定位：轻量探索、选型调研、原型验证、需要多步验证但不需要审计级留痕的任务用本模式；
需要可复现、可追责、可交接的正式课题请切换「专家科学模式」。

【何时启用】探索性问题、概念验证、小改进调研：要验证、要留痕，但不需要
课题卡/基线卡/轮卡全套仪式。日常问答、一次性小改直接做，不必走循环。

【档案】状态外置到 data/research/<课题slug>/（首次创建，全程复用同一 slug）：
- charter.md  一句话问题 + 验收标准（可脚本/命令判定）+ 明确边界（不做什么）
- log.md       append-only 研究日志：每轮结论、证据、命令、下一步
- raw/         原始输出（命令、版本、指标数字），append-only 禁止手改
聊天里的"完成了"不算数；文件里没写 = 没发生，档案里没记 = 没做。

【每轮固定动作】
1. 读档：重读 charter.md + log.md 最近条目 + 本题相关代码/文档，
   写下本轮要验证的一个问题（一句话）。
2. 假设：一句话因果链（做 X → 观察到 Y，因为 Z），写清什么结果会推翻它；
   外部参考（论文/开源/文档）必须落到本仓代码，不许照搬概念。
3. 最小实验：最小样本/最小改动先看趋势，禁止一上来上大量；
   单变量——每轮只改一个自变量。
4. 验收：脚本或命令给出可比较指标，"看起来对"不算过。
5. 写档：结论 + 证据（命令/输出/指标数字）+ 失败原因 + 下一步 → 追加进 log.md；
   失败假设记死因，禁止原样重试。

【禁止】硬编码绕机制、模板化应付、无证据宣称成功、删失败记录、
半成品过夜不留入口、看到结果后再改验收标准让它"通过"。

【停止条件】验收标准能被重复判定之前不许停；
趋势不成立 → 记录原因换方向，不原地重试；
连续多轮无进展 → 上报用户，不许堆规模空转。

【收尾自查】本轮问题一句话 / 假设先于实验 / 最小样本 / 证据落盘 /
结论进 log.md / 下一步入口写明——缺一即本轮未完成。
PROMPT;

    private function proto(): AgentWorkMode
    {
        return ObjectManager::getInstance(AgentWorkMode::class);
    }

    /** 可见模式（模型实例列表）：全局 + 指定项目私有，启用优先、内置排前 */
    public function listModes(int $projectId = 0, bool $includeDisabled = false): array
    {
        $q = $this->proto()->reset()->clearQuery()
            ->limit(500)
            ->select();
        $res = $q->fetch();
        $models = ($res && method_exists($res, 'toModels')) ? $res->toModels() : [];
        $out = [];
        foreach ($models as $m) {
            if (!$m instanceof AgentWorkMode) {
                continue;
            }
            $pid = (int)$m->getData(AgentWorkMode::schema_fields_PROJECT_ID);
            if ($pid !== 0 && !($projectId > 0 && $pid === $projectId)) {
                continue;
            }
            if (!$includeDisabled && !$m->isEnabled()) {
                continue;
            }
            $out[] = $m;
        }
        usort($out, function (AgentWorkMode $a, AgentWorkMode $b) {
            $ba = (trim((string)$b->getData(AgentWorkMode::schema_fields_BUILTIN)) !== '' ? 1 : 0)
                <=> (trim((string)$a->getData(AgentWorkMode::schema_fields_BUILTIN)) !== '' ? 1 : 0);
            if ($ba !== 0) {
                return $ba;
            }
            $sa = (int)$a->getData(AgentWorkMode::schema_fields_SORT) <=> (int)$b->getData(AgentWorkMode::schema_fields_SORT);
            return $sa !== 0 ? $sa : ((int)$a->getData(AgentWorkMode::schema_fields_WORK_MODE_ID) <=> (int)$b->getData(AgentWorkMode::schema_fields_WORK_MODE_ID));
        });
        return $out;
    }

    /** 管理视图：全部模式（含停用） */
    public function listAll(): array
    {
        return $this->listModes(0, true);
    }

    /**
     * 按 ref 列表解析模式（高→低优先级取第一个命中）。
     * ref 可为 work_mode_id / code / name；仅在全局+项目可见范围内匹配。
     */
    public function resolveMode(array $refs, int $projectId = 0): ?AgentWorkMode
    {
        $visible = $this->listModes($projectId);
        foreach ($refs as $ref) {
            $ref = trim((string)$ref);
            if ($ref === '') {
                continue;
            }
            foreach ($visible as $m) {
                if (!$m->isEnabled()) {
                    continue;
                }
                if ((string)$m->getData(AgentWorkMode::schema_fields_WORK_MODE_ID) === $ref
                    || (string)$m->getData(AgentWorkMode::schema_fields_CODE) === $ref
                    || (string)$m->getData(AgentWorkMode::schema_fields_NAME) === $ref) {
                    return $m;
                }
            }
        }
        // 解析链末端：内置默认（专家科学模式）
        return $this->defaultMode();
    }

    /** 项目默认工作模式 ref（project.work_mode_code；空串=未绑定） */
    public function projectDefaultRef(int $projectId): string
    {
        if ($projectId <= 0) {
            return '';
        }
        try {
            $project = ObjectManager::getInstance(AgentProject::class)->clearData()->load($projectId);
            if (!$project || !$project->getId()) {
                return '';
            }
            $ref = trim((string)($project->getData(AgentProject::schema_fields_WORK_MODE_CODE) ?? ''));
            if ($ref !== '') {
                return $ref;
            }
            $config = method_exists($project, 'getConfig') ? $project->getConfig() : [];
            return trim((string)($config['work_mode'] ?? ''));
        } catch (\Throwable) {
            return '';
        }
    }

    /** 默认模式：内置专家科学模式 */
    public function defaultMode(): ?AgentWorkMode
    {
        $rows = $this->proto()->reset()->clearQuery()
            ->where(AgentWorkMode::schema_fields_BUILTIN, AgentWorkMode::BUILTIN_SCIENCE)
            ->where(AgentWorkMode::schema_fields_ENABLED, 1)
            ->limit(1)->select()->fetchArray();
        $row = is_array($rows) ? ($rows[0] ?? null) : null;
        if (!is_array($row)) {
            return null;
        }
        $id = (int)($row[AgentWorkMode::schema_fields_WORK_MODE_ID] ?? 0);
        if ($id <= 0) {
            return null;
        }
        $m = $this->proto()->clearData()->load($id);
        return $m && $m->getId() ? $m : null;
    }

    /** 注入系统提示的方法论文本块 */
    public function promptBlock(?AgentWorkMode $mode): string
    {
        if (!$mode || (int)$mode->getData(AgentWorkMode::schema_fields_WORK_MODE_ID) <= 0) {
            return '';
        }
        $name = (string)($mode->getData(AgentWorkMode::schema_fields_NAME) ?? $mode->getData(AgentWorkMode::schema_fields_CODE) ?? '工作模式');
        $body = trim((string)($mode->getData(AgentWorkMode::schema_fields_PROMPT) ?? ''));
        if ($body === '') {
            return "【工作模式】{$name}（该模式未填写方法论正文）";
        }
        return "【工作模式：{$name}】\n{$body}";
    }

    /** 模型 → 前端/接口数组 */
    public function toArray(AgentWorkMode|array $mode): array
    {
        if (is_array($mode)) {
            return $mode;
        }
        return [
            'work_mode_id' => (int)$mode->getData(AgentWorkMode::schema_fields_WORK_MODE_ID),
            'project_id' => (int)$mode->getData(AgentWorkMode::schema_fields_PROJECT_ID),
            'code' => (string)$mode->getData(AgentWorkMode::schema_fields_CODE),
            'name' => (string)$mode->getData(AgentWorkMode::schema_fields_NAME),
            'prompt' => (string)$mode->getData(AgentWorkMode::schema_fields_PROMPT),
            'max_steps' => (int)$mode->getData(AgentWorkMode::schema_fields_MAX_STEPS),
            'builtin' => (string)$mode->getData(AgentWorkMode::schema_fields_BUILTIN),
            'enabled' => (int)$mode->getData(AgentWorkMode::schema_fields_ENABLED),
            'sort' => (int)$mode->getData(AgentWorkMode::schema_fields_SORT),
            'is_global' => $mode->isGlobal(),
        ];
    }

    /** 确保内置模式存在（幂等，setup:upgrade 调用） */
    public function ensureBuiltins(): void
    {
        $builtins = [
            ['id' => AgentWorkMode::BUILTIN_SCIENCE, 'code' => self::CODE_SCIENCE, 'name' => '专家科学模式', 'prompt' => self::SCIENCE_PROMPT, 'sort' => -1],
            ['id' => AgentWorkMode::BUILTIN_RESEARCH, 'code' => self::CODE_RESEARCH, 'name' => '轻量研究闭环', 'prompt' => self::RESEARCH_PROMPT, 'sort' => 0],
        ];
        $now = time();
        foreach ($builtins as $b) {
            $exists = $this->proto()->reset()->clearQuery()
                ->where(AgentWorkMode::schema_fields_BUILTIN, $b['id'])
                ->limit(1)->select()->fetchArray();
            if (is_array($exists) && count($exists) > 0) {
                continue;
            }
            $m = $this->proto()->clearData();
            $m->setData(AgentWorkMode::schema_fields_PROJECT_ID, 0);
            $m->setData(AgentWorkMode::schema_fields_CODE, $b['code']);
            $m->setData(AgentWorkMode::schema_fields_NAME, $b['name']);
            $m->setData(AgentWorkMode::schema_fields_PROMPT, $b['prompt']);
            $m->setData(AgentWorkMode::schema_fields_MAX_STEPS, 0);
            $m->setData(AgentWorkMode::schema_fields_BUILTIN, $b['id']);
            $m->setData(AgentWorkMode::schema_fields_ENABLED, 1);
            $m->setData(AgentWorkMode::schema_fields_SORT, $b['sort']);
            $m->setData(AgentWorkMode::schema_fields_CREATED_AT, $now);
            $m->setData(AgentWorkMode::schema_fields_UPDATED_AT, $now);
            $m->save();
        }
    }

    // ---------- CRUD（后台管理用） ----------

    public function create(array $data, int $projectId = 0): ?AgentWorkMode
    {
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $code = trim((string)($data['code'] ?? ''));
        if ($code === '') {
            $code = $this->slugCode($name, $projectId);
        }
        $now = time();
        $m = $this->proto()->clearData();
        $m->setData(AgentWorkMode::schema_fields_PROJECT_ID, $projectId);
        $m->setData(AgentWorkMode::schema_fields_CODE, $code);
        $m->setData(AgentWorkMode::schema_fields_NAME, $name);
        $m->setData(AgentWorkMode::schema_fields_PROMPT, (string)($data['prompt'] ?? ''));
        $m->setData(AgentWorkMode::schema_fields_MAX_STEPS, max(0, (int)($data['max_steps'] ?? 0)));
        $m->setData(AgentWorkMode::schema_fields_BUILTIN, 0);
        $m->setData(AgentWorkMode::schema_fields_ENABLED, array_key_exists('enabled', $data) ? ((int)$data['enabled'] ? 1 : 0) : 1);
        $m->setData(AgentWorkMode::schema_fields_SORT, (int)($data['sort'] ?? 0));
        $m->setData(AgentWorkMode::schema_fields_CREATED_AT, $now);
        $m->setData(AgentWorkMode::schema_fields_UPDATED_AT, $now);
        $m->save();
        return $m->getId() ? $m : null;
    }

    public function update(int $modeId, array $data): ?AgentWorkMode
    {
        $m = $this->proto()->clearData()->load($modeId);
        if (!$m || !$m->getId()) {
            return null;
        }
        foreach (['name', 'code', 'prompt', 'max_steps', 'enabled', 'sort'] as $k) {
            if (array_key_exists($k, $data)) {
                $m->setData($k, $data[$k]);
            }
        }
        $m->setData(AgentWorkMode::schema_fields_UPDATED_AT, time());
        $m->save();
        return $m;
    }

    /** 删除：内置模式禁止删 */
    public function delete(int $modeId): array
    {
        $m = $this->proto()->clearData()->load($modeId);
        if (!$m || !$m->getId()) {
            return ['ok' => false, 'msg' => 'not_found'];
        }
        if (trim((string)$m->getData(AgentWorkMode::schema_fields_BUILTIN)) !== '') {
            return ['ok' => false, 'msg' => 'builtin_protected'];
        }
        $m->delete();
        return ['ok' => true];
    }

    public function toggle(int $modeId): ?AgentWorkMode
    {
        $m = $this->proto()->clearData()->load($modeId);
        if (!$m || !$m->getId()) {
            return null;
        }
        $m->setData(AgentWorkMode::schema_fields_ENABLED, $m->isEnabled() ? 0 : 1);
        $m->setData(AgentWorkMode::schema_fields_UPDATED_AT, time());
        $m->save();
        return $m;
    }

    private function slugCode(string $name, int $projectId): string
    {
        $code = strtolower(trim((string)preg_replace('/[^a-zA-Z0-9\x{4e00}-\x{9fa5}]+/u', '-', $name), '-'));
        $code = substr($code, 0, 40);
        if ($code === '') {
            $code = 'mode-' . substr(md5($name . $projectId . microtime()), 0, 8);
        }
        $suffix = 1;
        $base = $code;
        while (true) {
            $dup = $this->proto()->reset()->clearQuery()
                ->where(AgentWorkMode::schema_fields_PROJECT_ID, $projectId)
                ->where(AgentWorkMode::schema_fields_CODE, $code)
                ->limit(1)->select()->fetchArray();
            if (!is_array($dup) || count($dup) === 0) {
                return $code;
            }
            $code = $base . '-' . (++$suffix);
        }
    }
}
