<?php
declare(strict_types=1);

namespace Weline\Ai\Api;

/**
 * 面向业务模块的可选模型目录契约。
 *
 * 只暴露「可用于文本生成」的活动模型（text2text），按 supplier 分组，
 * 供建站工作台等选择器消费；不暴露密钥、provider 配置或计费字段。
 */
interface ModelCatalogInterface
{
    /**
     * @return array{
     *     suppliers: list<array{
     *         code: string,
     *         label: string,
     *         models: list<array{code: string, name: string, is_default: bool}>
     *     }>
     * }
     */
    public function listChatModelGroups(): array;

    /**
     * @return array{code: string, name: string, supplier: string, label: string, is_default: bool}|null
     */
    public function findChatModel(string $modelCode): ?array;

    public function isSelectableChatModel(string $modelCode): bool;
}
