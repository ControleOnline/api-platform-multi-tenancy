<?php

namespace ControleOnline\Registry;

use PDO;

/** Central cron_jobs in the Supabase registry, used by CronJobService (common module). */
class PgCronJobStore
{
    private const SELECT = 'SELECT id, scope, title, description, enabled, cron_expression AS "cronExpression", command,
            arguments, last_execution_at AS "lastExecutionAt", last_status AS "lastStatus"
        FROM {schema}.cron_jobs';

    private readonly PgRegistryConnection $connection;

    /** @param array<string,string>|null $env */
    public function __construct(?array $env = null, ?PDO $pdo = null)
    {
        $this->connection = $env === null && $pdo === null
            ? PgRegistryConnection::shared()
            : new PgRegistryConnection($env, $pdo);
    }

    /** @return list<array<string,mixed>> */
    public function list(): array
    {
        return $this->connection->fetchAll(self::SELECT . ' ORDER BY id ASC');
    }

    /** @return array<string,mixed>|false */
    public function get(int $id): array|false
    {
        return $this->connection->fetchOne(self::SELECT . ' WHERE id = :id', ['id' => $id]);
    }

    /** @param array{scope: string, title: string, description: string, enabled: bool, cron_expression: string, command: string, arguments: string} $job arguments as JSON */
    public function create(array $job): int
    {
        return $this->connection->insert(
            'INSERT INTO {schema}.cron_jobs (scope, title, description, enabled, cron_expression, command, arguments)
             VALUES (:scope, :title, :description, :enabled, :cron_expression, :command, :arguments) RETURNING id',
            $job
        );
    }

    /** @param array{scope: string, title: string, description: string, enabled: bool, cron_expression: string, command: string, arguments: string} $job arguments as JSON */
    public function update(int $id, array $job): void
    {
        $this->connection->execute(
            'UPDATE {schema}.cron_jobs
             SET scope = :scope, title = :title, description = :description, enabled = :enabled,
                 cron_expression = :cron_expression, command = :command, arguments = :arguments,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id',
            $job + ['id' => $id]
        );
    }

    public function delete(int $id): void
    {
        $this->connection->execute('DELETE FROM {schema}.cron_jobs WHERE id = :id', ['id' => $id]);
    }

    /** Long-lived schedulers drop the connection between ticks. */
    public function close(): void
    {
        $this->connection->close();
    }
}
