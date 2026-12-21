<?php

namespace App\Service;

/** Masque les données sensibles (secrets, jetons, IBAN, numéros de carte) avant écriture dans les journaux. */
class SensitiveDataMasker
{
    private const KEY_PATTERN = '/pass(word)?|pwd|secret|token|api[_-]?key|authorization|cvv|cvc|pin$|card|signature/i';
    private const IBAN_KEY = '/iban|account_number/i';

    /** @param array<mixed> $data @return array<mixed> */
    public function maskArray(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && is_scalar($v) && $v !== '' && $v !== null) {
                if (preg_match(self::KEY_PATTERN, $k)) {
                    $out[$k] = '***';
                    continue;
                }
                if (preg_match(self::IBAN_KEY, $k)) {
                    $out[$k] = $this->maskIban((string) $v);
                    continue;
                }
            }
            $out[$k] = is_array($v) ? $this->maskArray($v) : (is_string($v) ? $this->maskString($v) : $v);
        }

        return $out;
    }

    public function maskString(string $s): string
    {
        // Jetons d'API / porteurs
        $s = preg_replace('/\b(Bearer\s+)[A-Za-z0-9._\-]{8,}/i', '$1***', $s) ?? $s;
        $s = preg_replace('/\bof_(live|test)_[A-Za-z0-9]+/', 'of_$1_***', $s) ?? $s;
        // IBAN (2 lettres + 2 chiffres + 10 à 30 alphanumériques, espaces tolérés)
        $s = preg_replace_callback('/\b[A-Z]{2}\d{2}(?:\s?[A-Z0-9]{4}){2,7}(?:\s?[A-Z0-9]{1,4})?\b/', fn (array $m) => $this->maskIban($m[0]), $s) ?? $s;
        // Numéros de carte (13 à 19 chiffres, valides Luhn)
        $s = preg_replace_callback('/\b(?:\d[ -]?){13,19}\b/', function (array $m) {
            $digits = preg_replace('/\D/', '', $m[0]) ?? '';

            return $this->luhn($digits) ? str_repeat('*', max(0, strlen($digits) - 4)).substr($digits, -4) : $m[0];
        }, $s) ?? $s;

        return $s;
    }

    public function maskIban(string $iban): string
    {
        $c = preg_replace('/\s+/', '', $iban) ?? $iban;

        return strlen($c) <= 8 ? '***' : substr($c, 0, 4).str_repeat('*', strlen($c) - 8).substr($c, -4);
    }

    private function luhn(string $d): bool
    {
        if (strlen($d) < 13 || strlen($d) > 19) {
            return false;
        }
        $sum = 0;
        foreach (array_reverse(str_split($d)) as $i => $ch) {
            $n = (int) $ch;
            if ($i % 2 === 1) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
        }

        return $sum % 10 === 0;
    }
}
