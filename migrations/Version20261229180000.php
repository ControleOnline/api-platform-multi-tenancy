<?php

declare(strict_types=1);

namespace DoctrineMigrations\MultiTenancy;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The WebSocket server is replaced by Firebase (api-platform-multi-tenancy#67): the scheduler must stop
 * restarting it every minute. The process already running keeps going until it is stopped by hand.
 */
final class Version20261229180000 extends AbstractMigration
{
    public const COMMAND = 'websocket:start';

    public function getDescription(): string
    {
        return 'Disable the websocket:start cron job (WebSocket replaced by Firebase).';
    }

    public function up(Schema $schema): void
    {
        if (!$this->tableExists('cron_jobs')) {
            return;
        }

        $this->addSql(
            'UPDATE `cron_jobs` SET `enabled` = 0, `updated_at` = NOW() WHERE `command` = :command AND `enabled` <> 0',
            ['command' => self::COMMAND]
        );
    }

    public function down(Schema $schema): void
    {
        if (!$this->tableExists('cron_jobs')) {
            return;
        }

        $this->addSql(
            'UPDATE `cron_jobs` SET `enabled` = 1, `updated_at` = NOW() WHERE `command` = :command',
            ['command' => self::COMMAND]
        );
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
}
