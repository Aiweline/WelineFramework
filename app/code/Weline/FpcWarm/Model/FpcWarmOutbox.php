<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 协助预热回传队列：只存「页面 → payload 文件路径」映射，不存 HTML 本体。
 *
 * 渲染成功即入队（pending），回传成功后标记 sent 并清理；
 * payload 文件在 var/fpc-warm/payloads/ 内容寻址存放。
 */
#[Table(comment: 'FPC 协助预热回传队列（路径映射，不存 HTML）')]
#[Index(name: 'idx_fpcwarm_outbox_status', columns: ['status', 'outbox_id'])]
#[Index(name: 'idx_fpcwarm_outbox_deploy', columns: ['deploy_id'])]
class FpcWarmOutbox extends Model
{
    public const schema_table = 'w_fpcwarm_outbox';
    public const schema_primary_key = 'outbox_id';

    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';

    #[Col('int', 11, primaryKey: true, autoIncrement: true, nullable: false, comment: 'ID')]
    public const schema_fields_ID = 'outbox_id';

    #[Col('int', 11, nullable: false, comment: '协助登记 id')]
    public const schema_fields_ASSIST_ID = 'assist_id';

    #[Col('varchar', 64, nullable: false, comment: '部署 id')]
    public const schema_fields_DEPLOY_ID = 'deploy_id';

    #[Col('varchar', 255, nullable: false, comment: '页面路径')]
    public const schema_fields_PATH = 'path';

    #[Col('varchar', 512, nullable: false, comment: '完整 URL')]
    public const schema_fields_FULL_URI = 'full_uri';

    #[Col('varchar', 255, nullable: false, comment: 'payload 相对路径（内容寻址）')]
    public const schema_fields_PAYLOAD_RELPATH = 'payload_relpath';

    #[Col('varchar', 64, nullable: false, comment: '内容 sha256')]
    public const schema_fields_SHA = 'sha';

    #[Col('int', 11, nullable: false, default: 0, comment: '字节数')]
    public const schema_fields_BYTES = 'bytes';

    #[Col('varchar', 16, nullable: true, comment: '语言')]
    public const schema_fields_LANG = 'lang';

    #[Col('varchar', 16, nullable: true, comment: '币种')]
    public const schema_fields_CURRENCY = 'currency';

    #[Col('varchar', 16, nullable: false, default: 'pending', comment: '状态')]
    public const schema_fields_STATUS = 'status';

    #[Col('int', 11, nullable: false, default: 0, comment: '分片号')]
    public const schema_fields_CHUNK_NO = 'chunk_no';

    #[Col('varchar', 32, nullable: false, comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('varchar', 32, nullable: true, comment: '发送时间')]
    public const schema_fields_SENT_AT = 'sent_at';
}
