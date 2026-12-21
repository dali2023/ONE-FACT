<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Workflow d'approbation paramétrable : demandes d'approbation et configuration par société.
 */
final class Version20261221190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de approval_request et company.approval_config.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE approval_request (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, "action" VARCHAR(20) NOT NULL, reasons CLOB NOT NULL, amount NUMERIC(14, 3) NOT NULL, justification CLOB DEFAULT NULL, status VARCHAR(12) NOT NULL, consumed BOOLEAN DEFAULT 0 NOT NULL, decision_note CLOB DEFAULT NULL, created_at DATETIME NOT NULL, decided_at DATETIME DEFAULT NULL, company_id INTEGER NOT NULL, document_id INTEGER NOT NULL, requested_by_id INTEGER DEFAULT NULL, decided_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_AFD730D9979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AFD730D9C33F7837 FOREIGN KEY (document_id) REFERENCES commercial_document (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AFD730D94DA1E751 FOREIGN KEY (requested_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AFD730D9E26B496B FOREIGN KEY (decided_by_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_approval_doc ON approval_request (document_id, "action", status)');
        $this->addSql('CREATE INDEX IDX_AFD730D9979B1AD6 ON approval_request (company_id)');
        $this->addSql('CREATE INDEX IDX_AFD730D9C33F7837 ON approval_request (document_id)');
        $this->addSql('CREATE INDEX IDX_AFD730D94DA1E751 ON approval_request (requested_by_id)');
        $this->addSql('CREATE INDEX IDX_AFD730D9E26B496B ON approval_request (decided_by_id)');
        $this->addSql('ALTER TABLE company ADD COLUMN approval_config CLOB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE approval_request');
    }
}
