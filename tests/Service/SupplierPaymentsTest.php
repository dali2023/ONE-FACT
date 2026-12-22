<?php

namespace App\Tests\Service;

use App\Entity\CompanyMembership;
use App\Entity\SupplierInvoice;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Service\SupplierInvoiceService;
use App\Tests\DatabaseTestCase;

/**
 * Règlements fournisseurs comparés aux annulations (de règlement, de facture) et aux avoirs fournisseur :
 * même grille de vérification que les règlements clients (solde = total − payé − avoirs, statut cohérent, refus).
 */
class SupplierPaymentsTest extends DatabaseTestCase
{
    private SupplierInvoiceService $svc;
    private ThirdParty $supplier;
    private User $user;
    private $c;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = self::getContainer()->get(SupplierInvoiceService::class);
        $this->c = $this->company();
        $this->supplier = $this->customer($this->c, 'F1');
        $this->supplier->type = 'supplier';
        $u = new User();
        $u->email = 'dir@t.io';
        $u->name = 'Dir';
        $u->password = 'x';
        $u->company = $this->c;
        $u->role = 'admin';
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $this->c;
        $m->role = 'admin';
        $this->em->persist($m);
        $this->user = $u;
        $this->em->flush();
    }

    /** Facture libre (sans commande) approuvée : total TTC = $ht × (1 + 20 %). */
    private function invoice(float $ht = 500): SupplierInvoice
    {
        $i = $this->svc->save($this->c, $this->user, $this->supplier, [
            'supplier_reference' => 'FF-'.(++$this->seq), 'invoice_date' => date('Y-m-d'),
        ], [['designation' => 'Prestation', 'quantity' => 1, 'unit_price' => $ht, 'tax_rate' => 20]]);
        $this->svc->approve($i, $this->user, null);

        return $i;
    }

    private function refused(callable $call, string $why): void
    {
        try {
            $call();
            $this->fail("refus attendu : $why");
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertIdentity(SupplierInvoice $i, string $ctx = ''): void
    {
        $total = (float) $i->total;
        $paid = (float) $i->paidAmount;
        $credited = (float) $i->creditedAmount;
        $this->assertEqualsWithDelta(max(0.0, $total - $paid - $credited), $i->getBalance(), 0.0005, "solde $ctx");
        $this->assertEqualsWithDelta(max(0.0, $paid + $credited - $total), $i->getSupplierRefundDue(), 0.0005, "trop-perçu $ctx");
        $want = $i->getBalance() <= 0.0005 ? 'paid' : ($paid + $credited > 0.0005 ? 'partially_paid' : 'approved');
        $this->assertSame($want, $i->status, "statut $ctx");
    }

    public function testPartialThenFullPaymentDrivesStatus(): void
    {
        $i = $this->invoice(500); // 600 TTC
        $this->assertEqualsWithDelta(600.0, (float) $i->total, 0.0005);
        $this->svc->pay($i, $this->user, 250, 'VIR-1');
        $this->assertSame('partially_paid', $i->status);
        $this->assertEqualsWithDelta(350.0, $i->getBalance(), 0.0005);
        $this->svc->pay($i, $this->user, 350, 'VIR-2');
        $this->assertSame('paid', $i->status);
        $this->assertIdentity($i);
        $this->refused(fn () => $this->svc->pay($i, $this->user, 1, null), 'facture soldée');
    }

    public function testPaymentRefusals(): void
    {
        $i = $this->invoice(500);
        $this->refused(fn () => $this->svc->pay($i, $this->user, 0, null), 'montant nul');
        $this->refused(fn () => $this->svc->pay($i, $this->user, -10, null), 'montant négatif');
        $this->refused(fn () => $this->svc->pay($i, $this->user, 600.01, null), 'plus que le solde');
        $draft = $this->svc->save($this->c, $this->user, $this->supplier, ['supplier_reference' => 'DR-1', 'invoice_date' => date('Y-m-d')], [['designation' => 'X', 'quantity' => 1, 'unit_price' => 10, 'tax_rate' => 0]]);
        $this->refused(fn () => $this->svc->pay($draft, $this->user, 5, null), 'pas encore au bon à payer');
        $this->assertSame('0.000', $i->paidAmount, 'aucun effet de bord des refus');
    }

    // ---------------------------- annulation d'une facture ----------------------------

    public function testInvoiceCancellationRules(): void
    {
        $unpaid = $this->invoice(100);
        $this->refused(fn () => $this->svc->cancel($unpaid, $this->user, ' '), 'motif obligatoire');
        $this->svc->cancel($unpaid, $this->user, 'Doublon');
        $this->assertSame('cancelled', $unpaid->status);
        $this->refused(fn () => $this->svc->pay($unpaid, $this->user, 10, null), 'facture annulée non payable');
        $this->refused(fn () => $this->svc->cancel($unpaid, $this->user, 'Encore'), 'déjà annulée');

        $paid = $this->invoice(100);
        $this->svc->pay($paid, $this->user, 50, null);
        $this->refused(fn () => $this->svc->cancel($paid, $this->user, 'Erreur'), 'déjà partiellement réglée');

        $credited = $this->invoice(100);
        $this->svc->applyCredit($credited, $this->user, 20, 'Remise');
        $this->refused(fn () => $this->svc->cancel($credited, $this->user, 'Erreur'), 'déjà avoirée');
    }

    public function testInvoiceCancellableAgainOnceThePaymentIsReversed(): void
    {
        $i = $this->invoice(100);
        $this->svc->pay($i, $this->user, 120, 'CHQ-9');
        $this->assertSame('paid', $i->status);
        $this->svc->reversePayment($i, $this->user, 120, 'Chèque rejeté');
        $this->assertSame('approved', $i->status, 'règlement entièrement annulé : retour au bon à payer');
        $this->assertEqualsWithDelta(120.0, $i->getBalance(), 0.0005);
        $this->svc->cancel($i, $this->user, 'Facture contestée');
        $this->assertSame('cancelled', $i->status);
    }

    // ---------------------------- annulation de règlement ----------------------------

    public function testReversePaymentFullAndPartial(): void
    {
        $i = $this->invoice(500); // 600
        $this->svc->pay($i, $this->user, 600, null);
        $this->svc->reversePayment($i, $this->user, 200, 'Virement retourné');
        $this->assertSame('partially_paid', $i->status);
        $this->assertEqualsWithDelta(200.0, $i->getBalance(), 0.0005);
        $this->assertIdentity($i);
        $this->svc->pay($i, $this->user, 200, 'VIR-bis');
        $this->assertSame('paid', $i->status);
        $this->svc->reversePayment($i, $this->user, 600, 'Tout annuler');
        $this->assertSame('approved', $i->status);
        $this->assertSame('0.000', $i->paidAmount);
        $this->assertIdentity($i);
    }

    public function testReversePaymentRefusals(): void
    {
        $i = $this->invoice(100); // 120
        $this->refused(fn () => $this->svc->reversePayment($i, $this->user, 10, 'x'), 'rien n’a été réglé');
        $this->svc->pay($i, $this->user, 70, null);
        $this->refused(fn () => $this->svc->reversePayment($i, $this->user, 10, ''), 'motif obligatoire');
        $this->refused(fn () => $this->svc->reversePayment($i, $this->user, 0, 'x'), 'montant nul');
        $this->refused(fn () => $this->svc->reversePayment($i, $this->user, 70.01, 'x'), 'plus que le réglé');
        $this->assertSame('70.000', $i->paidAmount);
    }

    // ---------------------------- avoirs fournisseur ----------------------------

    public function testSupplierCreditReducesBalanceAndSettlesTheInvoice(): void
    {
        $i = $this->invoice(500); // 600
        $this->svc->applyCredit($i, $this->user, 150, 'Marchandise défectueuse', 'AV-F-1');
        $this->assertSame('partially_paid', $i->status, 'un avoir seul rend la facture partiellement soldée');
        $this->assertEqualsWithDelta(450.0, $i->getBalance(), 0.0005);
        $this->refused(fn () => $this->svc->pay($i, $this->user, 500, null), 'au-delà du solde net d’avoir');
        $this->svc->pay($i, $this->user, 450, null);
        $this->assertSame('paid', $i->status);
        $this->assertIdentity($i);
    }

    public function testFullCreditSettlesWithoutAnyPayment(): void
    {
        $i = $this->invoice(100);
        $this->svc->applyCredit($i, $this->user, 120, 'Annulation de la livraison');
        $this->assertSame('paid', $i->status);
        $this->assertEqualsWithDelta(0.0, $i->getBalance(), 0.0005);
        $this->assertEqualsWithDelta(0.0, $i->getSupplierRefundDue(), 0.0005);
        $this->refused(fn () => $this->svc->pay($i, $this->user, 1, null), 'plus rien à payer');
        $this->refused(fn () => $this->svc->applyCredit($i, $this->user, 1, 'Encore'), 'avoirs plafonnés au total');
    }

    public function testCreditAfterFullPaymentCreatesASupplierReceivable(): void
    {
        $i = $this->invoice(500); // 600
        $this->svc->pay($i, $this->user, 600, null);
        $this->svc->applyCredit($i, $this->user, 100, 'Retour de marchandise');
        $this->assertSame('paid', $i->status);
        $this->assertEqualsWithDelta(100.0, $i->getSupplierRefundDue(), 0.0005, 'le fournisseur nous doit 100');
        $this->assertEqualsWithDelta(0.0, $i->getBalance(), 0.0005, 'le solde à payer ne devient jamais négatif');
        $this->assertIdentity($i);
    }

    public function testCreditRefusals(): void
    {
        $i = $this->invoice(100);
        $this->refused(fn () => $this->svc->applyCredit($i, $this->user, 0, 'x'), 'montant nul');
        $this->refused(fn () => $this->svc->applyCredit($i, $this->user, -5, 'x'), 'montant négatif');
        $this->refused(fn () => $this->svc->applyCredit($i, $this->user, 10, ' '), 'motif obligatoire');
        $this->refused(fn () => $this->svc->applyCredit($i, $this->user, 120.01, 'x'), 'plus que le total');
        $draft = $this->svc->save($this->c, $this->user, $this->supplier, ['supplier_reference' => 'DR-2', 'invoice_date' => date('Y-m-d')], [['designation' => 'X', 'quantity' => 1, 'unit_price' => 10, 'tax_rate' => 0]]);
        $this->refused(fn () => $this->svc->applyCredit($draft, $this->user, 5, 'x'), 'facture non approuvée');
        $this->svc->cancel($i, $this->user, 'Annulée');
        $this->refused(fn () => $this->svc->applyCredit($i, $this->user, 5, 'x'), 'facture annulée');
    }

    public function testCreditThenReversePaymentKeepsTheCreditEffect(): void
    {
        $i = $this->invoice(500); // 600
        $this->svc->pay($i, $this->user, 300, null);
        $this->svc->applyCredit($i, $this->user, 200, 'Remise');
        $this->assertEqualsWithDelta(100.0, $i->getBalance(), 0.0005);
        $this->svc->reversePayment($i, $this->user, 300, 'Retour banque');
        $this->assertEqualsWithDelta(400.0, $i->getBalance(), 0.0005, 'l’avoir continue de réduire la dette');
        $this->assertSame('partially_paid', $i->status);
        $this->assertIdentity($i);
    }

    // ------------------- différentiel aléatoire contre un modèle indépendant -------------------

    public function testRandomisedSequenceMatchesIndependentPayablesModel(): void
    {
        mt_srand(20261224);
        $invoices = [];
        $model = [];
        for ($k = 0; $k < 4; ++$k) {
            $invoices[$k] = $this->invoice(100 + 50 * $k);
            $model[$k] = ['total' => (float) $invoices[$k]->total, 'paid' => 0.0, 'credit' => 0.0];
        }
        $ops = 0;
        for ($step = 1; $step <= 150; ++$step) {
            $k = mt_rand(0, 3);
            $i = $invoices[$k];
            $m = &$model[$k];
            $op = mt_rand(1, 100);
            if ($op <= 40) {
                $bal = max(0.0, $m['total'] - $m['paid'] - $m['credit']);
                $amt = round($bal * mt_rand(20, 100) / 100, 2);
                if ($amt < 0.01) {
                    $this->refused(fn () => $this->svc->pay($i, $this->user, 1, null), "étape $step paiement sur facture soldée");
                } else {
                    $this->svc->pay($i, $this->user, $amt, null);
                    $m['paid'] += $amt;
                    ++$ops;
                }
            } elseif ($op <= 65) {
                if ($m['paid'] < 0.01) {
                    $this->refused(fn () => $this->svc->reversePayment($i, $this->user, 1, 'x'), "étape $step annulation sans règlement");
                } else {
                    $amt = round($m['paid'] * mt_rand(30, 100) / 100, 2);
                    $this->svc->reversePayment($i, $this->user, $amt, 'Annulation test');
                    $m['paid'] = max(0.0, $m['paid'] - $amt);
                    ++$ops;
                }
            } elseif ($op <= 85) {
                $room = $m['total'] - $m['credit'];
                $amt = round($room * mt_rand(10, 60) / 100, 2);
                if ($amt < 0.01) {
                    continue;
                }
                $this->svc->applyCredit($i, $this->user, $amt, 'Avoir test');
                $m['credit'] += $amt;
                ++$ops;
            } else {
                // dépassement volontaire : toujours refusé, sans effet
                $this->refused(fn () => $this->svc->applyCredit($i, $this->user, $m['total'] + 1, 'trop'), "étape $step avoir excessif");
            }
            unset($m);
            foreach ($invoices as $kk => $iv) {
                $mm = $model[$kk];
                $this->assertEqualsWithDelta($mm['paid'], (float) $iv->paidAmount, 0.006, "payé inv$kk étape $step");
                $this->assertEqualsWithDelta($mm['credit'], (float) $iv->creditedAmount, 0.006, "avoirs inv$kk étape $step");
                $this->assertEqualsWithDelta(max(0.0, $mm['total'] - $mm['paid'] - $mm['credit']), $iv->getBalance(), 0.012, "solde inv$kk étape $step");
                $this->assertIdentity($iv, "inv$kk étape $step");
            }
        }
        $this->assertGreaterThan(60, $ops);
    }

    public function testSupplierStatementMatchesOpenBalances(): void
    {
        $st = self::getContainer()->get(\App\Service\StatementService::class);
        $a = $this->invoice(500);
        $b = $this->invoice(100);
        $this->svc->pay($a, $this->user, 200, 'VIR');
        $this->svc->applyCredit($a, $this->user, 100, 'Remise');
        $this->svc->pay($b, $this->user, 120, 'VIR2');
        $this->svc->reversePayment($b, $this->user, 20, 'Erreur');
        $r = $st->build($this->supplier, null, new \DateTimeImmutable('today'));
        $this->assertEqualsWithDelta($a->getBalance() + $b->getBalance(), $r['closing'], 0.0005, 'solde du relevé = reste à payer');
        $this->assertEqualsWithDelta(600 + 120 + 20, $r['credit'], 0.0005, 'factures + règlement annulé');
        $this->assertEqualsWithDelta(200 + 120 + 100, $r['debit'], 0.0005, 'règlements bruts + avoir');
        $this->assertEqualsWithDelta($r['closing'], array_sum($r['aging']), 0.0005);
    }

    public function testStatementDatesEachMovementAndShowsCreditsAndReversalsSeparately(): void
    {
        $st = self::getContainer()->get(\App\Service\StatementService::class);
        $d = static fn (string $s) => new \DateTimeImmutable($s);
        $i = $this->invoice(500); // 600
        $i->invoiceDate = new \DateTimeImmutable('2026-01-15');
        $this->em->flush();
        $this->svc->pay($i, $this->user, 200, 'VIR-A', $d('2026-03-10'));
        $this->svc->pay($i, $this->user, 100, 'VIR-B', $d('2026-05-02'));
        $this->svc->applyCredit($i, $this->user, 50, 'Remise', 'AV-1', $d('2026-04-01'));
        $this->svc->reversePayment($i, $this->user, 100, 'Virement retourné', $d('2026-05-20'));
        $to = $d('2026-12-31');
        $r = $st->build($this->supplier, null, $to);
        $byLabel = [];
        foreach ($r['rows'] as $row) {
            $byLabel[$row['label']][] = $row['date']->format('Y-m-d').'|'.$row['debit'].'|'.$row['credit'];
        }
        $this->assertSame(['2026-03-10|200|0', '2026-05-02|100|0'], $byLabel['Règlement']);
        $this->assertSame(['2026-04-01|50|0'], $byLabel['Avoir fournisseur']);
        $this->assertSame(['2026-05-20|0|100'], $byLabel['Règlement annulé']);
        $this->assertArrayNotHasKey('Règlements antérieurs (non détaillés)', $byLabel, 'journal complet : aucune régularisation');
        $this->assertEqualsWithDelta($i->getBalance(), $r['closing'], 0.0005);
        // solde à une date intermédiaire : après le 2e règlement, avant son annulation
        $mid = $st->build($this->supplier, null, $d('2026-05-10'));
        $this->assertEqualsWithDelta(600 - 200 - 100 - 50, $mid['closing'], 0.0005);
        // période démarrant le 1er mai : l'ouverture contient le 10/03 et l'avoir du 01/04
        $may = $st->build($this->supplier, $d('2026-05-01'), $to);
        $this->assertEqualsWithDelta(600 - 200 - 50, $may['opening'], 0.0005, 'ouverture au 1er mai');
        $this->assertEqualsWithDelta($r['closing'], $may['closing'], 0.0005);
    }

    public function testPaymentsMadeBeforeTheJournalExistedAreShownAsARegularisation(): void
    {
        $st = self::getContainer()->get(\App\Service\StatementService::class);
        $i = $this->invoice(500);
        $i->paidAmount = '250.000'; // ancien règlement sans journal
        $i->status = 'partially_paid';
        $this->em->flush();
        $this->svc->pay($i, $this->user, 100, 'VIR-C');
        $r = $st->build($this->supplier, null, new \DateTimeImmutable('today'));
        $labels = array_column($r['rows'], 'label');
        $this->assertContains('Règlements antérieurs (non détaillés)', $labels);
        $this->assertEqualsWithDelta($i->getBalance(), $r['closing'], 0.0005, 'le relevé reste égal au solde de la facture');
        $this->assertEqualsWithDelta(250.0, (float) array_sum(array_map(fn ($x) => $x['label'] === 'Règlements antérieurs (non détaillés)' ? $x['debit'] : 0, $r['rows'])), 0.0005);
    }
}
