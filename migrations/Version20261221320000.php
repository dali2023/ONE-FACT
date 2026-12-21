<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Referentiels motifs marques banques conditionnements traductions */
final class Version20261221320000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Referentiels motifs marques banques conditionnements traductions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE bank_account (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(120) NOT NULL, bank_name VARCHAR(120) DEFAULT NULL, iban VARCHAR(40) DEFAULT NULL, bic VARCHAR(11) DEFAULT NULL, active BOOLEAN DEFAULT 1 NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_53A23E0A979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_53A23E0A979B1AD6 ON bank_account (company_id);');
        $this->addSql('CREATE TABLE unit_conversion (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, from_unit VARCHAR(20) NOT NULL, to_unit VARCHAR(20) NOT NULL, factor NUMERIC(16, 6) NOT NULL, company_id INTEGER NOT NULL, product_id INTEGER DEFAULT NULL, CONSTRAINT FK_BE39B184979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BE39B1844584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX idx_unitconv_lookup ON unit_conversion (company_id, from_unit, to_unit);');
        $this->addSql('CREATE INDEX IDX_BE39B184979B1AD6 ON unit_conversion (company_id);');
        $this->addSql('CREATE INDEX IDX_BE39B1844584665A ON unit_conversion (product_id);');
        $this->addSql('CREATE TABLE product_barcode (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, code VARCHAR(64) NOT NULL, packaging VARCHAR(80) DEFAULT NULL, units_per_pack NUMERIC(14, 3) DEFAULT \'1.000\' NOT NULL, company_id INTEGER NOT NULL, product_id INTEGER NOT NULL, CONSTRAINT FK_467719D6979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_467719D64584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX uniq_barcode_company_code ON product_barcode (company_id, code);');
        $this->addSql('CREATE INDEX IDX_467719D6979B1AD6 ON product_barcode (company_id);');
        $this->addSql('CREATE INDEX IDX_467719D64584665A ON product_barcode (product_id);');
        $this->addSql('CREATE TABLE brand (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(120) NOT NULL, active BOOLEAN DEFAULT 1 NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_1C52F958979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX uniq_brand_company_name ON brand (company_id, name);');
        $this->addSql('CREATE INDEX IDX_1C52F958979B1AD6 ON brand (company_id);');
        $this->addSql('CREATE TABLE product_translation (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, locale VARCHAR(5) NOT NULL, name VARCHAR(255) NOT NULL, description CLOB DEFAULT NULL, product_id INTEGER NOT NULL, CONSTRAINT FK_1846DB704584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX uniq_product_translation ON product_translation (product_id, locale);');
        $this->addSql('CREATE INDEX IDX_1846DB704584665A ON product_translation (product_id);');
        $this->addSql('CREATE TABLE reason (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, type VARCHAR(20) NOT NULL, label VARCHAR(160) NOT NULL, active BOOLEAN DEFAULT 1 NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_3BB8880C979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX idx_reason_type ON reason (company_id, type, active);');
        $this->addSql('CREATE INDEX IDX_3BB8880C979B1AD6 ON reason (company_id);');
        $this->addSql('ALTER TABLE third_party ADD COLUMN language VARCHAR(5) DEFAULT NULL;');
        $this->addSql('ALTER TABLE payment ADD COLUMN bank_account_id INTEGER DEFAULT NULL REFERENCES bank_account (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_6D28840D12CB990C ON payment (bank_account_id)');
        $this->addSql('ALTER TABLE product ADD COLUMN brand_id INTEGER DEFAULT NULL REFERENCES brand (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_D34A04AD44F5D008 ON product (brand_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
