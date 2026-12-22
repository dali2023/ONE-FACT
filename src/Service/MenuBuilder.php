<?php

namespace App\Service;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

class MenuBuilder
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
        private readonly TranslatorService $translator,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getMenu(): array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return [];
        }
        $path = $this->requestStack->getCurrentRequest()?->getPathInfo() ?? '/';

        $entries = [
            [
                'key' => 'dashboard', 'label' => 'Tableau de bord', 'icon' => 'layout-dashboard', 'path' => '/', 'permission' => 'dashboard.view',
            ],
            [
                'key' => 'analytics', 'label' => 'Tableau de bord avancé', 'icon' => 'chart-no-axes-combined', 'path' => '/analyse', 'permission' => 'report.view',
            ],
            [
                'key' => 'sales_targets', 'label' => 'Objectifs de CA', 'icon' => 'goal', 'path' => '/objectifs', 'permission' => 'sales.manage',
            ],
            [
                'key' => 'insights', 'label' => 'Assistant analytique', 'icon' => 'sparkles', 'path' => '/assistant', 'permission' => 'report.view',
            ],
            [
                'key' => 'notifications', 'label' => 'Notifications', 'icon' => 'bell-ring', 'path' => '/notifications', 'permission' => 'dashboard.view',
            ],
            [
                'key' => 'pos_group', 'label' => 'Caisse', 'icon' => 'store', 'permission' => 'sales.manage', 'children' => [
                    ['key' => 'pos', 'label' => 'Caisse & tickets', 'icon' => 'shopping-cart', 'path' => '/caisse', 'permission' => 'sales.manage'],
                    ['key' => 'loyalty', 'label' => 'Fidélité', 'icon' => 'gift', 'path' => '/caisse/fidelite', 'permission' => 'finance.view'],
                ],
            ],
            [
                'key' => 'approvals', 'label' => 'Approbations', 'icon' => 'stamp', 'path' => '/approbations', 'permission' => 'dashboard.view',
            ],
            [
                'key' => 'thirdparties', 'label' => 'Clients & prospects', 'icon' => 'users', 'path' => '/tiers', 'permission' => 'thirdparty.view',
            ],
            [
                'key' => 'products', 'label' => 'Catalogue', 'icon' => 'package', 'path' => '/produits', 'permission' => 'product.view',
            ],
            [
                'key' => 'crm', 'label' => 'CRM', 'icon' => 'target', 'permission' => 'crm.view', 'children' => [
                    ['key' => 'crm_pipeline', 'label' => 'Pipeline commercial', 'icon' => 'kanban', 'path' => '/crm/opportunites', 'permission' => 'crm.view'],
                    ['key' => 'crm_campaigns', 'label' => 'Campagnes', 'icon' => 'megaphone', 'path' => '/crm/campagnes', 'permission' => 'crm.view'],
                    ['key' => 'crm_competitors', 'label' => 'Concurrents', 'icon' => 'swords', 'path' => '/crm/concurrents', 'permission' => 'crm.view'],
                    ['key' => 'crm_activities', 'label' => 'Activités & tâches', 'icon' => 'calendar-check', 'path' => '/crm/activites', 'permission' => 'crm.view'],
                ],
            ],
            [
                'key' => 'sales', 'label' => 'Ventes', 'icon' => 'shopping-cart', 'permission' => 'sales.view', 'children' => [
                    ['key' => 'sales_quotes', 'label' => 'Devis', 'icon' => 'file-text', 'path' => '/ventes/devis', 'permission' => 'sales.view'],
                    ['key' => 'sales_orders', 'label' => 'Commandes clients', 'icon' => 'clipboard-list', 'path' => '/ventes/commandes', 'permission' => 'sales.view'],
                    ['key' => 'sales_deliveries', 'label' => 'Bons de livraison', 'icon' => 'truck', 'path' => '/ventes/livraisons', 'permission' => 'sales.view'],
                    ['key' => 'sales_invoices', 'label' => 'Factures', 'icon' => 'receipt-text', 'path' => '/ventes/factures', 'permission' => 'sales.view'],
                    ['key' => 'sales_invoicing', 'label' => 'Facturation regroupée', 'icon' => 'layers', 'path' => '/ventes/facturation', 'permission' => 'sales.validate'],
                    ['key' => 'sales_shipments', 'label' => 'Préparation & expédition', 'icon' => 'package-check', 'path' => '/ventes/expeditions', 'permission' => 'stock.view'],
                    ['key' => 'sales_contracts', 'label' => 'Contrats périodiques', 'icon' => 'repeat', 'path' => '/ventes/contrats', 'permission' => 'sales.view'],
                    ['key' => 'sales_credits', 'label' => 'Avoirs', 'icon' => 'file-minus', 'path' => '/ventes/avoirs', 'permission' => 'sales.view'],
                ],
            ],
            [
                'key' => 'purchases', 'label' => 'Achats', 'icon' => 'shopping-bag', 'permission' => 'purchase.view', 'children' => [
                    ['key' => 'replenishment', 'label' => 'Réapprovisionnement', 'icon' => 'refresh-cw', 'path' => '/achats/reapprovisionnement', 'permission' => 'purchase.view'],
                    ['key' => 'purchase_offers', 'label' => 'Offres fournisseurs', 'icon' => 'scale', 'path' => '/achats/offres', 'permission' => 'purchase.view'],
                    ['key' => 'purchase_requests', 'label' => 'Demandes d’achat', 'icon' => 'clipboard-pen', 'path' => '/achats/demandes', 'permission' => 'purchase.view'],
                    ['key' => 'supplier_invoices', 'label' => 'Factures fournisseurs', 'icon' => 'receipt', 'path' => '/achats/factures', 'permission' => 'purchase.view'],
                    ['key' => 'payables', 'label' => 'Échéances fournisseurs', 'icon' => 'calendar-clock', 'path' => '/achats/echeances', 'permission' => 'purchase.view'],
                    ['key' => 'purchase_orders', 'label' => 'Commandes fournisseurs', 'icon' => 'clipboard-list', 'path' => '/achats/commandes', 'permission' => 'purchase.view'],
                    ['key' => 'purchase_receipts', 'label' => 'Réceptions', 'icon' => 'package-check', 'path' => '/achats/receptions', 'permission' => 'purchase.view'],
                ],
            ],
            [
                'key' => 'stock', 'label' => 'Stocks', 'icon' => 'warehouse', 'permission' => 'stock.view', 'children' => [
                    ['key' => 'stock_levels', 'label' => 'État des stocks', 'icon' => 'boxes', 'path' => '/stocks', 'permission' => 'stock.view'],
                    ['key' => 'stock_movements', 'label' => 'Mouvements', 'icon' => 'arrow-left-right', 'path' => '/stocks/mouvements', 'permission' => 'stock.view'],
                    ['key' => 'stock_transfers', 'label' => 'Transferts', 'icon' => 'truck', 'path' => '/stocks/transferts', 'permission' => 'stock.view'],
                    ['key' => 'stock_inventories', 'label' => 'Inventaires', 'icon' => 'clipboard-check', 'path' => '/stocks/inventaires', 'permission' => 'stock.view'],
                    ['key' => 'stock_returns', 'label' => 'Retours', 'icon' => 'undo-2', 'path' => '/retours', 'permission' => 'stock.view'],
                    ['key' => 'stock_serials', 'label' => 'Numéros de série', 'icon' => 'scan-barcode', 'path' => '/stocks/series', 'permission' => 'stock.view'],
                    ['key' => 'stock_locations', 'label' => 'Emplacements', 'icon' => 'map-pin', 'path' => '/stocks/emplacements', 'permission' => 'stock.view'],
                    ['key' => 'stock_holds', 'label' => 'Quarantaine & blocages', 'icon' => 'shield-alert', 'path' => '/stocks/blocages', 'permission' => 'stock.view'],
                    ['key' => 'stock_lots', 'label' => 'Lots & péremption', 'icon' => 'badge-check', 'path' => '/stocks/lots', 'permission' => 'stock.view'],
                ],
            ],
            [
                'key' => 'finance', 'label' => 'Finance', 'icon' => 'wallet', 'permission' => 'finance.view', 'children' => [
                    ['key' => 'finance_payments', 'label' => 'Règlements', 'icon' => 'banknote', 'path' => '/finance/reglements', 'permission' => 'finance.view'],
                    ['key' => 'finance_receivables', 'label' => 'Échéances & relances', 'icon' => 'alarm-clock', 'path' => '/finance/echeances', 'permission' => 'finance.view'],
                    ['key' => 'finance_dunning', 'label' => 'Relances, litiges & promesses', 'icon' => 'siren', 'path' => '/finance/relances', 'permission' => 'finance.view'],
                    ['key' => 'commissions', 'label' => 'Commissions', 'icon' => 'percent', 'path' => '/finance/commissions', 'permission' => 'finance.view'],
                    ['key' => 'finance_bank', 'label' => 'Rapprochement bancaire', 'icon' => 'landmark', 'path' => '/finance/rapprochement', 'permission' => 'finance.view'],
                ],
            ],
            [
                'key' => 'reports', 'label' => 'Rapports & états', 'icon' => 'bar-chart-3', 'permission' => 'report.view', 'children' => [
                    ['key' => 'reports', 'label' => 'Synthèse', 'icon' => 'bar-chart-3', 'path' => '/rapports', 'permission' => 'report.view'],
                    ['key' => 'rc_sales', 'label' => 'Rapports vente', 'icon' => 'shopping-cart', 'path' => '/rapports/centre/sales_revenue', 'permission' => 'report.view'],
                    ['key' => 'rc_purchase', 'label' => 'Rapports achat', 'icon' => 'shopping-bag', 'path' => '/rapports/centre/purchases', 'permission' => 'report.view'],
                    ['key' => 'rc_transfer', 'label' => 'Rapports transfert', 'icon' => 'arrow-left-right', 'path' => '/rapports/centre/transfers', 'permission' => 'report.view'],
                    ['key' => 'rc_stock', 'label' => 'Rapports stock', 'icon' => 'boxes', 'path' => '/rapports/centre/stock_capital', 'permission' => 'report.view'],
                ],
            ],
            [
                'key' => 'admin', 'label' => 'Administration', 'icon' => 'settings', 'permissions' => ['admin.users', 'admin.settings', 'admin.audit'], 'children' => [
                    ['key' => 'admin_users', 'label' => 'Utilisateurs & rôles', 'icon' => 'shield-check', 'path' => '/admin/utilisateurs', 'permission' => 'admin.users'],
                    ['key' => 'admin_companies', 'label' => 'Sociétés & membres', 'icon' => 'building-2', 'path' => '/admin/societes', 'permission' => 'admin.users'],
                    ['key' => 'admin_settings', 'label' => 'Paramètres société', 'icon' => 'sliders-horizontal', 'path' => '/admin/parametres', 'permission' => 'admin.settings'],
                    ['key' => 'admin_currencies', 'label' => 'Devises & taux de change', 'icon' => 'coins', 'path' => '/admin/devises', 'permission' => 'admin.settings'],
                    ['key' => 'admin_referentials', 'label' => 'Référentiels', 'icon' => 'list-checks', 'path' => '/admin/referentiels', 'permission' => 'admin.settings'],
                    ['key' => 'admin_approvals', 'label' => 'Workflow d’approbation', 'icon' => 'stamp', 'path' => '/admin/approbations', 'permission' => 'admin.settings'],
                    ['key' => 'admin_emails', 'label' => 'Journal des e-mails', 'icon' => 'mail', 'path' => '/admin/emails', 'permission' => 'admin.settings'],
                    ['key' => 'admin_audit', 'label' => 'Journal d’audit', 'icon' => 'scroll-text', 'path' => '/admin/journal', 'permission' => 'admin.audit'],
                ],
            ],
        ];

        $menu = [];
        foreach ($entries as $entry) {
            if (isset($entry['children'])) {
                $children = [];
                foreach ($entry['children'] as $child) {
                    if (!$this->permissions->can($user, $child['permission'])) {
                        continue;
                    }
                    $child['active'] = $this->isActive($child['path'], $path);
                    $children[] = $child;
                }
                if (!$children) {
                    continue;
                }
                $entry['children'] = $children;
                $entry['active'] = in_array(true, array_column($children, 'active'), true);
            } else {
                if (!$this->permissions->can($user, $entry['permission'])) {
                    continue;
                }
                $entry['active'] = $this->isActive($entry['path'], $path);
            }
            $menu[] = $entry;
        }

        $__construct = null;
        return $this->applyTranslations($menu);
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private function applyTranslations(array $entries): array
    {
        foreach ($entries as &$entry) {
            if (isset($entry['label'])) {
                $entry['label'] = $this->translator->trans((string) $entry['label']);
            }
            if (isset($entry['children'])) {
                $entry['children'] = $this->applyTranslations($entry['children']);
            }
        }
        unset($entry);

        return $entries;
    }

    private function isActive(string $itemPath, string $currentPath): bool
    {
        if ($itemPath === '/') {
            return $currentPath === '/';
        }

        return $currentPath === $itemPath || str_starts_with($currentPath, $itemPath.'/');
    }
}
