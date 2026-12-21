<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lignes spéciales (offert, transport, frais annexes), substitution et équivalences d'articles. */
final class Version20261221260000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lignes spéciales et équivalences.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE product_equivalent (product_source INTEGER NOT NULL, product_target INTEGER NOT NULL, PRIMARY KEY (product_source, product_target), CONSTRAINT FK_B0B6BB603DF63ED7 FOREIGN KEY (product_source) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_B0B6BB6024136E58 FOREIGN KEY (product_target) REFERENCES product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_B0B6BB603DF63ED7 ON product_equivalent (product_source);');
        $this->addSql('CREATE INDEX IDX_B0B6BB6024136E58 ON product_equivalent (product_target);');
        $this->addSql('ALTER TABLE document_line ADD COLUMN line_kind VARCHAR(10) DEFAULT \'standard\' NOT NULL');
        $this->addSql('ALTER TABLE document_line ADD COLUMN special_reason VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE document_line ADD COLUMN retail_value NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL');
        $this->addSql('ALTER TABLE document_line ADD COLUMN substituted_product_id INTEGER DEFAULT NULL REFERENCES product (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_76A0386589D79585 ON document_line (substituted_product_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE product_equivalent');
    }
}
