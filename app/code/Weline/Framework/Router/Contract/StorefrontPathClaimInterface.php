<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Router\Contract;

/**
 * Router.php 的路径认领声明（2026-12-14 用户架构裁决补充）。
 *
 * 店面非法前缀门禁在拒绝一个形似货币/语言的段之前，会先查认领登记表
 * （{@see \Weline\Framework\Router\StorefrontPathClaimRegistry}）：
 * 被认领的段一律放行给路由器裁决，避免 /FAQ、/en_US 这类真实路径被误杀。
 *
 * 实现者（通常是模块的 Controller\Router，必须同时是
 * `Weline_Framework_Router::process_uri_before` 的观察者才会被收集）声明
 * 自身命名空间下会处理的首段：
 *
 * ```php
 * public static function storefrontPathClaims(): array
 * {
 *     return [
 *         // 字面量段（大小写敏感，与 URL 原文一致）
 *         'segments' => ['FAQ', 'en_US'],
 *         // 正则（必须自带锚点，如 #^[A-Z]{3}-guide$#）
 *         'patterns' => ['#^[A-Z]{3}-guide$#'],
 *     ];
 * }
 * ```
 *
 * 声明只影响「预先拦截是否放行」，不改变路由结果本身：认领的错误路径仍会走
 * 路由器正常 404 流程。
 */
interface StorefrontPathClaimInterface
{
    /**
     * @return array{segments?: list<string>, patterns?: list<string>}
     */
    public static function storefrontPathClaims(): array;
}
