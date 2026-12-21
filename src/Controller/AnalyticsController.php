<?php

namespace App\Controller;

use App\Entity\DashboardLayout;
use App\Service\AccessService;
use App\Service\AnalyticsService;
use App\Service\AuditService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

/** Tableau de bord avancé : KPI comparés, tendances, classements, trésorerie prévisionnelle, widgets personnalisables. */
class AnalyticsController extends BaseController
{
    public const WIDGETS = [
        'kpis' => 'Indicateurs clés',
        'trend' => 'Chiffre d’affaires et marge par mois',
        'cash' => 'Trésorerie prévisionnelle',
        'customers' => 'Top clients',
        'products' => 'Top articles',
        'categories' => 'CA par catégorie',
        'owners' => 'CA par commercial',
        'pipeline' => 'Pipeline CRM',
        'aging' => 'Balance âgée des créances',
    ];
    public const PERIODS = ['7d' => '7 jours', '30d' => '30 jours', '90d' => '90 jours', 'month' => 'Mois en cours', 'quarter' => 'Trimestre en cours', 'year' => 'Année en cours', 'custom' => 'Personnalisée'];
    public const COMPARES = ['previous' => 'Période précédente', 'year' => 'Même période N-1', 'none' => 'Sans comparaison'];

    public function __construct(EntityManagerInterface $em, PermissionService $permissions, AccessService $access, AuditService $audit, private readonly AnalyticsService $analytics)
    {
        parent::__construct($em, $permissions, $access, $audit);
    }

    private function layout(): DashboardLayout
    {
        $repo = $this->em->getRepository(DashboardLayout::class);
        $l = $repo->findOneBy(['user' => $this->currentUser(), 'company' => $this->company()]);
        if (!$l) {
            $l = new DashboardLayout();
            $l->user = $this->currentUser();
            $l->company = $this->company();
        }

        return $l;
    }

    #[Route('/analyse', name: 'app_analytics', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('report.view');
        $company = $this->company();
        $user = $this->currentUser();
        $layout = $this->layout();
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $shown = (array) $request->request->all('widgets');
            $layout->hidden = array_values(array_diff(array_keys(self::WIDGETS), $shown));
            $p = (string) $request->request->get('period', '30d');
            $c = (string) $request->request->get('compare', 'previous');
            $layout->defaultPeriod = isset(self::PERIODS[$p]) && $p !== 'custom' ? $p : '30d';
            $layout->defaultCompare = isset(self::COMPARES[$c]) ? $c : 'previous';
            $this->em->persist($layout);
            $this->em->flush();
            $this->addFlash('success', 'Tableau de bord personnalisé.');

            return $this->redirectToRoute('app_analytics');
        }
        $data = $this->build($request, $layout);

        return $this->renderPage('analytics/index.html.twig', $data + [
            'widgets' => self::WIDGETS, 'periods' => self::PERIODS, 'compares' => self::COMPARES,
            'hidden' => $layout->hidden, 'canExport' => $this->permissions->can($user, 'report.export'),
        ], 'analytics');
    }

    #[Route('/analyse/export.csv', name: 'app_analytics_export', methods: ['GET'])]
    public function export(Request $request): Response
    {
        $this->denyPerm('report.export');
        $d = $this->build($request, $this->layout());
        $rows = [['Indicateur', 'Valeur', 'Période précédente', 'Évolution %']];
        foreach ($d['kpis'] as $k) {
            $rows[] = [$k['label'], $k['value'], $k['previous'] ?? '', $k['delta'] ?? ''];
        }
        $rows[] = [];
        $rows[] = ['Top clients', 'CA HT'];
        foreach ($d['topCustomers'] as $c) {
            $rows[] = [$c['name'], round($c['rev'], 2)];
        }
        $rows[] = [];
        $rows[] = ['Top articles', 'CA HT', 'Marge'];
        foreach ($d['topProducts'] as $p) {
            $rows[] = [$p['sku'].' '.$p['name'], round($p['rev'], 2), round($p['margin'], 2)];
        }
        $this->audit->log('export', 'analytics', null, 'Export CSV du tableau de bord avancé');
        $resp = new StreamedResponse(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $r) {
                fputcsv($out, array_map(static fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, $r), ';');
            }
            fclose($out);
        });
        $resp->headers->set('Content-Type', 'text/csv; charset=utf-8');
        $resp->headers->set('Content-Disposition', 'attachment; filename="tableau-de-bord-avance.csv"');

        return $resp;
    }

    /** @return array<string, mixed> */
    private function build(Request $request, DashboardLayout $layout): array
    {
        $company = $this->company();
        $user = $this->currentUser();
        $scope = $this->access->isScopedToOwn($user) ? $user : null;
        $preset = (string) $request->query->get('period', $layout->defaultPeriod);
        $preset = isset(self::PERIODS[$preset]) ? $preset : '30d';
        $cmpMode = (string) $request->query->get('compare', $layout->defaultCompare);
        $cmpMode = isset(self::COMPARES[$cmpMode]) ? $cmpMode : 'previous';
        [$from, $to] = AnalyticsService::resolvePeriod($preset, $request->query->get('from'), $request->query->get('to'));
        $cmp = AnalyticsService::comparePeriod($cmpMode, $from, $to);

        $cur = $this->analytics->sales($company, $from, $to, $scope);
        $curFlow = $this->analytics->flows($company, $from, $to, $scope);
        $prev = $cmp ? $this->analytics->sales($company, $cmp[0], $cmp[1], $scope) : null;
        $prevFlow = $cmp ? $this->analytics->flows($company, $cmp[0], $cmp[1], $scope) : null;
        $snap = $this->analytics->snapshot($company, $scope);

        $days = max(1, (int) $from->diff($to)->format('%a'));
        $margin = $cur['revenue'] - $cur['cost'];
        $marginPrev = $prev ? $prev['revenue'] - $prev['cost'] : null;
        $conv = $curFlow['quotes'] > 0 ? round($curFlow['quotesWon'] / $curFlow['quotes'] * 100, 1) : null;
        $convPrev = $prevFlow && $prevFlow['quotes'] > 0 ? round($prevFlow['quotesWon'] / $prevFlow['quotes'] * 100, 1) : null;
        $basket = $cur['count'] > 0 ? $cur['revenue'] / $cur['count'] : 0.0;
        $basketPrev = $prev && $prev['count'] > 0 ? $prev['revenue'] / $prev['count'] : null;
        $dso = $cur['revenue'] > 0 ? round($snap['outstanding'] / $cur['revenue'] * $days, 0) : null;

        $mk = static fn (string $label, float|int|null $v, float|int|null $p, string $fmt = 'money', bool $goodUp = true, ?string $link = null): array => [
            'label' => $label, 'value' => $v, 'previous' => $p, 'fmt' => $fmt, 'goodUp' => $goodUp, 'link' => $link,
            'delta' => ($p !== null && $v !== null && abs((float) $p) > 0.004) ? round(((float) $v - (float) $p) / abs((float) $p) * 100, 1) : null,
        ];
        $kpis = [
            $mk('CA facturé HT', round($cur['revenue'], 2), $prev ? round($prev['revenue'], 2) : null, 'money', true, '/rapports'),
            $mk('Marge brute estimée', round($margin, 2), $marginPrev !== null ? round($marginPrev, 2) : null),
            $mk('Taux de marge', $cur['revenue'] > 0 ? round($margin / $cur['revenue'] * 100, 1) : null, $prev && $prev['revenue'] > 0 ? round(($prev['revenue'] - $prev['cost']) / $prev['revenue'] * 100, 1) : null, 'pct'),
            $mk('Encaissements', round($curFlow['collected'], 2), $prevFlow ? round($prevFlow['collected'], 2) : null, 'money', true, '/finance/reglements'),
            $mk('Factures émises', $cur['count'], $prev['count'] ?? null, 'int'),
            $mk('Panier moyen', round($basket, 2), $basketPrev !== null ? round($basketPrev, 2) : null),
            $mk('Commandes (montant)', round($curFlow['ordersAmount'], 2), $prevFlow ? round($prevFlow['ordersAmount'], 2) : null),
            $mk('Conversion devis → accepté', $conv, $convPrev, 'pct'),
            $mk('Achats fournisseurs HT', round($curFlow['purchases'], 2), $prevFlow ? round($prevFlow['purchases'], 2) : null, 'money', false),
            $mk('Encours clients', round($snap['outstanding'], 2), null, 'money', false, '/finance/echeances'),
            $mk('Impayés échus', round($snap['overdue'], 2), null, 'money', false, '/finance/relances'),
            $mk('DSO estimé (jours)', $dso, null, 'int', false),
            $mk('Valeur du stock', round($snap['stockValue'], 2), null, 'money', true, '/stocks'),
            $mk('Articles sous le seuil', $snap['ruptures'], null, 'int', false, '/stocks'),
            $mk('Pipeline pondéré', round($snap['pipelineWeighted'], 2), null, 'money', true, '/crm/opportunites'),
        ];

        // Série mensuelle alignée sur les mois de la période (comparaison décalée de la même durée).
        $months = [];
        for ($m = $from->modify('first day of this month'); $m < $to; $m = $m->modify('+1 month')) {
            $months[] = $m->format('Y-m');
        }
        $prevMonths = [];
        if ($cmp) {
            for ($m = $cmp[0]->modify('first day of this month'); $m < $cmp[1]; $m = $m->modify('+1 month')) {
                $prevMonths[] = $m->format('Y-m');
            }
        }
        $trend = ['labels' => $months, 'revenue' => [], 'margin' => [], 'previous' => []];
        foreach ($months as $i => $mo) {
            $trend['revenue'][] = round($cur['byMonth'][$mo]['rev'] ?? 0, 2);
            $trend['margin'][] = round($cur['byMonth'][$mo]['margin'] ?? 0, 2);
            $trend['previous'][] = $prev && isset($prevMonths[$i]) ? round($prev['byMonth'][$prevMonths[$i]]['rev'] ?? 0, 2) : null;
        }
        $top = static function (array $rows, string $key, int $n): array {
            usort($rows, static fn ($a, $b) => $b[$key] <=> $a[$key]);

            return array_slice(array_values($rows), 0, $n);
        };
        $cats = $cur['byCategory'];
        arsort($cats);
        $owners = $cur['byOwner'];
        arsort($owners);

        return [
            'preset' => $preset, 'compare' => $cmpMode, 'from' => $from, 'to' => $to->modify('-1 day'), 'cmp' => $cmp ? [$cmp[0], $cmp[1]->modify('-1 day')] : null,
            'kpis' => $kpis, 'trend' => $trend,
            'topCustomers' => $top($cur['byCustomer'], 'rev', 10), 'topProducts' => $top($cur['byProduct'], 'rev', 10),
            'categories' => ['labels' => array_keys($cats), 'values' => array_map(static fn ($v) => round($v, 2), array_values($cats))],
            'owners' => ['labels' => array_keys($owners), 'values' => array_map(static fn ($v) => round($v, 2), array_values($owners))],
            'cash' => $this->analytics->cashForecast($company, $scope),
            'pipeline' => ['labels' => array_keys($snap['pipeline']), 'values' => array_map(static fn ($v) => round($v, 2), array_values($snap['pipeline']))],
            'aging' => $snap['aging'],
        ];
    }
}
