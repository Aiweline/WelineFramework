<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Service\Detached\DetachedAgentBridge;
use Weline\Agent\Service\Detached\DetachedAuthorityService;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 脱壳 worker 协议入口（客户端模式）
 *
 * 路由（自动生成）：
 *   GET  /agent/api/v1/detached/manifest     签名清单（Ed25519 + 有效期）
 *   POST /agent/api/v1/detached/handshake    hello：类型校验 + 下发短期租约
 *   POST /agent/api/v1/detached/frame        单帧（{f,s,d}）→ 响应帧
 *   POST /agent/api/v1/detached/renew        在线续签
 */
class Detached extends FrontendController
{
    private function bodyParams(): array
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        return is_array($data) ? $data : [];
    }

    /** GET manifest：worker 验签 + 有效期用（验签失败/过期即拒启） */
    public function getManifest()
    {
        try {
            // 渠道前缀与 FlowRunner::detachedChannelPrefix 同源：浏览器节点守护需要
            // 与工作队列入队渠道对齐（否则 worker 认频道错位、永远 no_worker fallback）。
            $channelPrefix = trim((string)getenv('AGENT_DETACHED_CHANNEL_PREFIX'));
            if ($channelPrefix === '') {
                $prefixFile = (defined('BP') ? rtrim((string)BP, '/') . '/' : '') . 'var/detached-channel-prefix';
                $channelPrefix = is_file($prefixFile) ? trim((string)file_get_contents($prefixFile)) : '';
            }
            $signed = ObjectManager::getInstance(DetachedAuthorityService::class)->signManifest([
                'worker_id' => 'agent-detached',
                'version' => (string)($this->request->getParam('version', '1')) ?: '1',
                'issued_at' => time(),
                'expires_at' => time() + 300,
                'protocol' => '1',
                'capabilities' => ['model_lease', 'tool_rpc', 'checkpoint'],
                'channel_prefix' => $channelPrefix,
            ]);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        }
        return $this->fetchJson(['success' => true, 'data' => $signed + ['server_time' => time()]]);
    }

    /** POST handshake：hello 帧语义（也可直接传参） */
    public function postHandshake()
    {
        try {
            $data = ObjectManager::getInstance(DetachedAgentBridge::class)->handshake($this->bodyParams());
        } catch (\InvalidArgumentException $e) {
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => __('握手失败：%{1}', [$e->getMessage()])]);
        }
        return $this->fetchJson(['success' => true, 'data' => $data]);
    }

    /** POST frame：单帧往返（worker→server 帧），返回响应帧 */
    public function postFrame()
    {
        $data = $this->bodyParams();
        try {
            $response = ObjectManager::getInstance(DetachedAgentBridge::class)->handleFrame([
                'f' => (string)($data['f'] ?? ''),
                's' => (int)($data['s'] ?? 0),
                'd' => is_array($data['d'] ?? null) ? $data['d'] : [],
            ]);
        } catch (\InvalidArgumentException $e) {
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => __('帧处理失败：%{1}', [$e->getMessage()])]);
        }
        return $this->fetchJson(['success' => true, 'data' => $response]);
    }

    /** POST renew：在线续签（旧租约有效期内） */
    public function postRenew()
    {
        try {
            $data = ObjectManager::getInstance(DetachedAgentBridge::class)->renew($this->bodyParams());
        } catch (\InvalidArgumentException $e) {
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => __('续签失败：%{1}', [$e->getMessage()])]);
        }
        return $this->fetchJson(['success' => true, 'data' => $data]);
    }

    /**
     * POST gateway：worker 同源模型通道 {lease, payload}
     * 服务端验模型租约后转发到本机网关；供应商 Key 永不下发。
     */
    public function postGateway()
    {
        $data = $this->bodyParams();
        try {
            $result = ObjectManager::getInstance(DetachedAgentBridge::class)->forwardModel(
                (string)($data['lease'] ?? ''),
                is_array($data['payload'] ?? null) ? $data['payload'] : []
            );
        } catch (\InvalidArgumentException $e) {
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => __('模型调用失败：%{1}', [mb_substr($e->getMessage(), 0, 300)])]);
        }
        return $this->fetchJson(['success' => true, 'data' => $result]);
    }
}
