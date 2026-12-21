<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Préparation et expédition : transporteurs, expéditions, lignes, colis. */
final class Version20261221250000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Préparation et expédition.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE shipment_line (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, designation VARCHAR(255) NOT NULL, unit VARCHAR(20) DEFAULT \'u\' NOT NULL, quantity VARCHAR(20) DEFAULT \'0.000\' NOT NULL, picked_quantity VARCHAR(20) DEFAULT \'0.000\' NOT NULL, shipment_id INTEGER NOT NULL, order_line_id INTEGER NOT NULL, CONSTRAINT FK_CFCAE2A87BE036FC FOREIGN KEY (shipment_id) REFERENCES shipment (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_CFCAE2A8BB01DC09 FOREIGN KEY (order_line_id) REFERENCES document_line (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_CFCAE2A87BE036FC ON shipment_line (shipment_id);');
        $this->addSql('CREATE INDEX IDX_CFCAE2A8BB01DC09 ON shipment_line (order_line_id);');
        $this->addSql('CREATE TABLE carrier (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(120) NOT NULL, tracking_url VARCHAR(255) DEFAULT NULL, active BOOLEAN DEFAULT 1 NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_4739F11C979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_4739F11C979B1AD6 ON carrier (company_id);');
        $this->addSql('CREATE TABLE shipment (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, number VARCHAR(40) NOT NULL, status VARCHAR(12) DEFAULT \'preparing\' NOT NULL, tracking_number VARCHAR(120) DEFAULT NULL, notes CLOB DEFAULT NULL, shipped_at DATETIME DEFAULT NULL, delivered_at DATETIME DEFAULT NULL, signed_by VARCHAR(120) DEFAULT NULL, proof_note CLOB DEFAULT NULL, proof_file VARCHAR(160) DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, order_id INTEGER NOT NULL, delivery_note_id INTEGER DEFAULT NULL, carrier_id INTEGER DEFAULT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_2CB20DC979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2CB20DC8D9F6D38 FOREIGN KEY (order_id) REFERENCES commercial_document (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2CB20DC2CF3B78B FOREIGN KEY (delivery_note_id) REFERENCES commercial_document (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2CB20DC21DFC797 FOREIGN KEY (carrier_id) REFERENCES carrier (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2CB20DCB03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX idx_shipment_status ON shipment (company_id, status);');
        $this->addSql('CREATE INDEX IDX_2CB20DC979B1AD6 ON shipment (company_id);');
        $this->addSql('CREATE INDEX IDX_2CB20DC8D9F6D38 ON shipment (order_id);');
        $this->addSql('CREATE INDEX IDX_2CB20DC2CF3B78B ON shipment (delivery_note_id);');
        $this->addSql('CREATE INDEX IDX_2CB20DC21DFC797 ON shipment (carrier_id);');
        $this->addSql('CREATE INDEX IDX_2CB20DCB03A8386 ON shipment (created_by_id);');
        $this->addSql('CREATE TABLE shipment_package (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, reference VARCHAR(60) NOT NULL, weight_kg VARCHAR(20) DEFAULT \'0.000\' NOT NULL, dimensions VARCHAR(120) DEFAULT NULL, content VARCHAR(255) DEFAULT NULL, shipment_id INTEGER NOT NULL, CONSTRAINT FK_35C061307BE036FC FOREIGN KEY (shipment_id) REFERENCES shipment (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_35C061307BE036FC ON shipment_package (shipment_id);');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE shipment_package');
        $this->addSql('DROP TABLE shipment_line');
        $this->addSql('DROP TABLE shipment');
        $this->addSql('DROP TABLE carrier');
    }
}
