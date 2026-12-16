<?php

declare(strict_types=1);

namespace DoctrineMigrations\MultiTenancy;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210140000 extends AbstractMigration
{
    private const TABLES = ['tenancies', 'servers'];

    public function getDescription(): string
    {
        return 'Add monitor_frequency to tenancies and servers: how often, in minutes, the monitor checks the host (default 1).';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            if ($this->tableExists($table) && !$this->columnExists($table, 'monitor_frequency')) {
                $this->addSql(sprintf('ALTER TABLE `%s` ADD `monitor_frequency` INT UNSIGNED NOT NULL DEFAULT 1', $table));
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            if ($this->tableExists($table) && $this->columnExists($table, 'monitor_frequency')) {
                $this->addSql(sprintf('ALTER TABLE `%s` DROP COLUMN `monitor_frequency`', $table));
            }
        }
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

    private function columnExists(string $tableName, string $columnName): bool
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
}
