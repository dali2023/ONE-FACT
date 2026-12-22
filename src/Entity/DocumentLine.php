<?php

namespace App\Entity;

use App\Service\AmountService;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class DocumentLine
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?CommercialDocument $document = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Product $product = null;

    /** Variante de l'article (taille/couleur…) le cas échéant. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ProductVariant $variant = null;

    /** Numéro de lot / série pour les articles à traçabilité. */
    #[ORM\Column(length: 60, nullable: true)]
    public ?string $lotNumber = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $expiryDate = null;

    /** Ligne du document source (devis -> commande -> livraison -> facture). */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?self $sourceLine = null;

    public const KINDS = ['standard' => 'Article / prestation', 'free' => 'Article offert', 'shipping' => 'Frais de transport', 'fee' => 'Frais annexes'];

    /** standard | free (offert, tracé) | shipping | fee. */
    #[ORM\Column(length: 10, options: ['default' => 'standard'])]
    public string $lineKind = 'standard';

    public const QC_STATUSES = ['accepted' => 'Conforme', 'quarantine' => 'Quarantaine', 'rejected' => 'Refusé'];

    /** Contrôle qualité à la réception : conforme (stock libre), quarantaine (stock bloqué) ou refusé (pas d'entrée en stock). */
    #[ORM\Column(length: 12, options: ['default' => 'accepted'])]
    public string $qcStatus = 'accepted';

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $qcNote = null;

    /** Motif d'un article offert (geste commercial, échantillon, compensation…). */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $specialReason = null;

    /** Valeur commerciale (HT) d'un article offert, pour le suivi du coût des gratuités. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $retailValue = '0.000';

    /** Article d'origine lorsqu'une substitution/équivalence a été appliquée. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Product $substitutedProduct = null;

    /** Désignation figée au moment de la vente. */
    #[ORM\Column(length: 255)]
    public string $designation = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $description = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $quantity = '1.000';

    /** Quantité réservée en stock par cette ligne (commandes client confirmées). */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $reservedQuantity = '0.000';

    #[ORM\Column(length: 20)]
    public string $unit = 'u';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $unitPrice = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2)]
    public string $discountPercent = '0.00';

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2)]
    public string $taxRate = '20.00';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $discountAmount = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $totalHt = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $taxAmount = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $totalTtc = '0.000';

    #[ORM\Column]
    public int $position = 0;

    public function calculate(?int $decimals = null, ?string $mode = null): self
    {
        $company = $this->document?->company;
        $decimals ??= AmountService::decimalsFor($company);
        $mode ??= AmountService::modeFor($company);

        $qty = (float) $this->quantity;
        $price = (float) $this->unitPrice;
        $gross = $qty * $price;
        $discount = AmountService::round($gross * ((float) $this->discountPercent / 100), $decimals, $mode);
        $ht = AmountService::round($gross - $discount, $decimals, $mode);
        $tax = AmountService::round($ht * ((float) $this->taxRate / 100), $decimals, $mode);
        $this->discountAmount = number_format($discount, $decimals, '.', '');
        $this->totalHt = number_format($ht, $decimals, '.', '');
        $this->taxAmount = number_format($tax, $decimals, '.', '');
        $this->totalTtc = number_format(AmountService::round($ht + $tax, $decimals, $mode), $decimals, '.', '');

        return $this;
    }

    /** Prix unitaire TTC net de la remise de ligne (arrondi selon les paramètres société). */
    public function getUnitPriceTtc(): float
    {
        $company = $this->document?->company;
        $netUnit = (float) $this->unitPrice * (1 - (float) $this->discountPercent / 100);

        return AmountService::roundForCompany($company, $netUnit * (1 + (float) $this->taxRate / 100));
    }

    public function getQuantityFloat(): float
    {
        return (float) $this->quantity;
    }

    public function getUnitPriceFloat(): float
    {
        return (float) $this->unitPrice;
    }

    public function getTotalHtFloat(): float
    {
        return (float) $this->totalHt;
    }

    public function getTotalTtcFloat(): float
    {
        return (float) $this->totalTtc;
    }
}
