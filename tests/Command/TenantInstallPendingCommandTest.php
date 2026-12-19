<?php

namespace ControleOnline\Tests\Command;

use ControleOnline\Command\TenantInstallPendingCommand;
use ControleOnline\Service\DatabaseSwitchService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * api-community#535: the registry credential may lack ALTER/UPDATE in production.
 */
final class TenantInstallPendingCommandTest extends TestCase
{
    public function testMissingAlterOnMonitorColumnsWarnsAndKeepsInstalling(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            // installation_status exists, registry tables exist, monitor columns are missing
            static fn (string $sql, array $params): int => str_contains($sql, 'COLUMNS')
                ? (int) ($params[1] === 'installation_status')
                : 1
        );
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql): int {
                if (str_starts_with($sql, 'ALTER')) {
                    throw self::permissionDenied('ALTER');
                }

                return 0;
            }
        );
        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([]);
        $connection->expects(self::once())->method('executeQuery')->willReturn($result);

        $logger = $this->logger();
        $tester = $this->tester($connection, $logger);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('registry DDL skipped', $tester->getDisplay());
        self::assertStringContainsString('ALTER TABLE `servers` ADD `health_uri`', $tester->getDisplay());
        self::assertStringContainsString('no pending tenants', $tester->getDisplay());
        self::assertCount(6, $logger->records);
        self::assertSame('warning', $logger->records[0][0]);
    }

    public function testMissingInstallationStatusWithoutAlterSkipsQueueWithoutFailing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(0);
        $connection->method('executeStatement')->willThrowException(self::permissionDenied('ALTER'));
        $connection->expects(self::never())->method('executeQuery');

        $tester = $this->tester($connection, $this->logger());

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('installation_status', $tester->getDisplay());
    }

    public function testEnsureSchemaOnlyReportsIncompleteSchemaWhenAlterIsDenied(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            static fn (string $sql, array $params): int => str_contains($sql, 'COLUMNS')
                ? (int) ($params[1] === 'installation_status')
                : 1
        );
        $connection->method('executeStatement')->willThrowException(self::permissionDenied('ALTER'));

        $tester = $this->tester($connection, $this->logger());

        self::assertSame(Command::FAILURE, $tester->execute(['--ensure-schema-only' => true]));
        self::assertStringContainsString('schema incomplete', $tester->getDisplay());
    }

    public function testMissingUpdateFailsOnceWithActionableError(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('executeStatement')->willThrowException(self::permissionDenied('UPDATE'));
        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([
            ['id' => 10, 'app_host' => 'a.example.test'],
            ['id' => 11, 'app_host' => 'b.example.test'],
        ]);
        $connection->method('executeQuery')->willReturn($result);

        $logger = $this->logger();
        $tester = $this->tester($connection, $logger);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('lacks UPDATE', $tester->getDisplay());
        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0][0]);
    }

    public function testOtherDriverErrorsAreNotSwallowed(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(0);
        $connection->method('executeStatement')->willThrowException(self::driverError(1064, 'syntax error'));

        $this->expectException(DriverException::class);
        $this->tester($connection, $this->logger())->execute([]);
    }

    private function tester(Connection $connection, AbstractLogger $logger): CommandTester
    {
        $command = new TenantInstallPendingCommand(
            $connection,
            $this->createStub(DatabaseSwitchService::class),
            new LockFactory(new InMemoryStore()),
            $logger,
        );

        return new CommandTester($command);
    }

    private function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{0: string, 1: string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
    }

    private static function permissionDenied(string $command): DriverException
    {
        return self::driverError(1142, sprintf('%s command denied to user for table `tenancies`', $command));
    }

    private static function driverError(int $code, string $message): DriverException
    {
        return new DriverException(new class($message, '42000', $code) extends AbstractException {}, null);
    }
}
