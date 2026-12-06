<?php

declare(strict_types=1);

namespace Weline\Websites\Service;

use Weline\Eav\Api\Attribute\AttributeDefinition;
use Weline\Eav\Api\Attribute\EntityAttributeStoreInterface;
use Weline\Framework\Http\Url;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RuntimeProviderResolver;
use Weline\Websites\Model\AiSiteBuilderSession;
use Weline\Websites\Model\Website;
use Weline\Websites\Model\WebsiteAttributeEntity;

/**
 * 建站智能体 × 聊天会话的站点上下文桥接
 *
 * 职责：
 * - is_ai_created 判定：Website EAV 属性优先，AiSiteBuilderSession.website_id 兜底；
 * - 传统站/AI 站的编辑器入口链接（ThemeEditor + AI 建站工作台）；
 * - AgentChatSession.metadata.website_id 的绑定读写（Weline_Agent 软依赖，class_exists 守卫）。
 */
class WebsiteAgentContextService
{
    public const AI_CREATED_ATTRIBUTE = 'is_ai_created';
    public const ATTRIBUTE_SET = 'default';
    public const ATTRIBUTE_GROUP = 'default';

    public function __construct(
        private readonly Url $url,
        private readonly RuntimeProviderResolver $runtimeProviders,
    ) {
    }

    /**
     * 网站是否由 AI 建站链路创建。
     * EAV is_ai_created=1 优先；其次 AiSiteBuilderSession.website_id 命中即视为 AI 创建。
     */
    public function isAiCreated(int $websiteId): bool
    {
        if ($websiteId <= 0) {
            return false;
        }

        try {
            $entity = $this->loadEntity($websiteId);
            if ($entity !== null) {
                $store = $this->attributeStore();
                $attribute = $store->getAttribute($entity, self::AI_CREATED_ATTRIBUTE);
                if ($attribute !== null) {
                    $value = $store->readValue($entity, $websiteId, $attribute);
                    if ($value === 1 || $value === '1' || $value === true || $value === 'yes') {
                        return true;
                    }
                }
            }
        } catch (\Throwable) {
            // EAV 未 provision/属性未声明时落到会话表兜底
        }

        return $this->hasBuilderSession($websiteId);
    }

    /**
     * 建站完成后写入 is_ai_created=1（属性不存在时先声明，幂等）。
     */
    public function markAiCreated(int $websiteId): void
    {
        if ($websiteId <= 0) {
            return;
        }

        try {
            $entity = $this->loadEntity($websiteId);
            if ($entity === null) {
                return;
            }
            $store = $this->attributeStore();
            $attribute = $store->getAttribute($entity, self::AI_CREATED_ATTRIBUTE);
            if ($attribute === null) {
                $attribute = $store->declareAttribute(
                    $entity,
                    new AttributeDefinition(
                        code: self::AI_CREATED_ATTRIBUTE,
                        name: 'AI 创建',
                        typeCode: 'select_yes_no',
                        multiple: false,
                        hasOption: true,
                        setCode: self::ATTRIBUTE_SET,
                        groupCode: self::ATTRIBUTE_GROUP,
                    ),
                );
            }
            $store->replaceValue($entity, $websiteId, $attribute, 1);
        } catch (\Throwable) {
            // EAV 写失败不阻断建站主链；AiSiteBuilderSession 兜底仍可判定
        }
    }

    /**
     * 站点编辑器入口（聊天内给用户的可视化编辑地址）。
     *
     * @return array{website_id:int,name:string,url:string,ai_created:bool,theme_editor:string,site_builder:string}
     */
    public function buildEditorContext(int $websiteId): array
    {
        $website = $this->loadWebsite($websiteId);
        $name = $website !== null ? (string)$website->getData(Website::schema_fields_NAME) : '';
        $siteUrl = $website !== null ? (string)$website->getData(Website::schema_fields_URL) : '';
        $aiCreated = $this->isAiCreated($websiteId);

        return [
            'website_id' => $websiteId,
            'name' => $name,
            'url' => $siteUrl,
            'ai_created' => $aiCreated,
            'theme_editor' => $this->url->getBackendUrl('theme/backend/theme-editor'),
            'site_builder' => $this->url->getBackendUrl('websites/backend/site-builder-agent'),
        ];
    }

    /**
     * 注入 WebsiteBuilderAgent system prompt 的站点上下文段。
     */
    public function buildAgentContextHint(int $websiteId): string
    {
        if ($websiteId <= 0) {
            return '';
        }
        $ctx = $this->buildEditorContext($websiteId);
        if ($ctx['name'] === '' && $ctx['url'] === '') {
            return '';
        }

        $lines = [
            '',
            '## 当前关联网站',
            '- 网站 ID：' . $websiteId,
            '- 名称：' . ($ctx['name'] !== '' ? $ctx['name'] : '—'),
            '- 站点地址：' . ($ctx['url'] !== '' ? $ctx['url'] : '—'),
        ];
        if ($ctx['ai_created']) {
            $lines[] = '- 创建方式：AI 建站工作台创建（is_ai_created=1），可由你继续协助修改。';
            $lines[] = '- 可视化编辑入口：主题编辑器 ' . $ctx['theme_editor'] . ' ；AI 建站工作台 ' . $ctx['site_builder'];
        } else {
            $lines[] = '- 创建方式：传统建站（非 AI 创建）。不要使用建站工具重建或覆盖该站。';
            $lines[] = '- 如用户要可视化修改，请在回复中给出以下编辑器地址让用户前往操作：';
            $lines[] = '  · 主题/布局编辑器：' . $ctx['theme_editor'];
            $lines[] = '  · AI 建站工作台（虚拟主题）：' . $ctx['site_builder'];
        }

        return implode("\n", $lines);
    }

    /**
     * 会话 ↔ 网站绑定：写 AgentChatSession.metadata.website_id（Weline_Agent 软依赖）。
     */
    public function bindSessionWebsite(int $sessionId, int $websiteId): bool
    {
        if ($sessionId <= 0 || $websiteId <= 0 || !class_exists(\Weline\Agent\Model\AgentChatSession::class)) {
            return false;
        }
        try {
            $session = ObjectManager::getInstance(\Weline\Agent\Model\AgentChatSession::class);
            $session->reset()->clearData()->load($sessionId);
            if (!$session->getId()) {
                return false;
            }
            $metadata = $session->getMetadata();
            $metadata['website_id'] = $websiteId;
            $session->setMetadata($metadata);
            $session->save();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** 读取会话绑定的网站 ID（无绑定返回 0）。 */
    public function resolveBoundWebsite(int $sessionId): int
    {
        if ($sessionId <= 0 || !class_exists(\Weline\Agent\Model\AgentChatSession::class)) {
            return 0;
        }
        try {
            $session = ObjectManager::getInstance(\Weline\Agent\Model\AgentChatSession::class);
            $session->reset()->clearData()->load($sessionId);
            if (!$session->getId()) {
                return 0;
            }
            return (int)($session->getMetadata()['website_id'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function hasBuilderSession(int $websiteId): bool
    {
        try {
            $session = ObjectManager::getInstance(AiSiteBuilderSession::class);
            $session->reset()->clearQuery()
                ->where(AiSiteBuilderSession::schema_fields_WEBSITE_ID, $websiteId)
                ->limit(1)
                ->select()
                ->fetch();
            return (bool)$session->getId();
        } catch (\Throwable) {
            return false;
        }
    }

    private function loadWebsite(int $websiteId): ?Website
    {
        try {
            $website = ObjectManager::getInstance(Website::class);
            $website->reset()->clearData()->load($websiteId);
            return $website->getId() ? $website : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function loadEntity(int $websiteId): ?WebsiteAttributeEntity
    {
        try {
            $entity = ObjectManager::getInstance(WebsiteAttributeEntity::class);
            $entity->reset()->clearData()->load(WebsiteAttributeEntity::schema_fields_ID, $websiteId);
            return $entity->getId() ? $entity : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function attributeStore(): EntityAttributeStoreInterface
    {
        $store = $this->runtimeProviders->resolve(EntityAttributeStoreInterface::class);
        if (!$store instanceof EntityAttributeStoreInterface) {
            throw new \RuntimeException('website_eav_provider_unavailable');
        }
        return $store;
    }
}
