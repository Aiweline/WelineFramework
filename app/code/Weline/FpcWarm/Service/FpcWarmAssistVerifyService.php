<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Manager\ObjectManager;
use Weline\FpcWarm\Model\FpcWarmAssist;

/**
 * 协助预热世代验收：访客路径（FPC HIT）+ 穿章路径（HTML generation_uid）。
 *
 * mode=ssh 时在目标机回环探测（与运维文档一致），穿章密钥读目标站安装级 secret。
 */
final class FpcWarmAssistVerifyService
{
    /** @var callable(array<int,string>):array{exit:int,output:string} */
    private $runner;

    /**
     * @param callable(array<int,string>):array{exit:int,output:string}|null $runner
     */
    public function __construct(
        private readonly string $bp,
        ?callable $runner = null,
        private readonly ?FpcWarmAssistService $assistService = null,
        private readonly ?FpcWarmOriginGenerationSync $generationSync = null,
    ) {
        $this->runner = $runner ?? $this->defaultRunner(...);
    }

    /**
     * @param list<string> $paths 空则使用默认首页 + /en_US/faq（存在则测）
     * @return array<string,mixed>
     */
    public function verify(int $assistId, int $sample = 3, array $paths = []): array
    {
        /** @var FpcWarmAssist $assist */
        $assist = ObjectManager::getInstance(FpcWarmAssist::class);
        $assist->reset()->where(FpcWarmAssist::schema_fields_ID, $assistId)->find()->fetch();
        if (!$assist->getId()) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $websiteCode = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $assistService = $this->assistService ?? new FpcWarmAssistService($this->bp);
        $proof = $assistService->readActivateProof($websiteCode);
        $generationSync = $this->generationSync ?? new FpcWarmOriginGenerationSync($this->bp);
        $expectedUid = \trim((string)($proof['expected_generation_uid'] ?? ''));
        $deployId = \trim((string)($proof['deploy_id'] ?? ''));
        $diskGeneration = \trim((string)($proof['disk_generation'] ?? ''));
        if ($expectedUid === '') {
            $payload = $generationSync->fetchOriginPayload($assist);
            if (empty($payload['ok'])) {
                return ['ok' => false, 'reason' => (string)($payload['reason'] ?? 'origin_generation_fetch_failed')];
            }
            $expectedUid = $generationSync->firstGenerationUid((array)($payload['publish_state'] ?? []));
        }
        if ($expectedUid === '') {
            return ['ok' => false, 'reason' => 'origin_generation_uid_missing'];
        }
        $paths = $this->normalizePaths($paths, $sample);
        if ($paths === []) {
            return ['ok' => false, 'reason' => 'no_probe_paths'];
        }
        $host = $this->primaryHost($assist);
        if ($host === '') {
            return ['ok' => false, 'reason' => 'target_host_missing'];
        }
        $mode = (string)$assist->getData(FpcWarmAssist::schema_fields_MODE);
        $sshTarget = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET));
        $appRoot = \rtrim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_APP_ROOT), '/');
        if ($mode !== 'ssh' || $sshTarget === '' || $appRoot === '') {
            return ['ok' => false, 'reason' => 'verify_requires_ssh_loopback'];
        }
        $pierceQuery = $this->readOriginPierceQuerySuffix($sshTarget, $appRoot);
        if ($pierceQuery === '') {
            return ['ok' => false, 'reason' => 'origin_pierce_secret_unavailable'];
        }

        $rows = [];
        $failures = 0;
        foreach ($paths as $path) {
            $row = ['path' => $path];
            $visitor = $this->probeLoopback($sshTarget, $appRoot, $host, $path, []);
            $row['visitor'] = $visitor;
            $pierceQ = \ltrim($pierceQuery, '?&');
            $pierceParams = [];
            \parse_str($pierceQ, $pierceParams);
            $pierceParams['_wb_nc'] = (string)\time();
            $live = $this->probeLoopback($sshTarget, $appRoot, $host, $path, $pierceParams);
            $row['pierce'] = $live;
            $foundUid = self::extractGenerationUid((string)($live['body'] ?? ''));
            $row['found_generation_uid'] = $foundUid;
            $row['visitor_fpc_hit'] = self::headerContains((array)($visitor['headers'] ?? []), 'x-weline-fpc', 'HIT');
            $row['uid_match'] = $foundUid !== '' && \hash_equals($expectedUid, $foundUid);
            $row['ok'] = $row['visitor_fpc_hit'] && $row['uid_match'];
            if (!$row['ok']) {
                $failures++;
            }
            unset($row['visitor']['body'], $row['pierce']['body']);
            $rows[] = $row;
        }

        $report = [
            'ok' => $failures === 0,
            'reason' => $failures === 0 ? 'verified' : 'generation_probe_failed',
            'assist_id' => $assistId,
            'deploy_id' => $deployId,
            'disk_generation' => $diskGeneration,
            'expected_generation_uid' => $expectedUid,
            'proof_from_activate' => $proof !== [],
            'host' => $host,
            'samples' => $rows,
            'failed' => $failures,
            'total' => \count($rows),
        ];
        $this->writeProof((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE), $report);

        return $report;
    }

    public static function extractGenerationUid(string $html): string
    {
        if ($html === '') {
            return '';
        }
        if (\preg_match('/\bdata-weline-generation="([^"]+)"/', $html, $m) === 1) {
            return \trim((string)$m[1]);
        }
        if (\preg_match('/"generationUid"\s*:\s*"([^"]+)"/', $html, $m) === 1) {
            return \trim((string)$m[1]);
        }
        if (\preg_match('/"generation_uid"\s*:\s*"([^"]+)"/', $html, $m) === 1) {
            return \trim((string)$m[1]);
        }

        return '';
    }

    /** @param array<string,string> $headers */
    public static function headerContains(array $headers, string $name, string $value): bool
    {
        $key = \strtolower(\trim($name));
        $want = \strtoupper(\trim($value));
        foreach ($headers as $h => $v) {
            if (\strtolower((string)$h) === $key && \strtoupper(\trim((string)$v)) === $want) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private function normalizePaths(array $paths, int $sample): array
    {
        $out = [];
        foreach ($paths as $p) {
            $p = '/' . \ltrim(\trim((string)$p), '/');
            if ($p !== '/' && \str_contains($p, '..')) {
                continue;
            }
            $out[$p] = true;
        }
        if ($out === []) {
            $out['/'] = true;
            if ($sample > 1) {
                $out['/en_US/faq'] = true;
            }
        }
        $list = \array_keys($out);
        if ($sample > 0 && \count($list) > $sample) {
            $list = \array_slice($list, 0, $sample);
        }

        return $list;
    }

    private function primaryHost(FpcWarmAssist $assist): string
    {
        $origin = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_ORIGIN);
        $host = (string)(\parse_url($origin, \PHP_URL_HOST) ?: '');
        if ($host !== '') {
            return $host;
        }
        $domains = \json_decode((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_DOMAINS), true);
        if (\is_array($domains)) {
            foreach ($domains as $d) {
                $d = \strtolower(\trim((string)$d));
                if ($d !== '') {
                    return $d;
                }
            }
        }

        return '';
    }

    private function readOriginPierceQuerySuffix(string $sshTarget, string $appRoot): string
    {
        $inner = 'PHPBIN=' . \escapeshellarg($appRoot) . '/extend/server/php/bin/php; '
            . '[ -x "$PHPBIN" ] || PHPBIN=php; cd ' . \escapeshellarg($appRoot)
            . ' && HOME=' . \escapeshellarg('/home/weline')
            . ' "$PHPBIN" -d opcache.enable_cli=0 -r ' . \escapeshellarg(
                'require "app/bootstrap.php";'
                . 'echo Weline\\Framework\\Http\\Fpc\\FpcPierceStamp::buildQuerySuffix();'
            );
        $result = ($this->runner)(\array_merge(
            ['ssh'],
            FpcWarmSshLaneService::sshMuxOptions(),
            [
                '-o', 'BatchMode=yes',
                '-o', 'ConnectTimeout=15',
                $sshTarget,
                FpcWarmSshLaneService::wrapDeployUser($inner, 'weline'),
            ]
        ));
        $text = \trim((string)($result['output'] ?? ''));
        if ((int)($result['exit'] ?? 1) !== 0 || $text === '' || !\str_contains($text, FpcPierceStamp::QUERY_NAME . '=')) {
            return '';
        }

        return $text[0] === '?' ? $text : ('?' . $text);
    }

    /**
     * @param array<string,string> $query
     * @return array{ok:bool,reason?:string,status?:int,headers?:array<string,string>,body?:string}
     */
    private function probeLoopback(string $sshTarget, string $appRoot, string $host, string $path, array $query): array
    {
        $path = '/' . \ltrim($path, '/');
        $qs = $query !== [] ? ('?' . \http_build_query($query)) : '';
        $url = 'https://127.0.0.1' . $path . $qs;
        $inner = 'curl -sk --max-time 25 -D - -o - '
            . '-H ' . \escapeshellarg('Host: ' . $host) . ' '
            . '-H ' . \escapeshellarg('User-Agent: WelineFpcWarmVerify/1.0') . ' '
            . \escapeshellarg($url);
        $result = ($this->runner)(\array_merge(
            ['ssh'],
            FpcWarmSshLaneService::sshMuxOptions(),
            [
                '-o', 'BatchMode=yes',
                '-o', 'ConnectTimeout=20',
                $sshTarget,
                FpcWarmSshLaneService::wrapDeployUser($inner, 'weline'),
            ]
        ));
        $raw = (string)($result['output'] ?? '');
        if ((int)($result['exit'] ?? 1) !== 0 || $raw === '') {
            return ['ok' => false, 'reason' => 'loopback_curl_failed:' . \substr($raw, 0, 120)];
        }
        [$headers, $body] = self::splitHttpMessage($raw);
        $status = (int)($headers[':status'] ?? $headers['status'] ?? 0);
        if ($status < 200 || $status >= 600) {
            $statusLine = self::firstStatusLine($raw);
            if ($statusLine !== null && \preg_match('/^HTTP\/\S+\s+(\d{3})/', $statusLine, $m) === 1) {
                $status = (int)$m[1];
            }
        }

        return [
            'ok' => $status >= 200 && $status < 400,
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
        ];
    }

    /**
     * @return array{array<string,string>,string}
     */
    public static function splitHttpMessage(string $raw): array
    {
        $pos = \strpos($raw, "\r\n\r\n");
        if ($pos === false) {
            $pos = \strpos($raw, "\n\n");
            $sep = "\n\n";
        } else {
            $sep = "\r\n\r\n";
        }
        if ($pos === false) {
            return [[], $raw];
        }
        $head = \substr($raw, 0, $pos);
        $body = \substr($raw, $pos + \strlen($sep));
        $headers = [];
        foreach (\preg_split("/\r\n|\n/", $head) as $i => $line) {
            if ($i === 0) {
                continue;
            }
            $colon = \strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = \strtolower(\trim(\substr($line, 0, $colon)));
            $value = \trim(\substr($line, $colon + 1));
            if ($name !== '') {
                $headers[$name] = $value;
            }
        }

        return [$headers, $body];
    }

    private static function firstStatusLine(string $raw): ?string
    {
        foreach (\preg_split("/\r\n|\n/", $raw) as $line) {
            if (\str_starts_with($line, 'HTTP/')) {
                return $line;
            }
        }

        return null;
    }

    /** @param array<string,mixed> $report */
    private function writeProof(string $websiteCode, array $report): void
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($websiteCode)) ?: 'default';
        $path = \rtrim($this->bp, '\\/') . '/var/fpc-warm/' . $safe . '.generation-verify.json';
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        $payload = $report + ['at' => \date('c')];
        @\file_put_contents($path, (string)\json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT), \LOCK_EX);
    }

    /**
     * @param array<int,string> $argv
     * @return array{exit:int,output:string}
     */
    private function defaultRunner(array $argv): array
    {
        $cmd = '';
        foreach ($argv as $i => $arg) {
            $cmd .= ($i === 0 ? '' : ' ') . \escapeshellarg((string)$arg);
        }
        $out = [];
        $exit = 0;
        \exec($cmd . ' 2>&1', $out, $exit);

        return ['exit' => $exit, 'output' => \implode("\n", $out)];
    }
}