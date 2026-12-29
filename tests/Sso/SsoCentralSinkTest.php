<?php

namespace ControleOnline\Tests\Sso;

use ControleOnline\Sso\SsoCentralSink;
use PHPUnit\Framework\TestCase;

final class SsoCentralSinkTest extends TestCase
{
    /** @var list<array{sql:string,params:array}> */
    private array $log = [];

    /** PDO double that records every prepared statement and its parameters (no database). */
    private function pdo(): \PDO
    {
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('commit')->willReturn(true);
        $pdo->method('prepare')->willReturnCallback(function (string $sql): \PDOStatement {
            $st = $this->createStub(\PDOStatement::class);
            $st->method('execute')->willReturnCallback(function (?array $params = null) use ($sql): bool {
                $this->log[] = ['sql' => $sql, 'params' => $params ?? []];

                return true;
            });
            $st->method('fetchAll')->willReturn([]);
            $st->method('fetchColumn')->willReturn(str_contains($sql, 'sso_tenant_link') ? 7 : 'identity-1');
            $st->method('rowCount')->willReturn(1);

            return $st;
        });

        return $pdo;
    }

    private function sink(): SsoCentralSink
    {
        return new class([], $this->pdo()) extends SsoCentralSink {
            protected function createAuthUser(string $email, string $batch): string
            {
                return 'auth-1';
            }

            protected function adminRequest(string $method, string $path, ?array $body = null): array
            {
                return [];
            }
        };
    }

    /** @return list<array> parameters of every sso_identity_email insert, keyed by e-mail */
    private function emailInserts(): array
    {
        $rows = [];
        foreach ($this->log as $entry) {
            if (str_starts_with(ltrim($entry['sql']), 'INSERT INTO sso_identity_email')) {
                [, $email, $auth, $primary, $verified, $source] = $entry['params'];
                $rows[$email] = ['auth' => $auth, 'primary' => $primary, 'verified' => $verified, 'source' => $source];
            }
        }

        return $rows;
    }

    public function testOnlyConfirmedEmailsAreStoredAsVerified(): void
    {
        $this->sink()->apply([[
            'email' => 'ana@x.com',
            'technical' => false,
            'emails' => [
                ['email' => 'ana@x.com', 'technical' => false, 'verified' => true, 'primary' => true],
                ['email' => 'login-nao-confirmado@x.com', 'technical' => false, 'verified' => false, 'primary' => false],
            ],
            'links' => [],
        ]], 'b1');

        $rows = $this->emailInserts();
        self::assertSame('true', $rows['ana@x.com']['verified']);
        self::assertSame('false', $rows['login-nao-confirmado@x.com']['verified'], 'an unconfirmed login must not get verified_at');
        self::assertSame('auth-1', $rows['ana@x.com']['auth']);
        self::assertNull($rows['login-nao-confirmado@x.com']['auth']);
        self::assertSame('migration:b1', $rows['login-nao-confirmado@x.com']['source']);
        $insert = current(array_filter($this->log, static fn (array $e): bool => str_contains($e['sql'], 'INSERT INTO sso_identity_email')));
        self::assertStringContainsString('CASE WHEN ? THEN now() END', $insert['sql']);
    }

    public function testUnconfirmedLoginOfANewIdentityIsPrimaryButNotVerified(): void
    {
        $row = SsoCentralSink::emailRow(['email' => 'so@x.com', 'technical' => false, 'verified' => false, 'primary' => true], true, 'auth-9', 'b1');
        self::assertTrue($row['is_primary']);
        self::assertSame('auth-9', $row['auth_user_id']);
        self::assertFalse($row['verified']);
    }

    public function testTechnicalEmailIsPlatformOwnedAndCarriesTheBatch(): void
    {
        $row = SsoCentralSink::emailRow(['email' => 'joao.3@usuarios.controleonline.com', 'technical' => true, 'verified' => false, 'primary' => false], false, null, 'b1');
        self::assertTrue($row['verified']);
        self::assertFalse($row['is_primary']);
        self::assertNull($row['auth_user_id']);
        self::assertSame('migration:b1:technical', $row['source']);
    }

    public function testEmailsAddedToAnExistingIdentityAreNeverPrimary(): void
    {
        $row = SsoCentralSink::emailRow(['email' => 'a@x.com', 'technical' => false, 'verified' => true, 'primary' => true], false, 'auth-1', 'b1');
        self::assertFalse($row['is_primary']);
        self::assertNull($row['auth_user_id']);
    }

    public function testRollbackRemovesSecondaryTechnicalEmailsOfTheBatch(): void
    {
        $this->sink()->rollback('b1');

        $delete = current(array_filter($this->log, static fn (array $e): bool => str_starts_with($e['sql'], 'DELETE FROM sso_identity_email')));
        self::assertNotFalse($delete);
        self::assertStringContainsString('source IN (?, ?) AND NOT is_primary', $delete['sql']);
        self::assertSame(['migration:b1', 'migration:b1:technical'], $delete['params']);
    }
}
