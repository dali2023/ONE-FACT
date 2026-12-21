<?php

namespace App\Controller;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\DocumentLine;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\ApiPresenter;
use App\Service\AuditService;
use App\Service\DocumentService;
use App\Service\InvoiceService;
use App\Service\PdfService;
use App\Service\PermissionService;
use App\Service\ReminderService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API v1 — cycle de vie des documents commerciaux et d'achat :
 * création, modification de brouillon, validation, confirmation, annulation,
 * transformation, facturation regroupée, envoi e-mail, relance et PDF.
 */
#[Route('/api/v1')]
class ApiDocumentActionsController extends BaseController
{
    use ApiConcern;

    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly DocumentService $documents,
        private readonly ReminderService $reminders,
        private readonly InvoiceService $invoices,
        private readonly PdfService $pdf,
        private readonly ApiPresenter $presenter,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    // ------------------------------------------------------------------
    // Création / modification / suppression de brouillons
    // ------------------------------------------------------------------

    #[Route('/documents', name: 'api_documents_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $payload = $this->payload($request);
        $type = trim((string) ($payload['type'] ?? ''));
        if (!in_array($type, ['quote', 'order', 'purchase_order'], true)) {
            throw new \DomainException('Type de document invalide : quote, order ou purchase_order attendu.');
        }
        $this->requirePermission($type === 'purchase_order' ? 'purchase.manage' : 'sales.manage');
        if ($replay = $this->replayIdempotent($request, $company)) {
            return $replay;
        }
        $thirdPartyId = (int) ($payload['third_party_id'] ?? $payload['thirdPartyId'] ?? 0);
        $thirdParty = $thirdPartyId > 0 ? $this->em->getRepository(ThirdParty::class)->find($thirdPartyId) : null;
        if (!$thirdParty || $thirdParty->company?->id !== $company->id) {
            throw new \DomainException('third_party_id invalide : tiers introuvable dans la société active.');
        }
        if (!$this->access->canAccessThirdParty($user, $thirdParty)) {
            throw new \DomainException('Ce tiers n’est pas dans votre périmètre.');
        }
        if ($type === 'purchase_order' && !$thirdParty->isSupplier()) {
            throw new \DomainException('Une commande fournisseur doit être adressée à un fournisseur.');
        }
        if (in_array($type, ['quote', 'order'], true) && !$thirdParty->isCustomer()) {
            throw new \DomainException('Un devis ou une commande client doit être adressé à un client ou prospect.');
        }

        $issueDate = $this->cleanString($payload['issue_date'] ?? $payload['issueDate'] ?? null);
        if ($issueDate !== null) {
            $this->assertDate($issueDate, 'La date du document');
        }
        $dueDate = $this->cleanString($payload['due_date'] ?? $payload['dueDate'] ?? null);
        if ($dueDate !== null) {
            $this->assertDate($dueDate, 'La date d’échéance');
        }
        $deliveryDate = $this->cleanString($payload['delivery_date'] ?? $payload['deliveryDate'] ?? null);
        if ($deliveryDate !== null) {
            $this->assertDate($deliveryDate, 'La date de livraison prévue');
        }
        $paymentTerms = $this->parseTerms($payload['payment_terms'] ?? $payload['paymentTerms'] ?? null);
        $warehouseId = $this->optionalId($payload['warehouse_id'] ?? $payload['warehouseId'] ?? null);
        if ($warehouseId !== null) {
            $this->findWarehouse($company, $warehouseId);
        }
        $ownerId = $this->optionalId($payload['owner_id'] ?? $payload['ownerId'] ?? null);
        if ($ownerId !== null) {
            $this->findCompanyUser($company, $ownerId);
        }
        $rawItems = $payload['items'] ?? $payload['lines'] ?? [];
        if (!is_array($rawItems)) {
            throw new \DomainException('Le champ items doit être une liste de lignes.');
        }
        $items = $this->normalizeItems(array_values($rawItems), $company);

        $doc = $this->documents->createDocument($company, $type, $thirdParty, $user, [
            'issue_date' => $issueDate,
            'due_date' => $dueDate,
            'delivery_date' => $deliveryDate,
            'reference' => $this->cleanString($payload['reference'] ?? null),
            'notes' => $this->cleanString($payload['notes'] ?? null),
            'payment_terms' => $paymentTerms,
            'warehouse_id' => $warehouseId,
            'owner_id' => $ownerId,
            'items' => $items,
        ]);

        $body = ['data' => $this->presenter->document($doc, true, false)];
        $this->rememberIdempotent($request, $company, 201, $body);

        return new JsonResponse($body, 201, ['Location' => '/api/v1/documents/'.$doc->id]);
    }

    #[Route('/documents/{id}', name: 'api_documents_update', methods: ['PATCH', 'PUT'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->findDocument($id, $company);
        $this->requirePermission($this->managePermission($doc->type));
        $this->access->assertDocumentAccess($user, $doc);
        if (!$doc->isDraft()) {
            throw new \DomainException('Seul un brouillon peut être modifié.');
        }
        $payload = $this->payload($request);

        $data = [
            'third_party_id' => $doc->thirdParty?->id,
            'owner_id' => $doc->owner?->id,
            'warehouse_id' => $doc->warehouse?->id,
            'issue_date' => $doc->issueDate->format('Y-m-d'),
            'due_date' => $doc->dueDate?->format('Y-m-d') ?? '',
            'delivery_date' => $doc->deliveryDate?->format('Y-m-d') ?? '',
            'reference' => $doc->reference ?? '',
            'notes' => $doc->notes ?? '',
            'payment_terms' => $doc->paymentTerms,
            'items' => $this->itemsFromDocument($doc),
        ];

        $map = [
            'third_party_id' => ['third_party_id', 'thirdPartyId'],
            'owner_id' => ['owner_id', 'ownerId'],
            'warehouse_id' => ['warehouse_id', 'warehouseId'],
            'issue_date' => ['issue_date', 'issueDate'],
            'due_date' => ['due_date', 'dueDate'],
            'delivery_date' => ['delivery_date', 'deliveryDate'],
            'reference' => ['reference'],
            'notes' => ['notes'],
            'payment_terms' => ['payment_terms', 'paymentTerms'],
        ];
        $posted = [];
        foreach ($map as $field => $keys) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $payload)) {
                    $data[$field] = $payload[$key];
                    $posted[$field] = true;
                    break;
                }
            }
        }

        // Tiers : contrôle d'appartenance, de périmètre et de type.
        $thirdPartyId = $this->optionalId($data['third_party_id']);
        if ($thirdPartyId === null) {
            throw new \DomainException('third_party_id est obligatoire.');
        }
        $thirdParty = $this->em->getRepository(ThirdParty::class)->find($thirdPartyId);
        if (!$thirdParty || $thirdParty->company?->id !== $company->id) {
            throw new \DomainException('third_party_id invalide : tiers introuvable.');
        }
        if (!$this->access->canAccessThirdParty($user, $thirdParty)) {
            throw new \DomainException('Ce tiers n’est pas dans votre périmètre.');
        }
        if ($doc->type === 'purchase_order' && !$thirdParty->isSupplier()) {
            throw new \DomainException('Une commande fournisseur doit être adressée à un fournisseur.');
        }
        if (in_array($doc->type, ['quote', 'order'], true) && !$thirdParty->isCustomer()) {
            throw new \DomainException('Un devis ou une commande client doit être adressé à un client ou prospect.');
        }
        $data['third_party_id'] = $thirdParty->id;

        $data['issue_date'] = trim((string) ($data['issue_date'] ?? ''));
        if ($data['issue_date'] === '') {
            $data['issue_date'] = $doc->issueDate->format('Y-m-d');
        }
        $this->assertDate($data['issue_date'], 'La date du document');
        foreach (['due_date' => 'La date d’échéance', 'delivery_date' => 'La date de livraison prévue'] as $field => $label) {
            $value = trim((string) ($data[$field] ?? ''));
            if ($value !== '') {
                $this->assertDate($value, $label);
            }
            $data[$field] = $value;
        }
        $data['payment_terms'] = $this->parseTerms($data['payment_terms'] ?? null);
        $data['reference'] = $this->cleanString($data['reference'] ?? null) ?? '';
        $data['notes'] = $this->cleanString($data['notes'] ?? null) ?? '';

        $ownerId = $this->optionalId($data['owner_id'] ?? null);
        if ($ownerId !== null) {
            $this->findCompanyUser($company, $ownerId);
        }
        $data['owner_id'] = $ownerId;
        $warehouseId = $this->optionalId($data['warehouse_id'] ?? null);
        if ($warehouseId !== null) {
            $this->findWarehouse($company, $warehouseId);
        }
        $data['warehouse_id'] = $warehouseId;

        $editableLines = $doc->parent === null;
        $hasItems = array_key_exists('items', $payload) || array_key_exists('lines', $payload);
        if ($editableLines && $hasItems) {
            $rawItems = $payload['items'] ?? $payload['lines'];
            if (!is_array($rawItems)) {
                throw new \DomainException('Le champ items doit être une liste de lignes.');
            }
            $data['items'] = $this->normalizeItems(array_values($rawItems), $company);
        }

        $this->documents->saveDraft($doc, $data, $data['items'], $user);

        return new JsonResponse(['data' => $this->presenter->document($doc, true, false)]);
    }

    #[Route('/documents/{id}', name: 'api_documents_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->findDocument($id, $company);
        $this->requirePermission($this->managePermission($doc->type));
        $this->access->assertDocumentAccess($user, $doc);
        if (!$doc->isDraft()) {
            throw new \DomainException('Seul un brouillon peut être supprimé.');
        }
        if ($this->documents->hasActiveChildren($doc)) {
            throw new \DomainException('Ce brouillon possède des documents liés actifs : annulez-les ou supprimez-les d’abord.');
        }
        $reason = $this->cleanString($this->payload($request)['reason'] ?? null);
        $number = $doc->number;
        $this->documents->cancelDocument($doc, $user, $reason ?? 'Suppression du brouillon via l’API');
        if ($reason !== null) {
            $body = ['data' => $this->presenter->document($doc, false, false)];
            $this->rememberIdempotent($request, $company, 200, $body);

            return new JsonResponse($body);
        }

        $this->em->remove($doc);
        $this->em->flush();
        $this->audit->log('delete', 'document', $id, sprintf('Suppression du brouillon %s (API)', $number), [], $user, $company);

        return new JsonResponse(null, 204);
    }

    // ------------------------------------------------------------------
    // Facturation regroupée
    // ------------------------------------------------------------------

    #[Route('/documents/consolidated-invoice', name: 'api_documents_consolidated_invoice', methods: ['POST'])]
    public function consolidatedInvoice(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $this->requirePermission('sales.validate');
        if ($replay = $this->replayIdempotent($request, $company)) {
            return $replay;
        }
        $payload = $this->payload($request);
        $thirdPartyId = (int) ($payload['third_party_id'] ?? $payload['thirdPartyId'] ?? 0);
        $thirdParty = $thirdPartyId > 0 ? $this->em->getRepository(ThirdParty::class)->find($thirdPartyId) : null;
        if (!$thirdParty || $thirdParty->company?->id !== $company->id) {
            throw new \DomainException('third_party_id invalide : client introuvable.');
        }
        if (!$thirdParty->isCustomer()) {
            throw new \DomainException('Une facture client doit être adressée à un client ou prospect.');
        }
        $deliveryIds = $payload['delivery_ids'] ?? $payload['deliveries'] ?? [];
        $creditIds = $payload['credit_note_ids'] ?? $payload['credit_notes'] ?? [];
        if (!is_array($deliveryIds) || $deliveryIds === []) {
            throw new \DomainException('delivery_ids est obligatoire : sélectionnez au moins un bon de livraison validé à facturer.');
        }
        if (!is_array($creditIds)) {
            throw new \DomainException('credit_note_ids doit être une liste d’identifiants d’avoirs.');
        }
        $deliveryIds = array_values(array_unique(array_filter(array_map('intval', $deliveryIds), fn (int $v) => $v > 0)));
        $creditIds = array_values(array_unique(array_filter(array_map('intval', $creditIds), fn (int $v) => $v > 0)));
        foreach ($deliveryIds as $deliveryId) {
            $delivery = $this->findDocument($deliveryId, $company);
            if ($delivery->type !== 'delivery') {
                throw new \DomainException('Bon de livraison sélectionné invalide.');
            }
            $this->access->assertDocumentAccess($user, $delivery);
        }
        foreach ($creditIds as $creditId) {
            $credit = $this->findDocument($creditId, $company);
            if ($credit->type !== 'credit_note') {
                throw new \DomainException('Avoir sélectionné invalide.');
            }
            $this->access->assertDocumentAccess($user, $credit);
        }

        $invoice = $this->documents->createConsolidatedInvoice(
            $company,
            $thirdParty,
            $user,
            $deliveryIds,
            $creditIds,
            ['notes' => $this->cleanString($payload['notes'] ?? null)]
        );

        $body = ['data' => $this->presenter->document($invoice, true, false)];
        $this->rememberIdempotent($request, $company, 201, $body);

        return new JsonResponse($body, 201, ['Location' => '/api/v1/documents/'.$invoice->id]);
    }

    // ------------------------------------------------------------------
    // Cycle de vie
    // ------------------------------------------------------------------

    #[Route('/documents/{id}/validate', name: 'api_document_validate', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function validateDocument(int $id, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->findDocument($id, $company);
        $this->access->assertDocumentAccess($user, $doc);
        $payload = $this->payload($request);
        switch ($doc->type) {
            case 'delivery':
                $this->requirePermission('stock.manage');
                $this->documents->validateDelivery($doc, $user);
                $message = sprintf('Le bon de livraison %s est validé : le stock est sorti.', $doc->number);
                break;
            case 'invoice':
                $this->requirePermission('sales.validate');
                $this->documents->validateInvoice($doc, $user);
                $message = sprintf('La facture %s est validée et transmise à l’encaissement.', $doc->number);
                break;
            case 'credit_note':
                $this->requirePermission('sales.validate');
                $restock = array_key_exists('restock', $payload) ? $this->boolValue($payload['restock'], true) : true;
                $this->documents->validateCreditNote($doc, $user, $restock);
                $message = sprintf('L’avoir %s est validé%s.', $doc->number, $restock ? ' et les articles sont remis en stock' : '');
                break;
            case 'receipt':
                $this->requireAnyPermission(['stock.manage', 'purchase.validate']);
                $this->documents->validateReceipt($doc, $user);
                $message = sprintf('Le bon de réception %s est validé : les articles sont entrés en stock.', $doc->number);
                break;
            default:
                throw new \DomainException('Ce type de document ne se valide pas via cet endpoint (utilisez /confirm pour une commande).');
        }

        return new JsonResponse(['data' => $this->presenter->document($doc, true, true), 'message' => $message]);
    }

    #[Route('/documents/{id}/confirm', name: 'api_document_confirm', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function confirmDocument(int $id, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->findDocument($id, $company);
        $this->access->assertDocumentAccess($user, $doc);
        $payload = $this->payload($request);
        $warnings = [];
        if ($doc->type === 'order') {
            $this->requirePermission('sales.validate');
            $data = $this->payload($request);
            $override = $this->cleanString($data['override_reason'] ?? $data['overrideReason'] ?? null);
            $warnings = $this->documents->confirmOrder($doc, $user, $override);
            $message = sprintf('La commande %s est confirmée et le stock a été réservé.', $doc->number);
        } elseif ($doc->type === 'purchase_order') {
            $this->requirePermission('purchase.validate');
            $this->documents->confirmPurchaseOrder($doc, $user);
            $message = sprintf('La commande fournisseur %s est confirmée.', $doc->number);
        } else {
            throw new \DomainException('Seules les commandes client et fournisseur peuvent être confirmées.');
        }

        return new JsonResponse([
            'data' => $this->presenter->document($doc, true, true),
            'warnings' => $warnings,
            'message' => $message,
        ]);
    }

    #[Route('/documents/{id}/cancel', name: 'api_document_cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function cancelDocument(int $id, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->findDocument($id, $company);
        $this->access->assertDocumentAccess($user, $doc);
        if ($this->isPurchaseType($doc->type)) {
            $this->requireAnyPermission(['purchase.manage', 'sales.cancel']);
        } else {
            $this->requirePermission('sales.cancel');
        }
        $payload = $this->payload($request);
        $reason = trim((string) ($payload['reason'] ?? ''));
        $this->documents->cancelDocument($doc, $user, $reason);

        return new JsonResponse([
            'data' => $this->presenter->document($doc, true, false),
            'message' => sprintf('%s %s a été annulé(e).', $doc->getTypeLabel(), $doc->number),
        ]);
    }

    #[Route('/documents/{id}/transform', name: 'api_document_transform', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function transformDocument(int $id, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->findDocument($id, $company);
        $this->access->assertDocumentAccess($user, $doc);
        $targetType = $this->documents->getTargetType($doc);
        if (!$targetType) {
            throw new \DomainException('Aucune transformation possible pour ce document.');
        }
        match ($targetType) {
            'order', 'delivery' => $this->requirePermission('sales.manage'),
            'invoice', 'credit_note' => $this->requirePermission('sales.validate'),
            'receipt' => $this->requireAnyPermission(['purchase.manage', 'stock.manage']),
            default => throw new \DomainException('Transformation non autorisée.'),
        };
        if (!$this->documents->canTransform($doc)) {
            throw new \DomainException($this->documents->getTransformHint($doc));
        }
        if ($replay = $this->replayIdempotent($request, $company)) {
            return $replay;
        }
        $payload = $this->payload($request);
        $quantities = [];
        $mode = strtolower(trim((string) ($payload['mode'] ?? '')));
        $rawQuantities = $payload['quantities'] ?? null;
        if ($mode !== 'all' && is_array($rawQuantities) && $rawQuantities !== []) {
            foreach ($rawQuantities as $lineId => $raw) {
                if (!is_scalar($raw)) {
                    throw new \DomainException('Quantité invalide sur une ligne.');
                }
                $raw = trim((string) $raw);
                if ($raw === '') {
                    continue;
                }
                if (!is_numeric(str_replace(',', '.', $raw))) {
                    throw new \DomainException('Quantité invalide sur une ligne.');
                }
                $quantities[(string) (int) $lineId] = str_replace(',', '.', $raw);
            }
            if ($quantities === []) {
                throw new \DomainException('Sélectionnez au moins une ligne et indiquez une quantité à transformer.');
            }
        }
        $options = [];
        foreach (['delivery_date', 'due_date'] as $field) {
            $value = $this->cleanString($payload[$field] ?? null);
            if ($value !== null) {
                $this->assertDate($value, $field === 'delivery_date' ? 'La date de livraison prévue' : 'La date d’échéance');
                $options[$field] = $value;
            }
        }

        $child = $this->documents->createFromSource($doc, $user, $quantities, $options);
        $body = ['data' => $this->presenter->document($child, true, false)];
        $this->rememberIdempotent($request, $company, 201, $body);

        return new JsonResponse($body, 201, ['Location' => '/api/v1/documents/'.$child->id]);
    }

    #[Route('/documents/{id}/accept', name: 'api_document_accept', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function acceptQuote(int $id): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->findDocument($id, $company);
        $this->requireAnyPermission(['sales.manage', 'sales.validate']);
        $this->access->assertDocumentAccess($user, $doc);
        if ($doc->type !== 'quote') {
            throw new \DomainException('Seul un devis peut être accepté.');
        }
        $this->documents->acceptQuote($doc, $user);

        return new JsonResponse([
            'data' => $this->presenter->document($doc, true, false),
            'message' => sprintf('Le devis %s est accepté.', $doc->number),
        ]);
    }

    #[Route('/documents/{id}/refuse', name: 'api_document_refuse', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function refuseQuote(int $id): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->findDocument($id, $company);
        $this->requirePermission('sales.manage');
        $this->access->assertDocumentAccess($user, $doc);
        if ($doc->type !== 'quote') {
            throw new \DomainException('Seul un devis peut être refusé.');
        }
        $this->documents->refuseQuote($doc, $user);

        return new JsonResponse([
            'data' => $this->presenter->document($doc, true, false),
            'message' => sprintf('Le devis %s est marqué comme refusé.', $doc->number),
        ]);
    }

    // ------------------------------------------------------------------
    // E-mails, relances et PDF
    // ------------------------------------------------------------------

    #[Route('/documents/{id}/send', name: 'api_document_send', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function sendDocument(int $id, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->findDocument($id, $company);
        $this->access->assertDocumentAccess($user, $doc);
        $payload = $this->payload($request);
        $message = $this->cleanString($payload['message'] ?? null);

        if ($doc->type === 'invoice') {
            $this->requirePermission('finance.manage');
            $log = $this->reminders->sendInvoice($company, $doc, $user, $message);

            return new JsonResponse([
                'data' => $this->presenter->document($doc, false, false),
                'email' => $this->presenter->emailLog($log),
            ]);
        }
        if ($doc->type === 'quote') {
            $this->requirePermission('sales.manage');
            $this->documents->markQuoteSent($doc, $user);

            return new JsonResponse([
                'data' => $this->presenter->document($doc, true, false),
                'message' => sprintf('Le devis %s est marqué comme envoyé.', $doc->number),
            ]);
        }

        throw new \DomainException('Seule une facture ou un devis peut être envoyé via cet endpoint.');
    }

    #[Route('/documents/{id}/reminder', name: 'api_document_reminder', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function remindInvoice(int $id, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->findDocument($id, $company);
        $this->requirePermission('finance.manage');
        $this->access->assertDocumentAccess($user, $doc);
        if ($doc->type !== 'invoice') {
            throw new \DomainException('Seule une facture peut faire l’objet d’une relance.');
        }
        $payload = $this->payload($request);
        $message = $this->cleanString($payload['message'] ?? null);
        $log = $this->reminders->sendReminder($company, $doc, $user, $message);

        return new JsonResponse([
            'data' => $this->presenter->document($doc, true, false),
            'email' => $this->presenter->emailLog($log),
        ]);
    }

    #[Route('/documents/{id}/pdf', name: 'api_document_pdf', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function pdf(int $id, Request $request): Response
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->findDocument($id, $company);
        $this->requirePermission($this->viewPermission($doc->type));
        $this->access->assertDocumentAccess($user, $doc);

        $settlement = $doc->type === 'invoice' ? $this->invoices->getSettlement($doc) : null;
        $context = [];
        if ($doc->type === 'invoice') {
            $deliveries = [];
            foreach ($doc->lines as $line) {
                $sourceDocument = $line->sourceLine?->document;
                if ($sourceDocument && $sourceDocument->type === 'delivery') {
                    $deliveries[$sourceDocument->id] = $sourceDocument;
                }
            }
            $context['sourceDeliveries'] = array_values($deliveries);
            $context['imputedCredits'] = $this->em->getRepository(CommercialDocument::class)->findBy(
                ['imputedInvoice' => $doc, 'type' => 'credit_note'],
                ['issueDate' => 'ASC', 'id' => 'ASC']
            );
        }
        $content = $this->pdf->renderDocument($doc, $settlement, $context);
        $this->audit->log('export', 'document', $doc->id, sprintf('PDF généré pour %s %s (API)', $doc->getTypeLabel(), $doc->number), [
            'number' => $doc->number,
            'format' => 'pdf',
        ], $user, $company);

        $filename = preg_replace('/[^A-Za-z0-9\-_]/', '_', $doc->number).'.pdf';
        $disposition = $request->query->getBoolean('download') ? 'attachment' : 'inline';

        return new Response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('%s; filename="%s"', $disposition, $filename),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function findDocument(int $id, Company $company): CommercialDocument
    {
        $doc = $this->em->getRepository(CommercialDocument::class)->find($id);
        if (!$doc || $doc->company?->id !== $company->id) {
            throw new NotFoundHttpException('Document introuvable.');
        }

        return $doc;
    }

    private function isPurchaseType(string $type): bool
    {
        return in_array($type, ['purchase_order', 'receipt'], true);
    }

    private function viewPermission(string $type): string
    {
        return $this->isPurchaseType($type) ? 'purchase.view' : 'sales.view';
    }

    private function managePermission(string $type): string
    {
        return $this->isPurchaseType($type) ? 'purchase.manage' : 'sales.manage';
    }

    private function assertDate(string $value, string $label): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date instanceof \DateTimeImmutable || $date->format('Y-m-d') !== $value) {
            throw new \DomainException($label.' est invalide (format AAAA-MM-JJ attendu).');
        }
    }

    private function parseTerms(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            throw new \DomainException('Le délai de paiement doit être compris entre 0 et 365 jours.');
        }
        $terms = (int) $value;
        if ($terms < 0 || $terms > 365) {
            throw new \DomainException('Le délai de paiement doit être compris entre 0 et 365 jours.');
        }

        return $terms;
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

    private function findWarehouse(Company $company, int $id): Warehouse
    {
        $warehouse = $this->em->getRepository(Warehouse::class)->find($id);
        if (!$warehouse || $warehouse->company?->id !== $company->id) {
            throw new \DomainException('Dépôt invalide.');
        }

        return $warehouse;
    }

    private function findCompanyUser(Company $company, int $id): User
    {
        $target = $this->em->getRepository(User::class)->find($id);
        if (!$target || $target->company?->id !== $company->id || !$target->active) {
            throw new \DomainException('Responsable (owner_id) invalide ou hors société.');
        }

        return $target;
    }

    /**
     * @param list<mixed> $rawItems
     * @return list<array<string, mixed>>
     */
    private function normalizeItems(array $rawItems, Company $company): array
    {
        $items = [];
        foreach ($rawItems as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $label = 'Ligne '.($index + 1);
            $productId = !empty($row['product_id'] ?? $row['productId'] ?? null) ? (int) ($row['product_id'] ?? $row['productId']) : null;
            $variantId = !empty($row['variant_id'] ?? $row['variantId'] ?? null) ? (int) ($row['variant_id'] ?? $row['variantId']) : null;
            $designation = trim((string) ($row['designation'] ?? ''));
            $product = null;
            if ($productId !== null) {
                $product = $this->em->getRepository(Product::class)->find($productId);
                if (!$product || $product->company?->id !== $company->id) {
                    throw new \DomainException($label.' : article invalide.');
                }
            }
            if ($designation === '' && $productId === null) {
                continue;
            }
            $variant = null;
            if ($variantId !== null) {
                if (!$product) {
                    throw new \DomainException($label.' : sélectionnez d’abord un article pour la variante.');
                }
                $variant = $this->em->getRepository(ProductVariant::class)->find($variantId);
                if (!$variant || $variant->product?->id !== $product->id || !$variant->active) {
                    throw new \DomainException($label.' : variante invalide pour cet article.');
                }
            }
            if ($designation === '' && $product) {
                $designation = $product->name.($variant ? ' — '.$variant->getLabel() : '');
            }
            $qtyRaw = str_replace(',', '.', trim((string) ($row['quantity'] ?? '')));
            if ($qtyRaw === '' || !is_numeric($qtyRaw) || (float) $qtyRaw <= 0) {
                throw new \DomainException($label.' : la quantité doit être supérieure à zéro.');
            }
            $unitPriceRaw = null;
            if (array_key_exists('unit_price', $row) && $row['unit_price'] !== null && $row['unit_price'] !== '') {
                $unitPriceRaw = str_replace(',', '.', trim((string) $row['unit_price']));
                if (!is_numeric($unitPriceRaw) || (float) $unitPriceRaw < 0) {
                    throw new \DomainException($label.' : le prix unitaire doit être un nombre positif.');
                }
            }
            $discountRaw = '0';
            if (array_key_exists('discount_percent', $row) && $row['discount_percent'] !== null && $row['discount_percent'] !== '') {
                $discountRaw = str_replace(',', '.', trim((string) $row['discount_percent']));
            }
            if (!is_numeric($discountRaw) || (float) $discountRaw < 0 || (float) $discountRaw > 100) {
                throw new \DomainException($label.' : la remise doit être comprise entre 0 et 100 %.');
            }
            $taxRaw = null;
            if (array_key_exists('tax_rate', $row) && $row['tax_rate'] !== null && $row['tax_rate'] !== '') {
                $taxRaw = str_replace(',', '.', trim((string) $row['tax_rate']));
                if (!is_numeric($taxRaw) || (float) $taxRaw < 0 || (float) $taxRaw > 100) {
                    throw new \DomainException($label.' : le taux de TVA doit être compris entre 0 et 100 %.');
                }
            }
            $expiry = $this->cleanString($row['expiry_date'] ?? null);
            if ($expiry !== null) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $expiry);
                if (!$date instanceof \DateTimeImmutable || $date->format('Y-m-d') !== $expiry) {
                    throw new \DomainException($label.' : date de péremption invalide.');
                }
            }
            $items[] = [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'source_line_id' => !empty($row['source_line_id']) ? (int) $row['source_line_id'] : null,
                'designation' => $designation,
                'description' => trim((string) ($row['description'] ?? ($product?->description ?? ''))),
                'quantity' => (string) (float) $qtyRaw,
                'unit' => trim((string) ($row['unit'] ?? ($product?->unit ?? 'u'))) ?: 'u',
                'unit_price' => $unitPriceRaw,
                'discount_percent' => (string) (float) $discountRaw,
                'tax_rate' => $taxRaw,
                'lot_number' => $this->cleanString($row['lot_number'] ?? null) ?? '',
                'expiry_date' => $expiry ?? '',
            ];
        }
        if ($items === []) {
            throw new \DomainException('Ajoutez au moins une ligne au document.');
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private function itemsFromDocument(CommercialDocument $doc): array
    {
        $items = [];
        /** @var DocumentLine $line */
        foreach ($doc->lines as $line) {
            $items[] = [
                'product_id' => $line->product?->id,
                'variant_id' => $line->variant?->id,
                'source_line_id' => $line->sourceLine?->id,
                'designation' => $line->designation,
                'description' => $line->description ?? '',
                'quantity' => (string) (float) $line->quantity,
                'unit' => $line->unit,
                'unit_price' => (string) $line->unitPrice,
                'discount_percent' => (string) (float) $line->discountPercent,
                'tax_rate' => (string) (float) $line->taxRate,
                'lot_number' => $line->lotNumber ?? '',
                'expiry_date' => $line->expiryDate?->format('Y-m-d') ?? '',
            ];
        }

        return $items;
    }
}
