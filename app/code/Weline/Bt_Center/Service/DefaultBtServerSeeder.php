<?php

declare(strict_types=1);

namespace Weline\Bt_Center\Service;

use Weline\Bt_Center\Model\BtServer;
use Weline\Framework\App\Env;

class DefaultBtServerSeeder
{
    public function __construct(
        private readonly BtServer $btServerModel
    ) {
    }

    public function seed(): void
    {
        foreach ($this->getDefaultServers() as $serverData) {
            $server = $this->findExistingServer($serverData);

            if (!$server->getId()) {
                $server->clearData();
                $server->setData(BtServer::schema_fields_IS_ENABLED, 1);
            }

            $server->setData(BtServer::schema_fields_NAME, $serverData[BtServer::schema_fields_NAME])
                ->setData(BtServer::schema_fields_PLATFORM, $serverData[BtServer::schema_fields_PLATFORM])
                ->setData(BtServer::schema_fields_EXTERNAL_URL, $serverData[BtServer::schema_fields_EXTERNAL_URL])
                ->setData(BtServer::schema_fields_USERNAME, $serverData[BtServer::schema_fields_USERNAME])
                ->setData(BtServer::schema_fields_PASSWORD, $serverData[BtServer::schema_fields_PASSWORD])
                ->setData(BtServer::schema_fields_PORT, $serverData[BtServer::schema_fields_PORT]);

            if (!$server->getData(BtServer::schema_fields_INTERNAL_URL)) {
                $server->setData(BtServer::schema_fields_INTERNAL_URL, (string) ($serverData[BtServer::schema_fields_INTERNAL_URL] ?? ''));
            }

            if (!$server->getData(BtServer::schema_fields_DESCRIPTION)) {
                $server->setData(BtServer::schema_fields_DESCRIPTION, $serverData[BtServer::schema_fields_DESCRIPTION]);
            }

            $server->save();
        }
    }

    private function findExistingServer(array $serverData): BtServer
    {
        // find()+fetch() returns the model itself; select()+fetch() yields a RowCollection
        // without getId(), which broke Install/seed on empty or multi-row results.
        $existing = clone $this->btServerModel;
        $existing->clearQuery()
            ->where(BtServer::schema_fields_EXTERNAL_URL, $serverData[BtServer::schema_fields_EXTERNAL_URL])
            ->find()
            ->fetch();

        if ((int)$existing->getId() > 0) {
            return $existing;
        }

        $existing = clone $this->btServerModel;
        $existing->clearQuery()
            ->where(BtServer::schema_fields_NAME, $serverData[BtServer::schema_fields_NAME])
            ->find()
            ->fetch();

        return $existing;
    }

    /**
     * Default servers are opt-in configuration, never shipped credentials.
     *
     * Sources, highest priority first:
     *   1. env var WELINE_BT_CENTER_DEFAULT_SERVERS (JSON array)
     *   2. app/etc/env.php: bt_center.default_servers (array or JSON string)
     *
     * Each entry: name, platform, external_url, username, password and the
     * optional internal_url, port, description. Entries missing
     * external_url/username/password are skipped. With no configuration the
     * seeder does nothing.
     */
    private function getDefaultServers(): array
    {
        $configured = $this->readConfiguredServers();
        $servers = [];

        foreach ($configured as $index => $server) {
            if (!\is_array($server)) {
                continue;
            }

            $externalUrl = \trim((string)($server['external_url'] ?? ''));
            $username = (string)($server['username'] ?? '');
            $password = (string)($server['password'] ?? '');

            if ($externalUrl === '' || $username === '' || $password === '') {
                continue;
            }

            $servers[] = [
                BtServer::schema_fields_NAME => (string)($server['name'] ?? ('服务器' . ($index + 1))),
                BtServer::schema_fields_PLATFORM => (string)($server['platform'] ?? BtServer::PLATFORM_AWS),
                BtServer::schema_fields_EXTERNAL_URL => $externalUrl,
                BtServer::schema_fields_INTERNAL_URL => (string)($server['internal_url'] ?? ''),
                BtServer::schema_fields_USERNAME => $username,
                BtServer::schema_fields_PASSWORD => $password,
                BtServer::schema_fields_PORT => (int)($server['port'] ?? 22248),
                BtServer::schema_fields_DESCRIPTION => (string)($server['description'] ?? ''),
            ];
        }

        return $servers;
    }

    /**
     * @return array<int, mixed>
     */
    private function readConfiguredServers(): array
    {
        $raw = \getenv('WELINE_BT_CENTER_DEFAULT_SERVERS');

        if (!\is_string($raw) || \trim($raw) === '') {
            $raw = Env::get('bt_center.default_servers', []);
        }

        if (\is_string($raw)) {
            $decoded = \json_decode($raw, true);
            return \is_array($decoded) ? $decoded : [];
        }

        return \is_array($raw) ? $raw : [];
    }
}
