<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Référentiel des valeurs d'axes de variantes (tailles, couleurs).
 */
final class Version20261221130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de attribute_value.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE attribute_value (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, attribute VARCHAR(40) NOT NULL, value VARCHAR(60) NOT NULL, code VARCHAR(12) NOT NULL, hex VARCHAR(7) DEFAULT NULL, position INTEGER DEFAULT 0 NOT NULL, active BOOLEAN DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_FE4FBB82979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_attribute_value ON attribute_value (company_id, attribute, value)');
        $this->addSql('CREATE INDEX IDX_FE4FBB82979B1AD6 ON attribute_value (company_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE attribute_value');
    }
}
