<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\DocumentLine;

class ControlService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly InvoiceService $invoices,
    ) {
    }

    /**
     * Contrôles commerciaux affichés sur les pièces de vente.
     *
     * @return list<array{level: string, code: string, message: string, overridable: bool}>
     */
    public function analyze(CommercialDocument $doc): array
    {
        $alerts = [];
        if (!$doc->isSales() || $doc->isCancelled()) {
            return $alerts;
        }
        $thirdParty = $doc->thirdParty;
        if ($thirdParty && in_array($thirdParty->status, ['blocked', 'inactive'], true)) {
            $alerts[] = [
                'level' => 'danger',
                'code' => 'third_party_blocked',
                'message' => sprintf('Le tiers « %s » est %s. Une dérogation de la direction est requise.', $thirdParty->name, strtolower($thirdParty->getStatusLabel())),
                'overridable' => true,
            ];
        }

        if ($doc->type === 'order' && $thirdParty && (float) $thirdParty->creditLimit > 0) {
            $exposure = $this->invoices->getCustomerOutstanding($thirdParty, $doc->isDraft() ? (float) $doc->total : 0.0);
            if ($exposure > (float) $thirdParty->creditLimit) {
                $alerts[] = [
                    'level' => 'danger',
                    'code' => 'credit_limit',
                    'message' => sprintf(
                        'Plafond d’encours dépassé : %.2f %s exposés pour une limite de %.2f %s.',
                        $exposure,
                        $doc->currency,
                        (float) $thirdParty->creditLimit,
                        $doc->currency
                    ),
                    'overridable' => true,
                ];
            }
        }

        if (in_array($doc->type, ['order', 'delivery'], true) && $doc->isDraft() && $doc->warehouse) {
            $needs = [];
            foreach ($doc->lines as $line) {
                if (!$line->product || !$line->product->isStockable()) {
                    continue;
                }
                $key = $line->product->id.'|'.$doc->warehouse->id;
                $release = 0.0;
                if ($doc->type === 'delivery' && $line->sourceLine) {
                    $release = min((float) $line->sourceLine->reservedQuantity, (float) $line->quantity);
                }
                if (!isset($needs[$key])) {
                    $needs[$key] = ['line' => $line, 'qty' => 0.0, 'release' => 0.0];
                }
                $needs[$key]['qty'] += (float) $line->quantity;
                $needs[$key]['release'] += $release;
            }
            foreach ($needs as $need) {
                /** @var DocumentLine $line */
                $line = $need['line'];
                $available = $this->stock->getAvailable($line->product, $doc->warehouse) + $need['release'];
                if ($available + 0.0001 < $need['qty']) {
                    $alerts[] = [
                        'level' => $doc->type === 'delivery' ? 'danger' : 'warning',
                        'code' => 'stock',
                        'message' => sprintf(
                            'Stock insuffisant pour « %s » : %.2f disponible(s) pour %.2f demandé(s) à %s.',
                            $line->product->name,
                            max(0, $available),
                            $need['qty'],
                            $doc->warehouse->name
                        ),
                        'overridable' => false,
                    ];
                }
            }
        }

        if ($doc->isDraft() && $doc->type !== 'delivery') {
            $maxDiscount = 0.0;
            $lowMargin = false;
            foreach ($doc->lines as $line) {
                $maxDiscount = max($maxDiscount, (float) $line->discountPercent);
                if ($line->product && $line->product->isStockable() && (float) $line->product->purchaseCost > 0) {
                    $netUnit = (float) $line->unitPrice * (1 - (float) $line->discountPercent / 100);
                    $cost = (float) $line->product->purchaseCost;
                    if ($netUnit > 0 && (($netUnit - $cost) / $netUnit) < 0.10) {
                        $lowMargin = true;
                    }
                }
            }
            if ($maxDiscount > 25) {
                $alerts[] = [
                    'level' => 'warning',
                    'code' => 'discount',
                    'message' => sprintf('Remise élevée détectée (%.1f %%). Vérifiez la marge avant validation.', $maxDiscount),
                    'overridable' => false,
                ];
            }
            if ($lowMargin) {
                $alerts[] = [
                    'level' => 'warning',
                    'code' => 'margin',
                    'message' => 'Une ou plusieurs lignes ont une marge inférieure à 10 %. Contrôlez le prix de vente.',
                    'overridable' => false,
                ];
            }
        }

        return $alerts;
    }
}
