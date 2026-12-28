<?php

namespace ControleOnline\Tests\Sso;

use ControleOnline\Sso\SsoUserInventory;
use PHPUnit\Framework\TestCase;

final class SsoUserInventoryTest extends TestCase
{
    private function user(int $id, string $username, array $roles = ['manager'], bool $enabled = true, ?string $email = null, ?string $phone = null): array
    {
        return ['user_id' => $id, 'username' => $username, 'email' => $email, 'phone' => $phone, 'enabled' => $enabled, 'roles' => $roles];
    }

    public function testSameEmailInTwoTenantsIsOneIdentityWithTwoLinks(): void
    {
        $r = SsoUserInventory::consolidate([
            'A' => ['hosts' => ['a.example'], 'users' => [$this->user(1, 'Ana@X.com')]],
            'B' => ['hosts' => ['b.example'], 'users' => [$this->user(9, 'ana@x.com', ['owner'])]],
        ]);
        self::assertSame(1, $r['summary']['identities']);
        self::assertSame(2, $r['summary']['links']);
        self::assertSame(1, $r['summary']['identities_in_multiple_tenants']);
        self::assertSame(1, $r['summary']['duplicates_merged']);
    }

    public function testCustomersWithLoginAreNotMigrated(): void
    {
        $r = SsoUserInventory::consolidate(['A' => ['hosts' => ['a.example'], 'users' => [$this->user(1, 'c@x.com', ['client']), $this->user(2, 'm@x.com', ['manager'])]]]);
        self::assertSame(1, $r['summary']['identities']);
        self::assertSame(1, $r['per_tenant']['A']['no_operable_link']);
    }

    public function testNoKeyAndDuplicateInTenantAreExceptions(): void
    {
        $r = SsoUserInventory::consolidate(['A' => ['hosts' => ['a.example'], 'users' => [
            $this->user(1, 'login-sem-email'),
            $this->user(2, 'd@x.com'),
            $this->user(3, 'other', ['manager'], true, 'D@x.com'),
        ]]]);
        self::assertSame(2, $r['summary']['exceptions']);
        self::assertSame(1, $r['summary']['identities']);
        self::assertSame(1, $r['per_tenant']['A']['no_key']);
        self::assertSame(1, $r['per_tenant']['A']['duplicate_in_tenant']);
    }

    public function testPhoneOnlyUserUsesPhoneKeyAndInactiveBecomesRevokedLink(): void
    {
        $r = SsoUserInventory::consolidate(['A' => ['hosts' => ['a.example'], 'users' => [$this->user(1, 'x', ['employee'], false, null, '11987654321')]]]);
        $identity = array_values($r['identities'])[0];
        self::assertSame('phone', $identity['type']);
        self::assertSame('+5511987654321', $identity['value']);
        self::assertSame('revoked', $identity['links']['A']['status']);
    }

    public function testEmailFromPeopleIsUsedWhenUsernameIsNotAnEmail(): void
    {
        self::assertSame(['type' => 'email', 'value' => 'p@x.com'], SsoUserInventory::loginKey($this->user(1, 'plainuser', [], true, 'P@x.com')));
    }
}
