<?php

namespace ControleOnline\Registry;

use PDO;

/**
 * Tenant lookups in the Supabase registry, used by DatabaseSwitchService and the schedulers
 * when TENANCY_REGISTRY=pgsql. Hosts are matched case-insensitively, like the MySQL collation does.
 */
class PgTenancyRegistry
{
    private readonly PgRegistryConnection $connection;

    /** @param array<string,string>|null $env */
    public function __construct(?array $env = null, ?PDO $pdo = null)
    {
        $this->connection = $env === null && $pdo === null
            ? PgRegistryConnection::shared()
            : new PgRegistryConnection($env, $pdo);
    }

    public static function enabled(): bool
    {
        return PgRegistryConnection::enabled();
    }

    /** @return array<string,mixed>|false */
    public function getDbData(string $domain): array|false
    {
        $row = $this->connection->fetchOne(
            'SELECT s.host AS db_host, s.db_name, s.port AS db_port, s."user" AS db_user,
                    s.driver AS db_driver, s.db_instance, s.password AS db_password
             FROM {schema}.tenancies t INNER JOIN {schema}.servers s ON s.id = t.server_id
             WHERE LOWER(t.app_host) = LOWER(:app_host)',
            ['app_host' => trim($domain)]
        );
        if (!$row) {
            return false;
        }
        $row['db_password'] = $this->decrypt($row['db_password']);

        return $row;
    }

    /** @return list<string> */
    public function getAllDomains(): array
    {
        return array_column($this->connection->fetchAll('SELECT app_host FROM {schema}.tenancies ORDER BY id'), 'app_host');
    }

    /** @return list<array<string,mixed>> */
    public function getAllTenantDomains(): array
    {
        return $this->connection->fetchAll(
            "SELECT MIN(id) AS tenant_id, MIN(app_host) AS app_host, server_id
             FROM {schema}.tenancies WHERE TRIM(COALESCE(app_host, '')) <> ''
             GROUP BY server_id ORDER BY MIN(id) ASC"
        );
    }

    /**
     * @param list<string> $domains
     * @return array<string,int> keyed by registered host
     */
    public function getServerIdsForDomains(array $domains): array
    {
        if ($domains === []) {
            return [];
        }
        $rows = $this->connection->fetchAll(
            sprintf(
                'SELECT app_host, server_id FROM {schema}.tenancies WHERE LOWER(app_host) IN (%s) AND server_id IS NOT NULL',
                implode(',', array_fill(0, count($domains), '?'))
            ),
            array_values(array_map(static fn (mixed $domain): string => strtolower((string) $domain), $domains))
        );

        return array_map('intval', array_column($rows, 'server_id', 'app_host'));
    }

    /** @return array<string,mixed>|false */
    public function getTenantConnectionInfo(string $domain): array|false
    {
        return $this->connection->fetchOne(
            'SELECT t.app_host, s.host AS db_host, s.db_name, s.port AS db_port,
                    s.driver AS db_driver, s.db_instance
             FROM {schema}.tenancies t INNER JOIN {schema}.servers s ON s.id = t.server_id
             WHERE LOWER(t.app_host) = LOWER(:app_host) LIMIT 1',
            ['app_host' => trim($domain)]
        );
    }

    /** Connection owner of a host, without secrets. @return array<string,mixed>|false */
    public function findServerByDomain(string $domain): array|false
    {
        return $this->connection->fetchOne(
            'SELECT s.host, s."user" AS server_user, s.port, s.driver
             FROM {schema}.tenancies t INNER JOIN {schema}.servers s ON s.id = t.server_id
             WHERE LOWER(t.app_host) = LOWER(:app_host) LIMIT 1',
            ['app_host' => trim($domain)]
        );
    }

    /** @return list<array{server_id: ?int, hosts: string}> hosts comma-separated, one row per tenant database */
    public function getHostsByServer(): array
    {
        return $this->connection->fetchAll(
            "SELECT server_id, STRING_AGG(app_host, ',' ORDER BY app_host) AS hosts
             FROM {schema}.tenancies WHERE TRIM(COALESCE(app_host, '')) <> ''
             GROUP BY server_id ORDER BY MIN(id)"
        );
    }

    /** @return array{id: int, server_id: ?int, app_host: string}|null */
    public function findTenantByDomain(string $domain): ?array
    {
        return $this->connection->fetchOne(
            'SELECT id, server_id, app_host FROM {schema}.tenancies WHERE LOWER(app_host) = LOWER(:app_host) LIMIT 1',
            ['app_host' => trim($domain)]
        ) ?: null;
    }

    /** @return list<array{id: int, server_id: ?int, app_host: string}> */
    public function findInstalledTenants(?int $serverId = null): array
    {
        return $this->connection->fetchAll(
            "SELECT id, server_id, app_host FROM {schema}.tenancies
             WHERE TRIM(COALESCE(app_host, '')) <> '' AND installation_status = 'installed'"
            . ($serverId === null ? '' : ' AND server_id = :server_id') . ' ORDER BY id ASC',
            $serverId === null ? [] : ['server_id' => $serverId]
        );
    }

    public function decrypt(mixed $stored): string
    {
        return $this->connection->decrypt($stored);
    }
}
