<?php

namespace App\Controller;

use App\Entity\AttributeValue;
use App\Entity\Product;
use App\Service\AccessService;
use App\Service\AttributeService;
use App\Service\AuditService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Référentiel tailles / couleurs et générateur de matrice de variantes. */
class AttributeController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly AttributeService $attributes,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/produits/attributs', name: 'app_attributes', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('product.view');
        $company = $this->company();
        $canManage = $this->permissions->can($this->currentUser(), 'product.manage');
        if ($request->isMethod('POST')) {
            $this->denyPerm('product.manage');
            $this->checkCsrf($request);
            try {
                $op = (string) $request->request->get('op', '');
                if ($op === 'presets') {
                    $n = $this->attributes->loadPresets($company);
                    $this->addFlash('success', sprintf('%d valeur(s) usuelle(s) ajoutée(s).', $n));
                } elseif ($op === 'add') {
                    $axis = (string) $request->request->get('attribute', '');
                    if ($axis === '__custom') {
                        $axis = (string) $request->request->get('custom_attribute', '');
                    }
                    // Plusieurs valeurs séparées par virgule / saut de ligne.
                    $added = 0;
                    foreach (preg_split('/[\r\n,;]+/', (string) $request->request->get('values', '')) ?: [] as $raw) {
                        if (trim($raw) !== '') {
                            $this->attributes->add($company, $axis, $raw, null, trim((string) $request->request->get('hex', '')) ?: null);
                            ++$added;
                        }
                    }
                    if ($added === 0) {
                        throw new \DomainException('Saisissez au moins une valeur.');
                    }
                    $this->addFlash('success', sprintf('%d valeur(s) ajoutée(s) à « %s ».', $added, $axis));
                } else {
                    $item = $this->em->getRepository(AttributeValue::class)->find((int) $request->request->get('id', 0));
                    if (!$item || $item->company?->id !== $company->id) {
                        throw new \DomainException('Valeur introuvable.');
                    }
                    if ($op === 'toggle') {
                        $item->active = !$item->active;
                    } elseif ($op === 'delete') {
                        $this->em->remove($item);
                    }
                    $this->em->flush();
                    $this->addFlash('success', $op === 'delete' ? 'Valeur supprimée (les variantes existantes sont conservées).' : 'Valeur mise à jour.');
                }
            } catch (\DomainException $e) {
                $this->addFlash('danger', $e->getMessage());
            }

            return $this->redirectToRoute('app_attributes');
        }
        $all = $this->attributes->all($company);
        // Axes personnalisés éventuels.
        $custom = $this->em->createQueryBuilder()->select('DISTINCT a.attribute')->from(AttributeValue::class, 'a')
            ->andWhere('a.company = :c')->setParameter('c', $company)->getQuery()->getSingleColumnResult();
        foreach ($custom as $axis) {
            $all[$axis] ??= array_values(array_filter($this->em->getRepository(AttributeValue::class)->findBy(['company' => $company, 'attribute' => $axis], ['position' => 'ASC'])));
        }

        return $this->renderPage('product/attributes.html.twig', ['groups' => $all, 'canManage' => $canManage], 'products');
    }

    #[Route('/produits/{id}/matrice', name: 'app_product_matrix', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function matrix(Request $request, int $id): Response
    {
        $this->denyPerm('product.manage');
        $company = $this->company();
        $product = $this->em->getRepository(Product::class)->find($id);
        if (!$product || $product->company?->id !== $company->id) {
            throw new NotFoundHttpException('Article introuvable.');
        }
        $error = null;
        $groups = $this->attributes->all($company, true);
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                $selection = [];
                foreach (array_keys($groups) as $axis) {
                    $selection[$axis] = array_map('intval', (array) ($request->request->all('v')[$axis] ?? []));
                }
                $price = trim(str_replace(',', '.', (string) $request->request->get('sale_price', '')));
                $cost = trim(str_replace(',', '.', (string) $request->request->get('purchase_cost', '')));
                if (($price !== '' && !is_numeric($price)) || ($cost !== '' && !is_numeric($cost))) {
                    throw new \DomainException('Prix invalide.');
                }
                $result = $this->attributes->generateMatrix($product, $company, $selection, $price !== '' ? (float) $price : null, $cost !== '' ? (float) $cost : null);
                $this->addFlash('success', sprintf('%d variante(s) créée(s), %d déjà existante(s) ignorée(s).', $result['created'], $result['skipped']));

                return $this->redirectToRoute('app_product_show', ['id' => $product->id]);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            }
        }
        $existing = [];
        foreach ($product->variants as $v) {
            $existing[] = $v->sku;
        }

        return $this->renderPage('product/matrix.html.twig', ['product' => $product, 'groups' => $groups, 'error' => $error, 'existing' => $existing], 'products');
    }
}
