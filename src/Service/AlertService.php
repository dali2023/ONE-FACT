<?php

namespace App\Service;

use App\Entity\Activity;
use App\Entity\CommercialDocument;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

class AlertService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceService $invoices,
        private readonly AccessService $access,
        private readonly CompanyContext $companyContext,
    ) {
    }

    /**
     * @return array{count: int, groups: list<array{key: string, label: string, icon: string, tone: string, items: list<array{label: string, meta: string, url: string}>}>}
     */
    public function getAlerts(?User $user): array
    {
        $company = $this->companyContext->getCompany($user);
        if (!$user || !$company) {
            return ['count' => 0, 'groups' => []];
        }
        $role = $this->companyContext->getRole($user);
        $ownScope = $this->access->isScopedToOwn($user) ? $user : null;
        $groups = [];
        $count = 0;

        // Factures échues
        $qb = $this->em->createQueryBuilder()
            ->select('d')
            ->from(CommercialDocument::class, 'd')
            ->andWhere('d.company = :company')
            ->andWhere('d.type = :type')
            ->andWhere('d.status IN (:statuses)')
            ->setParameter('company', $company)
            ->setParameter('type', 'invoice')
            ->setParameter('statuses', ['validated', 'partially_paid'])
            ->orderBy('d.dueDate', 'ASC');
        if ($ownScope) {
            $qb->andWhere('d.owner = :owner')->setParameter('owner', $ownScope);
        }
        $overdue = [];
        /** @var CommercialDocument $invoice */
        foreach ($qb->getQuery()->getResult() as $invoice) {
            if ($this->invoices->isOverdue($invoice)) {
                $days = $this->invoices->getDaysOverdue($invoice);
                $overdue[] = [
                    'label' => sprintf('%s — %s', $invoice->thirdParty?->name ?? 'Client', $invoice->number),
                    'meta' => sprintf('Échue depuis %d jour%s · reste %s', $days, $days > 1 ? 's' : '', number_format($this->invoices->getBalance($invoice), 2, ',', ' ').' '.$invoice->currency),
                    'url' => '/documents/'.$invoice->id,
                ];
            }
        }
        if ($overdue) {
            $count += count($overdue);
            $groups[] = ['key' => 'overdue', 'label' => 'Factures échues', 'icon' => 'alarm-clock', 'tone' => 'danger', 'items' => array_slice($overdue, 0, 5)];
        }

        // Stock bas
        if ($role !== 'commercial') {
            $products = $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true, 'type' => 'stockable']);
            $low = [];
            foreach ($products as $product) {
                $levels = $this->em->getRepository(StockLevel::class)->findBy(['product' => $product]);
                $available = 0.0;
                foreach ($levels as $level) {
                    $available += $level->getAvailable();
                }
                if ($available <= (float) $product->minStock) {
                    $low[] = [
                        'label' => $product->name,
                        'meta' => sprintf('%s %s disponible(s) · seuil %s', rtrim(rtrim(number_format($available, 2, ',', ' '), '0'), ','), $product->unit, rtrim(rtrim(number_format((float) $product->minStock, 2, ',', ' '), '0'), ',')),
                        'url' => '/produits/'.$product->id,
                    ];
                }
            }
            if ($low) {
                $count += count($low);
                $groups[] = ['key' => 'stock', 'label' => 'Alertes de stock', 'icon' => 'package-search', 'tone' => 'warning', 'items' => array_slice($low, 0, 5)];
            }
        }

        // Activités en retard
        if (!in_array($role, ['achat', 'stock', 'facturier'], true)) {
            $qb = $this->em->createQueryBuilder()
                ->select('a')
                ->from(Activity::class, 'a')
                ->andWhere('a.company = :company')
                ->andWhere('a.done = false')
                ->andWhere('a.dueAt IS NOT NULL')
                ->andWhere('a.dueAt < :now')
                ->setParameter('company', $company)
                ->setParameter('now', new \DateTimeImmutable())
                ->orderBy('a.dueAt', 'ASC');
            if ($ownScope) {
                $qb->andWhere('a.owner = :owner')->setParameter('owner', $ownScope);
            }
            $tasks = [];
            /** @var Activity $activity */
            foreach ($qb->getQuery()->getResult() as $activity) {
                $tasks[] = [
                    'label' => $activity->subject,
                    'meta' => $activity->getTypeLabel().' · échéance dépassée',
                    'url' => '/crm/activites/'.$activity->id.'/modifier',
                ];
            }
            if ($tasks) {
                $count += count($tasks);
                $groups[] = ['key' => 'tasks', 'label' => 'Actions en retard', 'icon' => 'calendar-clock', 'tone' => 'warning', 'items' => array_slice($tasks, 0, 5)];
            }
        }

        return ['count' => $count, 'groups' => $groups];
    }
}
