<?php
/**
 * Weline_Agent 模块单测 bootstrap（硬：裸跑 pest/phpunit 会大面积假失败）
 *
 * 用法: vendor/bin/phpunit --bootstrap app/code/Weline/Agent/Test/bootstrap.php app/code/Weline/Agent/Test/Unit/
 * 基线: 161 测 / 2 个 RoleConfigAssistantTest 既有环境性错误（非回归）
 */
defined('BP') or define('BP', dirname(__DIR__, 5) . '/');
// 路径常量对齐 app/autoload.php：Env 类常量ds在类加载时求值，
// 缺 DS/APP_CODE_PATH 会让任何触发 Env 的测试报 "Undefined constant" 假错误
defined('DS') or define('DS', DIRECTORY_SEPARATOR);
defined('APP_PATH') or define('APP_PATH', BP . 'app' . DS);
defined('APP_CODE_PATH') or define('APP_CODE_PATH', BP . 'app' . DS . 'code' . DS);
defined('APP_ETC_PATH') or define('APP_ETC_PATH', APP_PATH . 'etc' . DS);
require BP . 'vendor/autoload.php';
require_once BP . 'app/code/Weline/Framework/Common/functions.php';
