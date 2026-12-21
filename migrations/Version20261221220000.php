<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Générateur d'états : vues d'états sauvegardées.
 */
final class Version20261221220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de report_definition.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE report_definition (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(120) NOT NULL, dataset VARCHAR(30) NOT NULL, columns CLOB NOT NULL, filters CLOB NOT NULL, group_by VARCHAR(40) DEFAULT NULL, sort_by VARCHAR(40) DEFAULT NULL, sort_dir VARCHAR(4) DEFAULT \'asc\' NOT NULL, shared BOOLEAN DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, owner_id INTEGER DEFAULT NULL, CONSTRAINT FK_7B7203E3979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_7B7203E37E3C61F9 FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_7B7203E3979B1AD6 ON report_definition (company_id)');
        $this->addSql('CREATE INDEX IDX_7B7203E37E3C61F9 ON report_definition (owner_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE report_definition');
    }
}
