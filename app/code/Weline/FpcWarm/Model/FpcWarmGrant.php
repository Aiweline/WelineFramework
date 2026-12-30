<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 「让别人协助预热」授权：本机站点 + 选定域名 + token 哈希 + 密封备份 + 同步地址。
 *
 * 校验仍走 token 哈希。完整 token 用本机 FpcWarmTokenCipher 密封保存，供后台再次复制；
 * 轮换即旧 token 立即失效。上线前只存哈希的旧行没有密封值，须轮换后才能再复制。
 */
#[Table(comment: 'FPC 协助预热授权（我是被协助方）')]
#[Index(name: 'uk_fpcwarm_grant_token', columns: ['token_hash'], type: 'UNIQUE')]
#[Index(name: 'idx_fpcwarm_grant_site', columns: ['website_code', 'status'])]
class FpcWarmGrant extends Model
{
    public const schema_table = 'w_fpcwarm_grant';
    public const schema_primary_key = 'grant_id';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';
    public const STATUS_DELETED = 'deleted';

    #[Col('int', 11, primaryKey: true, autoIncrement: true, nullable: false, comment: 'ID')]
    public const schema_fields_ID = 'grant_id';

    #[Col('varchar', 80, nullable: false, comment: '站点 code')]
    public const schema_fields_WEBSITE_CODE = 'website_code';

    #[Col('varchar', 255, nullable: false, comment: '主域 origin，如 https://amayum.com')]
    public const schema_fields_PRIMARY_ORIGIN = 'primary_origin';

    #[Col('text', nullable: false, comment: '允许协助的域名 JSON 数组')]
    public const schema_fields_DOMAINS = 'domains';

    #[Col('varchar', 255, nullable: false, default: '["online"]', comment: 'token 支持的模式 JSON 数组')]
    public const schema_fields_MODES = 'modes';

    #[Col('varchar', 64, nullable: false, comment: 'token 哈希（sha256）')]
    public const schema_fields_TOKEN_HASH = 'token_hash';

    #[Col('varchar', 8, nullable: false, default: '', comment: 'token 末 4 位，便于人识别')]
    public const schema_fields_TOKEN_HINT = 'token_hint';

    #[Col('varchar', 255, nullable: true, default: '', comment: 'token 密封值，供后台再次复制')]
    public const schema_fields_TOKEN_SECRET = 'token_secret';

    #[Col('varchar', 255, nullable: false, comment: '同步地址（fpc-warm 端点基地址）')]
    public const schema_fields_SYNC_URL = 'sync_url';

    #[Col('varchar', 16, nullable: false, default: 'active', comment: 'active / revoked / deleted')]
    public const schema_fields_STATUS = 'status';

    #[Col('varchar', 32, nullable: true, comment: '最后使用时间')]
    public const schema_fields_LAST_USED_AT = 'last_used_at';

    #[Col('varchar', 16, nullable: false, default: 'w_', comment: '目标库表前缀')]
    public const schema_fields_DB_PREFIX = 'db_prefix';

    #[Col('text', nullable: true, comment: '目标库完整差异配置 JSON（type/host/port/name/user/password/prefix/charset/collate）')]
    public const schema_fields_DB_CONFIG = 'db_config';

    #[Col('varchar', 32, nullable: false, comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    public function getDomains(): array
    {
        $raw = (string)$this->getData(self::schema_fields_DOMAINS);
        $list = \json_decode($raw, true);

        return \is_array($list) ? \array_values(\array_map('strval', $list)) : [];
    }
}
