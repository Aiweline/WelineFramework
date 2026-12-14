<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 项目交付物台账：流程/任务产出最终管理表单
 */
#[Table(comment: '智能体交付物表')]
#[Index(name: 'idx_deliverable_project', columns: ['project_id', 'status'])]
#[Index(name: 'idx_deliverable_ref', columns: ['ref_type', 'ref_id'])]
#[Index(name: 'idx_deliverable_origin', columns: ['origin_type', 'origin_deleted_at'])]
class AgentDeliverable extends Model
{
    public const schema_table = 'weline_agent_deliverable';
    public const schema_primary_key = 'deliverable_id';

    public array $_unit_primary_keys = ['deliverable_id'];
    public array $_index_sort_keys = ['deliverable_id', 'project_id', 'status'];

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '交付物ID')]
    public const schema_fields_DELIVERABLE_ID = 'deliverable_id';

    #[Col('int', nullable: false, comment: '所属项目ID')]
    public const schema_fields_PROJECT_ID = 'project_id';

    #[Col('varchar', 191, nullable: false, comment: '交付物名称')]
    public const schema_fields_NAME = 'name';

    #[Col('varchar', 32, nullable: false, default: 'document', comment: '类型：document/code/site/page/report/data/artifact')]
    public const schema_fields_TYPE = 'type';

    #[Col('varchar', 16, nullable: false, default: 'draft', comment: '状态：draft/review/approved/published/archived')]
    public const schema_fields_STATUS = 'status';

    #[Col('varchar', 32, nullable: false, default: 'node', comment: '来源：node=流程节点 / task=团队任务 / manual=手工')]
    public const schema_fields_REF_TYPE = 'ref_type';

    #[Col('varchar', 64, comment: '来源引用：flow_run_id:node_key / task_id')]
    public const schema_fields_REF_ID = 'ref_id';

    #[Col('varchar', 32, comment: '版本号（v1/v2...）')]
    public const schema_fields_VERSION = 'version';

    #[Col('varchar', 512, comment: '访问链接（站点 URL / 仓库文件 / 附件）')]
    public const schema_fields_URL = 'url';

    #[Col('varchar', 512, comment: '仓库内路径（workdir 相对路径）')]
    public const schema_fields_PATH = 'path';

    #[Col('mediumtext', comment: '内容/摘要')]
    public const schema_fields_CONTENT = 'content';

    #[Col('text', comment: '标签 JSON：[{"label":"已发布","severity":"info"}]；severity=critical/high/medium/low/info')]
    public const schema_fields_TAGS = 'tags';

    // 2026-12-04 R269：来源会话持久化列——此前 session_id 只在 list/detail 读时
    // 经 attachSessionRefs 动态回填（不落库），产物一旦离开当次查询就失去「谁产出的」。
    // 改为登记时解析并持久化，发布/追责/回访会话不再依赖实时 join（也避免来源会话
    // 被归档/删除后彻底失联）。0=未解析到（manual/无来源）。
    #[Col('int', nullable: false, default: 0, comment: '来源会话ID（登记时解析并持久化；0=未解析到）')]
    public const schema_fields_SESSION_ID = 'session_id';

    // 2026-12-04 R271（用户反馈「@ 后不知道在不在发布、成没成功」）：
    // 发布派单是一个异步任务，用户必须能在产物上直接看到「派单中→发布中→已发布/失败」。
    // 记录当前发布任务 id + 发布状态机（idle/dispatched/running/published/failed），
    // 由服务端在任务终态时权威回写，不依赖角色自觉调用 set_status。
    #[Col('int', nullable: false, default: 0, comment: '当前发布任务ID（0=无发布任务）')]
    public const schema_fields_PUBLISH_TASK_ID = 'publish_task_id';

    #[Col('varchar', 20, nullable: false, default: 'idle', comment: '发布状态：idle/dispatched/running/published/failed')]
    public const schema_fields_PUBLISH_STATE = 'publish_state';

    #[Col('text', comment: '发布结果说明（成功=线上链接；失败=原因）')]
    public const schema_fields_PUBLISH_NOTE = 'publish_note';

    // 2026-12-04 R275（用户：「发布成功或者失败有问题，需要真的检测验证」）：
    // 任务 done ≠ 产物真上线（角色可能纸面完工）。服务端在终态后对回执 URL
    // 做真实 HTTP 探测，核验结论独立四态落库——publish_state 不再单独充当
    // 「真发布」依据：confirmed=探测 2xx/3xx 真可访问；blocked=平台拦爬虫
    // （401/403，证据不足不下定论）；failed=404/410/超时/无回执URL（纸面完工存疑）；
    // unverified=无可核验证据。
    #[Col('varchar', 20, nullable: false, default: 'none', comment: '发布核验：none/confirmed/blocked/failed/unverified')]
    public const schema_fields_PUBLISH_VERIFY = 'publish_verify';

    #[Col('text', comment: '发布核验说明（探测 URL/状态码/判据）')]
    public const schema_fields_PUBLISH_VERIFY_NOTE = 'publish_verify_note';

    // 2026-12-10 平台门禁（用户立法「没这些规则就不行，不让通过」）：
    // 本次发布要求覆盖的平台清单（JSON 数组）。非空时，产物置 published 前
    // 每个平台都必须在 weline_agent_deliverable_platform 里落到 published/submitted。
    #[Col('text', comment: '本次发布要求的平台清单 JSON（空=不做平台门禁）')]
    public const schema_fields_PUBLISH_PLATFORMS = 'publish_platforms';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_TIME = 'created_time';

    #[Col('int', comment: '更新时间')]
    public const schema_fields_UPDATED_TIME = 'updated_time';

    #[Col('varchar', 16, comment: '孤儿来源级别：session=会话级 / flow=流程级（仅实体删除且用户保留产物时写入）')]
    public const schema_fields_ORIGIN_TYPE = 'origin_type';

    #[Col('varchar', 255, comment: '孤儿来源标题快照（会话标题/流程名）')]
    public const schema_fields_ORIGIN_LABEL = 'origin_label';

    #[Col('int', comment: '来源实体删除时间（unix）；null=来源健在或未孤儿化')]
    public const schema_fields_ORIGIN_DELETED_AT = 'origin_deleted_at';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_REVIEW = 'review';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    public const REF_NODE = 'node';
    public const REF_TASK = 'task';
    public const REF_MANUAL = 'manual';
    public const REF_SESSION = 'session';

    public const ORIGIN_SESSION = 'session';
    public const ORIGIN_FLOW = 'flow';

    // 发布状态机（R271）：idle=未派单 / dispatched=已派单 / running=发布执行中 /
    // published=发布成功 / failed=发布失败（失败原因见 publish_note）
    public const PUBLISH_IDLE = 'idle';
    public const PUBLISH_DISPATCHED = 'dispatched';
    public const PUBLISH_RUNNING = 'running';
    public const PUBLISH_PUBLISHED = 'published';
    public const PUBLISH_FAILED = 'failed';

    // 发布核验态（R275）：none=未核验 / confirmed=探测证实可访问 /
    // blocked=平台反爬拦探测（证据不足） / failed=探测证实不可访问或无回执 /
    // unverified=无可核验证据
    public const VERIFY_NONE = 'none';
    public const VERIFY_CONFIRMED = 'confirmed';
    public const VERIFY_BLOCKED = 'blocked';
    public const VERIFY_FAILED = 'failed';
    public const VERIFY_UNVERIFIED = 'unverified';

    public function _init(): void
    {
        $this->useMainDbMaster();
    }

    public function getIdFieldName(): string
    {
        return self::schema_fields_DELIVERABLE_ID;
    }

    public function save_before(): void
    {
        parent::save_before();
        $now = time();
        if (!$this->getId()) {
            $this->setData(self::schema_fields_CREATED_TIME, $now);
            if (trim((string)$this->getData(self::schema_fields_VERSION)) === '') {
                $this->setData(self::schema_fields_VERSION, 'v1');
            }
        }
        $this->setData(self::schema_fields_UPDATED_TIME, $now);
    }
}
