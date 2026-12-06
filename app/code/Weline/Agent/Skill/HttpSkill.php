<?php
declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;

/**
 * HTTP 请求技能
 *
 * 发送 HTTP 请求
 */
class HttpSkill implements SkillInterface
{
    /**
     * BUG-225（2026-12-01 R115 立法）：主机级连失熔断账——
     * session×host 为键。生产实证 session 2669 对同一主机（被防火墙丢弃的
     * 生产站）7 分钟 8 连 TLS EOF 死亡螺旋：连接层失败的确定性重试每次
     * 烧一次 LLM 迭代+5s timeout，30 迭代预算被一台死主机吃光。
     * 规则与 ShellSkill 命令指纹熔断（BUG-220）同构：
     * 第 2 次连失在错误正文注入熔断警告，第 3 次同主机请求直接拒绝执行；
     * 成功一次即清零放行 flaky 场景。worker 进程级静态账跨回合共享。
     *
     * @var array<string, array{fail:int}>
     */
    private static array $hostLedger = [];

    /** 熔断阈值：连续失败达到此次数后，下一次同主机请求拒绝执行 */
    private const HOST_FAIL_CIRCUIT = 2;

    /** 账本上界：防长寿命 worker 内存膨胀（条目极小，2000 约百 KB 级） */
    private const HOST_LEDGER_MAX = 2000;

    public function getCode(): string
    {
        return 'http.request';
    }

    public function getName(): string
    {
        return __('HTTP 请求');
    }

    public function getDescription(): string
    {
        return __('发送 HTTP 请求');
    }

    public function getCategory(): string
    {
        return 'api';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'url' => [
                    'type' => 'string',
                    'description' => __('请求 URL'),
                ],
                'method' => [
                    'type' => 'string',
                    'enum' => ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'OPTIONS'],
                    'default' => 'GET',
                    'description' => __('HTTP 方法'),
                ],
                'headers' => [
                    'type' => 'object',
                    'description' => __('请求头'),
                ],
                'body' => [
                    'type' => 'object',
                    'description' => __('请求体（JSON）'),
                ],
                'timeout' => [
                    'type' => 'integer',
                    'default' => 30,
                    'description' => __('超时时间（秒）'),
                ],
                'follow_redirects' => [
                    'type' => 'boolean',
                    'default' => true,
                    'description' => __('是否跟随重定向'),
                ],
                'max_body_chars' => [
                    'type' => 'integer',
                    'default' => 30000,
                    'description' => __('正文回灌最大字符数（HTML 页面建议保持默认防上下文爆炸；JSON 响应不截断）'),
                ],
                'format' => [
                    'type' => 'string',
                    'enum' => ['auto', 'text'],
                    'default' => 'auto',
                    'description' => __('正文形态：auto=原始返回（JSON 自动解析）；text=HTML 页面提取纯文本正文（剥离标签/script/style/导航噪音，阅读网页内容必选——比 raw 省 80% 上下文。搜索/调研结果的精读请搭配 web.search 导航清单使用）'),
                ],
            ],
            'required' => ['url'],
        ];
    }

    public function getPermissionRequired(): array
    {
        return ['http.request'];
    }

    public function execute(array $params, SkillContext $context): SkillResult
    {
        $url = $params['url'] ?? '';
        $method = strtoupper($params['method'] ?? 'GET');
        $headers = $params['headers'] ?? [];
        if (is_string($headers)) {
            $decoded = json_decode($headers, true);
            $headers = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($headers)) {
            $headers = [];
        }
        $body = $params['body'] ?? [];
        // 模型常把 timeout 传成字符串数字（2026-11-28 run#76 实测两次 TypeError）——宽容强转。
        // BUG-162（2026-11-30）：千年虫语义——模型把 timeout 当毫秒传（"30000" 意为
        // 30 秒，生产实证 timeout=30000 秒挂curl 28 超时链）。schema 明文是秒，
        // 但毫秒直觉根深蒂固：>600 的值按毫秒折算（30000→30），结果钳制 [5,300]。
        $timeout = (int)($params['timeout'] ?? 30);
        if ($timeout > 600) {
            $timeout = (int)round($timeout / 1000);
        }
        $timeout = max(5, min(300, $timeout));
        $followRedirects = (bool)($params['follow_redirects'] ?? true);
        // 正文回灌上限（2026-11-28 run#76 立法）：HTML 页面动辄 300-500KB，
        // 全文回灌会话让上下文窗口几轮内爆炸并触发压缩断链——截断到 30KB
        // 并明示截断点，模型需要更多可再抓或用 shell curl+grep 精确提取
        $maxBodyChars = max(1000, min(200000, (int)($params['max_body_chars'] ?? 30000)));

        if (empty($url)) {
            return SkillResult::error('URL is required');
        }

        // BUG-263（2026-12-02 R152 立法）：本地文件路径矫正信号——模型拿到 spills/
        // 项目资产等本地路径时本能喂给 http.request（语义直觉：「读这个地址」），
        // 裸「Invalid URL」零出路换拼法空转（生产实证 file:// 簇 3 例跨会话，
        // 最新 12-01 22:29 距修复不足 6h——活矿）。与 BUG-159/261 同族教学法：
        // 错误文案必须指明正确动作。
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        $looksLikeLocalPath = $scheme === 'file'
            || ($scheme === '' && (str_starts_with($url, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $url) === 1));
        if ($looksLikeLocalPath) {
            return SkillResult::error(
                'http.request 不能读取本地文件：' . mb_substr($url, 0, 200) . ' 是本地路径。'
                . '出路：用 filesystem.read 读取本地文件内容（支持 offset/limit 分段），'
                . '或用 filesystem.list 查看目录。http.request 仅支持 http:// 与 https:// 的远程 URL。'
            );
        }
        if ($scheme !== '' && $scheme !== 'http' && $scheme !== 'https') {
            return SkillResult::error(
                'http.request 不支持的协议 ' . $scheme . '://——仅支持 http:// 与 https://。'
                . '若是本地文件请用 filesystem.read；其他协议请改用 shell.execute 的 curl。'
            );
        }

        // URL 格式验证
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return SkillResult::error(
                "Invalid URL: {$url}——URL 必须以 http:// 或 https:// 开头且格式完整（含主机名）。"
                . '若是本地文件路径请改用 filesystem.read。'
            );
        }

        // BUG-225（2026-12-01 R115 立法）：主机级连失熔断——连接层失败
        // （TLS EOF/超时/拒绝：响应对象为 null 的那类）对同主机是确定性结局，
        // 无熔断则模型对死主机逐 URL 换花样连烧（session 2669 实证 7 分钟 8 连
        // TLS EOF 烧穿迭代）。键=session×host：同主机换路径不换指纹
        // （主机死了路径无关），换主机/换会话互不影响。成功一次即清零
        // （flaky 网络不误伤）。HTTP 响应到达（含 4xx/5xx）不算连接层失败——
        // 主机活着，语义问题归模型自己处理。
        $host = (string)parse_url($url, PHP_URL_HOST);
        // 熔断键含端口：同主机不同服务（生产站 443 vs 内部 API 8080）互不株连，
        // 未显式端口按 scheme 默认（https=443/http=80）归一
        $port = parse_url($url, PHP_URL_PORT);
        if ($port === null) {
            $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
            $port = $scheme === 'https' ? 443 : 80;
        }
        if ($host !== '') {
            $host = $host . ':' . $port;
        }
        $sessionId = 0;
        try {
            $sessionId = (int)$context->getSession()->getId();
        } catch (\Throwable) {
        }
        $fp = $sessionId . '|' . $host;
        $priorFailures = (int)(self::$hostLedger[$fp]['fail'] ?? 0);
        if ($host !== '' && $priorFailures >= self::HOST_FAIL_CIRCUIT) {
            return SkillResult::error(
                '主机熔断：' . $host . ' 在本会话已连续连接失败 ' . $priorFailures . ' 次（TLS中断/超时/拒绝类——'
                . '对该主机的网络路径当前不可用，可能是防火墙限流或站点故障）。'
                . '这是终局性拒绝：对该主机换 URL/换参数重试没有意义，只会白烧迭代预算。'
                . '请改用其他信息源完成任务，或直接向用户报告该主机当前不可达。'
                . '（熔断在有一次成功请求后自动解除）'
            );
        }

        try {
            $client = $this->getClient($timeout, $followRedirects);

            $options = [
                'headers' => $headers,
            ];

            if (in_array($method, ['POST', 'PUT', 'PATCH']) && !empty($body)) {
                $options['json'] = $body;
            }

            $response = $client->request($method, $url, $options);

            $statusCode = $response->getStatusCode();
            $rawBody = (string) $response->getBody();
            $responseHeaders = $response->getHeaders();

            // BUG-339（2026-12-03 R212 立法）：format=text 正文提取——
            // 网页阅读类调用（博客/资讯/搜索结果精读）回灌原始 HTML 时
            // 标签/script/style/导航噪音占 80%+ 体积，30KB 截断帽下有效
            // 正文只剩几段（sess2669 汉服博客调研实证）。提取模式剥离
            // 非内容元素只回可读文本，同帽下信息密度数倍提升。
            $format = strtolower(trim((string)($params['format'] ?? 'auto')));
            $contentType = strtolower(implode(' ', (array)($responseHeaders['Content-Type'] ?? $responseHeaders['content-type'] ?? [])));
            $extracted = false;
            if ($format === 'text' && str_contains($contentType . ' ' . substr($rawBody, 0, 200), 'html')) {
                $rawBody = $this->extractReadableText($rawBody);
                $extracted = true;
            }

            // 尝试解析 JSON
            $truncated = false;
            $originalBytes = strlen($rawBody);
            $responseBody = $rawBody;
            $parsedBody = $extracted ? null : json_decode($rawBody, true);
            if (!$extracted && json_last_error() === JSON_ERROR_NONE) {
                $responseBody = $parsedBody;
                // BUG-109（2026-11-30）：JSON 解析成功绝不等于体积安全——大 JSON 响应
                // （REST 列表/嵌套树）序列化后直通上下文，单条 tool 结果动辄数十万字符，
                // 回合内循环无钳制（钳制只在下一回合 build 的最近对豁免之外生效），
                // run#256 型烧穿的源头通道。按序列化尺寸超帽即截断原始文本替代。
                $serialized = json_encode($parsedBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (is_string($serialized) && strlen($serialized) > $maxBodyChars) {
                    $responseBody = mb_substr($rawBody, 0, $maxBodyChars);
                    $truncated = true;
                }
            } elseif ($originalBytes > $maxBodyChars) {
                $responseBody = mb_substr($rawBody, 0, $maxBodyChars);
                $truncated = true;
            }

            // BUG-225：响应到达=主机活着，连失账清零（含 4xx/5xx——语义层非连接层）
            if ($host !== '') {
                unset(self::$hostLedger[$fp]);
            }

            $result = [
                'url' => $url,
                'method' => $method,
                'status_code' => $statusCode,
                'headers' => $responseHeaders,
                'body' => $responseBody,
            ];
            if ($extracted) {
                $result['format'] = 'text';
            }
            if ($truncated) {
                $result['body_truncated'] = true;
                $result['body_original_bytes'] = $originalBytes;
                $result['body_note'] = '正文过大已截断至 ' . $maxBodyChars . ' 字符（原始 ' . $originalBytes . ' 字节）。需要完整内容请用 shell.execute 的 curl/python3 精确提取所需部分，或调大 max_body_chars。';
            }

            return SkillResult::success($result);

        } catch (RequestException $e) {
            $response = $e->getResponse();
            // BUG-225：响应对象存在=主机回了话（HTTP 错误），非连接层失败不计熔断账
            $warn = '';
            if ($response === null && $host !== '') {
                $warn = $this->recordHostFailure($fp);
            }
            return SkillResult::error(
                $warn . "HTTP request failed: {$e->getMessage()}",
                [
                    'url' => $url,
                    'method' => $method,
                    'status_code' => $response?->getStatusCode(),
                    'error' => $e->getMessage(),
                ]
            );
        } catch (\Throwable $e) {
            // BUG-225：裸 Throwable（ConnectException 非 RequestException 子类的边缘、
            // DNS/TLS 底层错误）全是连接层失败——计熔断账
            $warn = '';
            if ($host !== '') {
                $warn = $this->recordHostFailure($fp);
            }
            return SkillResult::error($warn . "Request failed: {$e->getMessage()}");
        }
    }

    public function isDangerous(): bool
    {
        return false;
    }

    public function requiresConfirmation(): bool
    {
        return false;
    }

    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * BUG-225 主机连失记账：返回熔断警告文案（第 2 次连失），否则空串。
     * 账本条目达上限整体清空——长尾一次性会话条目淘汰，热 session 重建成本可忽略。
     */
    private function recordHostFailure(string $fp): string
    {
        $count = (int)(self::$hostLedger[$fp]['fail'] ?? 0) + 1;
        self::$hostLedger[$fp] = ['fail' => $count];
        if (count(self::$hostLedger) > self::HOST_LEDGER_MAX) {
            self::$hostLedger = [$fp => ['fail' => $count]];
        }
        if ($count === self::HOST_FAIL_CIRCUIT) {
            return '[警告] 该主机在本会话已连续连接失败 ' . $count . ' 次——下一次对该主机的请求将被熔断禁止。'
                . '请勿再试：TLS中断/超时/拒绝类失败是网络路径问题，重试不会改变结局。换信息源或报告用户。' . "\n";
        }
        return '';
    }

    /**
     * BUG-339：HTML→可读纯文本提取。剥离 script/style/nav/footer/form/svg
     * 等非内容元素与全部标签，块级元素边界还原为换行，压缩空白。
     * 刻意不做 main/article 智能定位——正则级提取宁可保留侧栏噪音，
     * 也不冒 DOM 启发式误杀正文的风险（截断帽下尾部正文丢失更贵）。
     */
    private function extractReadableText(string $html): string
    {
        $text = preg_replace('/<(script|style|noscript|svg|form|iframe|select)\b[^>]*>.*?<\/\1>/is', '', $html) ?? $html;
        // 块级/结构元素边界 → 换行（在剥标签之前标记，否则段落全粘连）
        $text = preg_replace('/<\/(p|div|li|h[1-6]|tr|section|article|blockquote|pre|ul|ol|table|header|footer|nav)>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<(br|hr)\b[^>]*\/?>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<li\b[^>]*>/i', "\n- ", $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // 空白压缩：行内空白归一，3+ 连续换行压成 2（段落边界保留）
        $text = preg_replace('/[^\S\n]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
        // 行首修剪+空行碎片清理
        $lines = array_map('trim', explode("\n", $text));
        $lines = array_values(array_filter($lines, static fn(string $l): bool => $l !== ''));
        return implode("\n", $lines);
    }

    /**
     * 获取 HTTP 客户端——BUG-343：参数键控缓存。
     * 旧实现单例缓存首参固化：进程级首调用的 timeout/followRedirects
     * 劫持后续全部请求（模型显式传 timeout=5 的快速探活在首个 timeout=30
     * 调用后静默失效——schema 承诺与执行语义断裂，与 BUG-330 同族病灶）。
     * 键控缓存保留连接复用收益且参数语义诚实。
     *
     * @var array<string, Client>
     */
    private array $clients = [];

    private function getClient(int $timeout, bool $followRedirects): Client
    {
        $key = $timeout . '|' . ($followRedirects ? '1' : '0');
        if (!isset($this->clients[$key])) {
            if (count($this->clients) >= 8) {
                $this->clients = [];  // 组合爆炸防内存膨胀（极端幻觉参数循环）
            }
            $this->clients[$key] = new Client([
                'timeout' => $timeout,
                'allow_redirects' => $followRedirects,
                'verify' => true,
                'http_errors' => true,
            ]);
        }
        return $this->clients[$key];
    }
}
