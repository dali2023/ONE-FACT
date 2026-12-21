<?php

namespace App\Controller;

use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\SearchService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class SearchController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly SearchService $searchService,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/recherche', name: 'app_search', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $user = $this->currentUser();
        $q = trim((string) $request->query->get('q', ''));
        $type = (string) $request->query->get('type', 'all');
        if (!in_array($type, ['all', 'thirdParties', 'products', 'documents', 'opportunities'], true)) {
            $type = 'all';
        }
        $results = ['thirdParties' => [], 'products' => [], 'documents' => [], 'opportunities' => []];
        if (mb_strlen($q) >= 2) {
            $results = $this->searchService->search($user, $q, 25);
        }
        $counts = [
            'all' => count($results['thirdParties']) + count($results['products']) + count($results['documents']) + count($results['opportunities']),
            'thirdParties' => count($results['thirdParties']),
            'products' => count($results['products']),
            'documents' => count($results['documents']),
            'opportunities' => count($results['opportunities']),
        ];

        return $this->renderPage('search/index.html.twig', [
            'q' => $q,
            'type' => $type,
            'results' => $results,
            'counts' => $counts,
        ], null);
    }
}
