<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Numéros de série individuels et kits. */
final class Version20261221280000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Numéros de série individuels et kits.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE stock_serial (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, serial_number VARCHAR(80) NOT NULL, status VARCHAR(10) DEFAULT \'in_stock\' NOT NULL, received_at DATETIME NOT NULL, out_at DATETIME DEFAULT NULL, company_id INTEGER NOT NULL, product_id INTEGER NOT NULL, variant_id INTEGER DEFAULT NULL, warehouse_id INTEGER DEFAULT NULL, lot_id INTEGER DEFAULT NULL, customer_id INTEGER DEFAULT NULL, out_document_id INTEGER DEFAULT NULL, CONSTRAINT FK_19521B4A979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_19521B4A4584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_19521B4A3B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_19521B4A5080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_19521B4AA8CBA5F7 FOREIGN KEY (lot_id) REFERENCES stock_lot (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_19521B4A9395C3F3 FOREIGN KEY (customer_id) REFERENCES third_party (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_19521B4A33B34205 FOREIGN KEY (out_document_id) REFERENCES commercial_document (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX idx_serial_company ON stock_serial (company_id, serial_number);');
        $this->addSql('CREATE UNIQUE INDEX uniq_serial_product ON stock_serial (product_id, serial_number);');
        $this->addSql('CREATE INDEX IDX_19521B4A979B1AD6 ON stock_serial (company_id);');
        $this->addSql('CREATE INDEX IDX_19521B4A4584665A ON stock_serial (product_id);');
        $this->addSql('CREATE INDEX IDX_19521B4A3B69A9AF ON stock_serial (variant_id);');
        $this->addSql('CREATE INDEX IDX_19521B4A5080ECDE ON stock_serial (warehouse_id);');
        $this->addSql('CREATE INDEX IDX_19521B4AA8CBA5F7 ON stock_serial (lot_id);');
        $this->addSql('CREATE INDEX IDX_19521B4A9395C3F3 ON stock_serial (customer_id);');
        $this->addSql('CREATE INDEX IDX_19521B4A33B34205 ON stock_serial (out_document_id);');
        $this->addSql('CREATE TABLE product_component (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, quantity NUMERIC(14, 3) NOT NULL, kit_id INTEGER NOT NULL, component_id INTEGER NOT NULL, CONSTRAINT FK_275E17DA3A8E60EF FOREIGN KEY (kit_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_275E17DAE2ABAFFF FOREIGN KEY (component_id) REFERENCES product (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX uniq_kit_component ON product_component (kit_id, component_id);');
        $this->addSql('CREATE INDEX IDX_275E17DA3A8E60EF ON product_component (kit_id);');
        $this->addSql('CREATE INDEX IDX_275E17DAE2ABAFFF ON product_component (component_id);');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
