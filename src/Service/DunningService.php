<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\DunningLevel;
use App\Entity\InvoiceDispute;
use App\Entity\Payment;
use App\Entity\PaymentPromise;
use Doctrine\ORM\EntityManagerInterface;

/** Litiges, promesses de paiement, niveaux de relance et trop-perçus. */
class DunningService
{
    public function __construct(private EntityManagerInterface $em, private AuditService $audit)
    {
    }

    /** Les relances automatiques sont suspendues par un litige ouvert ou une promesse en attente non échue. */
    public function isSuspended(CommercialDocument $invoice, ?\DateTimeImmutable $today = null): bool
    {
        $today ??= new \DateTimeImmutable('today');
        if ($this->em->getRepository(InvoiceDispute::class)->findOneBy(['invoice' => $invoice, 'status' => 'open'])) {
            return true;
        }
        foreach ($this->em->getRepository(PaymentPromise::class)->findBy(['invoice' => $invoice, 'status' => 'pending']) as $p) {
            if ($p->promisedDate >= $today) {
                return true;
            }
        }

        return false;
    }

    /** Marque tenues/non tenues les promesses échues selon le solde de la facture. */
    public function refreshPromises(Company $company, ?\DateTimeImmutable $today = null): int
    {
        $today ??= new \DateTimeImmutable('today');
        $n = 0;
        foreach ($this->em->getRepository(PaymentPromise::class)->findBy(['company' => $company, 'status' => 'pending']) as $p) {
            $inv = $p->invoice;
            $paid = in_array($inv->status, ['paid', 'cancelled'], true);
            if ($paid) {
                $p->status = 'kept';
                ++$n;
            } elseif ($p->promisedDate < $today) {
                $p->status = 'broken';
                ++$n;
            }
        }
        if ($n) {
            $this->em->flush();
        }

        return $n;
    }

    public function findInvoice(Company $company, string $number): CommercialDocument
    {
        $inv = $this->em->getRepository(CommercialDocument::class)->findOneBy(['company' => $company, 'type' => 'invoice', 'number' => trim($number)]);
        if (!$inv) {
            throw new \DomainException(sprintf('Facture « %s » introuvable.', $number));
        }

        return $inv;
    }

    /** @return list<array{payment: Payment, amount: float}> */
    public function overpayments(Company $company): array
    {
        $rows = [];
        $payments = $this->em->getRepository(Payment::class)->findBy(['company' => $company], ['date' => 'DESC', 'id' => 'DESC'], 300);
        foreach ($payments as $p) {
            $u = $p->getUnallocatedAmount();
            if ($u > AmountService::tolerance($company)) {
                $rows[] = ['payment' => $p, 'amount' => $u];
            }
        }

        return $rows;
    }

    public function seedDefaultLevels(Company $company): void
    {
        $defs = [
            [1, 'Rappel amiable', 7, "Bonjour,\nSauf erreur de notre part, la facture {numero} de {solde} {devise}, échue le {echeance}, reste impayée ({retard} jours). Merci de régulariser."],
            [2, 'Relance ferme', 21, "Malgré notre précédent rappel, la facture {numero} ({solde} {devise}) demeure impayée depuis {retard} jours. Nous vous demandons de la régler sous 8 jours."],
            [3, 'Mise en demeure', 45, "La facture {numero} ({solde} {devise}) est impayée depuis {retard} jours. Sans règlement sous 8 jours, nous engagerons une procédure de recouvrement. {societe}"],
        ];
        foreach ($defs as [$lvl, $label, $days, $body]) {
            $l = new DunningLevel();
            $l->company = $company;
            $l->level = $lvl;
            $l->label = $label;
            $l->daysAfterDue = $days;
            $l->subject = 'Relance '.$lvl.' — facture {numero}';
            $l->body = $body;
            $this->em->persist($l);
        }
        $this->em->flush();
    }
}
