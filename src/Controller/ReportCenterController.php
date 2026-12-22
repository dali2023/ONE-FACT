<?php

namespace App\Controller;

use App\Entity\Product;
use App\Entity\StockMovement;
use App\Entity\StockTransfer;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Brand;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PdfService;
use App\Service\PermissionService;
use App\Service\ReportCenterService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

/** Centre de rapports par blocs : vente, achat, transfert, stock. */
class ReportCenterController extends BaseController
{
    public function __construct(EntityManagerInterface $em, PermissionService $permissions, AccessService $access, AuditService $audit, private readonly ReportCenterService $center, private readonly PdfService $pdf)
    {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/rapports/centre/{key}', name: 'app_report_center', defaults: ['key' => 'sales_revenue'], methods: ['GET'])]
    public function show(Request $request, string $key): Response
    {
        $this->denyPerm('report.view');
        [$def, $filters, $result] = $this->prepare($request, $key);
        $company = $this->company();
        $cat = fn (string $type) => array_column($this->em->createQueryBuilder()->select('DISTINCT p.category')->from(Product::class, 'p')->andWhere('p.company = :c')->andWhere('p.category IS NOT NULL')->setParameter('c', $company)->orderBy('p.category')->getQuery()->getScalarResult(), 'category');

        return $this->renderPage('report/center.html.twig', [
            'key' => $key, 'def' => $def, 'reports' => ReportCenterService::reports(), 'blocks' => ReportCenterService::BLOCKS,
            'f' => $filters, 'result' => $result, 'chart' => $this->chart($result, $filters['group']), 'canExport' => $this->permissions->can($this->currentUser(), 'report.export'),
            'parties' => $this->em->getRepository(ThirdParty::class)->findBy(['company' => $company], ['name' => 'ASC']),
            'categories' => $cat(''), 'products' => $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC'], 500),
            'brands' => $this->em->getRepository(Brand::class)->findBy(['company' => $company], ['name' => 'ASC']),
            'owners' => $this->em->getRepository(User::class)->findBy(['company' => $company], ['name' => 'ASC']),
            'warehouses' => $this->em->getRepository(Warehouse::class)->findBy(['company' => $company], ['name' => 'ASC']),
            'moveTypes' => StockMovement::TYPE_LABELS, 'transferStatuses' => StockTransfer::STATUS_LABELS,
        ], match ($def['block']) { 'sales' => 'rc_sales', 'purchase' => 'rc_purchase', 'transfer' => 'rc_transfer', default => 'rc_stock' });
    }

    #[Route('/rapports/centre/{key}/export.csv', name: 'app_report_center_export', methods: ['GET'])]
    public function export(Request $request, string $key): Response
    {
        $this->denyPerm('report.export');
        [$def, $filters, $result] = $this->prepare($request, $key);
        $this->audit->log('export', 'report', null, 'Export CSV du rapport « '.$def['label'].' »');
        $decimals = \App\Service\AmountService::decimalsFor($this->company());
        $resp = new StreamedResponse(function () use ($result, $decimals): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map(static fn ($c) => $c[0], $result['columns']), ';');
            $fmt = static function ($v, string $type) use ($decimals) {
                if ($v === null || $v === '') {
                    return '';
                }
                if ($type === 'text') {
                    return preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : $v;
                }

                return number_format((float) $v, $type === 'int' ? 0 : ($type === 'qty' ? 3 : ($type === 'money' ? $decimals : 2)), ',', '');
            };
            foreach ([...$result['rows'], ...($result['totals'] ? [$result['totals']] : [])] as $row) {
                fputcsv($out, array_map(fn ($v, $c) => $fmt($v, $c[1]), $row, $result['columns']), ';');
            }
            fclose($out);
        });
        $resp->headers->set('Content-Type', 'text/csv; charset=utf-8');
        $resp->headers->set('Content-Disposition', 'attachment; filename="rapport-'.$key.'-'.date('Ymd').'.csv"');

        return $resp;
    }

    #[Route('/rapports/centre/{key}/export.pdf', name: 'app_report_center_pdf', methods: ['GET'])]
    public function pdf(Request $request, string $key): Response
    {
        $this->denyPerm('report.export');
        [$def, $filters, $result] = $this->prepare($request, $key);
        $this->audit->log('export', 'report', null, 'Export PDF du rapport « '.$def['label'].' »');

        return new Response($this->pdf->renderTemplate('report/center_pdf.html.twig', ['def' => $def, 'f' => $filters, 'result' => $result, 'company' => $this->company(), 'generatedAt' => new \DateTimeImmutable()]), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('inline; filename="rapport-%s-%s.pdf"', $key, date('Ymd')),
        ]);
    }

    /** Série du graphique : première colonne monétaire (sinon quantité), 15 lignes max ; pas de graphique pour un détail. @return ?array{labels: list<string>, values: list<float>, title: string, money: bool} */
    private function chart(array $result, string $group): ?array
    {
        if ($group === 'detail' || $group === 'document' || $group === 'transfer' || count($result['rows']) < 2) {
            return null;
        }
        $idx = null;
        $money = true;
        foreach ($result['columns'] as $i => $c) {
            if ($c[1] === 'money') {
                $idx = $i;
                break;
            }
        }
        if ($idx === null) {
            foreach ($result['columns'] as $i => $c) {
                if ($c[1] === 'qty') {
                    $idx = $i;
                    $money = false;
                    break;
                }
            }
        }
        if ($idx === null) {
            return null;
        }
        $rows = array_slice($result['rows'], 0, 15);

        return ['labels' => array_map(static fn ($r) => (string) $r[0], $rows), 'values' => array_map(fn ($r) => \App\Service\AmountService::roundForCompany($this->company(), (float) $r[$idx]), $rows), 'title' => $result['columns'][$idx][0], 'money' => $money];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>} */
    private function prepare(Request $request, string $key): array
    {
        $defs = ReportCenterService::reports();
        $def = $defs[$key] ?? throw $this->createNotFoundException('Rapport inconnu.');
        $today = new \DateTimeImmutable('today');
        $parse = static fn (?string $v) => $v && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? new \DateTimeImmutable($v) : null;
        $to = $parse($request->query->get('to')) ?? $today;
        $from = $parse($request->query->get('from')) ?? $today->modify('first day of this month');
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if ($from < $to->modify('-5 years')) {
            $from = $to->modify('-5 years');
        }
        $group = (string) $request->query->get('group', $def['defaultGroup']);
        $q = static fn (string $n) => ($v = trim((string) $request->query->get($n, ''))) !== '' ? $v : null;
        $filters = [
            'from' => $from, 'to' => $to, 'group' => isset($def['groups'][$group]) ? $group : $def['defaultGroup'],
            'party' => $q('party'), 'category' => $q('category'), 'product' => $q('product'), 'brand' => $q('brand'), 'owner' => $q('owner'), 'warehouse' => $q('warehouse'),
            'from_wh' => $q('from_wh'), 'to_wh' => $q('to_wh'), 'status' => $q('status'), 'source' => $q('source') === 'receipt' ? 'receipt' : 'order', 'mtype' => $q('mtype'),
        ];
        $user = $this->currentUser();
        $scope = $this->access->isScopedToOwn($user) ? $user : null;

        return [$def, $filters, $this->center->run($key, $this->company(), $filters, $scope)];
    }
}
