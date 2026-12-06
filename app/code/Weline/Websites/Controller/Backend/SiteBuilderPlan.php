<?php

declare(strict_types=1);

namespace Weline\Websites\Controller\Backend;

use Weline\Framework\Acl\Acl;
use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\Http\Sse\CollectingSseWriter;
use Weline\Framework\Http\Sse\SseWriter;
use Weline\Framework\Http\Url;
use Weline\Websites\Model\AiSiteBuilderEvent;
use Weline\Websites\Model\AiSitePlanDraft;
use Weline\Websites\Service\AiWorkbench\AiModelOptionService;
use Weline\Websites\Service\AiWorkbench\DomainPurchaseWorkbenchService;
use Weline\Websites\Service\AiWorkbench\EventStreamService;
use Weline\Websites\Service\AiWorkbench\MessageService;
use Weline\Websites\Service\AiWorkbench\PlanDraftService;
use Weline\Websites\Service\AiWorkbench\PlanGenerationService;
use Weline\Websites\Service\AiWorkbench\ProviderRegistry;
use Weline\Websites\Service\AiWorkbench\ProviderWorkbenchService;
use Weline\Websites\Service\AiWorkbench\SessionService;

#[Acl('Weline_Websites::site_builder_plan', 'AI Site Plan Flow', 'tree', 'Draft-first AI site planning flow', 'Weline_Websites::website_service')]
class SiteBuilderPlan extends BackendController
{
    public function __construct(
        private readonly PlanDraftService $planDraftService,
        private readonly PlanGenerationService $planGenerationService,
        private readonly ProviderRegistry $providerRegistry,
        private readonly ProviderWorkbenchService $providerWorkbenchService,
        private readonly SessionService $sessionService,
        private readonly EventStreamService $eventStreamService,
        private readonly MessageService $messageService,
        private readonly DomainPurchaseWorkbenchService $domainPurchaseWorkbenchService,
        private readonly Url $url,
        private readonly AiModelOptionService $aiModelOptions,
    ) {
    }

    #[Acl('Weline_Websites::site_builder_agent_create_session', 'Generate Draft Site Plan', 'bolt', 'Create or update a site planning draft', 'Weline_Websites::site_builder_agent')]
    public function postGenerate(): string
    {
        $adminId = $this->getAdminId();
        if ($adminId <= 0) {
            return $this->fetchJson(['success' => false, 'message' => __('Login required')]);
        }

        $description = \trim((string)$this->getRequestBodyValue('description', ''));
        $providerCode = \trim((string)$this->getRequestBodyValue('provider_code', 'websites_default'));
        $draftPublicId = \trim((string)$this->getRequestBodyValue('draft_public_id', ''));
        $references = $this->normalizeReferenceUrls($this->getRequestBodyValue('reference_urls', ''));
        $buildMode = $this->normalizeBuildMode((string)$this->getRequestBodyValue('build_mode', ''));
        $contentLocale = \trim((string)(
            $this->getRequestBodyValue('content_locale', '')
            ?: $this->getRequestBodyValue('language', '')
            ?: $this->getRequestBodyValue('default_locale', '')
        ));
        $planLocale = \trim((string)$this->getRequestBodyValue('plan_locale', ''));
        $languageCodes = $this->normalizeLocaleList($this->getRequestBodyValue('language_codes', []));

        if ($description === '' && $references === []) {
            return $this->fetchJson(['success' => false, 'message' => __('Please provide a site request or reference URL first')]);
        }

        $draft = $draftPublicId !== ''
            ? $this->planDraftService->loadByPublicId($draftPublicId, $adminId)
            : null;
        if ($draft === null) {
            $draft = $this->planDraftService->createDraft($adminId, $providerCode, [
                'initial_description' => $description,
                'description' => $description,
                'reference_urls' => $references,
                'content_locale' => $contentLocale,
                'plan_locale' => $planLocale,
                'language_codes' => $languageCodes,
                'chat_messages' => [],
                'fake_mode' => $this->isFakeModeRequested() ? 1 : 0,
            ], $buildMode);
        }

        $payload = $draft->getPayloadArray();
        $payload['initial_description'] = $payload['initial_description'] ?? $description;
        $payload['description'] = $description !== '' ? $description : (string)($payload['description'] ?? '');
        $payload['reference_urls'] = $references !== [] ? $references : $this->normalizeReferenceUrls($payload['reference_urls'] ?? []);
        $payload['pending_plan_message'] = $description !== '' ? $description : (string)($payload['description'] ?? '');
        $payload['pending_plan_action'] = 'generate';
        $payload['build_mode'] = $buildMode;
        $payload['fake_mode'] = $this->isFakeModeRequested() ? 1 : (int)($payload['fake_mode'] ?? 0);
        if ($contentLocale !== '') {
            $payload['content_locale'] = $contentLocale;
            $payload['default_locale'] = $contentLocale;
        }
        if ($planLocale !== '') {
            $payload['plan_locale'] = $planLocale;
        }
        if ($languageCodes !== []) {
            $payload['language_codes'] = $languageCodes;
        }
        $payload = $this->aiModelOptions->applyToScope(
            $payload,
            (string)$this->getRequestBodyValue('ai_model_code', '')
        );
        $payload['chat_messages'] = $this->appendDraftMessage($payload['chat_messages'] ?? [], 'user', $description);
        $this->planDraftService->savePayload($draft->getId(), $adminId, $payload);

        return $this->fetchJson([
            'success' => true,
            'draft_public_id' => $draft->getPublicId(),
            'stream_url' => $this->url->getBackendUrl('websites/backend/site-builder-plan/stream-sse', ['draft_public_id' => $draft->getPublicId()]),
            'draft' => $this->planDraftService->buildDraftView($draft->getPublicId(), $adminId),
        ]);
    }

    #[Acl('Weline_Websites::site_builder_agent_create_session', 'Polish Site Brief', 'sparkles', 'Polish the one-sentence site requirement', 'Weline_Websites::site_builder_agent')]
    public function postPolishDescription(): string
    {
        $adminId = $this->getAdminId();
        if ($adminId <= 0) {
            return $this->fetchJson(['success' => false, 'message' => __('Login required')]);
        }

        $description = \trim((string)$this->getRequestBodyValue('description', ''));
        $contentLocale = \trim((string)(
            $this->getRequestBodyValue('content_locale', '')
            ?: $this->getRequestBodyValue('language', '')
            ?: $this->getRequestBodyValue('default_locale', '')
        ));
        $planLocale = \trim((string)$this->getRequestBodyValue('plan_locale', ''));
        $languageCodes = $this->normalizeLocaleList($this->getRequestBodyValue('language_codes', []));
        $modelCode = $this->aiModelOptions->normalizeCode($this->getRequestBodyValue('ai_model_code', ''));

        return $this->fetchJson(
            $this->planGenerationService->polishDescription(
                $description,
                $this->isFakeModeRequested(),
                $contentLocale,
                $planLocale,
                $languageCodes,
                $modelCode !== '' ? $modelCode : null
            )
        );
    }

    #[Acl('Weline_Websites::site_builder_agent_create_session', 'Revise Draft Site Plan', 'edit', 'Revise an existing site planning draft', 'Weline_Websites::site_builder_agent')]
    public function postRevise(): string
    {
        $adminId = $this->getAdminId();
        $draftPublicId = \trim((string)$this->getRequestBodyValue('draft_public_id', ''));
        $message = \trim((string)$this->getRequestBodyValue('message', ''));
        $references = $this->normalizeReferenceUrls($this->getRequestBodyValue('reference_urls', ''));
        $contentLocale = \trim((string)(
            $this->getRequestBodyValue('content_locale', '')
            ?: $this->getRequestBodyValue('language', '')
            ?: $this->getRequestBodyValue('default_locale', '')
        ));
        $planLocale = \trim((string)$this->getRequestBodyValue('plan_locale', ''));
        $languageCodes = $this->normalizeLocaleList($this->getRequestBodyValue('language_codes', []));

        if ($adminId <= 0 || $draftPublicId === '' || $message === '') {
            return $this->fetchJson(['success' => false, 'message' => __('Invalid draft revision payload')]);
        }

        $draft = $this->planDraftService->loadByPublicId($draftPublicId, $adminId);
        if (!$draft instanceof AiSitePlanDraft) {
            return $this->fetchJson(['success' => false, 'message' => __('Plan draft not found')]);
        }

        $payload = $draft->getPayloadArray();
        if ($references !== []) {
            $payload['reference_urls'] = $references;
        }
        if ($contentLocale !== '') {
            $payload['content_locale'] = $contentLocale;
            $payload['default_locale'] = $contentLocale;
        }
        if ($planLocale !== '') {
            $payload['plan_locale'] = $planLocale;
        }
        if ($languageCodes !== []) {
            $payload['language_codes'] = $languageCodes;
        }
        $payload = $this->aiModelOptions->applyToScope(
            $payload,
            (string)$this->getRequestBodyValue('ai_model_code', '')
        );
        $payload['pending_plan_message'] = $message;
        $payload['pending_plan_action'] = 'revise';
        $payload['chat_messages'] = $this->appendDraftMessage($payload['chat_messages'] ?? [], 'user', $message);
        $this->planDraftService->savePayload($draft->getId(), $adminId, $payload);

        return $this->fetchJson([
            'success' => true,
            'draft_public_id' => $draft->getPublicId(),
            'stream_url' => $this->url->getBackendUrl('websites/backend/site-builder-plan/stream-sse', ['draft_public_id' => $draft->getPublicId()]),
            'draft' => $this->planDraftService->buildDraftView($draft->getPublicId(), $adminId),
        ]);
    }

    #[Acl('Weline_Websites::site_builder_agent_stream', 'Stream Draft Site Plan', 'wifi', 'Stream site plan generation', 'Weline_Websites::site_builder_agent')]
    public function getStream(): mixed
    {
        return $this->handleStreamSse();
    }

    #[Acl('Weline_Websites::site_builder_agent_stream', 'Stream Draft Site Plan SSE', 'circle', 'Stream site plan generation via SSE endpoint', 'Weline_Websites::site_builder_agent')]
    public function getStreamSse(): mixed
    {
        return $this->handleStreamSse();
    }

    private function handleStreamSse(): mixed
    {
        @\set_time_limit(0);
        @\ignore_user_abort(true);

        $sse = $this->createSseWriter();
        $sse->start();

        $adminId = $this->getAdminId();
        $draftPublicId = \trim((string)$this->request->getGet('draft_public_id', ''));
        if ($adminId <= 0 || $draftPublicId === '') {
            $sse->sendError((string)__('Invalid plan stream parameters'));
            $sse->complete(['success' => false]);
            return $this->finishSseIfCollect($sse);
        }

        $draft = $this->planDraftService->loadByPublicId($draftPublicId, $adminId);
        if (!$draft instanceof AiSitePlanDraft) {
            $sse->sendError((string)__('Plan draft not found'));
            $sse->complete(['success' => false]);
            return $this->finishSseIfCollect($sse);
        }

        $payload = $draft->getPayloadArray();
        if ($this->isFakeModeRequested()) {
            $payload['fake_mode'] = 1;
        }
        $pendingMessage = \trim((string)($payload['pending_plan_message'] ?? $payload['description'] ?? ''));
        $sse->sendEvent('start', [
            'message' => (string)__('Plan generation started'),
            'draft_public_id' => $draft->getPublicId(),
        ]);
        if (\is_array($payload['current_plan'] ?? null)) {
            $sse->sendEvent('snapshot', [
                'message' => (string)__('Loaded current draft plan'),
                'plan' => $payload['current_plan'],
                'draft_public_id' => $draft->getPublicId(),
            ]);
        }

        try {
            $plan = $this->planGenerationService->generatePlan(
                $payload,
                $pendingMessage,
                static function (string $eventType, array $data) use ($sse): void {
                    if ($sse->isAlive()) {
                        $sse->sendEvent($eventType, $data);
                    }
                }
            );

            $version = $this->planDraftService->appendPlanVersion(
                $draft->getId(),
                $adminId,
                $plan,
                (string)($payload['pending_plan_action'] ?? 'generate'),
                $pendingMessage
            );
            if ($version === null || $version->getId() <= 0) {
                throw new \RuntimeException((string)__('Failed to persist plan version'));
            }

            // 重新加载，避免沿用过期 $draft payload 覆盖刚写入的 current_version_id / current_plan
            $fresh = $this->planDraftService->loadByPublicId($draft->getPublicId(), $adminId);
            $latestPayload = $fresh instanceof AiSitePlanDraft ? $fresh->getPayloadArray() : $draft->getPayloadArray();
            $latestPayload['pending_plan_message'] = '';
            $latestPayload['pending_plan_action'] = '';
            $latestPayload['current_plan'] = $plan;
            $latestPayload['current_plan_version_id'] = $version->getId();
            $latestPayload['build_mode'] = (string)($plan['build_mode'] ?? ($fresh instanceof AiSitePlanDraft ? $fresh->getBuildMode() : $draft->getBuildMode()));
            $latestPayload['chat_messages'] = $this->appendDraftMessage(
                $latestPayload['chat_messages'] ?? [],
                'assistant',
                (string)($plan['plan_markdown'] ?? '')
            );
            $this->planDraftService->savePayload($draft->getId(), $adminId, $latestPayload);
        } catch (\Throwable $throwable) {
            $message = (string)$throwable->getMessage();
            $sse->sendError($message !== '' ? $message : (string)__('Plan generation failed'));
            $sse->complete([
                'success' => false,
                'draft_public_id' => $draft->getPublicId(),
                'message' => $message,
            ]);
            return $this->finishSseIfCollect($sse);
        }

        $sse->sendEvent('done', [
            'success' => true,
            'message' => (string)__('Plan generation finished'),
            'draft_public_id' => $draft->getPublicId(),
            'version_id' => $version->getId(),
            'plan' => $plan,
            'draft' => $this->planDraftService->buildDraftView($draft->getPublicId(), $adminId),
        ]);
        $sse->complete([
            'success' => true,
            'draft_public_id' => $draft->getPublicId(),
            'plan' => $plan,
        ]);

        return $this->finishSseIfCollect($sse);
    }

    private function isSseCollectMode(): bool
    {
        return (string)$this->request->getGet('collect', '') === '1'
            || (string)$this->request->getPost('collect', '') === '1';
    }

    /** @return SseWriter|CollectingSseWriter */
    private function createSseWriter(): object
    {
        return $this->isSseCollectMode() ? new CollectingSseWriter() : new SseWriter();
    }

    /** @param SseWriter|CollectingSseWriter $sse */
    private function finishSseIfCollect(object $sse): ?string
    {
        if ($sse instanceof CollectingSseWriter) {
            return \json_encode($sse->toArray(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        }

        return null;
    }

    #[Acl('Weline_Websites::site_builder_agent_set_stage', 'Confirm Draft Site Plan', 'check', 'Confirm the latest generated plan draft', 'Weline_Websites::site_builder_agent')]
    public function postConfirm(): string
    {
        $adminId = $this->getAdminId();
        $draftPublicId = \trim((string)$this->getRequestBodyValue('draft_public_id', ''));
        if ($adminId <= 0 || $draftPublicId === '') {
            return $this->fetchJson(['success' => false, 'message' => __('Invalid plan confirmation request')]);
        }

        $draft = $this->planDraftService->loadByPublicId($draftPublicId, $adminId);
        if (!$draft instanceof AiSitePlanDraft) {
            return $this->fetchJson(['success' => false, 'message' => __('Plan draft not found')]);
        }

        if (!$this->planDraftService->confirmDraft($draft->getId(), $adminId)) {
            return $this->fetchJson(['success' => false, 'message' => __('Please generate a plan before confirming it')]);
        }

        return $this->fetchJson([
            'success' => true,
            'message' => (string)__('Plan confirmed'),
            'draft' => $this->planDraftService->buildDraftView($draft->getPublicId(), $adminId),
        ]);
    }

    #[Acl('Weline_Websites::domain_pool_api_list', 'List Local Pool Domains For Draft', 'search', 'List local domain pool options for the site plan draft', 'Weline_Websites::site_builder_agent')]
    public function getLocalPool(): string
    {
        $adminId = $this->getAdminId();
        $draftPublicId = \trim((string)$this->request->getGet('draft_public_id', ''));
        $search = \trim((string)$this->request->getGet('search', ''));
        $limit = (int)$this->request->getGet('limit', 50);

        if ($adminId <= 0 || $draftPublicId === '') {
            return $this->fetchJson(['success' => false, 'message' => __('Invalid local pool request')]);
        }

        $draft = $this->planDraftService->loadByPublicId($draftPublicId, $adminId);
        if (!$draft instanceof AiSitePlanDraft) {
            return $this->fetchJson(['success' => false, 'message' => __('Plan draft not found')]);
        }

        return $this->fetchJson([
            'success' => true,
            'items' => $this->planDraftService->listAvailableLocalPoolDomains($draft->getId(), $adminId, $search, $limit),
        ]);
    }

    #[Acl('Weline_Websites::domain_pool_api_list', 'Reserve Local Pool Domain', 'lock', 'Reserve a local pool domain for the site plan draft', 'Weline_Websites::site_builder_agent')]
    public function postReserveLocalPool(): string
    {
        $adminId = $this->getAdminId();
        $draftPublicId = \trim((string)$this->getRequestBodyValue('draft_public_id', ''));
        $poolId = (int)$this->getRequestBodyValue('pool_id', 0);
        $accountId = (int)$this->getRequestBodyValue('account_id', 0);

        if ($adminId <= 0 || $draftPublicId === '' || $poolId <= 0) {
            return $this->fetchJson(['success' => false, 'message' => __('Invalid local pool reserve request')]);
        }

        $draft = $this->planDraftService->loadByPublicId($draftPublicId, $adminId);
        if (!$draft instanceof AiSitePlanDraft) {
            return $this->fetchJson(['success' => false, 'message' => __('Plan draft not found')]);
        }

        $result = $this->planDraftService->reserveLocalPoolDomain($draft->getId(), $adminId, $poolId, $accountId);
        if (empty($result['success'])) {
            return $this->fetchJson($result);
        }

        return $this->fetchJson(\array_replace($result, [
            'draft' => $this->planDraftService->buildDraftView($draft->getPublicId(), $adminId),
        ]));
    }

    #[Acl('Weline_Websites::site_builder_agent_check_domain', 'Select Draft Domain', 'globe', 'Persist a domain choice on the current site plan draft', 'Weline_Websites::site_builder_agent')]
    public function postSelectDomain(): string
    {
        $adminId = $this->getAdminId();
        $draftPublicId = \trim((string)$this->getRequestBodyValue('draft_public_id', ''));
        $domain = \strtolower(\trim((string)$this->getRequestBodyValue('domain', '')));
        $domainSource = \trim((string)$this->getRequestBodyValue('domain_source', ''));
        $accountId = (int)$this->getRequestBodyValue('account_id', 0);

        if ($adminId <= 0 || $draftPublicId === '' || $domain === '' || $domainSource === '') {
            return $this->fetchJson(['success' => false, 'message' => __('Invalid domain selection payload')]);
        }

        $draft = $this->planDraftService->loadByPublicId($draftPublicId, $adminId);
        if (!$draft instanceof AiSitePlanDraft) {
            return $this->fetchJson(['success' => false, 'message' => __('Plan draft not found')]);
        }

        $siteReady = $domainSource === AiSitePlanDraft::DOMAIN_SOURCE_LOCAL_POOL ? 1 : 0;
        $this->planDraftService->bindDomainSelection(
            $draft->getId(),
            $adminId,
            $domain,
            $domainSource,
            0,
            $accountId,
            ['site_ready' => $siteReady]
        );

        return $this->fetchJson([
            'success' => true,
            'message' => (string)__('Domain selected: %{domain}', ['domain' => $domain]),
            'draft' => $this->planDraftService->buildDraftView($draft->getPublicId(), $adminId),
        ]);
    }

    #[Acl('Weline_Websites::site_builder_agent_create_session', 'Create Session From Draft', 'circle', 'Create the formal site builder session from a confirmed draft', 'Weline_Websites::site_builder_agent')]
    public function postCreateSession(): string
    {
        $adminId = $this->getAdminId();
        $draftPublicId = \trim((string)$this->getRequestBodyValue('draft_public_id', ''));
        if ($adminId <= 0 || $draftPublicId === '') {
            return $this->fetchJson(['success' => false, 'message' => __('Invalid session creation payload')]);
        }

        $draft = $this->planDraftService->loadByPublicId($draftPublicId, $adminId);
        if (!$draft instanceof AiSitePlanDraft) {
            return $this->fetchJson(['success' => false, 'message' => __('Plan draft not found')]);
        }
        if ($draft->getStatus() !== AiSitePlanDraft::STATUS_CONFIRMED) {
            return $this->fetchJson(['success' => false, 'message' => __('Please confirm the plan before creating a workspace session')]);
        }
        if ($draft->getSelectedDomain() === '') {
            return $this->fetchJson(['success' => false, 'message' => __('Please select a domain before creating a workspace session')]);
        }

        $providerCode = $draft->getProviderCode() !== '' ? $draft->getProviderCode() : 'websites_default';
        $provider = $this->providerRegistry->getProvider($providerCode);
        if ($provider === null || !$provider->isEnabled()) {
            return $this->fetchJson(['success' => false, 'message' => __('Unknown or disabled provider: %{code}', ['code' => $providerCode])]);
        }

        $payload = $draft->getPayloadArray();
        $scope = $this->buildSessionScopeFromDraft($draft, $payload);
        $providerConfig = $this->providerWorkbenchService->buildWorkbenchConfig(
            $providerCode,
            $adminId,
            null,
            $scope,
            [
                'draft' => [
                    'public_id' => $draft->getPublicId(),
                    'current_version_id' => $draft->getCurrentVersionId(),
                ],
            ],
            [
                'source' => 'site_builder_plan_draft',
                'draft_public_id' => $draft->getPublicId(),
            ]
        );

        try {
            $session = $this->sessionService->createSession(
                $providerCode,
                $adminId,
                \is_array($providerConfig['scope'] ?? null) ? $providerConfig['scope'] : [],
                \is_array($providerConfig['provider_state'] ?? null) ? $providerConfig['provider_state'] : [],
                (string)($providerConfig['initial_stage'] ?? 'prepare')
            );
        } catch (\Throwable $throwable) {
            return $this->fetchJson(['success' => false, 'message' => __('Failed to create workspace session: %{message}', ['message' => $throwable->getMessage()])]);
        }

        $this->sessionService->bindDomain($session->getId(), $adminId, $draft->getSelectedDomain(), $draft->getRegistrarAccountId());
        $this->eventStreamService->appendEvent(
            $session->getId(),
            $adminId,
            (string)($providerConfig['initial_stage'] ?? 'prepare'),
            'session_created_from_draft',
            [
                'draft_public_id' => $draft->getPublicId(),
                'provider_code' => $providerCode,
                'selected_domain' => $draft->getSelectedDomain(),
                'selected_domain_source' => $draft->getSelectedDomainSource(),
            ],
            AiSiteBuilderEvent::LEVEL_INFO
        );
        $description = \trim((string)($payload['description'] ?? $payload['initial_description'] ?? ''));
        if ($description !== '') {
            $this->messageService->appendMessage($session->getId(), $adminId, 'user', $description, 'brief');
        }
        if (\is_array($payload['current_plan'] ?? null) && \trim((string)($payload['current_plan']['plan_markdown'] ?? '')) !== '') {
            $this->messageService->appendMessage(
                $session->getId(),
                $adminId,
                'assistant',
                (string)$payload['current_plan']['plan_markdown'],
                'plan'
            );
        }

        if ($draft->getSelectedDomainSource() !== AiSitePlanDraft::DOMAIN_SOURCE_LOCAL_POOL) {
            $this->domainPurchaseWorkbenchService->queuePurchase($session->getId(), $adminId, [
                'target_domain' => $draft->getSelectedDomain(),
                'selected_domain' => $draft->getSelectedDomain(),
                'selected_domain_source' => $draft->getSelectedDomainSource(),
                'selected_pool_id' => $draft->getSelectedPoolId(),
                'preferred_registrar_account_id' => $draft->getRegistrarAccountId(),
                'registrar_account_id' => $draft->getRegistrarAccountId(),
                'site_ready' => 0,
                'fake_mode' => !empty($payload['fake_mode']) ? 1 : 0,
            ]);
        }

        $this->planDraftService->markConverted($draft->getId(), $adminId);
        $workspaceUrl = $this->url->getBackendUrl('websites/backend/site-builder-agent/workspace', ['public_id' => $session->getPublicId()]);

        return $this->fetchJson([
            'success' => true,
            'message' => (string)__('Workspace session created'),
            'public_id' => $session->getPublicId(),
            'workspace_url' => $workspaceUrl,
            'linked_domain_source' => $draft->getSelectedDomainSource(),
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function buildSessionScopeFromDraft(AiSitePlanDraft $draft, array $payload): array
    {
        $plan = \is_array($payload['current_plan'] ?? null) ? $payload['current_plan'] : [];
        $buildMode = $this->normalizeBuildMode((string)($plan['build_mode'] ?? $draft->getBuildMode()));
        $workspaceTrack = $buildMode === 'html_blocks' ? 'html_blocks' : 'virtual_theme';
        $siteReady = $draft->getSelectedDomainSource() === AiSitePlanDraft::DOMAIN_SOURCE_LOCAL_POOL ? 1 : 0;

        $scope = [
            'created_from' => 'site_builder_plan_draft',
            'provider_code' => $draft->getProviderCode(),
            'plan_draft_public_id' => $draft->getPublicId(),
            'plan_version_id' => $draft->getCurrentVersionId(),
            'confirmed_plan' => 1,
            'user_description' => (string)($payload['description'] ?? $payload['initial_description'] ?? ''),
            'brief_description' => (string)($plan['brief_description'] ?? $payload['description'] ?? ''),
            'site_title' => (string)($plan['site_title'] ?? ''),
            'site_tagline' => (string)($plan['site_tagline'] ?? ''),
            'build_mode' => $buildMode,
            'workspace_track' => $workspaceTrack,
            'page_types' => \is_array($plan['page_types'] ?? null) ? $plan['page_types'] : ['home_page', 'about_page', 'contact_page'],
            'page_types_user_customized' => 1,
            'seo_keywords' => \is_array($plan['seo_keywords'] ?? null) ? $plan['seo_keywords'] : [],
            'site_plan' => $plan,
            'reference_urls' => \is_array($payload['reference_urls'] ?? null) ? $payload['reference_urls'] : [],
            'selected_domain' => $draft->getSelectedDomain(),
            'target_domain' => $draft->getSelectedDomain(),
            'selected_domain_source' => $draft->getSelectedDomainSource(),
            'selected_pool_id' => $draft->getSelectedPoolId(),
            'preferred_registrar_account_id' => $draft->getRegistrarAccountId(),
            'registrar_account_id' => $draft->getRegistrarAccountId(),
            'site_ready' => $siteReady,
            'fake_mode' => !empty($payload['fake_mode']) ? 1 : 0,
            'default_language' => (string)($payload['content_locale'] ?? $payload['default_locale'] ?? $payload['default_language'] ?? ''),
            'default_locale' => (string)($payload['content_locale'] ?? $payload['default_locale'] ?? $payload['default_language'] ?? ''),
            'plan_locale' => (string)($payload['plan_locale'] ?? $payload['content_locale'] ?? $payload['default_locale'] ?? ''),
            'language_codes' => $this->normalizeLocaleList($payload['language_codes'] ?? []),
        ];

        return $this->aiModelOptions->applyToScope($scope, (string)($payload[AiModelOptionService::SCOPE_KEY] ?? ''));
    }

    /**
     * @return list<string>
     */
    private function normalizeLocaleList(mixed $raw): array
    {
        if (\is_string($raw)) {
            $raw = \preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (!\is_array($raw)) {
            return [];
        }

        $values = [];
        foreach ($raw as $item) {
            if (!\is_scalar($item)) {
                continue;
            }
            $value = \trim(\str_replace('-', '_', (string)$item));
            if ($value === '' || !\preg_match('/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,8}){0,3}$/', $value)) {
                continue;
            }
            if (!\in_array($value, $values, true)) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        $values = [];
        foreach ($raw as $item) {
            if (!\is_scalar($item)) {
                continue;
            }
            $value = \trim((string)$item);
            if ($value !== '' && !\in_array($value, $values, true)) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    private function normalizeReferenceUrls(mixed $raw): array
    {
        if (\is_array($raw)) {
            $items = $raw;
        } elseif (\is_string($raw) && \trim($raw) !== '') {
            $decoded = \json_decode($raw, true);
            $items = \is_array($decoded)
                ? $decoded
                : (\preg_split('/[\r\n,]+/', $raw, -1, \PREG_SPLIT_NO_EMPTY) ?: []);
        } else {
            $items = [];
        }

        $result = [];
        foreach ($items as $item) {
            if (!\is_scalar($item)) {
                continue;
            }
            $value = \trim((string)$item);
            if ($value === '' || \in_array($value, $result, true)) {
                continue;
            }
            $result[] = $value;
        }

        return $result;
    }

    /**
     * @param mixed $raw
     * @return list<array{role:string,content:string}>
     */
    private function appendDraftMessage(mixed $raw, string $role, string $content): array
    {
        $messages = [];
        if (\is_array($raw)) {
            foreach ($raw as $item) {
                if (!\is_array($item)) {
                    continue;
                }
                $msgRole = \trim((string)($item['role'] ?? 'user'));
                $msgContent = \trim((string)($item['content'] ?? ''));
                if ($msgContent === '') {
                    continue;
                }
                $messages[] = [
                    'role' => $msgRole !== '' ? $msgRole : 'user',
                    'content' => $msgContent,
                ];
            }
        }

        $content = \trim($content);
        if ($content !== '') {
            $messages[] = [
                'role' => \trim($role) !== '' ? \trim($role) : 'user',
                'content' => $content,
            ];
        }

        return $messages;
    }

    private function normalizeBuildMode(string $buildMode): string
    {
        $buildMode = \trim($buildMode);

        return $buildMode;
    }

    private function getRequestBodyValue(string $key, mixed $default = null): mixed
    {
        $value = $this->request->getPost($key, null);
        if ($value !== null) {
            return $value;
        }

        return $this->request->getParam($key, $default);
    }

    private function getAdminId(): int
    {
        return (int)$this->getLoginUserId();
    }

    private function isFakeModeRequested(): bool
    {
        $queryValue = $this->request->getGet('fake_mode', null);
        if ($queryValue !== null) {
            return $this->isTruthyFlag($queryValue);
        }

        return $this->isTruthyFlag($this->getRequestBodyValue('fake_mode', false));
    }

    private function isTruthyFlag(mixed $value): bool
    {
        if (\is_bool($value)) {
            return $value;
        }
        if (\is_int($value) || \is_float($value)) {
            return (int)$value === 1;
        }
        if (\is_string($value)) {
            return \in_array(\strtolower(\trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }
}
