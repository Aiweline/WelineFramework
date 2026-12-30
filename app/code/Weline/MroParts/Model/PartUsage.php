<?php

declare(strict_types=1);

namespace Weline\MroParts\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

#[Table(comment: 'MRO 零件-设备-系统适配与位置号绑定表')]
#[Index(name: 'idx_mro_usage_part', columns: ['part_id'])]
#[Index(name: 'idx_mro_usage_equip_system', columns: ['equipment_id', 'system_slug'])]
class PartUsage extends Model
{
    public const schema_table = 'weline_mro_part_usage';
    public const schema_primary_key = 'usage_id';

    #[Col('bigint', 20, primaryKey: true, autoIncrement: true, nullable: false, comment: 'Usage ID')]
    public const schema_fields_ID = 'usage_id';

    #[Col('int', 11, nullable: false, default: 0, comment: 'Website ID')]
    public const schema_fields_WEBSITE_ID = 'website_id';

    #[Col('bigint', 20, nullable: false, comment: 'Part ID')]
    public const schema_fields_PART_ID = 'part_id';

    #[Col('bigint', 20, nullable: false, comment: 'Equipment ID')]
    public const schema_fields_EQUIPMENT_ID = 'equipment_id';

    #[Col('varchar', 64, nullable: false, comment: 'System slug')]
    public const schema_fields_SYSTEM_SLUG = 'system_slug';

    #[Col('varchar', 32, nullable: false, default: '', comment: 'Diagram position number')]
    public const schema_fields_POSITION_NO = 'position_no';

    #[Col('int', 11, nullable: false, default: 0, comment: 'Quantity per assembly (0=unverified)')]
    public const schema_fields_QTY = 'qty';

    #[Col('varchar', 255, nullable: false, default: '', comment: 'Serial / pump tag / FWA constraints')]
    public const schema_fields_CONSTRAINT_TEXT = 'constraint_text';

    #[Col('varchar', 32, nullable: false, default: 'listed_direct', comment: 'listed_direct|bom_transitive')]
    public const schema_fields_FITMENT_BASIS = 'fitment_basis';

    #[Col('varchar', 512, nullable: false, default: '', comment: 'Evidence URL')]
    public const schema_fields_EVIDENCE_URL = 'evidence_url';

    public function getIdFieldName(): string
    {
        return self::schema_fields_ID;
    }
}
