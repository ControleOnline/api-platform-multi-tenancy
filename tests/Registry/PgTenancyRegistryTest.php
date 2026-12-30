<?php

namespace ControleOnline\Tests\Registry;

use ControleOnline\Registry\PgTenancyRegistry;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PgTenancyRegistryTest extends TestCase
{
    private function seal(string $plain, string $key): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return $nonce . sodium_crypto_secretbox($plain, $nonce, $key);
    }

    public function testDecryptRoundTripAndWrongKey(): void
    {
        $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $registry = new PgTenancyRegistry(['TENANCY_PG_KEY' => base64_encode($key)]);

        $this->assertSame('s3gredo', $registry->decrypt($this->seal('s3gredo', $key)));

        $other = new PgTenancyRegistry(['TENANCY_PG_KEY' => base64_encode(random_bytes(32))]);
        $this->expectException(RuntimeException::class);
        $other->decrypt($this->seal('s3gredo', $key));
    }

    public function testInvalidKeyIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        (new PgTenancyRegistry(['TENANCY_PG_KEY' => 'curta']))->decrypt(str_repeat('x', 40));
    }

    public function testQueriesRunAgainstInjectedConnection(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('ATTACH DATABASE \':memory:\' AS public');
        $pdo->exec('CREATE TABLE public.servers (id INTEGER PRIMARY KEY, host TEXT, db_name TEXT, port INT, "user" TEXT, driver TEXT, db_instance TEXT, password BLOB)');
        $pdo->exec('CREATE TABLE public.tenancies (id INTEGER PRIMARY KEY, server_id INT, app_host TEXT)');
        $key = random_bytes(32);
        $st = $pdo->prepare('INSERT INTO public.servers VALUES (1, "db.local", "erp", 3306, "u", "pdo_mysql", NULL, ?)');
        $st->bindValue(1, $this->seal('pw', $key), PDO::PARAM_LOB);
        $st->execute();
        $pdo->exec('INSERT INTO public.tenancies VALUES (1, 1, "a.example.com"), (2, 1, "b.example.com")');

        $registry = new PgTenancyRegistry(['TENANCY_PG_KEY' => base64_encode($key)], $pdo);

        $this->assertSame(['a.example.com', 'b.example.com'], $registry->getAllDomains());
        $this->assertSame(['a.example.com' => 1], $registry->getServerIdsForDomains(['a.example.com', 'x']));
        $this->assertFalse($registry->getDbData('x.example.com'));
        $data = $registry->getDbData('a.example.com');
        $this->assertSame('pw', $data['db_password']);
        $this->assertSame('erp', $data['db_name']);
        $this->assertSame('db.local', $registry->getTenantConnectionInfo('b.example.com')['db_host']);
    }
}
