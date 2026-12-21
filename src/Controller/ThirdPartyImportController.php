<?php

namespace App\Controller;

use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\SpreadsheetReader;
use App\Service\ThirdPartyImportService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Import de clients / prospects / fournisseurs depuis Excel ou CSV. */
class ThirdPartyImportController extends BaseController
{
    private const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly SpreadsheetReader $reader,
        private readonly ThirdPartyImportService $importer,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/tiers/import', name: 'app_thirdparty_import', methods: ['GET', 'POST'])]
    public function upload(Request $request): Response
    {
        $this->denyPerm('thirdparty.manage');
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
                    $target = $this->dir().'/tp-'.$this->company()->id.'-'.$token.'.'.$ext;
                    $file->move($this->dir(), basename($target));
                    try {
                        $this->reader->read($target, $ext);
                        $session = $request->getSession();
                        $files = (array) $session->get('tp_import_files', []);
                        $files[$token] = ['name' => mb_substr($file->getClientOriginalName(), 0, 150), 'ext' => $ext];
                        $session->set('tp_import_files', array_slice($files, -10, null, true));

                        return $this->redirectToRoute('app_thirdparty_import_preview', ['token' => $token]);
                    } catch (\DomainException $e) {
                        @unlink($target);
                        $error = $e->getMessage();
                    }
                }
            }
        }

        return $this->renderPage('thirdparty/import_upload.html.twig', ['error' => $error, 'fields' => ThirdPartyImportService::FIELDS], 'thirdparties');
    }

    #[Route('/tiers/import/modele.csv', name: 'app_thirdparty_import_template', methods: ['GET'])]
    public function template(): Response
    {
        $this->denyPerm('thirdparty.manage');
        $lines = [
            ['Raison sociale', 'Type', 'E-mail', 'Téléphone', 'Adresse', 'Code postal', 'Ville', 'Pays', 'N° TVA / SIRET', 'Contact', 'Délai de règlement'],
            ['Boulangerie Martin', 'client', 'contact@martin.example', '01 23 45 67 89', '12 rue des Lilas', '75011', 'Paris', 'France', 'FR12345678901', 'Mme Martin', '30'],
            ['Grossiste Durand', 'fournisseur', 'ventes@durand.example', '', '5 zone industrielle', '69000', 'Lyon', 'France', '', '', '45'],
        ];
        $out = "\xEF\xBB\xBF";
        foreach ($lines as $line) {
            $out .= implode(';', array_map(static fn ($v) => '"'.str_replace('"', '""', $v).'"', $line))."\r\n";
        }

        return new Response($out, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="modele-import-tiers.csv"']);
    }

    #[Route('/tiers/import/{token}', name: 'app_thirdparty_import_preview', methods: ['GET', 'POST'], requirements: ['token' => '[a-f0-9]{32}'])]
    public function preview(Request $request, string $token): Response
    {
        $this->denyPerm('thirdparty.manage');
        $meta = ((array) $request->getSession()->get('tp_import_files', []))[$token] ?? throw new NotFoundHttpException('Fichier d’import introuvable ou expiré.');
        $path = $this->dir().'/tp-'.$this->company()->id.'-'.$token.'.'.$meta['ext'];
        if (!is_file($path)) {
            throw new NotFoundHttpException('Fichier d’import introuvable ou expiré.');
        }
        $data = $this->reader->read($path, $meta['ext']);
        $src = $request->isMethod('POST') ? $request->request : $request->query;
        $mapping = $this->importer->suggestMapping($data['headers']);
        if ($src->has('map')) {
            $mapping = [];
            foreach ((array) $src->all('map') as $field => $col) {
                if ($col !== '' && isset(ThirdPartyImportService::FIELDS[$field])) {
                    $mapping[$field] = (int) $col;
                }
            }
        }
        $defaultType = in_array($src->get('default_type'), ['customer', 'prospect', 'supplier'], true) ? (string) $src->get('default_type') : 'customer';
        $plan = isset($mapping['name']) ? $this->importer->analyze($this->company(), $data['rows'], $mapping, $defaultType) : null;

        if ($request->isMethod('POST') && $request->request->get('confirm') && $plan) {
            $this->checkCsrf($request);
            $n = $this->importer->execute($this->company(), $this->currentUser(), $plan['create'], $meta['name']);
            @unlink($path);
            $this->addFlash('success', sprintf('%d tiers importé(s) ; %d doublon(s) ignoré(s), %d ligne(s) en erreur.', $n, count($plan['duplicates']), count($plan['errors'])));

            return $this->redirectToRoute('app_thirdparties');
        }

        return $this->renderPage('thirdparty/import_preview.html.twig', [
            'token' => $token, 'meta' => $meta, 'headers' => $data['headers'], 'mapping' => $mapping, 'fields' => ThirdPartyImportService::FIELDS,
            'plan' => $plan, 'defaultType' => $defaultType, 'total' => count($data['rows']),
        ], 'thirdparties');
    }

    private function dir(): string
    {
        $dir = $this->getParameter('kernel.project_dir').'/var/imports';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir;
    }
}
