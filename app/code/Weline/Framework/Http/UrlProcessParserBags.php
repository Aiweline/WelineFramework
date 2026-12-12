<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Http;

/**
 * P10：进程级 URL 解析袋（站点表 / 已记忆币种 / 已记忆语言 / 权威已知码 / 元数据就绪标志）。
 *
 * 这些字段是进程共享状态，不是请求状态（请求状态见 UrlParserRequestState）。
 * 唯一重置点是 {@see Url::resetProcessParserBags()}；本类不提供第二个重置入口。
 *
 * Url 继承本类，因此既有访问面（Url::$parserSites、测试里的
 * ReflectionProperty(Url::class, 'knownParserCurrencyCodes')、预热代码的
 * Url::$parserSites 遍历）保持不变，行为零变化：静态属性在父类声明后由
 * 子类共享同一份存储。
 */
class UrlProcessParserBags
{
    /** @var array<string, array<string, mixed>> 站点 URL => 站点数据 */
    public static array $parserSites = [];

    /** @var array<string, string> 校验静态键 => 币种码 */
    public static array $parserCurrencies = [];

    /** @var array<string, string> 校验静态键 => 语言码 */
    public static array $parserLanguages = [];

    /** @var array<string, bool> 权威已知币种码（大写 => true） */
    protected static array $knownParserCurrencyCodes = [];

    /** @var array<string, bool> 权威已知语言码（小写 => true） */
    protected static array $knownParserLanguageCodes = [];

    /** 权威校验元数据是否已加载（失败时保持 false 以便重试） */
    protected static bool $parserValidationMetadataLoaded = false;
}
