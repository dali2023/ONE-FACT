<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Opportunity;
use App\Entity\Product;
use App\Entity\ThirdParty;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

class SearchService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PermissionService $permissions,
        private readonly AccessService $access,
        private readonly CompanyContext $companyContext,
    ) {
    }

    /**
     * @return array{thirdParties: list<ThirdParty>, products: list<Product>, documents: list<CommercialDocument>, opportunities: list<Opportunity>}
     */
    public function search(User $user, string $query, int $limit = 20): array
    {
        $result = ['thirdParties' => [], 'products' => [], 'documents' => [], 'opportunities' => []];
        $term = trim($query);
        $company = $this->companyContext->getCompany($user);
        if (mb_strlen($term) < 2 || !$company) {
            return $result;
        }
        $term = '%'.mb_strtolower(str_replace(['%', '_'], ['', ''], $term)).'%';
        $ownScope = $this->access->isScopedToOwn($user) ? $user : null;

        if ($this->permissions->can($user, 'thirdparty.view')) {
            $qb = $this->em->createQueryBuilder()->select('t')->from(ThirdParty::class, 't')
                ->andWhere('t.company = :company')
                ->andWhere('LOWER(t.name) LIKE :q OR LOWER(t.code) LIKE :q OR LOWER(COALESCE(t.email, \'\')) LIKE :q OR LOWER(COALESCE(t.city, \'\')) LIKE :q')
                ->setParameter('company', $company)->setParameter('q', $term)
                ->orderBy('t.name', 'ASC')->setMaxResults($limit);
            if ($ownScope) {
                $qb->andWhere('t.owner = :owner')->setParameter('owner', $ownScope);
            }
            $result['thirdParties'] = $qb->getQuery()->getResult();
        }

        if ($this->permissions->can($user, 'product.view')) {
            $qb = $this->em->createQueryBuilder()->select('p')->from(Product::class, 'p')
                ->andWhere('p.company = :company')
                ->andWhere('LOWER(p.name) LIKE :q OR LOWER(p.sku) LIKE :q OR LOWER(COALESCE(p.barcode, \'\')) LIKE :q OR LOWER(COALESCE(p.category, \'\')) LIKE :q OR EXISTS (SELECT 1 FROM App\Entity\ProductBarcode pb WHERE pb.product = p AND LOWER(pb.code) LIKE :q)')
                ->setParameter('company', $company)->setParameter('q', $term)
                ->orderBy('p.name', 'ASC')->setMaxResults($limit);
            $result['products'] = $qb->getQuery()->getResult();
        }

        $allowedTypes = [];
        if ($this->permissions->can($user, 'sales.view')) {
            $allowedTypes = array_merge($allowedTypes, ['quote', 'order', 'delivery', 'invoice', 'credit_note']);
        }
        if ($this->permissions->can($user, 'purchase.view')) {
            $allowedTypes = array_merge($allowedTypes, ['purchase_order', 'receipt']);
        }
        if ($allowedTypes) {
            $qb = $this->em->createQueryBuilder()->select('d', 't')->from(CommercialDocument::class, 'd')
                ->leftJoin('d.thirdParty', 't')
                ->andWhere('d.company = :company')
                ->andWhere('d.type IN (:types)')
                ->andWhere('LOWER(d.number) LIKE :q OR LOWER(COALESCE(d.reference, \'\')) LIKE :q OR LOWER(COALESCE(t.name, \'\')) LIKE :q')
                ->setParameter('company', $company)->setParameter('types', $allowedTypes)->setParameter('q', $term)
                ->orderBy('d.createdAt', 'DESC')->setMaxResults($limit);
            if ($ownScope) {
                $qb->andWhere('d.owner = :owner')->setParameter('owner', $ownScope);
            }
            $result['documents'] = $qb->getQuery()->getResult();
        }

        if ($this->permissions->can($user, 'crm.view')) {
            $qb = $this->em->createQueryBuilder()->select('o', 't')->from(Opportunity::class, 'o')
                ->leftJoin('o.thirdParty', 't')
                ->andWhere('o.company = :company')
                ->andWhere('LOWER(o.title) LIKE :q OR LOWER(COALESCE(t.name, \'\')) LIKE :q')
                ->setParameter('company', $company)->setParameter('q', $term)
                ->orderBy('o.updatedAt', 'DESC')->setMaxResults($limit);
            if ($ownScope) {
                $qb->andWhere('o.owner = :owner')->setParameter('owner', $ownScope);
            }
            $result['opportunities'] = $qb->getQuery()->getResult();
        }

        return $result;
    }
}
