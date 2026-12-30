<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Setup;

use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSchedule;
use Weline\AiAcquisition\Service\Directory\ForeignTradeDirectoryCatalog;
use Weline\Framework\Manager\ObjectManager;

/**
 * 长安汉服 · 每日寻客流程 + 定时（幂等）。
 *
 * - 项目：名称含「长安汉服」的 active 项目（本机通常 project_id=3）
 * - 角色：code=acquisition
 * - 节点技能覆盖：acq.* + browser.ego（流程内显式配技能）
 * - 调度：每天 09:00 Asia/Shanghai（cron 0 9 * * *）
 * - 入库来源：流程节点 save_lead → entry_channel=agent_flow（来自agent流程）
 */
final class HanfuDailyAcquisitionFlowSeeder
{
    public const FLOW_SEED = 'hanfu_daily_acquisition_v1';

    public const NODE_SKILLS = [
        'acq.directory_catalog',
        'acq.web_search',
        'acq.inspect_page',
        'acq.save_lead',
        'acq.list_existing',
        'browser.ego',
    ];

    /**
     * @return array{ok:bool,project_id?:int,flow_id?:int,schedule_id?:int,role_id?:int,msg:string}
     */
    public function ensure(): array
    {
        try {
            $project = $this->resolveHanfuProject();
            if ($project === null) {
                return ['ok' => false, 'msg' => '未找到长安汉服 Agent 项目'];
            }
            $projectId = (int)$project->getId();

            $role = $this->resolveAcquisitionRole();
            if ($role === null) {
                (new AcquisitionRoleSeeder())->ensure();
                $role = $this->resolveAcquisitionRole();
            }
            if ($role === null) {
                return ['ok' => false, 'msg' => '获客专员角色不存在（code=acquisition）'];
            }
            $roleId = (int)$role->getId();

            $flow = $this->upsertFlow($projectId, $roleId);
            $flowId = (int)$flow->getId();
            $scheduleId = $this->upsertSchedule($flowId, $projectId, $roleId, (string)$flow->getData(AgentFlow::schema_fields_NAME));

            return [
                'ok' => true,
                'project_id' => $projectId,
                'flow_id' => $flowId,
                'schedule_id' => $scheduleId,
                'role_id' => $roleId,
                'msg' => '长安汉服每日寻客流程已就绪',
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
    }

    private function resolveHanfuProject(): ?AgentProject
    {
        $proto = ObjectManager::getInstance(AgentProject::class);
        $rows = (clone $proto)->reset()->clearQuery()
            ->where(AgentProject::schema_fields_STATUS, 'active')
            ->limit(50)
            ->select()
            ->fetchArray();
        $exact = null;
        $fuzzy = null;
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string)($row[AgentProject::schema_fields_NAME] ?? ''));
            if ($name === '长安汉服' || strcasecmp($name, 'hanfu') === 0) {
                $exact = (int)($row[AgentProject::schema_fields_PROJECT_ID] ?? 0);
                break;
            }
            if ($fuzzy === null && $name !== '' && str_contains($name, '长安汉服') && !str_contains($name, '翻译')) {
                $fuzzy = (int)($row[AgentProject::schema_fields_PROJECT_ID] ?? 0);
            }
        }
        $id = $exact ?: $fuzzy;
        if ($id <= 0) {
            // 生产可能只有「长安汉服·翻译巡检」——新建获客项目，避免污染翻译项目
            $p = clone $proto;
            $p->clearData()->reset();
            $p->setData(AgentProject::schema_fields_NAME, '长安汉服');
            $p->setData(AgentProject::schema_fields_STATUS, 'active');
            $p->setData(AgentProject::schema_fields_OWNER_TYPE, AgentProject::OWNER_SYSTEM);
            $p->setData(AgentProject::schema_fields_OWNER_ID, '0');
            $p->setData(AgentProject::schema_fields_CONFIG_JSON, json_encode([
                'site_cabinet' => 'websites/changanhanfu.com',
                'seed' => 'hanfu_acquisition_project',
            ], JSON_UNESCAPED_UNICODE));
            $p->save();
            return $p->getId() ? $p : null;
        }
        $p = clone $proto;
        $p->clearData()->load($id)->fetch();

        return $p->getId() ? $p : null;
    }

    private function resolveAcquisitionRole(): ?AgentRole
    {
        $role = clone ObjectManager::getInstance(AgentRole::class);
        $role->clearData()->reset()
            ->where(AgentRole::schema_fields_CODE, AcquisitionRoleSeeder::ROLE_CODE)
            ->find()->fetch();

        return $role->getId() ? $role : null;
    }

    private function upsertFlow(int $projectId, int $roleId): AgentFlow
    {
        $proto = ObjectManager::getInstance(AgentFlow::class);
        $rows = (clone $proto)->reset()->clearQuery()
            ->where(AgentFlow::schema_fields_PROJECT_ID, $projectId)
            ->limit(100)
            ->select()
            ->fetchArray();

        $existingId = 0;
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $graph = json_decode((string)($row[AgentFlow::schema_fields_GRAPH_JSON] ?? ''), true);
            $seed = is_array($graph) ? (string)($graph['seed'] ?? '') : '';
            if ($seed === self::FLOW_SEED) {
                $existingId = (int)($row[AgentFlow::schema_fields_FLOW_ID] ?? 0);
                break;
            }
            $name = (string)($row[AgentFlow::schema_fields_NAME] ?? '');
            if ($name === '长安汉服·每日寻客') {
                $existingId = (int)($row[AgentFlow::schema_fields_FLOW_ID] ?? 0);
                break;
            }
        }

        $graph = [
            'seed' => self::FLOW_SEED,
            'nodes' => [[
                'node_key' => 'n1_find_buyers',
                'node_type' => 'role',
                'role_id' => $roleId,
                'label' => '每日寻客',
                'skill_codes' => self::NODE_SKILLS,
                'prompt_override' => $this->nodePrompt(),
                'output_contract' => "输出 JSON：{found:int,saved:int,leads:[{company,email,url,score}],skipped_reasons:[string]}",
                'max_iterations' => 40,
                'inspect_interval' => 0,
                'x' => 80,
                'y' => 80,
            ]],
            'edges' => [],
        ];

        $flow = clone $proto;
        if ($existingId > 0) {
            $flow->clearData()->load($existingId)->fetch();
        } else {
            $flow->clearData()->reset();
        }
        $flow->setData(AgentFlow::schema_fields_PROJECT_ID, $projectId);
        $flow->setData(AgentFlow::schema_fields_NAME, '长安汉服·每日寻客');
        $flow->setData(AgentFlow::schema_fields_DESCRIPTION, '每日从 14 站外贸名录与公开网络找汉服/旗袍买家，入库来源=来自agent流程');
        $flow->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_ACTIVE);
        $flow->setData(AgentFlow::schema_fields_LEAD_ROLE_ID, $roleId);
        $flow->setData(AgentFlow::schema_fields_GRAPH_JSON, json_encode($graph, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $flow->save();

        return $flow;
    }

    private function upsertSchedule(int $flowId, int $projectId, int $roleId, string $flowName): int
    {
        $proto = ObjectManager::getInstance(AgentSchedule::class);
        $rows = (clone $proto)->reset()->clearQuery()
            ->limit(500)
            ->select()
            ->fetchArray();

        $existingId = 0;
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $ctx = json_decode((string)($row[AgentSchedule::schema_fields_CONTEXT] ?? ''), true);
            $bind = is_array($ctx) ? (int)($ctx['flow_id'] ?? 0) : 0;
            if ($bind === $flowId) {
                $existingId = (int)($row[AgentSchedule::schema_fields_SCHEDULE_ID] ?? 0);
                break;
            }
        }

        // 确保执行角色有 flow.run
        try {
            $role = clone ObjectManager::getInstance(AgentRole::class);
            $role->clearData()->load($roleId)->fetch();
            if ($role->getId()) {
                $skills = $role->getSkills();
                if (!in_array('flow.run', $skills, true)) {
                    $skills[] = 'flow.run';
                    $role->setSkills($skills);
                    $role->save();
                }
            }
        } catch (\Throwable) {
        }

        $prompt = '定时触发流程「' . $flowName . '」（flow_id=' . $flowId . '）：'
            . '调用 flow.run action=start flow_id=' . $flowId . ' skip_input=true 启动该流程。'
            . '流程失败就如实记录失败原因，禁止谎报。';

        $sch = clone $proto;
        if ($existingId > 0) {
            $sch->clearData()->load($existingId)->fetch();
        } else {
            $sch->clearData()->reset();
        }
        $sch->setData(AgentSchedule::schema_fields_ROLE_ID, $roleId);
        $sch->setData(AgentSchedule::schema_fields_NAME, '流程定时·' . $flowName);
        $sch->setData(AgentSchedule::schema_fields_DESCRIPTION, '长安汉服每日寻客自动触发');
        $sch->setData(AgentSchedule::schema_fields_TRIGGER_TYPE, AgentSchedule::TRIGGER_CRON);
        $sch->setData(AgentSchedule::schema_fields_TRIGGER_EXPR, '0 9 * * *');
        $sch->setData(AgentSchedule::schema_fields_PROMPT, $prompt);
        $sch->setData(AgentSchedule::schema_fields_STATUS, AgentSchedule::STATUS_ENABLED);
        $sch->setContext([
            'flow_id' => $flowId,
            'project_id' => $projectId,
            'seed' => 'flow_schedule',
            'flow_seed' => self::FLOW_SEED,
        ]);
        $sch->setData(AgentSchedule::schema_fields_NEXT_RUN_AT, $sch->calculateNextRun());
        $sch->save();

        return (int)$sch->getId();
    }

    private function nodePrompt(): string
    {
        $dirs = ForeignTradeDirectoryCatalog::toMarkdown();

        return <<<PROMPT
【最高指示·长安汉服每日寻客】
你是长安汉服（changanhanfu.com）获客专员。本节点在 Agent 流程中无人值守运行。
目标：今天新找到并入库 **最多 5 条** 可外联买家线索（零售店/租赁摄影工作室优先；供应商/平台页排除）。

【品类】
汉服 / Chinese traditional clothing / qipao / cheongsam / 中式婚礼服 / 古装 Cosplay 批量采购。

【起手渠道（强制）】
1. 先调 acq.directory_catalog（query_hint 带品类+今日城市，如 "hanfu boutique New York"）拿到 14 站。
2. 用 browser.ego 或 acq.web_search 按目录站操作要点检索；不要用泛搜索当唯一起手。
3. 名录列表页不是买家——必须 inspect_page 打开企业页取证（邮箱/电话/网站）。
4. acq.list_existing 去重后，≥6 分才 acq.save_lead。

【5 轴打分】品类/采购意图/B2B/数量或时间/渠道可用 各 0–2，总分≥6 才入库。

【来源标记】
你在本流程节点内入库；系统会把 entry_channel 记为 agent_flow（界面显示「来自agent流程」）。不要改成别的渠道。

【节奏】
每轮最多保存 5 条新线索；宁少勿多；空结果换站/换城市/换关键词，禁止编造。

{$dirs}
PROMPT;
    }
}
