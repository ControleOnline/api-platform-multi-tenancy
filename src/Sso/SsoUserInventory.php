<?php

namespace ControleOnline\Sso;

use Doctrine\DBAL\Connection;

/**
 * Inventory + consolidation of legacy users for the central login (api-platform-multi-tenancy#56).
 * Read-only on the tenant databases. Pure logic is in consolidate() so it is testable without a database.
 */
final class SsoUserInventory
{
    /** link_type values that give access to a tenant; client/provider/prospect/family/... never do. */
    public const OPERABLE_ROLES = ['owner', 'director', 'manager', 'admin', 'employee', 'salesman', 'franchisee', 'courier', 'professor'];

    /**
     * Reads one tenant database (the connection must already point to it).
     *
     * @return list<array{user_id:int,username:string,email:?string,phone:?string,enabled:bool,roles:list<string>}>
     */
    public static function readTenant(Connection $connection): array
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT u.id AS user_id, u.username, p.enable AS enabled,
                (SELECT e.email FROM email e WHERE e.people_id = p.id ORDER BY e.confirmed DESC, e.id ASC LIMIT 1) AS email,
                (SELECT CONCAT(ph.ddi, ph.ddd, ph.phone) FROM phone ph WHERE ph.people_id = p.id ORDER BY ph.confirmed DESC, ph.id ASC LIMIT 1) AS phone,
                (SELECT GROUP_CONCAT(DISTINCT pl.link_type) FROM people_link pl WHERE pl.people_id = p.id AND pl.enable = 1) AS roles
             FROM users u INNER JOIN people p ON p.id = u.people_id
             ORDER BY u.id'
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'user_id' => (int) $row['user_id'],
                'username' => (string) $row['username'],
                'email' => $row['email'] !== null ? (string) $row['email'] : null,
                'phone' => $row['phone'] !== null ? (string) $row['phone'] : null,
                'enabled' => (bool) $row['enabled'],
                'roles' => array_values(array_filter(explode(',', (string) $row['roles']))),
            ];
        }

        return $out;
    }

    public static function normalizeEmail(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));

        return $value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : null;
    }

    public static function normalizePhone(?string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $value) ?? '';
        if (strlen($digits) >= 10 && strlen($digits) <= 11) {
            $digits = '55' . $digits;
        }

        return strlen($digits) >= 12 && strlen($digits) <= 13 ? '+' . $digits : null;
    }

    /**
     * Picks the login key of a legacy user: e-mail (username when it is an e-mail, else the people e-mail),
     * otherwise phone.
     *
     * @return array{type:string,value:string}|null
     */
    public static function loginKey(array $user): ?array
    {
        $email = self::normalizeEmail($user['username'] ?? null) ?? self::normalizeEmail($user['email'] ?? null);
        if ($email !== null) {
            return ['type' => 'email', 'value' => $email];
        }
        $phone = self::normalizePhone($user['phone'] ?? null);

        return $phone !== null ? ['type' => 'phone', 'value' => $phone] : null;
    }

    /**
     * @param array<string, array{hosts:list<string>,users:list<array>}> $tenants keyed by tenant database label
     * @return array{summary:array<string,int>,per_tenant:array<string,array<string,int>>,identities:array<string,array>,exceptions:list<array{tenant:string,user_id:int,reason:string}>}
     */
    public static function consolidate(array $tenants): array
    {
        $identities = [];
        $exceptions = [];
        $perTenant = [];
        foreach ($tenants as $label => $tenant) {
            $c = ['users' => 0, 'enabled' => 0, 'inactive' => 0, 'email_key' => 0, 'phone_key_only' => 0, 'no_key' => 0, 'no_operable_link' => 0, 'duplicate_in_tenant' => 0, 'migratable' => 0];
            $seen = [];
            foreach ($tenant['users'] as $user) {
                $c['users']++;
                $user['enabled'] ? $c['enabled']++ : $c['inactive']++;
                $key = self::loginKey($user);
                if ($key === null) {
                    $c['no_key']++;
                    $exceptions[] = ['tenant' => $label, 'user_id' => $user['user_id'], 'reason' => 'sem_email_nem_telefone_validos'];
                    continue;
                }
                $key['type'] === 'email' ? $c['email_key']++ : $c['phone_key_only']++;
                $roles = array_values(array_intersect(array_map('strtolower', $user['roles']), self::OPERABLE_ROLES));
                if ($roles === []) {
                    $c['no_operable_link']++;
                    $exceptions[] = ['tenant' => $label, 'user_id' => $user['user_id'], 'reason' => 'sem_vinculo_operavel'];
                    continue;
                }
                $id = $key['type'] . ':' . $key['value'];
                if (isset($seen[$id])) {
                    $c['duplicate_in_tenant']++;
                    $exceptions[] = ['tenant' => $label, 'user_id' => $user['user_id'], 'reason' => 'duplicado_no_mesmo_tenant'];
                    continue;
                }
                $seen[$id] = true;
                $c['migratable']++;
                $identities[$id] ??= ['type' => $key['type'], 'value' => $key['value'], 'links' => []];
                $identities[$id]['links'][$label] = [
                    'hosts' => $tenant['hosts'],
                    'legacy_user_id' => $user['user_id'],
                    'role' => $roles[0],
                    'status' => $user['enabled'] ? 'active' : 'revoked',
                ];
            }
            $perTenant[$label] = $c;
        }

        $multi = 0;
        $links = 0;
        foreach ($identities as $identity) {
            $links += count($identity['links']);
            $multi += count($identity['links']) > 1 ? 1 : 0;
        }

        return [
            'summary' => [
                'tenants' => count($tenants),
                'users_total' => array_sum(array_column($perTenant, 'users')),
                'identities' => count($identities),
                'links' => $links,
                'identities_in_multiple_tenants' => $multi,
                'duplicates_merged' => $links - count($identities),
                'exceptions' => count($exceptions),
            ],
            'per_tenant' => $perTenant,
            'identities' => $identities,
            'exceptions' => $exceptions,
        ];
    }
}
