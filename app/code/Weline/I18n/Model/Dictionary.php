<?php
declare(strict_types=1);
/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 作者：Admin
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 * 日期：2022/12/29 20:17:16
 */
namespace Weline\I18n\Model;

use Weline\Framework\App\Exception;
use Weline\Framework\Database\Model;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;
#[Table(comment: 'i18n词典')]
#[Index(name: 'idx_module', columns: ['module'], comment: '模组索引')]
#[Index(name: 'idx_is_backend', columns: ['is_backend'], comment: '已废弃：请用 area')]
#[Index(name: 'idx_area', columns: ['area'], comment: '词典区 frontend|backend|shared')]
#[Index(name: 'idx_collect_batch', columns: ['collect_batch'], comment: '收集批次索引')]
class Dictionary extends Model
{
    public const MAX_WORD_LENGTH = 512;
    public const schema_table = 'i18n_dictionary';
    public const schema_primary_key = 'word';
    #[Col('varchar', self::MAX_WORD_LENGTH, primaryKey: true, nullable: false, comment: '词')]
    public const schema_fields_ID = 'word';
    public const schema_fields_WORD = self::schema_fields_ID;
    /** @deprecated 使用 schema_fields_AREA；保留仅供回填 */
    #[Col('int', 1, nullable: false, default: 0, comment: '已废弃：0前端1后端，请用 area')]
    public const schema_fields_IS_BACKEND = 'is_backend';
    #[Col('varchar', 16, nullable: false, default: 'shared', comment: '词典区：frontend|backend|shared')]
    public const schema_fields_AREA = 'area';
    #[Col('varchar', 255, comment: '模组名')]
    public const schema_fields_MODULE = 'module';
    /** local / meta 收集共用；0=未触达。本轮仅 local 词写入；meta 后续复用。 */
    #[Col('int', 11, nullable: false, default: 0, comment: '收集批次（local/meta 共用；0=未触达）')]
    public const schema_fields_COLLECT_BATCH = 'collect_batch';

    /**
     * 词典「词」门禁：短 UI 源串，禁止把网页/事件长文、换行文档、BOM、引号失控串写入词典。
     *
     * @throws Exception
     */
    public static function assertWord(mixed $word): string
    {
        if (!is_string($word) && !is_int($word)) {
            throw new Exception((string)__('翻译词必须是字符串或整数'));
        }
        $word = (string)$word;
        if ($word === '') {
            throw new Exception((string)__('翻译词不能为空'));
        }
        // Meta 译文归属 MetaLocal；禁止再写入 i18n_dictionary
        if (str_starts_with($word, '@meta::')) {
            throw new Exception((string)__('禁止将 @meta:: 键写入 I18n 词典，请使用 MetaLocal'));
        }
        if (!mb_check_encoding($word, 'UTF-8')) {
            throw new Exception((string)__('翻译词必须是有效的 UTF-8 文本'));
        }
        if (mb_strlen($word, 'UTF-8') > self::MAX_WORD_LENGTH) {
            throw new Exception((string)__('翻译词长度不能超过 %{1} 个 Unicode 字符', self::MAX_WORD_LENGTH));
        }
        // UTF-8 BOM 或 U+FEFF：采集/粘贴污染，不得当词条主键
        if (str_contains($word, "\u{FEFF}") || str_starts_with($word, "\xEF\xBB\xBF")) {
            throw new Exception((string)__('翻译词不能包含 BOM'));
        }
        // 换行：事件/文档长描述误入 __()，部件库/Markdown 才是落点
        if (str_contains($word, "\n") || str_contains($word, "\r")) {
            throw new Exception((string)__('翻译词不能包含换行'));
        }
        // 连续引号失控（前端采集/错误串递归包裹）
        if (preg_match('/["\']{4,}/u', $word) === 1) {
            throw new Exception((string)__('翻译词不能包含连续引号失控串'));
        }

        return $word;
    }

    /**
     * 译文写入门禁（D-FW-17，2026-11-29）：结构规则与 assertWord 完全一致；污染类规则
     * （换行/回车、连续引号失控）对已存在于词典源表的 key 放行——「祖父条款」。
     *
     * 为什么需要：assertWord 管的是「新 key 准入」——采集路径不得再写入文档长文。
     * 但门禁上线前 CSV/旧管线已写入的换行 key（系统消息模板类，运行时 __() 精确
     * 命中并参与后台输出）在 assertWord 下连**覆盖修复旧机翻污染**都不可能——
     * 同一行被永久锁死（retranslate 批 es 9 条/de 8 条实证）。给已存在 key 写译文
     * 不新增任何 key 污染：key 要么本就参与输出，要么是死行，译文写入不改变这点。
     *
     * BOM/U+FEFF **不祖父**：AiTranslationPublisher::mergeLocaleBags 投影时按
     * isGarbledText(word) 丢弃 BOM key——给 BOM key 写译文是永不输出的死重，
     * 正确治理是 key 迁移（stripBom 重写 + 合并），不是放行写入。
     *
     * 词典源表查不到（DB 不可用/部署期）时 fail-closed 维持拒绝——与修复前行为一致，
     * 无回归面。
     */
    public static function assertWordForTranslationWrite(mixed $word): string
    {
        try {
            return self::assertWord($word);
        } catch (Exception $gateFailure) {
            if (!is_string($word) && !is_int($word)) {
                throw $gateFailure;
            }
            $word = (string)$word;
            // 结构类门禁（类型/空/@meta/UTF-8/长度/BOM）一律维持拒绝——不祖父。
            $structurallyClean = $word !== ''
                && !str_starts_with($word, '@meta::')
                && mb_check_encoding($word, 'UTF-8')
                && mb_strlen($word, 'UTF-8') <= self::MAX_WORD_LENGTH
                && !str_contains($word, "\u{FEFF}")
                && !str_starts_with($word, "\xEF\xBB\xBF");
            if (!$structurallyClean) {
                throw $gateFailure;
            }
            // 只有污染类（换行/回车、连续引号失控）触发的失败才可祖父；
            // 干净词却抛错说明门禁逻辑漂移，原样抛出暴露问题。
            $pollutionOnly = str_contains($word, "\n") || str_contains($word, "\r")
                || preg_match('/["\']{4,}/u', $word) === 1;
            if (!$pollutionOnly) {
                throw $gateFailure;
            }
            if (!self::legacySourceWordExists($word)) {
                throw $gateFailure;
            }

            return $word;
        }
    }

    /** 词典源表是否已有该 key（祖父条款的唯一判据：legacy 输出行存在与否）。 */
    private static function legacySourceWordExists(string $word): bool
    {
        try {
            /** @var self $probe */
            $probe = ObjectManager::getInstance(self::class);
            $probe->clearData()->clearQuery();
            $probe->load(self::schema_fields_WORD, $word);

            return (bool)$probe->getId();
        } catch (\Throwable) {
            // fail-closed：查不到源表一律按「非 legacy」处理，维持拒绝。
            return false;
        }
    }

    public function save_before(): void
    {
        $word = $this->getData(self::schema_fields_WORD);
        if ($word !== null) {
            $this->setData(self::schema_fields_WORD, self::assertWord($word));
        }
    }
}
