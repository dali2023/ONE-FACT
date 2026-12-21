<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bons de retour client / fournisseur.
 */
final class Version20261221150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de return_note et return_note_line.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE return_note (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, reference VARCHAR(40) NOT NULL, kind VARCHAR(12) NOT NULL, status VARCHAR(12) NOT NULL, note VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, validated_at DATETIME DEFAULT NULL, company_id INTEGER NOT NULL, third_party_id INTEGER DEFAULT NULL, source_document_id INTEGER DEFAULT NULL, warehouse_id INTEGER NOT NULL, quarantine_warehouse_id INTEGER DEFAULT NULL, credit_note_id INTEGER DEFAULT NULL, created_by_id INTEGER DEFAULT NULL, validated_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_AE4B4AFD979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AE4B4AFD54C4149C FOREIGN KEY (third_party_id) REFERENCES third_party (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AE4B4AFDFF402897 FOREIGN KEY (source_document_id) REFERENCES commercial_document (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AE4B4AFD5080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AE4B4AFDA54C498D FOREIGN KEY (quarantine_warehouse_id) REFERENCES warehouse (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AE4B4AFD1C696F7A FOREIGN KEY (credit_note_id) REFERENCES commercial_document (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AE4B4AFDB03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AE4B4AFDC69DE5E5 FOREIGN KEY (validated_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_return_note_ref ON return_note (company_id, reference)');
        $this->addSql('CREATE INDEX IDX_AE4B4AFD979B1AD6 ON return_note (company_id)');
        $this->addSql('CREATE INDEX IDX_AE4B4AFD54C4149C ON return_note (third_party_id)');
        $this->addSql('CREATE INDEX IDX_AE4B4AFDFF402897 ON return_note (source_document_id)');
        $this->addSql('CREATE INDEX IDX_AE4B4AFD5080ECDE ON return_note (warehouse_id)');
        $this->addSql('CREATE INDEX IDX_AE4B4AFDA54C498D ON return_note (quarantine_warehouse_id)');
        $this->addSql('CREATE INDEX IDX_AE4B4AFD1C696F7A ON return_note (credit_note_id)');
        $this->addSql('CREATE INDEX IDX_AE4B4AFDB03A8386 ON return_note (created_by_id)');
        $this->addSql('CREATE INDEX IDX_AE4B4AFDC69DE5E5 ON return_note (validated_by_id)');
        $this->addSql('CREATE TABLE return_note_line (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, quantity NUMERIC(14, 3) NOT NULL, unit_price NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL, tax_rate NUMERIC(5, 2) DEFAULT \'0.00\' NOT NULL, reason VARCHAR(20) NOT NULL, item_condition VARCHAR(20) NOT NULL, destination VARCHAR(20) NOT NULL, lot_number VARCHAR(60) DEFAULT NULL, expiry_date DATE DEFAULT NULL, return_note_id INTEGER NOT NULL, product_id INTEGER NOT NULL, variant_id INTEGER DEFAULT NULL, source_line_id INTEGER DEFAULT NULL, CONSTRAINT FK_84771B1E30C51A8A FOREIGN KEY (return_note_id) REFERENCES return_note (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_84771B1E4584665A FOREIGN KEY (product_id) REFERENCES product (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_84771B1E3B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_84771B1E4A4CD2A FOREIGN KEY (source_line_id) REFERENCES document_line (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_84771B1E30C51A8A ON return_note_line (return_note_id)');
        $this->addSql('CREATE INDEX IDX_84771B1E4584665A ON return_note_line (product_id)');
        $this->addSql('CREATE INDEX IDX_84771B1E3B69A9AF ON return_note_line (variant_id)');
        $this->addSql('CREATE INDEX IDX_84771B1E4A4CD2A ON return_note_line (source_line_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE return_note_line');
        $this->addSql('DROP TABLE return_note');
    }
}
