<?php

namespace ControleOnline\Tests\Registry;

use ControleOnline\Registry\PgCronJobStore;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PgRegistryFixture.php';

final class PgCronJobStoreTest extends TestCase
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

    public function testCreateUpdateAndDelete(): void
    {
        $store = new PgCronJobStore($this->registryEnv, $this->pdo);
        $job = [
            'scope' => 'master', 'title' => 'Instalador', 'description' => 'Instala tenants', 'enabled' => true,
            'cron_expression' => '* * * * *', 'command' => 'tenant:install:pending', 'arguments' => '["--limit=3"]',
        ];
        $id = $store->create($job);

        $row = $store->get($id);
        self::assertSame('* * * * *', $row['cronExpression']);
        self::assertTrue((bool) $row['enabled']);
        self::assertSame(['--limit=3'], json_decode($row['arguments'], true));
        self::assertNull($row['lastStatus']);

        $store->update($id, ['enabled' => false, 'title' => 'Parado'] + $job);
        self::assertFalse((bool) $store->list()[0]['enabled']);
        self::assertSame('Parado', $store->list()[0]['title']);

        $store->delete($id);
        self::assertSame([], $store->list());
        self::assertFalse($store->get($id));
    }
}
