<?php

declare(strict_types=1);

namespace DoctrineMigrations\MultiTenancy;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210160000 extends AbstractMigration
{
    private const TABLES = ['tenancies', 'servers'];

    public function getDescription(): string
    {
        return 'Add monitor_type to tenancies and servers: what the host is (wordpress, api, app...), so the monitor knows what to read from /health.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            if ($this->tableExists($table) && !$this->columnExists($table, 'monitor_type')) {
                $this->addSql(sprintf('ALTER TABLE `%s` ADD `monitor_type` VARCHAR(32) DEFAULT NULL', $table));
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            if ($this->tableExists($table) && $this->columnExists($table, 'monitor_type')) {
                $this->addSql(sprintf('ALTER TABLE `%s` DROP COLUMN `monitor_type`', $table));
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
