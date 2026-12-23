<?php
declare(strict_types=1);

namespace Weline\Ai\Service\Provider;

use Weline\Ai\Model\AiModel;
use Weline\Ai\Model\Provider\Account;
use Weline\Ai\Model\Provider\CustomVendor;
use Weline\Framework\Manager\ObjectManager;

/**
 * 用户自定义模型配置服务（聊天界面「添加自定义模型」）
 *
 * 把「模型名 + 模型代码 + OpenAI 兼容端点 + API Key」落成三件套：
 * 自定义供应商（ai_custom_vendor）→ 供应商账户（ai_provider_account）→ 模型（ai_model）。
 * 与 Ai 后台「自定义供应商 / 供应商 / 模型」管理页共用同一份数据：
 * 聊天界面创建后在 Ai 模块可见可编辑，反之亦然。
 */
final class UserCustomModelService
{
    /** 聊天界面创建的自定义供应商代码前缀（与后台手工创建的供应商区分） */
    public const VENDOR_CODE_PREFIX = 'ucm_';

    private const MODEL_CODE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,99}$/';

    public function __construct(
        private readonly ?CustomVendorService $customVendorService = null,
    ) {
    }

    private function vendorService(): CustomVendorService
    {
        return $this->customVendorService ?? ObjectManager::getInstance(CustomVendorService::class);
    }

    /**
     * 新增/更新一个用户自定义模型。
     *
     * 同一端点（base_url）复用同一供应商；同一模型代码重复提交即更新名称与 Key。
     *
     * @return array{model_code:string,name:string,supplier:string,account_id:int,vendor_code:string}
     */
    public function upsert(string $name, string $modelCode, string $baseUrl, string $apiKey = ''): array
    {
        $name = trim($name);
        $modelCode = trim($modelCode);
        $baseUrl = rtrim(trim($baseUrl), '/');
        $apiKey = trim($apiKey);

        if ($name === '' || mb_strlen($name) > 255) {
            throw new \InvalidArgumentException(__('模型名称必填，且不超过 255 个字符'));
        }
        if ($modelCode === '' || preg_match(self::MODEL_CODE_PATTERN, $modelCode) !== 1) {
            throw new \InvalidArgumentException(__('模型代码只允许字母、数字与 . _ : / -，须以字母或数字开头，最长 100 字符'));
        }
        if ($baseUrl === '' || filter_var($baseUrl, FILTER_VALIDATE_URL) === false || preg_match('#^https?://#i', $baseUrl) !== 1) {
            throw new \InvalidArgumentException(__('接口地址必须是 http(s) URL'));
        }
        if (strlen($apiKey) > 4096) {
            throw new \InvalidArgumentException(__('API Key 过长'));
        }

        $vendorCode = self::vendorCodeFor($baseUrl);
        $vendorModel = ObjectManager::getInstance(CustomVendor::class)->clearData();
        $vendorModel->clear()
            ->where(CustomVendor::schema_fields_CODE, $vendorCode)
            ->find()
            ->fetch();
        $vendorId = (int)$vendorModel->getId();
        $host = (string)(parse_url($baseUrl, PHP_URL_HOST) ?: 'custom');

        $vendor = $this->vendorService()->saveFromRequest([
            'code' => $vendorCode,
            'name' => mb_substr('自定义 · ' . $host, 0, 100),
            'base_url' => $baseUrl,
            'driver' => CustomVendor::DRIVER_OPENAI_COMPAT,
            'is_active' => 1,
            'description' => '聊天界面「添加自定义模型」创建；可在 Ai 后台管理',
            'test_model' => $modelCode,
            'config' => ['source' => CustomVendor::SOURCE_CUSTOM],
        ], $vendorId);

        $account = $this->vendorService()->ensureDefaultLocalAccount(
            (string)$vendor->getData(CustomVendor::schema_fields_CODE),
            $baseUrl
        );
        if ($apiKey !== '') {
            $account->setEncryptedApiKey($apiKey);
            $account->setData(Account::schema_fields_IS_ACTIVE, 1);
            $account->setData(Account::schema_fields_IS_DEFAULT, 1);
            $account->setData(Account::schema_fields_UPDATED_AT, time());
            $account->save();
        }

        $this->vendorService()->syncVendorModels(
            (string)$vendor->getData(CustomVendor::schema_fields_CODE),
            $baseUrl,
            [[
                'model_code' => $modelCode,
                'name' => $name,
                'is_active' => 1,
            ]],
            [],
            $account
        );

        $row = ObjectManager::getInstance(AiModel::class)->clearData();
        $row->clear()
            ->where(AiModel::schema_fields_MODEL_CODE, $modelCode)
            ->find()
            ->fetch();
        if (!$row->getId()) {
            throw new \RuntimeException(__('模型保存后未找到，请重试'));
        }

        return [
            'model_code' => (string)$row->getData(AiModel::schema_fields_MODEL_CODE),
            'name' => (string)$row->getData(AiModel::schema_fields_NAME),
            'supplier' => (string)$row->getData(AiModel::schema_fields_SUPPLIER),
            'account_id' => (int)$account->getId(),
            'vendor_code' => (string)$vendor->getData(CustomVendor::schema_fields_CODE),
        ];
    }

    /**
     * 列出聊天界面创建的自定义模型（ucm_ 前缀供应商）。
     *
     * @return list<array{model_code:string,name:string,supplier:string,base_url:string,is_active:int}>
     */
    public function list(): array
    {
        $rows = ObjectManager::getInstance(AiModel::class)
            ->reset()->clearQuery()
            ->where(AiModel::schema_fields_SUPPLIER, self::VENDOR_CODE_PREFIX . '%', 'LIKE')
            ->order(AiModel::schema_fields_ID, 'DESC')
            ->limit(200)
            ->select()->fetchArray();

        $out = [];
        foreach (is_array($rows) ? $rows : [] as $m) {
            if (!is_array($m)) {
                continue;
            }
            $providerConfig = json_decode((string)($m[AiModel::schema_fields_PROVIDER_CONFIG] ?? ''), true);
            $out[] = [
                'model_code' => (string)($m[AiModel::schema_fields_MODEL_CODE] ?? ''),
                'name' => (string)($m[AiModel::schema_fields_NAME] ?? ''),
                'supplier' => (string)($m[AiModel::schema_fields_SUPPLIER] ?? ''),
                'base_url' => is_array($providerConfig) ? (string)($providerConfig['base_url'] ?? '') : '',
                'is_active' => (int)($m[AiModel::schema_fields_IS_ACTIVE] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * 停用一个聊天界面创建的自定义模型（软删除：从选择器消失，Ai 后台仍可见可恢复）。
     * 只允许操作 ucm_ 前缀供应商的行，防误伤其它模型。
     */
    public function remove(string $modelCode): bool
    {
        $modelCode = trim($modelCode);
        if ($modelCode === '') {
            return false;
        }
        $row = ObjectManager::getInstance(AiModel::class);
        $row->reset()->clearQuery()
            ->where(AiModel::schema_fields_MODEL_CODE, $modelCode)
            ->where(AiModel::schema_fields_SUPPLIER, self::VENDOR_CODE_PREFIX . '%', 'LIKE')
            ->find()->fetch();
        if (!$row->getId()) {
            return false;
        }
        $row->setData(AiModel::schema_fields_IS_ACTIVE, 0);
        $row->save();
        return true;
    }

    /** 同一端点稳定映射到同一供应商代码（后台可见、可编辑） */
    public static function vendorCodeFor(string $baseUrl): string
    {
        return self::VENDOR_CODE_PREFIX . substr(sha1(strtolower(rtrim(trim($baseUrl), '/'))), 0, 10);
    }
}
