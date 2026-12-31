<?php

namespace ControleOnline\Registry;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

/**
 * Connection to the tenancy registry in the Supabase Postgres, independent of Doctrine
 * (whose connection is re-pointed to tenant databases). Used only with TENANCY_REGISTRY=pgsql.
 *
 * Env: TENANCY_PG_HOST, TENANCY_PG_PORT (5432 session pooler, 6543 transaction pooler),
 * TENANCY_PG_NAME (postgres), TENANCY_PG_USER, TENANCY_PG_PASSWORD, TENANCY_PG_SSLMODE (require),
 * TENANCY_PG_SCHEMA (public), TENANCY_PG_KEY (base64, 32 bytes, sodium secretbox).
 */
class PgRegistryConnection
{
    private static ?self $shared = null;

    private ?PDO $pdo;
    private readonly bool $injected;
    private readonly string $schema;

    /** @param array<string,string>|null $env */
    public function __construct(private ?array $env = null, ?PDO $pdo = null)
    {
        $this->pdo = $pdo;
        $this->injected = $pdo !== null;
        $this->schema = preg_replace('/[^a-z0-9_]/i', '', $this->env('TENANCY_PG_SCHEMA', 'public')) ?: 'public';
    }

    public static function enabled(): bool
    {
        return strtolower((string) ($_ENV['TENANCY_REGISTRY'] ?? $_SERVER['TENANCY_REGISTRY'] ?? getenv('TENANCY_REGISTRY') ?: 'mysql')) === 'pgsql';
    }

    /** One connection per process: the free pooler allows few sessions. */
    public static function shared(): self
    {
        return self::$shared ??= new self();
    }

    public function close(): void
    {
        if (!$this->injected) {
            $this->pdo = null;
        }
    }

    /**
     * Reads reconnect once, because workers outlive idle connections closed by the pooler.
     *
     * @param array<int|string,mixed> $params
     * @return list<array<string,mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        try {
            return $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $exception) {
            if ($this->injected || $this->pdo === null || !$this->isConnectionLost($exception)) {
                throw $exception;
            }
            $this->close();

            return $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    /** @return array<string,mixed>|false */
    public function fetchOne(string $sql, array $params = []): array|false
    {
        return $this->fetchAll($sql, $params)[0] ?? false;
    }

    /** Never retried: the statement may have been applied before the connection dropped. */
    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /** Runs an INSERT ... RETURNING id. */
    public function insert(string $sql, array $params = []): int
    {
        return (int) $this->run($sql, $params)->fetchAll(PDO::FETCH_COLUMN)[0];
    }

    /** Stored format: nonce(24) || ciphertext, same as scripts/mysql-to-pgsql/convert.php. */
    public function encrypt(string $plain): PgBinary
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return new PgBinary($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key()));
    }

    public function decrypt(mixed $stored): string
    {
        $stored = (string) (is_resource($stored) ? stream_get_contents($stored) : $stored);
        $key = $this->key();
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

    private function key(): string
    {
        $key = base64_decode($this->env('TENANCY_PG_KEY'), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('TENANCY_PG_KEY must be base64 of 32 bytes.');
        }

        return $key;
    }

    /** `{schema}` in the SQL is the registry schema. */
    private function run(string $sql, array $params): PDOStatement
    {
        $statement = $this->pdo()->prepare(str_replace('{schema}', $this->schema, $sql));
        foreach ($params as $name => $value) {
            [$value, $type] = match (true) {
                $value instanceof PgBinary => [$value->bytes, PDO::PARAM_LOB],
                is_bool($value) => [$value, PDO::PARAM_BOOL],
                is_int($value) => [$value, PDO::PARAM_INT],
                $value === null => [null, PDO::PARAM_NULL],
                default => [(string) $value, PDO::PARAM_STR],
            };
            $statement->bindValue(is_int($name) ? $name + 1 : $name, $value, $type);
        }
        $statement->execute();

        return $statement;
    }

    private function isConnectionLost(PDOException $exception): bool
    {
        $state = (string) $exception->getCode();

        return str_starts_with($state, '08') || str_starts_with($state, '57P')
            || preg_match('/server closed the connection|connection.*(lost|closed|reset)|no connection to the server/i', $exception->getMessage()) === 1;
    }

    private function pdo(): PDO
    {
        if ($this->pdo) {
            return $this->pdo;
        }
        $port = $this->env('TENANCY_PG_PORT', '5432');

        return $this->pdo = new PDO(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s;sslmode=%s;connect_timeout=5',
                $this->env('TENANCY_PG_HOST'),
                $port,
                $this->env('TENANCY_PG_NAME', 'postgres'),
                $this->env('TENANCY_PG_SSLMODE', 'require')
            ),
            $this->env('TENANCY_PG_USER'),
            $this->env('TENANCY_PG_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                // The transaction pooler has no server-side prepared statements.
                PDO::ATTR_EMULATE_PREPARES => $port === '6543',
            ]
        );
    }

    private function env(string $name, string $default = ''): string
    {
        if ($this->env !== null && isset($this->env[$name])) {
            return (string) $this->env[$name];
        }

        return (string) ($_ENV[$name] ?? $_SERVER[$name] ?? (getenv($name) ?: $default));
    }
}
