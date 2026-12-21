# ONE FACT — Plan de tests et rapport de recette

> Ce document couvre le **plan de tests**, le **rapport d’exécution** et le **procès-verbal de recette** (modèle) demandés au §24 du cahier des charges (livrables 8 et 9).  
> Il distingue clairement ce qui a été **exécuté** (et avec quels résultats) de ce qui reste **à planifier** avant mise en production.
>
> **Dernière campagne E2E complémentaire (delta multi-société, langues, variantes/lots, règlements étendus, relevé bancaire, e-mails/relances, facturation planifiée, webhooks, OpenAPI dynamique) : 20 décembre 2026 — API 130/130 vérifications, Web 38/38, planification 27/27, smoke 59/59, 0 échec.**

---

## 1. Objet et périmètre

Vérifier que la plateforme ONE FACT :

- s’installe et démarre sur une base vierge (SQLite par défaut), avec ou sans jeu de démonstration ;
- respecte les règles métier du cycle commercial (devis, commandes, livraisons, factures, avoirs, achats, stocks, règlements) ;
- applique les contrôles de sécurité (authentification, permissions, scoping commercial, CSRF, rate limiting, audit) ;
- fournit des PDF et exports conformes ;
- expose une API v1 fiable (authentification, erreurs, pagination, idempotence, limitation de débit).

Hors périmètre de cette recette : montée en charge, tests d’intrusion externalisés, compatibilité multi-navigateurs exhaustive, restauration réelle planifiée (procédure décrite mais exercice à planifier, voir §8).

---

## 2. Environnement de test

| Élément | Valeur |
|---|---|
| Date des tests | 17 décembre 2026 (recette initiale) et 20 décembre 2026 (campagne delta) |
| Système | Windows (poste de développement) |
| PHP | 8.4 CLI (Chemin local ; prérequis ≥ 8.2) |
| Framework | Symfony 7.4 |
| Base de données | SQLite — `var/data.db` (4 migrations, 24 tables) |
| Serveur Web | Serveur intégré PHP `php -S 127.0.0.1:8000 -t public` |
| URL de base | <http://127.0.0.1:8000> |
| Jeu de données | `php bin/console app:seed-demo --reset` (1 société, 6 utilisateurs et 6 adhésions, 55 documents, 7 règlements, 1 avoir, etc.) |
| Outils | Console Symfony, `Invoke-WebRequest` (PowerShell), navigateur, `curl`, scripts E2E HTTP/API PHP (hors dépôt), récepteur webhook local |
| Documentation API | `docs/openapi.json` / `docs/openapi.yaml` (OpenAPI 3.0.3 générée par `app:openapi:dump`, 40 chemins, 62 opérations, 10 schémas) et `GET /api/v1/openapi.json` en direct |

Comptes de test (mot de passe `Demo123!`, sauf admin `Admin123!`) : `admin@onefact.app`, `direction@onefact.app`, `commercial@onefact.app`, `achat@onefact.app`, `stock@onefact.app`, `facturier@onefact.app`. Jetons API de démonstration : `of_live_demo_admin_7f3a9c2e1b4d` (admin) et `of_live_demo_finance_5a3c1e9d7f70` (facturier) — voir `README.md`.

> Rappel : ces comptes et jetons sont publics et réservés à la démonstration/recette. Ils doivent être révoqués en production.

---

## 3. Stratégie et niveaux de test

| Niveau | Objectif | Moyens utilisés |
|---|---|---|
| **Qualité statique** | Syntaxe PHP, Twig, YAML, conteneur DI, schéma Doctrine | `php -l`, `lint:twig`, `lint:yaml`, `lint:container`, `doctrine:schema:validate`, parseur YAML OpenAPI |
| **Installation / migration** | Base vierge, migration initiale, seed démo, `--reset` | `doctrine:migrations:migrate`, `app:seed-demo`, `dbal:run-sql`, `/healthz` |
| **Tests fonctionnels Web** | Parcours métier complets via HTTP et navigateur | Requêtes HTTP authentifiées (session + CSRF), vérifications navigateur |
| **Tests API** | Contrat, permissions, scoping, erreurs, pagination, idempotence, débit | Appels HTTP avec jetons Bearer, scripts de vérification |
| **Tests de sécurité** | 401/403/404/422, CSRF, RBAC, scoping, limitation de débit, audit | Requêtes négatives, comptes par rôle |
| **Tests de sortie** | PDF, exports CSV, palette de recherche, `.eml` journalisés | Téléchargement/analyse PDF, parsing CSV, appels `/api/quick-search`, lecture `var/log/mail/*.eml` |
| **Tests E2E delta** | API complète, multi-société/langues, variantes/lots/valorisation, règlements/relevé, e-mails/planification, webhooks | Scripts PHP HTTP/API : `api_delta_e2e` (130 vérifications, 61 appels), `web_delta_e2e` (38), `scheduler_e2e` (27), `web_smoke` (59) |
| **Tests non exécutés** | Charge, restauration, multi-navigateurs, tests automatisés | Voir §8 (recommandations) |

Pas de suite **PHPUnit/Behat** livrée dans ce dépôt : les tests exécutés sont des tests de recette outillés (HTTP/API/navigateur/console). L’automatisation CI est recommandée (§8).

---

## 4. Plan de tests

### 4.1 Plan de tests fonctionnels

| ID | Scénario | Attendu |
|---|---|---|
| F01 | Connexion avec chaque rôle | Redirection tableau de bord, menu filtré selon permissions |
| F02 | Mauvais mot de passe / utilisateur désactivé | Message d’erreur, journalisation `login_failed`, verrouillage après 5 échecs/minute |
| F03 | Création/édition tiers, article, opportunité, activité | Enregistrement, audit, visibilité selon rôle |
| F04 | Devis brouillon → envoi → acceptation → transformation partielle en commande | Commande créée avec lignes partielles, reliquat restant visible, devis `converted` lorsque tout est transformé |
| F05 | Confirmation commande | Contrôles affichés, réservation de stock, statut `confirmed`, dérogation possible admin/direction avec motif |
| F06 | Transformation commande → BL partiel → validation BL | Sortie de stock, libération de réservation, reliquat, statut commande `partially_delivered` puis `delivered` |
| F07 | BL validé → facture → validation facture | Date d’échéance calculée, statut `validated`, facture non annulable |
| F08 | Règlement avec affectation partielle/totale | Statuts `partially_paid`/`paid`, trop-perçu non affecté, refus si affectation > solde ou facture non ouverte |
| F09 | Avoir (sans/avec remise en stock) | Avoir `validated`, solde et statut de la facture recalculés, stock crédité si retour |
| F10 | Commande fournisseur → réception partielle → totale | Entrées en stock, statut `partially_received` puis `received` |
| F11 | Annulations | Autorisées seulement brouillons, devis `sent/accepted/refused`, commande `confirmed` sans enfant ; motif obligatoire ; facture/BL/BR/avoir validés refusés |
| F12 | Stocks : transfert inter-dépôts, ajustement d’inventaire | Mouvements tracés (`TRF-…`, `adjustment`), niveau mis à jour, stock négatif refusé |
| F13 | CRM : changement d’étape Kanban, clôture d’activité | Mise à jour, audit, scoping commercial |
| F14 | Paramètres : société, dépôts, promotions | Mise à jour effective, suppression de promotion, garde-fous dernier admin/dépôt |
| F15 | Profil : modification nom/e-mail/couleur, mot de passe, rotation jeton | Validation, audit, reconnexion, jeton précédent invalidé |
| F16 | Journal d’audit | Recherche et filtres (action, entité, utilisateur, dates), pagination, société uniquement |
| F17 | Palette `Ctrl+K` et recherche | Navigation, actions, résultats distants groupés |
| F18 | PDF et exports CSV | PDF valide, CSV UTF-8 séparés par `;` |
| F19 | **Facturation regroupée** (`/ventes/facturation`) | Liste filtrée par client/période des BL validés non facturés et avoirs disponibles ; sélection de plusieurs BL (+ avoirs) → une facture brouillon unique par client regroupant les reliquats (+ avoirs imputés) ; BL et avoirs retirés des listes ; contrôle anti-seconde facturation (BL déjà en brouillon/validé non proposé) |
| F20 | **Avoirs imputés & annulation d’un brouillon de facture regroupée** | Avoir créé depuis une facture d’origine imputé sur celle-ci ; intégré à une facture regroupée → imputé sur la nouvelle facture, facture d’origine rafraîchie ; annulation du brouillon avec motif → avoir restauré sur la facture d’origine, BL de nouveau facturables |
| F21 | **Règlements sur BL et transfert d’acomptes** | Acompte affecté à un BL validé (plafonné au reste à facturer TTC) visible sur la fiche BL et le règlement ; à la validation de la facture issue des BL, acomptes transférés sur la facture (statut `partially_paid`/`paid`), excédent laissé sur le BL ; paiement refusé sur BL intégralement facturé |
| F22 | **Filtres facultatifs vides** | Sélection « Tous les clients » / dépôt vide / utilisateur vide (`?third_party=`, `?warehouse=`, `?user=`) → 200 sans erreur 400 |
| F23 | **Multi-société** (`/admin/societes`, `/contexte/societe`) | Création d’une société, adhésion d’un utilisateur avec rôle propre, sélecteur de société, bascule : données isolées (listes, fiches 404 hors société), permissions = rôle effectif de l’adhésion ; dernier admin actif non rétrogradable/retirable |
| F24 | **Langues fr/en/ar** (`?lang=`, `POST /contexte/langue`) | Bascule session + `User.locale`, libellés traduits, `dir="rtl"` en arabe, persistance sans paramètre |
| F25 | **Variantes et lots** (`/produits/{id}`, `/stocks/lots`, `/stocks/reception`) | Variante créée/éditée avec attributs, stock par variante, réception avec lot/péremption/coût, sortie FIFO par péremption puis réception, alerte de péremption (`expiryAlertDays`), transferts conservant les lots |
| F26 | **Valorisation** (`standard`, `fifo`, `cump`) | Choix par article ou défaut société ; sortie valorisée au coût des lots consommés (FIFO) ou au CUMP recalculé à chaque entrée (`avgCost`) ; stock valorisé affiché |
| F27 | **Règlements étendus** (`/finance/reglements/{id}/modifier, annuler, rembourser`) | Modification d’un règlement `posted` (montant, mode, date, référence, affectations) avec recalcul des statuts ; annulation avec motif (refusée si rapproché), libération des affectations ; remboursement partiel ≤ montant net non affecté, refus au-delà |
| F28 | **Rapprochement bancaire** (`/finance/rapprochement`) | Rapprochement/dé-rapprochement manuel, import CSV (date, libellé, montant, référence), appariement automatique par montant/référence, pointage/dé-pointage manuel |
| F29 | **E-mails, relances et facturation planifiée** (`/admin/parametres`, `/admin/emails`, `app:invoicing:auto`, `app:reminders:send`) | SMTP enregistré (mode journalisé `.eml` si envoi désactivé), envoi de facture/devis et relance avec PDF joint journalisés (`email_log`), relances automatiques des factures échues selon `reminderDelayDays` sans doublon le jour même, facturation auto selon fréquence/jour (un brouillon par client, audit `auto_invoice`, pas de doublon au 2e passage) |
| F30 | **Webhooks** (`/api/v1/webhooks…`) | Abonnement créé (secret `whsec_`), test `webhook.test` livré et signé HMAC SHA-256 vérifié côté récepteur, journal des livraisons, relance unitaire/globale, suppression |

### 4.2 Plan de tests API (`/api/v1`)

| ID | Requête | Attendu |
|---|---|---|
| A01 | `GET /api/v1/me` avec jeton valide | 200, rôle, société, permissions, `scoped_to_own` |
| A02 | Requête sans jeton / jeton invalide / utilisateur inactif | 401 `unauthorized` |
| A03 | Jeton sans permission (ex. `commercial` sur `GET /api/v1/payments`, `facturier` sur `POST /api/v1/payments`) | 403 `forbidden` |
| A04 | Ressource inexistante ou d’une autre société | 404 `not_found` |
| A05 | `GET /api/v1/products` filtres/tri/pagination + `third_party_id` | 200, `data` + `meta`, prix résolu, stock |
| A06 | `GET /api/v1/third-parties` en commercial | Seuls les tiers dont il est propriétaire |
| A07 | `GET /api/v1/documents` filtres `type`, `status`, `third_party_id`, `q`, dates, `sort`, pagination | 200, contrat OpenAPI respecté ; type non autorisé refusé |
| A08 | `GET /api/v1/documents/{id}` | Lignes, enfants, `transform.remaining_lines`, `settlement` pour facture |
| A09 | `GET /api/v1/stock` filtres `warehouse_id`, `product_id`, `q`, `low` | 200, totaux cohérents |
| A10 | `POST /api/v1/payments` valide | 201, `Location`, règlement créé, affectations, statuts factures recalculés |
| A11 | `POST /api/v1/payments` avec `Idempotency-Key` rejouée | 201, même règlement, en-tête `Idempotent-Replayed: true`, aucun doublon |
| A12 | `POST /api/v1/payments` invalide (montant ≤ 0, mode inconnu, affectation > solde, facture d’un autre client, total affecté > montant) | 422 `validation_error` |
| A13 | `POST /api/v1/payments` clé utilisée par une autre société | 409 `idempotency_conflict` (à couvrir, conception) |
| A14 | Dépassement du quota (> 60 requêtes/minute) | 429 `rate_limited`, `Retry-After`, `X-RateLimit-*` |
| A15 | `/healthz` | 200 `{"status":"ok", ...}` ; 503 si base indisponible |
| A16 | `POST /api/v1/payments` avec affectation à un BL validé (`allocations: {"<bl_id>": "50.00"}` ou `document_id`/`delivery_id`) | 201, allocation `document_type=delivery`, `invoice_id=null`, `documents[].remaining_to_invoice` ; rejeu idempotent OK ; paiement refusé (422) si BL déjà facturé ou montant > reste à encaisser |
| A17 | `GET /api/v1/documents/{id}` d’un avoir / d’un règlement après facturation regroupée | Avoir : `imputed_invoice` et `credit_total` ; règlement : allocation `document_type=invoice`, `invoice_id` après transfert à la validation de la facture, `documents` cohérent |
| A18 | `GET /api/v1/openapi.json` sans jeton | 200 public, 40+ chemins dont `documents/consolidated-invoice`, `bank/import`, `webhooks`, serveur `/api/v1` |
| A19 | `GET /api/v1/me` avec `X-Company-Id: 2` (adhésion active) et en non-membre | Société 2 + rôle effectif `facturier` et permissions réduites ; non-membre → repli société primaire ; sans en-tête → société primaire |
| A20 | `GET /api/v1/third-parties` en société 2 / accès à un tiers de la société 1 | Liste vide (isolation), fiche société 1 → 404 ; création refusée 403 si rôle sans droit |
| A21 | `POST /api/v1/third-parties` / `products` / `stock/receive` / `documents` avec `Idempotency-Key` rejouée | 201, `Idempotent-Replayed: true`, même identifiant, aucun doublon |
| A22 | `POST`/`PATCH` variantes, `GET /products/{id}`, `POST /stock/{receive,adjust,transfer}`, `GET /stock/{lots,movements}` | 201/200/204 selon le cas, variante/attributs, lot créé, mouvements, transfert `TRF-…`, lots listés |
| A23 | Cycle API complet : devis → accept → transform → commande → confirm → transform → BL → validate → consolidated-invoice → validate facture → send → reminder → PDF | 201/200, échéance calculée, e-mail facture et relance journalisés (`logged`, PDF joint), `last_reminder_at`, PDF `%PDF` |
| A24 | `PATCH /payments/{id}`, `reconcile`, `cancel` après rapprochement (422) puis après dé-rapprochement (200), `refund` (partiel 200, excès 422), `bank/import`, `bank/lines/{id}/match` (POST/DELETE) | Statuts/affectations/soldes recalculés, refus explicite, relevé importé et apparié, pointage/dé-pointage |
| A25 | `POST/PATCH/DELETE /webhooks…`, `test`, `deliveries`, `retry` | Secret `whsec_`, livraison `delivered` reçue avec signature HMAC valide, `409`/`422` sur payloads invalides, `204` suppression puis `404` |
| A26 | `POST/DELETE /api/v1/documents` (brouillon) | 201 brouillon créé, 204 supprimé |

### 4.3 Plan de tests de sécurité

| ID | Contrôle | Attendu |
|---|---|---|
| S01 | Accès aux pages sans session | Redirection `/login` |
| S02 | POST Web sans jeton CSRF ou avec jeton invalide | 400, aucune modification |
| S03 | POST Web avec jeton CSRF valide mais sans `Origin`/`Referer` de même origine | Refus (protection CSRF stateless) |
| S04 | Rôle sans permission sur route protégée | 403 |
| S05 | Commercial accédant à un tiers/document/règlement hors portefeuille | 403/404, absence dans les listes, l’API et les exports |
| S06 | Injection SQL sur filtres/recherche | Requêtes paramétrées, aucun effet |
| S07 | XSS dans noms/notes/références | Échappement HTML (Twig auto-escape) |
| S08 | Mot de passe faible (< 8 caractères, sans lettre ou sans chiffre) | Refus |
| S09 | Tentatives de connexion répétées | Limitation 5/minute |
| S10 | Rotation de jeton | Ancien jeton refusé 401, nouveau valide |
| S11 | Journal d’audit des actions sensibles | Entrées créées (connexion, validation, annulation, dérogation, paiement, stock, exports) |

### 4.4 Plan de tests d’installation / exploitation

| ID | Test | Attendu |
|---|---|---|
| I01 | `composer install` sur environnement propre | Dépendances installées, autoload généré |
| I02 | `doctrine:migrations:migrate -n` sur base vierge | 4 migrations exécutées, 24 tables créées, aucune erreur |
| I03 | `doctrine:schema:validate` | Mapping et schéma synchronisés |
| I04 | `app:seed-demo --reset` | Base recréée et seed complet chargé (6 adhésions) |
| I05 | `app:seed-demo` sur base déjà initialisée | Avertissement, aucune duplication |
| I06 | `/healthz` | 200 |
| I07 | `cache:clear` | Succès |
| I08 | Sauvegarde/restauration SQLite | Procédure à répéter avant mise en production (voir §8) |
| I09 | Déploiement `prod` derrière Nginx/Apache + HTTPS | À valider sur l’environnement cible |
| I10 | Application des migrations delta `Version20261217023000` (imputation des avoirs) et `Version20261217030000` (arrondi, décimales, logo) sur une base existante | Colonne `imputed_invoice_id` + index `idx_document_imputed_invoice` ajoutés, avoirs existants backfillés vers `parent_id` ; colonnes `company.rounding_mode` (`half_up`), `company.amount_decimals` (`2`) et `company.logo` ajoutées ; `doctrine:schema:validate` (mapping) OK |
| I11 | `app:seed-demo --reset` après deltas | Schéma complet recréé (colonnes incluses), 55 documents, 7 règlements, 1 avoir, 12 BL validés ; société `ONE FACT`, `half_up`, 2 décimales, logo `onefact-demo.png` |
| I12 | Tests unitaires `AmountService` / paramètres société / calculs JS | 38/38, 42/42 et 18/18 vérifications au vert (modes, décimales 0–4, tolérance, stockage, formats) |
| I13 | Migration delta `Version20261219090000` (multi-société, variantes, lots, règlements étendus, relevé bancaire, e-mails, webhooks, planification) sur base existante | 7 nouvelles tables créées, colonnes ajoutées, 4 tables reconstruites avec données conservées, 6 adhésions initiales créées ; `doctrine:schema:validate` OK ; base propre `data_post_delta_pre_e2e.db` conservée |
| I14 | Commandes `app:invoicing:auto` et `app:reminders:send` (avec/sans options) | Facturation auto : 1 brouillon par client avec BL, audit `auto_invoice`, `auto_invoicing_last_run_at` ; 2e passage même jour : 0 société/0 facture, `--force` sans doublon ; relances : facture échue `FAC-2026-0001` relancée (e-mail `logged`, PDF joint, `.eml`), `last_reminder_at` posé, 2e passage : 0 envoi |
| I15 | `app:openapi:dump` (JSON et YAML) | `docs/openapi.json` + `docs/openapi.yaml` régénérés (40 chemins, 62 opérations, 10 schémas, `servers.url=/api/v1`) ; `lint:yaml` OK |
| I16 | `lint:twig templates`, `lint:container`, `lint:yaml config docs` | 47 gabarits Twig valides, conteneur OK (`src/I18n/` exclu), YAML OK |

---

## 5. Rapport d’exécution

### 5.1 Synthèse

| Domaine | Exécuté | Résultat |
|---|---|---|
| Qualité statique | Lint PHP, Twig (47 fichiers), YAML (config + docs), conteneur DI, schéma Doctrine, OpenAPI dynamique, parseur YAML | **Réussi** |
| Installation / migration | 4 migrations jusqu’à `Version20261219090000` (24 tables), seed complet (6 adhésions), comptages en base, `/healthz` | **Réussi** |
| Pages Web | Pages principales et nouvelles pages (sociétés, langues fr/en/ar RTL, journal e-mails, relevé bancaire, lots, variantes) | **200 / rendu conforme** |
| Cycle commercial | Devis → commande (transformation partielle) → livraison → facture → règlement | **Réussi** |
| Achats / stocks | Réception directe, variantes, lots/péremption, transfert, ajustement, mouvements ; flux commande fournisseur/réception | **Réussi** |
| Valorisation | Standard, FIFO par lots (péremption, réception), CUMP recalculé à la réception (`avgCost`) | **Réussi** |
| CRM / référentiels | Création tiers, article, opportunité ; Kanban | **Réussi** |
| Finance | Règlements (factures + BL), modification, annulation, remboursement, rapprochement manuel, import CSV, échéancier, balance âgée, relances réelles | **Réussi** |
| Facturation regroupée | `/ventes/facturation` : filtres client/période, facture brouillon regroupée multi-BL + avoir imputé, anti-seconde facturation, annulation brouillon (restauration avoir + BL), validation avec transfert des acomptes BL | **Réussi** |
| Facturation planifiée | `app:invoicing:auto` : brouillons par client, audit `auto_invoice`, anti-doublon (quotidien, même jour, `--force`, brouillon existant) | **Réussi (27/27 planification)** |
| Filtres facultatifs vides | `?third_party=&date_from=…`, `?warehouse=`, `?user=`… (tous les écrans à filtre `select`) | **Réussi** (corrigé : 400 → 200) |
| Multi-société | `/admin/societes`, sélecteur, bascule session, API `X-Company-Id`/`company_id`, rôles par adhésion, isolation des données | **Réussi (web 38/38)** |
| Langues | `?lang=en`, `?lang=ar` (RTL), `POST /contexte/langue`, persistance session + `User.locale` | **Réussi** |
| API v1 | **130 vérifications / 61 appels HTTP / 0 échec** : profil, tiers, articles/variantes, stock/lots, documents et transitions, facturation regroupée, e-mails/relances, PDF, règlements étendus, relevé, webhooks, OpenAPI, idempotence, suppression brouillon | **Réussi** |
| Erreurs API | 401, 403, 404, 422, 409, 429 | **Réussi** |
| Rate limiting | 60 requêtes 200 puis 429 (`Retry-After`, JSON `rate_limited`) | **Réussi** |
| Scoping commercial & RBAC | Listes, fiches, API, exports, pages admin, rôles effectifs multi-société | **Réussi** |
| Palette / recherche | `Ctrl+K`, `/api/quick-search?q=FAC` → 8 résultats | **Réussi** |
| PDF | Génération facture/document, PDF valide, logo, P.U. TTC, BL regroupés, avoirs imputés | **Réussi** |
| Exports CSV | 6 exports : `ventes`, `clients`, `produits`, `stock`, `balance`, `commercial` | **Réussi (59/59 smoke)** |
| E-mails / relances | SMTP natif, mode journalisé `logged` + `.eml`, journal `email_log`, test, relance avec PDF joint | **Réussi** |
| Webhooks | Abonnement, `webhook.test` livré, signature HMAC SHA-256 vérifiée côté récepteur, journal, relance unitaire/globale | **Réussi** |
| Non exécutés | Charge, restauration réelle, multi-navigateurs, envoi SMTP réel externe, 409 inter-sociétés en E2E, déploiement prod | **À planifier** (§8) |

### 5.2 Détail des vérifications statiques

| Vérification | Commande | Résultat |
|---|---|---|
| Syntaxe PHP | `php -l` sur `src/`, `migrations/`, `public/` | Aucune erreur |
| Twig | `php bin/console lint:twig templates` | 47 fichiers valides |
| Conteneur | `php bin/console lint:container` | OK (`../src/I18n/` exclu du conteneur) |
| YAML | `php bin/console lint:yaml config docs` | OK (`docs/openapi.yaml` régénéré) |
| Schéma Doctrine | `php bin/console doctrine:schema:validate` | Mapping et base synchronisés (24 entités / 24 tables) |
| OpenAPI | `app:openapi:dump` (JSON + YAML) + `GET /api/v1/openapi.json` | 40 chemins, 62 opérations, 10 schémas, `bearerAuth`, serveur `/api/v1` |

### 5.3 Détail installation / données

- `app:seed-demo --reset` : exécution complète, aucune erreur.
- Contrôles en base (`dbal:run-sql` / `freshcheck.py`) : 1 société (`ONE FACT`, `ONEFACT`, Paris, EUR, arrondi `half_up`, 2 décimales, logo `onefact-demo.png`, valorisation `standard`, alerte péremption 30 j), 6 utilisateurs (rôles `admin`, `direction`, `commercial`, `achat`, `stock`, `facturier`), **6 adhésions actives** (`company_membership`), 3 dépôts (`DEP-PAR` Dépôt central Paris, `MAG-LYO` Magasin Lyon Part-Dieu, 3e dépôt).
- Volumétrie contrôlée : 1 société, 6 utilisateurs, 6 adhésions, 19 tiers, 17 articles/services, 4 règles de prix, 12 opportunités, 11 activités, 55 documents, 144 lignes, 29 niveaux de stock, 63 mouvements, 7 règlements, 7 affectations, **127 entrées d’audit** dans le seed propre (les 143 entrées de la base initiale incluaient 15 exports PDF et 1 connexion issus des tests antérieurs, retirés du seed régénéré).
- Répartition des documents vérifiée : 12 `delivery` validés, 5 `invoice` payées, 2 `invoice` partiellement payées, 3 `invoice` validées, 1 `credit_note` validé (`AV-2026-0001`), 1 `order` confirmée, 10 `order` livrées, 1 `order` brouillon, 1 `purchase_order` brouillon, 1 `purchase_order` partiellement reçue, 1 `purchase_order` reçue, 1 `quote` accepté, 12 `quote` convertis, 1 `quote` brouillon, 1 `quote` envoyé, 2 `receipt` validés.
- Dossier TechnoSolar Industries (`CL-0003`) : `BL-2026-0003` facturé (`FAC-2026-0003` partiellement payée, avoir `AV-2026-0001` de 104,64 € imputé), `BL-2026-0004` et `BL-2026-0005` validés non facturés, acompte de 300 € affecté au `BL-2026-0005` (ligne `payment_allocation` vers un BL).

### 5.4 Détail API et sécurité

| Test | Résultat observé |
|---|---|
| `GET /api/v1/me`, `products`, `third-parties`, `documents`, `stock`, `payments` | 200, enveloppe `data` (+ `meta` pour les listes) |
| `POST /api/v1/payments` avec `Idempotency-Key` | 201 ; rejeu : 201 + `Idempotent-Replayed: true`, un seul règlement créé |
| `POST /api/v1/payments` affecté à un BL non facturé (`BL-2026-0004`) | 201 ; allocation `document_type=delivery`, `invoice_id=null`, `remaining_to_invoice` ; puis 422 sur BL déjà facturé ; après validation de la facture regroupée : allocation transférée (`document_type=invoice`, `invoice_id` de la facture), `GET /api/v1/payments/{id}` et `GET /api/v1/documents/16` (`imputed_invoice`, `credit_total`) conformes |
| Règlement API sur facture ouverte (`FAC-2026-0003`) | 201 ; allocation `document_type=invoice`, solde mis à jour |
| Requête API sans jeton / jeton invalide | 401 `unauthorized` |
| Requête API sans permission | 403 `forbidden` |
| Ressource inexistante / hors société | 404 `not_found` |
| Payload de règlement invalide | 422 `validation_error` |
| Scoping commercial (listes, fiches, API) | Seules les ressources du portefeuille sont visibles/accessibles |
| Pages d’administration par rôle | Accessibles uniquement aux rôles autorisés (`admin`, `direction` pour l’audit) |
| Limitation de débit API | Requêtes 1 à 60 : 200 ; requête 61 : 429 avec `Retry-After: 36`, corps `{"error":"rate_limited","message":"…"}` ; cache vidé après le test pour réinitialiser le quota |
| `/healthz` | 200 `{"status":"ok","app":"ONE FACT","time":"…","checks":{"database":"ok"}}` |
| **Campagne delta 20/12/2026** — `GET /api/v1/openapi.json` sans jeton | 200 public, 40+ chemins (dont `documents/consolidated-invoice`, `bank/import`, `webhooks`), serveur `/api/v1` |
| `GET /api/v1/me` admin / facturier | 200, société active 1, adhésion présente, permissions admin ; rôle `facturier`, `POST /products` → 403 |
| `POST/GET/PATCH /api/v1/third-parties` (+ idempotence) | 201 / 201 rejeu (`Idempotent-Replayed: true`, même id) / 200, ville et segment mis à jour, finances présentes |
| `POST /api/v1/products`, variantes, `GET /products/{id}` | 201 valorisation `fifo` + suivi `lot`, rejeu idempotent, variante créée avec attributs, PATCH prix 200, variante sur la fiche |
| `POST /api/v1/stock/receive`, lots, ajustement, transfert, mouvements | 201 lot créé + mouvement, rejeu idempotent, `GET /stock/lots/{id}`, liste des lots, ajustement 200, transfert 201 (`TRF-…`), ≥ 4 mouvements |
| Cycle documents API (devis → accept → transform → confirm → transform BL → validate BL → consolidated-invoice → validate facture → send → reminder → PDF) | 201/200 à chaque étape, total devis 330 HT / 396 TTC, facture validée avec échéance, e-mails facture/relance `logged` avec PDF joint, `last_reminder_at`, PDF `%PDF` |
| Règlements API étendus | `PATCH /payments/{id}` 200 (montant 210, affectation 210), `reconcile` 200, `cancel` après rapprochement → 422, dé-rapprochement 200, `cancel` 200 (solde facture restauré à 396), règlement non affecté 100, `refund` 40 → 200, `refund` excédent → 422 |
| Relevé bancaire API | `POST /bank/import` 201 (2 lignes), rapprochement automatique ≥ 1, ligne liée au règlement C, `GET /bank/lines` 200, `DELETE …/match` 200, `POST …/match` 200 |
| Webhooks API | `POST /webhooks` 201 (secret `whsec_…`), `GET`/`PATCH` 200, `POST …/test` 201 livraison `delivered`, récepteur a reçu l’événement signé, signature HMAC SHA-256 vérifiée, `GET …/deliveries` non vide, relance unitaire 200, `POST …/retry` 200 (« aucune livraison en échec »), `DELETE` 204 puis `GET` 404 |
| Brouillon API | `POST /documents` devis jetable 201, `DELETE /documents/{id}` 204 |
| **Total campagne API** | **130 vérifications, 61 appels HTTP, 0 échec** |

### 5.5 Détail fonctionnel (navigateur / HTTP)

- **Parcours devis → commande → livraison → facture → règlement** exécuté de bout en bout : transformation partielle du devis (ex. 1 sur 2), reliquat 1 conservé et affiché, puis livraison, facture et encaissement.
- **Palette `Ctrl+K`** : ouverture clavier, navigation, recherche `FAC` via `/api/quick-search` → 8 résultats groupés.
- **Recherche** `/recherche` : résultats transversaux filtrés par permissions et périmètre.
- **Kanban CRM** : changement d’étape d’une opportunité enregistré et audité.
- **Créations** : tiers, article, opportunité créés via formulaires et visibles dans les listes.
- **Stocks** : transfert inter-dépôts (référence `TRF`) et ajustement d’inventaire tracés dans les mouvements.
- **PDF** : génération via `/documents/{id}/pdf`, réponse `application/pdf`, fichier valide (~34 à 42 Ko selon le nombre de décimales) ; **1 page A4** pour un devis de quelques lignes, **logo société en en-tête** (data URI base64), colonne **P.U. TTC**, montants formatés au nombre de décimales de la société, tableau des lignes étendu jusqu’au bas de page (budget de remplissage dichotomique) ; `?download=1` force le téléchargement.
- **Exports** : les 6 types (`ventes`, `clients`, `produits`, `stock`, `balance`, `commercial`) répondent avec un CSV UTF-8 (BOM) séparé par `;`. Permission `report.export` requise.
- **Relance** : envoi réel via `ReminderService::sendReminder()` — e-mail journalisé (`email_log`, type `reminder`, statut `logged`, PDF joint) et fichier `.eml` dans `var/log/mail/` quand l’envoi SMTP réel est désactivé ; `last_reminder_at` posé et audit `reminder` ; refus sur facture soldée (message flash).
- **Facturation regroupée** (HTTP/e2e, 34/34 vérifications) : `/ventes/facturation` liste `BL-2026-0004`, `BL-2026-0005` et l’avoir `AV-2026-0001` pour TechnoSolar ; formulaire prérempli `?delivery=20` ; acompte de 100 € saisi sur `BL-2026-0005` ; génération d’une facture brouillon (5 lignes issues des BL regroupés, `total 1179,01 €`) regroupant 2 BL + avoir ; avoir `imputed_invoice_id` pointant sur la nouvelle facture et facture d’origine rafraîchie ; annulation du brouillon → avoir restauré sur la facture d’origine (`FAC-2026-0003`) et BL/avoir de nouveau proposés ; nouvelle génération + validation → statut `partially_paid`, solde affiché `674,37 €` (1 179,01 − 400 d’acomptes − 104,64 d’avoir), acompte 100 € saisi et acompte 300 € du seed (affectés au `BL-2026-0005`) transférés sur la facture, avoir imputé, plus aucun BL/avoir proposé ; API : `documents/16` renvoie `imputed_invoice`, `payments/{id}` renvoie l’allocation transférée (`document_type=invoice`), `stock` répond 200.
- **Arrondi, décimales, P.U. TTC, logo et PDF** (E2E HTTP, 39/39 vérifications) : voir Scénario J (§6) et §5.5 « PDF ».
- **Filtres vides** : `/ventes/facturation?third_party=`, `/ventes/factures?third_party=`, `/stocks?warehouse=`, `/stocks/mouvements?warehouse=`, `/admin/journal?user=`, `/finance/reglements?third_party=`, `/crm/opportunites?third_party=` → 200 (auparavant 400 `Input value … is invalid`).
- **Paramètres société, logo** : enregistrement des modes d’arrondi et décimales (persistance + message de succès) ; téléversement PNG/JPG ≤ 2 Mo → fichier `public/uploads/logos/logo-{companyId}-{random}.{png|jpg}`, ancien fichier supprimé au remplacement ; refus au-delà de 2 Mo ou si le fichier n’est pas une image valide ; suppression du logo → `company.logo = NULL` et fichier retiré.
- **Admin** : création/édition/désactivation d’utilisateur, rotation de jeton, paramètres société, dépôts, promotions, profil et changement de mot de passe.
- **Multi-société & langues** (E2E Web, 38/38 vérifications) : création de la société 2 (devise MAD, langue `fr`), adhésion de l’admin dans la société 2 avec rôle `facturier` ; sélecteur de société présent (2 adhésions) et bascule session ; tableau de bord société 2 avec langue société et rôle effectif ; sidebar société 2 (code + devise) ; `/tiers` société 2 vide (aucune donnée société 1), `/documents/6` société 1 → 404 depuis la société 2 ; facturier société 2 : `/finance/reglements` 200, `/admin/utilisateurs`, `/admin/societes` et création de devis → 403 ; retour société 1 : `/documents/6` 200 et données retrouvées. API : `/me` avec `X-Company-Id: 2` → société 2 + rôle `facturier` + 2 adhésions + permissions réduites ; tiers société 2 total 0 ; tiers société 1 → 404 ; création tiers refusée 403 ; `?company_id=2` idem ; non-membre `X-Company-Id: 2` → repli société 1 ; sans en-tête → société primaire 1 + admin. Langues : `?lang=en` → tableau de bord et menu traduits ; `?lang=ar` → `dir="rtl"`, libellés arabes (`لوحة التحكم`, `/tiers`) ; `POST /contexte/langue en` → session + `user.locale=en`, conservée sans paramètre ; retour `fr` conservé.
- **Planification, e-mails et relances** (E2E, 27/27 vérifications) : paramètres société enrichis (facturation auto, fréquence/jour, valorisation, péremption, SMTP, relances) enregistrés puis relus (cases cochées) ; facturation auto `daily` : 1er passage → sociétés traitées et factures brouillon créées en base, une seule par client, lignées depuis les BL, audit `auto_invoice`, `auto_invoicing_last_run_at` posé ; 2e passage même jour → 0 société/0 facture ; `--force` → aucune nouvelle facture (pas de doublon brouillon) ; relances : 1er passage → `email_log` ajoutés (`reminder`, `logged`, PDF joint), fichiers `.eml` dans `var/log/mail/`, facture échue `FAC-2026-0001` marquée relancée, audit ; 2e passage → 0 envoi ; écran `/finance/echeances` et journal des e-mails (`/admin/emails`, filtre `type=reminder`) 200.
- **Smoke delta** (59/59 vérifications) : PDF factures, fiche article (valorisation/stock/lots), pages par rôle (facturier : règlements et rapprochement 200, création devis 403, sociétés 403 ; commercial : CRM 200, nouveau devis 200, stocks 403, paramètres 403 ; stock : lots et réception 200, tiers 403 ; achats : commandes 200, règlements 403).

---

## 6. Scénarios de recette métier pas-à-pas

Les scénarios ci-dessous permettent à un valideur métier de rejouer la recette. Ils supposent le jeu de démonstration chargé (`app:seed-demo --reset`).

### Scénario A — Vente complète avec transformation partielle

1. Se connecter en `commercial@onefact.app` / `Demo123!`.
2. **Ventes → Devis** : ouvrir un devis `draft`, cliquer **Envoyer** → statut `sent`.
3. Cliquer **Accepter** → statut `accepted` (bouton de transformation disponible).
4. **Transformer en commande** : saisir une quantité partielle (ex. 1 sur 2) → commande créée en `draft`, le devis reste `accepted` avec un reliquat de 1.
5. Ouvrir la commande : vérifier les contrôles (tiers, encours, stock, remise, marge). Si un contrôle `danger` dérogeable s’affiche, renseigner une justification ; la confirmation exige alors un rôle `admin` ou `direction` (se reconnecter avec `direction@onefact.app` si besoin).
6. **Confirmer** la commande → statut `confirmed`, quantités réservées (warning si réservation partielle).
7. **Transformer en bon de livraison** (quantités partielles ou totales) → BL `draft` ; l’ouvrir, choisir un dépôt, **Valider** → BL `validated`, stock sorti, statut de la commande recalculé (`partially_delivered` ou `delivered`).
8. Depuis le BL validé, **Facturer** → facture `draft` ; l’ouvrir, vérifier les lignes, **Valider** → facture `validated`, échéance calculée.
9. Se connecter en `facturier@onefact.app` / `Demo123!`, **Finance → Règlements → Nouveau** : choisir le client, le montant, le mode, affecter au moins une facture ouverte (plafonné au solde). Enregistrer → statut de la facture `partially_paid` ou `paid`.
10. Vérifier l’**échéancier** (`Finance → Échéances`) et la **balance âgée**, puis générer le **PDF** de la facture.

### Scénario B — Achat et réception

1. Se connecter en `achat@onefact.app` / `Demo123!`.
2. **Achats → Commandes fournisseurs** : ouvrir un brouillon (ou en créer un vers un fournisseur), **Confirmer** → `confirmed`.
3. **Réceptionner** : saisir une quantité partielle → bon de réception `draft` ; l’ouvrir, choisir un dépôt, **Valider** → `validated`, entrée en stock, commande `partially_received` (puis `received` au solde des quantités).
4. Contrôler les mouvements dans **Stocks → Mouvements** et l’état des stocks.

### Scénario C — Avoir client

1. Depuis une facture validée (idéalement partiellement payée), se connecter en `commercial` ou `direction` et créer un **avoir** (transformation).
2. Éditer le brouillon d’avoir (quantités partielles éventuelles), puis **Valider** en cochant ou non **Remise en stock**.
3. Vérifier : avoir `validated` non annulable, stock crédité si remise en stock, statut de la facture recalculé (`paid` si solde soldé, sinon `partially_paid`).

### Scénario D — Réservation et annulation

1. Confirmer une commande client avec dépôt → vérifier `réservé` augmenté dans **Stocks** (sans mouvement).
2. Ouvrir la commande confirmée sans enfant actif, **Annuler** avec un motif → statut `cancelled`, réservation libérée, motif tracé dans le journal d’audit.
3. Tenter d’annuler une facture validée ou un BL validé → refus avec message explicite.

### Scénario E — Dérogation d’encours

1. Avec un client dont le plafond d’encours est faible (ou en réduisant son plafond dans la fiche tiers), préparer une commande qui dépasse le plafond.
2. En tant que `commercial`, tenter de confirmer → refus (dérogation réservée à la direction).
3. En tant que `direction`, confirmer avec une justification → commande confirmée ; vérifier dans **Administration → Journal d’audit** l’entrée `override` (alerte + motif).

### Scénario F — Scoping commercial

1. Se connecter en `commercial@onefact.app`. Noter les tiers listés (portefeuille : `owner = Léa Martin`).
2. Tenter d’accéder par URL à la fiche d’un tiers ou d’un document hors portefeuille → refus (403/404).
3. Vérifier que les listes de documents, le CRM, la finance, les rapports et les réponses API ne contiennent que son portefeuille.
4. Se connecter en `direction@onefact.app` → vision complète de la société.

### Scénario G — API

```bash
# Profil
curl -H "Authorization: Bearer of_live_demo_admin_7f3a9c2e1b4d" \
     http://127.0.0.1:8000/api/v1/me

# Factures validées triées par montant
curl -H "Authorization: Bearer of_live_demo_admin_7f3a9c2e1b4d" \
     "http://127.0.0.1:8000/api/v1/documents?type=invoice&status=validated&sort=amount_desc"

# Création de règlement idempotente (adapter l'ID de facture ouverte)
curl -X POST http://127.0.0.1:8000/api/v1/payments \
  -H "Authorization: Bearer of_live_demo_finance_5a3c1e9d7f70" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: recette-2026-001" \
  -d '{"third_party_id":1,"amount":"250.00","method":"virement","allocations":{"<id_facture_ouverte>":"250.00"}}'
```

### Scénario G (suite) — API règlement sur BL et facturation regroupée

```bash
# Acompte de 50,00 € sur le bon de livraison validé non facturé n° 17 (BL-2026-0004)
curl -X POST http://127.0.0.1:8000/api/v1/payments \
  -H "Authorization: Bearer of_live_demo_finance_5a3c1e9d7f70" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: recette-bl-2026-001" \
  -d '{"third_party_id":3,"amount":"50.00","method":"virement","allocations":{"17":"50.00"}}'

# Après validation de la facture issue des BL : l'allocation est transférée à la facture
curl -H "Authorization: Bearer of_live_demo_admin_7f3a9c2e1b4d" \
     http://127.0.0.1:8000/api/v1/payments/<id_reglement>

# Avoir : imputation sur la facture (d'origine ou regroupée)
curl -H "Authorization: Bearer of_live_demo_admin_7f3a9c2e1b4d" \
     http://127.0.0.1:8000/api/v1/documents/16
```

Rejouer la même commande avec la même clé : même réponse, en-tête `Idempotent-Replayed: true`, aucun second règlement.

> Le quota API est de 60 requêtes/minute par jeton. En cas de 429, attendre le délai indiqué par `Retry-After` (ou vider `var/cache` en développement pour le cache fichier du limiteur).

### Scénario I — Facturation regroupée, avoirs imputés et acomptes sur BL

1. Se connecter en `facturier@onefact.app` / `Demo123!` (ou `admin`, `direction`, `commercial` — permission `sales.validate`).
2. **Ventes → Facturation regroupée** (`/ventes/facturation`) : vérifier que la liste affiche, pour la période par défaut, les BL validés non facturés et les avoirs validés disponibles du client ; tester le filtre **Client** en laissant « Tous les clients » (la page reste en 200) et la période Du/Au (bornes permutées automatiquement si besoin).
3. Pour **TechnoSolar Industries** : cocher `BL-2026-0004` (623,78 €), `BL-2026-0005` (555,23 €) et l’avoir `AV-2026-0001` (104,64 €). Vérifier les totaux affichés (total retenu 1 179,01 €). Optionnel : **Générer la facture** → facture brouillon unique `FAC-2026-00xx` regroupant les 2 BL ; la fiche montre les **Bons de livraison facturés** et les **Avoirs imputés** ; les BL et l’avoir disparaissent de l’écran de facturation.
4. **Annuler** ce brouillon avec un motif : la facture passe `cancelled`, l’avoir redevient imputé sur sa facture d’origine (`FAC-2026-0003` repasse `partially_paid`) et les BL réapparaissent sur l’écran de facturation (aucune double facturation possible).
5. **Encaisser un acompte sur BL** : ouvrir `BL-2026-0005`, cliquer **Encaisser un acompte** (ou `/finance/reglements/nouveau?delivery=20`) → le formulaire est prérempli avec le client, le BL et le montant encaissable ; saisir 100 € et enregistrer → la fiche du règlement mentionne le BL, la fiche du BL affiche les acomptes encaissés et le reste à encaisser.
6. Générer à nouveau la facture regroupée (2 BL + avoir), vérifier le brouillon puis **Valider** → statut `partially_paid` ; les acomptes des BL (300 € pré-encodés et 100 € saisis) sont automatiquement transférés sur la facture, l’avoir y est imputé ; le PDF affiche les BL regroupés, les avoirs imputés et le solde.
7. Vérifier qu’aucun des deux BL ni l’avoir n’est encore proposé à la facturation, et que l’API refuse (422) un paiement sur un BL déjà facturé.
8. Depuis la fiche d’un avoir ou d’une facture, contrôler les liens **Voir le BL d’origine** / **Imputé sur** et les règlements affectés.

### Scénario J — Arrondi, décimales, P.U. TTC, logo et PDF pleine page

1. **Paramètres société** (admin) : Administration → Paramètres société, choisir le mode d’arrondi **demi-pair** (`half_even`) et **3 décimales**, enregistrer → message de confirmation ; recharger la page, les valeurs sont persistées.
2. **Catalogue** : ouvrir une fiche article (`/produits/1`) et la liste (`/produits?q=Lampe`) → le prix de vente HT et le **prix TTC** s’affichent avec 3 décimales (ex. `59,900 € HT` → `TTC 71,880 €`) ; le formulaire d’article rappelle la règle de calcul du P.U. TTC.
3. **Formulaire de devis** (`/documents/nouveau/quote`) : la colonne **P.U. TTC** est présente et l’aperçu `data-line-price-ttc` se met à jour à la saisie (HT × (1 − remise %) × (1 + TVA %)).
4. **Créer un devis** avec 2 lignes libres :
   - Ligne 1 : PU HT `10.0005`, TVA 20 % → PU stocké `10,001` (arrondi à 3 déc.), HT `10,001`, TVA `2,000`, TTC `12,001`, P.U. TTC `12,001`.
   - Ligne 2 : PU HT `8,125`, remise 50 %, TVA 20 % → remise `4,062` (demi-pair), HT `4,063`, TVA `0,813`, TTC `4,876`, P.U. TTC `4,875`.
   - Totaux du devis : sous-total `14,064`, remises `4,062`, TVA `2,813`, total `16,877`.
5. **Fiche du devis** (`/documents/{id}`) : colonne P.U. TTC alimentée (`12,001` / `4,875`), montants à 3 décimales, **logo société** affiché dans l’en-tête.
6. **PDF** (`/documents/{id}/pdf`) : 1 page A4, logo en en-tête, colonne P.U. TTC, montants `12,001`, `4,875`, `16,877`, `14,064`, `4,062`, `2,813` ; le tableau des lignes occupe le bas de la page (dernier contenu vers ~835/842 px).
7. **Logo** : dans Paramètres société, téléverser un PNG/JPG ≤ 2 Mo → le logo apparaît sur les documents de vente et d’achat (écran et PDF) et les rapports ; le fichier est créé dans `public/uploads/logos/` et l’ancien est supprimé. Tester un fichier > 2 Mo ou un fichier non image → message d’erreur, aucun changement. Supprimer le logo → disparition des écrans/PDF et suppression du fichier.
8. **Retour à l’état de démonstration** : remettre `half_up` et 2 décimales, restaurer le logo de démo (`onefact-demo.png`) ou recharger le seed (`app:seed-demo --reset`).

### Scénario H — Sécurité CSRF

1. Se connecter, ouvrir un formulaire (ex. nouveau tiers).
2. Soumettre le POST sans `_token` (outil type `curl` avec le cookie de session) → 400, aucune création.
3. Soumettre avec le jeton `_token` mais sans `Origin`/`Referer` de même origine → refus.
4. Dans le navigateur, la soumission normale fonctionne (jeton et en-têtes présents).

### Scénario K — Multi-société et langues

1. En `admin@onefact.app`, ouvrir **Administration → Sociétés** (`/admin/societes`) : vérifier la société `ONE FACT` et ses 6 adhésions actives.
2. Créer une société 2 (nom, code, devise `MAD`, langue `fr`), puis ajouter l’admin comme membre de la société 2 avec le rôle `facturier`.
3. Le sélecteur de société apparaît dans la barre latérale (2 adhésions) ; basculer sur la société 2 : le tableau de bord affiche la langue de la société et le rôle effectif `facturier` ; la sidebar indique le code et la devise de la société 2.
4. Vérifier l’isolation : `/tiers` est vide (aucune donnée de la société 1), `/documents/6` (société 1) → 404 ; en rôle effectif `facturier` : `/finance/reglements` 200, `/admin/utilisateurs`, `/admin/societes` et création de devis → 403.
5. Revenir sur la société 1 : les données sont retrouvées. Tenter de rétrograder/retirer le dernier admin actif d’une société → refus.
6. Langues : `?lang=en` → interface et menu en anglais ; `?lang=ar` → `dir="rtl"` et libellés arabes ; changement via le sélecteur de langue (`POST /contexte/langue`) → session + `User.locale` mis à jour et conservé sans paramètre.

### Scénario L — Variantes, lots, péremption et valorisation

1. **Produits → Nouveau** : créer un article stockable avec valorisation `FIFO` (ou CUMP), suivi `lot`.
2. Ouvrir la fiche de l’article : ajouter des **variantes** (SKU, attributs, prix, coût, code-barres) ; constater le stock par variante et par dépôt.
3. **Stocks → Réception** : enregistrer une entrée avec dépôt, quantité, lot, date de péremption et coût unitaire → le lot est créé, le niveau de stock et le mouvement `receipt` sont visibles ; le CUMP de l’article (`avgCost`) est recalculé pour un article CUMP.
4. Vendre une quantité (devis → commande → BL validé) : le stock sort en FIFO par date de péremption puis date de réception, lot par lot.
5. **Stocks → Lots** : visualiser les lots, quantités restantes et alertes de péremption selon `expiryAlertDays` ; transférer du stock entre dépôts → les lots suivent (sortie FIFO source, recréés à destination).

### Scénario M — Règlements étendus et rapprochement bancaire

1. En `facturier`, **Finance → Règlements** : ouvrir un règlement `posted`, le **modifier** (montant, mode, date, référence, affectations) → statuts des factures recalculés.
2. **Rapprocher** le règlement (référence bancaire) puis tenter de l’**annuler** → refus (« Dé-rapprochez le règlement bancaire avant de l’annuler. »). Dé-rapprocher, puis annuler avec motif → règlement `cancelled`, affectations libérées, solde de facture restauré.
3. Enregistrer un règlement partiellement non affecté puis le **rembourser** dans la limite du montant net non affecté → remboursement enregistré ; au-delà → refus.
4. **Finance → Rapprochement bancaire** : importer un relevé CSV (`date;libellé;montant;référence`) → lignes créées, appariement automatique par montant/référence ; pointer/dé-pointer manuellement une ligne et vérifier le statut du règlement lié.

### Scénario N — E-mails, relances et facturation planifiée

1. **Administration → Paramètres société** : renseigner SMTP (hôte, port, utilisateur, chiffrement, expéditeur) ; laisser l’envoi réel désactivé pour le mode journalisé ; activer relances (délai 7 j) et facturation auto (fréquence `daily`).
2. **Administration → E-mails** : visualiser le journal (`email_log`), tester un envoi ; constater les fichiers `.eml` dans `var/log/mail/`.
3. Ouvrir une facture et cliquer **Envoyer** puis **Relancer** → e-mails journalisés avec PDF joint, `last_reminder_at` posé.
4. Lancer `php bin/console app:invoicing:auto --date=2026-12-20` → un brouillon de facture unique par client avec BL validés non facturés (avoirs disponibles imputés), audit `auto_invoice`, `auto_invoicing_last_run_at` ; relancer le même jour → aucune société traitée ; `--force` → aucun doublon de brouillon.
5. Lancer `php bin/console app:reminders:send --date=2026-12-20` → seule la facture ouverte échue depuis ≥ 7 j est relancée (`FAC-2026-0001`), e-mail `logged` avec PDF ; relancer le même jour → 0 envoi.

### Scénario O — API complète et webhooks

1. Sans jeton : `GET /api/v1/openapi.json` → 200 public (40 chemins, 62 opérations). Sans jeton sur `/api/v1/me` → 401.
2. Avec le jeton admin : `/me`, CRUD tiers (avec `Idempotency-Key` rejouée → `Idempotent-Replayed: true`), création d’un article `fifo` + suivi lot, variante, réception de stock (lot), ajustement, transfert, cycle devis → commande → BL → facture regroupée → validation → envoi → relance → PDF.
3. Règlements : création affectée à une facture, PATCH, rapprochement, annulation refusée tant que rapproché (422) puis acceptée après dé-rapprochement, remboursement partiel, import CSV et pointage/dé-pointage.
4. Webhooks : créer un abonnement pointant vers un récepteur local (`http://127.0.0.1:8012/hook`), envoyer `POST /api/v1/webhooks/{id}/test` → livraison `delivered`, vérifier côté récepteur la signature HMAC SHA-256 (`X-OneFact-Signature: sha256=…`) ; consulter le journal des livraisons, relancer une livraison, supprimer l’abonnement (204 puis 404).

---

## 7. Anomalies détectées et corrections

| # | Anomalie | Correction |
|---|---|---|
| 1 | Résultats scalaires DQL/ORM sans alias dont la clé commençait à `1` (lecture de compteurs/sommes) | Alias explicites ou lecture indexée correcte dans les requêtes concernées. |
| 2 | Variable `$today` / dates non normalisées dans les calculs de retard et d’échéance | Normalisation à `new \DateTimeImmutable('today')` ; `date_fr` n’accepte que `DateTimeInterface`. |
| 3 | Conflit de variable Twig `alerts` avec la variable globale d’alertes de `base.html.twig` | Renommage en `appAlerts` dans les gabarits/contrôleurs concernés. |
| 4 | Validation de type insuffisante sur certains payloads API (types/statuts) | Listes blanches (`type`, `status`, `sort`, `method`, dates) et retour 422 `validation_error`. |
| 5 | Documentation `docs/openapi.yaml` invalide YAML (descriptions non quotées contenant `: `, champs `outstanding`/`credit_total` écrits `type: number, format: double`) | Mise entre guillemets des scalaires concernés, éclatement des champs en `type` + `format` ; parseur YAML et résolution des `$ref` validés. |
| 6 | Protection CSRF des POST Web avec la configuration stateless Symfony | Ajout du jeton `_token` dans tous les formulaires/actions et envoi des en-têtes `Origin`/`Referer` par les clients HTTP de test ; vérification systématique côté contrôleur. |
| 7 | Quota API non isolé par jeton | Limiteur `sliding_window` 60/min avec clé = hash du jeton Bearer (sinon IP), en-têtes `X-RateLimit-*` et `Retry-After`. |
| 8 | Risque de double livraison/facturation | Reliquats calculés à partir des enfants non annulés ; contrôle de quantité demandée ≤ reliquat ; aucun document supprimé ; en facturation regroupée, les BL inclus dans un brouillon (factures non annulées, brouillons inclus) ne sont plus proposés et le contrôle est refait au moment de la génération. |
| 9 | Filtres `select` « Tous les clients » / dépôt vide / utilisateur vide (`?third_party=`, `?warehouse=`, `?user=`) → HTTP 400 `Input value "third_party" is invalid` (`InputBag::getInt()` sur chaîne vide) | Helper `BaseController::inputInt()` tolérant (vide ∘ non numérique → valeur par défaut) ; remplacement des 57 appels `getInt()` des contrôleurs ; `third_party_id` correctement relu au POST de génération ; test de non-régression sur tous les écrans à filtre `select`. |
| 10 | Facture brouillon issue d’une facturation regroupée : date de période affichée en erreur Twig (`date_fr()` appelée avec une chaîne) | Utilisation du filtre Twig `date('d/m/Y')` dans `document/invoicing.html.twig`. |
| 11 | Alias DQL `u` en collision / comptages sans alias explicite dans les nouvelles requêtes (sociétés, adhésions, alerte péremption) | Alias explicites et lectures scalaires corrigées ; `doctrine:schema:validate` et E2E au vert. |
| 12 | Événement de test webhook absent de la liste blanche `WebhookService::EVENTS` | Ajout de `webhook.test` ; livraison test `delivered`, signature HMAC vérifiée. |
| 13 | `DocumentService::validateCreditNote` : contrôle d’éligibilité des lignes d’avoir ne tenait pas compte du suivi par lot | Utilisation de `$line->product->usesLots()`. |
| 14 | `ApiExceptionSubscriber` : injection de `%kernel.debug%` manquante ; `ApiFinanceController::bankLines` et exclusion `../src/I18n/` du conteneur | Constructeur corrigé, contrôleur aligné, `config/services.yaml` exclut `../src/I18n/` ; `lint:container` OK. |
| 15 | Migration `Version20261219090000` : colonne `company.active` absente du modèle après ajout | Colonne `active` ajoutée à `Company` (`BOOLEAN DEFAULT 1 NOT NULL`) et incluse dans la migration ; `doctrine:schema:validate` OK. |
| 16 | Campagne API : annulation d’un règlement rapproché attendue en 422, rejeu idempotent des réceptions/transferts, `servers.url` OpenAPI pointant sur `/` | Scénarios de test alignés sur les règles (refus 422 si rapproché, dé-rapprochement préalable) ; `OpenApiService` : `servers.url = /api/v1` ; `app:openapi:dump` régénéré. |

---

## 8. Limites, écarts et tests complémentaires recommandés

### 8.1 Non exécuté dans cette recette

- **Tests de charge et performance** : temps de réponse sur volumétrie importante (milliers de documents), concurrence d’écriture SQLite.
- **Exercice de restauration** : procédure de sauvegarde/restauration décrite dans `EXPLOITATION.md`, à répéter sur un environnement de préproduction avec mesure du temps de reprise (RTO/RPO à fixer).
- **Compatibilité navigateurs** : tests effectués sur le navigateur du poste de développement ; valider Chrome/Edge/Firefox/Safari et tablettes/mobiles (dont affichage RTL arabe).
- **Déploiement production** : virtual hosts Nginx/Apache, HTTPS/HSTS, permissions fichiers, `APP_ENV=prod`, `APP_DEBUG=0`.
- **Idempotence inter-sociétés (409 `idempotency_conflict`)** : implémentée, non exercée en E2E car la campagne delta crée la société 2 mais ne rejoue pas une clé de la société 1 depuis la société 2.
- **Accès API concurrents** et comportement du rate limiter derrière plusieurs instances (cache partagé requis).
- **Tests automatisés** : aucune suite PHPUnit/Behat livrée ; les campagnes E2E sont des scripts hors dépôt ; à intégrer en CI (§8.3).
- **Envoi SMTP réel** : l’envoi a été validé en mode journalisé (`logged`, `.eml` dans `var/log/mail/`) ; un envoi via un serveur SMTP externe réel (STARTTLS/SSL, AUTH LOGIN) reste à valider sur l’environnement cible.
- **Webhooks** : livraison synchrone vers un récepteur local ; comportement sur récepteur lent/indisponible (timeouts 2 s/4 s), relances et volume à éprouver.
- **PostgreSQL/MySQL** : non testés ; les 4 migrations (`Version20261217011324`, `Version20261217023000`, `Version20261217030000`, `Version20261219090000`) sont spécifiques SQLite.

### 8.2 Écarts assumés par rapport au cahier des charges

- **Multi-société** : adhésions, sélecteur Web, en-tête/paramètre API, rôles par société et écran `/admin/societes` livrés ; restent hors périmètre la consolidation inter-sociétés dans les rapports, la suppression de société depuis l’interface et l’auto-inscription.
- **Règlements** : annulation, modification et remboursement partiel livrés (écran + API) ; le remboursement ne génère pas automatiquement d’avoir et le rapprochement bancaire est manuel/CSV (pas de connexion bancaire directe, pas de multi-devises).
- **Stock** : valorisation `standard`, `fifo`, `cump`, variantes, lots et péremption livrés ; pas de numéros de série individuels, ni d’inventaire tournant guidé, ni de réservation par lot.
- **E-mails et relances** : envoi réel via SMTP natif et mode journalisé `.eml` ; traitements synchrones (pas de file d’attente asynchrone), relance automatique à délai unique (`reminderDelayDays`).
- **Facturation automatique** : planifiée par société (`daily`, `weekly`, `monthly`) via le cron `app:invoicing:auto` ; elle produit des **brouillons** par client (validation manuelle) et ignore les clients ayant déjà un brouillon.
- **API** : l’API v1 couvre profil, catalogue/variantes, tiers, documents et transitions, facturation regroupée, PDF, règlements/relevé, stock/lots et webhooks (40 chemins, 62 opérations) ; l’administration (utilisateurs, paramètres, promotions, adhésions) reste en Web.
- **Webhooks** : livraison synchrone bornée (2 s/4 s), relance manuelle ou globale via l’API, pas de backoff automatique ni de file ; pas de webhooks entrants.
- **Langues** : interface et documents en fr/en/ar (RTL) ; les données saisies (désignations, noms) ne sont pas traduites.
- **Génération de migrations** : pour SQLite uniquement.

### 8.3 Tests à ajouter

1. **Tests unitaires** des services : `PriceResolver`, `ControlService`, `DocumentService::getRemainingQuantity`, `InvoiceService::getBalance/getAging`, `StockService::move/reserve/transfer/receive`, `PaymentService` (affectations, annulation, remboursement, rapprochement, relevé), `InvoicingSchedulerService::isDue`, `ReminderService`, `WebhookService`, `AmountService` (déjà couvert), `TranslatorService`.
2. **Tests fonctionnels Symfony** (`WebTestCase`) : authentification, CSRF, RBAC multi-société, scoping, parcours de transformation partielle, bascule de langue/RTL, exports.
3. **Tests API** : contrat OpenAPI (validation de schémas), idempotence (rejeu + 409 inter-sociétés), 429, pagination/tris, webhooks signés.
4. **Tests de restauration** et de mise à jour/retour arrière (y compris exécution des 4 migrations sur une base de production simulée).
5. **Tests de charge** (k6/Gatling) sur les listes, l’API, les rapports et la facturation automatique.
6. **Tests d’accessibilité** (contrastes, navigation clavier de la palette et des formulaires, rendu RTL).
7. **Tests d’intégration externes** : envoi SMTP réel (serveur de test type Mailpit), récepteur webhook indisponible/lent, restauration.

### 8.4 Critères d’acceptation proposés

- Tous les scénarios métier A–O validés par le métier.
- Aucune anomalie bloquante ou majeure ouverte.
- Lint et validation de schéma au vert sur la version livrée.
- Procédure de sauvegarde/restauration exécutée avec succès sur préproduction.
- Un envoi SMTP réel et une réception webhook signée validés sur l’environnement cible.
- Comptes et jetons de démonstration révoqués/remplacés en production.

---

## 9. Procès-verbal de recette (modèle)

```
PROCÈS-VERBAL DE RECETTE — Plateforme ONE FACT
Date : ____ / ____ / ________        Version / lot : ____________________
Environnement : ____________________  URL : ____________________________
Participants :
  - Maîtrise d'ouvrage : ______________________________________________
  - Maîtrise d'œuvre    : ______________________________________________
  - Utilisateurs clés   : ______________________________________________

Périmètre recetté :
  [ ] Installation / migration / seed        [ ] Sécurité (RBAC, CSRF, scoping)
  [ ] Tiers, catalogue, CRM                  [ ] Ventes (devis → facture)
  [ ] Achats et réceptions                   [ ] Stocks (transferts, ajustements)
  [ ] Finance et recouvrement                [ ] Rapports, exports, PDF
  [ ] API v1 et limitation de débit          [ ] Administration et audit

Résultats :
  Scénarios exécutés : ____    Réussis : ____    En échec : ____
  Anomalies bloquantes : ____  Majeures : ____   Mineures : ____

Décision :
  [ ] Recette prononcée (avec réserves ci-dessous)
  [ ] Recette ajournée — nouvelles vérifications demandées

Réserves / actions correctives :
  ____________________________________________________________________
  ____________________________________________________________________

Signatures :
  Maîtrise d'ouvrage : ______________________  Date : ______________
  Maîtrise d'œuvre    : ______________________  Date : ______________
```
