<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Sso\SsoCentralSink;
use ControleOnline\Sso\SsoUserInventory;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * api-platform-multi-tenancy#56. DRY-RUN BY DEFAULT: reads every tenant database and prints counts only
 * (no e-mails, names or phones). EVERY user migrates (nobody is left out). The real run needs --execute AND --backup-file pointing to an existing,
 * non-empty dump made before. Rollback: sso:users:migrate --rollback-batch=<id>.
 */
#[AsCommand(name: 'sso:users:migrate', description: 'Migra usuários de todos os tenants para o login central (dry-run por padrão).')]
final class SsoUsersMigrateCommand extends Command
{
    public function __construct(private Connection $connection, private DatabaseSwitchService $switcher)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('execute', null, InputOption::VALUE_NONE, 'Grava no login central. Sem isso é só dry-run.')
            ->addOption('backup-file', null, InputOption::VALUE_REQUIRED, 'Dump feito antes (obrigatório com --execute).')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Id do lote (default: sso-AAAAMMDD-HHMMSS).')
            ->addOption('rollback-batch', null, InputOption::VALUE_REQUIRED, 'Desfaz o que o lote criou no login central.')
            ->addOption('report-file', null, InputOption::VALUE_REQUIRED, 'Grava o relatório (só contagens) em JSON.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $env = array_merge($_ENV, $_SERVER);
        if ($rollback = $input->getOption('rollback-batch')) {
            $result = $this->sink($env)->rollback((string) $rollback);
            $output->writeln('rollback: ' . json_encode($result));

            return Command::SUCCESS;
        }

        $execute = (bool) $input->getOption('execute');
        if ($execute) {
            $backup = (string) $input->getOption('backup-file');
            if ($backup === '' || !is_file($backup) || filesize($backup) === 0) {
                $output->writeln('<error>--execute exige --backup-file com um dump existente e não vazio.</error>');

                return Command::FAILURE;
            }
        }

        $tenants = [];
        $this->switcher->switchBackToOriginalDatabase();
        $servers = $this->connection->fetchAllAssociative(
            'SELECT server_id, GROUP_CONCAT(DISTINCT app_host ORDER BY app_host) AS hosts FROM tenancies WHERE TRIM(COALESCE(app_host, "")) <> "" GROUP BY server_id ORDER BY MIN(id)'
        );
        foreach ($servers as $server) {
            $hosts = explode(',', (string) $server['hosts']);
            $label = 'db' . $server['server_id'];
            try {
                $this->switcher->switchDatabaseByDomain($hosts[0]);
                $tenants[$label] = ['hosts' => $hosts, 'tenant_id' => (string) $server['server_id'], 'users' => SsoUserInventory::readTenant($this->connection)];
            } catch (\Throwable $e) {
                $output->writeln(sprintf('<comment>%s: leitura falhou (%s)</comment>', $label, get_class($e)));
            } finally {
                $this->switcher->switchBackToOriginalDatabase();
            }
        }

        $report = SsoUserInventory::consolidate($tenants);
        $public = ['mode' => $execute ? 'execute' : 'dry-run', 'summary' => $report['summary'], 'per_tenant' => $report['per_tenant'], 'hosts_per_tenant' => array_map(static fn (array $t): int => count($t['hosts']), $tenants), 'review_by_reason' => array_count_values(array_column($report['exceptions'], 'reason'))];
        $json = json_encode($public, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $output->writeln($json);
        if ($file = $input->getOption('report-file')) {
            file_put_contents((string) $file, $json);
        }
        if (!$execute) {
            $output->writeln('dry-run: nada foi gravado.');

            return Command::SUCCESS;
        }

        $batch = (string) ($input->getOption('batch') ?: 'sso-' . date('Ymd-His'));
        $stats = $this->sink($env)->apply($report['identities'], $batch);
        $output->writeln(sprintf('batch=%s %s', $batch, json_encode($stats)));
        $output->writeln(sprintf('caminho de volta: sso:users:migrate --rollback-batch=%s', $batch));

        return Command::SUCCESS;
    }

    private function sink(array $env): SsoCentralSink
    {
        foreach (['SSO_DB_HOST', 'SSO_DB_USER', 'SSO_DB_PASSWORD', 'SUPABASE_URL', 'SUPABASE_SERVICE_KEY'] as $name) {
            if (empty($env[$name])) {
                throw new \RuntimeException("Variável de ambiente ausente: $name");
            }
        }

        return new SsoCentralSink($env);
    }
}
