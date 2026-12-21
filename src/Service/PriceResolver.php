<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\PriceRule;
use App\Entity\Product;
use App\Entity\ThirdParty;
use Doctrine\ORM\EntityManagerInterface;

class PriceResolver
{
    /** @var array<int, list<PriceRule>> */
    private array $rulesCache = [];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Détermine le prix applicable et sa provenance (tarif client, promotion, standard).
     *
     * @return array{price: float, listPrice: float, discountPercent: float, source: string}
     */
    public function resolve(Product $product, ?ThirdParty $thirdParty = null): array
    {
        $listPrice = (float) $product->salePrice;
        $company = $product->company;
        $bestDiscount = 0.0;
        $source = 'Tarif standard';

        if ($company) {
            $promo = $this->bestPromotion($company, $product);
            if ($promo !== null) {
                $bestDiscount = (float) $promo->discountPercent;
                $source = 'Promotion « '.$promo->name.' »';
            }
        }

        if ($thirdParty && (float) $thirdParty->discountPercent > 0) {
            $customerDiscount = (float) $thirdParty->discountPercent;
            if ($customerDiscount > $bestDiscount) {
                $bestDiscount = $customerDiscount;
                $source = 'Remise contractuelle client';
            } elseif ($customerDiscount === $bestDiscount && $bestDiscount > 0) {
                $source .= ' + remise client';
            }
        }

        $price = AmountService::round($listPrice * (1 - $bestDiscount / 100), $company?->amountDecimals ?? 2, $company?->roundingMode ?? 'half_up');

        return [
            'price' => max(0, $price),
            'listPrice' => $listPrice,
            'discountPercent' => $bestDiscount,
            'source' => $source,
        ];
    }

    private function bestPromotion(Company $company, Product $product): ?PriceRule
    {
        if (!isset($this->rulesCache[$company->id ?? 0])) {
            $this->rulesCache[$company->id ?? 0] = $this->em->getRepository(PriceRule::class)->findBy([
                'company' => $company,
                'active' => true,
            ]);
        }

        $best = null;
        foreach ($this->rulesCache[$company->id ?? 0] as $rule) {
            if (!$rule->isCurrentlyActive()) {
                continue;
            }
            $matches = ($rule->product && $rule->product->id === $product->id)
                || (!$rule->product && $rule->category && $rule->category === $product->category);
            if (!$matches) {
                continue;
            }
            if (!$best || (float) $rule->discountPercent > (float) $best->discountPercent) {
                $best = $rule;
            }
        }

        return $best;
    }
}
