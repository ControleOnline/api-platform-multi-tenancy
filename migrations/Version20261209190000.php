<?php

declare(strict_types=1);

namespace DoctrineMigrations\MultiTenancy;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add servers.health_uri: the address the monitor checks for a server (empty = not monitored).';
    }

    public function up(Schema $schema): void
    {
        if (!$this->tableExists('servers') || $this->columnExists('servers', 'health_uri')) {
            return;
        }

        $this->addSql('ALTER TABLE `servers` ADD `health_uri` VARCHAR(2048) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        if ($this->tableExists('servers') && $this->columnExists('servers', 'health_uri')) {
            $this->addSql('ALTER TABLE `servers` DROP COLUMN `health_uri`');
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
