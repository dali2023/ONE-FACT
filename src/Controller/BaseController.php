<?php

namespace App\Controller;

use App\Entity\Company;
use App\Entity\User;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\CompanyContext;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Service\Attribute\Required;

abstract class BaseController extends AbstractController
{
    protected CompanyContext $companyContext;

    public function __construct(
        protected readonly EntityManagerInterface $em,
        protected readonly PermissionService $permissions,
        protected readonly AccessService $access,
        protected readonly AuditService $audit,
    ) {
    }

    #[Required]
    public function setCompanyContext(CompanyContext $companyContext): void
    {
        $this->companyContext = $companyContext;
    }

    protected function denyPerm(string $permission): void
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->permissions->can($user, $permission)) {
            throw new AccessDeniedHttpException('Vous n’avez pas la permission requise pour cette action.');
        }
    }

    protected function currentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Utilisateur non authentifié.');
        }

        return $user;
    }

    protected function company(): Company
    {
        $company = $this->companyContext->getCompany($this->currentUser());
        if (!$company) {
            throw new AccessDeniedHttpException('Aucune société active rattachée à cet utilisateur.');
        }

        return $company;
    }

    protected function checkCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid('app_csrf', (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton de sécurité invalide ou expiré. Rechargez la page et réessayez.');
        }
    }

    /**
     * Lecture tolérante d'un paramètre entier (query ou corps de requête) :
     * une valeur vide, absente ou non numérique renvoie la valeur par défaut
     * au lieu de lever une BadRequestException (InputBag::getInt()).
     */
    protected function inputInt(Request $request, string $key, int $default = 0, bool $fromBody = false): int
    {
        $bag = $fromBody ? $request->request : $request->query;
        $raw = $bag->all()[$key] ?? null;
        if (is_int($raw)) {
            return $raw;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw !== '' && preg_match('/^-?\d+$/', $raw) === 1) {
                return (int) $raw;
            }
        }

        return $default;
    }

    protected function renderPage(string $template, array $parameters = [], ?string $activeMenu = null): Response
    {
        $parameters['active_menu'] = $parameters['active_menu'] ?? $activeMenu;

        return $this->render($template, $parameters);
    }

    protected function back(Request $request, string $fallbackRoute, array $fallbackParams = []): Response
    {
        $referer = $request->headers->get('referer');
        if ($referer && str_starts_with($referer, $request->getSchemeAndHttpHost())) {
            return $this->redirect($referer);
        }

        return $this->redirectToRoute($fallbackRoute, $fallbackParams);
    }
}
