# ONE FACT — Analyse d'écarts vs Cahier des charges v1.0 (15/12/2026)

Méthode : lecture du code (`src/`, `templates/`, `config/`, `migrations/`), du README (§ Limites connues) et de `docs/RECETTE.md`, recoupée par recherche ciblée de chaque exigence. Pile réelle : Symfony 7.4 / Twig / SQLite (pas de SPA, pas de Redis/S3). Les tests n'ont pas pu être exécutés (pas de `vendor/` dans le conteneur) : statut = **présence dans le code**, pas résultat de recette.

Légende : ✅ traité · 🟡 partiel · ❌ non traité

## 1. Synthèse par section

| § | Domaine | Statut | Commentaire |
|---|---|---|---|
| 2 | Rôles / habilitations / multi-société | 🟡 | 6 rôles fixes, permissions par module ; adhésions multi-société OK |
| 4 | Référentiels (tiers, articles) | 🟡 | Fiches de base + variantes + lots ; nombreux champs absents |
| 5 | CRM | 🟡 | Pipeline + activités OK ; pas de campagnes, e-mails liés |
| 6 | Ventes | 🟡 | Devis→commande→BL→facture→avoir OK, **bons de retour** traités ; pro forma, acompte absents |
| 7 | Achats | 🟡 | Commande + réception OK ; reste du cycle absent |
| 8 | Stocks | 🟡 | Mouvements, lots, FIFO/CUMP OK ; inventaire/transfert simplifiés |
| 9 | Tarifs / remises | 🟡 | Promotions + remise client + **listes de prix** (client / segment / tous, paliers, périodes, variantes, stratégie paramétrable) ; restent devise et canal |
| 10 | Facturation / règlements / recouvrement | 🟡 | Solide (règlements, balance âgée, relances) ; échéances multiples absentes |
| 11 | Caisse / POS | ❌ | Hors périmètre déclaré |
| 12 | Commissions | ❌ | Aucune trace |
| 13 | Dashboards / états | 🟡 | Dashboard + exports CSV ; pas de générateur d'états, pas de XLSX |
| 14 | Workflows / notifications | ❌/🟡 | Pas de moteur ; alertes et e-mails seulement |
| 15 | GED | ❌ | Pas de pièces jointes (hors logo société) |
| 16 | Architecture / API / import | 🟡 | API REST + OpenAPI + webhooks OK ; OAuth2, imports absents |
| 19 | Sécurité | 🟡 | CSRF, rate limit, audit OK ; MFA, reset mot de passe, SSO absents |
| 20-21 | Performance / sauvegarde / supervision | 🟡 | Documenté (EXPLOITATION.md), non outillé ni testé |
| 23 | Tests | ❌ | Pas de PHPUnit ; scripts E2E hors dépôt ; pas de test de charge/restauration |

## 2. Points NON TRAITÉS (❌)

### Modules entiers
1. **Caisse / point de vente (§11, Lot 9)** : ouverture/clôture, tiroir, multi-règlement ticket, coffre, périphériques.
2. **Fidélité (§11.3)** : cartes, points, chèques cadeaux.
3. **Commissions commerciaux (§12)** : calcul, taux progressifs, état validable.
4. **Portails client / fournisseur (§1.4, Lot 10)**.
5. ~~**Moteur de workflow et d'approbation (§14.1-14.2)**~~ — **traité le 21/12/2026, paramétrable et désactivable par société** (`/admin/approbations`) : seuil de montant par type de document, remise de ligne maximale, annulations (avec seuil), dispense des approbateurs, boîte `/approbations`, approbation à usage unique invalidée si le montant change, séparation des tâches ; migration `Version20261221190000`. Reste : circuits multi-niveaux, délégation/suppléance, seuils par marge ou par rôle, relance automatique des demandes en attente.
6. **Gestion documentaire (§15)** : pièces jointes sur fiches/documents, versionnement, antivirus, rétention, métadonnées.
7. **Notifications internes (§14.3)** : centre de notifications, tâches/alertes consultables, SMS/messagerie, dédoublonnage (seuls e-mails et alertes du dashboard).
8. **Intégrations comptables, facturation électronique, connecteurs externes (§10.1, 16, 26)**.

### Ventes / achats
9. **Pro forma**, **facture d'acompte**, **facture périodique par contrat**, **bon de préparation** et **reçu/quittance** (§6.1). ~~Bon de retour~~ — **traité le 21/12/2026** (voir 10).
10. ~~**Retours détaillés (§6.5)**~~ — **traité le 21/12/2026** : bon de retour client (livraison / facture d’origine, quantités plafonnées au reliquat) et fournisseur (réception d’origine), motif, état du produit, destination (remise en stock, quarantaine, rebut), lot, validation avec séparation des tâches, avoir brouillon généré, mouvements de stock tracés (`/retours`, migration `Version20261221150000`). Reste : retour sans document d’origine, avoir fournisseur automatique, motifs paramétrables, échange standard, frais de reprise/remise en état.
11. **Demande d'achat** — ~~traitée le 21/12/2026~~ (brouillon → soumise → approuvée / refusée → convertie en commandes fournisseurs, une par fournisseur, séparation des tâches, permission `purchase.approve`, `/achats/demandes`). Reste : consultation / comparaison d’offres fournisseurs (§7.2), seuils d’approbation par montant.
12. ~~**Moteur de réapprovisionnement (§7.5)**~~ — **traité le 21/12/2026** (`/achats/reapprovisionnement`) : position = disponible + commandes fournisseurs ouvertes + demandes en cours, stock cible, multiple/MOQ, délai fournisseur, regroupement par fournisseur, création de la demande d’achat en un clic ; migration `Version20261221160000`. Reste : seuils par dépôt, stock de sécurité dynamique (consommation moyenne), colisage multi-niveaux, prévisions, MOQ par fournisseur.
13. **Facture fournisseur et rapprochement 3 voies commande/réception/facture (§7.4)**.
14. **Multi-fournisseurs par article** (réf. fournisseur, prix d'achat, délai, MOQ, fournisseur privilégié — §4.2).
15. **Lignes de substitution/équivalence, articles gratuits tracés, frais de transport/annexes dédiés (§6.3)**.

### Stocks / logistique
16. **Emplacements** (multi-emplacements, §8.1) et **stock en transit / en commande / bloqué-quarantaine** (§8.1).
17. ~~**Transferts avec statuts** (§8.3)~~ — **traité le 21/12/2026** : statuts brouillon→clôturé, stock en transit, réception partielle, écarts motivés, variantes et lots. Reste : réservation du stock source dès la validation, transferts inter-sociétés.
18. ~~**Inventaire structuré** (§8.4)~~ — **traité le 21/12/2026** : complet/famille/tournant, aveugle, gel, double comptage, validation par responsable, écart valorisé. Reste : lecteur code-barres matériel dédié (la recherche/scan clavier est disponible), états de valorisation dédiés.
19. **Numéros de série individuels** (§8.5) : le mode `serial` existe comme valeur de suivi mais sans gestion série par série (README le confirme).
20. **Préparation / expédition (§8.6)** : liste de picking, colisage, scan, transporteur, suivi, preuve de livraison ; référentiel transporteurs.
21. **Articles composés / kits / nomenclatures (§4.3)**.
22. ~~**Stock négatif : paramètre autorisé/interdit (§26.7)**~~ — **traité le 21/12/2026** (`company.allow_negative_stock`, réglage dans Administration → Paramètres, hors articles suivis par lot ; migration `Version20261221100000`). Reste : politique de valorisation pilotable par société au-delà du défaut.

### Tarification / référentiels
23. ~~**Listes de prix** (§9.1)~~ — **traité le 21/12/2026** : listes par client / catégorie-segment / tous, paliers de quantité, variantes, validité et prix futurs, priorité, duplication, historique via l’audit ; moteur §9.2 avec provenance et stratégie par société (`best_price` / `list_priority`) ; re-cotation en saisie de document (`/api/catalog/price`) ; migration `Version20261221140000`. Reste : canal de vente, devise par liste, tarifs d’achat fournisseur, import en masse des tarifs.
24. **Ordre de priorité du moteur de prix configurable et restitution de la provenance (§9.2)**.
25. **Promotions avancées** : remise panier/volume, cumul/non-cumul, plafonds par rôle (§9.3). Le plafond de remise (25 %) est codé en dur dans `ControlService`.
26. **Multi-devises et taux de change (§4.4, §10)** : une devise par société, aucun taux de change.
27. **Référentiels manquants** : motifs paramétrables (remise, annulation, retour, ajustement), banques/caisses/journaux, sources/campagnes, marques, conditionnements/colisage, conversions d'unités, multilingue des désignations, codes-barres multiples, historique tarifaire.

### Tiers / CRM
28. **Détection de doublons et fusion contrôlée (§4.1)**.
29. **Adresses multiples (facturation/livraison) et contacts multiples** (un seul contact et une adresse par tiers).
30. **Documents contractuels, historique e-mails/appels** rattachés au dossier.
31. **Campagnes et listes de prospection (§5.2)**, **concurrents** sur l'opportunité.

### Facturation / finance
32. ~~**Échéanciers multiples** (§10.2)~~ — **traité le 21/12/2026** : conditions de règlement paramétrables (`/admin/conditions-reglement` : % + délai + fin de mois), affectables au client ou à une facture brouillon, échéancier figé à la validation, règlements et avoirs imputés chronologiquement, échéance de référence = prochaine non soldée (relances, retards, balance âgée). Migration `Version20261221170000`. 
33. **Litiges, promesses de paiement, niveaux de relance paramétrables, modèles de courriers (§10.4)**.
34. **Trop-perçus / avances non affectées (§10.3)** : à confirmer, non repéré.

### Reporting / ergonomie
35. **Générateur d'états paramétrables** (champs, regroupements, vues sauvegardées, PDF — §13.2) ; **export XLSX/XML/JSON** (CSV seul).
36. **Dashboards personnalisables** par rôle/utilisateur ; indicateurs absents : N/N-1, rotation de stock, panier moyen, ruptures/surstocks, écarts de caisse.
37. **Recherche globale** limitée (pas de n° de série, pas de pièces jointes) ; **colonnes personnalisables**, **menus configurables par rôle**, **brouillons automatiques**, **accessibilité clavier/contrastes** non vérifiés.

### Sécurité / plateforme
38. **MFA** ; **réinitialisation de mot de passe** ; **politique de robustesse / expiration de session / révocation** ; **SSO OIDC/LDAP**.
39. **OAuth2/OIDC pour l'API** (jetons Bearer personnels seulement) ; **webhooks entrants / file de messages**.
40. **Permissions granulaires (§2.2)** : seuils de montant/remise/marge par rôle, restrictions par dépôt/site, séparation créateur/validateur, rôles personnalisables. Actuellement : 6 rôles figés dans `PermissionService::ROLE_PERMISSIONS`.
41. **Hiérarchie société > établissement > agence > magasin**, **numérotation par établissement/exercice**, **transferts inter-sociétés** (§2.3).
42. ~~Imports CSV/XLSX avec assistant de mapping~~ — **traité pour les articles le 21/12/2026** (mappage dynamique, simulation, rapport d'erreurs, modèles enregistrés, variantes taille/couleur, stock initial). Reste : import des tiers (clients/fournisseurs), exécution en tâche de fond pour les très gros fichiers, reprise après échec partiel.
43. **Files de tâches asynchrones** (Messenger/Redis) : e-mails, webhooks, imports, relances synchrones.
44. **Masquage des données sensibles dans les journaux, antivirus des fichiers, chiffrement des sauvegardes** : non implémentés / non vérifiés.

### Exploitation et qualité
45. **Suite de tests automatisés (§23)** : aucun PHPUnit ; scripts E2E hors dépôt ; pas de tests de charge, de concurrence, de sauvegarde/restauration, multi-navigateurs.
46. **Observabilité (§21.3)**, **sauvegardes automatisées et vérifiées**, **HA/RPO/RTO** : décrits en doc, pas d'outillage.
47. **PostgreSQL** (recommandé §16.3) : migrations générées pour SQLite uniquement ; non validé.
48. **Architecture Full Web « moderne »** : rendu Twig côté serveur ; pas de front TypeScript (acceptable si le cadrage l'autorise — à arbitrer).

## 3. Points PARTIELS à compléter (🟡)

| Exigence | Existant | Manque |
|---|---|---|
| Contrôles commerciaux §6.4 | Tiers bloqué, encours, stock, remise, marge (`ControlService`) | Tarif expiré, prix nul/seuil, taxe/devise incohérente ; seuils paramétrables ; mode avertir/bloquer/dérogation par contrôle |
| Statuts documents | draft→sent/confirmed→delivered→validated→paid | Pas de *soumis/approuvé/rejeté/à corriger* |
| Lots / péremption | Lots, FIFO/CUMP, alertes péremption | FEFO paramétrable, quarantaine, réservation par lot |
| Réception §7.3 | Partielle, lots, coût | Contrôle qualité, écarts, quarantaine |
| Audit §19.4 | Journal filtrable | Non-modifiabilité garantie, couverture exhaustive (export, droits, clôtures) non démontrée |
| Documents commerciaux historisés §17 | Valeurs conservées en ligne | À valider par recette (immuabilité après validation) |
| i18n | FR/EN/AR | Désignations articles non multilingues |

## 4. Points couverts (✅)

Multi-société avec isolation des données ; devis→commande→BL→facture→avoir avec transformation partielle et anti-double facturation ; réservation de stock ; facturation regroupée manuelle et planifiée ; règlements multi-modes, annulation, remboursement, rapprochement bancaire CSV ; balance âgée et relances e-mail avec PDF ; variantes, lots, valorisation standard/FIFO/CUMP ; CRM Kanban ; PDF personnalisés (logo) ; API REST v1 + OpenAPI + idempotence + rate limiting + webhooks HMAC ; CSRF, hachage, limitation des tentatives de connexion ; journal d'audit ; exports CSV ; documentation (architecture, exploitation, guides, recette).

## 5. Priorisation suggérée

1. **Critique (lots 3-5 du cahier)** : transferts à statuts, inventaire structuré, stock négatif/paramétrage, listes de prix, retours/bons de retour, demande d'achat + réappro + facture fournisseur, échéanciers multiples.
2. **Haute (lots 6-8)** : workflow d'approbation, GED, notifications, générateur d'états + XLSX, import intelligent, permissions granulaires, MFA/reset mot de passe.
3. **Qualité transverse** : PHPUnit + CI, PostgreSQL, Messenger, sauvegardes/supervision.
4. **Option (lots 9-10)** : caisse/fidélité, commissions, portails, SSO/OAuth2, comptabilité.

## 6. Vérification du 21/12/2026 (exécutée sur PHP 8.6 / SQLite, base de démonstration)

Les six points signalés comme manquants (sélecteur multi-société et rôles par société, annulation/remboursement/rapprochement des règlements, FIFO/CUMP/lots/variantes/péremption, API CRUD + webhooks + OpenAPI dynamique, facturation regroupée planifiée, e-mails de relance/facture) **sont déjà implémentés** : leur description était l'ancienne liste « Limites connues ». Contrôles passés : `/healthz` ok, `doctrine:schema:validate` ok, OpenAPI dynamique (40 chemins), `POST /api/v1/products` ok, webhooks listés, commandes `app:invoicing:auto` et `app:reminders:send` exécutées.

Défaut trouvé et corrigé : la page de connexion était figée en français (pas d'EN/AR, pas de RTL) → traduite et sélecteur de langue ajouté.

## 7. Variantes taille / couleur (21/12/2026)

Traité : référentiel tailles/couleurs/axes personnalisés, générateur de matrice, normalisation à l'import. Reste : sélection de variante sur les pages de transfert direct et d'ajustement (les nouveaux transferts à statuts et inventaires la gèrent), import en masse du référentiel, grille de saisie de stock par matrice.

## 8. Rapport des manquants — état au 21/12/2026 (fin du lot « points partiels »)

Les sections 2 et 3 ci-dessus sont un état historique : la plupart des lignes ont été traitées depuis (caisse, fidélité, commissions, référentiels, doublons/fusion, contacts/adresses, campagnes/concurrents, relances/litiges/promesses/trop-perçus, saisie rapide et matricielle, file asynchrone, masquage, audit chaîné, contrôle qualité à la réception, tarif expiré, tableau de bord avancé, centre de rapports). Les points 45 (tests) et 47 (PostgreSQL) sont **résolus** : 79 tests PHPUnit verts sur SQLite **et** sur PostgreSQL 16 (schéma `doctrine:schema:create` + `migrations:version --add --all`, pages principales vérifiées).

### A. Exclus du périmètre par décision du client
Export XML/JSON des rapports · gestion documentaire (GED, antivirus, rétention) · MFA, réinitialisation de mot de passe, SSO · permissions granulaires et rôles personnalisables · multi-fournisseurs par article · portails client/fournisseur · intégrations comptables et facturation électronique · OAuth2/OIDC pour l’API · sauvegardes, observabilité, HA/RPO/RTO · front TypeScript.

### B. Reste à faire dans le périmètre (écarts connus)
| Domaine | Manque |
|---|---|
| Unités | Les conversions d’unités (référentiel + `UnitService`) ne sont **pas appliquées** aux quantités de stock ni aux lignes de documents |
| Approbations | Circuits multi-niveaux, délégation/suppléance, seuils par marge ou par rôle, relance automatique des demandes en attente |
| Retours | Retour sans document d’origine, avoir fournisseur automatique, échange standard, frais de remise en état |
| Réapprovisionnement | Seuils par dépôt, stock de sécurité dynamique, colisage multi-niveaux, prévisions, MOQ par fournisseur |
| Transferts / stock | Réservation du stock source dès la validation, transferts inter-sociétés, états de valorisation d’inventaire dédiés, lecteur code-barres matériel |
| Tarification | Canal de vente, devise par liste de prix, tarifs d’achat fournisseur, import en masse des tarifs |
| Contrôles §6.4 | Prix nul / sous seuil, taxe ou devise incohérente, seuils paramétrables par contrôle |
| Rapports | Bénéfice et capital de stock au coût moyen **actuel** (pas au coût historique de la vente) ; pas de graphique sur les regroupements « détail » ; export XLSX |
| Multi-sociétés | Hiérarchie société > établissement > agence > magasin, numérotation par établissement/exercice |
| Import | Reprise après échec partiel, exécution en tâche de fond pour les très gros fichiers |
| Plateforme | PostgreSQL : les migrations générées restent du SQL SQLite (installation PG via `schema:create`) ; file asynchrone limitée aux webhooks (e-mails, imports, relances encore synchrones) |
| Qualité | Tests de charge, de concurrence, de sauvegarde/restauration et multi-navigateurs ; accessibilité clavier/contrastes non auditée |

### C. À confirmer par recette (non vérifié de bout en bout)
Immuabilité des documents commerciaux après validation · couverture exhaustive du journal d’audit (droits, clôtures) · FEFO paramétrable et réservation par lot · numéros de série individuels · recherche globale (n° de série).
