<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\PriceList;
use App\Entity\PriceListLine;
use App\Entity\PriceRule;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\ThirdParty;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Détermination du prix de vente (§9.2) : liste de prix (client / segment / tous, paliers de quantité,
 * période, variante), promotions, remise contractuelle et tarif standard.
 * La stratégie est paramétrable par société : « best_price » (le prix le plus bas gagne) ou
 * « list_priority » (liste de prix > promotion > remise client > standard). La provenance est restituée.
 */
class PriceResolver
{
    public const STRATEGIES = [
        'best_price' => 'Le prix le plus avantageux pour le client',
        'list_priority' => 'Priorité : liste de prix, puis promotion / remise client, puis standard',
    ];

    /** @var array<int, list<PriceRule>> */
    private array $rulesCache = [];

    /** @var array<int, list<PriceList>> */
    private array $listsCache = [];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @return array{price: float, listPrice: float, discountPercent: float, source: string, priceList: ?string}
     */
    public function resolve(Product $product, ?ThirdParty $thirdParty = null, float $quantity = 1.0, ?ProductVariant $variant = null, ?\DateTimeImmutable $date = null): array
    {
        $date ??= new \DateTimeImmutable();
        $company = $product->company;
        $decimals = $company?->amountDecimals ?? 2;
        $mode = $company?->roundingMode ?? 'half_up';
        $standard = $variant ? $variant->getSalePriceFor($product) : (float) $product->salePrice;

        // Candidat « remises » : meilleure promotion / remise contractuelle sur le tarif standard.
        $bestDiscount = 0.0;
        $discountSource = 'Tarif standard';
        if ($company) {
            $promo = $this->bestPromotion($company, $product);
            if ($promo !== null) {
                $bestDiscount = (float) $promo->discountPercent;
                $discountSource = 'Promotion « '.$promo->name.' »';
            }
        }
        if ($thirdParty && (float) $thirdParty->discountPercent > 0) {
            $customerDiscount = (float) $thirdParty->discountPercent;
            if ($customerDiscount > $bestDiscount) {
                $bestDiscount = $customerDiscount;
                $discountSource = 'Remise contractuelle client';
            } elseif ($customerDiscount === $bestDiscount && $bestDiscount > 0) {
                $discountSource .= ' + remise client';
            }
        }
        $discountPrice = AmountService::round($standard * (1 - $bestDiscount / 100), $decimals, $mode);
        $result = ['price' => $discountPrice, 'listPrice' => $standard, 'discountPercent' => $bestDiscount, 'source' => $discountSource, 'priceList' => null];

        // Candidat « liste de prix ».
        $line = $company ? $this->bestListLine($company, $product, $variant, $thirdParty, $quantity, $date) : null;
        if ($line !== null) {
            $listPrice = AmountService::round($line->netPrice($standard), $decimals, $mode);
            $tier = (float) $line->minQuantity > 1 ? sprintf(' — palier ≥ %s', rtrim(rtrim(number_format((float) $line->minQuantity, 3, '.', ''), '0'), '.')) : '';
            $listCandidate = ['price' => $listPrice, 'listPrice' => $listPrice, 'discountPercent' => 0.0, 'source' => 'Liste de prix « '.$line->priceList->name.' »'.$tier, 'priceList' => $line->priceList->code];
            $useList = ($company->priceStrategy ?? 'best_price') === 'list_priority' || $listPrice <= $discountPrice;
            if ($useList) {
                $result = $listCandidate;
            }
        }
        $result['price'] = max(0.0, $result['price']);

        return $result;
    }

    /** Meilleure ligne de liste de prix pour ce contexte : liste la plus prioritaire, puis palier le plus élevé atteint. */
    private function bestListLine(Company $company, Product $product, ?ProductVariant $variant, ?ThirdParty $thirdParty, float $quantity, \DateTimeImmutable $date): ?PriceListLine
    {
        $best = null;
        $bestKey = null;
        foreach ($this->lists($company) as $list) {
            if (!$list->isValidOn($date) || !$list->appliesTo($thirdParty)) {
                continue;
            }
            // Un client précis l'emporte sur un segment, qui l'emporte sur « tous », à priorité égale.
            $specificity = ['customer' => 0, 'category' => 1, 'all' => 2][$list->scope] ?? 3;
            foreach ($list->lines as $line) {
                if ($line->product?->id !== $product->id || (float) $line->minQuantity > $quantity + 0.0005) {
                    continue;
                }
                if ($line->variant !== null && $line->variant->id !== $variant?->id) {
                    continue;
                }
                $variantRank = $line->variant !== null ? 0 : 1;
                $key = [$list->priority, $specificity, $variantRank, -(float) $line->minQuantity];
                if ($bestKey === null || $key < $bestKey) {
                    $best = $line;
                    $bestKey = $key;
                }
            }
        }

        return $best;
    }

    /** @return list<PriceList> */
    private function lists(Company $company): array
    {
        $id = $company->id ?? 0;
        if (!isset($this->listsCache[$id])) {
            $this->listsCache[$id] = $this->em->getRepository(PriceList::class)->findBy(['company' => $company, 'active' => true]);
        }

        return $this->listsCache[$id];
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
