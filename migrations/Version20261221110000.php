<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Modèles de mappage d'import (articles).
 */
final class Version20261221110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de import_mapping.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE import_mapping (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, entity_type VARCHAR(30) NOT NULL, name VARCHAR(120) NOT NULL, mapping CLOB NOT NULL, options CLOB DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_5AF68566979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5AF68566B03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_import_mapping_company_name ON import_mapping (company_id, entity_type, name)');
        $this->addSql('CREATE INDEX IDX_5AF68566979B1AD6 ON import_mapping (company_id)');
        $this->addSql('CREATE INDEX IDX_5AF68566B03A8386 ON import_mapping (created_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE import_mapping');
    }
}
