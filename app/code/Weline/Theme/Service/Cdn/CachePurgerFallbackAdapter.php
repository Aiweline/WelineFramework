<?php

declare(strict_types=1);

namespace Weline\Theme\Service\Cdn;

use Weline\Cdn\Service\CachePurger;
use Weline\Framework\App\Env;
use Weline\Framework\Manager\ObjectManager;

/**
 * cdn-purge 的兜底适配器：env 的 cdn/purge/zones 没配时，走 Weline_Cdn 的
 * Domain/Account 体系（zone_id + 账户凭据已在后台配过——CachePurger 直调是活通道）。
 *
 * 2026-12-04 生产实证：changanhanfu.com 的 env zones 配置从未存在，CLI 通道自
 * 出生起全是哑弹；而后台 CachePurger::purge 一直能用（DB 里 zone_id+默认账户
 * 凭据齐全）。两套配置源不该要求运维重复维护，本适配器消歧。
 *
 * 目标语义转换：批次目标是无 scheme 的路径（'/' 或 '/product/x'），CF prefixes
 * 模式吃 'host/path'（不带 scheme），共享失效 '/' 退化为纯 host 前缀（清全站）。
 */
final class CachePurgerFallbackAdapter implements CdnPurgeAdapterInterface
{
    /** zone => bool|null 的可用性记忆：null=未探测 */
    private array $usable = [];

    public function purge(string $zone, array $targets): bool
    {
        $zone = \trim($zone);
        if ($zone === '' || !$this->isUsable($zone)) {
            return false;
        }
        $host = $this->publicHost($zone);
        $prefixes = [];
        foreach ($targets as $target) {
            $target = \trim((string)$target);
            if ($target === '' || $target === '/') {
                // 共享失效：纯 host 前缀即整站。
                $prefixes[] = $host;
                continue;
            }
            $prefixes[] = $host . '/' . \ltrim($target, '/');
        }
        $prefixes = \array_values(\array_unique($prefixes));
        if ($prefixes === []) {
            return false;
        }
        try {
            /** @var CachePurger $purger */
            $purger = ObjectManager::getInstance(CachePurger::class);
            foreach (\array_chunk($prefixes, 100) as $chunk) {
                $result = $purger->purge($zone, 'prefixes', ['prefixes' => $chunk]);
                if (empty($result['success'])) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 该 zone 是否有可用的 Domain 行 + 凭据链（DB 查询结果进程内记忆）。
     */
    public function isUsable(string $zone): bool
    {
        if (\array_key_exists($zone, $this->usable)) {
            return (bool)$this->usable[$zone];
        }
        try {
            // 域名自适应与 CachePurger::getDomain 同口径：库里可能登记裸域而
            // 调用方给 www 站名（或反向），两个 host 共享同一 zone_id。
            $name = \strtolower(\trim($zone));
            $candidates = [$name];
            if (\str_starts_with($name, 'www.')) {
                $candidates[] = \substr($name, 4);
            } elseif ($name !== '') {
                $candidates[] = 'www.' . $name;
            }
            $ok = false;
            foreach (\array_unique($candidates) as $candidate) {
                if ($candidate === '') {
                    continue;
                }
                /** @var \Weline\Cdn\Model\Domain $domainModel */
                $domainModel = clone ObjectManager::getInstance(\Weline\Cdn\Model\Domain::class);
                $domainModel->reset()
                    ->where(\Weline\Cdn\Model\Domain::schema_fields_DOMAIN_NAME, $candidate)
                    ->find()
                    ->fetch();
                if ((bool)$domainModel->getData(\Weline\Cdn\Model\Domain::schema_fields_DOMAIN_ID)
                    && (string)$domainModel->getData(\Weline\Cdn\Model\Domain::schema_fields_ZONE_ID) !== ''
                ) {
                    $ok = true;
                    break;
                }
            }
        } catch (\Throwable) {
            $ok = false;
        }
        $this->usable[$zone] = (bool)$ok;

        return (bool)$ok;
    }

    /**
     * zone 的公网 host：本站 env public_host 优先，否则按 Weline 站点惯例 www.{zone}。
     */
    private function publicHost(string $zone): string
    {
        try {
            $host = (string)Env::getInstance()->getConfig('public_host', '');
            if ($host !== '' && (\str_ends_with($host, $zone) || \str_ends_with($zone, $host))) {
                return \strtolower($host);
            }
        } catch (\Throwable) {
        }

        return 'www.' . \strtolower($zone);
    }
}
