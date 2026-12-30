<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 「帮别人预热」登记：填 token 后自动解析出目标站点身份，并保存本地烘焙环境配置路径。
 */
#[Table(comment: 'FPC 协助预热登记（我是协助方）')]
#[Index(name: 'uk_fpcwarm_assist_site', columns: ['target_origin'], type: 'UNIQUE')]
#[Index(name: 'idx_fpcwarm_assist_status', columns: ['status'])]
class FpcWarmAssist extends Model
{
    public const schema_table = 'w_fpcwarm_assist';
    public const schema_primary_key = 'assist_id';

    public const STATUS_REGISTERED = 'registered';
    public const STATUS_RUNNING = 'running';
    public const STATUS_PUSHING = 'pushing';
    public const STATUS_STOPPED = 'stopped';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';
    public const STATUS_ORIGIN_DELETED = 'origin_deleted';

    #[Col('int', 11, primaryKey: true, autoIncrement: true, nullable: false, comment: 'ID')]
    public const schema_fields_ID = 'assist_id';

    #[Col('varchar', 80, nullable: false, comment: '目标站点 code（register 回告）')]
    public const schema_fields_TARGET_WEBSITE = 'target_website';

    #[Col('varchar', 255, nullable: false, comment: '目标站点 origin（register 回告）')]
    public const schema_fields_TARGET_ORIGIN = 'target_origin';

    #[Col('text', nullable: false, comment: '目标域名 JSON 数组（register 回告）')]
    public const schema_fields_TARGET_DOMAINS = 'target_domains';

    #[Col('varchar', 255, nullable: false, comment: '同步地址')]
    public const schema_fields_SYNC_URL = 'sync_url';

    #[Col('varchar', 255, nullable: false, comment: 'token 密文（本地保存）')]
    public const schema_fields_TOKEN_SECRET = 'token_secret';

    #[Col('varchar', 64, nullable: true, comment: '目标代码 commit（register 回告）')]
    public const schema_fields_CODE_COMMIT = 'code_commit';

    #[Col('varchar', 64, nullable: true, comment: '目标主题构建 id（register 回告）')]
    public const schema_fields_THEME_BUILD_ID = 'theme_build_id';

    #[Col('varchar', 16, nullable: false, default: 'registered', comment: '状态；origin_deleted=被协助方已删除授权')]
    public const schema_fields_STATUS = 'status';

    #[Col('varchar', 16, nullable: false, default: 'ssh', comment: '协助模式 online/ssh/replica（默认 ssh，不可用时自动回退）')]
    public const schema_fields_MODE = 'mode';

    #[Col('varchar', 255, nullable: true, comment: 'SSH 目标（ssh config 别名或 user@host），ssh 模式/降级通道用')]
    public const schema_fields_SSH_TARGET = 'ssh_target';

    #[Col('varchar', 255, nullable: true, comment: '远端应用根（register 回告 app_root），ssh 通道 stage/activate 路径基址')]
    public const schema_fields_SSH_APP_ROOT = 'ssh_app_root';

    #[Col('varchar', 32, nullable: false, comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('varchar', 32, nullable: true, comment: '最后更新时间')]
    public const schema_fields_UPDATED_AT = 'updated_at';

    #[Col('varchar', 32, nullable: true, comment: '临时强制预热截止时间（UTC，空=关闭）：窗口内预热全量重烤且激活跳过版本断言')]
    public const schema_fields_FORCE_UNTIL = 'force_until';

    /** 临时强制预热窗口是否仍在生效（UTC 比较，过期即视为关闭）。 */
    public function isForceActive(?int $now = null): bool
    {
        $until = \trim((string)$this->getData(self::schema_fields_FORCE_UNTIL));
        if ($until === '') {
            return false;
        }
        $ts = \strtotime($until . ' UTC');

        return $ts !== false && $ts > ($now ?? \time());
    }

    public function getTargetDomains(): array
    {
        $list = \json_decode((string)$this->getData(self::schema_fields_TARGET_DOMAINS), true);

        return \is_array($list) ? \array_values(\array_map('strval', $list)) : [];
    }
}
