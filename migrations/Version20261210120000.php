<?php

declare(strict_types=1);

namespace DoctrineMigrations\MultiTenancy;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add tenancies.monitored: whether the monitor checks this tenancy (1 = yes, default; 0 = never).';
    }

    public function up(Schema $schema): void
    {
        if (!$this->tableExists('tenancies') || $this->columnExists('tenancies', 'monitored')) {
            return;
        }

        $this->addSql('ALTER TABLE `tenancies` ADD `monitored` TINYINT(1) NOT NULL DEFAULT 1');
    }

    public function down(Schema $schema): void
    {
        if ($this->tableExists('tenancies') && $this->columnExists('tenancies', 'monitored')) {
            $this->addSql('ALTER TABLE `tenancies` DROP COLUMN `monitored`');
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
