<?php

namespace App\Service;

use App\Entity\AttributeValue;
use App\Entity\Company;
use App\Entity\Product;
use App\Entity\ProductVariant;
use Doctrine\ORM\EntityManagerInterface;

/** Référentiel des axes de variantes (Taille, Couleur…) et génération de matrices de variantes. */
class AttributeService
{
    public const SIZE = 'Taille';
    public const COLOR = 'Couleur';

    private const PRESETS = [
        self::SIZE => [
            'XS' => null, 'S' => null, 'M' => null, 'L' => null, 'XL' => null, 'XXL' => null, '3XL' => null,
            '36' => null, '37' => null, '38' => null, '39' => null, '40' => null, '41' => null, '42' => null, '43' => null, '44' => null, '45' => null, '46' => null,
            'Unique' => null,
        ],
        self::COLOR => [
            'Noir' => '#111827', 'Blanc' => '#ffffff', 'Gris' => '#9ca3af', 'Rouge' => '#dc2626', 'Rose' => '#ec4899',
            'Orange' => '#f97316', 'Jaune' => '#facc15', 'Vert' => '#16a34a', 'Bleu' => '#2563eb', 'Bleu marine' => '#1e3a8a',
            'Violet' => '#7c3aed', 'Marron' => '#92400e', 'Beige' => '#d6c3a5',
        ],
    ];

    public function __construct(private readonly EntityManagerInterface $em, private readonly AuditService $audit)
    {
    }

    /** @return array<string, list<AttributeValue>> axe => valeurs triées */
    public function all(Company $company, bool $activeOnly = false): array
    {
        $criteria = ['company' => $company];
        if ($activeOnly) {
            $criteria['active'] = true;
        }
        $out = [self::SIZE => [], self::COLOR => []];
        foreach ($this->em->getRepository(AttributeValue::class)->findBy($criteria, ['attribute' => 'ASC', 'position' => 'ASC', 'id' => 'ASC']) as $v) {
            $out[$v->attribute][] = $v;
        }

        return $out;
    }

    public function add(Company $company, string $attribute, string $value, ?string $code = null, ?string $hex = null): AttributeValue
    {
        $attribute = trim($attribute);
        $value = trim($value);
        if ($attribute === '' || mb_strlen($attribute) > 40) {
            throw new \DomainException('Nom d’axe invalide (40 caractères maximum).');
        }
        if ($value === '' || mb_strlen($value) > 60) {
            throw new \DomainException('Valeur invalide (60 caractères maximum).');
        }
        if ($this->find($company, $attribute, $value)) {
            throw new \DomainException(sprintf('« %s » existe déjà pour %s.', $value, $attribute));
        }
        if ($hex !== null && $hex !== '' && preg_match('/^#[0-9a-fA-F]{6}$/', $hex) !== 1) {
            throw new \DomainException('Couleur invalide (format #RRGGBB).');
        }
        $item = new AttributeValue();
        $item->company = $company;
        $item->attribute = $attribute;
        $item->value = $value;
        $item->code = $this->cleanCode($code !== null && trim($code) !== '' ? $code : $value);
        $item->hex = $hex ?: null;
        $item->position = (int) $this->em->createQueryBuilder()->select('COALESCE(MAX(a.position), 0)')->from(AttributeValue::class, 'a')
            ->andWhere('a.company = :c')->andWhere('a.attribute = :a')->setParameter('c', $company)->setParameter('a', $attribute)->getQuery()->getSingleScalarResult() + 1;
        $this->em->persist($item);
        $this->em->flush();

        return $item;
    }

    /** Charge les tailles et couleurs usuelles (sans écraser l'existant). */
    public function loadPresets(Company $company): int
    {
        $n = 0;
        foreach (self::PRESETS as $attribute => $values) {
            foreach ($values as $value => $hex) {
                if (!$this->find($company, $attribute, (string) $value)) {
                    $this->add($company, $attribute, (string) $value, null, $hex);
                    ++$n;
                }
            }
        }
        $this->audit->log('create', 'attribute_value', null, sprintf('%d valeur(s) usuelle(s) chargée(s) dans le référentiel tailles/couleurs', $n));

        return $n;
    }

    public function find(Company $company, string $attribute, string $value): ?AttributeValue
    {
        $needle = ProductImportService::normalize($value);
        foreach ($this->em->getRepository(AttributeValue::class)->findBy(['company' => $company, 'attribute' => $attribute]) as $item) {
            if (ProductImportService::normalize($item->value) === $needle) {
                return $item;
            }
        }

        return null;
    }

    /** Valeur canonique du référentiel (casse/accents harmonisés) ou null si inconnue. */
    public function canonical(Company $company, string $attribute, string $value): ?string
    {
        return $this->find($company, $attribute, $value)?->value;
    }

    /**
     * Génère le produit cartésien des valeurs choisies sous forme de variantes ; ignore l'existant.
     *
     * @param array<string, list<int>> $selection axe => ids de valeurs
     *
     * @return array{created: int, skipped: int, variants: list<ProductVariant>}
     */
    public function generateMatrix(Product $product, Company $company, array $selection, ?float $salePrice, ?float $purchaseCost): array
    {
        if (!$product->isStockable()) {
            throw new \DomainException('Les variantes ne concernent que les articles stockables.');
        }
        $axes = [];
        foreach ($selection as $attribute => $ids) {
            $values = [];
            foreach ($ids as $id) {
                $item = $this->em->getRepository(AttributeValue::class)->find((int) $id);
                if ($item && $item->company?->id === $company->id && $item->attribute === $attribute && $item->active) {
                    $values[] = $item;
                }
            }
            if ($values) {
                $axes[$attribute] = $values;
            }
        }
        if (!$axes) {
            throw new \DomainException('Sélectionnez au moins une valeur (taille ou couleur).');
        }
        $combos = [[]];
        foreach ($axes as $attribute => $values) {
            $next = [];
            foreach ($combos as $combo) {
                foreach ($values as $v) {
                    $next[] = $combo + [$attribute => $v];
                }
            }
            $combos = $next;
        }
        if (count($combos) > 300) {
            throw new \DomainException(sprintf('%d combinaisons : 300 maximum par génération.', count($combos)));
        }
        $created = 0;
        $skipped = 0;
        $variants = [];
        $this->em->wrapInTransaction(function () use ($product, $company, $combos, $salePrice, $purchaseCost, &$created, &$skipped, &$variants): void {
            foreach ($combos as $combo) {
                $sku = $product->sku.'-'.implode('-', array_map(static fn (AttributeValue $v) => $v->code, $combo));
                if (mb_strlen($sku) > 60) {
                    throw new \DomainException(sprintf('SKU généré trop long : %s.', $sku));
                }
                if ($this->em->getRepository(ProductVariant::class)->findOneBy(['product' => $product, 'sku' => $sku])) {
                    ++$skipped;
                    continue;
                }
                $variant = new ProductVariant();
                $variant->company = $company;
                $variant->product = $product;
                $variant->sku = $sku;
                $variant->attributes = array_map(static fn (AttributeValue $v) => $v->value, $combo);
                if ($salePrice !== null) {
                    $variant->salePrice = number_format($salePrice, 3, '.', '');
                }
                if ($purchaseCost !== null) {
                    $variant->purchaseCost = number_format($purchaseCost, 3, '.', '');
                }
                $this->em->persist($variant);
                $variants[] = $variant;
                ++$created;
            }
            $product->hasVariants = true;
            $names = array_values((array) ($product->variantAttributes ?? []));
            foreach (array_keys($combos[0]) as $attribute) {
                if (!in_array($attribute, $names, true)) {
                    $names[] = $attribute;
                }
            }
            $product->variantAttributes = $names;
            $this->em->flush();
        });
        $this->audit->log('create', 'product', $product->id, sprintf('Matrice de variantes générée pour %s : %d créée(s), %d existante(s) ignorée(s)', $product->sku, $created, $skipped));

        return ['created' => $created, 'skipped' => $skipped, 'variants' => $variants];
    }

    private function cleanCode(string $text): string
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', str_replace(' ', '', ProductImportService::normalize($text))) ?? '');

        return substr($code !== '' ? $code : 'X', 0, 12);
    }
}
