<?php

namespace ControleOnline\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\MultiTenancy\Version20260729173000;
use DoctrineMigrations\MultiTenancy\Version20261229180000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * api-platform-multi-tenancy#67: the scheduler stops restarting the WebSocket server (replaced by Firebase).
 */
final class WebsocketCronDisabledTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        foreach (['Version20260729173000', 'Version20261229180000'] as $class) {
            require_once dirname(__DIR__, 2) . '/migrations/' . $class . '.php';
        }
    }

    public function testDisablesTheWebsocketCronJob(): void
    {
        $migration = new Version20261229180000($this->connection(tableExists: true), new NullLogger());
        $migration->up(new Schema());

        $sql = $migration->getSql();
        self::assertCount(1, $sql);
        self::assertStringContainsString('UPDATE `cron_jobs` SET `enabled` = 0', $sql[0]->getStatement());
        self::assertSame(['command' => 'websocket:start'], $sql[0]->getParameters());
    }

    public function testSkipsWithoutTheCronJobsTable(): void
    {
        $migration = new Version20261229180000($this->connection(tableExists: false), new NullLogger());
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
    }

    public function testFreshInstallsNoLongerSeedTheWebsocketCronJob(): void
    {
        $migration = new Version20260729173000($this->connection(tableExists: false), new NullLogger());
        $jobs = (new \ReflectionMethod($migration, 'getDefaultCronJobs'))->invoke($migration);

        self::assertNotContains('websocket:start', array_column($jobs, 'command'));
        self::assertContains('tenant:messenger:consume', array_column($jobs, 'command'));
    }

    private function connection(bool $tableExists): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('fetchOne')->willReturn($tableExists ? 1 : 0);

        return $connection;
    }
}
