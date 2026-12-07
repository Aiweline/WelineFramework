<?php

declare(strict_types=1);

namespace Weline\I18n\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;
use Weline\Framework\Setup\Data\Context;
use Weline\Framework\Setup\Db\ModelSetup;

/**
 * D-FW-42 键谱系表：文案微改写产生的新键（child）与其前身（parent）的映射。
 *
 * 独立表而非词典加列——核心理由（team-lead 2026-12-07 裁决采纳）：词典行会被
 * prune 删除，谱系必须比键命长；孤儿键删了谱系仍能服务下一个漂移后裔。
 *
 * 写入通道唯一：i18n:key-lineage:sweep 离线两阶段（候选呈批→人工裁准 --apply），
 * 收集热路径零写入零检测。消费通道唯一：AiTranslationPublisher republish 时
 * 烘焙继承进袋——运行时零谱系查库。
 */
#[Table(comment: 'i18n 键谱系（漂移后裔→前身映射）')]
#[Index(name: 'idx_parent_word', columns: ['parent_word'], comment: '前身反查索引')]
class KeyLineage extends Model
{
    public const schema_table = 'i18n_key_lineage';
    public const schema_primary_key = 'child_word';

    #[Col('varchar', 512, nullable: false, primaryKey: true, comment: '后裔键（新措辞原文）')]
    public const schema_fields_CHILD_WORD = 'child_word';
    #[Col('varchar', 512, nullable: false, comment: '前身键（旧措辞原文）')]
    public const schema_fields_PARENT_WORD = 'parent_word';
    #[Col('varchar', 32, nullable: false, default: 'sweep', comment: '归并方法')]
    public const schema_fields_METHOD = 'method';
    #[Col('varchar', 32, nullable: true, comment: '入谱时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    /** 表结构由 SchemaDiffStage 负责 */
    public function setup(ModelSetup $setup, Context $context): void {}
    public function upgrade(ModelSetup $setup, Context $context): void {}
    public function install(ModelSetup $setup, Context $context): void {}
}
