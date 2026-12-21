<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Tiers contacts et adresses multiples */
final class Version20261221330000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tiers contacts et adresses multiples';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE third_party_contact (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(160) NOT NULL, role VARCHAR(80) DEFAULT NULL, email VARCHAR(180) DEFAULT NULL, phone VARCHAR(40) DEFAULT NULL, third_party_id INTEGER NOT NULL, CONSTRAINT FK_199B263454C4149C FOREIGN KEY (third_party_id) REFERENCES third_party (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_199B263454C4149C ON third_party_contact (third_party_id);');
        $this->addSql('CREATE TABLE third_party_address (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, kind VARCHAR(20) NOT NULL, label VARCHAR(120) DEFAULT NULL, address VARCHAR(255) NOT NULL, postal_code VARCHAR(20) DEFAULT NULL, city VARCHAR(120) DEFAULT NULL, country VARCHAR(80) DEFAULT NULL, third_party_id INTEGER NOT NULL, CONSTRAINT FK_58B7AF8D54C4149C FOREIGN KEY (third_party_id) REFERENCES third_party (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE INDEX IDX_58B7AF8D54C4149C ON third_party_address (third_party_id);');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
