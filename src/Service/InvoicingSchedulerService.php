<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\ThirdParty;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Facturation regroupée automatique et planifiée : pour chaque société où l'option est
 * active, regroupe par client les bons de livraison validés restant à facturer et les
 * avoirs disponibles en une facture brouillon (une seule facture en cours par client).
 */
class InvoicingSchedulerService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceService $invoices,
        private readonly DocumentService $documents,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * @return array{companies: int, invoices: list<string>, skipped: int, errors: list<string>}
     */
    public function run(?Company $company = null, ?\DateTimeImmutable $today = null, bool $force = false): array
    {
        $today ??= new \DateTimeImmutable('today');
        $result = ['companies' => 0, 'invoices' => [], 'skipped' => 0, 'errors' => []];
        $companies = $company ? [$company] : $this->em->getRepository(Company::class)->findBy(['autoInvoicingEnabled' => true]);
        foreach ($companies as $current) {
            if (!$current->autoInvoicingEnabled) {
                continue;
            }
            if (!$force && !$this->isDue($current, $today)) {
                continue;
            }
            $result['companies']++;
            $owner = $this->resolveUser($current);

            // Regroupe les BL facturables par client.
            /** @var array<int, array{thirdParty: ThirdParty, deliveryIds: list<int>}> $groups */
            $groups = [];
            foreach ($this->invoices->getInvoiceableDeliveries($current) as $row) {
                $delivery = $row['delivery'];
                $thirdParty = $delivery->thirdParty;
                if (!$thirdParty) {
                    continue;
                }
                $groups[$thirdParty->id] ??= ['thirdParty' => $thirdParty, 'deliveryIds' => []];
                $groups[$thirdParty->id]['deliveryIds'][] = (int) $delivery->id;
            }
            // Avoirs éventuellement disponibles par client (rattachés au groupe si le client a des BL).
            $creditsByThirdParty = [];
            foreach ($this->invoices->getInvoiceableCreditNotes($current) as $credit) {
                if ($credit->thirdParty) {
                    $creditsByThirdParty[$credit->thirdParty->id][] = (int) $credit->id;
                }
            }
            foreach ($groups as $thirdPartyId => $group) {
                $thirdParty = $group['thirdParty'];
                if ($this->hasDraftInvoice($thirdParty)) {
                    $result['skipped']++;
                    continue;
                }
                try {
                    if ($owner === null) {
                        throw new \DomainException('Aucun utilisateur actif ne peut porter la facture.');
                    }
                    $invoice = $this->documents->createConsolidatedInvoice(
                        $current,
                        $thirdParty,
                        $owner,
                        $group['deliveryIds'],
                        $creditsByThirdParty[$thirdPartyId] ?? [],
                        ['reference' => 'Facturation automatique '.$today->format('Y-m-d')]
                    );
                    $result['invoices'][] = $invoice->number;
                    $this->audit->log('auto_invoice', 'document', $invoice->id, sprintf('Facture automatique %s créée pour %s (%d BL)', $invoice->number, $thirdParty->name, count($group['deliveryIds'])), [
                        'deliveries' => $group['deliveryIds'],
                        'mode' => 'scheduler',
                    ], $owner, $current);
                } catch (\Throwable $e) {
                    $result['errors'][] = $thirdParty->name.' : '.$e->getMessage();
                }
            }
            $current->autoInvoicingLastRunAt = new \DateTimeImmutable();
            $this->em->flush();
        }

        return $result;
    }

    public function isDue(Company $company, \DateTimeImmutable $today): bool
    {
        $last = $company->autoInvoicingLastRunAt;
        if ($last !== null && $last->format('Y-m-d') === $today->format('Y-m-d')) {
            return false;
        }
        $day = max(1, (int) $company->autoInvoicingDay);
        switch ($company->autoInvoicingFrequency) {
            case 'daily':
                return true;
            case 'weekly':
                // 1 = lundi … 7 = dimanche
                $weekday = (int) $today->format('N');

                return min($weekday, 7) === min($day, 7);
            case 'monthly':
            default:
                $lastDay = (int) $today->format('t');
                $target = min($day, $lastDay);
                if ((int) $today->format('j') !== $target) {
                    return false;
                }

                return $last === null || $last->format('Y-m') !== $today->format('Y-m');
        }
    }

    private function hasDraftInvoice(ThirdParty $thirdParty): bool
    {
        $existing = $this->em->createQueryBuilder()
            ->select('COUNT(d.id)')
            ->from(CommercialDocument::class, 'd')
            ->andWhere('d.thirdParty = :tp')
            ->andWhere('d.type = :type')
            ->andWhere('d.status = :status')
            ->setParameter('tp', $thirdParty)
            ->setParameter('type', 'invoice')
            ->setParameter('status', 'draft')
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $existing > 0;
    }

    /** Utilisateur système (admin/direction/facturier actif) pour signer les factures automatiques. */
    private function resolveUser(Company $company): ?User
    {
        $users = $this->em->getRepository(User::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']);
        foreach (['facturier', 'admin', 'direction'] as $role) {
            foreach ($users as $user) {
                if ($user->role === $role) {
                    return $user;
                }
            }
        }

        return $users[0] ?? null;
    }
}
