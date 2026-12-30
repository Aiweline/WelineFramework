<?php

declare(strict_types=1);

namespace Weline\MroParts\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

#[Table(comment: 'MRO 零件主数据（关联 mro_part 类型商品与 OEM 件号）')]
#[Index(name: 'uk_mro_part_site_oem', columns: ['website_id', 'oem_no_norm'], type: 'UNIQUE')]
#[Index(name: 'idx_mro_part_product', columns: ['website_id', 'product_id'])]
#[Index(name: 'idx_mro_part_system', columns: ['website_id', 'system_slug'])]
class Part extends Model
{
    public const schema_table = 'weline_mro_part';
    public const schema_primary_key = 'part_id';

    #[Col('bigint', 20, primaryKey: true, autoIncrement: true, nullable: false, comment: 'Part ID')]
    public const schema_fields_ID = 'part_id';

    #[Col('int', 11, nullable: false, default: 0, comment: 'Website ID')]
    public const schema_fields_WEBSITE_ID = 'website_id';

    #[Col('int', 11, nullable: false, default: 0, comment: 'Linked product_id in product shard')]
    public const schema_fields_PRODUCT_ID = 'product_id';

    #[Col('int', 11, nullable: false, default: 0, comment: 'Primary offer_id')]
    public const schema_fields_OFFER_ID = 'offer_id';

    #[Col('varchar', 64, nullable: false, default: '', comment: 'Equipment brand namespace')]
    public const schema_fields_BRAND = 'brand';

    #[Col('varchar', 64, nullable: false, comment: 'OEM part number display form')]
    public const schema_fields_OEM_NO = 'oem_no';

    #[Col('varchar', 64, nullable: false, comment: 'Normalized uppercase OEM key')]
    public const schema_fields_OEM_NO_NORM = 'oem_no_norm';

    #[Col('varchar', 255, nullable: false, comment: 'Part name')]
    public const schema_fields_NAME = 'name';

    #[Col('varchar', 48, nullable: false, default: 'seal_kit', comment: 'Part kind code')]
    public const schema_fields_PART_KIND = 'part_kind';

    #[Col('varchar', 64, nullable: false, default: '', comment: 'System slug')]
    public const schema_fields_SYSTEM_SLUG = 'system_slug';

    #[Col('varchar', 128, nullable: false, default: '', comment: 'System label')]
    public const schema_fields_SYSTEM_LABEL = 'system_label';

    #[Col('varchar', 16, nullable: false, default: 'quote', comment: 'direct|quote|custom')]
    public const schema_fields_PAGE_TYPE = 'page_type';

    #[Col('varchar', 24, nullable: false, default: 'current', comment: 'OEM lifecycle status')]
    public const schema_fields_LIFECYCLE_STATUS = 'lifecycle_status';

    #[Col('varchar', 4, nullable: false, default: 'B', comment: 'Selection priority A|B')]
    public const schema_fields_PRIORITY = 'priority';

    #[Col('varchar', 255, nullable: true, comment: 'Material text (verified only)')]
    public const schema_fields_MATERIAL_TEXT = 'material_text';

    #[Col('varchar', 255, nullable: true, comment: 'Dimensions summary text')]
    public const schema_fields_DIMENSIONS_TEXT = 'dimensions_text';

    #[Col('text', nullable: true, comment: 'Structured dimensions JSON')]
    public const schema_fields_DIMENSIONS_JSON = 'dimensions_json';

    #[Col('text', nullable: true, comment: 'Specification and cross-check notes')]
    public const schema_fields_SPEC_NOTE = 'spec_note';

    #[Col('text', nullable: true, comment: 'Fitment / serial / nameplate constraints')]
    public const schema_fields_FITMENT_NOTE = 'fitment_note';

    #[Col('varchar', 64, nullable: false, default: 'Confirm on RFQ', comment: 'MOQ policy text')]
    public const schema_fields_MOQ_TEXT = 'moq_text';

    #[Col('varchar', 64, nullable: false, default: 'Confirm on RFQ', comment: 'Lead time policy text')]
    public const schema_fields_LEAD_TIME_TEXT = 'lead_time_text';

    #[Col('text', nullable: true, comment: 'Evidence source URLs JSON')]
    public const schema_fields_SOURCES_JSON = 'sources_json';

    #[Col('varchar', 16, nullable: false, default: 'verified', comment: 'draft|verified')]
    public const schema_fields_REVIEW_STATUS = 'review_status';

    #[Col('datetime', nullable: false, default: 'CURRENT_TIMESTAMP', comment: 'Created')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('datetime', nullable: false, default: 'CURRENT_TIMESTAMP', comment: 'Updated')]
    public const schema_fields_UPDATED_AT = 'updated_at';

    public function getIdFieldName(): string
    {
        return self::schema_fields_ID;
    }
}
