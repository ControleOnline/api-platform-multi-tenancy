<?php

namespace ControleOnline\Sso;

/**
 * Writes consolidated identities to the central model (Supabase Auth + api-auth tables).
 * Idempotent (upsert by login key / tenant host) and reversible: every row created carries the
 * migration batch, and rollback() removes only what the batch created. Legacy rows are never touched.
 */
class SsoCentralSink
{
    private ?\PDO $pdo = null;

    public function __construct(private array $env) {}

    private function pdo(): \PDO
    {
        return $this->pdo ??= new \PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=require', $this->env['SSO_DB_HOST'], $this->env['SSO_DB_PORT'] ?? '5432', $this->env['SSO_DB_NAME'] ?? 'postgres'),
            $this->env['SSO_DB_USER'],
            $this->env['SSO_DB_PASSWORD'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
    }

    /** @return array{created_identities:int,existing_identities:int,links:int,auth_users_created:int} */
    public function apply(array $identities, string $batch): array
    {
        $stats = ['created_identities' => 0, 'existing_identities' => 0, 'links' => 0, 'auth_users_created' => 0];
        $pdo = $this->pdo();
        foreach ($identities as $identity) {
            $pdo->beginTransaction();
            try {
                $col = $identity['type'] === 'email' ? 'email' : 'phone';
                $sel = $pdo->prepare($col === 'email' ? 'SELECT id FROM sso_identity WHERE lower(email) = ?' : 'SELECT id FROM sso_identity WHERE phone = ?');
                $sel->execute([$identity['value']]);
                $id = $sel->fetchColumn();
                if ($id === false) {
                    $authId = $this->createAuthUser($identity['type'], $identity['value'], $batch);
                    $stats['auth_users_created']++;
                    $ins = $pdo->prepare("INSERT INTO sso_identity ($col, auth_user_id, migration_batch) VALUES (?, ?, ?) RETURNING id");
                    $ins->execute([$identity['value'], $authId, $batch]);
                    $id = $ins->fetchColumn();
                    $stats['created_identities']++;
                } else {
                    $stats['existing_identities']++;
                }
                foreach ($identity['links'] as $link) {
                    foreach ($link['hosts'] as $host) {
                        $up = $pdo->prepare(
                            'INSERT INTO sso_tenant_link (identity_id, tenant_host, legacy_user_id, role, status, migration_batch) VALUES (?,?,?,?,?,?)
                             ON CONFLICT (identity_id, tenant_host) DO NOTHING'
                        );
                        $up->execute([$id, strtolower($host), $link['legacy_user_id'], $link['role'], $link['status'], $batch]);
                        $stats['links'] += $up->rowCount();
                    }
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        }
        $pdo->prepare('INSERT INTO sso_audit (actor, action, detail) VALUES (?,?,?)')
            ->execute(['sso:users:migrate', 'migration.apply', json_encode(['batch' => $batch] + $stats)]);

        return $stats;
    }

    /** Removes only what the batch created (identities cascade their links) and the Supabase users it made. */
    public function rollback(string $batch): array
    {
        $pdo = $this->pdo();
        $sel = $pdo->prepare('SELECT auth_user_id FROM sso_identity WHERE migration_batch = ? AND auth_user_id IS NOT NULL');
        $sel->execute([$batch]);
        $authIds = $sel->fetchAll(\PDO::FETCH_COLUMN);
        $pdo->beginTransaction();
        $l = $pdo->prepare('DELETE FROM sso_tenant_link WHERE migration_batch = ?');
        $l->execute([$batch]);
        $i = $pdo->prepare('DELETE FROM sso_identity WHERE migration_batch = ?');
        $i->execute([$batch]);
        $pdo->commit();
        foreach ($authIds as $authId) {
            $this->adminRequest('DELETE', '/auth/v1/admin/users/' . $authId);
        }
        $pdo->prepare('INSERT INTO sso_audit (actor, action, detail) VALUES (?,?,?)')
            ->execute(['sso:users:rollback', 'migration.rollback', json_encode(['batch' => $batch])]);

        return ['links_removed' => $l->rowCount(), 'identities_removed' => $i->rowCount(), 'auth_users_removed' => count($authIds)];
    }

    /** The user is created WITHOUT password: first access goes through "define password" (recovery). */
    private function createAuthUser(string $type, string $value, string $batch): string
    {
        $body = $type === 'email'
            ? ['email' => $value, 'email_confirm' => true]
            : ['phone' => $value, 'phone_confirm' => true];
        $body['user_metadata'] = ['migration_batch' => $batch];
        $data = $this->adminRequest('POST', '/auth/v1/admin/users', $body);
        if (empty($data['id'])) {
            throw new \RuntimeException('Supabase did not return the created user id.');
        }

        return (string) $data['id'];
    }

    private function adminRequest(string $method, string $path, ?array $body = null): array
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
