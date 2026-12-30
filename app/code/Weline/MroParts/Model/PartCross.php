<?php

declare(strict_types=1);

namespace Weline\MroParts\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

#[Table(comment: 'MRO 零件交叉参考强类型关系表')]
#[Index(name: 'idx_mro_cross_lookup', columns: ['website_id', 'related_no_norm'])]
#[Index(name: 'idx_mro_cross_part', columns: ['part_id'])]
class PartCross extends Model
{
    public const schema_table = 'weline_mro_part_cross';
    public const schema_primary_key = 'cross_id';

    public const RELATION_SUPERSEDES = 'supersedes';
    public const RELATION_OEM_CROSS = 'oem_cross';
    public const RELATION_AFTERMARKET = 'aftermarket_equiv';
    public const RELATION_RELATED_ASSEMBLY = 'related_assembly';

    #[Col('bigint', 20, primaryKey: true, autoIncrement: true, nullable: false, comment: 'Cross row ID')]
    public const schema_fields_ID = 'cross_id';

    #[Col('int', 11, nullable: false, default: 0, comment: 'Website ID')]
    public const schema_fields_WEBSITE_ID = 'website_id';

    #[Col('bigint', 20, nullable: false, comment: 'Primary Part ID')]
    public const schema_fields_PART_ID = 'part_id';

    #[Col('varchar', 64, nullable: false, comment: 'Related part number')]
    public const schema_fields_RELATED_NO = 'related_no';

    #[Col('varchar', 64, nullable: false, comment: 'Normalized related part number')]
    public const schema_fields_RELATED_NO_NORM = 'related_no_norm';

    #[Col('varchar', 32, nullable: false, default: self::RELATION_OEM_CROSS, comment: 'Relationship type')]
    public const schema_fields_RELATION_TYPE = 'relation_type';

    #[Col('varchar', 64, nullable: false, default: '', comment: 'Brand / supplier namespace')]
    public const schema_fields_BRAND_NS = 'brand_ns';

    #[Col('varchar', 512, nullable: false, default: '', comment: 'Evidence URL')]
    public const schema_fields_EVIDENCE_URL = 'evidence_url';

    #[Col('varchar', 255, nullable: false, default: '', comment: 'Evidence note')]
    public const schema_fields_NOTE = 'note';

    public function getIdFieldName(): string
    {
        return self::schema_fields_ID;
    }
}
