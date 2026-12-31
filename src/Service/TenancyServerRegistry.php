<?php

namespace ControleOnline\Service;

use ControleOnline\Registry\PgRegistryConnection;
use ControleOnline\Registry\PgTenancyStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Registered database servers behind tenancies. Credentials are only written when a
 * new connection is created or a password is explicitly supplied.
 */
class TenancyServerRegistry
{
    public function __construct(
        private Connection $connection,
        private DatabaseSwitchService $databaseSwitchService,
        private ?PgTenancyStore $pgStore = null,
    ) {}

    private function pgStore(): ?PgTenancyStore
    {
        return PgRegistryConnection::enabled() ? ($this->pgStore ??= new PgTenancyStore()) : null;
    }

    public function listServers(): array
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();
        $this->ensureServerConnectionSchema();

        $rows = $this->pgStore()?->listServers() ?? $this->connection->fetchAllAssociative(
            'SELECT servers.`id`, servers.`host`, servers.`db_name`, servers.`port`, servers.`user`,
                    servers.`driver`, servers.`db_instance`, COUNT(tenancies.`id`) AS `tenancies`
             FROM `servers`
             LEFT JOIN `tenancies` ON tenancies.`server_id` = servers.`id`
             GROUP BY servers.`id`, servers.`host`, servers.`db_name`, servers.`port`, servers.`user`,
                      servers.`driver`, servers.`db_instance`
             ORDER BY servers.`id`'
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'dbHost' => (string) $row['host'],
            'dbName' => (string) $row['db_name'],
            'dbPort' => (int) $row['port'],
            'dbUser' => (string) $row['user'],
            'dbDriver' => (string) $row['driver'],
            'dbInstance' => (string) ($row['db_instance'] ?? ''),
            'tenancies' => (int) $row['tenancies'],
        ], $rows);
    }

    /**
     * Reusing a registered server never reads or rewrites its credentials, so a
     * tenancy can be added without re-typing (and possibly overwriting) the password.
     */
    public function existingServerId(array $payload): ?int
    {
        $raw = $payload['server_id'] ?? $payload['serverId'] ?? null;
        if ($raw === null || $raw === '' || (int) $raw <= 0) {
            return null;
        }

        $this->ensureServerConnectionSchema();
        $exists = $this->pgStore()?->serverExists((int) $raw) ?? $this->connection->fetchOne(
            'SELECT `id` FROM `servers` WHERE `id` = :id LIMIT 1',
            ['id' => (int) $raw],
            ['id' => ParameterType::INTEGER]
        );
        if (!$exists) {
            throw new BadRequestHttpException('server_id does not match a registered server.');
        }

        return (int) $raw;
    }

    public function findOrCreateConnectionServer(array $data, ?string $password = null): int
    {
        $this->ensureServerConnectionSchema();
        $connectionHash = $this->buildConnectionHash($data);

        $params = [
            'connection_hash' => $connectionHash,
            'driver' => $data['db_driver'],
            'host' => $data['db_host'],
            'db_name' => $data['db_name'],
            'db_instance' => $data['db_instance'] ?? null,
            'port' => $data['db_port'],
            'user' => $data['db_user'],
        ];
        if ($store = $this->pgStore()) {
            return $this->findOrCreateInPostgres($store, $params, trim((string) $password));
        }

        $types = [
            'connection_hash' => ParameterType::STRING,
            'driver' => ParameterType::STRING,
            'host' => ParameterType::STRING,
            'db_name' => ParameterType::STRING,
            'db_instance' => $params['db_instance'] === null ? ParameterType::NULL : ParameterType::STRING,
            'port' => ParameterType::INTEGER,
            'user' => ParameterType::STRING,
        ];

        $existingId = $this->connection->fetchOne(
            'SELECT `id`
             FROM `servers`
             WHERE `connection_hash` = :connection_hash
             LIMIT 1',
            ['connection_hash' => $params['connection_hash']],
            ['connection_hash' => ParameterType::STRING]
        );

        if ($existingId) {
            if ($password !== null && trim($password) !== '') {
                $this->connection->executeStatement(
                    'UPDATE `servers`
                     SET `password` = AES_ENCRYPT(:password, :tenancy_secret)
                     WHERE `id` = :id',
                    [
                        'password' => trim($password),
                        'tenancy_secret' => $this->getTenancySecret(),
                        'id' => (int) $existingId,
                    ],
                    [
                        'password' => ParameterType::STRING,
                        'tenancy_secret' => ParameterType::STRING,
                        'id' => ParameterType::INTEGER,
                    ]
                );
            }

            return (int) $existingId;
        }

        $password = trim((string) $password);
        if ($password === '') {
            throw new BadRequestHttpException('db_password is required for a new server connection.');
        }

        $this->connection->executeStatement(
            'INSERT INTO `servers` (
                `driver`,
                `port`,
                `host`,
                `db_name`,
                `db_instance`,
                `user`,
                `password`,
                `connection_hash`
             ) VALUES (
                :driver,
                :port,
                :host,
                :db_name,
                :db_instance,
                :user,
                AES_ENCRYPT(:password, :tenancy_secret),
                :connection_hash
             )',
            $params + [
                'password' => $password,
                'tenancy_secret' => $this->getTenancySecret(),
            ],
            $types + [
                'password' => ParameterType::STRING,
                'tenancy_secret' => ParameterType::STRING,
            ]
        );

        return (int) $this->connection->lastInsertId();
    }

    private function findOrCreateInPostgres(PgTenancyStore $store, array $server, string $password): int
    {
        $existingId = $store->findServerIdByHash($server['connection_hash']);
        if ($existingId === null) {
            if ($password === '') {
                throw new BadRequestHttpException('db_password is required for a new server connection.');
            }

            return $store->createServer($server, $password);
        }
        if ($password !== '') {
            $store->updateServerPassword($existingId, $password);
        }

        return $existingId;
    }

    private function buildConnectionHash(array $data): string
    {
        return hash('sha256', implode('|', [
            $data['db_driver'],
            $data['db_host'],
            $data['db_name'],
            $data['db_user'],
            (string) $data['db_port'],
            (string) ($data['db_instance'] ?? ''),
        ]));
    }

    private function ensureServerConnectionSchema(): void
    {
        if ($this->pgStore() === null && !$this->hasServerConnectionSchema()) {
            throw new BadRequestHttpException('servers connection schema is not available.');
        }
    }

    private function hasServerConnectionSchema(): bool
    {
        return $this->tableExists('servers')
            && $this->columnExists('tenancies', 'server_id')
            && $this->columnExists('servers', 'db_name')
            && $this->columnExists('servers', 'connection_hash');
    }

    private function tableExists(string $tableName): bool
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*)
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?',
            [$tableName]
        ) > 0;
    }

    private function columnExists(string $tableName, string $columnName): bool
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*)
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = ?',
            [$tableName, $columnName]
        ) > 0;
    }

    private function getTenancySecret(): string
    {
        $secret = (string) ($_ENV['TENANCY_SECRET'] ?? $_SERVER['TENANCY_SECRET'] ?? getenv('TENANCY_SECRET') ?: '');
        if ($secret === '') {
            throw new BadRequestHttpException('TENANCY_SECRET is not configured.');
        }

        return $secret;
    }
}
