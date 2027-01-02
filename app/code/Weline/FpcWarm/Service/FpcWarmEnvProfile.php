<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

/**
 * 本地烘焙环境配置（var/fpc-warm/{site}.env.php）的读写。
 *
 * 结构与 app/etc/env.php 相同。WELINE_ENV_FILE 会整文件替换本机 env.php，
 * 因此除 db.master 与 website.url 外，还必须写入目标站静态发布契约
 * （theme_build_id / static_flat_urls / static_rand_version / system.deploy）。
 * 缺 system.deploy 时 Env 默认 dev，HTML 会输出 /Vendor/Module/view/statics 源码路径。
 * 主 env.php 绝不写。文件权限 0600，密码不进日志、不进 manifest。
 */
final class FpcWarmEnvProfile
{
    public function __construct(private readonly string $bp)
    {
    }

    public function path(string $siteKey): string
    {
        return $this->dir() . \DIRECTORY_SEPARATOR . $this->safeKey($siteKey) . '.env.php';
    }

    public function exists(string $siteKey): bool
    {
        return \is_file($this->path($siteKey));
    }

    /**
     * 线上自烘焙开关（默认关）。
     *
     * 烘焙是协助方的活：协助方（本机）把页面烤好推上来，线上只负责接收/激活。
     * 只有确实没有协助方时，才显式打开本开关让站点把自己当执行端。
     */
    public static function selfBakeEnabled(): bool
    {
        try {
            return (bool)\Weline\Framework\App\Env::get('fpc_warm.self_bake_enabled', false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 烘焙档案指向本机库 ⇒ 这是「站点给自己烘焙」的自协助档案。
     */
    public function isOwnTarget(string $siteKey): bool
    {
        $profile = $this->read($siteKey);
        if ($profile === null) {
            return false;
        }

        return self::matchesOwnDatabase((array)($profile['db'] ?? []));
    }

    /**
     * 目标库是否就是本机库（同库名 + 同主机/回环）。
     *
     * @param array<string,mixed> $db 目标库：{host|hostname, name|database}
     * @param array<string,mixed>|null $own 本机 db.master；空则现读 Env
     */
    public static function matchesOwnDatabase(array $db, ?array $own = null): bool
    {
        $own ??= self::ownDatabase();
        $targetName = \trim((string)($db['name'] ?? $db['database'] ?? ''));
        $ownName = \trim((string)($own['name'] ?? $own['database'] ?? ''));
        if ($targetName === '' || $ownName === '' || $targetName !== $ownName) {
            return false;
        }
        // 协助方用隧道时目标库也写成回环地址；库类型不同（本机 pgsql / 线上 mysql）
        // 就说明不是同一套库，不能判成自烘焙。
        $targetType = \strtolower(\trim((string)($db['type'] ?? '')));
        $ownType = \strtolower(\trim((string)($own['type'] ?? '')));
        if ($targetType !== '' && $ownType !== '' && $targetType !== $ownType) {
            return false;
        }
        $targetHost = \strtolower(\trim((string)($db['host'] ?? $db['hostname'] ?? '')));
        $ownHost = \strtolower(\trim((string)($own['host'] ?? $own['hostname'] ?? '')));
        $loopback = ['127.0.0.1', 'localhost', '::1'];

        return $targetHost === $ownHost
            || \in_array($targetHost, $loopback, true)
            || \in_array($ownHost, $loopback, true);
    }

    /** @return array<string,mixed> 本机 db.master */
    private static function ownDatabase(): array
    {
        try {
            $config = \Weline\Framework\App\Env::getInstance()->getDbConfig();
        } catch (\Throwable) {
            return [];
        }

        return (array)($config['master'] ?? []);
    }

    /**
     * @param array{host:string,origin:string,database:array{host:string,port:int,name:string,user:string,password:string,type?:string,prefix?:string},theme_build_id?:string,static_flat_urls?:bool,static_rand_version?:bool,system_env?:string,system_deploy?:string} $target
     */
    public function write(string $siteKey, array $target): bool
    {
        $path = $this->path($siteKey);
        $dir = \dirname($path);
        if (!\is_dir($dir) && !@\mkdir($dir, 0700, true) && !\is_dir($dir)) {
            return false;
        }

        $dbType = \strtolower(\trim((string)($target['database']['type'] ?? ''))) ?: 'pgsql';
        if (!\in_array($dbType, ['pgsql', 'mysql', 'sqlite'], true)) {
            $dbType = 'pgsql';
        }
        $config = [
            'db' => [
                'default' => $dbType,
                'master' => [
                    'type' => $dbType,
                    'hostname' => $target['database']['host'],
                    'hostport' => (string)$target['database']['port'],
                    'database' => $target['database']['name'],
                    'username' => $target['database']['user'],
                    'password' => $target['database']['password'],
                    'prefix' => \trim((string)($target['database']['prefix'] ?? '')) !== ''
                        ? (string)$target['database']['prefix']
                        : 'w_',
                    'charset' => 'utf8',
                    'collate' => 'utf8_general_ci',
                    'persistent' => false,
                ],
                'slaves' => [],
            ],
            'website' => [
                'url' => $target['origin'],
            ],
            'fpc_warm' => [
                'host' => $target['host'],
                'origin' => $target['origin'],
                'theme_build_id' => \trim((string)($target['theme_build_id'] ?? '')),
            ],
            'dev' => [
                'static_flat_urls' => !empty($target['static_flat_urls']),
                'static_rand_version' => !empty($target['static_rand_version']),
            ],
            'system' => [
                'env' => \trim((string)($target['system_env'] ?? '')) !== ''
                    ? \trim((string)$target['system_env'])
                    : 'prod',
                'deploy' => \trim((string)($target['system_deploy'] ?? '')) !== ''
                    ? \trim((string)$target['system_deploy'])
                    : 'prod',
            ],
        ];
        if (\trim((string)($target['theme_build_id'] ?? '')) === ''
            || !\array_key_exists('static_flat_urls', $target)
        ) {
            unset($config['dev'], $config['system']);
            $config['fpc_warm']['theme_build_id'] = \trim((string)($target['theme_build_id'] ?? ''));
        }

        $export = "<?php\n\ndeclare(strict_types=1);\n\n// Generated by Weline_FpcWarm. Do not edit by hand.\nreturn "
            . \var_export($config, true) . ";\n";
        $tmp = $path . '.tmp.' . \getmypid();
        if (@\file_put_contents($tmp, $export, \LOCK_EX) === false) {
            return false;
        }
        @\chmod($tmp, 0600);
        if (!@\rename($tmp, $path)) {
            @\unlink($tmp);

            return false;
        }
        @\chmod($path, 0600);

        return true;
    }

    /**
     * @return array{host:string,origin:string,db:array<string,mixed>}|null
     */
    public function read(string $siteKey): ?array
    {
        $path = $this->path($siteKey);
        if (!\is_file($path)) {
            return null;
        }
        try {
            $config = include $path;
        } catch (\Throwable) {
            return null;
        }
        if (!\is_array($config)) {
            return null;
        }

        return [
            'host' => (string)($config['fpc_warm']['host'] ?? ''),
            'origin' => (string)($config['fpc_warm']['origin'] ?? ($config['website']['url'] ?? '')),
            'db' => (array)($config['db']['master'] ?? []),
            'theme_build_id' => (string)($config['fpc_warm']['theme_build_id'] ?? ''),
            'static_flat_urls' => (bool)($config['dev']['static_flat_urls'] ?? false),
            'static_rand_version' => (bool)($config['dev']['static_rand_version'] ?? false),
            'system_env' => (string)($config['system']['env'] ?? ''),
            'system_deploy' => (string)($config['system']['deploy'] ?? ''),
            'has_static_contract' => isset($config['dev']) && \is_array($config['dev'])
                && \array_key_exists('static_flat_urls', $config['dev'])
                && \trim((string)($config['fpc_warm']['theme_build_id'] ?? '')) !== ''
                && \trim((string)($config['system']['deploy'] ?? '')) !== '',
        ];
    }

    /**
     * 把目标站静态发布契约写进已有烘焙档案（含进行中的 warm clone 档案）。
     *
     * @param array{theme_build_id:string,static_flat_urls:bool,static_rand_version?:bool,system_env?:string,system_deploy?:string} $contract
     */
    public function applyBakeContract(string $siteKey, array $contract): bool
    {
        $themeBuildId = \trim((string)($contract['theme_build_id'] ?? ''));
        if ($themeBuildId === '' || !\array_key_exists('static_flat_urls', $contract)) {
            return false;
        }
        foreach ([$this->path($siteKey), $this->warmClonePath($siteKey)] as $path) {
            if (!\is_file($path)) {
                continue;
            }
            $config = include $path;
            if (!\is_array($config)) {
                return false;
            }
            $config['fpc_warm'] = \is_array($config['fpc_warm'] ?? null) ? $config['fpc_warm'] : [];
            $config['fpc_warm']['theme_build_id'] = $themeBuildId;
            $config['dev'] = \is_array($config['dev'] ?? null) ? $config['dev'] : [];
            $config['dev']['static_flat_urls'] = !empty($contract['static_flat_urls']);
            $config['dev']['static_rand_version'] = !empty($contract['static_rand_version']);
            $config['system'] = \is_array($config['system'] ?? null) ? $config['system'] : [];
            $config['system']['env'] = \trim((string)($contract['system_env'] ?? '')) !== ''
                ? \trim((string)$contract['system_env'])
                : 'prod';
            $config['system']['deploy'] = \trim((string)($contract['system_deploy'] ?? '')) !== ''
                ? \trim((string)$contract['system_deploy'])
                : 'prod';
            $export = "<?php\n\ndeclare(strict_types=1);\n\n// Generated by Weline_FpcWarm. Do not edit by hand.\nreturn "
                . \var_export($config, true) . ";\n";
            $tmp = $path . '.tmp.' . \getmypid();
            if (\file_put_contents($tmp, $export, \LOCK_EX) === false || !\chmod($tmp, 0600) || !\rename($tmp, $path)) {
                @\unlink($tmp);

                return false;
            }
            @\chmod($path, 0600);
        }

        return \is_file($this->path($siteKey));
    }

    public function delete(string $siteKey): bool
    {
        $path = $this->path($siteKey);

        return \is_file($path) ? @\unlink($path) : true;
    }

    /** 单次预热临时库的烘焙环境（与站点档案同结构，只换库名）。 */
    public function warmClonePath(string $siteKey): string
    {
        return $this->dir() . \DIRECTORY_SEPARATOR . $this->safeKey($siteKey) . '.warm.env.php';
    }

    public function writeWarmClone(string $siteKey, string $database): void
    {
        $path = $this->path($siteKey);
        $config = \is_file($path) ? include $path : null;
        if (!\is_array($config) || !\is_array($config['db']['master'] ?? null)) {
            throw new \RuntimeException('fpc_warm_env_profile_unreadable: ' . $siteKey);
        }
        $config['db']['master']['database'] = $database;
        $export = "<?php\n\ndeclare(strict_types=1);\n\n// Generated by Weline_FpcWarm for one warm run. Removed when the run ends.\nreturn "
            . \var_export($config, true) . ";\n";
        $target = $this->warmClonePath($siteKey);
        $tmp = $target . '.tmp.' . \getmypid();
        if (\file_put_contents($tmp, $export, \LOCK_EX) === false || !\chmod($tmp, 0600) || !\rename($tmp, $target)) {
            throw new \RuntimeException('fpc_warm_env_clone_write_failed: ' . $target);
        }
    }

    public function deleteWarmClone(string $siteKey): void
    {
        $path = $this->warmClonePath($siteKey);
        if (\is_file($path) && !\unlink($path)) {
            throw new \RuntimeException('fpc_warm_env_clone_delete_failed: ' . $path);
        }
    }

    private function dir(): string
    {
        return \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm';
    }

    private function safeKey(string $siteKey): string
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($siteKey));

        return $safe === '' ? 'default' : $safe;
    }
}
