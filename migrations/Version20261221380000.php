<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Points partiels qualite reception et chainage audit */
final class Version20261221380000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Points partiels qualite reception et chainage audit';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE document_line ADD COLUMN qc_status VARCHAR(12) DEFAULT \'accepted\' NOT NULL;');
        $this->addSql('ALTER TABLE document_line ADD COLUMN qc_note VARCHAR(255) DEFAULT NULL;');
        $this->addSql('ALTER TABLE audit_log ADD COLUMN hash VARCHAR(64) DEFAULT NULL;');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
