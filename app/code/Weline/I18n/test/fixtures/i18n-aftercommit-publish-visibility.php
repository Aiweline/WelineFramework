<?php
declare(strict_types=1);

/*
 * D-FW-20 行为级 fixture：write_batch v3 publish 竞态审计的事务语义钉样。
 *
 * 场景对照审计结论：
 * - out-of-txn-export：v3 真实形状——写事务提交后事务外导出读取，新行必须全可见。
 * - in-txn-aftercommit-export：事务内注册 afterCommit 回调，回调触发时读库
 *   必须看到本事务全部新行（afterCommit 严格后于物理提交执行）。
 * - callback-failure-swallowed：afterCommit 回调抛错被吞（不向调用方传播），
 *   但事务已提交、数据行仍在——这就是「published:true 但导出失败完全隐形」
 *   机制缺口的语义原型。
 * - savepoint-shape：v3 的逐词 savepoint 写入形状，提交后全量可见。
 */

namespace {
    require dirname(__DIR__, 3) . '/Product/Test/Unit/bootstrap.php';

    use Weline\Framework\Database\Connection\Adapter\Sqlite\Connector;
    use Weline\Framework\Database\ConnectionFactory;
    use Weline\Framework\Database\DbManager\ConfigProvider;
    use Weline\Framework\Database\Transaction\TransactionCoordinator;
    use Weline\Framework\Database\Transaction\TransactionCoordinatorInterface;
    use Weline\Framework\Database\TransactionContext;
    use Weline\Framework\Manager\ObjectManager;
    use Weline\Framework\Runtime\RequestContext;

    final class I18nAfterCommitPublishVisibilityFixture extends \PHPUnit\Framework\TestCase
    {
        public function runScenario(string $scenario): array
        {
            $file = tempnam(sys_get_temp_dir(), 'weline-dfw20-visibility-');
            $config = new ConfigProvider(['type' => 'sqlite', 'database' => '', 'path' => $file, 'persistent' => false]);
            $connector = new Connector($config);
            $connection = $this->createMock(ConnectionFactory::class);
            $connection->method('getConnector')->willReturn($connector);
            $connection->method('getConfigProvider')->willReturn($config);
            $transactions = new TransactionCoordinator();
            ObjectManager::setInstance(TransactionCoordinatorInterface::class, $transactions);
            RequestContext::init();
            TransactionContext::reset();

            try {
                $connector->query("CREATE TABLE i18n_locale_dictionary (md5 TEXT PRIMARY KEY, word TEXT NOT NULL, locale_code TEXT NOT NULL, translate TEXT NOT NULL)")->fetch();

                $writeRow = static function (string $word) use ($connector): void {
                    $md5 = md5($word . 'zz_TEST');
                    $connector->query(
                        "INSERT INTO i18n_locale_dictionary (md5,word,locale_code,translate) VALUES ('{$md5}','{$word}','zz_TEST','tr-{$word}')"
                    )->fetch();
                };
                $exportRead = static function () use ($connector): array {
                    $rows = $connector->query("SELECT word FROM i18n_locale_dictionary WHERE locale_code='zz_TEST'")->fetch();
                    $out = [];
                    foreach ((array)$rows as $row) {
                        if (is_array($row) && isset($row['word'])) {
                            $out[] = (string)$row['word'];
                        }
                    }
                    sort($out);
                    return $out;
                };

                $words = ['dfw20-alpha', 'dfw20-beta', 'dfw20-gamma'];
                $error = null;
                $callbackObserved = null;
                $exportObserved = null;
                $publishReturned = null;
                $callbackThrew = false;

                try {
                    if ($scenario === 'out-of-txn-export' || $scenario === 'savepoint-shape') {
                        // write_batch v3 形状：单外层事务（可选逐词 savepoint），提交后事务外导出。
                        $transactions->run($connection, function () use ($words, $writeRow, $transactions, $connection, $scenario): void {
                            foreach ($words as $word) {
                                if ($scenario === 'savepoint-shape') {
                                    $transactions->withSavepoint($connection, 'retranslate-word', function () use ($writeRow, $word): void {
                                        $writeRow($word);
                                    });
                                } else {
                                    $writeRow($word);
                                }
                            }
                        });
                        self::assertFalse($transactions->isActive($connection), 'v3 publish 时事务必须已关闭');
                        $exportObserved = $exportRead();
                    } elseif ($scenario === 'in-txn-aftercommit-export') {
                        // REST ingest/AI 路径形状：事务内注册 afterCommit 导出。
                        $transactions->run($connection, function () use ($words, $writeRow, $transactions, $connection, $exportRead, &$callbackObserved): void {
                            foreach ($words as $word) {
                                $writeRow($word);
                            }
                            $transactions->afterCommit($connection, 'i18n.publish_locale.zz_TEST', function () use ($exportRead, &$callbackObserved): void {
                                $callbackObserved = $exportRead();
                            });
                        });
                        // 对照：事务外再读一次（必然全量）。
                        $exportObserved = $exportRead();
                    } elseif ($scenario === 'callback-failure-swallowed') {
                        $transactions->run($connection, function () use ($words, $writeRow, $transactions, $connection): void {
                            foreach ($words as $word) {
                                $writeRow($word);
                            }
                            $transactions->afterCommit($connection, 'i18n.publish_locale.zz_TEST', function (): void {
                                throw new \RuntimeException('simulated publish failure (CAS conflict / file write)');
                            });
                        });
                        // run() 正常返回 = 回调异常被吞，不向调用方传播。
                        $exportObserved = $exportRead();
                        $callbackThrew = true;
                    } elseif ($scenario === 'registration-returns-true-before-export') {
                        // publishLocale 事务内调用的语义原型：注册即返回，导出尚未发生。
                        $transactions->run($connection, function () use ($words, $writeRow, $transactions, $connection, &$publishReturned): void {
                            foreach ($words as $word) {
                                $writeRow($word);
                            }
                            $transactions->afterCommit($connection, 'i18n.publish_locale.zz_TEST', function (): void {
                            });
                            // 此即 AiTranslationPublisher::publishLocale 事务内分支：
                            // 注册成功即 true，与导出结果无关。
                            $publishReturned = true;
                        });
                        $exportObserved = $exportRead();
                    } else {
                        throw new \InvalidArgumentException('unknown scenario ' . $scenario);
                    }
                } catch (\Throwable $exception) {
                    $error = $exception->getMessage();
                }

                return [
                    'scenario' => $scenario,
                    'error' => $error,
                    'callback_observed' => $callbackObserved,
                    'export_observed' => $exportObserved,
                    'expected_words' => $words,
                    'publish_returned' => $publishReturned,
                    'callback_threw' => $callbackThrew,
                    'transaction_open' => $connector->getWrappedConnection()->inTransaction(),
                ];
            } finally {
                TransactionContext::reset();
                RequestContext::cleanup();
                if (is_string($file) && is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }

    $scenario = $argv[1] ?? '';
    $fixture = new I18nAfterCommitPublishVisibilityFixture('runScenario');
    echo json_encode($fixture->runScenario($scenario), JSON_UNESCAPED_UNICODE), "\n";
}
