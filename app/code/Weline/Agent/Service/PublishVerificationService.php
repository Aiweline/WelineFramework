<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentDeliverable;
use Weline\Framework\Manager\ObjectManager;

/**
 * 发布结果真实核验服务（R275）
 *
 * 用户原话：「发布成功或者失败有问题，需要真的检测验证」。
 * 病灶：任务终态 done ≠ 产物真上线——角色可能纸面完工（没真发、发了被删、
 * 链接是臆造的）。核验链：
 *   ① 从任务结果摘要提取 http(s) 回执 URL（平台帖/视频链接）；
 *   ② 服务端真实 HTTP 探测（GET，浏览器 UA，跟随重定向，10s 超时）；
 *   ③ 判据定四态：
 *      - 2xx/3xx            → confirmed（真可访问，发布属实）
 *      - 401/403/429        → blocked（平台反爬/登录墙，探测拿不到真相——
 *                             证据不足不下定论，不冤枉也不轻信）
 *      - 404/410/5xx/超时   → failed（探测证实不可访问，纸面完工存疑）
 *      - 无 URL 可提取      → unverified（没有任何可核验证据——发布声称裸奔）
 *   核验结论独立落 publish_verify/publish_verify_note，不篡改 publish_state
 *   原值——两层语义分开：状态机讲「任务走完没有」，核验层讲「真上线没有」。
 *
 * 注意：探测对象是第三方平台（小红书/X/抖音等），不命中本机 WLS 站，
 * 不受 production_http_probe 约束（该约束保护的是自家站出口 IP）。
 */
class PublishVerificationService
{
    private const PROBE_TIMEOUT = 10;
    private const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';

    /** 从文本提取首个 http(s) URL（回执链接） */
    public function extractUrl(string $text): string
    {
        if (preg_match('#https?://[^\s<>"\')\]，。；！？]+#i', $text, $m)) {
            return rtrim($m[0], '.,;:!?)]}');
        }
        return '';
    }

    /**
     * 探测 URL 可访问性。返回 {state, http_code, final_url, error, note}
     * state ∈ confirmed/blocked/failed
     */
    public function probe(string $url): array
    {
        if (!preg_match('#^https?://#i', $url)) {
            return ['state' => AgentDeliverable::VERIFY_FAILED, 'http_code' => 0, 'final_url' => '', 'error' => 'invalid_url', 'note' => '回执不是合法 URL'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => self::PROBE_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_USERAGENT => self::UA,
            CURLOPT_NOBODY => false,
            CURLOPT_RANGE => '0-2047', // 只要首 2KB——判活不需要正文
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml'],
        ]);
        curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $finalUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        if ($errno !== 0 || $code === 0) {
            return [
                'state' => AgentDeliverable::VERIFY_FAILED,
                'http_code' => $code,
                'final_url' => $finalUrl,
                'error' => $error !== '' ? $error : ('curl_errno_' . $errno),
                'note' => '探测失败（网络层）：' . ($error !== '' ? $error : 'errno ' . $errno),
            ];
        }
        if ($code >= 200 && $code < 400) {
            return [
                'state' => AgentDeliverable::VERIFY_CONFIRMED,
                'http_code' => $code,
                'final_url' => $finalUrl,
                'error' => '',
                'note' => '探测 ' . $code . ' 可访问，发布属实',
            ];
        }
        if (in_array($code, [401, 403, 429], true)) {
            return [
                'state' => AgentDeliverable::VERIFY_BLOCKED,
                'http_code' => $code,
                'final_url' => $finalUrl,
                'error' => '',
                'note' => '平台返回 ' . $code . '（反爬/登录墙/限流）——探测拿不到真相，不下定论；建议人工点开链接抽查',
            ];
        }
        return [
            'state' => AgentDeliverable::VERIFY_FAILED,
            'http_code' => $code,
            'final_url' => $finalUrl,
            'error' => '',
            'note' => '探测返回 ' . $code . '——页面不可访问，纸面完工存疑',
        ];
    }

    /**
     * 终态核验入口（TeamDispatchService 在 finalizePublish 后调用）。
     * $resultText = 任务执行结果摘要（含回执 URL 时才能核验）。
     * 仅成功终态做核验；失败终态无需再证。
     */
    public function verifyTerminal(int $deliverableId, bool $ok, string $resultText): void
    {
        if ($deliverableId <= 0 || !$ok) {
            return;
        }
        try {
            $url = $this->extractUrl($resultText);
            if ($url === '') {
                // 结果摘要没 URL——再翻产物标签里发布者回填的回执链接
                $url = $this->urlFromTags($deliverableId);
            }
            if ($url === '') {
                $this->writeVerify($deliverableId, AgentDeliverable::VERIFY_UNVERIFIED,
                    '任务报完工但全文找不到任何回执 URL——发布声称无任何可核验证据，建议人工核实');
                return;
            }
            $probe = $this->probe($url);
            $note = '核验URL: ' . $url . ' → ' . (string)$probe['note'];
            $this->writeVerify($deliverableId, (string)$probe['state'], $note);
        } catch (\Throwable) {
        }
    }

    /** 产物标签里的发布回执 URL（values kind=url 的平台标签） */
    private function urlFromTags(int $deliverableId): string
    {
        try {
            $row = (clone ObjectManager::getInstance(AgentDeliverable::class))
                ->reset()->clearQuery()
                ->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, $deliverableId)
                ->find()->fetch();
            if (!$row->getId()) {
                return '';
            }
            $tags = DeliverableTagCodec::decode($row->getData(AgentDeliverable::schema_fields_TAGS));
            foreach ((array)$tags as $tag) {
                foreach ((array)($tag['values'] ?? []) as $v) {
                    $val = trim((string)($v['value'] ?? ''));
                    if ($val !== '' && preg_match('#^https?://#i', $val)) {
                        return $val;
                    }
                }
            }
        } catch (\Throwable) {
        }
        return '';
    }

    private function writeVerify(int $deliverableId, string $state, string $note): void
    {
        try {
            (clone ObjectManager::getInstance(AgentDeliverable::class))->getQuery()
                ->clearQuery()
                ->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, $deliverableId)
                ->update([
                    'publish_verify' => $state,
                    'publish_verify_note' => mb_substr($note, 0, 2000),
                    'updated_time' => time(),
                ])
                ->fetch();
        } catch (\Throwable) {
        }
    }
}
