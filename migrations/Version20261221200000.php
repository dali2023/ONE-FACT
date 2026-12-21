<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Concurrence stock : verrou optimiste (colonne version) sur stock_level et stock_lot.
 */
final class Version20261221200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajout de la colonne version (verrou optimiste) sur stock_level et stock_lot.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stock_level ADD COLUMN version INTEGER DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE stock_lot ADD COLUMN version INTEGER DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('SQLite ne permet pas de supprimer une colonne simplement.');
    }
}
