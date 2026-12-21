<?php

namespace App\Service;

use App\Entity\User;

class PermissionService
{
    public function __construct(private readonly CompanyContext $companyContext)
    {
    }

    public const PERMISSION_LABELS = [
        'dashboard.view' => 'Tableau de bord',
        'thirdparty.view' => 'Consulter les tiers',
        'thirdparty.manage' => 'Gérer les tiers',
        'product.view' => 'Consulter le catalogue',
        'product.manage' => 'Gérer le catalogue',
        'crm.view' => 'Consulter le CRM',
        'crm.manage' => 'Gérer le CRM',
        'sales.view' => 'Consulter les ventes',
        'sales.manage' => 'Créer et modifier les ventes',
        'sales.validate' => 'Valider les pièces de vente',
        'sales.cancel' => 'Annuler une pièce',
        'purchase.view' => 'Consulter les achats',
        'purchase.manage' => 'Gérer les achats',
        'purchase.validate' => 'Valider commandes et réceptions',
        'purchase.approve' => 'Approuver les demandes d’achat',
        'approval.decide' => 'Décider des demandes d’approbation (montants, remises, annulations)',
        'stock.view' => 'Consulter les stocks',
        'stock.manage' => 'Gérer les stocks',
        'finance.view' => 'Consulter la finance',
        'finance.manage' => 'Encaisser et recouvrer',
        'report.view' => 'Consulter les rapports',
        'report.export' => 'Exporter les données',
        'admin.users' => 'Gérer les utilisateurs',
        'admin.settings' => 'Paramétrer la société',
        'admin.audit' => 'Consulter le journal d’audit',
    ];

    private const ROLE_PERMISSIONS = [
        'admin' => ['*'],
        'direction' => [
            'dashboard.view',
            'thirdparty.view', 'thirdparty.manage',
            'product.view', 'product.manage',
            'crm.view', 'crm.manage',
            'sales.view', 'sales.manage', 'sales.validate', 'sales.cancel',
            'purchase.view', 'purchase.approve', 'approval.decide', 'stock.view', 'stock.manage',
            'finance.view', 'report.view', 'report.export',
            'admin.audit',
        ],
        'commercial' => [
            'dashboard.view',
            'thirdparty.view', 'thirdparty.manage',
            'product.view',
            'crm.view', 'crm.manage',
            'sales.view', 'sales.manage', 'sales.validate', 'sales.cancel',
            'report.view',
        ],
        'achat' => [
            'dashboard.view',
            'thirdparty.view', 'thirdparty.manage',
            'product.view', 'product.manage',
            'purchase.view', 'purchase.manage', 'purchase.validate',
            'stock.view',
            'report.view',
        ],
        'stock' => [
            'dashboard.view',
            'product.view',
            'sales.view',
            'purchase.view',
            'stock.view', 'stock.manage',
            'report.view',
        ],
        'facturier' => [
            'dashboard.view',
            'thirdparty.view',
            'product.view',
            'sales.view', 'sales.validate',
            'finance.view', 'finance.manage',
            'report.view', 'report.export',
        ],
    ];

    public function can(?User $user, string $permission): bool
    {
        if (!$user || !$user->active) {
            return false;
        }
        $granted = self::ROLE_PERMISSIONS[$this->companyContext->getRole($user)] ?? [];
        if (in_array('*', $granted, true)) {
            return true;
        }
        if (!in_array($permission, $granted, true)) {
            return false;
        }
        // La direction et l'administration disposent des droits récupérables par périmètre.
        return true;
    }

    /** @return list<string> */
    public function permissionsForRole(string $role): array
    {
        $granted = self::ROLE_PERMISSIONS[$role] ?? [];
        if (in_array('*', $granted, true)) {
            return array_keys(self::PERMISSION_LABELS);
        }

        return $granted;
    }

    public function canOverrideControls(?User $user): bool
    {
        return $user !== null && in_array($this->companyContext->getRole($user), ['admin', 'direction'], true);
    }
}
