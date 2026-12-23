<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowNodeRun;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSchedule;
use Weline\Agent\Model\AgentTask;
use Weline\Agent\Model\AgentToolApproval;
use Weline\Framework\Database\Model;
use Weline\Framework\Manager\ObjectManager;

/**
 * 驾驶舱聚合服务（Cockpit）
 *
 * 「一个屏幕看清：各项目下各流程在做什么、什么等我拍板、今天还有什么」。
 * 只读聚合，不改任何业务状态；审批动作仍由既有 API/服务执行。
 *
 * 设计约束：
 *  - 纯 ORM 查询（禁手写业务 SQL），每类模型扫描都有上限，生产大表不失控；
 *  - 复用 FlowStatsService 的流程统计（token/产物/最近运行），不重复造轮子；
 *  - 无新表、无 FlowRunner/AgentEngine 依赖，输出纯数组（JSON 友好）。
 *
 * 返回结构（v1）：
 *  kpis / projects / flows / approvals / today / schedules / generated_at / window
 */
final class CockpitService
{
    private const MAX_PROJECTS = 200;
    private const MAX_FLOWS = 500;
    private const MAX_RUNS = 3000;
    private const MAX_ACTIVE_RUNS = 500;
    private const MAX_TASKS = 800;
    private const MAX_AWAITING_TASKS = 300;
    private const MAX_DELIVERABLES = 600;
    private const MAX_REVIEW_DELIVERABLES = 300;
    private const MAX_SCHEDULES = 300;
    private const MAX_APPROVALS = 200;
    private const MAX_TODAY = 150;

    /** @var list<string> */
    private array $warnings = [];

    /**
     * 驾驶舱汇总。
     *
     * @param int $projectId 0=全部项目；>0 只看该项目
     * @param int $days 统计窗口（1-90 天，默认 7）
     * @return array<string,mixed>
     */
    public function summary(int $projectId = 0, int $days = 7): array
    {
        $days = max(1, min(90, $days));
        $now = time();
        $since = $now - $days * 86400;
        $todayStart = (int)strtotime('today');
        $todayEnd = $todayStart + 86400;
        $this->warnings = [];

        $projects = $this->loadProjects($projectId);
        $projectNames = [0 => (string)__('组织级', 'Organization')];
        foreach ($projects as $p) {
            $projectNames[(int)$p['project_id']] = (string)$p['name'];
        }

        $flows = $this->loadFlows($projectId);
        $flowStats = $this->loadFlowStats(array_map(static fn(array $f): int => (int)$f['flow_id'], $flows));
        $flowById = [];
        foreach ($flows as $f) {
            $flowById[(int)$f['flow_id']] = $f;
        }

        $schedules = $this->loadSchedules();
        $scheduleByFlow = [];
        foreach ($schedules as $s) {
            $fid = (int)($s['flow_id'] ?? 0);
            if ($fid > 0 && !isset($scheduleByFlow[$fid])) {
                $scheduleByFlow[$fid] = $s;
            }
        }

        $runs = $this->loadRuns($projectId, $since);
        $tasks = $this->loadTasks($projectId, $since);
        $deliverables = $this->loadDeliverables($projectId, $since);
        $toolApprovals = $this->loadToolApprovals();
        $roleNames = $this->loadRoleNames();

        // ---- 流程聚合（运行/失败/最近一次/待批） ----
        $flowAgg = [];
        foreach ($flows as $f) {
            $flowAgg[(int)$f['flow_id']] = [
                'running_count' => 0, 'awaiting_count' => 0, 'failed_24h' => 0,
                'run_count_window' => 0, 'last_run_at' => 0, 'last_run_status' => '', 'last_run_id' => 0,
            ];
        }
        $dayAgo = $now - 86400;
        foreach ($runs as $r) {
            $rid = (int)$r['run_id'];
            $fid = (int)$r['flow_id'];
            if (!isset($flowAgg[$fid])) {
                continue;
            }
            $st = (string)$r['status'];
            $created = (int)$r['created_time'];
            $flowAgg[$fid]['run_count_window']++;
            if (in_array($st, [AgentFlowRun::STATUS_QUEUED, AgentFlowRun::STATUS_RUNNING, AgentFlowRun::STATUS_AWAITING_APPROVAL], true)) {
                $flowAgg[$fid]['running_count']++;
            }
            if ($st === AgentFlowRun::STATUS_AWAITING_APPROVAL) {
                $flowAgg[$fid]['awaiting_count']++;
            }
            if ($st === AgentFlowRun::STATUS_FAILED && $created >= $dayAgo) {
                $flowAgg[$fid]['failed_24h']++;
            }
            if ($created >= $flowAgg[$fid]['last_run_at']) {
                $flowAgg[$fid]['last_run_at'] = $created;
                $flowAgg[$fid]['last_run_status'] = $st;
                $flowAgg[$fid]['last_run_id'] = $rid;
            }
        }

        // ---- 项目聚合 ----
        $projAgg = [];
        foreach ($projects as $p) {
            $projAgg[(int)$p['project_id']] = [
                'flow_total' => 0, 'flow_active' => 0, 'runs_running' => 0, 'runs_awaiting' => 0,
                'runs_failed_24h' => 0, 'tasks_awaiting' => 0, 'tasks_running' => 0,
                'tasks_done_today' => 0, 'deliverables_review' => 0, 'deliverables_approved_today' => 0,
                'schedules_today' => 0, 'last_activity' => 0, 'approvals' => 0,
            ];
        }
        $ensureProjectBucket = static function (array &$agg, int $pid): void {
            if (!isset($agg[$pid])) {
                $agg[$pid] = [
                    'flow_total' => 0, 'flow_active' => 0, 'runs_running' => 0, 'runs_awaiting' => 0,
                    'runs_failed_24h' => 0, 'tasks_awaiting' => 0, 'tasks_running' => 0,
                    'tasks_done_today' => 0, 'deliverables_review' => 0, 'deliverables_approved_today' => 0,
                    'schedules_today' => 0, 'last_activity' => 0, 'approvals' => 0,
                ];
            }
        };
        foreach ($flows as $f) {
            $pid = (int)$f['project_id'];
            $ensureProjectBucket($projAgg, $pid);
            $projAgg[$pid]['flow_total']++;
            if ((string)$f['status'] === AgentFlow::STATUS_ACTIVE) {
                $projAgg[$pid]['flow_active']++;
            }
            $a = $flowAgg[(int)$f['flow_id']] ?? null;
            if ($a !== null) {
                $projAgg[$pid]['runs_running'] += $a['running_count'];
                $projAgg[$pid]['runs_awaiting'] += $a['awaiting_count'];
                $projAgg[$pid]['runs_failed_24h'] += $a['failed_24h'];
                $projAgg[$pid]['last_activity'] = max($projAgg[$pid]['last_activity'], (int)$a['last_run_at']);
            }
        }

        // ---- 待办审批队列 ----
        $approvals = [];
        foreach ($tasks as $t) {
            $st = (string)$t['status'];
            $pid = (int)$t['project_id'];
            $ensureProjectBucket($projAgg, $pid);
            if ($st === AgentTask::STATUS_RUNNING) {
                $projAgg[$pid]['tasks_running']++;
            }
            if ($st !== AgentTask::STATUS_AWAITING_APPROVAL) {
                continue;
            }
            $projAgg[$pid]['tasks_awaiting']++;
            $sid = (int)($t['instance_session_id'] ?? 0) > 0 ? (int)$t['instance_session_id'] : (int)$t['session_id'];
            $approvals[] = [
                'kind' => 'task',
                'id' => (int)$t['task_id'],
                'project_id' => $pid,
                'project_name' => $projectNames[$pid] ?? ('#' . $pid),
                'title' => (string)__('任务 #%{1}', [(int)$t['task_id']]) . ' · ' . $this->taskAssigneeLabel($t, $roleNames),
                'excerpt' => $this->excerpt((string)$t['prompt'], 320),
                'status' => $st,
                'status_label' => (string)__('待审批'),
                'created_time' => (int)$t['created_time'],
                'age_seconds' => max(0, $now - (int)$t['created_time']),
                'assignee' => $this->taskAssigneeLabel($t, $roleNames),
                'session_id' => $sid,
                'flow_run_id' => (int)$t['flow_run_id'],
                'deep_link' => $sid > 0 ? '/agent/frontend/chat?session=' . $sid : '/agent/frontend/team#tasks',
                'actions' => ['approve', 'reject'],
                'detail' => [
                    'prompt' => $this->excerpt((string)$t['prompt'], 1200),
                    'error' => $this->excerpt((string)$t['error'], 500),
                    'created_by_type' => (string)$t['created_by_type'],
                    'mention_depth' => (int)$t['mention_depth'],
                    'require_approval' => (int)$t['require_approval'],
                    'session_id' => (int)$t['session_id'],
                    'instance_session_id' => (int)$t['instance_session_id'],
                ],
            ];
        }

        foreach ($runs as $r) {
            if ((string)$r['status'] !== AgentFlowRun::STATUS_AWAITING_APPROVAL) {
                continue;
            }
            $fid = (int)$r['flow_id'];
            $f = $flowById[$fid] ?? null;
            $pid = (int)($r['project_id'] ?? ($f['project_id'] ?? 0));
            $approvals[] = [
                'kind' => 'run',
                'id' => (int)$r['run_id'],
                'project_id' => $pid,
                'project_name' => $projectNames[$pid] ?? ('#' . $pid),
                'title' => (string)__('流程运行 #%{1}', [(int)$r['run_id']]) . ' · ' . (string)($f['name'] ?? ''),
                'excerpt' => $this->excerpt((string)($r['input_text'] ?? ''), 400),
                'status' => (string)$r['status'],
                'status_label' => (string)__('待审批'),
                'created_time' => (int)$r['created_time'],
                'age_seconds' => max(0, $now - (int)$r['created_time']),
                'assignee' => '',
                'session_id' => 0,
                'flow_id' => $fid,
                'deep_link' => $fid > 0 ? '/agent/frontend/flow?flow_id=' . $fid : '/agent/frontend/flow',
                'actions' => ['open'],
                'detail' => ['flow_name' => (string)($f['name'] ?? '')],
            ];
        }

        foreach ($toolApprovals as $ta) {
            $sid = (int)$ta['session_id'];
            $expired = ($now - (int)$ta['created_at']) > 150;
            $approvals[] = [
                'kind' => 'tool',
                'id' => (int)$ta['approval_id'],
                'project_id' => 0,
                'project_name' => '',
                'title' => (string)__('工具审批') . ' · ' . (string)$ta['skill_code'],
                'excerpt' => $this->excerpt((string)$ta['arguments'], 240),
                'status' => (string)$ta['status'],
                'status_label' => $expired ? (string)__('已超时') : (string)__('等待授权'),
                'created_time' => (int)$ta['created_at'],
                'age_seconds' => max(0, $now - (int)$ta['created_at']),
                'assignee' => '',
                'session_id' => $sid,
                'deep_link' => $sid > 0 ? '/agent/frontend/chat?session=' . $sid : '',
                'actions' => ['open'],
                'detail' => ['req_id' => (string)$ta['req_id'], 'kind' => (string)$ta['kind'], 'expired' => $expired],
            ];
        }

        foreach ($deliverables as $d) {
            $pid = (int)$d['project_id'];
            $ensureProjectBucket($projAgg, $pid);
            $st = (string)$d['status'];
            $updated = (int)$d['updated_time'];
            if ($st === AgentDeliverable::STATUS_REVIEW) {
                $projAgg[$pid]['deliverables_review']++;
                $sid = (int)$d['session_id'];
                $approvals[] = [
                    'kind' => 'deliverable',
                    'id' => (int)$d['deliverable_id'],
                    'project_id' => $pid,
                    'project_name' => $projectNames[$pid] ?? ('#' . $pid),
                    'title' => (string)$d['name'],
                    'excerpt' => $this->excerpt($this->deliverableExcerpt($d), 400),
                    'status' => $st,
                    'status_label' => (string)__('待复核'),
                    'created_time' => $updated,
                    'age_seconds' => max(0, $now - $updated),
                    'assignee' => '',
                    'session_id' => $sid,
                    'deep_link' => $sid > 0 ? '/agent/frontend/chat?session=' . $sid : '/agent/frontend/team#deliverables',
                    'actions' => ['approve', 'draft', 'open'],
                    'detail' => [
                        'type' => (string)$d['type'],
                        'url' => (string)$d['url'],
                        'path' => (string)$d['path'],
                        'tags' => $d['tags'],
                        'version' => (string)$d['version'],
                        'publish_state' => (string)$d['publish_state'],
                        'publish_verify' => (string)$d['publish_verify'],
                    ],
                ];
            }
            if ($st === AgentDeliverable::STATUS_APPROVED && $updated >= $todayStart) {
                $projAgg[$pid]['deliverables_approved_today']++;
            }
        }
        usort($approvals, static function (array $a, array $b): int {
            $rank = ['task' => 0, 'run' => 1, 'tool' => 2, 'deliverable' => 3];
            $ra = $rank[$a['kind']] ?? 9;
            $rb = $rank[$b['kind']] ?? 9;
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            return ((int)$a['created_time']) <=> ((int)$b['created_time']);
        });
        // 项目角标按完整队列计数（先计数再截断，避免队列超上限时项目数失真）
        foreach ($approvals as $ap) {
            $pid = (int)$ap['project_id'];
            $ensureProjectBucket($projAgg, $pid);
            $projAgg[$pid]['approvals']++;
        }
        if (count($approvals) > self::MAX_APPROVALS) {
            $approvals = array_slice($approvals, 0, self::MAX_APPROVALS);
            $this->note('approvals_limit');
        }

        // ---- 今日待办 ----
        $today = [];
        foreach ($approvals as $ap) {
            $today[] = [
                'bucket' => 'approval',
                'kind' => $ap['kind'],
                'id' => $ap['id'],
                'project_id' => $ap['project_id'],
                'title' => $ap['title'],
                'meta' => $ap['project_name'] . ' · ' . $ap['status_label'],
                'time' => $ap['created_time'],
                'deep_link' => $ap['deep_link'],
            ];
        }
        foreach ($runs as $r) {
            $created = (int)$r['created_time'];
            $st = (string)$r['status'];
            $fid = (int)$r['flow_id'];
            $f = $flowById[$fid] ?? null;
            $runPid = (int)($f['project_id'] ?? $r['project_id'] ?? 0);
            if ($st === AgentFlowRun::STATUS_FAILED && $created >= $dayAgo) {
                $today[] = [
                    'bucket' => 'failed', 'kind' => 'run', 'id' => (int)$r['run_id'],
                    'project_id' => $runPid,
                    'title' => (string)__('流程运行失败 #%{1}', [(int)$r['run_id']]) . ' · ' . (string)($f['name'] ?? ''),
                    'meta' => $projectNames[$runPid] ?? '',
                    'time' => $created,
                    'deep_link' => $fid > 0 ? '/agent/frontend/flow?flow_id=' . $fid : '/agent/frontend/flow',
                ];
            } elseif (in_array($st, [AgentFlowRun::STATUS_RUNNING, AgentFlowRun::STATUS_QUEUED], true)) {
                $started = (int)($r['started_time'] ?? 0) > 0 ? (int)$r['started_time'] : $created;
                $stuck = ($now - $started) > 1800;
                $today[] = [
                    'bucket' => 'running', 'kind' => 'run', 'id' => (int)$r['run_id'],
                    'project_id' => $runPid,
                    'title' => (string)__('流程运行中 #%{1}', [(int)$r['run_id']]) . ' · ' . (string)($f['name'] ?? ''),
                    'meta' => ($projectNames[$runPid] ?? '') . ($stuck ? ' · ' . __('疑似卡住（超过 30 分钟无进展）') : ''),
                    'time' => $created,
                    'deep_link' => $fid > 0 ? '/agent/frontend/flow?flow_id=' . $fid : '/agent/frontend/flow',
                ];
            }
        }
        foreach ($schedules as $s) {
            $next = (int)$s['next_run_at'];
            $pid = $this->scheduleProjectId($s, $flowById);
            if ($projectId > 0 && $pid !== $projectId) {
                continue;
            }
            if ($next >= $todayStart && $next < $todayEnd && (string)$s['status'] === AgentSchedule::STATUS_ENABLED) {
                $fid = (int)($s['flow_id'] ?? 0);
                $ensureProjectBucket($projAgg, $pid);
                $projAgg[$pid]['schedules_today']++;
                $today[] = [
                    'bucket' => 'schedule', 'kind' => 'schedule', 'id' => (int)$s['schedule_id'],
                    'project_id' => $pid,
                    'title' => (string)$s['name'],
                    'meta' => (string)$s['trigger_expr'] . ' · ' . ($projectNames[$pid] ?? ''),
                    'time' => $next,
                    'deep_link' => $fid > 0 ? '/agent/frontend/flow?flow_id=' . $fid : '/agent/frontend/flow',
                ];
            }
        }
        usort($today, static function (array $a, array $b): int {
            $rank = ['approval' => 0, 'failed' => 1, 'running' => 2, 'schedule' => 3];
            $ra = $rank[$a['bucket']] ?? 9;
            $rb = $rank[$b['bucket']] ?? 9;
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            return $a['bucket'] === 'schedule'
                ? ((int)$a['time']) <=> ((int)$b['time'])
                : ((int)$b['time']) <=> ((int)$a['time']);
        });
        if (count($today) > self::MAX_TODAY) {
            // 配额保留：审批/失败可能长期堆积，不能把今日定时整体饿死
            $scheduleItems = array_values(array_filter($today, static fn(array $t): bool => $t['bucket'] === 'schedule'));
            $rest = array_values(array_filter($today, static fn(array $t): bool => $t['bucket'] !== 'schedule'));
            $reserve = min(count($scheduleItems), 30);
            $today = array_merge(
                array_slice($rest, 0, self::MAX_TODAY - $reserve),
                array_slice($scheduleItems, 0, $reserve)
            );
            $this->note('today_items_limit');
        }

        // ---- 今日完成/失败 KPI ----
        $todayStats = $this->todayStats($todayStart, $projectId);
        foreach ([
            'tasks_done_by_project' => 'tasks_done_today',
            'tasks_failed_by_project' => 'tasks_failed_today',
            'runs_done_by_project' => 'runs_done_today',
            'runs_failed_by_project' => 'runs_failed_today',
        ] as $src => $dst) {
            foreach ($todayStats[$src] as $pid => $count) {
                $pid = (int)$pid;
                $ensureProjectBucket($projAgg, $pid);
                $projAgg[$pid][$dst] = (int)$count;
            }
        }

        // ---- 流程行组装 ----
        $flowRows = [];
        foreach ($flows as $f) {
            $fid = (int)$f['flow_id'];
            $pid = (int)$f['project_id'];
            $a = $flowAgg[$fid] ?? [];
            $st = $flowStats[$fid] ?? [];
            $sch = $scheduleByFlow[$fid] ?? null;
            $flowRows[] = [
                'flow_id' => $fid,
                'project_id' => $pid,
                'project_name' => $projectNames[$pid] ?? ('#' . $pid),
                'name' => (string)$f['name'],
                'status' => (string)$f['status'],
                'version' => (int)$f['version'],
                'node_count' => (int)$f['node_count'],
                'has_unresolved_vars' => (int)$f['has_unresolved_vars'],
                'run_count' => (int)($st['run_count'] ?? 0),
                'run_count_window' => (int)($a['run_count_window'] ?? 0),
                'running_count' => (int)($a['running_count'] ?? 0),
                'awaiting_count' => (int)($a['awaiting_count'] ?? 0),
                'failed_24h' => (int)($a['failed_24h'] ?? 0),
                'last_run_at' => (int)($a['last_run_at'] ?? 0) > 0 ? (int)$a['last_run_at'] : (int)($st['last_run_at'] ?? 0),
                'last_run_status' => (string)($a['last_run_status'] ?? '') !== '' ? (string)$a['last_run_status'] : (string)($st['last_run_status'] ?? ''),
                'last_run_id' => (int)($a['last_run_id'] ?? 0),
                'deliverable_count' => (int)($st['deliverable_count'] ?? 0),
                'total_tokens' => (int)($st['total_tokens'] ?? 0),
                'total_cost' => round((float)($st['total_cost'] ?? 0), 6),
                'schedule' => $sch === null ? null : [
                    'schedule_id' => (int)$sch['schedule_id'],
                    'name' => (string)$sch['name'],
                    'trigger_expr' => (string)$sch['trigger_expr'],
                    'status' => (string)$sch['status'],
                    'next_run_at' => (int)$sch['next_run_at'],
                    'last_run_at' => (int)$sch['last_run_at'],
                ],
            ];
        }
        usort($flowRows, static function (array $a, array $b): int {
            $rank = static function (array $f): int {
                if ($f['running_count'] > 0) {
                    return 0;
                }
                if ($f['awaiting_count'] > 0) {
                    return 1;
                }
                if ($f['failed_24h'] > 0) {
                    return 2;
                }
                return $f['status'] === AgentFlow::STATUS_ACTIVE ? 3 : 4;
            };
            $ra = $rank($a);
            $rb = $rank($b);
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            return $b['last_run_at'] <=> $a['last_run_at'];
        });

        // ---- 项目输出（含项目内流程摘要） ----
        $projectFlows = [];
        foreach ($flowRows as $fr) {
            $projectFlows[(int)$fr['project_id']][] = $fr;
        }
        $projectOut = [];
        foreach ($projects as $p) {
            $pid = (int)$p['project_id'];
            $agg = $projAgg[$pid] ?? [];
            $flowList = $projectFlows[$pid] ?? [];
            $lastActivity = (int)($agg['last_activity'] ?? 0);
            foreach ($flowList as $fr) {
                $lastActivity = max($lastActivity, (int)$fr['last_run_at']);
            }
            $projectOut[] = [
                'project_id' => $pid,
                'name' => (string)$p['name'],
                'status' => (string)$p['status'],
                'workdir' => (string)$p['workdir'],
                'flow_total' => (int)($agg['flow_total'] ?? 0),
                'flow_active' => (int)($agg['flow_active'] ?? 0),
                'runs_running' => (int)($agg['runs_running'] ?? 0),
                'runs_awaiting' => (int)($agg['runs_awaiting'] ?? 0),
                'runs_failed_24h' => (int)($agg['runs_failed_24h'] ?? 0),
                'tasks_awaiting' => (int)($agg['tasks_awaiting'] ?? 0),
                'tasks_running' => (int)($agg['tasks_running'] ?? 0),
                'tasks_done_today' => (int)($agg['tasks_done_today'] ?? 0),
                'tasks_failed_today' => (int)($agg['tasks_failed_today'] ?? 0),
                'runs_done_today' => (int)($agg['runs_done_today'] ?? 0),
                'runs_failed_today' => (int)($agg['runs_failed_today'] ?? 0),
                'deliverables_review' => (int)($agg['deliverables_review'] ?? 0),
                'deliverables_approved_today' => (int)($agg['deliverables_approved_today'] ?? 0),
                'schedules_today' => (int)($agg['schedules_today'] ?? 0),
                'approvals' => (int)($agg['approvals'] ?? 0),
                'last_activity' => $lastActivity,
                'flows' => array_slice($flowList, 0, 12),
            ];
        }
        // 组织级流程/任务存在时补一个伪项目，避免驾驶舱漏看
        $hasOrgProject = false;
        foreach ($projectOut as $po) {
            if ((int)$po['project_id'] === 0) {
                $hasOrgProject = true;
                break;
            }
        }
        if ($projectId === 0 && isset($projectFlows[0]) && !$hasOrgProject) {
            $agg = $projAgg[0] ?? [];
            $projectOut[] = [
                'project_id' => 0,
                'name' => (string)__('组织级', 'Organization'),
                'status' => 'active',
                'workdir' => '',
                'flow_total' => (int)($agg['flow_total'] ?? 0),
                'flow_active' => (int)($agg['flow_active'] ?? 0),
                'runs_running' => (int)($agg['runs_running'] ?? 0),
                'runs_awaiting' => (int)($agg['runs_awaiting'] ?? 0),
                'runs_failed_24h' => (int)($agg['runs_failed_24h'] ?? 0),
                'tasks_awaiting' => (int)($agg['tasks_awaiting'] ?? 0),
                'tasks_running' => (int)($agg['tasks_running'] ?? 0),
                'tasks_done_today' => (int)($agg['tasks_done_today'] ?? 0),
                'tasks_failed_today' => (int)($agg['tasks_failed_today'] ?? 0),
                'runs_done_today' => (int)($agg['runs_done_today'] ?? 0),
                'runs_failed_today' => (int)($agg['runs_failed_today'] ?? 0),
                'deliverables_review' => (int)($agg['deliverables_review'] ?? 0),
                'deliverables_approved_today' => (int)($agg['deliverables_approved_today'] ?? 0),
                'schedules_today' => (int)($agg['schedules_today'] ?? 0),
                'approvals' => (int)($agg['approvals'] ?? 0),
                'last_activity' => (int)($agg['last_activity'] ?? 0),
                'flows' => $projectFlows[0],
            ];
        }

        // ---- 调度输出 ----
        $scheduleOut = [];
        foreach ($schedules as $s) {
            $pid = $this->scheduleProjectId($s, $flowById);
            if ($projectId > 0 && $pid !== $projectId) {
                continue;
            }
            $scheduleOut[] = [
                'schedule_id' => (int)$s['schedule_id'],
                'name' => (string)$s['name'],
                'trigger_expr' => (string)$s['trigger_expr'],
                'status' => (string)$s['status'],
                'flow_id' => (int)($s['flow_id'] ?? 0),
                'project_id' => $pid,
                'next_run_at' => (int)$s['next_run_at'],
                'last_run_at' => (int)$s['last_run_at'],
                'run_count' => (int)$s['run_count'],
                'fail_count' => (int)$s['fail_count'],
            ];
        }

        return [
            'generated_at' => $now,
            'window' => ['days' => $days, 'since' => $since, 'project_id' => $projectId],
            'kpis' => [
                // 计数一律走 COUNT 真值：列表有扫描上限，截断列表不能冒充全量
                'projects_active' => $this->countRows(AgentProject::class, static fn(Model $q) => $q->where(AgentProject::schema_fields_STATUS, AgentProject::STATUS_ACTIVE), $projectId),
                'flows_total' => $this->countRows(AgentFlow::class, null, $projectId),
                'flows_active' => $this->countRows(AgentFlow::class, static fn(Model $q) => $q->where(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_ACTIVE), $projectId),
                'runs_active' => $this->countRows(AgentFlowRun::class, static fn(Model $q) => $q->where(AgentFlowRun::schema_fields_STATUS, [
                    AgentFlowRun::STATUS_QUEUED, AgentFlowRun::STATUS_RUNNING, AgentFlowRun::STATUS_AWAITING_APPROVAL,
                ], 'IN'), $projectId),
                'runs_awaiting' => $this->countRows(AgentFlowRun::class, static fn(Model $q) => $q->where(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_AWAITING_APPROVAL), $projectId),
                'runs_failed_24h' => $this->countRows(AgentFlowRun::class, static fn(Model $q) => $q
                    ->where(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_FAILED)
                    ->where(AgentFlowRun::schema_fields_CREATED_TIME, $dayAgo, '>='), $projectId),
                'tasks_awaiting' => $this->countRows(AgentTask::class, static fn(Model $q) => $q->where(AgentTask::schema_fields_STATUS, AgentTask::STATUS_AWAITING_APPROVAL), $projectId),
                'tasks_running' => $this->countRows(AgentTask::class, static fn(Model $q) => $q->where(AgentTask::schema_fields_STATUS, AgentTask::STATUS_RUNNING), $projectId),
                'tasks_done_today' => (int)$todayStats['tasks_done'],
                'tasks_failed_today' => (int)$todayStats['tasks_failed'],
                'runs_done_today' => (int)$todayStats['runs_done'],
                'runs_failed_today' => (int)$todayStats['runs_failed'],
                'deliverables_review' => $this->countRows(AgentDeliverable::class, static fn(Model $q) => $q->where(AgentDeliverable::schema_fields_STATUS, AgentDeliverable::STATUS_REVIEW), $projectId),
                'deliverables_approved_today' => $this->countRows(AgentDeliverable::class, static fn(Model $q) => $q
                    ->where(AgentDeliverable::schema_fields_STATUS, AgentDeliverable::STATUS_APPROVED)
                    ->where(AgentDeliverable::schema_fields_UPDATED_TIME, $todayStart, '>='), $projectId),
                'schedules_enabled' => count(array_filter($scheduleOut, static fn(array $s): bool => $s['status'] === AgentSchedule::STATUS_ENABLED)),
                'schedules_today' => count(array_filter($scheduleOut, static fn(array $s): bool => (int)$s['next_run_at'] >= $todayStart && (int)$s['next_run_at'] < $todayEnd)),
                'approvals_total' => $this->countRows(AgentTask::class, static fn(Model $q) => $q->where(AgentTask::schema_fields_STATUS, AgentTask::STATUS_AWAITING_APPROVAL), $projectId)
                    + $this->countRows(AgentFlowRun::class, static fn(Model $q) => $q->where(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_AWAITING_APPROVAL), $projectId)
                    + $this->countRows(AgentDeliverable::class, static fn(Model $q) => $q->where(AgentDeliverable::schema_fields_STATUS, AgentDeliverable::STATUS_REVIEW), $projectId)
                    + count($toolApprovals),
            ],
            'projects' => $projectOut,
            'flows' => $flowRows,
            'approvals' => $approvals,
            'today' => $today,
            'schedules' => $scheduleOut,
            'warnings' => array_values(array_unique($this->warnings)),
        ];
    }

    // ------------------------------------------------------------------
    // 加载器（全部带扫描上限）
    // ------------------------------------------------------------------

    /** @return list<array<string,mixed>> */
    private function loadProjects(int $projectId): array
    {
        try {
            $q = $this->fresh(AgentProject::class);
            if ($projectId > 0) {
                $q->where(AgentProject::schema_fields_PROJECT_ID, $projectId);
            }
            $rows = $q->order(AgentProject::schema_fields_PROJECT_ID, 'ASC')
                ->limit(self::MAX_PROJECTS)->select()->fetchArray();
            $out = [];
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $out[] = [
                    'project_id' => (int)($row[AgentProject::schema_fields_PROJECT_ID] ?? 0),
                    'name' => (string)($row[AgentProject::schema_fields_NAME] ?? ''),
                    'status' => (string)($row[AgentProject::schema_fields_STATUS] ?? ''),
                    'workdir' => (string)($row[AgentProject::schema_fields_WORKDIR] ?? ''),
                    'updated_time' => (int)($row[AgentProject::schema_fields_UPDATED_TIME] ?? 0),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            $this->warn('projects', $e);
            return [];
        }
    }

    /** @return list<array<string,mixed>> */
    private function loadFlows(int $projectId): array
    {
        try {
            $q = $this->fresh(AgentFlow::class);
            if ($projectId > 0) {
                $q->where(AgentFlow::schema_fields_PROJECT_ID, $projectId);
            }
            $rows = $q->order(AgentFlow::schema_fields_UPDATED_TIME, 'DESC')
                ->limit(self::MAX_FLOWS)->select()->fetchArray();
            $out = [];
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $graph = json_decode((string)($row[AgentFlow::schema_fields_GRAPH_JSON] ?? ''), true);
                $out[] = [
                    'flow_id' => (int)($row[AgentFlow::schema_fields_FLOW_ID] ?? 0),
                    'project_id' => (int)($row[AgentFlow::schema_fields_PROJECT_ID] ?? 0),
                    'name' => (string)($row[AgentFlow::schema_fields_NAME] ?? ''),
                    'status' => (string)($row[AgentFlow::schema_fields_STATUS] ?? ''),
                    'version' => (int)($row[AgentFlow::schema_fields_VERSION] ?? 0),
                    'has_unresolved_vars' => (int)($row[AgentFlow::schema_fields_HAS_UNRESOLVED_VARS] ?? 0),
                    'node_count' => is_array($graph) && is_array($graph['nodes'] ?? null) ? count($graph['nodes']) : 0,
                    'updated_time' => (int)($row[AgentFlow::schema_fields_UPDATED_TIME] ?? 0),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            $this->warn('flows', $e);
            return [];
        }
    }

    /** @return array<int,array<string,mixed>> */
    private function loadFlowStats(array $flowIds): array
    {
        if ($flowIds === []) {
            return [];
        }
        try {
            return ObjectManager::getInstance(FlowStatsService::class)->statsForFlows($flowIds);
        } catch (\Throwable $e) {
            $this->warn('flow_stats', $e);
            return [];
        }
    }

    /**
     * 近期运行 + 全部非终态运行（后者防「窗口外的在跑/待批」被漏掉）。
     *
     * @return list<array<string,mixed>>
     */
    private function loadRuns(int $projectId, int $since): array
    {
        $merged = [];
        try {
            $q = $this->fresh(AgentFlowRun::class);
            if ($projectId > 0) {
                $q->where(AgentFlowRun::schema_fields_PROJECT_ID, $projectId);
            }
            $rows = $q->where(AgentFlowRun::schema_fields_CREATED_TIME, $since, '>=')
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(self::MAX_RUNS)->select()->fetchArray();
            if (count((array)$rows) >= self::MAX_RUNS) {
                $this->note('runs_limit');
            }
            foreach ((array)$rows as $row) {
                $this->mergeRun($merged, $row);
            }
        } catch (\Throwable $e) {
            $this->warn('runs', $e);
        }
        try {
            $q = $this->fresh(AgentFlowRun::class);
            if ($projectId > 0) {
                $q->where(AgentFlowRun::schema_fields_PROJECT_ID, $projectId);
            }
            $rows = $q->where(AgentFlowRun::schema_fields_STATUS, [
                AgentFlowRun::STATUS_QUEUED,
                AgentFlowRun::STATUS_RUNNING,
                AgentFlowRun::STATUS_AWAITING_APPROVAL,
            ], 'IN')
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(self::MAX_ACTIVE_RUNS)->select()->fetchArray();
            foreach ((array)$rows as $row) {
                $this->mergeRun($merged, $row);
            }
        } catch (\Throwable $e) {
            $this->warn('active_runs', $e);
        }
        return array_values($merged);
    }

    /** @param array<int,array<string,mixed>> $merged */
    private function mergeRun(array &$merged, mixed $row): void
    {
        if (!is_array($row)) {
            return;
        }
        $rid = (int)($row[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
        if ($rid <= 0 || isset($merged[$rid])) {
            return;
        }
        $merged[$rid] = [
            'run_id' => $rid,
            'flow_id' => (int)($row[AgentFlowRun::schema_fields_FLOW_ID] ?? 0),
            'project_id' => (int)($row[AgentFlowRun::schema_fields_PROJECT_ID] ?? 0),
            'task_id' => (string)($row[AgentFlowRun::schema_fields_TASK_ID] ?? ''),
            'status' => (string)($row[AgentFlowRun::schema_fields_STATUS] ?? ''),
            'input_text' => (string)($row[AgentFlowRun::schema_fields_INPUT_TEXT] ?? ''),
            'created_time' => (int)($row[AgentFlowRun::schema_fields_CREATED_TIME] ?? 0),
            'started_time' => (int)($row[AgentFlowRun::schema_fields_STARTED_TIME] ?? 0),
            'finished_time' => (int)($row[AgentFlowRun::schema_fields_FINISHED_TIME] ?? 0),
        ];
    }

    /**
     * 全部待批任务 + 窗口内任务（创建或结束在窗口内）。
     *
     * @return list<array<string,mixed>>
     */
    private function loadTasks(int $projectId, int $since): array
    {
        $merged = [];
        $collect = function (callable $configure, int $limit, string $warnKey) use (&$merged, $projectId): void {
            try {
                $q = $this->fresh(AgentTask::class);
                if ($projectId > 0) {
                    $q->where(AgentTask::schema_fields_PROJECT_ID, $projectId);
                }
                $configure($q);
                $rows = $q->order(AgentTask::schema_fields_TASK_ID, 'DESC')->limit($limit)->select()->fetchArray();
                foreach ((array)$rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $tid = (int)($row[AgentTask::schema_fields_TASK_ID] ?? 0);
                    if ($tid <= 0 || isset($merged[$tid])) {
                        continue;
                    }
                    $merged[$tid] = [
                        'task_id' => $tid,
                        'project_id' => (int)($row[AgentTask::schema_fields_PROJECT_ID] ?? 0),
                        'session_id' => (int)($row[AgentTask::schema_fields_SESSION_ID] ?? 0),
                        'flow_run_id' => (int)($row[AgentTask::schema_fields_FLOW_RUN_ID] ?? 0),
                        'assignee_role_id' => (int)($row[AgentTask::schema_fields_ASSIGNEE_ROLE_ID] ?? 0),
                        'assignee_agent_code' => (string)($row[AgentTask::schema_fields_ASSIGNEE_AGENT_CODE] ?? ''),
                        'prompt' => (string)($row[AgentTask::schema_fields_PROMPT] ?? ''),
                        'require_approval' => (int)($row[AgentTask::schema_fields_REQUIRE_APPROVAL] ?? 0),
                        'status' => (string)($row[AgentTask::schema_fields_STATUS] ?? ''),
                        'instance_session_id' => (int)($row[AgentTask::schema_fields_INSTANCE_SESSION_ID] ?? 0),
                        'mention_depth' => (int)($row[AgentTask::schema_fields_MENTION_DEPTH] ?? 0),
                        'error' => (string)($row[AgentTask::schema_fields_ERROR] ?? ''),
                        'created_by_type' => (string)($row[AgentTask::schema_fields_CREATED_BY_TYPE] ?? ''),
                        'created_time' => (int)($row[AgentTask::schema_fields_CREATED_TIME] ?? 0),
                        'finished_time' => (int)($row[AgentTask::schema_fields_FINISHED_TIME] ?? 0),
                    ];
                }
            } catch (\Throwable $e) {
                $this->warn($warnKey, $e);
            }
        };
        $collect(static fn(Model $q) => $q->where(AgentTask::schema_fields_STATUS, AgentTask::STATUS_AWAITING_APPROVAL), self::MAX_AWAITING_TASKS, 'tasks_awaiting');
        $collect(static fn(Model $q) => $q->where(AgentTask::schema_fields_CREATED_TIME, $since, '>='), self::MAX_TASKS, 'tasks_recent');
        $collect(static fn(Model $q) => $q->where(AgentTask::schema_fields_FINISHED_TIME, $since, '>='), self::MAX_TASKS, 'tasks_finished');
        // 在途任务跨窗口：创建早于窗口但仍在排队/执行的，不能被「近期」腿漏掉
        $collect(static fn(Model $q) => $q->where(AgentTask::schema_fields_STATUS, [AgentTask::STATUS_QUEUED, AgentTask::STATUS_RUNNING], 'IN'), self::MAX_TASKS, 'tasks_active');
        return array_values($merged);
    }

    /** @return list<array<string,mixed>> */
    private function loadDeliverables(int $projectId, int $since): array
    {
        $merged = [];
        $collect = function (callable $configure, int $limit, string $warnKey) use (&$merged, $projectId): void {
            try {
                $q = $this->fresh(AgentDeliverable::class);
                if ($projectId > 0) {
                    $q->where(AgentDeliverable::schema_fields_PROJECT_ID, $projectId);
                }
                $configure($q);
                $rows = $q->order(AgentDeliverable::schema_fields_DELIVERABLE_ID, 'DESC')
                    ->limit($limit)->select()->fetchArray();
                foreach ((array)$rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $did = (int)($row[AgentDeliverable::schema_fields_DELIVERABLE_ID] ?? 0);
                    if ($did <= 0 || isset($merged[$did])) {
                        continue;
                    }
                    $merged[$did] = [
                        'deliverable_id' => $did,
                        'project_id' => (int)($row[AgentDeliverable::schema_fields_PROJECT_ID] ?? 0),
                        'name' => (string)($row[AgentDeliverable::schema_fields_NAME] ?? ''),
                        'type' => (string)($row[AgentDeliverable::schema_fields_TYPE] ?? ''),
                        'status' => (string)($row[AgentDeliverable::schema_fields_STATUS] ?? ''),
                        'version' => (string)($row[AgentDeliverable::schema_fields_VERSION] ?? ''),
                        'url' => (string)($row[AgentDeliverable::schema_fields_URL] ?? ''),
                        'path' => (string)($row[AgentDeliverable::schema_fields_PATH] ?? ''),
                        'session_id' => (int)($row[AgentDeliverable::schema_fields_SESSION_ID] ?? 0),
                        'publish_state' => (string)($row[AgentDeliverable::schema_fields_PUBLISH_STATE] ?? ''),
                        'publish_verify' => (string)($row[AgentDeliverable::schema_fields_PUBLISH_VERIFY] ?? ''),
                        'tags' => DeliverableTagCodec::decode($row[AgentDeliverable::schema_fields_TAGS] ?? ''),
                        'created_time' => (int)($row[AgentDeliverable::schema_fields_CREATED_TIME] ?? 0),
                        'updated_time' => (int)($row[AgentDeliverable::schema_fields_UPDATED_TIME] ?? 0),
                    ];
                }
            } catch (\Throwable $e) {
                $this->warn($warnKey, $e);
            }
        };
        $collect(static fn(Model $q) => $q->where(AgentDeliverable::schema_fields_STATUS, AgentDeliverable::STATUS_REVIEW), self::MAX_REVIEW_DELIVERABLES, 'deliverables_review');
        $collect(static fn(Model $q) => $q->where(AgentDeliverable::schema_fields_UPDATED_TIME, $since, '>='), self::MAX_DELIVERABLES, 'deliverables_recent');
        return array_values($merged);
    }

    /**
     * 启用的定时调度（含绑定流程/项目解析）。
     *
     * @return list<array<string,mixed>>
     */
    private function loadSchedules(): array
    {
        try {
            $rows = $this->fresh(AgentSchedule::class)
                ->where(AgentSchedule::schema_fields_STATUS, AgentSchedule::STATUS_ENABLED)
                ->order(AgentSchedule::schema_fields_SCHEDULE_ID, 'DESC')
                ->limit(self::MAX_SCHEDULES)->select()->fetchArray();
            if (count((array)$rows) >= self::MAX_SCHEDULES) {
                $this->note('schedules_limit');
            }
            $out = [];
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $ctxRaw = (string)($row[AgentSchedule::schema_fields_CONTEXT] ?? '');
                $ctx = json_decode($ctxRaw, true);
                $flowId = is_array($ctx) ? (int)($ctx['flow_id'] ?? 0) : 0;
                if ($flowId <= 0 && preg_match('/flow_id\s*=\s*(\d+)/', (string)($row[AgentSchedule::schema_fields_PROMPT] ?? ''), $m)) {
                    $flowId = (int)$m[1];
                }
                $out[] = [
                    'schedule_id' => (int)($row[AgentSchedule::schema_fields_SCHEDULE_ID] ?? 0),
                    'name' => (string)($row[AgentSchedule::schema_fields_NAME] ?? ''),
                    'trigger_expr' => (string)($row[AgentSchedule::schema_fields_TRIGGER_EXPR] ?? ''),
                    'status' => (string)($row[AgentSchedule::schema_fields_STATUS] ?? ''),
                    'flow_id' => $flowId,
                    'project_id' => is_array($ctx) ? (int)($ctx['project_id'] ?? 0) : 0,
                    'next_run_at' => (int)($row[AgentSchedule::schema_fields_NEXT_RUN_AT] ?? 0),
                    'last_run_at' => (int)($row[AgentSchedule::schema_fields_LAST_RUN_AT] ?? 0),
                    'run_count' => (int)($row[AgentSchedule::schema_fields_RUN_COUNT] ?? 0),
                    'fail_count' => (int)($row[AgentSchedule::schema_fields_FAIL_COUNT] ?? 0),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            $this->warn('schedules', $e);
            return [];
        }
    }

    /** @return list<array<string,mixed>> */
    private function loadToolApprovals(): array
    {
        try {
            $rows = $this->fresh(AgentToolApproval::class)
                ->where(AgentToolApproval::schema_fields_STATUS, AgentToolApproval::STATUS_PENDING)
                ->order(AgentToolApproval::schema_fields_APPROVAL_ID, 'DESC')
                ->limit(50)->select()->fetchArray();
            if (count((array)$rows) >= 50) {
                $this->note('tool_approvals_limit');
            }
            $out = [];
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $out[] = [
                    'approval_id' => (int)($row[AgentToolApproval::schema_fields_APPROVAL_ID] ?? 0),
                    'req_id' => (string)($row[AgentToolApproval::schema_fields_REQ_ID] ?? ''),
                    'session_id' => (int)($row[AgentToolApproval::schema_fields_SESSION_ID] ?? 0),
                    'skill_code' => (string)($row[AgentToolApproval::schema_fields_SKILL_CODE] ?? ''),
                    'kind' => (string)($row[AgentToolApproval::schema_fields_KIND] ?? 'tool'),
                    'arguments' => (string)($row[AgentToolApproval::schema_fields_ARGUMENTS] ?? ''),
                    'status' => (string)($row[AgentToolApproval::schema_fields_STATUS] ?? ''),
                    'created_at' => (int)($row[AgentToolApproval::schema_fields_CREATED_AT] ?? 0),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            $this->warn('tool_approvals', $e);
            return [];
        }
    }

    /** @return array<int,string> role_id → name */
    private function loadRoleNames(): array
    {
        try {
            $rows = $this->fresh(AgentRole::class)
                ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
                ->limit(500)->select()->fetchArray();
            $out = [];
            foreach ((array)$rows as $row) {
                if (is_array($row)) {
                    $out[(int)($row[AgentRole::schema_fields_ROLE_ID] ?? 0)] = (string)($row[AgentRole::schema_fields_NAME] ?? '');
                }
            }
            return $out;
        } catch (\Throwable $e) {
            $this->warn('roles', $e);
            return [];
        }
    }

    /**
     * 今日终态计数（任务/运行各自按 finished_time 精确取，不受窗口截断影响）。
     *
     * @return array{tasks_done:int,tasks_failed:int,runs_done:int,runs_failed:int}
     */
    private function todayStats(int $todayStart, int $projectId = 0): array
    {
        $out = [
            'tasks_done' => 0, 'tasks_failed' => 0, 'runs_done' => 0, 'runs_failed' => 0,
            'tasks_done_by_project' => [], 'tasks_failed_by_project' => [],
            'runs_done_by_project' => [], 'runs_failed_by_project' => [],
        ];
        try {
            $q = $this->fresh(AgentTask::class)
                ->where(AgentTask::schema_fields_FINISHED_TIME, $todayStart, '>=');
            if ($projectId > 0) {
                $q->where(AgentTask::schema_fields_PROJECT_ID, $projectId);
            }
            $rows = $q->limit(1000)->select()->fetchArray();
            if (count((array)$rows) >= 1000) {
                $this->note('today_limit');
            }
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $st = (string)($row[AgentTask::schema_fields_STATUS] ?? '');
                $pid = (int)($row[AgentTask::schema_fields_PROJECT_ID] ?? 0);
                if ($st === AgentTask::STATUS_DONE) {
                    $out['tasks_done']++;
                    $out['tasks_done_by_project'][$pid] = (int)($out['tasks_done_by_project'][$pid] ?? 0) + 1;
                } elseif ($st === AgentTask::STATUS_FAILED) {
                    $out['tasks_failed']++;
                    $out['tasks_failed_by_project'][$pid] = (int)($out['tasks_failed_by_project'][$pid] ?? 0) + 1;
                }
            }
        } catch (\Throwable $e) {
            $this->warn('today_tasks', $e);
        }
        try {
            $q = $this->fresh(AgentFlowRun::class)
                ->where(AgentFlowRun::schema_fields_FINISHED_TIME, $todayStart, '>=');
            if ($projectId > 0) {
                $q->where(AgentFlowRun::schema_fields_PROJECT_ID, $projectId);
            }
            $rows = $q->limit(1000)->select()->fetchArray();
            if (count((array)$rows) >= 1000) {
                $this->note('today_limit');
            }
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $st = (string)($row[AgentFlowRun::schema_fields_STATUS] ?? '');
                $pid = (int)($row[AgentFlowRun::schema_fields_PROJECT_ID] ?? 0);
                if ($st === AgentFlowRun::STATUS_DONE) {
                    $out['runs_done']++;
                    $out['runs_done_by_project'][$pid] = (int)($out['runs_done_by_project'][$pid] ?? 0) + 1;
                } elseif ($st === AgentFlowRun::STATUS_FAILED) {
                    $out['runs_failed']++;
                    $out['runs_failed_by_project'][$pid] = (int)($out['runs_failed_by_project'][$pid] ?? 0) + 1;
                }
            }
        } catch (\Throwable $e) {
            $this->warn('today_runs', $e);
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // 工具
    // ------------------------------------------------------------------

    private function fresh(string $modelClass): Model
    {
        /** @var Model $model */
        $model = clone ObjectManager::getInstance($modelClass);
        return $model->reset()->clearQuery();
    }

    /**
     * 真计数（COUNT）：列表有上限时 KPI 不得用列表长度冒充全量。
     *
     * @param callable(Model):mixed|null $configure
     */
    private function countRows(string $modelClass, ?callable $configure, int $projectId = 0): int
    {
        try {
            $q = $this->fresh($modelClass);
            if ($projectId > 0) {
                $q->where('project_id', $projectId);
            }
            if ($configure !== null) {
                $configure($q);
            }
            return (int)$q->count();
        } catch (\Throwable $e) {
            $this->warn('count', $e);
            return 0;
        }
    }

    /** 调度归属项目：绑定流程优先，其次 context.project_id（0=组织级/未知） */
    private function scheduleProjectId(array $s, array $flowById): int
    {
        $fid = (int)($s['flow_id'] ?? 0);
        if ($fid > 0 && isset($flowById[$fid])) {
            return (int)($flowById[$fid]['project_id'] ?? 0);
        }
        return (int)($s['project_id'] ?? 0);
    }

    /** @param array<string,mixed> $task @param array<int,string> $roleNames */
    private function taskAssigneeLabel(array $task, array $roleNames): string
    {
        $roleId = (int)($task['assignee_role_id'] ?? 0);
        if ($roleId > 0 && ($roleNames[$roleId] ?? '') !== '') {
            return (string)$roleNames[$roleId];
        }
        $code = (string)($task['assignee_agent_code'] ?? '');
        return $code !== '' ? $code : (string)__('智能体');
    }

    private function deliverableExcerpt(array $d): string
    {
        $parts = [];
        if (($d['type'] ?? '') !== '') {
            $parts[] = (string)$d['type'];
        }
        if (($d['version'] ?? '') !== '') {
            $v = (string)$d['version'];
            $parts[] = str_starts_with($v, 'v') ? $v : 'v' . $v;
        }
        $tags = is_array($d['tags'] ?? null) ? $d['tags'] : [];
        foreach (array_slice($tags, 0, 3) as $tag) {
            $label = is_array($tag) ? (string)($tag['label'] ?? '') : (string)$tag;
            if ($label !== '') {
                $parts[] = $label;
            }
        }
        if (($d['path'] ?? '') !== '') {
            $parts[] = (string)$d['path'];
        } elseif (($d['url'] ?? '') !== '') {
            $parts[] = (string)$d['url'];
        }
        return implode(' · ', $parts);
    }

    private function excerpt(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '…' : $text;
    }

    private function warn(string $key, \Throwable $e): void
    {
        ExceptionHumanizer::swallow($e, 'cockpit_' . $key);
        // 细节只进日志：驾驶舱是主管界面，不把异常原文当业务信息展示
        error_log('[weline-agent] cockpit ' . $key . ': ' . mb_substr($e->getMessage(), 0, 300));
        $this->warnings[] = $key;
    }

    /** 非异常类降级（如列表达到扫描上限）：只记 key，前端统一提示。 */
    private function note(string $key): void
    {
        $this->warnings[] = $key;
    }
}
