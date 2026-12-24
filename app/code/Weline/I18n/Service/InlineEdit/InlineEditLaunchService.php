<?php

declare(strict_types=1);

namespace Weline\I18n\Service\InlineEdit;

use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Manager\ObjectManager;
use Weline\Theme\Service\InstallLocalStorefrontBaseResolver;
use Weline\Websites\Model\Website;

/**
 * 店面点译启动：决定落地页并签发跳转地址。
 *
 * 后台词典页与 weline 面板共用；会话本身仍由 {@see InlineEditSession} 管理。
 */
class InlineEditLaunchService
{
    public function __construct(
        private readonly InlineEditSession $session,
    ) {
    }

    /**
     * 从面板所在页面启动。只接受站内路径，避免把穿章密钥带到站外。
     *
     * @return array{success:bool, jump_url:string, new_window:bool, message:string}
     */
    public function launchFromPage(string $pagePath): array
    {
        $target = $this->normalizeSitePath($pagePath);
        if ($target === null) {
            return $this->failure(InlinePhraseMarker::plain('页面地址无效，无法开启在线翻译'));
        }

        // 后台页面不渲染点译外壳，改为打开默认店面。
        $fromBackend = $this->session->isBackendPath((string)\parse_url($target, \PHP_URL_PATH));
        $built = $this->session->startAndBuildJumpUrl(
            $fromBackend ? $this->resolveDefaultStorefrontUrl() : $target
        );
        if ($built['pierce_query'] === '') {
            return $this->failure(InlinePhraseMarker::plain('缺少 Weline_Server 模块，无法开启在线翻译'));
        }

        return [
            'success' => true,
            'jump_url' => $built['jump_url'],
            'new_window' => $fromBackend,
            'message' => InlinePhraseMarker::plain('在线翻译已开启，正在跳转'),
        ];
    }

    public function resolveDefaultStorefrontUrl(): string
    {
        try {
            /** @var InstallLocalStorefrontBaseResolver $resolver */
            $resolver = ObjectManager::getInstance(InstallLocalStorefrontBaseResolver::class);
            $origin = \trim((string)($resolver->resolveForWebsite(Website::ID_DEFAULT, '') ?? ''));
            if ($origin !== '' && \preg_match('#^https?://#i', $origin) === 1) {
                return \rtrim($origin, '/') . '/';
            }
        } catch (\Throwable $e) {
            w_log_error('Inline edit storefront base resolve failed: ' . $e->getMessage(), [], 'i18n');
        }

        return '/';
    }

    /**
     * 返回去掉旧点译参数的站内路径；站外、协议相对或含控制字符的地址返回 null。
     */
    public function normalizeSitePath(string $pagePath): ?string
    {
        $pagePath = \trim($pagePath);
        if (\preg_match('#^/(?![/\\\\])[^\\\\\x00-\x20\x7f]*$#', $pagePath) !== 1) {
            return null;
        }

        $pagePath = \explode('#', $pagePath, 2)[0];
        [$path, $query] = \array_pad(\explode('?', $pagePath, 2), 2, '');
        $pairs = \array_filter(
            \explode('&', $query),
            static fn(string $pair): bool => $pair !== '' && !\in_array(
                \rawurldecode(\explode('=', $pair, 2)[0]),
                [InlineEditSession::QUERY_FLAG, FpcPierceStamp::QUERY_NAME],
                true
            )
        );

        return $path . ($pairs === [] ? '' : '?' . \implode('&', $pairs));
    }

    /**
     * @return array{success:bool, jump_url:string, new_window:bool, message:string}
     */
    private function failure(string $message): array
    {
        return ['success' => false, 'jump_url' => '', 'new_window' => false, 'message' => $message];
    }
}
