<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Demandes d'achat et paramètres de réapprovisionnement des articles (stock cible, multiple, délai).
 */
final class Version20261221160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de purchase_request, purchase_request_line ; product.max_stock, order_multiple, lead_time_days.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE purchase_request (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, reference VARCHAR(40) NOT NULL, status VARCHAR(20) NOT NULL, source VARCHAR(20) NOT NULL, needed_by DATE DEFAULT NULL, reason VARCHAR(255) DEFAULT NULL, decision_note CLOB DEFAULT NULL, created_at DATETIME NOT NULL, decided_at DATETIME DEFAULT NULL, company_id INTEGER NOT NULL, warehouse_id INTEGER DEFAULT NULL, requested_by_id INTEGER DEFAULT NULL, decided_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_204D45E6979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_204D45E65080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_204D45E64DA1E751 FOREIGN KEY (requested_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_204D45E6E26B496B FOREIGN KEY (decided_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_purchase_request_ref ON purchase_request (company_id, reference)');
        $this->addSql('CREATE INDEX IDX_204D45E6979B1AD6 ON purchase_request (company_id)');
        $this->addSql('CREATE INDEX IDX_204D45E65080ECDE ON purchase_request (warehouse_id)');
        $this->addSql('CREATE INDEX IDX_204D45E64DA1E751 ON purchase_request (requested_by_id)');
        $this->addSql('CREATE INDEX IDX_204D45E6E26B496B ON purchase_request (decided_by_id)');
        $this->addSql('CREATE TABLE purchase_request_line (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, quantity NUMERIC(14, 3) NOT NULL, estimated_cost NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL, note VARCHAR(255) DEFAULT NULL, request_id INTEGER NOT NULL, product_id INTEGER NOT NULL, variant_id INTEGER DEFAULT NULL, supplier_id INTEGER DEFAULT NULL, purchase_order_id INTEGER DEFAULT NULL, CONSTRAINT FK_6AA964AC427EB8A5 FOREIGN KEY (request_id) REFERENCES purchase_request (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6AA964AC4584665A FOREIGN KEY (product_id) REFERENCES product (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6AA964AC3B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6AA964AC2ADD6D8C FOREIGN KEY (supplier_id) REFERENCES third_party (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6AA964ACA45D7E6A FOREIGN KEY (purchase_order_id) REFERENCES commercial_document (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_6AA964AC427EB8A5 ON purchase_request_line (request_id)');
        $this->addSql('CREATE INDEX IDX_6AA964AC4584665A ON purchase_request_line (product_id)');
        $this->addSql('CREATE INDEX IDX_6AA964AC3B69A9AF ON purchase_request_line (variant_id)');
        $this->addSql('CREATE INDEX IDX_6AA964AC2ADD6D8C ON purchase_request_line (supplier_id)');
        $this->addSql('CREATE INDEX IDX_6AA964ACA45D7E6A ON purchase_request_line (purchase_order_id)');
        $this->addSql('ALTER TABLE product ADD COLUMN max_stock NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL');
        $this->addSql('ALTER TABLE product ADD COLUMN order_multiple NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL');
        $this->addSql('ALTER TABLE product ADD COLUMN lead_time_days INTEGER DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE purchase_request_line');
        $this->addSql('DROP TABLE purchase_request');
        $this->addSql('ALTER TABLE product DROP COLUMN lead_time_days');
        $this->addSql('ALTER TABLE product DROP COLUMN order_multiple');
        $this->addSql('ALTER TABLE product DROP COLUMN max_stock');
    }
}
