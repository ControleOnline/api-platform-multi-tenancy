<?php

namespace ControleOnline\Registry;

use PDO;
use RuntimeException;

/**
 * Leitura do registro de tenants (tenancies/servers) no Postgres do Supabase.
 *
 * Conexao propria via pdo_pgsql, independente da conexao Doctrine (que e
 * reapontada para o banco do tenant). Ativada por TENANCY_REGISTRY=pgsql.
 *
 * Env: TENANCY_PG_HOST, TENANCY_PG_PORT (5432), TENANCY_PG_NAME (postgres),
 * TENANCY_PG_USER, TENANCY_PG_PASSWORD, TENANCY_PG_SSLMODE (require),
 * TENANCY_PG_SCHEMA (public), TENANCY_PG_KEY (base64, 32 bytes, sodium secretbox).
 */
class PgTenancyRegistry
{
    private ?PDO $pdo = null;
    private string $schema;

    /** @param array<string,string>|null $env */
    public function __construct(private ?array $env = null, ?PDO $pdo = null)
    {
        $this->pdo = $pdo;
        $this->schema = preg_replace('/[^a-z0-9_]/i', '', $this->env('TENANCY_PG_SCHEMA', 'public')) ?: 'public';
    }

    public static function enabled(): bool
    {
        return strtolower((string) ($_ENV['TENANCY_REGISTRY'] ?? $_SERVER['TENANCY_REGISTRY'] ?? getenv('TENANCY_REGISTRY') ?: 'mysql')) === 'pgsql';
    }

    /** @return array<string,mixed>|false */
    public function getDbData(string $domain): array|false
    {
        $row = $this->fetchOne(
            'SELECT s.host AS db_host, s.db_name, s.port AS db_port, s."user" AS db_user,
                    s.driver AS db_driver, s.db_instance, s.password AS db_password
             FROM %s.tenancies t INNER JOIN %s.servers s ON s.id = t.server_id
             WHERE t.app_host = :app_host',
            ['app_host' => $domain]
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
        return array_column($this->fetchAll('SELECT app_host FROM %s.tenancies'), 'app_host');
    }

    /** @return list<array<string,mixed>> */
    public function getAllTenantDomains(): array
    {
        return $this->fetchAll(
            "SELECT MIN(id) AS tenant_id, MIN(app_host) AS app_host, server_id
             FROM %s.tenancies WHERE TRIM(COALESCE(app_host, '')) <> ''
             GROUP BY server_id ORDER BY MIN(id) ASC"
        );
    }

    /** @return array<string,int> */
    public function getServerIdsForDomains(array $domains): array
    {
        if ($domains === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($domains), '?'));
        $stmt = $this->pdo()->prepare(sprintf(
            'SELECT app_host, server_id FROM %s.tenancies WHERE app_host IN (%s) AND server_id IS NOT NULL',
            $this->schema,
            $in
        ));
        $stmt->execute(array_values(array_map('strval', $domains)));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['app_host']] = (int) $row['server_id'];
        }

        return $out;
    }

    /** @return array<string,mixed>|false */
    public function getTenantConnectionInfo(string $domain): array|false
    {
        return $this->fetchOne(
            'SELECT t.app_host, s.host AS db_host, s.db_name, s.port AS db_port,
                    s.driver AS db_driver, s.db_instance
             FROM %s.tenancies t INNER JOIN %s.servers s ON s.id = t.server_id
             WHERE t.app_host = :app_host LIMIT 1',
            ['app_host' => $domain]
        );
    }

    /** nonce(24) || ciphertext, como gravado por scripts/mysql-to-pgsql/convert.php */
    public function decrypt(mixed $stored): string
    {
        if (is_resource($stored)) {
            $stored = stream_get_contents($stored);
        }
        $stored = (string) $stored;
        $key = base64_decode($this->env('TENANCY_PG_KEY', ''), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('TENANCY_PG_KEY must be base64 of 32 bytes.');
        }
        if (strlen($stored) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('Registry password is malformed.');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($stored, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($stored, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $key
        );
        if ($plain === false) {
            throw new RuntimeException('Registry password could not be decrypted.');
        }

        return $plain;
    }

    private function fetchOne(string $sql, array $params = []): array|false
    {
        $stmt = $this->pdo()->prepare(sprintf($sql, $this->schema, $this->schema));
        $stmt->execute($params);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function fetchAll(string $sql): array
    {
        return $this->pdo()->query(sprintf($sql, $this->schema))->fetchAll(PDO::FETCH_ASSOC);
    }

    private function pdo(): PDO
    {
        if ($this->pdo) {
            return $this->pdo;
        }
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s;sslmode=%s;connect_timeout=5',
            $this->env('TENANCY_PG_HOST'),
            $this->env('TENANCY_PG_PORT', '5432'),
            $this->env('TENANCY_PG_NAME', 'postgres'),
            $this->env('TENANCY_PG_SSLMODE', 'require')
        );

        return $this->pdo = new PDO($dsn, $this->env('TENANCY_PG_USER'), $this->env('TENANCY_PG_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    private function env(string $name, string $default = ''): string
    {
        if ($this->env !== null && isset($this->env[$name])) {
            return (string) $this->env[$name];
        }

        return (string) ($_ENV[$name] ?? $_SERVER[$name] ?? (getenv($name) ?: $default));
    }
}
