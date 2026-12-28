<?php

namespace ControleOnline\Sso;

use Doctrine\DBAL\Connection;

/**
 * Inventory + consolidation of legacy users for the central login (api-platform-multi-tenancy#56).
 * Read-only on the tenant databases. Pure logic is in consolidate() so it is testable without a database.
 *
 * Owner rules (28/12/2026): EVERY user migrates (nobody is left out); a user is always a natural person
 * (people_id), the company is optional; the login is always an e-mail (technical e-mail when there is none);
 * one e-mail = one identity with several links.
 */
final class SsoUserInventory
{
    /** link_type values that give access to companies; client/provider/prospect/family/... never do. */
    public const OPERABLE_ROLES = ['owner', 'director', 'manager', 'admin', 'employee', 'salesman', 'franchisee', 'courier', 'professor'];

    /**
     * Reads one tenant database (the connection must already point to it).
     *
     * @return list<array{user_id:int,username:string,people_id:int,people_type:?string,email:?string,enabled:bool,roles:list<string>}>
     */
    public static function readTenant(Connection $connection): array
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT u.id AS user_id, u.username, p.id AS people_id, p.people_type, p.enable AS enabled,
                (SELECT e.email FROM email e WHERE e.people_id = p.id ORDER BY e.confirmed DESC, e.id ASC LIMIT 1) AS email,
                (SELECT GROUP_CONCAT(DISTINCT pl.link_type) FROM people_link pl WHERE pl.people_id = p.id AND pl.enable = 1) AS roles
             FROM users u INNER JOIN people p ON p.id = u.people_id
             ORDER BY u.id'
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'user_id' => (int) $row['user_id'],
                'username' => (string) $row['username'],
                'people_id' => (int) $row['people_id'],
                'people_type' => $row['people_type'] !== null ? (string) $row['people_type'] : null,
                'email' => $row['email'] !== null ? (string) $row['email'] : null,
                'enabled' => (bool) $row['enabled'],
                'roles' => array_values(array_filter(explode(',', (string) $row['roles']))),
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

    /**
     * @param array<string, array{hosts:list<string>,users:list<array>,tenant_id?:string}> $tenants keyed by tenant database label
     * @return array{summary:array<string,int>,per_tenant:array<string,array<string,int>>,identities:array<string,array>,exceptions:list<array{tenant:string,user_id:int,reason:string}>}
     */
    public static function consolidate(array $tenants): array
    {
        $identities = [];
        $exceptions = [];
        $perTenant = [];
        $usedTechnical = [];
        foreach ($tenants as $label => $tenant) {
            $tenantId = (string) ($tenant['tenant_id'] ?? preg_replace('/\D+/', '', (string) $label) ?: $label);
            $c = ['users' => 0, 'enabled' => 0, 'inactive' => 0, 'email_login' => 0, 'email_from_person' => 0, 'technical_email' => 0, 'without_people_link' => 0, 'company_access' => 0, 'plain_user' => 0, 'people_juridica' => 0, 'same_login_same_person' => 0, 'same_login_other_person_review' => 0, 'migrated' => 0];
            $firstPeople = []; // email => people_id of the first user with that login in this tenant
            foreach ($tenant['users'] as $user) {
                $c['users']++;
                $user['enabled'] ? $c['enabled']++ : $c['inactive']++;
                if (strtoupper((string) ($user['people_type'] ?? 'F')) === 'J') {
                    $c['people_juridica']++; // reported for review; still migrated, linked to its people
                }
                if ($user['roles'] === []) {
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
                $email = $login['email'];
                $role = self::pickRole($user['roles']);
                $role === 'user' ? $c['plain_user']++ : $c['company_access']++;
                $status = $user['enabled'] ? 'active' : 'revoked';
                if (isset($firstPeople[$email])) {
                    if ($firstPeople[$email] === (int) $user['people_id']) {
                        $c['same_login_same_person']++;
                    } else {
                        $c['same_login_other_person_review']++;
                        $status = 'review'; // different people with the same login: only the first one keeps access
                        $exceptions[] = ['tenant' => $label, 'user_id' => $user['user_id'], 'reason' => 'mesmo_login_pessoas_diferentes'];
                    }
                } else {
                    $firstPeople[$email] = (int) $user['people_id'];
                }
                $c['migrated']++;
                $identities[$email] ??= ['email' => $email, 'technical' => $login['technical'], 'links' => []];
                $identities[$email]['links'][] = [
                    'tenant' => $label,
                    'tenant_id' => $tenantId,
                    'hosts' => $tenant['hosts'],
                    'legacy_user_id' => (int) $user['user_id'],
                    'people_id' => (int) $user['people_id'],
                    'legacy_login' => $login['technical'] ? (string) $user['username'] : null,
                    'role' => $role,
                    'status' => $status,
                ];
            }
            $perTenant[$label] = $c;
        }

        $multiTenant = 0;
        $links = 0;
        foreach ($identities as $identity) {
            $links += count($identity['links']);
            $multiTenant += count(array_unique(array_column($identity['links'], 'tenant'))) > 1 ? 1 : 0;
        }
        $sum = static fn (string $k): int => array_sum(array_column($perTenant, $k));

        return [
            'summary' => [
                'tenants' => count($tenants),
                'users_total' => $sum('users'),
                'users_migrated' => $sum('migrated'),
                'users_left_out' => $sum('users') - $sum('migrated'),
                'identities' => count($identities),
                'identities_technical_email' => count(array_filter($identities, static fn (array $i): bool => $i['technical'])),
                'links_users' => $links,
                'identities_in_multiple_tenants' => $multiTenant,
                'duplicates_merged_by_email' => $links - count($identities),
                'same_login_same_person' => $sum('same_login_same_person'),
                'same_login_other_person_review' => $sum('same_login_other_person_review'),
                'without_people_link_migrated_as_plain_user' => $sum('without_people_link'),
                'plain_user_no_company' => $sum('plain_user'),
                'with_company_access' => $sum('company_access'),
                'users_on_juridica_people' => $sum('people_juridica'),
            ],
            'per_tenant' => $perTenant,
            'identities' => $identities,
            'exceptions' => $exceptions,
        ];
    }
}
