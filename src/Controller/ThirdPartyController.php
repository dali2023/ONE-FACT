<?php

namespace App\Controller;

use App\Entity\Activity;
use App\Entity\CommercialDocument;
use App\Entity\Opportunity;
use App\Entity\Payment;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Service\AccessService;
use App\Service\AmountService;
use App\Service\AuditService;
use App\Service\InvoiceService;
use App\Service\NumberGenerator;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class ThirdPartyController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly InvoiceService $invoices,
        private readonly NumberGenerator $numbers,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/tiers', name: 'app_thirdparties', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('thirdparty.view');
        $user = $this->currentUser();
        $company = $this->company();
        $q = trim((string) $request->query->get('q', ''));
        $type = (string) $request->query->get('type', '');
        $status = (string) $request->query->get('status', '');
        $page = max(1, $this->inputInt($request, 'page', 1));
        $perPage = 10;

        $base = $this->em->createQueryBuilder()->from(ThirdParty::class, 't');
        if ($this->access->isScopedToOwn($user)) {
            $base->andWhere('t.owner = :me')->setParameter('me', $user);
        }
        $base->andWhere('t.company = :company')->setParameter('company', $company);

        // Compteurs par onglet
        $counts = ['all' => 0, 'customer' => 0, 'prospect' => 0, 'supplier' => 0];
        foreach ((clone $base)->select('t.type', 'COUNT(t.id)')->groupBy('t.type')->getQuery()->getResult() as $row) {
            $counts[$row['type']] = (int) $row[1];
            $counts['all'] += (int) $row[1];
        }

        $qb = clone $base;
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(t.name) LIKE :q OR LOWER(t.code) LIKE :q OR LOWER(COALESCE(t.email, \'\')) LIKE :q OR LOWER(COALESCE(t.city, \'\')) LIKE :q OR LOWER(COALESCE(t.contactName, \'\')) LIKE :q')
                ->setParameter('q', $term);
        }
        if (in_array($type, ['customer', 'prospect', 'supplier'], true)) {
            $qb->andWhere('t.type = :type')->setParameter('type', $type);
        }
        if (in_array($status, ['active', 'prospect', 'blocked', 'inactive'], true)) {
            $qb->andWhere('t.status = :status')->setParameter('status', $status);
        }
        $total = (int) (clone $qb)->select('COUNT(t.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        /** @var list<ThirdParty> $thirdParties */
        $thirdParties = $qb->select('t', 'o')->leftJoin('t.owner', 'o')->orderBy('t.updatedAt', 'DESC')->addOrderBy('t.name', 'ASC')
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

        $stats = [];
        foreach ($thirdParties as $tp) {
            $stats[$tp->id] = $this->statsFor($tp);
        }

        return $this->renderPage('thirdparty/index.html.twig', [
            'thirdParties' => $thirdParties,
            'stats' => $stats,
            'counts' => $counts,
            'q' => $q,
            'type' => $type,
            'status' => $status,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ], 'thirdparties');
    }

    #[Route('/tiers/{id}/releve', name: 'app_thirdparty_statement', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function statement(int $id, Request $request, \App\Service\StatementService $statements, \App\Service\PdfService $pdf): Response
    {
        $user = $this->currentUser();
        $company = $this->company();
        $tp = $this->em->getRepository(ThirdParty::class)->find($id);
        if (!$tp || $tp->company?->id !== $company->id) {
            throw new NotFoundHttpException('Tiers introuvable.');
        }
        $this->access->assertThirdPartyAccess($user, $tp);
        if ($tp->type === 'supplier') {
            $this->denyPerm('purchase.view');
        } else {
            $this->denyPerm('finance.view');
        }
        $parse = static function (?string $v): ?\DateTimeImmutable {
            $d = $v ? \DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;

            return $d ?: null;
        };
        $from = $parse($request->query->get('from'));
        $to = $parse($request->query->get('to')) ?? new \DateTimeImmutable('today');
        if ($from !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }
        $content = $pdf->renderTemplate('thirdparty/statement_pdf.html.twig', [
            'tp' => $tp, 'company' => $company, 'st' => $statements->build($tp, $from, $to), 'generatedAt' => new \DateTimeImmutable(),
        ], 'portrait');
        $this->audit->log('export', 'third_party', $tp->id, sprintf('Relevé %s imprimé : %s', $tp->type === 'supplier' ? 'fournisseur' : 'client', $tp->name));

        return new Response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('%s; filename="%s"', $request->query->getBoolean('download') ? 'attachment' : 'inline', preg_replace('/[^A-Za-z0-9\-_]/', '_', 'Releve_'.$tp->name).'.pdf'),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[Route('/tiers/{id}', name: 'app_thirdparty_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, Request $request): Response
    {
        $this->denyPerm('thirdparty.view');
        $user = $this->currentUser();
        $company = $this->company();
        $tp = $this->em->getRepository(ThirdParty::class)->find($id);
        if (!$tp || $tp->company?->id !== $company->id) {
            throw new NotFoundHttpException('Tiers introuvable.');
        }
        $this->access->assertThirdPartyAccess($user, $tp);
        $tab = (string) $request->query->get('tab', 'apercu');
        if (!in_array($tab, ['apercu', 'documents', 'factures', 'crm', 'notes'], true)) {
            $tab = 'apercu';
        }

        $allDocs = [];
        $invoices = [];
        $payments = [];
        $opportunities = [];
        $activities = [];

        $viewSales = $this->permissions->can($user, 'sales.view') && in_array($tp->type, ['customer', 'prospect'], true);
        $viewPurchase = $this->permissions->can($user, 'purchase.view') && $tp->type === 'supplier';

        if ($viewSales || $viewPurchase) {
            $types = $viewPurchase ? ['purchase_order', 'receipt'] : ['quote', 'order', 'delivery', 'invoice', 'credit_note'];
            $allDocs = $this->em->createQueryBuilder()->select('d')->from(CommercialDocument::class, 'd')
                ->andWhere('d.company = :company')->andWhere('d.thirdParty = :tp')->andWhere('d.type IN (:types)')
                ->setParameter('company', $company)->setParameter('tp', $tp)->setParameter('types', $types)
                ->orderBy('d.issueDate', 'DESC')->addOrderBy('d.id', 'DESC')->getQuery()->getResult();
            foreach ($allDocs as $doc) {
                if ($doc->type === 'invoice') {
                    $invoices[] = [
                        'doc' => $doc,
                        'settlement' => $this->invoices->getSettlement($doc),
                        'daysOverdue' => $this->invoices->getDaysOverdue($doc),
                    ];
                }
            }
        }
        if ($viewSales && $this->permissions->can($user, 'finance.view')) {
            $payments = $this->em->getRepository(Payment::class)->findBy(['company' => $company, 'thirdParty' => $tp], ['date' => 'DESC', 'id' => 'DESC'], 15);
        }
        if ($this->permissions->can($user, 'crm.view') && in_array($tp->type, ['customer', 'prospect'], true)) {
            $oppQb = $this->em->createQueryBuilder()->select('o')->from(Opportunity::class, 'o')
                ->andWhere('o.company = :company')->andWhere('o.thirdParty = :tp')
                ->setParameter('company', $company)->setParameter('tp', $tp);
            if ($this->access->isScopedToOwn($user)) {
                $oppQb->andWhere('o.owner = :me')->setParameter('me', $user);
            }
            $opportunities = $oppQb->orderBy('o.updatedAt', 'DESC')->getQuery()->getResult();
            $actQb = $this->em->createQueryBuilder()->select('a')->from(Activity::class, 'a')
                ->andWhere('a.company = :company')->andWhere('a.thirdParty = :tp')
                ->setParameter('company', $company)->setParameter('tp', $tp);
            if ($this->access->isScopedToOwn($user)) {
                $actQb->andWhere('a.owner = :me')->setParameter('me', $user);
            }
            $activities = $actQb->orderBy('a.done', 'ASC')->addOrderBy('a.dueAt', 'ASC')->setMaxResults(20)->getQuery()->getResult();
        }

        return $this->renderPage('thirdparty/show.html.twig', [
            'tp' => $tp,
            'tab' => $tab,
            'documents' => $allDocs,
            'invoices' => $invoices,
            'payments' => $payments,
            'opportunities' => $opportunities,
            'activities' => $activities,
            'stats' => $this->statsFor($tp, $allDocs),
            'viewSales' => $viewSales,
            'viewPurchase' => $viewPurchase,
        ], 'thirdparties');
    }

    #[Route('/tiers/nouveau', name: 'app_thirdparty_new', methods: ['GET', 'POST'])]
    #[Route('/tiers/{id}/modifier', name: 'app_thirdparty_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function form(Request $request, ?int $id = null): Response
    {
        $this->denyPerm('thirdparty.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $tp = null;
        if ($id) {
            $tp = $this->em->getRepository(ThirdParty::class)->find($id);
            if (!$tp || $tp->company?->id !== $company->id) {
                throw new NotFoundHttpException('Tiers introuvable.');
            }
            $this->access->assertThirdPartyAccess($user, $tp);
        }
        $isNew = $tp === null;
        $hasDocs = !$isNew && $this->hasDocuments($tp);
        if ($isNew) {
            $tp = new ThirdParty();
            $tp->company = $company;
            $tp->owner = $user;
            $tp->type = in_array($request->query->get('type'), ['customer', 'prospect', 'supplier'], true) ? (string) $request->query->get('type') : 'customer';
            $tp->status = $tp->type === 'prospect' ? 'prospect' : 'active';
            $tp->country = 'France';
            $tp->paymentTerms = 30;
        }

        $form = $this->formFromEntity($tp);
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $form = $this->formFromRequest($request);
            $errors = $this->validate($form, $company, $tp, $hasDocs, $isNew);
            if (!$errors) {
                if ($isNew) {
                    $tp->createdAt = new \DateTimeImmutable();
                    $tp->code = $this->numbers->generate($company, $form['type']);
                }
                if ($hasDocs) {
                    $form['type'] = $tp->type;
                }
                $this->hydrate($tp, $form, $user, $company);
                $tp->updatedAt = new \DateTimeImmutable();
                $this->em->persist($tp);
                $this->em->flush();
                $this->audit->log($isNew ? 'create' : 'update', 'third_party', $tp->id, sprintf('%s du tiers %s — %s', $isNew ? 'Création' : 'Modification', $tp->code, $tp->name), [
                    'type' => $tp->type,
                    'status' => $tp->status,
                ]);
                $this->addFlash('success', $isNew ? sprintf('Le tiers « %s » a été créé (%s).', $tp->name, $tp->code) : sprintf('Le tiers « %s » a été mis à jour.', $tp->name));

                return $this->redirectToRoute('app_thirdparty_show', ['id' => $tp->id]);
            }
        }

        $owners = $this->em->getRepository(User::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']);

        return $this->renderPage('thirdparty/form.html.twig', [
            'tp' => $tp,
            'isNew' => $isNew,
            'hasDocs' => $hasDocs,
            'form' => $form,
            'errors' => $errors,
            'owners' => $owners,
            'paymentTerms' => $this->em->getRepository(\App\Entity\PaymentTerm::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']),
        ], 'thirdparties');
    }

    private function statsFor(ThirdParty $tp, ?array $docs = null): array
    {
        $company = $tp->company;
        $stats = ['revenue' => 0.0, 'outstanding' => 0.0, 'overdue' => 0.0, 'quotes' => 0, 'orders' => 0, 'purchases' => 0, 'open_quotes' => 0];
        if (in_array($tp->type, ['customer', 'prospect'], true)) {
            $rows = $this->em->createQueryBuilder()->select('d.type', 'd.status', 'd.total')
                ->from(CommercialDocument::class, 'd')
                ->andWhere('d.company = :company')->andWhere('d.thirdParty = :tp')
                ->andWhere('d.type IN (:types)')
                ->setParameter('company', $company)->setParameter('tp', $tp)->setParameter('types', ['quote', 'order', 'invoice', 'credit_note'])
                ->getQuery()->getResult();
            foreach ($rows as $r) {
                if ($r['type'] === 'invoice' && in_array($r['status'], ['validated', 'partially_paid', 'paid'], true)) {
                    $stats['revenue'] += (float) $r['total'];
                } elseif ($r['type'] === 'credit_note' && $r['status'] === 'validated') {
                    $stats['revenue'] -= (float) $r['total'];
                } elseif ($r['type'] === 'quote') {
                    $stats['quotes']++;
                    if (in_array($r['status'], ['draft', 'sent'], true)) {
                        $stats['open_quotes']++;
                    }
                } elseif ($r['type'] === 'order' && !in_array($r['status'], ['draft', 'cancelled'], true)) {
                    $stats['orders']++;
                }
            }
            $stats['revenue'] = AmountService::roundForCompany($company, $stats['revenue']);
            $stats['outstanding'] = $this->invoices->getCustomerOutstanding($tp);
            foreach ($this->invoices->getOpenInvoices($tp) as $invoice) {
                if ($this->invoices->isOverdue($invoice)) {
                    $stats['overdue'] += $this->invoices->getBalance($invoice);
                }
            }
            $stats['overdue'] = AmountService::roundForCompany($company, $stats['overdue']);
        } elseif ($tp->type === 'supplier') {
            $stats['purchases'] = AmountService::roundForCompany($company, (float) $this->em->createQueryBuilder()->select('COALESCE(SUM(d.totalBase), 0)')
                ->from(CommercialDocument::class, 'd')
                ->andWhere('d.company = :company')->andWhere('d.thirdParty = :tp')
                ->andWhere('d.type = :type')->andWhere('d.status IN (:statuses)')
                ->setParameter('company', $company)->setParameter('tp', $tp)->setParameter('type', 'purchase_order')
                ->setParameter('statuses', ['confirmed', 'partially_received', 'received'])
                ->getQuery()->getSingleScalarResult());
        }

        return $stats;
    }

    private function hasDocuments(ThirdParty $tp): bool
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(d.id)')->from(CommercialDocument::class, 'd')
            ->andWhere('d.thirdParty = :tp')->setParameter('tp', $tp)->getQuery()->getSingleScalarResult() > 0;
    }

    private function formFromEntity(ThirdParty $tp): array
    {
        return [
            'name' => $tp->name,
            'type' => $tp->type,
            'status' => $tp->status,
            'legalForm' => $tp->legalForm ?? '',
            'email' => $tp->email ?? '',
            'phone' => $tp->phone ?? '',
            'address' => $tp->address ?? '',
            'postalCode' => $tp->postalCode ?? '',
            'city' => $tp->city ?? '',
            'country' => $tp->country ?? 'France',
            'taxId' => $tp->taxId ?? '',
            'contactName' => $tp->contactName ?? '',
            'category' => $tp->category ?? '',
            'currency' => $tp->currency ?? '',
            'language' => $tp->language ?? '',
            'segment' => $tp->segment ?? '',
            'paymentTerms' => $tp->paymentTerms,
            'creditLimit' => $tp->creditLimit,
            'discountPercent' => $tp->discountPercent,
            'source' => $tp->source ?? '',
            'owner_id' => $tp->owner?->id,
            'payment_term_id' => $tp->paymentTermTemplate?->id,
            'notes' => $tp->notes ?? '',
        ];
    }

    private function formFromRequest(Request $request): array
    {
        $keys = ['name', 'type', 'status', 'legalForm', 'email', 'phone', 'address', 'postalCode', 'city', 'country', 'taxId', 'contactName', 'category', 'currency', 'language', 'segment', 'source', 'notes'];
        $data = [];
        foreach ($keys as $key) {
            $data[$key] = trim((string) $request->request->get($key, ''));
        }
        $data['paymentTerms'] = (int) $request->request->get('paymentTerms', 30);
        $data['creditLimit'] = (string) $request->request->get('creditLimit', '0');
        $data['discountPercent'] = (string) $request->request->get('discountPercent', '0');
        $data['owner_id'] = $request->request->get('owner_id') ?: null;
        $data['payment_term_id'] = (int) $request->request->get('payment_term_id', 0) ?: null;

        return $data;
    }

    /** @return array<string, string> */
    private function validate(array $form, \App\Entity\Company $company, ThirdParty $tp, bool $hasDocs, bool $isNew): array
    {
        $errors = [];
        if ($form['name'] === '') {
            $errors['name'] = 'La raison sociale est obligatoire.';
        }
        if (!isset(ThirdParty::TYPES[$form['type']])) {
            $errors['type'] = 'Type de tiers invalide.';
        }
        if (!isset(ThirdParty::STATUSES[$form['status']])) {
            $errors['status'] = 'Statut invalide.';
        }
        if ($hasDocs && $form['type'] !== $tp->type) {
            $errors['type'] = 'Le type ne peut pas être modifié car des documents sont déjà rattachés à ce tiers.';
        }
        if ($form['email'] !== '' && !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Adresse e-mail invalide.';
        }
        if ($form['paymentTerms'] < 0 || $form['paymentTerms'] > 365) {
            $errors['paymentTerms'] = 'Le délai de paiement doit être compris entre 0 et 365 jours.';
        }
        if (!is_numeric($form['creditLimit']) || (float) $form['creditLimit'] < 0) {
            $errors['creditLimit'] = 'Le plafond d’encours doit être un montant positif.';
        }
        if (!is_numeric($form['discountPercent']) || (float) $form['discountPercent'] < 0 || (float) $form['discountPercent'] > 100) {
            $errors['discountPercent'] = 'La remise contractuelle doit être comprise entre 0 et 100 %.';
        }
        if ($form['owner_id']) {
            $owner = $this->em->getRepository(User::class)->find((int) $form['owner_id']);
            if (!$owner || $owner->company?->id !== $company->id || !$owner->active) {
                $errors['owner_id'] = 'Commercial responsable invalide.';
            }
        }

        return $errors;
    }

    private function hydrate(ThirdParty $tp, array $form, User $user, \App\Entity\Company $company): void
    {
        $tp->name = $form['name'];
        $tp->type = $form['type'];
        if ($tp->status === '' || $tp->status === null) {
            $tp->status = $form['type'] === 'prospect' ? 'prospect' : 'active';
        }
        $tp->status = $form['status'];
        $tp->legalForm = $form['legalForm'] ?: null;
        $tp->email = $form['email'] ?: null;
        $tp->phone = $form['phone'] ?: null;
        $tp->address = $form['address'] ?: null;
        $tp->postalCode = $form['postalCode'] ?: null;
        $tp->city = $form['city'] ?: null;
        $tp->country = $form['country'] ?: null;
        $tp->taxId = $form['taxId'] ?: null;
        $tp->contactName = $form['contactName'] ?: null;
        $tp->category = $form['category'] ?: null;
        $tp->language = preg_match('/^[a-z]{2}(-[a-z]{2})?$/', strtolower($form['language'] ?? '')) ? strtolower($form['language']) : null;
        $tp->currency = preg_match('/^[A-Za-z]{3}$/', $form['currency'] ?? '') ? strtoupper($form['currency']) : null;
        $tp->segment = $form['segment'] ?: null;
        $tp->paymentTerms = (int) $form['paymentTerms'];
        $term = $form['payment_term_id'] ? $this->em->getRepository(\App\Entity\PaymentTerm::class)->find((int) $form['payment_term_id']) : null;
        $tp->paymentTermTemplate = $term && $term->company?->id === $tp->company?->id ? $term : null;
        $tp->creditLimit = number_format((float) $form['creditLimit'], 2, '.', '');
        $tp->discountPercent = number_format((float) $form['discountPercent'], 2, '.', '');
        $tp->source = $form['source'] ?: null;
        $tp->notes = $form['notes'] ?: null;
        if ($this->companyContext->getRole($user) === 'commercial') {
            $tp->owner = $user;
        } elseif ($form['owner_id']) {
            $owner = $this->em->getRepository(User::class)->find((int) $form['owner_id']);
            if ($owner && $owner->company?->id === $company->id) {
                $tp->owner = $owner;
            }
        } elseif (!$tp->owner) {
            $tp->owner = $user;
        }
    }
}
