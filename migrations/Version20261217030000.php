<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Paramètres montants (arrondi + décimales) et logo de la société.
 */
final class Version20261217030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajout de company.rounding_mode, company.amount_decimals et company.logo.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE company ADD COLUMN rounding_mode VARCHAR(20) DEFAULT 'half_up' NOT NULL");
        $this->addSql('ALTER TABLE company ADD COLUMN amount_decimals INTEGER DEFAULT 2 NOT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN logo VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company DROP COLUMN logo');
        $this->addSql('ALTER TABLE company DROP COLUMN amount_decimals');
        $this->addSql('ALTER TABLE company DROP COLUMN rounding_mode');
    }
}
