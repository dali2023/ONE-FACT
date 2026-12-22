<?php

namespace App\Twig;

use App\Entity\Company;
use App\Entity\User;
use App\Service\AlertService;
use App\Service\AmountService;
use App\Service\CompanyContext;
use App\Service\MenuBuilder;
use App\Service\NotificationService;
use App\Service\PermissionService;
use App\Service\TranslatorService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\KernelInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

class AppExtension extends AbstractExtension
{
    /** @var array<string, mixed>|null */
    private ?array $alertsCache = null;

    public function __construct(
        private readonly Security $security,
        private readonly PermissionService $permissions,
        private readonly MenuBuilder $menuBuilder,
        private readonly AlertService $alertService,
        private readonly KernelInterface $kernel,
        private readonly CompanyContext $companyContext,
        private readonly TranslatorService $translator,
        private readonly NotificationService $notificationService,
        private readonly \App\Service\ReferentialService $referentials,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('can', [$this, 'can']),
            new TwigFunction('reasons', [$this->referentials, 'reasons']),
            new TwigFunction('bank_accounts', [$this->referentials, 'banks']),
            new TwigFunction('brands', [$this->referentials, 'brands']),
            new TwigFunction('app_menu', [$this, 'getMenu']),
            new TwigFunction('app_alerts', [$this, 'getAlerts']),
            new TwigFunction('unread_notifications', [$this, 'unreadNotifications']),
            new TwigFunction('money', [$this, 'formatMoney']),
            new TwigFunction('qty', [$this, 'formatQty']),
            new TwigFunction('logo_url', [$this, 'logoUrl']),
            new TwigFunction('logo_data_uri', [$this, 'logoDataUri']),
            new TwigFunction('date_fr', [$this, 'formatDate']),
            new TwigFunction('datetime_fr', [$this, 'formatDateTime']),
            new TwigFunction('status_class', [$this, 'statusClass']),
            new TwigFunction('initials', [$this, 'initials']),
            new TwigFunction('pct', [$this, 'formatPercent']),
            new TwigFunction('t', [$this, 'trans']),
            new TwigFunction('app_locale', [$this, 'locale']),
            new TwigFunction('app_dir', [$this, 'dir']),
            new TwigFunction('active_company', [$this, 'activeCompany']),
            new TwigFunction('active_role', [$this, 'activeRole']),
            new TwigFunction('active_role_label', [$this, 'activeRoleLabel']),
            new TwigFunction('company_memberships', [$this, 'memberships']),
            new TwigFunction('available_locales', [$this, 'availableLocales']),
        ];
    }

    public function trans(string $key, array $params = []): string
    {
        return $this->translator->trans($key, $params);
    }

    public function locale(): string
    {
        return $this->translator->getLocale();
    }

    public function dir(): string
    {
        return $this->translator->getDir();
    }

    public function activeCompany(): ?Company
    {
        return $this->companyContext->getCompany();
    }

    public function activeRole(): string
    {
        return $this->companyContext->getRole();
    }

    public function activeRoleLabel(): string
    {
        return $this->companyContext->getRoleLabel();
    }

    public function memberships(): array
    {
        return $this->companyContext->getChoices();
    }

    public function availableLocales(): array
    {
        return $this->translator->availableLocales();
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('money', [$this, 'formatMoney']),
            new TwigFilter('amt', [$this, 'formatAmount']),
            new TwigFilter('qty', [$this, 'formatQty']),
            new TwigFilter('date_fr', [$this, 'formatDate']),
            new TwigFilter('initials', [$this, 'initials']),
        ];
    }

    public function can(string $permission): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User && $this->permissions->can($user, $permission);
    }

    public function getMenu(): array
    {
        return $this->menuBuilder->getMenu();
    }

    public function unreadNotifications(): int
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->notificationService->unreadCount($user) : 0;
    }

    public function getAlerts(): array
    {
        if ($this->alertsCache === null) {
            $user = $this->security->getUser();
            $this->alertsCache = $this->alertService->getAlerts($user instanceof User ? $user : null);
        }

        return $this->alertsCache;
    }

    /** Montant sans devise, avec le nombre de décimales paramétré pour la société (2 ou 3). */
    public function formatAmount(float|int|string|null $amount): string
    {
        $user = $this->security->getUser();
        $company = $user instanceof User ? $this->companyContext->getCompany($user) : null;

        return number_format((float) $amount, \App\Service\AmountService::decimalsFor($company), ',', ' ');
    }

    public function formatMoney(float|int|string|null $amount, ?string $currency = null): string
    {
        $user = $this->security->getUser();
        $company = $user instanceof User ? $this->companyContext->getCompany($user) : null;
        if ($currency === null || $currency === '') {
            $currency = $company?->currency ?? 'EUR';
        }
        $symbols = [
            'EUR' => '€',
            'USD' => '$',
            'GBP' => '£',
            'TND' => 'DT',
            'XOF' => 'FCFA',
            'XAF' => 'FCFA',
            'MAD' => 'DH',
            'CHF' => 'CHF',
            'CAD' => '$ CA',
        ];
        $decimals = AmountService::decimalsFor($company);
        $mode = AmountService::modeFor($company);
        $formatted = number_format(AmountService::round((float) $amount, $decimals, $mode), $decimals, ',', "\u{202F}");

        return $formatted."\u{00A0}".($symbols[$currency] ?? $currency);
    }

    public function logoUrl(?Company $company): ?string
    {
        if (!$company || !$company->logo || $this->logoAbsolutePath($company) === null) {
            return null;
        }

        return '/uploads/logos/'.rawurlencode((string) $company->logo);
    }

    public function logoDataUri(?Company $company): ?string
    {
        $file = $this->logoAbsolutePath($company);
        if ($file === null) {
            return null;
        }
        $mime = @mime_content_type($file) ?: 'image/png';
        if (!str_starts_with($mime, 'image/')) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($file));
    }

    private function logoAbsolutePath(?Company $company): ?string
    {
        if (!$company || !$company->logo) {
            return null;
        }
        $name = basename($company->logo);
        if ($name === '' || $name !== $company->logo) {
            return null;
        }
        $file = $this->kernel->getProjectDir().'/public/uploads/logos/'.$name;

        return is_file($file) ? $file : null;
    }

    public function formatQty(float|int|string|null $quantity): string
    {
        $formatted = number_format((float) $quantity, 3, ',', "\u{202F}");
        $formatted = rtrim(rtrim($formatted, '0'), ',');

        return $formatted === '' || $formatted === '-' ? '0' : $formatted;
    }

    public function formatDate(?\DateTimeInterface $date, string $format = 'd/m/Y'): string
    {
        return $date ? $date->format($format) : '—';
    }

    public function formatDateTime(?\DateTimeInterface $date, string $format = 'd/m/Y à H:i'): string
    {
        return $date ? $date->format($format) : '—';
    }

    public function statusClass(?string $status): string
    {
        return match ($status) {
            'accepted', 'paid', 'delivered', 'received', 'converted', 'won', 'active' => 'success',
            'sent', 'confirmed', 'validated' => 'info',
            'partially_delivered', 'partially_received', 'partially_paid', 'negotiation', 'prospect' => 'warning',
            'refused', 'cancelled', 'lost', 'blocked' => 'danger',
            'inactive', 'expired' => 'muted',
            default => 'neutral',
        };
    }

    public function initials(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $initials ?: '—';
    }

    public function formatPercent(float|int|string|null $value, int $decimals = 1): string
    {
        return number_format((float) $value, $decimals, ',', "\u{202F}")."\u{00A0}%";
    }
}
