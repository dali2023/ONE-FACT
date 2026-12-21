<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Centre de notifications internes et notification client WhatsApp.
 */
final class Version20261221210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Table notification, paramètres WhatsApp de la société, canal des journaux d\'envoi.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE notification (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, type VARCHAR(12) NOT NULL, severity VARCHAR(10) NOT NULL, title VARCHAR(200) NOT NULL, body CLOB DEFAULT NULL, url VARCHAR(255) DEFAULT NULL, dedupe_key VARCHAR(120) DEFAULT NULL, read_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, company_id INTEGER NOT NULL, recipient_id INTEGER NOT NULL, sender_id INTEGER DEFAULT NULL, CONSTRAINT FK_BF5476CA979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BF5476CAE92F8F78 FOREIGN KEY (recipient_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BF5476CAF624B39D FOREIGN KEY (sender_id) REFERENCES user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_notif_user_read ON notification (recipient_id, read_at)');
        $this->addSql('CREATE UNIQUE INDEX uniq_notif_dedupe ON notification (recipient_id, dedupe_key)');
        $this->addSql('CREATE INDEX IDX_BF5476CA979B1AD6 ON notification (company_id)');
        $this->addSql('CREATE INDEX IDX_BF5476CAE92F8F78 ON notification (recipient_id)');
        $this->addSql('CREATE INDEX IDX_BF5476CAF624B39D ON notification (sender_id)');
        $this->addSql('ALTER TABLE email_log ADD COLUMN channel VARCHAR(10) DEFAULT \'email\' NOT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN whatsapp_mode VARCHAR(8) DEFAULT \'off\' NOT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN whatsapp_phone_id VARCHAR(40) DEFAULT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN whatsapp_token VARCHAR(600) DEFAULT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN whatsapp_country_prefix VARCHAR(5) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Migration non réversible sous SQLite.');
    }
}
