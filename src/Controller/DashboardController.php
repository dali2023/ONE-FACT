<?php

namespace App\Controller;

use App\Entity\Activity;
use App\Entity\CommercialDocument;
use App\Entity\Opportunity;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\User;
use App\Service\AccessService;
use App\Service\AmountService;
use App\Service\AuditService;
use App\Service\InvoiceService;
use App\Service\PermissionService;
use App\Service\StockService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class DashboardController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly InvoiceService $invoices,
        private readonly StockService $stock,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/', name: 'app_dashboard', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyPerm('dashboard.view');
        $user = $this->currentUser();
        $company = $this->company();
        $ownerScope = $this->access->isScopedToOwn($user) ? $user : null;
        $today = new \DateTimeImmutable('today');
        $monthStart = $today->modify('first day of this month');
        $prevMonthStart = $monthStart->modify('-1 month');

        $salesStatuses = ['validated', 'partially_paid', 'paid'];

        // CA du mois et du mois précédent (factures validées - avoirs validés)
        $caMonth = $this->sumInvoices($company, $ownerScope, $monthStart, $monthStart->modify('+1 month'));
        $caPrevMonth = $this->sumInvoices($company, $ownerScope, $prevMonthStart, $monthStart);
        $trend = $caPrevMonth > 0.004 ? round((($caMonth - $caPrevMonth) / $caPrevMonth) * 100, 1) : null;

        // Encours et échéances
        $aging = $this->invoices->getAging($company, $ownerScope);
        $overdueRows = array_values(array_filter($aging['invoices'], fn (array $row) => $row['daysOverdue'] > 0));
        $overdueTotal = 0.0;
        foreach ($overdueRows as $row) {
            $overdueTotal += $row['balance'];
        }

        // Commandes en cours
        $qb = $this->em->createQueryBuilder()->select('COUNT(d.id)', 'COALESCE(SUM(d.totalBase), 0)')
            ->from(CommercialDocument::class, 'd')
            ->andWhere('d.company = :company')->andWhere('d.type = :type')
            ->andWhere('d.status IN (:statuses)')
            ->setParameter('company', $company)->setParameter('type', 'order')
            ->setParameter('statuses', ['confirmed', 'partially_delivered']);
        if ($ownerScope) {
            $qb->andWhere('d.owner = :owner')->setParameter('owner', $ownerScope);
        }
        $ordersRow = $qb->getQuery()->getSingleResult();
        $ordersInProgress = ['count' => (int) $ordersRow[1], 'amount' => (float) $ordersRow[2]];

        // Taux de transformation des devis
        $qCounts = ['sent' => 0, 'accepted' => 0, 'converted' => 0, 'refused' => 0];
        $qb = $this->em->createQueryBuilder()->select('d.status', 'COUNT(d.id)')
            ->from(CommercialDocument::class, 'd')
            ->andWhere('d.company = :company')->andWhere('d.type = :type')
            ->andWhere('d.status IN (:statuses)')
            ->setParameter('company', $company)->setParameter('type', 'quote')
            ->setParameter('statuses', array_keys($qCounts))
            ->groupBy('d.status');
        if ($ownerScope) {
            $qb->andWhere('d.owner = :owner')->setParameter('owner', $ownerScope);
        }
        foreach ($qb->getQuery()->getResult() as $row) {
            $qCounts[$row['status']] = (int) $row[1];
        }
        $quotesEmitted = array_sum($qCounts);
        $quotesWon = $qCounts['accepted'] + $qCounts['converted'];
        $conversionRate = $quotesEmitted > 0 ? round($quotesWon / $quotesEmitted * 100, 1) : 0.0;

        // Graphique CA sur 6 mois
        $monthLabels = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
        $chartMonths = [];
        for ($i = 5; $i >= 0; $i--) {
            $start = $today->modify("first day of -$i months")->setTime(0, 0);
            $chartMonths[$start->format('Y-m')] = [
                'label' => $monthLabels[(int) $start->format('n') - 1].' '.substr($start->format('y'), 0, 2),
                'start' => $start,
                'end' => $start->modify('+1 month'),
                'sales' => 0.0,
                'purchases' => 0.0,
            ];
        }
        $chartStart = reset($chartMonths)['start'];
        $chartEnd = $today->modify('first day of +1 month');
        $qb = $this->em->createQueryBuilder()->select('d')
            ->from(CommercialDocument::class, 'd')
            ->andWhere('d.company = :company')
            ->andWhere('d.type IN (:types)')
            ->andWhere('d.status IN (:statuses)')
            ->andWhere('d.issueDate >= :start')->andWhere('d.issueDate < :end')
            ->setParameter('company', $company)
            ->setParameter('types', ['invoice', 'credit_note', 'purchase_order'])
            ->setParameter('statuses', ['validated', 'partially_paid', 'paid', 'confirmed', 'partially_received', 'received'])
            ->setParameter('start', $chartStart)->setParameter('end', $chartEnd);
        if ($ownerScope) {
            $qb->andWhere('d.owner = :owner')->setParameter('owner', $ownerScope);
        }
        /** @var CommercialDocument $doc */
        foreach ($qb->getQuery()->getResult() as $doc) {
            if (!in_array($doc->type, ['invoice', 'credit_note', 'purchase_order'], true)) {
                continue;
            }
            if ($doc->status === 'draft' || $doc->status === 'cancelled') {
                continue;
            }
            $key = $doc->issueDate->format('Y-m');
            if (!isset($chartMonths[$key])) {
                continue;
            }
            if ($doc->type === 'invoice') {
                $chartMonths[$key]['sales'] += (float) $doc->total;
            } elseif ($doc->type === 'credit_note') {
                $chartMonths[$key]['sales'] -= (float) $doc->total;
            } elseif ($doc->type === 'purchase_order') {
                $chartMonths[$key]['purchases'] += (float) $doc->total;
            }
        }
        $salesChart = [
            'labels' => array_values(array_column($chartMonths, 'label')),
            'sales' => array_map(fn ($m) => AmountService::roundForCompany($company, $m['sales']), array_values($chartMonths)),
            'purchases' => array_map(fn ($m) => AmountService::roundForCompany($company, $m['purchases']), array_values($chartMonths)),
        ];

        // Pipeline par étape
        $pipelineStages = [];
        foreach (['new', 'qualified', 'needs_analysis', 'proposal_preparing', 'proposal_sent', 'negotiation'] as $stage) {
            $pipelineStages[$stage] = ['label' => Opportunity::STAGES[$stage]['label'], 'amount' => 0.0, 'count' => 0, 'color' => Opportunity::STAGES[$stage]['color']];
        }
        if ($this->permissions->can($user, 'crm.view')) {
            $qb = $this->em->createQueryBuilder()->select('o')->from(Opportunity::class, 'o')
                ->andWhere('o.company = :company')->andWhere('o.stage NOT IN (:closed)')
                ->setParameter('company', $company)->setParameter('closed', ['won', 'lost']);
            if ($ownerScope) {
                $qb->andWhere('o.owner = :owner')->setParameter('owner', $ownerScope);
            }
            /** @var Opportunity $opp */
            foreach ($qb->getQuery()->getResult() as $opp) {
                if (isset($pipelineStages[$opp->stage])) {
                    $pipelineStages[$opp->stage]['amount'] += (float) $opp->amount;
                    $pipelineStages[$opp->stage]['count']++;
                }
            }
        }
        $pipelineTotal = array_sum(array_column($pipelineStages, 'amount'));
        $pipelineChart = [
            'labels' => array_values(array_column($pipelineStages, 'label')),
            'amounts' => array_map(fn ($s) => AmountService::roundForCompany($company, $s['amount']), array_values($pipelineStages)),
            'colors' => array_values(array_column($pipelineStages, 'color')),
        ];

        // Documents récents
        $docTypes = [];
        if ($this->permissions->can($user, 'sales.view')) {
            $docTypes = array_merge($docTypes, ['quote', 'order', 'delivery', 'invoice', 'credit_note']);
        }
        if ($this->permissions->can($user, 'purchase.view')) {
            $docTypes = array_merge($docTypes, ['purchase_order', 'receipt']);
        }
        $recentDocs = [];
        if ($docTypes) {
            $qb = $this->em->createQueryBuilder()->select('d', 't')->from(CommercialDocument::class, 'd')
                ->join('d.thirdParty', 't')
                ->andWhere('d.company = :company')->andWhere('d.type IN (:types)')
                ->setParameter('company', $company)->setParameter('types', $docTypes)
                ->orderBy('d.updatedAt', 'DESC')->setMaxResults(6);
            if ($ownerScope) {
                $qb->andWhere('d.owner = :owner')->setParameter('owner', $ownerScope);
            }
            $recentDocs = $qb->getQuery()->getResult();
        }

        // Tâches à venir
        $tasks = [];
        if ($this->permissions->can($user, 'crm.view')) {
            $qb = $this->em->createQueryBuilder()->select('a')->from(Activity::class, 'a')
                ->andWhere('a.company = :company')->andWhere('a.done = false')
                ->setParameter('company', $company)
                ->orderBy('a.dueAt', 'ASC')->setMaxResults(5);
            if ($ownerScope) {
                $qb->andWhere('a.owner = :owner')->setParameter('owner', $ownerScope);
            }
            $tasks = $qb->getQuery()->getResult();
        }

        // Alertes de stock
        $lowStock = [];
        $stockValue = 0.0;
        if ($this->permissions->can($user, 'stock.view')) {
            $products = $this->em->getRepository(Product::class)->findBy(['company' => $company, 'type' => 'stockable', 'active' => true], ['name' => 'ASC']);
            foreach ($products as $product) {
                $levels = $this->em->getRepository(StockLevel::class)->findBy(['product' => $product]);
                $qty = 0.0;
                $available = 0.0;
                foreach ($levels as $level) {
                    $qty += $level->getQuantityFloat();
                    $available += $level->getAvailable();
                }
                $stockValue += $qty * (float) $product->purchaseCost;
                if ($available <= (float) $product->minStock) {
                    $lowStock[] = ['product' => $product, 'available' => round($available, 3), 'min' => (float) $product->minStock];
                }
            }
            usort($lowStock, fn ($a, $b) => ($a['available'] / max(0.001, $a['min'])) <=> ($b['available'] / max(0.001, $b['min'])));
            $lowStock = array_slice($lowStock, 0, 5);
        }

        return $this->renderPage('dashboard/index.html.twig', [
            'today' => $today,
            'kpis' => [
                'ca_month' => $caMonth,
                'ca_prev' => $caPrevMonth,
                'trend' => $trend,
                'outstanding' => $aging['total'],
                'overdue_total' => $overdueTotal,
                'overdue_count' => count($overdueRows),
                'orders' => $ordersInProgress,
                'conversion_rate' => $conversionRate,
                'quotes_emitted' => $quotesEmitted,
                'quotes_won' => $quotesWon,
                'stock_value' => $stockValue,
                'low_stock_count' => count($lowStock),
            ],
            'overdueInvoices' => array_slice($overdueRows, 0, 4),
            'recentDocs' => $recentDocs,
            'tasks' => $tasks,
            'lowStock' => $lowStock,
            'salesChart' => $salesChart,
            'pipelineChart' => $pipelineChart,
            'pipelineStages' => $pipelineStages,
            'pipelineTotal' => $pipelineTotal,
        ], 'dashboard');
    }

    private function sumInvoices(\App\Entity\Company $company, ?User $ownerScope, \DateTimeImmutable $start, \DateTimeImmutable $end): float
    {
        $sales = (float) $this->sumByType($company, $ownerScope, ['invoice'], ['validated', 'partially_paid', 'paid'], $start, $end);
        $credits = (float) $this->sumByType($company, $ownerScope, ['credit_note'], ['validated'], $start, $end);

        return AmountService::roundForCompany($company, $sales - $credits);
    }

    private function sumByType(\App\Entity\Company $company, ?User $ownerScope, array $types, array $statuses, \DateTimeImmutable $start, \DateTimeImmutable $end): float
    {
        $qb = $this->em->createQueryBuilder()->select('COALESCE(SUM(d.totalBase), 0)')
            ->from(CommercialDocument::class, 'd')
            ->andWhere('d.company = :company')->andWhere('d.type IN (:types)')->andWhere('d.status IN (:statuses)')
            ->andWhere('d.issueDate >= :start')->andWhere('d.issueDate < :end')->andWhere("d.invoiceKind = 'standard'")
            ->setParameter('company', $company)->setParameter('types', $types)->setParameter('statuses', $statuses)
            ->setParameter('start', $start)->setParameter('end', $end);
        if ($ownerScope) {
            $qb->andWhere('d.owner = :owner')->setParameter('owner', $ownerScope);
        }

        return (float) $qb->getQuery()->getSingleScalarResult();
    }
}
