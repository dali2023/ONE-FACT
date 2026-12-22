<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Objectifs de chiffre d affaires */
final class Version20261222110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Objectifs de chiffre d affaires';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sales_target (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, year SMALLINT NOT NULL, month SMALLINT NOT NULL, amount NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL, company_id INTEGER NOT NULL, owner_id INTEGER DEFAULT NULL, CONSTRAINT FK_649B7DF4979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_649B7DF47E3C61F9 FOREIGN KEY (owner_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX uniq_sales_target ON sales_target (company_id, year, month, owner_id);');
        $this->addSql('CREATE INDEX IDX_649B7DF4979B1AD6 ON sales_target (company_id);');
        $this->addSql('CREATE INDEX IDX_649B7DF47E3C61F9 ON sales_target (owner_id);');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
