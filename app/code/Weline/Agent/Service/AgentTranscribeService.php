<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Ai\Model\Provider\Account;
use Weline\Framework\Manager\ObjectManager;

/**
 * 端侧/浏览器语音转写兜底：浏览器 Web Speech API 不可达（Chrome 语音识别走
 * Google 服务，国内网络常报 network 错）时，前端 MediaRecorder 录音上传，
 * 由本服务经 OpenAI 兼容网关的 input_audio 多模态消息转写。
 *
 * 实测链路（2026-11-25）：
 * 1. 首选 OPS 本地 STT：POST 127.0.0.1:7899/api/stt（ffmpeg→PCM→mlx-whisper
 *    large-v3-turbo），免 API 费用、离线可用、中文实测准确。
 * 2. 兜底 OpenAI 兼容网关 input_audio 多模态：magpie(127.0.0.1:3425)
 *    /chat/completions content[].type=input_audio {data:base64, format}
 *    → Gemini 系原生音频理解。注意网关各音频路由随时可能失效
 *    （实测 infistar 欠费 / antigravity 地区限制 / agy-cli 授权失效 /
 *    trae-global token 过期），故仅作兜底且逐候选降级。
 */
class AgentTranscribeService
{
    /** 音频原始大小上限（base64 解码后），约 8MB ≈ 8 分钟 opus */
    private const MAX_AUDIO_BYTES = 8 * 1024 * 1024;
    /** OPS 本地 STT 端点（OPS 项目 server.py /api/stt，端口固定 7899） */
    private const LOCAL_STT_URL = 'http://127.0.0.1:7899/api/stt';
    /** 转写模型候选：按序尝试，首个成功即返回（路由组随时可能失效） */
    private const MODEL_CANDIDATES = [
        'infistar/gemini-4-argon',
        'infistar/gemini-4-carbon',
        'antigravity/gemini-3.1-flash-lite',
        'agy-cli/gemini-4-hydrogen',
    ];
    /** 网关返回的"成功但实为错误"文本特征（license/欠费/地区限制等），命中即视为该候选失败 */
    private const GATEWAY_JUNK_PATTERN = '/⚠|license|do not have a valid|insufficient|arrears|余额|欠费|not currently available|top up/i';
    private const TRANSCRIBE_PROMPT = '请把这段音频逐字转写成文字。只输出转写结果本身，不要任何解释、标点规范化或前后缀。';
    private const TIMEOUT_SEC = 60;
    private const LOCAL_TIMEOUT_SEC = 90;

    /**
     * @param string $audioBase64 base64 音频数据
     * @param string $format 音频格式：webm|mp4|m4a|ogg|wav|mp3
     * @return string 转写文本
     * @throws \RuntimeException 转写失败（含全部候选模型失败原因）
     */
    public function transcribe(string $audioBase64, string $format = 'webm'): string
    {
        $audioBase64 = trim($audioBase64);
        if ($audioBase64 === '' || $audioBase64 === 'data:') {
            throw new \RuntimeException('音频数据为空');
        }
        // 剥离 dataURL 前缀（前端 FileReader 可能带上）
        if (str_contains($audioBase64, ',')) {
            $audioBase64 = (string)substr($audioBase64, (int)strpos($audioBase64, ',') + 1);
        }
        $audioBase64 = str_replace(["\r", "\n", ' '], '', $audioBase64);
        $raw = base64_decode($audioBase64, true);
        if ($raw === false || $raw === '') {
            throw new \RuntimeException('音频 base64 解码失败');
        }
        if (strlen($raw) > self::MAX_AUDIO_BYTES) {
            throw new \RuntimeException('音频过大（上限 8MB），请录短一点');
        }

        $format = strtolower(trim($format));
        $format = in_array($format, ['webm', 'mp4', 'm4a', 'ogg', 'wav', 'mp3', 'mpeg'], true)
            ? ($format === 'm4a' ? 'mp4' : $format)
            : 'webm';

        // 首选：OPS 本地 mlx-whisper STT（免费用、离线、中文实测准确）
        $localErrors = [];
        try {
            $text = $this->transcribeViaLocalStt($raw);
            if ($text !== '') {
                return $text;
            }
            $localErrors[] = 'local:empty';
        } catch (\Throwable $e) {
            $localErrors[] = 'local:' . substr($e->getMessage(), 0, 120);
        }

        [$baseUrl, $apiKey] = $this->resolveGateway();
        $errors = $localErrors;
        foreach (self::MODEL_CANDIDATES as $model) {
            try {
                $text = $this->callGateway($baseUrl, $apiKey, $model, $audioBase64, $format);
                if ($text !== '' && !preg_match(self::GATEWAY_JUNK_PATTERN, $text)) {
                    return $text;
                }
                $errors[] = $model . ':junk-or-empty';
            } catch (\Throwable $e) {
                $errors[] = $model . ':' . substr($e->getMessage(), 0, 120);
            }
        }
        throw new \RuntimeException('语音转写失败：' . implode(' | ', $errors));
    }

    /**
     * OPS 本地 STT：POST 原始音频字节 → {ok, text}。
     * OPS server.py /api/stt 内部 ffmpeg 解 PCM + mlx-whisper-large-v3-turbo。
     */
    private function transcribeViaLocalStt(string $raw): string
    {
        $url = (string)(getenv('WELINE_AGENT_STT_URL') ?: self::LOCAL_STT_URL);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $raw,
            CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::LOCAL_TIMEOUT_SEC,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            throw new \RuntimeException('本地 STT 不可达：' . $err);
        }
        $data = json_decode((string)$resp, true);
        if (!is_array($data) || empty($data['ok'])) {
            $msg = is_array($data) ? (string)($data['error'] ?? '') : '';
            throw new \RuntimeException('本地 STT 失败 HTTP ' . $httpCode . ($msg !== '' ? ' ' . $msg : ''));
        }
        return trim((string)($data['text'] ?? ''));
    }

    /** @return array{0:string,1:string} [base_url, api_key] */
    private function resolveGateway(): array
    {
        try {
            $rows = (clone ObjectManager::getInstance(Account::class))
                ->reset()->clearQuery()
                ->where(Account::schema_fields_IS_ACTIVE, 1)
                ->limit(50)
                ->select()->fetchArray();
            $fallback = null;
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $code = (string)($row[Account::schema_fields_PROVIDER_CODE] ?? '');
                $base = rtrim((string)($row[Account::schema_fields_BASE_URL] ?? ''), '/');
                if ($base === '') {
                    continue;
                }
                $key = (string)($row[Account::schema_fields_API_KEY] ?? '');
                if ($code === 'magpie') {
                    return [$base, $key];
                }
                if ($fallback === null) {
                    $fallback = [$base, $key];
                }
            }
            if ($fallback !== null) {
                return $fallback;
            }
        } catch (\Throwable) {
        }
        // 兜底：magpie 本地网关默认地址
        return ['http://127.0.0.1:3425/v1', ''];
    }

    private function callGateway(string $baseUrl, string $apiKey, string $model, string $audioBase64, string $format): string
    {
        $url = rtrim($baseUrl, '/') . '/chat/completions';
        $payload = [
            'model' => $model,
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => self::TRANSCRIBE_PROMPT],
                    ['type' => 'input_audio', 'input_audio' => ['data' => $audioBase64, 'format' => $format]],
                ],
            ]],
            'max_tokens' => 1000,
            'temperature' => 0,
            'stream' => false,
        ];
        $headers = ['Content-Type: application/json'];
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT_SEC,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            throw new \RuntimeException('网关请求失败：' . $err);
        }
        $data = json_decode((string)$resp, true);
        if ($httpCode >= 400 || !is_array($data)) {
            $msg = is_array($data) ? (string)($data['error']['message'] ?? $data['message'] ?? '') : '';
            throw new \RuntimeException('HTTP ' . $httpCode . ($msg !== '' ? ' ' . $msg : ''));
        }
        $content = $data['choices'][0]['message']['content'] ?? '';
        // content 可能是数组（多模态分段）
        if (is_array($content)) {
            $content = implode('', array_map(static fn($p) => is_array($p) ? (string)($p['text'] ?? '') : (string)$p, $content));
        }
        return trim((string)$content);
    }
}
