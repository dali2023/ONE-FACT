<?php

namespace App\Controller;

use App\Entity\AuditLog;
use App\Entity\CommercialDocument;
use App\Entity\DocumentLine;
use App\Entity\PaymentAllocation;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AmountService;
use App\Service\AuditService;
use App\Service\ControlService;
use App\Service\DocumentService;
use App\Service\InvoiceService;
use App\Service\PdfService;
use App\Service\PermissionService;
use App\Service\ReminderService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class DocumentController extends BaseController
{
    public const TYPES = ['quote', 'order', 'delivery', 'invoice', 'credit_note', 'purchase_order', 'receipt'];
    public const CREATABLE = ['quote', 'order', 'purchase_order'];
    public const MENU_MAP = [
        'quote' => 'sales_quotes',
        'order' => 'sales_orders',
        'delivery' => 'sales_deliveries',
        'invoice' => 'sales_invoices',
        'credit_note' => 'sales_credits',
        'purchase_order' => 'purchase_orders',
        'receipt' => 'purchase_receipts',
    ];
    public const TAB_STATUSES = [
        'quote' => ['draft', 'sent', 'accepted', 'refused', 'converted', 'cancelled'],
        'order' => ['draft', 'confirmed', 'partially_delivered', 'delivered', 'cancelled'],
        'delivery' => ['draft', 'validated', 'cancelled'],
        'invoice' => ['draft', 'validated', 'partially_paid', 'paid', 'cancelled'],
        'credit_note' => ['draft', 'validated', 'cancelled'],
        'purchase_order' => ['draft', 'confirmed', 'partially_received', 'received', 'cancelled'],
        'receipt' => ['draft', 'validated', 'cancelled'],
    ];

    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly DocumentService $documents,
        private readonly InvoiceService $invoices,
        private readonly ControlService $controls,
        private readonly PdfService $pdf,
        private readonly ReminderService $reminders,
        private readonly \App\Service\WhatsAppService $whatsapp,
        private readonly \App\Service\SerialService $serials,
        private readonly \App\Service\CurrencyService $currencies,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/documents/{type}', name: 'app_documents', methods: ['GET'], requirements: ['type' => 'quote|order|delivery|invoice|credit_note|purchase_order|receipt'])]
    #[Route('/ventes/devis', name: 'app_sales_quotes', defaults: ['type' => 'quote'], methods: ['GET'])]
    #[Route('/ventes/commandes', name: 'app_sales_orders', defaults: ['type' => 'order'], methods: ['GET'])]
    #[Route('/ventes/livraisons', name: 'app_sales_deliveries', defaults: ['type' => 'delivery'], methods: ['GET'])]
    #[Route('/ventes/factures', name: 'app_sales_invoices', defaults: ['type' => 'invoice'], methods: ['GET'])]
    #[Route('/ventes/avoirs', name: 'app_sales_credits', defaults: ['type' => 'credit_note'], methods: ['GET'])]
    #[Route('/achats/commandes', name: 'app_purchase_orders', defaults: ['type' => 'purchase_order'], methods: ['GET'])]
    #[Route('/achats/receptions', name: 'app_purchase_receipts', defaults: ['type' => 'receipt'], methods: ['GET'])]
    public function index(Request $request, string $type): Response
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new NotFoundHttpException('Type de document inconnu.');
        }
        $user = $this->currentUser();
        $company = $this->company();
        $this->denyPerm($this->viewPermission($type));

        $q = trim((string) $request->query->get('q', ''));
        $status = (string) $request->query->get('status', '');
        $thirdPartyId = $this->inputInt($request, 'third_party', 0);
        $dateFrom = trim((string) $request->query->get('date_from', ''));
        $dateTo = trim((string) $request->query->get('date_to', ''));
        $sort = (string) $request->query->get('sort', 'recent');
        $page = max(1, $this->inputInt($request, 'page', 1));
        $perPage = 12;

        $base = $this->em->createQueryBuilder()->from(CommercialDocument::class, 'd')
            ->join('d.thirdParty', 't')
            ->andWhere('d.company = :company')->andWhere('d.type = :type')
            ->setParameter('company', $company)->setParameter('type', $type);
        if ($this->access->isScopedToOwn($user)) {
            $base->andWhere('d.owner = :me')->setParameter('me', $user);
        }

        $counts = ['all' => 0];
        foreach (self::TAB_STATUSES[$type] as $s) {
            $counts[$s] = 0;
        }
        $statusSums = [];
        foreach ((clone $base)->select('d.status', 'COUNT(d.id)', 'COALESCE(SUM(d.total), 0)')->groupBy('d.status')->getQuery()->getResult() as $row) {
            $st = (string) $row['status'];
            $counts[$st] = (int) $row[1];
            $counts['all'] += (int) $row[1];
            $statusSums[$st] = (float) $row[2];
        }

        $qb = clone $base;
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(d.number) LIKE :q OR LOWER(COALESCE(d.reference, \'\')) LIKE :q OR LOWER(t.name) LIKE :q OR LOWER(COALESCE(d.notes, \'\')) LIKE :q')
                ->setParameter('q', $term);
        }
        if ($status !== '' && in_array($status, self::TAB_STATUSES[$type], true)) {
            $qb->andWhere('d.status = :status')->setParameter('status', $status);
        }
        if ($thirdPartyId > 0) {
            $qb->andWhere('d.thirdParty = :tp')->setParameter('tp', $thirdPartyId);
        }
        if ($dateFrom !== '' && $this->isValidDate($dateFrom)) {
            $qb->andWhere('d.issueDate >= :from')->setParameter('from', new \DateTimeImmutable($dateFrom));
        }
        if ($dateTo !== '' && $this->isValidDate($dateTo)) {
            $qb->andWhere('d.issueDate <= :to')->setParameter('to', new \DateTimeImmutable($dateTo));
        }

        $summary = (clone $qb)->select('COUNT(d.id)', 'COALESCE(SUM(CASE WHEN d.status != \'cancelled\' THEN d.total ELSE 0 END), 0)', 'COALESCE(SUM(CASE WHEN d.status = \'draft\' THEN 1 ELSE 0 END), 0)')
            ->getQuery()->getSingleResult();
        $total = (int) $summary[1];
        $totalAmount = (float) $summary[2];
        $draftCount = (int) $summary[3];
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);

        $select = 'd, t, o, w';
        $qb->select($select)->leftJoin('d.owner', 'o')->leftJoin('d.warehouse', 'w');
        match ($sort) {
            'amount_desc' => $qb->orderBy('d.total', 'DESC')->addOrderBy('d.id', 'DESC'),
            'amount_asc' => $qb->orderBy('d.total', 'ASC')->addOrderBy('d.id', 'DESC'),
            'oldest' => $qb->orderBy('d.issueDate', 'ASC')->addOrderBy('d.id', 'ASC'),
            default => $qb->orderBy('d.issueDate', 'DESC')->addOrderBy('d.id', 'DESC'),
        };
        /** @var list<CommercialDocument> $docs */
        $docs = $qb->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

        $settlements = [];
        if ($type === 'invoice') {
            foreach ($docs as $doc) {
                $settlements[$doc->id] = [
                    'settlement' => $this->invoices->getSettlement($doc),
                    'daysOverdue' => $this->invoices->getDaysOverdue($doc),
                ];
            }
        }

        // Tiers filtrables (périmètre de l'utilisateur)
        $tpQb = $this->em->createQueryBuilder()->select('t')->from(ThirdParty::class, 't')
            ->andWhere('t.company = :company')->setParameter('company', $company);
        if ($type === 'purchase_order' || $type === 'receipt') {
            $tpQb->andWhere('t.type = :tpType')->setParameter('tpType', 'supplier');
        } else {
            $tpQb->andWhere('t.type IN (:tpTypes)')->setParameter('tpTypes', ['customer', 'prospect']);
        }
        if ($this->access->isScopedToOwn($user)) {
            $tpQb->andWhere('t.owner = :me')->setParameter('me', $user);
        }
        $thirdParties = $tpQb->orderBy('t.name', 'ASC')->getQuery()->getResult();

        $kpis = [
            'total_amount' => AmountService::roundForCompany($company, (float) $totalAmount),
            'draft_count' => $draftCount,
            'outstanding' => 0.0,
            'overdue_count' => 0,
            'overdue_total' => 0.0,
        ];
        if ($type === 'invoice') {
            $aging = $this->invoices->getAging($company, $this->access->isScopedToOwn($user) ? $user : null);
            $kpis['outstanding'] = $aging['total'];
            foreach ($aging['invoices'] as $row) {
                if ($row['daysOverdue'] > 0) {
                    $kpis['overdue_count']++;
                    $kpis['overdue_total'] += $row['balance'];
                }
            }
            $kpis['overdue_total'] = AmountService::roundForCompany($company, $kpis['overdue_total']);
        } elseif ($type === 'order' || $type === 'purchase_order') {
            $open = ($statusSums['confirmed'] ?? 0.0) + ($statusSums['partially_delivered'] ?? 0.0) + ($statusSums['partially_received'] ?? 0.0);
            $kpis['open_amount'] = AmountService::roundForCompany($company, $open);
        }

        return $this->renderPage('document/index.html.twig', [
            'type' => $type,
            'docs' => $docs,
            'settlements' => $settlements,
            'tabs' => self::TAB_STATUSES[$type],
            'counts' => $counts,
            'statusSums' => $statusSums,
            'status' => $status,
            'q' => $q,
            'thirdPartyId' => $thirdPartyId,
            'thirdParties' => $thirdParties,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'sort' => $sort,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'kpis' => $kpis,
            'canCreate' => in_array($type, self::CREATABLE, true) && $this->permissions->can($user, $this->managePermission($type)),
        ], self::MENU_MAP[$type]);
    }

    #[Route('/ventes/facturation', name: 'app_sales_invoicing', methods: ['GET'])]
    public function invoicing(Request $request): Response
    {
        $this->denyPerm('sales.validate');
        $user = $this->currentUser();
        $company = $this->company();
        [$from, $to] = $this->resolvePeriod($request);
        $thirdPartyId = $this->inputInt($request, 'third_party', 0);
        $scopeOwner = $this->access->isScopedToOwn($user) ? $user : null;

        $selectedThirdParty = null;
        if ($thirdPartyId > 0) {
            $tp = $this->em->getRepository(ThirdParty::class)->find($thirdPartyId);
            if ($tp && $tp->company?->id === $company->id && $this->access->canAccessThirdParty($user, $tp)) {
                $selectedThirdParty = $tp;
            } else {
                $thirdPartyId = 0;
            }
        }

        $deliveryRows = $this->invoices->getInvoiceableDeliveries($company, $scopeOwner, $from, $to, $selectedThirdParty);
        $creditPool = $this->invoices->getInvoiceableCreditNotes($company, $scopeOwner, $selectedThirdParty);

        $groups = [];
        $totalRemaining = 0.0;
        $totalPaid = 0.0;
        foreach ($deliveryRows as $row) {
            $delivery = $row['delivery'];
            $tp = $delivery->thirdParty;
            if (!$tp) {
                continue;
            }
            if (!isset($groups[$tp->id])) {
                $groups[$tp->id] = [
                    'thirdParty' => $tp,
                    'deliveries' => [],
                    'credits' => [],
                    'remaining' => 0.0,
                    'paid' => 0.0,
                    'payable' => 0.0,
                ];
            }
            $groups[$tp->id]['deliveries'][] = $row;
            $groups[$tp->id]['remaining'] += $row['remaining'];
            $groups[$tp->id]['paid'] += $row['paid'];
            $groups[$tp->id]['payable'] += $row['payable'];
            $totalRemaining += $row['remaining'];
            $totalPaid += $row['paid'];
        }
        foreach ($creditPool as $credit) {
            $tpId = $credit->thirdParty?->id;
            if ($tpId !== null && isset($groups[$tpId])) {
                $groups[$tpId]['credits'][] = $credit;
            }
        }
        foreach ($groups as &$group) {
            $group['remaining'] = AmountService::roundForCompany($company, $group['remaining']);
            $group['paid'] = AmountService::roundForCompany($company, $group['paid']);
            $group['payable'] = AmountService::roundForCompany($company, $group['payable']);
        }
        unset($group);

        $tpQb = $this->em->createQueryBuilder()->select('t')->from(ThirdParty::class, 't')
            ->andWhere('t.company = :company')->andWhere('t.type IN (:types)')
            ->setParameter('company', $company)->setParameter('types', ['customer', 'prospect']);
        if ($scopeOwner) {
            $tpQb->andWhere('t.owner = :me')->setParameter('me', $scopeOwner);
        }
        $thirdParties = $tpQb->orderBy('t.name', 'ASC')->getQuery()->getResult();

        return $this->renderPage('document/invoicing.html.twig', [
            'groups' => $groups,
            'thirdParties' => $thirdParties,
            'selectedThirdParty' => $selectedThirdParty,
            'thirdPartyId' => $thirdPartyId,
            'dateFrom' => $from->format('Y-m-d'),
            'dateTo' => $to->format('Y-m-d'),
            'kpis' => [
                'deliveries' => count($deliveryRows),
                'clients' => count($groups),
                'remaining' => AmountService::roundForCompany($company, $totalRemaining),
                'paid' => AmountService::roundForCompany($company, $totalPaid),
                'credits_count' => array_sum(array_map(fn (array $g) => count($g['credits']), $groups)),
                'credits_total' => AmountService::roundForCompany($company, array_sum(array_map(fn (array $g) => array_sum(array_map(fn (CommercialDocument $c) => (float) $c->total, $g['credits'])), $groups))),
            ],
        ], 'sales_invoicing');
    }

    #[Route('/ventes/facturation/generer', name: 'app_sales_invoicing_generate', methods: ['POST'])]
    public function generateInvoices(Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('sales.validate');
        $user = $this->currentUser();
        $company = $this->company();

        $deliveryIds = array_values(array_unique(array_filter(array_map('intval', $request->request->all('deliveries')), fn (int $id) => $id > 0)));
        $creditIds = array_values(array_unique(array_filter(array_map('intval', $request->request->all('credit_notes')), fn (int $id) => $id > 0)));
        $redirectQuery = array_filter([
            'third_party' => $this->inputInt($request, 'third_party_id', 0, true) ?: null,
            'date_from' => trim((string) $request->request->get('date_from', '')) ?: null,
            'date_to' => trim((string) $request->request->get('date_to', '')) ?: null,
        ], fn ($value) => $value !== null && $value !== '');

        if (!$deliveryIds) {
            $this->addFlash('error', 'Cochez au moins un bon de livraison validé à facturer.');

            return $this->redirectToRoute('app_sales_invoicing', $redirectQuery);
        }

        try {
            /** @var array<int, array{thirdParty: ThirdParty, deliveries: list<int>, credits: list<int>}> $groups */
            $groups = [];
            foreach ($deliveryIds as $deliveryId) {
                $delivery = $this->em->getRepository(CommercialDocument::class)->find($deliveryId);
                if (!$delivery || $delivery->company?->id !== $company->id || $delivery->type !== 'delivery' || !$delivery->thirdParty) {
                    throw new \DomainException('Bon de livraison sélectionné invalide.');
                }
                $this->access->assertDocumentAccess($user, $delivery);
                $tpId = $delivery->thirdParty->id;
                if (!isset($groups[$tpId])) {
                    $groups[$tpId] = ['thirdParty' => $delivery->thirdParty, 'deliveries' => [], 'credits' => []];
                }
                $groups[$tpId]['deliveries'][] = $deliveryId;
            }
            foreach ($creditIds as $creditId) {
                $credit = $this->em->getRepository(CommercialDocument::class)->find($creditId);
                if (!$credit || $credit->company?->id !== $company->id || $credit->type !== 'credit_note') {
                    throw new \DomainException('Avoir sélectionné invalide.');
                }
                $this->access->assertDocumentAccess($user, $credit);
                $tpId = $credit->thirdParty?->id;
                if ($tpId === null || !isset($groups[$tpId])) {
                    throw new \DomainException(sprintf('L’avoir %s ne peut être imputé que sur une facture du même client, générée depuis ses bons de livraison sélectionnés.', $credit->number));
                }
                $groups[$tpId]['credits'][] = $creditId;
            }

            $created = [];
            $errors = [];
            $notes = trim((string) $request->request->get('notes', ''));
            foreach ($groups as $group) {
                try {
                    $created[] = $this->documents->createConsolidatedInvoice($company, $group['thirdParty'], $user, $group['deliveries'], $group['credits'], ['notes' => $notes]);
                } catch (\DomainException $e) {
                    $errors[] = $e->getMessage();
                }
            }
            foreach ($errors as $error) {
                $this->addFlash('error', $error);
            }
            if ($created) {
                if (count($created) === 1 && !$errors) {
                    $invoice = $created[0];
                    $this->addFlash('success', sprintf('Facture brouillon %s générée pour %s (%s). Vérifiez les lignes puis validez-la.', $invoice->number, $invoice->thirdParty?->name, number_format((float) $invoice->total, AmountService::decimalsFor($company), ',', "\u{202F}").' '.$invoice->currency));

                    return $this->redirectToRoute('app_document_show', ['id' => $invoice->id]);
                }
                $this->addFlash('success', sprintf('%d facture%s brouillon regroupée%s générée%s : %s.', count($created), count($created) > 1 ? 's' : '', count($created) > 1 ? 's' : '', count($created) > 1 ? 's' : '', implode(', ', array_map(fn (CommercialDocument $i) => $i->number, $created))));
            }

            return $this->redirectToRoute('app_sales_invoicing', $redirectQuery);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_sales_invoicing', $redirectQuery);
        }
    }

    #[Route('/documents/nouveau/{type}', name: 'app_document_new', methods: ['GET', 'POST'], requirements: ['type' => 'quote|order|purchase_order'])]
    #[Route('/documents/{id}/modifier', name: 'app_document_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function form(Request $request, ?string $type = null, ?int $id = null): Response
    {
        $user = $this->currentUser();
        $company = $this->company();
        $isNew = $id === null;
        if ($isNew) {
            if (!in_array($type, self::CREATABLE, true)) {
                throw new NotFoundHttpException('Ce type de document ne peut pas être créé directement.');
            }
            $this->denyPerm($this->managePermission($type));
            $doc = new CommercialDocument();
            $doc->company = $company;
            $doc->type = $type;
            $doc->status = 'draft';
            $doc->number = '(brouillon)';
            $doc->owner = $user;
            $doc->createdBy = $user;
            $doc->issueDate = new \DateTimeImmutable('today');
            $doc->currency = $company->currency;
            $doc->warehouse = $this->em->getRepository(Warehouse::class)->findOneBy(['company' => $company, 'active' => true], ['id' => 'ASC']);
            if ($type === 'order') {
                $doc->deliveryDate = (new \DateTimeImmutable('today'))->modify('+7 days');
            }
            if ($this->inputInt($request, 'third_party')) {
                $tp = $this->em->getRepository(ThirdParty::class)->find($this->inputInt($request, 'third_party'));
                if ($tp && $tp->company?->id === $company->id && $this->access->canAccessThirdParty($user, $tp)) {
                    $expectSupplier = $type === 'purchase_order';
                    if (($expectSupplier && $tp->isSupplier()) || (!$expectSupplier && $tp->isCustomer())) {
                        $doc->thirdParty = $tp;
                        $doc->paymentTerms = $tp->paymentTerms;
                    }
                }
            }
        } else {
            $doc = $this->em->getRepository(CommercialDocument::class)->find($id);
            if (!$doc || $doc->company?->id !== $company->id) {
                throw new NotFoundHttpException('Document introuvable.');
            }
            $this->assertDocumentPermission($user, $doc, 'manage');
            $this->access->assertDocumentAccess($user, $doc);
            if (!$doc->isDraft()) {
                $this->addFlash('error', 'Seul un brouillon peut être modifié.');

                return $this->redirectToRoute('app_document_show', ['id' => $doc->id]);
            }
            $type = $doc->type;
        }

        $editableLines = $isNew || $doc->parent === null;
        $form = $this->formFromEntity($doc);
        $errors = [];

        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $form = $this->formFromRequest($request, $doc, $editableLines);
            $errors = $this->validateForm($form, $doc, $company, $user, $isNew, $editableLines);
            if (!$errors) {
                try {
                    if ($isNew) {
                        $tp = $this->em->getRepository(ThirdParty::class)->find((int) $form['third_party_id']);
                        if (!$tp || $tp->company?->id !== $company->id || !$this->access->canAccessThirdParty($user, $tp)) {
                            throw new \DomainException('Tiers invalide.');
                        }
                        $created = $this->documents->createDocument($company, $type, $tp, $user, $form);
                        $this->addFlash('success', sprintf('Le brouillon %s %s a été créé. Complétez-le puis validez-le.', $created->getTypeLabel(), $created->number));

                        return $this->redirectToRoute('app_document_show', ['id' => $created->id]);
                    }
                    $items = $editableLines ? $form['items'] : $this->itemsFromLines($doc);
                    $this->documents->saveDraft($doc, $form, $items, $user);
                    $this->addFlash('success', sprintf('Le brouillon %s a été mis à jour.', $doc->number));

                    return $this->redirectToRoute('app_document_show', ['id' => $doc->id]);
                } catch (\DomainException $e) {
                    $errors['_global'] = $e->getMessage();
                }
            }
        }

        $expectSupplier = $type === 'purchase_order';
        $tpQb = $this->em->createQueryBuilder()->select('t')->from(ThirdParty::class, 't')
            ->andWhere('t.company = :company')->setParameter('company', $company);
        if ($expectSupplier) {
            $tpQb->andWhere('t.type = :t')->setParameter('t', 'supplier');
        } else {
            $tpQb->andWhere('t.type IN (:t)')->setParameter('t', ['customer', 'prospect']);
        }
        if ($this->access->isScopedToOwn($user)) {
            $tpQb->andWhere('t.owner = :me')->setParameter('me', $user);
        }
        $thirdParties = $tpQb->orderBy('t.name', 'ASC')->getQuery()->getResult();

        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']);
        $owners = $this->em->getRepository(User::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']);
        $products = $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']);
        $productData = [];
        foreach ($products as $product) {
            $variantData = [];
            if ($product->hasVariants) {
                foreach ($this->em->getRepository(\App\Entity\ProductVariant::class)->findBy(['product' => $product, 'active' => true], ['id' => 'ASC']) as $variant) {
                    $variantData[] = [
                        'id' => $variant->id,
                        'sku' => $variant->sku,
                        'label' => $variant->getLabel(),
                        'attributes' => $variant->getAttributesLabel(),
                        'attrs' => (object) array_filter((array) ($variant->attributes ?? []), static fn ($v) => $v !== null && $v !== ''),
                        'barcode' => $variant->barcode,
                        'salePrice' => $variant->salePrice !== null ? (float) $variant->salePrice : null,
                        'purchaseCost' => $variant->purchaseCost !== null ? (float) $variant->purchaseCost : null,
                    ];
                }
            }
            $productData[] = [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'barcode' => $product->barcode,
                'barcodes' => array_map(static fn ($b) => ['code' => $b->code, 'units' => (float) $b->unitsPerPack], $product->barcodes->toArray()),
                'salePrice' => (float) $product->salePrice,
                'purchaseCost' => (float) $product->purchaseCost,
                'taxRate' => (float) $product->taxRate,
                'unit' => $product->unit,
                'type' => $product->type,
                'category' => $product->category,
                'stock' => $product->isStockable() ? $this->totalAvailable($product) : null,
                'tracking' => $product->tracking,
                'usesLots' => $product->usesLots(),
                'variants' => $variantData,
            ];
        }

        return $this->renderPage('document/form.html.twig', [
            'doc' => $doc,
            'type' => $type,
            'isNew' => $isNew,
            'editableLines' => $editableLines,
            'form' => $form,
            'errors' => $errors,
            'thirdParties' => $thirdParties,
            'warehouses' => $warehouses,
            'currencies' => $this->currencies->codes($this->company()),
            'owners' => $owners,
            'productData' => $productData,
            'canChooseOwner' => $this->companyContext->getRole($user) !== 'commercial',
        ], self::MENU_MAP[$type]);
    }

    #[Route('/documents/{id}', name: 'app_document_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): Response
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->em->getRepository(CommercialDocument::class)->find($id);
        if (!$doc || $doc->company?->id !== $company->id) {
            throw new NotFoundHttpException('Document introuvable.');
        }
        $this->denyPerm($this->viewPermission($doc->type));
        $this->access->assertDocumentAccess($user, $doc);

        $children = $this->documents->getChildren($doc);
        $childrenByType = [];
        foreach ($children as $child) {
            $childrenByType[$child->type][] = $child;
        }

        $targetType = $this->documents->getTargetType($doc);
        $canTransform = $targetType !== null && $this->documents->canTransform($doc);
        $remainingLines = $targetType !== null ? $this->documents->getRemainingLines($doc, $targetType) : [];
        $transformHint = $targetType !== null ? $this->documents->getTransformHint($doc) : '';

        $alerts = [];
        if ($doc->isSales() && !$doc->isCancelled()) {
            $alerts = $this->controls->analyze($doc);
        }

        $settlement = null;
        $allocations = [];
        $reminders = [];
        $sourceDeliveries = [];
        $imputedCredits = [];
        $deliveryRemaining = 0.0;
        $deliveryPaid = 0.0;
        if ($doc->type === 'invoice') {
            $settlement = $this->invoices->getSettlement($doc);
            /** @var list<PaymentAllocation> $docAllocations */
            $docAllocations = $this->em->createQueryBuilder()->select('a', 'p', 'd')->from(PaymentAllocation::class, 'a')
                ->join('a.payment', 'p')->join('a.document', 'd')
                ->andWhere('a.document = :doc')->setParameter('doc', $doc)
                ->orderBy('p.date', 'DESC')->addOrderBy('a.id', 'DESC')->getQuery()->getResult();
            $allocations = $docAllocations;
            foreach ($doc->lines as $line) {
                $sourceDocument = $line->sourceLine?->document;
                if ($sourceDocument && $sourceDocument->type === 'delivery') {
                    $sourceDeliveries[$sourceDocument->id] = $sourceDocument;
                }
            }
            $imputedCredits = $this->em->getRepository(CommercialDocument::class)->findBy(
                ['imputedInvoice' => $doc, 'type' => 'credit_note'],
                ['issueDate' => 'DESC', 'id' => 'DESC']
            );
        } elseif ($doc->type === 'delivery' && $doc->status === 'validated') {
            $docAllocations = $this->em->createQueryBuilder()->select('a', 'p', 'd')->from(PaymentAllocation::class, 'a')
                ->join('a.payment', 'p')->join('a.document', 'd')
                ->andWhere('a.document = :doc')->setParameter('doc', $doc)
                ->orderBy('p.date', 'DESC')->addOrderBy('a.id', 'DESC')->getQuery()->getResult();
            $allocations = $docAllocations;
            $deliveryRemaining = $this->invoices->getDeliveryRemainingAmount($doc);
            $deliveryPaid = $this->invoices->getDeliveryPaidAmount($doc);
        }

        $ancestors = [];
        $cursor = $doc->parent;
        $depth = 0;
        while ($cursor && $depth < 6) {
            $ancestors[] = $cursor;
            $cursor = $cursor->parent;
            $depth++;
        }
        $ancestors = array_reverse($ancestors);

        $logs = $this->em->getRepository(AuditLog::class)->findBy(
            ['entityType' => 'document', 'entityId' => $doc->id],
            ['createdAt' => 'DESC', 'id' => 'DESC'],
            12
        );

        $reminderLogs = $this->em->getRepository(AuditLog::class)->findBy(
            ['entityType' => 'invoice', 'entityId' => $doc->id, 'action' => 'reminder'],
            ['createdAt' => 'DESC'],
            5
        );

        // Progression des lignes vers le prochain type (reliquats)
        $lineProgress = [];
        if ($targetType !== null) {
            foreach ($doc->lines as $line) {
                $lineProgress[$line->id] = [
                    'remaining' => $this->documents->getRemainingQuantity($line, $targetType),
                    'quantity' => (float) $line->quantity,
                ];
            }
        }

        $permissions = [
            'manage' => $this->permissions->can($user, $this->managePermission($doc->type)) && $doc->isDraft(),
            'validate' => $this->permissions->can($user, $this->validatePermission($doc)),
            'cancel' => $this->canCancel($user, $doc),
            'transform' => $canTransform && $this->canTransform($user, $doc, $targetType),
            'invoice_view' => $this->permissions->can($user, 'finance.view'),
            'remind' => $doc->type === 'invoice' && $this->permissions->can($user, 'finance.manage'),
            'pdf' => true,
        ];

        return $this->renderPage('document/show.html.twig', [
            'doc' => $doc,
            'children' => $children,
            'childrenByType' => $childrenByType,
            'ancestors' => $ancestors,
            'targetType' => $targetType,
            'canTransform' => $canTransform,
            'remainingLines' => $remainingLines,
            'transformHint' => $transformHint,
            'alerts' => $alerts,
            'settlement' => $settlement,
            'schedule' => in_array($doc->type, ['invoice', 'purchase_order'], true) ? ($doc->type === 'invoice' ? $this->invoices->getSchedule($doc) : $doc->installments->toArray()) : [],
            'earlyDiscount' => $this->invoices->getEarlyDiscountAvailable($doc),
            'latePenalty' => $this->invoices->getLatePenalty($doc),
            'basketOffer' => $this->documents->basketOffer($doc),
            'serialsOut' => $doc->type === 'delivery' ? $this->serials->forDocument($doc) : [],
            'depositTotal' => $doc->type === 'order' ? $this->documents->getDepositTotal($doc) : 0.0,
            'paymentTerms' => in_array($doc->type, ['invoice', 'purchase_order'], true) && $doc->status === 'draft' ? $this->em->getRepository(\App\Entity\PaymentTerm::class)->findBy(['company' => $doc->company, 'active' => true], ['name' => 'ASC']) : [],
            'allocations' => $allocations,
            'sourceDeliveries' => array_values($sourceDeliveries),
            'imputedCredits' => $imputedCredits,
            'deliveryRemaining' => $deliveryRemaining,
            'deliveryPaid' => $deliveryPaid,
            'logs' => $logs,
            'reminderLogs' => $reminderLogs,
            'lineProgress' => $lineProgress,
            'permissions' => $permissions,
            'overrideAllowed' => $this->permissions->canOverrideControls($user),
            'tolerance' => AmountService::tolerance($company),
        ], self::MENU_MAP[$doc->type]);
    }

    #[Route('/documents/{id}/transformer', name: 'app_document_transform', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function transform(int $id, Request $request): Response
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->em->getRepository(CommercialDocument::class)->find($id);
        if (!$doc || $doc->company?->id !== $company->id) {
            throw new NotFoundHttpException('Document introuvable.');
        }
        $this->denyPerm($this->viewPermission($doc->type));
        $this->access->assertDocumentAccess($user, $doc);

        $targetType = $this->documents->getTargetType($doc);
        if (!$targetType) {
            throw new NotFoundHttpException('Aucune transformation possible pour ce document.');
        }
        if (!$this->canTransform($user, $doc, $targetType)) {
            throw new BadRequestHttpException('Vous n’avez pas la permission de créer ce type de document.');
        }
        $remainingLines = $this->documents->getRemainingLines($doc, $targetType);

        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $quantities = [];
            if ((string) $request->request->get('mode', 'selected') !== 'all') {
                $posted = $request->request->all('quantities');
                foreach ($posted as $lineId => $raw) {
                    $raw = trim((string) $raw);
                    if ($raw === '') {
                        continue;
                    }
                    if (!is_numeric(str_replace(',', '.', $raw))) {
                        $this->addFlash('error', 'Quantité invalide sur une ligne.');

                        return $this->redirectToRoute('app_document_transform', ['id' => $doc->id]);
                    }
                    $quantities[(string) $lineId] = $raw;
                }
                if (!$quantities) {
                    $this->addFlash('error', 'Sélectionnez au moins une ligne et indiquez une quantité à transformer.');

                    return $this->redirectToRoute('app_document_transform', ['id' => $doc->id]);
                }
            }
            $options = [
                'delivery_date' => trim((string) $request->request->get('delivery_date', '')),
                'due_date' => trim((string) $request->request->get('due_date', '')),
            ];
            try {
                $child = $this->documents->createFromSource($doc, $user, $quantities, $options);
                $this->addFlash('success', sprintf('%s %s créé(e) en brouillon depuis %s. Vous pouvez l’ajuster puis le valider.', $child->getTypeLabel(), $child->number, $doc->number));

                return $this->redirectToRoute('app_document_show', ['id' => $child->id]);
            } catch (\DomainException $e) {
                $this->addFlash('error', $e->getMessage());

                return $this->redirectToRoute('app_document_transform', ['id' => $doc->id]);
            }
        }

        // Historique des transformations déjà réalisées
        $existingChildren = $this->documents->getChildren($doc, $targetType, false);

        return $this->renderPage('document/transform.html.twig', [
            'doc' => $doc,
            'targetType' => $targetType,
            'remainingLines' => $remainingLines,
            'existingChildren' => $existingChildren,
            'label' => DocumentService::TRANSITION_LABELS[$targetType] ?? 'Transformer',
            'today' => new \DateTimeImmutable('today'),
        ], self::MENU_MAP[$doc->type]);
    }

    #[Route('/documents/{id}/action', name: 'app_document_action', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function action(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->em->getRepository(CommercialDocument::class)->find($id);
        if (!$doc || $doc->company?->id !== $company->id) {
            throw new NotFoundHttpException('Document introuvable.');
        }
        $this->denyPerm($this->viewPermission($doc->type));
        $this->access->assertDocumentAccess($user, $doc);
        $action = (string) $request->request->get('action', '');
        $warnings = [];
        try {
            switch ($action) {
                case 'send_quote':
                    $this->requirePerm('sales.manage');
                    $this->documents->markQuoteSent($doc, $user);
                    $this->addFlash('success', sprintf('Le devis %s est marqué comme envoyé.', $doc->number));
                    break;
                case 'accept_quote':
                    $this->requireAny(['sales.manage', 'sales.validate']);
                    $this->documents->acceptQuote($doc, $user);
                    $this->addFlash('success', sprintf('Le devis %s est accepté : vous pouvez le transformer en commande.', $doc->number));
                    break;
                case 'refuse_quote':
                    $this->requirePerm('sales.manage');
                    $this->documents->refuseQuote($doc, $user);
                    $this->addFlash('success', sprintf('Le devis %s est marqué comme refusé.', $doc->number));
                    break;
                case 'confirm_order':
                    $this->requirePerm('sales.validate');
                    $override = $request->request->get('override_reason');
                    $warnings = $this->documents->confirmOrder($doc, $user, $override !== null ? (string) $override : null);
                    $this->addFlash('success', sprintf('La commande %s est confirmée et le stock a été réservé.', $doc->number));
                    break;
                case 'confirm_purchase':
                    $this->requirePerm('purchase.validate');
                    $this->documents->confirmPurchaseOrder($doc, $user);
                    $this->addFlash('success', sprintf('La commande fournisseur %s est confirmée.', $doc->number));
                    break;
                case 'validate_delivery':
                    $this->requirePerm('stock.manage');
                    $this->documents->validateDelivery($doc, $user);
                    $this->addFlash('success', sprintf('Le bon de livraison %s est validé : le stock est sorti.', $doc->number));
                    break;
                case 'set_payment_term':
                    $this->requirePerm('sales.manage');
                    if (!in_array($doc->type, ['invoice', 'purchase_order'], true) || $doc->status !== 'draft') {
                        throw new \DomainException('Seule une facture ou commande fournisseur brouillon peut changer d’échéancier.');
                    }
                    $term = (int) $request->request->get('payment_term_id', 0) ? $this->em->getRepository(\App\Entity\PaymentTerm::class)->find((int) $request->request->get('payment_term_id')) : null;
                    if ($term && $term->company?->id !== $doc->company?->id) {
                        throw new \DomainException('Condition de règlement invalide.');
                    }
                    $doc->paymentTermTemplate = $term;
                    $this->em->flush();
                    $this->addFlash('success', $term ? 'Échéancier appliqué : '.$term->name.'.' : 'Échéancier retiré (délai simple).');
                    break;
                case 'pay_installment':
                    $this->requirePerm('purchase.validate');
                    if ($doc->type !== 'purchase_order') {
                        throw new \DomainException('Réservé aux commandes fournisseurs.');
                    }
                    $inst = null;
                    foreach ($doc->installments as $i) {
                        if ($i->id === (int) $request->request->get('installment_id', 0)) {
                            $inst = $i;
                        }
                    }
                    if (!$inst) {
                        throw new \DomainException('Échéance introuvable.');
                    }
                    $amount = (float) str_replace(',', '.', (string) $request->request->get('amount', '0'));
                    $rest = (float) $inst->amount - (float) $inst->paidAmount;
                    if ($amount <= 0 || $amount > $rest + 0.0005) {
                        throw new \DomainException(sprintf('Montant invalide (reste à payer : %s).', number_format($rest, 2, ',', ' ')));
                    }
                    $inst->paidAmount = number_format((float) $inst->paidAmount + $amount, 3, '.', '');
                    $inst->paidAt = new \DateTimeImmutable('today');
                    $inst->paymentReference = mb_substr(trim((string) $request->request->get('reference', '')), 0, 80) ?: null;
                    $this->em->flush();
                    $this->audit->log('payment', 'document', $doc->id, sprintf('Paiement fournisseur de %s sur l’échéance du %s de %s', number_format($amount, 2, ',', ' '), $inst->dueDate->format('d/m/Y'), $doc->number), ['reference' => $inst->paymentReference]);
                    $this->addFlash('success', 'Paiement fournisseur enregistré.');
                    break;
                case 'apply_basket':
                    $this->denyPerm('sales.manage');
                    $this->documents->applyBasketDiscount($doc);
                    $this->addFlash('success', 'Remise panier appliquée.');
                    break;
                case 'remove_basket':
                    $this->denyPerm('sales.manage');
                    $this->documents->removeBasketDiscount($doc);
                    $this->addFlash('success', 'Remise panier retirée.');
                    break;
                case 'substitute':
                    $this->denyPerm('sales.manage');
                    $this->documents->substituteLine($doc, (int) $request->request->get('line_id'), (int) $request->request->get('product_id'));
                    $this->addFlash('success', 'Article substitué.');
                    break;
                case 'create_deposit':
                    $this->requirePerm('sales.manage');
                    $pct = str_replace(',', '.', trim((string) $request->request->get('deposit_percent', '')));
                    $amt = str_replace(',', '.', trim((string) $request->request->get('deposit_amount', '')));
                    $deposit = $this->documents->createDepositInvoice($doc, $user, $pct !== '' ? (float) $pct : null, $amt !== '' ? (float) $amt : null);
                    $this->addFlash('success', sprintf('Facture d’acompte %s créée (brouillon) : validez-la pour l’encaisser.', $deposit->number));

                    return $this->redirectToRoute('app_document_show', ['id' => $deposit->id]);
                case 'grant_early_discount':
                    $this->requirePerm('finance.manage');
                    $dateRaw = trim((string) $request->request->get('payment_date', ''));
                    $date = $dateRaw !== '' ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $dateRaw) ?: throw new \DomainException('Date invalide.')) : new \DateTimeImmutable('today');
                    $amount = $this->invoices->grantEarlyDiscount($doc, $date);
                    $this->audit->log('update', 'document', $doc->id, sprintf('Escompte de %s accordé sur la facture %s', number_format($amount, 2, ',', ' '), $doc->number), ['amount' => $amount, 'payment_date' => $date->format('Y-m-d')]);
                    $this->addFlash('success', sprintf('Escompte de %s accordé : le solde est réduit d’autant.', number_format($amount, 2, ',', ' ')));
                    break;
                case 'validate_invoice':
                    $this->requirePerm('sales.validate');
                    $this->documents->validateInvoice($doc, $user);
                    $this->addFlash('success', sprintf('La facture %s est validée et transmise à l’encaissement.', $doc->number));
                    break;
                case 'validate_credit_note':
                    $this->requirePerm('sales.validate');
                    $restock = $request->request->getBoolean('restock');
                    $this->documents->validateCreditNote($doc, $user, $restock);
                    $this->addFlash('success', sprintf('L’avoir %s est validé%s.', $doc->number, $restock ? ' et les articles sont remis en stock' : ''));
                    break;
                case 'qc_receipt':
                    $this->requireAny(['stock.manage', 'purchase.validate']);
                    if ($doc->type !== 'receipt' || $doc->status !== 'draft') {
                        throw new \DomainException('Le contrôle qualité se saisit sur un bon de réception en brouillon.');
                    }
                    $qc = (array) $request->request->all('qc');
                    $notes = (array) $request->request->all('qc_note');
                    foreach ($doc->lines as $l) {
                        $st = (string) ($qc[$l->id] ?? 'accepted');
                        $l->qcStatus = isset(\App\Entity\DocumentLine::QC_STATUSES[$st]) ? $st : 'accepted';
                        $l->qcNote = mb_substr(trim((string) ($notes[$l->id] ?? '')), 0, 255) ?: null;
                    }
                    $this->em->flush();
                    $this->addFlash('success', 'Contrôle qualité enregistré.');
                    break;
                case 'validate_receipt':
                    $this->requireAny(['stock.manage', 'purchase.validate']);
                    $this->documents->validateReceipt($doc, $user);
                    $this->addFlash('success', sprintf('Le bon de réception %s est validé : les articles sont entrés en stock.', $doc->number));
                    break;
                case 'close_remainder':
                    if ($doc->isPurchase()) {
                        $this->requireAny(['purchase.manage', 'purchase.validate']);
                    } else {
                        $this->requirePerm('sales.validate');
                    }
                    $this->documents->closeRemainder($doc, $user, (string) $request->request->get('reason', ''));
                    $this->addFlash('success', sprintf('Le reliquat de %s est soldé : les réservations restantes sont libérées.', $doc->number));
                    break;
                case 'cancel':
                    if ($doc->isPurchase()) {
                        $this->requireAny(['purchase.manage', 'sales.cancel']);
                    } else {
                        $this->requirePerm('sales.cancel');
                    }
                    $reason = trim((string) $request->request->get('reason', ''));
                    $this->documents->cancelDocument($doc, $user, $reason);
                    $this->addFlash('success', sprintf('%s %s a été annulé(e).', $doc->getTypeLabel(), $doc->number));
                    break;
                default:
                    throw new \DomainException('Action inconnue.');
            }
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }
        foreach ($warnings as $warning) {
            $this->addFlash('warning', $warning);
        }

        return $this->redirectToRoute('app_document_show', ['id' => $doc->id]);
    }

    #[Route('/documents/{id}/pdf', name: 'app_document_pdf', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function pdf(int $id, Request $request): Response
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->em->getRepository(CommercialDocument::class)->find($id);
        if (!$doc || $doc->company?->id !== $company->id) {
            throw new NotFoundHttpException('Document introuvable.');
        }
        $this->denyPerm($this->viewPermission($doc->type));
        $this->access->assertDocumentAccess($user, $doc);

        $settlement = $doc->type === 'invoice' ? $this->invoices->getSettlement($doc) : null;
        $context = [];
        if ($doc->type === 'invoice') {
            $deliveries = [];
            foreach ($doc->lines as $line) {
                $sourceDocument = $line->sourceLine?->document;
                if ($sourceDocument && $sourceDocument->type === 'delivery') {
                    $deliveries[$sourceDocument->id] = $sourceDocument;
                }
            }
            $context['sourceDeliveries'] = array_values($deliveries);
            $context['imputedCredits'] = $this->em->getRepository(CommercialDocument::class)->findBy(
                ['imputedInvoice' => $doc, 'type' => 'credit_note'],
                ['issueDate' => 'ASC', 'id' => 'ASC']
            );
        }
        $content = $this->pdf->renderDocument($doc, $settlement, $context);
        $this->audit->log('export', 'document', $doc->id, sprintf('PDF généré pour %s %s', $doc->getTypeLabel(), $doc->number), [
            'number' => $doc->number,
            'format' => 'pdf',
        ]);

        $filename = preg_replace('/[^A-Za-z0-9\-_]/', '_', $doc->number).'.pdf';
        $disposition = $request->query->getBoolean('download') ? 'attachment' : 'inline';

        return new Response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('%s; filename="%s"', $disposition, $filename),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[Route('/documents/{id}/proforma', name: 'app_document_proforma', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function proforma(int $id, Request $request): Response
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->em->getRepository(CommercialDocument::class)->find($id);
        if (!$doc || $doc->company?->id !== $company->id) {
            throw new NotFoundHttpException('Document introuvable.');
        }
        $this->denyPerm('sales.view');
        $this->access->assertDocumentAccess($user, $doc);
        try {
            $this->documents->issueProforma($doc);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_document_show', ['id' => $doc->id]);
        }
        $content = $this->pdf->renderDocument($doc, null, ['proforma' => true]);
        $filename = preg_replace('/[^A-Za-z0-9\-_]/', '_', (string) $doc->proformaNumber).'.pdf';

        return new Response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('%s; filename="%s"', $request->query->getBoolean('download') ? 'attachment' : 'inline', $filename),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[Route('/documents/{id}/relance', name: 'app_document_reminder', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reminder(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $user = $this->currentUser();
        $company = $this->company();
        $this->denyPerm('finance.manage');
        $doc = $this->em->getRepository(CommercialDocument::class)->find($id);
        if (!$doc || $doc->company?->id !== $company->id || $doc->type !== 'invoice') {
            throw new NotFoundHttpException('Facture introuvable.');
        }
        $this->access->assertDocumentAccess($user, $doc);
        if (!in_array($doc->status, ['validated', 'partially_paid'], true)) {
            $this->addFlash('error', 'Seule une facture ouverte (non soldée) peut faire l’objet d’une relance.');

            return $this->back($request, 'app_document_show', ['id' => $doc->id]);
        }
        try {
            $log = $this->reminders->sendReminder(
                $company,
                $doc,
                $user,
                trim((string) $request->request->get('message', '')) ?: null
            );
            $balanceFormatted = number_format($this->invoices->getBalance($doc), AmountService::decimalsFor($company), ',', "\u{202F}");
            if ($log->status === 'failed') {
                $this->addFlash('error', sprintf('Échec de l’envoi de la relance %s : %s', $doc->number, $log->error ?? 'erreur SMTP'));
            } elseif ($log->status === 'logged') {
                $this->addFlash('success', sprintf('Relance %s journalisée pour %s (envoi SMTP désactivé, fichier .eml généré). Solde restant : %s.', $doc->number, $doc->thirdParty?->name, $balanceFormatted.' '.$doc->currency));
            } else {
                $this->addFlash('success', sprintf('Relance envoyée à %s pour la facture %s. Solde restant : %s.', $log->toEmail, $doc->number, $balanceFormatted.' '.$doc->currency));
            }
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->back($request, 'app_document_show', ['id' => $doc->id]);
    }

    #[Route('/documents/{id}/whatsapp', name: 'app_document_whatsapp', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function whatsapp(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $user = $this->currentUser();
        $company = $this->company();
        $this->denyPerm('finance.manage');
        $doc = $this->em->getRepository(CommercialDocument::class)->find($id);
        if (!$doc || $doc->company?->id !== $company->id || $doc->type !== 'invoice') {
            throw new NotFoundHttpException('Facture introuvable.');
        }
        $this->access->assertDocumentAccess($user, $doc);
        try {
            $res = $this->whatsapp->notifyInvoice($company, $doc, $user);
            if ($res['url'] !== null) {
                return $this->redirect($res['url']);
            }
            $this->addFlash($res['log']->status === 'sent' ? 'success' : 'error', $res['log']->status === 'sent'
                ? sprintf('Message WhatsApp envoyé à %s.', $res['log']->toEmail)
                : sprintf('Échec de l’envoi WhatsApp : %s', $res['log']->error ?? 'erreur API'));
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->back($request, 'app_document_show', ['id' => $doc->id]);
    }

    #[Route('/documents/{id}/envoyer', name: 'app_document_send', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function send(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->em->getRepository(CommercialDocument::class)->find($id);
        if (!$doc || $doc->company?->id !== $company->id) {
            throw new NotFoundHttpException('Document introuvable.');
        }
        if ($doc->type !== 'invoice') {
            throw new NotFoundHttpException('Seule une facture peut être envoyée par e-mail.');
        }
        $this->denyPerm('finance.manage');
        $this->access->assertDocumentAccess($user, $doc);
        try {
            $log = $this->reminders->sendInvoice($company, $doc, $user, trim((string) $request->request->get('message', '')) ?: null);
            if ($log->status === 'failed') {
                $this->addFlash('error', sprintf('Échec de l’envoi de la facture %s : %s', $doc->number, $log->error ?? 'erreur SMTP'));
            } elseif ($log->status === 'logged') {
                $this->addFlash('success', sprintf('Facture %s journalisée pour %s (envoi SMTP désactivé, fichier .eml généré).', $doc->number, $doc->thirdParty?->name));
            } else {
                $this->addFlash('success', sprintf('Facture %s envoyée à %s.', $doc->number, $log->toEmail));
            }
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->back($request, 'app_document_show', ['id' => $doc->id]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function viewPermission(string $type): string
    {
        return in_array($type, ['purchase_order', 'receipt'], true) ? 'purchase.view' : 'sales.view';
    }

    private function managePermission(string $type): string
    {
        return in_array($type, ['purchase_order', 'receipt'], true) ? 'purchase.manage' : 'sales.manage';
    }

    private function validatePermission(CommercialDocument $doc): string
    {
        return match ($doc->type) {
            'purchase_order' => 'purchase.validate',
            'receipt' => 'stock.manage',
            'delivery' => 'stock.manage',
            default => 'sales.validate',
        };
    }

    private function requirePerm(string $permission): void
    {
        if (!$this->permissions->can($this->currentUser(), $permission)) {
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('Vous n’avez pas la permission requise pour cette action.');
        }
    }

    private function requireAny(array $permissions): void
    {
        $user = $this->currentUser();
        foreach ($permissions as $permission) {
            if ($this->permissions->can($user, $permission)) {
                return;
            }
        }
        throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('Vous n’avez pas la permission requise pour cette action.');
    }

    private function assertDocumentPermission(User $user, CommercialDocument $doc, string $mode): void
    {
        if ($mode === 'manage') {
            $perm = $this->managePermission($doc->type);
        } elseif ($mode === 'validate') {
            $perm = $this->validatePermission($doc);
        } else {
            $perm = $this->viewPermission($doc->type);
        }
        if (!$this->permissions->can($user, $perm)) {
            if ($mode === 'validate') {
                $this->requireAny([$perm, $doc->isPurchase() ? 'purchase.validate' : 'sales.validate']);
            } else {
                $this->requirePerm($perm);
            }
        }
    }

    private function canCancel(User $user, CommercialDocument $doc): bool
    {
        if ($doc->isCancelled()) {
            return false;
        }
        $cancelAllowed = $doc->isPurchase()
            ? ($this->permissions->can($user, 'purchase.manage') || $this->permissions->can($user, 'sales.cancel'))
            : $this->permissions->can($user, 'sales.cancel');
        if (!$cancelAllowed) {
            return false;
        }
        if ($doc->isDraft()) {
            return true;
        }
        if ($doc->type === 'quote' && in_array($doc->status, ['sent', 'accepted', 'refused'], true)) {
            return !$this->documents->hasActiveChildren($doc);
        }
        if (in_array($doc->type, ['order', 'purchase_order'], true) && $doc->status === 'confirmed') {
            return !$this->documents->hasActiveChildren($doc);
        }

        return false;
    }

    private function canTransform(User $user, CommercialDocument $doc, ?string $targetType): bool
    {
        if (!$targetType) {
            return false;
        }

        return match ($targetType) {
            'order', 'delivery' => $this->permissions->can($user, 'sales.manage'),
            'invoice', 'credit_note' => $this->permissions->can($user, 'sales.validate'),
            'receipt' => $this->permissions->can($user, 'purchase.manage') || $this->permissions->can($user, 'stock.manage'),
            default => false,
        };
    }

    private function isValidDate(string $value): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d instanceof \DateTimeImmutable && $d->format('Y-m-d') === $value;
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} */
    private function resolvePeriod(Request $request): array
    {
        $today = new \DateTimeImmutable('today');
        $rawFrom = trim((string) $request->query->get('date_from', ''));
        $rawTo = trim((string) $request->query->get('date_to', ''));
        $from = $rawFrom !== '' && $this->isValidDate($rawFrom) ? new \DateTimeImmutable($rawFrom) : $today->modify('first day of previous month');
        $to = $rawTo !== '' && $this->isValidDate($rawTo) ? new \DateTimeImmutable($rawTo) : $today;
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [$from, $to];
    }

    private function totalAvailable(Product $product): float
    {
        $levels = $this->em->getRepository(StockLevel::class)->findBy(['product' => $product]);
        $total = 0.0;
        foreach ($levels as $level) {
            $total += $level->getAvailable();
        }

        return round($total, 3);
    }

    private function itemsFromLines(CommercialDocument $doc): array
    {
        $items = [];
        foreach ($doc->lines as $line) {
            $items[] = [
                'product_id' => $line->product?->id,
                'source_line_id' => $line->sourceLine?->id,
                'designation' => $line->designation,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit' => $line->unit,
                'unit_price' => $line->unitPrice,
                'discount_percent' => $line->discountPercent,
                'tax_rate' => $line->taxRate,
                'variant_id' => $line->variant?->id,
                'lot_number' => $line->lotNumber ?? '',
                'expiry_date' => $line->expiryDate ? $line->expiryDate->format('Y-m-d') : '',
                'line_kind' => $line->lineKind,
                'special_reason' => $line->specialReason ?? '',
            ];
        }

        return $items;
    }

    private function formFromEntity(CommercialDocument $doc): array
    {
        $items = [];
        foreach ($doc->lines as $line) {
            $items[] = [
                'product_id' => $line->product?->id,
                'source_line_id' => $line->sourceLine?->id,
                'designation' => $line->designation,
                'description' => $line->description ?? '',
                'quantity' => (string) (float) $line->quantity,
                'unit' => $line->unit,
                'unit_price' => (string) (float) $line->unitPrice,
                'discount_percent' => (string) (float) $line->discountPercent,
                'tax_rate' => (string) (float) $line->taxRate,
                'variant_id' => $line->variant?->id,
                'lot_number' => $line->lotNumber ?? '',
                'expiry_date' => $line->expiryDate ? $line->expiryDate->format('Y-m-d') : '',
                'line_kind' => $line->lineKind,
                'special_reason' => $line->specialReason ?? '',
            ];
        }

        return [
            'third_party_id' => $doc->thirdParty?->id,
            'owner_id' => $doc->owner?->id,
            'warehouse_id' => $doc->warehouse?->id,
            'issue_date' => $doc->issueDate->format('Y-m-d'),
            'due_date' => $doc->dueDate?->format('Y-m-d') ?? '',
            'delivery_date' => $doc->deliveryDate?->format('Y-m-d') ?? '',
            'reference' => $doc->reference ?? '',
            'notes' => $doc->notes ?? '',
            'payment_terms' => $doc->paymentTerms,
            'currency' => $doc->currency,
            'exchange_rate' => (float) $doc->exchangeRate !== 1.0 ? rtrim(rtrim($doc->exchangeRate, '0'), '.') : '',
            'items' => $items,
        ];
    }

    private function formFromRequest(Request $request, CommercialDocument $doc, bool $editableLines): array
    {
        $data = [
            'third_party_id' => $request->request->get('third_party_id') ?: ($doc->thirdParty?->id),
            'owner_id' => $request->request->get('owner_id') ?: null,
            'warehouse_id' => $request->request->get('warehouse_id') ?: ($doc->warehouse?->id),
            'issue_date' => trim((string) $request->request->get('issue_date', '')),
            'due_date' => trim((string) $request->request->get('due_date', '')),
            'delivery_date' => trim((string) $request->request->get('delivery_date', '')),
            'reference' => trim((string) $request->request->get('reference', '')),
            'notes' => trim((string) $request->request->get('notes', '')),
            'payment_terms' => $request->request->get('payment_terms') !== null && $request->request->get('payment_terms') !== '' ? (int) $request->request->get('payment_terms') : null,
            'currency' => strtoupper(trim((string) $request->request->get('currency', ''))),
            'exchange_rate' => trim((string) $request->request->get('exchange_rate', '')),
            'items' => [],
        ];
        if ($editableLines) {
            $postedItems = $request->request->all('items');
            foreach ($postedItems as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $data['items'][] = [
                    'product_id' => !empty($row['product_id']) ? (int) $row['product_id'] : null,
                    'source_line_id' => !empty($row['source_line_id']) ? (int) $row['source_line_id'] : null,
                    'designation' => trim((string) ($row['designation'] ?? '')),
                    'description' => trim((string) ($row['description'] ?? '')),
                    'quantity' => trim((string) ($row['quantity'] ?? '')),
                    'unit' => trim((string) ($row['unit'] ?? 'u')),
                    'unit_price' => trim((string) ($row['unit_price'] ?? '0')),
                    'discount_percent' => trim((string) ($row['discount_percent'] ?? '0')),
                    'tax_rate' => trim((string) ($row['tax_rate'] ?? '')),
                    'variant_id' => !empty($row['variant_id']) ? (int) $row['variant_id'] : null,
                    'lot_number' => trim((string) ($row['lot_number'] ?? '')),
                    'expiry_date' => trim((string) ($row['expiry_date'] ?? '')),
                    'line_kind' => trim((string) ($row['line_kind'] ?? 'standard')),
                    'special_reason' => trim((string) ($row['special_reason'] ?? '')),
                ];
            }
        }

        return $data;
    }

    /** @return array<string, string> */
    private function validateForm(array $form, CommercialDocument $doc, \App\Entity\Company $company, User $user, bool $isNew, bool $editableLines): array
    {
        $errors = [];
        if ($editableLines || $isNew || $doc->parent === null) {
            if (empty($form['third_party_id'])) {
                $errors['third_party_id'] = 'Sélectionnez un tiers.';
            } else {
                $tp = $this->em->getRepository(ThirdParty::class)->find((int) $form['third_party_id']);
                if (!$tp || $tp->company?->id !== $company->id || !$this->access->canAccessThirdParty($user, $tp)) {
                    $errors['third_party_id'] = 'Tiers invalide ou non autorisé.';
                } elseif ($doc->type === 'purchase_order' && !$tp->isSupplier()) {
                    $errors['third_party_id'] = 'Une commande fournisseur doit être adressée à un fournisseur.';
                } elseif (in_array($doc->type, ['quote', 'order'], true) && !$tp->isCustomer()) {
                    $errors['third_party_id'] = 'Un devis ou une commande doit être adressé à un client ou prospect.';
                }
            }
        }
        if ($form['issue_date'] === '' || !$this->isValidDate($form['issue_date'])) {
            $errors['issue_date'] = 'La date du document est obligatoire et doit être valide.';
        }
        foreach (['due_date' => 'd’échéance', 'delivery_date' => 'de livraison prévue'] as $field => $label) {
            if ($form[$field] !== '' && !$this->isValidDate($form[$field])) {
                $errors[$field] = 'La date '.$label.' est invalide.';
            }
        }
        if ($form['payment_terms'] !== null && ($form['payment_terms'] < 0 || $form['payment_terms'] > 365)) {
            $errors['payment_terms'] = 'Le délai de paiement doit être compris entre 0 et 365 jours.';
        }
        if (!empty($form['warehouse_id'])) {
            $warehouse = $this->em->getRepository(Warehouse::class)->find((int) $form['warehouse_id']);
            if (!$warehouse || $warehouse->company?->id !== $company->id) {
                $errors['warehouse_id'] = 'Dépôt invalide.';
            }
        }
        if ($editableLines) {
            $validItems = 0;
            foreach ($form['items'] as $index => $item) {
                $label = 'Ligne '.($index + 1);
                if ($item['designation'] === '' && empty($item['product_id'])) {
                    continue;
                }
                if ($item['designation'] === '') {
                    $errors['items.'.$index] = $label.' : la désignation est obligatoire.';
                    continue;
                }
                if (!is_numeric(str_replace(',', '.', $item['quantity'])) || (float) str_replace(',', '.', $item['quantity']) <= 0) {
                    $errors['items.'.$index] = $label.' : la quantité doit être supérieure à zéro.';
                    continue;
                }
                if (!is_numeric(str_replace(',', '.', $item['unit_price'])) || (float) str_replace(',', '.', $item['unit_price']) < 0) {
                    $errors['items.'.$index] = $label.' : le prix unitaire doit être un nombre positif.';
                    continue;
                }
                if (!is_numeric(str_replace(',', '.', $item['discount_percent'])) || (float) str_replace(',', '.', $item['discount_percent']) < 0 || (float) str_replace(',', '.', $item['discount_percent']) > 100) {
                    $errors['items.'.$index] = $label.' : la remise doit être comprise entre 0 et 100 %.';
                    continue;
                }
                if ($item['tax_rate'] !== '' && (!is_numeric(str_replace(',', '.', $item['tax_rate'])) || (float) str_replace(',', '.', $item['tax_rate']) < 0 || (float) str_replace(',', '.', $item['tax_rate']) > 100)) {
                    $errors['items.'.$index] = $label.' : le taux de TVA doit être compris entre 0 et 100 %.';
                    continue;
                }
                if (!empty($item['product_id'])) {
                    $product = $this->em->getRepository(Product::class)->find((int) $item['product_id']);
                    if (!$product || $product->company?->id !== $company->id) {
                        $errors['items.'.$index] = $label.' : article invalide.';
                        continue;
                    }
                    if (!empty($item['variant_id'])) {
                        $variant = $this->em->getRepository(\App\Entity\ProductVariant::class)->find((int) $item['variant_id']);
                        if (!$variant || $variant->product?->id !== $product->id || !$variant->active) {
                            $errors['items.'.$index] = $label.' : variante invalide pour cet article.';
                            continue;
                        }
                    }
                } elseif (!empty($item['variant_id'])) {
                    $errors['items.'.$index] = $label.' : sélectionnez d’abord un article pour la variante.';
                    continue;
                }
                if (($item['expiry_date'] ?? '') !== '' && !$this->isValidDate($item['expiry_date'])) {
                    $errors['items.'.$index] = $label.' : date de péremption invalide.';
                    continue;
                }
                $validItems++;
            }
            if ($validItems === 0 && !isset($errors['items.0']) && !$errors) {
                $errors['items'] = 'Ajoutez au moins une ligne au document.';
            }
        }

        return $errors;
    }
}
