<?php

declare(strict_types=1);

namespace Weline\Ai\Service;

/**
 * 本地回环供应商端口活性探针（BUG-333，2026-12-03 R208 立法；编号曾误用 BUG-331
 * 与定价残值案撞号，考古后改正）。
 *
 * 病灶：connection_status 是手动测试的年代快照（账户表 connection_test_time 全空
 * 实证——本地账户从未真测过，success 是种子默认值谎言）；workbuddy（127.0.0.1:8788）
 * 服务死亡后，通用助手/failover 链仍每回合先烧一跳 connect refused 再降级。
 *
 * 机制语义：
 * - 只管回环（127.0.0.1/localhost/::1）http(s) 端点——本地服务死活是确定性事实，
 *   TCP connect 0.8s 内判决；远端供应商（api.deepseek.com 等）网络抖动常态，
 *   TCP 探活误杀成本高，一律保守放行返回 true。
 * - 非 TCP scheme（fake 的 local://fake）天然不命中回环解析，不受影响。
 * - magpie 重启漂移端口场景：与 ConfigResolver::resolveMagpieLiveUrl 同口径——
 *   gateway.json 有活 addr 时以它为准（探活目标即运行时真实目标）。
 * - 结果文件缓存 var/ai_provider_liveness.json，TTL 120s——failover 链解析一轮
 *   扫多候选不重复 probe，死亡窗口最长 120s 自愈（服务重启后无需人工干预）。
 * - probe 失败（fsockopen 异常/超时）记 dead；读缓存失败一律视为 alive
 *   （与 ModelBreakerService 同源哲学：宁可用可能死的，不可用错误状态锁活口）。
 */
class ProviderLivenessProbe
{
    private const FILE = 'var/ai_provider_liveness.json';
    private const TTL = 120;
    private const CONNECT_TIMEOUT_MS = 800;

    /** @var array<string,bool>|null 进程内缓存 */
    private static ?array $runtimeCache = null;

    /**
     * 端点活性判定。非回环/不可解析一律 true（保守放行）。
     *
     * @param string $baseUrl     待探端点
     * @param string $providerKey 供应商码——仅 magpie 跟随 gateway.json 漂移
     *                            （漂移是该供应商私有语义：其它回环供应商如
     *                            workbuddy 8788 各自独立端口，绝不许被 magpie
     *                            的活端口张冠李戴判活——R208 实证首轮此缺陷
     *                            使死服务全数放行）
     */
    public function isAlive(string $baseUrl, string $providerKey = ''): bool
    {
        $endpoint = $this->normalizeLoopbackEndpoint($baseUrl, $providerKey);
        if ($endpoint === null) {
            return true;
        }
        $key = $endpoint['host'] . ':' . $endpoint['port'];
        if (self::$runtimeCache !== null && array_key_exists($key, self::$runtimeCache)) {
            return self::$runtimeCache[$key];
        }
        $file = $this->readFile();
        $entry = $file[$key] ?? null;
        if (is_array($entry) && (time() - (int)($entry['at'] ?? 0)) < self::TTL) {
            $alive = (bool)($entry['alive'] ?? true);
            self::$runtimeCache[$key] = $alive;
            return $alive;
        }
        $alive = $this->probe($endpoint['host'], $endpoint['port']);
        $file[$key] = ['alive' => $alive, 'at' => time()];
        $this->writeFile($file);
        self::$runtimeCache[$key] = $alive;
        return $alive;
    }

    /**
     * 解析回环 http(s) 端点；非回环/非 http 返回 null。
     * magpie 网关漂移：~/.config/magpie/gateway.json 活 addr 优先（与 ConfigResolver 同口径），
     * 仅当 providerKey=magpie 时启用。
     *
     * @return array{host:string,port:int}|null
     */
    private function normalizeLoopbackEndpoint(string $baseUrl, string $providerKey = ''): ?array
    {
        $baseUrl = trim($baseUrl);
        if ($baseUrl === '') {
            return null;
        }
        $parts = parse_url($baseUrl);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $host = strtolower((string)($parts['host'] ?? ''));
        if (!in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true)) {
            return null;
        }
        $port = (int)($parts['port'] ?? 0);
        if ($port <= 0) {
            $port = $scheme === 'https' ? 443 : 80;
        }

        // magpie 活端口重写同口径：gateway.json 的 addr 是运行时唯一事实源。
        // 仅 magpie 供应商跟随漂移——漂移语义供应商私有，绝不许外溢污染其它
        // 回环供应商（workbuddy 8788/ai_work 7864 等各自独立端口）的生死判决。
        if (strtolower(trim($providerKey)) === 'magpie') {
            try {
                $home = (string)(getenv('HOME') ?: '');
                if ($home !== '') {
                    $stateFile = $home . '/.config/magpie/gateway.json';
                    if (is_file($stateFile)) {
                        $state = json_decode((string)file_get_contents($stateFile), true);
                        $addr = trim((string)($state['addr'] ?? ''));
                        if (is_array($state) && $addr !== '' && str_contains($addr, ':')) {
                            [$ahost, $aport] = explode(':', $addr, 2);
                            $ahost = strtolower(trim($ahost));
                            $aport = (int)trim($aport);
                            if (in_array($ahost, ['127.0.0.1', 'localhost', '::1', '[::1]'], true) && $aport > 0) {
                                // 仅当原 URL 也是本机回环（上面已保证）时跟随漂移
                                $host = $ahost;
                                $port = $aport;
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                // 漂移解析失败保守用原端口
            }
        }

        return ['host' => $host, 'port' => $port];
    }

    private function probe(string $host, int $port): bool
    {
        try {
            $target = $host === '::1' || $host === '[::1]' ? '[::1]' : $host;
            $errno = 0;
            $errstr = '';
            $fp = @fsockopen($target, $port, $errno, $errstr, self::CONNECT_TIMEOUT_MS / 1000);
            if (is_resource($fp)) {
                fclose($fp);
                return true;
            }
            return false;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string,array{alive:bool,at:int}> */
    private function readFile(): array
    {
        try {
            $path = \BP . '/' . self::FILE;
            if (!is_file($path)) {
                return [];
            }
            $data = json_decode((string)file_get_contents($path), true);
            return is_array($data) ? $data : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string,mixed> $data */
    private function writeFile(array $data): void
    {
        try {
            $path = \BP . '/' . self::FILE;
            $tmp = $path . '.tmp';
            file_put_contents($tmp, (string)json_encode($data, JSON_UNESCAPED_SLASHES));
            rename($tmp, $path);
        } catch (\Throwable) {
        }
    }
}
