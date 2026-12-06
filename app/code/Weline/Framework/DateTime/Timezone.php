<?php

declare(strict_types=1);

namespace Weline\Framework\DateTime;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use Weline\Framework\Runtime\RequestContext;

/**
 * Website-local wall clock ↔ UTC SQL facade for schedule windows.
 *
 * Business modules MUST use this class for start/end / timed-activation paths.
 * Do not compare windows with process-local date()/strtotime().
 */
final class Timezone
{
    public const SQL_FORMAT = 'Y-m-d H:i:s';
    public const LOCAL_INPUT_FORMAT = 'Y-m-d\TH:i';
    public const FALLBACK_TIMEZONE = 'UTC';

    public static function resolveWebsiteTimezone(?string $explicit = null): string
    {
        // Website timezone is written into RequestContext by owning module (DetectWebsite).
        // Framework must not soft-pull website service FQCNs.
        $candidates = [
            trim((string)$explicit),
            trim(RequestContext::getWelineTimezone()),
            self::FALLBACK_TIMEZONE,
        ];

        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }
            try {
                new DateTimeZone($candidate);

                return $candidate;
            } catch (Throwable) {
                continue;
            }
        }

        return self::FALLBACK_TIMEZONE;
    }

    public static function localInputToUtcSql(string $input, ?string $timezone = null): ?string
    {
        $normalized = self::normalizeLocalInput($input);
        if ($normalized === null) {
            return null;
        }
        $tz = new DateTimeZone(self::resolveWebsiteTimezone($timezone));
        try {
            $local = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $normalized, $tz);
            if ($local === false) {
                return null;
            }
            $errors = DateTimeImmutable::getLastErrors();
            if (\is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
                return null;
            }

            return $local->setTimezone(new DateTimeZone('UTC'))->format(self::SQL_FORMAT);
        } catch (Throwable) {
            return null;
        }
    }

    public static function utcSqlToLocalInput(string $utcSql, ?string $timezone = null): string
    {
        $utc = self::parseUtcSql($utcSql);
        if ($utc === null) {
            return '';
        }
        $tz = new DateTimeZone(self::resolveWebsiteTimezone($timezone));

        return $utc->setTimezone($tz)->format(self::LOCAL_INPUT_FORMAT);
    }

    public static function utcSqlToLocalDisplay(
        string $utcSql,
        ?string $timezone = null,
        string $format = self::SQL_FORMAT,
    ): string {
        $utc = self::parseUtcSql($utcSql);
        if ($utc === null) {
            return '';
        }
        $tz = new DateTimeZone(self::resolveWebsiteTimezone($timezone));

        return $utc->setTimezone($tz)->format($format);
    }

    public static function utcNowSql(): string
    {
        return \gmdate(self::SQL_FORMAT);
    }

    /**
     * 解析框架进程时区（cron/CLI/Web 共用）。
     *
     * BUG-361 立法：php.ini 无 date.timezone 时 PHP 默认 UTC，cron 落账/求值
     * 会与世界时区错位 8h——w_weline_cron_task.run_date 实为 UTC 而与全库
     * CST 语境的 create_time 同表混轴（2026-12-04 实证 R230 翻案过程）。
     * 更糟糕的是 `0 2 * * *` 这类表达式在 UTC 轴上执行，「凌晨维护类」
     * 任务实际打在上午 10 点高峰，而用户配置 cron 表达式的语义参照系
     * 从来都是服务器当地时间。
     *
     * 优先级：
     *   1. env.php system.timezone 显式配置（多站/容器场景的最高意志）
     *   2. php.ini date.timezone（运维在 ini 层已表达）
     *   3. 操作系统时区（/etc/localtime 软链或 /etc/timezone）——用户语义参照系
     *   4. UTC 兜底（取不到任何信号时至少内部自洽）
     */
    public static function resolveProcessTimezone(): string
    {
        // 1. env.php 显式配置（此时可能尚未加载 Env，读文件直解，避免启动序依赖）
        $envTz = self::envConfiguredTimezone();
        if ($envTz !== null) {
            return $envTz;
        }
        // 2. php.ini 显式配置。注意：date.timezone 未配置时 PHP 内置回退值就是 'UTC'，
        // ini_get 无法区分「运维显式写 UTC」与「从未配置」——必须扫 ini 源文件确认
        // 该键真的被书写过，否则内置 UTC 会永远短路掉 OS 检测（2026-12-04 实证）。
        $iniTz = self::iniConfiguredTimezone();
        if ($iniTz !== null) {
            return $iniTz;
        }
        // 3. 操作系统时区
        $osTz = self::detectOsTimezone();
        if ($osTz !== null) {
            return $osTz;
        }

        return 'UTC';
    }

    /**
     * 应用进程时区：只在当前默认时区与解析结果不一致时设置（幂等）。
     * 返回最终生效的时区名。
     */
    public static function applyProcessTimezone(): string
    {
        $tz = self::resolveProcessTimezone();
        if (\date_default_timezone_get() !== $tz) {
            \date_default_timezone_set($tz);
        }

        return $tz;
    }

    private static function isValidTimezone(string $tz): bool
    {
        try {
            new DateTimeZone($tz);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 直读 env.php 的 timezone 键（启动早期 Env 尚未就绪，用轻量正则
     * 避免引入完整配置加载链）。格式容忍 'timezone' => 'Asia/Shanghai'。
     */
    private static function envConfiguredTimezone(): ?string
    {
        if (!\defined('BP')) {
            return null;
        }
        $envFile = \constant('BP') . 'app' . \DIRECTORY_SEPARATOR . 'etc' . \DIRECTORY_SEPARATOR . 'env.php';
        if (!\is_file($envFile)) {
            return null;
        }
        $source = (string)@\file_get_contents($envFile);
        if ($source === '') {
            return null;
        }
        if (\preg_match('/[\'"]timezone[\'"]\s*=>\s*[\'"]([A-Za-z_\/+-]{2,64})[\'"]/', $source, $m) === 1) {
            return self::isValidTimezone($m[1]) ? $m[1] : null;
        }

        return null;
    }

    /**
     * 扫描 php.ini 及 conf.d 确认 date.timezone 真的被书写过（行首无分号注释）。
     * ini_get 对未配置键返回内置回退 'UTC'，无法区分显式与默认，必须看源文件。
     */
    private static function iniConfiguredTimezone(): ?string
    {
        $candidates = [];
        $loaded = (string)\php_ini_loaded_file();
        if ($loaded !== '') {
            $candidates[] = $loaded;
        }
        $scanned = (string)\php_ini_scanned_files();
        if ($scanned !== '') {
            foreach (\explode(',', $scanned) as $file) {
                $file = trim($file);
                if ($file !== '') {
                    $candidates[] = $file;
                }
            }
        }
        foreach ($candidates as $file) {
            if (!\is_file($file)) {
                continue;
            }
            $source = (string)@\file_get_contents($file);
            if ($source === '') {
                continue;
            }
            // 行首（可含空白）date.timezone = X，分号注释行不匹配
            if (\preg_match('/^\s*date\.timezone\s*=\s*"?\'?([A-Za-z_\/+-]{2,64})"?\'?\s*$/m', $source, $m) === 1) {
                if (self::isValidTimezone($m[1])) {
                    return $m[1];
                }
            }
        }

        return null;
    }

    /**
     * 从 /etc/localtime 软链目标解析操作系统时区（Linux/macOS 通吃）。
     * 软链形如 /var/db/timezone/zoneinfo/Asia/Shanghai 或 /usr/share/zoneinfo/Asia/Shanghai。
     */
    private static function detectOsTimezone(): ?string
    {
        $link = '/etc/localtime';
        if (\is_link($link)) {
            $target = (string)@\readlink($link);
            $pos = \strpos($target, 'zoneinfo/');
            if ($pos !== false) {
                $tz = \substr($target, $pos + 9);
                if ($tz !== '' && self::isValidTimezone($tz)) {
                    return $tz;
                }
            }
        }
        // Linux systemd 无软链的发行版：/etc/timezone 纯文本
        if (\is_file('/etc/timezone')) {
            $tz = trim((string)@\file_get_contents('/etc/timezone'));
            if ($tz !== '' && self::isValidTimezone($tz)) {
                return $tz;
            }
        }

        return null;
    }

    public static function isWithinUtcWindow(
        ?string $startUtc,
        ?string $endUtc,
        ?string $nowUtc = null,
    ): bool {
        $now = trim((string)($nowUtc ?? self::utcNowSql()));
        if ($now === '' || self::parseUtcSql($now) === null) {
            return false;
        }
        $start = trim((string)$startUtc);
        $end = trim((string)$endUtc);
        if ($start !== '') {
            if (self::parseUtcSql($start) === null || $now < $start) {
                return false;
            }
        }
        if ($end !== '') {
            if (self::parseUtcSql($end) === null || $now > $end) {
                return false;
            }
        }

        return true;
    }

    public static function migrateNaiveLocalToUtcSql(string $naive, ?string $timezone = null): string
    {
        $converted = self::localInputToUtcSql($naive, $timezone);
        if ($converted !== null) {
            return $converted;
        }
        $trimmed = trim($naive);

        return $trimmed !== '' ? $trimmed : self::utcNowSql();
    }

    private static function normalizeLocalInput(string $input): ?string
    {
        $value = trim(str_replace('T', ' ', $input));
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1) {
            $value .= ' 00:00:00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D', $value) === 1) {
            $value .= ':00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private static function parseUtcSql(string $utcSql): ?DateTimeImmutable
    {
        $value = trim(str_replace('T', ' ', $utcSql));
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D', $value) === 1) {
            $value .= ':00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) !== 1) {
            return null;
        }
        try {
            $dt = DateTimeImmutable::createFromFormat(self::SQL_FORMAT, $value, new DateTimeZone('UTC'));
            if ($dt === false) {
                return null;
            }
            $errors = DateTimeImmutable::getLastErrors();
            if (\is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
                return null;
            }

            return $dt;
        } catch (Throwable) {
            return null;
        }
    }
}
