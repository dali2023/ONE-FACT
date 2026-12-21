<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\CommercialDocument;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\PurchaseRequest;
use App\Entity\PurchaseRequestLine;
use App\Entity\StockLevel;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Warehouse;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Demandes d'achat et réapprovisionnement.
 *
 * Proposition de réappro : pour chaque article stockable dont la position (disponible + commandes fournisseurs
 * ouvertes + demandes d'achat en cours) passe sous le seuil minimum, quantité suggérée = stock cible − position,
 * arrondie au multiple de commande. Les propositions sont regroupées par fournisseur et transformables en
 * demande d'achat, puis en commandes fournisseurs (une par fournisseur).
 */
class PurchaseRequestService
{
    private const TRANSITIONS = [
        'draft' => ['submitted', 'cancelled'],
        'submitted' => ['approved', 'rejected', 'draft', 'cancelled'],
        'approved' => ['cancelled'],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NumberGenerator $numbers,
        private readonly AuditService $audit,
        private readonly PermissionService $permissions,
        private readonly DocumentService $documents,
        private readonly NotificationService $notifications,
    ) {
    }

    /**
     * @return list<array{product: Product, supplier: ?ThirdParty, available: float, incoming: float, position: float, min: float, target: float, suggested: float, cost: float, leadTime: int, multiple: float}>
     */
    public function proposals(Company $company): array
    {
        $products = $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']);
        $available = [];
        foreach ($this->em->getRepository(StockLevel::class)->findBy([]) as $level) {
            if ($level->product?->company?->id !== $company->id) {
                continue;
            }
            $available[$level->product->id] = ($available[$level->product->id] ?? 0.0) + $level->getAvailable();
        }
        $incoming = $this->incomingByProduct($company);
        $suppliers = [];
        $rows = [];
        foreach ($products as $p) {
            if (!$p->isStockable()) {
                continue;
            }
            $min = (float) $p->minStock;
            $max = (float) $p->maxStock;
            if ($min <= 0 && $max <= 0) {
                continue;
            }
            $avail = round($available[$p->id] ?? 0.0, 3);
            $inc = round($incoming[$p->id] ?? 0.0, 3);
            $position = round($avail + $inc, 3);
            if ($position > $min + 0.0005) {
                continue;
            }
            $target = $max > 0 ? $max : $min * 2;
            $multiple = (float) $p->orderMultiple;
            $suggested = max(0.0, $target - $position);
            if ($multiple > 0) {
                $suggested = max($multiple, ceil($suggested / $multiple - 1e-9) * $multiple);
            }
            $suggested = round($suggested, 3);
            if ($suggested <= 0.0005) {
                continue;
            }
            $supplier = null;
            if ($p->supplierId) {
                $supplier = $suppliers[$p->supplierId] ??= $this->em->getRepository(ThirdParty::class)->find($p->supplierId);
                if ($supplier && $supplier->company?->id !== $company->id) {
                    $supplier = null;
                }
            }
            $rows[] = [
                'product' => $p, 'supplier' => $supplier, 'available' => $avail, 'incoming' => $inc, 'position' => $position,
                'min' => $min, 'target' => $target, 'suggested' => $suggested, 'cost' => (float) $p->purchaseCost,
                'leadTime' => $p->leadTimeDays, 'multiple' => $multiple,
            ];
        }
        usort($rows, fn (array $a, array $b) => [$a['supplier']?->name ?? '~', $a['product']->name] <=> [$b['supplier']?->name ?? '~', $b['product']->name]);

        return $rows;
    }

    /** Quantités attendues : reliquat des commandes fournisseurs ouvertes + demandes d'achat soumises / approuvées. @return array<int, float> */
    public function incomingByProduct(Company $company): array
    {
        $out = [];
        $orders = $this->em->getRepository(CommercialDocument::class)->findBy(['company' => $company, 'type' => 'purchase_order']);
        foreach ($orders as $order) {
            if (!in_array($order->status, ['draft', 'confirmed', 'partially_received'], true)) {
                continue;
            }
            foreach ($order->lines as $line) {
                if ($line->product) {
                    $out[$line->product->id] = ($out[$line->product->id] ?? 0.0) + $this->documents->getRemainingQuantity($line, 'receipt');
                }
            }
        }
        $requests = $this->em->getRepository(PurchaseRequest::class)->findBy(['company' => $company]);
        foreach ($requests as $r) {
            if (!in_array($r->status, ['submitted', 'approved'], true)) {
                continue;
            }
            foreach ($r->lines as $l) {
                if (!$l->purchaseOrder) {
                    $out[$l->product->id] = ($out[$l->product->id] ?? 0.0) + (float) $l->quantity;
                }
            }
        }

        return $out;
    }

    /**
     * @param list<array{product_id: int, variant_id?: ?int, quantity: float, supplier_id?: ?int, cost?: ?float, note?: ?string}> $lines
     */
    public function create(Company $company, User $user, array $lines, ?Warehouse $warehouse, ?\DateTimeImmutable $neededBy, ?string $reason, string $source = 'manual'): PurchaseRequest
    {
        $req = new PurchaseRequest();
        $req->company = $company;
        $req->reference = $this->numbers->generate($company, 'purchase_request');
        $req->source = isset(PurchaseRequest::SOURCES[$source]) ? $source : 'manual';
        $req->warehouse = $warehouse;
        $req->neededBy = $neededBy;
        $req->reason = $reason ? mb_substr($reason, 0, 255) : null;
        $req->requestedBy = $user;
        $seen = [];
        foreach ($lines as $row) {
            $qty = (float) $row['quantity'];
            if ($qty <= 0.0005) {
                continue;
            }
            $product = $this->em->getRepository(Product::class)->find((int) ($row['product_id'] ?? 0));
            if (!$product || $product->company?->id !== $company->id || !$product->isStockable()) {
                throw new \DomainException('Article invalide (seuls les articles stockables sont réapprovisionnables).');
            }
            $variant = null;
            if (!empty($row['variant_id'])) {
                $variant = $this->em->getRepository(ProductVariant::class)->find((int) $row['variant_id']);
                if (!$variant || $variant->product?->id !== $product->id) {
                    throw new \DomainException('Variante invalide.');
                }
            }
            $key = $product->id.'-'.($variant?->id ?? 0);
            if (isset($seen[$key])) {
                throw new \DomainException(sprintf('L’article « %s » apparaît plusieurs fois.', $product->name));
            }
            $seen[$key] = true;
            $supplier = null;
            $supplierId = (int) ($row['supplier_id'] ?? 0) ?: $product->supplierId;
            if ($supplierId) {
                $supplier = $this->em->getRepository(ThirdParty::class)->find($supplierId);
                if (!$supplier || $supplier->company?->id !== $company->id || !$supplier->isSupplier()) {
                    throw new \DomainException('Fournisseur invalide.');
                }
            }
            $l = new PurchaseRequestLine();
            $l->request = $req;
            $l->product = $product;
            $l->variant = $variant;
            $l->quantity = number_format($qty, 3, '.', '');
            $l->supplier = $supplier;
            $cost = isset($row['cost']) && $row['cost'] !== null ? (float) $row['cost'] : ($variant ? $variant->getPurchaseCostFor($product) : (float) $product->purchaseCost);
            $l->estimatedCost = number_format(max(0, $cost), 3, '.', '');
            $l->note = !empty($row['note']) ? mb_substr((string) $row['note'], 0, 255) : null;
            $req->lines->add($l);
        }
        if ($req->lines->isEmpty()) {
            throw new \DomainException('Ajoutez au moins une ligne avec une quantité.');
        }
        $this->em->persist($req);
        $this->em->flush();
        $this->audit->log('create', 'purchase_request', $req->id, sprintf('Demande d’achat %s créée (%d ligne(s), %s)', $req->reference, $req->lines->count(), PurchaseRequest::SOURCES[$req->source]));

        return $req;
    }

    /** La personne peut-elle décider de cette demande (selon son rôle et les seuils de montant) ? */
    public function canDecide(PurchaseRequest $req, User $user): bool
    {
        if ($this->permissions->can($user, 'purchase.approve')) {
            return true;
        }
        $limit = (float) ($req->company?->purchaseBuyerLimit ?? 0);

        return $limit > 0 && $this->permissions->can($user, 'purchase.validate') && $req->getEstimatedTotal() <= $limit + 0.005;
    }

    public function transition(PurchaseRequest $req, string $to, User $user, ?string $note = null): void
    {
        if (in_array($to, ['approved', 'rejected'], true) && !$this->canDecide($req, $user)) {
            throw new \DomainException(sprintf('Montant de %s : approbation réservée à la direction (plafond des acheteurs dépassé).', number_format($req->getEstimatedTotal(), 2, ',', ' ')));
        }
        $auto = false;
        if ($to === 'submitted' && $req->status === 'draft') {
            $below = (float) ($req->company?->purchaseAutoApproveBelow ?? 0);
            if ($below > 0 && $req->getEstimatedTotal() <= $below + 0.005) {
                $auto = true;
            }
        }
        if (!in_array($to, self::TRANSITIONS[$req->status] ?? [], true)) {
            throw new \DomainException(sprintf('Transition impossible : « %s » → « %s ».', $req->getStatusLabel(), PurchaseRequest::STATUS_LABELS[$to] ?? $to));
        }
        if (in_array($to, ['approved', 'rejected'], true)) {
            if ($req->requestedBy?->id === $user->id && !$this->permissions->canOverrideControls($user)) {
                throw new \DomainException('Séparation des tâches : un autre utilisateur (ou la direction) doit décider de cette demande.');
            }
            if ($to === 'rejected' && trim((string) $note) === '') {
                throw new \DomainException('Un motif est obligatoire pour refuser une demande.');
            }
            $req->decidedBy = $user;
            $req->decidedAt = new \DateTimeImmutable();
            $req->decisionNote = $note ? mb_substr($note, 0, 2000) : null;
        }
        $from = $req->status;
        $req->status = $auto ? 'approved' : $to;
        if ($auto) {
            $req->decidedAt = new \DateTimeImmutable();
            $req->decisionNote = sprintf('Approbation automatique (montant ≤ %s)', number_format((float) $req->company->purchaseAutoApproveBelow, 2, ',', ' '));
        }
        $this->em->flush();
        if ($auto) {
            $this->audit->log('update', 'purchase_request', $req->id, sprintf('Demande d’achat %s approuvée automatiquement (seuil)', $req->reference));

            return;
        }
        if ($req->company) {
            if ($to === 'submitted') {
                $this->notifications->notify($req->company, $this->notifications->usersWithRoles($req->company, ['admin', 'direction']), 'task', sprintf('Demande d’achat %s à décider', $req->reference), null, '/achats/demandes/'.$req->id, 'warning', 'pr-pending:'.$req->id, $user);
            } elseif (in_array($to, ['approved', 'rejected'], true) && $req->requestedBy) {
                $this->notifications->notify($req->company, $req->requestedBy, 'info', sprintf('Demande d’achat %s %s', $req->reference, $to === 'approved' ? 'approuvée' : 'refusée'), $note, '/achats/demandes/'.$req->id, $to === 'approved' ? 'success' : 'danger', 'pr-decision:'.$req->id.':'.$to, $user);
            }
        }
        $this->audit->log('update', 'purchase_request', $req->id, sprintf('Demande d’achat %s : %s → %s', $req->reference, PurchaseRequest::STATUS_LABELS[$from], PurchaseRequest::STATUS_LABELS[$to]), ['note' => $note]);
    }

    /**
     * Transforme une demande approuvée en commandes fournisseurs brouillon, une par fournisseur.
     *
     * @return list<CommercialDocument>
     */
    public function convert(PurchaseRequest $req, User $user): array
    {
        if ($req->status !== 'approved') {
            throw new \DomainException('Seule une demande approuvée peut être convertie en commandes.');
        }
        $groups = [];
        foreach ($req->lines as $l) {
            if (!$l->supplier) {
                throw new \DomainException(sprintf('Aucun fournisseur pour « %s » : renseignez-le avant la conversion.', $l->getLabel()));
            }
            $groups[$l->supplier->id][] = $l;
        }
        $orders = [];
        $this->em->wrapInTransaction(function () use ($req, $user, $groups, &$orders): void {
            foreach ($groups as $lines) {
                $supplier = $lines[0]->supplier;
                $items = array_map(fn (PurchaseRequestLine $l) => [
                    'product_id' => $l->product->id,
                    'variant_id' => $l->variant?->id,
                    'quantity' => (float) $l->quantity,
                    'unit_price' => (float) $l->estimatedCost,
                    'tax_rate' => (float) $l->product->taxRate,
                ], $lines);
                $order = $this->documents->createDocument($req->company, 'purchase_order', $supplier, $user, [
                    'warehouse_id' => $req->warehouse?->id,
                    'reference' => $req->reference,
                    'notes' => sprintf('Généré depuis la demande d’achat %s%s', $req->reference, $req->reason ? ' — '.$req->reason : ''),
                    'delivery_date' => $req->neededBy?->format('Y-m-d'),
                    'items' => $items,
                ]);
                foreach ($lines as $l) {
                    $l->purchaseOrder = $order;
                }
                $orders[] = $order;
            }
            $req->status = 'converted';
            $this->em->flush();
        });
        $this->audit->log('convert', 'purchase_request', $req->id, sprintf('Demande d’achat %s convertie en %d commande(s) : %s', $req->reference, count($orders), implode(', ', array_map(fn (CommercialDocument $o) => $o->number, $orders))));

        return $orders;
    }
}
