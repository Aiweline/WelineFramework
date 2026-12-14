<?php

declare(strict_types=1);

namespace Weline\Framework\Service\Warmup;

/**
 * 启动预热任务：产物 = 纯函数(源文件内容, 代次, 配置)。
 *
 * 产物由系统更新期或首个 worker 单飞构建一次，之后所有 worker 共享读取。
 */
interface WarmupTaskInterface
{
    /** 任务名（产物仓/内存服务的命名空间键，如 theme.head_css_pack.frontend）。 */
    public function name(): string;

    /** 产物 key：内容变化即变化（源文件哈希清单 + 代次 + 配置摘要）。 */
    public function key(): string;

    /**
     * 执行重活并返回可序列化产物。
     *
     * @return array<string,mixed>
     */
    public function build(): array;

    /**
     * 使用产物（幂等；不含重活）。
     *
     * @param array<string,mixed> $artifact
     */
    public function apply(array $artifact): void;
}
