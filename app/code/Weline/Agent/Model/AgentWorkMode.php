<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 工作模式（方法论层）
 *
 * 与执行档位（ask/plan/code）正交：work_mode 决定注入系统提示的方法论/人设，
 * project_id=0 为全局模式，>0 为项目私有模式（对齐 OPS work_modes 表）。
 */
#[Table(comment: '智能体工作模式表')]
#[Index(name: 'idx_wm_project', columns: ['project_id', 'enabled', 'sort'])]
class AgentWorkMode extends Model
{
    public const schema_table = 'weline_agent_work_mode';
    public const schema_primary_key = 'work_mode_id';

    public array $_unit_primary_keys = ['work_mode_id'];
    public array $_index_sort_keys = ['work_mode_id', 'project_id'];

    public const BUILTIN_SCIENCE = 'wm-science';
    public const BUILTIN_RESEARCH = 'wm-research-loop';

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '工作模式ID')]
    public const schema_fields_WORK_MODE_ID = 'work_mode_id';

    #[Col('int', nullable: false, default: 0, comment: '所属项目ID（0=全局模式）')]
    public const schema_fields_PROJECT_ID = 'project_id';

    #[Col('varchar', 64, nullable: false, comment: '模式代码（项目内唯一）')]
    public const schema_fields_CODE = 'code';

    #[Col('varchar', 128, nullable: false, comment: '模式名称')]
    public const schema_fields_NAME = 'name';

    #[Col('mediumtext', comment: '方法论正文（注入系统提示）')]
    public const schema_fields_PROMPT = 'prompt';

    #[Col('int', nullable: false, default: 0, comment: '最大工具步数（0=不限）')]
    public const schema_fields_MAX_STEPS = 'max_steps';

    #[Col('varchar', 32, nullable: false, default: '', comment: '内置标识（wm-science/wm-research-loop；空=自定义不可删判定）')]
    public const schema_fields_BUILTIN = 'builtin';

    #[Col('tinyint', nullable: false, default: 1, comment: '是否启用')]
    public const schema_fields_ENABLED = 'enabled';

    #[Col('int', nullable: false, default: 0, comment: '排序')]
    public const schema_fields_SORT = 'sort';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('int', comment: '更新时间')]
    public const schema_fields_UPDATED_AT = 'updated_at';

    public function _init(): void
    {
        $this->useMainDbMaster();
    }

    public function getIdFieldName(): string
    {
        return self::schema_fields_WORK_MODE_ID;
    }

    public function isGlobal(): bool
    {
        return (int)$this->getData(self::schema_fields_PROJECT_ID) <= 0;
    }

    public function isEnabled(): bool
    {
        return (int)$this->getData(self::schema_fields_ENABLED) === 1;
    }

    public function save_before(): self
    {
        $now = time();
        if (!$this->getData(self::schema_fields_CREATED_AT)) {
            $this->setData(self::schema_fields_CREATED_AT, $now);
        }
        $this->setData(self::schema_fields_UPDATED_AT, $now);
        return $this;
    }
}
