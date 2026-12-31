<?php

namespace ControleOnline\Command;

use ControleOnline\Registry\PgRegistryConnection;
use ControleOnline\Registry\PgTenancyStore;
use ControleOnline\Service\DatabaseSwitchService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Canonical trigger in production: central `cron_jobs` entry running
 * `tenant:install:pending --limit=3` through `app:cron:run` every minute.
 * There is no Symfony Scheduler provider for this command on purpose (no
 * `messenger:consume scheduler_*` worker runs in production).
 *
 * Registry grants: SELECT + UPDATE on `tenancies` are required to install
 * tenants; ALTER on `tenancies`/`servers` is optional and only used to
 * self-heal missing columns. Without ALTER the command logs the exact DDL to
 * run with a privileged user and keeps going.
 */
#[AsCommand(
    name: 'tenant:install:pending',
    description: 'Instala tenants pendentes registrados na tabela master tenancies.',
)]
final class TenantInstallPendingCommand extends Command
{
    private const DEFAULT_LIMIT = 3;

    /**
     * MySQL/MariaDB vendor codes for missing privileges:
     * 1044 db access denied, 1142 table command denied, 1143 column command denied,
     * 1227 specific privilege required.
     */
    private const PERMISSION_DENIED_CODES = [1044, 1142, 1143, 1227];

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly Connection $connection,
        private readonly DatabaseSwitchService $databaseSwitchService,
        private readonly LockFactory $lockFactory,
        ?LoggerInterface $logger = null,
        private ?PgTenancyStore $pgStore = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        parent::__construct('tenant:install:pending');
    }

    private function pgStore(): ?PgTenancyStore
    {
        return PgRegistryConnection::enabled() ? ($this->pgStore ??= new PgTenancyStore()) : null;
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Quantidade maxima de tenants por execucao.', self::DEFAULT_LIMIT)
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Instala apenas um dominio especifico pendente.')
            ->addOption('ensure-schema-only', null, InputOption::VALUE_NONE, 'Apenas garante as colunas de instalacao no master.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $lock = $this->lockFactory->createLock('tenant:install:pending', 55.0);
        if (!$lock->acquire()) {
            $output->writeln('[tenant:install:pending] ignored | another installer is running');

            return Command::SUCCESS;
        }

        try {
            $this->databaseSwitchService->switchBackToOriginalDatabase();
            // The Postgres schema already has the install and monitor columns: no DDL from here.
            $onPostgres = $this->pgStore() !== null;
            $installColumnsReady = $onPostgres || $this->ensureInstallColumns($output);
            $monitorColumnsReady = $onPostgres || $this->ensureMonitorColumns($output);

            if ((bool) $input->getOption('ensure-schema-only')) {
                $schemaReady = $installColumnsReady && $monitorColumnsReady;
                $output->writeln($schemaReady
                    ? '[tenant:install:pending] schema ok'
                    : '[tenant:install:pending] schema incomplete | registry user lacks ALTER, see warnings');

                return $schemaReady ? Command::SUCCESS : Command::FAILURE;
            }

            if (!$installColumnsReady) {
                // Without installation_status there is no pending queue to read; stay green so
                // the central cron keeps running, the warning above carries the remediation.
                return Command::SUCCESS;
            }

            $limit = $this->normalizePositiveInt(
                $input->getOption('limit'),
                self::DEFAULT_LIMIT,
                20
            );
            $pendingTenants = $this->findPendingTenants(
                $limit,
                trim((string) $input->getOption('domain'))
            );

            if ($pendingTenants === []) {
                $output->writeln('[tenant:install:pending] no pending tenants');

                return Command::SUCCESS;
            }

            $exitCode = Command::SUCCESS;
            foreach ($pendingTenants as $tenant) {
                try {
                    $claimed = $this->claimTenant((int) $tenant['id']);
                } catch (DriverException $exception) {
                    if (!$this->isPermissionDenied($exception)) {
                        throw $exception;
                    }

                    // Without UPDATE on the registry no tenant can be installed; fail once
                    // with an actionable message instead of a stack trace per tenant.
                    $this->warn(
                        $output,
                        'registry user lacks UPDATE on `tenancies`; pending tenants cannot be installed',
                        ['error' => $exception->getMessage()],
                        true
                    );

                    return Command::FAILURE;
                }

                if (!$claimed) {
                    continue;
                }

                $domain = trim((string) $tenant['app_host']);
                if ($this->installTenant($domain, $output) !== Command::SUCCESS) {
                    $exitCode = Command::FAILURE;
                }
            }

            return $exitCode;
        } finally {
            $this->databaseSwitchService->switchBackToOriginalDatabase();
            $lock->release();
        }
    }

    /**
     * @return bool whether `tenancies.installation_status` exists after this call
     */
    private function ensureInstallColumns(OutputInterface $output): bool
    {
        if ($this->columnExists('installation_status')) {
            return true;
        }

        $alter = 'ALTER TABLE `tenancies`
                 ADD `installation_status` ENUM("pending", "installing", "installed", "failed") NOT NULL DEFAULT "pending"';
        if (!$this->executeDdl($alter, $output)) {
            return false;
        }

        // Existing tenants predate the installer: mark them installed so they are not re-run.
        $this->connection->executeStatement(
            'UPDATE `tenancies`
             SET `installation_status` = "installed"
             WHERE `installation_status` = "pending"'
        );

        return true;
    }

    /**
     * Monitor columns in the registry (read by the C3PO monitor). The registry is not
     * migrated by tenant:migrations:migrate, so they are ensured here like installation_status.
     */
    private function ensureMonitorColumns(OutputInterface $output): bool
    {
        $ready = true;
        $columns = [
            ['tenancies', 'monitored', 'TINYINT(1) NOT NULL DEFAULT 1'],
            ['tenancies', 'monitor_frequency', 'INT UNSIGNED NOT NULL DEFAULT 1'],
            ['servers', 'health_uri', 'VARCHAR(2048) DEFAULT NULL'],
            ['servers', 'monitor_frequency', 'INT UNSIGNED NOT NULL DEFAULT 1'],
            ['tenancies', 'monitor_type', 'VARCHAR(32) DEFAULT NULL'],
            ['servers', 'monitor_type', 'VARCHAR(32) DEFAULT NULL'],
        ];
        foreach ($columns as [$table, $column, $definition]) {
            if ($this->tableExists($table) && !$this->columnExists($column, $table)) {
                $ready = $this->executeDdl(
                    sprintf('ALTER TABLE `%s` ADD `%s` %s', $table, $column, $definition),
                    $output
                ) && $ready;
            }
        }

        return $ready;
    }

    /**
     * Runs a registry DDL statement. A missing ALTER privilege is not fatal: the
     * registry credential may be read/update only, so log the statement to apply
     * manually and let the installer continue.
     */
    private function executeDdl(string $sql, OutputInterface $output): bool
    {
        try {
            $this->connection->executeStatement($sql);

            return true;
        } catch (DriverException $exception) {
            if (!$this->isPermissionDenied($exception)) {
                throw $exception;
            }

            $this->warn(
                $output,
                'registry DDL skipped, user lacks ALTER; apply manually with a privileged user',
                [
                    'sql' => (string) preg_replace('/\s+/', ' ', trim($sql)),
                    'error' => $exception->getMessage(),
                ]
            );

            return false;
        }
    }

    private function isPermissionDenied(DriverException $exception): bool
    {
        return in_array((int) $exception->getCode(), self::PERMISSION_DENIED_CODES, true);
    }

    /**
     * @param array<string, string> $context
     */
    private function warn(OutputInterface $output, string $message, array $context, bool $error = false): void
    {
        $error
            ? $this->logger->error('[tenant:install:pending] ' . $message, $context)
            : $this->logger->warning('[tenant:install:pending] ' . $message, $context);

        $details = '';
        foreach ($context as $key => $value) {
            $details .= sprintf(' | %s=%s', $key, $value);
        }
        $output->writeln(sprintf('[tenant:install:pending] %s: %s%s', $error ? 'error' : 'warning', $message, $details));
    }

    private function tableExists(string $tableName): bool
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*)
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?',
            [$tableName]
        ) > 0;
    }

    private function columnExists(string $columnName, string $tableName = 'tenancies'): bool
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*)
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = ?',
            [$tableName, $columnName]
        ) > 0;
    }

    /**
     * @return array<int, array{id: int|string, app_host: string}>
     */
    private function findPendingTenants(int $limit, string $domain = ''): array
    {
        if ($store = $this->pgStore()) {
            return $store->findPending($limit, $domain);
        }

        $where = [
            '`installation_status` = "pending"',
        ];
        $params = [];
        $types = [];

        if ($domain !== '') {
            $where[] = '`app_host` = :domain';
            $params['domain'] = $domain;
            $types['domain'] = ParameterType::STRING;
        }

        return $this->connection->executeQuery(
            sprintf(
                'SELECT `id`, `app_host`
                 FROM `tenancies`
                 WHERE %s
                 ORDER BY `id`
                 LIMIT %d',
                implode(' AND ', $where),
                $limit
            ),
            $params,
            $types
        )->fetchAllAssociative();
    }

    private function claimTenant(int $id): bool
    {
        if ($store = $this->pgStore()) {
            return $store->setStatus($id, 'installing', 'pending');
        }

        return $this->connection->executeStatement(
            'UPDATE `tenancies`
             SET `installation_status` = "installing"
             WHERE `id` = :id
               AND `installation_status` = "pending"',
            [
                'id' => $id,
            ],
            [
                'id' => ParameterType::INTEGER,
            ]
        ) === 1;
    }

    private function installTenant(string $domain, OutputInterface $output): int
    {
        if ($domain === '') {
            return Command::FAILURE;
        }

        $output->writeln(sprintf('[tenant:install:pending] installing | domain=%s', $domain));

        $command = $this->getApplication()?->find('tenant:migrations:migrate');
        if (!$command instanceof Command) {
            $this->markFailed($domain);

            return Command::FAILURE;
        }

        $input = new ArrayInput([
            'command' => 'tenant:migrations:migrate',
            '--domain' => $domain,
            '--allow-no-migration' => true,
            '--query-time' => true,
        ]);
        $input->setInteractive(false);

        try {
            $exitCode = $command->run($input, $output);
        } finally {
            $this->databaseSwitchService->switchBackToOriginalDatabase();
        }

        if ($exitCode === Command::SUCCESS) {
            $this->markInstalled($domain);
            $output->writeln(sprintf('[tenant:install:pending] installed | domain=%s', $domain));

            return Command::SUCCESS;
        }

        $this->markFailed($domain);
        $output->writeln(sprintf('[tenant:install:pending] failed | domain=%s | status=%d', $domain, $exitCode));

        return Command::FAILURE;
    }

    private function markInstalled(string $domain): void
    {
        if ($store = $this->pgStore()) {
            $store->setStatus((int) $store->findIdByHost($domain), 'installed');

            return;
        }

        $this->connection->executeStatement(
            'UPDATE `tenancies`
             SET `installation_status` = "installed"
             WHERE `app_host` = :domain',
            ['domain' => $domain],
            ['domain' => ParameterType::STRING]
        );
    }

    private function markFailed(string $domain): void
    {
        if ($store = $this->pgStore()) {
            $store->setStatus((int) $store->findIdByHost($domain), 'failed');

            return;
        }

        $this->connection->executeStatement(
            'UPDATE `tenancies`
             SET `installation_status` = "failed"
             WHERE `app_host` = :domain',
            ['domain' => $domain],
            ['domain' => ParameterType::STRING]
        );
    }

    private function normalizePositiveInt(mixed $value, int $default, int $max): int
    {
        $normalized = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 1,
                'max_range' => $max,
            ],
        ]);

        return is_int($normalized) ? $normalized : $default;
    }
}
