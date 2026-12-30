<?php

declare(strict_types=1);

namespace Weline\MroParts\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

#[Table(comment: 'MRO 批量/定制 RFQ 批次与官方询价单关联')]
#[Index(name: 'uk_mro_rfq_batch_no', columns: ['batch_no'], type: 'UNIQUE')]
#[Index(name: 'idx_mro_rfq_site_created', columns: ['website_id', 'created_at'])]
class RfqBatch extends Model
{
    public const schema_table = 'weline_mro_rfq_batch';
    public const schema_primary_key = 'batch_id';

    #[Col('bigint', 20, primaryKey: true, autoIncrement: true, nullable: false, comment: 'Batch ID')]
    public const schema_fields_ID = 'batch_id';

    #[Col('varchar', 32, nullable: false, comment: 'Public batch number')]
    public const schema_fields_BATCH_NO = 'batch_no';

    #[Col('int', 11, nullable: false, default: 0, comment: 'Website ID')]
    public const schema_fields_WEBSITE_ID = 'website_id';

    #[Col('varchar', 128, nullable: false, comment: 'Contact name')]
    public const schema_fields_CONTACT_NAME = 'contact_name';

    #[Col('varchar', 255, nullable: false, default: '', comment: 'Email')]
    public const schema_fields_EMAIL = 'email';

    #[Col('varchar', 64, nullable: false, default: '', comment: 'Phone')]
    public const schema_fields_PHONE = 'phone';

    #[Col('varchar', 128, nullable: false, default: '', comment: 'Company')]
    public const schema_fields_COMPANY = 'company';

    #[Col('varchar', 64, nullable: false, default: '', comment: 'Country')]
    public const schema_fields_COUNTRY = 'country';

    #[Col('text', nullable: true, comment: 'Official Product quote_request_id list JSON')]
    public const schema_fields_QUOTE_REQUEST_IDS_JSON = 'quote_request_ids_json';

    #[Col('text', nullable: true, comment: 'Structured RFQ line items JSON')]
    public const schema_fields_ITEMS_JSON = 'items_json';

    #[Col('text', nullable: true, comment: 'Uploaded attachment relative URLs JSON')]
    public const schema_fields_ATTACHMENTS_JSON = 'attachments_json';

    #[Col('varchar', 512, nullable: false, default: '', comment: 'Source page URL')]
    public const schema_fields_SOURCE_URL = 'source_url';

    #[Col('datetime', nullable: false, default: 'CURRENT_TIMESTAMP', comment: 'Created')]
    public const schema_fields_CREATED_AT = 'created_at';

    public function getIdFieldName(): string
    {
        return self::schema_fields_ID;
    }
}
