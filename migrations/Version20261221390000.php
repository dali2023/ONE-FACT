<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Tableau de bord avance personnalisation */
final class Version20261221390000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tableau de bord avance personnalisation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE dashboard_layout (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, hidden CLOB NOT NULL, default_period VARCHAR(12) DEFAULT \'30d\' NOT NULL, default_compare VARCHAR(12) DEFAULT \'previous\' NOT NULL, user_id INTEGER NOT NULL, company_id INTEGER NOT NULL, CONSTRAINT FK_D50162D9A76ED395 FOREIGN KEY (user_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_D50162D9979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX uniq_dashboard_layout_user ON dashboard_layout (user_id, company_id);');
        $this->addSql('CREATE INDEX IDX_D50162D9A76ED395 ON dashboard_layout (user_id);');
        $this->addSql('CREATE INDEX IDX_D50162D9979B1AD6 ON dashboard_layout (company_id);');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
