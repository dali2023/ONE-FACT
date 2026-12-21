<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Escompte pour paiement anticipé, pénalités de retard, règlements d'échéances fournisseurs.
 */
final class Version20261221180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Escompte, pénalités de retard et paiement des échéances fournisseurs.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice_installment ADD COLUMN paid_amount NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL');
        $this->addSql('ALTER TABLE invoice_installment ADD COLUMN paid_at DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE invoice_installment ADD COLUMN payment_reference VARCHAR(80) DEFAULT NULL');
        $this->addSql('ALTER TABLE payment_term ADD COLUMN early_discount_percent NUMERIC(5, 2) DEFAULT \'0.00\' NOT NULL');
        $this->addSql('ALTER TABLE payment_term ADD COLUMN early_discount_days INTEGER DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN early_discount_percent NUMERIC(5, 2) DEFAULT \'0.00\' NOT NULL');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN early_discount_until DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE commercial_document ADD COLUMN early_discount_amount NUMERIC(14, 3) DEFAULT \'0.000\' NOT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN late_penalty_rate NUMERIC(5, 2) DEFAULT \'0.00\' NOT NULL');
        $this->addSql('ALTER TABLE company ADD COLUMN recovery_fee NUMERIC(10, 2) DEFAULT \'0.00\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Retour arrière manuel requis (SQLite).');
    }
}
