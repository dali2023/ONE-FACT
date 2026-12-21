<?php

namespace App\Service;

use App\Entity\Company;

/**
 * Arrondi et formatage centralisés des montants selon les paramètres de la société.
 */
final class AmountService
{
    public const ROUNDING_MODES = [
        'half_up' => 'Au plus proche (0,5 arrondi au supérieur)',
        'half_even' => 'Banquier (0,5 arrondi au chiffre pair)',
        'up' => 'Par excès (toujours vers le haut)',
        'down' => 'Par défaut (troncature vers le bas)',
    ];

    public const DECIMALS_OPTIONS = [0, 1, 2, 3, 4];

    public const DEFAULT_DECIMALS = 2;
    public const DEFAULT_MODE = 'half_up';

    public static function isValidMode(?string $mode): bool
    {
        return $mode !== null && isset(self::ROUNDING_MODES[$mode]);
    }

    public static function isValidDecimals(int $decimals): bool
    {
        return in_array($decimals, self::DECIMALS_OPTIONS, true);
    }

    public static function round(float $value, ?int $decimals = null, ?string $mode = null): float
    {
        if (!is_finite($value)) {
            return 0.0;
        }
        $decimals = max(0, min(4, $decimals ?? self::DEFAULT_DECIMALS));
        $mode = self::isValidMode($mode) ? $mode : self::DEFAULT_MODE;
        $factor = 10 ** $decimals;
        $sign = $value < 0 ? -1.0 : 1.0;
        $scaled = abs($value) * $factor;

        $rounded = match ($mode) {
            'half_even' => round($value, $decimals, PHP_ROUND_HALF_EVEN),
            'up' => $sign * ceil(round($scaled, 9) - 1e-9) / $factor,
            'down' => $sign * floor(round($scaled, 9) + 1e-9) / $factor,
            default => round($value, $decimals, PHP_ROUND_HALF_UP),
        };

        return $rounded == 0.0 ? 0.0 : $rounded;
    }

    public static function roundForCompany(?Company $company, float $value): float
    {
        return self::round($value, $company?->amountDecimals, $company?->roundingMode);
    }

    public static function decimalsFor(?Company $company): int
    {
        $decimals = $company?->amountDecimals ?? self::DEFAULT_DECIMALS;

        return self::isValidDecimals($decimals) ? $decimals : self::DEFAULT_DECIMALS;
    }

    public static function modeFor(?Company $company): string
    {
        $mode = $company?->roundingMode ?? self::DEFAULT_MODE;

        return self::isValidMode($mode) ? $mode : self::DEFAULT_MODE;
    }

    /** Tolérance de comparaison à zéro : une demi-unité de la plus petite décimale. */
    public static function tolerance(?Company $company): float
    {
        return 0.5 * (10 ** -self::decimalsFor($company)) + 1e-9;
    }

    /** Représentation décimale à stocker (point comme séparateur). */
    public static function toStorageString(?Company $company, float $value): string
    {
        $decimals = self::decimalsFor($company);

        return number_format(self::roundForCompany($company, $value), $decimals, '.', '');
    }

    /** Représentation décimale lisible pour les champs de formulaire. */
    public static function toInputString(?Company $company, float $value): string
    {
        return self::toStorageString($company, $value);
    }
}
