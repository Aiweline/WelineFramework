<?php

declare(strict_types=1);

namespace Weline\MroParts\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

#[Table(comment: 'MRO 设备容器（品牌 + 型号）')]
#[Index(name: 'uk_mro_equip_slug', columns: ['website_id', 'slug'], type: 'UNIQUE')]
class Equipment extends Model
{
    public const schema_table = 'weline_mro_equipment';
    public const schema_primary_key = 'equipment_id';

    #[Col('bigint', 20, primaryKey: true, autoIncrement: true, nullable: false, comment: 'Equipment ID')]
    public const schema_fields_ID = 'equipment_id';

    #[Col('int', 11, nullable: false, default: 0, comment: 'Website ID')]
    public const schema_fields_WEBSITE_ID = 'website_id';

    #[Col('varchar', 64, nullable: false, comment: 'Brand name')]
    public const schema_fields_BRAND = 'brand';

    #[Col('varchar', 64, nullable: false, comment: 'Brand URL slug')]
    public const schema_fields_BRAND_SLUG = 'brand_slug';

    #[Col('varchar', 32, nullable: false, comment: 'Model code')]
    public const schema_fields_MODEL = 'model';

    #[Col('varchar', 96, nullable: false, comment: 'URL slug brand-model')]
    public const schema_fields_SLUG = 'slug';

    #[Col('text', nullable: true, comment: 'Equipment system summary')]
    public const schema_fields_SUMMARY = 'summary';

    #[Col('int', 11, nullable: false, default: 0, comment: 'Sort order')]
    public const schema_fields_SORT_ORDER = 'sort_order';

    public function getIdFieldName(): string
    {
        return self::schema_fields_ID;
    }
}
