<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\DatabaseSwitchService;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseSwitchLocalhostTest extends TestCase
{
    private ?string $secret = null;

    protected function setUp(): void
    {
        $this->secret = $_ENV['TENANCY_SECRET'] ?? null;
        $_ENV['TENANCY_SECRET'] = 'test';
        (new \ReflectionProperty(DatabaseSwitchService::class, 'originalDbParams'))->setValue(null, null);
    }

    protected function tearDown(): void
    {
        unset($_ENV['TENANCY_LOCALHOST_HOST'], $_ENV['TENANCY_SECRET']);
        if ($this->secret !== null) {
            $_ENV['TENANCY_SECRET'] = $this->secret;
        }
        (new \ReflectionProperty(DatabaseSwitchService::class, 'originalDbParams'))->setValue(null, null);
    }

    #[DataProvider('hosts')]
    public function testTenantHostUsedToConnect(string $registered, ?string $override, string $expected): void
    {
        if ($override !== null) {
            $_ENV['TENANCY_LOCALHOST_HOST'] = $override;
        }

        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn([
            'db_host' => $registered,
            'db_name' => 'tenant',
            'db_port' => 3306,
            'db_user' => 'app',
            'db_driver' => 'pdo_mysql',
            'db_instance' => null,
            'db_password' => 'x',
        ]);
        // Real constructor: the service rebuilds this same object to switch databases.
        $connection = new class($result) extends Connection {
            private static Result $row;

            public function __construct(mixed ...$args)
            {
                if ($args[0] instanceof Result) {
                    self::$row = $args[0];
                    $args = [
                        ['driver' => 'pdo_mysql', 'host' => 'registry.example.com'],
                        new \Doctrine\DBAL\Driver\PDO\MySQL\Driver(),
                        new Configuration(),
                    ];
                }
                parent::__construct(...$args);
            }

            public function executeQuery(string $sql, array $params = [], array $types = [], $qcp = null): Result
            {
                return self::$row;
            }
        };

        $service = new DatabaseSwitchService($connection);
        $service->switchDatabaseByDomain('mcp.controleonline.com');
        self::assertSame($expected, $connection->getParams()['host']);

        $service->switchBackToOriginalDatabase();
        self::assertSame('registry.example.com', $connection->getParams()['host']);
    }

    public static function hosts(): iterable
    {
        yield 'no override keeps localhost' => ['localhost', null, 'localhost'];
        yield 'empty override keeps localhost' => ['localhost', ' ', 'localhost'];
        yield 'localhost is replaced' => ['localhost', 'db.example.com', 'db.example.com'];
        yield 'case and spaces are ignored' => [' LocalHost ', 'db.example.com', 'db.example.com'];
        yield 'loopback IP is replaced' => ['127.0.0.1', 'db.example.com', 'db.example.com'];
        yield 'remote host is never replaced' => ['tenant.example.com', 'db.example.com', 'tenant.example.com'];
    }
}
