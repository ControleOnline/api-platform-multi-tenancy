<?php

namespace ControleOnline\Tests\Registry;

use ControleOnline\Registry\PgRegistryConnection;
use ControleOnline\Registry\PgTenancyRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/PgRegistryFixture.php';

final class PgTenancyRegistryTest extends TestCase
{
    use PgRegistryFixture;

    protected function setUp(): void
    {
        $this->createRegistry();
    }

    protected function tearDown(): void
    {
        $this->dropRegistry();
    }

    public function testDecryptRoundTripAndWrongKey(): void
    {
        $sealed = (new PgRegistryConnection($this->registryEnv))->encrypt('s3gredo')->bytes;
        self::assertSame('s3gredo', (new PgTenancyRegistry($this->registryEnv))->decrypt($sealed));

        $this->expectException(RuntimeException::class);
        (new PgTenancyRegistry(['TENANCY_PG_KEY' => base64_encode(random_bytes(32))]))->decrypt($sealed);
    }

    public function testInvalidKeyIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        (new PgTenancyRegistry(['TENANCY_PG_KEY' => 'curta']))->decrypt(str_repeat('x', 40));
    }

    public function testLookups(): void
    {
        $store = $this->store();
        $first = $this->addServer($store);
        $second = $this->addServer($store, 'other.local');
        $store->create('a.example.com', $first, 'installed');
        $store->create('b.example.com', $first, 'pending');
        $store->create('c.example.com', $second, 'installed');
        $registry = new PgTenancyRegistry($this->registryEnv, $this->pdo);

        self::assertSame(['a.example.com', 'b.example.com', 'c.example.com'], $registry->getAllDomains());
        self::assertSame(['a.example.com', 'c.example.com'], array_column($registry->getAllTenantDomains(), 'app_host'));
        self::assertSame(['a.example.com' => $first], $registry->getServerIdsForDomains(['A.example.com', 'x']));
        self::assertSame(['a.example.com,b.example.com', 'c.example.com'], array_column($registry->getHostsByServer(), 'hosts'));
        self::assertFalse($registry->getDbData('x.example.com'));
        $data = $registry->getDbData('A.Example.com');
        self::assertSame(['pw', 'erp', 3306], [$data['db_password'], $data['db_name'], (int) $data['db_port']]);
        self::assertSame('db.local', $registry->getTenantConnectionInfo('b.example.com')['db_host']);
        self::assertSame('app', $registry->findServerByDomain('a.example.com')['server_user']);
        self::assertSame($first, (int) $registry->findTenantByDomain('b.example.com')['server_id']);
        self::assertNull($registry->findTenantByDomain('x.example.com'));
        self::assertSame(['a.example.com', 'c.example.com'], array_column($registry->findInstalledTenants(), 'app_host'));
        self::assertSame(['c.example.com'], array_column($registry->findInstalledTenants($second), 'app_host'));
    }
}
