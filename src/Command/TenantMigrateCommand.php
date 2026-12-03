<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Process\Process;
use Throwable;

#[AsCommand(
    name: 'tenant:migrations:migrate',
    description: 'Proxy para migrar um novo banco de dados de tenant.',
)]
final class TenantMigrateCommand extends DefaultCommand
{

    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('tenant:migrations:migrate');
    }

    protected function configure(): void
    {
        $this
            ->setAliases(['t:m:m'])
            ->setDescription('Proxy para executar doctrine:migrations:migrate para um banco de dados específico.')
            ->addArgument('version', InputArgument::OPTIONAL, 'O número da versão (AAAAMMDDHHMMSS) ou alias (first, prev, next, latest) para migrar.', 'latest')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Executar a migração como uma simulação.')
            ->addOption('query-time', null, InputOption::VALUE_NONE, 'Medir o tempo de todas as consultas individualmente.')
            ->addOption('allow-no-migration', null, InputOption::VALUE_NONE, 'Não lançar uma exceção quando nenhuma alteração for detectada.');
    }

    /**
     * Without --domain every tenant database is migrated in its own process: in a single process
     * Doctrine reuses the migration instances, so after the first tenant the next ones failed with
     * "The migration is frozen and cannot be edited anymore" (app-community#1801).
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('domain')) {
            return parent::execute($input, $output);
        }
        $application = $this->getApplication();
        $projectDir = $application && method_exists($application, 'getKernel')
            ? $application->getKernel()->getProjectDir()
            : (string) getcwd();
        $exitCode = Command::SUCCESS;
        foreach ($this->databaseSwitchService->getAllTenantDomains() as $tenant) {
            $command = [PHP_BINARY, $projectDir . '/bin/console', 'tenant:migrations:migrate', '--domain=' . $tenant['app_host'], '--no-interaction'];
            $version = (string) ($input->getArgument('version') ?: '');
            if ($version !== '') {
                $command[] = $version;
            }
            foreach (['dry-run', 'query-time', 'allow-no-migration'] as $flag) {
                if ($input->getOption($flag)) {
                    $command[] = '--' . $flag;
                }
            }
            $process = new Process($command, $projectDir, null, null, 1800);
            $process->run(static function (string $type, string $buffer) use ($output): void {
                $output->write($buffer);
            });
            if (!$process->isSuccessful()) {
                $exitCode = Command::FAILURE;
            }
        }

        return $exitCode;
    }

    protected function runCommand(): int
    {
        // ALEMAC // 2026/03/03 15:00:00
        $domain = $this->input->getOption('domain') ?: 'all-domains';
        $version = $this->input->getArgument('version') ?: 'latest';

        $this->addLog(sprintf('[tenant:migrations:migrate] Iniciando migração | domain=%s | version=%s', $domain, $version));

        $newInput = new ArrayInput([
            'version' => $this->input->getArgument('version'),
            '--dry-run' => $this->input->getOption('dry-run'),
            '--query-time' => $this->input->getOption('query-time'),
            '--allow-no-migration' => $this->input->getOption('allow-no-migration'),
        ]);
        $newInput->setInteractive(false);
        $command = $this->getApplication()->find('doctrine:migrations:migrate');

        try {
            $statusCode = $command->run($newInput, $this->output);

            if ($statusCode === Command::SUCCESS) {
                // ALEMAC // 2026/03/03 15:00:00
                $this->addLog(sprintf('[tenant:migrations:migrate] SUCESSO | domain=%s | version=%s', $domain, $version));
            } else {
                // ALEMAC // 2026/03/03 15:00:00
                $this->addLog(sprintf('[tenant:migrations:migrate] ERRO | domain=%s | version=%s | motivo=status_code_%d', $domain, $version, $statusCode));
            }

            return $statusCode;
        } catch (Throwable $exception) {
            // ALEMAC // 2026/03/03 15:00:00
            $this->addLog(sprintf(
                '[tenant:migrations:migrate] ERRO | domain=%s | version=%s | motivo=%s',
                $domain,
                $version,
                $exception->getMessage()
            ));

            return Command::FAILURE;
        }
    }
}
