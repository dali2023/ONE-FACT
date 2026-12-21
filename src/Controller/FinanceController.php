<?php

namespace App\Controller;

use App\Entity\AuditLog;
use App\Entity\BankStatementLine;
use App\Entity\CommercialDocument;
use App\Entity\Payment;
use App\Entity\PaymentAllocation;
use App\Entity\ThirdParty;
use App\Service\AccessService;
use App\Service\AmountService;
use App\Service\AuditService;
use App\Service\InvoiceService;
use App\Service\PaymentService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class FinanceController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly PaymentService $payments,
        private readonly InvoiceService $invoices,
        private readonly \App\Service\PdfService $pdf,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/finance/reglements', name: 'app_finance_payments', methods: ['GET'])]
    public function payments(Request $request): Response
    {
        $this->denyPerm('finance.view');
        $user = $this->currentUser();
        $company = $this->company();
        $q = trim((string) $request->query->get('q', ''));
        $method = (string) $request->query->get('method', '');
        $dateFrom = trim((string) $request->query->get('date_from', ''));
        $dateTo = trim((string) $request->query->get('date_to', ''));
        $page = max(1, $this->inputInt($request, 'page', 1));
        $perPage = 12;

        $base = $this->em->createQueryBuilder()->from(Payment::class, 'p')
            ->join('p.thirdParty', 't')
            ->andWhere('p.company = :company')->setParameter('company', $company);
        if ($this->access->isScopedToOwn($user)) {
            $base->andWhere('t.owner = :me')->setParameter('me', $user);
        }
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $base->andWhere('LOWER(p.number) LIKE :q OR LOWER(COALESCE(p.reference, \'\')) LIKE :q OR LOWER(t.name) LIKE :q OR LOWER(COALESCE(p.notes, \'\')) LIKE :q')
                ->setParameter('q', $term);
        }
        if ($method !== '' && isset(Payment::METHODS[$method])) {
            $base->andWhere('p.method = :method')->setParameter('method', $method);
        }
        if ($dateFrom !== '' && $this->isValidDate($dateFrom)) {
            $base->andWhere('p.date >= :from')->setParameter('from', new \DateTimeImmutable($dateFrom));
        }
        if ($dateTo !== '' && $this->isValidDate($dateTo)) {
            $base->andWhere('p.date <= :to')->setParameter('to', new \DateTimeImmutable($dateTo));
        }

        $summary = (clone $base)->select('COUNT(p.id)', 'COALESCE(SUM(p.amount), 0)')->getQuery()->getSingleResult();
        $total = (int) $summary[1];
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);

        /** @var list<Payment> $rows */
        $rows = $base->select('p', 't', 'a', 'i', 'u')->leftJoin('p.allocations', 'a')->leftJoin('a.document', 'i')->leftJoin('p.createdBy', 'u')
            ->orderBy('p.date', 'DESC')->addOrderBy('p.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

        $monthStart = new \DateTimeImmutable('first day of this month');
        $monthTotal = (float) $this->em->createQueryBuilder()->select('COALESCE(SUM(p.amount), 0)')->from(Payment::class, 'p')
            ->andWhere('p.company = :company')->andWhere('p.date >= :start')
            ->setParameter('company', $company)->setParameter('start', $monthStart)
            ->getQuery()->getSingleScalarResult();

        // Répartition par mode de paiement
        $methodRows = (clone $base)->select('p.method', 'COUNT(p.id)', 'COALESCE(SUM(p.amount), 0)')->groupBy('p.method')->orderBy('p.method', 'ASC')->getQuery()->getResult();
        $byMethod = [];
        foreach ($methodRows as $row) {
            $byMethod[(string) $row['method']] = ['count' => (int) $row[1], 'amount' => (float) $row[2]];
        }

        return $this->renderPage('finance/payments.html.twig', [
            'payments' => $rows,
            'q' => $q,
            'method' => $method,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'methods' => Payment::METHODS,
            'byMethod' => $byMethod,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'tolerance' => AmountService::tolerance($company),
            'kpis' => [
                'filtered_total' => AmountService::roundForCompany($company, (float) $summary[2]),
                'filtered_count' => $total,
                'month_total' => AmountService::roundForCompany($company, $monthTotal),
            ],
        ], 'finance_payments');
    }

    #[Route('/finance/reglements/nouveau', name: 'app_finance_payment_new', methods: ['GET', 'POST'])]
    public function paymentForm(Request $request): Response
    {
        $this->denyPerm('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();

        $form = [
            'third_party_id' => $this->inputInt($request, 'third_party') ?: null,
            'amount' => '',
            'date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
            'method' => 'virement',
            'reference' => '',
            'notes' => '',
            'allocations' => [],
        ];
        if ($this->inputInt($request, 'invoice')) {
            $prefillInvoice = $this->em->getRepository(CommercialDocument::class)->find($this->inputInt($request, 'invoice'));
            $tolerance = AmountService::tolerance($company);
            $decimals = AmountService::decimalsFor($company);
            if ($prefillInvoice && $prefillInvoice->company?->id === $company->id && $prefillInvoice->type === 'invoice' && in_array($prefillInvoice->status, ['validated', 'partially_paid'], true) && $this->invoices->getBalance($prefillInvoice) > $tolerance) {
                $balanceStr = AmountService::toInputString($company, $this->invoices->getBalance($prefillInvoice));
                $form['third_party_id'] = $prefillInvoice->thirdParty?->id;
                $form['allocations'] = [$prefillInvoice->id => $balanceStr];
                $form['amount'] = $balanceStr;
                $form['reference'] = $prefillInvoice->number;
            }
        } elseif ($this->inputInt($request, 'delivery')) {
            $prefillDelivery = $this->em->getRepository(CommercialDocument::class)->find($this->inputInt($request, 'delivery'));
            if ($prefillDelivery && $prefillDelivery->company?->id === $company->id && $prefillDelivery->type === 'delivery' && $prefillDelivery->status === 'validated') {
                $payable = $this->invoices->getDeliveryPayableAmount($prefillDelivery);
                if ($payable > AmountService::tolerance($company) && $prefillDelivery->thirdParty && $this->access->canAccessThirdParty($user, $prefillDelivery->thirdParty)) {
                    $payableStr = AmountService::toInputString($company, $payable);
                    $form['third_party_id'] = $prefillDelivery->thirdParty->id;
                    $form['allocations'] = [$prefillDelivery->id => $payableStr];
                    $form['amount'] = $payableStr;
                    $form['reference'] = $prefillDelivery->number;
                }
            }
        }

        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $postedAllocations = $request->request->all('allocations');
            $allocations = [];
            foreach ($postedAllocations as $invoiceId => $raw) {
                $raw = trim((string) $raw);
                if ($raw === '' || !is_numeric(str_replace(',', '.', $raw))) {
                    continue;
                }
                $allocations[(int) $invoiceId] = $raw;
            }
            $form = [
                'third_party_id' => $this->inputInt($request, 'third_party_id', 0, true) ?: null,
                'amount' => trim((string) $request->request->get('amount', '')),
                'date' => trim((string) $request->request->get('date', '')),
                'method' => (string) $request->request->get('method', 'virement'),
                'reference' => trim((string) $request->request->get('reference', '')),
                'bank_account_id' => (int) $request->request->get('bank_account_id', 0),
                'notes' => trim((string) $request->request->get('notes', '')),
                'allocations' => $request->request->all('allocations'),
            ];
            $tp = $form['third_party_id'] ? $this->em->getRepository(ThirdParty::class)->find($form['third_party_id']) : null;
            if (!$tp || $tp->company?->id !== $company->id) {
                $errors['third_party_id'] = 'Sélectionnez un client.';
            } elseif (!$tp->isCustomer()) {
                $errors['third_party_id'] = 'Un règlement client doit être rattaché à un client ou prospect.';
            }
            if (!is_numeric(str_replace(',', '.', $form['amount'])) || (float) str_replace(',', '.', $form['amount']) <= 0) {
                $errors['amount'] = 'Le montant doit être supérieur à zéro.';
            }
            if (!isset(Payment::METHODS[$form['method']]) || $form['method'] === 'fidelite') {
                $errors['method'] = 'Mode de règlement invalide.';
            }
            if ($form['date'] === '' || !$this->isValidDate($form['date'])) {
                $errors['date'] = 'La date de règlement est invalide.';
            }
            if (!$errors) {
                try {
                    /** @var ThirdParty $tp */
                    $payment = $this->payments->recordPayment($company, $tp, $user, $form, $allocations);
                    $this->addFlash('success', sprintf('Règlement %s enregistré pour %s (%s).', $payment->number, $tp->name, number_format((float) $payment->amount, AmountService::decimalsFor($company), ',', "\u{202F}").' '.$company->currency));

                    return $this->redirectToRoute('app_finance_payment_show', ['id' => $payment->id]);
                } catch (\DomainException $e) {
                    $errors['_global'] = $e->getMessage();
                }
            }
        }

        $thirdParties = $this->em->createQueryBuilder()->select('t')->from(ThirdParty::class, 't')
            ->andWhere('t.company = :company')->andWhere('t.type IN (:types)')
            ->setParameter('company', $company)->setParameter('types', ['customer', 'prospect'])
            ->orderBy('t.name', 'ASC')->getQuery()->getResult();

        $selectedThirdParty = null;
        $openInvoices = [];
        $openDeliveries = [];
        if ($form['third_party_id']) {
            $selectedThirdParty = $this->em->getRepository(ThirdParty::class)->find($form['third_party_id']);
            if ($selectedThirdParty && $selectedThirdParty->company?->id === $company->id && $selectedThirdParty->isCustomer()) {
                foreach ($this->invoices->getOpenInvoices($selectedThirdParty) as $invoice) {
                    $openInvoices[] = [
                        'invoice' => $invoice,
                        'balance' => $this->invoices->getBalance($invoice),
                        'daysOverdue' => $this->invoices->getDaysOverdue($invoice),
                    ];
                }
                foreach ($this->invoices->getPayableDeliveries($selectedThirdParty) as $row) {
                    if ($row['payable'] > AmountService::tolerance($company)) {
                        $openDeliveries[] = $row;
                    }
                }
            } else {
                $selectedThirdParty = null;
            }
        }

        return $this->renderPage('finance/payment_form.html.twig', [
            'form' => $form,
            'errors' => $errors,
            'thirdParties' => $thirdParties,
            'selectedThirdParty' => $selectedThirdParty,
            'openInvoices' => $openInvoices,
            'openDeliveries' => $openDeliveries,
            'methods' => array_diff_key(Payment::METHODS, ['fidelite' => 1]),
            'tolerance' => AmountService::tolerance($company),
        ], 'finance_payments');
    }

    #[Route('/finance/reglements/{id}', name: 'app_finance_payment_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function paymentShow(int $id): Response
    {
        $this->denyPerm('finance.view');
        $user = $this->currentUser();
        $company = $this->company();
        $payment = $this->em->getRepository(Payment::class)->find($id);
        if (!$payment || $payment->company?->id !== $company->id) {
            throw new NotFoundHttpException('Règlement introuvable.');
        }
        $this->access->assertPaymentAccess($user, $payment);
        $allocations = $this->em->createQueryBuilder()->select('a', 'd')->from(PaymentAllocation::class, 'a')
            ->join('a.document', 'd')->andWhere('a.payment = :payment')->setParameter('payment', $payment)
            ->orderBy('d.dueDate', 'ASC')->addOrderBy('a.id', 'ASC')->getQuery()->getResult();
        $logs = $this->em->getRepository(AuditLog::class)->findBy(
            ['entityType' => 'payment', 'entityId' => $payment->id],
            ['createdAt' => 'DESC'],
            10
        );

        return $this->renderPage('finance/payment_show.html.twig', [
            'payment' => $payment,
            'allocations' => $allocations,
            'logs' => $logs,
            'canManage' => $this->permissions->can($user, 'finance.manage'),
            'tolerance' => AmountService::tolerance($company),
        ], 'finance_payments');
    }

    #[Route('/finance/echeances', name: 'app_finance_receivables', methods: ['GET'])]
    public function receivables(Request $request): Response
    {
        $this->denyPerm('finance.view');
        $user = $this->currentUser();
        $company = $this->company();
        $q = trim((string) $request->query->get('q', ''));
        $bucket = (string) $request->query->get('bucket', 'all');
        $allowedBuckets = ['all', 'not_due', '1_30', '31_60', '61_90', '90_plus', 'overdue'];
        if (!in_array($bucket, $allowedBuckets, true)) {
            $bucket = 'all';
        }
        $page = max(1, $this->inputInt($request, 'page', 1));
        $perPage = 12;

        $aging = $this->invoices->getAging($company, $this->access->isScopedToOwn($user) ? $user : null);
        $rows = [];
        $overdueTotal = 0.0;
        $overdueCount = 0;
        foreach ($aging['invoices'] as $row) {
            $days = $row['daysOverdue'];
            $rowBucket = $days <= 0 ? 'not_due' : ($days <= 30 ? '1_30' : ($days <= 60 ? '31_60' : ($days <= 90 ? '61_90' : '90_plus')));
            $row['bucket'] = $rowBucket;
            if ($days > 0) {
                $overdueTotal += $row['balance'];
                $overdueCount++;
            }
            $invoice = $row['invoice'];
            if ($bucket === 'overdue' && $days <= 0) {
                continue;
            }
            if ($bucket !== 'all' && $bucket !== 'overdue' && $rowBucket !== $bucket) {
                continue;
            }
            if ($q !== '') {
                $needle = mb_strtolower($q);
                if (!str_contains(mb_strtolower($invoice->number.' '.($invoice->thirdParty?->name ?? '').' '.($invoice->thirdParty?->code ?? '')), $needle)) {
                    continue;
                }
            }
            $rows[] = $row;
        }
        $total = count($rows);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $pageRows = array_slice($rows, ($page - 1) * $perPage, $perPage);

        // Relances déjà enregistrées pour les factures de la page
        $reminders = [];
        $invoiceIds = array_map(fn ($row) => $row['invoice']->id, $pageRows);
        if ($invoiceIds) {
            $logs = $this->em->createQueryBuilder()->select('l')->from(AuditLog::class, 'l')
                ->andWhere('l.entityType = :type')->andWhere('l.action = :action')->andWhere('l.entityId IN (:ids)')
                ->setParameter('type', 'invoice')->setParameter('action', 'reminder')->setParameter('ids', $invoiceIds)
                ->orderBy('l.createdAt', 'DESC')->getQuery()->getResult();
            foreach ($logs as $log) {
                $reminders[$log->entityId]['count'] = ($reminders[$log->entityId]['count'] ?? 0) + 1;
                $reminders[$log->entityId]['last'] = $reminders[$log->entityId]['last'] ?? $log->createdAt;
            }
        }

        $bucketCounts = ['all' => 0, 'not_due' => 0, '1_30' => 0, '31_60' => 0, '61_90' => 0, '90_plus' => 0, 'overdue' => 0];
        foreach ($aging['invoices'] as $row) {
            $days = $row['daysOverdue'];
            $rowBucket = $days <= 0 ? 'not_due' : ($days <= 30 ? '1_30' : ($days <= 60 ? '31_60' : ($days <= 90 ? '61_90' : '90_plus')));
            $bucketCounts['all']++;
            $bucketCounts[$rowBucket]++;
            if ($days > 0) {
                $bucketCounts['overdue']++;
            }
        }

        $bucketLabels = [
            'all' => 'Toutes',
            'not_due' => 'Non échues',
            '1_30' => '1 à 30 jours',
            '31_60' => '31 à 60 jours',
            '61_90' => '61 à 90 jours',
            '90_plus' => 'Plus de 90 jours',
            'overdue' => 'Échues',
        ];

        return $this->renderPage('finance/receivables.html.twig', [
            'rows' => $pageRows,
            'reminders' => $reminders,
            'buckets' => $aging['buckets'],
            'agingTotal' => $aging['total'],
            'bucketCounts' => $bucketCounts,
            'bucketLabels' => $bucketLabels,
            'bucket' => $bucket,
            'q' => $q,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'kpis' => [
                'total' => $aging['total'],
                'overdue_total' => AmountService::roundForCompany($company, $overdueTotal),
                'overdue_count' => $overdueCount,
                'overdue_rate' => $aging['total'] > 0 ? round($overdueTotal / $aging['total'] * 100, 1) : 0.0,
            ],
        ], 'finance_receivables');
    }

    /** Reçu / quittance de règlement client (PDF). */
    #[Route('/finance/reglements/{id}/recu', name: 'app_finance_payment_receipt', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function paymentReceipt(int $id, Request $request): Response
    {
        $this->denyPerm('finance.view');
        $user = $this->currentUser();
        $company = $this->company();
        $payment = $this->em->getRepository(Payment::class)->find($id);
        if (!$payment || $payment->company?->id !== $company->id) {
            throw new NotFoundHttpException('Règlement introuvable.');
        }
        $this->access->assertPaymentAccess($user, $payment);
        if ($payment->status === 'cancelled') {
            $this->addFlash('error', 'Un règlement annulé ne donne pas lieu à un reçu.');

            return $this->redirectToRoute('app_finance_payment_show', ['id' => $payment->id]);
        }
        $allocations = $this->em->createQueryBuilder()->select('a', 'd')->from(PaymentAllocation::class, 'a')
            ->join('a.document', 'd')->andWhere('a.payment = :payment')->setParameter('payment', $payment)
            ->orderBy('d.issueDate', 'ASC')->addOrderBy('a.id', 'ASC')->getQuery()->getResult();
        $allocated = 0.0;
        foreach ($allocations as $a) {
            $allocated += (float) $a->amount;
        }
        $content = $this->pdf->renderTemplate('finance/payment_receipt_pdf.html.twig', [
            'payment' => $payment, 'company' => $company, 'allocations' => $allocations,
            'allocated' => $allocated, 'unallocated' => max(0.0, (float) $payment->amount - $allocated), 'generatedAt' => new \DateTimeImmutable(),
        ], 'portrait');
        $this->audit->log('export', 'payment', $payment->id, sprintf('Reçu PDF du règlement %s', $payment->number));

        return new Response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('%s; filename="%s"', $request->query->getBoolean('download') ? 'attachment' : 'inline', preg_replace('/[^A-Za-z0-9\-_]/', '_', 'Recu_'.$payment->number).'.pdf'),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[Route('/finance/reglements/{id}/modifier', name: 'app_finance_payment_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function paymentEdit(int $id, Request $request): Response
    {
        $this->denyPerm('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $payment = $this->em->getRepository(Payment::class)->find($id);
        if (!$payment || $payment->company?->id !== $company->id) {
            throw new NotFoundHttpException('Règlement introuvable.');
        }
        $this->access->assertPaymentAccess($user, $payment);
        if ($payment->isCancelled()) {
            $this->addFlash('error', 'Un règlement annulé ne peut plus être modifié.');

            return $this->redirectToRoute('app_finance_payment_show', ['id' => $payment->id]);
        }
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $data = [
                'method' => (string) $request->request->get('method', $payment->method),
                'date' => trim((string) $request->request->get('date', $payment->date->format('Y-m-d'))),
                'amount' => trim((string) $request->request->get('amount', (string) $payment->amount)),
                'reference' => trim((string) $request->request->get('reference', '')),
                'notes' => trim((string) $request->request->get('notes', '')),
                'bank_reference' => trim((string) $request->request->get('bank_reference', '')),
                'edit_reason' => trim((string) $request->request->get('edit_reason', '')),
            ];
            if (!isset(Payment::METHODS[$data['method']])) {
                $errors['method'] = 'Mode de règlement invalide.';
            }
            if ($data['date'] === '' || !$this->isValidDate($data['date'])) {
                $errors['date'] = 'Date invalide.';
            }
            if (!is_numeric(str_replace(',', '.', $data['amount'])) || (float) str_replace(',', '.', $data['amount']) <= 0) {
                $errors['amount'] = 'Montant invalide.';
            }
            $allocations = null;
            $posted = $request->request->all('allocations');
            if (is_array($posted) && $posted !== []) {
                $allocations = [];
                foreach ($posted as $documentId => $raw) {
                    $clean = trim((string) $raw);
                    if ($clean !== '' && is_numeric(str_replace(',', '.', $clean))) {
                        $allocations[(int) $documentId] = $clean;
                    }
                }
            }
            if (!$errors) {
                try {
                    $this->payments->updatePayment($payment, $data, $user, $allocations);
                    $this->addFlash('success', sprintf('Règlement %s modifié.', $payment->number));

                    return $this->redirectToRoute('app_finance_payment_show', ['id' => $payment->id]);
                } catch (\DomainException $e) {
                    $errors['_global'] = $e->getMessage();
                }
            }
        }
        $thirdParty = $payment->thirdParty;
        $openInvoices = [];
        $openDeliveries = [];
        if ($thirdParty) {
            $ownAllocations = [];
            foreach ($payment->allocations as $allocation) {
                if ($allocation->document) {
                    $ownAllocations[$allocation->document->id] = (float) $allocation->amount;
                }
            }
            foreach ($this->invoices->getOpenInvoices($thirdParty) as $invoice) {
                $own = $ownAllocations[$invoice->id] ?? 0.0;
                if ($invoice->status === 'paid' && $own <= 0) {
                    continue;
                }
                $openInvoices[] = ['invoice' => $invoice, 'balance' => $this->invoices->getBalance($invoice) + $own, 'own' => $own];
            }
            foreach ($this->invoices->getPayableDeliveries($thirdParty) as $row) {
                $own = $ownAllocations[$row['delivery']->id] ?? 0.0;
                if ($row['payable'] + $own > AmountService::tolerance($company) || $own > 0) {
                    $row['own'] = $own;
                    $row['available'] = $row['payable'] + $own;
                    $openDeliveries[] = $row;
                }
            }
        }

        return $this->renderPage('finance/payment_edit.html.twig', [
            'payment' => $payment,
            'errors' => $errors,
            'methods' => array_diff_key(Payment::METHODS, ['fidelite' => 1]),
            'openInvoices' => $openInvoices,
            'openDeliveries' => $openDeliveries,
            'tolerance' => AmountService::tolerance($company),
        ], 'finance_payments');
    }

    #[Route('/finance/reglements/{id}/annuler', name: 'app_finance_payment_cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function paymentCancel(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $payment = $this->em->getRepository(Payment::class)->find($id);
        if (!$payment || $payment->company?->id !== $company->id) {
            throw new NotFoundHttpException('Règlement introuvable.');
        }
        try {
            $this->payments->cancelPayment($payment, $user, trim((string) $request->request->get('reason', '')));
            $this->addFlash('success', sprintf('Règlement %s annulé : affectations supprimées et factures recalculées.', $payment->number));
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_finance_payment_show', ['id' => $payment->id]);
    }

    #[Route('/finance/reglements/{id}/rembourser', name: 'app_finance_payment_refund', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function paymentRefund(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $payment = $this->em->getRepository(Payment::class)->find($id);
        if (!$payment || $payment->company?->id !== $company->id) {
            throw new NotFoundHttpException('Règlement introuvable.');
        }
        try {
            $this->payments->refundPayment(
                $payment,
                $user,
                trim((string) $request->request->get('amount', '0')),
                trim((string) $request->request->get('reason', ''))
            );
            $this->addFlash('success', sprintf('Remboursement enregistré sur le règlement %s.', $payment->number));
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_finance_payment_show', ['id' => $payment->id]);
    }

    #[Route('/finance/reglements/{id}/rapprocher', name: 'app_finance_payment_reconcile', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function paymentReconcile(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $payment = $this->em->getRepository(Payment::class)->find($id);
        if (!$payment || $payment->company?->id !== $company->id) {
            throw new NotFoundHttpException('Règlement introuvable.');
        }
        try {
            $reconciled = $request->request->has('reconciled') ? $request->request->getBoolean('reconciled') : !$payment->reconciled;
            $reference = $request->request->has('bank_reference') ? trim((string) $request->request->get('bank_reference', '')) : null;
            $this->payments->reconcilePayment($payment, $user, $reconciled, $reference);
            $this->addFlash('success', $payment->reconciled ? 'Règlement rapproché du relevé bancaire.' : 'Règlement dé-rapproché.');
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_finance_payment_show', ['id' => $payment->id]);
    }

    #[Route('/finance/rapprochement', name: 'app_finance_bank', methods: ['GET'])]
    public function bank(Request $request): Response
    {
        $this->denyPerm('finance.view');
        $user = $this->currentUser();
        $company = $this->company();
        $status = (string) $request->query->get('statut', 'all');
        $qb = $this->em->createQueryBuilder()->select('l', 'p', 'u')->from(BankStatementLine::class, 'l')
            ->leftJoin('l.matchedPayment', 'p')->leftJoin('l.importedBy', 'u')
            ->andWhere('l.company = :company')->setParameter('company', $company)
            ->orderBy('l.date', 'DESC')->addOrderBy('l.id', 'DESC');
        if ($status === 'unmatched') {
            $qb->andWhere('l.matchedPayment IS NULL');
        } elseif ($status === 'matched') {
            $qb->andWhere('l.matchedPayment IS NOT NULL');
        }
        $lines = $qb->getQuery()->getResult();
        $payments = $this->em->createQueryBuilder()->select('p', 't')->from(Payment::class, 'p')
            ->join('p.thirdParty', 't')
            ->andWhere('p.company = :company')->andWhere('p.status != :cancelled')
            ->setParameter('company', $company)->setParameter('cancelled', 'cancelled')
            ->orderBy('p.date', 'DESC')->addOrderBy('p.id', 'DESC')->setMaxResults(300)
            ->getQuery()->getResult();
        $unmatchedCount = 0;
        $matchedCount = 0;
        foreach ($this->em->getRepository(BankStatementLine::class)->findBy(['company' => $company]) as $line) {
            if ($line->matchedPayment) {
                $matchedCount++;
            } else {
                $unmatchedCount++;
            }
        }

        return $this->renderPage('finance/bank.html.twig', [
            'lines' => $lines,
            'payments' => $payments,
            'status' => $status,
            'unmatchedCount' => $unmatchedCount,
            'matchedCount' => $matchedCount,
            'canManage' => $this->permissions->can($user, 'finance.manage'),
        ], 'finance_bank');
    }

    #[Route('/finance/rapprochement/import', name: 'app_finance_bank_import', methods: ['POST'])]
    public function bankImport(Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $csv = '';
        $file = $request->files->get('file');
        if ($file && is_object($file) && method_exists($file, 'getContent')) {
            $csv = (string) $file->getContent();
        }
        if (trim($csv) === '') {
            $csv = (string) $request->request->get('csv', '');
        }
        if (trim($csv) === '') {
            $this->addFlash('error', 'Fournissez un fichier CSV ou collez le contenu du relevé.');

            return $this->redirectToRoute('app_finance_bank');
        }
        try {
            $result = $this->payments->importBankStatement($company, $user, $csv);
            $this->addFlash('success', sprintf('Relevé importé : %d ligne(s), %d rapprochée(s) automatiquement, %d ignorée(s).', $result['imported'], $result['matched'], $result['skipped']));
        } catch (\Throwable $e) {
            $this->addFlash('error', 'Import impossible : '.$e->getMessage());
        }

        return $this->redirectToRoute('app_finance_bank');
    }

    #[Route('/finance/rapprochement/{id}/pointer', name: 'app_finance_bank_match', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function bankMatch(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $line = $this->em->getRepository(BankStatementLine::class)->find($id);
        if (!$line || $line->company?->id !== $company->id) {
            throw new NotFoundHttpException('Ligne de relevé introuvable.');
        }
        $paymentId = $this->inputInt($request, 'payment_id');
        $payment = $paymentId > 0 ? $this->em->getRepository(Payment::class)->find($paymentId) : null;
        try {
            if ($paymentId > 0 && !$payment) {
                throw new \DomainException('Règlement introuvable.');
            }
            $this->payments->matchStatementLine($line, $payment, $user);
            $this->addFlash('success', $payment ? 'Ligne de relevé rapprochée du règlement.' : 'Ligne de relevé dé-rapprochée.');
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_finance_bank');
    }

    #[Route('/finance/rapprochement/{id}/depointer', name: 'app_finance_bank_unmatch', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function bankUnmatch(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('finance.manage');
        $line = $this->em->getRepository(BankStatementLine::class)->find($id);
        if (!$line || $line->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Ligne de relevé introuvable.');
        }
        try {
            $this->payments->matchStatementLine($line, null, $this->currentUser());
            $this->addFlash('success', 'Ligne de relevé dé-rapprochée.');
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_finance_bank');
    }

    private function isValidDate(string $value): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d instanceof \DateTimeImmutable && $d->format('Y-m-d') === $value;
    }
}
