<?php

namespace App\Controller;

use App\Entity\CommercialDocument;
use App\Entity\Product;
use App\Entity\SupplierInvoice;
use App\Entity\ThirdParty;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\SupplierInvoiceService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Factures fournisseurs avec rapprochement 3 voies (commande / réception / facture). */
class SupplierInvoiceController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly SupplierInvoiceService $service,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    private function denyView(): void
    {
        $u = $this->currentUser();
        if (!$this->permissions->can($u, 'purchase.view') && !$this->permissions->can($u, 'finance.view')) {
            throw new AccessDeniedHttpException('Accès refusé.');
        }
    }

    #[Route('/achats/factures', name: 'app_supplier_invoices', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyView();
        $criteria = ['company' => $this->company()];
        $status = (string) $request->query->get('status', '');
        if (isset(SupplierInvoice::STATUS_LABELS[$status])) {
            $criteria['status'] = $status;
        }
        $rows = $this->em->getRepository(SupplierInvoice::class)->findBy($criteria, ['id' => 'DESC'], 200);
        $open = 0.0;
        foreach ($rows as $r) {
            if (in_array($r->status, ['approved', 'partially_paid'], true)) {
                $open += $r->getBalance();
            }
        }
        $u = $this->currentUser();

        return $this->renderPage('supplier_invoice/index.html.twig', [
            'rows' => $rows, 'status' => $status, 'statuses' => SupplierInvoice::STATUS_LABELS, 'open' => $open,
            'canManage' => $this->permissions->can($u, 'purchase.manage'),
        ], 'supplier_invoices');
    }

    #[Route('/achats/factures/nouvelle', name: 'app_supplier_invoice_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyPerm('purchase.manage');

        return $this->form($request, null);
    }

    #[Route('/achats/factures/{id}/modifier', name: 'app_supplier_invoice_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, int $id): Response
    {
        $this->denyPerm('purchase.manage');
        $invoice = $this->find($id);
        if (!$invoice->isEditable()) {
            $this->addFlash('error', 'Cette facture n’est plus modifiable.');

            return $this->redirectToRoute('app_supplier_invoice_show', ['id' => $id]);
        }

        return $this->form($request, $invoice);
    }

    private function form(Request $request, ?SupplierInvoice $invoice): Response
    {
        $company = $this->company();
        $error = null;
        $suppliers = $this->em->getRepository(ThirdParty::class)->findBy(['company' => $company, 'type' => 'supplier'], ['name' => 'ASC']);

        // État du formulaire : requête (POST ou rechargement) > facture existante > commande passée en paramètre.
        $q = $request->isMethod('POST') ? $request->request : $request->query;
        $orderId = (int) $q->get('order_id', $q->get('po', $invoice?->purchaseOrder?->id ?? 0));
        $order = $orderId ? $this->em->getRepository(CommercialDocument::class)->find($orderId) : null;
        if ($order && ($order->company?->id !== $company->id || $order->type !== 'purchase_order')) {
            $order = null;
        }
        $supplierId = (int) $q->get('supplier_id', $order?->thirdParty?->id ?? $invoice?->supplier?->id ?? 0);
        $supplier = null;
        foreach ($suppliers as $s) {
            if ($s->id === $supplierId) {
                $supplier = $s;
            }
        }
        if ($order && $supplier && $order->thirdParty?->id !== $supplier->id) {
            $order = null;
        }

        if ($request->isMethod('POST') && $request->request->get('op') === 'save') {
            $this->checkCsrf($request);
            try {
                if (!$supplier) {
                    throw new \DomainException('Choisissez un fournisseur.');
                }
                $saved = $this->service->save($company, $this->currentUser(), $supplier, [
                    'supplier_reference' => $request->request->get('supplier_reference'),
                    'invoice_date' => $request->request->get('invoice_date'),
                    'due_date' => $request->request->get('due_date'),
                    'notes' => $request->request->get('notes'),
                    'order_id' => $order?->id,
                ], $this->postedLines($request), $invoice);
                $this->addFlash($saved->matchStatus === 'discrepancy' ? 'warning' : 'success', sprintf('Facture %s enregistrée — rapprochement : %s.', $saved->number, $saved->getMatchLabel()));

                return $this->redirectToRoute('app_supplier_invoice_show', ['id' => $saved->id]);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            }
        }

        // Lignes affichées
        if ($request->isMethod('POST')) {
            $lines = $this->postedLines($request);
        } elseif ($invoice) {
            $lines = [];
            foreach ($invoice->lines as $l) {
                $lines[] = ['order_line_id' => $l->orderLine?->id, 'product_id' => $l->product?->id, 'designation' => $l->designation, 'quantity' => (float) $l->quantity, 'unit_price' => (float) $l->unitPrice, 'tax_rate' => (float) $l->taxRate];
            }
        } elseif ($order) {
            $lines = $this->service->proposedLines($order);
        } else {
            $lines = [];
        }
        while (count($lines) < ($order ? count($lines) : 5)) {
            $lines[] = [];
        }
        $orders = $supplier ? $this->em->getRepository(CommercialDocument::class)->findBy(['company' => $company, 'type' => 'purchase_order', 'thirdParty' => $supplier, 'status' => ['confirmed', 'partially_received', 'received']], ['id' => 'DESC']) : [];

        return $this->renderPage('supplier_invoice/form.html.twig', [
            'invoice' => $invoice, 'suppliers' => $suppliers, 'supplier' => $supplier, 'order' => $order, 'orders' => $orders, 'lines' => $lines,
            'products' => $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']),
            'error' => $error,
            'form' => [
                'supplier_reference' => (string) ($request->isMethod('POST') ? $request->request->get('supplier_reference') : ($invoice?->supplierReference ?? '')),
                'invoice_date' => (string) ($request->isMethod('POST') ? $request->request->get('invoice_date') : ($invoice?->invoiceDate->format('Y-m-d') ?? date('Y-m-d'))),
                'due_date' => (string) ($request->isMethod('POST') ? $request->request->get('due_date') : ($invoice?->dueDate?->format('Y-m-d') ?? '')),
                'notes' => (string) ($request->isMethod('POST') ? $request->request->get('notes') : ($invoice?->notes ?? '')),
            ],
        ], 'supplier_invoices');
    }

    /** @return list<array<string, mixed>> */
    private function postedLines(Request $request): array
    {
        $b = $request->request;
        $f = static fn (mixed $v) => (float) str_replace([',', ' '], ['.', ''], (string) $v);
        $ol = (array) $b->all('order_line');
        $pr = (array) $b->all('product');
        $de = (array) $b->all('designation');
        $qt = (array) $b->all('qty');
        $up = (array) $b->all('price');
        $tx = (array) $b->all('tax');
        $out = [];
        foreach ($qt as $i => $q) {
            $out[] = ['order_line_id' => (int) ($ol[$i] ?? 0) ?: null, 'product_id' => (int) ($pr[$i] ?? 0) ?: null, 'designation' => (string) ($de[$i] ?? ''), 'quantity' => $f($q), 'unit_price' => $f($up[$i] ?? 0), 'tax_rate' => $f($tx[$i] ?? 0)];
        }

        return $out;
    }

    #[Route('/achats/factures/{id}', name: 'app_supplier_invoice_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): Response
    {
        $this->denyView();
        $invoice = $this->find($id);
        $u = $this->currentUser();
        $rows = [];
        foreach ($invoice->lines as $l) {
            $ol = $l->orderLine;
            $rows[] = [
                'line' => $l,
                'ordered' => $ol ? (float) $ol->quantity : null,
                'received' => $ol ? $this->service->receivedQuantity($ol) : null,
                'before' => $ol ? $this->service->invoicedQuantity($ol, $invoice) : null,
                'orderPrice' => $ol ? $this->service->orderNetPrice($ol) : null,
            ];
        }

        return $this->renderPage('supplier_invoice/show.html.twig', [
            'invoice' => $invoice, 'rows' => $rows,
            'canManage' => $this->permissions->can($u, 'purchase.manage'),
            'canValidate' => $this->permissions->can($u, 'purchase.validate') || $this->permissions->canOverrideControls($u),
            'canOverride' => $this->permissions->canOverrideControls($u),
            'canPay' => $this->permissions->can($u, 'finance.manage') || $this->permissions->canOverrideControls($u),
        ], 'supplier_invoices');
    }

    private function opDate(Request $request): ?\DateTimeImmutable
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->request->get('date', ''));

        return $d ?: null;
    }

    #[Route('/achats/factures/{id}/action', name: 'app_supplier_invoice_action', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function action(Request $request, int $id): Response
    {
        $this->checkCsrf($request);
        $this->denyView();
        $invoice = $this->find($id);
        $user = $this->currentUser();
        $op = (string) $request->request->get('op', '');
        try {
            match ($op) {
                'submit' => $this->guard('purchase.manage') ?? $this->service->submit($invoice, $user),
                'rematch' => $this->guard('purchase.manage') ?? $this->service->rematch($invoice, $user),
                'approve' => $this->guardValidate() ?? $this->service->approve($invoice, $user, trim((string) $request->request->get('reason', '')) ?: null),
                'cancel' => $this->guard('purchase.manage') ?? $this->service->cancel($invoice, $user, (string) $request->request->get('reason', '')),
                'pay' => $this->guardPay() ?? $this->service->pay($invoice, $user, (float) str_replace(',', '.', (string) $request->request->get('amount', '0')), trim((string) $request->request->get('reference', '')) ?: null, $this->opDate($request)),
                'credit' => $this->guardPay() ?? $this->service->applyCredit($invoice, $user, (float) str_replace(',', '.', (string) $request->request->get('amount', '0')), (string) $request->request->get('reason', ''), trim((string) $request->request->get('reference', '')) ?: null, $this->opDate($request)),
                'unpay' => $this->guardPay() ?? $this->service->reversePayment($invoice, $user, (float) str_replace(',', '.', (string) $request->request->get('amount', '0')), (string) $request->request->get('reason', ''), $this->opDate($request)),
                default => throw new \DomainException('Action inconnue.'),
            };
            $this->addFlash('success', match ($op) {
                'submit' => $invoice->status === 'to_review' ? 'Facture mise en arbitrage : des écarts de rapprochement ont été détectés.' : 'Facture conforme : bon à payer.',
                'rematch' => 'Rapprochement recalculé.', 'approve' => 'Bon à payer accordé.', 'cancel' => 'Facture annulée.', 'credit' => 'Avoir fournisseur enregistré.', 'unpay' => 'Règlement annulé.', default => 'Règlement enregistré.',
            });
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_supplier_invoice_show', ['id' => $id]);
    }

    private function guard(string $perm): null
    {
        $this->denyPerm($perm);

        return null;
    }

    private function guardValidate(): null
    {
        $u = $this->currentUser();
        if (!$this->permissions->can($u, 'purchase.validate') && !$this->permissions->canOverrideControls($u)) {
            throw new AccessDeniedHttpException('Vous ne pouvez pas valider les factures fournisseurs.');
        }

        return null;
    }

    private function guardPay(): null
    {
        $u = $this->currentUser();
        if (!$this->permissions->can($u, 'finance.manage') && !$this->permissions->canOverrideControls($u)) {
            throw new AccessDeniedHttpException('Vous ne pouvez pas enregistrer de règlement fournisseur.');
        }

        return null;
    }

    private function find(int $id): SupplierInvoice
    {
        $i = $this->em->getRepository(SupplierInvoice::class)->find($id);
        if (!$i || $i->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Facture fournisseur introuvable.');
        }

        return $i;
    }
}
