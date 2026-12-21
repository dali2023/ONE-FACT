<?php

namespace App\Controller;

use App\Entity\CommercialDocument;
use App\Entity\Contract;
use App\Entity\Product;
use App\Entity\ThirdParty;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\ContractService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Contrats de facturation périodique. */
class ContractController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly ContractService $contracts,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/ventes/contrats', name: 'app_contracts', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyPerm('sales.view');
        $today = new \DateTimeImmutable('today');
        $rows = $this->em->getRepository(Contract::class)->findBy(['company' => $this->company()], ['nextInvoiceDate' => 'ASC']);

        return $this->renderPage('contract/index.html.twig', [
            'rows' => $rows, 'today' => $today,
            'canManage' => $this->permissions->can($this->currentUser(), 'sales.manage'),
            'canRun' => $this->permissions->can($this->currentUser(), 'sales.validate'),
        ], 'sales_contracts');
    }

    #[Route('/ventes/contrats/nouveau', name: 'app_contract_new', methods: ['GET', 'POST'])]
    #[Route('/ventes/contrats/{id}/modifier', name: 'app_contract_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function form(Request $request, ?int $id = null): Response
    {
        $this->denyPerm('sales.manage');
        $company = $this->company();
        $contract = $id ? $this->find($id) : null;
        $customers = array_values(array_filter(
            $this->em->getRepository(ThirdParty::class)->findBy(['company' => $company], ['name' => 'ASC']),
            static fn (ThirdParty $t) => $t->isCustomer(),
        ));
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $b = $request->request;
            try {
                $customer = $this->em->getRepository(ThirdParty::class)->find((int) $b->get('customer_id', 0)) ?? throw new \DomainException('Choisissez un client.');
                $saved = $this->contracts->save($company, $this->currentUser(), $customer, [
                    'title' => $b->get('title'), 'frequency' => $b->get('frequency'), 'start_date' => $b->get('start_date'), 'end_date' => $b->get('end_date'),
                    'payment_terms' => $b->get('payment_terms'), 'auto_validate' => $b->getBoolean('auto_validate'), 'active' => $b->getBoolean('active'), 'notes' => $b->get('notes'),
                ], $this->postedLines($request), $contract);
                $this->addFlash('success', sprintf('Contrat %s enregistré.', $saved->number));

                return $this->redirectToRoute('app_contract_show', ['id' => $saved->id]);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            }
        }
        $lines = [];
        if ($request->isMethod('POST')) {
            $lines = $this->postedLines($request);
        } elseif ($contract) {
            foreach ($contract->lines as $l) {
                $lines[] = ['product_id' => $l->product?->id, 'designation' => $l->designation, 'quantity' => (float) $l->quantity, 'unit_price' => (float) $l->unitPrice, 'discount' => (float) $l->discountPercent, 'tax_rate' => (float) $l->taxRate];
            }
        }
        while (count($lines) < 4) {
            $lines[] = [];
        }

        return $this->renderPage('contract/form.html.twig', [
            'contract' => $contract, 'customers' => $customers, 'lines' => $lines, 'error' => $error, 'frequencies' => Contract::FREQUENCIES,
            'products' => $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']),
            'post' => $request->isMethod('POST') ? $request->request->all() : null,
        ], 'sales_contracts');
    }

    /** @return list<array<string, mixed>> */
    private function postedLines(Request $request): array
    {
        $b = $request->request;
        $f = static fn (mixed $v) => (float) str_replace([',', ' '], ['.', ''], (string) $v);
        $out = [];
        foreach ((array) $b->all('qty') as $i => $q) {
            $out[] = [
                'product_id' => (int) ($b->all('product')[$i] ?? 0) ?: null, 'designation' => (string) ($b->all('designation')[$i] ?? ''),
                'quantity' => $f($q), 'unit_price' => $f($b->all('price')[$i] ?? 0), 'discount' => $f($b->all('discount')[$i] ?? 0), 'tax_rate' => $f($b->all('tax')[$i] ?? 0),
            ];
        }

        return $out;
    }

    #[Route('/ventes/contrats/{id}', name: 'app_contract_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): Response
    {
        $this->denyPerm('sales.view');
        $contract = $this->find($id);
        $invoices = $this->em->getRepository(CommercialDocument::class)->findBy(['contract' => $contract], ['id' => 'DESC']);
        $u = $this->currentUser();

        return $this->renderPage('contract/show.html.twig', [
            'contract' => $contract, 'invoices' => $invoices,
            'canManage' => $this->permissions->can($u, 'sales.manage'),
            'canRun' => $this->permissions->can($u, 'sales.manage'),
        ], 'sales_contracts');
    }

    #[Route('/ventes/contrats/{id}/facturer', name: 'app_contract_invoice', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function invoice(Request $request, int $id): Response
    {
        $this->denyPerm('sales.manage');
        $this->checkCsrf($request);
        $contract = $this->find($id);
        try {
            $invoice = $this->contracts->invoiceNow($contract, $this->currentUser());
            $this->addFlash('success', sprintf('Facture %s générée pour l’échéance du contrat.', $invoice->number));

            return $this->redirectToRoute('app_document_show', ['id' => $invoice->id]);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_contract_show', ['id' => $id]);
    }

    #[Route('/ventes/contrats/{id}/basculer', name: 'app_contract_toggle', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function toggle(Request $request, int $id): Response
    {
        $this->denyPerm('sales.manage');
        $this->checkCsrf($request);
        $contract = $this->find($id);
        $contract->active = !$contract->active;
        $this->em->flush();
        $this->audit->log('update', 'contract', $contract->id, sprintf('Contrat %s %s', $contract->number, $contract->active ? 'réactivé' : 'suspendu'));

        return $this->redirectToRoute('app_contract_show', ['id' => $id]);
    }

    private function find(int $id): Contract
    {
        $c = $this->em->getRepository(Contract::class)->find($id);
        if (!$c || $c->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Contrat introuvable.');
        }

        return $c;
    }
}
