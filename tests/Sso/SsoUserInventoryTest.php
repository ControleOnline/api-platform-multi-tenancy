<?php

namespace ControleOnline\Tests\Sso;

use ControleOnline\Sso\SsoEmailRule;
use ControleOnline\Sso\SsoUserInventory;
use PHPUnit\Framework\TestCase;

final class SsoUserInventoryTest extends TestCase
{
    private function user(int $id, string $username, array $roles = ['manager'], bool $enabled = true, ?string $email = null, int $people = 0, string $type = 'F'): array
    {
        return ['user_id' => $id, 'username' => $username, 'email' => $email, 'people_id' => $people ?: $id, 'people_type' => $type, 'enabled' => $enabled, 'roles' => $roles];
    }

    private function tenant(array $users, string $host = 'a.example', string $id = '1'): array
    {
        return ['hosts' => [$host], 'tenant_id' => $id, 'users' => $users];
    }

    public function testSameEmailInTwoTenantsIsOneIdentityWithTwoLinks(): void
    {
        $r = SsoUserInventory::consolidate([
            'A' => $this->tenant([$this->user(1, 'Ana@X.com')]),
            'B' => $this->tenant([$this->user(9, 'ana@x.com', ['owner'])], 'b.example', '2'),
        ]);
        self::assertSame(1, $r['summary']['identities']);
        self::assertSame(2, $r['summary']['links_users']);
        self::assertSame(1, $r['summary']['identities_in_multiple_tenants']);
        self::assertSame(1, $r['summary']['duplicates_merged_by_email']);
    }

    public function testNobodyIsLeftOutUsersWithoutPeopleLinkBecomePlainUsers(): void
    {
        $r = SsoUserInventory::consolidate(['A' => $this->tenant([
            $this->user(1, 'c@x.com', ['client']),
            $this->user(2, 'sem@x.com', []),
            $this->user(3, 'm@x.com', ['manager']),
        ])]);
        self::assertSame(3, $r['summary']['users_total']);
        self::assertSame(3, $r['summary']['users_migrated']);
        self::assertSame(0, $r['summary']['users_left_out']);
        self::assertSame(1, $r['summary']['without_people_link_migrated_as_plain_user']);
        self::assertSame(2, $r['summary']['plain_user_no_company']);
        self::assertSame(1, $r['summary']['with_company_access']);
        self::assertSame('user', $r['identities']['sem@x.com']['links'][0]['role']);
        self::assertSame('manager', $r['identities']['m@x.com']['links'][0]['role']);
    }

    public function testLoginThatIsNotAnEmailGetsTheTechnicalEmailOrThePersonEmail(): void
    {
        $r = SsoUserInventory::consolidate(['A' => $this->tenant([
            $this->user(1, 'João Silva'),
            $this->user(2, 'login2', ['manager'], true, 'Pessoa@X.com'),
        ], 'a.example', '3')]);
        self::assertArrayHasKey('joao-silva.3@usuarios.controleonline.com', $r['identities']);
        self::assertTrue($r['identities']['joao-silva.3@usuarios.controleonline.com']['technical']);
        self::assertSame('João Silva', $r['identities']['joao-silva.3@usuarios.controleonline.com']['links'][0]['legacy_login']);
        self::assertArrayHasKey('pessoa@x.com', $r['identities']);
        self::assertSame(1, $r['summary']['identities_technical_email']);
        foreach (array_keys($r['identities']) as $email) {
            self::assertTrue(SsoEmailRule::isValid($email), $email);
        }
    }

    public function testTechnicalCollisionsAreDeduped(): void
    {
        $r = SsoUserInventory::consolidate(['A' => $this->tenant([$this->user(1, 'Joao Silva'), $this->user(2, 'joao.silva'), $this->user(3, 'JOAO-SILVA')], 'a.example', '3')]);
        self::assertSame(3, $r['summary']['identities']);
        self::assertSame(3, $r['summary']['identities_technical_email']);
    }

    public function testSameLoginSamePersonIsOneIdentityWithSeveralLinks(): void
    {
        $r = SsoUserInventory::consolidate(['A' => $this->tenant([$this->user(1, 'd@x.com', ['manager'], true, null, 50), $this->user(2, 'other', ['manager'], true, 'D@x.com', 50)])]);
        self::assertSame(1, $r['summary']['identities']);
        self::assertSame(2, $r['summary']['links_users']);
        self::assertSame(1, $r['summary']['same_login_same_person']);
        self::assertSame(0, $r['summary']['same_login_other_person_review']);
        self::assertSame(['active', 'active'], array_column($r['identities']['d@x.com']['links'], 'status'));
    }

    public function testSameLoginOtherPersonGoesToReviewAndOnlyFirstKeepsAccess(): void
    {
        $r = SsoUserInventory::consolidate(['A' => $this->tenant([$this->user(1, 'd@x.com', ['manager'], true, null, 50), $this->user(2, 'x', ['manager'], true, 'd@x.com', 51)])]);
        self::assertSame(1, $r['summary']['same_login_other_person_review']);
        self::assertSame(['active', 'review'], array_column($r['identities']['d@x.com']['links'], 'status'));
        self::assertSame([['tenant' => 'A', 'user_id' => 2, 'reason' => 'mesmo_login_pessoas_diferentes']], $r['exceptions']);
        self::assertStringNotContainsString('d@x.com', json_encode($r['summary']));
    }

    public function testInactiveBecomesRevokedAndEveryHostGetsALinkSource(): void
    {
        $r = SsoUserInventory::consolidate(['A' => ['hosts' => ['a.example', 'b.example'], 'tenant_id' => '4', 'users' => [$this->user(1, 'x@y.com', ['employee'], false)]]]);
        $link = $r['identities']['x@y.com']['links'][0];
        self::assertSame('revoked', $link['status']);
        self::assertSame(['a.example', 'b.example'], $link['hosts']);
        self::assertSame('4', $link['tenant_id']);
    }

    public function testUsersOnLegalPersonAreCountedForReviewButMigrated(): void
    {
        $r = SsoUserInventory::consolidate(['A' => $this->tenant([$this->user(1, 'j@x.com', ['owner'], true, null, 0, 'J')])]);
        self::assertSame(1, $r['summary']['users_on_juridica_people']);
        self::assertSame(1, $r['summary']['users_migrated']);
    }

    private function withEmails(array $user, array $emails, array $companies = []): array
    {
        $user['emails'] = array_map(static fn ($e): array => is_array($e) ? $e : ['email' => $e, 'confirmed' => true], $emails);
        $user['companies'] = $companies;

        return $user;
    }

    /** Luiz 28/12 23:53: three e-mails of the same person = one central id, same tenants. */
    public function testThreeEmailsOfOnePersonAreOneIdentityWithTheSameTenants(): void
    {
        $r = SsoUserInventory::consolidate([
            'A' => $this->tenant([$this->withEmails($this->user(1, 'luiz.kim@controleonline.com', ['owner'], true, null, 10), ['luiz.kim@controleonline.com', 'luizkim@gmail.com'])]),
            'B' => $this->tenant([$this->withEmails($this->user(7, 'luiz.kim@jaguncos.com.br', ['owner'], true, null, 70), ['luiz.kim@jaguncos.com.br', 'LuizKim@Gmail.com'])], 'b.example', '2'),
        ]);
        self::assertSame(1, $r['summary']['identities']);
        $identity = array_values($r['identities'])[0];
        self::assertEqualsCanonicalizing(['luiz.kim@controleonline.com', 'luizkim@gmail.com', 'luiz.kim@jaguncos.com.br'], array_column($identity['emails'], 'email'));
        self::assertSame(1, count(array_filter(array_column($identity['emails'], 'primary'))));
        self::assertSame(['A', 'B'], array_column($identity['links'], 'tenant'));
        self::assertSame(['active', 'active'], array_column($identity['links'], 'status'));
        self::assertSame(1, $r['summary']['identities_with_several_emails']);
        self::assertSame([], $r['exceptions']);
    }

    public function testUnconfirmedExtraEmailNeverJoinsTwoPeople(): void
    {
        $r = SsoUserInventory::consolidate([
            'A' => $this->tenant([$this->withEmails($this->user(1, 'a@x.com', ['owner'], true, null, 10), ['a@x.com', ['email' => 'b@x.com', 'confirmed' => false]])]),
            'B' => $this->tenant([$this->withEmails($this->user(2, 'b@x.com', ['owner'], true, null, 20), ['b@x.com'])], 'b.example', '2'),
        ]);
        self::assertSame(2, $r['summary']['identities']);
        self::assertSame(['a@x.com'], array_column($r['identities']['a@x.com']['emails'], 'email'));
    }

    public function testUnconfirmedEmailInSeveralTenantsGoesToReviewUnlessTheCoordinatorMergesIt(): void
    {
        $tenants = [
            'A' => $this->tenant([$this->withEmails($this->user(1, 'ana@x.com', ['owner'], true, null, 10), ['ana@x.com'])]),
            'B' => $this->tenant([$this->withEmails($this->user(5, 'ana@x.com', ['manager'], true, null, 50), [['email' => 'ana@x.com', 'confirmed' => false]])], 'b.example', '2'),
        ];
        $strict = SsoUserInventory::consolidate($tenants);
        self::assertSame(['active', 'review'], array_column($strict['identities']['ana@x.com']['links'], 'status'));
        self::assertSame([['tenant' => 'B', 'user_id' => 5, 'reason' => SsoUserInventory::REASON_UNVERIFIED]], $strict['exceptions']);
        self::assertSame(1, $strict['summary']['unverified_multi_tenant_review']);

        $merged = SsoUserInventory::consolidate($tenants, true);
        self::assertSame(['active', 'active'], array_column($merged['identities']['ana@x.com']['links'], 'status'));
        self::assertSame(1, $merged['summary']['unverified_multi_tenant_merged']);
        self::assertSame([], $merged['exceptions']);
    }

    public function testConfirmedSecondaryEmailOfAnotherPersonInTheSameTenantGoesToReview(): void
    {
        $r = SsoUserInventory::consolidate(['A' => $this->tenant([
            $this->withEmails($this->user(1, 'a@x.com', ['owner'], true, null, 10), ['a@x.com', 'shared@x.com']),
            $this->withEmails($this->user(2, 'shared@x.com', ['owner'], true, null, 20), ['shared@x.com']),
        ])]);
        self::assertSame(1, $r['summary']['identities']);
        self::assertSame(['active', 'review'], array_column(array_values($r['identities'])[0]['links'], 'status'));
        self::assertSame(SsoUserInventory::REASON_OTHER_PERSON, $r['exceptions'][0]['reason']);
    }

    public function testOnlyOperableCompaniesAreCarriedToTheLink(): void
    {
        $r = SsoUserInventory::consolidate(['A' => $this->tenant([
            $this->withEmails($this->user(1, 'a@x.com', ['owner', 'client'], true, null, 10), ['a@x.com'], [['people_id' => 100, 'role' => 'owner'], ['people_id' => 200, 'role' => 'client'], ['people_id' => 100, 'role' => 'manager']]),
        ])]);
        self::assertSame([['people_id' => 100, 'role' => 'owner']], $r['identities']['a@x.com']['links'][0]['companies']);
        self::assertSame(1, $r['summary']['company_links']);
    }

    public function testConfirmedEmailIsPreferredAsPrimary(): void
    {
        $r = SsoUserInventory::consolidate(['A' => $this->tenant([
            $this->withEmails($this->user(1, 'old@x.com', ['owner'], true, null, 10), [['email' => 'old@x.com', 'confirmed' => false], 'new@x.com']),
        ])]);
        self::assertSame(['new@x.com'], array_keys($r['identities']));
        self::assertSame(['new@x.com', 'old@x.com'], array_column($r['identities']['new@x.com']['emails'], 'email'));
    }

    public function testEmailRuleAndTechnicalEmail(): void
    {
        self::assertSame('joao.3@usuarios.controleonline.com', SsoEmailRule::technical('JOAO', '3'));
        self::assertTrue(SsoEmailRule::isValid(SsoEmailRule::technical(str_repeat('é', 120), '12', '9')));
        self::assertFalse(SsoEmailRule::isValid('Ana@x.com'));
        self::assertFalse(SsoEmailRule::isValid('a b@x.com'));
        self::assertSame('p@x.com', SsoUserInventory::loginEmail($this->user(1, 'plainuser', [], true, 'P@x.com'), '1')['email']);
    }
}
