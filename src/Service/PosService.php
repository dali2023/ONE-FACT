<?php

namespace App\Service;

use App\Entity\CashSession;
use App\Entity\Company;
use App\Entity\CommercialDocument;
use App\Entity\Payment;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Warehouse;
use Doctrine\ORM\EntityManagerInterface;

/** Caisse : sessions et vente comptoir (commande → livraison → facture → règlement en une opération). */
class PosService
{
    public function __construct(
        private EntityManagerInterface $em,
        private DocumentService $documents,
        private PaymentService $payments,
        private LoyaltyService $loyalty,
        private AuditService $audit,
    ) {
    }

    public function currentSession(Company $company, User $user): ?CashSession
    {
        return $this->em->getRepository(CashSession::class)->findOneBy(['company' => $company, 'openedBy' => $user, 'status' => 'open']);
    }

    public function open(Company $company, User $user, Warehouse $warehouse, float $openingFloat): CashSession
    {
        if ($this->currentSession($company, $user)) {
            throw new \DomainException('Une session de caisse est déjà ouverte.');
        }
        $s = new CashSession();
        $s->company = $company;
        $s->warehouse = $warehouse;
        $s->openedBy = $user;
        $s->openingFloat = AmountService::toStorageString($company, max(0, $openingFloat));
        $this->em->persist($s);
        $this->em->flush();
        $this->audit->log('create', 'cash_session', $s->id, 'Ouverture de caisse');

        return $s;
    }

    /** Espèces attendues = fond + règlements espèces de la session. */
    public function expectedCash(CashSession $s): float
    {
        $sum = (float) $this->em->createQuery("SELECT COALESCE(SUM(p.amount), 0) FROM App\\Entity\\Payment p WHERE p.cashSession = :s AND p.method = 'especes' AND p.status <> 'cancelled'")
            ->setParameter('s', $s)->getSingleScalarResult();

        return AmountService::roundForCompany($s->company, (float) $s->openingFloat + $sum);
    }

    /** @return array<string, float> règlements de la session par mode */
    public function totalsByMethod(CashSession $s): array
    {
        $rows = $this->em->createQuery("SELECT p.method m, SUM(p.amount) t FROM App\\Entity\\Payment p WHERE p.cashSession = :s AND p.status <> 'cancelled' GROUP BY p.method")->setParameter('s', $s)->getResult();
        $out = [];
        foreach ($rows as $r) {
            $out[$r['m']] = (float) $r['t'];
        }

        return $out;
    }

    public function close(CashSession $s, float $counted, ?string $note): void
    {
        if (!$s->isOpen()) {
            throw new \DomainException('Session déjà clôturée.');
        }
        $s->expectedCash = AmountService::toStorageString($s->company, $this->expectedCash($s));
        $s->countedCash = AmountService::toStorageString($s->company, $counted);
        $s->closedAt = new \DateTimeImmutable();
        $s->status = 'closed';
        $s->note = $note ? mb_substr($note, 0, 255) : null;
        $this->em->flush();
        $this->audit->log('update', 'cash_session', $s->id, sprintf('Clôture de caisse (écart %s)', number_format((float) $s->getVariance(), AmountService::decimalsFor($s->company), ',', ' ')));
    }

    public function counterCustomer(Company $company): ThirdParty
    {
        $repo = $this->em->getRepository(ThirdParty::class);
        $c = $repo->findOneBy(['company' => $company, 'code' => 'CPT']);
        if (!$c) {
            $c = new ThirdParty();
            $c->company = $company;
            $c->code = 'CPT';
            $c->type = 'customer';
            $c->name = 'Client comptoir';
            $c->paymentTerms = 0;
            $this->em->persist($c);
            $this->em->flush();
        }

        return $c;
    }

    /**
     * @param list<array{product_id: int, quantity: mixed, unit_price?: mixed}> $items
     * @param array<string, float>                                           $tenders  mode => montant remis
     */
    public function sell(CashSession $session, User $user, ?ThirdParty $customer, array $items, array $tenders, int $redeemPoints = 0): CommercialDocument
    {
        if (!$session->isOpen()) {
            throw new \DomainException('La session de caisse est clôturée.');
        }
        $company = $session->company;
        $customer ??= $this->counterCustomer($company);
        if ($redeemPoints > 0 && ($customer->code === 'CPT' || $customer->loyaltyPoints < $redeemPoints || !$company->loyaltyEnabled)) {
            throw new \DomainException('Utilisation de points impossible (programme inactif, client comptoir ou solde insuffisant).');
        }
        $order = $this->documents->createDocument($company, 'order', $customer, $user, ['warehouse_id' => $session->warehouse->id, 'items' => $items, 'payment_terms' => 0]);
        if ($order->lines->count() === 0) {
            throw new \DomainException('Le ticket est vide.');
        }
        $order->cashSession = $session;
        $this->documents->confirmOrder($order, $user);
        $delivery = $this->documents->createFromSource($order, $user);
        $this->documents->validateDelivery($delivery, $user);
        $invoice = $this->documents->createFromSource($delivery, $user);
        $invoice->cashSession = $session;
        $this->documents->validateInvoice($invoice, $user);
        $total = (float) $invoice->total;

        $pointsAmount = min($total, $this->loyalty->valueOf($company, $redeemPoints));
        $remaining = AmountService::roundForCompany($company, $total - $pointsAmount);
        $tendered = array_sum($tenders);
        if ($tendered + AmountService::tolerance($company) < $remaining) {
            throw new \DomainException(sprintf('Montant remis insuffisant : %s restant dû, %s remis. La facture %s reste à régler.', number_format($remaining, AmountService::decimalsFor($company), ',', ' '), number_format($tendered, AmountService::decimalsFor($company), ',', ' '), $invoice->number));
        }
        $date = (new \DateTimeImmutable('today'))->format('Y-m-d');
        if ($pointsAmount > 0) {
            $p = $this->payments->recordPayment($company, $customer, $user, ['amount' => $pointsAmount, 'method' => 'fidelite', 'date' => $date, 'reference' => $invoice->number], [$invoice->id => (string) $pointsAmount]);
            $p->cashSession = $session;
            $this->loyalty->record($customer, -$redeemPoints, 'redeem', $invoice->number);
        }
        foreach ($tenders as $method => $amount) {
            $amount = min((float) $amount, $remaining);
            if ($amount <= 0) {
                continue;
            }
            $p = $this->payments->recordPayment($company, $customer, $user, ['amount' => $amount, 'method' => $method, 'date' => $date, 'reference' => $invoice->number], [$invoice->id => (string) $amount]);
            $p->cashSession = $session;
            $remaining = AmountService::roundForCompany($company, $remaining - $amount);
        }
        $this->em->flush();
        if ($customer->code !== 'CPT') {
            $this->loyalty->record($customer, $this->loyalty->pointsFor($company, $total), 'earn', $invoice->number);
        }
        $this->audit->log('create', 'document', $invoice->id, sprintf('Vente comptoir %s (%.2f)', $invoice->number, $total));

        return $invoice;
    }
}
