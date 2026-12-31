<?php

namespace ControleOnline\Command;

use ControleOnline\Registry\PgTenancyRegistry;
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
    /** Owner and next step of each exception reason (acceptance of #56: exception report with owner). */
    private const NEXT_STEP = [
        SsoUserInventory::REASON_OTHER_PERSON => ['owner' => 'admin do tenant', 'next_step' => 'Confirmar se é a mesma pessoa: corrigir o e-mail/login no tenant e rodar /sso/reconcile, ou pedir junção (POST /sso/merges/decide).'],
        SsoUserInventory::REASON_UNVERIFIED => ['owner' => 'usuário (posse do e-mail)', 'next_step' => 'Login antigo continua valendo. Ativar o vínculo exige prova de posse do e-mail (promoção review -> active ainda não existe no api-auth) ou decisão do coordenador de rodar com --merge-unverified depois de ler as contagens.'],
    ];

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
            ->addOption('report-file', null, InputOption::VALUE_REQUIRED, 'Grava o relatório (só contagens) em JSON.')
            ->addOption('exceptions-file', null, InputOption::VALUE_REQUIRED, 'Grava as exceções (tenant, id do usuário legado, motivo, dono, próximo passo; sem e-mail) em JSON.')
            ->addOption('merge-unverified', null, InputOption::VALUE_NONE, 'Ativa vínculos de e-mail não confirmado presente em vários tenants (padrão: revisão).');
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
        $failures = [];
        $this->switcher->switchBackToOriginalDatabase();
        $servers = PgTenancyRegistry::enabled() ? (new PgTenancyRegistry())->getHostsByServer() : $this->connection->fetchAllAssociative(
            'SELECT server_id, GROUP_CONCAT(DISTINCT app_host ORDER BY app_host) AS hosts FROM tenancies WHERE TRIM(COALESCE(app_host, "")) <> "" GROUP BY server_id ORDER BY MIN(id)'
        );
        foreach ($servers as $server) {
            $hosts = explode(',', (string) $server['hosts']);
            $label = 'db' . $server['server_id'];
            try {
                $this->switcher->switchDatabaseByDomain($hosts[0]);
                $tenants[$label] = ['hosts' => $hosts, 'tenant_id' => (string) $server['server_id'], 'users' => SsoUserInventory::readTenant($this->connection)];
            } catch (\Throwable $e) {
                $failures[$label] = get_class($e);
                $output->writeln(sprintf('<comment>%s: leitura falhou (%s)</comment>', $label, get_class($e)));
            } finally {
                $this->switcher->switchBackToOriginalDatabase();
            }
        }

        $report = SsoUserInventory::consolidate($tenants, (bool) $input->getOption('merge-unverified'));
        $exceptions = array_map(static fn (array $e): array => $e + self::NEXT_STEP[$e['reason']], $report['exceptions']);
        $public = [
            'mode' => $execute ? 'execute' : 'dry-run',
            'summary' => $report['summary'],
            'per_tenant' => $report['per_tenant'],
            'hosts_per_tenant' => array_map(static fn (array $t): int => count($t['hosts']), $tenants),
            'read_failures' => $failures,
            'review_by_reason' => array_count_values(array_column($report['exceptions'], 'reason')),
            'next_step_by_reason' => self::NEXT_STEP,
        ];
        if ($file = $input->getOption('exceptions-file')) {
            file_put_contents((string) $file, json_encode($exceptions, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }
        $json = json_encode($public, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $output->writeln($json);
        if ($file = $input->getOption('report-file')) {
            file_put_contents((string) $file, $json);
        }
        if (!$execute) {
            $output->writeln('dry-run: nada foi gravado.');

            return Command::SUCCESS;
        }
        if ($failures !== []) {
            // a tenant that could not be read would be missing from the duplicate grouping: refuse a partial run
            $output->writeln('<error>--execute recusado: há tenant com leitura falha (read_failures).</error>');

            return Command::FAILURE;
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
