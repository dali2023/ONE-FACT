<?php

namespace App\Service;

use App\Entity\User;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Traducteur léger maison (FR / EN / AR) sans dépendance symfony/translation.
 * Les clés sont les libellés français ; un texte absent du dictionnaire est renvoyé tel quel.
 */
class TranslatorService
{
    public const LOCALES = [
        'fr' => ['label' => 'Français', 'native' => 'Français', 'dir' => 'ltr'],
        'en' => ['label' => 'English', 'native' => 'English', 'dir' => 'ltr'],
        'ar' => ['label' => 'العربية', 'native' => 'العربية', 'dir' => 'rtl'],
    ];

    public const DEFAULT_LOCALE = 'fr';

    private string $locale = self::DEFAULT_LOCALE;

    /** @var array<string, array<string, string>> */
    private static array $dictionaries = [];

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly CompanyContext $companyContext,
    ) {
    }

    public function setLocale(string $locale): void
    {
        if (isset(self::LOCALES[$locale])) {
            $this->locale = $locale;
        }
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getDir(?string $locale = null): string
    {
        return self::LOCALES[$locale ?? $this->locale]['dir'] ?? 'ltr';
    }

    public function isRtl(): bool
    {
        return $this->getDir() === 'rtl';
    }

    /**
     * @param array<string, string|int|float> $params
     */
    public function trans(string $key, array $params = []): string
    {
        $dictionary = $this->dictionary($this->locale);
        $text = $dictionary[$key] ?? $this->dictionary(self::DEFAULT_LOCALE)[$key] ?? $key;
        if ($params) {
            $replace = [];
            foreach ($params as $name => $value) {
                $replace['{'.$name.'}'] = (string) $value;
                $replace['%'.$name.'%'] = (string) $value;
            }
            $text = strtr($text, $replace);
        }

        return $text;
    }

    /** @return array<string, string> */
    public function dictionary(string $locale): array
    {
        if (!isset(self::$dictionaries[$locale])) {
            $file = dirname(__DIR__).'/I18n/'.$locale.'.php';
            $data = is_file($file) ? require $file : [];
            self::$dictionaries[$locale] = is_array($data) ? $data : [];
        }

        return self::$dictionaries[$locale];
    }

    /** @return array<string, array{label: string, native: string, dir: string}> */
    public function availableLocales(): array
    {
        return self::LOCALES;
    }

    public function resolveLocaleFromRequest(?User $user = null): string
    {
        $request = $this->requestStack->getCurrentRequest();
        $isApi = $request !== null && str_starts_with($request->getPathInfo(), '/api/');
        if ($request !== null) {
            $lang = $request->query->get('lang');
            if (is_string($lang) && isset(self::LOCALES[$lang])) {
                return $lang;
            }
            if (!$isApi && $request->hasSession()) {
                $sessionLocale = $request->getSession()->get('_locale');
                if (is_string($sessionLocale) && isset(self::LOCALES[$sessionLocale])) {
                    return $sessionLocale;
                }
            }
        }
        if ($user !== null) {
            if ($user->locale && isset(self::LOCALES[$user->locale])) {
                return $user->locale;
            }
            $companyLocale = $this->companyContext->getCompany($user)?->locale ?? $user->company?->locale;
            if ($companyLocale && isset(self::LOCALES[$companyLocale])) {
                return $companyLocale;
            }
        }

        return self::DEFAULT_LOCALE;
    }

    public function translateDate(?\DateTimeInterface $date, string $format = 'short'): string
    {
        if (!$date) {
            return '—';
        }
        if ($this->locale === 'ar') {
            return $date->format('Y/m/d');
        }

        return $date->format($format === 'long' ? 'd/m/Y' : 'd/m/Y');
    }
}
