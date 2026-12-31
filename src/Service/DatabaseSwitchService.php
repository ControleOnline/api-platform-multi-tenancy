<?php

/*
 * Contract imported from AGENTS.md
 * ## Escopo
 * - Modulo de multi-tenancy da API.
 * - Cobre troca de banco, mudanca de tenant, listeners e comandos de migracao por tenant.
 *
 * ## Quando usar
 * - Prompts sobre tenant, database switching, migracao de tenants e isolamento por base.
 *
 * ## Limites
 * - Alteracoes aqui sao sensiveis e impactam toda a API.
 * - Nao misturar regra de dominio de negocio com a infraestrutura de tenant.
 */


namespace ControleOnline\Service;

use ControleOnline\Registry\PgTenancyRegistry;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;
use ControleOnline\Exception\TenantNotFoundException;

class DatabaseSwitchService
{
    /**
     * @var Connection
     */
    private $connection;
    /**
     * @var array
     */
    private static $originalDbParams;


    /**
     * DatabaseSwitchService constructor.
     * @param Connection $connection
     */
    public function __construct(Connection $connection, private ?PgTenancyRegistry $pgRegistry = null)
    {
        $this->connection = $connection;
        if ($this->pgRegistry === null && PgTenancyRegistry::enabled()) {
            $this->pgRegistry = new PgTenancyRegistry();
        }
        if (!self::$originalDbParams)
            self::$originalDbParams = $connection->getParams();
    }

    /* @param string $domain
     * @throws \Doctrine\DBAL\Driver\Exception
     * @throws \Doctrine\DBAL\Exception
     */
    public function switchDatabaseByDomain($domain)
    {

        $dbData = $this->getDbData($domain);

        if (!$dbData) {
            throw TenantNotFoundException::forDomain((string) $domain);
        }

        $this->switchDatabase($dbData);

    }

    /**
     * @param string $domain
     * @return bool
     */
    public function switchBackToOriginalDatabase()
    {
        $this->switchDatabase(self::$originalDbParams);
    }

    /**
     * @param array $dbData
     */
    private function switchDatabase($dbData)
    {
        if ($this->connection->isConnected())
            $this->connection->close();

        $this->connection->__construct(
            $dbData,
            $this->getDriverClass($dbData),
            $this->connection->getConfiguration(),
            //$this->connection->getEventManager()
        );

        //$this->connection->connect();
    }

    /**
     * @param string $domain
     * @return array
     * @throws \Doctrine\DBAL\Driver\Exception
     * @throws \Doctrine\DBAL\Exception
     * @throws \Doctrine\DBAL\Driver\Exception
     */
    private function getDbData($domain)
    {
        $this->switchBackToOriginalDatabase();
        $params = $this->connection->getParams();
        if ($this->usePgRegistry()) {
            $result = $this->pgRegistry->getDbData((string) $domain);

            return $result ? $this->buildTenantParams($params, $result) : false;
        }
        $sql = 'SELECT
                servers.host AS db_host,
                servers.db_name,
                servers.port AS db_port,
                servers.user AS db_user,
                servers.driver AS db_driver,
                servers.db_instance,
                AES_DECRYPT(servers.password, :tenancy_secret) AS db_password
            FROM `tenancies`
            INNER JOIN `servers`
                ON servers.id = tenancies.server_id
            WHERE tenancies.app_host = :app_host';

        $statement = $this->connection->executeQuery(
            $sql,
            [
                'app_host' => $domain,
                'tenancy_secret' => $_ENV['TENANCY_SECRET']
            ],
            ['app_host' => Type::getType('string'), 'tenancy_secret' => Type::getType('string')]
        );

        $result = $statement->fetchAssociative();

        if (!$result) {
            return false;
        }

        return $this->buildTenantParams($params, $result);
    }

    private function usePgRegistry(): bool
    {
        return $this->pgRegistry !== null && PgTenancyRegistry::enabled();
    }

    private function buildTenantParams(array $params, array $result): array
    {
        $params['platform'] = $this->getPlatform($result['db_driver']);
        $params['host'] = $this->resolveServerHost($result['db_host']);
        $params['port'] = $result['db_port'];
        $params['dbname'] = $result['db_name'];
        $params['user'] = $result['db_user'];
        $params['password'] = $result['db_password'];
        $params['driver'] = $result['db_driver'];
        $params['instancename'] = $result['db_instance'];
        return  $params;
    }

    /**
     * The registry stores hosts as seen from the main API, so "localhost" is only right there.
     * Services on another machine set TENANCY_LOCALHOST_HOST to the real address.
     */
    private function resolveServerHost(mixed $host): mixed
    {
        $override = trim((string) ($_ENV['TENANCY_LOCALHOST_HOST'] ?? $_SERVER['TENANCY_LOCALHOST_HOST'] ?? ''));

        return $override !== '' && in_array(strtolower(trim((string) $host)), ['localhost', '127.0.0.1', '::1'], true)
            ? $override
            : $host;
    }

    /**
     * @return array
     * @throws \Doctrine\DBAL\Driver\Exception
     * @throws \Doctrine\DBAL\Exception
     */
    public function getAllDomains()
    {
        if ($this->usePgRegistry()) {
            return $this->pgRegistry->getAllDomains();
        }
        $this->switchBackToOriginalDatabase();
        $sql = 'SELECT app_host FROM `tenancies`';
        $statement = $this->connection->executeQuery($sql);
        $results = $statement->fetchAllAssociative();
        $domains = array_column($results, 'app_host');
        return $domains;
    }

    /**
     * Returns one representative domain per tenant database.
     * Multiple hostnames can point to the same server/database and must not
     * cause duplicate worker rotations.
     *
     * @return array<int, array{tenant_id: int, app_host: string}>
     */
    public function getAllTenantDomains(): array
    {
        if ($this->usePgRegistry()) {
            return $this->pgRegistry->getAllTenantDomains();
        }
        $this->switchBackToOriginalDatabase();

        return $this->connection->executeQuery(
            'SELECT MIN(`id`) AS `tenant_id`, MIN(`app_host`) AS `app_host`, `server_id`
             FROM `tenancies`
             WHERE TRIM(COALESCE(`app_host`, "")) <> ""
             GROUP BY `server_id`
             ORDER BY MIN(`id`) ASC'
        )->fetchAllAssociative();
    }

    /**
     * Server of each registered domain, keyed by domain (unknown domains are absent).
     *
     * @param list<string> $domains
     * @return array<string, int>
     */
    public function getServerIdsForDomains(array $domains): array
    {
        if ($this->usePgRegistry()) {
            return $this->pgRegistry->getServerIdsForDomains($domains);
        }
        $this->switchBackToOriginalDatabase();

        $rows = $this->connection->executeQuery(
            'SELECT `app_host`, `server_id` FROM `tenancies` WHERE `app_host` IN (?) AND `server_id` IS NOT NULL',
            [$domains],
            [\Doctrine\DBAL\ArrayParameterType::STRING]
        )->fetchAllAssociative();

        $servers = [];
        foreach ($rows as $row) {
            $servers[(string) $row['app_host']] = (int) $row['server_id'];
        }

        return $servers;
    }

    /**
     * @param string $domain
     * @return array|false
     * @throws \Doctrine\DBAL\Driver\Exception
     * @throws \Doctrine\DBAL\Exception
     */
    public function getTenantConnectionInfo($domain)
    {
        if ($this->usePgRegistry()) {
            return $this->pgRegistry->getTenantConnectionInfo((string) $domain);
        }
        $currentParams = $this->connection->getParams();
        $this->switchBackToOriginalDatabase();

        try {
            $statement = $this->connection->executeQuery(
                'SELECT
                    tenancies.app_host,
                    servers.host AS db_host,
                    servers.db_name,
                    servers.port AS db_port,
                    servers.driver AS db_driver,
                    servers.db_instance
                 FROM `tenancies`
                 INNER JOIN `servers`
                    ON servers.id = tenancies.server_id
                 WHERE tenancies.app_host = :app_host
                 LIMIT 1',
                ['app_host' => $domain],
                ['app_host' => Type::getType('string')]
            );

            $result = $statement->fetchAssociative();
        } finally {
            $this->switchDatabase($currentParams);
        }

        if (!$result) {
            return false;
        }

        return [
            'app_host' => $result['app_host'] ?? $domain,
            'db_host' => $result['db_host'] ?? null,
            'db_name' => $result['db_name'] ?? null,
            'db_port' => $result['db_port'] ?? null,
            'db_driver' => $result['db_driver'] ?? null,
            'db_instance' => $result['db_instance'] ?? null,
        ];
    }

    /**
     * @param array $dbData
     * @return mixed
     */
    private function getDriverClass($dbData)
    {
        $driverClass = null;
        switch ($dbData['driver']) {
            case 'pdo_mysql':
                $driverClass = \Doctrine\DBAL\Driver\PDO\MySql\Driver::class;
                break;
            case 'pdo_sqlsrv':
                $driverClass = \Doctrine\DBAL\Driver\PDO\SQLSrv\Driver::class;
                break;
            default:
                throw new InvalidArgumentException('Driver not supported: ' . $dbData['driver']);
        }

        return new $driverClass();
    }

    /**
     * @param string $db_driver
     * @return MySqlPlatform|SQLServerPlatform
     */
    private function getPlatform($db_driver)
    {
        switch ($db_driver) {
            case 'pdo_mysql':
                return new MySqlPlatform();
            case 'pdo_sqlsrv':
                return new SQLServerPlatform();
            default:
                throw new InvalidArgumentException('Driver not supported: ' . $db_driver);
        }
    }

}
