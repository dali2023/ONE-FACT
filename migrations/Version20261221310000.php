<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Devises et taux de change. */
final class Version20261221310000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Devises et taux de change.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE exchange_rate (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, code VARCHAR(3) NOT NULL, rate NUMERIC(16, 8) NOT NULL, effective_date DATE NOT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_E9521FAB979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX idx_rate_lookup ON exchange_rate (company_id, code, effective_date);');
        $this->addSql('CREATE INDEX IDX_E9521FAB979B1AD6 ON exchange_rate (company_id);');
        $this->addSql('CREATE TABLE currency (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, code VARCHAR(3) NOT NULL, name VARCHAR(60) NOT NULL, rate NUMERIC(16, 8) DEFAULT \'1.00000000\' NOT NULL, rate_date DATE DEFAULT NULL, active BOOLEAN DEFAULT 1 NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_6956883F979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX uniq_currency_company_code ON currency (company_id, code);');
        $this->addSql('CREATE INDEX IDX_6956883F979B1AD6 ON currency (company_id);');
        $this->addSql('ALTER TABLE third_party ADD COLUMN currency VARCHAR(3) DEFAULT NULL;');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN exchange_rate NUMERIC(16, 8) DEFAULT \'1.00000000\' NOT NULL;');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN total_base NUMERIC(14, 2) DEFAULT \'0.00\' NOT NULL;');
        $this->addSql('UPDATE commercial_document SET total_base = total');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
