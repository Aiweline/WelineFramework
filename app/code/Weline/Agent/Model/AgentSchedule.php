<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 智能体调度任务模型
 *
 * 基于 Cron 的自动化调度执行
 */
#[Table(comment: '智能体调度任务表')]
#[Index(name: 'idx_role_id', columns: ['role_id'])]
#[Index(name: 'idx_status', columns: ['status'])]
#[Index(name: 'idx_next_run', columns: ['next_run_at'])]
class AgentSchedule extends Model
{
    public const schema_table = 'weline_agent_schedule';
    public const schema_primary_key = 'schedule_id';

    public array $_unit_primary_keys = ['schedule_id'];
    public array $_index_sort_keys = ['schedule_id', 'role_id', 'next_run_at'];

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '调度ID')]
    public const schema_fields_SCHEDULE_ID = 'schedule_id';

    #[Col('int', 11, nullable: false, comment: '角色ID')]
    public const schema_fields_ROLE_ID = 'role_id';

    #[Col('varchar', 255, nullable: false, comment: '任务名称')]
    public const schema_fields_NAME = 'name';

    #[Col('text', comment: '任务描述')]
    public const schema_fields_DESCRIPTION = 'description';

    #[Col('varchar', 50, nullable: false, comment: '触发类型：cron')]
    public const schema_fields_TRIGGER_TYPE = 'trigger_type';

    #[Col('varchar', 255, comment: '触发表达式（cron表达式）')]
    public const schema_fields_TRIGGER_EXPR = 'trigger_expr';

    #[Col('text', nullable: false, comment: '执行提示词')]
    public const schema_fields_PROMPT = 'prompt';

    #[Col('text', comment: '执行上下文（JSON）')]
    public const schema_fields_CONTEXT = 'context';

    #[Col('varchar', 50, default: 'enabled', comment: '状态：enabled/disabled/paused')]
    public const schema_fields_STATUS = 'status';

    #[Col('int', comment: '下次执行时间')]
    public const schema_fields_NEXT_RUN_AT = 'next_run_at';

    #[Col('int', comment: '上次执行时间')]
    public const schema_fields_LAST_RUN_AT = 'last_run_at';

    #[Col('int', 11, default: 0, comment: '执行次数')]
    public const schema_fields_RUN_COUNT = 'run_count';

    #[Col('int', 11, default: 0, comment: '失败次数')]
    public const schema_fields_FAIL_COUNT = 'fail_count';

    #[Col('int', 11, default: 3, comment: '最大重试次数')]
    public const schema_fields_MAX_RETRIES = 'max_retries';

    #[Col('int', 11, default: 0, comment: '当前重试次数')]
    public const schema_fields_RETRY_COUNT = 'retry_count';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('int', comment: '更新时间')]
    public const schema_fields_UPDATED_AT = 'updated_at';

    public const TRIGGER_CRON = 'cron'; // Cron 表达式
    public const TRIGGER_NATURAL = 'natural'; // @deprecated 已弃用，仅用于兼容历史数据
    public const TRIGGER_EVENT = 'event'; // @deprecated 已弃用，仅用于兼容历史数据

    public const STATUS_ENABLED = 'enabled';
    public const STATUS_DISABLED = 'disabled';
    public const STATUS_PAUSED = 'paused';

    private ?AgentRole $roleModel = null;

    public function _init(): void
    {
        $this->useMainDbMaster();
    }

    public function getIdFieldName(): string
    {
        return self::schema_fields_SCHEDULE_ID;
    }

    /**
     * 获取上下文
     */
    public function getContext(): array
    {
        $context = $this->getData(self::schema_fields_CONTEXT);
        if (is_string($context)) {
            $decoded = json_decode($context, true);
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($context) ? $context : [];
    }

    /**
     * 设置上下文
     */
    public function setContext(array $context): self
    {
        return $this->setData(self::schema_fields_CONTEXT, json_encode($context, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 获取关联角色
     */
    public function getRole(): ?AgentRole
    {
        if ($this->roleModel === null && $this->getData(self::schema_fields_ROLE_ID)) {
            $this->roleModel = (new AgentRole())->load($this->getData(self::schema_fields_ROLE_ID));
        }
        return $this->roleModel;
    }

    /**
     * 是否启用
     */
    public function isEnabled(): bool
    {
        return $this->getData(self::schema_fields_STATUS) === self::STATUS_ENABLED;
    }

    /**
     * 是否到执行时间
     */
    public function isDue(): bool
    {
        $nextRun = (int) $this->getData(self::schema_fields_NEXT_RUN_AT);
        return $nextRun > 0 && time() >= $nextRun;
    }

    /**
     * 计算下次执行时间
     */
    public function calculateNextRun(): int
    {
        if ($this->getData(self::schema_fields_TRIGGER_TYPE) === self::TRIGGER_CRON) {
            $cronExpr = $this->getData(self::schema_fields_TRIGGER_EXPR);
            // 简化的 cron 解析，实际应使用成熟的 cron 库
            return $this->parseCronToTimestamp($cronExpr);
        }
        return 0;
    }

    /**
     * Cron 解析：标准 5 段（分 时 日 月 周），支持星号、步进、数值、区间、步进区间、逗号列表。
     * dom/dow 同时受限时按 cron 惯例取「或」关系。
     */
    private function parseCronToTimestamp(string $cronExpr): int
    {
        $parts = preg_split('/\s+/', trim($cronExpr)) ?: [];
        if (count($parts) !== 5) {
            return time() + 3600;
        }

        $minute = self::cronField($parts[0], 0, 59);
        $hour = self::cronField($parts[1], 0, 23);
        $dom = self::cronField($parts[2], 1, 31);
        $month = self::cronField($parts[3], 1, 12);
        $dow = self::cronField($parts[4], 0, 7);
        if ($minute === null || $hour === null || $dom === null || $month === null || $dow === null) {
            return time() + 3600;
        }
        // cron 习惯：0 和 7 都表示周日
        if (in_array(7, $dow, true) && !in_array(0, $dow, true)) {
            $dow[] = 0;
        }

        $domRestricted = trim($parts[2]) !== '*';
        $dowRestricted = trim($parts[4]) !== '*';
        $tz = new \DateTimeZone('Asia/Shanghai');
        $cursor = new \DateTime('now', $tz);
        $cursor->setTime(0, 0, 0);

        // 最多向前找 366 天
        for ($day = 0; $day <= 366; $day++) {
            $date = clone $cursor;
            $date->modify('+' . $day . ' days');
            $m = (int)$date->format('n');
            $d = (int)$date->format('j');
            $w = (int)$date->format('w');
            if (!in_array($m, $month, true)) {
                continue;
            }
            $domMatch = in_array($d, $dom, true);
            $dowMatch = in_array($w, $dow, true);
            $dayMatch = ($domRestricted && $dowRestricted)
                ? ($domMatch || $dowMatch)
                : ($domMatch && $dowMatch);
            if (!$dayMatch) {
                continue;
            }
            foreach ($hour as $h) {
                foreach ($minute as $mi) {
                    $candidate = clone $date;
                    $candidate->setTime($h, $mi, 0);
                    if ($candidate->getTimestamp() > time()) {
                        return $candidate->getTimestamp();
                    }
                }
            }
        }
        return time() + 86400;
    }

    /**
     * 校验标准 5 段 cron 表达式（分 时 日 月 周），全部字段合法才返回 true。
     */
    public static function validateCronExpr(string $cronExpr): bool
    {
        $parts = preg_split('/\s+/', trim($cronExpr)) ?: [];
        if (count($parts) !== 5) {
            return false;
        }
        $bounds = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]];
        foreach ($parts as $i => $part) {
            if (self::cronField($part, $bounds[$i][0], $bounds[$i][1]) === null) {
                return false;
            }
        }
        return true;
    }

    /**
     * 解析单个 cron 字段为允许值集合；非法返回 null
     * @return array<int,int>|null
     */
    private static function cronField(string $expr, int $min, int $max): ?array
    {
        $expr = trim($expr);
        if ($expr === '') {
            return null;
        }
        $allowed = [];
        foreach (explode(',', $expr) as $part) {
            $part = trim($part);
            if ($part === '*') {
                for ($v = $min; $v <= $max; $v++) {
                    $allowed[$v] = true;
                }
                continue;
            }
            if (preg_match('/^\*\/(\d+)$/', $part, $m)) {
                $step = max(1, (int)$m[1]);
                for ($v = $min; $v <= $max; $v += $step) {
                    $allowed[$v] = true;
                }
                continue;
            }
            if (preg_match('/^(\d+)(?:-(\d+))?(?:\/(\d+))?$/', $part, $m)) {
                $from = (int)$m[1];
                $to = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : (isset($m[3]) && $m[3] !== '' ? $max : $from);
                $step = isset($m[3]) && $m[3] !== '' ? max(1, (int)$m[3]) : 1;
                if ($from < $min || $to > $max || $from > $to) {
                    return null;
                }
                for ($v = $from; $v <= $to; $v += $step) {
                    $allowed[$v] = true;
                }
                continue;
            }
            return null;
        }
        if ($allowed === []) {
            return null;
        }
        $values = array_keys($allowed);
        sort($values);
        return $values;
    }

    /**
     * 记录执行
     */
    public function recordRun(bool $success = true): self
    {
        $this->setData(self::schema_fields_LAST_RUN_AT, time());
        $this->setData(self::schema_fields_RUN_COUNT, (int) $this->getData(self::schema_fields_RUN_COUNT) + 1);
        $this->setData(self::schema_fields_RETRY_COUNT, 0);

        if (!$success) {
            $this->setData(self::schema_fields_FAIL_COUNT, (int) $this->getData(self::schema_fields_FAIL_COUNT) + 1);
            $this->setData(self::schema_fields_RETRY_COUNT, (int) $this->getData(self::schema_fields_RETRY_COUNT) + 1);
        }

        // 计算下次执行时间
        $this->setData(self::schema_fields_NEXT_RUN_AT, $this->calculateNextRun());

        return $this;
    }

    public function save_before(): self
    {
        $now = time();
        if (!$this->getId()) {
            $this->setData(self::schema_fields_CREATED_AT, $now);
            $this->setData(self::schema_fields_RUN_COUNT, 0);
            $this->setData(self::schema_fields_FAIL_COUNT, 0);
            $this->setData(self::schema_fields_RETRY_COUNT, 0);
        }
        $this->setData(self::schema_fields_UPDATED_AT, $now);

        if (is_array($this->getData(self::schema_fields_CONTEXT))) {
            $this->setData(self::schema_fields_CONTEXT, json_encode(
                $this->getData(self::schema_fields_CONTEXT),
                JSON_UNESCAPED_UNICODE
            ));
        }

        parent::save_before();
        return $this;
    }
}
