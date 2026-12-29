<?php

namespace ControleOnline\Sso;

use Doctrine\DBAL\Connection;

/**
 * Inventory + consolidation of legacy users for the central login (api-platform-multi-tenancy#56).
 * Read-only on the tenant databases. Pure logic is in consolidate() so it is testable without a database.
 *
 * Owner rules (28/12/2026): EVERY user migrates (nobody is left out); a user is always a natural person
 * (people_id), the company is optional; the login is always an e-mail (technical e-mail when there is none);
 * one natural person = one central id with N e-mails (Luiz 28/12 23:53); ambiguous conflicts go to review,
 * never a blind merge.
 */
final class SsoUserInventory
{
    /** link_type values that give access to companies; client/provider/prospect/family/... never do. */
    public const OPERABLE_ROLES = ['owner', 'director', 'manager', 'admin', 'employee', 'salesman', 'franchisee', 'courier', 'professor'];

    public const REASON_OTHER_PERSON = 'mesmo_login_pessoas_diferentes';
    public const REASON_UNVERIFIED = 'email_nao_verificado_em_varios_tenants';

    /**
     * Reads one tenant database (the connection must already point to it). Three flat queries, joined in PHP,
     * so a tenant with thousands of users does not run one sub-select per user.
     *
     * @return list<array{user_id:int,username:string,people_id:int,people_type:?string,email:?string,emails:list<array{email:string,confirmed:bool}>,enabled:bool,roles:list<string>,companies:list<array{people_id:int,role:string}>}>
     */
    public static function readTenant(Connection $connection): array
    {
        $emails = [];
        foreach ($connection->fetchAllAssociative('SELECT people_id, email, confirmed FROM email WHERE people_id IS NOT NULL ORDER BY confirmed DESC, id ASC') as $row) {
            $emails[(int) $row['people_id']][] = ['email' => (string) $row['email'], 'confirmed' => (bool) $row['confirmed']];
        }
        $links = [];
        foreach ($connection->fetchAllAssociative('SELECT people_id, company_id, link_type FROM people_link WHERE enable = 1 AND people_id IS NOT NULL ORDER BY id') as $row) {
            $links[(int) $row['people_id']][] = ['company_id' => (int) $row['company_id'], 'types' => array_filter(explode(',', strtolower((string) $row['link_type'])))];
        }

        $out = [];
        foreach ($connection->fetchAllAssociative('SELECT u.id AS user_id, u.username, p.id AS people_id, p.people_type, p.enable AS enabled FROM users u INNER JOIN people p ON p.id = u.people_id ORDER BY u.id') as $row) {
            $people = (int) $row['people_id'];
            $roles = [];
            $companies = [];
            foreach ($links[$people] ?? [] as $link) {
                $roles = array_merge($roles, $link['types']);
                $role = self::pickRole($link['types']);
                if ($role !== 'user' && $link['company_id'] > 0 && !isset($companies[$link['company_id']])) {
                    $companies[$link['company_id']] = ['people_id' => $link['company_id'], 'role' => $role];
                }
            }
            $out[] = [
                'user_id' => (int) $row['user_id'],
                'username' => (string) $row['username'],
                'people_id' => $people,
                'people_type' => $row['people_type'] !== null ? (string) $row['people_type'] : null,
                'email' => $emails[$people][0]['email'] ?? null,
                'emails' => $emails[$people] ?? [],
                'enabled' => (bool) $row['enabled'],
                'roles' => array_values(array_unique($roles)),
                'companies' => array_values($companies),
            ];
        }

        return $out;
    }

    public static function normalizeEmail(?string $value): ?string
    {
        return SsoEmailRule::normalize($value);
    }

    /** Role stored in the link: first operable one, else plain `user` (logs in to the tenant, reaches no company). */
    public static function pickRole(array $roles): string
    {
        $roles = array_map(static fn ($r): string => strtolower(trim((string) $r)), $roles);
        foreach (self::OPERABLE_ROLES as $operable) {
            if (in_array($operable, $roles, true)) {
                return $operable;
            }
        }

        return 'user';
    }

    /**
     * Login e-mail of a legacy user: the username when it is an e-mail, else the e-mail of the person,
     * else a technical e-mail. The user id (`$suffix`) dedupes technical collisions.
     *
     * @return array{email:string,technical:bool}
     */
    public static function loginEmail(array $user, string $tenantId, ?string $suffix = null): array
    {
        $email = self::normalizeEmail($user['username'] ?? null) ?? self::normalizeEmail($user['email'] ?? null);
        if ($email !== null) {
            return ['email' => $email, 'technical' => false];
        }

        return ['email' => SsoEmailRule::technical((string) ($user['username'] ?? ''), $tenantId, $suffix), 'technical' => true];
    }

    /** Confirmed e-mails of the person in this tenant, normalized. Unconfirmed extra e-mails never join an identity. */
    private static function verifiedEmails(array $user): array
    {
        $out = [];
        foreach ($user['emails'] ?? [] as $row) {
            $email = self::normalizeEmail($row['email'] ?? null);
            if ($email !== null && !empty($row['confirmed'])) {
                $out[$email] = true;
            }
        }

        return array_keys($out);
    }

    /** Operable companies only: a customer/provider of the commercial chain never becomes a company. */
    private static function companies(array $user): array
    {
        $out = [];
        foreach ($user['companies'] ?? [] as $company) {
            $id = (int) ($company['people_id'] ?? 0);
            $role = strtolower(trim((string) ($company['role'] ?? '')));
            if ($id > 0 && in_array($role, self::OPERABLE_ROLES, true) && !isset($out[$id])) {
                $out[$id] = ['people_id' => $id, 'role' => $role];
            }
        }

        return array_values($out);
    }

    /**
     * Groups every legacy user into central identities.
     *
     * Grouping (union-find over e-mails): the login e-mail of each user is joined with the CONFIRMED e-mails of its
     * own person in that tenant, so a person with luiz@a, luiz@b and luiz@gmail becomes one identity with three
     * e-mails, and the same e-mail in several tenants reaches the same identity.
     *
     * Link status (fail-closed, never a blind merge):
     *  - `revoked`: the person is disabled in the tenant;
     *  - `review`:  a second, DIFFERENT person of the same tenant in the same identity (only the first keeps access);
     *  - `review`:  the identity spans several tenants and the login e-mail was never confirmed in this tenant
     *               (the tenant did not prove the address is this person's), unless `$mergeUnverified` is set by
     *               the coordinator after reading the dry-run counts;
     *  - `active`:  otherwise.
     *
     * @param array<string, array{hosts:list<string>,users:list<array>,tenant_id?:string}> $tenants keyed by tenant database label
     * @return array{summary:array<string,int>,per_tenant:array<string,array<string,int>>,identities:array<string,array>,exceptions:list<array{tenant:string,user_id:int,reason:string}>}
     */
    public static function consolidate(array $tenants, bool $mergeUnverified = false): array
    {
        $perTenant = [];
        $records = [];
        $usedTechnical = [];
        $parent = [];
        $find = static function (string $x) use (&$parent, &$find): string {
            return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x]));
        };
        $union = static function (string $a, string $b) use (&$parent, $find): void {
            $parent[$a] ??= $a;
            $parent[$b] ??= $b;
            $parent[$find($b)] = $find($a);
        };

        foreach ($tenants as $label => $tenant) {
            $label = (string) $label;
            $tenantId = (string) ($tenant['tenant_id'] ?? preg_replace('/\D+/', '', $label) ?: $label);
            $c = ['users' => 0, 'enabled' => 0, 'inactive' => 0, 'email_login' => 0, 'email_from_person' => 0, 'technical_email' => 0, 'without_people_link' => 0, 'company_access' => 0, 'company_links' => 0, 'plain_user' => 0, 'people_juridica' => 0, 'extra_verified_emails' => 0, 'same_login_same_person' => 0, 'same_login_other_person_review' => 0, 'unverified_multi_tenant_review' => 0, 'unverified_multi_tenant_merged' => 0, 'migrated' => 0];
            foreach ($tenant['users'] as $user) {
                $c['users']++;
                $user['enabled'] ? $c['enabled']++ : $c['inactive']++;
                if (strtoupper((string) ($user['people_type'] ?? 'F')) === 'J') {
                    $c['people_juridica']++; // reported for review; still migrated, linked to its people
                }
                if (($user['roles'] ?? []) === []) {
                    $c['without_people_link']++;
                }
                $login = self::loginEmail($user, $tenantId);
                if ($login['technical']) {
                    $key = $tenantId . '|' . $login['email'];
                    if (isset($usedTechnical[$key])) { // normalization collision: dedupe with the user id
                        $login = ['email' => SsoEmailRule::technical((string) $user['username'], $tenantId, (string) $user['user_id']), 'technical' => true];
                        $key = $tenantId . '|' . $login['email'];
                    }
                    $usedTechnical[$key] = true;
                    $c['technical_email']++;
                } elseif (SsoEmailRule::normalize($user['username'] ?? null) !== null) {
                    $c['email_login']++;
                } else {
                    $c['email_from_person']++;
                }
                $verified = self::verifiedEmails($user);
                $parent[$login['email']] ??= $login['email'];
                foreach ($verified as $email) {
                    $union($login['email'], $email);
                }
                $c['extra_verified_emails'] += count(array_diff($verified, [$login['email']]));
                $role = self::pickRole($user['roles'] ?? []);
                $role === 'user' ? $c['plain_user']++ : $c['company_access']++;
                $companies = self::companies($user);
                $c['company_links'] += count($companies);
                $c['migrated']++;
                $records[] = [
                    'tenant' => $label,
                    'tenant_id' => $tenantId,
                    'hosts' => $tenant['hosts'],
                    'user' => $user,
                    'login' => $login,
                    'login_verified' => in_array($login['email'], $verified, true),
                    'verified' => $verified,
                    'role' => $role,
                    'companies' => $companies,
                ];
            }
            $perTenant[$label] = $c;
        }

        $clusters = [];
        foreach ($records as $record) {
            $clusters[$find($record['login']['email'])][] = $record;
        }

        $identities = [];
        $exceptions = [];
        foreach ($clusters as $members) {
            $identity = self::buildIdentity($members);
            $multiTenant = count(array_unique(array_column($members, 'tenant'))) > 1;
            $firstPeople = []; // tenant label => people_id that keeps access
            foreach ($members as $m) {
                $label = $m['tenant'];
                $people = (int) $m['user']['people_id'];
                $status = $m['user']['enabled'] ? 'active' : 'revoked';
                if (!isset($firstPeople[$label])) {
                    $firstPeople[$label] = $people;
                } elseif ($firstPeople[$label] === $people) {
                    $perTenant[$label]['same_login_same_person']++;
                } else {
                    $perTenant[$label]['same_login_other_person_review']++;
                    $status = 'review';
                    $exceptions[] = ['tenant' => $label, 'user_id' => (int) $m['user']['user_id'], 'reason' => self::REASON_OTHER_PERSON];
                }
                if ($status === 'active' && $multiTenant && !$m['login']['technical'] && !$m['login_verified']) {
                    if ($mergeUnverified) {
                        $perTenant[$label]['unverified_multi_tenant_merged']++;
                    } else {
                        $perTenant[$label]['unverified_multi_tenant_review']++;
                        $status = 'review';
                        $exceptions[] = ['tenant' => $label, 'user_id' => (int) $m['user']['user_id'], 'reason' => self::REASON_UNVERIFIED];
                    }
                }
                $identity['links'][] = [
                    'tenant' => $label,
                    'tenant_id' => $m['tenant_id'],
                    'hosts' => $m['hosts'],
                    'legacy_user_id' => (int) $m['user']['user_id'],
                    'people_id' => $people,
                    'legacy_login' => $m['login']['technical'] ? (string) $m['user']['username'] : null,
                    'role' => $m['role'],
                    'status' => $status,
                    'companies' => $m['companies'],
                ];
            }
            $identities[$identity['email']] = $identity;
        }

        return [
            'summary' => self::summary($tenants, $perTenant, $identities),
            'per_tenant' => $perTenant,
            'identities' => $identities,
            'exceptions' => $exceptions,
        ];
    }

    /**
     * E-mails of one identity: every login of its members (a login the tenant accepted) plus the confirmed e-mails
     * of its people. Primary = the first confirmed real e-mail, else the first real one, else the technical one.
     */
    private static function buildIdentity(array $members): array
    {
        $emails = [];
        foreach ($members as $m) {
            $emails[$m['login']['email']] ??= ['email' => $m['login']['email'], 'technical' => $m['login']['technical'], 'verified' => false];
            foreach ($m['verified'] as $email) {
                $emails[$email] ??= ['email' => $email, 'technical' => false, 'verified' => false];
                $emails[$email]['verified'] = true;
            }
        }
        $rank = static fn (array $e): int => $e['technical'] ? 2 : ($e['verified'] ? 0 : 1);
        $list = array_values($emails);
        $primary = $list[0];
        foreach ($list as $e) {
            if ($rank($e) < $rank($primary)) {
                $primary = $e;
            }
        }
        $ordered = [$primary + ['primary' => true]];
        foreach ($list as $e) {
            if ($e['email'] !== $primary['email']) {
                $ordered[] = $e + ['primary' => false];
            }
        }

        return ['email' => $primary['email'], 'technical' => $primary['technical'], 'emails' => $ordered, 'links' => []];
    }

    private static function summary(array $tenants, array $perTenant, array $identities): array
    {
        $multiTenant = 0;
        $links = 0;
        $multiEmail = 0;
        $emails = 0;
        foreach ($identities as $identity) {
            $links += count($identity['links']);
            $emails += count($identity['emails']);
            $multiEmail += count($identity['emails']) > 1 ? 1 : 0;
            $multiTenant += count(array_unique(array_column($identity['links'], 'tenant'))) > 1 ? 1 : 0;
        }
        $sum = static fn (string $k): int => array_sum(array_column($perTenant, $k));

        return [
            'tenants' => count($tenants),
            'users_total' => $sum('users'),
            'users_migrated' => $sum('migrated'),
            'users_left_out' => $sum('users') - $sum('migrated'),
            'identities' => count($identities),
            'identities_technical_email' => count(array_filter($identities, static fn (array $i): bool => $i['technical'])),
            'identity_emails' => $emails,
            'identities_with_several_emails' => $multiEmail,
            'links_users' => $links,
            'identities_in_multiple_tenants' => $multiTenant,
            'duplicates_merged_by_email' => $links - count($identities),
            'same_login_same_person' => $sum('same_login_same_person'),
            'same_login_other_person_review' => $sum('same_login_other_person_review'),
            'unverified_multi_tenant_review' => $sum('unverified_multi_tenant_review'),
            'unverified_multi_tenant_merged' => $sum('unverified_multi_tenant_merged'),
            'without_people_link_migrated_as_plain_user' => $sum('without_people_link'),
            'plain_user_no_company' => $sum('plain_user'),
            'with_company_access' => $sum('company_access'),
            'company_links' => $sum('company_links'),
            'users_on_juridica_people' => $sum('people_juridica'),
        ];
    }
}
