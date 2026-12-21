<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** CRM campagnes et concurrents */
final class Version20261221340000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM campagnes et concurrents';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE opportunity_competitor (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, price NUMERIC(14, 2) DEFAULT NULL, note VARCHAR(255) DEFAULT NULL, opportunity_id INTEGER NOT NULL, competitor_id INTEGER NOT NULL, CONSTRAINT FK_2130B7659A34590F FOREIGN KEY (opportunity_id) REFERENCES opportunity (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2130B76578A5D405 FOREIGN KEY (competitor_id) REFERENCES competitor (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX uniq_opp_competitor ON opportunity_competitor (opportunity_id, competitor_id);');
        $this->addSql('CREATE INDEX IDX_2130B7659A34590F ON opportunity_competitor (opportunity_id);');
        $this->addSql('CREATE INDEX IDX_2130B76578A5D405 ON opportunity_competitor (competitor_id);');
        $this->addSql('CREATE TABLE campaign (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(160) NOT NULL, channel VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL, start_date DATE DEFAULT NULL, end_date DATE DEFAULT NULL, budget NUMERIC(14, 2) DEFAULT \'0.00\' NOT NULL, objective CLOB DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, owner_id INTEGER DEFAULT NULL, CONSTRAINT FK_1F1512DD979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_1F1512DD7E3C61F9 FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_1F1512DD979B1AD6 ON campaign (company_id);');
        $this->addSql('CREATE INDEX IDX_1F1512DD7E3C61F9 ON campaign (owner_id);');
        $this->addSql('CREATE TABLE campaign_target (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, status VARCHAR(20) NOT NULL, contacted_at DATETIME DEFAULT NULL, note VARCHAR(255) DEFAULT NULL, campaign_id INTEGER NOT NULL, third_party_id INTEGER NOT NULL, CONSTRAINT FK_9B2C5651F639F774 FOREIGN KEY (campaign_id) REFERENCES campaign (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_9B2C565154C4149C FOREIGN KEY (third_party_id) REFERENCES third_party (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX uniq_campaign_target ON campaign_target (campaign_id, third_party_id);');
        $this->addSql('CREATE INDEX IDX_9B2C5651F639F774 ON campaign_target (campaign_id);');
        $this->addSql('CREATE INDEX IDX_9B2C565154C4149C ON campaign_target (third_party_id);');
        $this->addSql('CREATE TABLE competitor (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(160) NOT NULL, strengths VARCHAR(255) DEFAULT NULL, weaknesses VARCHAR(255) DEFAULT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_E0D53BAA979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX uniq_competitor_company_name ON competitor (company_id, name);');
        $this->addSql('CREATE INDEX IDX_E0D53BAA979B1AD6 ON competitor (company_id);');
        $this->addSql('ALTER TABLE opportunity ADD COLUMN campaign_id INTEGER DEFAULT NULL REFERENCES campaign (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_8389C3D7F639F774 ON opportunity (campaign_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
