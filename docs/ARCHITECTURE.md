# ONE FACT — Dossier d’architecture technique

> Document destiné aux équipes techniques (développement, intégration, exploitation).  
> Il décrit l’architecture logique, le modèle de données, les services métier, les workflows, la sécurité et les choix techniques de la plateforme **ONE FACT** (gestion commerciale 100 % Full Web).  
> Documents liés : [`openapi.yaml`](openapi.yaml), [`RECETTE.md`](RECETTE.md), [`EXPLOITATION.md`](EXPLOITATION.md), [`GUIDE_ADMINISTRATEUR.md`](GUIDE_ADMINISTRATEUR.md), [`GUIDE_UTILISATEUR.md`](GUIDE_UTILISATEUR.md).

---

## Sommaire

1. [Objectifs et périmètre](#1-objectifs-et-périmètre)
2. [Vue d’ensemble](#2-vue-densemble)
3. [Choix technologiques](#3-choix-technologiques)
4. [Organisation du code](#4-organisation-du-code)
5. [Couche présentation (Twig, CSS, JavaScript)](#5-couche-présentation-twig-css-javascript)
6. [Couche HTTP : contrôleurs et routage](#6-couche-http--contrôleurs-et-routage)
7. [Couche métier : services](#7-couche-métier--services)
8. [Modèle de données](#8-modèle-de-données)
9. [Workflows et machines à états](#9-workflows-et-machines-à-états)
10. [Règles de calcul et de gestion](#10-règles-de-calcul-et-de-gestion)
11. [Sécurité](#11-sécurité)
12. [API](#12-api)
13. [Journal d’audit](#13-journal-daudit)
14. [Runtime, configuration et déploiement](#14-runtime-configuration-et-déploiement)
15. [Limites, dette technique et évolutions](#15-limites-dette-technique-et-évolutions)

---

## 1. Objectifs et périmètre

ONE FACT couvre le cycle commercial complet d’une PME :

**Prospect / tiers → opportunité → devis → commande client → bon de livraison → facture → règlement**, avec en parallèle les **achats** (commande fournisseur → bon de réception), les **stocks multi-dépôts**, le **CRM**, le **recouvrement** (échéancier, balance âgée, relances), le **reporting/export**, l’**administration** et une **API REST versionnée**.

Principes directeurs :

- **Full Web** : aucune installation client ; interface accessible depuis un navigateur, responsive, en français, anglais et arabe (RTL).
- **Multi-société** : adhésions par société avec rôle propre, société active sélectionnable en Web et par API, isolation stricte des données.
- **Règles métier au serveur** : toutes les règles sensibles (statuts, reliquats, stock, encours, permissions, scoping, CSRF) sont vérifiées côté serveur, jamais uniquement dans l’interface.
- **Traçabilité** : audit horodaté des opérations sensibles, numérotation séquentielle, mouvements de stock, lots, journal des e-mails, livraisons webhooks, historique de transformation.
- **Simplicité d’exploitation** : SQLite par défaut (aucun serveur de base à administrer), assets statiques locaux (aucun CDN ni build Node.js requis), SMTP natif et mode journalisé `.eml`.

---

## 2. Vue d’ensemble

```
┌──────────────────────────────────────────────────────────────────────┐
│                         Navigateur Web                               │
│  Twig (HTML rendu serveur, fr/en/ar RTL) · CSS app.css · JS app.js ·  │
│  Lucide · Chart.js (assets locaux) · palette Ctrl+K · formulaires ·   │
│  sélecteur de société · bascule de langue                             │
└───────────────────────────────┬──────────────────────────────────────┘
                                │ HTTP(S) — sessions (cookies) / Bearer
┌───────────────────────────────▼──────────────────────────────────────┐
│                      Symfony 7.4 (PHP 8.2+)                          │
│                                                                      │
│  Firewall Web (main)                 Firewall API (api, stateless)   │
│  ├─ form_login + CSRF                ├─ ApiTokenAuthenticator        │
│  ├─ login_throttling (5/min)         ├─ ApiRateLimitSubscriber       │
│  ├─ LocaleSubscriber (fr/en/ar)      └─ ApiExceptionSubscriber       │
│  └─ session / remember_me                                            │
│                                                                      │
│  Contrôleurs (21 concrets + BaseController + ApiConcern)             │
│  ├─ Pages métier : Dashboard, ThirdParty, Product, Crm, Document,    │
│  │   Stock, Finance, Report, Search, Admin, Context, Security, Health│
│  └─ API : ApiController, ApiDocumentActions, ApiFinance, ApiStock,   │
│      ApiWebhook, ApiCatalogWrite, CatalogApi, OpenApi                │
│                                                                      │
│  Couche services (règles métier — 23 services)                       │
│  DocumentService · StockService · PaymentService · InvoiceService     │
│  InvoicingSchedulerService · ReminderService · MailService ·         │
│  WebhookService · CompanyContext · TranslatorService ·               │
│  ControlService · PriceResolver · NumberGenerator · AuditService     │
│  AmountService · PermissionService · AccessService · AlertService ·  │
│  SearchService · OpenApiService · ApiPresenter · MenuBuilder ·       │
│  PdfService                                                          │
│                                                                      │
│  BaseController : denyPerm(), checkCsrf(), currentUser(), company()  │
└───────────────────────────────┬──────────────────────────────────────┘
                                │ Doctrine ORM 3.8 / DBAL
┌───────────────────────────────▼──────────────────────────────────────┐
│  Base de données — 24 tables                                         │
│  SQLite : var/data.db (défaut, testé)                                │
│  PostgreSQL / MySQL : support DBAL, migrations à régénérer/tester    │
└──────────────────────────────────────────────────────────────────────┘
```

### Flux d’une requête Web typique

1. `public/index.php` démarre le noyau Symfony (`APP_ENV`, `APP_DEBUG`).
2. Le firewall `main` vérifie la session (ou redirige vers `/login`). `LocaleSubscriber` détermine la langue (session, utilisateur, société, `?lang=`) et configure `TranslatorService` (fr/en/ar, RTL pour l’arabe).
3. Le routeur résout la route ; l’action du contrôleur appelle `denyPerm()`, charge la société active (`CompanyContext` → `company()` et rôle effectif de l’adhésion), le cas échéant vérifie l’accès à la ressource via `AccessService` et le jeton CSRF (`checkCsrf()`).
4. Le contrôleur délègue les règles métier aux services (`DocumentService`, `StockService`, `PaymentService`, `MailService`, etc.) qui appliquent les contrôles et écrivent l’audit (`AuditService`), puis `flush()` Doctrine.
5. Le contrôleur redirige (PRG) ou rend un gabarit Twig ; `base.html.twig` injecte le menu (`app_menu()`), les alertes (`app_alerts()`), les permissions (`can()`), le sélecteur de société, la langue et les fonctions de formatage (`money`, `qty`, `date_fr`, `status_class`, `trans`…).

### Flux d’une requête API v1

1. Le firewall `api` (`^/api/v1`, `stateless: true`) délègue l’authentification à `ApiTokenAuthenticator` (en-tête `Authorization: Bearer <jeton>`) ; le jeton est résolu vers l’utilisateur actif.
2. `ApiRateLimitSubscriber` (priorité 8 sur `kernel.request`) applique le quota de 60 requêtes/minute par jeton (clé = hash SHA-256 du jeton, sinon IP) avant le contrôleur.
3. `CompanyContext` résout la société active depuis `X-Company-Id` ou le paramètre de requête `company_id` (adhésion active obligatoire, sinon repli sur la société primaire) et le rôle effectif de l’utilisateur dans cette société.
4. Le contrôleur API vérifie les permissions (`PermissionService`), applique le scoping (`AccessService`), pagine et formate la réponse JSON (`ApiPresenter`), gère l’idempotence (`Idempotency-Key`) et déclenche les webhooks le cas échéant.
5. En cas d’erreur, `ApiExceptionSubscriber` convertit exceptions et erreurs HTTP en JSON normalisé `{"error": "...", "message": "..."}`.

---

## 3. Choix technologiques

| Domaine | Choix | Justification |
|---|---|---|
| Langage | PHP ≥ 8.2 (validé sur 8.4) | Large disponibilité en hébergement, performances, typage fort. |
| Framework | Symfony 7.4 (FrameworkBundle, SecurityBundle, TwigBundle, RateLimiter, Validator, Form, Console) | Sécurité, routeur, DI, firewall, rate limiter intégrés ; LTS de la génération 7.4. |
| ORM | Doctrine ORM 3.8 + DBAL + Migrations 4 | Mapping par attributs PHP, QueryBuilder paramétré, migrations versionnées. |
| Base | SQLite (`var/data.db`) par défaut | Zéro administration, sauvegarde fichier, suffisant pour PME ; multi-société gérée applicativement ; PostgreSQL/MySQL possibles via `DATABASE_URL` après régénération des migrations. |
| Templating | Twig 3 + `AppExtension` + i18n maison `TranslatorService` | Rendu serveur, échappement automatique, macros réutilisables (`_macros.html.twig`), dictionnaires `src/I18n/{fr,en,ar}.php`, RTL arabe. |
| PDF | `dompdf/dompdf` 3.1 | Génération A4 100 % PHP, sans dépendance système, gabarit dédié `document/pdf.html.twig` (logo, P.U. TTC, variantes/lots, BL regroupés). |
| E-mails | Client SMTP natif PHP (STARTTLS/SSL, AUTH LOGIN) + journal `email_log` / `.eml` | Aucune dépendance externe ; mode journalisé quand l’envoi réel est désactivé. |
| Front | CSS et JS natifs, Lucide, Chart.js, police Inter en local | Aucun pipeline Node.js ; fonctionne sans accès Internet ; temps de chargement maîtrisé. |
| Sécurité | Firewall Symfony, CSRF stateless, RateLimiter, tokens `of_live_…`, webhooks HMAC | Défense en profondeur, sans dépendance externe. |
| Tests | Linters Symfony, `doctrine:schema:validate`, campagnes E2E HTTP/API/Web/planification, smoke navigateur | Voir [`RECETTE.md`](RECETTE.md) ; pas de suite PHPUnit livrée. |

---

## 4. Organisation du code

```
ONE FACT/
├─ bin/console                      # Console Symfony
├─ config/
│  ├─ bundles.php                   # Bundles actifs
│  ├─ services.yaml                 # Autowiring de src/ (hors Entity/Kernel)
│  ├─ routes.yaml                   # (si présent) routes globales
│  ├─ routes/                       # framework (erreurs dev), security (logout)
│  ├─ packages/
│  │  ├─ doctrine.yaml              # DATABASE_URL, mappings attributs App\Entity
│  │  ├─ doctrine_migrations.yaml   # migrations/
│  │  ├─ security.yaml              # providers, firewalls api/main, access_control
│  │  ├─ csrf.yaml                  # protection CSRF stateless (submit, authenticate, logout)
│  │  ├─ rate_limiter.yaml          # limiter api : sliding_window 60/minute
│  │  ├─ framework.yaml             # secret, session
│  │  ├─ routing.yaml               # default_uri pour la CLI
│  │  ├─ twig.yaml, cache.yaml, validator.yaml, property_info.yaml
│  ├─ preload.php, reference.php
├─ migrations/                      # 4 migrations SQLite
│  ├─ Version20261217011324.php     # Migration initiale (17 tables)
│  ├─ Version20261217023000.php     # Delta : imputation des avoirs (imputed_invoice_id + backfill)
│  ├─ Version20261217030000.php     # Delta : paramètres montants (rounding_mode, amount_decimals) et logo société
│  └─ Version20261219090000.php     # Delta : multi-société, variantes, lots, règlements étendus, relevé bancaire, e-mails, webhooks, planification
├─ public/
│  ├─ index.php                     # Point d’entrée Web
│  ├─ favicon.svg
│  ├─ css/app.css                   # Design system complet (dont styles RTL)
│  ├─ js/app.js                     # Interactions (palette, kanban, formulaires, graphiques)
│  ├─ fonts/                        # Inter 400–800 (latin / latin-ext)
│  ├─ uploads/logos/                # Logos société téléversés (PNG/JPG, ≤ 2 Mo)
│  └─ vendor/                       # lucide.min.js, chart.umd.min.js (copies locales)
├─ src/
│  ├─ Kernel.php
│  ├─ Command/                      # 4 commandes : SeedDemo, AutoInvoicing, SendReminders, OpenApiDump
│  ├─ Controller/                   # 21 contrôleurs concrets + BaseController abstrait + ApiConcern
│  ├─ Entity/                       # 24 entités Doctrine (24 tables)
│  ├─ EventSubscriber/              # 4 subscribers : ApiException, ApiRateLimit, Locale, Login
│  ├─ I18n/                         # Dictionnaires fr.php, en.php, ar.php (hors conteneur)
│  ├─ Security/ApiTokenAuthenticator.php
│  ├─ Service/                      # 23 services métier (dont CompanyContext, TranslatorService, StockService, PaymentService, MailService, ReminderService, InvoicingSchedulerService, WebhookService, OpenApiService, ApiPresenter…)
│  └─ Twig/AppExtension.php         # Fonctions/filtres Twig (dont trans, locale, company, logo)
├─ templates/                       # 47 gabarits Twig (dont erreurs, admin sociétés/e-mails, finance rapprochement)
├─ docs/                            # Documentation (ce dossier, recette, exploitation, guides, OpenAPI)
├─ var/                             # cache, logs, journal e-mails var/log/mail/*.eml, base SQLite (data.db)
├─ vendor/                          # Dépendances Composer
├─ .env, .env.dev                   # Variables d’environnement
├─ composer.json, composer.lock
└─ README.md
```

Conventions :

- Entités à **propriétés publiques** (accès direct dans contrôleurs/services/Twig), types PHP stricts, attributs `#[ORM\...]`.
- Colonnes et tables en `snake_case` (stratégie de nommage Doctrine `underscore`).
- Services sans état persistant (sauf cache mémoire `PriceResolver`), injectés par autowiring.
- Contrôleurs fins : validation d’entrée, permissions, orchestration, flash/redirection ; règles métier dans les services.

---

## 5. Couche présentation (Twig, CSS, JavaScript)

### 5.1 Gabarits Twig (47 fichiers)

- `base.html.twig` : squelette commun (sidebar sombre, topbar, **sélecteur de société** issu des adhésions actives, **bascule de langue** fr/en/ar, barre de recherche, palette Ctrl+K, conteneur de notifications flash, modale de confirmation, chargement des assets locaux, méta `csrf-token` et `app-currency`, attribut `dir="rtl"` en arabe).
- `_macros.html.twig` : composants réutilisables (badges de statut, en-têtes de page, champs, pagination, états vides, tableaux).
- Dossiers de modules : `dashboard/`, `thirdparty/` (liste, fiche, formulaire), `product/` (liste, fiche avec variantes, formulaire), `crm/` (opportunités, fiche, formulaire, activités et formulaire), `document/` (liste, formulaire, fiche, transformation, **facturation regroupée**, PDF), `stock/` (état, mouvements, **lots**, réception, transfert, ajustement), `finance/` (règlements, formulaire, **modification**, fiche détail, échéances, **rapprochement bancaire**), `report/`, `search/`, `security/`, `admin/` (utilisateurs + formulaire, paramètres, **sociétés et adhésions**, **journal des e-mails**, audit, profil), `bundles/TwigBundle/Exception/` (pages 403/404/500 et gabarit d’erreur).
- `document/pdf.html.twig` : gabarit A4 dédié à Dompdf (en-tête compact avec logo, client/fournisseur, tableau des lignes pleine page, colonne P.U. TTC, variante/lot/péremption, totaux, mentions TVA, BL regroupés, avoirs imputés, pied de page légal).

### 5.2 Fonctions Twig (`AppExtension`)

| Fonction / filtre | Rôle |
|---|---|
| `can(permission)` | Vrai si l’utilisateur courant possède la permission dans la société active (via `PermissionService`). |
| `app_menu()` | Menu latéral filtré par permissions (`MenuBuilder`), avec clé active. |
| `app_alerts()` | Groupes d’alertes (factures échues, stock bas, **lots proches de la péremption**, actions CRM en retard), scopés pour le commercial (`AlertService`, mémoïsé par requête). |
| `t(key, params)` | Traduction via `TranslatorService` (fr/en/ar, paramètres `%…%`). |
| `app_locale()`, `app_dir()` | Langue courante et sens d’écriture (`ltr` / `rtl`). |
| `active_company()`, `active_role()`, `active_role_label()`, `company_memberships()` | Société active, rôle effectif dans cette société, libellé du rôle, liste des adhésions actives (sélecteur). |
| `available_locales()` | Langues proposées (`fr`, `en`, `ar`). |
| `logo_url(company)`, `logo_data_uri(company)` | URL publique du logo société / data URI base64 pour les PDF et exports. |
| `money`, filtre `money` | Formatage monétaire localisé (symbole de la devise de la société, décimales société). |
| `qty`, filtre `qty` | Formatage des quantités (jusqu’à 3 décimales). |
| `date_fr`, `datetime_fr`, filtre `date_fr` | Formatage `d/m/Y` et `d/m/Y H:i` (`DateTimeInterface` requis). |
| `status_class(status)` | Classe CSS de badge (`success`, `info`, `warning`, `danger`, `muted`, `neutral`). |
| `initials(name)`, filtre `initials` | Initiales pour avatars. |
| `pct(value)` | Formatage pourcentage. |

### 5.3 Feuilles de style (`public/css/app.css`)

Design system « premium » : palette bleu/indigo (`--primary: #3b5bfd`, `--indigo: #4f46e5`, `--violet: #7c3aed`), sidebar noire, cartes, tableaux denses, badges de statut, onglets, filtres, formulaires, modales, kanban, KPI, graphes, `toast`/flash, responsive (breakpoints mobile/tablette), police Inter auto-hébergée (`@font-face` locaux, aucun appel externe). Le CSS est organisé par composants et par modules ; aucun framework CSS externe n’est chargé.

### 5.4 Comportements front (`public/js/app.js`)

- **Palette de commandes `Ctrl+K` / `⌘K`** : navigation rapide (pages autorisées), actions rapides (nouveau devis, nouveau tiers…), recherche distante debouncée sur `/api/quick-search?q=…` (à partir de 2 caractères), navigation clavier.
- **Kanban CRM** : glisser-déposer des opportunités → `POST /crm/opportunites/{id}/etape` avec jeton CSRF (la permission et la validation restent serveur).
- **Formulaires de documents** : ajout/suppression de lignes, sélection d’article via `/api/catalog/products`, calcul live remise/TVA/totaux, résolution du prix et du stock, contrôle de disponibilité indicatif (le contrôle bloquant est serveur).
- **Formulaire de règlement** : chargement des factures ouvertes et des bons de livraison validés à encaisser du client via `/api/catalog/third-party/{id}/open-invoices`, lignes d’affectation groupées (factures / BL) plafonnées au solde ou au restant encaissable, calcul du total affecté et du reste non affecté.
- **Graphes Chart.js** : données JSON injectées dans le HTML et rendues côté client (CA/achats sur 6 mois, pipeline commercial, répartitions).
- **Confirmation des actions sensibles** (validation, annulation, relance) et confort général (fermeture des modales, soumission, états de chargement).

Les assets `lucide.min.js` et `chart.umd.min.js` sont copiés dans `public/vendor/` : aucune connexion à un CDN n’est nécessaire.

---

## 6. Couche HTTP : contrôleurs et routage

### 6.1 `BaseController` (abstrait)

Fournit à tous les contrôleurs :

- `denyPerm(string $permission)` : lève `AccessDeniedHttpException` si l’utilisateur courant n’a pas la permission requise (son rôle effectif est celui de son adhésion dans la société active).
- `currentUser(): User` : utilisateur authentifié.
- `company(): Company` : société active résolue par `CompanyContext` (session Web ou en-tête `X-Company-Id`/`company_id` en API, adhésion active contrôlée, repli sur la société primaire).
- `checkCsrf(Request)` : valide le jeton `_token` (id `app_csrf`) sur chaque POST Web.
- `inputInt(Request, key, default)` : lecture tolérante d’un entier (query ou corps) sans exception sur valeur vide/invalide.
- `renderPage(template, params, activeMenu)`, `back(request, fallbackRoute, params)` (redirection arrière sûre, uniquement si le Referer est de même origine).
- Injection de `EntityManagerInterface`, `PermissionService`, `AccessService`, `AuditService` et `CompanyContext` (setter `#[Required]`).

Les actions POST Web appellent toutes `checkCsrf()` ; les endpoints API v1 (firewall stateless) n’utilisent pas de jeton CSRF et s’authentifient par Bearer. Les tests de recette vérifient le refus sans jeton.

### 6.2 Contrôleurs (21 concrets + `BaseController` + `ApiConcern`)

| Contrôleur | Routes principales | Rôle |
|---|---|---|
| `SecurityController` | `/login`, `/logout` | Formulaire de connexion, déconnexion (interceptée par le firewall). |
| `HealthController` | `/healthz` | Sonde JSON : exécute `SELECT 1` sur la base ; 200 `ok` ou 503 `degraded`. |
| `ContextController` | `POST /contexte/societe`, `POST /contexte/langue` | Bascule de société active (adhésion active vérifiée, mémorisée en session) et de langue (`fr`/`en`/`ar`, mémorisée en session et sur `User.locale`). |
| `DashboardController` | `/` | KPI, CA/achats 6 mois, encours et échéances, pipeline, documents récents, tâches, alertes (stock bas, péremption, factures échues). |
| `ThirdPartyController` | `/tiers`, `/tiers/nouveau`, `/tiers/{id}`, `/tiers/{id}/modifier` | Liste filtrée/triée/paginée, fiche 360° (documents, opportunités, encours, factures), création/édition (scoping commercial). |
| `ProductController` | `/produits`, `/produits/nouveau`, `/produits/{id}`, `/produits/{id}/modifier`, `POST /produits/{id}/variantes…` | Catalogue articles/services, **variantes** (création/édition/suppression), disponibilité multi-dépôts et par variante, prix HT/TTC, création/édition (valorisation, suivi lot). |
| `CrmController` | `/crm/opportunites…`, `/crm/activites…` | Pipeline Kanban, CRUD opportunités, changement d’étape, activités/tâches et clôture. |
| `DocumentController` | `/documents/{type}`, `/ventes/{devis,commandes,livraisons,factures,avoirs}`, `/ventes/facturation`, `/ventes/facturation/generer`, `/achats/{commandes,receptions}`, `/documents/nouveau/{type}`, `/documents/{id}`, `/documents/{id}/modifier`, `/documents/{id}/transformer`, `/documents/{id}/action`, `/documents/{id}/pdf`, `/documents/{id}/envoyer`, `/documents/{id}/relance` | Liste par type, formulaires (lignes avec variante, lot, péremption ; devis/commande/commande fournisseur ; édition brouillons), fiche détaillée (lignes, enfants, contrôles, reliquats, BL regroupés, avoirs imputés, règlements BL), **facturation regroupée par client**, transformation partielle/totale, actions de cycle de vie, PDF, **envoi e-mail** de la pièce ou de la facture, **relance e-mail** avec PDF. |
| `StockController` | `/stocks`, `/stocks/mouvements`, `/stocks/lots`, `/stocks/reception`, `/stocks/transfert`, `/stocks/ajustement` | État des stocks par dépôt et variante (physique/réservé/disponible, seuils), **lots et alertes de péremption**, historique des mouvements, **réception directe** (lot, péremption, coût, CUMP/FIFO), transferts inter-dépôts, ajustements d’inventaire. |
| `FinanceController` | `/finance/reglements`, `/finance/reglements/nouveau`, `/finance/reglements/{id}`, `/finance/reglements/{id}/modifier`, `/finance/reglements/{id}/annuler`, `/finance/reglements/{id}/rembourser`, `/finance/reglements/{id}/rapprocher`, `/finance/echeances`, `/finance/rapprochement`, `/finance/rapprochement/import`, `/finance/rapprochement/{id}/pointer`, `/finance/rapprochement/{id}/depointer` | Liste, saisie, détail, **modification**, **annulation**, **remboursement**, **rapprochement bancaire** des règlements ; **relevé bancaire CSV** (import, pointage automatique/manuel, dé-pointage) ; échéancier et balance âgée. |
| `ReportController` | `/rapports` | Analyse CA/marge/achats/encaissements, performance clients/articles/commerciaux, balance âgée, état de stock, exports CSV (`?export=ventes|clients|produits|stock|balance|commercial`). |
| `SearchController` | `/recherche` | Recherche plein texte transversale (résultats groupés, scopés). |
| `AdminController` | `/admin/utilisateurs…`, `/admin/parametres…`, `/admin/parametres/promotions…`, `/admin/societes…`, `/admin/emails`, `/admin/emails/test`, `/admin/journal`, `/admin/profil`, `/admin/profil/jeton` | Utilisateurs/rôles/jetons, paramètres société (identité, TVA, arrondi/décimales, logo, langue, valorisation, péremption, **facturation automatique**, **SMTP/e-mails**, **relances automatiques**), dépôts, promotions, **sociétés et adhésions** (création de société, attribution des rôles par société, retrait d’adhésion), **journal/tests d’e-mails**, journal d’audit, profil et mot de passe. |
| `ApiController` | `/api/v1/me`, `/api/v1/products…`, `/api/v1/third-parties…`, `/api/v1/documents` (liste/détail/CRUD) | API REST v1 : profil, catalogue, variantes, tiers, documents et CRUD brouillons. |
| `ApiDocumentActionsController` | `/api/v1/documents/{id}/{validate,confirm,cancel,transform,accept,refuse,send,reminder,pdf}`, `/api/v1/documents/consolidated-invoice` | Transitions et actions des documents (validation, confirmation, annulation, transformation, envoi, relance, PDF, facturation regroupée). |
| `ApiFinanceController` | `/api/v1/payments…`, `/api/v1/bank…` | Règlements (CRUD, annulation, remboursement, rapprochement) et relevé bancaire (lignes, import, pointage). |
| `ApiStockController` | `/api/v1/stock…` | État du stock, lots, mouvements, réception, ajustement, transfert. |
| `ApiWebhookController` | `/api/v1/webhooks…` | Abonnements webhooks, journal des livraisons, test et relances. |
| `OpenApiController` | `/api/v1/openapi.json`, `/api/v1/openapi.yaml` | Spécification OpenAPI générée dynamiquement (`OpenApiService`), publique. |
| `CatalogApiController` | `/api/catalog/*`, `/api/quick-search` | Endpoints JSON internes à l’interface (session Web). |

**147 routes** sont déclarées (hors `_preview_error` de développement) : 86 routes Web, 57 routes API v1 (40 chemins, 63 opérations OpenAPI dont `/openapi.json`) et 4 endpoints API internes.

### 6.3 Gestion des erreurs

- **Web** : pages Twig `403`, `404`, `500` personnalisées ; les `DomainException` des services sont converties en messages flash d’erreur dans les contrôleurs ; les violations CSRF renvoient 400.
- **API v1** : `ApiExceptionSubscriber` intercepte `AccessDeniedException`/`AccessDeniedHttpException` → 403, `NotFoundHttpException` → 404, `BadRequestHttpException` → 400, `DomainException`/`InvalidArgumentException` → 422, autres exceptions → 500 ; format `{ "error": code, "message": texte }`. Les 405 et 401 sont gérés par le noyau/authentificateur.
- `/healthz` : `Cache-Control: no-store`, jamais mis en cache.

---

## 7. Couche métier : services

| Service | Responsabilités clés |
|---|---|
| `CompanyContext` | Résolution de la **société active** : depuis la session Web (choix utilisateur) ou la requête API (`X-Company-Id` ou paramètre de requête `company_id`), contrôlée contre les adhésions **actives** (`CompanyMembership`) de l’utilisateur, avec repli sur sa société primaire. Expose `getCompany()`, `getMembership()`, `getRole()` (rôle effectif dans la société active), `getRoleLabel()`, `isRole()`, `getMemberships()`, `getChoices()` (sélecteur) et `switchCompany()`. |
| `DocumentService` | Création de devis, commandes clients, commandes fournisseurs et brouillons ; enregistrement des brouillons (lignes remplacées, variante/lot/péremption, recalcul) ; transformations partielles/totales avec reliquats (`createFromSource`, `getRemainingLines`, `getRemainingQuantity`, `canTransform`, imputation d’un avoir créé depuis une facture via `imputedInvoice`) ; **facturation regroupée** (`createConsolidatedInvoice` : plusieurs BL d’un client + avoirs disponibles → une facture brouillon, lignes issues des reliquats de BL, avoirs imputés sur la nouvelle facture) ; cycle de vie : envoi/acceptation/refus de devis, confirmation de commande (contrôles + réservation par variante), validation de livraison (**sortie de stock par variante/lot FIFO + libération de réservation** + statut commande), validation de facture (échéance + **transfert des acomptes BL vers la facture** via `InvoiceService::transferDeliveryAllocations`), validation d’avoir (restock optionnel par variante + recalcul des factures imputées ; contrôle `usesLots()` sur la ligne produit), confirmation de commande fournisseur, validation de réception (**entrée de stock avec lot, péremption, coût et valorisation CUMP/FIFO** + statut commande fournisseur), annulation contrôlée (annulation d’un brouillon de facture regroupée : libération des BL et restauration des avoirs sur leur facture d’origine). |
| `StockService` | Stock par `(article, variante, dépôt)` : `getLevel()`, `getAvailable()`, `getPhysical()`, `getReserved()`, `getTotalPhysical()`, `getTotalAvailable()` ; `move()` (mouvement signé + mise à jour du niveau et des lots, refus de stock négatif, sortie FIFO par date de péremption puis date de réception, valorisation FIFO/CUMP/standard) ; `receive()` (entrée avec création de lot, date de péremption, coût unitaire, recalcul du CUMP `Product.avgCost`) ; `reserve()` / `releaseReservation()` par variante ; `adjustInventory()` (quantité comptée, écart tracé) ; `transfer()` (deux mouvements liés `transfer_out`/`transfer_in`, référence `TRF-AAAA-NNNN`, lots suivis). |
| `PaymentService` | `recordPayment()` : validation montant/mode/date, affectations aux factures ouvertes et/ou BL validés non facturés du client et de la société, plafonds, création `REC-…` + `PaymentAllocation` en transaction, recalcul des statuts, audit ; `updatePayment()` (règlement `posted` : montant, mode, date, référence, notes, affectations remplacées et statuts recalculés) ; `cancelPayment()` (statut `cancelled`, motif obligatoire, interdit si rapproché/remboursé/affectations bloquantes, libère les affectations, audit) ; `refundPayment()` (remboursement partiel ≤ montant non affecté, `refundedAmount`, statut `refunded` si tout remboursé) ; `reconcilePayment()` (référence bancaire, `reconciled`, date/auteur, dé-rapprochement) ; `importBankStatement()` (CSV date/libellé/montant/référence → `BankStatementLine`, appariement automatique par montant/référence) et `matchStatementLine()` (pointage manuel / dé-pointage). |
| `InvoiceService` | Calcul du payé (`PaymentAllocation` sur la facture), des avoirs validés **imputés sur la facture** (`imputedInvoice = facture`, ou avoirs historiques sans imputation dont `parent = facture`), du solde (`total - avoirs - payé`, plancher 0, tolérance `AmountService::tolerance`) ; `getSettlement()` (payé/avoir/solde/soldé) ; `refreshInvoiceStatus()` (`validated` → `partially_paid` → `paid`) ; retard (`getDaysOverdue`, `isOverdue`) ; factures ouvertes (`getOpenInvoices`) ; **reliquats facturables des BL** (`getInvoicedQuantity` — factures non annulées, brouillons inclus —, `getLineRemainingTtc`, `getDeliveryRemainingAmount`, `getDeliveryPaidAmount`, `getPayableDeliveries`, `getInvoiceableDeliveries` filtrés par période d’émission et périmètre) ; **avoirs disponibles** (`getTransferableCreditNotes`, `getInvoiceableCreditNotes` : avoirs validés non encore imputés ailleurs que sur leur facture d’origine) ; **transfert des acomptes BL** (`transferDeliveryAllocations` : à la validation d’une facture, les affectations des BL sources sont réaffectées à la facture dans la limite de son solde, l’excédent reste sur le BL) ; encours client (`getCustomerOutstanding`) ; balance âgée (`getAging` : `not_due`, `1_30`, `31_60`, `61_90`, `90_plus`). |
| `InvoicingSchedulerService` | **Facturation automatique planifiée** : `isDue(company, date)` selon l’activation, la fréquence (`daily`, `weekly`, `monthly`) et le jour configurés ; `run(company, date, force)` regroupe par client les BL validés à facturer et les avoirs disponibles en un brouillon unique par client, ignore les clients ayant déjà une facture brouillon, met à jour `auto_invoicing_last_run_at` et audite (`auto_invoice`). Appelé par `app:invoicing:auto`. |
| `MailService` | Envoi d’e-mails via **client SMTP natif** (STARTTLS/SSL, AUTH LOGIN) avec pièces jointes (PDF de facture) ; si `mailEnabled` est faux ou l’hôte vide, statut `logged` et écriture d’un fichier `.eml` dans `var/log/mail/`. Journalise systématiquement dans `EmailLog` (destinataire, objet, corps, type, statut, erreur, pièces jointes, date d’envoi) et dans l’audit. |
| `ReminderService` | `sendInvoice(company, document)` : envoi de la facture par e-mail avec PDF joint ; `sendReminder(company, document)` : relance e-mail d’une facture échue avec PDF joint et mise à jour de `last_reminder_at` ; `sendDueReminders(company, date)` : relances automatiques des factures ouvertes échues depuis au moins `reminderDelayDays`, sans doublon le même jour. Appelé par `app:reminders:send` et les actions Web/API. |
| `WebhookService` | Abonnements webhooks (`WebhookEndpoint`) : `dispatchEvent(company, event, payload)` crée les livraisons (`WebhookDelivery`) pour chaque abonnement actif abonné à l’événement ou `*`, `dispatch()` / `deliver()` envoient un `POST` JSON signé **HMAC SHA-256** (`X-OneFact-Signature`, `X-OneFact-Event`, `X-OneFact-Delivery`), enregistrent code HTTP, durée, réponse tronquée et statut, mettent à jour le dernier statut de l’endpoint ; `retryFailed()` et `webhook.test` (événement de test). `EVENTS` liste les événements émis : `document.created`, `document.updated`, `document.validated`, `document.cancelled`, `document.transformed`, `payment.created`, `payment.updated`, `payment.cancelled`, `payment.refunded`, `payment.reconciled`, `stock.movement` et `webhook.test`. |
| `OpenApiService` | Génère dynamiquement la spécification **OpenAPI 3.0.3** depuis le routeur : parcourt les routes `/api/v1` (hors `/openapi`), déduit chemins, méthodes, paramètres, tags et résumés, et complète par les schémas métier (`Error`, `Company`, `ThirdParty`, `Product`, `ProductVariant`, `DocumentLine`, `Document`, `Payment`, `StockLot`, `WebhookEndpoint`) et le schéma de sécurité `bearerAuth` (40 chemins, 10 schémas). `toJson()` et `app:openapi:dump`. |
| `ApiPresenter` | Normalise les réponses JSON de l’API v1 : `variant`, `product`, `thirdParty`, `thirdPartyFinance`, `document`, `payment`, `lot`, `movement`, `emailLog`, `bankLine`, `webhook`, `webhookDelivery` (montants formatés, dates ISO, libellés de statut, liens et permissions). |
| `TranslatorService` | i18n maison : dictionnaires `src/I18n/{fr,en,ar}.php`, `trans(key, params)` (interpolation `%param%`), `setLocale`/`getLocale`, `getDir` (`ltr`/`rtl`), `isRtl`, `availableLocales`, `resolveLocaleFromRequest` (`?lang=`, session, `User.locale`, langue société, défaut `fr`), `translateDate`. |
| `ControlService` | `analyze(CommercialDocument)` : contrôles commerciaux d’une pièce de vente — `third_party_blocked` (danger, dérogeable), `credit_limit` (danger, dérogeable, sur commande), `stock` (danger pour un BL, warning pour une commande, non dérogeable ; tient compte variante/dépôt), `discount` > 25 % (warning), `margin` < 10 % (warning sur lignes d’articles stockables). |
| `PriceResolver` | Prix applicable à un article (ou une variante) pour un tiers : meilleure remise entre promotion active (règle par article ou catégorie, fenêtre de dates) et remise contractuelle du tiers ; retourne `price`, `listPrice`, `discountPercent`, `source`. Cache mémoire des règles par société. |
| `AmountService` | **Arrondi et décimales paramétrables** par société : `ROUNDING_MODES` (`half_up`, `half_even`, `up`, `down`), `DECIMALS_OPTIONS` (0 à 4), défauts `half_up` / 2 ; `round(value, decimals, mode)` (modes `up`/`down` en valeur absolue avec conservation du signe), `roundForCompany(company, value)`, `decimalsFor(company)`, `modeFor(company)`, `tolerance(company)` (`0,5 × 10^-décimales` + `1e-9`), `toStorageString`, `toInputString`. Utilisé par les entités (`DocumentLine`, `CommercialDocument`), services (`InvoiceService`, `DocumentService`, `PaymentService`, `StockService`…), contrôleurs (tableau de bord, stock, tiers, API v1 et catalogue), exports et Twig (`money`). |
| `NumberGenerator` | Séquence par société + type + année (`NumberSequence`, contrainte unique) ; préfixes `DEV`, `CMD`, `BL`, `FAC`, `AV`, `BCF`, `BR`, `REC`, `TRF`, `TRS`, `CL`, `PR`, `FR`, `OPP` ; format `PREFIX-AAAA-NNNN`. |
| `AuditService` | `log(action, entityType, entityId, summary, details, user?, company?)` : crée un `AuditLog` avec utilisateur, société active, IP de la requête, horodatage et détails JSON ; `flush` immédiat. |
| `PermissionService` | Matrice rôle → 23 permissions (`ROLE_PERMISSIONS`), `can(user, permission)` évalué avec le **rôle effectif dans la société active** (adhésion), `permissionsForRole()`, `canOverrideControls()` (admin, direction). |
| `AccessService` | Scoping du rôle `commercial` dans la société active : `canAccessThirdParty/Document/Opportunity/Activity/Payment`, assertions `assert*` (voir §11.3). |
| `AlertService` | Groupes d’alertes pour la topbar/accueil : factures échues, stock bas (par variante), **lots proches de la péremption** (`expiryAlertDays`), actions CRM en retard (limités à 5 par groupe, scopés commercial). |
| `SearchService` | Recherche transversale scopée : tiers, articles, documents, opportunités (requêtes paramétrées, limites). |
| `MenuBuilder` | Construit l’arborescence du menu latéral à partir des permissions de l’utilisateur et marque l’entrée active (dont « Facturation regroupée », « Lots », « Rapprochement bancaire », « Sociétés », « E-mails » selon permissions). |
| `PdfService` | Rend `document/pdf.html.twig` via Dompdf et retourne le binaire PDF. **Mise en page pleine page** : budget vertical de 0 à `fillBudget` et recherche dichotomique par pas de 16 px (plafond 1024 px) pour maximiser les lignes par page et minimiser le nombre de pages ; en-tête compact avec **logo société** (data URI base64), colonne **P.U. TTC**, variante/lot/péremption ; pour une facture, contexte enrichi (`sourceDeliveries` : BL regroupés, `imputedCredits` : avoirs imputés) et informations de règlement. |

---

## 8. Modèle de données

### 8.1 Principes

- **24 tables** : 17 créées par la migration `migrations/Version20261217011324.php`, complétées par les deltas `Version20261217023000`, `Version20261217030000` et `Version20261219090000` (7 nouvelles tables : `company_membership`, `product_variant`, `stock_lot`, `email_log`, `webhook_endpoint`, `webhook_delivery`, `bank_statement_line`). SQL généré pour SQLite (voir limites §15).
- **Multi-société** : toutes les tables métier portent `company_id`. Un utilisateur peut appartenir à plusieurs sociétés via `company_membership` (rôle propre par société, adhésion active) ; `user.company_id` et `user.role` restent la société primaire et le rôle primaire par compatibilité.
- Colonnes monétaires `NUMERIC(14,2)` (prix unitaires, coûts et quantités en `NUMERIC(14,3)`), pourcentages `NUMERIC(5,2)`. Le stockage accepte les décimales supplémentaires des paramètres société (0 à 4) : SQLite n’impose pas l’échelle déclarée et les montants sont stockés en chaînes formatées par `AmountService` (`toStorageString`).
- **Société** : paramètres `rounding_mode` (`half_up`), `amount_decimals` (2), `logo`, `locale` (`fr`), `default_valuation_method` (`standard`), `expiry_alert_days` (30), `auto_invoicing_enabled`, `auto_invoicing_frequency` (`monthly`), `auto_invoicing_day` (1), `auto_invoicing_last_run_at`, `mail_enabled`, `mail_from_name`, `mail_from_email`, `smtp_host`, `smtp_port` (587), `smtp_user`, `smtp_password`, `smtp_encryption` (`tls`), `reminders_enabled`, `reminder_delay_days` (7), `active` (1).
- **Produit** : `valuation_method` (`standard`, `fifo`, `cump`), `avg_cost` (CUMP courant), `tracking` (`none`, `lot`), `has_variants`, `variant_attributes` (JSON). **Variante** : `sku`, `name`, `attributes` (JSON), `barcode`, `sale_price`, `purchase_cost`, `active`, unique `(product_id, sku)`. **Lot** : `lot_number`, `expiry_date`, `quantity`, `initial_quantity`, `unit_cost`, `source_type/source_id`, `received_at`, index `(company_id, expiry_date)`.
- **Règlements** : `status` (`posted`, `cancelled`, `refunded`), `cancelled_at/by`, `cancel_reason`, `refunded_amount`, `refund_reason`, `refunded_at/by`, `reconciled`, `reconciled_at/by`, `bank_reference`. **Relevé bancaire** : `bank_statement_line` (`date`, `label`, `amount`, `reference`, `matched_payment`, `matched_at`, `imported_by`). **E-mails** : `email_log` (`type`, `to_email`, `subject`, `body`, `status`, `error`, `attachments` JSON, `created_at`, `sent_at`, liens société/tiers/document/utilisateur). **Webhooks** : `webhook_endpoint` (`url`, `secret`, `events` JSON, `active`, `last_delivery_at`, `last_status`) et `webhook_delivery` (`event`, `payload` JSON, `status`, `response_code`, `response_body`, `error`, `duration_ms`, `created_at`, `delivered_at`).
- Contraintes d’unicité métier : numéro de document par société (`company_id, number`), SKU par société, code tiers par société, code société, e-mail utilisateur, jeton API, numéro de règlement par société, séquence `(company_id, doc_type, year)`, stock `(product_id, warehouse_id, variant_id)`, variante `(product_id, sku)`, adhésion `(user_id, company_id)`, clé d’idempotence.
- Clés étrangères avec politiques explicites : `CASCADE` pour les enfants de société (utilisateurs, dépôts, articles, variantes, documents, mouvements, lots, opportunités, activités, séquences, adhésions, webhooks), `RESTRICT` pour les références comptables fortes (document → tiers, règlement → tiers, affectation → facture), `SET NULL` pour les références utilisateur/métadonnées (y compris lot/variante sur les lignes et mouvements, règlement pointé).

### 8.2 Diagramme entité-relation

```mermaid
erDiagram
    COMPANY ||--o{ USER : "emploie (primaire)"
    COMPANY ||--o{ COMPANY_MEMBERSHIP : "adhesions"
    USER ||--o{ COMPANY_MEMBERSHIP : "appartient"
    COMPANY ||--o{ WAREHOUSE : "possede"
    COMPANY ||--o{ THIRD_PARTY : "reference"
    COMPANY ||--o{ PRODUCT : "catalogue"
    COMPANY ||--o{ PRODUCT_VARIANT : "decline"
    COMPANY ||--o{ STOCK_LOT : "lots"
    COMPANY ||--o{ PRICE_RULE : "promotions"
    COMPANY ||--o{ COMMERCIAL_DOCUMENT : "emet"
    COMPANY ||--o{ OPPORTUNITY : "pipeline"
    COMPANY ||--o{ ACTIVITY : "activites"
    COMPANY ||--o{ PAYMENT : "encaisse"
    COMPANY ||--o{ BANK_STATEMENT_LINE : "releve"
    COMPANY ||--o{ EMAIL_LOG : "journalise"
    COMPANY ||--o{ WEBHOOK_ENDPOINT : "abonne"
    COMPANY ||--o{ NUMBER_SEQUENCE : "numerote"
    COMPANY ||--o{ STOCK_MOVEMENT : "trace"
    COMPANY ||--o{ AUDIT_LOG : "audite"
    COMPANY ||--o{ IDEMPOTENCY_KEY : "idempotence"

    USER ||--o{ THIRD_PARTY : "owner"
    USER ||--o{ COMMERCIAL_DOCUMENT : "owner / created_by"
    USER ||--o{ OPPORTUNITY : "owner"
    USER ||--o{ ACTIVITY : "owner / created_by"
    USER ||--o{ PAYMENT : "created_by"
    USER ||--o{ STOCK_MOVEMENT : "created_by"
    USER ||--o{ AUDIT_LOG : "auteur"

    THIRD_PARTY ||--o{ COMMERCIAL_DOCUMENT : "client / fournisseur"
    THIRD_PARTY ||--o{ OPPORTUNITY : "concerne"
    THIRD_PARTY ||--o{ ACTIVITY : "concerne"
    THIRD_PARTY ||--o{ PAYMENT : "regle"
    THIRD_PARTY ||--o{ EMAIL_LOG : "destinataire"

    WAREHOUSE ||--o{ COMMERCIAL_DOCUMENT : "depot"
    WAREHOUSE ||--o{ STOCK_LEVEL : "stock"
    WAREHOUSE ||--o{ STOCK_LOT : "lots"
    WAREHOUSE ||--o{ STOCK_MOVEMENT : "mouvements"

    PRODUCT ||--o{ PRODUCT_VARIANT : "variantes"
    PRODUCT ||--o{ DOCUMENT_LINE : "ligne"
    PRODUCT ||--o{ STOCK_LEVEL : "niveau"
    PRODUCT ||--o{ STOCK_LOT : "lots"
    PRODUCT ||--o{ STOCK_MOVEMENT : "mouvement"
    PRODUCT ||--o{ PRICE_RULE : "cible"
    PRODUCT_VARIANT ||--o{ STOCK_LEVEL : "niveau"
    PRODUCT_VARIANT ||--o{ STOCK_LOT : "lot"
    PRODUCT_VARIANT ||--o{ STOCK_MOVEMENT : "mouvement"
    PRODUCT_VARIANT ||--o{ DOCUMENT_LINE : "ligne"
    STOCK_LOT ||--o{ STOCK_MOVEMENT : "consomme"
    STOCK_LOT ||--o{ DOCUMENT_LINE : "lot"

    COMMERCIAL_DOCUMENT ||--|{ DOCUMENT_LINE : "lignes"
    COMMERCIAL_DOCUMENT ||--o{ COMMERCIAL_DOCUMENT : "parent / enfant (transformation)"
    DOCUMENT_LINE ||--o{ DOCUMENT_LINE : "source_line (reliquat)"
    COMMERCIAL_DOCUMENT ||--o{ EMAIL_LOG : "concerne"

    PAYMENT ||--o{ PAYMENT_ALLOCATION : "affecte"
    COMMERCIAL_DOCUMENT ||--o{ PAYMENT_ALLOCATION : "facture ou BL regle"
    PAYMENT ||--o| BANK_STATEMENT_LINE : "rapproche"
    COMMERCIAL_DOCUMENT ||--o{ COMMERCIAL_DOCUMENT : "imputed_invoice (avoir impute)"

    WEBHOOK_ENDPOINT ||--o{ WEBHOOK_DELIVERY : "livre"
    OPPORTUNITY ||--o{ ACTIVITY : "suit"
```

### 8.3 Description des tables

| Table | Clé primaire | Colonnes métier principales | Unique / index notables |
|---|---|---|---|
| `company` | `id` | `name`, `code`, `active`, `legal_form`, `tax_id`, `email`, `phone`, `address`, `postal_code`, `city`, `country`, `currency`, `default_tax_rate`, `rounding_mode`, `amount_decimals`, `logo`, `invoice_footer`, `locale`, `default_valuation_method`, `expiry_alert_days`, paramètres de facturation auto (`auto_invoicing_enabled`, `auto_invoicing_frequency`, `auto_invoicing_day`, `auto_invoicing_last_run_at`), SMTP (`mail_enabled`, `mail_from_name`, `mail_from_email`, `smtp_host`, `smtp_port`, `smtp_user`, `smtp_password`, `smtp_encryption`), relances (`reminders_enabled`, `reminder_delay_days`), `created_at` | `UNIQUE(code)` |
| `user` | `id` | `email`, `name`, `password` (hash), `role` (rôle primaire), `roles` (JSON), `locale` (préférence de langue), `active`, `api_token`, `color`, `created_at`, `last_login_at`, `company_id` | `UNIQUE(api_token)`, `UNIQUE(email)`, index `company_id` |
| `company_membership` | `id` | `active`, `role` (rôle effectif dans la société), `created_at`, `user_id`, `company_id` | `UNIQUE(user_id, company_id)`, index `company_id` |
| `warehouse` | `id` | `code`, `name`, `city`, `type` (`depot`, `magasin`), `active`, `company_id` | index `company_id` |
| `third_party` | `id` | `code`, `type` (`customer`, `prospect`, `supplier`), `name`, identité/adresse (`legal_form`, `email`, `phone`, `address`, `postal_code`, `city`, `country`, `tax_id`, `contact_name`), segmentation (`category`, `segment`), `status` (`active`, `prospect`, `blocked`, `inactive`), `payment_terms`, `credit_limit`, `discount_percent`, `notes`, `source`, `created_at`, `updated_at`, `company_id`, `owner_id` | `UNIQUE(company_id, code)` |
| `product` | `id` | `sku`, `name`, `description`, `category`, `type` (`stockable`, `service`), `unit`, `purchase_cost`, `sale_price`, `tax_rate`, `min_stock`, `barcode`, `supplier_id` (scalaire), `valuation_method` (`standard`, `fifo`, `cump`), `avg_cost` (CUMP courant), `tracking` (`none`, `lot`), `has_variants`, `variant_attributes` (JSON), `active`, `created_at`, `company_id` | `UNIQUE(company_id, sku)` |
| `product_variant` | `id` | `sku`, `name`, `attributes` (JSON), `barcode`, `sale_price`, `purchase_cost`, `active`, `created_at`, `company_id`, `product_id` | `UNIQUE(product_id, sku)`, index `company_id` |
| `stock_lot` | `id` | `lot_number`, `expiry_date`, `quantity`, `initial_quantity`, `unit_cost`, `source_type`, `source_id`, `received_at`, `created_at`, `company_id`, `product_id`, `variant_id` (nullable), `warehouse_id` | index `(company_id, expiry_date)`, index `product_id`, `warehouse_id` |
| `price_rule` | `id` | `name`, `category`, `discount_percent`, `start_date`, `end_date`, `active`, `created_at`, `company_id`, `product_id` (nullable : règle par catégorie) | index `company_id`, `product_id` |
| `commercial_document` | `id` | `type` (`quote`, `order`, `delivery`, `invoice`, `credit_note`, `purchase_order`, `receipt`), `number`, `status`, `reference`, `issue_date`, `due_date`, `delivery_date`, `notes`, `currency`, totaux (`subtotal`, `discount_total`, `tax_total`, `total`), `payment_terms`, `validated_at`, `cancelled_at`, `cancel_reason`, `last_reminder_at`, `created_at`, `updated_at`, `company_id`, `third_party_id`, `warehouse_id`, `owner_id`, `parent_id` (document source), `created_by_id`, `imputed_invoice_id` (facture sur laquelle un avoir est imputé) | `UNIQUE(company_id, number)`, index `(type, status)`, index `parent_id`, `owner_id`, `third_party_id`, `imputed_invoice_id` |
| `document_line` | `id` | `designation`, `description`, `variant_id` (variante), `lot_number`, `expiry_date`, `quantity`, `reserved_quantity`, `unit`, `unit_price`, `discount_percent`, `tax_rate`, `discount_amount`, `total_ht`, `tax_amount`, `total_ttc`, `position`, `document_id`, `product_id` (nullable : ligne libre), `source_line_id` (ligne d’origine pour les transformations) | index `document_id`, `product_id`, `source_line_id`, `variant_id` |
| `stock_level` | `id` | `quantity` (physique), `reserved`, `product_id`, `warehouse_id`, `variant_id` (nullable) | `UNIQUE(product_id, warehouse_id, variant_id)` |
| `stock_movement` | `id` | `type` (`delivery`, `receipt`, `return`, `adjustment`, `transfer_out`, `transfer_in`), `quantity` (signée), `unit_cost`, `reference`, `reason`, `source_type`, `source_id`, `created_at`, `company_id`, `product_id`, `warehouse_id`, `variant_id` (nullable), `lot_id` (nullable), `created_by_id` | index `company_id`, `product_id`, `warehouse_id`, `lot_id` |
| `email_log` | `id` | `type` (`manual`, `invoice`, `reminder`, `test`…), `to_email`, `subject`, `body`, `status` (`sent`, `logged`, `failed`), `error`, `attachments` (JSON), `created_at`, `sent_at`, `company_id`, `third_party_id`, `document_id`, `user_id` | index `company_id`, `created_at` |
| `webhook_endpoint` | `id` | `name`, `url` (500), `secret`, `events` (JSON, défaut `["*"]`), `active`, `description`, `last_delivery_at`, `last_status`, `created_at`, `company_id` | index `company_id` |
| `webhook_delivery` | `id` | `event`, `payload` (JSON), `status` (`pending`, `delivered`, `failed`), `response_code`, `response_body`, `error`, `duration_ms`, `created_at`, `delivered_at`, `endpoint_id` | index `endpoint_id`, `status` |
| `opportunity` | `id` | `title`, `amount`, `probability`, `stage`, `source`, `expected_close_date`, `next_action`, `next_action_date`, `lost_reason`, `notes`, `created_at`, `updated_at`, `company_id`, `third_party_id`, `owner_id` | index `company_id`, `owner_id` |
| `activity` | `id` | `type`, `subject`, `notes`, `due_at`, `done`, `completed_at`, `created_at`, `company_id`, `third_party_id`, `opportunity_id`, `owner_id`, `created_by_id` | index `company_id`, `owner_id` |
| `payment` | `id` | `number`, `date`, `method` (`virement`, `cheque`, `especes`, `carte`, `prelevement`, `traite`), `reference`, `amount`, `notes`, `status` (`posted`, `cancelled`, `refunded`), `cancelled_at`, `cancelled_by_id`, `cancel_reason`, `refunded_amount`, `refund_reason`, `refunded_at`, `refunded_by_id`, `reconciled`, `reconciled_at`, `reconciled_by_id`, `bank_reference`, `created_at`, `company_id`, `third_party_id`, `created_by_id` | `UNIQUE(company_id, number)`, index `company_id`, `third_party_id`, `status` |
| `payment_allocation` | `id` | `amount`, `payment_id`, `invoice_id` (document affecté : facture **ou** bon de livraison — colonne historique `invoice_id`, mappée `PaymentAllocation::$document`) | index `payment_id`, `invoice_id` |
| `bank_statement_line` | `id` | `date`, `label`, `amount`, `reference`, `matched_payment_id`, `matched_at`, `imported_by_id`, `created_at`, `company_id` | index `company_id`, `date`, `matched_payment_id` |
| `number_sequence` | `id` | `doc_type`, `year`, `last_number`, `company_id` | `UNIQUE(company_id, doc_type, year)` |
| `idempotency_key` | `id` | `idem_key`, `response_code`, `response_body`, `created_at`, `company_id`, `user_id` | `UNIQUE(idem_key)` |
| `audit_log` | `id` | `action`, `entity_type`, `entity_id`, `summary`, `details` (JSON), `ip`, `created_at`, `company_id`, `user_id` | index `created_at`, `company_id`, `user_id` |

### 8.4 Relations de transformation et reliquats

- Un document enfant (`order` d’un `quote`, `delivery` d’un `order`, `invoice` d’un `delivery`, `credit_note` d’une `invoice`, `receipt` d’un `purchase_order`) porte `parent_id`.
- Chaque ligne enfant porte `source_line_id` vers la ligne source dont elle consomme la quantité.
- **Reliquat** d’une ligne source pour un type cible = `quantité source − somme(quantités des lignes enfants non annulées de ce type)` (plancher 0, précision 0,001). Cette requête est la source de vérité unique : une quantité ne peut jamais être livrée/facturée deux fois.
- La suppression d’un brouillon n’existe pas : un brouillon se **modifie** ou s’**annule** (statut `cancelled`, conservé pour l’audit et la numérotation). Les documents rattachés bloquent l’annulation du parent tant qu’ils sont actifs.
- **Facturation regroupée** : une facture brouillon issue de la facturation regroupée porte des lignes dont `source_line_id` pointe sur les lignes des BL regroupés (reliquats uniquement) ; son `parent_id` est le BL source s’il n’y en a qu’un, `NULL` si plusieurs BL (la liste des BL figure dans `reference`, les lignes et l’audit). `getInvoicedQuantity()` compte les factures non annulées (brouillons inclus) : un BL inclus dans un brouillon n’est plus proposé à la facturation ni à l’encaissement ; l’annulation du brouillon le rend de nouveau disponible.
- **Imputation des avoirs** : un avoir (`credit_note`) porte `imputed_invoice_id` vers la facture sur laquelle il est imputé. À sa création depuis une facture, il est initialisé sur cette facture (`parent`). Lors d’une facturation regroupée avec avoirs, les avoirs validés disponibles du client sont réimputés sur la nouvelle facture (`imputed_invoice_id = facture regroupée`) et la facture d’origine est rafraîchie (son solde ne porte plus l’avoir). Le calcul des avoirs d’une facture inclut les avoirs validés dont `imputed_invoice = facture` et, par compatibilité, ceux sans imputation dont `parent = facture`. L’annulation du brouillon de facture restaure `imputed_invoice_id = parent` et rafraîchit la facture d’origine.

### 8.5 Migration et initialisation

- `migrations/Version20261217011324.php` : crée les 17 tables initiales, index et contraintes dans l’ordre des dépendances ; `down()` les supprime dans l’ordre inverse. Le SQL généré est spécifique **SQLite**.
- `migrations/Version20261217023000.php` (delta facturation regroupée) : `ALTER TABLE commercial_document ADD COLUMN imputed_invoice_id INTEGER DEFAULT NULL REFERENCES commercial_document (id) ON DELETE SET NULL`, création de l’index `idx_document_imputed_invoice`, puis backfill `UPDATE commercial_document SET imputed_invoice_id = parent_id WHERE type = 'credit_note' AND parent_id IS NOT NULL`. `down()` supprime l’index puis la colonne. Migration idempotente par rapport au schéma généré par `app:seed-demo --reset`.
- `migrations/Version20261217030000.php` (delta paramètres montants et logo) : `ALTER TABLE company ADD COLUMN rounding_mode VARCHAR(20) DEFAULT 'half_up' NOT NULL`, `ADD COLUMN amount_decimals INTEGER DEFAULT 2 NOT NULL`, `ADD COLUMN logo VARCHAR(255) DEFAULT NULL` ; `down()` supprime les trois colonnes. Également idempotente par rapport au schéma généré par `app:seed-demo --reset`.
- `migrations/Version20261219090000.php` (delta multi-société, stock, règlements, e-mails, webhooks, planification) :
  - crée les 7 nouvelles tables (`company_membership`, `product_variant`, `stock_lot`, `email_log`, `webhook_endpoint`, `webhook_delivery`, `bank_statement_line`) avec index et clés étrangères ;
  - ajoute à `company` les colonnes `active`, `auto_invoicing_enabled`, `auto_invoicing_frequency`, `auto_invoicing_day`, `auto_invoicing_last_run_at`, `default_valuation_method`, `expiry_alert_days`, `mail_enabled`, `mail_from_name`, `mail_from_email`, `smtp_host`, `smtp_port`, `smtp_user`, `smtp_password`, `smtp_encryption`, `reminders_enabled`, `reminder_delay_days` ; à `user` la colonne `locale` ; à `product` `valuation_method`, `avg_cost`, `tracking`, `has_variants`, `variant_attributes` ; à `commercial_document` `last_reminder_at` ;
  - reconstruit `document_line` (variante, lot, péremption), `payment` (statut, annulation, remboursement, rapprochement, référence bancaire), `stock_level` (variante, unicité `(product_id, warehouse_id, variant_id)`) et `stock_movement` (variante, lot, coût) par table temporaire avec copie des données existantes ;
  - crée une adhésion active par utilisateur existant (`INSERT INTO company_membership … SELECT id, company_id, role, 1, datetime('now') FROM user`) ; `down()` supprime les index et tables ajoutés et restaure les colonnes d’origine (SQLite).
- `app:seed-demo [--reset]` (`SeedDemoCommand`) :
  - avec `--reset` : supprime puis recrée le schéma via `SchemaTool` (reset complet) et recharge le jeu de démonstration ; affiche un avertissement préalable ;
  - sans `--reset` : crée le schéma s’il n’existe pas, puis charge les données si la société ONE FACT n’existe pas encore (sinon message d’avertissement, aucune duplication) ;
  - le seed crée une adhésion active par utilisateur (`seedCompanyAndUsers()`, rôle = rôle primaire) et utilise les services réels (numérotation, documents, mouvements de stock, règlements) afin que les données soient cohérentes.

Contenu du jeu de démonstration : 1 société (`ONE FACT`, arrondi `half_up`, 2 décimales, logo `onefact-demo.png`, langue `fr`), 6 utilisateurs, **6 adhésions actives**, 3 dépôts, 19 tiers, 17 articles/services, 4 règles de prix, 12 opportunités, 11 activités, 55 documents (12 BL validés, 5 factures payées, 2 partiellement payées, 3 validées, 1 avoir validé, 1 commande confirmée, 10 livrées, 1 brouillon, 1 commande fournisseur brouillon, 1 partiellement reçue, 1 reçue, 1 devis accepté, 12 transformés, 1 brouillon, 1 envoyé, 2 bons de réception validés), 144 lignes, 29 niveaux de stock, 63 mouvements, 7 règlements, 7 affectations, **127 entrées d’audit**. Le dossier **TechnoSolar Industries** (`CL-0003`) illustre la facturation regroupée : `BL-2026-0003` facturé (facture `FAC-2026-0003` partiellement créditée par l’avoir `AV-2026-0001` de 104,64 €), `BL-2026-0004` et `BL-2026-0005` validés non facturés, acompte de 300 € affecté au `BL-2026-0005`. Le logo de démonstration est stocké dans `public/uploads/logos/onefact-demo.png` (conserver une copie de sauvegarde, voir `EXPLOITATION.md`).

---

## 9. Workflows et machines à états

### 9.1 Devis (`quote`)

```
draft ──send_quote──► sent ──accept_quote──► accepted ──(transformé en commande)──► converted
  │                     │                        │
  └────accept_quote─────┴──refuse_quote──────────┴──► refused
  (accepted depuis draft possible)  

Annulation directe : draft, sent, accepted, refused (motif obligatoire), sans enfant actif.
```

- `send_quote` : `draft → sent` (permission `sales.manage`).
- `accept_quote` : `draft|sent → accepted` (`sales.manage` ou `sales.validate`).
- `refuse_quote` : `sent|accepted → refused` (`sales.manage`).
- Transformation en commande : uniquement depuis `accepted` et s’il existe un reliquat ; lorsque tous les reliquats sont consommés, le devis passe automatiquement à `converted`.

### 9.2 Commande client (`order`)

```
draft ──confirm_order──► confirmed ──(BL validés partiels)──► partially_delivered ──(tout livré)──► delivered
  │                        │
  └── annulation ──────────┘ (confirmed sans enfant actif : libère la réservation)
```

- `confirm_order` : `draft → confirmed` (`sales.validate`). Contrôles `ControlService::analyze()` : les alertes `danger` dérogeables (`third_party_blocked`, `credit_limit`) exigent une **justification** (`override_reason`) et le rôle `admin` ou `direction` (`canOverrideControls`, rôle effectif dans la société active) ; la dérogation est journalisée (`action=override`). La réservation de stock est effectuée ligne par ligne, par article **et variante** : `reserved = min(quantité, disponible)` ; une réservation partielle génère un avertissement (non bloquant). Sans dépôt, aucune réservation n’est faite et un avertissement est affiché.
- Le statut de livraison est recalculé à chaque validation de BL (`refreshOrderStatus`) à partir des quantités des BL `validated`.
- Transformation en BL : depuis `confirmed` ou `partially_delivered`, sur les reliquats.

### 9.3 Bon de livraison (`delivery`)

```
draft ──validate_delivery──► validated
```
- `validate_delivery` (`stock.manage`) : un dépôt est obligatoire. **Contrôle préalable de toutes les lignes** (disponible par variante + réservation libérée pour la ligne source) pour éviter une sortie partielle ; pour chaque ligne stockable : sortie de stock par variante (`StockService::move`, lot consommé FIFO par date de péremption puis date de réception), mouvement négatif `delivery`, et libération de la réservation de la ligne source à hauteur de la quantité livrée (`reserved_quantity`). Le stock négatif est impossible. Pour un article en suivi `lot`, le lot et la date de péremption sont requis.
- Un BL validé **n’est pas annulable** ; un BL brouillon peut être annulé (motif).
- Transformation en facture : uniquement depuis `validated`, sur les reliquats (facture unitaire ou **facturation regroupée** `/ventes/facturation`).
- **Encaissement direct du BL** : un acompte peut être enregistré sur un BL validé non annulé (formulaire de règlement ou API `POST /api/v1/payments`), dans la limite du reste à facturer TTC diminué des acomptes déjà affectés au BL. Ces acomptes sont transférés automatiquement à la facture issue du BL lors de sa validation.

### 9.4 Facture (`invoice`)

```
draft ──validate_invoice──► validated ──(règlements/avoirs partiels)──► partially_paid ──(solde = 0)──► paid
```
- `validate_invoice` (`sales.validate`) : la date d’échéance est calculée si absente (`issue_date + payment_terms`, défaut 30 jours) ; les **acomptes affectés aux BL sources** (repérés via `source_line_id → document`) sont transférés à la facture par `InvoiceService::transferDeliveryAllocations()` dans la limite du solde de la facture (l’excédent éventuel reste affecté au BL) ; le statut est recalculé par `InvoiceService::refreshInvoiceStatus()`.
- Les encaissements et avoirs validés imputés recalculent le statut : `paid` si solde ≤ 0,004 ; `partially_paid` si payé + avoirs > 0,004 ; sinon `validated`.
- Une facture validée **ne s’annule pas** : on crée un **avoir** (`credit_note`) rattaché. Un brouillon de facture (y compris issu de la facturation regroupée) peut être annulé avec motif : les avoirs imputés sur ce brouillon sont restaurés sur leur facture d’origine (`imputed_invoice_id = parent`, facture d’origine rafraîchie) et les BL redeviennent facturables/encaissables.
- **Facture regroupée** (`POST /ventes/facturation/generer`, permission `sales.validate`) : les BL sélectionnés sont regroupés par client ; une facture brouillon est créée par client avec les reliquats des lignes des BL (quantités déjà facturées déduites), les avoirs validés cochés du client sont imputés sur la nouvelle facture (`imputed_invoice_id`), la facture d’origine de chaque avoir est rafraîchie, `reference` reprend les numéros de BL. La facture reste modifiable (en-tête) tant que brouillon, puis se valide comme toute facture.
- Transformation en avoir : depuis `validated`, `partially_paid` ou `paid`, sur les reliquats (quantités non encore créditées).

### 9.5 Avoir (`credit_note`)

```
draft ──validate_credit_note [restock]──► validated
```
- `validate_credit_note` (`sales.validate`) : option `restock` (case à cocher) → pour chaque ligne stockable, entrée positive `return` dans le dépôt de l’avoir (par variante, avec lot/péremption si l’article est suivi en lot) ; puis statut `validated` et recalcul du statut de la facture imputée (`imputed_invoice_id`, à défaut la facture parente) : un avoir validé peut solder une facture ou la passer `partially_paid`. Le contrôle d’éligibilité utilise `$line->product->usesLots()` pour tenir compte des articles suivis en lot.
- Un avoir créé depuis une facture porte `imputed_invoice_id = facture d’origine`. Il reste disponible pour une **facturation regroupée** tant qu’il n’est pas imputé sur une autre facture ; une fois imputé sur une facture regroupée, il n’est plus proposé et la facture d’origine est recalculée. Si le brouillon de facture regroupée est annulé, l’avoir est restauré sur sa facture d’origine.
- Un avoir validé n’est pas annulable ; un avoir brouillon peut être annulé.

### 9.6 Commande fournisseur (`purchase_order`)

```
draft ──confirm_purchase──► confirmed ──(réceptions validées partielles)──► partially_received ──(tout reçu)──► received
```
- `confirm_purchase` (`purchase.validate`) : `draft → confirmed`, sans mouvement de stock.
- Transformation en réception : depuis `confirmed` ou `partially_received`, sur les reliquats.
- Annulation : brouillon, ou commande confirmée sans enfant actif (permission `purchase.manage` ou `sales.cancel`).

### 9.7 Bon de réception (`receipt`)

```
draft ──validate_receipt──► validated
```
- `validate_receipt` (`stock.manage` ou `purchase.validate`) : dépôt obligatoire ; pour chaque ligne stockable, entrée `receipt` avec coût unitaire = prix unitaire de la ligne, **création/mise à jour du lot** (`lot_number`, `expiry_date` obligatoires pour un article en suivi `lot`), mise à jour du CUMP (`Product.avgCost`) et valorisation FIFO/CUMP ; statut `validated` ; recalcul du statut de la commande fournisseur parente (`refreshPurchaseOrderStatus`).
- Un bon de réception validé n’est pas annulable ; brouillon annulable.

### 9.8 Règles d’annulation (`cancelDocument`)

| Type | Statuts annulables directement | Conditions |
|---|---|---|
| Tous (brouillons) | `draft` | Motif obligatoire, aucun enfant actif. |
| `quote` | `sent`, `accepted`, `refused` | Motif obligatoire, aucun enfant actif. |
| `order` | `confirmed` | Motif obligatoire, aucun enfant actif ; libère les réservations de stock (`reserved_quantity` → 0). |
| `delivery`, `receipt`, `credit_note`, `invoice` validés | **Interdit** | Facture → créer un avoir ; BL/BR/avoir validés non annulables. |

L’annulation d’un **brouillon de facture** issu d’une facturation regroupée libère les BL (ils redeviennent facturables et encaissables) et restaure les avoirs imputés sur leur facture d’origine (`imputed_invoice_id = parent_id`, facture d’origine rafraîchie) ; l’opération est journalisée.
| `converted`, `partially_*`, `delivered`, `received`, `paid` | **Interdit** | — |

Permissions : `sales.cancel` pour les documents de vente ; pour les documents d’achat, `purchase.manage` ou `sales.cancel`.

### 9.9 Transformation partielle et totale (`createFromSource`)

- L’utilisateur choisit, ligne par ligne, une quantité comprise entre 0 et le reliquat ; par défaut le reliquat complet.
- Contrôles : source dans un statut autorisant la transformation, au moins une quantité > 0, aucune quantité > reliquat.
- L’enfant est créé en `draft` avec numéro propre, lignes copiées (désignation, description, produit, **variante**, lot/péremption, unité, prix unitaire, remise, TVA) et `source_line_id` renseigné ; les totaux sont recalculés.
- Un même parent peut avoir plusieurs enfants successifs (ex. deux BL partiels, deux factures partielles) tant qu’il reste un reliquat. Toute la somme des quantités filles non annulées entre dans le calcul du reliquat.

---

## 10. Règles de calcul et de gestion

### 10.1 Lignes de document (`DocumentLine::calculate`)

- `total_ht = quantité × prix unitaire × (1 − remise % / 100)` (arrondi selon `AmountService`)
- `discount_amount = quantité × prix unitaire × remise % / 100`
- `tax_amount = total_ht × taux TVA / 100`
- `total_ttc = total_ht + tax_amount`
- **Prix unitaire TTC** : `PU TTC = prix unitaire HT × (1 − remise % / 100) × (1 + taux TVA / 100)`, arrondi société (`AmountService::roundForCompany`) ; exposé par `DocumentLine::getUnitPriceTtc()`, affiché sur la fiche article (HT et TTC), les écrans et formulaires de documents (colonne et aperçu dynamique `data-line-price-ttc`) et les PDF (colonne P.U. TTC).
- **Arrondi et décimales** : chaque calcul (remise, HT, TVA, TTC, totaux du document) applique le mode (`half_up`, `half_even`, `up`, `down`) et le nombre de décimales (0 à 4, défaut 2) de la société via `AmountService`. Le prix unitaire saisi est stocké avec `max(3, décimales société)` décimales. Les totaux du document (`subtotal`, `discount_total`, `tax_total`, `total`) sont la somme des lignes recalculée par `CommercialDocument::recalculate()` et stockée en base pour fiabiliser listes, PDF, exports et reporting.
- **Tolérance de solde** : `0,5 × 10^-décimales` (+ `1e-9`) ; un solde inférieur ou égal à cette tolérance est considéré comme soldé (statuts facture, encours, API, règlements).

### 10.2 Prix (`PriceResolver`)

- Le prix de vente de référence est `product.salePrice`.
- Promotion applicable : règle active dont la fenêtre `start_date`/`end_date` couvre la date du jour (bornes incluses, dates nulles = non bornées), ciblant l’article (`product_id`) ou sa catégorie (`category`). La meilleure remise (pourcentage le plus élevé) est retenue.
- Remise contractuelle du tiers (`third_party.discount_percent`) comparée à la promotion : la plus forte gagne ; en cas d’égalité, la source mentionne les deux. Le prix résolu est arrondi au centime (`max(0, …)`).
- Le prix unitaire est **figé** dans la ligne du document au moment de la saisie ; il n’est pas recalculé a posteriori.

### 10.3 Numérotation (`NumberGenerator`)

- Une séquence par `(société, type, année)` dans `number_sequence`, incrémentée et persistée à chaque génération.
- Format `PREFIX-AAAA-NNNN` (ex. `FAC-2026-0001`). Unicité garantie par `UNIQUE(company_id, number)` en base.
- Préfixes : `DEV` (devis), `CMD` (commande client), `BL` (livraison), `FAC` (facture), `AV` (avoir), `BCF` (commande fournisseur), `BR` (réception), `REC` (règlement), `TRF` (transfert), `TRS` (tiers), `CL` (client), `PR` (prospect), `FR` (fournisseur), `OPP` (opportunité).

### 10.4 Stock, variantes, lots et valorisation

- Un `StockLevel` par triplet `(article stockable, variante éventuelle, dépôt)` : `quantity` (physique), `reserved` (réservé commandes), `available = quantity − reserved` (plancher 0 pour l’affichage). Les articles sans variante utilisent `variant = NULL`.
- **Variantes** (`ProductVariant`) : un article peut être décliné (`hasVariants`, `variantAttributes` JSON) avec SKU, attributs, code-barres, prix de vente et coût propres ; le stock, les réservations, les mouvements, les lots et les lignes de documents portent la variante.
- **Lots et péremption** : un article stockable est suivi soit sans lot (`tracking = none`), soit par lot (`tracking = lot`). Un lot (`StockLot`) appartient à `(société, article, variante éventuelle, dépôt)` avec `lot_number`, `expiry_date`, `quantity`, `initial_quantity`, `unit_cost`, source et date de réception. À la réception (BR, réception directe, retour d’avoir), le lot et la date de péremption sont obligatoires pour un article suivi en lot ; il alimente `StockLot` et met à jour `Product.avgCost` (CUMP). Les alertes de péremption utilisent `company.expiryAlertDays`.
- **Sortie FIFO des lots** : `StockService::move()` sort les lots par date de péremption croissante (les lots sans date en dernier), puis par date de réception et identifiant ; il crée les mouvements correspondants (`delivery`, `return`, `adjustment`…), met à jour `stock_lot.quantity` et le niveau global. Un lot ne peut pas devenir négatif.
- `StockService::move()` refuse toute sortie (`signedQuantity < 0`) dont la valeur absolue dépasse `available + releaseReserved` ; il met à jour `quantity` et, le cas échéant, consomme `reserved` (`releaseReserved`).
- `reserve()` ne crée jamais de mouvement ; elle incrémente `reserved` à hauteur du disponible pour la variante.
- `adjustInventory()` calcule l’écart entre quantité comptée et physique et crée un mouvement `adjustment` (aucun mouvement si écart nul) ; il audite l’opération. `receive()` (réception directe, formulaire ou API) crée un lot le cas échéant et un mouvement `receipt` valorisé.
- `transfer()` génère une référence `TRF` et deux mouvements liés (`transfer_out` négatif, `transfer_in` positif) ; le dépôt source doit être différent du dépôt destination, quantité > 0, stock source suffisant. Les lots suivent le transfert (sortie FIFO de la source, entrée dans le dépôt destination avec conservation du numéro de lot, de la péremption et du coût).
- **Valorisation** (`product.valuationMethod`, défaut société `defaultValuationMethod`) :
  - `standard` : coût d’achat standard (`product.purchaseCost`) ;
  - `cump` : coût moyen pondéré recalculé à chaque entrée (`avgCost = (stock × avgCost + qté × coût) / (stock + qté)`), utilisé pour valoriser les sorties ;
  - `fifo` : coût réel des lots consommés (chaque lot conserve `unit_cost`), la sortie valorisée est la somme des quantités sorties × coût de leur lot.
  - Le stock est valorisé dans l’état des stocks, les rapports et l’API.

### 10.5 Règlements étendus, rapprochement et relances

- `PaymentService::recordPayment()` :
  - client obligatoire (tiers de type `customer`), montant > 0, mode dans `Payment::METHODS` (`virement`, `cheque`, `especes`, `carte`, `prelevement`, `traite`), date par défaut aujourd’hui ;
  - chaque affectation vise un document du **même client** et de la **même société** :
    - une facture (`invoice`) au statut `validated` ou `partially_paid`, montant affecté ≤ solde de la facture (`total − avoirs validés imputés − payé`) ;
    - un bon de livraison (`delivery`) validé et non annulé, montant affecté ≤ reste à encaisser = reste à facturer TTC (`getDeliveryRemainingAmount`, reliquats uniquement) − acomptes déjà affectés sur le BL ;
  - somme affectée ≤ montant du règlement ; les montants non affectés restent un trop-perçu (aucune allocation) ;
  - création dans une transaction SQL (règlement `posted` + affectations + recalcul des statuts de factures) ; audit ;
  - à la validation de la facture issue d’un BL (ou d’une facturation regroupée), `InvoiceService::transferDeliveryAllocations()` réaffecte les acomptes des BL sources vers la facture, dans la limite du solde de la facture ; l’excédent éventuel reste affecté au BL ; l’opération est auditée (`transferred_from_deliveries`).
- **Modification** (`updatePayment`) : autorisée pour un règlement `posted` ; montant, mode, date, référence, notes et affectations remplacés ; les factures/BL concernés sont revalidés (statuts recalculés) et l’opération auditée.
- **Annulation** (`cancelPayment`) : motif obligatoire, statut `cancelled`, dates/auteur ; **interdite si le règlement est rapproché** (« Dé-rapprochez le règlement bancaire avant de l’annuler. ») ; les affectations sont libérées et les statuts des factures recalculés ; audit et webhook `payment.cancelled`.
- **Remboursement** (`refundPayment`) : remboursement partiel dans la limite du montant non affecté (`montant net − total affecté`) ; `refundedAmount` cumulé, motif, date, auteur ; statut `refunded` lorsque le montant net (`amount − refundedAmount`) devient nul ; audit et webhook `payment.refunded`.
- **Rapprochement bancaire** : un règlement peut être rapproché (`reconciled = true`, `bankReference`, date, auteur) ou dé-rapproché ; l’import CSV (`importBankStatement`, séparateur `;` ou `,`, colonnes date/libellé/montant/référence, en-tête ignoré) crée des `BankStatementLine` puis tente un appariement automatique avec les règlements non annulés de même montant net (référence ou date proche) ; le pointage manuel (`matchStatementLine`) exige un montant identique (à la tolérance près) et dé-rapproche l’ancien règlement éventuel ; le dé-pointage (`matchedPayment = null`) libère la ligne et dé-rapproche le règlement s’il n’a plus de ligne pointée.
- **Solde facture** = `max(0, total − somme(avoirs validés imputés sur la facture) − somme(affectations de règlements `posted` sur la facture))`, avec tolérance `AmountService::tolerance(company)`.
- **Reste à facturer d’un BL** = somme sur les lignes des reliquats TTC (`quantité − somme quantités facturées sur factures non annulées, brouillons inclus`), avec remise et TVA de la ligne.
- **Encours client** = somme des soldes des factures ouvertes (`validated`, `partially_paid` avec solde > 0) ; utilisé pour le contrôle de plafond (ajouté au total de la commande en brouillon).
- **Balance âgée** : factures ouvertes réparties en `not_due`, `1_30`, `31_60`, `61_90`, `90_plus` selon les jours de retard (`today − due_date`).
- **Envoi et relance e-mail** : `POST /documents/{id}/envoyer` (facture ou devis, permission adaptée) et `POST /documents/{id}/relance` (facture ouverte, permission `finance.manage`) ainsi que les actions API correspondantes envoient un e-mail avec PDF joint via `MailService`. Si l’envoi réel est désactivé (`mailEnabled=false` ou hôte vide), le message est journalisé (`EmailLog.status = logged`) et écrit en `.eml` dans `var/log/mail/`. Chaque envoi est audité ; `lastReminderAt` est mis à jour et empêche une double relance automatique le même jour.
- **Relances automatiques** : `app:reminders:send [--company=ID] [--date=AAAA-MM-JJ]` (`ReminderService::sendDueReminders`) traite les sociétés avec `remindersEnabled`, cible les factures ouvertes dont l’échéance est dépassée d’au moins `reminderDelayDays` et non relancées le jour même, et envoie la relance avec PDF joint.
- **Facturation automatique** : `app:invoicing:auto [--company=ID] [--date=AAAA-MM-JJ] [--force]` (`InvoicingSchedulerService::run`) traite les sociétés avec `autoInvoicingEnabled` dont la fréquence (`daily`, `weekly`, `monthly`) et le jour sont échus ; pour chaque client avec BL validés non facturés, génère un brouillon regroupé unique (avoirs disponibles imputés, anti-doublon si un brouillon existe déjà), met à jour `autoInvoicingLastRunAt` et audite (`auto_invoice`).

### 10.6 Contrôles commerciaux (`ControlService::analyze`)

| Code | Niveau | Condition | Dérogeable |
|---|---|---|---|
| `third_party_blocked` | danger | Tiers de vente au statut `blocked` ou `inactive` | Oui (admin/direction + justification) |
| `credit_limit` | danger | Commande client avec `credit_limit > 0` et encours + total commande brouillon > plafond | Oui (admin/direction + justification) |
| `stock` | danger (BL) / warning (commande) | Disponible + réservation libérable < quantité demandée, par article et dépôt | Non |
| `discount` | warning | Remise max d’une ligne > 25 % (brouillon) | Non |
| `margin` | warning | Marge nette d’une ligne stockable < 10 % (brouillon) | Non |

Les alertes sont affichées sur les fiches/documents et lors de la confirmation ; seules les alertes `danger` dérogeables bloquent la confirmation sans justification autorisée. L’avoir, la validation de BL et les contrôles de stock réels restent bloquants au niveau des services.

---

## 11. Sécurité

### 11.1 Authentification Web

- Formulaire `/login` géré par le firewall `main` (`form_login`, `enable_csrf: true`, token `authenticate`), mot de passe hashé (« auto », bcrypt/argon selon PHP).
- **Limitation des tentatives** : `login_throttling` 5 tentatives/minute.
- **Sessions** : cookie `HttpOnly`, `SameSite=Lax`, `Secure` automatiquement en HTTPS ; `remember_me` facultatif (courte durée configurée).
- **Journalisation** (`LoginSubscriber`) : succès (`login`, mise à jour de `last_login_at`) et échecs (`login_failed`) dans l’audit.
- **Déconnexion** : `GET /logout` intercepté par le firewall, redirection vers `/login`.
- Un utilisateur désactivé (`active = false`) est refusé par `PermissionService::can()` et par l’authentification API.
- **Langue** : `LocaleSubscriber` (priorité après le firewall) résout la langue depuis `?lang=`, la session, `User.locale`, la langue de la société active puis `fr`, et configure `TranslatorService` (dictionnaires fr/en/ar, `dir="rtl"` pour l’arabe). `?lang=` est mémorisé en session ; le changement depuis l’interface passe par `POST /contexte/langue` (CSRF) et met à jour `User.locale`.

### 11.2 Contexte multi-société et permissions (RBAC)

- **Sociétés et adhésions** : `Company` porte `active` (société active). `CompanyMembership(user, company, role, active)` relie un utilisateur à une ou plusieurs sociétés, avec un rôle propre par société. `User.company`/`User.role` restent la société primaire et le rôle primaire (utilisés par le seed et en repli). À la création d’un utilisateur par l’administration, une adhésion active est créée pour sa société.
- **Société active** (`CompanyContext`) : résolue depuis la session Web (choix mémorisé par `POST /contexte/societe`) ou, en API, depuis l’en-tête `X-Company-Id` ou le paramètre de requête `company_id`. La société demandée doit correspondre à une **adhésion active** de l’utilisateur ; sinon repli sur sa société primaire. Toutes les requêtes métier, listes, contrôles d’appartenance, séquences de numérotation, audits, webhooks et exports sont filtrés par la société active.
- **Rôle effectif** : le rôle utilisé par `PermissionService` et `AccessService` est celui de l’adhésion active dans la société active (`CompanyContext::getRole()`), et non le rôle global ; un utilisateur peut être `admin` dans une société et `commercial` dans une autre.
- **Administration des sociétés** (`/admin/societes`, permission `admin.users`) : création de société (code, nom, devise, langue, TVA/coordonnées), attribution/modification/retrait d’adhésions avec rôle et activation ; impossible de rétrograder, désactiver ou retirer le dernier administrateur actif d’une société.

23 permissions définies dans `PermissionService` ; le rôle `admin` possède `*`. Matrice complète (rôle effectif dans la société active) :

| Permission | admin | direction | commercial | achat | stock | facturier |
|---|:-:|:-:|:-:|:-:|:-:|:-:|
| `dashboard.view` | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| `thirdparty.view` | ✔ | ✔ | ✔ | ✔ | — | ✔ |
| `thirdparty.manage` | ✔ | ✔ | ✔ | ✔ | — | — |
| `product.view` | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| `product.manage` | ✔ | ✔ | — | ✔ | — | — |
| `crm.view` | ✔ | ✔ | ✔ | — | — | — |
| `crm.manage` | ✔ | ✔ | ✔ | — | — | — |
| `sales.view` | ✔ | ✔ | ✔ | — | ✔ | ✔ |
| `sales.manage` | ✔ | ✔ | ✔ | — | — | — |
| `sales.validate` | ✔ | ✔ | ✔ | — | — | ✔ |
| `sales.cancel` | ✔ | ✔ | ✔ | — | — | — |
| `purchase.view` | ✔ | ✔ | — | ✔ | ✔ | — |
| `purchase.manage` | ✔ | — | — | ✔ | — | — |
| `purchase.validate` | ✔ | — | — | ✔ | — | — |
| `stock.view` | ✔ | ✔ | — | ✔ | ✔ | — |
| `stock.manage` | ✔ | ✔ | — | — | ✔ | — |
| `finance.view` | ✔ | ✔ | — | — | — | ✔ |
| `finance.manage` | ✔ | — | — | — | — | ✔ |
| `report.view` | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| `report.export` | ✔ | ✔ | — | — | — | ✔ |
| `admin.users` | ✔ | — | — | — | — | — |
| `admin.settings` | ✔ | — | — | — | — | — |
| `admin.audit` | ✔ | ✔ | — | — | — | — |

Les permissions sont contrôlées :
- dans les contrôleurs (`denyPerm`, `requirePerm`, `requireAny`) avant toute action ;
- dans l’API (`ApiController`) ;
- dans l’affichage (menus, boutons via `can()`), sans valeur de sécurité propre.

### 11.3 Scoping du rôle `commercial`

Le rôle `commercial` (rôle effectif de l’adhésion dans la société active) est restreint à son portefeuille (`AccessService`, `isScopedToOwn()` vérifie le rôle effectif retourné par `CompanyContext`) :

| Ressource | Condition d’accès pour un commercial |
|---|---|
| Tiers | `third_party.owner = utilisateur` |
| Document | `owner = utilisateur` **ou** `created_by = utilisateur` **ou** `third_party.owner = utilisateur` |
| Opportunité | `owner = utilisateur` |
| Activité | `owner = utilisateur` **ou** `third_party.owner = utilisateur` |
| Règlement | `third_party.owner = utilisateur` |

Le filtrage est appliqué dans les requêtes de liste, les fiches, les transformations, les actions, l’API, les exports, les alertes et la facturation regroupée (`/ventes/facturation` et `/ventes/facturation/generer` n’exposent que les BL et avoirs accessibles ; le formulaire de règlement et `POST /api/v1/payments` contrôlent l’accès aux factures et BL affectés). Un accès hors périmètre renvoie 403/404 (Web) ou 403/404 JSON (API).

### 11.4 Protection CSRF

- Protection **stateless** de Symfony (`config/packages/csrf.yaml`) pour les formulaires et actions POST : jeton caché `_token` (id `app_csrf`, vérifié par `BaseController::checkCsrf()`), jeton de login `authenticate`.
- Pour les clients non navigateur, les POST Web exigent un en-tête `Origin`/`Referer` de même origine, en plus du jeton.
- Les endpoints API v1 `POST` sont sur le firewall `stateless` et n’utilisent pas de jeton CSRF (authentification Bearer obligatoire).
- Les actions sensibles (validation, annulation, transfert, ajustement, relance, promotions, paramètres, utilisateurs, jetons, profil) vérifient systématiquement le jeton.

### 11.5 Sécurité applicative

- Requêtes Doctrine QueryBuilder **paramétrées** (aucune concaténation d’entrée utilisateur dans le SQL) ; échappement Twig automatique (pas de `|raw` sur des entrées utilisateur) ; en-tête `X-Content-Type-Options: nosniff` sur les PDF.
- Validation serveur des entrées : montants > 0, quantités > 0, dates au format attendu, types/statuts en listes blanches, appartenance à la société de l’utilisateur (tiers, dépôts, articles, factures, utilisateurs), rôles et modes de règlement en listes blanches.
- Jetons API : format `of_live_` + 32 caractères hexadécimaux aléatoires (`random_bytes(16)`), unicité vérifiée en base ; rotation par l’utilisateur ou l’administrateur ; comparaison via recherche en base. L’authentificateur vérifie que l’utilisateur est actif ; la société active est ensuite résolue par `CompanyContext` parmi les adhésions actives.
- Mot de passe : minimum 8 caractères avec au moins une lettre et un chiffre lors d’une modification ; impossible de désactiver/dépromouvoir le dernier admin actif ou de se désactiver soi-même ; dernier dépôt actif non désactivable ; dernier administrateur actif d’une société non rétrogradable/retirable.
- **Rate limiting API** : `framework.rate_limiter.api` (sliding window 60/minute) + `ApiRateLimitSubscriber` clé = hash SHA-256 du jeton Bearer sinon IP ; réponse 429 JSON `{"error":"rate_limited", ...}` avec `Retry-After`, `X-RateLimit-Limit`, `X-RateLimit-Remaining`.
- **Idempotence** : table `idempotency_key` (`UNIQUE(idem_key)`) ; en-tête `Idempotency-Key` sur les écritures API, rejeu de la réponse enregistrée pour la même société (`Idempotent-Replayed: true`), conflit 409 si la clé appartient à une autre société.
- **Webhooks** : signature HMAC SHA-256 du corps avec le secret de l’abonnement (`X-OneFact-Signature: sha256=…`), en-têtes `X-OneFact-Event` et `X-OneFact-Delivery` ; comparaison en temps constant recommandée côté réception ; journal complet des livraisons.
- **Upload logo** : validation de l’extension et du type MIME par `@getimagesize()` (PNG/JPG), taille ≤ 2 Mo, nom de fichier aléatoire `logo-{companyId}-{random}.{png|jpg}` dans `public/uploads/logos/` ; suppression de l’ancien fichier au remplacement ou à la suppression.

---

## 12. API

### 12.1 API v1 (`/api/v1`)

- Firewall `api` stateless, authentification `Authorization: Bearer <jeton>` via `ApiTokenAuthenticator` (recherche `user.apiToken`, vérifie `active`). Réponse 401 JSON sinon. Société active résolue par `CompanyContext` (`X-Company-Id` ou paramètre `company_id`, adhésion active requise, repli société primaire).
- Spécification : [`docs/openapi.yaml`](openapi.yaml) / [`docs/openapi.json`](openapi.json) — OpenAPI 3.0.3 généré dynamiquement par `app:openapi:dump` (**40 chemins, 62 opérations, 10 schémas**, sécurité `bearerAuth`, serveur `/api/v1`), également servi en direct et sans jeton sur `GET /api/v1/openapi.json`.
- Contrôleurs : `ApiController` (profil, catalogue, variantes, tiers, documents CRUD), `ApiDocumentActionsController` (transitions, transformation, envoi, relance, PDF, facturation regroupée), `ApiFinanceController` (règlements étendus, relevé bancaire), `ApiStockController` (stocks, lots, mouvements, réception, ajustement, transfert), `ApiWebhookController` (abonnements, livraisons, test, relances), `OpenApiController` (`/openapi.json`).
- **Endpoints** (détail et schémas dans OpenAPI) :
  - `GET /api/v1/me` — profil, société active, rôle effectif, permissions, `scoped_to_own`, adhésions.
  - `GET|POST /api/v1/products`, `GET|PATCH|PUT|DELETE /api/v1/products/{id}` — catalogue paginé (filtres `q`, `category`, `type`, `active`, `third_party_id`, `warehouse_id`), prix résolu, stock, variantes, valorisation, suivi lot.
  - `POST /api/v1/products/{id}/variants`, `PATCH|PUT|DELETE /api/v1/products/{id}/variants/{variant}` — variantes.
  - `GET|POST /api/v1/third-parties`, `GET|PATCH|PUT|DELETE /api/v1/third-parties/{id}` — tiers scopés ; la fiche ajoute `open_invoices` et `outstanding` si permission `finance.view` et tiers client.
  - `GET|POST /api/v1/documents`, `GET|PATCH|PUT|DELETE /api/v1/documents/{id}` — documents filtrés par type/statut/tiers/plage de dates/recherche, tri (`date_desc`, `date_asc`, `amount_desc`, `amount_asc`, `recent`) ; création de brouillons (lignes avec variante, lot, péremption) ; détail avec lignes, enfants, reliquats, règlement, `imputed_invoice`.
  - `POST /api/v1/documents/{id}/{validate|confirm|cancel|transform|accept|refuse|send|reminder}` — transitions et actions (motif d’annulation, `restock` pour un avoir, justification de dérogation, reliquats de transformation).
  - `GET /api/v1/documents/{id}/pdf` — PDF A4.
  - `POST /api/v1/documents/consolidated-invoice` — facturation regroupée (BL + avoirs → brouillon de facture).
  - `GET|POST /api/v1/payments`, `GET|PATCH|PUT /api/v1/payments/{id}` — règlements paginés, détail, création (affectations factures/BL, `Idempotency-Key`), modification d’un règlement non annulé.
  - `POST /api/v1/payments/{id}/{cancel|refund|reconcile}` — annulation (motif, refus si rapproché), remboursement partiel, rapprochement/dé-rapprochement bancaire.
  - `GET /api/v1/bank/lines`, `POST /api/v1/bank/import`, `POST|DELETE /api/v1/bank/lines/{id}/match` — relevé bancaire et pointage.
  - `GET /api/v1/stock`, `POST /api/v1/stock/{receive|adjust|transfer}`, `GET /api/v1/stock/{lots,movements}`, `GET /api/v1/stock/lots/{id}` — stocks, lots, mouvements et opérations de stock.
  - `GET|POST /api/v1/webhooks`, `GET|PATCH|PUT|DELETE /api/v1/webhooks/{id}`, `GET /api/v1/webhooks/{id}/deliveries`, `POST /api/v1/webhooks/{id}/{test|retry}`, `POST /api/v1/webhooks/{id}/deliveries/{delivery}/retry` — webhooks.
- **Conventions** : pagination `page` (défaut 1), `per_page` (1–100, borné), `meta = {page, per_page, total, pages}` ; erreurs `{"error": "code", "message": "texte"}` (`validation_error` 422, `bad_request` 400, `unauthorized` 401, `forbidden` 403, `not_found` 404, `method_not_allowed` 405, `conflict`/`idempotency_conflict` 409, `rate_limited` 429, `server_error` 500) ; en-têtes `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `Retry-After` ; `Idempotency-Key` optionnelle sur les écritures (rejeu `Idempotent-Replayed: true`, conflit 409 si clé d’une autre société) ; `Location` sur les créations.
- Les réponses sont normalisées par `ApiPresenter` (montants formatés, dates ISO, identifiants, libellés) ; les webhooks émettent les événements `document.*`, `payment.*`, `stock.movement` et `webhook.test` après les opérations correspondantes.

### 12.2 Webhooks sortants

- Un abonnement (`WebhookEndpoint`, par société) définit une URL, un secret HMAC et une liste d’événements (`*` par défaut). Gérés par l’API `/api/v1/webhooks…` (permission `admin.settings`).
- À chaque événement, `WebhookService::dispatchEvent()` crée une `WebhookDelivery` par abonnement actif abonné et envoie un `POST` JSON (timeout court, sans bloquer l’opération métier en cas d’échec) avec les en-têtes `X-OneFact-Event`, `X-OneFact-Delivery`, `X-OneFact-Signature: sha256=<hmac>` (HMAC SHA-256 du corps avec le secret), `Content-Type: application/json`.
- La livraison enregistre le statut (`pending`, `delivered`, `failed`), le code HTTP, la réponse tronquée (2 000 caractères), l’erreur et la durée ; l’endpoint mémorise `lastDeliveryAt`/`lastStatus`. Les livraisons en échec sont consultables et relançables (à l’unité ou en lot via `/retry`) ; un événement de test `webhook.test` permet de valider la configuration. Les envois sont synchrones mais bornés (connexion 2 s, total 4 s) : un récepteur lent ne bloque pas durablement l’opération métier.

### 12.3 API interne (session Web)

Utilisée par l’interface (`public/js/app.js`), protégée par la session Web et les permissions ; non destinée aux intégrations tierces :

| Endpoint | Usage |
|---|---|
| `GET /api/catalog/products` | Recherche d’articles pour les lignes de documents (prix résolu selon tiers, stock selon dépôt, variantes, `limit` max 200). |
| `GET /api/catalog/third-party/{id}` | Données client pour les formulaires (statut bloqué, remise, plafond, encours, factures ouvertes si `finance.view`). |
| `GET /api/catalog/third-party/{id}/open-invoices` | Factures ouvertes (`invoices`, `total_balance`) et bons de livraison validés à encaisser (`deliveries`, `total_deliveries` : reste à facturer, acomptes déjà perçus, montant encaissable) pour l’écran de règlement. |
| `GET /api/quick-search?q=` | Résultats groupés (tiers, articles, documents, opportunités, 5 max par groupe) pour la palette `Ctrl+K`. |

Ces endpoints internes ne figurent pas dans la spécification OpenAPI v1 (qui couvre uniquement `/api/v1`).

---

## 13. Journal d’audit

- Table `audit_log` (`action`, `entity_type`, `entity_id`, `summary`, `details` JSON, `ip`, `created_at`, `company_id`, `user_id`).
- Écriture via `AuditService::log()` (flush immédiat) depuis les contrôleurs et services.
- **Actions notamment journalisées** : `create`, `update`, `validate`, `convert`, `cancel`, `override`, `payment`, `refund`, `reconcile`/`unreconcile`, `reminder`, `email`, `stock`, `import`, `auto_invoice`, `switch` (bascule de société), `export`, `api`, `login`, `login_failed`, `delete` (promotions), `update` (mot de passe, profil, jeton, paramètres, adhésions).
- L’écran `/admin/journal` (permission `admin.audit`) propose recherche texte (résumé, utilisateur, type d’entité), filtres par action, type d’entité, utilisateur, plage de dates, pagination 20/page. Il est scopé à la société de l’administrateur.
- Le journal est en lecture seule dans l’interface. Aucune purge automatique n’est planifiée : la rétention est laissée à l’exploitation (voir `EXPLOITATION.md`).

---

## 14. Runtime, configuration et déploiement

### 14.1 Variables d’environnement

| Variable | Rôle |
|---|---|
| `APP_ENV` | `dev` / `prod` / `test`. |
| `APP_DEBUG` | `1` en développement, `0` en production. |
| `APP_SECRET` | Clé de signature Symfony (sessions, CSRF, remember_me) : secret long et aléatoire en production. |
| `DATABASE_URL` | URL DBAL (`sqlite:///%kernel.project_dir%/var/data.db` par défaut). |
| `DEFAULT_URI` | URI de base pour la génération d’URL en CLI. |
| `APP_NAME`, `APP_CURRENCY` | Métadonnées ; les paramètres affichés viennent de l’entité `Company`. |
| `APP_SHARE_DIR` | Répertoire partagé Symfony (défaut `var/share`). |

### 14.2 Cache, logs et e-mails

- Cache Symfony dans `var/cache/<env>` ; logs dans `var/log/<env>.log`.
- **Journal des e-mails** : `EmailLog` en base + fichiers `.eml` écrits dans `var/log/mail/` lorsque l’envoi réel est désactivé (`mailEnabled=false` ou hôte SMTP vide). Le répertoire doit être accessible en écriture par l’utilisateur du serveur Web et sauvegardé ou purgé selon la politique de rétention.
- **SMTP** : configuré par société dans `/admin/parametres` (`smtpHost`, `smtpPort`, `smtpUser`, `smtpPassword`, `smtpEncryption` `tls`/`ssl`/`none`, expéditeur `mailFromName`/`mailFromEmail`). Le client est natif (aucune dépendance Symfony Mailer) ; un test d’envoi est disponible dans `/admin/emails`.
- Pools Doctrine `result_cache`/`system_cache` configurés en `prod` (adaptateur `cache.app`/`cache.system`).
- `cache:clear` après déploiement ou changement de configuration.
- En cas de montée en charge multi-instances, le cache applicatif (et donc le rate limiter) doit être partagé (Redis) — voir `EXPLOITATION.md`.

### 14.3 Base de données

- SQLite : fichier `var/data.db` (+ fichiers temporaires `-wal`/`-shm` si journalisation WAL). Le répertoire `var/` doit être accessible en écriture par l’utilisateur du serveur Web ; il ne doit **pas** être exposé par le serveur Web (seul `public/` est la racine documentaire).
- PostgreSQL/MySQL : support DBAL/ORM, mais les migrations sont générées pour SQLite. Pour un autre SGBD : régénérer le schéma/migration avec Doctrine, tester sur une base vierge, puis exécuter `doctrine:migrations:migrate`.

### 14.4 Commandes et planification

| Commande | Rôle | Planification type |
|---|---|---|
| `app:seed-demo [--reset]` | Crée le schéma si nécessaire et charge le jeu de démonstration (1 société, 6 utilisateurs/adhésions, documents, stocks, règlements). | À l’installation uniquement. |
| `app:invoicing:auto [--company=ID] [--date=AAAA-MM-JJ] [--force]` | Facturation regroupée automatique des BL validés non facturés, par client, selon la fréquence/le jour de chaque société. | Cron quotidien (ex. `15 2 * * *`). |
| `app:reminders:send [--company=ID] [--date=AAAA-MM-JJ]` | Relances e-mail des factures échues selon `reminderDelayDays`, sans doublon le même jour. | Cron quotidien (ex. `30 8 * * *`). |
| `app:openapi:dump [fichier]` | Exporte la spécification OpenAPI (JSON par défaut, `.yaml`/`.yml` accepté). | À chaque évolution de l’API, avant release. |

Les commandes acceptent `--env=prod` et écrivent leurs sorties dans `var/log/cron.log` via redirection. Elles sont idempotentes sur une même date (anti-doublon par `last_reminder_at` et `auto_invoicing_last_run_at`).

### 14.5 Déploiement

Voir [`EXPLOITATION.md`](EXPLOITATION.md) pour le détail (virtual hosts Nginx/Apache, permissions, HTTPS, sauvegarde/restauration, mise à jour, retour arrière, supervision, cron, SMTP).

---

## 15. Limites, dette technique et évolutions

### 15.1 Limites fonctionnelles connues

- **Pas de suppression de documents** : brouillons modifiables/annulables ; pièces validées immuables ; les avoirs remplacent l’annulation de facture.
- **Multi-société** : sélecteur de société en Web et en-tête/paramètre en API, adhésions avec rôle par société (`/admin/societes`). Limites : pas de devise/plan comptable multi-devises par document (devise de la société), pas de consolidation inter-sociétés dans les rapports, pas de création automatique de société à l’inscription (pas d’auto-inscription), pas de suppression de société depuis l’interface (désactivation prévue par le modèle `Company::$active`, la suppression reste une opération d’exploitation).
- **Facturation automatique** : planifiée par société (`daily`, `weekly`, `monthly`, jour configuré) mais déclenchée par le cron `app:invoicing:auto` (pas de worker permanent) ; elle génère un **brouillon** par client (la validation reste manuelle) ; un client ayant déjà un brouillon de facture est ignoré jusqu’à sa validation ou son annulation. Les avoirs disponibles sont imputés à hauteur du solde de la nouvelle facture ; l’excédent d’avoir reste disponible.
- **Relances automatiques** : cron `app:reminders:send`, une relance par facture ouverte et par jour (`last_reminder_at`) ; pas de séquence multi-niveaux paramétrable (délai unique `reminderDelayDays`) ni de lettres de mise en demeure.
- **E-mails** : client SMTP natif synchrone (connexion 10 s, sans file d’attente asynchrone) ; en mode journalisé (`mailEnabled=false` ou hôte vide), les messages sont écrits dans `var/log/mail/*.eml` et `email_log` ; les modèles sont localisés fr/en/ar selon la langue de l’utilisateur.
- **Stock** : variantes, lots et péremption, valorisation `standard`/`fifo`/`cump`. Limites : pas de numéros de série individuels, pas de réservation par lot imposée (le lot est consommé FIFO par péremption puis réception à la sortie), pas de inventaire tournant guidé, pas de stock négatif autorisé ni de transfert partiel multi-lots (le transfert sort les lots FIFO de la source et les recrée à destination).
- **Règlements** : saisie, modification, annulation (interdite si rapproché), remboursement partiel, rapprochement bancaire manuel ou import CSV. Limites : pas de connexion bancaire directe (DSP2/OFX), pas de rapprochement multi-devises, pas de remboursement partiel générant automatiquement un avoir, import CSV au format simple (date, libellé, montant, référence).
- **Webhooks** : livraison synchrone bornée (connexion 2 s, total 4 s) ; une livraison initiale, puis relance manuelle ou globale via l’API (`retry`), sans backoff automatique planifié ni file asynchrone. Les récepteurs doivent répondre rapidement (2xx). Voir `WebhookService`.
- **API** : l’API v1 couvre profil, catalogue/variantes, tiers, documents et toutes leurs transitions, facturation regroupée, PDF, règlements/relevé, stock/lots, webhooks ; l’administration des utilisateurs, paramètres, promotions et adhésions reste dans l’interface Web.
- **PDF** : gabarit unique A4 ; tableau des lignes dimensionné pour occuper la page (recherche du remplissage maximal, polices adaptatives) ; logo société en en-tête ; colonne P.U. TTC ; pas de numérisation ni de signature électronique.
- **Caisse, fidélité, portail client/fournisseur, connecteurs comptables, e-invoicing** : hors périmètre de cette version.

### 15.2 Limites techniques

- **Migrations SQLite** : les quatre migrations (`Version20261217011324`, `Version20261217023000`, `Version20261217030000`, `Version20261219090000`) sont écrites pour SQLite (`ALTER TABLE … ADD COLUMN`, reconstruction de tables par `__temp__`, `AUTOINCREMENT`, `CLOB`, `NUMERIC`). La dernière migration reconstruit `document_line`, `payment`, `stock_level` et `stock_movement` et insère les adhésions initiales. Sur PostgreSQL/MySQL, régénérer les migrations avec Doctrine et valider sur une base vierge avant déploiement.
- **Tests** : pas de suite PHPUnit/Behat livrée ; la recette repose sur les linters Symfony et les campagnes E2E HTTP/API/Web/planification hors dépôt, documentées dans `RECETTE.md` (API 130 vérifications, web 38, planification 27, smoke 59). Une intégration continue automatisée reste à mettre en place.
- **Rate limiter** : cache local (fichiers) par défaut ; en multi-instances, utiliser un cache partagé (Redis) pour un quota global. Idem pour les sessions et pools Doctrine.
- **SQLite et concurrence** : SQLite gère mal les écritures concurrentes intensives (verrouillage de la base). Pour un usage multi-utilisateurs soutenu ou fort volume, migrer vers PostgreSQL.
- **Traitements synchrones** : e-mails, webhooks et actions de stock s’exécutent dans la requête ; à fort volume, introduire Symfony Messenger (transport asynchrone).
- **Front sans build** : `app.js` et `app.css` sont des fichiers uniques maintenus manuellement ; pas de minification ni de bundling, pas de typage JS.
- **i18n** : dictionnaires PHP maison (`src/I18n/{fr,en,ar}.php`) chargés hors conteneur ; les libellés de données saisies ne sont pas traduits ; les dates et montants restent au format local (`d/m/Y`, format monétaire de la société).
- **Audit** : pas de purge automatique (croissance de la table) ; prévoir une politique de rétention. **Journal e-mails** : `email_log` et `var/log/mail/*.eml` à purger selon la rétention.
- **Rate limiting des tentatives de connexion** : cache local ; même remarque multi-instances.
- **Jetons de démonstration** : publics dans le README, à révoquer impérativement en production.

### 15.3 Évolutions recommandées

1. Suite de tests automatisés (PHPUnit + tests fonctionnels Symfony `WebTestCase`, tests API, tests de services métier) et intégration continue.
2. Validation contractuelle OpenAPI en CI (Spectral/OpenAPI validator) à partir de `docs/openapi.json` régénéré.
3. Multi-société étendu : consolidation inter-sociétés, suppression/désactivation assistée des sociétés, rôles fins par module.
4. File d’attente asynchrone (Symfony Messenger) pour e-mails, relances, webhooks et facturation automatique ; backoff et reprise planifiée des webhooks.
5. Valorisation avancée : numéros de série, inventaires tournants, réservation par lot, rapprochement bancaire multi-devises/OFX.
6. Cache partagé Redis (rate limiter, sessions, pools Doctrine, verrou SQLite remplacé par PostgreSQL).
7. Journalisation structurée (Monolog JSON) et métriques (Prometheus/Sentry).
