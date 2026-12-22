<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Avoirs fournisseur sur les factures fournisseur */
final class Version20261223090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Avoirs fournisseur sur les factures fournisseur';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE supplier_invoice ADD COLUMN credited_amount NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL;');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
