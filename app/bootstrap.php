<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */
use Weline\Framework\App\Exception;
use Weline\Framework\Exception\ExceptionBootstrap;
use Weline\Framework\Log\Context\TraceContext;

if (!defined('BP')) {
    define('BP', dirname(__DIR__) . DIRECTORY_SEPARATOR);
}

$isCliSapi = \in_array(PHP_SAPI, ['cli', 'phpdbg'], true);

// 检查安装
if ((!$isCliSapi) and !file_exists(BP . 'setup' . DIRECTORY_SEPARATOR . 'install.lock')) {
    require BP . 'setup' . DIRECTORY_SEPARATOR . 'index.php';
    exit();
}

// 统一自动加载：app/code 与 generated/code 优先于 vendor（与 WLS worker 共用 app/autoload.php）
require __DIR__ . DIRECTORY_SEPARATOR . 'autoload.php';
// 加载框架通用函数（必须在 TraceContext::init() 之前，因为 TraceContext 依赖 w_env() 等函数）
require __DIR__ . '/code/Weline/Framework/Common/functions.php';

// 外部 env 配置：FPC 协助预热的子进程用它连线上只读库（未设置 WELINE_ENV_FILE 时不生效）。
if ($isCliSapi) {
    $welineEnvFile = (string)(\getenv('WELINE_ENV_FILE') ?: '');
    if ($welineEnvFile !== '' && \is_file($welineEnvFile)) {
        \Weline\Framework\App\Env::useEnvFile($welineEnvFile);
    }
}

// 发布戳必须在任何 DI 解析之前生效：ExceptionBootstrap 会解析服务，晚加载会白跑一轮逐类签名。
$releaseStampFile = BP . 'generated' . DIRECTORY_SEPARATOR . 'framework' . DIRECTORY_SEPARATOR . 'release.php';
$releaseStamp = \is_file($releaseStampFile) ? require $releaseStampFile : null;
if (\Weline\Framework\Compilation\ReleaseStamp::isValid($releaseStamp)) {
    \Weline\Framework\Compilation\ReleaseStamp::set($releaseStamp);
    // 与 autoload.php 顶部常量同范式：先判 defined 再 define。
    // bin/w 会先 require PhpCliRuntimePreflight（内部已加载 autoload.php 并定义该常量）
    // 再 require 本文件，无条件 define 会抛 "Constant WELINE_BUILD_ID already defined"。
    if (!\defined('WELINE_BUILD_ID')) {
        \define('WELINE_BUILD_ID', (string)$releaseStamp['build_id']);
    }
}

// 生产 Web 请求不接受「没有编译产物」：与 04-performance-budget 的 fail-fast 约束一致。
if (!\defined('WELINE_BUILD_ID') && !$isCliSapi) {
    \http_response_code(503);
    \header('Content-Type: text/plain; charset=utf-8');
    echo "框架编译产物缺失或已过期。请先执行：php bin/w framework:compile\n";
    exit(1);
}

// BUG-361：进程时区统一——php.ini 未配 date.timezone 时 PHP 默认 UTC，
// cron 表达式求值/落账与用户当地时间错位 8h。在一切 date()/cron 求值之前钉死：
// env.php timezone 显式配置 > php.ini > 操作系统时区 > UTC 兜底。
try {
    \Weline\Framework\DateTime\Timezone::applyProcessTimezone();
} catch (Throwable) {
    // 时区解析失败绝不阻断启动——保持 PHP 默认时区继续。
}

// 初始化统一的异常处理系统
ExceptionBootstrap::init($isCliSapi ? 'CLI' : 'FPM');

// 初始化链路追踪上下文
TraceContext::init();

// 如果是 Web 请求（非 CLI），阻止加载 Pest 测试框架的函数文件
if (!$isCliSapi) {
    if (!function_exists('beforeEach')) {
        function beforeEach() { throw new \Exception('Pest 测试框架不允许在 Web 请求生命周期中运行'); }
    }
    if (!function_exists('test')) {
        function test() { throw new \Exception('Pest 测试框架不允许在 Web 请求生命周期中运行'); }
    }
    if (!function_exists('it')) {
        function it() { throw new \Exception('Pest 测试框架不允许在 Web 请求生命周期中运行'); }
    }
    if (!function_exists('afterEach')) {
        function afterEach() { throw new \Exception('Pest 测试框架不允许在 Web 请求生命周期中运行'); }
    }
}
// 加载通用函数

// 尝试加载应用
try {
    /**
     * 初始化应用...
     */
    $result = \Weline\Framework\App::runWithRuntime();
    // 输出前先发送通过 Response::setHeader() 收集的响应头（如 Website-Id 等），否则 FPM 下不会出现在响应中
    if (!headers_sent()) {
        \Weline\Framework\Http\HeaderCollector::getInstance()->emit(true);
    }
    // 输出正常响应内容
    if (!empty($result)) {
        echo $result;
    }
} catch (\Weline\Framework\Http\ResponseTerminateException $e) {
    // 捕获响应终止异常，在 FPM 模式下直接发送响应
    $e->emit(true);
    exit(0);
} catch (Exception $exception) {
    // 使用统一的异常渲染器系统
    $renderer = \Weline\Framework\Exception\Renderer\RendererFactory::create();
    
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: ' . $renderer->getContentType());
    }
    
    echo $renderer->render($exception);
    exit(1);
}
