<?php

namespace App\Controller;

use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\InsightService;
use App\Service\PermissionService;
use App\Service\QueryAssistantService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Assistant analytique : résumé quotidien, prévisions de réapprovisionnement, risque d'impayé, anomalies, questions. */
class InsightController extends BaseController
{
    public const TABS = ['summary' => 'Résumé du jour', 'forecast' => 'Prévisions & réapprovisionnement', 'risk' => 'Risque d’impayé', 'anomalies' => 'Anomalies', 'ask' => 'Poser une question'];

    public function __construct(EntityManagerInterface $em, PermissionService $permissions, AccessService $access, AuditService $audit, private readonly InsightService $insights, private readonly QueryAssistantService $assistant)
    {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/assistant', name: 'app_insights', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('report.view');
        $company = $this->company();
        $tab = (string) $request->query->get('tab', 'summary');
        $tab = isset(self::TABS[$tab]) ? $tab : 'summary';
        $data = ['tab' => $tab, 'tabs' => self::TABS, 'question' => trim((string) $request->query->get('q', ''))];
        switch ($tab) {
            case 'forecast':
                $data['forecast'] = $this->insights->reorderForecast($company);
                break;
            case 'risk':
                $data['risk'] = $this->insights->paymentRisk($company);
                break;
            case 'anomalies':
                $data['anomalies'] = $this->insights->anomalies($company);
                break;
            case 'ask':
                if ($data['question'] !== '') {
                    $r = $this->assistant->interpret($data['question']);
                    if ($r) {
                        return $this->redirectToRoute($r['route'], $r['params']);
                    }
                    $this->addFlash('warning', 'Question non comprise. Essayez par exemple : « bénéfice par article cette année », « achats par fournisseur ce mois », « stock par catégorie », « clients à risque ».');
                }
                break;
            default:
                $data['summary'] = $this->insights->dailySummary($company);
        }

        return $this->renderPage('insight/index.html.twig', $data, 'insights');
    }
}
