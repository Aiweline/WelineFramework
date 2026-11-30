<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Database\Transaction\TransactionCoordinator;
use Weline\I18n\Service\AiTranslationPublisher;

/**
 * D-FW-20（2026-11-29）write_batch v3 publish 竞态审计契约。
 *
 * 审计背景：ko_KR 推送 reported published:true 但 ko_KR.frontend.php 缺 3 个新税号键
 * （th/vi/ja 同批正常），handoff 怀疑「publishLocale 在事务内 afterCommit 注册导出时
 * 读取时点未包含本事务新行」。本测试钉死审计裁决的事务语义：
 *
 * 1. afterCommit 回调严格后于物理提交执行——回调内读库必然看到本事务全部新行
 *    （sqlite 行为级钉样 + 生产 MariaDB 活验证 /tmp/dfw20-repro.php 双证）。
 * 2. write_batch v3 形状（提交后事务外导出）同样全量可见——机制上不存在
 *    「读取时点落在提交前」的窗口。
 * 3. 真实机制缺口是「失败不可见」：afterCommit 回调异常被协调器吞掉、不向调用方
 *    传播——published:true 语义只是「注册成功」，导出失败只能去日志找。
 *    本测试钉死吞没语义（行为）+ 遥测归因契约（源码级：日志必须携带回调 key
 *    与异常消息，否则线上故障无法定位到具体注册方）。
 */
final class PublishAfterCommitVisibilityContractTest extends TestCase
{
    public function testOutOfTransactionExportSeesAllCommittedRows(): void
    {
        $result = $this->runFixture('out-of-txn-export');
        self::assertNull($result['error']);
        self::assertSame($result['expected_words'], $result['export_observed'],
            'v3 形状（提交后事务外导出）必须看到全部已提交新行');
    }

    public function testSavepointShapeExportSeesAllCommittedRows(): void
    {
        $result = $this->runFixture('savepoint-shape');
        self::assertNull($result['error']);
        self::assertSame($result['expected_words'], $result['export_observed'],
            '逐词 savepoint 形状提交后导出必须看到全部新行');
    }

    public function testAfterCommitCallbackSeesOwnTransactionRows(): void
    {
        $result = $this->runFixture('in-txn-aftercommit-export');
        self::assertNull($result['error']);
        self::assertSame($result['expected_words'], $result['callback_observed'],
            'afterCommit 回调内读库必须看到本事务全部新行（回调严格后于物理提交）');
        self::assertSame($result['expected_words'], $result['export_observed']);
    }

    /**
     * 吞没语义钉样：回调异常不传播——这是「published:true 但导出失败隐形」的机制根。
     * 语义本身是有意设计（提交不可回滚后回调失败只能尽力而为），但必须依赖
     * 遥测归因可定位，否则故障完全隐形。本钉样防止有人「顺手」把吞没改成传播
     * （那会让已成功提交的事务在调用方眼里变成失败，更糟）。
     */
    public function testAfterCommitCallbackFailureIsSwallowedNotPropagated(): void
    {
        $result = $this->runFixture('callback-failure-swallowed');
        self::assertNull($result['error'],
            'afterCommit 回调异常必须被吞没、不向调用方传播（事务已提交）');
        self::assertTrue($result['callback_threw']);
        self::assertSame($result['expected_words'], $result['export_observed'],
            '回调失败不影响事务已提交的数据行');
    }

    public function testRegistrationReturnsTrueBeforeExportCompletes(): void
    {
        $result = $this->runFixture('registration-returns-true-before-export');
        self::assertNull($result['error']);
        self::assertTrue($result['publish_returned'],
            '事务内 publishLocale 语义原型：注册即 true，与导出结果无关');
    }

    /**
     * 遥测归因契约（D-FW-20 修复）：invokeCallbacks 必须在日志里携带回调注册 key
     * 与限长异常消息——此前只记裸 error_code，rollback 相甚至落泛化 operation 码，
     * 生产 transaction_after_commit_callback_failed 高频出现却无法定位注册方。
     */
    public function testCallbackFailureTelemetryCarriesKeyAndMessage(): void
    {
        $source = (string)file_get_contents(
            (new \ReflectionClass(TransactionCoordinator::class))->getFileName(),
        );
        $method = new \ReflectionMethod(TransactionCoordinator::class, 'invokeCallbacks');
        $lines = \explode("\n", $source);
        $body = \implode("\n", \array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));

        self::assertStringContainsString("'callback'", $body,
            '遥测必须携带回调注册 key（如 i18n.publish_locale.{locale}）');
        self::assertStringContainsString("'exception'", $body,
            '遥测必须携带限长异常消息');
        self::assertStringContainsString("transaction_' . \$phase . '_callback_failed'", $body,
            'after_commit/after_rollback 两相都必须落归因日志（此前 rollback 相只落泛化码）');
    }

    /**
     * publishLocale 返回值语义契约：事务内分支返回 true 只是注册成功——
     * docblock 必须钉住这一语义，防止调用方（如战役 write_batch）误读为导出完成。
     */
    public function testPublishLocaleDocblockPinsRegistrationSemantics(): void
    {
        $method = new \ReflectionMethod(AiTranslationPublisher::class, 'publishLocale');
        $doc = (string)$method->getDocComment();
        self::assertStringContainsString('注册', $doc);
        self::assertStringContainsString('afterCommit', $doc);
    }

    private function runFixture(string $scenario): array
    {
        $fixture = dirname(__DIR__, 2) . '/fixtures/i18n-aftercommit-publish-visibility.php';
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' ' . escapeshellarg($scenario) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        $result = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($result['transaction_open']);
        return $result;
    }
}
