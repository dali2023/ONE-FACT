<?php

namespace App\Tests\Service;

use App\Entity\CommercialDocument;
use App\Entity\CompanyMembership;
use App\Entity\Payment;
use App\Entity\Product;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Service\DocumentService;
use App\Service\DunningService;
use App\Service\InvoiceService;
use App\Service\PaymentService;
use App\Service\StockService;
use App\Tests\DatabaseTestCase;

/**
 * Test approfondi des règlements clients, comparés aux annulations (de règlement) et aux avoirs :
 * affectation, soldes, statuts, annulation, remboursement, ordre des opérations et cohérence globale.
 */
class CustomerPaymentsTest extends DatabaseTestCase
{
    private DocumentService $docs;
    private PaymentService $pay;
    private InvoiceService $inv;
    private $company;
    private $wh;
    private User $user;
    private ThirdParty $customer;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docs = self::getContainer()->get(DocumentService::class);
        $this->pay = self::getContainer()->get(PaymentService::class);
        $this->inv = self::getContainer()->get(InvoiceService::class);
        $this->company = $this->company();
        $this->wh = $this->warehouse($this->company, 'W');
        $u = new User();
        $u->email = 'fin@t.io';
        $u->name = 'Fin';
        $u->password = 'x';
        $u->company = $this->company;
        $u->role = 'admin';
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $this->company;
        $m->role = 'admin';
        $this->em->persist($m);
        $this->user = $u;
        $this->customer = $this->customer($this->company, 'C1');
        $this->product = $this->product($this->company, 'PAY1', '100.000');
        $this->em->flush();
        self::getContainer()->get(StockService::class)->move($this->product, $this->wh, 1000, 'receipt', 'INIT', null, $u, $this->company, 60.0);
        $this->em->flush();
    }

    /** Facture validée de $qty × 100 HT (total = ce qu'indique le document). */
    private function invoice(float $qty = 10, ?ThirdParty $customer = null): CommercialDocument
    {
        $customer ??= $this->customer;
        $o = $this->docs->createDocument($this->company, 'order', $customer, $this->user, ['warehouse_id' => $this->wh->id, 'items' => [['product_id' => $this->product->id, 'quantity' => $qty]]]);
        $this->docs->confirmOrder($o, $this->user);
        $d = $this->docs->createFromSource($o, $this->user);
        $this->docs->validateDelivery($d, $this->user);
        $i = $this->docs->createFromSource($d, $this->user);
        $this->docs->validateInvoice($i, $this->user);

        return $i;
    }

    private function payment(float $amount, array $alloc = [], ?ThirdParty $customer = null, string $method = 'virement'): Payment
    {
        return $this->pay->recordPayment($this->company, $customer ?? $this->customer, $this->user, ['amount' => $amount, 'method' => $method, 'date' => date('Y-m-d')], $alloc);
    }

    /** Avoir validé (sans remise en stock) sur la facture : fraction des quantités facturées. */
    private function credit(CommercialDocument $invoice, float $qty): CommercialDocument
    {
        $c = $this->docs->createFromSource($invoice, $this->user, [$invoice->lines->first()->id => $qty]);
        $this->docs->validateCreditNote($c, $this->user, false);

        return $c;
    }

    private function balance(CommercialDocument $i): float
    {
        $this->em->flush();

        return $this->inv->getBalance($i);
    }

    private function assertInvoiceIdentity(CommercialDocument $i, string $msg = ''): void
    {
        $this->em->flush();
        $s = $this->inv->getSettlement($i);
        $expected = max(0.0, (float) $i->total - $s['paid'] - $s['credited']);
        $this->assertEqualsWithDelta($expected, $s['balance'], 0.0005, "solde = total − payé − avoirs $msg");
        $want = $s['settled'] ? 'paid' : ($s['paid'] + $s['credited'] > 0.0005 ? 'partially_paid' : 'validated');
        $this->assertSame($want, $i->status, "statut cohérent avec les montants $msg");
    }

    // ============================ règlements simples ============================

    public function testFullAndPartialPaymentsDriveInvoiceStatus(): void
    {
        $i = $this->invoice(10);
        $total = (float) $i->total;
        $this->assertSame('validated', $i->status);
        $p1 = $this->payment(300, [$i->id => 300]);
        $this->assertSame('partially_paid', $i->status);
        $this->assertEqualsWithDelta($total - 300, $this->balance($i), 0.0005);
        $p2 = $this->payment($total - 300, [$i->id => $total - 300]);
        $this->assertSame('paid', $i->status);
        $this->assertEqualsWithDelta(0.0, $this->balance($i), 0.0005);
        $this->assertSame('posted', $p1->status);
        $this->assertEqualsWithDelta(0.0, $p2->getUnallocatedAmount(), 0.0005);
        $this->assertInvoiceIdentity($i);
    }

    public function testPaymentValidationsAndRefusals(): void
    {
        $i = $this->invoice(10);
        $total = (float) $i->total;
        $other = $this->customer($this->company, 'C2');
        $this->em->flush();
        $draftInvoice = $this->docs->createFromSource($this->confirmed(), $this->user);
        $cases = [
            'montant nul' => fn () => $this->payment(0, [$i->id => 0]),
            'montant négatif' => fn () => $this->payment(-5, []),
            'mode invalide' => fn () => $this->payment(10, [], null, 'troc'),
            'plus que le solde' => fn () => $this->payment($total + 50, [$i->id => $total + 50]),
            'plus que le règlement' => fn () => $this->payment(100, [$i->id => 150]),
            'facture brouillon' => fn () => $this->payment(10, [$draftInvoice->id => 10]),
            'facture d’un autre client' => fn () => $this->payment(10, [$i->id => 10], $other),
            'fournisseur' => fn () => $this->pay->recordPayment($this->company, $this->supplierParty(), $this->user, ['amount' => 5, 'method' => 'virement'], []),
        ];
        foreach ($cases as $label => $call) {
            try {
                $call();
                $this->fail("refus attendu : $label");
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->em->clear();
        $this->assertSame(0, (int) $this->em->createQuery('SELECT COUNT(p.id) FROM '.Payment::class.' p')->getSingleScalarResult(), 'aucun règlement créé par les refus');
    }

    private function confirmed(): CommercialDocument
    {
        $o = $this->docs->createDocument($this->company, 'order', $this->customer, $this->user, ['warehouse_id' => $this->wh->id, 'items' => [['product_id' => $this->product->id, 'quantity' => 1]]]);
        $this->docs->confirmOrder($o, $this->user);
        $d = $this->docs->createFromSource($o, $this->user);
        $this->docs->validateDelivery($d, $this->user);

        return $d;
    }

    private function supplierParty(): ThirdParty
    {
        $s = $this->customer($this->company, 'F9');
        $s->type = 'supplier';
        $this->em->flush();

        return $s;
    }

    public function testAdvancePaymentUnallocatedThenAllocatedLaterViaUpdate(): void
    {
        $i = $this->invoice(10);
        $p = $this->payment(400); // acompte sans affectation
        $this->assertEqualsWithDelta(400.0, $p->getUnallocatedAmount(), 0.0005);
        $this->assertSame('validated', $i->status, 'non affecté : la facture reste ouverte');
        $this->assertCount(1, self::getContainer()->get(DunningService::class)->overpayments($this->company), 'visible dans les trop-perçus à affecter');
        $this->pay->updatePayment($p, [], $this->user, [$i->id => 400]);
        $this->assertSame('partially_paid', $i->status);
        $this->assertEqualsWithDelta(0.0, $p->getUnallocatedAmount(), 0.0005);
        $this->assertCount(0, self::getContainer()->get(DunningService::class)->overpayments($this->company));
        $this->assertInvoiceIdentity($i);
    }

    public function testOnePaymentSplitOverTwoInvoices(): void
    {
        $a = $this->invoice(5);
        $b = $this->invoice(5);
        $ta = (float) $a->total;
        $p = $this->payment($ta + 100, [$a->id => $ta, $b->id => 100]);
        $this->assertSame('paid', $a->status);
        $this->assertSame('partially_paid', $b->status);
        $this->assertEqualsWithDelta(0.0, $p->getUnallocatedAmount(), 0.0005);
        // l'annulation du règlement rouvre les deux factures
        $this->pay->cancelPayment($p, $this->user, 'Chèque impayé');
        $this->assertSame('validated', $a->status);
        $this->assertSame('validated', $b->status);
        $this->assertEqualsWithDelta($ta, $this->balance($a), 0.0005);
        $this->assertInvoiceIdentity($a);
        $this->assertInvoiceIdentity($b);
    }

    // ============================ annulation de règlement ============================

    public function testCancelPaymentRules(): void
    {
        $i = $this->invoice(10);
        $p = $this->payment(200, [$i->id => 200]);
        foreach (['', '  '] as $bad) {
            try {
                $this->pay->cancelPayment($p, $this->user, $bad);
                $this->fail('motif obligatoire');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->pay->reconcilePayment($p, $this->user, true, 'REL-1');
        try {
            $this->pay->cancelPayment($p, $this->user, 'Erreur');
            $this->fail('rapproché : à dé-rapprocher d’abord');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->pay->reconcilePayment($p, $this->user, false);
        $this->pay->cancelPayment($p, $this->user, 'Erreur de saisie');
        $this->assertTrue($p->isCancelled());
        $this->assertSame('validated', $i->status);
        try {
            $this->pay->cancelPayment($p, $this->user, 'Encore');
            $this->fail('déjà annulé');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        foreach ([fn () => $this->pay->updatePayment($p, ['amount' => 50], $this->user), fn () => $this->pay->refundPayment($p, $this->user, 10, 'x'), fn () => $this->pay->reconcilePayment($p, $this->user)] as $call) {
            try {
                $call();
                $this->fail('un règlement annulé est figé');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        // l'annulation libère le solde : on peut ré-encaisser
        $this->payment((float) $i->total, [$i->id => (float) $i->total]);
        $this->assertSame('paid', $i->status);
    }

    // ============================ règlements vs avoirs ============================

    public function testCreditNoteAndPaymentShareTheSameBalance(): void
    {
        $i = $this->invoice(10);
        $total = (float) $i->total;
        $c = $this->credit($i, 3); // 30 % de la facture
        $creditTotal = (float) $c->total;
        $this->assertEqualsWithDelta($creditTotal, $total * 0.3, 0.02);
        $this->assertSame('partially_paid', $i->status, 'un avoir seul rend la facture partiellement soldée');
        $this->assertEqualsWithDelta($total - $creditTotal, $this->balance($i), 0.0005);
        // le règlement ne peut pas dépasser le solde net d'avoir
        try {
            $this->payment($total, [$i->id => $total]);
            $this->fail('dépasse le solde après avoir');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->payment($total - $creditTotal, [$i->id => $total - $creditTotal]);
        $this->assertSame('paid', $i->status);
        $this->assertInvoiceIdentity($i);
    }

    public function testCancellingThePaymentAfterACreditNoteRestoresOnlyTheUncreditedBalance(): void
    {
        $i = $this->invoice(10);
        $total = (float) $i->total;
        $p = $this->payment($total / 2, [$i->id => $total / 2]);
        $c = $this->credit($i, 2);
        $this->assertEqualsWithDelta($total - $total / 2 - (float) $c->total, $this->balance($i), 0.0005);
        $this->pay->cancelPayment($p, $this->user, 'Retour banque');
        $this->assertEqualsWithDelta($total - (float) $c->total, $this->balance($i), 0.0005);
        $this->assertSame('partially_paid', $i->status, 'l’avoir continue de réduire la dette');
        $this->assertInvoiceIdentity($i);
    }

    public function testFullCreditNoteSettlesInvoiceAndBlocksFurtherPayments(): void
    {
        $i = $this->invoice(4);
        $this->credit($i, 4);
        $this->assertSame('paid', $i->status, 'facture intégralement avoirée = soldée');
        $this->assertEqualsWithDelta(0.0, $this->balance($i), 0.0005);
        try {
            $this->payment(10, [$i->id => 10]);
            $this->fail('facture soldée par avoir : plus d’encaissement');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    /** Un avoir émis après encaissement total crée une créance du client : elle ne doit pas disparaître silencieusement. */
    public function testCreditNoteAfterFullPaymentCreatesAVisibleCustomerCredit(): void
    {
        $i = $this->invoice(10);
        $total = (float) $i->total;
        $this->payment($total, [$i->id => $total]);
        $this->assertSame('paid', $i->status);
        $c = $this->credit($i, 4);
        $due = $this->customerCreditDue($i);
        $this->assertEqualsWithDelta((float) $c->total, $due, 0.02, 'le client a payé 100 % d’une facture désormais avoirée à 40 % : 40 % lui sont dus');
    }

    /** Montant payé en trop sur une facture (règlements + avoirs au-delà du total). */
    private function customerCreditDue(CommercialDocument $i): float
    {
        $this->em->flush();
        $s = $this->inv->getSettlement($i);

        return round(max(0.0, $s['paid'] + $s['credited'] - (float) $i->total), 3);
    }

    // ============================ remboursements ============================

    public function testRefundOnlyTheUnallocatedPartAndCancelAfterRefundIsConsistent(): void
    {
        $i = $this->invoice(10);
        $p = $this->payment(500, [$i->id => 300]); // 200 non affectés
        foreach ([201, 0, -5] as $bad) {
            try {
                $this->pay->refundPayment($p, $this->user, $bad, 'Test');
                $this->fail("remboursement $bad refusé");
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->pay->refundPayment($p, $this->user, 120, 'Trop perçu');
        $this->assertEqualsWithDelta(80.0, $p->getUnallocatedAmount(), 0.0005);
        $this->assertEqualsWithDelta(380.0, $p->getNetAmount(), 0.0005);
        $this->assertSame('posted', $p->status);
        // annuler un règlement déjà remboursé en partie ferait réapparaître 120 d'argent déjà rendu au client
        $refused = false;
        try {
            $this->pay->cancelPayment($p, $this->user, 'Erreur');
        } catch (\DomainException) {
            $refused = true;
        }
        $this->assertTrue($refused, 'un règlement partiellement remboursé ne doit pas pouvoir être purement annulé : le remboursement serait perdu de la trace comptable');
    }

    public function testPaymentAmountCannotBeEditedBelowAllocatedOrRefunded(): void
    {
        $i = $this->invoice(10);
        $p = $this->payment(500, [$i->id => 300]);
        try {
            $this->pay->updatePayment($p, ['amount' => 250], $this->user);
            $this->fail('moins que l’affecté');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->pay->updatePayment($p, ['amount' => 350], $this->user);
        $this->assertEqualsWithDelta(50.0, $p->getUnallocatedAmount(), 0.0005);
        $this->pay->refundPayment($p, $this->user, 40, 'Partiel');
        try {
            $this->pay->updatePayment($p, ['amount' => 30], $this->user);
            $this->fail('moins que le remboursé');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->assertInvoiceIdentity($i);
    }

    // ============================ bons de livraison (acomptes) ============================

    public function testPaymentOnDeliveryMovesToTheInvoiceAndStaysCancellable(): void
    {
        $o = $this->docs->createDocument($this->company, 'order', $this->customer, $this->user, ['warehouse_id' => $this->wh->id, 'items' => [['product_id' => $this->product->id, 'quantity' => 5]]]);
        $this->docs->confirmOrder($o, $this->user);
        $d = $this->docs->createFromSource($o, $this->user);
        $this->docs->validateDelivery($d, $this->user);
        $p = $this->payment(200, [$d->id => 200]); // encaissé sur le BL avant facturation
        $i = $this->docs->createFromSource($d, $this->user);
        $this->docs->validateInvoice($i, $this->user);
        $this->assertSame('partially_paid', $i->status, 'l’encaissement sur BL est transféré sur la facture');
        $this->assertEqualsWithDelta((float) $i->total - 200, $this->balance($i), 0.0005);
        $this->pay->cancelPayment($p, $this->user, 'Chèque rejeté');
        $this->assertSame('validated', $i->status);
        $this->assertEqualsWithDelta((float) $i->total, $this->balance($i), 0.0005);
        $this->assertInvoiceIdentity($i);
    }

    // ============================ encours, relances, arrondis ============================

    public function testCustomerOutstandingFollowsPaymentsCreditsAndCancellations(): void
    {
        $a = $this->invoice(5);
        $b = $this->invoice(5);
        $t = (float) $a->total + (float) $b->total;
        $this->assertEqualsWithDelta($t, $this->inv->getCustomerOutstanding($this->customer), 0.0005);
        $p = $this->payment(100, [$a->id => 100]);
        $c = $this->credit($b, 1);
        $this->em->flush();
        $this->assertEqualsWithDelta($t - 100 - (float) $c->total, $this->inv->getCustomerOutstanding($this->customer), 0.0005);
        $this->pay->cancelPayment($p, $this->user, 'Annulé');
        $this->assertEqualsWithDelta($t - (float) $c->total, $this->inv->getCustomerOutstanding($this->customer), 0.0005);
        $aging = $this->inv->getAging($this->company);
        $this->assertEqualsWithDelta($t - (float) $c->total, $aging['total'], 0.0005, 'la balance âgée reprend l’encours');
        $this->assertEqualsWithDelta($aging['total'], array_sum($aging['buckets']), 0.0005);
    }

    public function testThreeDecimalsCompanyKeepsMillimesInPaymentsAndBalances(): void
    {
        $this->company->amountDecimals = 3;
        $this->em->flush();
        $i = $this->invoice(3);
        $total = (float) $i->total;
        $part = round($total / 3, 3);
        $this->payment($part, [$i->id => $part]);
        $this->payment($part, [$i->id => $part]);
        $this->assertEqualsWithDelta(round($total - 2 * $part, 3), $this->balance($i), 0.0005);
        $this->payment(round($total - 2 * $part, 3), [$i->id => round($total - 2 * $part, 3)]);
        $this->assertSame('paid', $i->status);
        $this->assertInvoiceIdentity($i);
    }

    // ================= test différentiel : opérations aléatoires vs modèle =================

    /**
     * Suite aléatoire reproductible de règlements, annulations de règlement, avoirs, remboursements et nouveaux règlements
     * sur plusieurs factures ; un modèle arithmétique indépendant recalcule payé / avoirs / solde / statut de chaque facture.
     */
    public function testRandomisedSequenceMatchesIndependentReceivablesModel(): void
    {
        ini_set('memory_limit', '1G');
        mt_srand(20261223);
        $invoices = [];
        $model = [];
        for ($k = 0; $k < 4; ++$k) {
            $inv = $this->invoice(6 + $k);
            $invoices[$k] = $inv;
            $model[$k] = ['total' => (float) $inv->total, 'credits' => 0.0, 'creditedQty' => 0.0, 'qty' => 6.0 + $k];
        }
        /** @var list<array{p: Payment, alloc: array<int, float>, live: bool}> $payments */
        $payments = [];
        $log = [];
        for ($step = 1; $step <= 90; ++$step) {
            $op = mt_rand(1, 100);
            $k = mt_rand(0, 3);
            $inv = $invoices[$k];
            $paid = static fn (int $k) => array_sum(array_map(static fn ($pp) => $pp['live'] ? ($pp['alloc'][$k] ?? 0.0) : 0.0, $GLOBALS['__pay']));
            $GLOBALS['__pay'] = $payments;
            $balance = max(0.0, $model[$k]['total'] - $model[$k]['credits'] - $paid($k));
            if ($op <= 45) { // règlement partiel ou solde
                if ($balance < 0.01) {
                    continue;
                }
                $amt = round($balance * (mt_rand(0, 1) ? 1.0 : mt_rand(10, 90) / 100), 2);
                if ($amt <= 0.0) {
                    continue;
                }
                $p = $this->payment($amt, [$inv->id => $amt]);
                $payments[] = ['p' => $p, 'alloc' => [$k => $amt], 'live' => true];
                $log[] = "$step pay inv$k $amt";
            } elseif ($op <= 65) { // annulation d'un règlement vivant
                $live = array_keys(array_filter($payments, fn ($x) => $x['live']));
                if (!$live) {
                    continue;
                }
                $j = $live[mt_rand(0, count($live) - 1)];
                $this->pay->cancelPayment($payments[$j]['p'], $this->user, 'Annulation test');
                $payments[$j]['live'] = false;
                $log[] = "$step cancel pay$j";
            } elseif ($op <= 85) { // avoir d'une unité (si encore avoirable)
                if ($model[$k]['creditedQty'] + 1 > $model[$k]['qty'] + 0.0005) {
                    continue;
                }
                $c = $this->credit($inv, 1);
                $model[$k]['credits'] += (float) $c->total;
                $model[$k]['creditedQty'] += 1;
                $log[] = "$step credit inv$k ".$c->total;
            } else { // remboursement du non affecté d'un règlement : ici tout est affecté ⇒ refus attendu
                $live = array_keys(array_filter($payments, fn ($x) => $x['live']));
                if (!$live) {
                    continue;
                }
                $j = $live[mt_rand(0, count($live) - 1)];
                try {
                    $this->pay->refundPayment($payments[$j]['p'], $this->user, 1, 'Test');
                    $this->fail("$step : remboursement d'un règlement entièrement affecté accepté");
                } catch (\DomainException) {
                    $this->addToAssertionCount(1);
                }
            }
            $this->em->flush();
            $GLOBALS['__pay'] = $payments;
            foreach ($invoices as $kk => $iv) {
                $p = $paid($kk);
                $bal = max(0.0, $model[$kk]['total'] - $model[$kk]['credits'] - $p);
                $ctx = "étape $step inv$kk\n".implode("\n", array_slice($log, -5));
                $this->assertEqualsWithDelta($bal, $this->inv->getBalance($iv), 0.005, "solde $ctx");
                $want = $bal <= 0.005 ? 'paid' : ($p + $model[$kk]['credits'] > 0.005 ? 'partially_paid' : 'validated');
                $this->assertSame($want, $iv->status, "statut $ctx");
            }
        }
        unset($GLOBALS['__pay']);
        $this->assertGreaterThan(30, count($log));
    }

    // ============================ relevé de compte ============================

    public function testCustomerStatementReconcilesWithOutstandingThroughPaymentsCreditsAndCancellations(): void
    {
        $st = self::getContainer()->get(\App\Service\StatementService::class);
        $a = $this->invoice(5);
        $b = $this->invoice(5);
        $p = $this->payment(100, [$a->id => 100]);
        $p2 = $this->payment(50, [$b->id => 50]);
        $c = $this->credit($b, 1);
        $this->pay->cancelPayment($p2, $this->user, 'Retour banque');
        $this->em->flush();
        $today = new \DateTimeImmutable('today');
        $r = $st->build($this->customer, null, $today);
        $this->assertEqualsWithDelta($this->inv->getCustomerOutstanding($this->customer), $r['closing'], 0.0005, 'solde du relevé = encours client');
        $this->assertEqualsWithDelta((float) $a->total + (float) $b->total, $r['debit'], 0.0005);
        $this->assertEqualsWithDelta(100 + (float) $c->total, $r['credit'], 0.0005, 'règlement annulé absent, avoir présent');
        $this->assertEqualsWithDelta(0.0, $r['opening'], 0.0005);
        $this->assertEqualsWithDelta($r['closing'], array_sum($r['aging']), 0.0005, 'échéancier = solde');
        // une période commençant demain : tout passe dans le solde d'ouverture
        $later = $st->build($this->customer, $today->modify('+1 day'), $today->modify('+30 days'));
        $this->assertSame([], $later['rows']);
        $this->assertEqualsWithDelta($r['closing'], $later['opening'], 0.0005);
        $this->assertEqualsWithDelta($later['opening'], $later['closing'], 0.0005);
    }
}
