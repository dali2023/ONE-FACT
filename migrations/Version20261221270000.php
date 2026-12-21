<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Emplacements de stock et quarantaine. */
final class Version20261221270000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Emplacements de stock et quarantaine.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE stock_location (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, code VARCHAR(40) NOT NULL, name VARCHAR(120) DEFAULT NULL, active BOOLEAN DEFAULT 1 NOT NULL, company_id INTEGER NOT NULL, warehouse_id INTEGER NOT NULL, CONSTRAINT FK_1158DD89979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_1158DD895080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX uniq_location_warehouse_code ON stock_location (warehouse_id, code);');
        $this->addSql('CREATE INDEX IDX_1158DD89979B1AD6 ON stock_location (company_id);');
        $this->addSql('CREATE INDEX IDX_1158DD895080ECDE ON stock_location (warehouse_id);');
        $this->addSql('CREATE TABLE stock_hold (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, quantity NUMERIC(14, 3) NOT NULL, kind VARCHAR(12) NOT NULL, state VARCHAR(12) DEFAULT \'active\' NOT NULL, reason VARCHAR(255) NOT NULL, resolution_note CLOB DEFAULT NULL, created_at DATETIME NOT NULL, resolved_at DATETIME DEFAULT NULL, company_id INTEGER NOT NULL, product_id INTEGER NOT NULL, variant_id INTEGER DEFAULT NULL, warehouse_id INTEGER NOT NULL, lot_id INTEGER DEFAULT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_6D055C3979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D055C34584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D055C33B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D055C35080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D055C3A8CBA5F7 FOREIGN KEY (lot_id) REFERENCES stock_lot (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D055C3B03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX idx_hold_state ON stock_hold (company_id, state);');
        $this->addSql('CREATE INDEX IDX_6D055C3979B1AD6 ON stock_hold (company_id);');
        $this->addSql('CREATE INDEX IDX_6D055C34584665A ON stock_hold (product_id);');
        $this->addSql('CREATE INDEX IDX_6D055C33B69A9AF ON stock_hold (variant_id);');
        $this->addSql('CREATE INDEX IDX_6D055C35080ECDE ON stock_hold (warehouse_id);');
        $this->addSql('CREATE INDEX IDX_6D055C3A8CBA5F7 ON stock_hold (lot_id);');
        $this->addSql('CREATE INDEX IDX_6D055C3B03A8386 ON stock_hold (created_by_id);');
        $this->addSql('CREATE TABLE stock_location_qty (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, quantity NUMERIC(14, 3) NOT NULL, location_id INTEGER NOT NULL, product_id INTEGER NOT NULL, variant_id INTEGER DEFAULT NULL, CONSTRAINT FK_88411F9964D218E FOREIGN KEY (location_id) REFERENCES stock_location (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_88411F994584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_88411F993B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX idx_locqty_product ON stock_location_qty (product_id, location_id);');
        $this->addSql('CREATE INDEX IDX_88411F9964D218E ON stock_location_qty (location_id);');
        $this->addSql('CREATE INDEX IDX_88411F994584665A ON stock_location_qty (product_id);');
        $this->addSql('CREATE INDEX IDX_88411F993B69A9AF ON stock_location_qty (variant_id);');
        $this->addSql('ALTER TABLE stock_lot ADD COLUMN blocked NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL;');
        $this->addSql('ALTER TABLE stock_level ADD COLUMN blocked NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL;');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
