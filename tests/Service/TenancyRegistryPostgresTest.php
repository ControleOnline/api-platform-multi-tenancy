<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Command\TenantInstallPendingCommand;
use ControleOnline\Registry\PgTenancyRegistry;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\TenancyRegistryService;
use ControleOnline\Service\TenancyServerRegistry;
use ControleOnline\Tests\Registry\PgRegistryFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

require_once __DIR__ . '/../Registry/PgRegistryFixture.php';

/** With TENANCY_REGISTRY=pgsql every registry read and write goes to Postgres and MySQL is never queried. */
final class TenancyRegistryPostgresTest extends TestCase
{
    use PgRegistryFixture;

    private const CONNECTION = ['appHost' => 'https://New.example.com/x', 'dbHost' => 'db.local', 'dbName' => 'erp', 'dbUser' => 'app'];

    protected function setUp(): void
    {
        $this->createRegistry();
    }

    protected function tearDown(): void
    {
        $this->dropRegistry();
    }

    public function testCreatesServerAndTenancyThenRotatesPassword(): void
    {
        $service = $this->service();
        $saved = $service->discover(self::CONNECTION + ['dbPassword' => 'first']);

        self::assertSame(['new.example.com', 'erp', 3306, 'pending'], [$saved['appHost'], $saved['dbName'], $saved['dbPort'], $saved['installationStatus']]);
        self::assertSame('first', $this->password('new.example.com'));

        $again = $service->discover(self::CONNECTION + ['dbPassword' => 'ignored', 'db_password' => 'second', 'installationStatus' => 'installed']);
        self::assertSame([$saved['id'], 'installed'], [$again['id'], $again['installationStatus']]);
        self::assertSame('second', $this->password('new.example.com'));

        $service->update($saved['id'], ['appHost' => 'renamed.example.com']);
        self::assertSame('second', $this->password('renamed.example.com'));
        self::assertSame('pending', $service->markPending($saved['id'])['installationStatus']);
        self::assertSame(1, $this->servers()->listServers()[0]['tenancies']);
    }

    public function testReusesRegisteredServerAndRejectsUnknown(): void
    {
        $id = $this->addServer($this->store());
        $service = $this->service();
        self::assertSame($id, $service->discover(['appHost' => 'act.example.com', 'serverId' => $id])['serverId']);

        $this->expectException(BadRequestHttpException::class);
        $service->discover(['appHost' => 'z.example.com', 'serverId' => $id + 1]);
    }

    public function testListFilters(): void
    {
        $server = $this->addServer($this->store());
        $this->store()->create('one.example.com', $server, 'installed');
        $this->store()->create('two.example.com', $server, 'pending');
        $service = $this->service();

        self::assertSame(['two.example.com', 'one.example.com'], array_column($service->list(), 'appHost'));
        self::assertSame(['one.example.com'], array_column($service->list(['search' => 'ONE.']), 'appHost'));
        self::assertSame(['two.example.com'], array_column($service->list(['installation_status' => 'pending']), 'appHost'));

        $this->expectException(NotFoundHttpException::class);
        $service->get(999);
    }

    public function testInstallerClaimsPendingAndRecordsResult(): void
    {
        $server = $this->addServer($this->store());
        foreach (['ok.example.com' => 'pending', 'bad.example.com' => 'pending', 'done.example.com' => 'installed'] as $host => $status) {
            $this->store()->create($host, $server, $status);
        }
        $installed = [];
        $migrate = new Command('tenant:migrations:migrate');
        $migrate->addOption('domain', null, InputOption::VALUE_REQUIRED)->addOption('allow-no-migration')->addOption('query-time');
        $migrate->setCode(static function (InputInterface $input) use (&$installed): int {
            $installed[] = $input->getOption('domain');

            return $input->getOption('domain') === 'ok.example.com' ? Command::SUCCESS : Command::FAILURE;
        });
        $application = new Application();
        $command = new TenantInstallPendingCommand($this->unusedMysql(), $this->createStub(DatabaseSwitchService::class), new LockFactory(new InMemoryStore()), null, $this->store());
        $application->addCommands([$migrate, $command]);

        self::assertSame(Command::FAILURE, (new CommandTester($command))->execute([]));
        self::assertSame(['ok.example.com', 'bad.example.com'], $installed);
        self::assertSame(
            ['done.example.com' => 'installed', 'bad.example.com' => 'failed', 'ok.example.com' => 'installed'],
            array_column($this->service()->list(), 'installationStatus', 'appHost')
        );
        self::assertFalse($this->store()->setStatus(1, 'installing', 'pending'), 'a tenant is claimed only once');
    }

    public function testFlagOffNeverTouchesPostgres(): void
    {
        $_ENV['TENANCY_REGISTRY'] = 'mysql';
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::atLeastOnce())->method('fetchOne')->willReturn(1);
        $connection->expects(self::once())->method('fetchAllAssociative')->willReturn([]);
        $this->addServer($this->store());

        self::assertSame([], (new TenancyServerRegistry($connection, $this->createStub(DatabaseSwitchService::class), $this->store()))->listServers());
    }

    private function password(string $host): string
    {
        return (new PgTenancyRegistry($this->registryEnv, $this->pdo))->getDbData($host)['db_password'];
    }

    private function servers(): TenancyServerRegistry
    {
        return new TenancyServerRegistry($this->unusedMysql(), $this->createStub(DatabaseSwitchService::class), $this->store());
    }

    private function service(): TenancyRegistryService
    {
        return new TenancyRegistryService($this->unusedMysql(), $this->createStub(DatabaseSwitchService::class), $this->servers(), $this->store());
    }

    private function unusedMysql(): Connection
    {
        $connection = $this->createMock(Connection::class);
        foreach (['fetchOne', 'fetchAssociative', 'fetchAllAssociative', 'executeQuery', 'executeStatement'] as $method) {
            $connection->expects(self::never())->method($method);
        }

        return $connection;
    }
}
