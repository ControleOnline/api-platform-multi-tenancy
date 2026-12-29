<?php

namespace ControleOnline\Sso;

/**
 * Writes consolidated identities to the central model (Supabase Auth + api-auth tables, schema of api-auth#5).
 * Idempotent (e-mail is globally unique in sso_identity_email; links are unique per identity/host/legacy user)
 * and reversible: every row created carries the migration batch (`migration_batch` column, or
 * `source = migration:<batch>[:technical]` on e-mails, or `evidence.batch` on merge requests) and rollback() removes only that.
 * Legacy tenant rows are never touched.
 */
class SsoCentralSink
{
    private ?\PDO $pdo = null;

    public function __construct(private array $env, ?\PDO $pdo = null)
    {
        $this->pdo = $pdo;
    }

    private function pdo(): \PDO
    {
        return $this->pdo ??= new \PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=require', $this->env['SSO_DB_HOST'], $this->env['SSO_DB_PORT'] ?? '5432', $this->env['SSO_DB_NAME'] ?? 'postgres'),
            $this->env['SSO_DB_USER'],
            $this->env['SSO_DB_PASSWORD'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
    }

    /**
     * Applies the plan. For each identity of the plan:
     *  - none of its e-mails exists centrally: creates the Supabase user (no password: first access = "define
     *    password" by recovery) + sso_identity + one sso_identity_email row per e-mail;
     *  - its e-mails already belong to ONE central identity: reuses it and adds only the free e-mails;
     *  - they belong to SEVERAL central identities: never merges. Links go to the owner of the primary e-mail as
     *    `review` and a pending `migration_review` merge request is opened for each other identity (human decides
     *    with POST /sso/merges/decide in api-auth).
     *
     * @return array<string,int>
     */
    public function apply(array $identities, string $batch): array
    {
        $stats = ['created_identities' => 0, 'existing_identities' => 0, 'emails_added' => 0, 'links' => 0, 'company_links' => 0, 'auth_users_created' => 0, 'merge_requests' => 0, 'links_review_conflict' => 0];
        $pdo = $this->pdo();
        foreach ($identities as $identity) {
            $owners = $this->owners(array_column($identity['emails'], 'email'));
            $conflict = count(array_unique($owners)) > 1;
            $authId = null;
            $pdo->beginTransaction();
            try {
                if ($owners === []) {
                    $authId = $this->createAuthUser($identity['email'], $batch);
                    $stats['auth_users_created']++;
                    $ins = $pdo->prepare('INSERT INTO sso_identity (email, technical_email, auth_user_id, migration_batch) VALUES (?, ?, ?, ?) RETURNING id');
                    $ins->execute([$identity['email'], $identity['technical'] ? 'true' : 'false', $authId, $batch]);
                    $id = (string) $ins->fetchColumn();
                    $stats['created_identities']++;
                } else {
                    $id = $owners[$identity['email']] ?? reset($owners);
                    $stats['existing_identities']++;
                }
                $stats['emails_added'] += $this->addEmails($id, $identity['emails'], $authId, $owners === [], $batch);
                if ($conflict) {
                    foreach (array_unique(array_values($owners)) as $other) {
                        if ($other !== $id) {
                            $stats['merge_requests'] += $this->requestMerge($id, $other, array_search($other, $owners, true) ?: null, $batch);
                        }
                    }
                }
                foreach ($identity['links'] as $link) {
                    $status = $link['status'];
                    if ($conflict && $status === 'active') {
                        $status = 'review'; // fail-closed until the merge request is decided
                        $stats['links_review_conflict']++;
                    }
                    foreach ($link['hosts'] as $host) {
                        $linkId = $this->insertLink($id, strtolower($host), $link, $status, $batch);
                        if ($linkId === null) {
                            continue; // already there (re-run or tenant registration): never overwrite status/companies
                        }
                        $stats['links']++;
                        $stats['company_links'] += $this->insertCompanies($linkId, $link['companies'] ?? []);
                    }
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                if (!empty($authId)) {
                    // the database rows were rolled back: drop the Supabase user too, so a re-run can create it again
                    $this->adminRequest('DELETE', '/auth/v1/admin/users/' . $authId);
                }
                throw $e;
            }
        }
        $pdo->prepare('INSERT INTO sso_audit (actor, action, detail) VALUES (?,?,?)')
            ->execute(['sso:users:migrate', 'migration.apply', json_encode(['batch' => $batch] + $stats)]);

        return $stats;
    }

    /** @return array<string,string> e-mail => central identity id, for the e-mails that already exist */
    private function owners(array $emails): array
    {
        if ($emails === []) {
            return [];
        }
        $st = $this->pdo()->prepare('SELECT lower(email) AS email, identity_id FROM sso_identity_email WHERE lower(email) IN (' . implode(',', array_fill(0, count($emails), '?')) . ')');
        $st->execute(array_values($emails));
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['email']] = (string) $row['identity_id'];
        }

        return $out;
    }

    /**
     * Writes one sso_identity_email row per e-mail. Taken e-mails are skipped (global unique). The primary row of
     * a NEW identity holds its Supabase credential.
     */
    private function addEmails(string $identityId, array $emails, ?string $authId, bool $newIdentity, string $batch): int
    {
        $added = 0;
        $st = $this->pdo()->prepare(
            'INSERT INTO sso_identity_email (identity_id, email, auth_user_id, is_primary, verified_at, source)
             VALUES (?, ?, ?, ?, CASE WHEN ? THEN now() END, ?) ON CONFLICT DO NOTHING'
        );
        foreach ($emails as $email) {
            $row = self::emailRow($email, $newIdentity, $authId, $batch);
            $st->execute([$identityId, $row['email'], $row['auth_user_id'], $row['is_primary'] ? 'true' : 'false', $row['verified'] ? 'true' : 'false', $row['source']]);
            $added += $st->rowCount();
        }

        return $added;
    }

    /**
     * Central row for one planned e-mail (pure, unit-tested).
     *  - verified (verified_at set) ONLY when a tenant confirmed it (`email.confirmed = 1`, see SsoUserInventory):
     *    api-auth resolves logins and new sign-ups only through verified rows, so an address nobody proved must
     *    not capture anyone. An unconfirmed login stays NULL until its owner proves possession in api-auth.
     *  - technical e-mails (@usuarios.controleonline.com) are platform-owned and generated per legacy user, so no
     *    person can own or sign up with them: they count as verified, otherwise the legacy login (which api-auth
     *    resolves through the identity's technical e-mail) could never sign in.
     *  - source always carries the batch (`migration:<batch>` or `migration:<batch>:technical`) so rollback()
     *    finds every row the batch added, including secondary technical e-mails.
     *
     * @return array{email:string,auth_user_id:?string,is_primary:bool,verified:bool,source:string}
     */
    public static function emailRow(array $email, bool $newIdentity, ?string $authId, string $batch): array
    {
        $technical = !empty($email['technical']);
        $primary = $newIdentity && !empty($email['primary']);

        return [
            'email' => (string) $email['email'],
            'auth_user_id' => $primary ? $authId : null,
            'is_primary' => $primary,
            'verified' => $technical || !empty($email['verified']),
            'source' => self::emailSources($batch)[$technical ? 1 : 0],
        ];
    }

    /** @return array{0:string,1:string} e-mail sources a batch writes: [real, technical] */
    public static function emailSources(string $batch): array
    {
        return ['migration:' . $batch, 'migration:' . $batch . ':technical'];
    }

    private function requestMerge(string $target, string $other, ?string $email, string $batch): int
    {
        $st = $this->pdo()->prepare(
            'INSERT INTO sso_identity_merge (target_identity_id, source_identity_id, email, reason, evidence) VALUES (?, ?, ?, ?, CAST(? AS jsonb)) ON CONFLICT DO NOTHING'
        );
        $st->execute([$target, $other, $email, 'migration_review', json_encode(['batch' => $batch, 'origin' => 'sso:users:migrate'])]);

        return $st->rowCount();
    }

    /** @return int|null the new link id, or null when it already existed */
    private function insertLink(string $identityId, string $host, array $link, string $status, string $batch): ?int
    {
        $st = $this->pdo()->prepare(
            'INSERT INTO sso_tenant_link (identity_id, tenant_host, tenant_id, legacy_user_id, people_id, legacy_login, role, status, migration_batch) VALUES (?,?,?,?,?,?,?,?,?)
             ON CONFLICT (identity_id, tenant_host, legacy_user_id) DO NOTHING RETURNING id'
        );
        $st->execute([$identityId, $host, $link['tenant_id'], $link['legacy_user_id'], $link['people_id'], $link['legacy_login'], $link['role'], $status, $batch]);
        $id = $st->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** Only operable companies reach this point (filtered by SsoUserInventory). */
    private function insertCompanies(int $linkId, array $companies): int
    {
        $count = 0;
        $st = $this->pdo()->prepare('INSERT INTO sso_company_link (tenant_link_id, company_people_id, role) VALUES (?, ?, ?) ON CONFLICT (tenant_link_id, company_people_id) DO NOTHING');
        foreach ($companies as $company) {
            $st->execute([$linkId, $company['people_id'], $company['role']]);
            $count += $st->rowCount();
        }

        return $count;
    }

    /**
     * Removes only what the batch created and the Supabase users it made. Identities that gained links from
     * another source after the migration (e.g. a registration) are kept: only this batch's links/e-mails go.
     */
    public function rollback(string $batch): array
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $m = $pdo->prepare("DELETE FROM sso_identity_merge WHERE status = 'pending' AND evidence->>'batch' = ?");
        $m->execute([$batch]);
        $l = $pdo->prepare('DELETE FROM sso_tenant_link WHERE migration_batch = ?'); // company links cascade
        $l->execute([$batch]);
        $e = $pdo->prepare('DELETE FROM sso_identity_email WHERE source IN (?, ?) AND NOT is_primary');
        $e->execute(self::emailSources($batch));
        $i = $pdo->prepare(
            'DELETE FROM sso_identity i WHERE i.migration_batch = ?
               AND NOT EXISTS (SELECT 1 FROM sso_tenant_link t WHERE t.identity_id = i.id)
               AND NOT EXISTS (SELECT 1 FROM sso_identity_merge g WHERE g.target_identity_id = i.id OR g.source_identity_id = i.id)
               AND NOT EXISTS (SELECT 1 FROM sso_identity x WHERE x.merged_into = i.id)
             RETURNING i.auth_user_id'
        );
        $i->execute([$batch]);
        $authIds = array_filter($i->fetchAll(\PDO::FETCH_COLUMN));
        $pdo->commit();
        foreach ($authIds as $authId) {
            $this->adminRequest('DELETE', '/auth/v1/admin/users/' . $authId);
        }
        $pdo->prepare('INSERT INTO sso_audit (actor, action, detail) VALUES (?,?,?)')
            ->execute(['sso:users:rollback', 'migration.rollback', json_encode(['batch' => $batch])]);

        return ['merge_requests_removed' => $m->rowCount(), 'links_removed' => $l->rowCount(), 'emails_removed' => $e->rowCount(), 'identities_removed' => $i->rowCount(), 'auth_users_removed' => count($authIds)];
    }

    /** The user is created WITHOUT password: first access goes through "define password" (recovery). */
    protected function createAuthUser(string $email, string $batch): string
    {
        $data = $this->adminRequest('POST', '/auth/v1/admin/users', ['email' => $email, 'email_confirm' => true, 'user_metadata' => ['migration_batch' => $batch]]);
        if (empty($data['id'])) {
            throw new \RuntimeException('Supabase did not return the created user id.');
        }

        return (string) $data['id'];
    }

    protected function adminRequest(string $method, string $path, ?array $body = null): array
    {
        $ch = curl_init(rtrim($this->env['SUPABASE_URL'], '/') . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'apikey: ' . $this->env['SUPABASE_SERVICE_KEY'],
                'Authorization: Bearer ' . $this->env['SUPABASE_SERVICE_KEY'],
                'Content-Type: application/json',
            ],
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status >= 400) {
            throw new \RuntimeException(sprintf('Supabase admin %s %s failed with HTTP %d', $method, preg_replace('#/[0-9a-f-]{36}#', '/{id}', $path), $status));
        }

        return json_decode($raw, true) ?: [];
    }
}
