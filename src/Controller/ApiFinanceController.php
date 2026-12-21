<?php

namespace App\Controller;

use App\Entity\BankStatementLine;
use App\Entity\Company;
use App\Entity\Payment;
use App\Service\AccessService;
use App\Service\ApiPresenter;
use App\Service\AuditService;
use App\Service\PaymentService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API v1 — règlements : modification, annulation, remboursement,
 * rapprochement bancaire, import de relevé CSV et appariement des lignes.
 */
#[Route('/api/v1')]
class ApiFinanceController extends BaseController
{
    use ApiConcern;

    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly PaymentService $payments,
        private readonly ApiPresenter $presenter,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    // ------------------------------------------------------------------
    // Règlements
    // ------------------------------------------------------------------

    #[Route('/payments/{id}', name: 'api_payments_update', methods: ['PATCH', 'PUT'], requirements: ['id' => '\d+'])]
    public function updatePayment(int $id, Request $request): JsonResponse
    {
        $this->requirePermission('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $payment = $this->findPayment($id, $company);
        $this->access->assertPaymentAccess($user, $payment);
        $payload = $this->payload($request);

        $data = [];
        if (array_key_exists('method', $payload)) {
            $data['method'] = (string) $payload['method'];
        }
        if (array_key_exists('date', $payload)) {
            $date = $this->cleanString($payload['date']);
            if ($date === null) {
                throw new \DomainException('La date du règlement est invalide (format AAAA-MM-JJ attendu).');
            }
            $this->assertDate($date, 'La date du règlement');
            $data['date'] = $date;
        }
        if (array_key_exists('amount', $payload)) {
            $this->number($payload['amount'], 'Le montant du règlement');
            $data['amount'] = trim(str_replace(',', '.', (string) $payload['amount']));
        }
        if (array_key_exists('reference', $payload)) {
            $data['reference'] = $payload['reference'] !== null ? (string) $payload['reference'] : null;
        }
        if (array_key_exists('notes', $payload)) {
            $data['notes'] = $payload['notes'] !== null ? (string) $payload['notes'] : null;
        }
        if (array_key_exists('bank_reference', $payload) || array_key_exists('bankReference', $payload)) {
            $value = $payload['bank_reference'] ?? $payload['bankReference'] ?? null;
            $data['bank_reference'] = $value !== null ? (string) $value : null;
        }
        if (array_key_exists('edit_reason', $payload) || array_key_exists('editReason', $payload)) {
            $data['edit_reason'] = $payload['edit_reason'] ?? $payload['editReason'];
        }

        $allocations = null;
        if (array_key_exists('allocations', $payload)) {
            $rawAllocations = $payload['allocations'];
            if ($rawAllocations === null) {
                $rawAllocations = [];
            }
            if (!is_array($rawAllocations)) {
                throw new \DomainException('Le champ allocations doit être un objet { document_id: montant } ou une liste.');
            }
            $allocations = [];
            foreach ($rawAllocations as $key => $entry) {
                if (is_array($entry)) {
                    $documentId = (int) ($entry['invoice_id'] ?? $entry['document_id'] ?? $entry['invoice'] ?? $entry['delivery_id'] ?? $entry['delivery'] ?? 0);
                    $amount = $entry['amount'] ?? 0;
                } else {
                    $documentId = (int) $key;
                    $amount = $entry;
                }
                if ($documentId <= 0 || !is_scalar($amount)) {
                    throw new \DomainException('Affectation invalide dans allocations.');
                }
                $allocations[$documentId] = (string) $amount;
            }
        }

        $payment = $this->payments->updatePayment($payment, $data, $user, $allocations);

        return new JsonResponse([
            'data' => $this->presenter->payment($payment),
            'message' => sprintf('Règlement %s mis à jour.', $payment->number),
        ]);
    }

    #[Route('/payments/{id}/cancel', name: 'api_payment_cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function cancelPayment(int $id, Request $request): JsonResponse
    {
        $this->requirePermission('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $payment = $this->findPayment($id, $company);
        $this->access->assertPaymentAccess($user, $payment);
        $payload = $this->payload($request);
        $reason = trim((string) ($payload['reason'] ?? ''));
        $payment = $this->payments->cancelPayment($payment, $user, $reason);

        return new JsonResponse([
            'data' => $this->presenter->payment($payment),
            'message' => sprintf('Règlement %s annulé.', $payment->number),
        ]);
    }

    #[Route('/payments/{id}/refund', name: 'api_payment_refund', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function refundPayment(int $id, Request $request): JsonResponse
    {
        $this->requirePermission('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $payment = $this->findPayment($id, $company);
        $this->access->assertPaymentAccess($user, $payment);
        $payload = $this->payload($request);
        $amount = $this->number($payload['amount'] ?? null, 'Le montant à rembourser');
        $reason = trim((string) ($payload['reason'] ?? ''));
        $payment = $this->payments->refundPayment($payment, $user, $amount, $reason);

        return new JsonResponse([
            'data' => $this->presenter->payment($payment),
            'message' => sprintf('Remboursement enregistré sur le règlement %s.', $payment->number),
        ]);
    }

    #[Route('/payments/{id}/reconcile', name: 'api_payment_reconcile', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reconcilePayment(int $id, Request $request): JsonResponse
    {
        $this->requirePermission('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $payment = $this->findPayment($id, $company);
        $this->access->assertPaymentAccess($user, $payment);
        $payload = $this->payload($request);
        $reconciled = array_key_exists('reconciled', $payload) ? $this->boolValue($payload['reconciled'], true) : true;
        $bankReference = null;
        if (array_key_exists('bank_reference', $payload) || array_key_exists('bankReference', $payload)) {
            $rawRef = $payload['bank_reference'] ?? $payload['bankReference'] ?? null;
            $bankReference = $rawRef !== null ? (string) $rawRef : '';
        }
        $payment = $this->payments->reconcilePayment($payment, $user, $reconciled, $bankReference);

        return new JsonResponse([
            'data' => $this->presenter->payment($payment),
            'message' => sprintf('Règlement %s %s.', $payment->number, $reconciled ? 'rapproché' : 'dé-rapproché'),
        ]);
    }

    // ------------------------------------------------------------------
    // Relevé bancaire
    // ------------------------------------------------------------------

    #[Route('/bank/lines', name: 'api_bank_lines', methods: ['GET'])]
    public function bankLines(Request $request): JsonResponse
    {
        $this->requirePermission('finance.view');
        $company = $this->company();
        [$page, $perPage] = $this->pageParams($request, 50);
        $qb = $this->em->createQueryBuilder()->from(BankStatementLine::class, 'l')
            ->leftJoin('l.matchedPayment', 'p')
            ->andWhere('l.company = :company')->setParameter('company', $company);
        $q = trim((string) $request->query->get('q', ''));
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(l.label) LIKE :q OR LOWER(COALESCE(l.reference, \'\')) LIKE :q')->setParameter('q', $term);
        }
        $matchedParam = trim((string) $request->query->get('matched', ''));
        if ($matchedParam !== '') {
            if ($this->boolValue($matchedParam, false)) {
                $qb->andWhere('l.matchedPayment IS NOT NULL');
            } else {
                $qb->andWhere('l.matchedPayment IS NULL');
            }
        }
        foreach (['date_from' => '>=', 'date_to' => '<='] as $param => $op) {
            $value = trim((string) $request->query->get($param, ''));
            if ($value !== '') {
                $this->assertDate($value, $param);
                $qb->andWhere('l.date '.$op.' :'.$param)->setParameter($param, new \DateTimeImmutable($value));
            }
        }
        $total = (int) (clone $qb)->select('COUNT(l.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $lines = $qb->select('l', 'p', 'i')->leftJoin('l.importedBy', 'i')
            ->orderBy('l.date', 'DESC')->addOrderBy('l.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

        return new JsonResponse([
            'data' => array_map(fn (BankStatementLine $l) => $this->presenter->bankLine($l), $lines),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'pages' => $pages],
        ]);
    }

    #[Route('/bank/import', name: 'api_bank_import', methods: ['POST'])]
    public function importBank(Request $request): JsonResponse
    {
        $this->requirePermission('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $raw = (string) $request->getContent();
        $contentType = strtolower((string) $request->headers->get('Content-Type', ''));
        $csv = '';
        if (str_contains($contentType, 'text/csv') || str_contains($contentType, 'text/plain')) {
            $csv = $raw;
        } else {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $csv = (string) ($decoded['csv'] ?? $decoded['content'] ?? '');
            } else {
                $csv = $raw;
            }
        }
        if (trim($csv) === '') {
            throw new \DomainException('Le contenu CSV du relevé bancaire est vide.');
        }
        $result = $this->payments->importBankStatement($company, $user, $csv);

        return new JsonResponse([
            'data' => [
                'imported' => $result['imported'],
                'matched' => $result['matched'],
                'skipped' => $result['skipped'],
                'lines' => array_map(fn (BankStatementLine $l) => $this->presenter->bankLine($l), $result['lines']),
            ],
        ], 201);
    }

    #[Route('/bank/lines/{id}/match', name: 'api_bank_match', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function matchLine(int $id, Request $request): JsonResponse
    {
        $this->requirePermission('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $line = $this->findBankLine($id, $company);
        $payload = $this->payload($request);
        $paymentId = $this->optionalId($payload['payment_id'] ?? $payload['paymentId'] ?? null);
        $payment = null;
        if ($paymentId !== null) {
            $payment = $this->findPayment($paymentId, $company);
            $this->access->assertPaymentAccess($user, $payment);
        }
        $this->payments->matchStatementLine($line, $payment, $user);
        $line = $this->findBankLine($id, $company);

        return new JsonResponse([
            'data' => $this->presenter->bankLine($line),
            'message' => $payment ? sprintf('Ligne rapprochée du règlement %s.', $payment->number) : 'Ligne dé-rapprochée.',
        ]);
    }

    #[Route('/bank/lines/{id}/match', name: 'api_bank_unmatch', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function unmatchLine(int $id): JsonResponse
    {
        $this->requirePermission('finance.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $line = $this->findBankLine($id, $company);
        $this->payments->matchStatementLine($line, null, $user);
        $line = $this->findBankLine($id, $company);

        return new JsonResponse([
            'data' => $this->presenter->bankLine($line),
            'message' => 'Ligne dé-rapprochée.',
        ]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function findPayment(int $id, Company $company): Payment
    {
        $payment = $this->em->getRepository(Payment::class)->find($id);
        if (!$payment || $payment->company?->id !== $company->id) {
            throw new NotFoundHttpException('Règlement introuvable.');
        }

        return $payment;
    }

    private function findBankLine(int $id, Company $company): BankStatementLine
    {
        $line = $this->em->getRepository(BankStatementLine::class)->find($id);
        if (!$line || $line->company?->id !== $company->id) {
            throw new NotFoundHttpException('Ligne de relevé introuvable.');
        }

        return $line;
    }

    private function optionalId(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }
        if (!is_numeric($value) || (int) $value <= 0) {
            throw new \DomainException('Identifiant invalide.');
        }

        return (int) $value;
    }

    private function assertDate(string $value, string $label): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date instanceof \DateTimeImmutable || $date->format('Y-m-d') !== $value) {
            throw new \DomainException($label.' invalide (format AAAA-MM-JJ attendu).');
        }
    }

    /** @return array{0: int, 1: int} */
    private function pageParams(Request $request, int $defaultPerPage): array
    {
        $page = max(1, $request->query->getInt('page', 1));
        $perPage = $request->query->getInt('per_page', $defaultPerPage);
        $perPage = min(200, max(1, $perPage));

        return [$page, $perPage];
    }
}
