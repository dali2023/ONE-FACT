<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\DocumentLine;

class ControlService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly InvoiceService $invoices,
        private readonly \Doctrine\ORM\EntityManagerInterface $em,
        private readonly PriceResolver $prices,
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
                    if ($netUnit > 0 && (($netUnit - $cost) / $netUnit) < (float) ($doc->company?->minMarginPercent ?? 10) / 100) {
                        $lowMargin = true;
                    }
                }
            }
            $company = $doc->company;
            $maxAllowed = (float) ($company?->maxDiscountPercent ?? 25);
            $minMargin = (float) ($company?->minMarginPercent ?? 10);
            $block = ($company?->controlMode ?? 'warn') === 'block';
            if ($maxDiscount > $maxAllowed + 0.0005) {
                $alerts[] = [
                    'level' => $block ? 'danger' : 'warning',
                    'code' => 'discount',
                    'message' => sprintf('Remise de %.1f %% supérieure au plafond autorisé (%.1f %%).%s', $maxDiscount, $maxAllowed, $block ? ' Une dérogation de la direction est requise.' : ' Vérifiez la marge avant validation.'),
                    'overridable' => $block,
                ];
            }
            if ($lowMargin) {
                $alerts[] = [
                    'level' => $block ? 'danger' : 'warning',
                    'code' => 'margin',
                    'message' => sprintf('Une ou plusieurs lignes ont une marge inférieure à %.1f %%.%s', $minMargin, $block ? ' Une dérogation de la direction est requise.' : ' Contrôlez le prix de vente.'),
                    'overridable' => $block,
                ];
            }
        }

        if ($doc->isDraft() && in_array($doc->type, ['quote', 'order'], true)) {
            $expired = $this->expiredPriceLines($doc);
            if ($expired) {
                $block = ($doc->company?->controlMode ?? 'warn') === 'block';
                $alerts[] = [
                    'level' => $block ? 'danger' : 'warning',
                    'code' => 'expired_price',
                    'message' => sprintf('Tarif ou promotion expiré appliqué sur : %s. Le prix en vigueur est plus élevé.%s', implode(', ', $expired), $block ? ' Une dérogation de la direction est requise.' : ' Actualisez les prix ou confirmez la dérogation commerciale.'),
                    'overridable' => $block,
                ];
            }
        }

        return $alerts;
    }

    /**
     * Lignes dont le prix net est inférieur au prix en vigueur ET correspond à un tarif / une promotion arrivé(e) à échéance.
     *
     * @return list<string>
     */
    private function expiredPriceLines(CommercialDocument $doc): array
    {
        $today = new \DateTimeImmutable('today');
        $names = [];
        foreach ($doc->lines as $line) {
            if (!$line->product || $line->lineKind !== 'standard') {
                continue;
            }
            $net = (float) $line->unitPrice * (1 - (float) $line->discountPercent / 100);
            $cur = $this->prices->resolve($line->product, $doc->thirdParty, (float) $line->quantity, $line->variant, $today);
            if ($net >= (float) $cur['price'] - 0.005) {
                continue;
            }
            if ($this->matchesExpiredSource($doc, $line, $today)) {
                $names[] = $line->product->name;
            }
        }

        return array_values(array_unique($names));
    }

    private function matchesExpiredSource(CommercialDocument $doc, \App\Entity\DocumentLine $line, \DateTimeImmutable $today): bool
    {
        foreach ($this->em->getRepository(\App\Entity\PriceRule::class)->findBy(['company' => $doc->company]) as $r) {
            $matches = ($r->product && $r->product->id === $line->product->id) || (!$r->product && $r->category && $r->category === $line->product->category);
            if ($r->kind === 'item' && $matches && $r->endDate && $r->endDate < $today && abs((float) $r->discountPercent - (float) $line->discountPercent) < 0.005) {
                return true;
            }
        }
        foreach ($this->em->getRepository(\App\Entity\PriceListLine::class)->findBy(['product' => $line->product]) as $pl) {
            if ($pl->priceList && $pl->priceList->company?->id === $doc->company?->id && $pl->priceList->validTo && $pl->priceList->validTo < $today && $pl->price !== null && abs((float) $pl->price - (float) $line->unitPrice) < 0.005) {
                return true;
            }
        }

        return false;
    }
}
