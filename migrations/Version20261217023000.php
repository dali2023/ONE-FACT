<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Facturation regroupée : imputation des avoirs sur une facture (d'origine ou regroupée).
 * SQLite : ajout de la colonne + index + backfill des avoirs existants vers leur facture parente.
 */
final class Version20261217023000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajout de commercial_document.imputed_invoice_id (imputation des avoirs sur une facture) avec backfill des avoirs existants.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN imputed_invoice_id INTEGER DEFAULT NULL REFERENCES commercial_document (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX idx_document_imputed_invoice ON commercial_document (imputed_invoice_id)');
        $this->addSql("UPDATE commercial_document SET imputed_invoice_id = parent_id WHERE type = 'credit_note' AND parent_id IS NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_document_imputed_invoice');
        $this->addSql('ALTER TABLE commercial_document DROP COLUMN imputed_invoice_id');
    }
}
