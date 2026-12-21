<?php

namespace App\Controller;

use App\Entity\ImportMapping;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\ProductImportService;
use App\Service\SpreadsheetReader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Import dynamique d'articles depuis Excel / CSV avec mappage de colonnes. */
class ProductImportController extends BaseController
{
    private const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly SpreadsheetReader $reader,
        private readonly ProductImportService $importer,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/produits/import', name: 'app_product_import', methods: ['GET', 'POST'])]
    public function upload(Request $request): Response
    {
        $this->denyPerm('product.manage');
        $company = $this->company();
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                $error = 'Sélectionnez un fichier Excel (.xlsx) ou CSV.';
            } elseif ($file->getSize() > self::MAX_BYTES) {
                $error = 'Fichier trop volumineux (10 Mo maximum).';
            } else {
                $ext = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
                if (!in_array($ext, SpreadsheetReader::extensions(), true)) {
                    $error = 'Format non pris en charge. Utilisez .xlsx, .csv, .tsv ou .txt.';
                } else {
                    $token = bin2hex(random_bytes(16));
                    $dir = $this->importDir();
                    $target = $dir.'/'.$company->id.'-'.$token.'.'.$ext;
                    $file->move($dir, basename($target));
                    try {
                        $this->reader->read($target, $ext);
                    } catch (\DomainException $e) {
                        @unlink($target);
                        $error = $e->getMessage();
                    }
                    if ($error === null) {
                        $session = $request->getSession();
                        $files = (array) $session->get('import_files', []);
                        $files[$token] = ['name' => mb_substr($file->getClientOriginalName(), 0, 150), 'ext' => $ext];
                        $session->set('import_files', array_slice($files, -10, null, true));

                        return $this->redirectToRoute('app_product_import_mapping', ['token' => $token]);
                    }
                }
            }
        }
        $models = $this->em->getRepository(ImportMapping::class)->findBy(['company' => $company, 'entityType' => 'product'], ['name' => 'ASC']);

        return $this->renderPage('product/import_upload.html.twig', [
            'error' => $error,
            'models' => $models,
            'fields' => ProductImportService::FIELDS,
        ], 'products');
    }

    #[Route('/produits/import/modele.csv', name: 'app_product_import_template', methods: ['GET'])]
    public function template(): Response
    {
        $this->denyPerm('product.manage');
        $lines = [
            ['SKU', 'Désignation', 'Catégorie', 'Unité', 'Prix achat HT', 'Prix vente HT', 'TVA %', 'Code-barres', 'Stock min', 'Actif', 'SKU variante', 'Taille', 'Couleur', 'Stock', 'Dépôt'],
            ['TSH-001', 'T-shirt coton', 'Vêtements', 'u', '6,50', '14,90', '20', '', '5', 'oui', 'TSH-001-S-BLEU', 'S', 'Bleu', '30', ''],
            ['TSH-001', 'T-shirt coton', 'Vêtements', 'u', '6,50', '14,90', '20', '', '5', 'oui', 'TSH-001-M-BLEU', 'M', 'Bleu', '45', ''],
            ['TSH-001', 'T-shirt coton', 'Vêtements', 'u', '6,50', '14,90', '20', '', '5', 'oui', 'TSH-001-M-ROUGE', 'M', 'Rouge', '20', ''],
            ['SRV-010', 'Installation sur site', 'Services', 'h', '', '65', '20', '', '', 'oui', '', '', '', '', ''],
        ];
        $out = "\xEF\xBB\xBF";
        foreach ($lines as $line) {
            $out .= implode(';', array_map(static fn ($v) => '"'.str_replace('"', '""', $v).'"', $line))."\r\n";
        }

        return new Response($out, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="modele-import-articles.csv"',
        ]);
    }

    #[Route('/produits/import/{token}', name: 'app_product_import_mapping', methods: ['GET'], requirements: ['token' => '[a-f0-9]{32}'])]
    public function mapping(Request $request, string $token): Response
    {
        $this->denyPerm('product.manage');
        $company = $this->company();
        [$path, $name, $ext] = $this->resolve($request, $token);
        $sheet = max(0, (int) $request->query->get('sheet', 0));
        try {
            $data = $this->reader->read($path, $ext, $sheet);
        } catch (\DomainException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('app_product_import');
        }
        $saved = [];
        $options = [];
        $modelId = (int) $request->query->get('model', 0);
        if ($modelId > 0) {
            $model = $this->em->getRepository(ImportMapping::class)->find($modelId);
            if ($model && $model->company?->id === $company->id) {
                $saved = $model->mapping;
                $options = $model->options ?? [];
            }
        } else {
            // Modèle le plus récent dont les en-têtes correspondent : appliqué automatiquement.
            $norm = array_map([ProductImportService::class, 'normalize'], $data['headers']);
            foreach ($this->em->getRepository(ImportMapping::class)->findBy(['company' => $company, 'entityType' => 'product'], ['id' => 'DESC']) as $m) {
                if ($m->mapping && !array_diff(array_keys($m->mapping), $norm)) {
                    $saved = $m->mapping;
                    $options = $m->options ?? [];
                    $modelId = (int) $m->id;
                    break;
                }
            }
        }
        $mapping = $this->importer->suggestMapping($data['headers'], $saved);

        return $this->renderPage('product/import_mapping.html.twig', $this->viewData($company, $token, $name, $data, $mapping, $options + ['model_id' => $modelId]), 'products');
    }

    #[Route('/produits/import/{token}/analyse', name: 'app_product_import_analyze', methods: ['POST'], requirements: ['token' => '[a-f0-9]{32}'])]
    public function analyze(Request $request, string $token): Response
    {
        $this->denyPerm('product.manage');
        $this->checkCsrf($request);
        $company = $this->company();
        [$path, $name, $ext] = $this->resolve($request, $token);
        $sheet = max(0, (int) $request->request->get('sheet', 0));
        $data = $this->reader->read($path, $ext, $sheet);
        [$mapping, $options] = $this->parseForm($request, count($data['headers']));
        $plan = $this->importer->analyze($company, $data['headers'], $data['rows'], $mapping, $options);

        return $this->renderPage('product/import_report.html.twig', $this->viewData($company, $token, $name, $data, $mapping, $options) + [
            'plan' => $plan,
            'result' => null,
            'model_name' => trim((string) $request->request->get('model_name', '')),
        ], 'products');
    }

    #[Route('/produits/import/{token}/executer', name: 'app_product_import_execute', methods: ['POST'], requirements: ['token' => '[a-f0-9]{32}'])]
    public function execute(Request $request, string $token): Response
    {
        $this->denyPerm('product.manage');
        $this->checkCsrf($request);
        $company = $this->company();
        $user = $this->currentUser();
        [$path, $name, $ext] = $this->resolve($request, $token);
        $sheet = max(0, (int) $request->request->get('sheet', 0));
        $data = $this->reader->read($path, $ext, $sheet);
        [$mapping, $options] = $this->parseForm($request, count($data['headers']));
        $plan = $this->importer->analyze($company, $data['headers'], $data['rows'], $mapping, $options);
        if ($plan['fatal']) {
            $this->addFlash('danger', implode(' ', $plan['fatal']));

            return $this->redirectToRoute('app_product_import_mapping', ['token' => $token]);
        }
        try {
            $result = $this->importer->execute($company, $user, $plan, $name);
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Import interrompu et annulé : '.$e->getMessage());

            return $this->redirectToRoute('app_product_import_mapping', ['token' => $token]);
        }
        $modelName = trim((string) $request->request->get('model_name', ''));
        if ($modelName !== '') {
            $this->saveModel($company, $user, $modelName, $data['headers'], $mapping, $options);
        }
        @unlink($path);
        $files = (array) $request->getSession()->get('import_files', []);
        unset($files[$token]);
        $request->getSession()->set('import_files', $files);

        return $this->renderPage('product/import_report.html.twig', $this->viewData($company, $token, $name, $data, $mapping, $options) + [
            'plan' => $plan,
            'result' => $result,
            'model_name' => $modelName,
        ], 'products');
    }

    /** @return array{0: string, 1: string, 2: string} chemin, nom d'origine, extension */
    private function resolve(Request $request, string $token): array
    {
        $files = (array) $request->getSession()->get('import_files', []);
        $meta = $files[$token] ?? null;
        $company = $this->company();
        if (!is_array($meta)) {
            throw new NotFoundHttpException('Fichier d’import introuvable ou expiré. Téléversez-le à nouveau.');
        }
        $path = $this->importDir().'/'.$company->id.'-'.$token.'.'.$meta['ext'];
        if (!is_file($path)) {
            throw new NotFoundHttpException('Fichier d’import introuvable ou expiré. Téléversez-le à nouveau.');
        }

        return [$path, (string) $meta['name'], (string) $meta['ext']];
    }

    private function importDir(): string
    {
        $dir = $this->getParameter('kernel.project_dir').'/var/imports';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir;
    }

    /** @return array{0: array<int, string>, 1: array<string, mixed>} */
    private function parseForm(Request $request, int $columns): array
    {
        $raw = (array) $request->request->all('map');
        $mapping = [];
        for ($i = 0; $i < $columns; ++$i) {
            $t = (string) ($raw[$i] ?? '');
            $mapping[$i] = isset(ProductImportService::FIELDS[$t]) ? $t : '';
        }
        $options = [
            'on_existing' => $request->request->get('on_existing') === 'skip' ? 'skip' : 'update',
            'default_type' => $request->request->get('default_type') === 'service' ? 'service' : 'stockable',
            'default_unit' => trim((string) $request->request->get('default_unit', 'u')) ?: 'u',
            'default_warehouse_id' => (int) $request->request->get('default_warehouse_id', 0),
        ];

        return [$mapping, $options];
    }

    /**
     * @param list<string>         $headers
     * @param array<int, string>   $mapping
     * @param array<string, mixed> $options
     */
    private function saveModel($company, $user, string $name, array $headers, array $mapping, array $options): void
    {
        $name = mb_substr($name, 0, 120);
        $model = $this->em->getRepository(ImportMapping::class)->findOneBy(['company' => $company, 'entityType' => 'product', 'name' => $name]) ?? new ImportMapping();
        $model->company = $company;
        $model->entityType = 'product';
        $model->name = $name;
        $model->createdBy = $user;
        $byHeader = [];
        foreach ($headers as $i => $h) {
            $byHeader[ProductImportService::normalize($h)] = $mapping[$i] ?? '';
        }
        $model->mapping = $byHeader;
        $model->options = $options;
        $this->em->persist($model);
        $this->em->flush();
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string>   $mapping
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function viewData($company, string $token, string $name, array $data, array $mapping, array $options): array
    {
        return [
            'token' => $token,
            'filename' => $name,
            'data' => $data,
            'preview' => array_slice($data['rows'], 0, 5),
            'mapping' => $mapping,
            'options' => $options,
            'fields' => ProductImportService::FIELDS,
            'groups' => ProductImportService::groups(),
            'warehouses' => $this->em->getRepository(Warehouse::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']),
            'models' => $this->em->getRepository(ImportMapping::class)->findBy(['company' => $company, 'entityType' => 'product'], ['name' => 'ASC']),
        ];
    }
}
