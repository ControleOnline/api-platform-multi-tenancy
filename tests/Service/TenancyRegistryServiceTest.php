<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\TenancyRegistryService;
use ControleOnline\Service\TenancyServerRegistry;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class TenancyRegistryServiceTest extends TestCase
{
    private array $statements = [];

    public function testCreatesTenancyOnRegisteredServerWithoutConnectionFieldsOrPassword(): void
    {
        $saved = $this->service(registeredServers: [3])->discover([
            'appHost' => 'https://act.controleonline.com/',
            'serverId' => '3',
            'installationStatus' => 'installed',
        ]);

        self::assertSame(99, $saved['id']);
        self::assertCount(1, $this->statements);
        [$sql, $params] = $this->statements[0];
        self::assertStringStartsWith('INSERT INTO `tenancies`', trim($sql));
        self::assertSame(['app_host' => 'act.controleonline.com', 'server_id' => 3, 'installation_status' => 'installed'], $params);
        $this->assertServersUntouched();
    }

    public function testRejectsUnknownServer(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('server_id does not match a registered server.');

        $this->service(registeredServers: [3])->discover(['appHost' => 'act.controleonline.com', 'serverId' => 8]);
    }

    public function testNewConnectionStillRequiresPassword(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('db_password is required.');

        $this->service(registeredServers: [3])->discover([
            'appHost' => 'act.controleonline.com',
            'dbHost' => 'db.example.com',
            'dbName' => 'tenant',
            'dbUser' => 'tenant',
        ]);
    }

    public function testUpdateOnRegisteredServerKeepsItsCredentials(): void
    {
        $this->service(registeredServers: [3])->update(99, ['serverId' => 3, 'installationStatus' => 'installed']);

        self::assertCount(1, $this->statements);
        [$sql, $params] = $this->statements[0];
        self::assertStringStartsWith('UPDATE `tenancies`', $sql);
        self::assertSame(3, $params['server_id']);
        self::assertSame('act.controleonline.com', $params['app_host']);
        $this->assertServersUntouched();
    }

    private function assertServersUntouched(): void
    {
        foreach ($this->statements as [$sql]) {
            self::assertStringNotContainsString('`servers`', $sql);
            self::assertStringNotContainsString('AES_ENCRYPT', $sql);
        }
    }

    private function service(array $registeredServers): TenancyRegistryService
    {
        $this->statements = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            static function (string $sql, array $params = []) use ($registeredServers): mixed {
                if (str_contains($sql, 'information_schema')) {
                    return 1;
                }
                if (str_contains($sql, 'FROM `servers`')) {
                    return in_array($params['id'] ?? null, $registeredServers, true) ? $params['id'] : false;
                }

                return false;
            }
        );
        $connection->method('fetchAssociative')->willReturn([
            'id' => 99,
            'server_id' => 3,
            'app_host' => 'act.controleonline.com',
            'db_host' => 'db.internal',
            'db_name' => 'shared',
            'db_port' => 3306,
            'db_user' => 'app',
            'db_driver' => 'pdo_mysql',
            'db_instance' => null,
            'installation_status' => 'installed',
        ]);
        $connection->method('lastInsertId')->willReturn('99');
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []): int {
            $this->statements[] = [$sql, $params];

            return 1;
        });

        $switch = $this->createStub(DatabaseSwitchService::class);

        return new TenancyRegistryService($connection, $switch, new TenancyServerRegistry($connection, $switch));
    }
}
