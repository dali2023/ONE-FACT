<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\DocumentLine;
use App\Entity\Product;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Entity\ProductVariant;
use Doctrine\ORM\EntityManagerInterface;

class DocumentService
{
    public const TRANSITIONS = [
        'quote' => ['order'],
        'order' => ['delivery'],
        'delivery' => ['invoice'],
        'invoice' => ['credit_note'],
        'purchase_order' => ['receipt'],
    ];

    public const TRANSITION_LABELS = [
        'order' => 'Transformer en commande',
        'delivery' => 'Créer un bon de livraison',
        'invoice' => 'Facturer',
        'credit_note' => 'Créer un avoir',
        'receipt' => 'Réceptionner',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NumberGenerator $numbers,
        private readonly StockService $stock,
        private readonly InvoiceService $invoices,
        private readonly ApprovalService $approvals,
        private readonly ControlService $controls,
        private readonly AuditService $audit,
        private readonly PermissionService $permissions,
        private readonly CompanyContext $companyContext,
        private readonly WebhookService $webhooks,
        private readonly PriceResolver $priceResolver,
        private readonly StockHoldService $holds,
        private readonly CurrencyService $currencies,
    ) {
    }

    public function createDocument(Company $company, string $type, ThirdParty $thirdParty, User $user, array $data): CommercialDocument
    {
        if (!in_array($type, ['quote', 'order', 'purchase_order'], true)) {
            throw new \DomainException('Ce type de document ne peut pas être créé directement.');
        }
        if ($type === 'purchase_order' && !$thirdParty->isSupplier()) {
            throw new \DomainException('Une commande fournisseur doit être adressée à un fournisseur.');
        }
        if (in_array($type, ['quote', 'order'], true) && !$thirdParty->isCustomer()) {
            throw new \DomainException('Un devis ou une commande client doit être adressé à un client ou prospect.');
        }

        $issueDate = $this->parseDate($data['issue_date'] ?? null) ?? new \DateTimeImmutable('today');
        $doc = new CommercialDocument();
        $doc->company = $company;
        $doc->type = $type;
        $doc->number = $this->numbers->generate($company, $type, $issueDate);
        $doc->status = 'draft';
        $doc->thirdParty = $thirdParty;
        $doc->issueDate = $issueDate;
        $doc->createdBy = $user;
        $doc->owner = $this->companyContext->getRole($user) === 'commercial' ? $user : ($this->findCompanyUser($company, $data['owner_id'] ?? null) ?? $user);
        $doc->warehouse = $this->findWarehouse($company, $data['warehouse_id'] ?? null);
        $this->applyCurrency($doc, $company, (string) ($data['currency'] ?? '') ?: ($thirdParty->currency ?: $company->currency), $data['exchange_rate'] ?? null);
        $doc->reference = $this->cleanString($data['reference'] ?? null);
        $doc->notes = $this->cleanString($data['notes'] ?? null);
        $doc->deliveryDate = $this->parseDate($data['delivery_date'] ?? null);
        $doc->dueDate = $this->parseDate($data['due_date'] ?? null);
        $doc->paymentTerms = isset($data['payment_terms']) && $data['payment_terms'] !== '' ? (int) $data['payment_terms'] : $thirdParty->paymentTerms;

        $this->em->persist($doc);
        $this->applyLines($doc, $data['items'] ?? [], false);
        $doc->recalculate();
        $this->em->flush();
        $this->audit->log('create', 'document', $doc->id, sprintf('Création %s %s', $doc->getTypeLabel(), $doc->number));
        $this->webhooks->dispatchEvent($company, 'document.created', $this->documentPayload($doc));

        return $doc;
    }

    public function saveDraft(CommercialDocument $doc, array $data, array $items, User $user): void
    {
        if (!$doc->isDraft()) {
            throw new \DomainException('Seul un brouillon peut être modifié.');
        }
        $company = $doc->company;
        if ($doc->parent === null && isset($data['third_party_id'])) {
            $tp = $this->em->getRepository(ThirdParty::class)->find((int) $data['third_party_id']);
            if (!$tp || $tp->company?->id !== $company->id) {
                throw new \DomainException('Tiers invalide.');
            }
            if (($doc->type === 'purchase_order' && !$tp->isSupplier()) || (in_array($doc->type, ['quote', 'order'], true) && !$tp->isCustomer())) {
                throw new \DomainException('Le type de tiers ne correspond pas au type de document.');
            }
            $doc->thirdParty = $tp;
        }
        if ($this->companyContext->getRole($user) !== 'commercial' && array_key_exists('owner_id', $data)) {
            $owner = $this->findCompanyUser($company, $data['owner_id']);
            if ($owner) {
                $doc->owner = $owner;
            }
        }
        if (array_key_exists('warehouse_id', $data)) {
            $doc->warehouse = $this->findWarehouse($company, $data['warehouse_id']);
        }
        if ($doc->parent === null && isset($data['currency']) && $data['currency'] !== '') {
            $this->applyCurrency($doc, $company, (string) $data['currency'], $data['exchange_rate'] ?? null);
        }
        $doc->issueDate = $this->parseDate($data['issue_date'] ?? null) ?? $doc->issueDate;
        $doc->dueDate = $this->parseDate($data['due_date'] ?? null);
        $doc->deliveryDate = $this->parseDate($data['delivery_date'] ?? null);
        $doc->reference = $this->cleanString($data['reference'] ?? null);
        $doc->notes = $this->cleanString($data['notes'] ?? null);
        $doc->paymentTerms = isset($data['payment_terms']) && $data['payment_terms'] !== '' ? (int) $data['payment_terms'] : null;

        $this->applyLines($doc, $items, true);
        $doc->recalculate();
        $this->em->flush();
        $this->audit->log('update', 'document', $doc->id, sprintf('Modification du brouillon %s', $doc->number));
        if ($company) {
            $this->webhooks->dispatchEvent($company, 'document.updated', $this->documentPayload($doc));
        }
    }

    /** Fixe la devise et le taux de la pièce (taux saisi, sinon dernier taux connu). */
    private function applyCurrency(CommercialDocument $doc, Company $company, string $code, mixed $manualRate): void
    {
        $code = strtoupper(trim($code)) ?: $company->currency;
        if (!in_array($code, $this->currencies->codes($company), true)) {
            throw new \DomainException(sprintf('Devise « %s » non activée (Administration › Devises).', $code));
        }
        $rate = 1.0;
        if ($code !== $company->currency) {
            $manual = $manualRate !== null && $manualRate !== '' ? (float) str_replace(',', '.', (string) $manualRate) : 0.0;
            $rate = $manual > 0 ? $manual : $this->currencies->rateFor($company, $code, $doc->issueDate ?? null);
        }
        $doc->currency = $code;
        $doc->exchangeRate = number_format($rate, 8, '.', '');
    }

    private function applyLines(CommercialDocument $doc, array $items, bool $replace): void
    {
        if ($replace) {
            $doc->clearLines();
        }
        $position = 0;
        $company = $doc->company;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $product = null;
            if (!empty($item['product_id'])) {
                $candidate = $this->em->getRepository(Product::class)->find((int) $item['product_id']);
                if ($candidate && $candidate->company?->id === $company->id) {
                    $product = $candidate;
                }
            }
            $variant = null;
            if (!empty($item['variant_id'])) {
                $candidateVariant = $this->em->getRepository(ProductVariant::class)->find((int) $item['variant_id']);
                if (!$candidateVariant || !$product || $candidateVariant->product?->id !== $product->id || $candidateVariant->company?->id !== $company->id) {
                    throw new \DomainException('Variante invalide pour la ligne demandée.');
                }
                $variant = $candidateVariant;
            }
            $designation = trim((string) ($item['designation'] ?? ''));
            if ($designation === '' && $product) {
                $designation = $product->nameIn($doc->thirdParty?->language).($variant ? ' — '.$variant->getLabel() : '');
            }
            if ($designation === '' && !$product) {
                continue;
            }
            $quantity = (float) str_replace(',', '.', (string) ($item['quantity'] ?? 0));
            if ($quantity <= 0) {
                continue;
            }
            $sourceLine = null;
            if (!empty($item['source_line_id']) && $doc->parent) {
                $candidateLine = $this->em->getRepository(DocumentLine::class)->find((int) $item['source_line_id']);
                if ($candidateLine && $candidateLine->document?->id === $doc->parent->id) {
                    $sourceLine = $candidateLine;
                }
            }

            $kind = (string) ($item['line_kind'] ?? 'standard');
            if (!isset(DocumentLine::KINDS[$kind]) || $doc->type === 'purchase_order') {
                $kind = 'standard';
            }
            if (in_array($kind, ['shipping', 'fee'], true)) {
                $product = null;
                $variant = null;
            }
            $line = new DocumentLine();
            $line->lineKind = $kind;
            $line->product = $product;
            $line->variant = $variant;
            $line->lotNumber = $product && $product->usesLots() ? $this->cleanString(isset($item['lot_number']) ? (string) $item['lot_number'] : null) : null;
            $line->expiryDate = $this->parseDate(isset($item['expiry_date']) ? (string) $item['expiry_date'] : null);
            $line->sourceLine = $sourceLine;
            $line->designation = mb_substr($designation, 0, 255);
            $line->description = $this->cleanString($item['description'] ?? ($product?->description));
            $line->quantity = number_format($quantity, 3, '.', '');
            $line->unit = mb_substr(trim((string) ($item['unit'] ?? ($product?->unit ?? 'u'))), 0, 20) ?: 'u';
            $postedPrice = $item['unit_price'] ?? null;
            $unitPrice = $postedPrice !== null && $postedPrice !== ''
                ? (float) str_replace(',', '.', (string) $postedPrice)
                : ($variant ? $variant->getSalePriceFor($product) : (float) ($product?->salePrice ?? 0));
            // Le prix unitaire conserve jusqu'à 4 décimales lorsque la société en utilise 4,
            // et au moins 3 décimales sinon, pour ne pas fausser les calculs de lignes.
            $priceDecimals = max(3, AmountService::decimalsFor($company));
            $line->unitPrice = number_format(max(0, $unitPrice), $priceDecimals, '.', '');
            $discount = (float) str_replace(',', '.', (string) ($item['discount_percent'] ?? 0));
            $line->discountPercent = number_format(min(100, max(0, $discount)), 2, '.', '');
            $postedTax = $item['tax_rate'] ?? null;
            $taxRate = $postedTax !== null && $postedTax !== ''
                ? (float) str_replace(',', '.', (string) $postedTax)
                : (float) ($product?->taxRate ?? $company->defaultTaxRate);
            $line->taxRate = number_format(min(100, max(0, $taxRate)), 2, '.', '');
            if ($kind === 'free') {
                $reason = trim((string) ($item['special_reason'] ?? ''));
                if ($reason === '') {
                    throw new \DomainException(sprintf('« %s » : le motif est obligatoire pour un article offert.', $designation));
                }
                $line->specialReason = mb_substr($reason, 0, 255);
                $ref = $unitPrice > 0 ? $unitPrice : (float) ($product?->salePrice ?? 0);
                $line->retailValue = number_format($ref * $quantity, 3, '.', '');
                $line->unitPrice = number_format(0, $priceDecimals, '.', '');
                $line->discountPercent = '0.00';
            }
            $line->position = $position++;
            $line->calculate();
            $doc->addLine($line);
        }
    }

    /** @return list<CommercialDocument> */
    public function getChildren(CommercialDocument $doc, ?string $type = null, bool $includeCancelled = true): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('d')
            ->from(CommercialDocument::class, 'd')
            ->andWhere('d.parent = :parent')
            ->setParameter('parent', $doc)
            ->orderBy('d.createdAt', 'ASC');
        if ($type) {
            $qb->andWhere('d.type = :type')->setParameter('type', $type);
        }
        if (!$includeCancelled) {
            $qb->andWhere('d.status != :cancelled')->setParameter('cancelled', 'cancelled');
        }

        return $qb->getQuery()->getResult();
    }

    public function hasActiveChildren(CommercialDocument $doc): bool
    {
        $count = (int) $this->em->createQueryBuilder()
            ->select('COUNT(d.id)')
            ->from(CommercialDocument::class, 'd')
            ->andWhere('d.parent = :parent')
            ->andWhere('d.status != :cancelled')
            ->setParameter('parent', $doc)
            ->setParameter('cancelled', 'cancelled')
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    public function getRemainingQuantity(DocumentLine $line, string $childType): float
    {
        $sum = $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(l.quantity), 0)')
            ->from(DocumentLine::class, 'l')
            ->join('l.document', 'd')
            ->andWhere('l.sourceLine = :line')
            ->andWhere('d.type = :type')
            ->andWhere('d.status != :cancelled')
            ->setParameter('line', $line)
            ->setParameter('type', $childType)
            ->setParameter('cancelled', 'cancelled')
            ->getQuery()
            ->getSingleScalarResult();

        return round(max(0, (float) $line->quantity - (float) $sum), 3);
    }

    /** @return list<array{line: DocumentLine, remaining: float}> */
    public function getRemainingLines(CommercialDocument $source, string $childType): array
    {
        $rows = [];
        foreach ($source->lines as $line) {
            $remaining = $this->getRemainingQuantity($line, $childType);
            if ($remaining > 0.0005) {
                $rows[] = ['line' => $line, 'remaining' => $remaining];
            }
        }

        return $rows;
    }

    public function getTargetType(CommercialDocument $doc): ?string
    {
        return self::TRANSITIONS[$doc->type][0] ?? null;
    }

    public function canTransform(CommercialDocument $doc): bool
    {
        $target = $this->getTargetType($doc);
        if (!$target) {
            return false;
        }
        $statusOk = match ($doc->type) {
            'quote' => $doc->status === 'accepted',
            'order' => in_array($doc->status, ['confirmed', 'partially_delivered'], true),
            'delivery' => $doc->status === 'validated',
            'invoice' => in_array($doc->status, ['validated', 'partially_paid', 'paid'], true),
            'purchase_order' => in_array($doc->status, ['confirmed', 'partially_received'], true),
            default => false,
        };
        if (!$statusOk) {
            return false;
        }

        return count($this->getRemainingLines($doc, $target)) > 0;
    }

    public function getTransformHint(CommercialDocument $doc): string
    {
        return match ($doc->type) {
            'quote' => 'Le devis doit être accepté avant d’être transformé en commande.',
            'order' => 'La commande doit être confirmée pour créer une livraison.',
            'delivery' => 'Le bon de livraison doit être validé pour être facturé.',
            'invoice' => 'La facture doit être validée pour créer un avoir.',
            'purchase_order' => 'La commande doit être confirmée pour être réceptionnée.',
            default => '',
        };
    }

    public function createFromSource(CommercialDocument $source, User $user, array $quantities = [], array $options = []): CommercialDocument
    {
        $targetType = $this->getTargetType($source);
        if (!$targetType) {
            throw new \DomainException('Aucune transformation n’est possible pour ce document.');
        }
        if (!$this->canTransform($source)) {
            throw new \DomainException($this->getTransformHint($source));
        }
        $remainingLines = $this->getRemainingLines($source, $targetType);
        $company = $source->company;
        $date = new \DateTimeImmutable('today');

        $child = new CommercialDocument();
        $child->company = $company;
        $child->type = $targetType;
        $child->number = $this->numbers->generate($company, $targetType, $date);
        $child->status = 'draft';
        $child->thirdParty = $source->thirdParty;
        $child->warehouse = $source->warehouse;
        $child->owner = $source->owner ?? $user;
        $child->createdBy = $user;
        $child->parent = $source;
        $child->issueDate = $date;
        $child->currency = $source->currency ?: $company->currency;
        $child->exchangeRate = $source->exchangeRate;
        $child->paymentTerms = $source->paymentTerms ?? $source->thirdParty?->paymentTerms;
        $child->reference = $source->number;
        $child->notes = $source->notes;
        if ($targetType === 'invoice') {
            $terms = $child->paymentTerms ?? 30;
            $child->dueDate = $date->modify('+'.$terms.' days');
        }
        if ($targetType === 'credit_note' && $source->type === 'invoice') {
            // Un avoir créé depuis une facture est imputé par défaut sur cette facture d'origine.
            $child->imputedInvoice = $source;
        }
        if ($targetType === 'order') {
            $child->deliveryDate = $this->parseDate($options['delivery_date'] ?? null);
            $child->dueDate = $this->parseDate($options['due_date'] ?? null);
        }

        $position = 0;
        foreach ($remainingLines as $row) {
            /** @var DocumentLine $line */
            $line = $row['line'];
            $requested = array_key_exists((string) $line->id, $quantities)
                ? (float) str_replace(',', '.', (string) $quantities[(string) $line->id])
                : (isset($quantities[$line->id]) ? (float) $quantities[$line->id] : $row['remaining']);
            if ($requested <= 0.0005) {
                continue;
            }
            if ($requested > $row['remaining'] + 0.0005) {
                throw new \DomainException(sprintf('La quantité demandée pour « %s » dépasse le reliquat (%.2f).', $line->designation, $row['remaining']));
            }
            $newLine = new DocumentLine();
            $newLine->product = $line->product;
            $newLine->variant = $line->variant;
            $newLine->lotNumber = $line->lotNumber;
            $newLine->expiryDate = $line->expiryDate;
            $newLine->sourceLine = $line;
            $newLine->lineKind = $line->lineKind;
            $newLine->specialReason = $line->specialReason;
            $newLine->substitutedProduct = $line->substitutedProduct;
            $newLine->retailValue = (float) $line->quantity > 0 ? number_format((float) $line->retailValue * $requested / (float) $line->quantity, 3, '.', '') : '0.000';
            $newLine->designation = $line->designation;
            $newLine->description = $line->description;
            $newLine->quantity = number_format($requested, 3, '.', '');
            $newLine->unit = $line->unit;
            $newLine->unitPrice = $line->unitPrice;
            $newLine->discountPercent = $line->discountPercent;
            $newLine->taxRate = $line->taxRate;
            $newLine->position = $position++;
            $newLine->calculate();
            $child->addLine($newLine);
        }
        if ($child->lines->isEmpty()) {
            throw new \DomainException('Sélectionnez au moins une quantité à transformer.');
        }
        $child->recalculate();
        if ($targetType === 'invoice' && $source->type === 'delivery' && $source->parent?->type === 'order') {
            $this->applyDeposits($child, [$source->parent]);
        }
        $this->em->persist($child);
        $this->em->flush();

        if ($source->type === 'quote' && count($this->getRemainingLines($source, 'order')) === 0) {
            $source->status = 'converted';
            $source->updatedAt = new \DateTimeImmutable();
            $this->em->flush();
        }
        $this->audit->log('convert', 'document', $source->id, sprintf('%s %s transformé en %s %s', $source->getTypeLabel(), $source->number, $child->getTypeLabel(), $child->number), [
            'source' => $source->number,
            'target' => $child->number,
        ]);
        $this->webhooks->dispatchEvent($company, 'document.transformed', [
            'source' => $this->documentPayload($source),
            'target' => $this->documentPayload($child),
        ]);

        return $child;
    }


    /** Délivre (une seule fois) un numéro de facture pro forma pour un devis ou une commande. */
    /** Remise panier applicable (règle) à ce brouillon, ou null. */
    public function basketOffer(CommercialDocument $doc): ?\App\Entity\PriceRule
    {
        if (!$doc->isDraft() || !in_array($doc->type, ['quote', 'order', 'invoice'], true) || (float) $doc->basketDiscount > 0 || !$doc->company) {
            return null;
        }

        return $this->priceResolver->basketRule($doc->company, (float) $doc->subtotal);
    }

    public function applyBasketDiscount(CommercialDocument $doc): void
    {
        $rule = $this->basketOffer($doc) ?? throw new \DomainException('Aucune remise panier applicable à ce document.');
        $b = (float) $rule->discountPercent;
        foreach ($doc->lines as $l) {
            if ($l->lineKind === 'standard') {
                $l->discountPercent = number_format(100 - (100 - (float) $l->discountPercent) * (100 - $b) / 100, 2, '.', '');
            }
        }
        $doc->basketDiscount = number_format($b, 2, '.', '');
        $doc->basketRuleName = $rule->name;
        $doc->recalculate();
        $this->em->flush();
        $this->audit->log('update', 'document', $doc->id, sprintf('Remise panier « %s » (−%s %%) appliquée sur %s', $rule->name, $doc->basketDiscount, $doc->number));
    }

    public function removeBasketDiscount(CommercialDocument $doc): void
    {
        if (!$doc->isDraft() || (float) $doc->basketDiscount <= 0) {
            throw new \DomainException('Aucune remise panier à retirer.');
        }
        $b = (float) $doc->basketDiscount;
        foreach ($doc->lines as $l) {
            if ($l->lineKind === 'standard') {
                $l->discountPercent = number_format(max(0, 100 - (100 - (float) $l->discountPercent) / (1 - $b / 100)), 2, '.', '');
            }
        }
        $doc->basketDiscount = '0.00';
        $doc->basketRuleName = null;
        $doc->recalculate();
        $this->em->flush();
        $this->audit->log('update', 'document', $doc->id, sprintf('Remise panier retirée de %s', $doc->number));
    }

    /** Remplace l'article d'une ligne de brouillon par un équivalent déclaré, en conservant la trace de l'article d'origine. */
    public function substituteLine(CommercialDocument $doc, int $lineId, int $productId): void
    {
        if (!$doc->isDraft() || !in_array($doc->type, ['quote', 'order'], true)) {
            throw new \DomainException('La substitution n’est possible que sur un devis ou une commande en brouillon.');
        }
        $line = null;
        foreach ($doc->lines as $l) {
            if ($l->id === $lineId) {
                $line = $l;
            }
        }
        $new = $this->em->getRepository(Product::class)->find($productId);
        if (!$line || !$line->product || !$new || !$line->product->equivalents->contains($new)) {
            throw new \DomainException('Substitution invalide : l’article doit être déclaré équivalent.');
        }
        $line->substitutedProduct ??= $line->product;
        $line->product = $new;
        $line->variant = null;
        $line->lotNumber = null;
        $line->designation = $new->name;
        $line->unit = $new->unit ?: $line->unit;
        $line->unitPrice = number_format((float) $new->salePrice, max(3, AmountService::decimalsFor($doc->company)), '.', '');
        $line->calculate();
        $doc->recalculate();
        $this->em->flush();
        $this->audit->log('update', 'document', $doc->id, sprintf('Substitution sur %s : %s → %s', $doc->number, $line->substitutedProduct->name, $new->name));
    }

    public function issueProforma(CommercialDocument $doc): CommercialDocument
    {
        if (!in_array($doc->type, ['quote', 'order'], true)) {
            throw new \DomainException('Une facture pro forma se délivre depuis un devis ou une commande client.');
        }
        if ($doc->status === 'cancelled' || $doc->status === 'refused') {
            throw new \DomainException('Document annulé ou refusé : pro forma impossible.');
        }
        if (!$doc->proformaNumber) {
            $doc->proformaNumber = $this->numbers->generate($doc->company, 'proforma');
            $doc->proformaIssuedAt = new \DateTimeImmutable();
            $this->em->flush();
            $this->audit->log('update', 'document', $doc->id, sprintf('Facture pro forma %s délivrée pour %s %s', $doc->proformaNumber, $doc->getTypeLabel(), $doc->number));
        }

        return $doc;
    }

    /** Factures d'acompte actives (hors annulées) d'une commande. @return list<CommercialDocument> */
    public function getDepositInvoices(CommercialDocument $order): array
    {
        return $this->em->getRepository(CommercialDocument::class)->findBy(['parent' => $order, 'type' => 'invoice', 'invoiceKind' => 'deposit'], ['id' => 'ASC']);
    }

    /** Total TTC des acomptes facturés (non annulés) sur la commande. */
    public function getDepositTotal(CommercialDocument $order): float
    {
        $sum = 0.0;
        foreach ($this->getDepositInvoices($order) as $d) {
            if ($d->status !== 'cancelled') {
                $sum += (float) $d->total;
            }
        }

        return round($sum, 3);
    }

    /**
     * Crée une facture d'acompte (brouillon) sur une commande confirmée : pourcentage du total
     * ou montant TTC, ventilé par taux de TVA. Le cumul des acomptes ne peut dépasser le total.
     */
    public function createDepositInvoice(CommercialDocument $order, User $user, ?float $percent, ?float $amountTtc): CommercialDocument
    {
        if ($order->type !== 'order' || !in_array($order->status, ['confirmed', 'partially_delivered', 'delivered'], true)) {
            throw new \DomainException('Un acompte se facture sur une commande client confirmée.');
        }
        $total = (float) $order->total;
        if ($total <= 0) {
            throw new \DomainException('La commande est à zéro : aucun acompte possible.');
        }
        $ratio = $percent !== null && $percent > 0 ? $percent / 100 : ($amountTtc !== null && $amountTtc > 0 ? $amountTtc / $total : 0.0);
        if ($ratio <= 0 || $ratio > 1) {
            throw new \DomainException('Indiquez un pourcentage (0–100) ou un montant TTC inférieur au total de la commande.');
        }
        $already = $this->getDepositTotal($order);
        if ($already + $total * $ratio > $total + 0.005) {
            throw new \DomainException(sprintf('Le cumul des acomptes (%.2f + %.2f) dépasserait le total de la commande (%.2f).', $already, $total * $ratio, $total));
        }
        $company = $order->company;
        $date = new \DateTimeImmutable('today');
        $invoice = new CommercialDocument();
        $invoice->company = $company;
        $invoice->type = 'invoice';
        $invoice->invoiceKind = 'deposit';
        $invoice->number = $this->numbers->generate($company, 'invoice', $date);
        $invoice->status = 'draft';
        $invoice->thirdParty = $order->thirdParty;
        $invoice->owner = $order->owner ?? $user;
        $invoice->createdBy = $user;
        $invoice->parent = $order;
        $invoice->issueDate = $date;
        $invoice->currency = $order->currency ?: $company->currency;
        $invoice->exchangeRate = $order->exchangeRate;
        $invoice->paymentTerms = 0;
        $invoice->dueDate = $date;
        $invoice->reference = $order->number;
        $label = $percent !== null && $percent > 0 ? rtrim(rtrim(number_format($percent, 2, ',', ''), '0'), ',').' %' : 'montant convenu';
        $groups = [];
        foreach ($order->lines as $l) {
            $rate = number_format((float) $l->taxRate, 2, '.', '');
            $groups[$rate] = ($groups[$rate] ?? 0.0) + (float) $l->totalHt;
        }
        $pos = 0;
        foreach ($groups as $rate => $ht) {
            $line = new DocumentLine();
            $line->designation = sprintf('Acompte (%s) sur commande %s%s', $label, $order->number, count($groups) > 1 ? sprintf(' — TVA %s %%', $rate) : '');
            $line->quantity = '1.000';
            $line->unit = 'u';
            $line->unitPrice = number_format($ht * $ratio, max(3, AmountService::decimalsFor($company)), '.', '');
            $line->taxRate = (string) $rate;
            $line->position = $pos++;
            $line->calculate();
            $invoice->addLine($line);
        }
        $invoice->recalculate();
        $this->em->persist($invoice);
        $this->em->flush();
        $this->audit->log('create', 'document', $invoice->id, sprintf('Facture d’acompte %s (%s) créée sur la commande %s', $invoice->number, $label, $order->number));

        return $invoice;
    }

    /**
     * Déduit de la facture finale les acomptes facturés (validés, non encore déduits) des commandes
     * d'origine, dans la limite du total de la facture. Retourne le montant TTC déduit.
     *
     * @param list<CommercialDocument> $orders
     */
    private function applyDeposits(CommercialDocument $invoice, array $orders): float
    {
        $remaining = (float) $invoice->total;
        $applied = [];
        $sum = 0.0;
        foreach ($orders as $order) {
            foreach ($this->getDepositInvoices($order) as $deposit) {
                if (!in_array($deposit->status, ['validated', 'partially_paid', 'paid'], true) || $this->isDepositApplied($deposit)) {
                    continue;
                }
                $amount = (float) $deposit->total;
                if ($amount <= $remaining + 0.005) {
                    $applied[] = $deposit->id;
                    $sum += $amount;
                    $remaining -= $amount;
                }
            }
        }
        $invoice->appliedDeposits = $applied ?: null;
        $invoice->depositsApplied = number_format($sum, 3, '.', '');

        return $sum;
    }

    private function isDepositApplied(CommercialDocument $deposit): bool
    {
        foreach ($this->em->getRepository(CommercialDocument::class)->createQueryBuilder('d')
            ->andWhere('d.type = :t')->andWhere("d.status != 'cancelled'")->andWhere('d.appliedDeposits IS NOT NULL')->andWhere('d.thirdParty = :tp')
            ->setParameter('t', 'invoice')->setParameter('tp', $deposit->thirdParty)->getQuery()->getResult() as $inv) {
            if (in_array($deposit->id, (array) $inv->appliedDeposits, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Génère une facture brouillon regroupée par client à partir de plusieurs bons de livraison
     * validés (reliquats uniquement) et impute les avoirs validés sélectionnés sur cette facture.
     * Chaque BL facturé est ainsi marqué via les reliquats de lignes et ne peut plus être facturé deux fois.
     *
     * @param list<int> $deliveryIds
     * @param list<int> $creditNoteIds
     * @param array<string, mixed> $options
     */
    public function createConsolidatedInvoice(Company $company, ThirdParty $thirdParty, User $user, array $deliveryIds, array $creditNoteIds = [], array $options = []): CommercialDocument
    {
        if (!$thirdParty->isCustomer()) {
            throw new \DomainException('Une facture client doit être adressée à un client ou prospect.');
        }
        $deliveryIds = array_values(array_unique(array_filter(array_map('intval', $deliveryIds), fn (int $id) => $id > 0)));
        if (!$deliveryIds) {
            throw new \DomainException('Sélectionnez au moins un bon de livraison validé à facturer.');
        }
        $creditNoteIds = array_values(array_unique(array_filter(array_map('intval', $creditNoteIds), fn (int $id) => $id > 0)));

        /** @var list<CommercialDocument> $deliveries */
        $deliveries = [];
        foreach ($deliveryIds as $deliveryId) {
            $delivery = $this->em->getRepository(CommercialDocument::class)->find($deliveryId);
            if (!$delivery || $delivery->company?->id !== $company->id || $delivery->thirdParty?->id !== $thirdParty->id || $delivery->type !== 'delivery') {
                throw new \DomainException('Bon de livraison sélectionné invalide.');
            }
            if ($delivery->status !== 'validated') {
                throw new \DomainException(sprintf('Le bon de livraison %s n’est pas validé.', $delivery->number));
            }
            if (count($this->getRemainingLines($delivery, 'invoice')) === 0) {
                throw new \DomainException(sprintf('Le bon de livraison %s est déjà intégralement facturé.', $delivery->number));
            }
            $deliveries[] = $delivery;
        }
        usort($deliveries, fn (CommercialDocument $a, CommercialDocument $b) => [$a->issueDate->format('Y-m-d'), $a->id] <=> [$b->issueDate->format('Y-m-d'), $b->id]);

        /** @var list<CommercialDocument> $credits */
        $credits = [];
        foreach ($creditNoteIds as $creditId) {
            $credit = $this->em->getRepository(CommercialDocument::class)->find($creditId);
            if (!$credit || $credit->company?->id !== $company->id || $credit->thirdParty?->id !== $thirdParty->id || $credit->type !== 'credit_note') {
                throw new \DomainException('Avoir sélectionné invalide.');
            }
            if ($credit->status !== 'validated') {
                throw new \DomainException(sprintf('L’avoir %s n’est pas validé.', $credit->number));
            }
            $imputed = $credit->imputedInvoice;
            $parent = $credit->parent;
            if ($imputed !== null && ($parent === null || $imputed->id !== $parent->id)) {
                throw new \DomainException(sprintf('L’avoir %s est déjà imputé sur la facture %s.', $credit->number, $imputed->number ?? 'inconnue'));
            }
            $credits[] = $credit;
        }

        $date = new \DateTimeImmutable('today');
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $invoice = new CommercialDocument();
            $invoice->company = $company;
            $invoice->type = 'invoice';
            $invoice->number = $this->numbers->generate($company, 'invoice', $date);
            $invoice->status = 'draft';
            $invoice->thirdParty = $thirdParty;
            $invoice->warehouse = $deliveries[0]->warehouse;
            $invoice->owner = $this->companyContext->getRole($user) === 'commercial' ? $user : ($deliveries[0]->owner ?? $user);
            $invoice->createdBy = $user;
            $invoice->parent = count($deliveries) === 1 ? $deliveries[0] : null;
            $invoice->reference = mb_substr(implode(', ', array_map(fn (CommercialDocument $d) => $d->number, $deliveries)), 0, 80);
            $invoice->issueDate = $date;
            $terms = $thirdParty->paymentTerms ?? $deliveries[0]->paymentTerms ?? 30;
            if ($terms < 0) {
                $terms = 30;
            }
            $invoice->paymentTerms = $terms;
            $invoice->dueDate = $date->modify('+'.$terms.' days');
            $invoice->currency = $deliveries[0]->currency ?: $company->currency;
            $invoice->exchangeRate = $deliveries[0]->exchangeRate;
            $invoice->notes = $this->cleanString($options['notes'] ?? null);

            $position = 0;
            foreach ($deliveries as $delivery) {
                foreach ($this->getRemainingLines($delivery, 'invoice') as $row) {
                    /** @var DocumentLine $line */
                    $line = $row['line'];
                    $newLine = new DocumentLine();
                    $newLine->product = $line->product;
                    $newLine->variant = $line->variant;
                    $newLine->lotNumber = $line->lotNumber;
                    $newLine->expiryDate = $line->expiryDate;
                    $newLine->sourceLine = $line;
                    $newLine->designation = $line->designation;
                    $newLine->description = $line->description;
                    $newLine->quantity = number_format($row['remaining'], 3, '.', '');
                    $newLine->unit = $line->unit;
                    $newLine->unitPrice = $line->unitPrice;
                    $newLine->discountPercent = $line->discountPercent;
                    $newLine->taxRate = $line->taxRate;
                    $newLine->position = $position++;
                    $newLine->calculate();
                    $invoice->addLine($newLine);
                }
            }
            if ($invoice->lines->isEmpty()) {
                throw new \DomainException('Aucune quantité facturable sur les bons de livraison sélectionnés.');
            }
            $invoice->recalculate();
            $depositOrders = [];
            foreach ($deliveries as $dl) {
                if ($dl->parent?->type === 'order') {
                    $depositOrders[$dl->parent->id] = $dl->parent;
                }
            }
            $this->applyDeposits($invoice, array_values($depositOrders));
            $this->em->persist($invoice);
            $this->em->flush();

            $affectedInvoices = [];
            $creditNumbers = [];
            foreach ($credits as $credit) {
                $creditNumbers[] = $credit->number;
                $parent = $credit->parent;
                if ($parent && $parent->type === 'invoice' && $parent->id !== $invoice->id) {
                    $affectedInvoices[$parent->id] = $parent;
                }
                $credit->imputedInvoice = $invoice;
                $credit->updatedAt = new \DateTimeImmutable();
            }
            if ($credits) {
                $this->em->flush();
                foreach ($affectedInvoices as $affectedInvoice) {
                    $this->invoices->refreshInvoiceStatus($affectedInvoice);
                }
                $this->em->flush();
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $deliveryNumbers = array_map(fn (CommercialDocument $d) => $d->number, $deliveries);
        $this->audit->log('convert', 'document', $invoice->id, sprintf('Facture %s générée depuis %d bon(s) de livraison : %s%s', $invoice->number, count($deliveries), implode(', ', $deliveryNumbers), $creditNumbers ? ' — avoirs imputés : '.implode(', ', $creditNumbers) : ''), [
            'deliveries' => $deliveryNumbers,
            'credit_notes' => $creditNumbers,
        ]);
        foreach ($deliveries as $delivery) {
            $this->audit->log('convert', 'document', $delivery->id, sprintf('Bon de livraison %s facturé sur la facture %s', $delivery->number, $invoice->number), [
                'source' => $delivery->number,
                'target' => $invoice->number,
            ]);
        }
        foreach ($credits as $credit) {
            $this->audit->log('update', 'document', $credit->id, sprintf('Avoir %s imputé sur la facture %s', $credit->number, $invoice->number), [
                'source' => $credit->number,
                'target' => $invoice->number,
            ]);
        }
        if ($credits) {
            $this->audit->log('update', 'document', $invoice->id, sprintf('Avoirs imputés sur la facture %s : %s', $invoice->number, implode(', ', $creditNumbers)), [
                'invoice' => $invoice->number,
                'credit_notes' => $creditNumbers,
            ]);
        }
        $this->webhooks->dispatchEvent($company, 'document.created', $this->documentPayload($invoice));

        return $invoice;
    }

    // ---------------------------------------------------------------------
    // Cycle de vie : devis
    // ---------------------------------------------------------------------

    public function markQuoteSent(CommercialDocument $doc, User $user): void
    {
        $this->assertTypeAndStatus($doc, 'quote', ['draft']);
        $this->approvals->guard($doc, 'send', $user);
        $doc->status = 'sent';
        $doc->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        $this->audit->log('update', 'document', $doc->id, sprintf('Devis %s envoyé au client', $doc->number));
        $this->webhooks->dispatchEvent($doc->company, 'document.updated', $this->documentPayload($doc));
    }

    public function acceptQuote(CommercialDocument $doc, User $user): void
    {
        $this->assertTypeAndStatus($doc, 'quote', ['draft', 'sent']);
        $doc->status = 'accepted';
        $doc->validatedAt = new \DateTimeImmutable();
        $doc->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        $this->audit->log('validate', 'document', $doc->id, sprintf('Devis %s accepté', $doc->number));
        $this->webhooks->dispatchEvent($doc->company, 'document.validated', $this->documentPayload($doc));
    }

    public function refuseQuote(CommercialDocument $doc, User $user): void
    {
        $this->assertTypeAndStatus($doc, 'quote', ['sent', 'accepted']);
        $doc->status = 'refused';
        $doc->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        $this->audit->log('update', 'document', $doc->id, sprintf('Devis %s refusé', $doc->number));
        $this->webhooks->dispatchEvent($doc->company, 'document.updated', $this->documentPayload($doc));
    }

    // ---------------------------------------------------------------------
    // Commandes clients
    // ---------------------------------------------------------------------

    /**
     * Confirme une commande client : contrôle les paramètres commerciaux et réserve le stock.
     *
     * @return list<string> avertissements non bloquants
     */
    public function confirmOrder(CommercialDocument $order, User $user, ?string $overrideReason = null): array
    {
        $this->assertTypeAndStatus($order, 'order', ['draft']);
        $this->approvals->guard($order, 'confirm', $user);
        $alerts = $this->controls->analyze($order);
        $overridable = array_values(array_filter($alerts, fn (array $a) => $a['level'] === 'danger' && $a['overridable']));
        $overrideReason = $overrideReason !== null ? trim($overrideReason) : null;
        if ($overridable) {
            if (!$overrideReason) {
                throw new \DomainException($overridable[0]['message'].' Renseignez une justification de dérogation.');
            }
            if (!$this->permissions->canOverrideControls($user)) {
                throw new \DomainException('Cette opération nécessite une dérogation de la direction.');
            }
        }
        $warnings = [];
        if ($order->warehouse) {
            foreach ($order->lines as $line) {
                if ($line->product && $line->product->isStockable()) {
                    $reserved = $this->stock->reserve($line->product, $order->warehouse, (float) $line->quantity, $line->variant);
                    $line->reservedQuantity = number_format($reserved, 3, '.', '');
                    if ($reserved + 0.0001 < (float) $line->quantity) {
                        $warnings[] = sprintf('Stock partiellement réservé pour « %s » (%.2f / %.2f).', $line->designation, $reserved, (float) $line->quantity);
                    }
                }
            }
        } else {
            foreach ($order->lines as $line) {
                if ($line->product && $line->product->isStockable()) {
                    $warnings[] = 'Aucun dépôt sélectionné : le stock n’a pas pu être réservé.';
                    break;
                }
            }
        }
        $order->status = 'confirmed';
        $order->validatedAt = new \DateTimeImmutable();
        $order->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        $this->audit->log('validate', 'document', $order->id, sprintf('Commande %s confirmée', $order->number), [
            'total' => $order->total,
            'override' => (bool) $overridable,
        ]);
        if ($overridable && $overrideReason) {
            $this->audit->log('override', 'document', $order->id, sprintf('Dérogation accordée sur %s : %s', $order->number, $overrideReason), [
                'alerts' => array_map(fn ($a) => $a['message'], $overridable),
                'reason' => $overrideReason,
            ]);
        }
        $this->webhooks->dispatchEvent($order->company, 'document.validated', $this->documentPayload($order));

        return $warnings;
    }

    public function validateDelivery(CommercialDocument $delivery, User $user): void
    {
        $this->assertTypeAndStatus($delivery, 'delivery', ['draft']);
        if (!$delivery->warehouse) {
            throw new \DomainException('Sélectionnez un dépôt de sortie avant de valider la livraison.');
        }
        // Kits : la ligne du kit sort les composants du stock.
        foreach ($delivery->lines as $line) {
            if ($line->product && !$line->product->isStockable() && $line->product->isKit()) {
                foreach ($line->product->components as $comp) {
                    $need = (float) $comp->quantity * (float) $line->quantity;
                    $av = $this->stock->getAvailable($comp->component, $delivery->warehouse);
                    if ($av + 0.0001 < $need) {
                        throw new \DomainException(sprintf('Stock insuffisant pour le composant « %s » du kit « %s » : %.2f disponible(s), %.2f nécessaire(s).', $comp->component->name, $line->product->name, max(0, $av), $need));
                    }
                }
            }
        }
        // Contrôle préalable de tous les stocks pour éviter une sortie partielle.
        foreach ($delivery->lines as $line) {
            if ($line->product && $line->product->isStockable()) {
                $release = $this->releaseForDeliveryLine($delivery, $line);
                $available = $this->stock->getAvailable($line->product, $delivery->warehouse, $line->variant) + $release;
                $negativeAllowed = $delivery->company?->allowNegativeStock === true && !$line->product->usesLots();
                if (!$negativeAllowed && $available + 0.0001 < (float) $line->quantity) {
                    throw new \DomainException(sprintf('Stock insuffisant pour « %s »%s : %.2f disponible(s), %.2f demandé(s).', $line->designation, $line->variant ? ' ('.$line->variant->getLabel().')' : '', max(0, $available), (float) $line->quantity));
                }
            }
        }
        foreach ($delivery->lines as $line) {
            if ($line->product && !$line->product->isStockable() && $line->product->isKit()) {
                foreach ($line->product->components as $comp) {
                    $this->stock->move($comp->component, $delivery->warehouse, -(float) $comp->quantity * (float) $line->quantity, 'delivery', $delivery->number, sprintf('Livraison kit %s — %s', $line->product->name, $delivery->thirdParty?->name), $user, $delivery->company, $comp->component->getValuationCost(), 'delivery', $delivery->id, 0.0);
                }
                continue;
            }
            if ($line->product && $line->product->isStockable()) {
                $release = $this->releaseForDeliveryLine($delivery, $line);
                $this->stock->move(
                    $line->product,
                    $delivery->warehouse,
                    -(float) $line->quantity,
                    'delivery',
                    $delivery->number,
                    'Livraison '.$delivery->thirdParty?->name,
                    $user,
                    $delivery->company,
                    $line->product->getValuationCost(),
                    'delivery',
                    $delivery->id,
                    $release,
                    $line->variant
                );
                if ($line->sourceLine && $release > 0) {
                    $line->sourceLine->reservedQuantity = number_format(max(0, (float) $line->sourceLine->reservedQuantity - $release), 3, '.', '');
                }
            }
        }
        $delivery->status = 'validated';
        $delivery->validatedAt = new \DateTimeImmutable();
        $delivery->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        if ($delivery->parent && $delivery->parent->type === 'order') {
            $this->refreshOrderStatus($delivery->parent);
        }
        $this->audit->log('validate', 'document', $delivery->id, sprintf('Bon de livraison %s validé — stock mis à jour', $delivery->number));
        $this->webhooks->dispatchEvent($delivery->company, 'document.validated', $this->documentPayload($delivery));
    }

    private function releaseForDeliveryLine(CommercialDocument $delivery, DocumentLine $line): float
    {
        if (!$line->sourceLine || !$delivery->parent) {
            return 0.0;
        }
        if ($line->sourceLine->document?->id !== $delivery->parent->id) {
            return 0.0;
        }

        return round(min((float) $line->sourceLine->reservedQuantity, (float) $line->quantity), 3);
    }

    public function refreshOrderStatus(CommercialDocument $order): void
    {
        if ($order->type !== 'order') {
            return;
        }
        $allDelivered = true;
        $anyDelivered = false;
        foreach ($order->lines as $line) {
            $delivered = $this->em->createQueryBuilder()
                ->select('COALESCE(SUM(l.quantity), 0)')
                ->from(DocumentLine::class, 'l')
                ->join('l.document', 'd')
                ->andWhere('l.sourceLine = :line')
                ->andWhere('d.type = :type')
                ->andWhere('d.status = :status')
                ->setParameter('line', $line)
                ->setParameter('type', 'delivery')
                ->setParameter('status', 'validated')
                ->getQuery()
                ->getSingleScalarResult();
            $delivered = (float) $delivered;
            if ($delivered > 0.0005) {
                $anyDelivered = true;
            }
            if ($delivered + 0.0005 < (float) $line->quantity) {
                $allDelivered = false;
            }
        }
        if ($allDelivered) {
            $order->status = 'delivered';
        } elseif ($anyDelivered) {
            $order->status = 'partially_delivered';
        } else {
            $order->status = 'confirmed';
        }
        $order->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
    }

    public function validateInvoice(CommercialDocument $invoice, User $user): void
    {
        $this->assertTypeAndStatus($invoice, 'invoice', ['draft']);
        $this->approvals->guard($invoice, 'validate', $user);
        if (!$invoice->dueDate) {
            $terms = $invoice->paymentTerms ?? $invoice->thirdParty?->paymentTerms ?? 30;
            $invoice->dueDate = $invoice->issueDate->modify('+'.$terms.' days');
        }
        $planned = $this->invoices->generateInstallments($invoice);
        $invoice->status = 'validated';
        $invoice->validatedAt = new \DateTimeImmutable();
        $invoice->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        // Les acomptes encaissés sur les BL rattachés deviennent des règlements de la facture.
        $transferred = $this->invoices->transferDeliveryAllocations($invoice);
        $this->invoices->refreshInvoiceStatus($invoice);
        $this->em->flush();
        $companyDecimals = AmountService::decimalsFor($invoice->company);
        $this->audit->log('validate', 'document', $invoice->id, sprintf('Facture %s validée (%s %s)', $invoice->number, number_format((float) $invoice->total, $companyDecimals, ',', "\u{202F}"), $invoice->currency), [
            'transferred_from_deliveries' => $transferred,
            'installments' => $planned,
        ]);
        if ($transferred > AmountService::tolerance($invoice->company)) {
            $this->audit->log('payment', 'payment', null, sprintf('Acomptes sur bons de livraison transférés vers la facture %s : %s %s', $invoice->number, number_format($transferred, $companyDecimals, ',', "\u{202F}"), $invoice->currency), [
                'invoice' => $invoice->number,
                'transferred' => $transferred,
            ]);
        }
        $this->webhooks->dispatchEvent($invoice->company, 'document.validated', $this->documentPayload($invoice));
    }

    public function validateCreditNote(CommercialDocument $credit, User $user, bool $restock = true): void
    {
        $this->assertTypeAndStatus($credit, 'credit_note', ['draft']);
        $this->approvals->guard($credit, 'validate', $user);
        // Un avoir issu d'un bon de retour validé : le stock a déjà été traité par le retour (pas de double remise en stock).
        if ($restock && $this->em->getRepository(\App\Entity\ReturnNote::class)->findOneBy(['creditNote' => $credit, 'status' => 'validated'])) {
            $restock = false;
        }
        if ($restock && $credit->warehouse) {
            foreach ($credit->lines as $line) {
                if ($line->product && $line->product->isStockable()) {
                    $this->stock->move(
                        $line->product,
                        $credit->warehouse,
                        (float) $line->quantity,
                        'return',
                        $credit->number,
                        'Retour client '.$credit->thirdParty?->name,
                        $user,
                        $credit->company,
                        $line->product->getValuationCost(),
                        'credit_note',
                        $credit->id,
                        0.0,
                        $line->variant,
                        $line->product->usesLots() ? ($line->lotNumber ?: null) : null,
                        $line->expiryDate
                    );
                }
            }
        }
        $credit->status = 'validated';
        $credit->validatedAt = new \DateTimeImmutable();
        $credit->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        $invoicesToRefresh = [];
        if ($credit->imputedInvoice && $credit->imputedInvoice->type === 'invoice') {
            $invoicesToRefresh[$credit->imputedInvoice->id] = $credit->imputedInvoice;
        }
        if ($credit->parent && $credit->parent->type === 'invoice') {
            $invoicesToRefresh[$credit->parent->id] = $credit->parent;
        }
        foreach ($invoicesToRefresh as $invoiceToRefresh) {
            $this->invoices->refreshInvoiceStatus($invoiceToRefresh);
        }
        if ($invoicesToRefresh) {
            $this->em->flush();
        }
        $this->audit->log('validate', 'document', $credit->id, sprintf('Avoir %s validé%s', $credit->number, $restock ? ' — retour en stock' : ''));
        $this->webhooks->dispatchEvent($credit->company, 'document.validated', $this->documentPayload($credit));
    }

    public function validateReceipt(CommercialDocument $receipt, User $user): void
    {
        $this->assertTypeAndStatus($receipt, 'receipt', ['draft']);
        if (!$receipt->warehouse) {
            throw new \DomainException('Sélectionnez un dépôt de destination avant de valider la réception.');
        }
        $rejected = [];
        foreach ($receipt->lines as $line) {
            if ($line->qcStatus === 'rejected') {
                $rejected[] = $line->designation.' × '.$line->quantity.($line->qcNote ? ' ('.$line->qcNote.')' : '');
                continue;
            }
            if ($line->product && $line->product->isStockable()) {
                $this->stock->move(
                    $line->product,
                    $receipt->warehouse,
                    (float) $line->quantity,
                    'receipt',
                    $receipt->number,
                    'Réception '.$receipt->thirdParty?->name,
                    $user,
                    $receipt->company,
                    (float) $line->unitPrice,
                    'receipt',
                    $receipt->id,
                    0.0,
                    $line->variant,
                    $line->product->usesLots() ? ($line->lotNumber ?: null) : null,
                    $line->expiryDate
                );
                if ($line->qcStatus === 'quarantine') {
                    $lot = null;
                    if ($line->product->usesLots()) {
                        $lot = $this->em->getRepository(\App\Entity\StockLot::class)->findOneBy(['product' => $line->product, 'warehouse' => $receipt->warehouse, 'lotNumber' => (string) $line->lotNumber]);
                    }
                    $this->holds->place($line->product, $line->variant, $receipt->warehouse, $lot, (float) $line->quantity, 'quarantine', 'Contrôle qualité réception '.$receipt->number.($line->qcNote ? ' : '.$line->qcNote : ''), $user);
                }
            }
        }
        $receipt->status = 'validated';
        $receipt->validatedAt = new \DateTimeImmutable();
        $receipt->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        if ($receipt->parent && $receipt->parent->type === 'purchase_order') {
            $this->refreshPurchaseOrderStatus($receipt->parent);
        }
        $auditNote = '';
        if ($receipt->parent) {
            $ordered = (float) $receipt->parent->total;
            if ($ordered > 0) {
                $auditNote = '';
            }
        }
        $this->audit->log('validate', 'document', $receipt->id, sprintf('Bon de réception %s validé — entrée en stock%s', $receipt->number, $rejected ? ' ; refusé : '.implode(' ; ', $rejected) : ''), ['rejected' => $rejected]);
        $this->webhooks->dispatchEvent($receipt->company, 'document.validated', $this->documentPayload($receipt));
    }

    public function refreshPurchaseOrderStatus(CommercialDocument $order): void
    {
        if ($order->type !== 'purchase_order') {
            return;
        }
        $allReceived = true;
        $anyReceived = false;
        foreach ($order->lines as $line) {
            $received = (float) $this->em->createQueryBuilder()
                ->select('COALESCE(SUM(l.quantity), 0)')
                ->from(DocumentLine::class, 'l')
                ->join('l.document', 'd')
                ->andWhere('l.sourceLine = :line')
                ->andWhere('d.type = :type')
                ->andWhere('d.status = :status')
                ->setParameter('line', $line)
                ->setParameter('type', 'receipt')
                ->setParameter('status', 'validated')
                ->getQuery()
                ->getSingleScalarResult();
            if ($received > 0.0005) {
                $anyReceived = true;
            }
            if ($received + 0.0005 < (float) $line->quantity) {
                $allReceived = false;
            }
        }
        $order->status = $allReceived ? 'received' : ($anyReceived ? 'partially_received' : 'confirmed');
        $order->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
    }

    public function confirmPurchaseOrder(CommercialDocument $order, User $user): void
    {
        $this->assertTypeAndStatus($order, 'purchase_order', ['draft']);
        $this->approvals->guard($order, 'confirm', $user);
        $order->status = 'confirmed';
        $order->validatedAt = new \DateTimeImmutable();
        $order->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        $planned = $this->invoices->generateInstallments($order);
        $this->em->flush();
        $this->audit->log('validate', 'document', $order->id, sprintf('Commande fournisseur %s confirmée', $order->number), ['installments' => $planned]);
        $this->webhooks->dispatchEvent($order->company, 'document.validated', $this->documentPayload($order));
    }

    /**
     * Solde le reliquat d'une commande partiellement livrée (client) ou reçue (fournisseur) : les quantités restantes
     * sont abandonnées, les réservations correspondantes sont libérées et la commande passe à « livrée » / « reçue ».
     */
    public function closeRemainder(CommercialDocument $order, User $user, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \DomainException('Un motif est obligatoire pour solder le reliquat.');
        }
        $partial = ['order' => 'partially_delivered', 'purchase_order' => 'partially_received'][$order->type] ?? null;
        if ($partial === null || $order->status !== $partial) {
            throw new \DomainException('Seule une commande partiellement livrée ou reçue peut être soldée.');
        }
        if ($this->hasDraftChildren($order)) {
            throw new \DomainException('Validez ou annulez d’abord les bons en brouillon liés à cette commande.');
        }
        $released = 0.0;
        if ($order->type === 'order' && $order->warehouse) {
            foreach ($order->lines as $line) {
                if ($line->product && $line->product->isStockable() && (float) $line->reservedQuantity > 0.0005) {
                    $this->stock->releaseReservation($line->product, $order->warehouse, (float) $line->reservedQuantity, $line->variant);
                    $released += (float) $line->reservedQuantity;
                    $line->reservedQuantity = '0.000';
                }
            }
        }
        $order->status = $order->type === 'order' ? 'delivered' : 'received';
        $order->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        $this->audit->log('update', 'document', $order->id, sprintf('Reliquat de %s %s soldé — %s', $order->getTypeLabel(), $order->number, $reason), ['released_reservation' => $released]);
    }

    private function hasDraftChildren(CommercialDocument $doc): bool
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(d.id)')->from(CommercialDocument::class, 'd')
            ->andWhere('d.parent = :p')->andWhere("d.status = 'draft'")->setParameter('p', $doc)->getQuery()->getSingleScalarResult() > 0;
    }

    public function cancelDocument(CommercialDocument $doc, User $user, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \DomainException('Un motif d’annulation est obligatoire.');
        }
        if ($doc->isCancelled()) {
            throw new \DomainException('Ce document est déjà annulé.');
        }
        $canCancelDirectly = $doc->isDraft()
            || ($doc->type === 'quote' && in_array($doc->status, ['sent', 'accepted', 'refused'], true))
            || ($doc->type === 'order' && $doc->status === 'confirmed')
            || ($doc->type === 'purchase_order' && $doc->status === 'confirmed');
        if (!$canCancelDirectly) {
            throw new \DomainException(match ($doc->type) {
                'invoice' => 'Une facture validée ne peut pas être annulée : créez un avoir.',
                'delivery' => 'Un bon de livraison validé ne peut pas être annulé.',
                'receipt' => 'Un bon de réception validé ne peut pas être annulé.',
                'credit_note' => 'Un avoir validé ne peut pas être annulé.',
                default => 'Ce document ne peut plus être annulé.',
            });
        }
        if ($this->hasActiveChildren($doc)) {
            throw new \DomainException('Annulez d’abord les documents liés actifs avant d’annuler cette pièce.');
        }
        $this->approvals->guard($doc, 'cancel', $user, $reason);
        if ($doc->type === 'order' && $doc->status === 'confirmed' && $doc->warehouse) {
            foreach ($doc->lines as $line) {
                if ($line->product && $line->product->isStockable() && (float) $line->reservedQuantity > 0) {
                    $this->stock->releaseReservation($line->product, $doc->warehouse, (float) $line->reservedQuantity, $line->variant);
                    $line->reservedQuantity = '0.000';
                }
            }
        }
        $restoredCredits = [];
        if ($doc->type === 'invoice' && $doc->isDraft()) {
            /** @var list<CommercialDocument> $imputedCredits */
            $imputedCredits = $this->em->createQueryBuilder()
                ->select('c', 'p')
                ->from(CommercialDocument::class, 'c')
                ->leftJoin('c.parent', 'p')
                ->andWhere('c.imputedInvoice = :doc')
                ->setParameter('doc', $doc)
                ->getQuery()
                ->getResult();
            foreach ($imputedCredits as $credit) {
                $parent = $credit->parent;
                if ($parent && $parent->id === $doc->id) {
                    continue;
                }
                $credit->imputedInvoice = $parent;
                $credit->updatedAt = new \DateTimeImmutable();
                $restoredCredits[] = $credit;
            }
        }
        $doc->status = 'cancelled';
        $doc->cancelReason = $reason;
        $doc->cancelledAt = new \DateTimeImmutable();
        $doc->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        foreach ($restoredCredits as $credit) {
            if ($credit->imputedInvoice && $credit->imputedInvoice->type === 'invoice') {
                $this->invoices->refreshInvoiceStatus($credit->imputedInvoice);
            }
        }
        if ($restoredCredits) {
            $this->em->flush();
        }
        $this->audit->log('cancel', 'document', $doc->id, sprintf('%s %s annulé — %s', $doc->getTypeLabel(), $doc->number, $reason));
        foreach ($restoredCredits as $credit) {
            $this->audit->log('update', 'document', $credit->id, sprintf('Avoir %s restauré sur la facture d’origine%s après annulation du brouillon %s', $credit->number, $credit->imputedInvoice ? ' '.$credit->imputedInvoice->number : '', $doc->number), [
                'invoice' => $credit->imputedInvoice?->number,
                'cancelled_draft' => $doc->number,
            ]);
        }
        $this->webhooks->dispatchEvent($doc->company, 'document.cancelled', $this->documentPayload($doc));
    }

    /** @return array<string, mixed> */
    private function documentPayload(CommercialDocument $doc): array
    {
        $decimals = AmountService::decimalsFor($doc->company);
        $lines = [];
        foreach ($doc->lines as $line) {
            $lines[] = [
                'id' => $line->id,
                'product_id' => $line->product?->id,
                'variant_id' => $line->variant?->id,
                'designation' => $line->designation,
                'quantity' => $line->quantity,
                'unit_price' => $line->unitPrice,
                'discount_percent' => $line->discountPercent,
                'tax_rate' => $line->taxRate,
                'lot_number' => $line->lotNumber,
                'expiry_date' => $line->expiryDate?->format('Y-m-d'),
            ];
        }

        return [
            'id' => $doc->id,
            'type' => $doc->type,
            'number' => $doc->number,
            'status' => $doc->status,
            'reference' => $doc->reference,
            'issue_date' => $doc->issueDate?->format('Y-m-d'),
            'due_date' => $doc->dueDate?->format('Y-m-d'),
            'currency' => $doc->currency,
            'subtotal' => number_format((float) $doc->subtotal, $decimals, '.', ''),
            'discount_total' => number_format((float) $doc->discountTotal, $decimals, '.', ''),
            'tax_total' => number_format((float) $doc->taxTotal, $decimals, '.', ''),
            'total' => number_format((float) $doc->total, $decimals, '.', ''),
            'third_party' => $doc->thirdParty ? ['id' => $doc->thirdParty->id, 'code' => $doc->thirdParty->code, 'name' => $doc->thirdParty->name] : null,
            'lines' => $lines,
        ];
    }

    private function assertTypeAndStatus(CommercialDocument $doc, string $type, array $statuses): void
    {
        if ($doc->type !== $type) {
            throw new \DomainException('Type de document inattendu.');
        }
        if (!in_array($doc->status, $statuses, true)) {
            throw new \DomainException('Cette action n’est pas autorisée pour le statut actuel du document.');
        }
    }

    private function findCompanyUser(Company $company, mixed $id): ?User
    {
        if (!$id) {
            return null;
        }
        $user = $this->em->getRepository(User::class)->find((int) $id);
        if ($user && $user->company?->id === $company->id && $user->active) {
            return $user;
        }

        return null;
    }

    private function findWarehouse(Company $company, mixed $id): ?Warehouse
    {
        if ($id) {
            $warehouse = $this->em->getRepository(Warehouse::class)->find((int) $id);
            if ($warehouse && $warehouse->company?->id === $company->id) {
                return $warehouse;
            }
        }

        return $this->em->getRepository(Warehouse::class)->findOneBy(['company' => $company, 'active' => true], ['id' => 'ASC']);
    }

    private function parseDate(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        try {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));
            if ($date instanceof \DateTimeImmutable) {
                return $date;
            }

            return new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function cleanString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
