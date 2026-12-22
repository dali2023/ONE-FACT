<?php

namespace App\Controller;

use App\Entity\CashSession;
use App\Entity\CommissionRule;
use App\Entity\LoyaltyEntry;
use App\Entity\Payment;
use App\Entity\Product;
use App\Entity\ProductBarcode;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\CommissionService;
use App\Service\LoyaltyService;
use App\Service\PermissionService;
use App\Service\PosService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Modules optionnels : caisse, fidélité, commissions. */
class PosController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly PosService $pos, private readonly \App\Service\InsightService $insights,
        private readonly LoyaltyService $loyalty,
        private readonly CommissionService $commissions,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/caisse', name: 'app_pos', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('sales.manage');
        $company = $this->company();
        $user = $this->currentUser();
        $session = $this->pos->currentSession($company, $user);
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $op = (string) $request->request->get('op');
            try {
                if ($op === 'open') {
                    $wh = $this->em->getRepository(Warehouse::class)->findOneBy(['id' => (int) $request->request->get('warehouse_id'), 'company' => $company]);
                    if (!$wh) {
                        throw new \DomainException('Dépôt invalide.');
                    }
                    $this->pos->open($company, $user, $wh, (float) str_replace(',', '.', (string) $request->request->get('float', '0')));
                    $this->addFlash('success', 'Caisse ouverte.');
                } elseif ($op === 'close' && $session) {
                    $this->pos->close($session, (float) str_replace(',', '.', (string) $request->request->get('counted', '0')), trim((string) $request->request->get('note')));
                    $this->addFlash('success', sprintf('Caisse clôturée (écart : %s).', number_format((float) $session->getVariance(), 2, ',', ' ')));
                } elseif ($op === 'sell' && $session) {
                    $inv = $this->sell($request, $session, $user);
                    $this->addFlash('success', sprintf('Vente enregistrée : facture %s (%s).', $inv->number, number_format((float) $inv->total, 2, ',', ' ')));
                }
            } catch (\DomainException $e) {
                $this->addFlash('error', $e->getMessage());
            }

            return $this->redirectToRoute('app_pos');
        }
        $sales = $session ? $this->em->getRepository(\App\Entity\CommercialDocument::class)->findBy(['cashSession' => $session, 'type' => 'invoice'], ['id' => 'DESC'], 15) : [];

        return $this->renderPage('pos/index.html.twig', [
            'session' => $session,
            'warehouses' => $this->em->getRepository(Warehouse::class)->findBy(['company' => $company]),
            'sales' => $sales,
            'expected' => $session ? $this->pos->expectedCash($session) : 0,
            'totals' => $session ? $this->pos->totalsByMethod($session) : [],
            'methods' => array_diff_key(Payment::METHODS, ['fidelite' => 1, 'virement' => 1, 'prelevement' => 1, 'traite' => 1]),
            'customers' => $this->em->getRepository(ThirdParty::class)->findBy(['company' => $company, 'type' => 'customer', 'status' => 'active'], ['name' => 'ASC']),
            'history' => $this->em->getRepository(CashSession::class)->findBy(['company' => $company, 'status' => 'closed'], ['closedAt' => 'DESC'], 8),
        ], 'pos');
    }

    private function sell(Request $request, CashSession $session, User $user): \App\Entity\CommercialDocument
    {
        $b = $request->request;
        $company = $session->company;
        $items = [];
        $codes = (array) $b->all('code');
        $qtys = (array) $b->all('qty');
        foreach ($codes as $i => $code) {
            $code = trim((string) $code);
            if ($code === '') {
                continue;
            }
            $qty = (float) str_replace(',', '.', (string) ($qtys[$i] ?? '1')) ?: 1.0;
            $pr = $this->em->getRepository(Product::class)->findOneBy(['company' => $company, 'sku' => $code])
                ?? $this->em->getRepository(Product::class)->findOneBy(['company' => $company, 'barcode' => $code]);
            if (!$pr && ($pb = $this->em->getRepository(ProductBarcode::class)->findOneBy(['company' => $company, 'code' => $code]))) {
                $pr = $pb->product;
                $qty *= (float) $pb->unitsPerPack;
            }
            if (!$pr) {
                throw new \DomainException(sprintf('Article « %s » introuvable (SKU ou code-barres).', $code));
            }
            $items[] = ['product_id' => $pr->id, 'quantity' => $qty];
        }
        $customer = null;
        if ($cid = (int) $b->get('customer_id')) {
            $customer = $this->em->getRepository(ThirdParty::class)->findOneBy(['id' => $cid, 'company' => $company]);
        }
        $tenders = [];
        foreach (array_keys(Payment::METHODS) as $m) {
            $v = (float) str_replace(',', '.', (string) $b->get('tender_'.$m, '0'));
            if ($v > 0 && $m !== 'fidelite') {
                $tenders[$m] = $v;
            }
        }

        return $this->pos->sell($session, $user, $customer, $items, $tenders, max(0, (int) $b->get('redeem')));
    }

    /** Interface de caisse tactile plein écran (grille d'articles, panier, pavé numérique, multi-règlement). */
    #[Route('/caisse/tactile', name: 'app_pos_touch', methods: ['GET'])]
    public function touch(): Response
    {
        $this->denyPerm('sales.manage');
        $company = $this->company();
        $session = $this->pos->currentSession($company, $this->currentUser());
        if (!$session) {
            $this->addFlash('warning', 'Ouvrez la caisse avant d’utiliser l’écran tactile.');

            return $this->redirectToRoute('app_pos');
        }
        $stock = [];
        foreach ($this->em->createQuery('SELECT IDENTITY(l.product) p, IDENTITY(l.variant) v, l.quantity q, l.reserved r, l.blocked b FROM '.\App\Entity\StockLevel::class.' l WHERE l.warehouse = :w')->setParameter('w', $session->warehouse)->getResult() as $r) {
            $stock[$r['p'].'-'.($r['v'] ?? 0)] = (float) $r['q'] - (float) $r['r'] - (float) $r['b'];
        }
        $tiles = [];
        foreach ($this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']) as $p) {
            $tax = (float) $p->taxRate;
            $add = function (string $key, ?int $variantId, string $name, string $sku, ?string $barcode, float $price) use (&$tiles, $p, $stock, $tax, $company): void {
                $tiles[] = [
                    'key' => $key, 'id' => $p->id, 'variant' => $variantId, 'name' => $name, 'sku' => $sku, 'barcode' => $barcode,
                    'category' => $p->category ?: 'Divers', 'price' => \App\Service\AmountService::roundForCompany($company, $price * (1 + $tax / 100)), 'ht' => $price, 'tax' => $tax,
                    'stock' => $p->isStockable() ? ($stock[$p->id.'-'.($variantId ?? 0)] ?? 0.0) : null,
                    'codes' => array_map(static fn (ProductBarcode $b) => $b->code, $p->barcodes->toArray()),
                ];
            };
            if ($p->hasVariants) {
                foreach ($p->getActiveVariants() as $v) {
                    $add($p->id.'-'.$v->id, $v->id, $p->name.' — '.$v->getLabel(), $v->sku, $v->barcode, $v->getSalePriceFor($p));
                }
            } else {
                $add($p->id.'-0', null, $p->name, $p->sku, $p->barcode, (float) $p->salePrice);
            }
        }
        $reco = [];
        $keys = array_column($tiles, 'key');
        foreach ($this->insights->recommendations($company) as $pid => $sugg) {
            $list = array_values(array_filter(array_map(static fn ($s) => $s['id'].'-0', $sugg), static fn ($k) => in_array($k, $keys, true)));
            if ($list) {
                $reco[$pid] = $list;
            }
        }
        $customers = [];
        foreach ($this->em->getRepository(ThirdParty::class)->findBy(['company' => $company, 'type' => 'customer', 'status' => 'active'], ['name' => 'ASC']) as $c) {
            if ($c->code !== 'CPT') {
                $customers[] = ['id' => $c->id, 'name' => $c->name, 'code' => $c->code, 'points' => (int) $c->loyaltyPoints];
            }
        }

        return $this->render('pos/touch.html.twig', [
            'session' => $session,
            'config' => [
                'tiles' => $tiles, 'customers' => $customers, 'reco' => (object) $reco,
                'methods' => array_diff_key(Payment::METHODS, ['fidelite' => 1, 'virement' => 1, 'prelevement' => 1, 'traite' => 1]),
                'loyalty' => $company->loyaltyEnabled ? ['perPoint' => (float) $company->loyaltyPointValue] : null,
                'maxDiscount' => (float) $company->maxDiscountPercent, 'decimals' => \App\Service\AmountService::decimalsFor($company), 'mode' => \App\Service\AmountService::modeFor($company), 'currency' => $company->currency, 'warehouse' => $session->warehouse->name,
                'cashier' => $this->currentUser()->name, 'storageKey' => 'pos-held-'.$company->id.'-'.$this->currentUser()->id,
            ],
        ]);
    }

    /** Ticket de caisse imprimable (format rouleau 80 mm). */
    #[Route('/caisse/ticket/{id}', name: 'app_pos_ticket', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function ticket(int $id, Request $request): Response
    {
        $this->denyPerm('sales.manage');
        $doc = $this->em->getRepository(\App\Entity\CommercialDocument::class)->findOneBy(['id' => $id, 'company' => $this->company(), 'type' => 'invoice']);
        if (!$doc || !$doc->cashSession) {
            throw new NotFoundHttpException('Ticket introuvable.');
        }
        $payments = [];
        foreach ($this->em->getRepository(\App\Entity\PaymentAllocation::class)->findBy(['document' => $doc]) as $al) {
            if ($al->payment && $al->payment->status !== 'cancelled') {
                $payments[] = ['method' => Payment::METHODS[$al->payment->method] ?? $al->payment->method, 'amount' => (float) $al->amount];
            }
        }
        $vat = [];
        foreach ($doc->lines as $l) {
            $r = number_format((float) $l->taxRate, 2, ',', '');
            $vat[$r] ??= ['ht' => 0.0, 'tva' => 0.0, 'ttc' => 0.0];
            $vat[$r]['ht'] += (float) $l->totalHt;
            $vat[$r]['ttc'] += (float) $l->totalTtc;
            $vat[$r]['tva'] += (float) $l->totalTtc - (float) $l->totalHt;
        }
        ksort($vat);
        $earned = 0;
        foreach ($this->em->getRepository(LoyaltyEntry::class)->findBy(['reference' => $doc->number, 'kind' => 'earn']) as $e) {
            $earned += $e->points;
        }
        $given = $request->query->get('given');

        return $this->render('pos/ticket.html.twig', [
            'doc' => $doc, 'payments' => $payments, 'vat' => $vat, 'earned' => $earned,
            'given' => is_numeric($given) ? (float) $given : null, 'print' => $request->query->getBoolean('print'),
            'company' => $doc->company,
        ]);
    }

    /** Encaissement JSON de l'écran tactile. */
    #[Route('/caisse/tactile/vente', name: 'app_pos_touch_sell', methods: ['POST'])]
    public function touchSell(Request $request): Response
    {
        $this->denyPerm('sales.manage');
        $data = json_decode($request->getContent(), true);
        $data = is_array($data) ? $data : [];
        if (!$this->isCsrfTokenValid('app_csrf', (string) ($data['_token'] ?? ''))) {
            return $this->json(['error' => 'Jeton de sécurité invalide ou expiré : rechargez la page.'], 400);
        }
        $session = $this->pos->currentSession($this->company(), $this->currentUser());
        if (!$session) {
            return $this->json(['error' => 'Aucune session de caisse ouverte.'], 409);
        }
        try {
            $items = [];
            foreach ((array) ($data['items'] ?? []) as $it) {
                $disc = round(min(100.0, max(0.0, (float) ($it['discount'] ?? 0))), 2);
                $max = (float) $session->company->maxDiscountPercent;
                if ($disc > $max + 0.005) {
                    throw new \DomainException(sprintf('Remise de %.2f %% supérieure au plafond autorisé (%.2f %%).', $disc, $max));
                }
                $items[] = ['product_id' => (int) ($it['product'] ?? 0), 'variant_id' => ($it['variant'] ?? null) ? (int) $it['variant'] : null, 'quantity' => max(0.001, (float) ($it['qty'] ?? 1)), 'discount_percent' => $disc];
            }
            $customer = ($cid = (int) ($data['customer'] ?? 0)) ? $this->em->getRepository(ThirdParty::class)->findOneBy(['id' => $cid, 'company' => $session->company]) : null;
            $tenders = [];
            foreach ((array) ($data['tenders'] ?? []) as $m => $v) {
                if (isset(Payment::METHODS[$m]) && $m !== 'fidelite' && (float) $v > 0) {
                    $tenders[$m] = (float) $v;
                }
            }
            $inv = $this->pos->sell($session, $this->currentUser(), $customer, $items, $tenders, max(0, (int) ($data['redeem'] ?? 0)));
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        }
        $tendered = array_sum($tenders);

        return $this->json([
            'ok' => true, 'number' => $inv->number, 'id' => $inv->id, 'total' => (float) $inv->total,
            'tendered' => $tendered, 'change' => max(0.0, \App\Service\AmountService::roundForCompany($session->company, $tendered - (float) $inv->total)),
            'url' => $this->generateUrl('app_document_show', ['id' => $inv->id]),
            'ticket' => $this->generateUrl('app_pos_ticket', ['id' => $inv->id, 'print' => 1, 'given' => $tendered]),
        ]);
    }

    #[Route('/caisse/fidelite', name: 'app_loyalty', methods: ['GET', 'POST'])]
    public function loyaltyPage(Request $request): Response
    {
        $this->denyPerm('finance.view');
        $company = $this->company();
        if ($request->isMethod('POST')) {
            $this->denyPerm('admin.settings');
            $this->checkCsrf($request);
            $b = $request->request;
            if ($b->get('op') === 'settings') {
                $company->loyaltyEnabled = $b->getBoolean('enabled');
                $company->loyaltyAmountPerPoint = number_format(max(0.01, (float) str_replace(',', '.', (string) $b->get('per_point', '10'))), 2, '.', '');
                $company->loyaltyPointValue = number_format(max(0, (float) str_replace(',', '.', (string) $b->get('point_value', '0.1'))), 3, '.', '');
                $this->em->flush();
                $this->addFlash('success', 'Paramètres de fidélité enregistrés.');
            } elseif ($b->get('op') === 'adjust') {
                $tp = $this->em->getRepository(ThirdParty::class)->findOneBy(['id' => (int) $b->get('third_party_id'), 'company' => $company]);
                try {
                    if (!$tp) {
                        throw new \DomainException('Client introuvable.');
                    }
                    $this->loyalty->record($tp, (int) $b->get('points'), 'adjust', mb_substr(trim((string) $b->get('reason')), 0, 120) ?: 'Ajustement manuel');
                    $this->addFlash('success', 'Solde ajusté.');
                } catch (\DomainException $e) {
                    $this->addFlash('error', $e->getMessage());
                }
            }

            return $this->redirectToRoute('app_loyalty');
        }
        $tps = array_filter($this->em->getRepository(ThirdParty::class)->findBy(['company' => $company], ['loyaltyPoints' => 'DESC'], 50), static fn (ThirdParty $t) => $t->loyaltyPoints !== 0 || $t->type === 'customer');

        return $this->renderPage('pos/loyalty.html.twig', [
            'tps' => array_slice(array_values($tps), 0, 30),
            'entries' => $this->em->getRepository(LoyaltyEntry::class)->findBy(['company' => $company], ['id' => 'DESC'], 20),
            'kinds' => LoyaltyEntry::KINDS,
        ], 'loyalty');
    }

    #[Route('/finance/commissions', name: 'app_commissions', methods: ['GET', 'POST'])]
    public function commissionsPage(Request $request): Response
    {
        $this->denyPerm('finance.view');
        $company = $this->company();
        if ($request->isMethod('POST')) {
            $this->denyPerm('admin.settings');
            $this->checkCsrf($request);
            $uid = (int) $request->request->get('user_id');
            $u = $uid ? $this->em->getRepository(User::class)->find($uid) : null;
            if ($uid && !$u) {
                throw new NotFoundHttpException('Utilisateur introuvable.');
            }
            $repo = $this->em->getRepository(CommissionRule::class);
            $r = $repo->findOneBy(['company' => $company, 'user' => $u]) ?? new CommissionRule();
            $r->company = $company;
            $r->user = $u;
            $r->ratePercent = number_format(min(100, max(0, (float) str_replace(',', '.', (string) $request->request->get('rate', '0')))), 2, '.', '');
            $this->em->persist($r);
            $this->em->flush();
            $this->addFlash('success', 'Taux enregistré.');

            return $this->redirectToRoute('app_commissions');
        }
        $from = $this->parse($request->query->get('from')) ?? new \DateTimeImmutable('first day of this month');
        $to = $this->parse($request->query->get('to')) ?? new \DateTimeImmutable('today');

        return $this->renderPage('pos/commissions.html.twig', [
            'rows' => $this->commissions->compute($company, $from, $to),
            'from' => $from, 'to' => $to,
            'rules' => $this->em->getRepository(CommissionRule::class)->findBy(['company' => $company]),
            'users' => array_map(static fn ($m) => $m->user, $this->em->getRepository(\App\Entity\CompanyMembership::class)->findBy(['company' => $company])),
            'canEdit' => $this->permissions->can($this->currentUser(), 'admin.settings'),
        ], 'commissions');
    }

    private function parse(mixed $v): ?\DateTimeImmutable
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? new \DateTimeImmutable((string) $v) : null;
    }
}
