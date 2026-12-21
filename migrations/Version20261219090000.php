<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Multi-société, variantes, lots/péremption, valorisation stock, règlements étendus,
 * rapprochement bancaire, e-mails, webhooks, facturation/relances automatiques.
 */
final class Version20261219090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Multi-société (adhésions, rôles par société), variantes, lots FIFO/CUMP, règlements (annulation/remboursement/rapprochement), e-mails, webhooks, planification.';
    }

    public function up(Schema $schema): void
    {
        // Nouvelles tables
        $this->addSql('CREATE TABLE company_membership (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, role VARCHAR(30) NOT NULL, active BOOLEAN DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, user_id INTEGER NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_3B713B13A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_3B713B13979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_membership_user_company ON company_membership (user_id, company_id)');
        $this->addSql('CREATE INDEX IDX_3B713B13A76ED395 ON company_membership (user_id)');
        $this->addSql('CREATE INDEX IDX_3B713B13979B1AD6 ON company_membership (company_id)');

        $this->addSql('CREATE TABLE product_variant (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, sku VARCHAR(60) NOT NULL, name VARCHAR(180) DEFAULT NULL, attributes CLOB DEFAULT NULL, barcode VARCHAR(80) DEFAULT NULL, sale_price NUMERIC(14, 3) DEFAULT NULL, purchase_cost NUMERIC(14, 3) DEFAULT NULL, active BOOLEAN NOT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, product_id INTEGER NOT NULL, CONSTRAINT FK_209AA41D979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_209AA41D4584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_variant_product_sku ON product_variant (product_id, sku)');
        $this->addSql('CREATE INDEX IDX_209AA41D979B1AD6 ON product_variant (company_id)');
        $this->addSql('CREATE INDEX IDX_209AA41D4584665A ON product_variant (product_id)');

        $this->addSql('CREATE TABLE stock_lot (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, lot_number VARCHAR(60) NOT NULL, expiry_date DATE DEFAULT NULL, quantity NUMERIC(14, 3) NOT NULL, initial_quantity NUMERIC(14, 3) NOT NULL, unit_cost NUMERIC(14, 3) NOT NULL, source_type VARCHAR(30) DEFAULT NULL, source_id INTEGER DEFAULT NULL, received_at DATETIME NOT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, product_id INTEGER NOT NULL, variant_id INTEGER DEFAULT NULL, warehouse_id INTEGER NOT NULL, CONSTRAINT FK_7DEF9C8D979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_7DEF9C8D4584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_7DEF9C8D3B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_7DEF9C8D5080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_lot_expiry ON stock_lot (company_id, expiry_date)');
        $this->addSql('CREATE INDEX IDX_7DEF9C8D979B1AD6 ON stock_lot (company_id)');
        $this->addSql('CREATE INDEX IDX_7DEF9C8D4584665A ON stock_lot (product_id)');
        $this->addSql('CREATE INDEX IDX_7DEF9C8D3B69A9AF ON stock_lot (variant_id)');
        $this->addSql('CREATE INDEX IDX_7DEF9C8D5080ECDE ON stock_lot (warehouse_id)');

        $this->addSql('CREATE TABLE email_log (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, type VARCHAR(30) NOT NULL, to_email VARCHAR(180) NOT NULL, subject VARCHAR(255) NOT NULL, body CLOB DEFAULT NULL, status VARCHAR(20) NOT NULL, error CLOB DEFAULT NULL, attachments CLOB DEFAULT NULL, created_at DATETIME NOT NULL, sent_at DATETIME DEFAULT NULL, company_id INTEGER NOT NULL, third_party_id INTEGER DEFAULT NULL, document_id INTEGER DEFAULT NULL, user_id INTEGER DEFAULT NULL, CONSTRAINT FK_6FB4883979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6FB488354C4149C FOREIGN KEY (third_party_id) REFERENCES third_party (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6FB4883C33F7837 FOREIGN KEY (document_id) REFERENCES commercial_document (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6FB4883A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_6FB4883979B1AD6 ON email_log (company_id)');
        $this->addSql('CREATE INDEX IDX_6FB488354C4149C ON email_log (third_party_id)');
        $this->addSql('CREATE INDEX IDX_6FB4883C33F7837 ON email_log (document_id)');
        $this->addSql('CREATE INDEX IDX_6FB4883A76ED395 ON email_log (user_id)');

        $this->addSql('CREATE TABLE webhook_endpoint (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(120) DEFAULT NULL, url VARCHAR(500) NOT NULL, secret VARCHAR(120) DEFAULT NULL, events CLOB NOT NULL, active BOOLEAN NOT NULL, description CLOB DEFAULT NULL, last_delivery_at DATETIME DEFAULT NULL, last_status VARCHAR(30) DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_3AB88953979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_3AB88953979B1AD6 ON webhook_endpoint (company_id)');

        $this->addSql('CREATE TABLE webhook_delivery (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, event VARCHAR(80) NOT NULL, payload CLOB NOT NULL, status VARCHAR(20) NOT NULL, response_code INTEGER DEFAULT NULL, response_body CLOB DEFAULT NULL, error CLOB DEFAULT NULL, attempts INTEGER DEFAULT 1 NOT NULL, duration_ms INTEGER DEFAULT NULL, created_at DATETIME NOT NULL, delivered_at DATETIME DEFAULT NULL, endpoint_id INTEGER NOT NULL, CONSTRAINT FK_C97B6A3821AF7E36 FOREIGN KEY (endpoint_id) REFERENCES webhook_endpoint (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_C97B6A3821AF7E36 ON webhook_delivery (endpoint_id)');

        $this->addSql('CREATE TABLE bank_statement_line (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, date DATE NOT NULL, label VARCHAR(255) NOT NULL, amount NUMERIC(14, 2) NOT NULL, reference VARCHAR(120) DEFAULT NULL, matched_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, matched_payment_id INTEGER DEFAULT NULL, imported_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_546CC803979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_546CC803542FC9B5 FOREIGN KEY (matched_payment_id) REFERENCES payment (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_546CC80374953CEA FOREIGN KEY (imported_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_546CC803979B1AD6 ON bank_statement_line (company_id)');
        $this->addSql('CREATE INDEX IDX_546CC803542FC9B5 ON bank_statement_line (matched_payment_id)');
        $this->addSql('CREATE INDEX IDX_546CC80374953CEA ON bank_statement_line (imported_by_id)');

        // Colonnes simples
        $this->addSql('ALTER TABLE company ADD COLUMN active BOOLEAN DEFAULT 1 NOT NULL');
        $this->addSql("ALTER TABLE company ADD COLUMN locale VARCHAR(5) DEFAULT 'fr' NOT NULL");
        $this->addSql('ALTER TABLE company ADD COLUMN auto_invoicing_enabled BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql("ALTER TABLE company ADD COLUMN auto_invoicing_frequency VARCHAR(20) DEFAULT 'monthly' NOT NULL");
        $this->addSql('ALTER TABLE company ADD COLUMN auto_invoicing_day INTEGER DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN auto_invoicing_last_run_at DATETIME DEFAULT NULL');
        $this->addSql("ALTER TABLE company ADD COLUMN default_valuation_method VARCHAR(20) DEFAULT 'standard' NOT NULL");
        $this->addSql('ALTER TABLE company ADD COLUMN expiry_alert_days INTEGER DEFAULT 30 NOT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN mail_enabled BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN mail_from_name VARCHAR(150) DEFAULT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN mail_from_email VARCHAR(180) DEFAULT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN smtp_host VARCHAR(180) DEFAULT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN smtp_port INTEGER DEFAULT 587 NOT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN smtp_user VARCHAR(180) DEFAULT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN smtp_password VARCHAR(255) DEFAULT NULL');
        $this->addSql("ALTER TABLE company ADD COLUMN smtp_encryption VARCHAR(10) DEFAULT 'tls' NOT NULL");
        $this->addSql('ALTER TABLE company ADD COLUMN reminders_enabled BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN reminder_delay_days INTEGER DEFAULT 7 NOT NULL');
        $this->addSql('ALTER TABLE user ADD COLUMN locale VARCHAR(5) DEFAULT NULL');
        $this->addSql("ALTER TABLE product ADD COLUMN valuation_method VARCHAR(20) DEFAULT 'standard' NOT NULL");
        $this->addSql("ALTER TABLE product ADD COLUMN avg_cost NUMERIC(14, 3) DEFAULT '0.000' NOT NULL");
        $this->addSql("ALTER TABLE product ADD COLUMN tracking VARCHAR(20) DEFAULT 'none' NOT NULL");
        $this->addSql('ALTER TABLE product ADD COLUMN has_variants BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE product ADD COLUMN variant_attributes CLOB DEFAULT NULL');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN last_reminder_at DATETIME DEFAULT NULL');

        // Reconstructions de tables (ajout de clés étrangères / colonnes)
        $this->addSql('CREATE TEMPORARY TABLE __temp__document_line AS SELECT id, designation, description, quantity, reserved_quantity, unit, unit_price, discount_percent, tax_rate, discount_amount, total_ht, tax_amount, total_ttc, position, document_id, product_id, source_line_id FROM document_line');
        $this->addSql('DROP TABLE document_line');
        $this->addSql('CREATE TABLE document_line (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, designation VARCHAR(255) NOT NULL, description CLOB DEFAULT NULL, quantity NUMERIC(14, 3) NOT NULL, reserved_quantity NUMERIC(14, 3) NOT NULL, unit VARCHAR(20) NOT NULL, unit_price NUMERIC(14, 3) NOT NULL, discount_percent NUMERIC(5, 2) NOT NULL, tax_rate NUMERIC(5, 2) NOT NULL, discount_amount NUMERIC(14, 2) NOT NULL, total_ht NUMERIC(14, 2) NOT NULL, tax_amount NUMERIC(14, 2) NOT NULL, total_ttc NUMERIC(14, 2) NOT NULL, position INTEGER NOT NULL, document_id INTEGER NOT NULL, product_id INTEGER DEFAULT NULL, source_line_id INTEGER DEFAULT NULL, lot_number VARCHAR(60) DEFAULT NULL, expiry_date DATE DEFAULT NULL, variant_id INTEGER DEFAULT NULL, CONSTRAINT FK_76A03865C33F7837 FOREIGN KEY (document_id) REFERENCES commercial_document (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_76A038654584665A FOREIGN KEY (product_id) REFERENCES product (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_76A038654A4CD2A FOREIGN KEY (source_line_id) REFERENCES document_line (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_76A038653B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO document_line (id, designation, description, quantity, reserved_quantity, unit, unit_price, discount_percent, tax_rate, discount_amount, total_ht, tax_amount, total_ttc, position, document_id, product_id, source_line_id) SELECT id, designation, description, quantity, reserved_quantity, unit, unit_price, discount_percent, tax_rate, discount_amount, total_ht, tax_amount, total_ttc, position, document_id, product_id, source_line_id FROM __temp__document_line');
        $this->addSql('DROP TABLE __temp__document_line');
        $this->addSql('CREATE INDEX IDX_76A038654A4CD2A ON document_line (source_line_id)');
        $this->addSql('CREATE INDEX IDX_76A038654584665A ON document_line (product_id)');
        $this->addSql('CREATE INDEX IDX_76A03865C33F7837 ON document_line (document_id)');
        $this->addSql('CREATE INDEX IDX_76A038653B69A9AF ON document_line (variant_id)');

        $this->addSql('CREATE TEMPORARY TABLE __temp__payment AS SELECT id, number, date, method, reference, amount, notes, created_at, company_id, third_party_id, created_by_id FROM payment');
        $this->addSql('DROP TABLE payment');
        $this->addSql('CREATE TABLE payment (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, number VARCHAR(40) NOT NULL, date DATE NOT NULL, method VARCHAR(30) NOT NULL, reference VARCHAR(100) DEFAULT NULL, amount NUMERIC(14, 2) NOT NULL, notes CLOB DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, third_party_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, status VARCHAR(20) DEFAULT \'posted\' NOT NULL, cancelled_at DATETIME DEFAULT NULL, cancel_reason VARCHAR(255) DEFAULT NULL, refunded_amount NUMERIC(14, 2) DEFAULT \'0.00\' NOT NULL, refund_reason VARCHAR(255) DEFAULT NULL, refunded_at DATETIME DEFAULT NULL, reconciled BOOLEAN DEFAULT 0 NOT NULL, reconciled_at DATETIME DEFAULT NULL, bank_reference VARCHAR(120) DEFAULT NULL, cancelled_by_id INTEGER DEFAULT NULL, refunded_by_id INTEGER DEFAULT NULL, reconciled_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_6D28840D979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D28840D54C4149C FOREIGN KEY (third_party_id) REFERENCES third_party (id) ON UPDATE NO ACTION NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D28840DB03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D28840D187B2D12 FOREIGN KEY (cancelled_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D28840D39321F42 FOREIGN KEY (refunded_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D28840DF5E43AE9 FOREIGN KEY (reconciled_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO payment (id, number, date, method, reference, amount, notes, created_at, company_id, third_party_id, created_by_id) SELECT id, number, date, method, reference, amount, notes, created_at, company_id, third_party_id, created_by_id FROM __temp__payment');
        $this->addSql('DROP TABLE __temp__payment');
        $this->addSql('CREATE INDEX IDX_6D28840DB03A8386 ON payment (created_by_id)');
        $this->addSql('CREATE INDEX IDX_6D28840D54C4149C ON payment (third_party_id)');
        $this->addSql('CREATE INDEX IDX_6D28840D979B1AD6 ON payment (company_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_number_company ON payment (company_id, number)');
        $this->addSql('CREATE INDEX IDX_6D28840D187B2D12 ON payment (cancelled_by_id)');
        $this->addSql('CREATE INDEX IDX_6D28840D39321F42 ON payment (refunded_by_id)');
        $this->addSql('CREATE INDEX IDX_6D28840DF5E43AE9 ON payment (reconciled_by_id)');

        $this->addSql('CREATE TEMPORARY TABLE __temp__stock_level AS SELECT id, quantity, reserved, product_id, warehouse_id FROM stock_level');
        $this->addSql('DROP TABLE stock_level');
        $this->addSql('CREATE TABLE stock_level (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, quantity NUMERIC(14, 3) NOT NULL, reserved NUMERIC(14, 3) NOT NULL, product_id INTEGER NOT NULL, warehouse_id INTEGER NOT NULL, variant_id INTEGER DEFAULT NULL, CONSTRAINT FK_6FAD0E24584665A FOREIGN KEY (product_id) REFERENCES product (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6FAD0E25080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6FAD0E23B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO stock_level (id, quantity, reserved, product_id, warehouse_id) SELECT id, quantity, reserved, product_id, warehouse_id FROM __temp__stock_level');
        $this->addSql('DROP TABLE __temp__stock_level');
        $this->addSql('CREATE INDEX IDX_6FAD0E25080ECDE ON stock_level (warehouse_id)');
        $this->addSql('CREATE INDEX IDX_6FAD0E24584665A ON stock_level (product_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_stock_product_warehouse_variant ON stock_level (product_id, warehouse_id, variant_id)');
        $this->addSql('CREATE INDEX IDX_6FAD0E23B69A9AF ON stock_level (variant_id)');

        $this->addSql('CREATE TEMPORARY TABLE __temp__stock_movement AS SELECT id, type, quantity, unit_cost, reference, reason, source_type, source_id, created_at, company_id, product_id, warehouse_id, created_by_id FROM stock_movement');
        $this->addSql('DROP TABLE stock_movement');
        $this->addSql('CREATE TABLE stock_movement (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, type VARCHAR(30) NOT NULL, quantity NUMERIC(14, 3) NOT NULL, unit_cost NUMERIC(14, 3) DEFAULT NULL, reference VARCHAR(60) DEFAULT NULL, reason VARCHAR(255) DEFAULT NULL, source_type VARCHAR(30) DEFAULT NULL, source_id INTEGER DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, product_id INTEGER NOT NULL, warehouse_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, variant_id INTEGER DEFAULT NULL, lot_id INTEGER DEFAULT NULL, CONSTRAINT FK_BB1BC1B5979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BB1BC1B54584665A FOREIGN KEY (product_id) REFERENCES product (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BB1BC1B55080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BB1BC1B5B03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BB1BC1B53B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BB1BC1B5A8CBA5F7 FOREIGN KEY (lot_id) REFERENCES stock_lot (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO stock_movement (id, type, quantity, unit_cost, reference, reason, source_type, source_id, created_at, company_id, product_id, warehouse_id, created_by_id) SELECT id, type, quantity, unit_cost, reference, reason, source_type, source_id, created_at, company_id, product_id, warehouse_id, created_by_id FROM __temp__stock_movement');
        $this->addSql('DROP TABLE __temp__stock_movement');
        $this->addSql('CREATE INDEX IDX_BB1BC1B5B03A8386 ON stock_movement (created_by_id)');
        $this->addSql('CREATE INDEX IDX_BB1BC1B55080ECDE ON stock_movement (warehouse_id)');
        $this->addSql('CREATE INDEX IDX_BB1BC1B54584665A ON stock_movement (product_id)');
        $this->addSql('CREATE INDEX IDX_BB1BC1B5979B1AD6 ON stock_movement (company_id)');
        $this->addSql('CREATE INDEX IDX_BB1BC1B53B69A9AF ON stock_movement (variant_id)');
        $this->addSql('CREATE INDEX IDX_BB1BC1B5A8CBA5F7 ON stock_movement (lot_id)');

        // Adhésions initiales : chaque utilisateur existant devient membre de sa société primaire avec son rôle.
        $this->addSql("INSERT INTO company_membership (user_id, company_id, role, active, created_at) SELECT id, company_id, role, 1, datetime('now') FROM user WHERE company_id IS NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS webhook_delivery');
        $this->addSql('DROP TABLE IF EXISTS webhook_endpoint');
        $this->addSql('DROP TABLE IF EXISTS bank_statement_line');
        $this->addSql('DROP TABLE IF EXISTS email_log');
        $this->addSql('DROP TABLE IF EXISTS company_membership');
        $this->addSql('DROP TABLE IF EXISTS stock_lot');
        $this->addSql('DROP TABLE IF EXISTS product_variant');
    }
}
