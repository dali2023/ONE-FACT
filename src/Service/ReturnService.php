<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\CommercialDocument;
use App\Entity\DocumentLine;
use App\Entity\ReturnNote;
use App\Entity\ReturnNoteLine;
use App\Entity\StockLot;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Warehouse;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Retours : bon de retour client (livraison / facture d'origine) ou fournisseur (réception d'origine).
 *
 * Effets à la validation :
 *  - client  : remise en stock (dépôt), quarantaine (dépôt dédié) ou rebut (aucun retour en stock) ;
 *  - fournisseur : sortie de stock du dépôt (lot précis si suivi par lot).
 * Les quantités retournables sont plafonnées à celles du document d'origine, déduction faite des retours déjà saisis.
 */
class ReturnService
{
    public const SOURCE_TYPES = ['customer' => ['delivery', 'invoice'], 'supplier' => ['receipt']];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StockService $stock,
        private readonly NumberGenerator $numbers,
        private readonly AuditService $audit,
        private readonly PermissionService $permissions,
    ) {
    }

    /** @return list<CommercialDocument> documents pouvant servir d'origine à un retour */
    public function eligibleSources(Company $company, string $kind): array
    {
        return $this->em->createQueryBuilder()->select('d')->from(CommercialDocument::class, 'd')
            ->andWhere('d.company = :c')->andWhere('d.type IN (:types)')->andWhere('d.status NOT IN (:bad)')
            ->setParameter('c', $company)->setParameter('types', self::SOURCE_TYPES[$kind] ?? [])->setParameter('bad', ['draft', 'cancelled', 'refused', 'expired'])
            ->orderBy('d.id', 'DESC')->setMaxResults(200)->getQuery()->getResult();
    }

    /** Quantité déjà reprise sur une ligne d'origine (retours brouillon ou validés). */
    public function alreadyReturned(DocumentLine $line, ?ReturnNote $except = null): float
    {
        // Les lignes du BL, de la facture et de la commande d'origine désignent les mêmes marchandises : on cumule les
        // retours de toute la chaîne (sinon un même article pourrait être repris une fois via le BL puis via la facture).
        $root = $this->rootLine($line);
        $qb = $this->em->createQueryBuilder()->select('l')->from(ReturnNoteLine::class, 'l')
            ->join('l.returnNote', 'r')->andWhere('l.sourceLine IS NOT NULL')->andWhere('l.product = :product')->andWhere('r.status != :cancelled')
            ->setParameter('product', $line->product)->setParameter('cancelled', 'cancelled');
        if ($except?->id) {
            $qb->andWhere('r.id != :me')->setParameter('me', $except->id);
        }
        $sum = 0.0;
        foreach ($qb->getQuery()->getResult() as $rl) {
            if ($rl->sourceLine === $line || $this->rootLine($rl->sourceLine) === $root) {
                $sum += (float) $rl->quantity;
            }
        }

        return $sum;
    }

    private function rootLine(DocumentLine $line): DocumentLine
    {
        for ($i = 0; $i < 10 && $line->sourceLine !== null; ++$i) {
            $line = $line->sourceLine;
        }

        return $line;
    }

    /** @return list<array{line: DocumentLine, remaining: float}> */
    public function returnableLines(CommercialDocument $source): array
    {
        $rows = [];
        foreach ($source->lines as $line) {
            if (!$line->product || !$line->product->isStockable()) {
                continue;
            }
            $remaining = round((float) $line->quantity - $this->alreadyReturned($line), 3);
            if ($remaining > 0.0005) {
                $rows[] = ['line' => $line, 'remaining' => $remaining];
            }
        }

        return $rows;
    }

    /**
     * @param list<array{source_line_id?: int, product_id?: int, variant_id?: ?int, quantity: float, reason: string, condition: string, destination: string, lot?: ?string, expiry?: ?string}> $lines
     */
    public function create(Company $company, User $user, string $kind, Warehouse $warehouse, ?Warehouse $quarantine, ?CommercialDocument $source, array $lines, ?string $note): ReturnNote
    {
        if (!isset(ReturnNote::KINDS[$kind])) {
            throw new \DomainException('Type de retour invalide.');
        }
        if ($source && ($source->company?->id !== $company->id || !in_array($source->type, self::SOURCE_TYPES[$kind], true))) {
            throw new \DomainException('Document d’origine incompatible avec ce type de retour.');
        }
        $ret = new ReturnNote();
        $ret->company = $company;
        $ret->reference = $this->numbers->generate($company, 'return_note');
        $ret->kind = $kind;
        $ret->warehouse = $warehouse;
        $ret->quarantineWarehouse = $quarantine;
        $ret->sourceDocument = $source;
        $ret->thirdParty = $source?->thirdParty;
        $ret->note = $note ? mb_substr($note, 0, 255) : null;
        $ret->createdBy = $user;

        $perSource = [];
        foreach ($lines as $row) {
            $qty = (float) $row['quantity'];
            if ($qty <= 0.0005) {
                continue;
            }
            $l = new ReturnNoteLine();
            $l->returnNote = $ret;
            $sl = null;
            if (!empty($row['source_line_id'])) {
                $sl = $this->em->getRepository(DocumentLine::class)->find((int) $row['source_line_id']);
                if (!$sl || !$source || $sl->document?->id !== $source->id) {
                    throw new \DomainException('Ligne d’origine invalide.');
                }
                $perSource[$sl->id] = ($perSource[$sl->id] ?? 0.0) + $qty;
                $max = round((float) $sl->quantity - $this->alreadyReturned($sl), 3);
                if ($perSource[$sl->id] > $max + 0.0005) {
                    throw new \DomainException(sprintf('« %s » : quantité retournée (%s) supérieure au reliquat retournable (%s).', $sl->designation, $this->fmt($perSource[$sl->id]), $this->fmt($max)));
                }
                $l->sourceLine = $sl;
                $l->product = $sl->product;
                $l->variant = $sl->variant;
                $l->unitPrice = $this->netUnitPrice($sl);
                $l->taxRate = $sl->taxRate;
                $l->lotNumber = $sl->lotNumber;
                $l->expiryDate = $sl->expiryDate;
            } else {
                $product = $this->em->getRepository(\App\Entity\Product::class)->find((int) ($row['product_id'] ?? 0));
                if (!$product || $product->company?->id !== $company->id) {
                    throw new \DomainException('Article invalide.');
                }
                $l->product = $product;
                if (!empty($row['variant_id'])) {
                    $v = $this->em->getRepository(\App\Entity\ProductVariant::class)->find((int) $row['variant_id']);
                    if (!$v || $v->product?->id !== $product->id) {
                        throw new \DomainException('Variante invalide.');
                    }
                    $l->variant = $v;
                }
                $l->unitPrice = number_format($kind === 'customer' ? ($l->variant ? $l->variant->getSalePriceFor($product) : (float) $product->salePrice) : (float) $product->getValuationCost(), 3, '.', '');
                $l->taxRate = (string) $product->taxRate;
            }
            if (!$l->product?->isStockable()) {
                throw new \DomainException('Seuls les articles stockables peuvent faire l’objet d’un retour.');
            }
            $l->quantity = number_format($qty, 3, '.', '');
            $l->reason = isset(ReturnNoteLine::REASONS[$row['reason'] ?? '']) ? $row['reason'] : 'other';
            $l->condition = isset(ReturnNoteLine::CONDITIONS[$row['condition'] ?? '']) ? $row['condition'] : 'good';
            $l->destination = $kind === 'supplier' ? 'restock' : (isset(ReturnNoteLine::DESTINATIONS[$row['destination'] ?? '']) ? $row['destination'] : 'restock');
            if (!empty($row['lot'])) {
                $l->lotNumber = mb_substr(trim((string) $row['lot']), 0, 60);
            }
            if (!empty($row['expiry'])) {
                $l->expiryDate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $row['expiry']) ?: $l->expiryDate;
            }
            if ($kind === 'customer' && $l->destination === 'quarantine' && !$quarantine) {
                throw new \DomainException('Choisissez un dépôt de quarantaine pour les lignes mises en quarantaine.');
            }
            $ret->lines->add($l);
        }
        if ($ret->lines->isEmpty()) {
            throw new \DomainException('Saisissez au moins une quantité à retourner.');
        }
        $this->em->persist($ret);
        $this->em->flush();
        $this->audit->log('create', 'return_note', $ret->id, sprintf('%s %s créé (%d ligne(s))', $ret->getKindLabel(), $ret->reference, $ret->lines->count()), ['source' => $source?->number]);

        return $ret;
    }

    public function validate(ReturnNote $ret, User $user, bool $createCreditNote = false): void
    {
        if ($ret->status !== 'draft') {
            throw new \DomainException('Seul un retour en brouillon peut être validé.');
        }
        // Séparation des tâches : validation par un autre utilisateur, sauf direction / administrateur.
        if ($ret->createdBy?->id === $user->id && !$this->permissions->canOverrideControls($user)) {
            throw new \DomainException('Séparation des tâches : un autre utilisateur (ou la direction) doit valider ce retour.');
        }
        $company = $ret->company;
        $this->em->wrapInTransaction(function () use ($ret, $user, $company): void {
            foreach ($ret->lines as $l) {
                $qty = (float) $l->quantity;
                $reason = sprintf('%s — %s (%s)', $ret->reference, ReturnNoteLine::REASONS[$l->reason] ?? $l->reason, ReturnNoteLine::CONDITIONS[$l->condition] ?? $l->condition);
                if ($ret->kind === 'supplier') {
                    $lot = $this->findLot($l, $ret->warehouse);
                    $this->stock->move($l->product, $ret->warehouse, -$qty, 'return_supplier', $ret->reference, $reason, $user, $company, null, 'return_note', $ret->id, 0.0, $l->variant, null, null, $lot);
                    continue;
                }
                if ($l->destination === 'scrap') {
                    continue; // jamais réintégré : perte tracée dans l'audit et sur le bon
                }
                $warehouse = $l->destination === 'quarantine' ? $ret->quarantineWarehouse : $ret->warehouse;
                if ($l->product->usesLots() && !$l->lotNumber) {
                    throw new \DomainException(sprintf('« %s » est suivi par lot : indiquez le numéro de lot du retour.', $l->product->name));
                }
                $this->stock->move($l->product, $warehouse, $qty, 'return', $ret->reference, $reason, $user, $company, null, 'return_note', $ret->id, 0.0, $l->variant, $l->lotNumber, $l->expiryDate);
            }
            $ret->status = 'validated';
            $ret->validatedBy = $user;
            $ret->validatedAt = new \DateTimeImmutable();
            $this->em->flush();
        });
        if ($createCreditNote && $ret->kind === 'customer') {
            $this->createCreditNote($ret, $user);
        }
        $this->audit->log('update', 'return_note', $ret->id, sprintf('%s %s validé', $ret->getKindLabel(), $ret->reference), [
            'lines' => $ret->lines->count(),
            'scrapped' => array_sum(array_map(fn (ReturnNoteLine $l) => $l->destination === 'scrap' && $ret->kind === 'customer' ? (float) $l->quantity : 0.0, $ret->lines->toArray())),
            'credit_note' => $ret->creditNote?->number,
        ]);
    }

    public function cancel(ReturnNote $ret, User $user): void
    {
        if ($ret->status !== 'draft') {
            throw new \DomainException('Un retour validé ne peut plus être annulé (créez un mouvement correctif).');
        }
        $ret->status = 'cancelled';
        $this->em->flush();
        $this->audit->log('update', 'return_note', $ret->id, sprintf('%s %s annulé', $ret->getKindLabel(), $ret->reference));
    }

    /** Génère un avoir brouillon pour les quantités retournées (retour client). */
    public function createCreditNote(ReturnNote $ret, User $user): CommercialDocument
    {
        if ($ret->kind !== 'customer' || !$ret->thirdParty) {
            throw new \DomainException('Un avoir ne peut être généré que pour un retour client rattaché à un client.');
        }
        if ($ret->creditNote) {
            throw new \DomainException('Un avoir a déjà été généré pour ce retour.');
        }
        if ($ret->status !== 'validated') {
            throw new \DomainException('Validez d’abord le retour.');
        }
        $company = $ret->company;
        $date = new \DateTimeImmutable('today');
        $credit = new CommercialDocument();
        $credit->company = $company;
        $credit->type = 'credit_note';
        $credit->number = $this->numbers->generate($company, 'credit_note', $date);
        $credit->status = 'draft';
        $credit->thirdParty = $ret->thirdParty;
        $credit->warehouse = $ret->warehouse;
        $credit->owner = $user;
        $credit->createdBy = $user;
        $credit->issueDate = $date;
        $credit->currency = $ret->sourceDocument?->currency ?: $company->currency;
        $credit->reference = $ret->reference;
        $credit->notes = sprintf('Avoir suite au retour %s', $ret->reference);
        if ($ret->sourceDocument) {
            $credit->parent = $ret->sourceDocument;
            if ($ret->sourceDocument->type === 'invoice') {
                $credit->imputedInvoice = $ret->sourceDocument;
            }
        }
        $pos = 0;
        foreach ($ret->lines as $l) {
            $dl = new DocumentLine();
            $dl->product = $l->product;
            $dl->variant = $l->variant;
            $dl->designation = $l->getLabel().' — retour';
            $dl->quantity = $l->quantity;
            $dl->unit = $l->product->unit ?? 'u';
            $dl->unitPrice = $l->unitPrice;
            $dl->taxRate = $l->taxRate;
            // Rattachement à la ligne facturée pour plafonner les avoirs.
            if ($l->sourceLine && $ret->sourceDocument?->type === 'invoice') {
                $dl->sourceLine = $l->sourceLine;
            }
            $dl->position = $pos++;
            $dl->calculate();
            $credit->addLine($dl);
        }
        $credit->recalculate();
        $this->em->persist($credit);
        $ret->creditNote = $credit;
        $this->em->flush();
        $this->audit->log('create', 'document', $credit->id, sprintf('Avoir %s généré depuis le retour %s', $credit->number, $ret->reference));

        return $credit;
    }

    private function findLot(ReturnNoteLine $l, Warehouse $warehouse): ?StockLot
    {
        if (!$l->product->usesLots()) {
            return null;
        }
        if (!$l->lotNumber) {
            throw new \DomainException(sprintf('« %s » est suivi par lot : indiquez le lot à retourner.', $l->product->name));
        }
        $lot = $this->em->getRepository(StockLot::class)->findOneBy(['product' => $l->product, 'variant' => $l->variant, 'warehouse' => $warehouse, 'lotNumber' => $l->lotNumber]);
        if (!$lot) {
            throw new \DomainException(sprintf('Lot « %s » introuvable dans le dépôt « %s ».', $l->lotNumber, $warehouse->name));
        }

        return $lot;
    }

    /** Prix net unitaire (après remise de ligne) pour valoriser le retour / l'avoir. */
    private function netUnitPrice(DocumentLine $line): string
    {
        $net = (float) $line->unitPrice * (1 - (float) $line->discountPercent / 100);

        return number_format($net, 3, '.', '');
    }

    private function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, ',', ''), '0'), ',');
    }
}
