<?php

namespace App\Service;

/**
 * Compréhension de questions en français vers un rapport du Centre de rapports (règles et mots-clés, sans service externe).
 * Exemple : « bénéfice par article cette année » → rapport « Bénéfice », regroupé par article, du 1er janvier à aujourd'hui.
 */
class QueryAssistantService
{
    /** @return ?array{route: string, params: array<string, string>, explain: string} */
    public function interpret(string $question, ?\DateTimeImmutable $now = null): ?array
    {
        $q = $this->norm($question);
        if ($q === '') {
            return null;
        }
        $now ??= new \DateTimeImmutable('today');

        foreach ([
            'app_insights' => ['tab' => 'risk', 'k' => ['risque', 'impaye probable', 'mauvais payeur']],
        ] as $route => $def) {
            foreach ($def['k'] as $k) {
                if (str_contains($q, $k)) {
                    return ['route' => $route, 'params' => ['tab' => $def['tab']], 'explain' => 'Score de risque d’impayé par client.'];
                }
            }
        }
        foreach (['previsi' => 'forecast', 'reapprovision' => 'forecast', 'a commander' => 'forecast', 'anomal' => 'anomalies', 'suspect' => 'anomalies', 'resume' => 'summary', 'bilan' => 'summary'] as $k => $tab) {
            if (str_contains($q, $k)) {
                return ['route' => 'app_insights', 'params' => ['tab' => $tab], 'explain' => 'Onglet « '.$tab.' » de l’assistant.'];
            }
        }

        $report = null;
        foreach ([
            'sales_profit' => ['benefice', 'marge', 'profit', 'rentabilite'],
            'stock_capital' => ['capital', 'valeur du stock', 'valeur de stock', 'immobilis'],
            'stock_movements' => ['mouvement'],
            'transfers' => ['transfert'],
            'purchases' => ['achat', 'fournisseur'],
            'stock_status' => ['stock', 'disponible', 'rupture', 'inventaire'],
            'sales_revenue' => ['chiffre', 'ca ', ' ca', 'vente', 'facture', 'client'],
        ] as $key => $words) {
            foreach ($words as $w) {
                if (str_contains(' '.$q.' ', $w)) {
                    $report = $key;
                    break 2;
                }
            }
        }
        if (!$report) {
            return null;
        }
        $groups = ['par client' => 'customer', 'par article' => 'product', 'par produit' => 'product', 'par categorie' => 'category', 'par marque' => 'brand', 'par commercial' => 'owner', 'par vendeur' => 'owner', 'par depot' => 'warehouse', 'par mois' => 'month', 'par fournisseur' => 'supplier', 'par type' => 'type', 'par utilisateur' => 'user', 'par statut' => 'status'];
        if ($report === 'purchases') {
            $groups['par client'] = 'supplier';
        }
        $group = null;
        foreach ($groups as $k => $g) {
            if (str_contains($q, $k)) {
                $group = $g;
                break;
            }
        }
        [$from, $to, $label] = $this->period($q, $now);
        $params = [];
        if ($group) {
            $params['group'] = $group;
        }
        if ($from) {
            $params['from'] = $from->format('Y-m-d');
            $params['to'] = $to->format('Y-m-d');
        }
        if ($report === 'purchases' && str_contains($q, 'receptionn')) {
            $params['source'] = 'receipt';
        }
        $names = ['sales_profit' => 'Bénéfice', 'stock_capital' => 'Capital de stock', 'stock_movements' => 'Mouvements de stock', 'transfers' => 'Transferts', 'purchases' => 'Achats', 'stock_status' => 'État du stock', 'sales_revenue' => 'Chiffre d’affaires'];

        return ['route' => 'app_report_center', 'params' => ['key' => $report] + $params, 'explain' => sprintf('Rapport « %s »%s%s.', $names[$report], $group ? ', regroupé '.array_search($group, $groups, true) : '', $label ? ', '.$label : '')];
    }

    /** @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable, 2: ?string} */
    private function period(string $q, \DateTimeImmutable $now): array
    {
        if (preg_match('/(\d+) derniers? jours/', $q, $m)) {
            return [$now->modify('-'.((int) $m[1] - 1).' days'), $now, 'sur les '.(int) $m[1].' derniers jours'];
        }
        return match (true) {
            str_contains($q, 'aujourd') => [$now, $now, 'aujourd’hui'],
            str_contains($q, 'hier') => [$now->modify('-1 day'), $now->modify('-1 day'), 'hier'],
            str_contains($q, 'semaine derniere') => [$now->modify('monday last week'), $now->modify('sunday last week'), 'la semaine dernière'],
            str_contains($q, 'cette semaine') => [$now->modify('monday this week'), $now, 'cette semaine'],
            str_contains($q, 'mois dernier') => [$now->modify('first day of last month'), $now->modify('last day of last month'), 'le mois dernier'],
            str_contains($q, 'ce mois') => [$now->modify('first day of this month'), $now, 'ce mois-ci'],
            str_contains($q, 'trimestre') => [$now->setDate((int) $now->format('Y'), intdiv((int) $now->format('n') - 1, 3) * 3 + 1, 1), $now, 'ce trimestre'],
            str_contains($q, 'annee derniere') => [$now->setDate((int) $now->format('Y') - 1, 1, 1), $now->setDate((int) $now->format('Y') - 1, 12, 31), 'l’année dernière'],
            str_contains($q, 'cette annee') || str_contains($q, 'annee en cours') => [$now->setDate((int) $now->format('Y'), 1, 1), $now, 'cette année'],
            default => [null, null, null],
        };
    }

    private function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ù' => 'u', 'û' => 'u', 'ç' => 'c', '’' => "'"]);

        return $s;
    }
}
