<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217011324 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE activity (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, type VARCHAR(20) NOT NULL, subject VARCHAR(200) NOT NULL, notes CLOB DEFAULT NULL, due_at DATETIME DEFAULT NULL, done BOOLEAN NOT NULL, completed_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, third_party_id INTEGER DEFAULT NULL, opportunity_id INTEGER DEFAULT NULL, owner_id INTEGER DEFAULT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_AC74095A979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AC74095A54C4149C FOREIGN KEY (third_party_id) REFERENCES third_party (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AC74095A9A34590F FOREIGN KEY (opportunity_id) REFERENCES opportunity (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AC74095A7E3C61F9 FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AC74095AB03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_AC74095A979B1AD6 ON activity (company_id)');
        $this->addSql('CREATE INDEX IDX_AC74095A54C4149C ON activity (third_party_id)');
        $this->addSql('CREATE INDEX IDX_AC74095A9A34590F ON activity (opportunity_id)');
        $this->addSql('CREATE INDEX IDX_AC74095A7E3C61F9 ON activity (owner_id)');
        $this->addSql('CREATE INDEX IDX_AC74095AB03A8386 ON activity (created_by_id)');
        $this->addSql('CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, "action" VARCHAR(60) NOT NULL, entity_type VARCHAR(60) NOT NULL, entity_id INTEGER DEFAULT NULL, summary VARCHAR(255) NOT NULL, details CLOB DEFAULT NULL, ip VARCHAR(45) DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER DEFAULT NULL, user_id INTEGER DEFAULT NULL, CONSTRAINT FK_F6E1C0F5979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_F6E1C0F5A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_audit_created ON audit_log (created_at)');
        $this->addSql('CREATE INDEX IDX_F6E1C0F5979B1AD6 ON audit_log (company_id)');
        $this->addSql('CREATE INDEX IDX_F6E1C0F5A76ED395 ON audit_log (user_id)');
        $this->addSql('CREATE TABLE commercial_document (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, type VARCHAR(30) NOT NULL, number VARCHAR(40) NOT NULL, status VARCHAR(30) NOT NULL, reference VARCHAR(80) DEFAULT NULL, issue_date DATE NOT NULL, due_date DATE DEFAULT NULL, delivery_date DATE DEFAULT NULL, notes CLOB DEFAULT NULL, currency VARCHAR(3) NOT NULL, subtotal NUMERIC(14, 2) NOT NULL, discount_total NUMERIC(14, 2) NOT NULL, tax_total NUMERIC(14, 2) NOT NULL, total NUMERIC(14, 2) NOT NULL, payment_terms INTEGER DEFAULT NULL, validated_at DATETIME DEFAULT NULL, cancelled_at DATETIME DEFAULT NULL, cancel_reason VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, company_id INTEGER NOT NULL, third_party_id INTEGER NOT NULL, warehouse_id INTEGER DEFAULT NULL, owner_id INTEGER DEFAULT NULL, parent_id INTEGER DEFAULT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_646D9837979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_646D983754C4149C FOREIGN KEY (third_party_id) REFERENCES third_party (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_646D98375080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_646D98377E3C61F9 FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_646D9837727ACA70 FOREIGN KEY (parent_id) REFERENCES commercial_document (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_646D9837B03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_document_type_status ON commercial_document (type, status)');
        $this->addSql('CREATE UNIQUE INDEX uniq_document_number_company ON commercial_document (company_id, number)');
        $this->addSql('CREATE INDEX IDX_646D9837979B1AD6 ON commercial_document (company_id)');
        $this->addSql('CREATE INDEX IDX_646D983754C4149C ON commercial_document (third_party_id)');
        $this->addSql('CREATE INDEX IDX_646D98375080ECDE ON commercial_document (warehouse_id)');
        $this->addSql('CREATE INDEX IDX_646D98377E3C61F9 ON commercial_document (owner_id)');
        $this->addSql('CREATE INDEX IDX_646D9837727ACA70 ON commercial_document (parent_id)');
        $this->addSql('CREATE INDEX IDX_646D9837B03A8386 ON commercial_document (created_by_id)');
        $this->addSql('CREATE TABLE company (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(150) NOT NULL, code VARCHAR(30) NOT NULL, legal_form VARCHAR(60) DEFAULT NULL, tax_id VARCHAR(60) DEFAULT NULL, email VARCHAR(150) DEFAULT NULL, phone VARCHAR(40) DEFAULT NULL, address VARCHAR(255) DEFAULT NULL, postal_code VARCHAR(20) DEFAULT NULL, city VARCHAR(120) DEFAULT NULL, country VARCHAR(100) DEFAULT NULL, currency VARCHAR(3) NOT NULL, default_tax_rate NUMERIC(5, 2) NOT NULL, invoice_footer CLOB DEFAULT NULL, created_at DATETIME NOT NULL)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_4FBF094F77153098 ON company (code)');
        $this->addSql('CREATE TABLE document_line (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, designation VARCHAR(255) NOT NULL, description CLOB DEFAULT NULL, quantity NUMERIC(14, 3) NOT NULL, reserved_quantity NUMERIC(14, 3) NOT NULL, unit VARCHAR(20) NOT NULL, unit_price NUMERIC(14, 3) NOT NULL, discount_percent NUMERIC(5, 2) NOT NULL, tax_rate NUMERIC(5, 2) NOT NULL, discount_amount NUMERIC(14, 2) NOT NULL, total_ht NUMERIC(14, 2) NOT NULL, tax_amount NUMERIC(14, 2) NOT NULL, total_ttc NUMERIC(14, 2) NOT NULL, position INTEGER NOT NULL, document_id INTEGER NOT NULL, product_id INTEGER DEFAULT NULL, source_line_id INTEGER DEFAULT NULL, CONSTRAINT FK_76A03865C33F7837 FOREIGN KEY (document_id) REFERENCES commercial_document (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_76A038654584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_76A038654A4CD2A FOREIGN KEY (source_line_id) REFERENCES document_line (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_76A03865C33F7837 ON document_line (document_id)');
        $this->addSql('CREATE INDEX IDX_76A038654584665A ON document_line (product_id)');
        $this->addSql('CREATE INDEX IDX_76A038654A4CD2A ON document_line (source_line_id)');
        $this->addSql('CREATE TABLE idempotency_key (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, idem_key VARCHAR(100) NOT NULL, response_code INTEGER NOT NULL, response_body CLOB NOT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, user_id INTEGER DEFAULT NULL, CONSTRAINT FK_7FD1C147979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_7FD1C147A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_idempotency_key ON idempotency_key (idem_key)');
        $this->addSql('CREATE INDEX IDX_7FD1C147979B1AD6 ON idempotency_key (company_id)');
        $this->addSql('CREATE INDEX IDX_7FD1C147A76ED395 ON idempotency_key (user_id)');
        $this->addSql('CREATE TABLE number_sequence (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, doc_type VARCHAR(30) NOT NULL, year INTEGER NOT NULL, last_number INTEGER NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_D29422D4979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_sequence_scope ON number_sequence (company_id, doc_type, year)');
        $this->addSql('CREATE INDEX IDX_D29422D4979B1AD6 ON number_sequence (company_id)');
        $this->addSql('CREATE TABLE opportunity (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, title VARCHAR(180) NOT NULL, amount NUMERIC(14, 2) NOT NULL, probability INTEGER NOT NULL, stage VARCHAR(30) NOT NULL, source VARCHAR(40) DEFAULT NULL, expected_close_date DATE DEFAULT NULL, next_action VARCHAR(255) DEFAULT NULL, next_action_date DATE DEFAULT NULL, lost_reason VARCHAR(255) DEFAULT NULL, notes CLOB DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, company_id INTEGER NOT NULL, third_party_id INTEGER DEFAULT NULL, owner_id INTEGER DEFAULT NULL, CONSTRAINT FK_8389C3D7979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_8389C3D754C4149C FOREIGN KEY (third_party_id) REFERENCES third_party (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_8389C3D77E3C61F9 FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_8389C3D7979B1AD6 ON opportunity (company_id)');
        $this->addSql('CREATE INDEX IDX_8389C3D754C4149C ON opportunity (third_party_id)');
        $this->addSql('CREATE INDEX IDX_8389C3D77E3C61F9 ON opportunity (owner_id)');
        $this->addSql('CREATE TABLE payment (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, number VARCHAR(40) NOT NULL, date DATE NOT NULL, method VARCHAR(30) NOT NULL, reference VARCHAR(100) DEFAULT NULL, amount NUMERIC(14, 2) NOT NULL, notes CLOB DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, third_party_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_6D28840D979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D28840D54C4149C FOREIGN KEY (third_party_id) REFERENCES third_party (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D28840DB03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_number_company ON payment (company_id, number)');
        $this->addSql('CREATE INDEX IDX_6D28840D979B1AD6 ON payment (company_id)');
        $this->addSql('CREATE INDEX IDX_6D28840D54C4149C ON payment (third_party_id)');
        $this->addSql('CREATE INDEX IDX_6D28840DB03A8386 ON payment (created_by_id)');
        $this->addSql('CREATE TABLE payment_allocation (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, amount NUMERIC(14, 2) NOT NULL, payment_id INTEGER NOT NULL, invoice_id INTEGER NOT NULL, CONSTRAINT FK_69B2A2FF4C3A3BB FOREIGN KEY (payment_id) REFERENCES payment (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_69B2A2FF2989F1FD FOREIGN KEY (invoice_id) REFERENCES commercial_document (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_69B2A2FF4C3A3BB ON payment_allocation (payment_id)');
        $this->addSql('CREATE INDEX IDX_69B2A2FF2989F1FD ON payment_allocation (invoice_id)');
        $this->addSql('CREATE TABLE price_rule (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(140) NOT NULL, category VARCHAR(80) DEFAULT NULL, discount_percent NUMERIC(5, 2) NOT NULL, start_date DATE DEFAULT NULL, end_date DATE DEFAULT NULL, active BOOLEAN NOT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, product_id INTEGER DEFAULT NULL, CONSTRAINT FK_3B8A5E76979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_3B8A5E764584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_3B8A5E76979B1AD6 ON price_rule (company_id)');
        $this->addSql('CREATE INDEX IDX_3B8A5E764584665A ON price_rule (product_id)');
        $this->addSql('CREATE TABLE product (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, sku VARCHAR(40) NOT NULL, name VARCHAR(200) NOT NULL, description CLOB DEFAULT NULL, category VARCHAR(80) DEFAULT NULL, type VARCHAR(20) NOT NULL, unit VARCHAR(20) NOT NULL, purchase_cost NUMERIC(14, 3) NOT NULL, sale_price NUMERIC(14, 3) NOT NULL, tax_rate NUMERIC(5, 2) NOT NULL, min_stock NUMERIC(14, 3) NOT NULL, barcode VARCHAR(80) DEFAULT NULL, supplier_id INTEGER DEFAULT NULL, active BOOLEAN NOT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_D34A04AD979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_product_sku_company ON product (company_id, sku)');
        $this->addSql('CREATE INDEX IDX_D34A04AD979B1AD6 ON product (company_id)');
        $this->addSql('CREATE TABLE stock_level (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, quantity NUMERIC(14, 3) NOT NULL, reserved NUMERIC(14, 3) NOT NULL, product_id INTEGER NOT NULL, warehouse_id INTEGER NOT NULL, CONSTRAINT FK_6FAD0E24584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6FAD0E25080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_stock_product_warehouse ON stock_level (product_id, warehouse_id)');
        $this->addSql('CREATE INDEX IDX_6FAD0E24584665A ON stock_level (product_id)');
        $this->addSql('CREATE INDEX IDX_6FAD0E25080ECDE ON stock_level (warehouse_id)');
        $this->addSql('CREATE TABLE stock_movement (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, type VARCHAR(30) NOT NULL, quantity NUMERIC(14, 3) NOT NULL, unit_cost NUMERIC(14, 3) DEFAULT NULL, reference VARCHAR(60) DEFAULT NULL, reason VARCHAR(255) DEFAULT NULL, source_type VARCHAR(30) DEFAULT NULL, source_id INTEGER DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, product_id INTEGER NOT NULL, warehouse_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_BB1BC1B5979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BB1BC1B54584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BB1BC1B55080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BB1BC1B5B03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_BB1BC1B5979B1AD6 ON stock_movement (company_id)');
        $this->addSql('CREATE INDEX IDX_BB1BC1B54584665A ON stock_movement (product_id)');
        $this->addSql('CREATE INDEX IDX_BB1BC1B55080ECDE ON stock_movement (warehouse_id)');
        $this->addSql('CREATE INDEX IDX_BB1BC1B5B03A8386 ON stock_movement (created_by_id)');
        $this->addSql('CREATE TABLE third_party (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, code VARCHAR(30) NOT NULL, type VARCHAR(20) NOT NULL, name VARCHAR(180) NOT NULL, legal_form VARCHAR(60) DEFAULT NULL, email VARCHAR(180) DEFAULT NULL, phone VARCHAR(40) DEFAULT NULL, address VARCHAR(255) DEFAULT NULL, city VARCHAR(120) DEFAULT NULL, postal_code VARCHAR(20) DEFAULT NULL, country VARCHAR(100) DEFAULT NULL, tax_id VARCHAR(60) DEFAULT NULL, contact_name VARCHAR(150) DEFAULT NULL, category VARCHAR(60) DEFAULT NULL, segment VARCHAR(60) DEFAULT NULL, status VARCHAR(20) NOT NULL, payment_terms INTEGER NOT NULL, credit_limit NUMERIC(14, 2) NOT NULL, discount_percent NUMERIC(5, 2) NOT NULL, notes CLOB DEFAULT NULL, source VARCHAR(30) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, company_id INTEGER NOT NULL, owner_id INTEGER DEFAULT NULL, CONSTRAINT FK_346F1E22979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_346F1E227E3C61F9 FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_third_party_code_company ON third_party (company_id, code)');
        $this->addSql('CREATE INDEX IDX_346F1E22979B1AD6 ON third_party (company_id)');
        $this->addSql('CREATE INDEX IDX_346F1E227E3C61F9 ON third_party (owner_id)');
        $this->addSql('CREATE TABLE user (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, email VARCHAR(180) NOT NULL, name VARCHAR(120) NOT NULL, password VARCHAR(255) NOT NULL, role VARCHAR(30) NOT NULL, roles CLOB NOT NULL, active BOOLEAN NOT NULL, api_token VARCHAR(64) DEFAULT NULL, color VARCHAR(7) NOT NULL, created_at DATETIME NOT NULL, last_login_at DATETIME DEFAULT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_8D93D649979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_8D93D6497BA2F5EB ON user (api_token)');
        $this->addSql('CREATE UNIQUE INDEX uniq_user_email ON user (email)');
        $this->addSql('CREATE INDEX IDX_8D93D649979B1AD6 ON user (company_id)');
        $this->addSql('CREATE TABLE warehouse (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, code VARCHAR(30) NOT NULL, name VARCHAR(120) NOT NULL, city VARCHAR(120) DEFAULT NULL, type VARCHAR(20) NOT NULL, active BOOLEAN NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_ECB38BFC979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_ECB38BFC979B1AD6 ON warehouse (company_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE activity');
        $this->addSql('DROP TABLE audit_log');
        $this->addSql('DROP TABLE commercial_document');
        $this->addSql('DROP TABLE company');
        $this->addSql('DROP TABLE document_line');
        $this->addSql('DROP TABLE idempotency_key');
        $this->addSql('DROP TABLE number_sequence');
        $this->addSql('DROP TABLE opportunity');
        $this->addSql('DROP TABLE payment');
        $this->addSql('DROP TABLE payment_allocation');
        $this->addSql('DROP TABLE price_rule');
        $this->addSql('DROP TABLE product');
        $this->addSql('DROP TABLE stock_level');
        $this->addSql('DROP TABLE stock_movement');
        $this->addSql('DROP TABLE third_party');
        $this->addSql('DROP TABLE user');
        $this->addSql('DROP TABLE warehouse');
    }
}
