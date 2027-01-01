<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Framework\App\Env;
use Weline\FpcWarm\Model\FpcWarmAssist;

/**
 * 把目标站当前世代文件写入 warm clone 的 env-scope。
 *
 * `WELINE_ENV_FILE` 会换到独立状态命名空间。新 clone 的
 * `var/env-scope/<scope>/deploy/publish_state.json` 与
 * `theme-update/current.json` 一开始是空的；主题编译若因输入摘要
 * unchanged 而不落盘，渲染就会把 `generationUid` 退化成部署构建号。
 * 店面 HTML 必须带上目标站 `publish_state.active.generation_uid`
 * （构建号 + 主题对 + 批次），否则激活后前端会提示主题已发布。
 */
final class FpcWarmOriginGenerationSync
{
    /** @var callable(array<int,string>):array{exit:int,output:string} */
    private $runner;

    /**
     * @param callable(array<int,string>):array{exit:int,output:string}|null $runner
     */
    public function __construct(
        private readonly string $bp,
        ?callable $runner = null,
    ) {
        $this->runner = $runner ?? $this->defaultRunner(...);
    }

    /**
     * @return array{ok:bool,reason?:string,generation_uid?:string,scope?:string}
     */
    public function seedCloneScope(FpcWarmAssist $assist, string $cloneEnvFile): array
    {
        if ($cloneEnvFile === '' || !\is_file($cloneEnvFile)) {
            return ['ok' => false, 'reason' => 'origin_generation_clone_env_missing'];
        }
        $payload = $this->fetchOriginPayload($assist);
        if (empty($payload['ok'])) {
            return ['ok' => false, 'reason' => (string)($payload['reason'] ?? 'origin_generation_fetch_failed')];
        }

        return $this->writeCloneGenerationFiles($cloneEnvFile, $payload['publish_state'], $payload['theme_pointer']);
    }

    /**
     * @param array<string,mixed> $publishState
     * @param array<string,mixed> $themePointer
     * @return array{ok:bool,reason?:string,generation_uid?:string,scope?:string}
     */
    public function writeCloneGenerationFiles(string $cloneEnvFile, array $publishState, array $themePointer): array
    {
        $uid = $this->firstGenerationUid($publishState);
        if ($uid === '') {
            return ['ok' => false, 'reason' => 'origin_generation_uid_missing'];
        }
        if (!isset($themePointer['map']) || !\is_array($themePointer['map']) || $themePointer['map'] === []) {
            return ['ok' => false, 'reason' => 'origin_theme_pointer_missing'];
        }
        $scope = Env::stateScopeForFile($cloneEnvFile);
        if ($scope === '') {
            return ['ok' => false, 'reason' => 'origin_generation_scope_unresolved'];
        }
        $publishPath = Env::scopedVarPath('deploy/publish_state.json', $scope);
        $pointerPath = Env::scopedVarPath('theme-update/current.json', $scope);
        if (!$this->writeJsonFile($publishPath, $publishState) || !$this->writeJsonFile($pointerPath, $themePointer)) {
            return ['ok' => false, 'reason' => 'origin_generation_write_failed'];
        }

        return [
            'ok' => true,
            'generation_uid' => $uid,
            'scope' => $scope,
        ];
    }

    /**
     * @return array{ok:bool,reason?:string,publish_state?:array<string,mixed>,theme_pointer?:array<string,mixed>}
     */
    public function fetchOriginPayload(FpcWarmAssist $assist): array
    {
        $sshTarget = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET));
        $appRoot = \rtrim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_APP_ROOT), '/');
        if ($sshTarget === '' || $appRoot === '') {
            return ['ok' => false, 'reason' => 'origin_generation_ssh_missing'];
        }
        $phpExpr = 'PHPBIN=' . \escapeshellarg($appRoot) . '/extend/server/php/bin/php; '
            . '[ -x "$PHPBIN" ] || PHPBIN=php';
        $inner = $phpExpr . '; cd ' . \escapeshellarg($appRoot)
            . ' && HOME=' . \escapeshellarg('/home/weline')
            . ' "$PHPBIN" -r ' . \escapeshellarg(
                '$pub=@file_get_contents("var/deploy/publish_state.json");'
                . '$ptr=@file_get_contents("var/theme-update/current.json");'
                . 'echo json_encode(['
                . '"publish_state"=>is_string($pub)?json_decode($pub,true):null,'
                . '"theme_pointer"=>is_string($ptr)?json_decode($ptr,true):null'
                . '], JSON_UNESCAPED_SLASHES);'
            );
        $remote = FpcWarmSshLaneService::wrapDeployUser($inner, 'weline');
        $result = ($this->runner)(\array_merge(
            ['ssh'],
            FpcWarmSshLaneService::sshMuxOptions(),
            [
                '-o', 'BatchMode=yes',
                '-o', 'ConnectTimeout=15',
                $sshTarget,
                $remote,
            ]
        ));
        $text = \trim((string)($result['output'] ?? ''));
        $json = \json_decode($text, true);
        if ((int)($result['exit'] ?? 1) !== 0 || !\is_array($json)) {
            return ['ok' => false, 'reason' => 'origin_generation_ssh_failed:' . \substr($text, 0, 160)];
        }
        $publish = $json['publish_state'] ?? null;
        $pointer = $json['theme_pointer'] ?? null;
        if (!\is_array($publish) || !\is_array($pointer)) {
            return ['ok' => false, 'reason' => 'origin_generation_payload_invalid'];
        }

        return [
            'ok' => true,
            'publish_state' => $publish,
            'theme_pointer' => $pointer,
        ];
    }

    /** @param array<string,mixed> $publishState */
    public function firstGenerationUid(array $publishState): string
    {
        $chains = $publishState['chains'] ?? null;
        if (!\is_array($chains)) {
            return '';
        }
        foreach ($chains as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $uid = \trim((string)(($row['active']['generation_uid'] ?? '')));
            if ($uid !== '') {
                return $uid;
            }
        }

        return '';
    }

    /** @param array<string,mixed> $data */
    private function writeJsonFile(string $path, array $data): bool
    {
        $dir = \dirname($path);
        if (!\is_dir($dir) && !@\mkdir($dir, 0700, true) && !\is_dir($dir)) {
            return false;
        }
        $encoded = \json_encode($data, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if (!\is_string($encoded) || $encoded === '') {
            return false;
        }
        $tmp = $path . '.tmp.' . \getmypid();
        if (\file_put_contents($tmp, $encoded . "\n", \LOCK_EX) === false || !\rename($tmp, $path)) {
            @\unlink($tmp);

            return false;
        }
        @\chmod($path, 0600);

        return \is_file($path);
    }

    /**
     * @param array<int,string> $argv
     * @return array{exit:int,output:string}
     */
    private function defaultRunner(array $argv): array
    {
        $cmd = '';
        foreach ($argv as $part) {
            $cmd .= ($cmd === '' ? '' : ' ') . \escapeshellarg($part);
        }
        $out = [];
        $exit = 0;
        \exec($cmd . ' 2>&1', $out, $exit);

        return ['exit' => $exit, 'output' => \implode("\n", $out)];
    }
}
