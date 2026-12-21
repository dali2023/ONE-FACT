<?php

namespace App\Controller;

use App\Entity\PriceList;
use App\Entity\PriceListLine;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\ThirdParty;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\PriceResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Listes de prix de vente : par client / segment / tous, paliers de quantité, période, variantes. */
class PriceListController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly PriceResolver $resolver,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/produits/listes-prix', name: 'app_price_lists', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyPerm('product.view');
        $company = $this->company();
        $lists = $this->em->getRepository(PriceList::class)->findBy(['company' => $company], ['priority' => 'ASC', 'name' => 'ASC']);

        return $this->renderPage('price_list/index.html.twig', [
            'lists' => $lists,
            'today' => new \DateTimeImmutable('today'),
            'canManage' => $this->permissions->can($this->currentUser(), 'product.manage'),
            'strategies' => PriceResolver::STRATEGIES,
            'form' => $this->formData($company),
        ], 'products');
    }

    #[Route('/produits/listes-prix/enregistrer', name: 'app_price_list_save', methods: ['POST'])]
    #[Route('/produits/listes-prix/{id}/enregistrer', name: 'app_price_list_update', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function save(Request $request, ?int $id = null): Response
    {
        $this->denyPerm('product.manage');
        $this->checkCsrf($request);
        $company = $this->company();
        try {
            if ($id !== null) {
                $list = $this->findList($id);
            } else {
                $list = new PriceList();
                $list->company = $company;
            }
            $r = $request->request;
            $code = strtoupper(trim((string) $r->get('code', '')));
            $name = trim((string) $r->get('name', ''));
            if ($name === '') {
                throw new \DomainException('Le nom de la liste est obligatoire.');
            }
            if ($code === '') {
                $code = 'PL-'.strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
            }
            if (!preg_match('/^[A-Z0-9_-]{1,30}$/', $code)) {
                throw new \DomainException('Code invalide (lettres, chiffres, - et _ ; 30 caractères max).');
            }
            $dup = $this->em->getRepository(PriceList::class)->findOneBy(['company' => $company, 'code' => $code]);
            if ($dup && $dup->id !== $list->id) {
                throw new \DomainException('Ce code de liste existe déjà.');
            }
            $scope = (string) $r->get('scope', 'all');
            if (!isset(PriceList::SCOPES[$scope])) {
                throw new \DomainException('Périmètre invalide.');
            }
            $list->thirdParty = null;
            $list->customerCategory = null;
            if ($scope === 'customer') {
                $tp = $this->em->getRepository(ThirdParty::class)->find((int) $r->get('third_party_id', 0));
                if (!$tp || $tp->company?->id !== $company->id) {
                    throw new \DomainException('Choisissez le client concerné.');
                }
                $list->thirdParty = $tp;
            } elseif ($scope === 'category') {
                $cat = trim((string) $r->get('customer_category', ''));
                if ($cat === '') {
                    throw new \DomainException('Indiquez la catégorie ou le segment de clients.');
                }
                $list->customerCategory = mb_substr($cat, 0, 80);
            }
            $from = $this->parseDate((string) $r->get('valid_from', ''));
            $to = $this->parseDate((string) $r->get('valid_to', ''));
            if ($from && $to && $to < $from) {
                throw new \DomainException('La fin de validité précède le début.');
            }
            $list->code = $code;
            $list->name = mb_substr($name, 0, 140);
            $list->scope = $scope;
            $list->priority = max(1, min(9999, (int) $r->get('priority', 100)));
            $list->validFrom = $from;
            $list->validTo = $to;
            $list->active = $r->getBoolean('active', true);
            $this->em->persist($list);
            $this->em->flush();
            $this->audit->log($id === null ? 'create' : 'update', 'price_list', $list->id, sprintf('%s de la liste de prix %s', $id === null ? 'Création' : 'Modification', $list->name), ['scope' => $scope, 'priority' => $list->priority]);
            $this->addFlash('success', 'Liste de prix enregistrée.');

            return $this->redirectToRoute('app_price_list_show', ['id' => $list->id]);
        } catch (\DomainException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $id ? $this->redirectToRoute('app_price_list_show', ['id' => $id]) : $this->redirectToRoute('app_price_lists');
        }
    }

    #[Route('/produits/listes-prix/{id}', name: 'app_price_list_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): Response
    {
        $this->denyPerm('product.view');
        $company = $this->company();
        $list = $this->findList($id);
        $products = $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']);

        return $this->renderPage('price_list/show.html.twig', [
            'list' => $list,
            'products' => $products,
            'today' => new \DateTimeImmutable('today'),
            'canManage' => $this->permissions->can($this->currentUser(), 'product.manage'),
            'form' => $this->formData($company),
        ], 'products');
    }

    #[Route('/produits/listes-prix/{id}/action', name: 'app_price_list_action', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function action(Request $request, int $id): Response
    {
        $this->denyPerm('product.manage');
        $this->checkCsrf($request);
        $list = $this->findList($id);
        $op = (string) $request->request->get('op', '');
        try {
            switch ($op) {
                case 'toggle':
                    $list->active = !$list->active;
                    $this->audit->log('update', 'price_list', $list->id, sprintf('Liste de prix %s %s', $list->name, $list->active ? 'activée' : 'désactivée'));
                    $this->addFlash('success', $list->active ? 'Liste activée.' : 'Liste désactivée.');
                    break;
                case 'delete':
                    $this->audit->log('delete', 'price_list', $list->id, sprintf('Suppression de la liste de prix %s (%d ligne(s))', $list->name, $list->lines->count()));
                    $this->em->remove($list);
                    $this->em->flush();
                    $this->addFlash('success', 'Liste supprimée.');

                    return $this->redirectToRoute('app_price_lists');
                case 'duplicate':
                    $copy = new PriceList();
                    $copy->company = $list->company;
                    $copy->name = mb_substr($list->name.' (copie)', 0, 140);
                    $copy->code = substr($list->code, 0, 24).'-'.strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                    $copy->scope = $list->scope;
                    $copy->customerCategory = $list->customerCategory;
                    $copy->thirdParty = $list->thirdParty;
                    $copy->priority = $list->priority;
                    $copy->active = false;
                    foreach ($list->lines as $l) {
                        $c = new PriceListLine();
                        $c->priceList = $copy;
                        $c->product = $l->product;
                        $c->variant = $l->variant;
                        $c->minQuantity = $l->minQuantity;
                        $c->price = $l->price;
                        $c->discountPercent = $l->discountPercent;
                        $copy->lines->add($c);
                    }
                    $this->em->persist($copy);
                    $this->em->flush();
                    $this->audit->log('create', 'price_list', $copy->id, sprintf('Duplication de la liste %s', $list->name));
                    $this->addFlash('success', 'Liste dupliquée (inactive : ajustez la période puis activez-la, par ex. pour préparer des prix futurs).');

                    return $this->redirectToRoute('app_price_list_show', ['id' => $copy->id]);
                case 'add_line':
                    $this->addLine($request, $list);
                    break;
                case 'delete_line':
                    $line = $this->em->getRepository(PriceListLine::class)->find((int) $request->request->get('line_id', 0));
                    if (!$line || $line->priceList?->id !== $list->id) {
                        throw new \DomainException('Ligne introuvable.');
                    }
                    $list->lines->removeElement($line);
                    $this->audit->log('update', 'price_list', $list->id, sprintf('Retrait de %s de la liste %s', $line->product?->sku, $list->name));
                    $this->addFlash('success', 'Ligne supprimée.');
                    break;
                default:
                    throw new \DomainException('Action inconnue.');
            }
            $this->em->flush();
        } catch (\DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('app_price_list_show', ['id' => $list->id]);
    }

    /** Simulateur : quel prix pour client / article / quantité / date ? Retourne la provenance. */
    #[Route('/api/catalog/price', name: 'api_catalog_price', methods: ['GET'])]
    public function quote(Request $request): Response
    {
        if (!$this->permissions->can($this->currentUser(), 'product.view')) {
            return $this->json(['error' => 'forbidden'], 403);
        }
        $company = $this->company();
        $product = $this->em->getRepository(Product::class)->find($this->inputInt($request, 'product_id'));
        if (!$product || $product->company?->id !== $company->id) {
            return $this->json(['error' => 'not_found'], 404);
        }
        $tp = $this->inputInt($request, 'third_party_id') ? $this->em->getRepository(ThirdParty::class)->find($this->inputInt($request, 'third_party_id')) : null;
        if ($tp && $tp->company?->id !== $company->id) {
            $tp = null;
        }
        $variant = $this->inputInt($request, 'variant_id') ? $this->em->getRepository(ProductVariant::class)->find($this->inputInt($request, 'variant_id')) : null;
        if ($variant && $variant->product?->id !== $product->id) {
            $variant = null;
        }
        $qty = max(0.001, (float) str_replace(',', '.', (string) $request->query->get('quantity', '1')));
        try {
            $date = $this->parseDate((string) $request->query->get('date', '')) ?? new \DateTimeImmutable();
        } catch (\DomainException) {
            return $this->json(['error' => 'invalid_date'], 400);
        }

        return $this->json($this->resolver->resolve($product, $tp, $qty, $variant, $date) + ['quantity' => $qty]);
    }

    private function addLine(Request $request, PriceList $list): void
    {
        $company = $this->company();
        $r = $request->request;
        $product = $this->em->getRepository(Product::class)->find((int) $r->get('product_id', 0));
        if (!$product || $product->company?->id !== $company->id) {
            throw new \DomainException('Choisissez un article.');
        }
        $variant = null;
        if ((int) $r->get('variant_id', 0) > 0) {
            $variant = $this->em->getRepository(ProductVariant::class)->find((int) $r->get('variant_id'));
            if (!$variant || $variant->product?->id !== $product->id) {
                throw new \DomainException('Variante invalide pour cet article.');
            }
        }
        $num = static fn (string $k): ?string => ($v = trim(str_replace([',', ' '], ['.', ''], (string) $r->get($k, '')))) === '' ? null : $v;
        $qty = $num('min_quantity') ?? '1';
        $price = $num('price');
        $disc = $num('discount_percent');
        foreach ([$qty, $price, $disc] as $v) {
            if ($v !== null && !is_numeric($v)) {
                throw new \DomainException('Valeur numérique invalide.');
            }
        }
        if ((float) $qty <= 0) {
            throw new \DomainException('La quantité minimale doit être positive.');
        }
        if ($price === null && $disc === null) {
            throw new \DomainException('Renseignez un prix unitaire ou une remise %.');
        }
        if ($price !== null && (float) $price < 0 || $disc !== null && ((float) $disc < 0 || (float) $disc > 100)) {
            throw new \DomainException('Prix négatif ou remise hors 0–100 %.');
        }
        // Mise à jour si palier identique déjà présent.
        $line = null;
        foreach ($list->lines as $l) {
            if ($l->product?->id === $product->id && $l->variant?->id === $variant?->id && abs((float) $l->minQuantity - (float) $qty) < 0.0005) {
                $line = $l;
            }
        }
        $line ??= new PriceListLine();
        $line->priceList = $list;
        $line->product = $product;
        $line->variant = $variant;
        $line->minQuantity = number_format((float) $qty, 3, '.', '');
        $line->price = $price !== null ? number_format((float) $price, 3, '.', '') : null;
        $line->discountPercent = $price === null && $disc !== null ? number_format((float) $disc, 2, '.', '') : null;
        if ($line->id === null) {
            $list->lines->add($line);
        }
        $this->audit->log('update', 'price_list', $list->id, sprintf('Tarif %s dans %s : %s dès %s', $product->sku, $list->name, $price !== null ? $price : $disc.' %', $qty));
        $this->addFlash('success', 'Tarif enregistré.');
    }

    private function findList(int $id): PriceList
    {
        $list = $this->em->getRepository(PriceList::class)->find($id);
        if (!$list || $list->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Liste de prix introuvable.');
        }

        return $list;
    }

    private function parseDate(string $raw): ?\DateTimeImmutable
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if (!$d) {
            throw new \DomainException('Date invalide.');
        }

        return $d;
    }

    /** @return array{customers: list<ThirdParty>, categories: list<string>} */
    private function formData($company): array
    {
        $customers = array_values(array_filter(
            $this->em->getRepository(ThirdParty::class)->findBy(['company' => $company], ['name' => 'ASC']),
            static fn (ThirdParty $t) => $t->isCustomer(),
        ));
        $cats = [];
        foreach ($customers as $c) {
            foreach ([$c->category, $c->segment] as $v) {
                if ($v) {
                    $cats[$v] = $v;
                }
            }
        }
        ksort($cats);

        return ['customers' => $customers, 'categories' => array_values($cats)];
    }
}
