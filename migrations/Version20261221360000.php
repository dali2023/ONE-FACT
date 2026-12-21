<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Caisse fidelite commissions */
final class Version20261221360000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Caisse fidelite commissions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE commission_rule (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, rate_percent NUMERIC(5, 2) NOT NULL, company_id INTEGER NOT NULL, user_id INTEGER DEFAULT NULL, CONSTRAINT FK_3496B2E979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_3496B2EA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_3496B2E979B1AD6 ON commission_rule (company_id);');
        $this->addSql('CREATE INDEX IDX_3496B2EA76ED395 ON commission_rule (user_id);');
        $this->addSql('CREATE TABLE cash_session (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, opened_at DATETIME NOT NULL, opening_float NUMERIC(14, 2) NOT NULL, status VARCHAR(10) NOT NULL, closed_at DATETIME DEFAULT NULL, counted_cash NUMERIC(14, 2) DEFAULT NULL, expected_cash NUMERIC(14, 2) DEFAULT NULL, note VARCHAR(255) DEFAULT NULL, company_id INTEGER NOT NULL, warehouse_id INTEGER NOT NULL, opened_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_8EA8C788979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_8EA8C7885080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouse (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_8EA8C788AB159F5 FOREIGN KEY (opened_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_8EA8C788979B1AD6 ON cash_session (company_id);');
        $this->addSql('CREATE INDEX IDX_8EA8C7885080ECDE ON cash_session (warehouse_id);');
        $this->addSql('CREATE INDEX IDX_8EA8C788AB159F5 ON cash_session (opened_by_id);');
        $this->addSql('CREATE TABLE loyalty_entry (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, points INTEGER NOT NULL, kind VARCHAR(10) NOT NULL, reference VARCHAR(120) DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, third_party_id INTEGER NOT NULL, CONSTRAINT FK_81D77D0B979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_81D77D0B54C4149C FOREIGN KEY (third_party_id) REFERENCES third_party (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_81D77D0B979B1AD6 ON loyalty_entry (company_id);');
        $this->addSql('CREATE INDEX IDX_81D77D0B54C4149C ON loyalty_entry (third_party_id);');
        $this->addSql('ALTER TABLE third_party ADD COLUMN loyalty_points INTEGER DEFAULT 0 NOT NULL;');
        $this->addSql('ALTER TABLE company ADD COLUMN loyalty_enabled BOOLEAN DEFAULT 0 NOT NULL;');
        $this->addSql('ALTER TABLE company ADD COLUMN loyalty_amount_per_point NUMERIC(10, 2) DEFAULT \'10.00\' NOT NULL;');
        $this->addSql('ALTER TABLE company ADD COLUMN loyalty_point_value NUMERIC(10, 3) DEFAULT \'0.100\' NOT NULL;');
        $this->addSql('ALTER TABLE payment ADD COLUMN cash_session_id INTEGER DEFAULT NULL REFERENCES cash_session (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_6D28840DD5D1E5D5 ON payment (cash_session_id)');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN cash_session_id INTEGER DEFAULT NULL REFERENCES cash_session (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_646D9837D5D1E5D5 ON commercial_document (cash_session_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
