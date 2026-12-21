<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Finance niveaux de relance litiges promesses */
final class Version20261221350000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Finance niveaux de relance litiges promesses';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE payment_promise (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, promised_date DATE NOT NULL, amount NUMERIC(14, 2) NOT NULL, status VARCHAR(20) NOT NULL, note VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, invoice_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_82452D7A979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_82452D7A2989F1FD FOREIGN KEY (invoice_id) REFERENCES commercial_document (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_82452D7AB03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_82452D7A979B1AD6 ON payment_promise (company_id);');
        $this->addSql('CREATE INDEX IDX_82452D7A2989F1FD ON payment_promise (invoice_id);');
        $this->addSql('CREATE INDEX IDX_82452D7AB03A8386 ON payment_promise (created_by_id);');
        $this->addSql('CREATE TABLE invoice_dispute (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, reason VARCHAR(255) NOT NULL, amount NUMERIC(14, 2) NOT NULL, status VARCHAR(20) NOT NULL, resolution CLOB DEFAULT NULL, opened_at DATETIME NOT NULL, closed_at DATETIME DEFAULT NULL, company_id INTEGER NOT NULL, invoice_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_CE4B66D4979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_CE4B66D42989F1FD FOREIGN KEY (invoice_id) REFERENCES commercial_document (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_CE4B66D4B03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_CE4B66D4979B1AD6 ON invoice_dispute (company_id);');
        $this->addSql('CREATE INDEX IDX_CE4B66D42989F1FD ON invoice_dispute (invoice_id);');
        $this->addSql('CREATE INDEX IDX_CE4B66D4B03A8386 ON invoice_dispute (created_by_id);');
        $this->addSql('CREATE TABLE dunning_level (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, level INTEGER NOT NULL, label VARCHAR(80) NOT NULL, days_after_due INTEGER NOT NULL, subject VARCHAR(200) NOT NULL, body CLOB NOT NULL, active BOOLEAN DEFAULT 1 NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_6AFBFF62979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX uniq_dunning_level ON dunning_level (company_id, level);');
        $this->addSql('CREATE INDEX IDX_6AFBFF62979B1AD6 ON dunning_level (company_id);');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN reminder_level INTEGER DEFAULT 0 NOT NULL;');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
