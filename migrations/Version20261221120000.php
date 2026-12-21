<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Transferts à statuts et inventaires structurés (cahier des charges §8.3 / §8.4).
 */
final class Version20261221120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de stock_transfer(_line) et stock_inventory(_line).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE stock_inventory_line (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, theoretical NUMERIC(14, 3) NOT NULL, count1 NUMERIC(14, 3) DEFAULT NULL, count2 NUMERIC(14, 3) DEFAULT NULL, needs_recount BOOLEAN DEFAULT 0 NOT NULL, unit_cost NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL, inventory_id INTEGER NOT NULL, product_id INTEGER NOT NULL, variant_id INTEGER DEFAULT NULL, CONSTRAINT FK_3C51C2939EEA759 FOREIGN KEY (inventory_id) REFERENCES stock_inventory (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_3C51C2934584665A FOREIGN KEY (product_id) REFERENCES product (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_3C51C2933B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_3C51C2939EEA759 ON stock_inventory_line (inventory_id)');
        $this->addSql('CREATE INDEX IDX_3C51C2934584665A ON stock_inventory_line (product_id)');
        $this->addSql('CREATE INDEX IDX_3C51C2933B69A9AF ON stock_inventory_line (variant_id)');
        $this->addSql('CREATE TABLE stock_inventory (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, reference VARCHAR(40) NOT NULL, name VARCHAR(160) NOT NULL, scope VARCHAR(20) NOT NULL, category VARCHAR(80) DEFAULT NULL, status VARCHAR(20) NOT NULL, blind BOOLEAN DEFAULT 0 NOT NULL, freeze BOOLEAN DEFAULT 0 NOT NULL, recount_threshold NUMERIC(5, 2) DEFAULT \'10.00\' NOT NULL, created_at DATETIME NOT NULL, validated_at DATETIME DEFAULT NULL, gap_value NUMERIC(16, 3) DEFAULT NULL, company_id INTEGER NOT NULL, warehouse_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, validated_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_29B0ACDE979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_29B0ACDE5080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_29B0ACDEB03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_29B0ACDEC69DE5E5 FOREIGN KEY (validated_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_stock_inventory_ref ON stock_inventory (company_id, reference)');
        $this->addSql('CREATE INDEX IDX_29B0ACDE979B1AD6 ON stock_inventory (company_id)');
        $this->addSql('CREATE INDEX IDX_29B0ACDE5080ECDE ON stock_inventory (warehouse_id)');
        $this->addSql('CREATE INDEX IDX_29B0ACDEB03A8386 ON stock_inventory (created_by_id)');
        $this->addSql('CREATE INDEX IDX_29B0ACDEC69DE5E5 ON stock_inventory (validated_by_id)');
        $this->addSql('CREATE TABLE stock_transfer_line (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, quantity NUMERIC(14, 3) NOT NULL, quantity_shipped NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL, quantity_received NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL, quantity_lost NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL, shipped_lots CLOB DEFAULT NULL, transfer_id INTEGER NOT NULL, product_id INTEGER NOT NULL, variant_id INTEGER DEFAULT NULL, CONSTRAINT FK_6D7EB270537048AF FOREIGN KEY (transfer_id) REFERENCES stock_transfer (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D7EB2704584665A FOREIGN KEY (product_id) REFERENCES product (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6D7EB2703B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_6D7EB270537048AF ON stock_transfer_line (transfer_id)');
        $this->addSql('CREATE INDEX IDX_6D7EB2704584665A ON stock_transfer_line (product_id)');
        $this->addSql('CREATE INDEX IDX_6D7EB2703B69A9AF ON stock_transfer_line (variant_id)');
        $this->addSql('CREATE TABLE stock_transfer (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, reference VARCHAR(40) NOT NULL, status VARCHAR(25) NOT NULL, reason VARCHAR(255) DEFAULT NULL, close_note CLOB DEFAULT NULL, created_at DATETIME NOT NULL, shipped_at DATETIME DEFAULT NULL, closed_at DATETIME DEFAULT NULL, company_id INTEGER NOT NULL, from_warehouse_id INTEGER NOT NULL, to_warehouse_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, validated_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_FF2F782979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_FF2F7826DC63638 FOREIGN KEY (from_warehouse_id) REFERENCES warehouse (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_FF2F78284154F02 FOREIGN KEY (to_warehouse_id) REFERENCES warehouse (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_FF2F782B03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_FF2F782C69DE5E5 FOREIGN KEY (validated_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_stock_transfer_ref ON stock_transfer (company_id, reference)');
        $this->addSql('CREATE INDEX IDX_FF2F782979B1AD6 ON stock_transfer (company_id)');
        $this->addSql('CREATE INDEX IDX_FF2F7826DC63638 ON stock_transfer (from_warehouse_id)');
        $this->addSql('CREATE INDEX IDX_FF2F78284154F02 ON stock_transfer (to_warehouse_id)');
        $this->addSql('CREATE INDEX IDX_FF2F782B03A8386 ON stock_transfer (created_by_id)');
        $this->addSql('CREATE INDEX IDX_FF2F782C69DE5E5 ON stock_transfer (validated_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE stock_inventory_line');
        $this->addSql('DROP TABLE stock_inventory');
        $this->addSql('DROP TABLE stock_transfer_line');
        $this->addSql('DROP TABLE stock_transfer');
    }
}
