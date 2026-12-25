<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmAssistService;
use Weline\FpcWarm\Service\FpcWarmReplicationService;

/**
 * 协助预热单次临时库契约：
 *  - 从库只读；每次渲染预热从从库复制一个临时库，主题编译与渲染都连临时库，结束即删；
 *  - 复制必须保留显式主键 0 的行（website_id=0 默认站），且逐表行数一致才可用；
 *  - 暂停 SQL 线程期间进程死亡时，下一次门禁/巡检接管恢复，不能让从库永久停摆。
 */
final class WarmCloneContractTest extends TestCase
{
    public function testWarmOpensCloneAndAlwaysClosesIt(): void
    {
        $warm = $this->methodSource(FpcWarmAssistService::class, 'warm');
        $open = \strpos($warm, '->openWarmClone(');
        $run = \strpos($warm, '$this->warmWithRenderEnv(');
        $close = \strpos($warm, '->closeWarmClone(');
        self::assertNotFalse($open);
        self::assertNotFalse($run);
        self::assertNotFalse($close);
        self::assertLessThan($run, $open, '先复制临时库再编译/渲染');
        self::assertStringContainsString('finally {', \substr($warm, $run), '临时库必须在 finally 中删除');
    }

    public function testCompileRunsInCloneEnvBeforeRender(): void
    {
        $body = $this->methodSource(FpcWarmAssistService::class, 'warmWithRenderEnv');
        $compile = \strpos($body, '$this->compileSiteThemesInEnv(');
        $render = \strpos($body, '$sender->run(');
        self::assertNotFalse($compile);
        self::assertNotFalse($render);
        self::assertLessThan($render, $compile, '渲染前先在临时库环境编译主题');
        self::assertStringContainsString("'render_env_file' => \$renderEnvFile", $body, '渲染进程必须连临时库环境');

        $spawn = $this->methodSource(FpcWarmAssistService::class, 'compileSiteThemesInEnv');
        self::assertStringContainsString("\$env['WELINE_ENV_FILE'] = \$envFile", $spawn, '编译子进程必须切到临时库环境');
        self::assertStringContainsString("'theme:update'", $spawn);
        self::assertStringContainsString("'site'", $spawn);
    }

    public function testCloneCopyPreservesZeroKeysAndVerifiesRowCounts(): void
    {
        $open = $this->methodSource(FpcWarmReplicationService::class, 'openWarmClone');
        self::assertStringContainsString('NO_AUTO_VALUE_ON_ZERO', $open, 'website_id=0 等主键 0 行不得被自增改号');
        self::assertStringContainsString('sql_log_bin = 0', $open, '临时库写入不得进 binlog');
        self::assertStringContainsString('$this->assertCloneRowCounts(', $open, '逐表行数不齐必须失败');
        $copy = \strpos($open, '$this->rootExec($inst, $sql)');
        $verify = \strpos($open, '$this->assertCloneRowCounts(');
        $resume = \strpos($open, "START SLAVE SQL_THREAD");
        self::assertLessThan($verify, $copy);
        self::assertLessThan($resume, $verify, '行数比对必须在 SQL 线程恢复前（源数据未变）完成');
    }

    public function testSqlThreadPauseIsMarkedAndRecoverable(): void
    {
        $open = $this->methodSource(FpcWarmReplicationService::class, 'openWarmClone');
        $mark = \strpos($open, "'clone_pause' => ['pid'");
        $stop = \strpos($open, 'STOP SLAVE SQL_THREAD');
        self::assertNotFalse($mark);
        self::assertNotFalse($stop);
        self::assertLessThan($stop, $mark, '暂停 SQL 线程前必须先落接管标记');

        $recover = $this->methodSource(FpcWarmReplicationService::class, 'recoverAbandonedClonePause');
        self::assertStringContainsString('posix_kill(', $recover, '只接管持有进程已死的现场');
        self::assertStringContainsString('Last_SQL_Error', $recover, '真实复制错误不得被自动恢复掩盖');

        foreach (['assertWarmReplica', 'probe'] as $method) {
            self::assertStringContainsString(
                '$this->recoverAbandonedClonePause(',
                $this->methodSource(FpcWarmReplicationService::class, $method),
                $method . ' 必须先接管被遗弃的暂停现场'
            );
        }
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new \ReflectionMethod($class, $method);
        $lines = \file((string)$ref->getFileName());
        self::assertIsArray($lines);

        return \implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }
}
