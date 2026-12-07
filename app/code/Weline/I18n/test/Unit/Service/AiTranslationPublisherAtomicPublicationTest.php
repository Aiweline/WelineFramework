<?php
declare(strict_types=1);
namespace Weline\I18n\Test\Unit\Service;

use PDO;
use PHPUnit\Framework\TestCase;

final class AiTranslationPublisherAtomicPublicationTest extends TestCase
{
    private string $directory;
    private PDO $db;
    private const OLD_FILE = "<?php return ['word' => 'old'];";

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/weline-i18n-publish-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/generated/language', 0755, true);
        // 三袋时代（BUG-253）：发布器写 {locale}.{shared|frontend|backend}.php，
        // 故障恢复契约按袋锚定——旧 union 单文件 en_US.php 不再是发布产物
        file_put_contents($this->sharedBagPath(), self::OLD_FILE);
        $this->db = new PDO('sqlite:' . $this->directory . '/probe.sqlite');
        $this->db->exec('CREATE TABLE revisions(resource_key TEXT PRIMARY KEY, resource_type TEXT NOT NULL, resource_id TEXT NOT NULL, revision INTEGER NOT NULL, updated_at TEXT NOT NULL)');
        // D-FW-37：发布事务内同步 bump 的代次权威表（与 CommitCallbacksTest 同口径）。
        $this->db->exec('CREATE TABLE namespace_versions (namespace_hash TEXT PRIMARY KEY, namespace TEXT NOT NULL, generation INTEGER NOT NULL, updated_at TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE dictionary(word TEXT NOT NULL, translate TEXT NOT NULL)');
        $this->db->exec("INSERT INTO dictionary VALUES ('word', 'new')");
        $this->db->exec('CREATE TABLE versions(generation INTEGER NOT NULL)');
        $this->db->exec('INSERT INTO versions VALUES (0)');
        $this->db->exec('CREATE TABLE publications(content_sha256 TEXT NOT NULL)');
    }

    private function sharedBagPath(): string
    {
        return $this->directory . '/generated/language/en_US.shared.php';
    }

    /** 与发布器同构的合成指纹：hash('sha256', implode('|', [sha(shared), sha(frontend), sha(backend)])) */
    private function compositeContentHash(): string
    {
        $hashes = [];
        foreach (['shared', 'frontend', 'backend'] as $area) {
            $path = $this->directory . '/generated/language/en_US.' . $area . '.php';
            self::assertFileExists($path, $area . ' 袋必须落盘');
            $hashes[] = hash_file('sha256', $path);
        }
        return hash('sha256', implode('|', $hashes));
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testChangedFailureRestoresOldFileAndRetryPublishesVersion(): void
    {
        [$process, $pipes] = $this->start('failure');
        $failed = $this->finish($process, $pipes);
        self::assertSame('fixture_critical_observer_failed', $failed['error'] ?? null, json_encode($failed));
        // 故障恢复：shared 袋回滚到发布前内容（restoreFile 契约）；frontend/backend
        // 是本轮新产物（发布前不存在）应被清除——旧文件恢复与新产物清理同属原子性
        self::assertSame(self::OLD_FILE, file_get_contents($this->sharedBagPath()), '故障后 shared 袋必须回滚旧内容');
        self::assertFileDoesNotExist($this->directory . '/generated/language/en_US.frontend.php', '故障后新产 frontend 袋必须清除');
        self::assertSame(0, (int)$this->db->query('SELECT generation FROM versions')->fetchColumn());
        [$process, $pipes] = $this->start('normal');
        $result = $this->finish($process, $pipes);
        self::assertTrue($result['ok'], json_encode($result));
        self::assertSame(1, (int)$this->db->query('SELECT generation FROM versions')->fetchColumn());
        // 三袋合成指纹契约：content_sha256 是三袋 sha256 串联再 sha256，不再是单文件 hash
        self::assertSame($this->compositeContentHash(), $this->db->query('SELECT content_sha256 FROM publications')->fetchColumn());
        self::assertStringContainsString("'word' => 'new'", (string)file_get_contents($this->sharedBagPath()), '稀疏 DB 行必须落进 shared 袋（fetchIterator 链夹具契约）');
        [$process, $pipes] = $this->start('normal');
        $result = $this->finish($process, $pipes);
        self::assertTrue($result['ok'], json_encode($result));
        // 内容无变化 no-op 契约（三袋时代立法）：不写盘、不 bump revision、不广播——
        // generation 停留 1。旧 union 时代「相同内容仍显式版本发布」契约已被
        // lockForUpdate 注释语义取代（先锁行不推进版本；内容相同则 no-op）
        self::assertSame(1, (int)$this->db->query('SELECT generation FROM versions')->fetchColumn(), '内容相同必须 no-op 不推进版本');
    }

    public function testConcurrentLocalePublisherCannotReadBeforePriorPublicationFinishes(): void
    {
        [$first, $firstPipes] = $this->start('hold');
        self::assertSame('dictionary_read', json_decode((string)fgets($firstPipes[1]), true)['stage'] ?? null);
        [$second, $secondPipes] = $this->start('second');
        $read = [$secondPipes[1]];
        $write = $except = [];
        $readyBeforeRelease = stream_select($read, $write, $except, 0, 200000);
        fwrite($firstPipes[0], "release\n");
        $firstResult = $this->finish($first, $firstPipes);
        $secondResult = $this->finish($second, $secondPipes);
        self::assertSame(0, $readyBeforeRelease, '第二发布者必须先取得同 locale 修订行锁，不能先读旧快照。' . json_encode([$firstResult, $secondResult]));
        self::assertTrue($firstResult['ok'], json_encode($firstResult));
        self::assertTrue($secondResult['ok'], json_encode($secondResult));
        // 并发双发布：first 变更内容 generation+1；second 读到 first 已提交内容后
        // 产出与 first 相同的袋——no-op 不推进版本。两位发布者零快照撕裂即契约，
        // generation 终态 1 而非旧契约的 2
        self::assertSame(1, (int)$this->db->query('SELECT generation FROM versions')->fetchColumn(), '第二发布者内容相同必须 no-op');
    }

    private function start(string $mode): array
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/Fixtures/i18n_file_publish_probe.php', $mode, $this->directory],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        return [$process, $pipes];
    }

    private function finish($process, array $pipes): array
    {
        fclose($pipes[0]);
        $lines = trim(stream_get_contents($pipes[1]));
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);
        $lines = explode("\n", $lines);
        $result = json_decode((string)end($lines), true);
        self::assertIsArray($result, $errors . implode("\n", $lines));
        return $result;
    }
}
