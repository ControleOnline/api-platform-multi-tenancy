<?php

namespace ControleOnline\Registry;

use PDO;

/**
 * Writes and admin listings of tenancies/servers in the Supabase registry
 * (TenancyRegistryService, TenancyServerRegistry and tenant:install:pending).
 */
class PgTenancyStore
{
    private const SELECT = 'SELECT t.id, t.server_id, t.app_host, s.host AS db_host, s.db_name, s.port AS db_port,
            s."user" AS db_user, s.driver AS db_driver, s.db_instance, t.installation_status
        FROM {schema}.tenancies t INNER JOIN {schema}.servers s ON s.id = t.server_id';

    private readonly PgRegistryConnection $connection;

    /** @param array<string,string>|null $env */
    public function __construct(?array $env = null, ?PDO $pdo = null)
    {
        $this->connection = $env === null && $pdo === null
            ? PgRegistryConnection::shared()
            : new PgRegistryConnection($env, $pdo);
    }

    /** @return list<array<string,mixed>> */
    public function list(string $search = '', string $status = ''): array
    {
        $where = [];
        $params = [];
        if ($search !== '') {
            $columns = ['t.app_host', 's.host', 's.db_name', 's."user"'];
            $where[] = '(' . implode(' OR ', array_map(
                static fn (string $column, int $i): string => "LOWER($column) LIKE :search$i",
                $columns,
                array_keys($columns)
            )) . ')';
            foreach (array_keys($columns) as $i) {
                $params["search$i"] = '%' . mb_strtolower($search) . '%';
            }
        }
        if ($status !== '') {
            $where[] = 't.installation_status = :status';
            $params['status'] = $status;
        }

        return $this->connection->fetchAll(
            self::SELECT . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY t.id DESC LIMIT 500',
            $params
        );
    }

    /** @return array<string,mixed>|false */
    public function get(int $id): array|false
    {
        return $this->connection->fetchOne(self::SELECT . ' WHERE t.id = :id', ['id' => $id]);
    }

    public function findIdByHost(string $host): ?int
    {
        $row = $this->connection->fetchOne('SELECT id FROM {schema}.tenancies WHERE LOWER(app_host) = LOWER(:app_host) LIMIT 1', ['app_host' => $host]);

        return $row ? (int) $row['id'] : null;
    }

    public function create(string $host, int $serverId, string $status): int
    {
        return $this->connection->insert(
            'INSERT INTO {schema}.tenancies (app_host, server_id, installation_status)
             VALUES (:app_host, :server_id, :status) RETURNING id',
            ['app_host' => $host, 'server_id' => $serverId, 'status' => $status]
        );
    }

    public function update(int $id, string $host, int $serverId, string $status): void
    {
        $this->connection->execute(
            'UPDATE {schema}.tenancies SET app_host = :app_host, server_id = :server_id, installation_status = :status WHERE id = :id',
            ['app_host' => $host, 'server_id' => $serverId, 'status' => $status, 'id' => $id]
        );
    }

    /** With $from, only changes a tenancy still in that status. Returns whether a row changed. */
    public function setStatus(int $id, string $status, ?string $from = null): bool
    {
        return $this->connection->execute(
            'UPDATE {schema}.tenancies SET installation_status = :status WHERE id = :id'
            . ($from === null ? '' : ' AND installation_status = :from_status'),
            ['status' => $status, 'id' => $id] + ($from === null ? [] : ['from_status' => $from])
        ) === 1;
    }

    /** @return list<array{id: int, app_host: string}> */
    public function findPending(int $limit, string $host = ''): array
    {
        return $this->connection->fetchAll(
            "SELECT id, app_host FROM {schema}.tenancies WHERE installation_status = 'pending'"
            . ($host === '' ? '' : ' AND LOWER(app_host) = LOWER(:app_host)') . ' ORDER BY id LIMIT ' . $limit,
            $host === '' ? [] : ['app_host' => $host]
        );
    }

    /** @return list<array<string,mixed>> */
    public function listServers(): array
    {
        return $this->connection->fetchAll(
            'SELECT s.id, s.host, s.db_name, s.port, s."user", s.driver, s.db_instance, COUNT(t.id) AS tenancies
             FROM {schema}.servers s LEFT JOIN {schema}.tenancies t ON t.server_id = s.id
             GROUP BY s.id, s.host, s.db_name, s.port, s."user", s.driver, s.db_instance
             ORDER BY s.id'
        );
    }

    public function serverExists(int $id): bool
    {
        return $this->connection->fetchOne('SELECT id FROM {schema}.servers WHERE id = :id', ['id' => $id]) !== false;
    }

    public function findServerIdByHash(string $hash): ?int
    {
        $row = $this->connection->fetchOne('SELECT id FROM {schema}.servers WHERE connection_hash = :hash', ['hash' => $hash]);

        return $row ? (int) $row['id'] : null;
    }

    /** @param array{connection_hash: string, driver: string, host: string, db_name: string, db_instance: ?string, port: int, user: string} $server */
    public function createServer(array $server, string $password): int
    {
        return $this->connection->insert(
            'INSERT INTO {schema}.servers (driver, port, host, db_name, db_instance, "user", password, connection_hash)
             VALUES (:driver, :port, :host, :db_name, :db_instance, :user, :password, :connection_hash) RETURNING id',
            $server + ['password' => $this->connection->encrypt($password)]
        );
    }

    public function updateServerPassword(int $id, string $password): void
    {
        $this->connection->execute(
            'UPDATE {schema}.servers SET password = :password WHERE id = :id',
            ['password' => $this->connection->encrypt($password), 'id' => $id]
        );
    }
}
