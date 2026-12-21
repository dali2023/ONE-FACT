<?php

namespace App\Service;

use App\Entity\BankStatementLine;
use App\Entity\CommercialDocument;
use App\Entity\DocumentLine;
use App\Entity\EmailLog;
use App\Entity\Payment;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockLevel;
use App\Entity\StockLot;
use App\Entity\StockMovement;
use App\Entity\ThirdParty;
use App\Entity\Warehouse;
use App\Entity\WebhookDelivery;
use App\Entity\WebhookEndpoint;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Construit les représentations JSON stables de l'API v1 (partagées entre
 * tous les contrôleurs API et le catalogue).
 */
class ApiPresenter
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PriceResolver $priceResolver,
        private readonly InvoiceService $invoices,
        private readonly DocumentService $documents,
    ) {
    }

    /** @return array<string, mixed> */
    public function variant(ProductVariant $variant): array
    {
        return [
            'id' => $variant->id,
            'product_id' => $variant->product?->id,
            'sku' => $variant->sku,
            'name' => $variant->name,
            'label' => $variant->getLabel(),
            'attributes' => $variant->attributes ?? [],
            'attributes_label' => $variant->getAttributesLabel(),
            'barcode' => $variant->barcode,
            'sale_price' => $variant->salePrice !== null ? (float) $variant->salePrice : null,
            'purchase_cost' => $variant->purchaseCost !== null ? (float) $variant->purchaseCost : null,
            'active' => $variant->active,
            'created_at' => $variant->createdAt->format(\DATE_ATOM),
        ];
    }

    /** @return array<string, mixed> */
    public function product(Product $product, ?ThirdParty $thirdParty = null, ?Warehouse $warehouse = null, bool $detailed = false): array
    {
        $resolved = $this->priceResolver->resolve($product, $thirdParty);
        $levels = $this->em->getRepository(StockLevel::class)->findBy(['product' => $product]);
        $physical = 0.0;
        $reserved = 0.0;
        $available = 0.0;
        $levelRows = [];
        foreach ($levels as $level) {
            if ($warehouse && $level->warehouse?->id !== $warehouse->id) {
                continue;
            }
            $physical += $level->getQuantityFloat();
            $reserved += $level->getReservedFloat();
            $available += $level->getAvailable();
            if ($detailed) {
                $levelRows[] = [
                    'id' => $level->id,
                    'variant_id' => $level->variant?->id,
                    'warehouse_id' => $level->warehouse?->id,
                    'warehouse_code' => $level->warehouse?->code,
                    'warehouse_name' => $level->warehouse?->name,
                    'physical' => round($level->getQuantityFloat(), 3),
                    'reserved' => round($level->getReservedFloat(), 3),
                    'available' => $level->getAvailable(),
                ];
            }
        }

        $variants = [];
        foreach ($product->variants as $variant) {
            if ($variant->active || $detailed) {
                $variants[] = $this->variant($variant);
            }
        }

        $payload = [
            'id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'description' => $product->description,
            'category' => $product->category,
            'type' => $product->type,
            'type_label' => Product::TYPES[$product->type] ?? $product->type,
            'unit' => $product->unit,
            'barcode' => $product->barcode,
            'supplier_id' => $product->supplierId,
            'active' => $product->active,
            'tax_rate' => (float) $product->taxRate,
            'min_stock' => (float) $product->minStock,
            'sale_price' => (float) $product->salePrice,
            'purchase_cost' => (float) $product->purchaseCost,
            'sale_price_ttc' => $product->getSalePriceTtc(),
            'valuation_method' => $product->valuationMethod,
            'valuation_label' => $product->getValuationLabel(),
            'avg_cost' => $product->getAvgCost(),
            'tracking' => $product->tracking,
            'tracking_label' => $product->getTrackingLabel(),
            'has_variants' => $product->hasVariants,
            'variant_attributes' => $product->variantAttributes ?? [],
            'pricing' => [
                'list_price' => $resolved['listPrice'],
                'price' => $resolved['price'],
                'discount_percent' => $resolved['discountPercent'],
                'source' => $resolved['source'],
                'third_party_id' => $thirdParty?->id,
            ],
            'stock' => [
                'physical' => round($physical, 3),
                'reserved' => round($reserved, 3),
                'available' => round($available, 3),
                'low' => $product->isStockable() && round($available, 3) <= (float) $product->minStock,
                'value' => AmountService::roundForCompany($product->company, $physical * $product->getValuationCost()),
                'warehouse_id' => $warehouse?->id,
            ],
            'variants' => $variants,
            'created_at' => $product->createdAt->format(\DATE_ATOM),
        ];
        if ($detailed) {
            $payload['stock']['levels'] = $levelRows;
            if ($product->usesLots()) {
                $lots = [];
                /** @var StockLot $lot */
                foreach ($this->em->getRepository(StockLot::class)->findBy(['product' => $product], ['expiryDate' => 'ASC', 'id' => 'ASC']) as $lot) {
                    $lots[] = $this->lot($lot);
                }
                $payload['lots'] = $lots;
            }
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    public function thirdParty(ThirdParty $tp): array
    {
        return [
            'id' => $tp->id,
            'code' => $tp->code,
            'name' => $tp->name,
            'type' => $tp->type,
            'type_label' => $tp->getTypeLabel(),
            'status' => $tp->status,
            'status_label' => $tp->getStatusLabel(),
            'legal_form' => $tp->legalForm,
            'email' => $tp->email,
            'phone' => $tp->phone,
            'address' => $tp->address,
            'postal_code' => $tp->postalCode,
            'city' => $tp->city,
            'country' => $tp->country,
            'tax_id' => $tp->taxId,
            'contact_name' => $tp->contactName,
            'category' => $tp->category,
            'segment' => $tp->segment,
            'payment_terms' => $tp->paymentTerms,
            'credit_limit' => (float) $tp->creditLimit,
            'discount_percent' => (float) $tp->discountPercent,
            'source' => $tp->source,
            'notes' => $tp->notes,
            'owner' => $tp->owner ? ['id' => $tp->owner->id, 'name' => $tp->owner->name] : null,
            'created_at' => $tp->createdAt->format(\DATE_ATOM),
            'updated_at' => $tp->updatedAt->format(\DATE_ATOM),
        ];
    }

    /** @return array<string, mixed> */
    public function thirdPartyFinance(ThirdParty $tp): array
    {
        $open = [];
        foreach ($this->invoices->getOpenInvoices($tp) as $invoice) {
            $open[] = [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'issue_date' => $invoice->issueDate->format('Y-m-d'),
                'due_date' => $invoice->dueDate?->format('Y-m-d'),
                'total' => (float) $invoice->total,
                'balance' => $this->invoices->getBalance($invoice),
                'days_overdue' => $this->invoices->getDaysOverdue($invoice),
                'status' => $invoice->status,
            ];
        }

        return [
            'open_invoices' => $open,
            'outstanding' => $this->invoices->getCustomerOutstanding($tp),
        ];
    }

    /** @return array<string, mixed> */
    public function document(CommercialDocument $doc, bool $withLines = false, bool $withChildren = false): array
    {
        $payload = [
            'id' => $doc->id,
            'type' => $doc->type,
            'type_label' => $doc->getTypeLabel(),
            'number' => $doc->number,
            'status' => $doc->status,
            'status_label' => $doc->getStatusLabel(),
            'reference' => $doc->reference,
            'issue_date' => $doc->issueDate->format('Y-m-d'),
            'due_date' => $doc->dueDate?->format('Y-m-d'),
            'delivery_date' => $doc->deliveryDate?->format('Y-m-d'),
            'currency' => $doc->currency,
            'payment_terms' => $doc->paymentTerms,
            'notes' => $doc->notes,
            'subtotal' => (float) $doc->subtotal,
            'discount_total' => (float) $doc->discountTotal,
            'tax_total' => (float) $doc->taxTotal,
            'total' => (float) $doc->total,
            'third_party' => $doc->thirdParty ? [
                'id' => $doc->thirdParty->id,
                'code' => $doc->thirdParty->code,
                'name' => $doc->thirdParty->name,
                'type' => $doc->thirdParty->type,
            ] : null,
            'warehouse' => $doc->warehouse ? ['id' => $doc->warehouse->id, 'code' => $doc->warehouse->code, 'name' => $doc->warehouse->name] : null,
            'owner' => $doc->owner ? ['id' => $doc->owner->id, 'name' => $doc->owner->name] : null,
            'parent' => $doc->parent ? ['id' => $doc->parent->id, 'type' => $doc->parent->type, 'number' => $doc->parent->number] : null,
            'created_at' => $doc->createdAt->format(\DATE_ATOM),
            'updated_at' => $doc->updatedAt->format(\DATE_ATOM),
            'validated_at' => $doc->validatedAt?->format(\DATE_ATOM),
            'cancelled_at' => $doc->cancelledAt?->format(\DATE_ATOM),
            'cancel_reason' => $doc->cancelReason,
            'last_reminder_at' => $doc->lastReminderAt?->format(\DATE_ATOM),
        ];

        if ($doc->type === 'invoice') {
            $settlement = $this->invoices->getSettlement($doc);
            $payload['settlement'] = [
                'paid' => $settlement['paid'],
                'credited' => $settlement['credited'],
                'balance' => $settlement['balance'],
                'settled' => $settlement['settled'],
                'days_overdue' => $this->invoices->getDaysOverdue($doc),
                'is_overdue' => $this->invoices->isOverdue($doc),
            ];
        }
        if ($doc->type === 'credit_note') {
            $payload['imputed_invoice'] = $doc->imputedInvoice ? [
                'id' => $doc->imputedInvoice->id,
                'number' => $doc->imputedInvoice->number,
                'status' => $doc->imputedInvoice->status,
            ] : null;
            if ($doc->parent) {
                $payload['credit_total'] = $this->invoices->getCreditedAmount($doc->parent);
            }
        }
        if ($withLines) {
            $targetType = $this->documents->getTargetType($doc);
            $lines = [];
            /** @var DocumentLine $line */
            foreach ($doc->lines as $line) {
                $row = [
                    'id' => $line->id,
                    'position' => $line->position,
                    'product_id' => $line->product?->id,
                    'sku' => $line->product?->sku,
                    'variant_id' => $line->variant?->id,
                    'variant_label' => $line->variant?->getLabel(),
                    'designation' => $line->designation,
                    'description' => $line->description,
                    'lot_number' => $line->lotNumber,
                    'expiry_date' => $line->expiryDate?->format('Y-m-d'),
                    'quantity' => (float) $line->quantity,
                    'reserved_quantity' => (float) $line->reservedQuantity,
                    'unit' => $line->unit,
                    'unit_price' => (float) $line->unitPrice,
                    'unit_price_ttc' => $line->getUnitPriceTtc(),
                    'discount_percent' => (float) $line->discountPercent,
                    'discount_amount' => (float) $line->discountAmount,
                    'tax_rate' => (float) $line->taxRate,
                    'tax_amount' => (float) $line->taxAmount,
                    'total_ht' => (float) $line->totalHt,
                    'total_ttc' => (float) $line->totalTtc,
                ];
                if ($targetType) {
                    $row['remaining_to_'.$targetType] = $this->documents->getRemainingQuantity($line, $targetType);
                }
                $lines[] = $row;
            }
            $payload['lines'] = $lines;
        }
        if ($withChildren) {
            $children = [];
            foreach ($this->documents->getChildren($doc) as $child) {
                $children[] = [
                    'id' => $child->id,
                    'type' => $child->type,
                    'type_label' => $child->getTypeLabel(),
                    'number' => $child->number,
                    'status' => $child->status,
                    'status_label' => $child->getStatusLabel(),
                    'issue_date' => $child->issueDate->format('Y-m-d'),
                    'total' => (float) $child->total,
                ];
            }
            $payload['children'] = $children;
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    public function payment(Payment $payment): array
    {
        $allocations = [];
        $invoices = [];
        $documents = [];
        foreach ($payment->allocations as $allocation) {
            $document = $allocation->document;
            $isInvoice = $document && $document->type === 'invoice';
            $allocations[] = [
                'id' => $allocation->id,
                'document_id' => $document?->id,
                'document_type' => $document?->type,
                'document_type_label' => $document?->getTypeLabel(),
                'document_number' => $document?->number,
                'invoice_id' => $isInvoice ? $document->id : null,
                'invoice_number' => $isInvoice ? $document->number : null,
                'amount' => (float) $allocation->amount,
            ];
            if ($document) {
                $entry = [
                    'id' => $document->id,
                    'type' => $document->type,
                    'type_label' => $document->getTypeLabel(),
                    'number' => $document->number,
                    'amount' => (float) $allocation->amount,
                ];
                if ($isInvoice) {
                    $settlement = $this->invoices->getSettlement($document);
                    $entry = array_merge($entry, [
                        'status' => $document->status,
                        'status_label' => $document->getStatusLabel(),
                        'paid' => $settlement['paid'],
                        'balance' => $settlement['balance'],
                    ]);
                    $invoices[] = $entry;
                } else {
                    $entry['status'] = $document->status;
                    $entry['status_label'] = $document->getStatusLabel();
                    $entry['remaining_to_invoice'] = $this->invoices->getDeliveryRemainingAmount($document);
                }
                $documents[] = $entry;
            }
        }

        return [
            'id' => $payment->id,
            'number' => $payment->number,
            'date' => $payment->date->format('Y-m-d'),
            'method' => $payment->method,
            'method_label' => $payment->getMethodLabel(),
            'amount' => (float) $payment->amount,
            'status' => $payment->status,
            'status_label' => $payment->getStatusLabel(),
            'refunded_amount' => $payment->getRefundedAmountFloat(),
            'net_amount' => AmountService::roundForCompany($payment->company, $payment->getNetAmount()),
            'allocated_amount' => $payment->getAllocatedAmount(),
            'unallocated_amount' => $payment->getUnallocatedAmount(),
            'cancelled_at' => $payment->cancelledAt?->format(\DATE_ATOM),
            'cancel_reason' => $payment->cancelReason,
            'cancelled_by' => $payment->cancelledBy ? ['id' => $payment->cancelledBy->id, 'name' => $payment->cancelledBy->name] : null,
            'refunded_at' => $payment->refundedAt?->format(\DATE_ATOM),
            'refund_reason' => $payment->refundReason,
            'refunded_by' => $payment->refundedBy ? ['id' => $payment->refundedBy->id, 'name' => $payment->refundedBy->name] : null,
            'reconciled' => $payment->reconciled,
            'reconciled_at' => $payment->reconciledAt?->format(\DATE_ATOM),
            'reconciled_by' => $payment->reconciledBy ? ['id' => $payment->reconciledBy->id, 'name' => $payment->reconciledBy->name] : null,
            'bank_reference' => $payment->bankReference,
            'reference' => $payment->reference,
            'notes' => $payment->notes,
            'third_party' => $payment->thirdParty ? [
                'id' => $payment->thirdParty->id,
                'code' => $payment->thirdParty->code,
                'name' => $payment->thirdParty->name,
            ] : null,
            'allocations' => $allocations,
            'invoices' => $invoices,
            'documents' => $documents,
            'created_by' => $payment->createdBy ? ['id' => $payment->createdBy->id, 'name' => $payment->createdBy->name] : null,
            'created_at' => $payment->createdAt->format(\DATE_ATOM),
        ];
    }

    /** @return array<string, mixed> */
    public function lot(StockLot $lot): array
    {
        $qty = $lot->getQuantityFloat();
        $state = 'ok';
        if ($qty <= 0.0005) {
            $state = 'empty';
        } elseif ($lot->expiryDate) {
            if ($lot->isExpired()) {
                $state = 'expired';
            } elseif ($lot->isExpiringSoon(max(0, (int) ($lot->company?->expiryAlertDays ?? 30)))) {
                $state = 'expiring';
            }
        }

        return [
            'id' => $lot->id,
            'lot_number' => $lot->lotNumber,
            'product' => $lot->product ? ['id' => $lot->product->id, 'sku' => $lot->product->sku, 'name' => $lot->product->name] : null,
            'variant' => $lot->variant ? ['id' => $lot->variant->id, 'sku' => $lot->variant->sku, 'label' => $lot->variant->getLabel()] : null,
            'warehouse' => $lot->warehouse ? ['id' => $lot->warehouse->id, 'code' => $lot->warehouse->code, 'name' => $lot->warehouse->name] : null,
            'quantity' => round($qty, 3),
            'initial_quantity' => (float) $lot->initialQuantity,
            'unit_cost' => (float) $lot->unitCost,
            'value' => AmountService::roundForCompany($lot->company, $lot->getValue()),
            'expiry_date' => $lot->expiryDate?->format('Y-m-d'),
            'days_to_expiry' => $lot->expiryDate ? $lot->getDaysToExpiry() : null,
            'status' => $state,
            'status_label' => $lot->getStatusLabel(),
            'source_type' => $lot->sourceType,
            'source_id' => $lot->sourceId,
            'received_at' => $lot->receivedAt->format(\DATE_ATOM),
            'created_at' => $lot->createdAt->format(\DATE_ATOM),
        ];
    }

    /** @return array<string, mixed> */
    public function movement(StockMovement $movement): array
    {
        return [
            'id' => $movement->id,
            'product' => $movement->product ? ['id' => $movement->product->id, 'sku' => $movement->product->sku, 'name' => $movement->product->name] : null,
            'variant' => $movement->variant ? ['id' => $movement->variant->id, 'sku' => $movement->variant->sku, 'label' => $movement->variant->getLabel()] : null,
            'warehouse' => $movement->warehouse ? ['id' => $movement->warehouse->id, 'code' => $movement->warehouse->code, 'name' => $movement->warehouse->name] : null,
            'lot' => $movement->lot ? ['id' => $movement->lot->id, 'lot_number' => $movement->lot->lotNumber, 'expiry_date' => $movement->lot->expiryDate?->format('Y-m-d')] : null,
            'type' => $movement->type,
            'type_label' => $movement->getTypeLabel(),
            'quantity' => (float) $movement->quantity,
            'unit_cost' => $movement->unitCost !== null ? (float) $movement->unitCost : null,
            'reference' => $movement->reference,
            'reason' => $movement->reason,
            'source_type' => $movement->sourceType,
            'source_id' => $movement->sourceId,
            'created_by' => $movement->createdBy ? ['id' => $movement->createdBy->id, 'name' => $movement->createdBy->name] : null,
            'created_at' => $movement->createdAt->format(\DATE_ATOM),
        ];
    }

    /** @return array<string, mixed> */
    public function emailLog(EmailLog $log): array
    {
        return [
            'id' => $log->id,
            'type' => $log->type,
            'type_label' => $log->getTypeLabel(),
            'to' => $log->toEmail,
            'subject' => $log->subject,
            'status' => $log->status,
            'status_label' => $log->getStatusLabel(),
            'error' => $log->error,
            'attachments' => $log->attachments ?? [],
            'document_id' => $log->document?->id,
            'created_at' => $log->createdAt->format(\DATE_ATOM),
            'sent_at' => $log->sentAt?->format(\DATE_ATOM),
        ];
    }

    /** @return array<string, mixed> */
    public function bankLine(BankStatementLine $line): array
    {
        return [
            'id' => $line->id,
            'date' => $line->date->format('Y-m-d'),
            'label' => $line->label,
            'amount' => (float) $line->amount,
            'reference' => $line->reference,
            'matched' => $line->matchedPayment !== null,
            'matched_payment' => $line->matchedPayment ? [
                'id' => $line->matchedPayment->id,
                'number' => $line->matchedPayment->number,
                'amount' => (float) $line->matchedPayment->amount,
                'date' => $line->matchedPayment->date->format('Y-m-d'),
                'method' => $line->matchedPayment->method,
            ] : null,
            'matched_at' => $line->matchedAt?->format(\DATE_ATOM),
            'imported_by' => $line->importedBy ? ['id' => $line->importedBy->id, 'name' => $line->importedBy->name] : null,
            'created_at' => $line->createdAt->format(\DATE_ATOM),
        ];
    }

    /** @return array<string, mixed> */
    public function webhook(WebhookEndpoint $endpoint, bool $withSecret = false): array
    {
        $payload = [
            'id' => $endpoint->id,
            'name' => $endpoint->name,
            'url' => $endpoint->url,
            'events' => array_values($endpoint->events ?? []),
            'active' => $endpoint->active,
            'description' => $endpoint->description,
            'has_secret' => $endpoint->secret !== null && $endpoint->secret !== '',
            'last_delivery_at' => $endpoint->lastDeliveryAt?->format(\DATE_ATOM),
            'last_status' => $endpoint->lastStatus,
            'created_at' => $endpoint->createdAt->format(\DATE_ATOM),
        ];
        if ($withSecret) {
            $payload['secret'] = $endpoint->secret;
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    public function webhookDelivery(WebhookDelivery $delivery): array
    {
        return [
            'id' => $delivery->id,
            'endpoint_id' => $delivery->endpoint?->id,
            'event' => $delivery->event,
            'status' => $delivery->status,
            'response_code' => $delivery->responseCode,
            'response_body' => $delivery->responseBody,
            'error' => $delivery->error,
            'attempts' => $delivery->attempts,
            'duration_ms' => $delivery->durationMs,
            'payload' => $delivery->payload,
            'created_at' => $delivery->createdAt->format(\DATE_ATOM),
            'delivered_at' => $delivery->deliveredAt?->format(\DATE_ATOM),
        ];
    }
}
