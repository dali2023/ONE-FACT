<?php

namespace App\Controller;

use App\Entity\ReportDefinition;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PdfService;
use App\Service\PermissionService;
use App\Service\ReportBuilderService;
use App\Service\XlsxWriter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Générateur d'états : colonnes, filtres, regroupement, tri, vues sauvegardées, exports CSV / XLSX / PDF. */
class ReportBuilderController extends BaseController
{
    public const FILTER_ROWS = 4;

    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly ReportBuilderService $builder,
        private readonly XlsxWriter $xlsx,
        private readonly PdfService $pdf,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/rapports/generateur', name: 'app_report_builder', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('report.view');
        $company = $this->company();
        $user = $this->currentUser();
        $datasets = $this->builder->datasets($user);
        $saved = $this->visibleViews();

        $view = null;
        if ($request->query->getInt('id') > 0) {
            $view = $this->findView($request->query->getInt('id'));
            $spec = $view->toSpec();
        } else {
            $spec = $this->specFrom($request->query);
        }
        if (!isset($datasets[$spec['dataset']])) {
            $spec['dataset'] = (string) array_key_first($datasets);
        }
        $result = null;
        $error = null;
        $format = (string) $request->query->get('format', '');
        if ($request->query->has('run') || $request->query->getInt('id') > 0 || $format !== '') {
            try {
                $result = $this->builder->run($spec, $company, $user);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            }
        }
        if ($result !== null && $format !== '') {
            if (!$this->permissions->can($user, 'report.export')) {
                throw new AccessDeniedHttpException('Vous n’avez pas la permission d’exporter les données.');
            }

            return $this->export($format, $result, $datasets[$spec['dataset']]['label'], $view?->name);
        }

        $filters = $spec['filters'];
        while (count($filters) < self::FILTER_ROWS) {
            $filters[] = ['field' => '', 'op' => 'eq', 'value' => ''];
        }

        return $this->renderPage('report/builder.html.twig', [
            'datasets' => $datasets,
            'spec' => $spec + ['filtersPadded' => array_slice($filters, 0, self::FILTER_ROWS)],
            'fields' => $datasets[$spec['dataset']]['fields'] ?? [],
            'operators' => ReportBuilderService::OPERATORS,
            'result' => $result,
            'error' => $error,
            'saved' => $saved,
            'view' => $view,
            'canExport' => $this->permissions->can($user, 'report.export'),
            'userId' => $user->id,
            'canAdmin' => $this->permissions->can($user, 'admin.settings'),
        ], 'reports');
    }

    #[Route('/rapports/generateur/enregistrer', name: 'app_report_builder_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $this->denyPerm('report.view');
        $this->checkCsrf($request);
        $user = $this->currentUser();
        $name = trim((string) $request->request->get('name', ''));
        $spec = $this->specFrom($request->request);
        $datasets = $this->builder->datasets($user);
        if ($name === '' || !isset($datasets[$spec['dataset']])) {
            $this->addFlash('error', 'Donnez un nom à la vue et choisissez un jeu de données valide.');

            return $this->redirectToRoute('app_report_builder', $this->query($spec));
        }
        $id = (int) $request->request->get('id', 0);
        $view = $id > 0 ? $this->findView($id, true) : new ReportDefinition();
        if ($view->id === null) {
            $view->company = $this->company();
            $view->owner = $user;
            $this->em->persist($view);
        }
        $view->name = mb_substr($name, 0, 120);
        $view->dataset = $spec['dataset'];
        $view->columns = $spec['columns'];
        $view->filters = $spec['filters'];
        $view->groupBy = $spec['groupBy'];
        $view->sortBy = $spec['sortBy'];
        $view->sortDir = $spec['sortDir'];
        $view->shared = $request->request->getBoolean('shared');
        $this->em->flush();
        $this->audit->log('create', 'report_definition', $view->id, sprintf('Vue d’état « %s » enregistrée', $view->name));
        $this->addFlash('success', sprintf('Vue « %s » enregistrée.', $view->name));

        return $this->redirectToRoute('app_report_builder', ['id' => $view->id]);
    }

    #[Route('/rapports/generateur/{id}/supprimer', name: 'app_report_builder_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, int $id): Response
    {
        $this->denyPerm('report.view');
        $this->checkCsrf($request);
        $view = $this->findView($id, true);
        $this->em->remove($view);
        $this->em->flush();
        $this->addFlash('success', 'Vue supprimée.');

        return $this->redirectToRoute('app_report_builder');
    }

    /** @return array{dataset: string, columns: list<string>, filters: list<array{field: string, op: string, value: string}>, groupBy: ?string, sortBy: ?string, sortDir: string} */
    private function specFrom(InputBag $bag): array
    {
        $all = $bag->all();
        $filters = [];
        $fields = (array) ($all['f_field'] ?? []);
        $ops = (array) ($all['f_op'] ?? []);
        $values = (array) ($all['f_value'] ?? []);
        foreach ($fields as $i => $field) {
            if (is_string($field) && $field !== '' && is_string($values[$i] ?? null) && trim($values[$i]) !== '') {
                $filters[] = ['field' => $field, 'op' => is_string($ops[$i] ?? null) ? $ops[$i] : 'eq', 'value' => trim($values[$i])];
            }
        }

        return [
            'dataset' => is_string($all['dataset'] ?? null) ? $all['dataset'] : 'documents',
            'columns' => array_values(array_filter((array) ($all['columns'] ?? []), 'is_string')),
            'filters' => $filters,
            'groupBy' => is_string($all['groupBy'] ?? null) && $all['groupBy'] !== '' ? $all['groupBy'] : null,
            'sortBy' => is_string($all['sortBy'] ?? null) && $all['sortBy'] !== '' ? $all['sortBy'] : null,
            'sortDir' => ($all['sortDir'] ?? 'asc') === 'desc' ? 'desc' : 'asc',
        ];
    }

    /** @param array<string, mixed> $spec */
    private function query(array $spec): array
    {
        return ['dataset' => $spec['dataset'], 'columns' => $spec['columns'], 'groupBy' => $spec['groupBy'], 'sortBy' => $spec['sortBy'], 'sortDir' => $spec['sortDir'],
            'f_field' => array_column($spec['filters'], 'field'), 'f_op' => array_column($spec['filters'], 'op'), 'f_value' => array_column($spec['filters'], 'value')];
    }

    /** @return list<ReportDefinition> */
    private function visibleViews(): array
    {
        $user = $this->currentUser();

        return array_values(array_filter(
            $this->em->getRepository(ReportDefinition::class)->findBy(['company' => $this->company()], ['name' => 'ASC']),
            static fn (ReportDefinition $v) => $v->shared || $v->owner?->id === $user->id,
        ));
    }

    private function findView(int $id, bool $forWrite = false): ReportDefinition
    {
        $view = $this->em->getRepository(ReportDefinition::class)->find($id);
        $user = $this->currentUser();
        if (!$view || $view->company?->id !== $this->company()->id || (!$view->shared && $view->owner?->id !== $user->id)) {
            throw new NotFoundHttpException('Vue introuvable.');
        }
        if ($forWrite && $view->owner?->id !== $user->id && !$this->permissions->can($user, 'admin.settings')) {
            throw new AccessDeniedHttpException('Seul l’auteur de la vue (ou un administrateur) peut la modifier.');
        }

        return $view;
    }

    /** @param array{headers: list<array{key: string, label: string, type: string}>, rows: list<array<string, mixed>>, totals: array<string, float>, grouped: bool, truncated: bool, count: int} $result */
    private function export(string $format, array $result, string $datasetLabel, ?string $viewName): Response
    {
        $title = $viewName ?: 'Etat';
        $slug = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT', $title) ?: 'etat'), '_').'_'.date('Ymd');
        $labels = array_column($result['headers'], 'label');
        $keys = array_column($result['headers'], 'key');
        $types = array_column($result['headers'], 'type');
        $data = [];
        foreach ($result['rows'] as $row) {
            $data[] = array_map(static fn (string $k) => $row[$k] ?? null, $keys);
        }
        $totalsRow = null;
        if ($result['totals']) {
            $totalsRow = [];
            foreach ($keys as $i => $k) {
                $totalsRow[] = isset($result['totals'][$k]) ? $result['totals'][$k] : ($i === 0 ? 'Total' : '');
            }
        }
        $this->audit->log('export', 'report', null, sprintf('Export %s de l’état « %s » (%d ligne(s))', strtoupper($format), $title, $result['count']));

        if ($format === 'xlsx') {
            return new Response($this->xlsx->build($title, $labels, $data, $types, $totalsRow), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => sprintf('attachment; filename="%s.xlsx"', $slug),
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        if ($format === 'pdf') {
            return new Response($this->pdf->renderTemplate('report/builder_pdf.html.twig', ['title' => $title, 'dataset' => $datasetLabel, 'result' => $result, 'company' => $this->company(), 'generatedAt' => new \DateTimeImmutable()]), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => sprintf('inline; filename="%s.pdf"', $slug),
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        $safe = static fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v; // neutralise l'injection de formules
        fputcsv($out, array_map($safe, $labels), ';', '"', '\\');
        foreach ($data as $r) {
            fputcsv($out, array_map(static fn ($v) => is_float($v) ? str_replace('.', ',', (string) $v) : $safe($v), $r), ';', '"', '\\');
        }
        if ($totalsRow) {
            fputcsv($out, array_map(static fn ($v) => is_float($v) ? str_replace('.', ',', (string) $v) : $v, $totalsRow), ';', '"', '\\');
        }
        rewind($out);

        return new Response((string) stream_get_contents($out), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="%s.csv"', $slug),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
