<?php
declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 作者：Admin
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 * 日期：2025/10/09
 */

namespace Weline\Ai\Service\Provider;

use Weline\Ai\Exception\AiTransportException;
use Weline\Ai\Model\AiModel;
use Weline\Ai\Helper\ErrorMessageHelper;
use Weline\Ai\Service\Agent\AgentGovernance;
use Weline\Framework\App\Env;
use Weline\Framework\App\Exception;
use Weline\Framework\Http\Sse\SseContext;

/**
 * OpenAI API提供者
 * 
 * 功能：
 * - 调用OpenAI API生成内容
 * - 支持流式响应
 * - 支持代理配置
 * - 错误处理和重试机制
 * - Token使用量统计
 */
class OpenAiProvider implements ProviderInterface, ImageGenerationProviderInterface, ModelListingProviderInterface, ProviderConnectionTestInterface
{
    use ModelListingProviderTrait;
    use ProviderConnectionTestTrait;

    /**
     * 最大重试次数
     */
    private const MAX_RETRIES = 3;

    /**
     * 重试延迟（秒）
     */
    private const RETRY_DELAY = 1;

    /**
     * 构造函数
     */
    public function __construct()
    {
        // 无参数构造函数，用于依赖注入兼容性
    }

    /**
     * 调用OpenAI API
     * 
     * @param AiModel $model
     * @param string $prompt
     * @param array $params
     * @return array
     * @throws Exception
     */
    public function generate(AiModel $model, string $prompt, array $params = []): array
    {
        $config = $model->getConfig();
        
        // 调试日志
        Env::log('ai_provider_debug.log', sprintf(
            '[OpenAiProvider::generate] model->getConfig() api_key=%s',
            isset($config['api_key']) ? (empty($config['api_key']) ? '(empty)' : '...' . substr($config['api_key'], -4)) : '(not set)'
        ), 'DEBUG');
        
        // 合并provider_config（优先）
        $providerConfig = $model->getData('provider_config');
        if (!empty($providerConfig)) {
            $providerData = is_string($providerConfig) ? json_decode($providerConfig, true) : $providerConfig;
            Env::log('ai_provider_debug.log', sprintf(
                '[OpenAiProvider::generate] provider_config api_key=%s',
                isset($providerData['api_key']) ? (empty($providerData['api_key']) ? '(empty)' : '...' . substr($providerData['api_key'], -4)) : '(not set)'
            ), 'DEBUG');
            if (is_array($providerData)) {
                foreach ($providerData as $k => $v) {
                    if ($v !== '' && $v !== null) {
                        $config[$k] = $v;
                    }
                }
            }
        }
        
        Env::log('ai_provider_debug.log', sprintf(
            '[OpenAiProvider::generate] final config api_key=%s',
            isset($config['api_key']) ? (empty($config['api_key']) ? '(empty)' : '...' . substr($config['api_key'], -4)) : '(not set)'
        ), 'DEBUG');
        
        $apiKey = $this->resolveApiKeyForRequest($config, $model);
        
        if ($apiKey === '') {
            throw new Exception(ErrorMessageHelper::getMissingApiKeyMessage());
        }

        $messages = $this->buildMessages($prompt, $params);
        $timeout = ProviderTimeoutPolicy::resolveRequestTimeout($params, $config);
        $lowSpeedTime = ProviderTimeoutPolicy::resolveRequestLowSpeedTime($params, $timeout);
        $connectTimeout = ProviderTimeoutPolicy::resolveConnectTimeout($params, $timeout);
        $this->applyExecutionTimeLimit($timeout);
        $requestData = [
            'model' => $config['model'] ?? $model->getModelCode(),
            'messages' => $messages,
            'temperature' => (float)($params['temperature'] ?? $config['temperature'] ?? 0.7),
            'max_tokens' => $this->capMaxTokens($model, $config, $params),
            'top_p' => (float)($params['top_p'] ?? $config['top_p'] ?? 1.0),
            'frequency_penalty' => (float)($params['frequency_penalty'] ?? $config['frequency_penalty'] ?? 0.0),
            'presence_penalty' => (float)($params['presence_penalty'] ?? $config['presence_penalty'] ?? 0.0),
            'stream' => false,
        ];

        // 智能体模式：添加 tools（function calling）
        if (!empty($params['tools']) && is_array($params['tools'])) {
            $requestData['tools'] = $this->convertToolsToOpenAiFormat($params['tools']);
            $requestData['tool_choice'] = $params['tool_choice'] ?? 'auto';
        }

        // JSON 模式（业界标准）：强制模型只输出合法 JSON，降低解析失败率
        $responseFormat = $this->resolveChatResponseFormat($model, $params, $config);
        if ($responseFormat !== null) {
            $requestData['response_format'] = $responseFormat;
        }
        $this->applyThinkingControls($requestData, $params);

        // 优先使用base_url，如果没有则使用api_url，最后使用默认值
        $apiUrl = $config['base_url'] ?? $config['api_url'] ?? 'https://api.openai.com/v1';
        if (!str_ends_with($apiUrl, '/chat/completions')) {
            $apiUrl = rtrim($apiUrl, '/') . '/chat/completions';
        }
        
        // 确保proxyInfo是数组（可能存储为 JSON 字符串）
        $proxyInfo = $model->getProxyInfo();
        if (is_string($proxyInfo) && !empty($proxyInfo)) {
            $proxyInfo = json_decode($proxyInfo, true) ?: [];
        }
        if (!is_array($proxyInfo)) {
            $proxyInfo = [];
        }
        
        $response = $this->callApiWithRetry(
            $apiUrl,
            $apiKey,
            $requestData,
            $proxyInfo,
            $timeout,
            $lowSpeedTime,
            $connectTimeout
        );

        // 提取 tool_calls（智能体模式）
        $toolCalls = $this->extractToolCalls($response);
        $finishReason = (string)($response['choices'][0]['finish_reason'] ?? '');

        $message = $response['choices'][0]['message'] ?? [];
        $content = (string)($message['content'] ?? '');
        $reasoningContent = (string)($message['reasoning_content'] ?? '');
        $content = $this->resolveStructuredReasoningJsonFallback(
            $params,
            $content,
            $reasoningContent,
        );
        $content = $this->resolveEmptyContentFromReasoningFallback(
            $params,
            $content,
            $reasoningContent,
            $finishReason,
        );
        // 上游真实 usage 明细透传（BUG-145）：prompt_tokens_details.cached_tokens
        // 是 prefix-cache 命中量（magpie 网关实测回报），成本经济学审计的唯一真实来源；
        // 丢失则记账层只能回退启发式估算，缓存命中经济学永远不可见。
        $usageDetails = [];
        foreach (['prompt_tokens_details', 'completion_tokens_details'] as $detailKey) {
            if (is_array($response['usage'][$detailKey] ?? null)) {
                $usageDetails[$detailKey] = $response['usage'][$detailKey];
            }
        }
        $result = [
            'content' => $content,
            'usage' => array_merge([
                'prompt_tokens' => $response['usage']['prompt_tokens'] ?? 0,
                'completion_tokens' => $response['usage']['completion_tokens'] ?? 0,
                'total_tokens' => $response['usage']['total_tokens'] ?? 0,
            ], $usageDetails),
            'model' => $response['model'] ?? '',
            'finish_reason' => $finishReason,
        ];

        // 捕获推理/思考链内容（DeepSeek reasoning_content 等）
        if ($reasoningContent !== '') {
            $result['reasoning_content'] = $reasoningContent;
        }

        // 如果有 tool_calls，附加到结果中
        if (!empty($toolCalls)) {
            $result['tool_calls'] = $toolCalls;
            // 保留原始 message 用于构建后续消息（agent 需要完整的 assistant message）
            $result['assistant_message'] = $message;
        }

        return $result;
    }

    /**
     * @return array<string,mixed>
     * @throws Exception
     */
    public function generateImage(AiModel $model, string $prompt, array $params = []): array
    {
        $config = $model->getConfig();
        $providerConfig = $model->getData('provider_config');
        if (!empty($providerConfig)) {
            $providerData = is_string($providerConfig) ? json_decode($providerConfig, true) : $providerConfig;
            if (is_array($providerData)) {
                foreach ($providerData as $key => $value) {
                    if ($value !== '' && $value !== null) {
                        $config[$key] = $value;
                    }
                }
            }
        }
        if (is_array($params['resolved_config'] ?? null)) {
            $config = array_merge($config, $params['resolved_config']);
        }

        $apiKey = $this->getApiKey($config);
        if (empty($apiKey)) {
            throw new Exception(__('API key is required for image generation.'));
        }

        $proxyInfo = $model->getProxyInfo();
        if (is_string($proxyInfo) && !empty($proxyInfo)) {
            $proxyInfo = json_decode($proxyInfo, true) ?: [];
        }
        if (!is_array($proxyInfo)) {
            $proxyInfo = [];
        }
        if ($proxyInfo === [] && is_array($config['proxy'] ?? null)) {
            $proxyInfo = $config['proxy'];
        }

        $requestData = $this->buildImageGenerationRequest($model, $prompt, $params, $config);
        $timeout = ProviderTimeoutPolicy::resolveImageGenerationTimeout($params, $config);
        $lowSpeedTime = ProviderTimeoutPolicy::resolveRequestLowSpeedTime($params, $timeout);
        $this->applyExecutionTimeLimit($timeout);
        $requestUrl = $this->resolveImageGenerationUrl($config);
        $response = $this->callApiWithRetry(
            $requestUrl,
            $apiKey,
            $requestData,
            $proxyInfo,
            $timeout,
            $lowSpeedTime
        );

        return ImageGenerationResponseNormalizer::fromOpenAiImageResponse(
            $response,
            (string)$requestData['model'],
            $requestData,
            $requestUrl
        );
    }

    /**
     * 流式生成并返回完整结构化响应（含 tool_calls）
     * 
     * 用于智能体模式：使用流式传输保持连接活跃，同时通过回调实时推送
     * reasoning_content 和 content，最终返回与 generate() 相同格式的结果。
     * 
     * @param AiModel $model
     * @param string $prompt
     * @param array $params 额外参数，支持：
     *   - messages: 消息数组
     *   - tools: 工具定义
     *   - on_reasoning: callable(string $chunk) 推理内容回调
     *   - on_content: callable(string $chunk) 正文内容回调
     *   - on_heartbeat: callable() 心跳回调（每收到数据就触发）
     * @return array 与 generate() 相同格式：content, reasoning_content, tool_calls, finish_reason, usage, assistant_message
     * @throws Exception
     */
    public function generateStreamFull(AiModel $model, string $prompt, array $params = []): array
    {
        $config = $model->getConfig();

        // 调试日志
        Env::log('ai_provider_debug.log', sprintf(
            '[OpenAiProvider::generateStreamFull] objId=%d, model->getConfig() api_key=%s',
            spl_object_id($model),
            isset($config['api_key']) ? (empty($config['api_key']) ? '(empty)' : '...' . substr($config['api_key'], -4)) : '(not set)'
        ), 'DEBUG');

        // 合并 provider_config
        $providerConfig = $model->getData('provider_config');
        if (!empty($providerConfig)) {
            $providerData = is_string($providerConfig) ? json_decode($providerConfig, true) : $providerConfig;
            Env::log('ai_provider_debug.log', sprintf(
                '[OpenAiProvider::generateStreamFull] provider_config api_key=%s',
                isset($providerData['api_key']) ? (empty($providerData['api_key']) ? '(empty)' : '...' . substr($providerData['api_key'], -4)) : '(not set)'
            ), 'DEBUG');
            if (is_array($providerData)) {
                foreach ($providerData as $k => $v) {
                    if ($v !== '' && $v !== null) {
                        $config[$k] = $v;
                    }
                }
            }
        }

        Env::log('ai_provider_debug.log', sprintf(
            '[OpenAiProvider::generateStreamFull] final config api_key=%s',
            isset($config['api_key']) ? (empty($config['api_key']) ? '(empty)' : '...' . substr($config['api_key'], -4)) : '(not set)'
        ), 'DEBUG');

        $apiKey = $this->resolveApiKeyForRequest($config, $model);
        if ($apiKey === '') {
            throw new Exception(ErrorMessageHelper::getMissingApiKeyMessage());
        }

        $messages = $this->buildMessages($prompt, $params);
        $timeout = ProviderTimeoutPolicy::resolveStreamTimeout($params, $config);
        $streamLowSpeedTime = ProviderTimeoutPolicy::resolveStreamLowSpeedTime($params, $timeout);
        $this->applyExecutionTimeLimit($timeout);

        $requestData = [
            'model' => $config['model'] ?? $model->getModelCode(),
            'messages' => $messages,
            'temperature' => (float)($params['temperature'] ?? $config['temperature'] ?? 0.7),
            'max_tokens' => $this->capMaxTokens($model, $config, $params),
            'stream' => true,
        ];

        // 真实用量记账（2026-11-28 run#77 立法）：tool_calls 回合一轮 content/reasoning
        // 必空（正文在 arguments），estimateTokens 兜底恒出 completion_tokens=0——
        // run#77 全部流式 grok 调用 out=0，成本与产线吞吐分析全失真。
        // magpie 网关实测（裸探 grok/grok-4.7）支持 include_usage 且回真实
        // usage chunk；不支持的上游忽略该字段无副作用（OpenAI 兼容层规范行为）。
        // 显式 stream_include_usage=false 可关。
        if (($params['stream_include_usage'] ?? true) !== false) {
            $requestData['stream_options'] = ['include_usage' => true];
        }

        // 智能体模式：添加 tools
        if (!empty($params['tools']) && is_array($params['tools'])) {
            $requestData['tools'] = $this->convertToolsToOpenAiFormat($params['tools']);
            $requestData['tool_choice'] = $params['tool_choice'] ?? 'auto';
        }

        // JSON 模式（业界标准）：强制模型只输出合法 JSON
        $responseFormat = $this->resolveChatResponseFormat($model, $params, $config);
        if ($responseFormat !== null) {
            $requestData['response_format'] = $responseFormat;
        }
        $this->applyThinkingControls($requestData, $params);

        $apiUrl = $config['base_url'] ?? $config['api_url'] ?? 'https://api.openai.com/v1';
        if (!str_ends_with($apiUrl, '/chat/completions')) {
            $apiUrl = rtrim($apiUrl, '/') . '/chat/completions';
        }

        $proxyInfo = $model->getProxyInfo();
        if (is_string($proxyInfo) && !empty($proxyInfo)) {
            $proxyInfo = json_decode($proxyInfo, true) ?: [];
        }
        if (!is_array($proxyInfo)) {
            $proxyInfo = [];
        }

        // 回调
        $onReasoning = $params['on_reasoning'] ?? null;
        $onContent = $params['on_content'] ?? null;
        $onHeartbeat = $params['on_heartbeat'] ?? null;
        $onWaiting = $params['on_waiting'] ?? null;

        // 累积器
        $fullContent = '';
        $fullReasoning = '';
        $toolCallsAccum = []; // index => ['id'=>..., 'name'=>..., 'arguments'=>'']
        $finishReason = '';
        $modelName = '';
        $realUsage = null; // include_usage chunk 的真实用量（优先于估算兜底）

        $ch = $this->initCurl($apiUrl, $apiKey, $requestData, $proxyInfo, $timeout, $streamLowSpeedTime);

        $rawResponseBuffer = '';
        $hasValidChunk = false;
        $sseLineBuffer = '';
        $startTime = microtime(true);
        $lastProgressNotify = $startTime;
        $progressInterval = 5; // 每 5 秒发送一次等待状态

        // 进度回调：在 AI 未返回数据时周期性触发，保持 SSE 活跃并显示等待状态
        if ($onWaiting || $onHeartbeat) {
            curl_setopt($ch, CURLOPT_NOPROGRESS, false);
            curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function ($curl, $dlTotal, $dlNow, $ulTotal, $ulNow) use (
                $onWaiting, $onHeartbeat, &$hasValidChunk, $startTime, &$lastProgressNotify, $progressInterval
            ) {
                $now = microtime(true);
                $sinceLast = $now - $lastProgressNotify;

                // AI 还没有返回有效数据时，每隔 $progressInterval 秒发送等待通知
                if (!$hasValidChunk && $sinceLast >= $progressInterval) {
                    $elapsed = (int)($now - $startTime);
                    if ($onWaiting) {
                        $onWaiting($elapsed);
                    }
                    if ($onHeartbeat) {
                        $onHeartbeat();
                    }
                    $lastProgressNotify = $now;
                }
                // AI 已有数据流时，降频发送心跳（每 15 秒）
                elseif ($hasValidChunk && $onHeartbeat && $sinceLast >= 15) {
                    $onHeartbeat();
                    $lastProgressNotify = $now;
                }

                return 0; // 返回 0 继续传输
            });
        }

        $consumeStreamChunk = function (string $data) use (
            &$fullContent, &$fullReasoning, &$toolCallsAccum, &$finishReason, &$modelName,
            &$rawResponseBuffer, &$hasValidChunk, &$sseLineBuffer, $startTime, $timeout,
            $onReasoning, $onContent, $onHeartbeat, &$realUsage
        ): void {
            if (strlen($rawResponseBuffer) < 4096) {
                $rawResponseBuffer .= $data;
            }

            // 心跳：收到任何数据都触发
            if ($onHeartbeat) {
                $onHeartbeat();
            }

            $sseLineBuffer .= $data;
            $lines = \preg_split('/\r\n|\n|\r/', $sseLineBuffer) ?: [];
            $sseLineBuffer = (string)\array_pop($lines);
            foreach ($lines as $line) {
                $line = trim($line);
                if (empty($line) || !str_starts_with($line, 'data: ')) {
                    continue;
                }
                $jsonData = substr($line, 6);
                if ($jsonData === '[DONE]') {
                    continue;
                }

                $chunk = json_decode($jsonData, true);
                if (!is_array($chunk)) {
                    continue;
                }

                $hasValidChunk = true;
                $delta = $chunk['choices'][0]['delta'] ?? [];
                $choiceFinish = $chunk['choices'][0]['finish_reason'] ?? null;
                if ($choiceFinish) {
                    $finishReason = $choiceFinish;
                }
                if (!empty($chunk['model'])) {
                    $modelName = $chunk['model'];
                }
                // include_usage chunk：OpenAI 兼容层在收尾 chunk 带完整 usage（choices 空）
                if (!empty($chunk['usage']) && is_array($chunk['usage'])
                    && (int)($chunk['usage']['completion_tokens'] ?? 0) + (int)($chunk['usage']['prompt_tokens'] ?? 0) > 0) {
                    $realUsage = $chunk['usage'];
                }

                // 推理/思考内容：兼容 reasoning_content（OpenAI o系/DeepSeek）、
                // reasoning（magpie/OpenRouter 系）与 reasoning_details[].text
                $reasoningPiece = '';
                if (!empty($delta['reasoning_content']) && is_string($delta['reasoning_content'])) {
                    $reasoningPiece = $delta['reasoning_content'];
                } elseif (!empty($delta['reasoning']) && is_string($delta['reasoning'])) {
                    $reasoningPiece = $delta['reasoning'];
                } elseif (!empty($delta['reasoning_details']) && is_array($delta['reasoning_details'])) {
                    foreach ($delta['reasoning_details'] as $rd) {
                        if (is_array($rd) && isset($rd['text']) && is_string($rd['text'])) {
                            $reasoningPiece .= $rd['text'];
                        }
                    }
                }
                if ($reasoningPiece !== '') {
                    $fullReasoning .= $reasoningPiece;
                    if ($onReasoning) {
                        $onReasoning($reasoningPiece);
                    }
                }

                // 正文内容
                if (isset($delta['content']) && $delta['content'] !== '') {
                    $fullContent .= $delta['content'];
                    if ($onContent) {
                        $onContent($delta['content']);
                    }
                }

                // tool_calls 增量累积
                if (!empty($delta['tool_calls'])) {
                    foreach ($delta['tool_calls'] as $tc) {
                        $idx = $tc['index'] ?? 0;
                        if (!isset($toolCallsAccum[$idx])) {
                            $toolCallsAccum[$idx] = [
                                'id' => $tc['id'] ?? uniqid('tc_'),
                                'name' => $tc['function']['name'] ?? '',
                                'arguments' => '',
                            ];
                        }
                        if (isset($tc['id'])) {
                            $toolCallsAccum[$idx]['id'] = $tc['id'];
                        }
                        if (!empty($tc['function']['name'])) {
                            $toolCallsAccum[$idx]['name'] = $tc['function']['name'];
                        }
                        if (isset($tc['function']['arguments'])) {
                            $toolCallsAccum[$idx]['arguments'] .= $tc['function']['arguments'];
                        }
                    }
                }
            }
        };

        $curlResult = $this->executeStreamCurl($ch, $consumeStreamChunk, $timeout);
        $httpCode = $curlResult['http_code'];
        $error = $curlResult['error'];

        if ($error) {
            if (stripos($error, 'timeout') !== false || stripos($error, 'timed out') !== false) {
                throw new Exception($this->getTimeoutErrorMessage($timeout));
            }
            throw new Exception("流式API调用失败: {$error}");
        }
        if ($httpCode !== 200) {
            throw new Exception($this->parseApiErrorResponse($rawResponseBuffer, $httpCode));
        }
        if (!$hasValidChunk && !empty($rawResponseBuffer)) {
            throw new Exception($this->parseApiErrorResponse($rawResponseBuffer, $httpCode));
        }

        // 构建 tool_calls（与 generate() 相同格式）
        $toolCalls = [];
        foreach ($toolCallsAccum as $tc) {
            $args = $tc['arguments'];
            if (is_string($args)) {
                $args = json_decode($args, true) ?: [];
            }
            $toolCalls[] = [
                'id' => $tc['id'],
                'name' => $this->decodeToolName((string)$tc['name']),
                'arguments' => $args,
            ];
        }

        $fullContent = $this->resolveStructuredReasoningJsonFallback(
            $params,
            $fullContent,
            $fullReasoning,
        );
        $fullContent = $this->resolveEmptyContentFromReasoningFallback(
            $params,
            $fullContent,
            $fullReasoning,
            (string)$finishReason,
        );

        // 构建结果（与 generate() 返回格式一致）；真实 usage chunk 优先于估算兜底
        // 上游真实 usage 明细透传（BUG-145）：cached_tokens 缓存命中量随 details 保留
        $realUsageDetails = [];
        if (is_array($realUsage)) {
            foreach (['prompt_tokens_details', 'completion_tokens_details'] as $detailKey) {
                if (is_array($realUsage[$detailKey] ?? null)) {
                    $realUsageDetails[$detailKey] = $realUsage[$detailKey];
                }
            }
        }
        $result = [
            'content' => $fullContent,
            'usage' => is_array($realUsage) ? array_merge([
                'prompt_tokens' => (int)($realUsage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int)($realUsage['completion_tokens'] ?? 0),
                'total_tokens' => (int)($realUsage['total_tokens'] ?? 0),
            ], $realUsageDetails) : [
                // INVALID_UTF8_SUBSTITUTE（2026-11-28 run#82 实证立法）：历史消息里
                // 的 tool 结果曾被字节级截断切碎 UTF-8 多字节字符（上下文钳制 substr
                // 副作用），裸 json_encode 返回 false → estimateTokens(false) TypeError
                // 整节点死亡。与下方请求载荷编码同口径替换非法序列。
                'prompt_tokens' => $this->estimateTokens((string)json_encode($requestData['messages'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)),
                'completion_tokens' => $this->estimateTokens($fullContent . $fullReasoning),
                'total_tokens' => 0,
            ],
            'model' => $modelName,
            'finish_reason' => $finishReason,
        ];
        $result['usage']['total_tokens'] = $result['usage']['prompt_tokens'] + $result['usage']['completion_tokens'];

        if (!empty($fullReasoning)) {
            $result['reasoning_content'] = $fullReasoning;
        }

        if (!empty($toolCalls)) {
            $result['tool_calls'] = $toolCalls;
            // 构建 assistant_message（用于后续消息历史）
            $result['assistant_message'] = [
                'role' => 'assistant',
                'content' => $fullContent ?: null,
                'tool_calls' => array_map(fn($tc) => [
                    'id' => $tc['id'],
                    'type' => 'function',
                    'function' => [
                        'name' => $tc['name'],
                        'arguments' => json_encode($tc['arguments']),
                    ],
                ], $toolCalls),
            ];
        }

        return $result;
    }

    /**
     * 流式生成
     * 
     * @param AiModel $model
     * @param string $prompt
     * @param callable $callback
     * @param array $params
     * @return array
     * @throws Exception
     */
    public function generateStream(AiModel $model, string $prompt, callable $callback, array $params = []): array
    {
        $config = $model->getConfig();
        
        // 合并provider_config（优先）
        $providerConfig = $model->getData('provider_config');
        if (!empty($providerConfig)) {
            $providerData = is_string($providerConfig) ? json_decode($providerConfig, true) : $providerConfig;
            if (is_array($providerData)) {
                foreach ($providerData as $k => $v) {
                    if ($v !== '' && $v !== null) {
                        $config[$k] = $v;
                    }
                }
            }
        }
        
        $apiKey = $this->resolveApiKeyForRequest($config, $model);
        
        if ($apiKey === '') {
            throw new Exception(ErrorMessageHelper::getMissingApiKeyMessage());
        }

        $messages = $this->buildMessages($prompt, $params);
        $timeout = ProviderTimeoutPolicy::resolveStreamTimeout($params, $config);
        $streamLowSpeedTime = ProviderTimeoutPolicy::resolveStreamLowSpeedTime($params, $timeout);
        $this->applyExecutionTimeLimit($timeout);
        $requestData = [
            'model' => $config['model'] ?? $model->getModelCode(),
            'messages' => $messages,
            'temperature' => (float)($params['temperature'] ?? $config['temperature'] ?? 0.7),
            'max_tokens' => $this->capMaxTokens($model, $config, $params),
            'stream' => true,
        ];

        // 真实用量记账（2026-11-28 run#77 立法）：tool_calls 回合一轮 content/reasoning
        // 必空（正文在 arguments），estimateTokens 兜底恒出 completion_tokens=0——
        // run#77 全部流式 grok 调用 out=0，成本与产线吞吐分析全失真。
        // magpie 网关实测（裸探 grok/grok-4.7）支持 include_usage 且回真实
        // usage chunk；不支持的上游忽略该字段无副作用（OpenAI 兼容层规范行为）。
        // 显式 stream_include_usage=false 可关。
        if (($params['stream_include_usage'] ?? true) !== false) {
            $requestData['stream_options'] = ['include_usage' => true];
        }

        // 智能体模式：添加 tools（function calling）
        if (!empty($params['tools']) && is_array($params['tools'])) {
            $requestData['tools'] = $this->convertToolsToOpenAiFormat($params['tools']);
            $requestData['tool_choice'] = $params['tool_choice'] ?? 'auto';
        }

        $responseFormat = $this->resolveChatResponseFormat($model, $params, $config);
        if ($responseFormat !== null) {
            $requestData['response_format'] = $responseFormat;
        }
        $this->applyThinkingControls($requestData, $params);

        $totalTokens = [
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'total_tokens' => 0,
        ];

        $fullContent = '';
        
        // 优先使用base_url，如果没有则使用api_url，最后使用默认值
        $apiUrl = $config['base_url'] ?? $config['api_url'] ?? 'https://api.openai.com/v1';
        if (!str_ends_with($apiUrl, '/chat/completions')) {
            $apiUrl = rtrim($apiUrl, '/') . '/chat/completions';
        }
        
        // 确保proxyInfo是数组（可能存储为 JSON 字符串）
        $proxyInfo = $model->getProxyInfo();
        if (is_string($proxyInfo) && !empty($proxyInfo)) {
            $proxyInfo = json_decode($proxyInfo, true) ?: [];
        }
        if (!is_array($proxyInfo)) {
            $proxyInfo = [];
        }
        
        // 推理/思考内容回调
        $reasoningCallback = $params['reasoning_callback'] ?? null;
        $fullReasoning = '';
        $deferStructuredContent = !empty($params['structured_reasoning_json_fallback']);

        $this->callStreamApi(
            $apiUrl,
            $apiKey,
            $requestData,
            function($chunk) use ($callback, &$fullContent, $deferStructuredContent) {
                $fullContent .= $chunk;
                if (!$deferStructuredContent || $chunk === '') {
                    $callback($chunk);
                }
            },
            $proxyInfo,
            $timeout,
            function($chunk) use ($reasoningCallback, &$fullReasoning) {
                $fullReasoning .= $chunk;
                if (\is_callable($reasoningCallback)) {
                    $reasoningCallback($chunk);
                }
            },
            $streamLowSpeedTime,
            (bool)($params['emit_empty_heartbeat'] ?? false)
        );

        $fallbackContent = $this->resolveStructuredReasoningJsonFallback(
            $params,
            $fullContent,
            $fullReasoning,
        );
        $fallbackContent = $this->resolveEmptyContentFromReasoningFallback(
            $params,
            $fallbackContent,
            $fullReasoning,
            '',
        );
        if ($deferStructuredContent) {
            $fullContent = $fallbackContent;
            if ($fullContent !== '') {
                $callback($fullContent);
            }
        } elseif ($fullContent === '' && $fallbackContent !== '') {
            $fullContent = $fallbackContent;
            $callback($fallbackContent);
        }

        // 如果流式调用没有返回任何内容，抛出明确错误
        if (empty(trim($fullContent)) && empty(trim($fullReasoning))) {
            throw new Exception('AI 流式生成完成但未返回任何内容，请检查模型配置（API Key、Base URL、模型名称）是否正确');
        }

        // 估算token使用量
        $totalTokens['completion_tokens'] = $this->estimateTokens($fullContent);
        $totalTokens['prompt_tokens'] = $this->estimateTokens($prompt);
        $totalTokens['total_tokens'] = $totalTokens['prompt_tokens'] + $totalTokens['completion_tokens'];

        $result = [
            'content' => $fullContent,
            'usage' => $totalTokens,
        ];

        if (!empty($fullReasoning)) {
            $result['reasoning_content'] = $fullReasoning;
        }

        return $result;
    }

    /**
     * Some OpenAI-compatible reasoning models occasionally place the final
     * structured payload in reasoning_content while returning blank or invalid
     * content. Only explicitly opted-in JSON transports may recover a payload,
     * and callers may require exact top-level schema keys. The caller still owns
     * all schema and business-contract validation.
     *
     * @param array<string,mixed> $params
     */
    private function resolveStructuredReasoningJsonFallback(
        array $params,
        string $content,
        string $reasoningContent,
    ): string {
        if (empty($params['structured_reasoning_json_fallback'])) {
            return $content;
        }

        $requiredKeys = [];
        if (\is_array($params['structured_reasoning_json_required_keys'] ?? null)) {
            foreach ($params['structured_reasoning_json_required_keys'] as $key) {
                $key = \trim((string)$key);
                if ($key !== '') {
                    $requiredKeys[$key] = true;
                }
            }
        }
        $requiredKeys = \array_keys($requiredKeys);

        if (\trim($content) !== '') {
            if ($requiredKeys === [] || $this->jsonTextContainsRequiredKeys($content, $requiredKeys)) {
                return $content;
            }
        }
        if (\trim($reasoningContent) === '') {
            return $content;
        }

        $candidates = $this->topLevelJsonCandidates($reasoningContent);
        for ($index = \count($candidates) - 1; $index >= 0; $index--) {
            $candidate = \trim($candidates[$index]);
            if ($candidate === '') {
                continue;
            }
            $decoded = \json_decode($candidate, true);
            if (
                \json_last_error() === JSON_ERROR_NONE
                && \is_array($decoded)
                && $this->jsonPayloadContainsRequiredKeys($decoded, $requiredKeys)
            ) {
                return $candidate;
            }
        }

        return $content;
    }

    /**
     * DeepSeek V4 thinking mode shares max_tokens with the final answer. When the
     * chain-of-thought exhausts the budget, content is blank while reasoning still
     * embeds a recoverable deliverable (e.g. site-brief markdown headings).
     *
     * @param array<string,mixed> $params
     */
    private function resolveEmptyContentFromReasoningFallback(
        array $params,
        string $content,
        string $reasoningContent,
        string $finishReason = '',
    ): string {
        if (\trim($content) !== '') {
            return $content;
        }
        $reasoningContent = \trim($reasoningContent);
        if ($reasoningContent === '') {
            return $content;
        }

        $markers = [];
        if (\is_array($params['reasoning_text_fallback_markers'] ?? null)) {
            foreach ($params['reasoning_text_fallback_markers'] as $marker) {
                $marker = \trim((string)$marker);
                if ($marker !== '') {
                    $markers[] = $marker;
                }
            }
        }
        if ($markers === []) {
            // Safe default: only recover known site-brief polish deliverables.
            $markers = ['# Role & System Prompt'];
        }

        $allow = !empty($params['reasoning_text_fallback']);
        foreach ($markers as $marker) {
            $pos = \strpos($reasoningContent, $marker);
            if ($pos === false) {
                continue;
            }
            $recovered = \trim(\substr($reasoningContent, $pos));
            if ($recovered !== '') {
                return $recovered;
            }
        }

        if ($allow) {
            return $reasoningContent;
        }

        if (\in_array(\strtolower(\trim($finishReason)), ['length', 'max_tokens'], true)) {
            Env::log(
                'ai_activity.log',
                '[generate] empty_content finish_reason=' . $finishReason
                . ' reasoning_len=' . \mb_strlen($reasoningContent),
                'WARNING',
                true,
                true,
                0
            );
        }

        return $content;
    }

    /**
     * Pass DeepSeek/OpenAI-compatible thinking controls through to the chat body.
     * thinking_mode=false / thinking.type=disabled avoids CoT consuming max_tokens.
     *
     * @param array<string,mixed> $requestData
     * @param array<string,mixed> $params
     */
    private function applyThinkingControls(array &$requestData, array $params): void
    {
        if (\array_key_exists('thinking', $params)) {
            $thinking = $params['thinking'];
            if (\is_array($thinking)) {
                $type = \strtolower(\trim((string)($thinking['type'] ?? '')));
                if (\in_array($type, ['enabled', 'disabled'], true)) {
                    $requestData['thinking'] = ['type' => $type];
                }
            } elseif (\is_string($thinking) || \is_bool($thinking) || \is_int($thinking)) {
                $enabled = \in_array($thinking, [true, 1, '1', 'true', 'TRUE', 'enabled'], true);
                $disabled = \in_array($thinking, [false, 0, '0', 'false', 'FALSE', 'disabled'], true);
                if ($enabled || $disabled) {
                    $requestData['thinking'] = ['type' => $enabled ? 'enabled' : 'disabled'];
                }
            }
        } elseif (\array_key_exists('thinking_mode', $params)) {
            $mode = $params['thinking_mode'];
            $enabled = \in_array($mode, [true, 1, '1', 'true', 'TRUE', 'enabled'], true);
            $disabled = \in_array($mode, [false, 0, '0', 'false', 'FALSE', 'disabled'], true);
            if ($enabled || $disabled) {
                $requestData['thinking'] = ['type' => $enabled ? 'enabled' : 'disabled'];
            }
        }

        if (!\array_key_exists('reasoning_effort', $params)) {
            return;
        }
        $effort = \strtolower(\trim((string)$params['reasoning_effort']));
        if (\in_array($effort, ['none', 'low', 'medium', 'high', 'xhigh', 'max'], true)) {
            $requestData['reasoning_effort'] = $effort;
        }
    }

    /**
     * @param list<string> $requiredKeys
     */
    private function jsonTextContainsRequiredKeys(string $text, array $requiredKeys): bool
    {
        foreach ($this->topLevelJsonCandidates($text) as $candidate) {
            $decoded = \json_decode($candidate, true);
            if (
                \json_last_error() === JSON_ERROR_NONE
                && \is_array($decoded)
                && $this->jsonPayloadContainsRequiredKeys($decoded, $requiredKeys)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $payload
     * @param list<string> $requiredKeys
     */
    private function jsonPayloadContainsRequiredKeys(array $payload, array $requiredKeys): bool
    {
        foreach ($requiredKeys as $key) {
            if (!\array_key_exists($key, $payload)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private function topLevelJsonCandidates(string $text): array
    {
        $candidates = [];
        $length = \strlen($text);
        for ($start = 0; $start < $length; $start++) {
            $opening = $text[$start];
            if ($opening !== '{' && $opening !== '[') {
                continue;
            }

            $stack = [$opening];
            $inString = false;
            $escaped = false;
            for ($cursor = $start + 1; $cursor < $length; $cursor++) {
                $character = $text[$cursor];
                if ($inString) {
                    if ($escaped) {
                        $escaped = false;
                        continue;
                    }
                    if ($character === '\\') {
                        $escaped = true;
                        continue;
                    }
                    if ($character === '"') {
                        $inString = false;
                    }
                    continue;
                }

                if ($character === '"') {
                    $inString = true;
                    continue;
                }
                if ($character === '{' || $character === '[') {
                    $stack[] = $character;
                    continue;
                }
                if ($character !== '}' && $character !== ']') {
                    continue;
                }

                $expectedOpening = $character === '}' ? '{' : '[';
                if (\array_pop($stack) !== $expectedOpening) {
                    break;
                }
                if ($stack !== []) {
                    continue;
                }

                $candidate = \substr($text, $start, $cursor - $start + 1);
                $decoded = \json_decode($candidate, true);
                if (\json_last_error() === JSON_ERROR_NONE && \is_array($decoded)) {
                    $candidates[] = $candidate;
                }
                $start = $cursor;
                break;
            }
        }

        return $candidates;
    }

    /**
     * 将请求的 max_tokens 限制在模型/API 允许范围内，避免 HTTP 400（如 valid range [1, 8192]）
     */
    private function capMaxTokens(AiModel $model, array $config, array $params): int
    {
        $requested = (int)($params['max_tokens'] ?? $config['max_tokens'] ?? 2000);
        $modelMax = (int)($model->getData(AiModel::schema_fields_MAX_TOKENS) ?? $config['max_tokens'] ?? 8192);
        return min(max(1, $requested), max(1, $modelMax));
    }

    /**
     * @param array<string,mixed> $config
     */
    private function resolveImageGenerationUrl(array $config): string
    {
        $apiUrl = trim((string)($config['image_api_url'] ?? $config['api_url'] ?? $config['base_url'] ?? 'https://api.openai.com/v1'));
        if ($apiUrl === '') {
            $apiUrl = 'https://api.openai.com/v1';
        }
        if (!str_ends_with($apiUrl, '/images/generations')) {
            $apiUrl = rtrim($apiUrl, '/') . '/images/generations';
        }

        return $apiUrl;
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    private function buildImageGenerationRequest(AiModel $model, string $prompt, array $params, array $config): array
    {
        $modelCode = (string)$model->getModelCode();
        $requestData = [
            'model' => $modelCode,
            'prompt' => $prompt,
            'n' => max(1, (int)($params['n'] ?? $params['count'] ?? 1)),
            'size' => (string)($params['size'] ?? $config['image_size'] ?? $config['size'] ?? '1024x1024'),
        ];

        foreach ([
            'quality' => $params['quality'] ?? $config['quality'] ?? null,
            'style' => $params['style'] ?? $config['style'] ?? null,
            'background' => $params['background'] ?? $config['background'] ?? null,
            'output_format' => $params['output_format'] ?? $config['output_format'] ?? null,
        ] as $key => $value) {
            if ($value !== null && $value !== '') {
                $requestData[$key] = $value;
            }
        }

        $responseFormat = $params['response_format'] ?? $config['response_format'] ?? null;
        if ($responseFormat !== null && $responseFormat !== '' && !str_starts_with($modelCode, 'gpt-image')) {
            $requestData['response_format'] = $responseFormat;
        }

        return $requestData;
    }

    /**
     * 构建消息数组
     * 
     * @param string $prompt
     * @param array $params
     * @return array
     */
    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $config
     * @return array<string,mixed>|null
     */
    private function resolveChatResponseFormat(AiModel $model, array $params, array $config): ?array
    {
        $responseFormat = $params['response_format'] ?? $config['response_format'] ?? null;
        if (!\is_array($responseFormat) || $responseFormat === []) {
            return null;
        }

        $type = \strtolower(\trim((string)($responseFormat['type'] ?? '')));
        if ($type === '') {
            return null;
        }

        if ($type === 'json_schema') {
            return $this->supportsJsonSchemaResponseFormat($model, $config) ? $responseFormat : null;
        }

        if ($type === 'json_object') {
            return $this->supportsJsonObjectResponseFormat($model, $config) ? $responseFormat : null;
        }

        return null;
    }

    /**
     * @param array<string,mixed> $config
     */
    private function supportsJsonSchemaResponseFormat(AiModel $model, array $config): bool
    {
        if ($this->isDeepSeekChatModel($model, $config)) {
            return false;
        }

        foreach ([
            'response_format_json_schema',
            'supports_response_format_json_schema',
            'json_schema_response_format',
            'structured_outputs',
        ] as $key) {
            if (\array_key_exists($key, $config)) {
                $resolved = $this->resolveConfigBoolean($config[$key]);
                if ($resolved !== null) {
                    return $resolved;
                }
            }
        }

        foreach ($model->getCapabilities() as $key => $value) {
            if (\is_string($key)) {
                if ($value === false || $value === 0 || $value === '0' || $value === null || $value === '') {
                    continue;
                }
                $capability = $key;
            } else {
                $capability = (string)$value;
            }
            if (\in_array(\strtolower(\trim($capability)), [
                'structured_outputs',
                'json_schema',
                'json_schema_response_format',
                'response_format_json_schema',
            ], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $config
     */
    private function supportsJsonObjectResponseFormat(AiModel $model, array $config): bool
    {
        if ($this->isDeepSeekChatModel($model, $config)) {
            return false;
        }

        foreach ([
            'response_format_json_object',
            'supports_response_format_json_object',
            'json_object_response_format',
        ] as $key) {
            if (\array_key_exists($key, $config)) {
                $resolved = $this->resolveConfigBoolean($config[$key]);
                if ($resolved !== null) {
                    return $resolved;
                }
            }
        }

        return true;
    }

    /**
     * @param array<string,mixed> $config
     */
    private function isDeepSeekChatModel(AiModel $model, array $config): bool
    {
        $baseUrl = \strtolower((string)($config['base_url'] ?? $config['api_url'] ?? ''));
        $modelCode = \strtolower((string)($config['model'] ?? $config['model_id'] ?? $model->getModelCode()));

        return \str_contains($baseUrl, 'deepseek.com') || \str_contains($modelCode, 'deepseek');
    }

    private function resolveConfigBoolean(mixed $value): ?bool
    {
        if (\is_bool($value)) {
            return $value;
        }
        if (\is_int($value) || \is_float($value)) {
            return (bool)$value;
        }
        if (\is_string($value)) {
            $normalized = \strtolower(\trim($value));
            if (\in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (\in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }

        return null;
    }

    private function buildMessages(string $prompt, array $params): array
    {
        // 智能体模式：直接使用完整消息历史
        if (!empty($params['messages']) && is_array($params['messages'])) {
            return $params['messages'];
        }

        $messages = [];

        // 系统消息
        if (!empty($params['system_message'])) {
            $messages[] = [
                'role' => 'system',
                'content' => $params['system_message']
            ];
        }

        // 历史对话
        if (!empty($params['history']) && is_array($params['history'])) {
            $messages = array_merge($messages, $params['history']);
        }

        // 用户消息
        if (!empty($prompt)) {
            $messages[] = [
                'role' => 'user',
                'content' => $prompt
            ];
        }

        return $messages;
    }

    /**
     * 将框架中间格式的 Tool 定义转换为 OpenAI function calling 格式
     * 
     * 框架格式：[['name' => '...', 'description' => '...', 'parameters' => [...]]]
     * OpenAI 格式：[['type' => 'function', 'function' => ['name' => '...', 'description' => '...', 'parameters' => [...]]]]
     * 
     * @param array $tools 框架中间格式的 Tool 定义
     * @return array OpenAI 格式
     */
    private function convertToolsToOpenAiFormat(array $tools): array
    {
        $tools = AgentGovernance::governToolDefs($tools);
        $openAiTools = [];
        foreach ($tools as $tool) {
            $openAiTools[] = [
                'type' => 'function',
                'function' => [
                    'name' => $this->encodeToolName((string)$tool['name']),
                    'description' => $tool['description'] ?? '',
                    'parameters' => $tool['parameters'] ?? ['type' => 'object', 'properties' => new \stdClass()],
                ],
            ];
        }
        return $openAiTools;
    }

    /**
     * OpenAI function name 只允许 ^[a-zA-Z0-9_-]{1,64}$。
     * 技能码存在点号等命名空间写法（flow.canvas / filesystem.read），
     * 直接上 wire 会被网关/上游静默丢弃，模型表现为"没有该工具"。
     * 编码规则：非 [a-zA-Z0-9-] 字节 → _xHH_（_ 本身也转义 _x5f_，保证可逆无歧义）。
     */
    private function encodeToolName(string $name): string
    {
        $out = '';
        foreach (str_split($name) as $ch) {
            if ($ch === '_') {
                $out .= '_x5f_';
            } elseif (preg_match('/[a-zA-Z0-9-]/', $ch)) {
                $out .= $ch;
            } else {
                $out .= '_x' . bin2hex($ch) . '_';
            }
        }
        return substr($out, 0, 64);
    }

    private function decodeToolName(string $name): string
    {
        return (string)preg_replace_callback(
            '/_x([0-9a-f]{2})_/',
            static fn(array $m): string => chr((int)hexdec($m[1])),
            $name
        );
    }

    /**
     * 从 OpenAI 响应中提取 tool_calls
     * 
     * @param array $response OpenAI API 响应
     * @return array 标准化的 tool_calls 数组
     */
    private function extractToolCalls(array $response): array
    {
        $toolCalls = [];
        $message = $response['choices'][0]['message'] ?? [];

        if (!empty($message['tool_calls'])) {
            foreach ($message['tool_calls'] as $tc) {
                $arguments = $tc['function']['arguments'] ?? '{}';
                if (is_string($arguments)) {
                    $arguments = json_decode($arguments, true) ?: [];
                }
                $toolCalls[] = [
                    'id' => $tc['id'] ?? uniqid('tc_'),
                    'name' => $this->decodeToolName((string)($tc['function']['name'] ?? '')),
                    'arguments' => $arguments,
                ];
            }
        }

        return $toolCalls;
    }

    /**
     * 带重试的API调用
     * 
     * @param string $url
     * @param string $apiKey
     * @param array $data
     * @param array $proxyInfo
     * @param int $timeout
     * @param int $lowSpeedTime
     * @param int $retryCount
     * @return array
     * @throws Exception
     */
    private function callApiWithRetry(
        string $url,
        string $apiKey,
        array $data,
        array $proxyInfo,
        int $timeout,
        int $lowSpeedTime,
        int $connectTimeout = ProviderTimeoutPolicy::DEFAULT_CONNECT_TIMEOUT,
        int $retryCount = 0
    ): array
    {
        // SSE 模式下不做 PHP 层面的超时检测
        $isSseMode = SseContext::isSseEnabled();
        $this->applyExecutionTimeLimit($timeout);
        
        $startTime = microtime(true);
        $maxExecutionTime = $isSseMode ? 0 : (int)ini_get('max_execution_time');
        $timeLimit = $maxExecutionTime > 0 ? $maxExecutionTime : null;
        
        try {
            $ch = $this->initCurl($url, $apiKey, $data, $proxyInfo, $timeout, $lowSpeedTime, $connectTimeout);
            
            // 在执行前检查剩余时间，如果时间不足，提前抛出错误
            if ($timeLimit !== null && $timeLimit > 0) {
                $elapsedBeforeRequest = microtime(true) - $startTime;
                $remainingTime = $timeLimit - $elapsedBeforeRequest;
                // 如果剩余时间少于5秒，提前抛出错误
                if ($remainingTime < 5) {
                    throw new Exception($this->getTimeoutErrorMessage($timeout));
                }
            }
            
            // 清除之前的错误
            error_clear_last();
            
            $curlResult = $this->executeJsonCurl($ch, $timeout);
            $response = (string)$curlResult['body'];
            
            // 检查 PHP 超时（SSE 模式下跳过）
            if (!$isSseMode) {
                $lastError = error_get_last();
                if ($lastError && (
                    strpos($lastError['message'], 'Maximum execution time') !== false ||
                    strpos($lastError['message'], 'exceeded') !== false
                )) {
                    throw new Exception($this->getTimeoutErrorMessage($timeout));
                }
                
                // 检查执行时间是否接近限制
                $elapsedTime = microtime(true) - $startTime;
                if ($timeLimit !== null && $elapsedTime >= ($timeLimit - 2)) {
                    throw new Exception($this->getTimeoutErrorMessage($timeout));
                }
            }
            
            $httpCode = (int)$curlResult['http_code'];
            $error = (string)$curlResult['error'];

            if ($error !== '') {
                // 检查是否是超时错误
                if (stripos($error, 'timeout') !== false
                    || stripos($error, 'timed out') !== false
                    || stripos($error, 'Operation too slow') !== false
                    || stripos($error, 'bytes/sec') !== false
                ) {
                    throw new Exception($this->getTimeoutErrorMessage($timeout));
                }
                if ($this->isNonRetryableTransportError($error)) {
                    // Quiet exception: connect refused / DNS must not flood exception.log.
                    throw new AiTransportException("API请求失败: {$error}");
                }
                throw new Exception("API请求失败: {$error}");
            }

            $result = json_decode($response, true);
            
            if ($httpCode >= 500 && $retryCount < self::MAX_RETRIES) {
                // 服务器错误，重试
                $this->delayBeforeRetry($retryCount);
                return $this->callApiWithRetry(
                    $url,
                    $apiKey,
                    $data,
                    $proxyInfo,
                    $timeout,
                    $lowSpeedTime,
                    $connectTimeout,
                    $retryCount + 1
                );
            }

            if ($httpCode !== 200) {
                if (!\is_array($result)) {
                    throw new Exception('API returned invalid JSON with HTTP status: ' . $httpCode);
                }
                $errorMsg = $result['error']['message'] ?? "HTTP错误: {$httpCode}";
                throw new Exception("API返回错误: {$errorMsg}");
            }

            if (str_ends_with($url, '/images/generations')) {
                if (!\is_array($result)) {
                    throw new Exception('API image response format error');
                }
                if (!isset($result['data']) || !is_array($result['data'])) {
                    throw new Exception('API image response format error');
                }
                return $result;
            }

            $responseMessage = $result['choices'][0]['message'] ?? null;
            $hasToolCalls = is_array($responseMessage) && !empty($responseMessage['tool_calls']);
            // content 键存在即视为有效——值可能是 null/空串：
            //  - 纯 tool_calls 响应 content 为 null（OpenAI 规范）
            //  - 推理模型（deepseek/cline 等）在 max_tokens 被 reasoning_tokens 耗尽时返回 content=null+reasoning_content 非空
            // 用 array_key_exists 而非 isset——isset 对 null 值返回 false，会把上述合法情况误判为格式错误
            $hasContentKey = is_array($responseMessage) && array_key_exists('content', $responseMessage);
            $hasReasoning = is_array($responseMessage) && !empty($responseMessage['reasoning_content']);
            if (!\is_array($result) || !is_array($responseMessage) || (!$hasContentKey && !$hasToolCalls && !$hasReasoning)) {
                throw new Exception("API响应格式错误");
            }

            return $result;

        } catch (\Exception $e) {
            // 如果是超时错误 / 本机模型不可达，直接抛出，不重试
            if (strpos($e->getMessage(), '请求超时') !== false ||
                strpos($e->getMessage(), '执行时间') !== false ||
                $this->isNonRetryableTransportError($e->getMessage())) {
                throw $e;
            }
            
            if ($retryCount < self::MAX_RETRIES) {
                $this->delayBeforeRetry($retryCount);
                return $this->callApiWithRetry(
                    $url,
                    $apiKey,
                    $data,
                    $proxyInfo,
                    $timeout,
                    $lowSpeedTime,
                    $connectTimeout,
                    $retryCount + 1
                );
            }
            throw new Exception("API调用失败（已重试{$retryCount}次，URL: {$url}）: " . $e->getMessage());
        }
    }

    private function isNonRetryableTransportError(string $message): bool
    {
        $needles = [
            "Couldn't connect",
            'Could not connect',
            'Failed to connect',
            'Connection refused',
            'Connection reset',
            "Couldn't resolve host",
            'Could not resolve host',
            'Name or service not known',
            'Network is unreachable',
            'Operation too slow',
            'bytes/sec',
        ];
        foreach ($needles as $needle) {
            if (\stripos($message, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * 流式API调用
     * 
     * @param string $url
     * @param string $apiKey
     * @param array $data
     * @param callable $callback
     * @param array $proxyInfo
     * @param int $timeout
     * @throws Exception
     */
    /**
     * @return array{body:string,http_code:int,error:string}
     */
    private function executeJsonCurl(\CurlHandle $ch, int $timeout): array
    {
        $pump = \Weline\Framework\Php\FiberTaskRunner::currentPump();
        if ($pump !== null) {
            $handleId = $pump->register($ch, $timeout > 0 ? (float)$timeout : null, 45.0, 45.0); // BUG-359 字节静默死刑阈值
            $body = '';
            $curlResult = ['ok' => false, 'errno' => 0, 'error' => ''];

            try {
                while (($chunk = $pump->awaitChunk($handleId)) !== null) {
                    if ($chunk !== '') {
                        $body .= $chunk;
                    }
                }
                $curlResult = $pump->finalize($handleId);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $error = (string)(curl_error($ch) ?: ($curlResult['error'] ?? ''));
                curl_close($ch);

                return [
                    'body' => $body,
                    'http_code' => $httpCode,
                    'error' => !empty($curlResult['ok'])
                        ? $error
                        : ($error !== '' ? $error : (string)($curlResult['error'] ?? '')),
                ];
            } catch (\Throwable $throwable) {
                $pump->abort($handleId);
                curl_close($ch);
                throw $throwable;
            }
        }

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = (string)curl_error($ch);
        curl_close($ch);

        return [
            'body' => $response === false ? '' : (string)$response,
            'http_code' => $httpCode,
            'error' => $error,
        ];
    }

    private function delayBeforeRetry(int $retryCount): void
    {
        \Weline\Framework\Runtime\SchedulerSystem::yieldDelay(self::RETRY_DELAY * ($retryCount + 1) * 1000);
    }

    private function callStreamApi(
        string $url,
        string $apiKey,
        array $data,
        callable $callback,
        array $proxyInfo,
        int $timeout,
        ?callable $reasoningCallback = null,
        ?int $lowSpeedTime = null,
        bool $emitEmptyHeartbeat = false
    ): void
    {
        // SSE 模式下不做 PHP 层面的超时检测，由 SseWriter 和 curl 自身控制
        $isSseMode = SseContext::isSseEnabled();
        $this->applyExecutionTimeLimit($timeout);
        
        $startTime = microtime(true);
        $maxExecutionTime = $isSseMode ? 0 : (int)ini_get('max_execution_time');
        $timeLimit = $maxExecutionTime > 0 ? $maxExecutionTime : null;
        
        $ch = $this->initCurl($url, $apiKey, $data, $proxyInfo, $timeout, $lowSpeedTime);
        // BUG-359：心跳不再在 init 后独立安装——curl progress 单槽位会被
        // executeStreamCurl 的字节静默死刑回调覆盖。心跳作为可选参数透传，
        // 在执行路径内与死刑组装进同一个 progress 回调（blocking）或
        // 独立纯心跳回调（pump 路径死刑由 pump 内建机制执行）。
        
        // 在执行前检查剩余时间，如果时间不足，提前抛出错误
        if ($timeLimit !== null && $timeLimit > 0) {
            $elapsedBeforeRequest = microtime(true) - $startTime;
            $remainingTime = $timeLimit - $elapsedBeforeRequest;
            // 如果剩余时间少于5秒，提前抛出错误
            if ($remainingTime < 5) {
                throw new Exception($this->getTimeoutErrorMessage($timeout));
            }
        }
        
        // 清除之前的错误
        error_clear_last();
        
        // 用于捕获非 SSE 格式的响应（API 错误等）
        $rawResponseBuffer = '';
        $hasValidChunk = false;
        
        // 设置流式处理回调
        $sseLineBuffer = '';
        $consumeStreamChunk = function (string $data) use ($callback, $reasoningCallback, $startTime, $timeLimit, $timeout, &$rawResponseBuffer, &$hasValidChunk, &$sseLineBuffer): void {
            // 检查是否超时
            if ($timeLimit !== null) {
                $elapsedTime = microtime(true) - $startTime;
                if ($elapsedTime >= ($timeLimit - 2)) {
                    throw new Exception($this->getTimeoutErrorMessage($timeout));
                }
            }
            
            // 累积原始响应（限制大小，仅用于错误诊断）
            if (strlen($rawResponseBuffer) < 4096) {
                $rawResponseBuffer .= $data;
            }
            
            $sseLineBuffer .= $data;
            $lines = \preg_split('/\r\n|\n|\r/', $sseLineBuffer) ?: [];
            $sseLineBuffer = (string)\array_pop($lines);
            
            foreach ($lines as $line) {
                $line = trim($line);
                
                if (empty($line) || !str_starts_with($line, 'data: ')) {
                    continue;
                }
                
                $jsonData = substr($line, 6);
                
                if ($jsonData === '[DONE]') {
                    continue;
                }
                
                $chunk = json_decode($jsonData, true);
                $delta = $chunk['choices'][0]['delta'] ?? [];
                
                // 处理推理/思考内容（DeepSeek reasoning_content）
                if (!empty($delta['reasoning_content']) && $reasoningCallback) {
                    $hasValidChunk = true;
                    $reasoningCallback($delta['reasoning_content']);
                }
                
                // 处理正文内容
                if (isset($delta['content'])) {
                    $hasValidChunk = true;
                    $callback($delta['content']);
                }
            }
            
        };

        $curlResult = $this->executeStreamCurl($ch, $consumeStreamChunk, $timeout, $emitEmptyHeartbeat ? $callback : null);

        // 获取 HTTP 状态码
        $httpCode = $curlResult['http_code'];
        
        // 检查 PHP 超时（SSE 模式下跳过，因为已设 set_time_limit(0)）
        if (!$isSseMode) {
            $lastError = error_get_last();
            if ($lastError && (
                strpos($lastError['message'], 'Maximum execution time') !== false ||
                strpos($lastError['message'], 'exceeded') !== false
            )) {
                throw new Exception($this->getTimeoutErrorMessage($timeout));
            }
        }
        
        $error = $curlResult['error'];

        if ($error) {
            // curl 超时错误始终需要检测（非 PHP 层面超时）
            if (stripos($error, 'timeout') !== false || stripos($error, 'timed out') !== false) {
                throw new Exception($this->getTimeoutErrorMessage($timeout));
            }
            throw new Exception("流式API调用失败: {$error}");
        }
        
        // 检查 HTTP 状态码
        if ($httpCode !== 200) {
            $errorMsg = $this->parseApiErrorResponse($rawResponseBuffer, $httpCode);
            throw new Exception($errorMsg);
        }
        
        // 检查是否收到了有效内容
        if (!$hasValidChunk && !empty($rawResponseBuffer)) {
            $errorMsg = $this->parseApiErrorResponse($rawResponseBuffer, $httpCode);
            throw new Exception($errorMsg);
        }
    }
    
    /**
     * 解析 API 错误响应，提取可读的错误信息
     */
    private function parseApiErrorResponse(string $rawResponse, int $httpCode): string
    {
        $trimmed = trim($rawResponse);
        
        // 尝试解析 JSON 错误响应
        if (!empty($trimmed)) {
            $errorData = json_decode($trimmed, true);
            if (is_array($errorData)) {
                // OpenAI 格式: {"error": {"message": "...", "type": "..."}}
                if (isset($errorData['error']['message'])) {
                    $errType = $errorData['error']['type'] ?? 'api_error';
                    return "AI API 错误 (HTTP {$httpCode}, {$errType}): " . $errorData['error']['message'];
                }
                // 其他格式: {"message": "..."} 或 {"detail": "..."}
                if (isset($errorData['message'])) {
                    return "AI API 错误 (HTTP {$httpCode}): " . $errorData['message'];
                }
                if (isset($errorData['detail'])) {
                    return "AI API 错误 (HTTP {$httpCode}): " . $errorData['detail'];
                }
            }
        }
        
        // HTTP 状态码友好提示
        $statusMessages = [
            401 => 'API 密钥无效或已过期，请检查 AI 模型配置中的 API Key',
            403 => 'API 访问被拒绝，请检查账户权限',
            404 => 'API 端点不存在，请检查 Base URL 配置',
            429 => 'API 请求频率超限或额度不足，请稍后重试',
            500 => 'AI 服务内部错误，请稍后重试',
            502 => 'AI 服务网关错误，请稍后重试',
            503 => 'AI 服务暂时不可用，请稍后重试',
        ];
        
        if (isset($statusMessages[$httpCode])) {
            return "AI API 错误 (HTTP {$httpCode}): " . $statusMessages[$httpCode];
        }
        
        if ($httpCode > 0) {
            $preview = mb_substr($trimmed, 0, 200);
            return "AI API 返回异常 (HTTP {$httpCode})" . ($preview ? "，响应: {$preview}" : '');
        }
        
        return "AI API 无响应，请检查网络连接和 API 地址配置";
    }

    /**
     * @param callable(string):void $consumeChunk
     * @return array{http_code:int,error:string}
     */
    private function executeStreamCurl(\CurlHandle $ch, callable $consumeChunk, int $timeout, ?callable $heartbeatCallback = null): array
    {
        $pump = \Weline\Framework\Php\FiberTaskRunner::currentPump();
        if ($pump !== null) {
            // BUG-359：pump 路径的死刑由 CurlStreamPump 内建字节静默机制执行（45s/45s）；
            // 心跳仍需安装——curl progress 回调在 multi 模式下照常触发，WRITEFUNCTION
            // 被 pump 覆盖不影响 XFERINFOFUNCTION（死刑 pump 侧已覆盖，这里只喂心跳）。
            if ($heartbeatCallback !== null) {
                $this->installHeartbeatOnlyProgress($ch, $heartbeatCallback);
            }
            $handleId = $pump->register($ch, $timeout > 0 ? (float)$timeout : null, 45.0, 45.0); // BUG-359 字节静默死刑阈值
            $curlResult = ['ok' => false, 'errno' => 0, 'error' => ''];

            try {
                while (($chunk = $pump->awaitChunk($handleId)) !== null) {
                    if ($chunk !== '') {
                        $consumeChunk($chunk);
                    }
                }
                $curlResult = $pump->finalize($handleId);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $error = (string)(curl_error($ch) ?: ($curlResult['error'] ?? ''));
                curl_close($ch);

                return [
                    'http_code' => $httpCode,
                    'error' => !empty($curlResult['ok'])
                        ? $error
                        : ($error !== '' ? $error : (string)($curlResult['error'] ?? '')),
                ];
            } catch (\Throwable $throwable) {
                $pump->abort($handleId);
                curl_close($ch);
                throw $throwable;
            }
        }

        try {
            // BUG-359 blocking 路径字节静默死刑：WRITEFUNCTION 字节打点 +
            // XFERINFOFUNCTION 轮询判死返回 1 中断（CURLE_ABORTED_BY_CALLBACK）。
            // 两阶段不对称阈值与 pump 路径同参（45s/45s）：首字节前覆盖冷启动，
            // 首字节后覆盖中途死流；grok reasoning 静音>45s 的极端个案由
            // failover 链兜底（切换上游重答），比用户正面空等 70s+ 成本低。
            $idleWatch = ['lastByteAt' => microtime(true), 'everBytes' => false];
            $firstByteIdleSeconds = 45.0;
            $byteIdleSeconds = 45.0;
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($curl, string $data) use ($consumeChunk, &$idleWatch): int {
                if ($data !== '') {
                    $idleWatch['lastByteAt'] = microtime(true);
                    $idleWatch['everBytes'] = true;
                }
                $consumeChunk($data);

                return strlen($data);
            });
            // curl 只有一个 progress 槽位——心跳与死刑必须组装进同一回调，
            // 否则后装者覆盖先装者（原 configureEmptyStreamHeartbeat 会被静默废掉）。
            $progressCallback = $this->buildStreamProgressCallback(
                $idleWatch,
                $firstByteIdleSeconds,
                $byteIdleSeconds,
                $heartbeatCallback
            );
            curl_setopt($ch, CURLOPT_NOPROGRESS, false);
            if (\defined('CURLOPT_XFERINFOFUNCTION')) {
                curl_setopt($ch, CURLOPT_XFERINFOFUNCTION, $progressCallback);
            } else {
                curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, $progressCallback);
            }
            curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = (string)curl_error($ch);
            // BUG-359：死刑中断覆写错误语义——empty_stream_idle 前缀供
            // ModelFailoverClassifier 按 empty_success 同族识别（可降级换上游）
            if (!empty($idleWatch['killed'])) {
                $phase = $idleWatch['everBytes'] ? 'steady' : 'first-byte';
                $error = 'empty_stream_idle: upstream connection alive but byte stream silent beyond threshold'
                    . " (blocking, phase={$phase})";
            }
            curl_close($ch);
        } catch (\Throwable $throwable) {
            curl_close($ch);
            throw $throwable;
        }

        return [
            'http_code' => $httpCode,
            'error' => $error,
        ];
    }

    /**
     * Keep the outer PageBuilder SSE response active while an upstream model has
     * not produced its first token yet. The empty callback is transport-only and
     * never counts as model content.
     */
    /**
     * 合并版进度回调组装：外层 SSE 心跳 + BUG-359 字节静默死刑共用一个
     * XFERINFOFUNCTION 槽位（curl 只支持一个 progress 回调，后者覆盖前者）。
     * $idleWatch 由调用方（executeStreamCurl 的 WRITEFUNCTION 打点）共享引用传入；
     * 无心跳需求时 $callback 传 null 即为纯死刑回调。
     */
    /**
     * pump 路径专用纯心跳安装：死刑由 CurlStreamPump 内建字节静默机制执行，
     * progress 回调只承担外层 SSE 保活（与原 configureEmptyStreamHeartbeat 同语义）。
     */
    private function installHeartbeatOnlyProgress(\CurlHandle $ch, callable $callback): void
    {
        $lastHeartbeatAt = \microtime(true);
        $progress = static function (
            mixed $curl,
            float $downloadTotal,
            float $downloadNow,
            float $uploadTotal,
            float $uploadNow
        ) use ($callback, &$lastHeartbeatAt): int {
            $now = \microtime(true);
            if (($now - $lastHeartbeatAt) >= 5.0) {
                $callback('');
                $lastHeartbeatAt = $now;
            }

            return 0;
        };

        \curl_setopt($ch, \CURLOPT_NOPROGRESS, false);
        if (\defined('CURLOPT_XFERINFOFUNCTION')) {
            \curl_setopt($ch, \CURLOPT_XFERINFOFUNCTION, $progress);
            return;
        }

        \curl_setopt($ch, \CURLOPT_PROGRESSFUNCTION, $progress);
    }

    private function buildStreamProgressCallback(
        array &$idleWatch,
        float $firstByteIdleSeconds,
        float $byteIdleSeconds,
        ?callable $callback
    ): callable {
        $lastHeartbeatAt = \microtime(true);
        return static function (
            mixed $curl,
            float $downloadTotal,
            float $downloadNow,
            float $uploadTotal,
            float $uploadNow
        ) use (&$idleWatch, $firstByteIdleSeconds, $byteIdleSeconds, $callback, &$lastHeartbeatAt): int {
            $now = \microtime(true);
            // BUG-359：字节静默死刑优先判定——流死了就不用再喂心跳了
            $threshold = $idleWatch['everBytes'] ? $byteIdleSeconds : $firstByteIdleSeconds;
            if (($now - $idleWatch['lastByteAt']) >= $threshold) {
                // 打 killed 标记——CURLE_ABORTED_BY_CALLBACK 错误文本无判别力，
                // 调用方据此覆写为 empty_stream_idle 语义供 failover 分类器识别
                $idleWatch['killed'] = true;
                // 返回非零 → curl 以 CURLE_ABORTED_BY_CALLBACK 中断传输
                return 1;
            }
            if ($callback !== null && ($now - $lastHeartbeatAt) >= 5.0) {
                $callback('');
                $lastHeartbeatAt = $now;
            }

            return 0;
        };
    }

    /**
     * @param string $url
     * @param string $apiKey
     * @param array $data
     * @param array $proxyInfo
     * @param int $timeout
     * @param int|null $lowSpeedTime
     * @return \CurlHandle|false
     */
    private function initCurl(
        string $url,
        string $apiKey,
        array $data,
        array $proxyInfo,
        int $timeout,
        ?int $lowSpeedTime = null,
        ?int $connectTimeout = null
    ): \CurlHandle|false
    {
        $payload = $this->encodeJsonRequestPayload($data);
        $ch = curl_init($url);
        
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
            'Content-Length: ' . strlen($payload),
            'Authorization: Bearer ' . $apiKey,
        ]);
        // 根据模型配置设置超时（秒）；0 表示不限制
        $timeout = max(0, (int)$timeout);
        $lowSpeedTime = $lowSpeedTime === null
            ? ProviderTimeoutPolicy::resolveLowSpeedTime($timeout)
            : \max(0, $lowSpeedTime);
        $resolvedConnectTimeout = $connectTimeout === null
            ? ProviderTimeoutPolicy::resolveConnectTimeout([], $timeout)
            : \max(0, $connectTimeout);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        // 连接超时单独设置，防止长时间卡在连接阶段（默认不超过60秒；翻译可传更短值）
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $resolvedConnectTimeout);
        if ($lowSpeedTime > 0) {
            curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1);
            curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, $lowSpeedTime);
        }
        
        // SSL配置：在Windows本地开发环境中，可能需要跳过SSL验证
        // 生产环境建议配置正确的CA证书包
        $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
        if ($isWindows) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            // Windows 双栈网络可能导致 IPv6 超时，强制使用 IPv4
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        } else {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        }

        // 代理配置
        if (!empty($proxyInfo['enabled'])) {
            $proxy = $proxyInfo['host'] . ':' . $proxyInfo['port'];
            curl_setopt($ch, CURLOPT_PROXY, $proxy);
            
            if (!empty($proxyInfo['username']) && !empty($proxyInfo['password'])) {
                curl_setopt($ch, CURLOPT_PROXYUSERPWD, $proxyInfo['username'] . ':' . $proxyInfo['password']);
            }
        }

        return $ch;
    }

    /**
     * @param array<string,mixed> $data
     */
    private function encodeJsonRequestPayload(array $data): string
    {
        $payload = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($payload) || $payload === '') {
            throw new Exception('AI API request payload JSON encode failed: ' . json_last_error_msg());
        }

        return $payload;
    }

    private function applyExecutionTimeLimit(int $timeout): void
    {
        $limit = ProviderTimeoutPolicy::resolveExecutionTimeLimit($timeout);
        if ($limit !== null) {
            @set_time_limit($limit);
        }
    }

    /**
     * 获取API密钥
     * 
     * @param array $config
     * @return string
     */
    private function getApiKey(array $config): string
    {
        // 优先使用环境变量
        if (!empty($config['api_key_env'])) {
            $envKey = getenv($config['api_key_env']);
            if ($envKey) {
                return $envKey;
            }
        }

        // 使用配置中的密钥
        return $config['api_key'] ?? '';
    }

    /**
     * 本地/自定义 OpenAI 兼容端点允许空 Key（占位 Bearer），云厂商仍强制要求密钥
     */
    private function resolveApiKeyForRequest(array $config, AiModel $model): string
    {
        $apiKey = trim((string)$this->getApiKey($config));
        if ($apiKey !== '') {
            return $apiKey;
        }

        $supplier = strtolower(trim((string)$model->getData(AiModel::schema_fields_SUPPLIER)));
        $source = (string)$model->getData(AiModel::schema_fields_MODEL_SOURCE);
        if (
            $source === AiModel::SOURCE_LOCAL
            || $supplier === 'custom_draft'
            || VendorConfigManager::isCustomProvider($supplier)
        ) {
            return 'local';
        }

        return '';
    }

    /**
     * 估算token数量
     * 
     * @param string $text
     * @return int
     */
    private function estimateTokens(string $text): int
    {
        // 简单估算：英文约4字符=1token，中文约1.5字符=1token
        $englishChars = preg_match_all('/[a-zA-Z0-9\s]/', $text);
        $otherChars = mb_strlen($text) - $englishChars;
        
        return (int)ceil($englishChars / 4 + $otherChars / 1.5);
    }

    /**
     * 检查模型支持
     * 
     * @param string $modelCode
     * @return bool
     */
    public function supports(string $modelCode): bool
    {
        // 支持OpenAI和兼容OpenAI API的模型（如DeepSeek等，但不包括Claude，Claude使用AnthropicProvider）
        return str_contains($modelCode, 'gpt')
            || str_contains($modelCode, 'openai')
            || str_contains($modelCode, 'gpt-image')
            || str_contains($modelCode, 'dall-e')
            || str_contains($modelCode, 'deepseek')
            || str_starts_with($modelCode, 'o1-')
            || str_starts_with($modelCode, 'o3-')
            || str_starts_with($modelCode, 'o4-');
    }

    /**
     * 获取供应商代码
     * 
     * @return string
     */
    public function getProviderCode(): string
    {
        return 'openai';
    }

    /**
     * 获取该供应商支持的模型列表
     * 
     * @return array
     */
    public function getSupportedModels(): array
    {
        return VendorConfigManager::getProviderModels($this->getProviderCode());
    }

    /**
     * 获取超时错误消息
     * 
     * @param int $timeout 超时时间（秒）
     * @return string 友好的错误消息（纯文本，不包含HTML标签）
     */
    private function getTimeoutErrorMessage(int $timeout): string
    {
        // 生成纯文本错误消息，去除所有HTML标签
        $message = '';
        if ($timeout > 0) {
            $message = sprintf(
                __('AI请求超时（已设置超时时间为 %d 秒）。这可能是因为：1) 网络连接较慢；2) AI服务响应较慢；3) 请求内容较复杂。建议：1) 检查网络连接；2) 尝试增加超时时间设置；3) 简化请求内容；4) 稍后重试。'),
                $timeout
            );
        } else {
            $message = __('AI请求超时。这可能是因为：1) 网络连接较慢；2) AI服务响应较慢；3) 请求内容较复杂。建议：1) 检查网络连接；2) 尝试设置合理的超时时间；3) 简化请求内容；4) 稍后重试。');
        }
        
        // 去除所有HTML标签，只保留纯文本
        $message = strip_tags($message);
        // 解码HTML实体
        $message = html_entity_decode($message, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // 去除多余的空白字符
        // BUG-308（2026-12-03）：必须 /u——无 u 修饰符时 \s 走 locale ctype 表，
        // 进程一旦继承/钉定 UTF-8 locale（PHP 默认继承环境 LANG；macOS/Linux
        // 部署 shell 普遍 LANG=C.UTF-8，ConsoleEncoding 亦钉 C.UTF-8），glibc
        // UTF-8 locale 的 ctype 表把 0xa0 判为空白，逐字节匹配会吃掉三字节
        // CJK 字符的尾字节（因 e59ba0/加 e58aa0 等全谱系），产生的非法 UTF-8
        // 残骸入库时被替换成 ?——超时文案「这可能是? 为/尝试增? 超时」mojibake
        // 根因。/u 模式下 PCRE 按 Unicode 码点解析，0xa0 只是 因 的一部分不参与
        // 空白判定，locale 无影响。
        $message = trim(preg_replace('/\s+/u', ' ', (string)$message) ?? $message);

        return $message;
    }
}
