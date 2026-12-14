<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Admin\Controller;

use Weline\Admin\Helper\Data;
use Weline\Admin\Helper\MenuUrlValidator;
use Weline\Admin\Service\BackendLoginReturnUrlService;
use Weline\Admin\Service\BackendRememberLoginService;
use Weline\Admin\Service\BackendVerificationCodeGate;
use Weline\Backend\Api\Auth\BackendInteractiveAuthInterface;
use Weline\Backend\Api\Auth\BackendLoginAccount;
use Weline\Backend\Api\Menu\MenuReaderInterface;
use Weline\Captcha\Api\CaptchaManagerInterface;
use Weline\Framework\App\State;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Http\Cookie;
use Weline\Framework\Http\HeaderCollector;
use Weline\Framework\Http\Response;
use Weline\Framework\Http\Url;
use Weline\Framework\Runtime\FiberOutputBuffer;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Session\Session;
use Weline\Framework\Session\SessionCookieNameResolver;
use Weline\Framework\Session\Strategy\WlsStrategy;
use Weline\Backend\Api\Config\BackendConfigStore;
use Weline\Backend\Api\Runtime\CurrentWebsiteStorefrontUrlProviderInterface;
use Weline\Framework\Runtime\RuntimeProviderResolver;
use Weline\Framework\Manager\MessageManager;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Registry\Service\RegistryModulePresence;
use Weline\Framework\View\Asset\MediaUrl;

class Login extends \Weline\Framework\App\Controller\BackendController
{
    /**
     * 登录页不使用布局系统，使用独立完整的模板
     */
    private const SESSION_KEY_NEED_BACKEND_VERIFICATION_CODE = 'need_backend_verification_code';
    private const SESSION_KEY_BACKEND_VERIFICATION_CODE = 'backend_verification_code';
    private const DEFAULT_LOGIN_BG_PATH = '/Weline/Admin/view/statics/assets/images/login-lotus-bg.png';
    private const DEFAULT_LOGIN_LOGO_URL = '/Weline/Theme/view/theme/backend/assets/images/theme/logo.png';
    protected ?string $layoutType = null;
    
    protected BackendInteractiveAuthInterface $adminUser;
    private Data $helper;
    private MessageManager $messageManager;
    private ?MenuReaderInterface $menuService = null;
    private ?BackendLoginReturnUrlService $returnUrlService = null;
    private BackendVerificationCodeGate $backendVerificationCodeGate;
    private ?CaptchaManagerInterface $captchaManager;

    public function __construct(
        BackendInteractiveAuthInterface $adminUser,
        MessageManager        $messageManager,
        Data                  $helper,
        mixed                 $backendVerificationCodeGateOrMenuService = null,
        ?BackendVerificationCodeGate $legacyBackendVerificationCodeGate = null,
        ?CaptchaManagerInterface $captchaManager = null,
    ) {
        $this->adminUser = $adminUser;
        $this->helper = $helper;
        $this->messageManager = $messageManager;
        if ($backendVerificationCodeGateOrMenuService instanceof MenuReaderInterface) {
            // 兼容旧 compiled_factories.php：旧工厂第 4 个参数仍会传 MenuService。
            $this->menuService = $backendVerificationCodeGateOrMenuService;
        }
        if ($backendVerificationCodeGateOrMenuService instanceof BackendVerificationCodeGate) {
            $this->backendVerificationCodeGate = $backendVerificationCodeGateOrMenuService;
        } elseif ($legacyBackendVerificationCodeGate instanceof BackendVerificationCodeGate) {
            $this->backendVerificationCodeGate = $legacyBackendVerificationCodeGate;
        } else {
            $this->backendVerificationCodeGate = ObjectManager::getInstance(BackendVerificationCodeGate::class);
        }
        $this->captchaManager = $captchaManager;
    }

    public function index()
    {
        // 防御：仅当无权限原因为「用户不存在/无角色」（DB 侧问题）时强制清空 Session，避免带着无效身份再进后台。
        // not_logged_in 时不清：上一请求可能是 Session 读回空导致误判，本请求已带 Cookie 且读回有效 Session，清掉会误杀登录态。
        $noAccessReasonParam = (string) $this->request->getParam('no_access_reason', '');
        $forceClearReasons = ['user_not_found', 'no_role'];
        if ($noAccessReasonParam !== '' && in_array($noAccessReasonParam, $forceClearReasons, true) && $this->session->isLoggedIn()) {
            w_auth_log('login_index_force_clear', '无权限重定向到登录页（用户不存在/无角色），强制清空 Session', ['reason' => $noAccessReasonParam, 'session' => $this->getSessionDataForLog()]);
            $this->session->logout();
            $this->session->getSession()->destroy();
        }
        $returnUrl = $this->getRequestedReturnUrl();
        if ($this->session->isLoggedIn()) {
            $targetPath = $this->resolveDefaultRedirectTarget();
            w_auth_log('login_index_already_logged_in', '已登录，重定向后台', ['target_path' => $targetPath, 'return_url' => $returnUrl, 'user_id' => $this->session->getUserId(), 'session' => $this->getSessionDataForLog()]);
            $this->redirectReferer(null, $returnUrl);
            $this->redirect($this->getBackendUrlSameOrigin($targetPath));
        }
        //$this->session->delete('backend_disable_login');
        $this->assign('post_url', $this->getBackendUrlSameOrigin('admin/login/post'));
        if ($returnUrl !== '') {
            $this->session->set('backend_login_referer', $returnUrl);
        }
        $this->assign('return_url', $returnUrl);

        // 先处理锁定 Session：DB attempt_times 已恢复时清掉锁定标志，且必须在读 Flash 之前，
        // 否则会把上一轮「已锁定」提示先赋给模板，清理无效。
        $s = $this->session;
        $backendDisable = $s->get('backend_disable_login');
        if ($backendDisable) {
            $lockedUsername = $s->get('backend_disable_login_username') ?? $this->request->getParam('username') ?? '';
            $cleared = false;
            if ($lockedUsername !== '') {
                $user = $this->adminUser->findByUsername((string)$lockedUsername) ?? BackendLoginAccount::empty();
                $uid = $user->getId();
                $attemptTimes = $user->getAttemptTimes();
                // uid=0（用户已不存在）也要清，否则过期用户名会把按钮永久卡在禁用态。
                if (!$uid || $attemptTimes <= 6) {
                    $s->delete('backend_disable_login');
                    $s->delete('backend_disable_login_username');
                    ObjectManager::getInstance(MessageManager::class)->clear();
                    $cleared = true;
                }
            } else {
                $s->delete('backend_disable_login');
                $s->delete('backend_disable_login_username');
                ObjectManager::getInstance(MessageManager::class)->clear();
                $cleared = true;
            }
            $afterClear = $s->get('backend_disable_login');
            if (!$cleared && $afterClear) {
                MessageManager::error(__('你的账户因尝试多次登录，已被锁定！请联系其他管理员开通。'));
            }
        }
        // 模板只认这里算完的锁定结果：以数据库失败次数为准，
        // 避免过期会话标记把按钮永久卡在禁用态（曾出现「灰但无提示」）。
        $lockedName = (string)$s->get('backend_disable_login_username');
        $lockedAttempts = 0;
        if ($lockedName !== '') {
            $lockedUser = $this->adminUser->findByUsername($lockedName);
            $lockedAttempts = $lockedUser ? (int)$lockedUser->getAttemptTimes() : 0;
        }
        $this->assign('locked', (bool)$s->get('backend_disable_login') && $lockedAttempts > 6);

        // 无权限重定向原因：仅当次请求通过 GET 传入，显示一次即不再保留，刷新后不显示
        $noAccessReason = $this->request->getParam('no_access_reason');
        if ($noAccessReason !== null && $noAccessReason !== '') {
            w_auth_log('login_index_no_access_display', '登录页展示无权限原因', ['reason' => $noAccessReason, 'session' => $this->getSessionDataForLog()]);
            [$title, $msg] = $this->getNoAccessMessageByReason((string) $noAccessReason);
            $this->assign(
                'no_access_message',
                \Weline\Framework\Manager\MessageManager::htmlToPlainText(
                    \Weline\Framework\Manager\MessageManager::process_message($msg, $title, 'warning')
                )
            );
        } else {
            $this->assign('no_access_message', '');
        }
        // Flash 消息在登录页以纯文本展示（自绘 w-alert），需去掉关闭按钮等 HTML 壳
        $this->assign(
            'login_flash_message',
            \Weline\Framework\Manager\MessageManager::htmlToPlainText((string) $this->messageManager)
        );
        # 检测验证码：以数据库失败次数为准（>2 才需要），避免过期会话标志让验证码永久显示。
        $needCaptcha = false;
        if ($this->session->get(self::SESSION_KEY_NEED_BACKEND_VERIFICATION_CODE)) {
            $candidateName = (string)($this->request->getParam('username') ?? $this->session->get('backend_disable_login_username') ?? '');
            $candidateAttempts = 0;
            if ($candidateName !== '') {
                $candidate = $this->adminUser->findByUsername($candidateName);
                $candidateAttempts = $candidate ? (int)$candidate->getAttemptTimes() : 0;
            }
            $needCaptcha = $candidateAttempts > 2;
            if (!$needCaptcha) {
                $this->session->delete(self::SESSION_KEY_NEED_BACKEND_VERIFICATION_CODE);
            }
        }
        if ($needCaptcha) {
            $this->session->delete(self::SESSION_KEY_BACKEND_VERIFICATION_CODE);
            $this->assign('need_backend_verification_code', true);
            // 使用连字符小写路径以与白名单精确匹配，并兼容路由规则
            $this->assign('backend_verification_code_url', $this->getBackendUrlSameOrigin('admin/login/verification-code'));
        }
        # 登录页：Logo/背景用后台配置；站名/简介优先当前请求 Website（避免全局 Backend site_name 被默认站汉服种子盖住其它站）
        $backendConfig = ObjectManager::getInstance(BackendConfigStore::class);
        $backendConfigs = $backendConfig->getConfigs('Weline_Backend');
        $logoDark = (string)($backendConfigs['logo_dark'] ?? '');
        $logoLight = (string)($backendConfigs['logo_light'] ?? '');
        $this->assign('login_logo_dark', $this->resolveLoginLogoUrl($logoDark));
        $this->assign('login_logo_light', $this->resolveLoginLogoUrl($logoLight));
        $siteIdentity = $this->resolveLoginSiteIdentity($backendConfigs);
        $this->assign('login_site_name', $siteIdentity['name']);
        $this->assign('login_site_description', $siteIdentity['description']);
        $loginBg = trim((string)($backendConfigs['login_bg'] ?? ''));
        if ($loginBg !== '') {
            foreach (['/pub/media/', 'pub/media/', '/media/'] as $prefix) {
                if (str_starts_with($loginBg, $prefix)) {
                    $loginBg = ltrim(substr($loginBg, strlen($prefix)), '/');
                    break;
                }
            }
            $loginBg = ltrim($loginBg, '/');
        }
        $loginBgUrl = $loginBg !== ''
            ? '/pub/media/' . $loginBg
            : \Weline\Framework\View\PublicStaticUrl::fromDevWebPath(self::DEFAULT_LOGIN_BG_PATH);
        $this->assign('login_bg_url', $loginBgUrl);
        $storefrontUrl = '';
        $storefrontProvider = ObjectManager::getInstance(RuntimeProviderResolver::class)
            ->resolve(CurrentWebsiteStorefrontUrlProviderInterface::class);
        if ($storefrontProvider instanceof CurrentWebsiteStorefrontUrlProviderInterface) {
            $storefrontUrl = trim($storefrontProvider->resolve($this->request));
        }
        $this->assign('storefront_url', $storefrontUrl);
        // 登录页本身就是一个独立完整模板，不依赖通用布局包装。
        // 在 WLS 下直接返回 detached HTML Response，避免控制器 fetch 事件链
        // 或后续结果归一化把登录页 body 吞成空响应。
        return Response::html($this->template('Weline_Admin::templates/Login/index.phtml'));
    }

    /**
     * 根据 no_access_reason 参数返回 [title, message]，与 NoAccessRedirectBefore 中 reason 一致。
     */
    private function getNoAccessMessageByReason(string $reason): array
    {
        switch ($reason) {
            case 'not_logged_in':
                return [__('未登录'), __('访问后台需要先登录。')];
            case 'user_not_found':
                return [__('账户异常'), __('该账户不存在或已被删除，请使用有效账户重新登录。')];
            case 'no_role':
                return [__('无权限'), __('用户没有分配角色，请联系管理员。')];
            case 'no_any_permission':
                return [__('无权限'), __('您没有任何后台权限，请联系管理员。')];
            case 'no_permission_for_route':
                return [__('无权限'), __('您没有访问该页面的权限，请联系管理员。')];
            case 'no_usable_permission':
                return [__('无权限'), __('当前没有可用的访问入口，请重新登录或联系管理员。')];
            default:
                return [__('无权限'), __('您没有访问该页面的权限，请先登录或联系管理员。')];
        }
    }

    public function postPost(): void
    {
        $returnUrl = $this->getRequestedReturnUrl();
        # 已经登录直接进入后台
        if ($this->session->isLoggedIn()) {
            w_auth_log('login_post_already_logged_in', 'POST 时已登录，直接重定向后台', ['user_id' => $this->session->getUserId(), 'session' => $this->getSessionDataForLog()]);
            $this->redirectReferer(null, $returnUrl);
            $this->redirect($this->getBackendUrlSameOrigin('admin'));
        }
        if (!$this->verifyLoginCaptcha()) {
            $this->messageManager->addError(__('人机验证失败或已过期，请重试'));
            $this->redirect($this->getLoginUrlWithReturnUrl($returnUrl));
            return;
        }
        # 验证 form 表单
        // if (empty($this->request->getParam('form_key')) || ($this->session->get('form_key') !== $this->request->getParam('form_key'))) {
        //     MessageManager::error(__('异常的登录操作！'));
        //     $this->redirect($this->_url->getBackendUrl('/admin/login'));
        //     return;
        // }

        $adminUsernameUser = $this->helper->getRequestBackendUser();
        if (!$adminUsernameUser->getId() or $adminUsernameUser->getIsDeleted()) {
            w_auth_log('login_post_user_not_found', '账户不存在或已删除', ['username' => $this->request->getParam('username'), 'session' => $this->getSessionDataForLog()]);
            MessageManager::error(__('账户不存在！'));
            $this->redirect($this->getLoginUrlWithReturnUrl($returnUrl));
            return;
        }
        if (!$adminUsernameUser->getIsEnabled()) {
            w_auth_log('login_post_disabled', '账户被禁用', ['user_id' => $adminUsernameUser->getId(), 'username' => $adminUsernameUser->getUsername(), 'session' => $this->getSessionDataForLog()]);
            MessageManager::error(__('账户被禁用！'));
            $this->redirect($this->getLoginUrlWithReturnUrl($returnUrl));
            return;
        }
        if ($adminUsernameUser->getAttemptTimes() > 6) {
            w_auth_log('login_post_locked', '尝试次数超限，账户锁定', ['user_id' => $adminUsernameUser->getId(), 'username' => $adminUsernameUser->getUsername(), 'attempt_times' => $adminUsernameUser->getAttemptTimes(), 'session' => $this->getSessionDataForLog()]);
            $this->adminUser->recordAttemptContext(
                $adminUsernameUser->getId(),
                (string)$this->session->getId(),
                $this->request->clientIP(),
            );
            $s = $this->session;
            $s->set('backend_disable_login', true);
            $s->set('backend_disable_login_username', $adminUsernameUser->getUsername());
            if ($adminUsernameUser->getAttemptTimes() > 60) {
                # FIXME 将IP封死，为了不占用服务器资源，将封锁过程提前到框架入口处，此处只作为拉入黑名单处理【设置为Security框架函数处理】
                $this->noRouter();
            }
            $this->redirect($this->getLoginUrlWithReturnUrl($returnUrl));
            return;
        } else {
            $this->session->set('backend_disable_login', false);
        }
        # 自增尝试登录次数
        try {
            $adminUsernameUser = $this->adminUser->incrementAttemptTimes($adminUsernameUser->getId());
        } catch (\Exception $exception) {
            $this->adminUser->recordAttemptContext(
                $adminUsernameUser->getId(),
                (string)$this->session->getId(),
                $this->request->clientIP(),
            );
            MessageManager::error(__('登录异常！'));
            $this->redirect($this->getLoginUrlWithReturnUrl($returnUrl));
            return;
        }
        # 如果大于2次的尝试登录 验证客户提供的验证码
        $verificationCodeState = $this->backendVerificationCodeGate->evaluate(
            $adminUsernameUser->getAttemptTimes(),
            $this->expectedVerificationCode(),
            $this->request->getParam('code')
        );
        if ($verificationCodeState['should_display_captcha']) {
            $this->session->set(self::SESSION_KEY_NEED_BACKEND_VERIFICATION_CODE, 1);
        }
        # 验证验证码
        if ($verificationCodeState['should_block']) {
            if ($verificationCodeState['error_message'] !== null) {
                w_auth_log('login_post_captcha_error', '验证码错误', ['user_id' => $adminUsernameUser->getId(), 'username' => $adminUsernameUser->getUsername(), 'session' => $this->getSessionDataForLog()]);
                MessageManager::error(__($verificationCodeState['error_message']));
            }
            $this->adminUser->recordAttemptContext(
                $adminUsernameUser->getId(),
                (string)$this->session->getId(),
                $this->request->clientIP(),
            );
            $this->redirect($this->getLoginUrlWithReturnUrl($returnUrl));
            return;
        }
        # 尝试登录
        $password = $this->request->getParam('password');
        $passwordVerifyResult = $this->adminUser->verifyPassword(
            $adminUsernameUser->getId(),
            (string)$password,
        );
        if ($passwordVerifyResult) {
            if ($this->dispatchPasswordVerifiedLoginExtension($adminUsernameUser, $returnUrl)) {
                return;
            }
            # SESSION登录用户
            try {
                // 确保session已启动
                $currentSessionId = $this->session->getId();
                if (empty($currentSessionId)) {
                    $this->session->start('');
                }
                // 调用login方法（只传入一个参数）
                $this->adminUser->installSessionIdentity($this->session, $adminUsernameUser);
                // 检查用户是否有角色，如果没有角色，显示友好提示并退出登录（user_id=1 视为超管，无角色记录也允许登录）
                $hasRole = $adminUsernameUser->getRoleId() > 0;
                $isSuperAdminById = (int) $adminUsernameUser->getId() === 1;
                if (!$hasRole && !$isSuperAdminById) {
                    w_auth_log('login_post_no_role', '账户未分配角色，拒绝登录', ['user_id' => $adminUsernameUser->getId(), 'username' => $adminUsernameUser->getUsername(), 'session' => $this->getSessionDataForLog()]);
                    $this->session->logout();
                    MessageManager::error(__('您的账户尚未分配角色，无法登录后台。请联系系统管理员为您分配角色。'));
                    $this->redirect($this->getLoginUrlWithReturnUrl($returnUrl));
                    return;
                }
                // 写入 ACL 上下文到 Session，路由校验时直接读 Session 免去每次请求 2 次 DB
                $aclRoleId = $hasRole ? $adminUsernameUser->getRoleId() : ($isSuperAdminById ? 1 : 0);
                $this->session->getSession()->set('backend_acl_role_id', $aclRoleId);
                $this->session->getSession()->set('backend_acl_is_enabled', $adminUsernameUser->getIsEnabled() ? 1 : 0);
                w_auth_log('login_post_success', '登录成功，写入 Session ACL 上下文', ['user_id' => $adminUsernameUser->getId(), 'username' => $adminUsernameUser->getUsername(), 'acl_role_id' => $aclRoleId, 'session' => $this->getSessionDataForLog()]);
            } catch (\Exception $e) {
                w_auth_log('login_post_exception', '登录过程异常', ['user_id' => $adminUsernameUser->getId(), 'message' => $e->getMessage(), 'session' => $this->getSessionDataForLog()]);
                throw $e;
            }
            # 重置 尝试登录次数
            $adminUsernameUser = $this->adminUser->completeLogin(
                $adminUsernameUser->getId(),
                (string)$this->session->getId(),
                $this->request->clientIP(),
            );
            # 登录成功后清理验证码相关的session数据
            $this->clearBackendVerificationCodeState();
            $this->syncSandboxCookie($adminUsernameUser->isSandboxAccount());
            try {
                ObjectManager::getInstance(BackendRememberLoginService::class)->configureRememberedLogin(
                    $adminUsernameUser,
                    (bool)$this->request->getParam('remember'),
                    $this->session,
                );
            } catch (\Throwable) {
                w_auth_log('login_post_device_service_failed', '设备认证服务不可用，拒绝完成后台登录', [
                    'user_id' => $adminUsernameUser->getId(),
                ]);
                MessageManager::error(__('认证设备服务暂时不可用，请稍后重试。'));
                $this->redirect($this->getLoginUrlWithReturnUrl($returnUrl));
                return;
            }
        } else {
            w_auth_log('login_post_password_fail', '密码验证失败', ['user_id' => $adminUsernameUser->getId(), 'username' => $adminUsernameUser->getUsername(), 'session' => $this->getSessionDataForLog()]);
            $this->adminUser->recordAttemptContext(
                $adminUsernameUser->getId(),
                (string)$this->session->getId(),
                $this->request->clientIP(),
            );
            MessageManager::error(__('登录凭据错误！'));
            // 用户未登录，无需 logout；logout 会 destroy session 导致 MessageManager 的错误信息丢失
            $this->redirect($this->getLoginUrlWithReturnUrl($returnUrl));
            return;
        }
        // 登录成功后、302 前必须落库并按统一 Session 策略重新签发 Cookie。
        $this->persistBackendLoginSessionCookie();
        // 优先跳回上次访问的地址，找不到才跳转 admin
        $this->redirectReferer($adminUsernameUser, $returnUrl);

        $targetPath = $this->resolveDefaultRedirectTarget($adminUsernameUser);
        w_auth_log('login_post_redirect', '登录成功，即将 302 重定向', ['user_id' => $adminUsernameUser->getId(), 'target_path' => $targetPath, 'session' => $this->getSessionDataForLog()]);
        // 跳转后台入口（使用当前请求同源 URL，确保 Cookie 能带上，避免跨 host 丢失 Session）
        $this->redirect($this->getBackendUrlSameOrigin($targetPath));
    }

    /** 当前会话里应匹配的验证码（兼容旧的纯字符串存储格式）。 */
    private function expectedVerificationCode(): string
    {
        $stored = $this->session->get(self::SESSION_KEY_BACKEND_VERIFICATION_CODE);

        return \is_array($stored) ? (string)($stored['code'] ?? '') : (string)$stored;
    }

    private function verifyLoginCaptcha(): bool
    {
        if (
            !$this->captchaManager instanceof CaptchaManagerInterface
            && !RegistryModulePresence::isActivePresent('Weline_Captcha')
        ) {
            return true;
        }

        try {
            $this->captchaManager ??= ObjectManager::getInstance(CaptchaManagerInterface::class);
        } catch (\Throwable) {
            // 统一人机验证后端不可用：退回旧验证码门（attempt-gated），不静默阻断登录。
            return true;
        }

        try {
            $submission = $this->request->getParams();
            if (!\is_array($submission)) {
                $submission = [];
            }
            // Full Admin login still uses attempt-gated BackendVerificationCodeGate
            // (field: code). Unified CaptchaManager must only run when a challenge
            // was actually rendered into the form; otherwise missing tokens look
            // like "人机验证失败" while the page shows no captcha UI.
            if (!$this->submissionHasUnifiedCaptchaChallenge($submission)) {
                return true;
            }

            return $this->captchaManager->verifySubmission(
                $submission,
                'admin.login',
                $this->requestHostname(),
                $this->request->clientIP(),
            );
        } catch (\Throwable $throwable) {
            \w_log_error(
                'Backend login captcha verification failed: ' . $throwable->getMessage(),
                ['intent' => 'admin.login'],
                'captcha'
            );
            return false;
        }
    }

    /**
     * @param array<string, mixed> $submission
     */
    private function submissionHasUnifiedCaptchaChallenge(array $submission): bool
    {
        $provider = \strtolower(\trim((string)($submission['captcha_provider'] ?? '')));
        $token = \trim((string)($submission['captcha_token'] ?? ''));
        $response = \trim((string)($submission['captcha_response'] ?? ''));

        return $provider !== '' || $token !== '' || $response !== '';
    }

    private function requestHostname(): string
    {
        $host = \trim((string)(
            $this->request->getServer('HTTP_HOST')
            ?: $this->request->getServer('SERVER_NAME')
            ?: ''
        ));
        $hostname = $host === '' ? '' : \parse_url('http://' . \ltrim($host, '/'), PHP_URL_HOST);

        return \is_string($hostname) ? \strtolower(\rtrim($hostname, '.')) : '';
    }

    /**
     * 优先跳回上次访问的地址（须验证当前用户对该路由有权限）。
     *
     * @param BackendLoginAccount|null $user 已登录用户，null 时从 session 加载
     */
    private function redirectReferer(?BackendLoginAccount $user = null, string $returnUrl = ''): void
    {
        $user ??= $this->loadCurrentBackendUser();
        if ($user) {
            $targetUrl = $this->getReturnUrlService()->resolveForUser($user, $returnUrl);
            if ($targetUrl !== null) {
                $this->redirect($targetUrl);
                return;
            }
        }

        $candidates = [
            Url::removeExtraDoubleSlashes((string)$this->session->get('backend_login_referer')),
            Url::removeExtraDoubleSlashes((string)$this->session->get('referer')),
        ];
        foreach ($candidates as $refererUrl) {
            if (!$refererUrl || $this->request->getUrlPath($refererUrl) === $this->request->getUrlPath()) {
                continue;
            }
            if (!Url::is_same_site($refererUrl)) {
                continue;
            }
            $parsed = \Weline\Framework\Http\Url::parser($refererUrl);
            $refererRoutePath = trim($parsed['uri'] ?? '', '/');
            if (!$refererRoutePath || !MenuUrlValidator::isValidLoginRedirectTarget($refererRoutePath)) {
                $this->session->delete('backend_login_referer');
                $this->session->delete('referer');
                continue;
            }
            // 必须验证当前用户对该路由有权限，否则跳转后会再次提示“无权操作”
            if (!$user || !$this->userHasRoutePermission($user, $refererRoutePath)) {
                $this->session->delete('backend_login_referer');
                $this->session->delete('referer');
                continue;
            }
            $this->session->delete('backend_login_referer');
            $this->session->delete('referer');
            $this->redirect($this->ensureSameOrigin($refererUrl));
            return;
        }
    }

    private function loadCurrentBackendUser(): ?BackendLoginAccount
    {
        $userId = $this->session->getUserId();
        if (!$userId) {
            return null;
        }
        return $this->adminUser->find((int)$userId);
    }

    /**
     * 开发模式下 auth 日志用：获取当前 Session 全部键值，便于排查登录/权限问题。
     */
    private function getSessionDataForLog(): array
    {
        if (!\defined('DEV') || !DEV) {
            return [];
        }
        try {
            $raw = $this->session->getSession();
            $all = \method_exists($raw, 'getData') ? $raw->getData('') : (\method_exists($raw, 'all') ? $raw->all() : []);
            return \is_array($all) ? $all : [];
        } catch (\Throwable $e) {
            return ['_error' => $e->getMessage()];
        }
    }

    private function userHasRoutePermission(BackendLoginAccount $user, string $routePath): bool
    {
        if ($user->getRoleId() <= 0) {
            return (int)$user->getId() === 1; // 超管无角色也放行
        }
        return $this->getMenuService()->findMenuNodeByRoute($user->getRoleId(), $routePath) !== null;
    }

    /**
     * 获取默认跳转目标：优先使用角色第一个可访问菜单，否则 admin。
     */
    private function resolveDefaultRedirectTarget(?BackendLoginAccount $user = null): string
    {
        $user ??= $this->loadCurrentBackendUser();
        if ($user) {
            if ($user->getRoleId() > 0) {
                $defaultRoute = $this->getMenuService()->getDefaultEntryRoute($user->getRoleId());
                if ($defaultRoute !== null && $defaultRoute !== '') {
                    return $defaultRoute;
                }
            }
        }
        return 'admin';
    }

    private function getMenuService(): MenuReaderInterface
    {
        if ($this->menuService === null) {
            $this->menuService = ObjectManager::getInstance(MenuReaderInterface::class);
        }

        return $this->menuService;
    }

    /**
     * 使用当前请求的 scheme+host 及后台路由前缀生成后台 URL，保证含 admin_xxx 前缀且同源。
     */
    private function getBackendUrlSameOrigin(string $path): string
    {
        $pathPart = $this->getBackendPathWithPrefix($path);
        $scheme = $this->request->isSecure() ? 'https' : 'http';
        $host = $this->request->getServer('HTTP_HOST') ?: $this->request->getServer('SERVER_NAME') ?: 'localhost';
        return $scheme . '://' . $host . $pathPart;
    }

    /**
     * 获取带后台路由前缀的路径，避免重定向丢失后端 key。
     */
    private function getBackendPathWithPrefix(string $path): string
    {
        $backendPrefix = \Weline\Framework\App\Env::getAreaRoutePrefix('backend');
        $areaRoute = $this->request->getServer('WELINE_AREA_ROUTE') ?? '';
        if ($areaRoute !== '' && $backendPrefix !== null && $backendPrefix !== ''
            && (str_starts_with($areaRoute, $backendPrefix . '/') || $areaRoute === $backendPrefix)) {
            return '/' . \trim($areaRoute, '/') . '/' . \ltrim($path, '/');
        }
        if ($backendPrefix !== null && $backendPrefix !== '') {
            return '/' . \trim($backendPrefix, '/') . '/' . \ltrim($path, '/');
        }
        return $this->_url->getBackendUrlPath($path);
    }

    /**
     * 将 URL 规范为当前请求同源（保留 path+query，替换 scheme+host），path 已含后台前缀则不再改写。
     */
    private function ensureSameOrigin(string $url): string
    {
        $parsed = \parse_url($url);
        $path = $this->normalizeBackendPathForSameOrigin((string)($parsed['path'] ?? '/'));
        $query = isset($parsed['query']) && $parsed['query'] !== '' ? '?' . $parsed['query'] : '';
        $scheme = $this->request->isSecure() ? 'https' : 'http';
        $host = $this->request->getServer('HTTP_HOST') ?: $this->request->getServer('SERVER_NAME') ?: 'localhost';
        return $scheme . '://' . $host . $path . $query;
    }

    private function getRequestedReturnUrl(): string
    {
        $returnUrl = $this->request->getParam('return_url');
        if (!is_string($returnUrl) || trim($returnUrl) === '') {
            return '';
        }

        return $this->getReturnUrlService()->normalizeCandidateUrl($returnUrl) ?? '';
    }

    private function getLoginUrlWithReturnUrl(string $returnUrl): string
    {
        $loginUrl = $this->getBackendUrlSameOrigin('admin/login');
        if ($returnUrl === '') {
            return $loginUrl;
        }

        return $loginUrl
            . (str_contains($loginUrl, '?') ? '&' : '?')
            . http_build_query(['return_url' => $returnUrl], '', '&', PHP_QUERY_RFC3986);
    }

    private function getReturnUrlService(): BackendLoginReturnUrlService
    {
        if (!$this->returnUrlService instanceof BackendLoginReturnUrlService) {
            $this->returnUrlService = ObjectManager::getInstance(BackendLoginReturnUrlService::class);
        }

        return $this->returnUrlService;
    }

    private function normalizeBackendPathForSameOrigin(string $path): string
    {
        $path = '/' . \trim($path, '/');
        $segments = \explode('/', \trim($path, '/'));
        $firstSegment = (string)($segments[0] ?? '');
        $backendPrefix = \trim((string)(\Weline\Framework\App\Env::getAreaRoutePrefix('backend') ?? ''), '/');

        if ($backendPrefix !== ''
            && isset($segments[0], $segments[1], $segments[2], $segments[3])
            && \strcasecmp((string)$segments[0], $backendPrefix) === 0
            && $this->isCurrencySegment($segments[1])
            && $this->isLocaleSegment($segments[2])
        ) {
            \array_splice($segments, 1, 2);
            return '/' . \implode('/', $segments);
        }

        if (isset($segments[1], $segments[2], $segments[3])
            && $firstSegment !== ''
            && $this->isCurrencySegment($segments[1])
            && $this->isLocaleSegment($segments[2])
            && $segments[3] === $firstSegment
        ) {
            \array_splice($segments, 3, 1);
            return '/' . \implode('/', $segments);
        }

        return $path;
    }

    private function isCurrencySegment(string $segment): bool
    {
        return State::isAllowedCurrencyCode($segment);
    }

    private function isLocaleSegment(string $segment): bool
    {
        return (bool)\preg_match('/^[a-z]{2}(?:[_-][A-Za-z0-9]{2,8}){1,3}$/', $segment);
    }

    public function logout(): void
    {
        // 在退出登录前，保存当前页面URL（如果是菜单链接）
        // 优先从 session 的 referer 获取，如果没有则从 HTTP_REFERER 头获取
        $currentUrl = '';
        
        // 1. 优先从 session 的 referer 获取
        $referer = $this->session->get('referer');
        if ($referer) {
            $referer = Url::removeExtraDoubleSlashes($referer);
            if ($referer && Url::is_same_site($referer)) {
                $currentUrl = $referer;
            }
        }
        
        // 2. 如果 session 中没有，尝试从 HTTP_REFERER 头获取
        if (!$currentUrl) {
            $httpReferer = $this->request->getReferer();
            if ($httpReferer && Url::is_same_site($httpReferer)) {
                $currentUrl = Url::removeExtraDoubleSlashes($httpReferer);
            }
        }
        
        // 验证URL是否可以作为登录后跳转的有效目标，若是则写入 session（logout 只清除认证相关 key，此项会保留）
        if ($currentUrl) {
            $parsed = \Weline\Framework\Http\Url::parser($currentUrl);
            $routePath = trim($parsed['uri'] ?? '', '/');
            if ($routePath && MenuUrlValidator::isValidLoginRedirectTarget($routePath)) {
                $this->session->set('backend_login_referer', $currentUrl);
            }
        }
        
        $userId = $this->session->getUserId();
        w_auth_log('logout', '用户退出登录', ['user_id' => $userId, 'session' => $this->getSessionDataForLog()]);
        $this->session->logout();
        $this->session->getSession()->delete('backend_acl_role_id');
        $this->session->getSession()->delete('backend_acl_is_enabled');
        ObjectManager::getInstance(BackendRememberLoginService::class)
            ->clearAfterLogout((int)($userId ?? 0));
        Cookie::set('w_sandbox', '', -1, ['path' => '/']);
        Cookie::set('w_sandbox', '', -1, ['path' => '/' . $this->request->getAreaRouter()]);
        $this->session->delete('remember_expire_time');
        $this->clearBackendVerificationCodeState();
        $this->session->getSession()->destroy();
        $this->redirect($this->getBackendUrlSameOrigin('admin/login'));
    }

    private function syncSandboxCookie(bool $enabled): void
    {
        $lifetime = $enabled ? 0 : -1;
        Cookie::set('w_sandbox', $enabled ? '1' : '', $lifetime, ['path' => '/']);
        Cookie::set('w_sandbox', $enabled ? '1' : '', $lifetime, ['path' => '/' . $this->request->getAreaRouter()]);
    }

    /**
     * @DESC          # 获取验证码
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/11/9 23:54
     * 参数区：
     * @return never 通过 send() 抛出 ResponseTerminateException，由 Runtime 发送
     */
    public function verificationCode()
    {
        if (
            !$this->backendVerificationCodeGate->canAccessCaptcha(
                (bool)$this->session->get(self::SESSION_KEY_NEED_BACKEND_VERIFICATION_CODE)
            )
        ) {
            $this->request->getResponse()->noRouter(DEV ? 403 : 404);
        }
        $imageWidth = 196;
        $imageHeight = 64;
        $image = imagecreatetruecolor($imageWidth, $imageHeight);
        # --2 设置验证码颜色 imagecolorallocate(int im, int red, int green, int blue);
        $bgcolor = imagecolorallocate($image, 248, 250, 252);
        # --3 区域填充 int imagefill(int im, int x, int y, int col) (x,y) 所在的区域着色,col 表示欲涂上的颜色
        imagefill($image, 0, 0, $bgcolor);
        # --4 设置变量
        # 同一张验证码图片（同一 ?t）重复请求必须复用同一个验证码：
        # 否则浏览器多取一次图片就覆盖 session，用户看到的永远是旧图，怎么输都不对。
        $requestedT = (string)$this->request->getParam('t', '');
        $stored = $this->session->get(self::SESSION_KEY_BACKEND_VERIFICATION_CODE);
        $storedCode = \is_array($stored) ? (string)($stored['code'] ?? '') : (string)$stored;
        $storedT = \is_array($stored) ? (string)($stored['t'] ?? '') : '';
        if ($storedCode !== '' && $requestedT !== '' && $storedT === $requestedT) {
            $captcha_code = $storedCode;
        } else {
            # --5 生成随机字符，排除易混淆字符
            $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
            $captcha_code = '';
            for ($i = 0; $i < 6; $i++) {
                $captcha_code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        }
        $this->session->set(self::SESSION_KEY_BACKEND_VERIFICATION_CODE, ['code' => $captcha_code, 't' => $requestedT]);
        # --5b 绘制字符（复用与新建同一绘制路径）
        for ($i = 0; $i < 6; $i++) {
            $fontcontent = $captcha_code[$i] ?? '';
            if ($fontcontent === '') {
                continue;
            }
            # --5-2 设置字体颜色，随机颜色
            $fontcolor = imagecolorallocate($image, random_int(20, 95), random_int(35, 115), random_int(55, 135));
            # --5-5 设置坐标
            $x = 8 + ($i * 31) + random_int(-3, 3);
            $y = 20 + random_int(-7, 7);
            imagechar($image, 5, $x, $y, $fontcontent, $fontcolor);
        }

        # --6 增加干扰元素，设置雪花点
        for ($i = 0; $i < 520; $i++) {
            # --6-1 设置点的颜色，50-200颜色比数字浅，不干扰阅读
            $pointcolor = imagecolorallocate($image, random_int(165, 225), random_int(175, 230), random_int(185, 235));
            # --6-2 imagesetpixel — 画一个单一像素
            imagesetpixel($image, random_int(1, $imageWidth - 2), random_int(1, $imageHeight - 2), $pointcolor);
        }
        # --7 增加干扰元素，设置横线
        for ($i = 0; $i < 7; $i++) {
            # --7-1 设置线的颜色
            $linecolor = imagecolorallocate($image, random_int(125, 195), random_int(140, 205), random_int(155, 215));
            # --7-2 设置线，两点一线
            imageline($image, random_int(0, $imageWidth), random_int(0, $imageHeight), random_int(0, $imageWidth), random_int(0, $imageHeight), $linecolor);
        }
        for ($i = 0; $i < 4; $i++) {
            $arcColor = imagecolorallocate($image, random_int(145, 205), random_int(155, 215), random_int(170, 225));
            imagearc($image, random_int(0, $imageWidth), random_int(0, $imageHeight), random_int(50, 130), random_int(24, 70), random_int(0, 180), random_int(200, 360), $arcColor);
        }

        # --8 通过 Response 输出并发送，兼容 FPM/WLS，由 Runtime 统一处理
        FiberOutputBuffer::beginCapture();
        try {
            $pngGenerated = imagepng($image);
            $png = FiberOutputBuffer::endCapture();
        } catch (\Throwable $e) {
            FiberOutputBuffer::discardCapture();
            imagedestroy($image);
            throw $e;
        }
        imagedestroy($image);

        if (!$pngGenerated || !is_string($png) || $png === '') {
            $response = $this->request->getResponse();
            $response->setHeader('Content-Type', 'text/plain; charset=UTF-8');
            $response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $response->setBody((string)__('验证码生成失败，请刷新重试。'));
            $response->send();
            return;
        }

        // Persistent: never while-drain Fiber installed handler; FPM may clear stray layers.
        if (Runtime::isPersistent()) {
            if (FiberOutputBuffer::hasActiveCapture()) {
                FiberOutputBuffer::resetCurrent();
            }
        } else {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
        }

        $response = $this->request->getResponse();
        $response->setHeader('Content-Type', 'image/png');
        $response->setHeader('X-Content-Type-Options', 'nosniff');
        $response->setHeader('Content-Disposition', 'inline; filename="captcha.png"');
        $response->setHeader('Content-Length', (string)strlen($png));
        $response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $response->setHeader('Pragma', 'no-cache');
        $response->setHeader('Expires', '0');
        $response->setBody($png);
        $response->send();
    }

    /**
     * 派发密码校验通过事件，由集成模块（如 WeShop GoogleAuth）接管 WebAuth/2FA。
     *
     * @return bool 已处理并完成响应（含重定向）时返回 true
     */
    private function dispatchPasswordVerifiedLoginExtension(BackendLoginAccount $adminUsernameUser, string $returnUrl = ''): bool
    {
        $loginEventData = new DataObject([
            'user' => $adminUsernameUser,
            'auth_method' => 'password',
            'remember' => (bool) $this->request->getParam('remember'),
            'redirect_url' => $returnUrl,
            'handled' => false,
            'result' => null,
            'error' => null,
        ]);

        /** @var EventsManager $eventManager */
        $eventManager = ObjectManager::getInstance(EventsManager::class);
        $eventManager->dispatch('Weline_Admin_Login::password_verified', $loginEventData);

        if (!$loginEventData->getData('handled')) {
            return false;
        }

        $error = $loginEventData->getData('error');
        if ($error instanceof \Throwable) {
            w_auth_log('login_post_exception', '后台扩展登录流程失败', [
                'user_id' => $adminUsernameUser->getId(),
                'message' => $error->getMessage(),
                'session' => $this->getSessionDataForLog(),
            ]);
            MessageManager::error($error->getMessage());
            $this->redirect($this->getLoginUrlWithReturnUrl($returnUrl));
            return true;
        }

        $result = $loginEventData->getData('result');
        if (!is_array($result)) {
            return false;
        }

        if (($result['status'] ?? '') === 'challenge_required') {
            $challengeToken = (string) ($result['challenge_token'] ?? '');
            w_auth_log('login_post_challenge_required', '后台登录需完成两步验证', [
                'user_id' => $adminUsernameUser->getId(),
                'challenge_token' => $challengeToken,
                'session' => $this->getSessionDataForLog(),
            ]);
            $this->getMessageManager()->addWarning(__('请完成两步验证以完成登录。'));
            $this->redirect($this->_url->getFrontendUrl('weshop/frontend/auth/backend-challenge', [
                'challenge_token' => $challengeToken,
            ]));
            return true;
        }

        if (($result['status'] ?? '') !== 'authenticated') {
            return false;
        }

        $redirectUrl = (string) ($result['redirect_url'] ?? '');
        if ($redirectUrl === '') {
            $redirectUrl = $this->getReturnUrlService()->resolveForUser($adminUsernameUser, $returnUrl)
                ?? $this->getBackendUrlSameOrigin($this->resolveDefaultRedirectTarget($adminUsernameUser));
        }
        w_auth_log('login_post_redirect', '后台扩展登录成功并重定向', [
            'user_id' => $adminUsernameUser->getId(),
            'target_url' => $redirectUrl,
            'session' => $this->getSessionDataForLog(),
        ]);
        // Extension-authenticated logins bypass the normal postPost tail, so persist the Session before redirecting.
        $this->persistBackendLoginSessionCookie();
        $this->redirect($redirectUrl);
        return true;
    }

    private function persistBackendLoginSessionCookie(): void
    {
        $rawSession = $this->session->getSession();
        $rawSession->save();
        if ($rawSession instanceof Session) {
            $rawSession->getStrategy()->writeClose();
        }
        Session::flushRequestSessions();

        $sid = $this->session->getId();
        if ($sid === '') {
            return;
        }

        if ($rawSession instanceof Session) {
            $rawSession->getStrategy()->setCookie($sid, 86400 * 30);
            return;
        }

        // 兼容自定义 SessionInterface；框架标准 Session 始终走上面的统一策略。
        $secure = $this->request->isSecure();
        HeaderCollector::getInstance()->setCookie(
            \Weline\Framework\Session\SessionCookieNameResolver::resolve(),
            $sid,
            \time() + 86400 * 30,
            '/',
            '',
            $secure,
            true,
            \Weline\Framework\Session\SessionCookieNameResolver::resolveSameSite($secure)
        );
    }

    private function clearBackendVerificationCodeState(): void
    {
        $this->session->delete(self::SESSION_KEY_NEED_BACKEND_VERIFICATION_CODE);
        $this->session->delete(self::SESSION_KEY_BACKEND_VERIFICATION_CODE);
    }

    private function resolveLoginLogoUrl(string $configuredPath): string
    {
        if ($this->shouldUseThemeLoginLogo($configuredPath)) {
            return self::DEFAULT_LOGIN_LOGO_URL;
        }

        return MediaUrl::fromPath($configuredPath, 125, 125);
    }

    private function shouldUseThemeLoginLogo(string $configuredPath): bool
    {
        $configuredPath = trim($configuredPath);
        if ($configuredPath === '') {
            return true;
        }

        return str_contains($configuredPath, 'image/backend/logo/');
    }

    /**
     * 登录标题站名：当前请求 Website 实体优先，Backend 全局 site_name 仅回退。
     * 与 CurrentWebsiteStorefrontUrlProvider 同源（WebsiteAclGrantService::currentWebsiteId）。
     *
     * @param array<string, mixed> $backendConfigs
     * @return array{name: string, description: string}
     */
    private function resolveLoginSiteIdentity(array $backendConfigs): array
    {
        $fallbackName = trim((string)($backendConfigs['site_name'] ?? ''));
        $fallbackDescription = trim((string)($backendConfigs['site_description'] ?? ''));
        $name = '';
        $description = '';

        try {
            if (\class_exists(\Weline\Websites\Service\WebsiteAclGrantService::class)
                && \class_exists(\Weline\Websites\Model\Website::class)
            ) {
                /** @var \Weline\Websites\Service\WebsiteAclGrantService $grant */
                $grant = ObjectManager::getInstance(\Weline\Websites\Service\WebsiteAclGrantService::class);
                $websiteId = $grant->currentWebsiteId();
                /** @var \Weline\Websites\Model\Website $website */
                $website = ObjectManager::getInstance(\Weline\Websites\Model\Website::class, [], false)
                    ->load($websiteId);
                $name = trim((string)$website->getName());
                $description = trim((string)$website->getDescription());
            }
        } catch (\Throwable) {
            $name = '';
            $description = '';
        }

        if ($name === '') {
            $name = $fallbackName !== '' ? $fallbackName : 'Weline';
        }
        if ($description === '') {
            $description = $fallbackDescription;
        }

        return [
            'name' => $name,
            'description' => $description,
        ];
    }
}
