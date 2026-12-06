<?php
declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 作者：Admin
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 * 日期：<?= date('Y/m/d H:i:s') ?>

 */

namespace Weline\Ai\Service;

use Weline\Ai\Api\AgentCatalogInterface;
use Weline\Ai\Api\AgentInterface;
use Weline\Ai\Api\AgentSkillBindingInterface;
use Weline\Ai\Api\AgentModelExecutor;
use Weline\Ai\Api\AgentResult;
use Weline\Ai\Service\Agent\AgentExecutionContext;
use Weline\Ai\Api\AiModel as AgentModel;
use Weline\Ai\Exception\AiBillingException;
use Weline\Ai\Exception\AiTransportException;
use Weline\Ai\Exception\TranslationBusyException;
use Weline\Ai\Model\AiModel;
use Weline\Ai\Model\AiUsageLog;
use Weline\Ai\Model\Provider\Account;
use Weline\Ai\Model\Provider\UsageRecord;
use Weline\Ai\Service\DefaultModelManager;
use Weline\Ai\Service\AdapterScanner;
use Weline\Ai\Service\AgentScanner;
use Weline\Ai\Service\I18nIntegration;
use Weline\Ai\Service\Provider\ProviderFactory;
use Weline\Ai\Service\Provider\ProviderRuntime;
use Weline\Ai\Service\Provider\ImageGenerationProviderInterface;
use Weline\Ai\Service\Provider\ImageGenerationResponseNormalizer;
use Weline\Ai\Service\Provider\VendorConfigManager;
use Weline\Ai\Service\Provider\AccountService;
use Weline\Ai\Service\ConfigResolver;
use Weline\Ai\Service\Skill\AdapterSkillResolver;
use Weline\Ai\Service\Style\AdapterStyleResolver;
use Weline\Ai\Service\Style\StyleService;
use Weline\Ai\Helper\ErrorMessageHelper;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\App\Exception;
use Weline\Framework\App\Env;

/**
 * AI服务核心类
 * 
 * 功能：
 * - 提供统一的AI服务接口
 * - 支持多种服务模式（API和PHP静态方法）
 * - 集成场景适配器系统
 * - 支持模型选择和回退机制
 * - 提供多语言支持
 */
class AiService
{
    /**
     * 服务模式：API接口模式
     */
    public const MODE_API = 'api';
    
    /**
     * 服务模式：PHP服务模式
     */
    public const MODE_PHP = 'php';

    private const IDENTITY_ASSET_PROMPT_SUFFIX = "Generate one production-ready brand identity asset for a website logo or icon.\n"
        . "The image must contain only the logo/icon subject.\n"
        . "Do not render brand names, site names, initials, monograms, readable letters, pseudo text, slogans, labels, watermarks, UI text, or paragraph text.\n"
        . "Do not render a photo scene, wall mockup, app tile, screenshot, browser frame, poster, card background, decorative background, gradient background, room background, product scene, or full illustration scene.\n"
        . "The subject must be centered, clear, compact, and recognizable at small sizes.\n"
        . "Prefer a transparent PNG with real alpha background when the selected model supports it.\n"
        . "If real transparent PNG output is not supported by this model, generate the logo/icon on a clean, simple, high-contrast, removable background with the subject fully separated from the background.\n"
        . "Do not fail the image request only because native transparent background is unavailable. Return the best clean isolated logo/icon image so the application can normalize it locally.\n"
        . "Output must be suitable for automatic background removal, cropping, transparent padding, and final PNG normalization.";

    /**
     * @var AiModel
     */
    private AiModel $aiModel;

    /**
     * @var DefaultModelManager
     */
    private DefaultModelManager $defaultModelManager;

    /**
     * @var AdapterScanner
     */
    private AdapterScanner $adapterScanner;

    /**
     * @var I18nIntegration
     */
    private I18nIntegration $i18nIntegration;

    /**
     * @var ProviderFactory
     */
    private ProviderFactory $providerFactory;

    /**
     * @var AiUsageLog
     */
    private AiUsageLog $usageLog;

    /**
     * @var AccountService
     */
    private AccountService $accountService;

    /**
     * @var AgentScanner
     */
    private AgentScanner $agentScanner;

    /**
     * 构造函数
     * 
     * @param AiModel $aiModel
     * @param DefaultModelManager $defaultModelManager
     * @param AdapterScanner $adapterScanner
     * @param I18nIntegration $i18nIntegration
     * @param ProviderFactory $providerFactory
     * @param AiUsageLog $usageLog
     * @param AccountService $accountService
     * @param AgentScanner $agentScanner
     */
    public function __construct(
        AiModel $aiModel,
        DefaultModelManager $defaultModelManager,
        AdapterScanner $adapterScanner,
        I18nIntegration $i18nIntegration,
        ProviderFactory $providerFactory,
        AiUsageLog $usageLog,
        AccountService $accountService,
        AgentScanner $agentScanner
    ) {
        $this->aiModel = $aiModel;
        $this->defaultModelManager = $defaultModelManager;
        $this->adapterScanner = $adapterScanner;
        $this->i18nIntegration = $i18nIntegration;
        $this->providerFactory = $providerFactory;
        $this->usageLog = $usageLog;
        $this->accountService = $accountService;
        $this->agentScanner = $agentScanner;
    }

    private function applyResolvedConfigToModel(AiModel $model, array $resolvedConfig): void
    {
        $filteredConfig = [];
        foreach ($resolvedConfig as $key => $value) {
            if (is_scalar($value) || $value === null || is_array($value)) {
                $filteredConfig[$key] = $value;
            }
        }

        if ($filteredConfig === []) {
            return;
        }

        $model->setData(
            AiModel::schema_fields_CONFIG,
            json_encode(array_merge($model->getConfig(), $filteredConfig), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
        $model->setData(
            AiModel::schema_fields_PROVIDER_CONFIG,
            json_encode(array_merge($model->getProviderConfig(), $filteredConfig), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
    }

    /**
     * 生成文本内容（静态方法 - PHP服务模式）
     * 
     * @param string $prompt 提示词
     * @param string|null $modelCode 指定模型代码
     * @param string|null $scenarioCode 场景代码
     * @param string|null $locale 语言代码
     * @param array $params 额外参数
     * @return string
     * @throws Exception
     */
    public static function generateText(
        string $prompt, 
        ?string $modelCode = null, 
        ?string $scenarioCode = null, 
        ?string $locale = null,
        array $params = []
    ): string {
        /** @var AiService $instance */
        $instance = ObjectManager::getInstance(self::class);
        return $instance->generate($prompt, $modelCode, $scenarioCode, $locale, $params);
    }

    /**
     * 流式生成文本内容（静态方法 - PHP服务模式）
     * 
     * @param string $prompt 提示词
     * @param callable $callback 回调函数
     * @param string|null $modelCode 指定模型代码
     * @param string|null $scenarioCode 场景代码
     * @param string|null $locale 语言代码
     * @param array $params 额外参数
     * @return void
     * @throws Exception
     */
    public static function generateTextStream(
        string $prompt, 
        callable $callback, 
        ?string $modelCode = null, 
        ?string $scenarioCode = null, 
        ?string $locale = null,
        array $params = []
    ): void {
        /** @var AiService $instance */
        $instance = ObjectManager::getInstance(self::class);
        $instance->generateStream($prompt, $callback, $modelCode, $scenarioCode, $locale, $params);
    }

    /**
     * 检查是否默认启用流式输出
     * 
     * @return bool
     */
    public static function isStreamEnabled(): bool
    {
        $config = \Weline\Framework\App\Env::getInstance()->getModuleConfig('Weline_Ai');
        return $config['stream']['enabled'] ?? true; // 默认启用
    }

    /**
     * 获取流式输出配置
     * 
     * @return array
     */
    public static function getStreamConfig(): array
    {
        $config = \Weline\Framework\App\Env::getInstance()->getModuleConfig('Weline_Ai');
        return $config['stream'] ?? [
            'enabled' => true,
            'chunk_size' => 1024,
            'flush_interval' => 100,
        ];
    }

    /**
     * 生成文本内容（实例方法）
     * 
     * @param string $prompt 提示词
     * @param string|null $modelCode 指定模型代码
     * @param string|null $scenarioCode 场景代码
     * @param string|null $locale 语言代码
     * @param array $params 额外参数
     * @return string
     * @throws Exception
     */
    /**
     * Run independent AI subtasks and return a settled result map.
     *
     * Uses the local Fiber runner when multiple cooperative tasks are requested.
     *
     * @param array<string|int, callable(array<string,mixed>, string|int):mixed> $tasks
     * @param array<string, mixed> $options
     * @return array<string|int, array{status:string,result?:mixed,error?:\Throwable}>
     */
    public function supportsCooperativeConcurrency(int $concurrency): bool
    {
        return $concurrency > 1 && \class_exists(\Fiber::class);
    }

    public function runCooperativeSessionTasksSettled(array $tasks, array $options = []): array
    {
        if ($tasks === []) {
            return [];
        }

        $baseSessionId = \trim((string)($options['session_id'] ?? ''));
        $baseParams = \is_array($options['params'] ?? null) ? $options['params'] : [];
        $concurrency = \max(1, (int)($options['concurrency'] ?? 1));
        $settled = [];

        // Concurrent via FiberTaskRunner when concurrency > 1
        if ($concurrency > 1) {
            $wrapped = [];
            foreach ($tasks as $taskKey => $task) {
                if (!\is_callable($task)) {
                    throw new \InvalidArgumentException('Cooperative AI task must be callable.');
                }
                $childParams = $this->buildCooperativeChildSessionParams($baseParams, $baseSessionId, (string)$taskKey, $options);
                $wrapped[$taskKey] = static function () use ($task, $childParams, $taskKey): mixed {
                    return $task($childParams, $taskKey);
                };
            }
            $runner = new \Weline\Framework\Php\FiberTaskRunner(defaultConcurrency: $concurrency);
            foreach ($runner->runEvents($wrapped) as $taskKey => $event) {
                if (($event['status'] ?? '') === 'fulfilled') {
                    $settled[$taskKey] = [
                        'status' => 'fulfilled',
                        'result' => $event['result'] ?? null,
                    ];
                } else {
                    $settled[$taskKey] = [
                        'status' => 'rejected',
                        'error' => ($event['error'] ?? null) instanceof \Throwable
                            ? $event['error']
                            : new \RuntimeException('Cooperative AI task failed without an exception payload.'),
                    ];
                }
            }

            return $settled;
        }

        // Sequential fallback
        foreach ($tasks as $taskKey => $task) {
            if (!\is_callable($task)) {
                throw new \InvalidArgumentException('Cooperative AI task must be callable.');
            }

            try {
                $settled[$taskKey] = [
                    'status' => 'fulfilled',
                    'result' => $task($this->buildCooperativeChildSessionParams($baseParams, $baseSessionId, $taskKey, $options), $taskKey),
                ];
            } catch (\Throwable $throwable) {
                $settled[$taskKey] = [
                    'status' => 'rejected',
                    'error' => $throwable,
                ];
            }
        }

        return $settled;
    }

    /**
     * @param array<string, mixed> $baseParams
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function buildCooperativeChildSessionParams(array $baseParams, string $baseSessionId, string|int $taskKey, array $options): array
    {
        $params = $baseParams;
        $taskKeyString = \trim((string)$taskKey);
        if ($baseSessionId !== '') {
            $params['session_id'] = $this->buildCooperativeChildSessionId($baseSessionId, $taskKeyString);
            $params['cooperative_parent_session_id'] = $baseSessionId;
        }
        $params['cooperative_task_key'] = $taskKeyString;
        if (\array_key_exists('disable_conversation_history', $options)) {
            $params['disable_conversation_history'] = (bool)$options['disable_conversation_history'];
        }
        if (\array_key_exists('disable_conversation_persist', $options)) {
            $params['disable_conversation_persist'] = (bool)$options['disable_conversation_persist'];
        }

        return $params;
    }

    private function buildCooperativeChildSessionId(string $baseSessionId, string $taskKey): string
    {
        $safeBase = \preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', \trim($baseSessionId)) ?? '';
        $safeBase = \trim($safeBase, '._-');
        if ($safeBase === '') {
            $safeBase = 'ai';
        }
        $hash = \substr(\sha1($baseSessionId . '|' . $taskKey), 0, 16);

        return $safeBase . '.task.' . $hash;
    }

    /**
     * Chat/tool-loop response used by AgentEngine.
     * Prompt may be empty when the transcript is in $params['messages'].
     *
     * @param array<string, mixed> $params
     * @return array{content: string, tool_calls: list<mixed>, model: string}
     */
    public function generateStructured(
        string $prompt,
        ?string $modelCode = null,
        ?string $scenarioCode = null,
        array $params = []
    ): array {
        $text = trim($prompt);
        if ($text === '') {
            $messages = is_array($params['messages'] ?? null) ? $params['messages'] : [];
            $parts = [];
            foreach ($messages as $message) {
                if (!is_array($message)) {
                    continue;
                }
                $role = trim((string)($message['role'] ?? 'user'));
                $content = trim((string)($message['content'] ?? ''));
                if ($content === '') {
                    continue;
                }
                $parts[] = ($role !== '' ? $role : 'user') . ":\n" . $content;
            }
            $text = implode("\n\n", $parts);
        }
        if ($text === '') {
            throw new Exception((string)__('消息不能为空'));
        }

        $isBackend = (bool)($params['is_backend'] ?? true);
        $raw = null;
        try {
            $content = $this->generate(
                $text,
                $modelCode,
                $scenarioCode,
                null,
                $params,
                null,
                $isBackend,
                $raw
            );
        } catch (Exception $exception) {
            // Agent roles default scenario "agent" is applied inside AgentEngine already.
            // If the AI scanner has no matching adapter, still complete the chat turn.
            if ($scenarioCode && str_contains($exception->getMessage(), '场景适配器不存在')) {
                $content = $this->generate(
                    $text,
                    $modelCode,
                    null,
                    null,
                    $params,
                    null,
                    $isBackend,
                    $raw
                );
            } else {
                throw $exception;
            }
        }

        return [
            'content' => $content,
            'reasoning_content' => (string)($raw['reasoning_content'] ?? ''),
            'tool_calls' => is_array($raw['tool_calls'] ?? null) ? $raw['tool_calls'] : [],
            'assistant_message' => is_array($raw['assistant_message'] ?? null) ? $raw['assistant_message'] : null,
            'assistant_content' => $raw['assistant_content'] ?? null,
            'model' => (string)($raw['model'] ?? $modelCode ?? ''),
            // 上游真实 usage 透传（BUG-145）：含 prompt_tokens_details.cached_tokens
            // 缓存命中量——记账层据此告别纯估算，成本经济学/缓存命中率可观测
            'usage' => is_array($raw['usage'] ?? null) ? $raw['usage'] : [],
        ];
    }

    public function generate(
        string $prompt,
        ?string $modelCode = null,
        ?string $scenarioCode = null,
        ?string $locale = null,
        array $params = [],
        ?int $userId = null,
        bool $isBackend = false,
        ?array &$rawResult = null
    ): string {
        // 1. 模型选择
        $model = $this->selectModel($modelCode, $scenarioCode);
        if (!$model) {
            $reason = $this->getModelSelectionFailureReason($modelCode, $scenarioCode);
            throw new Exception($reason);
        }

        // 2. 配置解析
        $configResolver = ObjectManager::getInstance(ConfigResolver::class);
        $userConfig = $params['user_config'] ?? [];
        // 解析测试模式（多来源并规范化）：
        // - 顶层 params['test_mode']
        // - user_config['test_mode']
        // 支持 true/false、'1'/'0'、'true'/'false'
        $isTestMode = false;
        if (array_key_exists('test_mode', $params)) {
            $isTestMode = in_array($params['test_mode'], [true, 1, '1', 'true', 'TRUE'], true);
        } elseif (isset($userConfig['test_mode'])) {
            $isTestMode = in_array($userConfig['test_mode'], [true, 1, '1', 'true', 'TRUE'], true);
        }
        if ($isTestMode) {
            $userConfig['test_mode'] = true;
        } else {
            // 避免脏值残留
            if (isset($userConfig['test_mode'])) {
                unset($userConfig['test_mode']);
            }
        }
        $resolvedConfig = $configResolver->resolveConfig(
            $model->getModelCode(), 
            $userConfig, 
            $userId, 
            $isBackend
        );

        // 3. 前端用户余额检查
        if (!$isBackend && $userId) {
            $estimatedTokens = $this->estimateTokens($prompt);
            if (!$configResolver->checkUserBalance($userId, $model->getModelCode(), $estimatedTokens)) {
                throw new Exception('用户余额不足，请充值后使用');
            }
        }

        $params['admin_user_id'] = $userId;

        // 4. 场景适配器处理
        $adaptedPrompt = $this->applyScenarioAdapter($prompt, $scenarioCode, $params);

        // 5. 语言验证
        if ($locale && !$this->i18nIntegration->isLocaleSupported($locale)) {
            throw new Exception("不支持的语言: {$locale}");
        }

        // 6. 调用AI模型API
        $params['resolved_config'] = $resolvedConfig;
        $params['scenario_code'] = $scenarioCode;
        $params['locale'] = $locale;
        // TranslationService and other callers pass timeout_seconds; providers read timeout.
        if (isset($params['timeout_seconds']) && (int)$params['timeout_seconds'] > 0 && !\array_key_exists('timeout', $params)) {
            $params['timeout'] = (int)$params['timeout_seconds'];
        }
        $response = $this->callModelApi($model, $adaptedPrompt, $params, $rawResult);

        // 7. 场景适配器后处理
        $processedResponse = $this->processScenarioResponse($response, $scenarioCode, $params);

        // 8. 语言处理
        if ($locale) {
            $processedResponse = $this->processLanguageResponse($processedResponse, $locale);
        }

        // 9. 记录使用情况
        $this->recordUsage($model, $adaptedPrompt, $processedResponse, $userId, $isBackend);

        return $processedResponse;
    }

    /**
     * @return array<string,mixed>
     * @throws Exception
     */
    public function generateImage(
        string $prompt,
        ?string $modelCode = null,
        ?string $scenarioCode = null,
        array $params = []
    ): array {
        $model = $this->selectModel($modelCode, $scenarioCode, AiModel::PRIMARY_MODALITY_TEXT_TO_IMAGE);
        if (!$model) {
            if ($modelCode === null && $scenarioCode !== null && \trim($scenarioCode) !== '') {
                throw new Exception('Scenario adapter "' . $scenarioCode . '" must bind an active text2image model. Image generation will not fallback to global/default models.');
            }
            throw new Exception('未配置可用的 text2image 模型，图片生成不会回退到 text2text 模型');
        }

        $configResolver = ObjectManager::getInstance(ConfigResolver::class);
        $userConfig = is_array($params['user_config'] ?? null) ? $params['user_config'] : [];
        if (array_key_exists('allow_zero_balance_provider', $params)) {
            $userConfig['allow_zero_balance_provider'] = $params['allow_zero_balance_provider'];
        }
        $resolvedConfig = $configResolver->resolveConfig(
            $model->getModelCode(),
            $userConfig,
            isset($params['user_id']) ? (int)$params['user_id'] : null,
            (bool)($params['is_backend'] ?? true),
            $model
        );
        $this->applyResolvedConfigToModel($model, $resolvedConfig);
        $params['resolved_config'] = $resolvedConfig;
        if ($scenarioCode !== null && \trim($scenarioCode) !== '') {
            $params['scenario_code'] = \trim($scenarioCode);
            $prompt = $this->applyScenarioAdapter($prompt, $scenarioCode, $params);
        }
        // Callers such as PageBuilder keep target_size as the rendered contract and
        // omit provider `size`. Derive a provider-safe request size from aspect geometry.
        $params['size'] = (new Image\ImageGenerationSizeResolver())->resolve(
            $params,
            $model->getModelCode()
        );

        $intent = $this->prepareImageIdentityAssetIntent($prompt, $params, $model, $resolvedConfig);
        $prompt = $intent['prompt'];
        $params = $intent['params'];
        $semanticMetadata = $intent['metadata'];

        $provider = $this->providerFactory->getProvider($model);
        if (!$provider instanceof ImageGenerationProviderInterface) {
            throw new Exception(__('模型 "%{1}" 的供应商未实现图片生成接口', [$model->getModelCode()]));
        }

        try {
            $providerResult = $provider->generateImage($model, $prompt, $params);
        } catch (\Throwable $throwable) {
            if (
                !empty($semanticMetadata['requested_transparent_background'])
                && !empty($semanticMetadata['native_transparent_background'])
                && $this->isNativeTransparencyUnsupportedError($throwable->getMessage())
            ) {
                $fallbackParams = $this->removeNativeTransparencyRequestParams(
                    $params,
                    $this->resolveTransparentBackgroundParameter($params, $params['resolved_config'] ?? [])
                );
                $semanticMetadata['native_transparent_background'] = false;
                $semanticMetadata['native_transparency_error'] = $throwable->getMessage();
                $providerResult = $provider->generateImage($model, $prompt, $fallbackParams);
            } else {
                throw $throwable;
            }
        }

        return $this->applyImageGenerationSemanticMetadata(
            $this->normalizeImageGenerationResult($providerResult, $model),
            $semanticMetadata
        );
    }

    /**
     * @return array<string,mixed>|null
     */
    public function resolveModel(
        ?string $modelCode = null,
        ?string $scenarioCode = null,
        string $primaryModality = AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT
    ): ?array {
        $model = $this->selectModel($modelCode, $scenarioCode, $primaryModality);
        return $model ? $this->modelToArray($model) : null;
    }

    /**
     * 场景就绪只读检查：适配器是否启用、能否解析到可用模型。
     *
     * @param list<string> $requiredCapabilities 预留能力清单（当前仅做非空记录，不阻断）
     * @return array{ready:bool,code:string,scenario_code:string,primary_modality?:string,model?:array<string,mixed>,capabilities?:list<string>}
     */
    public function inspectScenarioReadiness(
        string $scenarioCode,
        string $primaryModality = AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT,
        array $requiredCapabilities = [],
    ): array {
        $scenarioCode = \trim($scenarioCode);
        $primaryModality = \trim($primaryModality) !== ''
            ? \trim($primaryModality)
            : AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT;
        if ($scenarioCode === '') {
            return [
                'ready' => false,
                'code' => 'ADAPTER_UNAVAILABLE',
                'scenario_code' => '',
                'primary_modality' => $primaryModality,
            ];
        }

        $bindings = $this->getAdapterModelBindings($scenarioCode);
        if ($bindings === []) {
            return [
                'ready' => false,
                'code' => 'ADAPTER_UNAVAILABLE',
                'scenario_code' => $scenarioCode,
                'primary_modality' => $primaryModality,
            ];
        }

        $model = $this->resolveModel(null, $scenarioCode, $primaryModality);
        if ($model === null) {
            return [
                'ready' => false,
                'code' => 'MODEL_UNAVAILABLE',
                'scenario_code' => $scenarioCode,
                'primary_modality' => $primaryModality,
                'capabilities' => \array_values(\array_filter(\array_map('strval', $requiredCapabilities))),
            ];
        }

        // Binding an active model is not enough: generateImage/chat still need a
        // resolvable provider api_key/base_url. Surface that here so PageBuilder
        // readiness gates fail closed instead of enqueueing doomed asset jobs.
        $modelCode = \trim((string)($model['model_code'] ?? ''));
        if ($modelCode !== '') {
            try {
                ObjectManager::getInstance(ConfigResolver::class)->resolveConfig(
                    $modelCode,
                    [],
                    null,
                    true,
                );
            } catch (\Throwable) {
                return [
                    'ready' => false,
                    'code' => 'PROVIDER_CONFIG_UNAVAILABLE',
                    'scenario_code' => $scenarioCode,
                    'primary_modality' => $primaryModality,
                    'model' => $model,
                    'capabilities' => \array_values(\array_filter(\array_map('strval', $requiredCapabilities))),
                ];
            }
        }

        return [
            'ready' => true,
            'code' => 'OK',
            'scenario_code' => $scenarioCode,
            'primary_modality' => $primaryModality,
            'model' => $model,
            'capabilities' => \array_values(\array_filter(\array_map('strval', $requiredCapabilities))),
        ];
    }

    /**
     * 使用场景绑定的多模态模型分析一张图片（视觉审查）。
     *
     * 通过 OpenAI 兼容的多模态 message（data URL）传递图片；场景适配器
     * 负责在 instruction 上追加审查契约并要求纯 JSON 输出。
     *
     * @param array<string,mixed> $context 场景适配器参数（asset_policy、allowed_texts、ocr_text 等）
     * @return array{success: bool, analysis?: array<string,mixed>, model?: array<string,mixed>, response_sha256?: string, message?: string, raw?: string}
     * @throws Exception
     */
    public function analyzeImage(
        string $scenarioCode,
        string $imageBytes,
        string $mimeType,
        string $instruction,
        array $context = []
    ): array {
        $scenarioCode = trim($scenarioCode);
        if ($scenarioCode === '') {
            throw new Exception('analyzeImage 需要 scenario_code');
        }
        if ($imageBytes === '') {
            throw new Exception('analyzeImage 需要非空的 image_bytes');
        }

        $model = $this->selectModel(null, $scenarioCode);
        if (!$model || !$this->modelDeclaresVisionCapability($model)) {
            $visionModel = $this->selectVisionCapableModel($scenarioCode);
            if ($visionModel) {
                $model = $visionModel;
            }
        }
        if (!$model) {
            throw new Exception($this->getModelSelectionFailureReason(null, $scenarioCode));
        }
        if (!$this->modelDeclaresVisionCapability($model)) {
            throw new Exception(
                'analyzeImage 需要具备 vision 能力的模型，当前解析到：' . $model->getModelCode()
            );
        }

        $params = $context;
        $params['is_backend'] = true;
        $params['allow_zero_balance_provider'] = (bool)($params['allow_zero_balance_provider'] ?? true);
        $params['scenario_code'] = $scenarioCode;
        $params['request_type'] = 'vision_analysis';
        if (isset($context['timeout_seconds']) && (int)$context['timeout_seconds'] > 0) {
            $params['timeout'] = (int)$context['timeout_seconds'];
        }

        $configResolver = ObjectManager::getInstance(ConfigResolver::class);
        $params['resolved_config'] = $configResolver->resolveConfig($model->getModelCode(), [], null, true);

        $adaptedPrompt = $this->applyScenarioAdapter($instruction, $scenarioCode, $params);
        $mimeType = trim($mimeType) !== '' ? trim($mimeType) : 'image/png';
        $params['messages'] = [[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => $adaptedPrompt],
                [
                    'type' => 'image_url',
                    'image_url' => ['url' => 'data:' . $mimeType . ';base64,' . base64_encode($imageBytes)],
                ],
            ],
        ]];

        $response = $this->callModelApi($model, $adaptedPrompt, $params);
        $response = $this->processScenarioResponse($response, $scenarioCode, $params);

        $analysis = $this->extractJsonObjectFromResponse($response);
        if ($analysis === null) {
            return [
                'success' => false,
                'message' => 'Vision analysis response contained no valid JSON object.',
                'model' => $this->modelToArray($model),
                'raw' => mb_substr($response, 0, 2000, 'UTF-8'),
            ];
        }

        return [
            'success' => true,
            'analysis' => $analysis,
            'model' => $this->modelToArray($model),
            'response_sha256' => hash('sha256', $response),
        ];
    }

    private function modelDeclaresVisionCapability(AiModel $model): bool
    {
        $capabilities = $model->getCapabilities();
        if (!\is_array($capabilities) || $capabilities === []) {
            $code = \strtolower($model->getModelCode() . ' ' . (string)$model->getName());

            return \preg_match('/(?:^|[^a-z])(?:vl|vision)(?:[^a-z]|$)/', $code) === 1;
        }
        foreach ($capabilities as $key => $value) {
            $token = \strtolower(\trim(\is_int($key) ? (string)$value : (string)$key));
            if (\in_array($token, ['vision', 'multimodal', 'image2text', 'image_to_text'], true)) {
                if (\is_int($key)) {
                    return true;
                }

                return $value === true
                    || $value === 1
                    || $value === '1'
                    || \strtolower(\trim((string)$value)) === 'true';
            }
        }

        return false;
    }

    private function selectVisionCapableModel(?string $scenarioCode): ?AiModel
    {
        if ($scenarioCode) {
            $candidate = $this->selectModel(null, $scenarioCode);
            if ($candidate && $this->modelDeclaresVisionCapability($candidate)) {
                return $candidate;
            }
        }

        $items = $this->aiModel->reset()
            ->where(AiModel::schema_fields_IS_ACTIVE, 1)
            ->select()
            ->fetch();
        foreach ($this->iterableItems($items) as $model) {
            if ($model instanceof AiModel && $this->modelDeclaresVisionCapability($model)) {
                return $model;
            }
        }

        return null;
    }

    /**
     * 从模型响应中提取第一个 JSON 对象（容忍 markdown 代码块包裹）。
     *
     * @return array<string,mixed>|null
     */
    private function extractJsonObjectFromResponse(string $response): ?array
    {
        $response = trim($response);
        if ($response === '') {
            return null;
        }
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/su', $response, $matches) === 1) {
            $response = $matches[1];
        }
        $start = strpos($response, '{');
        $end = strrpos($response, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $decoded = json_decode(substr($response, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function listModels(?string $primaryModality = null): array
    {
        $items = $this->aiModel->reset()
            ->where(AiModel::schema_fields_IS_ACTIVE, 1)
            ->select()
            ->fetch();

        $models = [];
        foreach ($this->iterableItems($items) as $model) {
            if (!$model instanceof AiModel) {
                continue;
            }
            if ($primaryModality !== null && !$model->supportsPrimaryModality($primaryModality)) {
                continue;
            }
            $models[] = $this->modelToArray($model);
        }

        return $models;
    }

    /**
     * @return array<string,string>
     */
    public function getAdapterModelBindings(string $scenarioCode): array
    {
        $adapter = ObjectManager::getInstance(\Weline\Ai\Model\AiScenarioAdapter::class)
            ->reset()
            ->where(\Weline\Ai\Model\AiScenarioAdapter::schema_fields_CODE, $scenarioCode)
            ->where(\Weline\Ai\Model\AiScenarioAdapter::schema_fields_IS_ACTIVE, 1)
            ->find()
            ->fetch();

        if (!$adapter || !$adapter->getId()) {
            return [];
        }

        return $adapter->getModelBindings();
    }

    /**
     * 流式生成文本内容（实例方法）
     * 
     * @param string $prompt 提示词
     * @param callable $callback 回调函数
     * @param string|null $modelCode 指定模型代码
     * @param string|null $scenarioCode 场景代码
     * @param string|null $locale 语言代码
     * @param array $params 额外参数
     * @return void
     * @throws Exception
     */
    public function generateStream(
        string $prompt, 
        callable $callback, 
        ?string $modelCode = null, 
        ?string $scenarioCode = null, 
        ?string $locale = null,
        array $params = []
    ): void {
        // 1. 模型选择
        $model = $this->selectModel($modelCode, $scenarioCode);
        if (!$model) {
            $reason = $this->getModelSelectionFailureReason($modelCode, $scenarioCode);
            throw new Exception($reason);
        }

        $params['admin_user_id'] = $params['admin_user_id'] ?? null;

        // 2. 场景适配器处理
        $adaptedPrompt = $this->applyScenarioAdapter($prompt, $scenarioCode, $params);

        // 3. 语言验证
        if ($locale && !$this->i18nIntegration->isLocaleSupported($locale)) {
            throw new Exception("不支持的语言: {$locale}");
        }

        // 4. 流式调用AI模型API
        $this->callModelApiStream($model, $adaptedPrompt, $callback, $scenarioCode, $locale, $params);
    }

    /**
     * 选择合适的模型
     * 
     * @param string|null $modelCode 指定模型代码
     * @param string|null $scenarioCode 场景代码
     * @return AiModel|null
     */
    private function selectModel(?string $modelCode, ?string $scenarioCode, string $primaryModality = AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT): ?AiModel
    {
        $model = null;
        $primaryModality = AiModel::normalizePrimaryModality($primaryModality);
        
        // 1. 如果指定了模型代码，优先使用
        if ($modelCode) {
            // 优先取已激活模型
            $model = $this->aiModel->reset()
                ->where(AiModel::schema_fields_MODEL_CODE, $modelCode)
                ->where(AiModel::schema_fields_IS_ACTIVE, 1)
                ->find()
                ->fetch();

            if (!$model->getId()) {
                // 若未激活，则放宽激活限制，用于连接测试等场景
                $model = $this->aiModel->reset()
                    ->where(AiModel::schema_fields_MODEL_CODE, $modelCode)
                    ->find()
                    ->fetch();
            }

            if ($model && $model->getId() && !$model->supportsPrimaryModality($primaryModality)) {
                $model = null;
            }
        }

        // 2. 根据场景适配器配置的默认模型选择（ai_scenario_adapter.default_model）
        if (!$model || !$model->getId()) {
            if ($scenarioCode) {
                $adapterDefaultModelCode = null;
                $adapter = ObjectManager::getInstance(\Weline\Ai\Model\AiScenarioAdapter::class)
                    ->reset()
                    ->where(\Weline\Ai\Model\AiScenarioAdapter::schema_fields_CODE, $scenarioCode)
                    ->where(\Weline\Ai\Model\AiScenarioAdapter::schema_fields_IS_ACTIVE, 1)
                    ->find()
                    ->fetch();
                if ($adapter && $adapter->getId()) {
                    $adapterDefaultModelCode = $adapter->getModelBinding($primaryModality);
                    if (!$adapterDefaultModelCode && $primaryModality === AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT) {
                        $adapterDefaultModelCode = (string)$adapter->getData(\Weline\Ai\Model\AiScenarioAdapter::schema_fields_DEFAULT_MODEL);
                    }
                }
                if ($adapterDefaultModelCode) {
                    $model = $this->aiModel->reset()
                        ->where(AiModel::schema_fields_MODEL_CODE, $adapterDefaultModelCode)
                        ->where(AiModel::schema_fields_IS_ACTIVE, 1)
                        ->find()
                        ->fetch();
                }
                if ($primaryModality !== AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT && !$modelCode) {
                    return ($model && $model->getId() && $model->supportsPrimaryModality($primaryModality)) ? $model : null;
                }
            }
        }

        // 3. 根据场景代码在默认模型配置表中的配置选择（ai_default_model）
        if ((!$model || !$model->getId()) && $primaryModality === AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT) {
            if ($scenarioCode) {
                $model = $this->defaultModelManager->getDefaultModel($scenarioCode);
            }
        }

        // 4. 使用全局默认模型
        if (!$model || !$model->getId()) {
            if ($primaryModality === AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT) {
                $model = $this->defaultModelManager->getDefaultModel(DefaultModelManager::SERVICE_TYPE_DEFAULT);
            } else {
                $model = $this->aiModel->reset()
                    ->where(AiModel::schema_fields_IS_ACTIVE, 1)
                    ->where(AiModel::schema_fields_PRIMARY_MODALITY, $primaryModality)
                    ->where(AiModel::schema_fields_IS_DEFAULT, 1)
                    ->find()
                    ->fetch();
            }
        }

        // 5. 如果找不到默认模型，使用任意一个已激活的默认标记模型
        if (!$model || !$model->getId()) {
            $query = $this->aiModel->reset()
                ->where(AiModel::schema_fields_IS_ACTIVE, 1)
                ->where(AiModel::schema_fields_PRIMARY_MODALITY, $primaryModality);
            if ($primaryModality === AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT) {
                $query->where(AiModel::schema_fields_IS_DEFAULT, 1);
            }
            $model = $query->find()->fetch();
        }

        // 6. 如果找到模型，用 config 覆盖 provider_config（读取时覆盖，不保存到数据库）
        if ($model && $model->getId()) {
            $this->mergeConfigToProviderConfig($model);
            return $model;
        }

        return null;
    }
    
    /**
     * 将模型的 config 配置合并到 provider_config 中（读取时覆盖）
     * config 的值会覆盖 provider_config 的对应键
     * 
     * @param AiModel $model
     * @return void
     */
    private function mergeConfigToProviderConfig(AiModel $model): void
    {
        $config = $model->getConfig();
        $providerConfig = $model->getProviderConfig();
        
        // 如果 config 不为空，用 config 的值覆盖 provider_config 的对应键
        if (!empty($config)) {
            // 合并配置：config 的值覆盖 provider_config 的值
            $mergedProviderConfig = array_merge($providerConfig, $config);
            // 更新 provider_config（仅在内存中，不保存到数据库）
            $model->setData(AiModel::schema_fields_PROVIDER_CONFIG, json_encode($mergedProviderConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function modelToArray(AiModel $model): array
    {
        return [
            'id' => $model->getId(),
            'model_code' => $model->getModelCode(),
            'name' => $model->getName(),
            'supplier' => $model->getSupplier(),
            'primary_modality' => $model->getPrimaryModality(),
            'capabilities' => $model->getCapabilities(),
            'is_active' => $model->getIsActive(),
            'is_default' => $model->getIsDefault(),
        ];
    }

    /**
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function normalizeImageGenerationResult(array $result, AiModel $model): array
    {
        return ImageGenerationResponseNormalizer::normalize($result, (string)$model->getModelCode());
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $resolvedConfig
     * @return array{prompt:string,params:array<string,mixed>,metadata:array<string,mixed>}
     */
    private function prepareImageIdentityAssetIntent(string $prompt, array $params, AiModel $model, array $resolvedConfig): array
    {
        $requestedTransparent = $this->isTruthy($params['identity_transparent_png_required'] ?? null)
            || $this->isTruthy($params['transparent_png_required'] ?? null)
            || $this->isTruthy($params['requested_transparent_background'] ?? null);
        $identityAsset = $requestedTransparent || $this->isTruthy($params['identity_asset'] ?? null);

        if (!$identityAsset) {
            return [
                'prompt' => $prompt,
                'params' => $params,
                'metadata' => [],
            ];
        }

        $role = $this->resolveIdentityAssetRole($params);
        $nativeTransparency = $requestedTransparent
            && $this->modelSupportsNativeTransparentBackground($model, $params, $resolvedConfig);

        $hadOutputFormat = array_key_exists('output_format', $params);

        $params['identity_asset'] = true;
        $params['identity_asset_role'] = $role;
        $params['requested_transparent_background'] = $requestedTransparent;

        if ($requestedTransparent && $nativeTransparency) {
            $backgroundParam = $this->resolveTransparentBackgroundParameter($params, $resolvedConfig);
            $params[$backgroundParam] = $this->resolveTransparentBackgroundValue($params, $resolvedConfig);
            // 默认 WebP（含 alpha）；调用方显式 output_format 时尊重已有值。
            if (!$hadOutputFormat) {
                $params['output_format'] = 'webp';
            } else {
                $params['output_format'] = $this->normalizeIdentityOutputFormat((string)$params['output_format']);
            }
        } elseif ($requestedTransparent) {
            $params = $this->removeNativeTransparencyRequestParams(
                $params,
                $this->resolveTransparentBackgroundParameter($params, $resolvedConfig)
            );
            if (!$hadOutputFormat) {
                unset($params['output_format']);
            }
        }

        $resolvedFormat = isset($params['output_format'])
            ? $this->normalizeIdentityOutputFormat((string)$params['output_format'])
            : 'webp';

        return [
            'prompt' => $this->appendIdentityAssetPromptRules($prompt),
            'params' => $params,
            'metadata' => [
                'requested_transparent_background' => $requestedTransparent,
                'native_transparent_background' => $nativeTransparency,
                'output_format' => $resolvedFormat,
                'identity_asset' => true,
                'identity_asset_role' => $role,
                'native_transparency_error' => '',
            ],
        ];
    }

    private function normalizeIdentityOutputFormat(string $format): string
    {
        $format = strtolower(trim($format));
        return in_array($format, ['png', 'webp'], true) ? $format : 'webp';
    }

    private function appendIdentityAssetPromptRules(string $prompt): string
    {
        if (str_contains($prompt, 'Generate one production-ready brand identity asset for a website logo or icon.')) {
            return $prompt;
        }

        return rtrim($prompt) . "\n\n" . self::IDENTITY_ASSET_PROMPT_SUFFIX;
    }

    /**
     * @param array<string,mixed> $params
     */
    private function resolveIdentityAssetRole(array $params): string
    {
        foreach (['identity_asset_role', 'asset_role', 'image_role', 'role', 'usage', 'purpose', 'slot', 'target', 'path', 'file_name'] as $key) {
            if (!isset($params[$key]) || !is_scalar($params[$key])) {
                continue;
            }
            $value = strtolower(trim((string)$params[$key]));
            if ($value === '') {
                continue;
            }
            if (str_contains($value, 'favicon') || str_contains($value, 'icon')) {
                return 'icon';
            }
            if (str_contains($value, 'logo')) {
                return 'logo';
            }
        }

        return 'logo';
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $resolvedConfig
     */
    private function modelSupportsNativeTransparentBackground(AiModel $model, array $params, array $resolvedConfig): bool
    {
        foreach ([
            $params['supports_transparent_background'] ?? null,
            $params['native_transparent_background_supported'] ?? null,
            $resolvedConfig['supports_transparent_background'] ?? null,
            $resolvedConfig['native_transparent_background_supported'] ?? null,
        ] as $value) {
            if ($value !== null) {
                return $this->isTruthy($value);
            }
        }

        $capabilities = $model->getCapabilities();
        foreach (['transparent_background', 'native_transparent_background', 'alpha_background'] as $capability) {
            if (array_key_exists($capability, $capabilities)) {
                return $this->isTruthy($capabilities[$capability]);
            }
            if (in_array($capability, $capabilities, true)) {
                return true;
            }
        }

        $vendorModel = $this->getVendorModelMetadata($model);
        $vendorCapabilities = is_array($vendorModel['capabilities'] ?? null) ? $vendorModel['capabilities'] : [];
        foreach (['transparent_background', 'native_transparent_background', 'alpha_background'] as $capability) {
            if (array_key_exists($capability, $vendorCapabilities)) {
                return $this->isTruthy($vendorCapabilities[$capability]);
            }
            if (in_array($capability, $vendorCapabilities, true)) {
                return true;
            }
        }
        $vendorConfig = is_array($vendorModel['config'] ?? null) ? $vendorModel['config'] : [];
        foreach (['supports_transparent_background', 'native_transparent_background_supported'] as $key) {
            if (array_key_exists($key, $vendorConfig)) {
                return $this->isTruthy($vendorConfig[$key]);
            }
        }

        $supplier = strtolower(trim($model->getSupplier()));
        $modelCode = strtolower(trim($model->getModelCode()));
        return $supplier === 'openai' && str_starts_with($modelCode, 'gpt-image-1');
    }

    /**
     * @return array<string,mixed>
     */
    private function getVendorModelMetadata(AiModel $model): array
    {
        $supplier = strtolower(trim($model->getSupplier()));
        if ($supplier === '') {
            return [];
        }

        try {
            foreach (VendorConfigManager::getProviderModels($supplier) as $modelMeta) {
                if (!is_array($modelMeta)) {
                    continue;
                }
                if ((string)($modelMeta['code'] ?? '') === $model->getModelCode()) {
                    return $modelMeta;
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return [];
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $resolvedConfig
     */
    private function resolveTransparentBackgroundParameter(array $params, array $resolvedConfig): string
    {
        $param = trim((string)($params['transparent_background_parameter'] ?? $resolvedConfig['transparent_background_parameter'] ?? 'background'));
        return $param !== '' ? $param : 'background';
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $resolvedConfig
     */
    private function resolveTransparentBackgroundValue(array $params, array $resolvedConfig): string
    {
        $value = trim((string)($params['transparent_background_value'] ?? $resolvedConfig['transparent_background_value'] ?? 'transparent'));
        return $value !== '' ? $value : 'transparent';
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function removeNativeTransparencyRequestParams(array $params, ?string $backgroundParam = null): array
    {
        foreach (array_filter(['background', 'transparent_background', 'transparentBackground', $backgroundParam]) as $key) {
            $params[$key] = '';
        }
        return $params;
    }

    private function isNativeTransparencyUnsupportedError(string $message): bool
    {
        $normalized = strtolower(trim($message));
        if ($normalized === '') {
            return false;
        }

        foreach ([
            'transparent background unsupported',
            'invalid background parameter',
            'unsupported parameter',
            'model does not support transparency',
            'does not support transparency',
            'does not support transparent',
            'background is not supported',
            'unrecognized request argument supplied: background',
            'unknown parameter: background',
        ] as $needle) {
            if (str_contains($normalized, $needle)) {
                return true;
            }
        }

        return str_contains($normalized, 'background')
            && (
                str_contains($normalized, 'unsupported')
                || str_contains($normalized, 'not support')
                || str_contains($normalized, 'invalid')
                || str_contains($normalized, 'unknown parameter')
            );
    }

    /**
     * @param array<string,mixed> $result
     * @param array<string,mixed> $metadata
     * @return array<string,mixed>
     */
    private function applyImageGenerationSemanticMetadata(array $result, array $metadata): array
    {
        if ($metadata === []) {
            return $result;
        }

        foreach ($metadata as $key => $value) {
            $result[$key] = $value;
        }

        $existing = is_array($result['metadata'] ?? null) ? $result['metadata'] : [];
        $result['metadata'] = array_merge($existing, $metadata);

        return $result;
    }

    private function isTruthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (float)$value !== 0.0;
        }
        if (!is_scalar($value)) {
            return false;
        }

        return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'y', 'on', 'required'], true);
    }

    /**
     * @return iterable<int|string,mixed>
     */
    private function iterableItems(mixed $items): iterable
    {
        if (is_array($items)) {
            return $items;
        }
        // RowCollection 必须对象化：消费方按 instanceof AiModel 判定，数组行会被静默跳过。
        if (is_object($items) && method_exists($items, 'toModels')) {
            $resolved = $items->toModels();
            return is_array($resolved) ? $resolved : [];
        }

        return [];
    }
    
    /**
     * 获取模型选择失败的原因
     * 
     * @param string|null $modelCode 指定模型代码
     * @param string|null $scenarioCode 场景代码
     * @return string
     */
    private function getModelSelectionFailureReason(?string $modelCode, ?string $scenarioCode): string
    {
        $reasons = [];
        
        // 检查指定模型
        if ($modelCode) {
            $model = $this->aiModel->reset()
                ->where(AiModel::schema_fields_MODEL_CODE, $modelCode)
                ->find()
                ->fetch();
            if (!$model->getId()) {
                $reasons[] = __('指定的模型 "%{1}" 不存在', [$modelCode]);
            } elseif (!$model->getData(AiModel::schema_fields_IS_ACTIVE)) {
                $reasons[] = __('指定的模型 "%{1}" 未激活', [$modelCode]);
            }
        }
        
        $adapterDefaultModelCode = null;
        // 检查场景适配器默认模型（ai_scenario_adapter.default_model）
        if ($scenarioCode) {
            $adapterDefaultModelCode = $this->adapterScanner->getDefaultModelCodeForAdapter($scenarioCode);
            if ($adapterDefaultModelCode) {
                $model = $this->aiModel->reset()
                    ->where(AiModel::schema_fields_MODEL_CODE, $adapterDefaultModelCode)
                    ->find()
                    ->fetch();
                if (!$model->getId()) {
                    $reasons[] = __('场景适配器 "%{1}" 的默认模型 "%{2}" 不存在，请到模型列表中添加或到场景适配器管理中更换默认模型', [$scenarioCode, $adapterDefaultModelCode]);
                } elseif (!$model->getData(AiModel::schema_fields_IS_ACTIVE)) {
                    $reasons[] = __('场景适配器 "%{1}" 的默认模型 "%{2}" 未激活，请在模型列表中激活该模型', [$scenarioCode, $adapterDefaultModelCode]);
                }
            }
        }

        // 检查场景在默认模型配置表中的配置（ai_default_model）
        if ($scenarioCode) {
            $defaultConfig = $this->defaultModelManager->getDefaultModelForService($scenarioCode);
            if (!$defaultConfig && !$adapterDefaultModelCode) {
                $reasons[] = __('场景 "%{1}" 未配置默认模型（可在「场景适配器」中为该适配器设置默认模型，或在「默认模型配置」中配置）', [$scenarioCode]);
            } elseif ($defaultConfig) {
                $modelCode = $defaultConfig->getData(\Weline\Ai\Model\AiDefaultModel::schema_fields_MODEL_CODE);
                $model = $this->aiModel->reset()
                    ->where(AiModel::schema_fields_MODEL_CODE, $modelCode)
                    ->find()
                    ->fetch();
                if (!$model->getId()) {
                    $reasons[] = __('场景 "%{1}" 的默认模型 "%{2}" 不存在', [$scenarioCode, $modelCode]);
                } elseif (!$model->getData(AiModel::schema_fields_IS_ACTIVE)) {
                    $reasons[] = __('场景 "%{1}" 的默认模型 "%{2}" 未激活', [$scenarioCode, $modelCode]);
                }
            }
        }
        
        // 检查全局默认模型
        $globalDefault = $this->defaultModelManager->getDefaultModelForService(DefaultModelManager::SERVICE_TYPE_DEFAULT);
        if (!$globalDefault) {
            $reasons[] = __('未配置全局默认模型');
        } else {
            $modelCode = $globalDefault->getData(\Weline\Ai\Model\AiDefaultModel::schema_fields_MODEL_CODE);
            $model = $this->aiModel->reset()
                ->where(AiModel::schema_fields_MODEL_CODE, $modelCode)
                ->find()
                ->fetch();
            if (!$model->getId()) {
                $reasons[] = __('全局默认模型 "%{1}" 不存在', [$modelCode]);
            } elseif (!$model->getData(AiModel::schema_fields_IS_ACTIVE)) {
                $reasons[] = __('全局默认模型 "%{1}" 未激活', [$modelCode]);
            }
        }
        
        // 检查是否有已激活的默认标记模型
        $activeDefaultCount = $this->aiModel->reset()
            ->where(AiModel::schema_fields_IS_ACTIVE, 1)
            ->where(AiModel::schema_fields_IS_DEFAULT, 1)
            ->count();
        if ($activeDefaultCount == 0) {
            $reasons[] = __('系统中没有已激活的默认模型');
        }
        
        // 检查是否有任何已激活的模型
        $activeModelCount = $this->aiModel->reset()
            ->where(AiModel::schema_fields_IS_ACTIVE, 1)
            ->count();
        if ($activeModelCount == 0) {
            $reasons[] = __('系统中没有任何已激活的AI模型');
        }
        
        if (empty($reasons)) {
            return __('无法选择合适的AI模型，请检查模型配置');
        }
        
        // 生成带链接的错误提示
        /** @var \Weline\Framework\Http\Url $urlBuilder */
        $urlBuilder = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Framework\Http\Url::class);
        $configUrl = $urlBuilder->getBackendUrl('ai/backend/defaultmodel');
        $modelListUrl = $urlBuilder->getBackendUrl('ai/backend/model');
        $providerUrl = $urlBuilder->getBackendUrl('ai/backend/provider');
        $adapterUrl = $urlBuilder->getBackendUrl('ai/backend/adapter');
        $linkHtml = '<div class="ai-config-links" style="margin-top: 10px;">'
            . '<a href="' . $adapterUrl . '" class="w-button me-2" target="_blank" data-tone="primary" data-size="sm">'
            . '<w-icon name="puzzle" size="sm"></w-icon>' . __('场景适配器') . '</a>'
            . '<a href="' . $configUrl . '" class="w-button me-2" target="_blank" data-tone="neutral" data-variant="outline" data-size="sm">'
            . '<w-icon name="settings" size="sm"></w-icon>' . __('配置默认模型') . '</a>'
            . '<a href="' . $modelListUrl . '" class="w-button me-2" target="_blank" data-tone="neutral" data-variant="outline" data-size="sm">'
            . '<w-icon name="robot" size="sm"></w-icon>' . __('模型列表') . '</a>'
            . '<a href="' . $providerUrl . '" class="w-button" target="_blank" data-tone="neutral" data-variant="outline" data-size="sm">'
            . '<w-icon name="user" size="sm"></w-icon>' . __('供应商账户') . '</a>'
            . '</div>';
        
        return __('无法选择合适的AI模型。原因：%{1}', [implode('；', $reasons)]) . $linkHtml;
    }

    /**
     * 应用场景适配器
     * 
     * @param string $prompt 原始提示词
     * @param string|null $scenarioCode 场景代码
     * @param array $params 参数
     * @return string 适配后的提示词
     */
    private function applyScenarioAdapter(string $prompt, ?string $scenarioCode, array $params): string
    {
        if (!$scenarioCode) {
            return $prompt;
        }

        $adapter = $this->adapterScanner->getAdapter($scenarioCode);
        if (!$adapter) {
            throw new Exception(__("场景适配器不存在: %{code}", ['code' => $scenarioCode]));
        }

        // 验证参数
        $validationErrors = $adapter->validateParams($params);
        if (!empty($validationErrors)) {
            throw new Exception('参数验证失败: ' . implode(', ', $validationErrors));
        }

        $prompt = $this->injectAdapterSkills($prompt, $scenarioCode, $params);
        $prompt = $this->injectAdapterStyles($prompt, $scenarioCode, $params);

        return $adapter->adaptPrompt($prompt, $params);
    }

    private function injectAdapterSkills(string $prompt, string $scenarioCode, array $params): string
    {
        if (!empty($params['disable_skill_prompt_injection'])) {
            return $prompt;
        }
        if (\str_contains($prompt, 'AI ADAPTER SKILL CAPABILITY')
            || \str_contains($prompt, 'AI BUILDER SKILL CAPABILITY')) {
            return $prompt;
        }

        /** @var AdapterSkillResolver $resolver */
        $resolver = ObjectManager::getInstance(AdapterSkillResolver::class);
        $resolved = $resolver->resolveSkillBindings($scenarioCode, $this->extractTemporarySkillCodes($params));
        if (empty($resolved['items'])) {
            $this->logSkillStyleTrace('skill_injection.skipped', [
                'scenario' => $scenarioCode,
                'reason' => 'no_resolved_items',
            ]);
            return $prompt;
        }

        $guide = $resolver->buildPromptGuideText($resolved['items']);
        if ($guide === '') {
            $this->logSkillStyleTrace('skill_injection.skipped', [
                'scenario' => $scenarioCode,
                'reason' => 'empty_guide',
                'codes' => $resolved['codes'] ?? [],
            ]);
            return $prompt;
        }

        $this->logSkillStyleTrace('skill_injection.applied', [
            'scenario' => $scenarioCode,
            'codes' => $resolved['codes'] ?? [],
            'bindings' => \array_map(static function (array $item): array {
                return [
                    'code' => (string)($item['code'] ?? ''),
                    'binding_source' => (string)($item['binding_source'] ?? ''),
                    'locked' => !empty($item['locked']) ? 1 : 0,
                    'manual' => !empty($item['manual']) ? 1 : 0,
                    'temporary' => !empty($item['temporary']) ? 1 : 0,
                ];
            }, $resolved['items']),
            'guide_chars' => \strlen($guide),
            'prompt_chars_before' => \strlen($prompt),
        ]);

        $prompt = \ltrim($prompt);
        return $prompt === '' ? $guide : $guide . "\n\n" . $prompt;
    }

    /**
     * @return list<string>
     */
    private function extractTemporarySkillCodes(array $params): array
    {
        $candidates = [
            $params['temporary_skill_codes'] ?? null,
            $params['selected_skill_codes'] ?? null,
            $params['skill_codes'] ?? null,
            $params['scope']['selected_skill_codes'] ?? null,
            $params['contract_context']['selected_skill_codes'] ?? null,
        ];
        $codes = [];
        foreach ($candidates as $candidate) {
            if (\is_string($candidate)) {
                $decoded = \json_decode($candidate, true);
                $candidate = \is_array($decoded) ? $decoded : \preg_split('/[\s,;]+/', $candidate);
            }
            if (!\is_array($candidate)) {
                continue;
            }
            foreach ($candidate as $item) {
                if (!\is_scalar($item)) {
                    continue;
                }
                $code = \trim((string)$item);
                if ($code !== '' && !\in_array($code, $codes, true)) {
                    $codes[] = $code;
                }
            }
        }

        return $codes;
    }

    private function injectAdapterStyles(string $prompt, string $scenarioCode, array $params): string
    {
        if (!empty($params['disable_style_prompt_injection'])) {
            return $prompt;
        }
        if (\str_contains($prompt, 'AI STYLE CONTRACT')
            || \str_contains($prompt, 'CTX_AI_STYLE')
            || \str_contains($prompt, 'AI ADAPTER STYLE CAPABILITY')) {
            return $prompt;
        }

        $styleService = ObjectManager::getInstance(StyleService::class);
        if ($this->extractStyleMode($params, $styleService) === StyleService::MODE_NONE) {
            return $prompt;
        }

        $snapshotSource = 'snapshot';
        $snapshot = $styleService->normalizeSnapshot($this->extractStyleSnapshot($params));
        if ($snapshot === []) {
            /** @var AdapterStyleResolver $resolver */
            $resolver = ObjectManager::getInstance(AdapterStyleResolver::class);
            $adminId = \max(0, (int)($params['admin_user_id'] ?? $params['admin_id'] ?? $params['user_id'] ?? 0));
            $resolved = $resolver->resolvePreferredStyle(
                $scenarioCode,
                $this->extractStyleTitle($params),
                $this->extractStyleBrief($params, $prompt),
                $adminId
            );
            if (empty($resolved['matched']) || !\is_array($resolved['item'] ?? null)) {
                $this->logSkillStyleTrace('style_injection.skipped', [
                    'scenario' => $scenarioCode,
                    'reason' => 'no_matched_style',
                    'mode' => $this->extractStyleMode($params, $styleService),
                    'match_reason' => (string)($resolved['reason'] ?? ''),
                ]);
                return $prompt;
            }
            $snapshot = $styleService->buildSnapshot($resolved['item'], (string)($resolved['reason'] ?? ''));
            $snapshotSource = (string)($resolved['source'] ?? 'resolved');
        }

        $guide = \trim($styleService->buildStageThreePromptAddon([
            'design_direction_snapshot' => $snapshot,
        ]));
        if ($guide === '') {
            $this->logSkillStyleTrace('style_injection.skipped', [
                'scenario' => $scenarioCode,
                'reason' => 'empty_guide',
                'style_code' => (string)($snapshot['code'] ?? ''),
            ]);
            return $prompt;
        }

        $this->logSkillStyleTrace('style_injection.applied', [
            'scenario' => $scenarioCode,
            'source' => $snapshotSource,
            'style_code' => (string)($snapshot['code'] ?? ''),
            'style_name' => (string)($snapshot['name'] ?? ''),
            'style_version' => (int)($snapshot['version'] ?? 0),
            'style_hash' => (string)($snapshot['hash'] ?? ''),
            'guide_chars' => \strlen($guide),
            'prompt_chars_before' => \strlen($prompt),
        ]);

        $prompt = \ltrim($prompt);
        return $prompt === '' ? $guide : $guide . "\n\n" . $prompt;
    }

    private function extractStyleMode(array $params, StyleService $styleService): string
    {
        foreach ([
            $params['design_direction_mode'] ?? null,
            $params['style_mode'] ?? null,
            $params['scope']['design_direction_mode'] ?? null,
            $params['contract_context']['design_direction_mode'] ?? null,
        ] as $candidate) {
            if (\is_scalar($candidate) && \trim((string)$candidate) !== '') {
                return $styleService->normalizeMode((string)$candidate);
            }
        }

        return StyleService::MODE_AUTO;
    }

    private function extractStyleTitle(array $params): string
    {
        foreach ([
            $params['site_title'] ?? null,
            $params['title'] ?? null,
            $params['scope']['site_title'] ?? null,
            $params['contract_context']['site_title'] ?? null,
        ] as $candidate) {
            if (\is_scalar($candidate) && \trim((string)$candidate) !== '') {
                return \trim((string)$candidate);
            }
        }

        return '';
    }

    private function extractStyleBrief(array $params, string $prompt): string
    {
        foreach ([
            $params['brief_description'] ?? null,
            $params['user_description'] ?? null,
            $params['brief'] ?? null,
            $params['scope']['brief_description'] ?? null,
            $params['scope']['user_description'] ?? null,
            $params['contract_context']['brief_description'] ?? null,
        ] as $candidate) {
            if (\is_scalar($candidate) && \trim((string)$candidate) !== '') {
                return \trim((string)$candidate);
            }
        }

        return \function_exists('mb_substr') ? \mb_substr($prompt, 0, 4000) : \substr($prompt, 0, 4000);
    }

    private function extractStyleSnapshot(array $params): mixed
    {
        foreach ([
            $params['design_direction_snapshot'] ?? null,
            $params['style_snapshot'] ?? null,
            $params['scope']['design_direction_snapshot'] ?? null,
            $params['contract_context']['design_direction_snapshot'] ?? null,
        ] as $candidate) {
            if (\is_array($candidate) && $candidate !== []) {
                return $candidate;
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function logSkillStyleTrace(string $event, array $context = []): void
    {
        SkillStyleTrace::log($event, $context);
    }

    /**
     * 处理场景适配器响应
     * 
     * @param string $response 原始响应
     * @param string|null $scenarioCode 场景代码
     * @param array $params 参数
     * @return string 处理后的响应
     */
    private function processScenarioResponse(string $response, ?string $scenarioCode, array $params): string
    {
        if (!$scenarioCode) {
            return $response;
        }

        $adapter = $this->adapterScanner->getAdapter($scenarioCode);
        if (!$adapter) {
            throw new Exception(__("场景适配器不存在: %{code}", ['code' => $scenarioCode]));
        }

        return $adapter->processResponse($response, $params);
    }

    /**
     * 处理语言响应
     * 
     * @param string $response 响应内容
     * @param string $locale 目标语言
     * @return string 处理后的响应
     */
    private function processLanguageResponse(string $response, string $locale): string
    {
        // 这里可以集成翻译服务
        // 如果响应不是目标语言，可以进行翻译
        // 简化实现，直接返回原响应
        return $response;
    }

    /**
     * 调用模型API
     * 
     * @param AiModel $model 模型
     * @param string $prompt 提示词
     * @param array $params 参数
     * @return string 响应内容
     */
    private function callModelApi(AiModel $model, string $prompt, array $params, ?array &$rawResult = null): string
    {
        $startTime = microtime(true);
        $params['request_id'] = $this->resolveUsageRequestId($params);
        $account = null;
        $usage = [];
        $providerCode = null;
        try {
            // 1. 获取供应商代码
            $providerCode = $this->accountService->getProviderByModel($model);
            if (!$providerCode) {
                throw new Exception('无法确定模型的供应商');
            }
            
            // 2. 获取该供应商的账户列表（用于回退重试）
            $allAccounts = $this->accountService->getProviderAccounts($providerCode);
            if (empty($allAccounts)) {
                throw new Exception(ErrorMessageHelper::getMissingAccountMessage($providerCode));
            }

            // 测试模式放宽筛选：仅要求激活；后台任务可显式允许零余额账户。
            $isTestMode = (bool)($params['test_mode'] ?? false);
            $allowZeroBalanceProvider = (bool)($params['allow_zero_balance_provider'] ?? ($params['resolved_config']['allow_zero_balance_provider'] ?? false));
            $candidateAccounts = array_values(array_filter($allAccounts, function ($acc) use ($isTestMode, $allowZeroBalanceProvider) {
                if ((int)($acc['is_active'] ?? 0) !== 1) {
                    return false;
                }
                if ($isTestMode) {
                    return true;
                }
                if (($acc['connection_status'] ?? '') !== 'success') {
                    return false;
                }
                return $allowZeroBalanceProvider || (float)($acc['balance'] ?? 0) > 0;
            }));
            if (empty($candidateAccounts)) {
                $message = $isTestMode 
                    ? __("没有满足条件的%{provider}供应商账户（需激活）", ['provider' => $providerCode])
                    : ($allowZeroBalanceProvider
                        ? __("没有满足条件的%{provider}供应商账户（需激活、连通成功）", ['provider' => $providerCode])
                        : __("没有满足条件的%{provider}供应商账户（需激活、连通成功且余额>0）", ['provider' => $providerCode]));
                throw new AiBillingException(
                    ErrorMessageHelper::getErrorMessageWithConfigLink($message, 'provider', ['provider_code' => $providerCode]),
                    $allowZeroBalanceProvider || $isTestMode
                        ? AiBillingException::CODE_PROVIDER_UNAVAILABLE
                        : AiBillingException::CODE_INSUFFICIENT_BALANCE,
                    402
                );
            }
            usort($candidateAccounts, function ($a, $b) {
                $d1 = (int)($a['is_default'] ?? 0);
                $d2 = (int)($b['is_default'] ?? 0);
                if ($d1 !== $d2) { return $d2 <=> $d1; }
                $bal1 = (float)($a['balance'] ?? 0);
                $bal2 = (float)($b['balance'] ?? 0);
                return $bal2 <=> $bal1;
            });

            // 3. 获取提供者实例一次
            $provider = null;
            $lastError = null;

            foreach ($candidateAccounts as $accData) {
                // 将数组账户加载为模型实例以便复用现有注入逻辑
                /** @var Account $accModel */
                $accModel = ObjectManager::getInstance(Account::class);
                $accModel->setData($accData);

                // 注入账户配置并尝试请求
                $this->injectAccountConfig($model, $accModel);

                if ($provider === null) {
                    $provider = $this->providerFactory->getProvider($model);
                }

                try {
                    // 结构化流式（opt-in）：调用方经 $params['stream_events'] 提供
                    // callable(type,data) 出口时，provider 支持 generateStreamFull
                    // 则逐 token 产出 thinking/chunk/heartbeat；不支持的 provider
                    // 回退原 generate 阻塞调用，行为与之前完全一致
                    $streamEvents = $params['stream_events'] ?? null;
                    if (is_callable($streamEvents) && method_exists($provider, 'generateStreamFull')) {
                        $streamParams = $params;
                        $streamParams['on_reasoning'] = static function (string $chunk) use ($streamEvents): bool {
                            $streamEvents('thinking', ['content' => $chunk, 'streaming' => true]);
                            return true;
                        };
                        $streamParams['on_content'] = static function (string $chunk) use ($streamEvents): bool {
                            $streamEvents('chunk', ['content' => $chunk, 'streaming' => true]);
                            return true;
                        };
                        $streamParams['on_heartbeat'] = static function () use ($streamEvents): bool {
                            $streamEvents('heartbeat', []);
                            return true;
                        };
                        $streamParams['on_waiting'] = static function (int $elapsed) use ($streamEvents): bool {
                            $streamEvents('heartbeat', ['waiting' => $elapsed]);
                            return true;
                        };
                        $result = $provider->generateStreamFull($model, $prompt, $streamParams);
                    } else {
                        $result = $provider->generate($model, $prompt, $params);
                    }
                    $usage = $result['usage'] ?? [];

                    // 记录使用量（兼容旧系统）
                    $this->logUsage($model, $usage, $params);

                    // 记录到新的供应商使用记录
                    $account = $accModel; // 成功的账户
                    $requestTime = (int)((microtime(true) - $startTime) * 1000);
                    $this->recordUsageWithoutAffectingProviderResult($account, $model, $usage, [
                        'request_type' => $params['request_type'] ?? 'chat',
                        'request_id' => $params['request_id'],
                        'user_id' => $params['user_id'] ?? null,
                        'user_name' => $params['user_name'] ?? null,
                        'request_time' => $requestTime,
                        'status' => 'success'
                    ]);

                    // 非智能体生成：写入 ai_activity.log
                    $modelCode = $model->getData(AiModel::schema_fields_MODEL_CODE) ?? '';
                    $reasoning = $result['reasoning_content'] ?? '';
                    if ($reasoning !== '') {
                        $line = '[' . date('Y-m-d H:i:s') . '][generate] model=' . $modelCode . ' reasoning=' . (mb_strlen($reasoning) > 800 ? mb_substr($reasoning, 0, 800) . '...' : $reasoning);
                        Env::log('ai_activity.log', mb_strlen($line) > 2000 ? mb_substr($line, 0, 2000) . '...' : $line, 'INFO', true, true, 0);
                    }
                    $content = $result['content'] ?? '';
                    $line = '[' . date('Y-m-d H:i:s') . '][generate] model=' . $modelCode . ' content=' . (mb_strlen($content) > 800 ? mb_substr($content, 0, 800) . '...' : $content);
                    Env::log('ai_activity.log', mb_strlen($line) > 2000 ? mb_substr($line, 0, 2000) . '...' : $line, 'INFO', true, true, 0);

                    // 透传 provider 原始结构化结果（tool_calls/assistant_message），供智能体工具循环使用
                    $rawResult = $result;

                    return $result['content'];
                } catch (\Exception $eTry) {
                    $lastError = $eTry;
                    $msg = $eTry->getMessage();
                    // 遇到认证失败/密钥无效时继续尝试下一个账户；其它错误直接抛出
                    $isAuthError = stripos($msg, 'Authentication') !== false
                        || stripos($msg, 'api key') !== false
                        || stripos($msg, 'unauthorized') !== false
                        || stripos($msg, '401') !== false;
                    if (!$isAuthError) {
                        throw $eTry;
                    }
                    // 继续下一账户
                }
            }

            // 若所有账户均失败，抛出最后一次错误
            if ($lastError) {
                throw $lastError;
            }
            throw new Exception('未能使用任何账户完成请求');
            
        } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $stopEx) {
            // BUG-215（2026-12-01 R106）：协作停止是控制流不是 AI 调用失败。
            // 此前被下方万能 catch 吞进 formatAiCallFailureMessage 包装成普通
            // Exception（「AI生成失败（供应商：…）：The Runtime Runner received
            // a cooperative stop request.」）——PHP catch 子句不走 previous 链，
            // 类型身份永久丢失：AgentEngine 的 stop-first catch 判不出 →
            // 吞成 AgentResult::failure → FlowRunner 对「失败」节点白烧两轮
            // 重试+整 run 计 failed（72h 实证 21 次 cooperative stop 重试，
            // 取消后仍多烧数万 tokens/案）。原样穿透，用量审计让位——
            // 中断请求的 usage 本就不可知，失败记账写入与取消语义同样混账。
            throw $stopEx;
        } catch (\Exception $e) {
            // 记录错误到供应商使用记录
            if ($account) {
                $requestTime = (int)((microtime(true) - $startTime) * 1000);
                $this->recordUsageWithoutAffectingProviderResult($account, $model, $usage, [
                    'request_type' => $params['request_type'] ?? 'chat',
                    'request_id' => $params['request_id'],
                    'user_id' => $params['user_id'] ?? null,
                    'user_name' => $params['user_name'] ?? null,
                    'request_time' => $requestTime,
                    'status' => 'failed',
                    'error_message' => $e->getMessage()
                ]);
            }

            // 记录错误（运输层失败走指纹限流，避免 Ollama 宕机时刷屏）
            if ($e instanceof AiTransportException
                || $e instanceof TranslationBusyException
                || $this->isOperationalAiTransportMessage($e->getMessage())
            ) {
                if (class_exists(\Weline\Framework\Exception\ExceptionLogThrottle::class)) {
                    $decision = \Weline\Framework\Exception\ExceptionLogThrottle::decide($e);
                    if (!empty($decision['allow'])) {
                        if (!empty($decision['summary'])) {
                            w_log('warning', (string)$decision['summary'], [
                                '_flood_key' => (string)($decision['short_key'] ?? ''),
                            ], 'exception');
                        } elseif (function_exists('w_log_error')) {
                            w_log_error('AI API调用失败: ' . $e->getMessage());
                        }
                    }
                } elseif (function_exists('w_log_error')) {
                    w_log_error('AI API调用失败: ' . $e->getMessage());
                }
            } elseif (function_exists('w_log_error')) {
                w_log_error('AI API调用失败: ' . $e->getMessage());
            }
            throw $this->wrapAiBillingExceptionIfNeeded(
                $e,
                $this->formatAiCallFailureMessage($model, $e->getMessage(), 'generate', $providerCode)
            );
        }
    }

    /**
     * 流式调用模型API
     * 
     * @param AiModel $model 模型
     * @param string $prompt 提示词
     * @param callable $callback 回调函数
     * @param string|null $scenarioCode 场景代码
     * @param string|null $locale 语言代码
     * @param array $params 参数
     * @return void
     */
    private function callModelApiStream(
        AiModel $model, 
        string $prompt, 
        callable $callback, 
        ?string $scenarioCode, 
        ?string $locale, 
        array $params
    ): void {
        $startTime = microtime(true);
        $params['request_id'] = $this->resolveUsageRequestId($params);
        $account = null;
        $usage = [];
        $providerCode = null;
        
        try {
            // 1. 获取供应商代码
            $providerCode = $this->accountService->getProviderByModel($model);
            if (!$providerCode) {
                throw new Exception('无法确定模型的供应商');
            }
            
            // 2. 获取可用的供应商账户
            $account = $this->accountService->getAvailableAccount(
                $providerCode,
                (bool)($params['allow_zero_balance_provider'] ?? ($params['resolved_config']['allow_zero_balance_provider'] ?? false))
            );
            if (!$account) {
                throw new Exception(ErrorMessageHelper::getMissingAccountMessage($providerCode));
            }
            
            // 3. 将账户配置注入到模型中
            $this->injectAccountConfig($model, $account);
            
            // 4. 获取合适的提供者
            $provider = $this->providerFactory->getProvider($model);

            // 4.1 包装 callback：流式 chunk 写入 ai_activity.log
            $modelCode = $model->getData(AiModel::schema_fields_MODEL_CODE) ?? '';
            $wrappedCallback = function ($chunk) use ($callback, $modelCode) {
                $line = '[' . date('Y-m-d H:i:s') . '][stream] model=' . $modelCode . ' chunk=' . (is_string($chunk) && mb_strlen($chunk) > 500 ? mb_substr($chunk, 0, 500) . '...' : (is_string($chunk) ? $chunk : json_encode($chunk, JSON_UNESCAPED_UNICODE)));
                if (mb_strlen($line) > 2000) {
                    $line = mb_substr($line, 0, 2000) . '...';
                }
                Env::log('ai_activity.log', $line, 'INFO', true, true, 0);
                $callback($chunk);
            };
            
            // 5. 流式调用API
            $result = $provider->generateStream($model, $prompt, $wrappedCallback, $params);
            $usage = $result['usage'] ?? [];
            
            // 6. 记录使用量（兼容旧系统）
            $this->logUsage($model, $usage, $params);
            
            // 7. 记录到新的供应商使用记录
            $requestTime = (int)((microtime(true) - $startTime) * 1000);
            $this->recordUsageWithoutAffectingProviderResult($account, $model, $usage, [
                'request_type' => 'stream',
                'request_id' => $params['request_id'],
                'user_id' => $params['user_id'] ?? null,
                'user_name' => $params['user_name'] ?? null,
                'request_time' => $requestTime,
                'status' => 'success'
            ]);
            
        } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $stopEx) {
            // BUG-215 同族（2026-12-01 R106）：流式路径同样——协作停止原样穿透，
            // 不进「AI流式API调用失败」错误日志与 formatAiCallFailureMessage 包装
            throw $stopEx;
        } catch (\Exception $e) {
            // 记录错误到供应商使用记录
            if ($account) {
                $requestTime = (int)((microtime(true) - $startTime) * 1000);
                $this->recordUsageWithoutAffectingProviderResult($account, $model, $usage, [
                    'request_type' => 'stream',
                    'request_id' => $params['request_id'],
                    'user_id' => $params['user_id'] ?? null,
                    'user_name' => $params['user_name'] ?? null,
                    'request_time' => $requestTime,
                    'status' => 'failed',
                    'error_message' => $e->getMessage()
                ]);
            }
            
            // 记录错误（保留原始信息用于日志）
            w_log_error("AI流式API调用失败: " . $e->getMessage());
            // 清理 ANSI 颜色码后再抛出，避免前端显示乱码
            $cleanMessage = preg_replace('/\x1b\[[0-9;]*m/', '', $e->getMessage());
            throw new Exception(
                $this->formatAiCallFailureMessage($model, (string)$cleanMessage, 'stream', $providerCode)
            );
        }
    }

    /**
     * @param 'generate'|'stream' $kind
     */
    private function formatAiCallFailureMessage(
        AiModel $model,
        string $detail,
        string $kind = 'generate',
        ?string $providerCode = null
    ): string {
        $provider = trim((string)($providerCode ?: $this->accountService->getProviderByModel($model) ?: $model->getSupplier()));

        return ErrorMessageHelper::formatAiCallFailureMessage(
            $detail,
            $provider !== '' ? $provider : null,
            $model->getModelCode() !== '' ? $model->getModelCode() : null,
            $model->getName() !== '' ? $model->getName() : null,
            $kind
        );
    }

    /**
     * Provider output is already billable and observable at this point. Audit
     * failures are retained as hashed diagnostics but can never re-enter the
     * provider failure/retry branch or invalidate delivered stream chunks.
     *
     * @param array<string,mixed> $usage
     * @param array<string,mixed> $context
     */
    private function recordUsageWithoutAffectingProviderResult(
        Account $account,
        AiModel $model,
        array $usage,
        array $context,
    ): void {
        try {
            $this->accountService->recordUsageReliably($account, $model, $usage, $context);
        } catch (\Throwable $auditFailure) {
            w_log_error(
                'AI供应商用量审计写入异常',
                [
                    'request_id_sha256' => hash(
                        'sha256',
                        (string)($context['request_id'] ?? ''),
                    ),
                    'status' => (string)($context['status'] ?? ''),
                    'failure_class' => $auditFailure::class,
                    'failure_message_sha256' => hash('sha256', $auditFailure->getMessage()),
                ],
                'ai_usage_audit',
            );
        }
    }

    /** @param array<string,mixed> $params */
    private function resolveUsageRequestId(array $params): string
    {
        $requestId = trim((string)(
            $params['request_id']
            ?? $params['idempotency_key']
            ?? $params['resumable_task_id']
            ?? ''
        ));
        if ($requestId === '') {
            return 'req_' . bin2hex(random_bytes(16));
        }
        if (strlen($requestId) > 100 || preg_match('/[\x00-\x1F\x7F]/', $requestId) === 1) {
            return 'req_' . hash('sha256', $requestId);
        }

        return $requestId;
    }

    /**
     * 将供应商账户配置注入到模型中
     * 
     * @param AiModel $model
     * @param Account $account
     * @return void
     */
    private function injectAccountConfig(AiModel $model, Account $account): void
    {
        // 获取模型原有配置
        $modelConfig = $model->getConfig();
        
        // 注入账户配置
        $modelConfig['api_key'] = $account->getDecryptedApiKey();
        if ($account->getData(Account::schema_fields_API_SECRET)) {
            $modelConfig['api_secret'] = $account->getData(Account::schema_fields_API_SECRET);
        }
        if ($account->getData(Account::schema_fields_BASE_URL)) {
            $modelConfig['base_url'] = $account->getData(Account::schema_fields_BASE_URL);
            $modelConfig['api_url'] = $account->getData(Account::schema_fields_BASE_URL);
        }
        
        // 注入代理配置
        $proxyConfig = $account->getProxyConfig();
        if (!empty($proxyConfig['enabled'])) {
            $model->setData(AiModel::schema_fields_PROXY_INFO, json_encode($proxyConfig));
        }
        
        // 更新模型配置
        $model->setData(AiModel::schema_fields_CONFIG, json_encode($modelConfig));
        
        // 保存账户引用（供后续使用）
        $model->setData('_provider_account', $account);
    }

    /**
     * 记录使用量
     * 
     * @param AiModel $model
     * @param array $usage
     * @param array $params
     * @return void
     */
    private function logUsage(AiModel $model, array $usage, array $params = []): void
    {
        try {
            $promptTokens = (int)($usage['prompt_tokens'] ?? 0);
            $completionTokens = (int)($usage['completion_tokens'] ?? 0);
            $totalTokens = (int)($usage['total_tokens'] ?? ($promptTokens + $completionTokens));
            // BUG-328：单价 canon 每 1M tokens（DB/种子即厂商官网 per-M 原值），
            // 此前 ÷1000 按 per-1K 误读——通胀 1000×
            $inputCost = $promptTokens * (float)$model->getData('token_price_input') / 1000000;
            $outputCost = $completionTokens * (float)$model->getData('token_price_output') / 1000000;

            $this->usageLog->reset();
            $this->usageLog->setData([
                AiUsageLog::schema_fields_MODEL_CODE => $model->getModelCode(),
                AiUsageLog::schema_fields_REQUEST_DATA => json_encode([
                    'vendor' => $model->getVendor(),
                    'scenario_code' => $params['scenario_code'] ?? null,
                    'locale' => $params['locale'] ?? null,
                    'user_id' => $params['user_id'] ?? 0,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                AiUsageLog::schema_fields_TOTAL_TOKENS => $totalTokens,
                AiUsageLog::schema_fields_TOTAL_COST => $inputCost + $outputCost,
                AiUsageLog::schema_fields_STATUS => AiUsageLog::STATUS_SUCCESS,
                AiUsageLog::schema_fields_CREATED_AT => date('Y-m-d H:i:s'),
            ]);
            $this->usageLog->save();
        } catch (\Throwable $failure) {
            // Legacy audit persistence is strictly post-success best effort.
            // Never expose its failure (or sensitive connection details) to the
            // provider retry boundary or a stream that already delivered data.
            try {
                w_log_error(sprintf(
                    'AI usage log persistence failed [class=%s message_sha256=%s]',
                    $failure::class,
                    hash('sha256', $failure->getMessage()),
                ));
            } catch (\Throwable) {
                // Logging the audit failure is best effort as well.
            }
        }
    }

    /**
     * 获取可用的场景适配器列表
     * 
     * @return array
     */
    public function getAvailableAdapters(): array
    {
        return $this->adapterScanner->getAllActiveAdapters();
    }

    /**
     * 获取场景适配器信息
     * 
     * @param string $scenarioCode 场景代码
     * @return array|null
     */
    public function getAdapterInfo(string $scenarioCode): ?array
    {
        $adapter = $this->adapterScanner->getAdapter($scenarioCode);
        if (!$adapter) {
            return null;
        }

        return [
            'code' => $adapter->getCode(),
            'name' => $adapter->getName(),
            'description' => $adapter->getDescription(),
            'version' => $adapter->getVersion(),
            'supported_models' => $adapter->getSupportedModelTypes(),
            'param_template' => $adapter->getParamTemplate(),
            'examples' => $adapter->getExamples()
        ];
    }

    /**
     * 获取支持的语言列表
     * 
     * @return array
     */
    public function getSupportedLocales(): array
    {
        return $this->i18nIntegration->getSupportedLocales();
    }

    /**
     * 获取默认语言
     * 
     * @return string
     */
    public function getDefaultLocale(): string
    {
        return $this->i18nIntegration->getDefaultLocale();
    }

    /**
     * 验证服务参数
     * 
     * @param array $params 参数
     * @return array 验证错误列表
     */
    public function validateServiceParams(array $params): array
    {
        $errors = [];

        // 验证模型代码
        if (isset($params['model_code']) && !empty($params['model_code'])) {
            $model = $this->aiModel->reset()
                ->where(AiModel::schema_fields_MODEL_CODE, $params['model_code'])
                ->where(AiModel::schema_fields_STATUS, 'active')
                // BUG-329（2026-12-03）：合取 is_active——停用语义在 is_active
                ->where(AiModel::schema_fields_IS_ACTIVE, 1)
                ->find()
                ->fetch();
            
            if (!$model->getId()) {
                $errors[] = '指定的模型不存在或未激活';
            }
        }

        // 验证场景代码
        if (isset($params['scenario_code']) && !empty($params['scenario_code'])) {
            $adapter = $this->adapterScanner->getAdapter($params['scenario_code']);
            if (!$adapter) {
                $errors[] = '指定的场景适配器不存在或未激活';
            }
        }

        // 验证语言代码
        if (isset($params['locale']) && !empty($params['locale'])) {
            if (!$this->i18nIntegration->isLocaleSupported($params['locale'])) {
                $errors[] = '不支持的语言代码';
            }
        }

        return $errors;
    }

    /**
     * 获取服务统计信息
     * 
     * @return array
     */
    public function getServiceStats(): array
    {
        $modelStats = [];
        $models = $this->aiModel->reset()
            ->where(AiModel::schema_fields_STATUS, 'active')
            // BUG-329（2026-12-03）：合取 is_active——停用语义在 is_active
            ->where(AiModel::schema_fields_IS_ACTIVE, 1)
            ->select()
            ->fetch();

        foreach ($models as $model) {
            $modelStats[] = [
                'code' => $model->getModelCode(),
                'name' => $model->getName(),
                'vendor' => $model->getVendor()
            ];
        }

        $adapterStats = $this->adapterScanner->getAdapterStats();
        $localeStats = count($this->i18nIntegration->getSupportedLocales());

        return [
            'models' => [
                'total' => count($modelStats),
                'list' => $modelStats
            ],
            'adapters' => $adapterStats,
            'locales' => [
                'total' => $localeStats,
                'default' => $this->getDefaultLocale()
            ]
        ];
    }

    /**
     * 估算token数量
     */
    private function estimateTokens(string $text): int
    {
        // 简单的token估算：中文字符按2个token计算，英文按1个token计算
        $chineseChars = preg_match_all('/[\x{4e00}-\x{9fa5}]/u', $text);
        $englishChars = preg_match_all('/[a-zA-Z]/', $text);
        $otherChars = max(0, mb_strlen($text, 'UTF-8') - $chineseChars - $englishChars);
        
        return $chineseChars * 2 + $englishChars + $otherChars;
    }

    /**
     * 记录使用情况
     */
    private function recordUsage(AiModel $model, string $prompt, string $response, ?int $userId = null, bool $isBackend = false): void
    {
        try {
            $inputTokens = $this->estimateTokens($prompt);
            $outputTokens = $this->estimateTokens($response);
            
            // 计算费用（这里需要根据模型的价格配置来计算）
            $cost = $this->calculateCost($model, $inputTokens, $outputTokens);
            
            // 如果是前端用户调用，记录到用户账户
            if (!$isBackend && $userId) {
                $configResolver = ObjectManager::getInstance(ConfigResolver::class);
                $configResolver->recordUsage($userId, $model->getModelCode(), $inputTokens, $outputTokens, $cost);
            }
            
            // 记录到系统使用日志
            $this->logSystemUsage($model, $prompt, $response, $inputTokens, $outputTokens, $cost, $userId, $isBackend);
            
        } catch (\Exception $e) {
            // 记录使用情况失败不应该影响主要功能
            w_log_error("记录AI使用情况失败: " . $e->getMessage());
        }
    }
    
    /**
     * 计算费用
     *
     * 单价 canon：每 1M tokens（BUG-328 立法，2026-12-03）——DB/种子现存行
     * 恰是厂商官网 per-M 价原值；此函数此前完全不做单位换算，记出的 cost
     * 比真实高 1,000,000×（logSystemUsage 与下游计费面）。
     */
    private function calculateCost(AiModel $model, int $inputTokens, int $outputTokens): float
    {
        $inputPrice = $model->getTokenPriceInput() ?: 0;
        $outputPrice = $model->getTokenPriceOutput() ?: 0;

        return ($inputTokens * $inputPrice + $outputTokens * $outputPrice) / 1000000;
    }
    
    /**
     * 记录系统使用日志
     */
    private function logSystemUsage(AiModel $model, string $prompt, string $response, int $inputTokens, int $outputTokens, float $cost, ?int $userId, bool $isBackend): void
    {
        /** @var AiUsageLog $usageLog */
        $usageLog = ObjectManager::getInstance(AiUsageLog::class);
        $usageLog->setData([
            AiUsageLog::schema_fields_MODEL_CODE => $model->getModelCode(),
            AiUsageLog::schema_fields_REQUEST_DATA => json_encode([
                'model_id' => $model->getId(),
                'user_id' => $userId,
                'is_backend' => $isBackend ? 1 : 0,
                'input_tokens' => $inputTokens,
                'prompt_length' => strlen($prompt),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            AiUsageLog::schema_fields_RESPONSE_DATA => json_encode([
                'output_tokens' => $outputTokens,
                'response_length' => strlen($response),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            AiUsageLog::schema_fields_TOTAL_TOKENS => $inputTokens + $outputTokens,
            AiUsageLog::schema_fields_TOTAL_COST => $cost,
            AiUsageLog::schema_fields_STATUS => AiUsageLog::STATUS_SUCCESS,
            AiUsageLog::schema_fields_CREATED_AT => date('Y-m-d H:i:s')
        ]);
        $usageLog->save();
    }

    // ============================================================
    // 智能体（Agent）相关方法
    // ============================================================

    /**
     * 使用智能体执行任务
     * 
     * @param string $agentCode 智能体代码
     * @param string $prompt 用户提示词
     * @param string|null $modelCode 指定模型代码（null 则使用场景默认模型）
     * @param array $params 额外参数
     * @param callable|null $streamCallback SSE 事件回调
     * @return AgentResult
     * @throws Exception
     */
    public function executeAgent(
        string $agentCode,
        string $prompt,
        ?string $modelCode = null,
        array $params = [],
        ?callable $streamCallback = null
    ): AgentResult {
        // 1. 获取智能体
        $agent = $this->agentScanner->getAgent($agentCode);
        if (!$agent) {
            throw new Exception(__('智能体不存在：%{1}', [$agentCode]));
        }

        // 2. 选择模型（优先使用指定模型，否则使用场景默认模型）
        $scenarioCode = $agent->getScenarios()[0] ?? null;
        $model = $this->selectModel($modelCode, $scenarioCode);
        if (!$model) {
            $reason = $this->getModelSelectionFailureReason($modelCode, $scenarioCode);
            throw new Exception($reason);
        }

        // 3. 注入供应商账户配置（base_url、api_key、proxy 等）
        $providerCode = $this->accountService->getProviderByModel($model);
        Env::log('ai_agent_debug.log', sprintf(
            '[executeAgent] modelCode=%s, providerCode=%s',
            $model->getData(AiModel::schema_fields_MODEL_CODE),
            $providerCode ?: 'null'
        ), 'DEBUG');
        
        if ($providerCode) {
            $allowZeroBalanceProvider = (bool)($params['allow_zero_balance_provider'] ?? false);
            $account = $this->accountService->getAvailableAccount($providerCode, $allowZeroBalanceProvider);
            Env::log('ai_agent_debug.log', sprintf(
                '[executeAgent] getAvailableAccount(%s, allowZeroBalance=%s) = %s',
                $providerCode,
                $allowZeroBalanceProvider ? 'true' : 'false',
                $account ? 'ID=' . $account->getId() : 'null'
            ), 'DEBUG');
            
            if ($account) {
                $this->injectAccountConfig($model, $account);
                $configAfterInject = $model->getConfig();
                Env::log('ai_agent_debug.log', sprintf(
                    '[executeAgent] after injectAccountConfig: objId=%d, api_key=%s',
                    spl_object_id($model),
                    isset($configAfterInject['api_key']) ? (empty($configAfterInject['api_key']) ? '(empty)' : '...' . substr($configAfterInject['api_key'], -4)) : '(not set)'
                ), 'DEBUG');
            } else {
                Env::log('ai_agent_debug.log', '[executeAgent] NO ACCOUNT FOUND - api_key will not be injected!', 'WARNING');
            }
        } else {
            Env::log('ai_agent_debug.log', '[executeAgent] NO PROVIDER CODE - cannot get account!', 'WARNING');
        }

        // 4. 合并 provider config
        $this->mergeConfigToProviderConfig($model);

        // 5. 解析配置（API key、base_url 等）
        $resolvedConfig = $this->resolveModelConfig($model, $params);
        $params['resolved_config'] = $resolvedConfig;
        $providerRuntime = new ProviderRuntime($this->providerFactory, $this->aiModel);
        $params['provider_runtime'] = $providerRuntime;
        $params['model_executor'] = new AgentModelExecutor($providerRuntime);
        // 注意：不要注入 params['provider_factory'] 原始工厂——agent 拿到的是
        // Api\AiModel 快照而非实体，直连 factory 会 TypeError；正确通道是
        // provider_runtime（桥内水合实体）。曾因缺注入导致 agent 报「工厂未注入」，
        // 根修在 agent 侧优先走 provider_runtime。

        // 5.1 包装 streamCallback：所有智能体事件流式写入 ai_activity.log
        $wrappedCallback = null;
        if ($streamCallback !== null) {
            $wrappedCallback = function (string $eventType, array $data) use ($streamCallback) {
                $summary = $eventType;
                if (isset($data['content']) && is_string($data['content'])) {
                    $len = mb_strlen($data['content']);
                    $summary .= ' content=' . ($len > 500 ? mb_substr($data['content'], 0, 500) . '...(' . $len . ')' : $data['content']);
                } elseif (isset($data['name'])) {
                    $summary .= ' name=' . $data['name'];
                } elseif (isset($data['message'])) {
                    $summary .= ' ' . (is_string($data['message']) ? $data['message'] : json_encode($data['message']));
                } else {
                    $summary .= ' ' . json_encode($data, JSON_UNESCAPED_UNICODE);
                }
                $line = '[' . date('Y-m-d H:i:s') . '][' . $eventType . '] ' . $summary;
                if (mb_strlen($line) > 2000) {
                    $line = mb_substr($line, 0, 2000) . '...';
                }
                Env::log('ai_activity.log', $line, 'INFO', true, true, 0);
                $streamCallback($eventType, $data);
            };
        }

        // 6. 智能体自带技能注入提示词，再委托执行
        $prompt = $this->injectAgentSkills($prompt, $agent, $params);
        AgentExecutionContext::enter($agentCode);
        try {
            $result = $agent->execute(
                $prompt,
                AgentModel::fromArray($model->getData()),
                $params,
                $wrappedCallback,
            );
            $result->agentCode = $agentCode;
            $result->modelCode = $model->getModelCode();

            return $result;
        } finally {
            AgentExecutionContext::leave();
        }
    }

    private function injectAgentSkills(string $prompt, AgentInterface $agent, array $params): string
    {
        if (!$agent instanceof AgentSkillBindingInterface || !empty($params['disable_skill_prompt_injection'])) {
            return $prompt;
        }
        if (\str_contains($prompt, 'AI ADAPTER SKILL CAPABILITY')) {
            return $prompt;
        }

        /** @var AdapterSkillResolver $resolver */
        $resolver = ObjectManager::getInstance(AdapterSkillResolver::class);
        $resolved = $resolver->resolveExplicitSkillBindings(
            $agent->getDefaultSkillCodes(),
            $this->extractTemporarySkillCodes($params),
            $agent->getCode(),
        );
        $guide = $resolver->buildPromptGuideText($resolved['items']);
        if ($guide === '') {
            return $prompt;
        }

        $prompt = \ltrim($prompt);

        return $prompt === '' ? $guide : $guide . "\n\n" . $prompt;
    }

    /**
     * 使用智能体流式执行任务
     * 
     * @param string $agentCode 智能体代码
     * @param string $prompt 用户提示词
     * @param callable $callback SSE 事件回调
     * @param string|null $modelCode 指定模型代码
     * @param array $params 额外参数
     * @return void
     * @throws Exception
     */
    public function executeAgentStream(
        string $agentCode,
        string $prompt,
        callable $callback,
        ?string $modelCode = null,
        array $params = []
    ): void {
        $this->executeAgent($agentCode, $prompt, $modelCode, $params, $callback);
    }

    /**
     * 获取场景可用的智能体列表
     * 
     * @param string $scenarioCode 场景代码
     * @return array 智能体信息数组
     */
    public function getAgentsForScenario(string $scenarioCode): array
    {
        $agents = $this->agentScanner->getAgentsForScenario($scenarioCode);
        $result = [];

        foreach ($agents as $code => $agent) {
            $item = $this->agentCatalog()->findByCode((string)$code);
            $result[] = [
                'code' => $agent->getCode(),
                'name' => (string)($item['effective_name'] ?? $agent->getName()),
                'description' => (string)($item['effective_description'] ?? $agent->getDescription()),
                'version' => $agent->getVersion(),
                'scenarios' => $agent->getScenarios(),
                'tools_count' => (int)($item['tools_count'] ?? count($agent->getTools())),
                'max_iterations' => $agent->getMaxIterations(),
            ];
        }

        return $result;
    }

    /**
     * 获取智能体详情
     * 
     * @param string $agentCode 智能体代码
     * @return array|null
     */
    public function getAgentInfo(string $agentCode): ?array
    {
        $item = $this->agentCatalog()->findByCode($agentCode);
        $agent = $this->agentScanner->getAgent($agentCode);
        if (!$item && !$agent) {
            return null;
        }

        if (is_array($item)) {
            $tools = [];
            foreach ((array)($item['tools'] ?? []) as $tool) {
                if (!is_array($tool)) {
                    continue;
                }
                $tools[] = [
                    'name' => (string)($tool['tool_name'] ?? ''),
                    'description' => (string)($tool['effective_description'] ?? $tool['description'] ?? ''),
                    'parameters' => is_array($tool['parameters'] ?? null) ? $tool['parameters'] : [],
                    'enabled' => !empty($tool['is_enabled']) && !empty($tool['is_present']),
                ];
            }

            return [
                'code' => (string)$item['code'],
                'name' => (string)($item['effective_name'] ?? $item['name'] ?? ''),
                'description' => (string)($item['effective_description'] ?? $item['description'] ?? ''),
                'version' => (string)($item['version'] ?? ''),
                'scenarios' => is_array($item['scenarios'] ?? null) ? $item['scenarios'] : [],
                'tools' => $tools,
                'max_iterations' => (int)($item['max_iterations'] ?? 0),
            ];
        }

        $tools = [];
        foreach ($agent->getTools() as $tool) {
            $tools[] = [
                'name' => $tool->getName(),
                'description' => $tool->getDescription(),
                'parameters' => $tool->getParameters(),
                'enabled' => $tool->isEnabled(),
            ];
        }

        return [
            'code' => $agent->getCode(),
            'name' => $agent->getName(),
            'description' => $agent->getDescription(),
            'version' => $agent->getVersion(),
            'scenarios' => $agent->getScenarios(),
            'tools' => $tools,
            'max_iterations' => $agent->getMaxIterations(),
        ];
    }

    private function agentCatalog(): AgentCatalogInterface
    {
        return ObjectManager::getInstance(AgentCatalogInterface::class);
    }

    /**
     * 获取所有活跃的智能体
     * 
     * @return array
     */
    public function getAllActiveAgents(): array
    {
        return $this->agentScanner->getAllActiveAgents();
    }

    /**
     * 获取 ProviderFactory（供智能体内部使用）
     * 
     * @return ProviderFactory
     */
    public function getProviderFactory(): ProviderFactory
    {
        return $this->providerFactory;
    }

    /**
     * 解析模型配置（API key、base_url 等）
     * 供智能体调用 Provider 时使用
     * 
     * @param AiModel $model
     * @param array $params
     * @return array
     */
    public function resolveModelConfig(AiModel $model, array $params = []): array
    {
        $configResolver = ObjectManager::getInstance(ConfigResolver::class);
        $userId = $params['user_id'] ?? null;
        $isBackend = $params['is_backend'] ?? true;

        // 传递已注入配置的 model 实例，避免 ConfigResolver 重新从数据库加载
        return $configResolver->resolveConfig(
            $model->getModelCode(),
            $params['user_config'] ?? [],
            $userId ? (int)$userId : null,
            $isBackend,
            $model  // 传递已注入账户配置的模型实例
        );
    }

    private function wrapAiBillingExceptionIfNeeded(\Throwable $throwable, string $message): \Throwable
    {
        if ($throwable instanceof AiBillingException) {
            return $throwable;
        }
        if ($throwable instanceof TranslationBusyException) {
            return $throwable;
        }
        $billingCode = AiBillingException::classifyMessageToCode($message);
        if ($billingCode === '') {
            // Keep transport/BUSY as RuntimeException — Framework App Exception
            // auto-logs on construct and flooded exception.log when Ollama was down.
            if ($throwable instanceof AiTransportException
                || $this->isOperationalAiTransportMessage($message)
                || $this->isOperationalAiTransportMessage($throwable->getMessage())
            ) {
                return new AiTransportException($message, 0, $throwable);
            }

            return new Exception($message, (int)$throwable->getCode(), $throwable);
        }

        return new AiBillingException($message, $billingCode, 402, $throwable);
    }

    private function isOperationalAiTransportMessage(string $message): bool
    {
        if ($message === '') {
            return false;
        }
        if (str_contains($message, TranslationBusyException::class)
            || str_contains($message, 'AI_TRANSLATION_BUSY')) {
            return true;
        }
        $needles = [
            'Failed to connect',
            'Could not connect',
            "Couldn't connect",
            'Connection refused',
            'Connection reset',
            "Couldn't resolve host",
            'Could not resolve host',
            'Name or service not known',
            'Network is unreachable',
        ];
        foreach ($needles as $needle) {
            if (stripos($message, $needle) !== false) {
                return true;
            }
        }

        return false;
    }
}
