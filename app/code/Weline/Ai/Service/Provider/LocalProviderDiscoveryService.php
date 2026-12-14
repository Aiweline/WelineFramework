<?php
declare(strict_types=1);

namespace Weline\Ai\Service\Provider;

use Weline\Ai\Model\AiModel;
use Weline\Ai\Model\Provider\Account;
use Weline\Ai\Model\Provider\CustomVendor;
use Weline\Framework\Manager\ObjectManager;

/**
 * 本地/内网 AI 供应商自动发现与注入
 *
 * 扫描来源：
 *  - CustomVendorService::getPresets()（ollama / lmstudio / vllm / splash / strata 等
 *    OpenAI 兼容端点；同 base_url 候选按 kind|base_url 去重，先到先得，ops_conf 覆盖 preset）
 *  - OPS 项目 conf.yaml 的 providers 段（magpie / workbuddy / ai_work / pollinations /
 *    strata 等），路径解析顺序：WELINE_OPS_CONF_YAML 环境变量 → ~/Project/OPS/conf.yaml（存在才读）
 *
 * 探测：OpenAI 兼容端点 GET {base}/models；kind=ollama 端点 GET {root}/api/tags。
 * 存活且拿到模型列表后：登记 CustomVendor（openai_compat）→ 确保本地账户（写入解析到的
 * api_key）→ syncVendorModels 写入 w_ai_model，模型即可在 AI 模块被选择。
 *
 * 认证失败（401/403）只登记供应商为停用态并如实报告 needs_key，不伪造可用。
 */
class LocalProviderDiscoveryService
{
    private const DEFAULT_TIMEOUT = 5;

    public function __construct(
        private readonly CustomVendorService $vendorService,
    ) {}

    /**
     * 全量扫描并注入；返回每个候选的探测/注册结果
     *
     * @param array{timeout?:int,max_models?:int,dry_run?:bool} $options
     * @return array<int,array<string,mixed>>
     */
    public function scan(array $options = []): array
    {
        $results = [];
        foreach ($this->collectCandidates() as $candidate) {
            $results[] = $this->probeAndRegister($candidate, $options);
        }
        return $results;
    }

    /**
     * 候选来源汇总：内置 presets + OPS conf.yaml providers
     *
     * @return array<int,array<string,mixed>>
     */
    public function collectCandidates(): array
    {
        $candidates = [];
        $builtin = [];
        try {
            $builtin = VendorConfigManager::getBuiltinProviderCodes();
        } catch (\Throwable) {
        }

        foreach ($this->vendorService->getPresets() as $preset) {
            $code = $this->vendorService->normalizeCode((string)($preset['code'] ?? ''));
            if ($code === '' || in_array($code, $builtin, true)) {
                continue;
            }
            $candidates[] = [
                'code' => $code,
                'name' => (string)($preset['name'] ?? $code),
                'kind' => strtolower(trim((string)($preset['kind'] ?? 'openai'))) === 'ollama' ? 'ollama' : 'openai',
                'base_url' => (string)($preset['base_url'] ?? ''),
                'api_key' => '',
                'preferred_model' => '',
                'source' => 'preset',
                'description' => (string)($preset['description'] ?? ''),
            ];
        }

        foreach ($this->opsConfCandidates() as $candidate) {
            $code = $this->vendorService->normalizeCode((string)($candidate['code'] ?? ''));
            if ($code === '' || in_array($code, $builtin, true)) {
                continue;
            }
            // 与 preset 同 code 时以 OPS 配置为准（含 key/label）
            $replaced = false;
            foreach ($candidates as $i => $existing) {
                if ($existing['code'] === $code) {
                    $candidates[$i] = $candidate + ['code' => $code];
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $candidates[] = $candidate;
            }
        }

        // 同 base_url+kind 去重：一个端口只能属于一个服务，但候选可能多 source 同端点
        // （如 splash/vllm preset 同打 127.0.0.1:8000）。先到 preset 获胜，ops_conf 因
        // 携带 api_key 覆盖同端点 preset；避免后注册者拿到 0 模型并写出空壳供应商。
        $seenEndpoint = [];
        foreach ($candidates as $i => $candidate) {
            $base = rtrim(strtolower((string)($candidate['base_url'] ?? '')), '/');
            $key = $base === '' ? ('empty|' . $i) : (strtolower((string)($candidate['kind'] ?? 'openai')) . '|' . $base);
            if (!isset($seenEndpoint[$key])) {
                $seenEndpoint[$key] = $candidate;
                continue;
            }
            if (($seenEndpoint[$key]['source'] ?? '') !== 'ops_conf'
                && ($candidate['source'] ?? '') === 'ops_conf') {
                $seenEndpoint[$key] = $candidate;
            }
        }
        $candidates = array_values($seenEndpoint);

        return $candidates;
    }

    /**
     * 解析 OPS conf.yaml 的 providers 段（仅标量值的小 YAML 子集解析）
     *
     * @return array<int,array<string,mixed>>
     */
    private function opsConfCandidates(): array
    {
        $path = $this->resolveOpsConfPath();
        if ($path === '' || !is_file($path)) {
            return [];
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            return [];
        }

        // 定位 providers: 段（顶格键），收集到下一个顶格键为止
        $inProviders = false;
        $providers = []; // name => [key => value]
        $current = null;
        foreach ($lines as $raw) {
            $line = rtrim($raw);
            if (preg_match('/^\s*#/', $line) || trim($line) === '') {
                continue;
            }
            if (preg_match('/^(\S[^:]*):\s*(.*)$/', $line, $m)) {
                // 顶格键：离开 providers 段
                if ($inProviders) {
                    break;
                }
                if (trim($m[1]) === 'providers') {
                    $inProviders = true;
                }
                continue;
            }
            if (!$inProviders) {
                continue;
            }
            // 二级：  name:（供应商块）
            if (preg_match('/^  ([A-Za-z0-9_\-]+):\s*(.*)$/', $line, $m)) {
                $current = $m[1];
                $providers[$current] = [];
                $rest = trim($m[2]);
                if ($rest !== '') {
                    $providers[$current]['_inline'] = $this->scalarValue($rest);
                }
                continue;
            }
            // 三级：    key: value
            if ($current !== null && preg_match('/^    ([A-Za-z0-9_]+):\s*(.*)$/', $line, $m)) {
                $providers[$current][$m[1]] = $this->scalarValue($m[2]);
            }
        }
        if (!$inProviders || $providers === []) {
            return [];
        }

        $out = [];
        foreach ($providers as $key => $fields) {
            $baseUrl = trim((string)($fields['base_url'] ?? ''));
            if ($baseUrl === '') {
                continue;
            }
            $kind = strtolower(trim((string)($fields['kind'] ?? 'openai')));
            $label = trim((string)($fields['label'] ?? ''));
            $out[] = [
                'code' => $key,
                'name' => $label !== '' ? $label : $key,
                'kind' => $kind === 'ollama' ? 'ollama' : 'openai',
                'base_url' => $baseUrl,
                'api_key' => $this->resolveOpsSecret($fields),
                'preferred_model' => trim((string)($fields['model'] ?? '')),
                'source' => 'ops_conf',
                'description' => trim((string)($fields['note'] ?? '')),
            ];
        }
        return $out;
    }

    private function resolveOpsConfPath(): string
    {
        $env = trim((string)getenv('WELINE_OPS_CONF_YAML'));
        if ($env !== '') {
            return str_replace('~', (string)getenv('HOME'), $env);
        }
        $home = (string)getenv('HOME');
        if ($home !== '') {
            $candidate = $home . '/Project/OPS/conf.yaml';
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return '';
    }

    /** OPS 认证解析顺序：api_key → api_key_env → api_key_file（~ 展开） */
    private function resolveOpsSecret(array $fields): string
    {
        $direct = trim((string)($fields['api_key'] ?? ''));
        if ($direct !== '') {
            return $direct;
        }
        $envName = trim((string)($fields['api_key_env'] ?? ''));
        if ($envName !== '') {
            $v = getenv($envName);
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }
        $file = trim((string)($fields['api_key_file'] ?? ''));
        if ($file !== '') {
            $file = str_replace('~', (string)getenv('HOME'), $file);
            if (is_file($file)) {
                $v = trim((string)@file_get_contents($file));
                if ($v !== '') {
                    return $v;
                }
            }
        }
        return '';
    }

    private function scalarValue(string $raw): string
    {
        $raw = trim($raw);
        // 去行尾注释（前面有空白的 #）
        $raw = preg_replace('/\s+#.*$/', '', $raw) ?? $raw;
        $raw = trim($raw, " \t\"'");
        return $raw;
    }

    /**
     * 探测单个候选并在存活时注册
     *
     * @param array<string,mixed> $candidate
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function probeAndRegister(array $candidate, array $options): array
    {
        $code = $this->vendorService->normalizeCode((string)($candidate['code'] ?? ''));
        $baseUrl = rtrim(trim((string)($candidate['base_url'] ?? '')), '/');
        $kind = (string)($candidate['kind'] ?? 'openai');
        $apiKey = (string)($candidate['api_key'] ?? '');
        $timeout = max(2, (int)($options['timeout'] ?? self::DEFAULT_TIMEOUT));

        $result = [
            'code' => $code,
            'name' => (string)($candidate['name'] ?? $code),
            'source' => (string)($candidate['source'] ?? ''),
            'base_url' => $baseUrl,
            'status' => 'skipped',
            'models' => 0,
            'message' => '',
        ];
        if ($code === '' || $baseUrl === '') {
            $result['message'] = '候选缺少 code/base_url';
            return $result;
        }

        $probe = $kind === 'ollama'
            ? $this->probeOllama($baseUrl, $apiKey, $timeout)
            : $this->probeOpenAi($baseUrl, $apiKey, $timeout);

        $result['probe_status'] = $probe['http_status'];
        if (!($probe['ok'] ?? false)) {
            $result['status'] = $probe['status'] ?? 'unreachable';
            $result['message'] = (string)($probe['error'] ?? '探测失败');
            return $result;
        }

        if (!empty($options['dry_run'])) {
            $result['status'] = 'dry_run';
            $result['models'] = count($probe['models']);
            return $result;
        }

        try {
            $registered = $this->registerCandidate($candidate, $probe['models'], $apiKey, $options);
            $result['status'] = 'registered';
            $result['models'] = (int)($registered['models'] ?? 0);
            $result['vendor_id'] = (int)($registered['vendor_id'] ?? 0);
            $result['message'] = sprintf('已注入 %d 个模型', $result['models']);
        } catch (\Throwable $e) {
            $result['status'] = 'register_failed';
            $result['message'] = $e->getMessage();
        }
        return $result;
    }

    /** @return array{ok:bool,status:string,http_status:int,models:array,error:string} */
    private function probeOpenAi(string $baseUrl, string $apiKey, int $timeout): array
    {
        $url = $baseUrl . '/models';
        $headers = ['Accept: application/json'];
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        $resp = $this->httpGet($url, $headers, $timeout);
        if (!$resp['ok']) {
            return $this->probeFail($resp);
        }
        $json = json_decode((string)$resp['body'], true);
        $rows = is_array($json) ? ($json['data'] ?? $json['models'] ?? null) : null;
        if ($rows === null && is_array($json) && (array_key_exists('data', $json) || array_key_exists('models', $json))) {
            return ['ok' => false, 'status' => 'empty_models', 'http_status' => 200, 'models' => [], 'error' => '模型列表为空'];
        }
        if (!is_array($rows)) {
            return ['ok' => false, 'status' => 'bad_response', 'http_status' => 200, 'models' => [], 'error' => '模型列表响应格式无法识别'];
        }
        // 双列表端点（如 Splash：data=OpenAI 形状 + models=富元数据 name/description）：
        // 以 data 的 id 为准，models 行的可读字段回填——否则显示名只剩无义 id。
        $metaById = [];
        $altRows = is_array($json) ? ($json['models'] ?? null) : null;
        if (is_array($altRows)) {
            foreach ($altRows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rid = trim((string)($row['id'] ?? $row['model_code'] ?? $row['name'] ?? ''));
                if ($rid !== '') {
                    $metaById[strtolower($rid)] = $row;
                }
            }
        }
        $models = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string)($row['id'] ?? $row['model_code'] ?? ''));
            if ($id === '') {
                continue;
            }
            $meta = $metaById[strtolower($id)] ?? [];
            // 显示名优先级：display_name > name > description > owned_by+ID > 裸 ID。
            // 部分端点（Splash/llama.cpp 系）id 是 local/<hash> 无义串，
            // 裸 ID 进选择器用户完全认不出——用端点自报的可读名兜底。
            $name = trim((string)($row['display_name'] ?? $row['name'] ?? ''));
            if ($name === '' || $name === $id) {
                $name = trim((string)($meta['description'] ?? $meta['display_name'] ?? $row['description'] ?? ''));
            }
            if ($name === '' || $name === $id) {
                $owner = trim((string)($row['owned_by'] ?? ''));
                $name = $owner !== '' ? ($owner . ' · ' . $id) : $id;
            }
            $models[] = [
                'model_code' => $id,
                'name' => $name,
            ];
        }
        if ($models === []) {
            return ['ok' => false, 'status' => 'empty_models', 'http_status' => 200, 'models' => [], 'error' => '模型列表为空'];
        }
        return ['ok' => true, 'status' => 'ok', 'http_status' => 200, 'models' => $models, 'error' => ''];
    }

    /** @return array{ok:bool,status:string,http_status:int,models:array,error:string} */
    private function probeOllama(string $baseUrl, string $apiKey, int $timeout): array
    {
        // kind=ollama：模型列表走 /api/tags（root 去掉 /v1）；聊天仍走 OpenAI 兼容 base_url
        $root = preg_replace('#/v1/?$#', '', $baseUrl) ?? $baseUrl;
        $headers = ['Accept: application/json'];
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        $resp = $this->httpGet($root . '/api/tags', $headers, $timeout);
        if ($resp['ok']) {
            $json = json_decode((string)$resp['body'], true);
            $rows = is_array($json) ? ($json['models'] ?? null) : null;
            if (is_array($rows)) {
                $models = [];
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $id = trim((string)($row['name'] ?? $row['model'] ?? ''));
                    if ($id === '') {
                        continue;
                    }
                    $models[] = ['model_code' => $id, 'name' => $id];
                }
                if ($models !== []) {
                    return ['ok' => true, 'status' => 'ok', 'http_status' => 200, 'models' => $models, 'error' => ''];
                }
                return ['ok' => false, 'status' => 'empty_models', 'http_status' => 200, 'models' => [], 'error' => 'ollama 已运行但尚未拉取任何模型（ollama pull <model>）'];
            }
        }
        // 兜底：部分 ollama 发行版直接暴露 OpenAI 兼容 /models
        return $this->probeOpenAi($baseUrl, $apiKey, $timeout);
    }

    /** @return array{ok:bool,http_status:int,body:string,error:string} */
    private function httpGet(string $url, array $headers, int $timeout): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);
        if ($errno !== 0 || $body === false) {
            return ['ok' => false, 'http_status' => $status, 'body' => '', 'error' => '连接失败: ' . ($error !== '' ? $error : 'curl ' . $errno)];
        }
        return ['ok' => $status >= 200 && $status < 300, 'http_status' => $status, 'body' => (string)$body, 'error' => 'HTTP ' . $status];
    }

    private function probeFail(array $resp): array
    {
        $status = (int)($resp['http_status'] ?? 0);
        if ($status === 401 || $status === 403) {
            return ['ok' => false, 'status' => 'needs_key', 'http_status' => $status, 'models' => [], 'error' => '需要 API Key（HTTP ' . $status . '）'];
        }
        return ['ok' => false, 'status' => 'unreachable', 'http_status' => $status, 'models' => [], 'error' => (string)($resp['error'] ?? '探测失败')];
    }

    /**
     * 登记供应商 + 账户（写 key）+ 模型
     *
     * @param array<int,array{model_code:string,name:string}> $models
     * @return array{vendor_id:int,models:int}
     */
    private function registerCandidate(array $candidate, array $models, string $apiKey, array $options): array
    {
        $code = $this->vendorService->normalizeCode((string)$candidate['code']);
        $baseUrl = rtrim(trim((string)$candidate['base_url']), '/');
        $name = trim((string)($candidate['name'] ?? ''));
        if ($name === '') {
            $name = $code;
        }

        // upsert CustomVendor
        $existingId = $this->findVendorId($code);
        $maxModels = max(0, (int)($options['max_models'] ?? 0));
        if ($maxModels > 0) {
            $models = array_slice($models, 0, $maxModels);
        }
        // model_code 全局唯一：已被其他供应商占用的模型跳过，不让单个冲突拖垮整个供应商
        $models = $this->filterSupplierConflicts($code, $models);
        $preferred = trim((string)($candidate['preferred_model'] ?? ''));
        $testModel = $preferred !== '' ? $preferred : (string)($models[0]['model_code'] ?? '');

        $vendor = $this->vendorService->saveFromRequest([
            'code' => $code,
            'name' => $name,
            'base_url' => $baseUrl,
            'driver' => CustomVendor::DRIVER_OPENAI_COMPAT,
            'is_active' => 1,
            'description' => trim((string)($candidate['description'] ?? '')) ?: '本地/内网供应商（自动发现注入）',
            'test_model' => $testModel,
            'config' => [
                'discovered_from' => (string)($candidate['source'] ?? ''),
                'discovered_at' => date('c'),
            ],
        ], $existingId);
        $vendorId = (int)$vendor->getId();

        // 账户：ensureDefaultLocalAccount 后补写解析到的 api_key
        $account = $this->vendorService->ensureDefaultLocalAccount($code, $baseUrl);
        if ($apiKey !== '' && $account->getDecryptedApiKey() !== $apiKey) {
            $account->setEncryptedApiKey($apiKey);
            $account->setData(Account::schema_fields_UPDATED_AT, time());
            $account->save();
        }

        $sync = $this->vendorService->syncVendorModels($code, $baseUrl, $models, [], $account);

        return ['vendor_id' => $vendorId, 'models' => (int)($sync['saved'] ?? 0)];
    }

    /**
     * 剔除 model_code 已被其他供应商占用的模型（w_ai_model.model_code 全局唯一）
     *
     * @param array<int,array{model_code:string,name:string}> $models
     * @return array<int,array{model_code:string,name:string}>
     */
    private function filterSupplierConflicts(string $providerCode, array $models): array
    {
        if ($models === []) {
            return $models;
        }
        try {
            $proto = ObjectManager::getInstance(AiModel::class);
            $rows = clone $proto;
            $rows = $rows->reset()
                ->where(AiModel::schema_fields_MODEL_CODE, array_column($models, 'model_code'), 'IN')
                ->select()->fetchArray();
            if (!is_array($rows)) {
                return $models;
            }
            $occupied = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $supplier = $this->vendorService->normalizeCode((string)($row[AiModel::schema_fields_SUPPLIER] ?? ''));
                if ($supplier !== '' && $supplier !== $providerCode) {
                    $occupied[strtolower((string)($row[AiModel::schema_fields_MODEL_CODE] ?? ''))] = true;
                }
            }
            if ($occupied === []) {
                return $models;
            }
            return array_values(array_filter($models, static function (array $m) use ($occupied): bool {
                return !isset($occupied[strtolower((string)($m['model_code'] ?? ''))]);
            }));
        } catch (\Throwable) {
            return $models;
        }
    }

    private function findVendorId(string $code): int
    {
        try {
            $model = ObjectManager::getInstance(CustomVendor::class);
            $found = $model->clear()
                ->where(CustomVendor::schema_fields_CODE, $code)
                ->find()
                ->fetch();
            return $found && $found->getId() ? (int)$found->getId() : 0;
        } catch (\Throwable) {
            return 0;
        }
    }
}
