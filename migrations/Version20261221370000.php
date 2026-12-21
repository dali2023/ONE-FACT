<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** File de taches asynchrones */
final class Version20261221370000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'File de taches asynchrones';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE async_job (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, type VARCHAR(40) NOT NULL, payload CLOB NOT NULL, status VARCHAR(12) NOT NULL, attempts INTEGER NOT NULL, max_attempts INTEGER NOT NULL, available_at DATETIME NOT NULL, last_error VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL);');
        $this->addSql('CREATE INDEX idx_async_job_due ON async_job (status, available_at);');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
