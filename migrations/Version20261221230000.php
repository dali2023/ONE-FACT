<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Factures fournisseurs et rapprochement 3 voies.
 */
final class Version20261221230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tables supplier_invoice / supplier_invoice_line, tolérances de rapprochement.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE supplier_invoice (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, number VARCHAR(40) NOT NULL, supplier_reference VARCHAR(60) NOT NULL, invoice_date DATE NOT NULL, due_date DATE DEFAULT NULL, currency VARCHAR(3) NOT NULL, subtotal NUMERIC(14, 3) NOT NULL, tax_total NUMERIC(14, 3) NOT NULL, total NUMERIC(14, 3) NOT NULL, paid_amount NUMERIC(14, 3) NOT NULL, status VARCHAR(20) NOT NULL, match_status VARCHAR(16) DEFAULT \'not_checked\' NOT NULL, match_report CLOB DEFAULT NULL, override_reason CLOB DEFAULT NULL, notes CLOB DEFAULT NULL, last_payment_at DATETIME DEFAULT NULL, payment_reference VARCHAR(80) DEFAULT NULL, approved_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, supplier_id INTEGER NOT NULL, purchase_order_id INTEGER DEFAULT NULL, created_by_id INTEGER DEFAULT NULL, approved_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_1100635B979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_1100635B2ADD6D8C FOREIGN KEY (supplier_id) REFERENCES third_party (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_1100635BA45D7E6A FOREIGN KEY (purchase_order_id) REFERENCES commercial_document (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_1100635BB03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_1100635B2D234F6A FOREIGN KEY (approved_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_supplier_invoice_status ON supplier_invoice (company_id, status)');
        $this->addSql('CREATE UNIQUE INDEX uniq_supplier_invoice_ref ON supplier_invoice (company_id, supplier_id, supplier_reference)');
        $this->addSql('CREATE INDEX IDX_1100635B979B1AD6 ON supplier_invoice (company_id)');
        $this->addSql('CREATE INDEX IDX_1100635B2ADD6D8C ON supplier_invoice (supplier_id)');
        $this->addSql('CREATE INDEX IDX_1100635BA45D7E6A ON supplier_invoice (purchase_order_id)');
        $this->addSql('CREATE INDEX IDX_1100635BB03A8386 ON supplier_invoice (created_by_id)');
        $this->addSql('CREATE INDEX IDX_1100635B2D234F6A ON supplier_invoice (approved_by_id)');
        $this->addSql('CREATE TABLE supplier_invoice_line (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, designation VARCHAR(255) NOT NULL, quantity NUMERIC(14, 3) NOT NULL, unit_price NUMERIC(14, 3) NOT NULL, tax_rate NUMERIC(5, 2) NOT NULL, total_ht NUMERIC(14, 3) NOT NULL, total_ttc NUMERIC(14, 3) NOT NULL, invoice_id INTEGER NOT NULL, order_line_id INTEGER DEFAULT NULL, product_id INTEGER DEFAULT NULL, CONSTRAINT FK_B9B841CA2989F1FD FOREIGN KEY (invoice_id) REFERENCES supplier_invoice (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_B9B841CABB01DC09 FOREIGN KEY (order_line_id) REFERENCES document_line (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_B9B841CA4584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_B9B841CA2989F1FD ON supplier_invoice_line (invoice_id)');
        $this->addSql('CREATE INDEX IDX_B9B841CABB01DC09 ON supplier_invoice_line (order_line_id)');
        $this->addSql('CREATE INDEX IDX_B9B841CA4584665A ON supplier_invoice_line (product_id)');
        $this->addSql('ALTER TABLE company ADD COLUMN match_price_tolerance NUMERIC(5, 2) DEFAULT \'2.00\' NOT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN match_qty_tolerance NUMERIC(5, 2) DEFAULT \'0.00\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE supplier_invoice_line');
        $this->addSql('DROP TABLE supplier_invoice');
    }
}
