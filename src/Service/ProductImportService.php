<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Warehouse;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Import dynamique d'articles (et de leurs variantes taille/couleur/attributs libres)
 * depuis un tableur, avec mappage de colonnes configurable.
 */
class ProductImportService
{
    /**
     * Champs cibles : clé => [libellé, groupe, synonymes d'en-têtes].
     * La clé spéciale « attr » transforme la colonne en attribut de variante (nom = en-tête).
     */
    public const FIELDS = [
        'sku' => ['Code article (SKU) *', 'Article', ['sku', 'code', 'code article', 'reference', 'ref', 'article', 'item', 'code produit', 'product code', 'الرمز', 'المرجع']],
        'name' => ['Désignation *', 'Article', ['designation', 'nom', 'libelle', 'name', 'product name', 'description courte', 'intitule', 'produit', 'التسمية', 'الاسم']],
        'description' => ['Description', 'Article', ['description', 'description longue', 'details', 'detail', 'الوصف']],
        'category' => ['Catégorie / famille', 'Article', ['categorie', 'famille', 'category', 'family', 'rayon', 'groupe', 'gamme', 'الفئة']],
        'type' => ['Type (stockable / service)', 'Article', ['type', 'nature', 'type article']],
        'unit' => ['Unité', 'Article', ['unite', 'unit', 'uom', 'um', 'الوحدة']],
        'purchase_cost' => ['Prix d’achat HT', 'Article', ['prix achat', 'prix d achat', 'pa', 'cout', 'cout achat', 'purchase', 'purchase cost', 'cost', 'prix achat ht', 'pa ht', 'سعر الشراء']],
        'sale_price' => ['Prix de vente HT', 'Article', ['prix vente', 'prix de vente', 'pv', 'pv ht', 'prix', 'price', 'sale price', 'selling price', 'prix ht', 'prix vente ht', 'سعر البيع']],
        'tax_rate' => ['TVA (%)', 'Article', ['tva', 'taux tva', 'tax', 'vat', 'taxe', 'tax rate', 'taux']],
        'min_stock' => ['Seuil de stock minimum', 'Article', ['stock min', 'stock minimum', 'seuil', 'min stock', 'minimum', 'seuil alerte', 'stock mini']],
        'barcode' => ['Code-barres', 'Article', ['code barre', 'code barres', 'codebarre', 'ean', 'ean13', 'upc', 'gtin', 'barcode', 'الباركود']],
        'tracking' => ['Suivi (aucun / lot / série)', 'Article', ['suivi', 'tracking', 'traçabilité', 'tracabilite', 'lot serie']],
        'valuation' => ['Valorisation (standard / fifo / cump)', 'Article', ['valorisation', 'valuation', 'methode valorisation']],
        'active' => ['Actif (oui / non)', 'Article', ['actif', 'active', 'statut', 'status', 'etat', 'enabled']],
        'supplier_code' => ['Code fournisseur', 'Article', ['fournisseur', 'supplier', 'code fournisseur', 'supplier code', 'vendor']],
        'variant_sku' => ['Code variante (SKU)', 'Variante', ['sku variante', 'code variante', 'variant sku', 'variant', 'variante', 'declinaison', 'sku declinaison']],
        'variant_name' => ['Désignation variante', 'Variante', ['nom variante', 'designation variante', 'variant name', 'libelle variante']],
        'attr_size' => ['Taille', 'Variante', ['taille', 'size', 'pointure', 'dimension', 'مقاس', 'المقاس']],
        'attr_color' => ['Couleur', 'Variante', ['couleur', 'color', 'colour', 'coloris', 'اللون']],
        'attr' => ['Autre attribut de variante (nom = en-tête)', 'Variante', ['matiere', 'material', 'finition', 'capacite', 'modele', 'style', 'saveur', 'parfum']],
        'variant_barcode' => ['Code-barres variante', 'Variante', ['ean variante', 'code barre variante', 'variant barcode', 'barcode variante']],
        'variant_sale_price' => ['Prix de vente variante', 'Variante', ['prix variante', 'pv variante', 'variant price', 'prix vente variante']],
        'variant_purchase_cost' => ['Prix d’achat variante', 'Variante', ['pa variante', 'cout variante', 'variant cost', 'prix achat variante']],
        'stock_qty' => ['Quantité en stock (initiale)', 'Stock', ['stock', 'quantite', 'qte', 'qty', 'quantity', 'stock initial', 'qte stock', 'inventaire', 'الكمية']],
        'warehouse_code' => ['Code dépôt', 'Stock', ['depot', 'code depot', 'warehouse', 'entrepot', 'magasin', 'site']],
    ];

    public const ATTR_LABELS = ['attr_size' => 'Taille', 'attr_color' => 'Couleur'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StockService $stock,
        private readonly AuditService $audit,
        private readonly AttributeService $attributeValues,
    ) {
    }

    /** @return list<string> groupes dans l'ordre d'affichage */
    public static function groups(): array
    {
        return ['Article', 'Variante', 'Stock'];
    }

    public static function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text));
        if (class_exists(\Normalizer::class)) {
            // Décompose puis retire les accents (é → e) sans dépendre de la locale système.
            $text = preg_replace('/\p{Mn}+/u', '', \Normalizer::normalize($text, \Normalizer::FORM_D) ?: $text) ?? $text;
        }
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /** Texte ASCII majuscule sans accents/espaces, pour fabriquer des SKU. */
    private static function slug(string $text, int $max = 6): string
    {
        $ascii = strtoupper(str_replace(' ', '', self::normalize($text)));
        $ascii = preg_replace('/[^A-Z0-9]+/', '', $ascii) ?? '';

        return substr($ascii !== '' ? $ascii : 'X', 0, $max);
    }

    /**
     * Propose un mappage automatique (index de colonne => champ cible ou '').
     *
     * @param list<string>          $headers
     * @param array<string, string> $saved   modèle enregistré : en-tête normalisé => champ
     *
     * @return array<int, string>
     */
    public function suggestMapping(array $headers, array $saved = []): array
    {
        $result = [];
        $used = [];
        foreach ($headers as $i => $header) {
            $norm = self::normalize($header);
            $target = '';
            if (isset($saved[$norm]) && ($saved[$norm] === '' || isset(self::FIELDS[$saved[$norm]]))) {
                $target = $saved[$norm];
            } else {
                foreach (self::FIELDS as $key => [, , $synonyms]) {
                    if ($key === 'attr') {
                        continue;
                    }
                    if (in_array($norm, array_map([self::class, 'normalize'], $synonyms), true) || $norm === self::normalize(str_replace(' *', '', self::FIELDS[$key][0]))) {
                        $target = $key;
                        break;
                    }
                }
                if ($target === '' && in_array($norm, array_map([self::class, 'normalize'], self::FIELDS['attr'][2]), true)) {
                    $target = 'attr';
                }
            }
            // Un champ cible unique ne peut être affecté qu'une fois (sauf attributs libres).
            if ($target !== '' && $target !== 'attr' && isset($used[$target])) {
                $target = '';
            }
            if ($target !== '') {
                $used[$target] = true;
            }
            $result[$i] = $target;
        }

        return $result;
    }

    /**
     * Analyse (simulation) : ne modifie rien. Retourne le plan complet.
     *
     * @param list<string>          $headers
     * @param list<list<string>>    $rows
     * @param array<int, string>    $mapping index de colonne => champ cible
     * @param array<string, mixed>  $options on_existing (update|skip), default_type, default_unit, default_warehouse_id
     *
     * @return array{articles: list<array<string, mixed>>, summary: array<string, int>, errors: list<array{line: int, message: string}>, fatal: list<string>}
     */
    public function analyze(Company $company, array $headers, array $rows, array $mapping, array $options): array
    {
        $fatal = [];
        $targets = array_filter($mapping, static fn ($t) => $t !== '');
        $counts = array_count_values(array_filter($targets, static fn ($t) => $t !== 'attr'));
        foreach ($counts as $key => $n) {
            if ($n > 1) {
                $fatal[] = sprintf('Le champ « %s » est affecté à %d colonnes : une seule est autorisée.', self::FIELDS[$key][0], $n);
            }
        }
        if (!in_array('sku', $targets, true)) {
            $fatal[] = 'La colonne « Code article (SKU) » doit être mappée.';
        }
        $onExisting = ($options['on_existing'] ?? 'update') === 'skip' ? 'skip' : 'update';
        $defaultType = ($options['default_type'] ?? 'stockable') === 'service' ? 'service' : 'stockable';
        $defaultUnit = mb_substr(trim((string) ($options['default_unit'] ?? 'u')) ?: 'u', 0, 20);
        $defaultWarehouse = null;
        $warehouses = [];
        foreach ($this->em->getRepository(Warehouse::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']) as $w) {
            $warehouses[mb_strtolower($w->code)] = $w;
            if (!empty($options['default_warehouse_id']) && $w->id === (int) $options['default_warehouse_id']) {
                $defaultWarehouse = $w;
            }
        }
        $defaultWarehouse ??= $warehouses ? reset($warehouses) : null;
        $suppliers = [];
        foreach ($this->em->getRepository(ThirdParty::class)->findBy(['company' => $company, 'type' => 'supplier']) as $s) {
            $suppliers[mb_strtolower($s->code)] = $s;
        }
        $defaultTax = (float) $company->defaultTaxRate;

        if ($fatal) {
            return ['articles' => [], 'summary' => $this->emptySummary(count($rows)), 'errors' => [], 'fatal' => $fatal];
        }

        $articles = [];
        $errors = [];
        $seenVariant = [];
        $newValues = [];
        foreach ($rows as $index => $row) {
            $line = $index + 2; // ligne 1 = en-têtes
            $get = static function (string $key) use ($mapping, $row): string {
                foreach ($mapping as $i => $t) {
                    if ($t === $key) {
                        return trim((string) ($row[$i] ?? ''));
                    }
                }

                return '';
            };
            $sku = $get('sku');
            if ($sku === '') {
                $errors[] = ['line' => $line, 'message' => 'Code article (SKU) vide.'];
                continue;
            }
            if (mb_strlen($sku) > 40) {
                $errors[] = ['line' => $line, 'message' => sprintf('SKU « %s » trop long (40 caractères maximum).', $sku)];
                continue;
            }
            $key = mb_strtolower($sku);
            if (!isset($articles[$key])) {
                $articles[$key] = [
                    'sku' => $sku, 'line' => $line, 'lines' => [], 'errors' => [], 'warnings' => [],
                    'data' => [], 'variants' => [], 'stock' => [], 'action' => 'create', 'attr_names' => [],
                ];
            }
            $a = &$articles[$key];
            $a['lines'][] = $line;

            // Données article : la première valeur non vide rencontrée l'emporte.
            $scalar = [
                'name' => ['name', 200], 'description' => ['description', 5000], 'category' => ['category', 80],
                'barcode' => ['barcode', 80],
            ];
            foreach ($scalar as $field => [, $max]) {
                $v = $get($field);
                if ($v !== '' && !isset($a['data'][$field])) {
                    if (mb_strlen($v) > $max) {
                        $a['errors'][] = sprintf('Ligne %d : « %s » dépasse %d caractères.', $line, self::FIELDS[$field][0], $max);
                    } else {
                        $a['data'][$field] = $v;
                    }
                }
            }
            if (($v = $get('unit')) !== '' && !isset($a['data']['unit'])) {
                $a['data']['unit'] = mb_substr($v, 0, 20);
            }
            foreach (['purchase_cost' => 'Prix d’achat', 'sale_price' => 'Prix de vente', 'min_stock' => 'Seuil minimum'] as $field => $label) {
                $v = $get($field);
                if ($v !== '' && !isset($a['data'][$field])) {
                    $n = $this->number($v);
                    if ($n === null || $n < 0) {
                        $a['errors'][] = sprintf('Ligne %d : %s invalide (« %s »).', $line, $label, $v);
                    } else {
                        $a['data'][$field] = $n;
                    }
                }
            }
            if (($v = $get('tax_rate')) !== '' && !isset($a['data']['tax_rate'])) {
                $n = $this->number(str_replace('%', '', $v));
                if ($n === null || $n < 0 || $n > 100) {
                    $a['errors'][] = sprintf('Ligne %d : TVA invalide (« %s »).', $line, $v);
                } else {
                    $a['data']['tax_rate'] = $n;
                }
            }
            if (($v = $get('type')) !== '' && !isset($a['data']['type'])) {
                $a['data']['type'] = preg_match('/serv|prest|خدم/iu', $v) === 1 ? 'service' : 'stockable';
            }
            if (($v = $get('tracking')) !== '' && !isset($a['data']['tracking'])) {
                $norm = self::normalize($v);
                $a['data']['tracking'] = str_contains($norm, 'ser') ? 'serial' : (str_contains($norm, 'lot') ? 'lot' : 'none');
            }
            if (($v = $get('valuation')) !== '' && !isset($a['data']['valuation'])) {
                $norm = self::normalize($v);
                if (in_array($norm, ['standard', 'fifo', 'cump'], true)) {
                    $a['data']['valuation'] = $norm;
                } else {
                    $a['warnings'][] = sprintf('Ligne %d : valorisation « %s » ignorée (standard, fifo ou cump).', $line, $v);
                }
            }
            if (($v = $get('active')) !== '' && !isset($a['data']['active'])) {
                $b = $this->bool($v);
                if ($b === null) {
                    $a['warnings'][] = sprintf('Ligne %d : valeur « Actif » non reconnue (« %s »), article laissé actif.', $line, $v);
                } else {
                    $a['data']['active'] = $b;
                }
            }
            if (($v = $get('supplier_code')) !== '' && !isset($a['data']['supplier_id'])) {
                $supplier = $suppliers[mb_strtolower($v)] ?? null;
                if ($supplier) {
                    $a['data']['supplier_id'] = $supplier->id;
                } else {
                    $a['warnings'][] = sprintf('Ligne %d : fournisseur « %s » introuvable (champ ignoré).', $line, $v);
                }
            }

            // Variante.
            $attrs = [];
            foreach ($mapping as $i => $t) {
                $val = trim((string) ($row[$i] ?? ''));
                if ($val === '') {
                    continue;
                }
                if (isset(self::ATTR_LABELS[$t])) {
                    $attrs[self::ATTR_LABELS[$t]] = $val;
                } elseif ($t === 'attr') {
                    $attrs[trim($headers[$i] ?? 'Attribut')] = $val;
                }
            }
            // Harmonise Taille / Couleur avec le référentiel ; les valeurs inconnues sont signalées puis créées à l'import.
            foreach ($attrs as $axis => $val) {
                if ($axis === AttributeService::SIZE || $axis === AttributeService::COLOR) {
                    $canon = $this->attributeValues->canonical($company, $axis, $val);
                    if ($canon !== null) {
                        $attrs[$axis] = $canon;
                    } else {
                        $warnKey = 'new:'.$axis.':'.mb_strtolower($val);
                        if (!isset($newValues[$warnKey])) {
                            $newValues[$warnKey] = true;
                            $a['warnings'][] = sprintf('%s « %s » absente du référentiel : elle sera ajoutée.', $axis, $val);
                        }
                    }
                }
            }
            $variantSku = $get('variant_sku');
            $hasVariant = $variantSku !== '' || $attrs;
            $stockQty = null;
            if (($v = $get('stock_qty')) !== '') {
                $stockQty = $this->number($v);
                if ($stockQty === null || $stockQty < 0) {
                    $a['errors'][] = sprintf('Ligne %d : quantité de stock invalide (« %s »).', $line, $v);
                    $stockQty = null;
                }
            }
            $warehouse = $defaultWarehouse;
            if (($w = $get('warehouse_code')) !== '') {
                $warehouse = $warehouses[mb_strtolower($w)] ?? null;
                if (!$warehouse) {
                    $a['warnings'][] = sprintf('Ligne %d : dépôt « %s » introuvable, stock initial ignoré.', $line, $w);
                    $stockQty = null;
                }
            }
            if ($hasVariant) {
                if ($variantSku === '') {
                    $variantSku = $sku.'-'.implode('-', array_map(fn ($axis, $x) => $this->attributeValues->find($company, (string) $axis, (string) $x)?->code ?? self::slug((string) $x), array_keys($attrs), array_values($attrs)));
                }
                if (mb_strlen($variantSku) > 60) {
                    $a['errors'][] = sprintf('Ligne %d : SKU variante « %s » trop long (60 caractères maximum).', $line, $variantSku);
                } else {
                    $vk = $key.'|'.mb_strtolower($variantSku);
                    if (isset($seenVariant[$vk])) {
                        $a['errors'][] = sprintf('Ligne %d : variante « %s » en double (déjà ligne %d).', $line, $variantSku, $seenVariant[$vk]);
                    } else {
                        $seenVariant[$vk] = $line;
                        $variant = ['sku' => $variantSku, 'line' => $line, 'attributes' => $attrs, 'name' => $get('variant_name') ?: null, 'barcode' => $get('variant_barcode') ?: null, 'sale_price' => null, 'purchase_cost' => null, 'stock' => ($stockQty !== null && $warehouse) ? ['qty' => $stockQty, 'warehouse' => $warehouse->code] : null];
                        foreach (['variant_sale_price' => 'sale_price', 'variant_purchase_cost' => 'purchase_cost'] as $src => $dst) {
                            if (($v = $get($src)) !== '') {
                                $n = $this->number($v);
                                if ($n === null || $n < 0) {
                                    $a['errors'][] = sprintf('Ligne %d : prix variante invalide (« %s »).', $line, $v);
                                } else {
                                    $variant[$dst] = $n;
                                }
                            }
                        }
                        $a['variants'][] = $variant;
                        foreach (array_keys($attrs) as $name) {
                            if (!in_array($name, $a['attr_names'], true)) {
                                $a['attr_names'][] = $name;
                            }
                        }
                    }
                }
            } elseif ($stockQty !== null && $warehouse && !isset($a['stock']['qty'])) {
                $a['stock'] = ['qty' => $stockQty, 'warehouse' => $warehouse->code];
            }
            unset($a);
        }

        // Rapprochement avec l'existant et contrôles de cohérence.
        $summary = $this->emptySummary(count($rows));
        $summary['errors'] = count($errors);
        $existingBarcodes = [];
        foreach ($this->em->getRepository(Product::class)->findBy(['company' => $company]) as $p) {
            if ($p->barcode) {
                $existingBarcodes[mb_strtolower($p->barcode)] = $p->sku;
            }
        }
        foreach ($articles as $key => &$a) {
            /** @var Product|null $existing */
            $existing = $this->em->getRepository(Product::class)->findOneBy(['company' => $company, 'sku' => $a['sku']]);
            if (!$existing) {
                // Recherche insensible à la casse.
                $existing = $this->em->createQueryBuilder()->select('p')->from(Product::class, 'p')
                    ->andWhere('p.company = :c')->andWhere('LOWER(p.sku) = :s')
                    ->setParameter('c', $company)->setParameter('s', $key)->setMaxResults(1)->getQuery()->getOneOrNullResult();
            }
            $a['existing_id'] = $existing?->id;
            if ($existing) {
                $a['sku'] = $existing->sku;
                $a['action'] = $onExisting === 'skip' ? 'skip' : 'update';
            } else {
                $a['action'] = 'create';
                if (empty($a['data']['name'])) {
                    $a['errors'][] = 'Désignation obligatoire pour créer un nouvel article.';
                }
                $a['data']['type'] ??= $defaultType;
                $a['data']['unit'] ??= $defaultUnit;
                $a['data']['tax_rate'] ??= $defaultTax;
            }
            if (!empty($a['data']['barcode']) && isset($existingBarcodes[mb_strtolower($a['data']['barcode'])]) && mb_strtolower($existingBarcodes[mb_strtolower($a['data']['barcode'])]) !== $key) {
                $a['warnings'][] = sprintf('Code-barres %s déjà utilisé par l’article %s.', $a['data']['barcode'], $existingBarcodes[mb_strtolower($a['data']['barcode'])]);
            }
            $type = $a['data']['type'] ?? ($existing?->type ?? $defaultType);
            if ($type === 'service' && ($a['variants'] || $a['stock'])) {
                $a['warnings'][] = 'Article de type service : variantes et stock initial ignorés.';
                $a['variants'] = [];
                $a['stock'] = [];
            }
            $tracking = $a['data']['tracking'] ?? ($existing?->tracking ?? 'none');
            if ($tracking !== 'none') {
                $hasStock = $a['stock'] || array_filter($a['variants'], static fn ($v) => $v['stock']);
                if ($hasStock) {
                    $a['warnings'][] = 'Article suivi par lot/série : stock initial non importé (utilisez « Entrée de stock / lot »).';
                    $a['stock'] = [];
                    foreach ($a['variants'] as &$v) {
                        $v['stock'] = null;
                    }
                    unset($v);
                }
            }
            // Variantes existantes.
            foreach ($a['variants'] as &$v) {
                $v['action'] = 'create';
                if ($existing) {
                    $ev = $this->em->getRepository(ProductVariant::class)->findOneBy(['product' => $existing, 'sku' => $v['sku']]);
                    if ($ev) {
                        $v['action'] = $onExisting === 'skip' ? 'skip' : 'update';
                        $v['existing_id'] = $ev->id;
                    }
                }
            }
            unset($v);
            if ($a['errors']) {
                ++$summary['articles_error'];
            } else {
                ++$summary['articles_'.$a['action']];
                foreach ($a['variants'] as $v) {
                    ++$summary['variants_'.$v['action']];
                }
            }
            $summary['warnings'] += count($a['warnings']);
        }
        unset($a);
        $summary['articles'] = count($articles);

        return ['articles' => array_values($articles), 'summary' => $summary, 'errors' => $errors, 'fatal' => []];
    }

    /**
     * Applique le plan : crée/met à jour les articles et variantes sans erreur, dans une transaction.
     *
     * @param array{articles: list<array<string, mixed>>, summary: array<string, int>, errors: list<array{line: int, message: string}>, fatal: list<string>} $plan
     *
     * @return array<string, int>
     */
    public function execute(Company $company, User $user, array $plan, string $filename): array
    {
        $done = ['articles_created' => 0, 'articles_updated' => 0, 'articles_skipped' => 0, 'articles_rejected' => 0, 'variants_created' => 0, 'variants_updated' => 0, 'stock_movements' => 0];
        $warehouses = [];
        foreach ($this->em->getRepository(Warehouse::class)->findBy(['company' => $company]) as $w) {
            $warehouses[$w->code] = $w;
        }

        $this->em->wrapInTransaction(function () use ($company, $user, $plan, &$done, $warehouses): void {
            foreach ($plan['articles'] as $a) {
                if ($a['errors']) {
                    ++$done['articles_rejected'];
                    continue;
                }
                if ($a['action'] === 'skip') {
                    ++$done['articles_skipped'];
                    continue;
                }
                $d = $a['data'];
                /** @var Product|null $product */
                $product = $a['action'] === 'update' ? $this->em->getRepository(Product::class)->find($a['existing_id']) : null;
                $isNew = $product === null;
                if ($isNew) {
                    $product = new Product();
                    $product->company = $company;
                    $product->sku = $a['sku'];
                    $product->valuationMethod = $company->defaultValuationMethod;
                    $this->em->persist($product);
                }
                if (isset($d['name'])) {
                    $product->name = $d['name'];
                }
                foreach (['description', 'category', 'barcode', 'type', 'unit', 'tracking'] as $f) {
                    if (isset($d[$f])) {
                        $product->$f = $d[$f];
                    }
                }
                if (isset($d['valuation'])) {
                    $product->valuationMethod = $d['valuation'];
                }
                foreach (['purchase_cost' => 'purchaseCost', 'sale_price' => 'salePrice', 'min_stock' => 'minStock'] as $src => $prop) {
                    if (isset($d[$src])) {
                        $product->$prop = number_format((float) $d[$src], 3, '.', '');
                    }
                }
                if (isset($d['tax_rate'])) {
                    $product->taxRate = number_format((float) $d['tax_rate'], 2, '.', '');
                }
                if (isset($d['active'])) {
                    $product->active = (bool) $d['active'];
                }
                if (isset($d['supplier_id'])) {
                    $product->supplierId = (int) $d['supplier_id'];
                }
                if ($a['variants']) {
                    $product->hasVariants = true;
                    $names = array_values((array) ($product->variantAttributes ?? []));
                    foreach ($a['attr_names'] as $n) {
                        if (!in_array($n, $names, true)) {
                            $names[] = $n;
                        }
                    }
                    $product->variantAttributes = $names ?: null;
                }
                $this->em->flush();
                $isNew ? ++$done['articles_created'] : ++$done['articles_updated'];

                $newStock = [];
                if ($isNew && $a['stock'] && $product->isStockable() && isset($warehouses[$a['stock']['warehouse']]) && $a['stock']['qty'] > 0) {
                    $newStock[] = [$product, null, $warehouses[$a['stock']['warehouse']], (float) $a['stock']['qty']];
                }
                foreach ($a['variants'] as $v) {
                    if ($v['action'] === 'skip') {
                        continue;
                    }
                    $variant = $v['action'] === 'update' ? $this->em->getRepository(ProductVariant::class)->find($v['existing_id']) : null;
                    $vNew = $variant === null;
                    if ($vNew) {
                        $variant = new ProductVariant();
                        $variant->company = $company;
                        $variant->product = $product;
                        $variant->sku = $v['sku'];
                        $this->em->persist($variant);
                    }
                    if ($v['name'] !== null) {
                        $variant->name = $v['name'];
                    }
                    foreach ($v['attributes'] as $axis => $val) {
                        if (($axis === AttributeService::SIZE || $axis === AttributeService::COLOR) && $this->attributeValues->find($company, $axis, (string) $val) === null) {
                            $this->attributeValues->add($company, $axis, (string) $val);
                        }
                    }
                    if ($v['attributes']) {
                        $variant->attributes = array_merge((array) ($variant->attributes ?? []), $v['attributes']);
                    }
                    if ($v['barcode'] !== null) {
                        $variant->barcode = mb_substr($v['barcode'], 0, 80);
                    }
                    if ($v['sale_price'] !== null) {
                        $variant->salePrice = number_format((float) $v['sale_price'], 3, '.', '');
                    }
                    if ($v['purchase_cost'] !== null) {
                        $variant->purchaseCost = number_format((float) $v['purchase_cost'], 3, '.', '');
                    }
                    $this->em->flush();
                    $vNew ? ++$done['variants_created'] : ++$done['variants_updated'];
                    if ($vNew && $v['stock'] && $product->isStockable() && isset($warehouses[$v['stock']['warehouse']]) && $v['stock']['qty'] > 0) {
                        $newStock[] = [$product, $variant, $warehouses[$v['stock']['warehouse']], (float) $v['stock']['qty']];
                    }
                }
                foreach ($newStock as [$p, $variant, $warehouse, $qty]) {
                    $cost = $variant && $variant->purchaseCost !== null ? (float) $variant->purchaseCost : (float) $p->purchaseCost;
                    $this->stock->move($p, $warehouse, $qty, 'initial', 'IMPORT', 'Stock initial (import)', $user, $company, $cost, 'import', null, 0.0, $variant);
                    ++$done['stock_movements'];
                }
                $this->em->flush();
            }
        });

        $this->audit->log('import', 'product', null, sprintf('Import d’articles « %s » : %d créés, %d mis à jour, %d variantes, %d rejetés', $filename, $done['articles_created'], $done['articles_updated'], $done['variants_created'] + $done['variants_updated'], $done['articles_rejected']), $done + ['file' => $filename]);

        return $done;
    }

    /** @return array<string, int> */
    private function emptySummary(int $rows): array
    {
        return ['rows' => $rows, 'articles' => 0, 'articles_create' => 0, 'articles_update' => 0, 'articles_skip' => 0, 'articles_error' => 0, 'variants_create' => 0, 'variants_update' => 0, 'variants_skip' => 0, 'warnings' => 0, 'errors' => 0];
    }

    /** Nombre tolérant : « 1 234,56 », « 1.234,56 », « 12,5 € », « 12.5 ». */
    public function number(string $raw): ?float
    {
        $s = preg_replace('/[^\d,.\-]/u', '', str_replace(["\u{00A0}", ' '], '', $raw)) ?? '';
        if ($s === '' || $s === '-' || substr_count($s, '-') > 1 || (str_contains($s, '-') && !str_starts_with($s, '-'))) {
            return null;
        }
        $comma = strrpos($s, ',');
        $dot = strrpos($s, '.');
        if ($comma !== false && $dot !== false) {
            $s = $comma > $dot ? str_replace('.', '', $s) : str_replace(',', '', $s);
            $s = str_replace(',', '.', $s);
        } elseif ($comma !== false) {
            $s = substr_count($s, ',') > 1 ? str_replace(',', '', $s) : str_replace(',', '.', $s);
        } elseif (substr_count($s, '.') > 1) {
            $s = str_replace('.', '', $s);
        }

        return is_numeric($s) ? (float) $s : null;
    }

    private function bool(string $raw): ?bool
    {
        $n = self::normalize($raw);
        if (in_array($n, ['1', 'oui', 'o', 'yes', 'y', 'true', 'vrai', 'actif', 'active', 'x', 'نعم'], true)) {
            return true;
        }
        if (in_array($n, ['0', 'non', 'n', 'no', 'false', 'faux', 'inactif', 'inactive', 'archive', 'لا'], true)) {
            return false;
        }

        return null;
    }
}
