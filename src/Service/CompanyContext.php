<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\CompanyMembership;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Résout la société active et le rôle effectif de l'utilisateur courant.
 *
 * Priorité :
 *  - API : en-tête X-Company-Id ou paramètre de requête company_id ;
 *  - Web : variable de session _active_company_id (sélecteur de société) ;
 *  - repli : société primaire de l'utilisateur (User::$company) et rôle primaire.
 *
 * Chaque société active est validée par une adhésion active (CompanyMembership).
 */
class CompanyContext
{
    public const SESSION_KEY = '_active_company_id';

    /** @var array<string, ?CompanyMembership> */
    private array $resolved = [];

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function getUser(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }

    /**
     * @return list<CompanyMembership> Adhésions actives de l'utilisateur, avec société et rôle.
     */
    public function getMemberships(?User $user = null): array
    {
        $user ??= $this->getUser();
        if (!$user) {
            return [];
        }
        $memberships = $this->em->getRepository(CompanyMembership::class)->findBy(
            ['user' => $user, 'active' => true],
            ['id' => 'ASC']
        );
        $valid = [];
        foreach ($memberships as $membership) {
            if ($membership->company && $membership->company->active) {
                $valid[] = $membership;
            }
        }

        return $valid;
    }

    /**
     * @return list<array{company: Company, role: string, roleLabel: string, membership: ?CompanyMembership, primary: bool}>
     */
    public function getChoices(?User $user = null): array
    {
        $user ??= $this->getUser();
        if (!$user) {
            return [];
        }
        $choices = [];
        $seen = [];
        foreach ($this->getMemberships($user) as $membership) {
            $company = $membership->company;
            if (!$company) {
                continue;
            }
            $seen[$company->id] = true;
            $choices[] = [
                'company' => $company,
                'role' => $membership->role,
                'roleLabel' => $membership->getRoleLabel(),
                'membership' => $membership,
                'primary' => $user->company?->id === $company->id,
            ];
        }
        if ($user->company && $user->company->active && !isset($seen[$user->company->id])) {
            $choices[] = [
                'company' => $user->company,
                'role' => $user->role,
                'roleLabel' => $user->getRoleLabel(),
                'membership' => null,
                'primary' => true,
            ];
        }

        return $choices;
    }

    public function getRequestedCompanyId(): ?int
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!$request) {
            return null;
        }
        $candidates = [];
        if (str_starts_with($request->getPathInfo(), '/api/')) {
            $candidates[] = $request->headers->get('X-Company-Id');
            $candidates[] = $request->query->get('company_id');
        } else {
            $candidates[] = $request->headers->get('X-Company-Id');
            $candidates[] = $request->query->get('company_id');
            if ($request->hasSession()) {
                $candidates[] = $request->getSession()->get(self::SESSION_KEY);
            }
        }
        foreach ($candidates as $candidate) {
            if (is_int($candidate) && $candidate > 0) {
                return $candidate;
            }
            if (is_string($candidate) && preg_match('/^\d+$/', trim($candidate)) === 1) {
                return (int) trim($candidate);
            }
        }

        return null;
    }

    public function getCompany(?User $user = null): ?Company
    {
        $user ??= $this->getUser();
        if (!$user || !$user->active) {
            return null;
        }
        $membership = $this->resolveMembership($user);
        if ($membership?->company && $membership->company->active) {
            return $membership->company;
        }
        if ($membership === null && $user->company && $user->company->active) {
            return $user->company;
        }

        return null;
    }

    public function getMembership(?User $user = null): ?CompanyMembership
    {
        $user ??= $this->getUser();
        if (!$user || !$user->active) {
            return null;
        }

        return $this->resolveMembership($user);
    }

    /** Clé de rôle effective dans la société active : admin, direction, commercial, achat, stock, facturier. */
    public function getRole(?User $user = null): string
    {
        $user ??= $this->getUser();
        if (!$user) {
            return '';
        }
        $membership = $this->getMembership($user);
        if ($membership) {
            return $membership->role;
        }

        return $user->role;
    }

    public function getRoleLabel(?User $user = null): string
    {
        $role = $this->getRole($user);

        return User::ROLE_CHOICES[$role]['label'] ?? ucfirst($role);
    }

    public function isRole(?User $user, string|array $roles): bool
    {
        $role = $this->getRole($user);

        return is_array($roles) ? in_array($role, $roles, true) : $role === $roles;
    }

    /**
     * Bascule la société active pour la session web.
     */
    public function switchCompany(User $user, Company|int $company): bool
    {
        $companyId = $company instanceof Company ? (int) $company->id : $company;
        $allowed = false;
        foreach ($this->getChoices($user) as $choice) {
            if ($choice['company']->id === $companyId) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            return false;
        }
        $request = $this->requestStack->getCurrentRequest();
        if ($request && $request->hasSession()) {
            $request->getSession()->set(self::SESSION_KEY, $companyId);
        }
        $this->resolved = [];

        return true;
    }

    /** Réinitialise le cache interne (utile en tests ou après bascule). */
    public function reset(): void
    {
        $this->resolved = [];
    }

    private function resolveMembership(User $user): ?CompanyMembership
    {
        $cacheKey = ($user->id ?? 'new').':'.($this->getRequestedCompanyId() ?? 'default');
        if (array_key_exists($cacheKey, $this->resolved)) {
            return $this->resolved[$cacheKey];
        }
        $memberships = $this->getMemberships($user);
        $requestedId = $this->getRequestedCompanyId();
        $resolved = null;
        if ($requestedId !== null) {
            foreach ($memberships as $membership) {
                if ((int) $membership->company?->id === $requestedId) {
                    $resolved = $membership;
                    break;
                }
            }
        }
        if ($resolved === null) {
            $primaryId = $user->company?->id;
            if ($primaryId !== null) {
                foreach ($memberships as $membership) {
                    if ((int) $membership->company?->id === (int) $primaryId) {
                        $resolved = $membership;
                        break;
                    }
                }
            }
        }
        if ($resolved === null && $memberships !== [] && $requestedId === null) {
            $resolved = $memberships[0];
        }
        $this->resolved[$cacheKey] = $resolved;

        return $resolved;
    }
}
