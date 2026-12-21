<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Listes de prix de vente (paliers, périodes, périmètres) et stratégie de prix de la société.
 */
final class Version20261221140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de price_list, price_list_line et company.price_strategy.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE price_list (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, code VARCHAR(30) NOT NULL, name VARCHAR(140) NOT NULL, scope VARCHAR(20) NOT NULL, customer_category VARCHAR(80) DEFAULT NULL, priority INTEGER DEFAULT 100 NOT NULL, valid_from DATE DEFAULT NULL, valid_to DATE DEFAULT NULL, active BOOLEAN DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, third_party_id INTEGER DEFAULT NULL, CONSTRAINT FK_399A0AA2979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_399A0AA254C4149C FOREIGN KEY (third_party_id) REFERENCES third_party (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_price_list_code ON price_list (company_id, code)');
        $this->addSql('CREATE INDEX IDX_399A0AA2979B1AD6 ON price_list (company_id)');
        $this->addSql('CREATE INDEX IDX_399A0AA254C4149C ON price_list (third_party_id)');
        $this->addSql('ALTER TABLE company ADD COLUMN price_strategy VARCHAR(20) DEFAULT \'best_price\' NOT NULL');
        $this->addSql('CREATE TABLE price_list_line (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, min_quantity NUMERIC(14, 3) DEFAULT \'1.000\' NOT NULL, price NUMERIC(14, 3) DEFAULT NULL, discount_percent NUMERIC(5, 2) DEFAULT NULL, price_list_id INTEGER NOT NULL, product_id INTEGER NOT NULL, variant_id INTEGER DEFAULT NULL, CONSTRAINT FK_176B58E35688DED7 FOREIGN KEY (price_list_id) REFERENCES price_list (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_176B58E34584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_176B58E33B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_price_list_line ON price_list_line (price_list_id, product_id, variant_id, min_quantity)');
        $this->addSql('CREATE INDEX IDX_176B58E35688DED7 ON price_list_line (price_list_id)');
        $this->addSql('CREATE INDEX IDX_176B58E34584665A ON price_list_line (product_id)');
        $this->addSql('CREATE INDEX IDX_176B58E33B69A9AF ON price_list_line (variant_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE price_list_line');
        $this->addSql('DROP TABLE price_list');
        $this->addSql('ALTER TABLE company DROP COLUMN price_strategy');
    }
}
