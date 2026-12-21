<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Pro forma, factures d'acompte, contrats de facturation périodique.
 */
final class Version20261221240000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Contrats périodiques, pro forma et factures d\'acompte.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE contract (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, number VARCHAR(40) NOT NULL, title VARCHAR(160) NOT NULL, frequency VARCHAR(12) NOT NULL, start_date DATE NOT NULL, end_date DATE DEFAULT NULL, next_invoice_date DATE NOT NULL, active BOOLEAN DEFAULT 1 NOT NULL, payment_terms INTEGER DEFAULT 30 NOT NULL, auto_validate BOOLEAN DEFAULT 0 NOT NULL, notes CLOB DEFAULT NULL, last_invoiced_at DATETIME DEFAULT NULL, invoices_generated INTEGER DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, customer_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_E98F2859979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_E98F28599395C3F3 FOREIGN KEY (customer_id) REFERENCES third_party (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_E98F2859B03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE TABLE contract_line (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, designation VARCHAR(255) NOT NULL, quantity NUMERIC(14, 3) NOT NULL, unit_price NUMERIC(14, 3) NOT NULL, discount_percent NUMERIC(5, 2) NOT NULL, tax_rate NUMERIC(5, 2) NOT NULL, contract_id INTEGER NOT NULL, product_id INTEGER DEFAULT NULL, CONSTRAINT FK_B961FA9E2576E0FD FOREIGN KEY (contract_id) REFERENCES contract (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_B961FA9E4584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_B961FA9E2576E0FD ON contract_line (contract_id)');
        $this->addSql('CREATE INDEX IDX_B961FA9E4584665A ON contract_line (product_id)');
        $this->addSql('CREATE INDEX idx_contract_next ON contract (company_id, active, next_invoice_date)');
        $this->addSql('CREATE INDEX IDX_E98F2859979B1AD6 ON contract (company_id)');
        $this->addSql('CREATE INDEX IDX_E98F28599395C3F3 ON contract (customer_id)');
        $this->addSql('CREATE INDEX IDX_E98F2859B03A8386 ON contract (created_by_id)');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN proforma_number VARCHAR(40) DEFAULT NULL');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN proforma_issued_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN invoice_kind VARCHAR(10) DEFAULT \'standard\' NOT NULL');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN deposits_applied NUMERIC(14, 3) DEFAULT \'0\' NOT NULL');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN applied_deposits CLOB DEFAULT NULL');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN contract_id INTEGER DEFAULT NULL REFERENCES contract (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_646D98372576E0FD ON commercial_document (contract_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Migration non réversible sous SQLite.');
    }
}
