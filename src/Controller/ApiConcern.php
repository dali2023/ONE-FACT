<?php

namespace App\Controller;

use App\Entity\Company;
use App\Entity\IdempotencyKey;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Utilitaires communs aux contrôleurs REST /api/v1 : lecture du corps JSON,
 * contrôle de permissions, idempotence (Idempotency-Key) et conversions.
 */
trait ApiConcern
{
    /** @return array<string, mixed> */
    protected function payload(Request $request): array
    {
        $content = trim((string) $request->getContent());
        if ($content !== '') {
            $decoded = json_decode($content, true);
            if (!is_array($decoded)) {
                throw new BadRequestHttpException('Corps de requête JSON invalide.');
            }

            return $decoded;
        }

        return $request->request->all();
    }

    protected function requirePermission(string $permission): void
    {
        if (!$this->permissions->can($this->currentUser(), $permission)) {
            throw new AccessDeniedHttpException('Permission '.$permission.' requise.');
        }
    }

    /** @param list<string> $permissions */
    protected function requireAnyPermission(array $permissions): void
    {
        $user = $this->currentUser();
        foreach ($permissions as $permission) {
            if ($this->permissions->can($user, $permission)) {
                return;
            }
        }

        throw new AccessDeniedHttpException('Permission requise : '.implode(' ou ', $permissions).'.');
    }

    protected function idempotencyKey(Request $request): ?string
    {
        $key = trim((string) $request->headers->get('Idempotency-Key', ''));
        if ($key === '') {
            return null;
        }
        if (mb_strlen($key) > 100) {
            throw new \DomainException('La clé d’idempotence ne doit pas dépasser 100 caractères.');
        }

        return $key;
    }

    protected function replayIdempotent(Request $request, Company $company): ?JsonResponse
    {
        $key = $this->idempotencyKey($request);
        if ($key === null) {
            return null;
        }
        $existing = $this->em->getRepository(IdempotencyKey::class)->findOneBy(['idemKey' => $key]);
        if (!$existing) {
            return null;
        }
        if ($existing->company?->id !== $company->id) {
            return new JsonResponse(['error' => 'idempotency_conflict', 'message' => 'Clé d’idempotence déjà utilisée.'], 409);
        }

        return new JsonResponse($existing->responseBody, $existing->responseCode, ['Idempotent-Replayed' => 'true']);
    }

    /** @param array<string, mixed> $body */
    protected function rememberIdempotent(Request $request, Company $company, int $code, array $body): void
    {
        $key = $this->idempotencyKey($request);
        if ($key === null) {
            return;
        }
        if ($this->em->getRepository(IdempotencyKey::class)->findOneBy(['idemKey' => $key])) {
            return;
        }
        $record = new IdempotencyKey();
        $record->company = $company;
        $record->user = $this->currentUser();
        $record->idemKey = $key;
        $record->responseCode = $code;
        $record->responseBody = $body;
        $this->em->persist($record);
        $this->em->flush();
    }

    protected function number(mixed $value, string $label): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $str = trim(str_replace(',', '.', (string) $value));
        if ($str === '' || !is_numeric($str)) {
            throw new \DomainException($label.' doit être un nombre.');
        }

        return (float) $str;
    }

    protected function optionalNumber(mixed $value, string $label): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->number($value, $label);
    }

    protected function parseDateValue(mixed $value, string $label): ?\DateTimeImmutable
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if (!$date instanceof \DateTimeImmutable || $date->format('Y-m-d') !== $raw) {
            throw new \DomainException($label.' invalide (format AAAA-MM-JJ attendu).');
        }

        return $date;
    }

    protected function boolValue(mixed $value, bool $default = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        if (is_string($value)) {
            $normalized = mb_strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on', 'oui'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off', 'non', ''], true)) {
                return false;
            }
        }

        return $default;
    }

    protected function cleanString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = trim((string) $value);

        return $clean === '' ? null : $clean;
    }

    /** @return array<string, string>|null */
    protected function parseAttributes(mixed $raw): ?array
    {
        if (is_array($raw)) {
            $result = [];
            foreach ($raw as $key => $value) {
                if (is_string($key)) {
                    $result[trim($key)] = trim((string) $value);
                } else {
                    $result[] = trim((string) $value);
                }
            }
            $result = array_filter($result, fn ($v) => $v !== '');

            return $result ?: null;
        }
        $raw = trim((string) ($raw ?? ''));
        if ($raw === '') {
            return null;
        }
        $result = [];
        foreach (preg_split('/[\r\n,;]+/', $raw) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^([^:=]+)[:=](.+)$/u', $part, $m)) {
                $result[trim($m[1])] = trim($m[2]);
            } else {
                $result[] = $part;
            }
        }

        return $result ?: null;
    }
}
