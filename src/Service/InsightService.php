<?php

namespace App\Service;

use App\Entity\CashSession;
use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\DocumentLine;
use App\Entity\InvoiceDispute;
use App\Entity\PaymentAllocation;
use App\Entity\PaymentPromise;
use App\Entity\Product;
use App\Entity\StockMovement;
use App\Entity\ThirdParty;
use Doctrine\ORM\EntityManagerInterface;

/**
 * « Assistant » analytique : prévisions de réapprovisionnement, score de risque d'impayé, détection d'anomalies,
 * recommandations de vente et résumé quotidien. Méthodes statistiques locales et explicables (aucune donnée n'est
 * envoyée à un service externe).
 */
class InsightService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StockService $stock,
        private readonly InvoiceService $invoices,
        private readonly AnalyticsService $analytics,
        private readonly IndicatorService $indicators,
        private readonly ThirdPartyMergeService $merge,
    ) {
    }

    /**
     * Prévision de la demande (moyenne mobile pondérée + tendance) et quantité à commander pour couvrir
     * le délai fournisseur + 30 jours, avec stock de sécurité (1,65 σ hebdomadaire ≈ service 95 %).
     *
     * @return list<array<string, mixed>>
     */
    public function reorderForecast(Company $company, int $horizonDays = 30): array
    {
        $today = new \DateTimeImmutable('today');
        $from = $today->modify('-90 days');
        $weekly = [];
        foreach ($this->em->createQuery('SELECT IDENTITY(m.product) p, m.quantity q, m.createdAt d FROM '.StockMovement::class." m WHERE m.company = :c AND m.type = 'delivery' AND m.createdAt >= :f")->setParameter('c', $company)->setParameter('f', $from)->getResult() as $r) {
            $w = (int) floor($from->diff($r['d'] instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($r['d']) : new \DateTimeImmutable((string) $r['d']))->days / 7);
            $weekly[$r['p']][min(12, $w)] = ($weekly[$r['p']][min(12, $w)] ?? 0.0) + abs((float) $r['q']);
        }
        $onOrder = $this->onOrder($company);
        $rows = [];
        foreach ($this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true, 'type' => 'stockable']) as $p) {
            $series = [];
            for ($w = 0; $w <= 12; ++$w) {
                $series[] = $weekly[$p->id][$w] ?? 0.0;
            }
            $total = array_sum($series);
            if ($total <= 0) {
                continue;
            }
            $mean = $total / 13;
            $recent = array_sum(array_slice($series, 9)) / 4;           // 4 dernières semaines
            $older = array_sum(array_slice($series, 0, 9)) / 9;
            $trend = $older > 0 ? max(-0.5, min(1.0, ($recent - $older) / $older)) : 0.0;
            $perWeek = max(0.0, 0.6 * $recent + 0.4 * $mean);
            $std = sqrt(array_sum(array_map(static fn ($x) => ($x - $mean) ** 2, $series)) / 13);
            $lead = max(1, (int) $p->leadTimeDays ?: 7);
            $demand = $perWeek * (($horizonDays + $lead) / 7);
            $safety = 1.65 * $std * sqrt($lead / 7);
            $available = $this->availableTotal($p);
            $incoming = $onOrder[$p->id] ?? 0.0;
            $need = $demand + $safety - $available - $incoming;
            $coverDays = $perWeek > 0 ? $available / ($perWeek / 7) : null;
            if ($need <= 0 && ($coverDays === null || $coverDays > $lead)) {
                continue;
            }
            $rows[] = [
                'product' => $p, 'perWeek' => $perWeek, 'trend' => $trend * 100, 'available' => $available, 'incoming' => $incoming,
                'coverDays' => $coverDays, 'lead' => $lead, 'safety' => $safety, 'suggest' => max(0.0, ceil($need)), 'urgent' => $coverDays !== null && $coverDays <= $lead,
            ];
        }
        usort($rows, static fn ($a, $b) => [$b['urgent'], $b['suggest']] <=> [$a['urgent'], $a['suggest']]);

        return $rows;
    }

    private function availableTotal(Product $p): float
    {
        return (float) $this->em->createQuery('SELECT COALESCE(SUM(l.quantity - l.reserved - l.blocked), 0) FROM App\\Entity\\StockLevel l WHERE l.product = :p')->setParameter('p', $p)->getSingleScalarResult();
    }

    /** @return array<int, float> quantités attendues par article (commandes fournisseur ouvertes, hors réceptions déjà validées) */
    private function onOrder(Company $company): array
    {
        $ordered = [];
        foreach ($this->em->createQuery('SELECT IDENTITY(l.product) p, SUM(l.quantity) q FROM '.DocumentLine::class." l JOIN l.document d WHERE d.company = :c AND d.type = 'purchase_order' AND d.status IN ('confirmed','sent','accepted','partially_received') AND l.product IS NOT NULL GROUP BY l.product")->setParameter('c', $company)->getResult() as $r) {
            $ordered[$r['p']] = (float) $r['q'];
        }
        foreach ($this->em->createQuery('SELECT IDENTITY(l.product) p, SUM(l.quantity) q FROM '.DocumentLine::class." l JOIN l.document r JOIN r.parent o WHERE r.company = :c AND r.type = 'receipt' AND r.status = 'validated' AND o.type = 'purchase_order' AND o.status IN ('confirmed','sent','accepted','partially_received') GROUP BY l.product")->setParameter('c', $company)->getResult() as $r) {
            $ordered[$r['p']] = max(0.0, ($ordered[$r['p']] ?? 0.0) - (float) $r['q']);
        }

        return $ordered;
    }

    /**
     * Score de risque d'impayé (0-100) par client à partir de l'historique de règlement, des retards en cours,
     * de l'encours vs plafond, des promesses non tenues et des litiges.
     *
     * @return list<array<string, mixed>>
     */
    public function paymentRisk(Company $company): array
    {
        $today = new \DateTimeImmutable('today');
        $delays = [];
        $late = [];
        foreach ($this->em->createQuery('SELECT IDENTITY(d.thirdParty) t, d.dueDate due, MAX(p.date) paid FROM '.PaymentAllocation::class.' a JOIN a.document d JOIN a.payment p WHERE d.company = :c AND d.type = :t AND d.status = :s AND d.dueDate IS NOT NULL GROUP BY d.id, d.thirdParty, d.dueDate')->setParameters(['c' => $company, 't' => 'invoice', 's' => 'paid'])->getResult() as $r) {
            $due = $r['due'] instanceof \DateTimeInterface ? $r['due'] : new \DateTimeImmutable((string) $r['due']);
            $paid = $r['paid'] instanceof \DateTimeInterface ? $r['paid'] : new \DateTimeImmutable((string) $r['paid']);
            $d = (int) \DateTimeImmutable::createFromInterface($due)->diff(\DateTimeImmutable::createFromInterface($paid))->format('%r%a');
            $delays[$r['t']][] = $d;
            $late[$r['t']][] = $d > 0 ? 1 : 0;
        }
        $broken = $this->countBy(PaymentPromise::class, "x.status = 'broken'", $company, 'IDENTITY(x.invoice)');
        $rows = [];
        $open = [];
        foreach ($this->em->createQuery('SELECT d FROM '.CommercialDocument::class." d WHERE d.company = :c AND d.type = 'invoice' AND d.status IN ('validated','partially_paid')")->setParameter('c', $company)->getResult() as $inv) {
            $bal = $this->invoices->getBalance($inv);
            if ($bal <= AmountService::tolerance($company) || !$inv->thirdParty) {
                continue;
            }
            $o = &$open[$inv->thirdParty->id];
            $o ??= ['tp' => $inv->thirdParty, 'outstanding' => 0.0, 'overdue' => 0.0, 'maxDays' => 0, 'invoices' => []];
            $o['outstanding'] += $bal;
            $days = $this->invoices->getDaysOverdue($inv);
            if ($days > 0) {
                $o['overdue'] += $bal;
                $o['maxDays'] = max($o['maxDays'], $days);
            }
            $o['invoices'][] = $inv->id;
            unset($o);
        }
        foreach ($open as $tid => $o) {
            /** @var ThirdParty $tp */
            $tp = $o['tp'];
            $h = $delays[$tid] ?? [];
            $avgDelay = $h ? array_sum($h) / count($h) : null;
            $lateShare = $h ? array_sum($late[$tid]) / count($late[$tid]) : null;
            $score = 0.0;
            $why = [];
            if ($avgDelay !== null && $avgDelay > 0) {
                $score += min(35.0, $avgDelay / 60 * 35);
                $why[] = sprintf('retard moyen historique %.0f j', $avgDelay);
            }
            if ($lateShare !== null && $lateShare > 0) {
                $score += $lateShare * 20;
                $why[] = sprintf('%.0f %% des factures payées en retard', $lateShare * 100);
            }
            if ($o['overdue'] > 0) {
                $score += min(25.0, $o['overdue'] / max($o['outstanding'], 0.01) * 15 + min(10.0, $o['maxDays'] / 90 * 10));
                $why[] = sprintf('%s échu, jusqu’à %d j de retard', number_format($o['overdue'], AmountService::decimalsFor($company), ',', ' '), $o['maxDays']);
            }
            $limit = (float) $tp->creditLimit;
            if ($limit > 0 && $o['outstanding'] > $limit * 0.8) {
                $score += $o['outstanding'] > $limit ? 15.0 : 8.0;
                $why[] = $o['outstanding'] > $limit ? 'plafond d’encours dépassé' : 'plafond d’encours proche';
            }
            $b = array_sum(array_map(fn ($id) => $broken[$id] ?? 0, $o['invoices']));
            if ($b > 0) {
                $score += min(10.0, $b * 5.0);
                $why[] = $b.' promesse(s) non tenue(s)';
            }
            if (!$h && $o['overdue'] <= 0) {
                $why[] = 'pas d’historique de règlement (client récent)';
                $score += 5;
            }
            $score = min(100.0, round($score));
            $rows[] = ['thirdParty' => $tp, 'score' => $score, 'level' => $score >= 60 ? 'high' : ($score >= 30 ? 'medium' : 'low'), 'outstanding' => $o['outstanding'], 'overdue' => $o['overdue'], 'why' => $why];
        }
        usort($rows, static fn ($a, $b) => $b['score'] <=> $a['score']);

        return $rows;
    }

    /** @return array<int, int> */
    private function countBy(string $class, string $where, Company $company, string $key): array
    {
        $out = [];
        foreach ($this->em->createQuery("SELECT $key k, COUNT(x.id) n FROM $class x WHERE x.company = :c AND $where GROUP BY k")->setParameter('c', $company)->getResult() as $r) {
            $out[(int) $r['k']] = (int) $r['n'];
        }

        return $out;
    }

    /**
     * Anomalies : remises atypiques (> moyenne + 2 σ), ventes sous le coût, écarts de caisse, ajustements/casses importants, doublons de tiers.
     *
     * @return list<array{type: string, severity: string, message: string, link: ?string, at: ?\DateTimeImmutable}>
     */
    public function anomalies(Company $company): array
    {
        $out = [];
        $since = new \DateTimeImmutable('today -90 days');
        $lines = $this->em->createQuery('SELECT l FROM '.DocumentLine::class." l JOIN l.document d WHERE d.company = :c AND d.type IN ('invoice','order') AND d.status <> 'cancelled' AND d.issueDate >= :f")->setParameter('c', $company)->setParameter('f', $since)->getResult();
        $discs = array_map(static fn ($l) => (float) $l->discountPercent, $lines);
        if (count($discs) >= 5) {
            $mean = array_sum($discs) / count($discs);
            $sd = sqrt(array_sum(array_map(static fn ($x) => ($x - $mean) ** 2, $discs)) / count($discs));
            $thr = max($mean + 2 * $sd, 5.0);
            foreach ($lines as $l) {
                if ((float) $l->discountPercent > $thr) {
                    $out[] = ['type' => 'Remise atypique', 'severity' => 'warn', 'message' => sprintf('%s : remise de %.1f %% sur « %s » (habituel %.1f %%)', $l->document->number, (float) $l->discountPercent, $l->designation, $mean), 'link' => '/documents/'.$l->document->id, 'at' => $l->document->issueDate];
                }
            }
        }
        foreach ($lines as $l) {
            if ($l->document->type === 'invoice' && $l->product && $l->product->isStockable() && $l->lineKind === 'standard') {
                $net = (float) $l->unitPrice * (1 - (float) $l->discountPercent / 100);
                $cost = (float) ($l->product->avgCost ?: $l->product->purchaseCost);
                if ($cost > 0 && $net < $cost * 0.999) {
                    $out[] = ['type' => 'Vente sous le coût', 'severity' => 'bad', 'message' => sprintf('%s : « %s » vendu %s pour un coût de %s', $l->document->number, $l->product->name, number_format($net, 2, ',', ' '), number_format($cost, 2, ',', ' ')), 'link' => '/documents/'.$l->document->id, 'at' => $l->document->issueDate];
                }
            }
        }
        foreach ($this->em->createQuery('SELECT s FROM '.CashSession::class." s WHERE s.company = :c AND s.status = 'closed' AND s.openedAt >= :f")->setParameter('c', $company)->setParameter('f', $since)->getResult() as $s) {
            $v = (float) $s->getVariance();
            if (abs($v) > max(AmountService::tolerance($company), 1.0)) {
                $out[] = ['type' => 'Écart de caisse', 'severity' => abs($v) > 20 ? 'bad' : 'warn', 'message' => sprintf('Session du %s (%s) : écart de %s', $s->openedAt->format('d/m/Y'), $s->openedBy?->name ?? '—', number_format($v, AmountService::decimalsFor($company), ',', ' ')), 'link' => '/caisse', 'at' => $s->openedAt];
            }
        }
        $moves = $this->em->createQuery('SELECT m FROM '.StockMovement::class." m WHERE m.company = :c AND m.type IN ('adjustment','scrap') AND m.createdAt >= :f")->setParameter('c', $company)->setParameter('f', $since)->getResult();
        $vals = array_map(static fn ($m) => abs((float) $m->quantity) * (float) $m->unitCost, $moves);
        if (count($vals) >= 5) {
            $mean = array_sum($vals) / count($vals);
            $sd = sqrt(array_sum(array_map(static fn ($x) => ($x - $mean) ** 2, $vals)) / count($vals));
            foreach ($moves as $k => $m) {
                if ($vals[$k] > $mean + 2 * $sd && $vals[$k] > 0) {
                    $out[] = ['type' => 'Mouvement de stock inhabituel', 'severity' => 'warn', 'message' => sprintf('%s de %s × %s (valeur %s)', $m->getTypeLabel(), $m->quantity, $m->product?->name, number_format($vals[$k], 2, ',', ' ')), 'link' => '/stocks/mouvements', 'at' => $m->createdAt];
                }
            }
        }
        foreach ($this->merge->findDuplicates($company) as $g) {
            $out[] = ['type' => 'Doublon possible', 'severity' => 'info', 'message' => ($g['reason'] ?? 'Doublon').' : '.implode(', ', array_map(static fn ($t) => $t->name, $g['items'] ?? [])), 'link' => '/tiers/doublons', 'at' => null];
        }
        $rank = ['bad' => 0, 'warn' => 1, 'info' => 2];
        usort($out, static fn ($a, $b) => [$rank[$a['severity']], $b['at']?->getTimestamp() ?? 0] <=> [$rank[$b['severity']], $a['at']?->getTimestamp() ?? 0]);

        return $out;
    }

    /**
     * Articles souvent achetés ensemble (règles d'association : support, confiance) sur les factures des 12 derniers mois.
     *
     * @return array<int, list<array{id: int, name: string, confidence: float, lift: float}>> produit => suggestions
     */
    public function recommendations(Company $company, int $perProduct = 3): array
    {
        $baskets = [];
        foreach ($this->em->createQuery('SELECT IDENTITY(l.document) did, IDENTITY(l.product) p FROM '.DocumentLine::class." l JOIN l.document d WHERE d.company = :c AND d.type = 'invoice' AND d.status IN ('validated','partially_paid','paid') AND d.issueDate >= :f AND l.product IS NOT NULL")->setParameter('c', $company)->setParameter('f', new \DateTimeImmutable('today -12 months'))->getResult() as $r) {
            $baskets[$r['did']][(int) $r['p']] = true;
        }
        $n = count($baskets);
        if ($n < 5) {
            return [];
        }
        $single = [];
        $pair = [];
        foreach ($baskets as $items) {
            $ids = array_keys($items);
            foreach ($ids as $a) {
                $single[$a] = ($single[$a] ?? 0) + 1;
                foreach ($ids as $b) {
                    if ($a !== $b) {
                        $pair[$a][$b] = ($pair[$a][$b] ?? 0) + 1;
                    }
                }
            }
        }
        $names = [];
        foreach ($this->em->createQuery('SELECT p.id, p.name FROM '.Product::class.' p WHERE p.company = :c AND p.active = true')->setParameter('c', $company)->getResult() as $r) {
            $names[$r['id']] = $r['name'];
        }
        $out = [];
        foreach ($pair as $a => $others) {
            $cand = [];
            foreach ($others as $b => $cnt) {
                $conf = $cnt / $single[$a];
                $lift = $conf / ($single[$b] / $n);
                if ($cnt >= 2 && $conf >= 0.2 && $lift > 1 && isset($names[$b])) {
                    $cand[] = ['id' => $b, 'name' => $names[$b], 'confidence' => round($conf, 2), 'lift' => round($lift, 2)];
                }
            }
            usort($cand, static fn ($x, $y) => $y['confidence'] <=> $x['confidence']);
            if ($cand) {
                $out[$a] = array_slice($cand, 0, $perProduct);
            }
        }

        return $out;
    }

    /**
     * Résumé quotidien : activité d'hier comparée à la veille et à la moyenne 30 jours, alertes à traiter.
     *
     * @return array{date: \DateTimeImmutable, lines: list<string>, alerts: list<string>}
     */
    public function dailySummary(Company $company): array
    {
        $today = new \DateTimeImmutable('today');
        $yesterday = $today->modify('-1 day');
        $fmt = fn (float $v) => number_format($v, AmountService::decimalsFor($company), ',', ' ').' '.$company->currency;
        $y = $this->analytics->sales($company, $yesterday, $today);
        $d2 = $this->analytics->sales($company, $yesterday->modify('-1 day'), $yesterday);
        $m30 = $this->analytics->sales($company, $today->modify('-31 days'), $yesterday);
        $avg = $m30['revenue'] / 30;
        $lines = [];
        $delta = $d2['revenue'] > 0.004 ? ($y['revenue'] - $d2['revenue']) / $d2['revenue'] * 100 : null;
        $lines[] = sprintf('Hier : %s de CA HT sur %d facture(s)%s ; moyenne des 30 derniers jours : %s par jour.', $fmt($y['revenue']), $y['count'], $delta !== null ? sprintf(' (%+.0f %% vs la veille)', $delta) : '', $fmt($avg));
        if ($y['revenue'] > $avg * 1.3 && $avg > 0) {
            $lines[] = 'Journée supérieure de plus de 30 % à la moyenne.';
        } elseif ($y['revenue'] < $avg * 0.7 && $avg > 0) {
            $lines[] = 'Journée inférieure de plus de 30 % à la moyenne : à surveiller.';
        }
        $top = $y['byCustomer'];
        usort($top, static fn ($a, $b) => $b['rev'] <=> $a['rev']);
        if ($top) {
            $lines[] = sprintf('Premier client : %s (%s).', $top[0]['name'], $fmt($top[0]['rev']));
        }
        $topP = $y['byProduct'];
        usort($topP, static fn ($a, $b) => $b['rev'] <=> $a['rev']);
        if ($topP) {
            $lines[] = sprintf('Article le plus vendu en valeur : %s.', $topP[0]['name']);
        }
        $alerts = [];
        foreach ($this->indicators->domains($company) as $g) {
            foreach ($g['items'] as $it) {
                if (in_array($it['status'], ['bad', 'warn'], true) && $it['value'] !== null && (float) $it['value'] > 0 && $it['fmt'] !== 'pct') {
                    $alerts[] = sprintf('%s : %s%s', $it['label'], is_float($it['value']) ? number_format($it['value'], AmountService::decimalsFor($company), ',', ' ') : $it['value'], $it['hint'] ? ' ('.$it['hint'].')' : '');
                }
            }
        }
        $risk = array_filter($this->paymentRisk($company), static fn ($r) => $r['level'] === 'high');
        foreach (array_slice($risk, 0, 3) as $r) {
            $alerts[] = sprintf('Risque d’impayé élevé : %s (score %d, %s échu).', $r['thirdParty']->name, $r['score'], $fmt($r['overdue']));
        }
        $reorder = array_filter($this->reorderForecast($company), static fn ($r) => $r['urgent']);
        if ($reorder) {
            $alerts[] = count($reorder).' article(s) risquent la rupture avant le délai fournisseur (voir Prévisions).';
        }

        return ['date' => $yesterday, 'lines' => $lines, 'alerts' => $alerts];
    }
}
