<?php
declare(strict_types=1);

namespace Weline\Websites\Extends\Module\Weline_Framework\Query;

use Weline\Acl\Api\Authorization\ObjectAction;
use Weline\Acl\Api\Authorization\BackendObjectAuthorizationGuardInterface;
use Weline\Framework\Http\MaintenanceStaticPage;
use Weline\Framework\Http\StaticErrorPageMap;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Service\Query\Provider\QueryProviderInterface;
use Weline\Framework\Session\SessionFactory;
use Weline\Websites\Api\Catalog\Data\SalesChannelSummary;
use Weline\Websites\Api\Catalog\Data\StoreSummary;
use Weline\Websites\Api\Catalog\SalesChannelCatalogInterface;
use Weline\Websites\Api\Catalog\StoreCatalogInterface;
use Weline\Websites\Data\WebsiteData;
use Weline\Websites\Model\Domain;
use Weline\Websites\Model\DomainPool;
use Weline\Websites\Model\DomainRegistrar;
use Weline\Websites\Model\DomainRegistrarAccount;
use Weline\Websites\Model\Website;
use Weline\Websites\Model\WebsiteDomain;
use Weline\Websites\Model\WebsiteLanguage;
use Weline\Websites\Service\DomainOriginMatchService;
use Weline\Websites\Service\DnsSiteHostRules;
use Weline\Websites\Service\DomainResolveService;
use Weline\Websites\Service\DomainPurchaseService;
use Weline\Websites\Service\DomainRegistrarResolverService;
use Weline\Websites\Service\DefaultWebsiteService;
use Weline\Websites\Service\ServerIpService;
use Weline\Websites\Service\DomainSyncService;
use Weline\Websites\Service\DnsProviderDetector;
use Weline\Websites\Service\ProvisioningQueryHandler;
use Weline\Websites\Service\AiWorkbench\SiteBuilderWorkbenchQueryHandler;
use Weline\Websites\Service\WebsiteCreateService;
use Weline\Websites\Service\WebsiteSelectOptions;

class WebsitesQueryProvider implements QueryProviderInterface
{
    private const DEFAULT_WEBSITE_ID = 0;
    private const MAX_CATALOG_ID = 2147483647;

    public function __construct(
        private readonly DomainRegistrarResolverService $resolver,
        private readonly DomainSyncService $domainSyncService,
        private readonly DomainRegistrarAccount $accountModel,
        private readonly DomainRegistrar $registrarModel,
        private readonly Website $websiteModel,
        private readonly WebsiteLanguage $websiteLanguageModel,
        private readonly DnsProviderDetector $dnsProviderDetector,
        private readonly DefaultWebsiteService $defaultWebsiteService,
        private readonly StoreCatalogInterface $storeCatalog,
        private readonly SalesChannelCatalogInterface $salesChannelCatalog,
        private readonly BackendObjectAuthorizationGuardInterface $objectAuthorizationGuard,
    ) {
    }

    public function getProviderName(): string
    {
        return 'websites';
    }

    public function execute(string $operation, array $params = []): mixed
    {
        if ($operation === 'siteBuilderWorkbench') {
            /** @var SiteBuilderWorkbenchQueryHandler $handler */
            $handler = ObjectManager::getInstance(SiteBuilderWorkbenchQueryHandler::class);
            return $handler->execute($params);
        }

        if (\in_array($operation, ProvisioningQueryHandler::operationNames(), true)) {
            try {
                $handler = ObjectManager::getInstance(ProvisioningQueryHandler::class);
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    (string)__('域名配置编排服务暂不可用：%{1}', $e->getMessage()),
                    0,
                    $e
                );
            }
            return $handler->execute($operation, $params);
        }

        return match ($operation) {
            'polishSiteBrief'        => $this->polishSiteBrief($params),
            'getRegistrars'          => $this->getRegistrars(),
            'getRegistrarAccounts'   => $this->getRegistrarAccounts($params),
            'saveRegistrarAccount'   => $this->saveRegistrarAccount($params),
            'deleteRegistrarAccount' => $this->deleteRegistrarAccount($params),
            'getDomainList'          => $this->getDomainList($params),
            'checkAvailability'      => $this->checkAvailability($params),
            'purchaseDomain'         => $this->purchaseDomain($params),
            'testConnection'         => $this->testConnection($params),
            'getConfigFields'        => $this->getConfigFields($params),
            'getRegistrarInfo'       => $this->getRegistrarInfo($params),
            'modifyDns'              => $this->modifyDns($params),
            'getActiveAccounts'      => $this->domainSyncService->getActiveAccounts(),
            'getDomainStatusOptions' => Domain::getStatusOptions(),
            'getLastSyncTime'        => $this->getLastSyncTime($params),
            'getLocalDomains'        => $this->getLocalDomains($params),
            'getRemoteDomains'       => $this->getRemoteDomains($params),
            'importDomains'          => $this->importDomains($params),
            'syncDomains'            => $this->syncDomains($params),
            'batchOperateDomains'    => $this->batchOperateDomains($params),
            'getWebsiteById'         => $this->getWebsiteById($params),
            'getWebsiteByCode'       => $this->getWebsiteByCode($params),
            'getWebsiteList'         => $this->getWebsiteList($params),
            'createWebsite'          => $this->createWebsite($params),
            'getWebsiteSelectOptions' => WebsiteSelectOptions::fromRows($this->getWebsiteList($params)),
            'getActiveWebsiteDomains' => $this->getActiveWebsiteDomains($params),
            'getWebsiteDomains' => $this->getWebsiteDomains($params),
            'getWebsiteLanguageCodes' => $this->getWebsiteLanguageCodes($params),
            'getResolvedLanguageCodes' => $this->getResolvedLanguageCodes($params),
            'getStaticErrorPublishTargets' => $this->getStaticErrorPublishTargets($params),
            'getWebsiteCurrencyCodes' => $this->getWebsiteCurrencyCodes($params),
            'getDomainPoolList'      => $this->getDomainPoolList($params),
            'ensurePublicDnsHostnamesInPool' => $this->ensurePublicDnsHostnamesInPool($params),
            'getDnsRecords'          => $this->getDnsRecords($params),
            'addAcmeTxtRecord'         => $this->addAcmeTxtRecord($params),
            'getAcmeDnsProviderCode'   => $this->getAcmeDnsProviderCode($params),
            'getAcmeChallengeTxtFqdn'  => $this->getAcmeChallengeTxtFqdn($params),
            'removeAcmeTxtRecord'      => $this->removeAcmeTxtRecord($params),
            'getDnsCdnAccounts'      => $this->getDnsCdnAccounts($params),
            'manageWebsiteBackup'    => $this->manageWebsiteBackup($params),
            'adminRequest'           => $this->adminRequest($params),
            'getStoreCatalogV1'      => $this->getStoreCatalogV1($params),
            'getSalesChannelCatalogV1' => $this->getSalesChannelCatalogV1($params),
            // 兼容 Promotion/Affiliate/Catalog/Inquiry 遗留调用：
            // 店铺/渠道下拉在 V1 目录重构后改名，此处保留旧操作名做别名。
            'getStoreList'          => $this->getStoreCatalogV1($params),
            'getChannelList'        => $this->legacyGetChannelList($params),
            'getCurrentWebsiteId'   => $this->legacyGetCurrentWebsiteId($params),
            default => throw new \InvalidArgumentException(
                (string)__('Websites 查询器不支持的操作：%{1}', $operation)
            ),
        };
    }

    public function getDescriptor(): array
    {
        return [
            'provider'    => 'websites',
            'name'        => __('域名与网站查询'),
            'description' => __('提供域名注册商、账号管理、域名列表、可用性检查、购买及一站式配置编排等能力'),
            'module'      => 'Weline_Websites',
            'operations'  => \array_merge([
                [
                    'name'        => 'siteBuilderWorkbench',
                    'description' => __('受控的 AI 建站工作台命令'),
                    'frontend'    => true,
                    'auth'        => 'backend',
                    'backend'     => true,
                    'backend_acl' => ['kind' => 'self'],
                    'mode'        => 'write',
                    'graph'       => false,
                    'params'      => [
                        [
                            'name' => 'command',
                            'type' => 'string',
                            'required' => true,
                            'enum' => SiteBuilderWorkbenchQueryHandler::COMMANDS,
                        ],
                        ['name' => 'payload', 'type' => 'array', 'required' => true],
                    ],
                ],
                [
                    'name'        => 'manageWebsiteBackup',
                    'description' => __('创建或删除网站审计备份'),
                    'frontend'    => true,
                    'auth'        => 'backend',
                    'backend'     => true,
                    'backend_acl' => [
                        'kind' => 'source',
                        'source_id' => 'Weline_Websites::website_backup_create',
                    ],
                    'mode'        => 'write',
                    'graph'       => false,
                    'params'      => [
                        [
                            'name' => 'action',
                            'type' => 'string',
                            'required' => true,
                            'enum' => ['create', 'delete'],
                        ],
                        ['name' => 'website_id', 'type' => 'int', 'required' => false],
                        [
                            'name' => 'backup_type',
                            'type' => 'string',
                            'required' => false,
                            'enum' => ['full', 'database', 'files'],
                        ],
                        ['name' => 'filename', 'type' => 'string', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'adminRequest',
                    'description' => __('Legacy controller bridge via bin-query'),
                    'frontend'    => true,
                    'auth'        => 'backend',
                    'backend'     => true,
                    'backend_acl' => [
                        'kind' => 'source',
                        'source_id' => 'Weline_Websites::domain_service',
                    ],
                    'mode'        => 'write',
                    'params'      => [
                        ['name' => 'url', 'type' => 'string', 'required' => true],
                        ['name' => 'method', 'type' => 'string', 'required' => false],
                        ['name' => 'headers', 'type' => 'array', 'required' => false],
                        ['name' => 'body', 'type' => 'string', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'polishSiteBrief',
                    'description' => __('AI 润色一句话建站需求'),
                    'frontend'    => true,
                    'auth'        => 'backend',
                    'mode'        => 'write',
                    'graph'       => false,
                    'backend_acl' => ['kind' => 'self'],
                    'params'      => [
                        ['name' => 'description', 'type' => 'string', 'required' => true, 'max_length' => 8000],
                        ['name' => 'fake_mode', 'type' => 'string', 'required' => false],
                        ['name' => 'content_locale', 'type' => 'string', 'required' => false],
                        ['name' => 'plan_locale', 'type' => 'string', 'required' => false],
                        ['name' => 'language', 'type' => 'string', 'required' => false],
                        ['name' => 'default_locale', 'type' => 'string', 'required' => false],
                        ['name' => 'language_codes', 'type' => 'array|string', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getRegistrars',
                    'description' => __('获取所有可用的域名注册商适配器'),
                    'params'      => [],
                ],
                [
                    'name'        => 'getRegistrarAccounts',
                    'description' => __('获取已配置的注册商账号列表'),
                    'params'      => [
                        ['name' => 'status', 'type' => 'string|null', 'required' => false, 'description' => __('按状态过滤')],
                    ],
                ],
                [
                    'name'        => 'saveRegistrarAccount',
                    'description' => __('创建或更新注册商账号'),
                    'params'      => [
                        ['name' => 'account_id',     'type' => 'int|null',    'required' => false, 'description' => __('账号 ID（更新时必填）')],
                        ['name' => 'registrar_code', 'type' => 'string',      'required' => true,  'description' => __('注册商代码')],
                        ['name' => 'account_name',   'type' => 'string',      'required' => true,  'description' => __('账号名称')],
                        ['name' => 'api_key',        'type' => 'string|null', 'required' => false, 'description' => __('API Key')],
                        ['name' => 'api_secret',     'type' => 'string|null', 'required' => false, 'description' => __('API Secret')],
                        ['name' => 'region',         'type' => 'string|null', 'required' => false, 'description' => __('区域')],
                        ['name' => 'extra_config',   'type' => 'array|null',  'required' => false, 'description' => __('额外配置')],
                        ['name' => 'status',         'type' => 'string|null', 'required' => false, 'description' => __('状态')],
                    ],
                ],
                [
                    'name'        => 'deleteRegistrarAccount',
                    'description' => __('删除注册商账号'),
                    'params'      => [
                        ['name' => 'account_id', 'type' => 'int', 'required' => true, 'description' => __('账号 ID')],
                    ],
                ],
                [
                    'name'        => 'getDomainList',
                    'description' => __('通过注册商 API 获取域名列表'),
                    'params'      => [
                        ['name' => 'account_id', 'type' => 'int', 'required' => true, 'description' => __('账号 ID')],
                    ],
                ],
                [
                    'name'        => 'checkAvailability',
                    'description' => __('检查域名可用性'),
                    'params'      => [
                        ['name' => 'account_id', 'type' => 'int',   'required' => true, 'description' => __('账号 ID')],
                        ['name' => 'domains',    'type' => 'array', 'required' => true, 'description' => __('域名数组')],
                    ],
                ],
                [
                    'name'        => 'purchaseDomain',
                    'description' => __('购买域名'),
                    'params'      => [
                        ['name' => 'account_id', 'type' => 'int',   'required' => true, 'description' => __('账号 ID')],
                        ['name' => 'items',      'type' => 'array', 'required' => true, 'description' => __('购买项：domain、years、website_id、auto_create_site 等')],
                        ['name' => 'auto_resolve', 'type' => 'bool', 'required' => false, 'description' => __('是否自动解析到本地，默认 true')],
                        ['name' => 'resolve_to_local', 'type' => 'string', 'required' => false, 'description' => __('默认 yes/no')],
                        ['name' => 'subdomains', 'type' => 'array|string', 'required' => false, 'description' => __('默认子域 @、www')],
                        ['name' => 'dns_choice', 'type' => 'string', 'required' => false, 'description' => __('follow_registrar|provider_account|custom_nameservers')],
                        ['name' => 'dns_provider', 'type' => 'string', 'required' => false, 'description' => __('指定 DNS 注册商代码')],
                        ['name' => 'dns_account_id', 'type' => 'int', 'required' => false, 'description' => __('DNS 子账户 ID')],
                        ['name' => 'dns_nameservers', 'type' => 'string', 'required' => false, 'description' => __('自定义 NS')],
                        ['name' => 'cdn_choice', 'type' => 'string', 'required' => false, 'description' => __('follow_registrar|provider_account|none')],
                        ['name' => 'cdn_provider', 'type' => 'string', 'required' => false, 'description' => __('CDN 注册商代码')],
                        ['name' => 'cdn_account_id', 'type' => 'int', 'required' => false, 'description' => __('CDN 子账户 ID')],
                        ['name' => 'start_lifecycle', 'type' => 'string|bool', 'required' => false, 'description' => __('是否启动 Websites 全流程生命周期；false 时不应再依赖 Observer 补单')],
                        ['name' => 'purchase_contact', 'type' => 'array|string', 'required' => false, 'description' => __('默认 WHOIS：与后台弹窗同字段；或与 Weline_Websites env domain_purchase_default_contact 合并')],
                        ['name' => 'client_ip', 'type' => 'string', 'required' => false, 'description' => __('终端公网 IP，阿里云下单用；缺省则 127.0.0.1')],
                    ],
                ],
                [
                    'name'        => 'testConnection',
                    'description' => __('测试注册商账号连接'),
                    'params'      => [
                        ['name' => 'account_id', 'type' => 'int', 'required' => true, 'description' => __('账号 ID')],
                    ],
                ],
                [
                    'name'        => 'getConfigFields',
                    'description' => __('获取注册商的配置字段定义'),
                    'params'      => [
                        ['name' => 'registrar_code', 'type' => 'string', 'required' => true, 'description' => __('注册商代码')],
                    ],
                ],
                [
                    'name'        => 'getRegistrarInfo',
                    'description' => __('获取注册商完整信息（含配置字段、帮助说明、默认值）'),
                    'params'      => [
                        ['name' => 'registrar_code', 'type' => 'string', 'required' => true, 'description' => __('注册商代码')],
                    ],
                ],
                [
                    'name'        => 'modifyDns',
                    'description' => __('修改域名 DNS/NS 记录'),
                    'params'      => [
                        ['name' => 'account_id', 'type' => 'int', 'required' => true, 'description' => __('账号 ID')],
                        ['name' => 'domain', 'type' => 'string', 'required' => true, 'description' => __('域名')],
                        ['name' => 'nameservers', 'type' => 'string', 'required' => true, 'description' => __('NS 列表，逗号分隔')],
                    ],
                ],
                [
                    'name'        => 'getActiveAccounts',
                    'description' => __('获取已启用账号列表（同步业务）'),
                    'params'      => [],
                ],
                [
                    'name'        => 'getDomainStatusOptions',
                    'description' => __('获取域名状态选项'),
                    'params'      => [],
                ],
                [
                    'name'        => 'getLastSyncTime',
                    'description' => __('获取最后同步时间'),
                    'params'      => [
                        ['name' => 'account_id', 'type' => 'int', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getLocalDomains',
                    'description' => __('获取本地域名列表（分页）'),
                    'params'      => [
                        ['name' => 'filters', 'type' => 'array', 'required' => false],
                        ['name' => 'page', 'type' => 'int', 'required' => false],
                        ['name' => 'limit', 'type' => 'int', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getRemoteDomains',
                    'description' => __('获取远程域名列表（不落库）'),
                    'params'      => [
                        ['name' => 'account_id', 'type' => 'int', 'required' => true],
                    ],
                ],
                [
                    'name'        => 'importDomains',
                    'description' => __('导入远程域名到本地'),
                    'params'      => [
                        ['name' => 'account_id', 'type' => 'int', 'required' => true],
                        ['name' => 'domains', 'type' => 'array', 'required' => true],
                        ['name' => 'resolve_mode', 'type' => 'string|bool', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'syncDomains',
                    'description' => __('同步账号域名'),
                    'params'      => [
                        ['name' => 'account_id', 'type' => 'int', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'batchOperateDomains',
                    'description' => __('域名批量操作'),
                    'params'      => [
                        ['name' => 'domain_ids', 'type' => 'array', 'required' => true],
                        ['name' => 'operation', 'type' => 'string', 'required' => true],
                        ['name' => 'params', 'type' => 'array', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getWebsiteById',
                    'description' => __('根据 ID 获取站点信息'),
                    'params'      => [
                        ['name' => 'website_id', 'type' => 'int', 'required' => true],
                        ['name' => 'force_reload', 'type' => 'bool', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getWebsiteByCode',
                    'description' => __('根据代码获取站点信息'),
                    'params'      => [
                        ['name' => 'code', 'type' => 'string', 'required' => true],
                        ['name' => 'force_reload', 'type' => 'bool', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getWebsiteList',
                    'description' => __('获取所有站点列表'),
                    'params'      => [],
                ],
                [
                    'name'        => 'createWebsite',
                    'description' => __('新建网站（控制中心 / CLI，契约对齐后台快速创建）'),
                    'frontend'    => true,
                    'auth'        => 'backend',
                    'backend'     => true,
                    'backend_acl' => [
                        'kind' => 'source',
                        'source_id' => 'Weline_Websites::website_add',
                    ],
                    'mode'        => 'write',
                    'graph'       => false,
                    'params'      => [
                        ['name' => 'name', 'type' => 'string', 'required' => true],
                        ['name' => 'url', 'type' => 'string', 'required' => false, 'description' => __('主地址；有 pool_id 时可省略，由池记录解析')],
                        ['name' => 'pool_id', 'type' => 'int', 'required' => false, 'description' => __('域名池 ID（控制中心与后台同源；优先于手填 url）')],
                        ['name' => 'code', 'type' => 'string', 'required' => false],
                        ['name' => 'default_timezone', 'type' => 'string', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getWebsiteSelectOptions',
                    'description' => __('获取 WebsiteSelect 标签选项（value/label/meta）'),
                    'params'      => [],
                ],
                [
                    'name'        => 'getActiveWebsiteDomains',
                    'description' => __('获取已启用的站点域名，无独立域名时回退到站点 URL'),
                    'params'      => [
                        ['name' => 'limit', 'type' => 'int', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getWebsiteDomains',
                    'description' => __('获取站点绑定的域名（含协议、子路径、主域名标记），供 SEO/协议入口枚举公开 origin'),
                    'params'      => [
                        ['name' => 'website_id', 'type' => 'int', 'required' => false, 'description' => __('站点 ID；省略则返回全部活跃绑定')],
                        ['name' => 'status', 'type' => 'string', 'required' => false, 'description' => __('域名状态，默认 active')],
                        ['name' => 'limit', 'type' => 'int', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getWebsiteLanguageCodes',
                    'description' => __('获取站点关联的语言代码列表'),
                    'params'      => [
                        ['name' => 'website_id', 'type' => 'int', 'required' => true],
                        ['name' => 'force_reload', 'type' => 'bool', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getResolvedLanguageCodes',
                    'description' => __('按 Website→Store→Channel 解析语种成员与展示序（覆盖继承）'),
                    'params'      => [
                        ['name' => 'website_id', 'type' => 'int', 'required' => true],
                        ['name' => 'store_id', 'type' => 'int', 'required' => false],
                        ['name' => 'channel_id', 'type' => 'int', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getStaticErrorPublishTargets',
                    'description' => __('静态错误页发布目标（网站×语种 + host_map）'),
                    'params'      => [],
                ],
                [
                    'name'        => 'getWebsiteCurrencyCodes',
                    'description' => __('获取站点关联的货币代码列表'),
                    'params'      => [
                        ['name' => 'website_id', 'type' => 'int', 'required' => true],
                        ['name' => 'force_reload', 'type' => 'bool', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getDomainPoolList',
                    'description' => __('获取域名池列表（用于 SSL/建站选择）'),
                    'params'      => [
                        ['name' => 'status', 'type' => 'int|string|null', 'required' => false],
                        ['name' => 'limit', 'type' => 'int', 'required' => false],
                        ['name' => 'root_domain', 'type' => 'string', 'required' => false],
                        ['name' => 'site_ready', 'type' => 'bool', 'required' => false, 'description' => __('仅返回 site_ready=1')],
                        ['name' => 'exclude_site_created', 'type' => 'bool', 'required' => false, 'description' => __('排除已被站点占用的池记录')],
                    ],
                ],
                [
                    'name'        => 'ensurePublicDnsHostnamesInPool',
                    'description' => __('公网 DNS 已通主机名：入域名池、绑定 DNS/CDN 服务商，并立即申请 DNS-01 证书（不依赖 cron）'),
                    'backend'     => true,
                    'backend_acl' => [
                        'kind' => 'source',
                        'source_id' => 'Weline_Websites::domain_service',
                    ],
                    'mode'        => 'write',
                    'params'      => [
                        ['name' => 'root_domain', 'type' => 'string', 'required' => false],
                        ['name' => 'hostnames', 'type' => 'array|string', 'required' => true],
                        ['name' => 'origin_ip', 'type' => 'string', 'required' => false],
                        ['name' => 'dns_provider', 'type' => 'string', 'required' => false],
                        ['name' => 'cdn_account_id', 'type' => 'int', 'required' => false],
                        ['name' => 'request_certificate', 'type' => 'bool', 'required' => false],
                        ['name' => 'source', 'type' => 'string', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getDnsRecords',
                    'description' => __('获取域名 DNS 记录（查询层自动同步域名池）'),
                    'params'      => [
                        ['name' => 'domain_id', 'type' => 'int', 'required' => true],
                    ],
                ],
                [
                    'name'        => 'addAcmeTxtRecord',
                    'description' => __('添加 ACME DNS-01 验证 TXT 记录'),
                    'params'      => [
                        ['name' => 'domain', 'type' => 'string', 'required' => true],
                        ['name' => 'challenge_value', 'type' => 'string', 'required' => true],
                        ['name' => 'pool_id', 'type' => 'int', 'required' => false],
                        ['name' => 'domain_id', 'type' => 'int', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getAcmeDnsProviderCode',
                    'description' => __('解析 ACME 挑战将使用的 DNS 供应商代码（与 addAcmeTxtRecord 同源，供证书模块轮询时长等）'),
                    'params'      => [
                        ['name' => 'domain', 'type' => 'string', 'required' => true],
                        ['name' => 'pool_id', 'type' => 'int', 'required' => false],
                        ['name' => 'domain_id', 'type' => 'int', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'getAcmeChallengeTxtFqdn',
                    'description' => __('与 addAcmeTxtRecord 写入的 TXT 完全一致的全名 FQDN（证书模块 dns_get_record 轮询须查此名，避免通配符/多级子域与 _acme-challenge.{domain} 简单拼接不一致）'),
                    'params'      => [
                        ['name' => 'domain', 'type' => 'string', 'required' => true],
                        ['name' => 'pool_id', 'type' => 'int', 'required' => false],
                        ['name' => 'domain_id', 'type' => 'int', 'required' => false],
                    ],
                ],
                [
                    'name'        => 'removeAcmeTxtRecord',
                    'description' => __('删除 ACME DNS-01 验证 TXT 记录'),
                    'params'      => [
                        ['name' => 'domain', 'type' => 'string', 'required' => true],
                        ['name' => 'record_id', 'type' => 'string', 'required' => true],
                        ['name' => 'pool_id', 'type' => 'int', 'required' => false],
                        ['name' => 'domain_id', 'type' => 'int', 'required' => false],
                    ],
                ],
                [
                    'name'             => 'getStoreCatalogV1',
                    'description'      => __('按 Website 读取 Store Catalog v1（后台 LIST ACL 过滤）'),
                    'contract_version' => 'v1',
                    'mode'             => 'read',
                    // frontend=true：经后台 Weline.Api / query-bin worker 可达；auth=backend 拒绝前台匿名会话
                    'frontend'         => true,
                    'external'         => false,
                    'graph'            => false,
                    'auth'             => 'backend',
                    'backend'          => true,
                    'backend_acl'      => [
                        'kind' => 'source',
                        'source_id' => 'Weline_Websites::website_list',
                    ],
                    'params'           => [
                        [
                            'name'        => 'website_id',
                            'type'        => 'int',
                            'required'    => true,
                            'min'         => 0,
                            'max'         => self::MAX_CATALOG_ID,
                            'description' => __('Website ID（含 0=default）'),
                        ],
                    ],
                    'returns' => [
                        'items' => [
                            'fields' => [
                                ['name' => 'store_id'],
                                ['name' => 'website_id'],
                                ['name' => 'code'],
                                ['name' => 'name'],
                                ['name' => 'store_mode'],
                                ['name' => 'is_default'],
                                ['name' => 'enabled'],
                                ['name' => 'lifecycle_status'],
                                ['name' => 'tombstoned_at'],
                                ['name' => 'url'],
                            ],
                        ],
                    ],
                ],
                [
                    'name'             => 'getSalesChannelCatalogV1',
                    'description'      => __('按 Store 读取 SalesChannel Catalog v1（后台 LIST ACL 过滤）'),
                    'contract_version' => 'v1',
                    'mode'             => 'read',
                    // frontend=true：经后台 Weline.Api / query-bin worker 可达；auth=backend 拒绝前台匿名会话
                    'frontend'         => true,
                    'external'         => false,
                    'graph'            => false,
                    'auth'             => 'backend',
                    'backend'          => true,
                    'backend_acl'      => [
                        'kind' => 'source',
                        'source_id' => 'Weline_Websites::website_list',
                    ],
                    'params'           => [
                        [
                            'name'        => 'store_id',
                            'type'        => 'int',
                            'required'    => true,
                            'min'         => 0,
                            'max'         => self::MAX_CATALOG_ID,
                            'description' => __('Store ID；0 是系统默认店铺'),
                        ],
                    ],
                    'returns' => [
                        'items' => [
                            'fields' => [
                                ['name' => 'channel_id'],
                                ['name' => 'website_id'],
                                ['name' => 'store_id'],
                                ['name' => 'code'],
                                ['name' => 'name'],
                                ['name' => 'is_default'],
                                ['name' => 'enabled'],
                                ['name' => 'parent_store_lifecycle_status'],
                                ['name' => 'effective_enabled'],
                            ],
                        ],
                    ],
                ],
            ], $this->getProvisioningDescriptorOperations()),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function getProvisioningDescriptorOperations(): array
    {
        try {
            return ObjectManager::getInstance(ProvisioningQueryHandler::class)->getDescriptorOperations();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Store Catalog v1：仅接受 website_id；后台会话下按对象 LIST 过滤，无权限返回空列表。
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function getStoreCatalogV1(array $params): array
    {
        $websiteId = $this->requireExclusiveCanonicalCatalogId($params, 'website_id', 0, self::MAX_CATALOG_ID);
        $stores = $this->storeCatalog->byWebsite($websiteId);
        $websiteCode = $this->resolveWebsiteCode($websiteId);
        $stores = \array_values(\array_filter(
            $stores,
            function (StoreSummary $store) use ($websiteCode): bool {
                return $this->objectAuthorizationGuard->isAllowed(
                        ObjectAction::LIST,
                        ScopeIdentity::store(
                            $store->websiteId,
                            $websiteCode,
                            $store->code,
                            $store->storeMode,
                        ),
                );
            },
        ));

        return \array_map(static fn(StoreSummary $store): array => $store->toArray(), $stores);
    }

    /**
     * SalesChannel Catalog v1：仅接受 store_id；后台会话下按对象 LIST 过滤，无权限返回空列表。
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function getSalesChannelCatalogV1(array $params): array
    {
        $storeId = $this->requireExclusiveCanonicalCatalogId($params, 'store_id', 0, self::MAX_CATALOG_ID);
        $parentStore = $this->storeCatalog->byId($storeId);
        if ($parentStore === null) {
            // 与 Catalog 服务一致：父级不存在时 byStore 会抛错；此处先校验以保持 fail-closed。
            throw new \InvalidArgumentException((string)__('店铺不存在'));
        }
        $channels = $this->salesChannelCatalog->byStore($storeId);
        $websiteCode = $this->resolveWebsiteCode($parentStore->websiteId);
        $channels = \array_values(\array_filter(
            $channels,
            function (SalesChannelSummary $channel) use ($websiteCode, $parentStore): bool {
                return $this->objectAuthorizationGuard->isAllowed(
                        ObjectAction::LIST,
                        ScopeIdentity::channel(
                            $channel->websiteId,
                            $websiteCode,
                            $parentStore->code,
                            $channel->code,
                            $parentStore->storeMode,
                        ),
                );
            },
        ));

        return \array_map(static fn(SalesChannelSummary $channel): array => $channel->toArray(), $channels);
    }

    /**
     * 兼容遗留 getChannelList：调用方传 website_id + store_id 或 store_code，
     * 统一解析为 store_id 后走 V1 目录（含对象鉴权过滤）。
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function legacyGetChannelList(array $params): array
    {
        $websiteId = (int)($params['website_id'] ?? 0);
        // store_id=0 是默认店铺的合法 ID，必须用 null 区分「未传参」与「默认店铺」
        $storeId = null;
        if (array_key_exists('store_id', $params) && $params['store_id'] !== '' && $params['store_id'] !== null) {
            $storeId = (int)$params['store_id'];
        }
        $storeCode = trim((string)($params['store_code'] ?? ''));

        if ($storeId === null && $storeCode !== '' && $websiteId >= 0) {
            try {
                foreach ($this->storeCatalog->byWebsite($websiteId) as $store) {
                    if ($store->code === $storeCode) {
                        $storeId = $store->id;
                        break;
                    }
                }
            } catch (\Throwable) {
                return [];
            }
        }
        if ($storeId === null || $storeId < 0) {
            return [];
        }

        try {
            return $this->getSalesChannelCatalogV1(['store_id' => $storeId]);
        } catch (\Throwable $e) {
            if (function_exists('w_log_error')) {
                w_log_error('legacyGetChannelList store_id=' . $storeId . ' : ' . $e->getMessage());
            }
            return [];
        }
    }

    /**
     * 兼容遗留 getCurrentWebsiteId：返回当前请求上下文的网站 ID。
     */
    private function legacyGetCurrentWebsiteId(array $params): int
    {
        try {
            return ObjectManager::getInstance(\Weline\Websites\Service\WebsiteAclGrantService::class)
                ->currentWebsiteId();
        } catch (\Throwable) {
            return Website::ID_DEFAULT;
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private function requireExclusiveCanonicalCatalogId(
        array $params,
        string $key,
        int $min,
        int $max,
    ): int {
        if (\count($params) !== 1 || !\array_key_exists($key, $params)) {
            throw new \InvalidArgumentException((string)__('Catalog 参数必须且只能包含 %{1}', $key));
        }
        $raw = $params[$key];
        if (\is_int($raw)) {
            $value = $raw;
        } elseif (\is_string($raw) && \preg_match('/^(0|[1-9]\d*)$/D', $raw) === 1) {
            $value = (int)$raw;
        } else {
            throw new \InvalidArgumentException((string)__('Catalog 参数 %{1} 必须是规范整数', $key));
        }
        if ($value < $min || $value > $max) {
            throw new \InvalidArgumentException((string)__('Catalog 参数 %{1} 超出允许范围', $key));
        }

        return $value;
    }

    private function resolveWebsiteCode(int $websiteId): string
    {
        if ($websiteId === self::DEFAULT_WEBSITE_ID) {
            return Website::CODE_DEFAULT;
        }
        $website = clone $this->websiteModel;
        $website->clearQuery();
        $website->where(Website::schema_fields_ID, $websiteId)->find()->fetch();
        $code = \trim((string)$website->getCode());
        if ($code === '') {
            throw new \RuntimeException((string)__('Website %{1} 缺少 code', $websiteId));
        }

        return $code;
    }

    private function getRegistrars(): array
    {
        $registrars = [];
        foreach ($this->resolver->getAllAdapters() as $adapter) {
            if (!\is_object($adapter) || !$adapter instanceof \Weline\Websites\Api\DomainRegistrarInterface) {
                continue;
            }
            $registrars[] = [
                'code'        => $adapter->getRegistrarCode(),
                'name'        => $adapter->getRegistrarName(),
                'description' => $adapter->getDescription(),
                'version'     => $adapter->getVersion(),
            ];
        }
        return $registrars;
    }

    private function getRegistrarAccounts(array $params): array
    {
        $model = clone $this->accountModel;
        $model->clearQuery();
        $status = $params['status'] ?? null;
        if ($status !== null && $status !== '') {
            $model->where(DomainRegistrarAccount::schema_fields_STATUS, (string)$status);
        }
        $records = $model->select()->fetchArray();
        $accounts = [];
        foreach ($records as $record) {
            $registrarId   = (int)($record[DomainRegistrarAccount::schema_fields_REGISTRAR_ID] ?? 0);
            $registrarCode = '';
            $registrarName = '';
            if ($registrarId > 0) {
                $reg = clone $this->registrarModel;
                $reg->clearQuery();
                $reg->where(DomainRegistrar::schema_fields_ID, $registrarId)->find()->fetch();
                $registrarCode = (string)($reg->getData(DomainRegistrar::schema_fields_CODE) ?? '');
                $registrarName = (string)($reg->getData(DomainRegistrar::schema_fields_NAME) ?? '');
            }
            $extraConfigRaw = $record[DomainRegistrarAccount::schema_fields_EXTRA_CONFIG] ?? '';
            $extraConfig = [];
            if (\is_string($extraConfigRaw) && $extraConfigRaw !== '') {
                $extraConfig = \json_decode($extraConfigRaw, true) ?: [];
            } elseif (\is_array($extraConfigRaw)) {
                $extraConfig = $extraConfigRaw;
            }
            
            $accounts[] = [
                'account_id'     => (int)($record[DomainRegistrarAccount::schema_fields_ID] ?? 0),
                'account_name'   => (string)($record[DomainRegistrarAccount::schema_fields_ACCOUNT_NAME] ?? ''),
                'registrar_id'   => $registrarId,
                'registrar_code' => $registrarCode,
                'registrar_name' => $registrarName,
                'region'         => (string)($record[DomainRegistrarAccount::schema_fields_REGION] ?? ''),
                'extra_config'   => $extraConfig,
                'status'         => (string)($record[DomainRegistrarAccount::schema_fields_STATUS] ?? ''),
                'created_at'     => (string)($record[DomainRegistrarAccount::schema_fields_CREATED_AT] ?? ''),
            ];
        }
        return $accounts;
    }

    /**
     * 获取可用于 DNS/CDN 管理的账户列表（与域名购买/管理中的逻辑一致）
     * 返回结构同 DomainManagement::getDnsAccounts，供后台域名管理等复用。
     */
    private function getDnsCdnAccounts(array $params): array
    {
        $p = \array_merge(['status' => DomainRegistrarAccount::STATUS_ACTIVE], $params);
        $all = $this->getRegistrarAccounts($p);
        $dnsAccounts = [];
        $cdnAccounts = [];
        foreach ($all as $record) {
            $registrarCode = (string) ($record['registrar_code'] ?? '');
            $accountInfo = [
                'account_id'     => (int) ($record['account_id'] ?? 0),
                'name'           => (string) ($record['account_name'] ?? ''),
                'registrar_code' => $registrarCode,
                'registrar_name' => (string) ($record['registrar_name'] ?? $registrarCode),
            ];
            $adapter = $this->resolver->getAdapter($registrarCode);
            if ($adapter !== null && $adapter->supportsDnsManagement()) {
                $dnsAccounts[] = $accountInfo;
            }
            if ($this->dnsProviderDetector->isCdnProvider($registrarCode)) {
                $cdnAccounts[] = $accountInfo;
            }
        }
        return [
            'dns_accounts' => $dnsAccounts,
            'cdn_accounts' => $cdnAccounts,
        ];
    }

    private function saveRegistrarAccount(array $params): array
    {
        $accountId     = (int)($params['account_id'] ?? 0);
        $registrarCode = (string)($params['registrar_code'] ?? '');
        $accountName   = (string)($params['account_name'] ?? '');

        if ($registrarCode === '' || $accountName === '') {
            return ['success' => false, 'message' => (string)__('注册商代码和账号名称不能为空')];
        }

        $adapter = $this->resolver->getAdapter($registrarCode);
        if ($adapter === null) {
            return ['success' => false, 'message' => (string)__('未找到注册商适配器：%{1}', $registrarCode)];
        }

        // 根据适配器配置校验必填字段
        $configFields = $adapter->getConfigFields();
        $missingFields = [];
        $isEditMode = $accountId > 0;
        $extraConfig = $params['extra_config'] ?? [];
        
        foreach ($configFields as $field) {
            if (!($field['required'] ?? false)) {
                continue;
            }
            $fieldName = $field['name'] ?? '';
            $fieldType = $field['type'] ?? 'text';
            $mapping = $field['mapping'] ?? $fieldName;
            $isPassword = $fieldType === 'password';
            
            // 编辑模式下，密码类字段允许为空（表示不修改）
            if ($isEditMode && $isPassword) {
                continue;
            }
            // 编辑模式下，api_key 未回显（列表不返回敏感字段），留空表示不修改，不参与必填校验
            if ($isEditMode && $mapping === 'api_key') {
                continue;
            }
            
            $value = '';
            
            if ($mapping === 'api_key') {
                $value = (string)($params['api_key'] ?? '');
            } elseif ($mapping === 'api_secret') {
                $value = (string)($params['api_secret'] ?? '');
            } elseif ($mapping === 'region') {
                $value = (string)($params['region'] ?? '');
            } elseif (\str_starts_with($mapping, 'extra_config.')) {
                $extraKey = \str_replace('extra_config.', '', $mapping);
                $value = trim((string)($extraConfig[$extraKey] ?? ''));
            } else {
                $value = trim((string)($extraConfig[$fieldName] ?? ''));
            }
            
            if ($value === '') {
                $missingFields[] = $field['label'] ?? $fieldName;
            }
        }
        
        if (!empty($missingFields)) {
            return ['success' => false, 'message' => (string)__('请填写必填字段：%{1}', \implode(', ', $missingFields))];
        }

        try {
            $reg = clone $this->registrarModel;
            $reg->clearQuery();
            $reg->where(DomainRegistrar::schema_fields_CODE, $registrarCode)->find()->fetch();
            if (!$reg->getData(DomainRegistrar::schema_fields_ID)) {
                $reg->setData(DomainRegistrar::schema_fields_CODE, $registrarCode);
                $reg->setData(DomainRegistrar::schema_fields_NAME, $adapter->getRegistrarName());
                $reg->setData(DomainRegistrar::schema_fields_DESCRIPTION, $adapter->getDescription());
                $reg->setData(DomainRegistrar::schema_fields_STATUS, DomainRegistrar::STATUS_ACTIVE);
                $reg->save();
            }
            $registrarId = (int)$reg->getData(DomainRegistrar::schema_fields_ID);

            $account = clone $this->accountModel;
            $account->clearQuery();
            if ($accountId > 0) {
                $account->where(DomainRegistrarAccount::schema_fields_ID, $accountId)->find()->fetch();
                if (!$account->getAccountId()) {
                    return ['success' => false, 'message' => (string)__('账号不存在：%{1}', (string)$accountId)];
                }
            }
            $account->setRegistrarId($registrarId);
            $account->setAccountName($accountName);
            if (isset($params['api_key']) && $params['api_key'] !== '') {
                $account->setApiKey((string)$params['api_key']);
            }
            if (isset($params['api_secret']) && $params['api_secret'] !== '') {
                $account->setApiSecret((string)$params['api_secret']);
            }
            $account->setData('region', (string)($params['region'] ?? ''));
            $extraConfig = $params['extra_config'] ?? [];
            if (is_array($extraConfig) && $extraConfig !== []) {
                $account->setData('extra_config', json_encode($extraConfig, JSON_UNESCAPED_UNICODE));
            }
            $account->setData('status', (string)($params['status'] ?? 'active'));
            $account->save();

            $action = $accountId > 0 ? __('更新') : __('创建');
            return [
                'success'    => true,
                'message'    => (string)__('账号%{1}成功', (string)$action),
                'account_id' => $account->getAccountId(),
            ];
        } catch (\Throwable $e) {
            w_log_error((string)__('保存账号失败：%{1}', $e->getMessage()), [], 'domain_management');
            return ['success' => false, 'message' => (string)__('保存失败：%{1}', $e->getMessage())];
        }
    }

    private function deleteRegistrarAccount(array $params): array
    {
        $accountId = (int)($params['account_id'] ?? 0);
        if ($accountId <= 0) {
            return ['success' => false, 'message' => (string)__('账号 ID 无效')];
        }
        try {
            $account = clone $this->accountModel;
            $account->clearQuery();
            $account->where(DomainRegistrarAccount::schema_fields_ID, $accountId)->find()->fetch();
            if (!$account->getAccountId()) {
                return ['success' => false, 'message' => (string)__('账号不存在')];
            }
            $account->delete();
            return ['success' => true, 'message' => (string)__('账号已删除')];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => (string)__('删除失败：%{1}', $e->getMessage())];
        }
    }

    private function getDomainList(array $params): array
    {
        $accountId = (int)($params['account_id'] ?? 0);
        if ($accountId <= 0) {
            return [];
        }
        try {
            $account = clone $this->accountModel;
            $account->clearQuery();
            $account->where(DomainRegistrarAccount::schema_fields_ID, $accountId)->find()->fetch();
            if (!$account->getAccountId()) {
                return [];
            }
            $registrarId = (int)$account->getData(DomainRegistrarAccount::schema_fields_REGISTRAR_ID);
            $reg = clone $this->registrarModel;
            $reg->clearQuery();
            $reg->where(DomainRegistrar::schema_fields_ID, $registrarId)->find()->fetch();
            $registrarCode = (string)($reg->getData(DomainRegistrar::schema_fields_CODE) ?? '');
            $adapter = $this->resolver->getAdapter($registrarCode);
            if ($adapter === null) {
                return [];
            }
            return $adapter->getDomainList($account->getCredentials());
        } catch (\Throwable $e) {
            w_log_error((string)__('获取域名列表失败：%{1}', $e->getMessage()), [], 'domain_management');
            return [];
        }
    }

    private function checkAvailability(array $params): array
    {
        $accountId = (int)($params['account_id'] ?? 0);
        $domains   = (array)($params['domains'] ?? []);
        if ($accountId <= 0 || $domains === []) {
            return [];
        }
        try {
            $account = clone $this->accountModel;
            $account->clearQuery();
            $account->where(DomainRegistrarAccount::schema_fields_ID, $accountId)->find()->fetch();
            if (!$account->getAccountId()) {
                return [];
            }
            $registrarId = (int)$account->getData(DomainRegistrarAccount::schema_fields_REGISTRAR_ID);
            $reg = clone $this->registrarModel;
            $reg->clearQuery();
            $reg->where(DomainRegistrar::schema_fields_ID, $registrarId)->find()->fetch();
            $registrarCode = (string)($reg->getData(DomainRegistrar::schema_fields_CODE) ?? '');
            $adapter = $this->resolver->getAdapter($registrarCode);
            if ($adapter === null) {
                return [];
            }
            $credentials = $account->getCredentials();
            $results = [];
            foreach ($domains as $domain) {
                $domain = trim((string)$domain);
                if ($domain === '') {
                    continue;
                }
                try {
                    $results[] = $adapter->checkAvailability($domain, $credentials);
                } catch (\Throwable $e) {
                    $results[] = [
                        'domain'    => $domain,
                        'available' => false,
                        'error'     => $e->getMessage(),
                    ];
                }
            }
            return $results;
        } catch (\Throwable $e) {
            w_log_error((string)__('检查可用性失败：%{1}', $e->getMessage()), [], 'domain_management');
            return [];
        }
    }

    private function purchaseDomain(array $params): array
    {
        $accountId = (int)($params['account_id'] ?? 0);
        $items     = (array)($params['items'] ?? []);
        $autoResolve = (bool)($params['auto_resolve'] ?? true);
        $defaultResolveToLocal = isset($params['resolve_to_local'])
            ? (($params['resolve_to_local'] ?? 'yes') === 'yes')
            : $autoResolve;
        $defaultSubdomains = $params['subdomains'] ?? ['@', 'www'];
        $defaultDnsChoice = (string)($params['dns_choice'] ?? 'follow_registrar');
        $defaultDnsProvider = (string)($params['dns_provider'] ?? '');
        $defaultDnsAccountId = (int)($params['dns_account_id'] ?? 0);
        $defaultDnsNameservers = (string)($params['dns_nameservers'] ?? '');
        $defaultCdnChoice = (string)($params['cdn_choice'] ?? 'follow_registrar');
        $defaultCdnProvider = (string)($params['cdn_provider'] ?? '');
        $defaultCdnAccountId = (int)($params['cdn_account_id'] ?? 0);
        $defaultStartLifecycle = isset($params['start_lifecycle'])
            ? (string) $params['start_lifecycle']
            : '1';
        $purchaseContactGlobal = $params['purchase_contact'] ?? [];
        if (\is_string($purchaseContactGlobal)) {
            $purchaseContactGlobal = \json_decode($purchaseContactGlobal, true) ?: [];
        }
        $purchaseContactGlobal = \is_array($purchaseContactGlobal) ? $purchaseContactGlobal : [];
        $callerClientIp = \trim((string) ($params['client_ip'] ?? $params['user_client_ip'] ?? ''));
        if ($callerClientIp !== '' && !\filter_var($callerClientIp, FILTER_VALIDATE_IP)) {
            $callerClientIp = '';
        }
        if (!\is_array($defaultSubdomains)) {
            $s = \trim((string) $defaultSubdomains);
            $defaultSubdomains = \str_starts_with($s, '[')
                ? (\json_decode($s, true) ?: \array_map('trim', \explode(',', $s)))
                : \array_map('trim', \explode(',', $s));
        }
        if (!\is_array($defaultSubdomains)) {
            $defaultSubdomains = ['@', 'www'];
        }

        foreach ($items as &$item) {
            if (!isset($item['resolve_to_local'])) {
                $item['resolve_to_local'] = $defaultResolveToLocal ? 'yes' : 'no';
            }
            if (!isset($item['subdomains'])) {
                $item['subdomains'] = $defaultSubdomains;
            }
            if (!isset($item['dns_choice'])) {
                $item['dns_choice'] = $defaultDnsChoice;
            }
            if (!isset($item['dns_provider'])) {
                $item['dns_provider'] = $defaultDnsProvider;
            }
            if (!isset($item['dns_account_id'])) {
                $item['dns_account_id'] = $defaultDnsAccountId;
            }
            if (!isset($item['dns_nameservers'])) {
                $item['dns_nameservers'] = $defaultDnsNameservers;
            }
            if (!isset($item['cdn_choice'])) {
                $item['cdn_choice'] = $defaultCdnChoice;
            }
            if (!isset($item['cdn_provider'])) {
                $item['cdn_provider'] = $defaultCdnProvider;
            }
            if (!isset($item['cdn_account_id'])) {
                $item['cdn_account_id'] = $defaultCdnAccountId;
            }
            if (!isset($item['start_lifecycle'])) {
                $item['start_lifecycle'] = $defaultStartLifecycle;
            }
            if ($purchaseContactGlobal !== []) {
                $existingPc = [];
                if (isset($item['purchase_contact'])) {
                    $rawPc = $item['purchase_contact'];
                    $existingPc = \is_string($rawPc) ? (\json_decode($rawPc, true) ?: []) : (array) $rawPc;
                }
                $item['purchase_contact'] = \array_merge($purchaseContactGlobal, $existingPc);
            }
            if ($callerClientIp !== '' && empty($item['user_client_ip'])) {
                $item['user_client_ip'] = $callerClientIp;
            }
        }
        unset($item);

        if ($accountId <= 0 || $items === []) {
            return ['success' => false, 'message' => (string)__('参数不完整')];
        }
        try {
            /** @var DomainPurchaseService $purchaseService */
            $purchaseService = ObjectManager::getInstance(DomainPurchaseService::class);
            return $purchaseService->createAndProcessOrder($accountId, $items, $autoResolve);
        } catch (\Throwable $e) {
            w_log_error((string)__('域名购买异常：%{1}', $e->getMessage()), [], 'domain_management');
            return ['success' => false, 'message' => (string)__('域名购买异常：%{1}', $e->getMessage())];
        }
    }

    private function testConnection(array $params): array
    {
        $accountId = (int)($params['account_id'] ?? 0);
        if ($accountId <= 0) {
            return ['success' => false, 'message' => (string)__('账号 ID 无效')];
        }
        try {
            $account = clone $this->accountModel;
            $account->clearQuery();
            $account->where(DomainRegistrarAccount::schema_fields_ID, $accountId)->find()->fetch();
            if (!$account->getAccountId()) {
                return ['success' => false, 'message' => (string)__('账号不存在')];
            }
            $registrarId = (int)$account->getData(DomainRegistrarAccount::schema_fields_REGISTRAR_ID);
            $reg = clone $this->registrarModel;
            $reg->clearQuery();
            $reg->where(DomainRegistrar::schema_fields_ID, $registrarId)->find()->fetch();
            $registrarCode = (string)($reg->getData(DomainRegistrar::schema_fields_CODE) ?? '');
            $adapter = $this->resolver->getAdapter($registrarCode);
            if ($adapter === null) {
                return ['success' => false, 'message' => (string)__('未找到适配器')];
            }
            $adapter->testConnection($account->getCredentials());
            return ['success' => true, 'message' => (string)__('连接成功')];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private function getConfigFields(array $params): array
    {
        $registrarCode = (string)($params['registrar_code'] ?? '');
        if ($registrarCode === '') {
            return [];
        }
        try {
            $adapter = $this->resolver->getAdapter($registrarCode);
            if ($adapter === null) {
                return [];
            }
            return $adapter->getConfigFields();
        } catch (\Throwable $e) {
            w_log_error((string)__('获取配置字段失败：%{1}', $e->getMessage()), [], 'domain_management');
            return [];
        }
    }

    private function getRegistrarInfo(array $params): array
    {
        $registrarCode = (string)($params['registrar_code'] ?? '');
        if ($registrarCode === '') {
            return [];
        }
        try {
            $adapter = $this->resolver->getAdapter($registrarCode);
            if ($adapter === null) {
                return [];
            }
            return [
                'code'          => $adapter->getRegistrarCode(),
                'name'          => $adapter->getRegistrarName(),
                'description'   => $adapter->getDescription(),
                'version'       => $adapter->getVersion(),
                'config_fields' => $adapter->getConfigFields(),
                'config_help'   => $adapter->getConfigHelp(),
            ];
        } catch (\Throwable $e) {
            w_log_error((string)__('获取注册商信息失败：%{1}', $e->getMessage()), [], 'domain_management');
            return [];
        }
    }

    private function modifyDns(array $params): array
    {
        $accountId = (int)($params['account_id'] ?? 0);
        $domain = (string)($params['domain'] ?? '');
        $nameservers = (string)($params['nameservers'] ?? '');

        if ($accountId <= 0 || $domain === '' || $nameservers === '') {
            return ['success' => false, 'message' => (string)__('账号 ID、域名和 NS 列表不能为空')];
        }

        try {
            $account = clone $this->accountModel;
            $account->clearQuery();
            $account->where(DomainRegistrarAccount::schema_fields_ID, $accountId)->find()->fetch();
            if (!$account->getAccountId()) {
                return ['success' => false, 'message' => (string)__('账号不存在')];
            }

            $registrarId = (int)$account->getData(DomainRegistrarAccount::schema_fields_REGISTRAR_ID);
            $reg = clone $this->registrarModel;
            $reg->clearQuery();
            $reg->where(DomainRegistrar::schema_fields_ID, $registrarId)->find()->fetch();
            $registrarCode = (string)($reg->getData(DomainRegistrar::schema_fields_CODE) ?? '');

            $adapter = $this->resolver->getAdapter($registrarCode);
            if ($adapter === null) {
                return ['success' => false, 'message' => (string)__('未找到适配器：%{1}', $registrarCode)];
            }

            $credentials = $account->getCredentials();
            $nsList = \array_filter(\array_map('trim', \explode(',', $nameservers)));
            return $adapter->updateNameservers($domain, $nsList, $credentials);
        } catch (\Throwable $e) {
            w_log_error((string)__('修改 DNS 失败：%{1}', $e->getMessage()), [], 'domain_management');
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private function getLastSyncTime(array $params): ?string
    {
        $accountId = (int)($params['account_id'] ?? 0);
        return $this->domainSyncService->getLastSyncTime($accountId);
    }

    private function getLocalDomains(array $params): array
    {
        $filters = (array)($params['filters'] ?? []);
        $page = \max(1, (int)($params['page'] ?? 1));
        $limit = \max(1, \min(500, (int)($params['limit'] ?? 20)));
        return $this->domainSyncService->getDomains($filters, $page, $limit);
    }

    private function getRemoteDomains(array $params): array
    {
        $accountId = (int)($params['account_id'] ?? 0);
        if ($accountId <= 0) {
            return ['success' => false, 'message' => __('账号 ID 无效'), 'domains' => []];
        }
        return $this->domainSyncService->fetchRemoteDomains($accountId);
    }

    private function importDomains(array $params): array
    {
        $accountId = (int)($params['account_id'] ?? 0);
        $domains = (array)($params['domains'] ?? []);
        $resolveMode = $params['resolve_mode'] ?? DomainSyncService::RESOLVE_MODE_BATCH_TO_LOCAL;
        $bindDns = (int)($params['bind_dns_account_id'] ?? 0);
        $bindCdn = (int)($params['bind_cdn_account_id'] ?? 0);

        return $this->domainSyncService->importDomains($accountId, $domains, $resolveMode, $bindDns, $bindCdn);
    }

    private function syncDomains(array $params): array
    {
        $accountId = (int)($params['account_id'] ?? 0);
        if ($accountId > 0) {
            return $this->domainSyncService->syncAccount($accountId);
        }
        return $this->domainSyncService->syncAllAccounts();
    }

    private function batchOperateDomains(array $params): array
    {
        $domainIds = (array)($params['domain_ids'] ?? []);
        $operation = (string)($params['operation'] ?? '');
        $operationParams = (array)($params['params'] ?? []);
        return $this->domainSyncService->batchOperate($domainIds, $operation, $operationParams);
    }

    private function getWebsiteById(array $params): ?array
    {
        $websiteId = (int)($params['website_id'] ?? 0);
        if ($websiteId < self::DEFAULT_WEBSITE_ID) {
            return null;
        }
        $forceReload = (bool)($params['force_reload'] ?? false);
        if (!$forceReload) {
            if (WebsiteData::matchesWebsiteId($websiteId)) {
                $row = WebsiteData::getRowSnapshot();
                if (\is_array($row)) {
                    return $this->normalizeWebsitePayload($row);
                }
            }
            $shared = WebsiteData::readSharedSnapshotById($websiteId);
            if ($shared !== null) {
                return $this->normalizeWebsitePayload($shared['website']);
            }
        }
        $website = clone $this->websiteModel;
        $row = $website->clearQuery()->clearData()
            ->where(Website::schema_fields_ID, $websiteId)
            ->find()
            ->fetchArray();
        if (!\is_array($row) || !\array_key_exists(Website::schema_fields_ID, $row)) {
            return null;
        }
        return $this->normalizeWebsitePayload($row);
    }

    private function getWebsiteByCode(array $params): ?array
    {
        $code = \trim((string)($params['code'] ?? ''));
        if ($code === '') {
            return null;
        }
        $forceReload = (bool)($params['force_reload'] ?? false);
        if (!$forceReload) {
            if (WebsiteData::matchesWebsiteCode($code)) {
                $row = WebsiteData::getRowSnapshot();
                if (\is_array($row)) {
                    return $this->normalizeWebsitePayload($row);
                }
            }
            $shared = WebsiteData::readSharedSnapshotByCode($code);
            if ($shared !== null) {
                return $this->normalizeWebsitePayload($shared['website']);
            }
        }

        $website = clone $this->websiteModel;
        $row = $website->clearQuery()->clearData()
            ->where(Website::schema_fields_CODE, $code)
            ->find()
            ->fetchArray();
        if (!\is_array($row) || !\array_key_exists(Website::schema_fields_ID, $row)) {
            return null;
        }
        return $this->normalizeWebsitePayload($row);
    }

    private function getWebsiteList(array $params): array
    {
        $website = clone $this->websiteModel;
        $website->clearQuery();
        $items = $website->select()->fetchArray();
        $list = [];
        foreach ($items as $w) {
            if (!\is_array($w)) {
                continue;
            }
            $websiteId = (int)($w[Website::schema_fields_ID] ?? self::DEFAULT_WEBSITE_ID);
            if ($websiteId < self::DEFAULT_WEBSITE_ID) {
                continue;
            }
            $list[] = $this->normalizeWebsitePayload($w);
        }
        return $list;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function createWebsite(array $params): array
    {
        /** @var WebsiteCreateService $service */
        $service = ObjectManager::getInstance(WebsiteCreateService::class);
        return $service->create($params);
    }

    /**
     * @return list<array{domain:string,website_id:int}>
     */
    private function getActiveWebsiteDomains(array $params): array
    {
        $limit = \max(1, \min(2000, (int)($params['limit'] ?? 2000)));
        $domainModel = ObjectManager::getInstance(WebsiteDomain::class);
        $rows = self::fetchRowsInBoundedPages(
            $limit,
            static function (int $page, int $pageSize) use ($domainModel): array {
                $pageModel = clone $domainModel;
                return $pageModel->clearQuery()
                    ->where(WebsiteDomain::schema_fields_STATUS, WebsiteDomain::STATUS_ACTIVE)
                    ->order(WebsiteDomain::schema_fields_DOMAIN, 'ASC')
                    ->pagination($page, $pageSize)
                    ->select()
                    ->fetchArray();
            }
        );

        $domains = [];
        $seen = [];
        foreach ($rows as $row) {
            $domain = \strtolower(\trim((string)($row[WebsiteDomain::schema_fields_DOMAIN] ?? '')));
            $websiteId = (int)($row[WebsiteDomain::schema_fields_WEBSITE_ID] ?? self::DEFAULT_WEBSITE_ID);
            $identity = $domain . '|' . $websiteId;
            if ($domain === '' || isset($seen[$identity])) {
                continue;
            }
            $seen[$identity] = true;
            $domains[] = ['domain' => $domain, 'website_id' => $websiteId];
        }
        if ($domains !== []) {
            return $domains;
        }

        foreach ($this->getWebsiteList([]) as $website) {
            $domain = \parse_url((string)($website['url'] ?? ''), PHP_URL_HOST);
            $domain = \is_string($domain) ? \strtolower(\trim($domain)) : '';
            $websiteId = (int)($website['website_id'] ?? self::DEFAULT_WEBSITE_ID);
            $identity = $domain . '|' . $websiteId;
            if ($domain === '' || isset($seen[$identity])) {
                continue;
            }
            $seen[$identity] = true;
            $domains[] = ['domain' => $domain, 'website_id' => $websiteId];
        }

        return $domains;
    }

    /**
     * Bound website domains with public base URLs for SEO / protocol consumers.
     *
     * @return list<array{
     *   domain_id:int,
     *   website_id:int,
     *   domain:string,
     *   sub_path:string,
     *   is_primary:bool,
     *   https_enabled:bool,
     *   status:string,
     *   base_url:string
     * }>
     */
    private function getWebsiteDomains(array $params): array
    {
        $limit = \max(1, \min(2000, (int)($params['limit'] ?? 500)));
        $status = \trim((string)($params['status'] ?? WebsiteDomain::STATUS_ACTIVE));
        if ($status === '') {
            $status = WebsiteDomain::STATUS_ACTIVE;
        }
        $websiteIdFilter = \array_key_exists('website_id', $params)
            ? (int)$params['website_id']
            : null;
        if ($websiteIdFilter !== null && $websiteIdFilter < self::DEFAULT_WEBSITE_ID) {
            return [];
        }

        $forceReload = (bool)($params['force_reload'] ?? false);
        // Single-site active domains: reuse WebsiteData process/shared memo.
        if ($websiteIdFilter !== null && $status === WebsiteDomain::STATUS_ACTIVE) {
            $rows = WebsiteData::domainsForWebsite($websiteIdFilter, $forceReload);
            if (\count($rows) > $limit) {
                $rows = \array_slice($rows, 0, $limit);
            }
        } else {
            $domainModel = ObjectManager::getInstance(WebsiteDomain::class);
            $rows = self::fetchRowsInBoundedPages(
                $limit,
                static function (int $page, int $pageSize) use (
                    $domainModel,
                    $status,
                    $websiteIdFilter
                ): array {
                    $pageModel = clone $domainModel;
                    $query = $pageModel->clearQuery()
                        ->where(WebsiteDomain::schema_fields_STATUS, $status);
                    if ($websiteIdFilter !== null) {
                        $query->where(WebsiteDomain::schema_fields_WEBSITE_ID, $websiteIdFilter);
                    }
                    return $query
                        ->order(WebsiteDomain::schema_fields_IS_PRIMARY, 'DESC')
                        ->order(WebsiteDomain::schema_fields_DOMAIN, 'ASC')
                        ->pagination($page, $pageSize)
                        ->select()
                        ->fetchArray();
                }
            );
        }

        $domains = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $domain = \strtolower(\trim((string)($row[WebsiteDomain::schema_fields_DOMAIN] ?? '')));
            $websiteId = (int)($row[WebsiteDomain::schema_fields_WEBSITE_ID] ?? self::DEFAULT_WEBSITE_ID);
            $subPath = \trim((string)($row[WebsiteDomain::schema_fields_SUB_PATH] ?? ''), '/');
            $identity = $domain . '|' . $subPath . '|' . $websiteId;
            if ($domain === '' || isset($seen[$identity])) {
                continue;
            }
            $seen[$identity] = true;
            $httpsEnabled = (bool)($row[WebsiteDomain::schema_fields_HTTPS_ENABLED] ?? false);
            $scheme = $httpsEnabled ? 'https' : 'http';
            $baseUrl = $scheme . '://' . $domain;
            if ($subPath !== '') {
                $baseUrl .= '/' . $subPath;
            }
            $domains[] = [
                'domain_id' => (int)($row[WebsiteDomain::schema_fields_ID] ?? 0),
                'website_id' => $websiteId,
                'domain' => $domain,
                'sub_path' => $subPath === '' ? '' : '/' . $subPath,
                'is_primary' => (bool)($row[WebsiteDomain::schema_fields_IS_PRIMARY] ?? false),
                'https_enabled' => $httpsEnabled,
                'status' => (string)($row[WebsiteDomain::schema_fields_STATUS] ?? $status),
                'base_url' => $baseUrl,
            ];
        }

        return $domains;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeWebsitePayload(array $row): array
    {
        return [
            'website_id' => (int)($row[Website::schema_fields_ID] ?? self::DEFAULT_WEBSITE_ID),
            'name' => (string)($row[Website::schema_fields_NAME] ?? ''),
            'code' => (string)($row[Website::schema_fields_CODE] ?? ''),
            'url' => (string)($row[Website::schema_fields_URL] ?? ''),
            'default_currency' => (string)($row[Website::schema_fields_DEFAULT_CURRENCY] ?? ''),
            'default_language' => (string)($row[Website::schema_fields_DEFAULT_LANGUAGE] ?? ''),
            'default_timezone' => (string)($row[Website::schema_fields_DEFAULT_TIMEZONE] ?? ''),
            'scope' => (string)($row[Website::schema_fields_SCOPE] ?? ''),
        ];
    }

    private function getWebsiteLanguageCodes(array $params): array
    {
        $websiteId = (int)($params['website_id'] ?? 0);
        if ($websiteId < self::DEFAULT_WEBSITE_ID) {
            return [];
        }
        $forceReload = (bool)($params['force_reload'] ?? false);

        return WebsiteData::languageCodesForWebsite($websiteId, $forceReload);
    }

    /**
     * Ordered locale codes for current scope (channel → store → website).
     *
     * @return list<string>
     */
    private function getResolvedLanguageCodes(array $params): array
    {
        $websiteId = (int)($params['website_id'] ?? 0);
        if ($websiteId < self::DEFAULT_WEBSITE_ID) {
            return [];
        }
        $storeId = \array_key_exists('store_id', $params) && $params['store_id'] !== null && $params['store_id'] !== ''
            ? (int)$params['store_id']
            : null;
        $channelId = \array_key_exists('channel_id', $params) && $params['channel_id'] !== null && $params['channel_id'] !== ''
            ? (int)$params['channel_id']
            : null;

        try {
            /** @var \Weline\Websites\Api\Localization\ResolvedLanguageCatalogInterface $catalog */
            $catalog = ObjectManager::getInstance(
                \Weline\Websites\Api\Localization\ResolvedLanguageCatalogInterface::class
            );

            return $catalog->getResolvedLanguageCodes($websiteId, $storeId, $channelId);
        } catch (\Throwable) {
            return $this->getWebsiteLanguageCodes(['website_id' => $websiteId]);
        }
    }

    /**
     * Catalog for Framework StaticErrorPagePublisher (website×locale + host map).
     *
     * @return array{
     *     targets: list<array{
     *         website_id: int,
     *         website_code: string,
     *         lang: string,
     *         website_url: string,
     *         default_language: string
     *     }>,
     *     host_map: array<string, string>,
     *     skipped: list<string>
     * }
     */
    private function getStaticErrorPublishTargets(array $params): array
    {
        $targets = [];
        $hostMap = [];
        $skipped = [];
        $domainsByWebsite = [];

        foreach ($this->getWebsiteDomains(['status' => WebsiteDomain::STATUS_ACTIVE, 'limit' => 2000]) as $domainRow) {
            $websiteId = (int)($domainRow['website_id'] ?? -1);
            if ($websiteId < self::DEFAULT_WEBSITE_ID) {
                continue;
            }
            $domainsByWebsite[$websiteId][] = [
                'domain' => (string)($domainRow['domain'] ?? ''),
                'sub_path' => (string)($domainRow['sub_path'] ?? ''),
            ];
        }

        foreach ($this->getWebsiteList([]) as $website) {
            if (!\is_array($website)) {
                continue;
            }
            $websiteId = (int)($website['website_id'] ?? -1);
            $rawCode = (string)($website['code'] ?? '');
            $code = StaticErrorPageMap::sanitizeWebsiteCode($rawCode);
            if ($code === '') {
                if ($rawCode !== '') {
                    $skipped[] = $rawCode;
                }
                continue;
            }
            $url = (string)($website['url'] ?? '');
            $defaultLang = \trim((string)($website['default_language'] ?? ''));
            if ($defaultLang === '') {
                $defaultLang = MaintenanceStaticPage::DEFAULT_LANG;
            }

            foreach ($this->staticErrorLocalesForWebsite($websiteId, $defaultLang) as $lang) {
                $targets[] = [
                    'website_id' => $websiteId,
                    'website_code' => $code,
                    'lang' => $lang,
                    'website_url' => $url,
                    'default_language' => $defaultLang,
                ];
            }

            foreach ($domainsByWebsite[$websiteId] ?? [] as $domainRow) {
                $host = StaticErrorPageMap::normalizeHost((string)($domainRow['domain'] ?? ''));
                if ($host === '') {
                    continue;
                }
                $sub = StaticErrorPageMap::normalizeSubPath((string)($domainRow['sub_path'] ?? ''));
                $key = StaticErrorPageMap::mapKey($host, $sub);
                if ($key !== '') {
                    $hostMap[$key] = $code;
                }
            }

            if (($domainsByWebsite[$websiteId] ?? []) === [] && $url !== '') {
                $parts = \parse_url($url);
                $host = StaticErrorPageMap::normalizeHost((string)($parts['host'] ?? ''));
                $sub = StaticErrorPageMap::normalizeSubPath((string)($parts['path'] ?? ''));
                $key = StaticErrorPageMap::mapKey($host, $sub);
                if ($key !== '') {
                    $hostMap[$key] = $code;
                }
            }
        }

        return [
            'targets' => $targets,
            'host_map' => $hostMap,
            'skipped' => $skipped,
        ];
    }

    /**
     * @return list<string>
     */
    private function staticErrorLocalesForWebsite(int $websiteId, string $defaultLanguage): array
    {
        $defaultLanguage = \trim($defaultLanguage);
        if ($defaultLanguage === '') {
            $defaultLanguage = MaintenanceStaticPage::DEFAULT_LANG;
        }

        $assigned = [];
        foreach ($this->getWebsiteLanguageCodes(['website_id' => $websiteId]) as $code) {
            $code = \trim((string)$code);
            if ($code !== '' && \preg_match('/^[a-z]{2}_[A-Za-z]{2,}(?:_[A-Z]{2})?$/', $code) === 1) {
                $assigned[] = $code;
            }
        }
        if ($assigned !== []) {
            return \array_values(\array_unique($assigned));
        }

        $minimal = [$defaultLanguage, 'en_US', MaintenanceStaticPage::DEFAULT_LANG];

        return \array_values(\array_unique(\array_filter(
            $minimal,
            static fn(string $c): bool => $c !== '' && \preg_match('/^[a-z]{2}_[A-Za-z]{2,}(?:_[A-Z]{2})?$/', $c) === 1
        )));
    }

    private function getWebsiteCurrencyCodes(array $params): array
    {
        $websiteId = (int)($params['website_id'] ?? 0);
        if ($websiteId < self::DEFAULT_WEBSITE_ID) {
            return [];
        }
        $forceReload = (bool)($params['force_reload'] ?? false);

        return WebsiteData::currencyCodesForWebsite($websiteId, $forceReload);
    }

    private function getDomainPoolList(array $params): array
    {
        $status = $params['status'] ?? DomainPool::STATUS_ACTIVE;
        $limit = (int)($params['limit'] ?? 500);
        $rootDomain = \strtolower(\trim((string)($params['root_domain'] ?? '')));
        $excludeSiteCreated = self::toBool($params['exclude_site_created'] ?? false);
        $siteReadyOnly = self::toBool($params['site_ready'] ?? false);
        if ($limit <= 0) {
            $limit = 500;
        }
        $limit = \min($limit, 2000);

        /** @var DomainPool $pool */
        $pool = ObjectManager::getInstance(DomainPool::class);
        $rows = self::fetchRowsInBoundedPages(
            $limit,
            static function (int $page, int $pageSize) use (
                $pool,
                $status,
                $rootDomain,
                $excludeSiteCreated,
                $siteReadyOnly
            ): array {
                $pageModel = clone $pool;
                $query = $pageModel->clearQuery();
                if ($status !== null && $status !== '') {
                    $query->where(DomainPool::schema_fields_STATUS, (string)$status);
                }
                if ($rootDomain !== '') {
                    $query->where(DomainPool::schema_fields_ROOT_DOMAIN, $rootDomain);
                }
                if ($siteReadyOnly) {
                    $query->where(DomainPool::schema_fields_SITE_READY, 1);
                }
                if ($excludeSiteCreated) {
                    $query->where(DomainPool::schema_fields_SITE_CREATED, 0);
                }
                return $query->order(DomainPool::schema_fields_DOMAIN, 'ASC')
                    ->pagination($page, $pageSize)
                    ->select()
                    ->fetchArray();
            }
        );

        $list = [];
        foreach ($rows as $row) {
            $domain = (string)($row[DomainPool::schema_fields_DOMAIN] ?? '');
            if ($domain === '') {
                continue;
            }
            $list[] = [
                'pool_id' => (int)($row[DomainPool::schema_fields_ID] ?? 0),
                'domain' => $domain,
                'root_domain' => (string)($row[DomainPool::schema_fields_ROOT_DOMAIN] ?? ''),
                'status' => (string)($row[DomainPool::schema_fields_STATUS] ?? ''),
                'https_status' => (string)($row[DomainPool::schema_fields_HTTPS_STATUS] ?? ''),
                'site_ready' => (int)($row[DomainPool::schema_fields_SITE_READY] ?? 0),
                'site_created' => (int)($row[DomainPool::schema_fields_SITE_CREATED] ?? 0),
            ];
        }
        return $list;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function ensurePublicDnsHostnamesInPool(array $params): array
    {
        /** @var \Weline\Websites\Service\PublicDnsHostnamePoolEnsureService $service */
        $service = ObjectManager::getInstance(
            \Weline\Websites\Service\PublicDnsHostnamePoolEnsureService::class
        );

        return $service->ensure([
            'root_domain' => (string)($params['root_domain'] ?? ''),
            'hostnames' => $params['hostnames'] ?? [],
            'origin_ip' => (string)($params['origin_ip'] ?? ''),
            'dns_provider' => (string)($params['dns_provider'] ?? 'cloudflare'),
            'cdn_account_id' => (int)($params['cdn_account_id'] ?? 0),
            'request_certificate' => self::toBool($params['request_certificate'] ?? true),
            'source' => (string)($params['source'] ?? 'public_dns'),
        ]);
    }

    private static function toBool(mixed $value): bool
    {
        if (\is_bool($value)) {
            return $value;
        }
        if (\is_int($value) || \is_float($value)) {
            return (int)$value === 1;
        }
        $raw = \strtolower(\trim((string)$value));

        return \in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Keep public query limits independent from AbstractModel's per-page cap.
     *
     * @param callable(int, int): array $fetchPage
     * @return array<int, mixed>
     */
    private static function fetchRowsInBoundedPages(int $limit, callable $fetchPage): array
    {
        $rows = [];
        $page = 1;
        while (\count($rows) < $limit) {
            $pageSize = \min(1000, $limit - \count($rows));
            $batch = $fetchPage($page, $pageSize);
            if ($batch === []) {
                break;
            }
            $rows = \array_merge($rows, \array_slice($batch, 0, $pageSize));
            if (\count($batch) < $pageSize) {
                break;
            }
            ++$page;
        }
        return $rows;
    }

    private function getDnsRecords(array $params): array
    {
        $domainId = (int)($params['domain_id'] ?? 0);
        if ($domainId <= 0) {
            return ['success' => false, 'message' => (string)__('域名 ID 不能为空')];
        }

        /** @var Domain $domain */
        $domain = ObjectManager::getInstance(Domain::class, [], false);
        $domain->load($domainId);
        if (!$domain->getDomainId()) {
            return ['success' => false, 'message' => (string)__('域名不存在')];
        }

        /** @var DomainResolveService $resolveService */
        $resolveService = ObjectManager::getInstance(DomainResolveService::class);
        /** @var ServerIpService $serverIpService */
        $serverIpService = ObjectManager::getInstance(ServerIpService::class);

        $sync = $resolveService->syncDnsRecords($domain);
        $details = $resolveService->getDnsDetails($domain);

        $records = \is_array($details['records'] ?? null) ? $details['records'] : [];
        // 查询 DNS 时：查到什么就入池；本机/非本机只影响标记，不影响是否入池
        $poolSync = $this->syncDnsRecordsToDomainPool($domain, $records, true);

        // 双保险：再用实时 DNS 查询补写一次池子，防止第三方接口返回不全或失败
        $liveRecords = $this->collectLiveDnsRecordsForPoolSync($domain);
        if ($liveRecords !== []) {
            $liveSync = $this->syncDnsRecordsToDomainPool($domain, $liveRecords, true);
            $poolSync['added'] += (int)($liveSync['added'] ?? 0);
            $poolSync['marked_non_local'] += (int)($liveSync['marked_non_local'] ?? 0);
            $poolSync['skipped'] += (int)($liveSync['skipped'] ?? 0);
        }

        $dnsProvider = \is_array($details['dns_provider'] ?? null) ? $details['dns_provider'] : [];
        $syncError = (string)($sync['error'] ?? '');

        return [
            // 查询层统一返回 success，避免上层因第三方适配器波动中断 DNS 管理流程
            'success' => true,
            'message' => $syncError === ''
                ? (string)__('获取成功')
                : (string)__('DNS远程同步失败，已使用本地/实时数据回填并同步域名池：%{1}', [$syncError]),
            'data' => [
                'domain' => $domain->getDomain(),
                'records' => $records,
                'dns_provider' => (string)($dnsProvider['provider'] ?? $domain->getDnsProvider() ?? ''),
                'dns_provider_name' => (string)($dnsProvider['name'] ?? $domain->getDnsProvider() ?? ''),
                'server_ip' => $serverIpService->getPublicIpv4(),
                'pool_sync' => $poolSync,
                'sync_error' => $syncError,
            ],
        ];
    }

    /**
     * ACME DNS-01：根据授权域名 + 系统解析到的 DNS 根域，计算与 RFC8555 一致的 TXT 主机名及全名。
     *
     * @return array{host: string, txt_fqdn: string}
     */
    private function resolveAcmeDns01TxtHostAndFqdn(string $authDomain, string $rootDomain): array
    {
        $authDomain = \strtolower(\trim($authDomain));
        $rootDomain = \strtolower(\trim($rootDomain));
        if ($rootDomain === '') {
            return ['host' => '_acme-challenge', 'txt_fqdn' => '_acme-challenge.' . $authDomain];
        }
        // 通配符 *.example.com → 仍写在 _acme-challenge.example.com
        if ($authDomain === $rootDomain || \str_starts_with($authDomain, '*.')) {
            return [
                'host' => '_acme-challenge',
                'txt_fqdn' => '_acme-challenge.' . $rootDomain,
            ];
        }
        $suffix = '.' . $rootDomain;
        if (\str_ends_with($authDomain, $suffix)) {
            $rel = \substr($authDomain, 0, -\strlen($suffix));
            if ($rel === '') {
                return [
                    'host' => '_acme-challenge',
                    'txt_fqdn' => '_acme-challenge.' . $rootDomain,
                ];
            }
            $host = '_acme-challenge.' . $rel;

            return ['host' => $host, 'txt_fqdn' => $host . '.' . $rootDomain];
        }
        // 授权标识与本地根域不一致时的回退（与 CA identifier 一致）
        return ['host' => '_acme-challenge', 'txt_fqdn' => '_acme-challenge.' . $authDomain];
    }

    /**
     * 返回与 {@see addAcmeTxtRecord} 将要写入的 TXT 相同的查询用 FQDN（供证书服务 dns_get_record 轮询）。
     *
     * @return array{success: bool, txt_fqdn?: string, host?: string, message?: string}
     */
    private function getAcmeChallengeTxtFqdn(array $params): array
    {
        $domain = \strtolower(\trim((string) ($params['domain'] ?? '')));
        $poolId = (int) ($params['pool_id'] ?? 0);
        $domainId = (int) ($params['domain_id'] ?? 0);
        if ($domain === '') {
            return ['success' => false, 'message' => 'empty_domain'];
        }
        $rootDomainModel = $this->resolveRootDomainForAcme($domain, $poolId, $domainId);
        if ($rootDomainModel === null) {
            return ['success' => false, 'message' => 'resolve_root_failed'];
        }
        $rootDomain = \strtolower((string) $rootDomainModel->getDomain());
        $resolved = $this->resolveAcmeDns01TxtHostAndFqdn($domain, $rootDomain);

        return [
            'success' => true,
            'txt_fqdn' => $resolved['txt_fqdn'],
            'host' => $resolved['host'],
        ];
    }

    /**
     * 与 addAcmeTxtRecord 相同的根域与 DNS 账户解析，仅返回供应商代码（不写入 DNS）。
     * 证书服务在公网 TXT 轮询前调用，避免依赖 addAcmeTxtRecord 返回值是否含 dns_provider。
     *
     * @return array{provider_code: string, provider_name?: string, error?: string}
     */
    private function getAcmeDnsProviderCode(array $params): array
    {
        $domain = \strtolower(\trim((string)($params['domain'] ?? '')));
        $poolId = (int) ($params['pool_id'] ?? 0);
        $domainId = (int) ($params['domain_id'] ?? 0);
        if ($domain === '') {
            return ['provider_code' => '', 'error' => 'empty_domain'];
        }
        $rootDomainModel = $this->resolveRootDomainForAcme($domain, $poolId, $domainId);
        if ($rootDomainModel === null) {
            return ['provider_code' => '', 'error' => 'resolve_root_failed'];
        }
        /** @var DomainResolveService $resolveService */
        $resolveService = ObjectManager::getInstance(DomainResolveService::class);
        $dnsResult = $resolveService->getDnsManagementAccount($rootDomainModel, false);
        if ($dnsResult['error'] !== '') {
            return ['provider_code' => '', 'error' => $dnsResult['error']];
        }
        return [
            'provider_code' => (string) $dnsResult['adapter']->getRegistrarCode(),
            'provider_name' => (string) ($dnsResult['adapter']->getRegistrarName() ?? ''),
        ];
    }

    private function addAcmeTxtRecord(array $params): array
    {
        $domain = \strtolower(\trim((string)($params['domain'] ?? '')));
        $challengeValue = (string)($params['challenge_value'] ?? '');
        $poolId = (int)($params['pool_id'] ?? 0);
        $domainId = (int)($params['domain_id'] ?? 0);
        $onProgress = $params['_on_progress'] ?? null;
        $onProgress = $onProgress instanceof \Closure ? $onProgress : null;

        if ($domain === '' || $challengeValue === '') {
            return ['success' => false, 'message' => (string)__('domain 和 challenge_value 不能为空'), 'record_id' => ''];
        }

        if ($onProgress) {
            $onProgress((string)__('解析根域名与 DNS 账户...'), ['step' => 'resolve']);
        }
        $rootDomainModel = $this->resolveRootDomainForAcme($domain, $poolId, $domainId);
        if ($rootDomainModel === null) {
            return ['success' => false, 'message' => (string)__('无法解析域名的 DNS 管理账户。请确保域名已在系统中配置且已关联 DNS 账户。'), 'record_id' => ''];
        }

        /** @var DomainResolveService $resolveService */
        $resolveService = ObjectManager::getInstance(DomainResolveService::class);
        $dnsResult = $resolveService->getDnsManagementAccount($rootDomainModel, false);
        if ($dnsResult['error'] !== '') {
            return ['success' => false, 'message' => $dnsResult['error'], 'record_id' => ''];
        }
        $rootDomain = \strtolower((string) $rootDomainModel->getDomain());
        $providerCode = (string) ($dnsResult['adapter']->getRegistrarCode());
        $dnsCreds = $resolveService->mergeDnsAdapterCredentials(
            $rootDomainModel,
            $dnsResult['account'],
            $dnsResult['account']->getCredentials()
        );
        $nsGate = $resolveService->validateAcmeDns01HostingViaAdapters(
            $rootDomainModel,
            $rootDomain,
            $providerCode,
            $dnsResult['adapter'],
            $dnsCreds
        );
        if (!$nsGate['ok']) {
            if ($onProgress) {
                $onProgress((string) ($nsGate['message'] ?? ''), [
                    'step' => 'acme_adapter_gate_fail',
                    'registrar_ns' => $nsGate['registrar_ns'] ?? [],
                    'registrar_detected' => $nsGate['registrar_detected'] ?? '',
                ]);
            }
            return [
                'success' => false,
                'message' => (string) ($nsGate['message'] ?? ''),
                'record_id' => '',
                'dns_provider' => $providerCode,
            ];
        }
        if ($onProgress && \trim((string) ($nsGate['message'] ?? '')) !== '') {
            $onProgress((string) $nsGate['message'], [
                'step' => 'acme_adapter_gate_ok',
                'matched_via' => $nsGate['matched_via'] ?? '',
                'registrar_ns' => $nsGate['registrar_ns'] ?? [],
                'registrar_detected' => $nsGate['registrar_detected'] ?? '',
                'zone_status' => $nsGate['zone_status'] ?? '',
            ]);
        }

        $providerName = $dnsResult['adapter']->getRegistrarName() ?? (string)__('DNS 供应商');
        if ($onProgress) {
            $onProgress((string)__('使用 %{1} 添加 TXT 记录', [$providerName]), ['step' => 'add', 'dns_provider' => $providerName]);
        }

        $domain = \strtolower($domain);
        $acmeNames = $this->resolveAcmeDns01TxtHostAndFqdn($domain, $rootDomain);
        $host = $acmeNames['host'];

        $record = [
            'type' => 'TXT',
            'host' => $host,
            'value' => $challengeValue,
            'ttl' => 60,
        ];

        try {
            $result = $dnsResult['adapter']->addDnsRecord($rootDomain, $record, $dnsCreds);
            $dnsResponse = $result['dns_response'] ?? null;
            if ($result['success'] ?? false) {
                $z = \trim((string) ($result['zone_id'] ?? ''));
                if ($z !== '' && \strtolower($providerCode) === 'cloudflare') {
                    $resolveService->persistCloudflareDnsZoneExternalId($rootDomainModel, $z);
                }
                if ($onProgress) {
                    $onProgress((string)__('TXT 记录已在 %{1} 添加成功', [$providerName]), \array_merge(
                        ['step' => 'add_done'],
                        $dnsResponse !== null ? ['dns_response' => $dnsResponse] : []
                    ));
                }
                return [
                    'success' => true,
                    'message' => (string)__('TXT 记录添加成功'),
                    'record_id' => (string)($result['record_id'] ?? ''),
                    'dns_response' => $dnsResponse,
                    'dns_provider' => (string) $dnsResult['adapter']->getRegistrarCode(),
                ];
            }
            return [
                'success' => false,
                'message' => (string)($result['message'] ?? __('添加 TXT 记录失败')),
                'record_id' => '',
                'dns_response' => $dnsResponse,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'record_id' => '', 'dns_response' => null];
        }
    }

    private function removeAcmeTxtRecord(array $params): array
    {
        $domain = \strtolower(\trim((string)($params['domain'] ?? '')));
        $recordId = (string)($params['record_id'] ?? '');
        $poolId = (int)($params['pool_id'] ?? 0);
        $domainId = (int)($params['domain_id'] ?? 0);

        if ($domain === '' || $recordId === '') {
            return ['success' => false, 'message' => (string)__('domain 和 record_id 不能为空')];
        }

        $rootDomainModel = $this->resolveRootDomainForAcme($domain, $poolId, $domainId);
        if ($rootDomainModel === null) {
            return ['success' => false, 'message' => (string)__('无法解析域名的 DNS 管理账户')];
        }

        /** @var DomainResolveService $resolveService */
        $resolveService = ObjectManager::getInstance(DomainResolveService::class);
        $dnsResult = $resolveService->getDnsManagementAccount($rootDomainModel, false);
        if ($dnsResult['error'] !== '') {
            return ['success' => false, 'message' => $dnsResult['error']];
        }

        $dnsCreds = $resolveService->mergeDnsAdapterCredentials(
            $rootDomainModel,
            $dnsResult['account'],
            $dnsResult['account']->getCredentials()
        );
        try {
            $result = $dnsResult['adapter']->deleteDnsRecord(
                $rootDomainModel->getDomain(),
                $recordId,
                $dnsCreds
            );
            return [
                'success' => (bool)($result['success'] ?? false),
                'message' => (string)($result['message'] ?? ''),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * 解析用于 ACME DNS-01 的根域名 Domain（用于取 DNS 账户）。
     * 优先按「申请证书的域名」对应的根域名加载 Domain，保证 DNS 切换后用的是当前 DNS 账户。
     */
    private function resolveRootDomainForAcme(string $domain, int $poolId, int $domainId): ?Domain
    {
        $domain = \strtolower(\trim($domain));
        $parts = \explode('.', $domain);
        $rootDomainName = \count($parts) >= 2 ? $parts[\count($parts) - 2] . '.' . $parts[\count($parts) - 1] : $domain;

        $domainModel = ObjectManager::getInstance(Domain::class, [], false);

        // 1) 优先按证书域名对应的根域名加载：DNS 切换时更新的是该 Domain 行，保证用当前 DNS 账户
        $domainModel->clearQuery();
        $domainModel->where(Domain::schema_fields_DOMAIN, $rootDomainName)->find()->fetch();
        if ($domainModel->getDomainId()) {
            return $domainModel;
        }

        if ($domainId > 0) {
            $domainModel->clearQuery();
            $domainModel->load($domainId);
            if ($domainModel->getDomainId()) {
                return $domainModel;
            }
        }

        if ($poolId > 0) {
            $pool = ObjectManager::getInstance(DomainPool::class, [], false);
            $pool->load($poolId);
            $parentId = (int)$pool->getParentDomainId();
            $rootDomain = \trim((string)$pool->getRootDomain());
            if ($parentId > 0) {
                $domainModel->clearQuery();
                $domainModel->load($parentId);
                if ($domainModel->getDomainId()) {
                    return $domainModel;
                }
            }
            if ($rootDomain !== '') {
                $domainModel->clearQuery();
                $domainModel->where(Domain::schema_fields_DOMAIN, $rootDomain)->find()->fetch();
                if ($domainModel->getDomainId()) {
                    return $domainModel;
                }
            }
        }

        $domainModel->clearQuery();
        $domainModel->where(Domain::schema_fields_DOMAIN, $rootDomainName)->find()->fetch();
        return $domainModel->getDomainId() ? $domainModel : null;
    }

    /** 仅将 A/AAAA 对应主机写入域名池（TXT/CNAME 等不入池）。 */
    private function syncDnsRecordsToDomainPool(Domain $rootDomain, array $records, bool $createNonLocal = false): array
    {
        $originMatch = ObjectManager::getInstance(DomainOriginMatchService::class);
        $rootDomainName = \strtolower((string)$rootDomain->getDomain());
        $parentDomainId = (int)$rootDomain->getDomainId();
        $now = \date('Y-m-d H:i:s');

        $added = 0;
        $markedNonLocal = 0;
        $skipped = 0;

        foreach ($records as $record) {
            if (!\is_array($record)) {
                $skipped++;
                continue;
            }

            $type = \strtoupper((string)($record['type'] ?? $record['record_type'] ?? ''));
            if ($type !== 'A' && $type !== 'AAAA') {
                $skipped++;
                continue;
            }

            $host = \trim((string)($record['host'] ?? $record['name'] ?? '@'));
            if (DnsSiteHostRules::isUnderscoreTechnicalDnsHost($host)) {
                $skipped++;
                continue;
            }
            $value = \trim((string)($record['value'] ?? $record['data'] ?? ''));

            $fullDomain = $this->buildFullDomainFromHost($rootDomainName, $host);
            if ($fullDomain === '') {
                $skipped++;
                continue;
            }

            $isIpRecord = $type === 'A' || $type === 'AAAA';
            $isLocal = $isIpRecord && $value !== '' && $originMatch->recordIpValueIsOrigin($type, $value);

            $poolDomain = ObjectManager::getInstance(DomainPool::class, [], false);
            $poolDomain->loadByDomain($fullDomain);
            $exists = $poolDomain->getPoolId() > 0;

            if (!$exists && !$isLocal && !$createNonLocal) {
                $skipped++;
                continue;
            }

            if (!$exists) {
                $poolDomain = ObjectManager::getInstance(DomainPool::class, [], false);
                $poolDomain->setDomain($fullDomain);
                $poolDomain->setParentDomainId($parentDomainId);
                $poolDomain->setDescription(__('由查询层 DNS 同步自动写入'));
                $poolDomain->setStatus(DomainPool::STATUS_ACTIVE);
                $poolDomain->setResolveStatus(DomainPool::RESOLVE_STATUS_RESOLVED);
                $poolDomain->setDnsStatus(DomainPool::INFRA_STATUS_READY);
                $poolDomain->setCdnStatus(DomainPool::INFRA_STATUS_READY);
                $poolDomain->setHttpsStatus(DomainPool::HTTPS_STATUS_NONE);
                $poolDomain->setResolveCheckedAt($now);
                $poolDomain->setResolveError('');
                $poolDomain->setIsLocalServer($isLocal);
                if ($type === 'A') {
                    $poolDomain->setResolvedIp($value);
                }
                if ($type === 'AAAA') {
                    $poolDomain->setResolvedIpv6($value);
                }
                if ($isLocal) {
                    $poolDomain->setPoolLifecycleStage(DomainPool::LIFECYCLE_ORIGIN_READY);
                }
                $poolDomain->calculateSiteReady();
                $poolDomain->save();
                $added++;
                continue;
            }

            if ($value === '') {
                $skipped++;
                continue;
            }

            $wasLocal = $poolDomain->isLocalServer();
            $poolDomain->setResolveStatus(DomainPool::RESOLVE_STATUS_RESOLVED);
            $poolDomain->setResolveCheckedAt($now);
            $poolDomain->setResolveError('');
            if ($type === 'A') {
                $poolDomain->setResolvedIp($value);
            }
            if ($type === 'AAAA') {
                $poolDomain->setResolvedIpv6($value);
            }
            if ($isIpRecord) {
                // 同一 FQDN 多条 A/AAAA 时：任一条记录值指向本机即视为指向本机（CDN 场景下不能只靠单条）
                $thisRecordPointsToLocal = $value !== '' && $originMatch->recordIpValueIsOrigin($type, $value);
                $newLocal = $thisRecordPointsToLocal || $wasLocal;
                $poolDomain->setIsLocalServer($newLocal);
                if ($wasLocal && !$newLocal) {
                    $markedNonLocal++;
                }
                if ($newLocal) {
                    $st = \trim((string) $poolDomain->getPoolLifecycleStage());
                    if ($st === '' || $st === DomainPool::LIFECYCLE_REGISTERED || $st === DomainPool::LIFECYCLE_AWAITING_ORIGIN) {
                        $poolDomain->setPoolLifecycleStage(DomainPool::LIFECYCLE_ORIGIN_READY);
                    }
                }
            }
            $poolDomain->calculateSiteReady();
            $poolDomain->save();
        }

        return [
            'added' => $added,
            'marked_non_local' => $markedNonLocal,
            'skipped' => $skipped,
        ];
    }

    private function buildFullDomainFromHost(string $rootDomain, string $host): string
    {
        $rootDomain = \strtolower(\trim($rootDomain));
        $host = \strtolower(\trim($host));

        if ($rootDomain === '') {
            return '';
        }
        if ($host === '' || $host === '@') {
            return $rootDomain;
        }

        $host = \rtrim($host, '.');
        if ($host === $rootDomain) {
            return $rootDomain;
        }
        if (\str_ends_with($host, '.' . $rootDomain)) {
            return $host;
        }

        return $host . '.' . $rootDomain;
    }

    private function collectLiveDnsRecordsForPoolSync(Domain $rootDomain): array
    {
        $root = \strtolower(\trim((string)$rootDomain->getDomain()));
        if ($root === '') {
            return [];
        }

        $targets = [
            ['host' => '@', 'fqdn' => $root],
            ['host' => 'www', 'fqdn' => 'www.' . $root],
        ];

        $records = [];
        foreach ($targets as $target) {
            $host = $target['host'];
            $fqdn = $target['fqdn'];

            $aRecords = @\dns_get_record($fqdn, \DNS_A);
            if (\is_array($aRecords)) {
                foreach ($aRecords as $aRecord) {
                    $ip = \trim((string)($aRecord['ip'] ?? ''));
                    if ($ip !== '') {
                        $records[] = ['type' => 'A', 'host' => $host, 'value' => $ip];
                    }
                }
            }

            $aaaaRecords = @\dns_get_record($fqdn, \DNS_AAAA);
            if (\is_array($aaaaRecords)) {
                foreach ($aaaaRecords as $aaaaRecord) {
                    $ip6 = \trim((string)($aaaaRecord['ipv6'] ?? ''));
                    if ($ip6 !== '') {
                        $records[] = ['type' => 'AAAA', 'host' => $host, 'value' => $ip6];
                    }
                }
            }
        }

        return $records;
    }

    /**
     * AI polish for the one-sentence site brief.
     *
     * Frontend-exposed (works over the frontend query gateway, i.e. no backend
     * service worker / secure-context requirement) but still backend-authed.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function polishSiteBrief(array $params): array
    {
        $description = \trim((string)($params['description'] ?? ''));
        $fakeMode = \in_array(
            \strtolower(\trim((string)($params['fake_mode'] ?? ''))),
            ['1', 'true', 'yes', 'on'],
            true
        );
        $contentLocale = \trim((string)(
            $params['content_locale']
            ?? $params['language']
            ?? $params['default_locale']
            ?? ''
        ));
        $planLocale = \trim((string)($params['plan_locale'] ?? ''));
        $languageCodesRaw = $params['language_codes'] ?? [];
        if (\is_string($languageCodesRaw)) {
            $languageCodesRaw = \preg_split('/[\s,]+/', $languageCodesRaw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $languageCodes = \is_array($languageCodesRaw) ? $languageCodesRaw : [];

        try {
            /** @var \Weline\Websites\Service\AiWorkbench\PlanGenerationService $service */
            $service = ObjectManager::getInstance(\Weline\Websites\Service\AiWorkbench\PlanGenerationService::class);
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => (string)__('AI 服务不可用，无法润色需求')];
        }

        $modelCode = '';
        try {
            /** @var \Weline\Websites\Service\AiWorkbench\AiModelOptionService $modelOptions */
            $modelOptions = ObjectManager::getInstance(\Weline\Websites\Service\AiWorkbench\AiModelOptionService::class);
            $modelCode = $modelOptions->normalizeCode($params['ai_model_code'] ?? '');
        } catch (\Throwable) {
            $modelCode = '';
        }

        $result = $service->polishDescription(
            $description,
            $fakeMode,
            $contentLocale,
            $planLocale,
            $languageCodes,
            $modelCode !== '' ? $modelCode : null
        );
        $out = [
            'success' => (bool)($result['success'] ?? false),
            'message' => (string)($result['message'] ?? ''),
        ];
        if (isset($result['description'])) {
            $out['data'] = [
                'description' => (string)$result['description'],
                'content_locale' => (string)($result['content_locale'] ?? $contentLocale),
                'plan_locale' => (string)($result['plan_locale'] ?? $planLocale),
                'language_codes' => \is_array($result['language_codes'] ?? null) ? $result['language_codes'] : $languageCodes,
            ];
        }

        return $out;
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private function manageWebsiteBackup(array $params): array
    {
        $action = \trim((string)($params['action'] ?? ''));
        try {
            /** @var \Weline\Websites\Service\WebsiteBackupService $service */
            $service = ObjectManager::getInstance(\Weline\Websites\Service\WebsiteBackupService::class);
            if ($action === 'delete') {
                $filename = \trim((string)($params['filename'] ?? ''));
                if ($filename === '') {
                    return ['success' => false, 'message' => (string)__('备份文件名不能为空')];
                }
                $service->deleteBackup($filename);
                return ['success' => true, 'message' => (string)__('备份已删除')];
            }

            if ($action !== 'create') {
                return ['success' => false, 'message' => (string)__('不支持的备份操作：%{1}', $action)];
            }
            $websiteId = (int)($params['website_id'] ?? 0);
            if ($websiteId < Website::ID_DEFAULT) {
                return ['success' => false, 'message' => (string)__('无效的网站ID')];
            }
            $backupType = (string)($params['backup_type'] ?? 'full');
            $adminId = (int)SessionFactory::getInstance()->createBackendSession()->getUserId();
            if ($adminId <= 0) {
                return ['success' => false, 'message' => (string)__('需要登录')];
            }
            $backup = $service->createBackup($websiteId, $backupType, $adminId);

            return [
                'success' => true,
                'message' => (string)__('备份创建成功'),
                'data' => ['backup' => $backup],
            ];
        } catch (\Throwable $throwable) {
            $verb = $action === 'delete' ? '删除' : '创建';
            return [
                'success' => false,
                'message' => (string)__('备份%{1}失败：', $verb) . $throwable->getMessage(),
            ];
        }
    }

    /** @param array<string,mixed> $params */
    private function adminRequest(array $params): mixed
    {
        $url = \trim((string)($params['url'] ?? ''));
        $method = \strtoupper(\trim((string)($params['method'] ?? 'POST'))) ?: 'POST';
        $headers = \is_array($params['headers'] ?? null) ? $params['headers'] : [];
        $body = \array_key_exists('body', $params) && $params['body'] !== null ? (string)$params['body'] : '';
        if ($url === '') {
            return ['success' => false, 'message' => 'Missing URL'];
        }
        $parts = \parse_url($url);
        $path = (string)($parts['path'] ?? '');
        $pathLower = \strtolower($path);
        $normalized = $path;
        $pos = \strpos($pathLower, '/websites/');
        if ($pos !== false) {
            $normalized = \substr($path, $pos);
        }
        $resolved = self::resolveAdminRequestTarget($normalized);
        if ($resolved === null) {
            return ['success' => false, 'message' => 'Unsupported admin path: ' . $normalized];
        }
        $class = $resolved['class'];
        $actionSeg = $resolved['action'];
        if (!\class_exists($class)) {
            return ['success' => false, 'message' => 'Controller missing: ' . $class];
        }
        $queryParams = [];
        if (!empty($parts['query'])) {
            \parse_str((string)$parts['query'], $queryParams);
        }
        $bodyParams = [];
        if ($body !== '') {
            $ct = '';
            foreach ($headers as $name => $value) {
                if (\strtolower((string)$name) === 'content-type') {
                    $ct = \strtolower((string)$value);
                    break;
                }
            }
            if (\str_contains($ct, 'application/json') || \str_starts_with(\ltrim($body), '{')) {
                $decoded = \json_decode($body, true);
                $bodyParams = \is_array($decoded) ? $decoded : [];
            } else {
                \parse_str($body, $bodyParams);
                if (!\is_array($bodyParams)) {
                    $bodyParams = [];
                }
            }
        }
        $candidates = [$actionSeg, 'get' . \ucfirst($actionSeg), 'post' . \ucfirst($actionSeg)];
        if ($method === 'GET') {
            \array_unshift($candidates, 'get' . \ucfirst($actionSeg));
        } else {
            \array_unshift($candidates, 'post' . \ucfirst($actionSeg));
        }

        return \Weline\Framework\Service\Query\AdminControllerBridge::invoke(
            $class,
            $candidates,
            $queryParams,
            $bodyParams,
            $method,
            $body
        );
    }

    /**
     * Resolve websites admin/backend controller class + action from a path.
     *
     * Supports nested Api controllers, e.g.
     * `/websites/backend/api/domain-pool` → Backend\Api\DomainPool::index
     * `/websites/backend/api/domain-pool/check-conflict` → …::checkConflict
     *
     * @return array{class:string,action:string}|null
     */
    private static function resolveAdminRequestTarget(string $normalized): ?array
    {
        $ns = 'Weline\\Websites\\Controller';
        $area = 'Backend';
        $controllerSeg = 'Index';
        $actionSeg = 'index';
        $apiNs = false;

        if (\preg_match(
            '#^/[a-z0-9_-]+/(backend|admin|frontend)/api/([a-z0-9_-]+)(?:/([a-z0-9_-]+))?$#i',
            $normalized,
            $mm
        ) === 1) {
            $area = \ucfirst(\strtolower($mm[1]));
            $controllerSeg = $mm[2];
            $actionSeg = $mm[3] ?? 'index';
            $apiNs = true;
        } elseif (\preg_match(
            '#^/[a-z0-9_-]+/(backend|admin|frontend)/([a-z0-9_-]+)(?:/([a-z0-9_-]+))?$#i',
            $normalized,
            $mm
        ) === 1) {
            $area = \ucfirst(\strtolower($mm[1]));
            $controllerSeg = $mm[2];
            $actionSeg = $mm[3] ?? 'index';
        } elseif (\preg_match('#^/[a-z0-9_-]+/([a-z0-9_-]+)(?:/([a-z0-9_-]+))?$#i', $normalized, $mm) === 1) {
            $controllerSeg = $mm[1];
            $actionSeg = $mm[2] ?? 'index';
        } else {
            return null;
        }

        // Multi-segment controller names (e.g. site-builder-plan / domain-pool).
        $controllerSeg = \str_replace(' ', '', \ucwords(\str_replace(['-', '_'], ' ', $controllerSeg)));
        $actionSeg = \str_replace('-', '', $actionSeg);

        $class = $apiNs
            ? $ns . '\\' . $area . '\\Api\\' . $controllerSeg
            : $ns . '\\' . $area . '\\' . $controllerSeg;
        if (!\class_exists($class) && !$apiNs) {
            $classAlt = $ns . '\\' . $controllerSeg;
            if (\class_exists($classAlt)) {
                $class = $classAlt;
            }
        }

        return ['class' => $class, 'action' => $actionSeg];
    }
}
