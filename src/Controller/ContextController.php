<?php

namespace App\Controller;

use App\Entity\Company;
use App\Service\TranslatorService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ContextController extends BaseController
{
    #[Route('/contexte/societe', name: 'app_context_company', methods: ['POST'])]
    public function switchCompany(Request $request): Response
    {
        $this->checkCsrf($request);
        $user = $this->currentUser();
        $companyId = $this->inputInt($request, 'company_id', 0, true);
        $company = $companyId > 0 ? $this->em->getRepository(Company::class)->find($companyId) : null;
        if (!$company || !$this->companyContext->switchCompany($user, $company)) {
            $this->addFlash('error', 'Vous n’avez pas accès à cette société.');

            return $this->back($request, 'app_dashboard');
        }
        $this->audit->log('switch', 'company', $company->id, sprintf('Société active basculée vers %s (%s)', $company->name, $company->code), [
            'company_id' => $company->id,
            'company_code' => $company->code,
        ], $user, $company);
        $this->addFlash('success', sprintf('Société active : %s.', $company->name));

        return $this->back($request, 'app_dashboard');
    }

    #[Route('/contexte/langue', name: 'app_context_locale', methods: ['POST'])]
    public function switchLocale(Request $request): Response
    {
        $this->checkCsrf($request);
        $user = $this->currentUser();
        $locale = (string) $request->request->get('locale', 'fr');
        if (!isset(TranslatorService::LOCALES[$locale])) {
            $locale = 'fr';
        }
        if ($request->hasSession()) {
            $request->getSession()->set('_locale', $locale);
        }
        $user->locale = $locale;
        $this->em->flush();

        return $this->back($request, 'app_dashboard');
    }
}
