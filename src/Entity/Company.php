<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Company
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 150)]
    public string $name = '';

    #[ORM\Column(length: 30, unique: true)]
    public string $code = '';

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $legalForm = null;

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $taxId = null;

    #[ORM\Column(length: 150, nullable: true)]
    public ?string $email = null;

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $phone = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $address = null;

    #[ORM\Column(length: 20, nullable: true)]
    public ?string $postalCode = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $city = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $country = 'France';

    #[ORM\Column(length: 3)]
    public string $currency = 'EUR';

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2)]
    public string $defaultTaxRate = '20.00';

    /** Mode d'arrondi des montants : half_up, half_even, up, down. */
    #[ORM\Column(length: 20, options: ['default' => 'half_up'])]
    public string $roundingMode = 'half_up';

    /** Nombre de décimales affichées et calculées pour les montants (0 à 4). */
    #[ORM\Column(options: ['default' => 2])]
    public int $amountDecimals = 2;

    /** Nom du fichier logo dans public/uploads/logos. */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $logo = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $invoiceFooter = null;

    /** Langue par défaut de la société : fr, en, ar. */
    #[ORM\Column(length: 5, options: ['default' => 'fr'])]
    public string $locale = 'fr';

    /** Facturation regroupée automatique (génère les factures brouillon planifiées). */
    #[ORM\Column(options: ['default' => false])]
    public bool $autoInvoicingEnabled = false;

    /** daily | weekly | monthly */
    #[ORM\Column(length: 20, options: ['default' => 'monthly'])]
    public string $autoInvoicingFrequency = 'monthly';

    /** Jour d'exécution : 1–7 pour weekly (1 = lundi), 1–28 pour monthly, ignoré pour daily. */
    #[ORM\Column(options: ['default' => 1])]
    public int $autoInvoicingDay = 1;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $autoInvoicingLastRunAt = null;

    /** Stratégie de prix : best_price (le plus bas gagne) | list_priority (liste de prix > promotion > remise client). */
    #[ORM\Column(length: 20, options: ['default' => 'best_price'])]
    public string $priceStrategy = 'best_price';

    /** Autorise les sorties de stock au-delà du disponible (articles non suivis par lot). */
    #[ORM\Column(options: ['default' => false])]
    public bool $allowNegativeStock = false;

    /** Workflow d'approbation (seuils, remises, annulations) : null = valeurs par défaut, désactivé. */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $approvalConfig = null;

    /** Pénalités de retard : taux annuel (%) et indemnité forfaitaire de recouvrement par facture en retard. */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '0.00'])]
    public string $latePenaltyRate = '0.00';

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, options: ['default' => '0.000'])]
    public string $recoveryFee = '0.000';

    /** Valorisation de stock par défaut : standard | fifo | cump. */
    #[ORM\Column(length: 20, options: ['default' => 'standard'])]
    public string $defaultValuationMethod = 'standard';

    /** Seuil d'alerte de péremption des lots (jours). */
    #[ORM\Column(options: ['default' => 30])]
    public int $expiryAlertDays = 30;

    /** Envoi réel des e-mails via SMTP (sinon journalisation dans var/log/mail). */
    #[ORM\Column(options: ['default' => false])]
    public bool $mailEnabled = false;

    #[ORM\Column(length: 150, nullable: true)]
    public ?string $mailFromName = null;

    #[ORM\Column(length: 180, nullable: true)]
    public ?string $mailFromEmail = null;

    #[ORM\Column(length: 180, nullable: true)]
    public ?string $smtpHost = null;

    #[ORM\Column(options: ['default' => 587])]
    public int $smtpPort = 587;

    #[ORM\Column(length: 180, nullable: true)]
    public ?string $smtpUser = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $smtpPassword = null;

    /** Contrôles commerciaux : plafond de remise, marge minimale (%) et mode (warn = avertir, block = bloquer sauf dérogation). */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '25.00'])]
    public string $maxDiscountPercent = '25.00';

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '10.00'])]
    public string $minMarginPercent = '10.00';

    #[ORM\Column(length: 5, options: ['default' => 'warn'])]
    public string $controlMode = 'warn';

    /** Seuils d'approbation des demandes d'achat (montant estimé) : 0 = désactivé. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $purchaseAutoApproveBelow = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $purchaseBuyerLimit = '0.000';

    /** Tolérances du rapprochement 3 voies des factures fournisseurs (en %). */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '2.00'])]
    public string $matchPriceTolerance = '2.00';

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '0.00'])]
    public string $matchQtyTolerance = '0.00';

    /** WhatsApp client : off | link (lien wa.me pré-rempli) | api (WhatsApp Business Cloud API). */
    #[ORM\Column(length: 8, options: ['default' => 'off'])]
    public string $whatsappMode = 'off';

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $whatsappPhoneId = null;

    #[ORM\Column(length: 600, nullable: true)]
    public ?string $whatsappToken = null;

    /** Indicatif pays appliqué aux numéros locaux (ex. 33, 216), sans « + ». */
    #[ORM\Column(length: 5, nullable: true)]
    public ?string $whatsappCountryPrefix = null;

    /** tls (STARTTLS) | ssl | none */
    #[ORM\Column(length: 10, options: ['default' => 'tls'])]
    public string $smtpEncryption = 'tls';

    #[ORM\Column(options: ['default' => false])]
    public bool $remindersEnabled = false;

    /** Programme de fidélité : 1 point gagné par tranche de « loyaltyAmountPerPoint » dépensée. */
    #[ORM\Column(options: ['default' => false])]
    public bool $loyaltyEnabled = false;

    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::DECIMAL, precision: 10, scale: 2, options: ['default' => '10.00'])]
    public string $loyaltyAmountPerPoint = '10.00';

    /** Valeur en devise d'un point lors de son utilisation. */
    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::DECIMAL, precision: 10, scale: 3, options: ['default' => '0.100'])]
    public string $loyaltyPointValue = '0.100';

    #[ORM\Column(options: ['default' => 7])]
    public int $reminderDelayDays = 7;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }
}
