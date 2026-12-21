<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Offres fournisseurs, seuils d approbation, reservation des transferts. */
final class Version20261221290000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Offres fournisseurs, seuils d approbation, reservation des transferts.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE supplier_offer (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, unit_price NUMERIC(14, 3) NOT NULL, min_quantity NUMERIC(14, 3) DEFAULT \'1.000\' NOT NULL, lead_time_days INTEGER DEFAULT 0 NOT NULL, valid_until DATE DEFAULT NULL, reference VARCHAR(80) DEFAULT NULL, notes CLOB DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, product_id INTEGER NOT NULL, supplier_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_F0CD8514979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_F0CD85144584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_F0CD85142ADD6D8C FOREIGN KEY (supplier_id) REFERENCES third_party (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_F0CD8514B03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX idx_offer_product ON supplier_offer (company_id, product_id);');
        $this->addSql('CREATE INDEX IDX_F0CD8514979B1AD6 ON supplier_offer (company_id);');
        $this->addSql('CREATE INDEX IDX_F0CD85144584665A ON supplier_offer (product_id);');
        $this->addSql('CREATE INDEX IDX_F0CD85142ADD6D8C ON supplier_offer (supplier_id);');
        $this->addSql('CREATE INDEX IDX_F0CD8514B03A8386 ON supplier_offer (created_by_id);');
        $this->addSql('ALTER TABLE stock_transfer_line ADD COLUMN reserved_quantity NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL;');
        $this->addSql('ALTER TABLE company ADD COLUMN purchase_auto_approve_below NUMERIC(14, 2) DEFAULT \'0.00\' NOT NULL;');
        $this->addSql('ALTER TABLE company ADD COLUMN purchase_buyer_limit NUMERIC(14, 2) DEFAULT \'0.00\' NOT NULL;');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
