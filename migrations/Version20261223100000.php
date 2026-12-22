<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Journal des mouvements des factures fournisseur */
final class Version20261223100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Journal des mouvements des factures fournisseur';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE supplier_invoice_entry (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, kind VARCHAR(12) NOT NULL, amount NUMERIC(14, 3) NOT NULL, date DATE NOT NULL, reference VARCHAR(80) DEFAULT NULL, reason VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, invoice_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_4264D022989F1FD FOREIGN KEY (invoice_id) REFERENCES supplier_invoice (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_4264D02B03A8386 FOREIGN KEY (created_by_id) REFERENCES "user" (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX idx_sinv_entry_invoice ON supplier_invoice_entry (invoice_id);');
        $this->addSql('CREATE INDEX IDX_4264D02B03A8386 ON supplier_invoice_entry (created_by_id);');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
