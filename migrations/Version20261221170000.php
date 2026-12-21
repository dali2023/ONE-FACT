<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Conditions de règlement à échéances multiples et échéancier des factures.
 * (ALTER TABLE ADD COLUMN plutôt que la reconstruction de table, pour ne pas déclencher de cascades SQLite.)
 */
final class Version20261221170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de payment_term, invoice_installment ; liens third_party / commercial_document.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE invoice_installment (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, position INTEGER NOT NULL, due_date DATE NOT NULL, amount NUMERIC(14, 3) NOT NULL, percent NUMERIC(5, 2) DEFAULT \'0.00\' NOT NULL, label VARCHAR(80) DEFAULT NULL, invoice_id INTEGER NOT NULL, CONSTRAINT FK_5C39E8FE2989F1FD FOREIGN KEY (invoice_id) REFERENCES commercial_document (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_5C39E8FE2989F1FD ON invoice_installment (invoice_id)');
        $this->addSql('CREATE TABLE payment_term (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, code VARCHAR(30) NOT NULL, name VARCHAR(120) NOT NULL, installments CLOB NOT NULL, active BOOLEAN DEFAULT 1 NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_848C70F9979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_term_code ON payment_term (company_id, code)');
        $this->addSql('CREATE INDEX IDX_848C70F9979B1AD6 ON payment_term (company_id)');
        $this->addSql('ALTER TABLE third_party ADD COLUMN payment_term_template_id INTEGER DEFAULT NULL REFERENCES payment_term (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_346F1E22BBE183FC ON third_party (payment_term_template_id)');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN payment_term_template_id INTEGER DEFAULT NULL REFERENCES payment_term (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_646D9837BBE183FC ON commercial_document (payment_term_template_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Retour arrière manuel requis (SQLite).');
    }
}
