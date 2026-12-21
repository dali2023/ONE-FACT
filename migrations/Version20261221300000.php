<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Promotions avancees et controles commerciaux parametrables. */
final class Version20261221300000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Promotions avancees et controles commerciaux parametrables.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE price_rule ADD COLUMN kind VARCHAR(10) DEFAULT \'item\' NOT NULL;');
        $this->addSql('ALTER TABLE price_rule ADD COLUMN min_quantity NUMERIC(14, 3) DEFAULT \'1.000\' NOT NULL;');
        $this->addSql('ALTER TABLE price_rule ADD COLUMN min_basket NUMERIC(14, 2) DEFAULT \'0.00\' NOT NULL;');
        $this->addSql('ALTER TABLE price_rule ADD COLUMN stackable BOOLEAN DEFAULT 0 NOT NULL;');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN basket_discount NUMERIC(5, 2) DEFAULT \'0.00\' NOT NULL;');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN basket_rule_name VARCHAR(140) DEFAULT NULL;');
        $this->addSql('ALTER TABLE company ADD COLUMN max_discount_percent NUMERIC(5, 2) DEFAULT \'25.00\' NOT NULL;');
        $this->addSql('ALTER TABLE company ADD COLUMN min_margin_percent NUMERIC(5, 2) DEFAULT \'10.00\' NOT NULL;');
        $this->addSql('ALTER TABLE company ADD COLUMN control_mode VARCHAR(5) DEFAULT \'warn\' NOT NULL;');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
