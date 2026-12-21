# ONE FACT — Guide administrateur

> Ce guide s’adresse aux **administrateurs** (rôle `admin`) et, pour le volet audit, aux utilisateurs de la **direction** (permission `admin.audit`). Il décrit l’utilisation quotidienne de l’administration : comptes, rôles, jetons API, paramètres société, dépôts, promotions, journal d’audit et bonnes pratiques de sécurité.  
> Pour l’installation, les sauvegardes et les mises à jour, voir [`EXPLOITATION.md`](EXPLOITATION.md). Pour les parcours métier, voir [`GUIDE_UTILISATEUR.md`](GUIDE_UTILISATEUR.md).

---

## Sommaire

1. [Premiers pas](#1-premiers-pas)
2. [Découvrir l’interface](#2-découvrir-linterface)
3. [Rôles et permissions](#3-rôles-et-permissions)
4. [Gérer les utilisateurs](#4-gérer-les-utilisateurs)
5. [Gérer les jetons API](#5-gérer-les-jetons-api)
6. [Profil personnel et mot de passe](#6-profil-personnel-et-mot-de-passe)
7. [Paramètres de la société](#7-paramètres-de-la-société)
8. [Dépôts et magasins](#8-dépôts-et-magasins)
9. [Promotions et règles de prix](#9-promotions-et-règles-de-prix)
10. [Journal d’audit](#10-journal-daudit)
11. [Bonnes pratiques de sécurité](#11-bonnes-pratiques-de-sécurité)
12. [Exploitation courante et maintenance](#12-exploitation-courante-et-maintenance)
13. [Ce que l’administration ne permet pas (limites)](#13-ce-que-ladministration-ne-permet-pas-limites)
14. [Aide-mémoire de l’administrateur](#14-aide-mémoire-de-ladministrateur)

---

## 1. Premiers pas

### 1.1 Accès

- URL : `https://<votre-domaine>/login` (en développement : `http://127.0.0.1:8000/login`).
- Navigateur récent (Chrome, Edge, Firefox, Safari). Aucune installation locale.
- **Comptes de démonstration** : `admin@onefact.app` / `Admin123!` (administrateur), et les comptes `direction@`, `commercial@`, `achat@`, `stock@`, `facturier@` avec `Demo123!`. Ces comptes sont publics : **ne les conservez jamais en production** (§11).

### 1.2 Connexion

1. Saisissez votre adresse e-mail et votre mot de passe.
2. Cliquez sur **Se connecter**.
3. Vous arrivez sur le **Tableau de bord**. Le menu latéral n’affiche que les modules autorisés par votre rôle.
4. En cas d’échec, un message s’affiche ; les tentatives sont limitées à **5 par minute** et les échecs sont journalisés (`login_failed`) dans l’audit.

### 1.3 Déconnexion

Cliquez sur votre avatar / nom en bas de la barre latérale puis **Déconnexion** (`/logout`). Déconnectez-vous toujours sur un poste partagé.

> **Mot de passe oublié** : il n’existe pas de réinitialisation en libre-service. Un autre administrateur doit définir un nouveau mot de passe depuis **Administration → Utilisateurs & rôles → Modifier** (ou vous pouvez changer le vôtre depuis votre profil si vous connaissez l’ancien).

---

## 2. Découvrir l’interface

| Élément | Rôle |
|---|---|
| **Barre latérale sombre** | Navigation par modules : Tableau de bord, Clients & prospects, Catalogue, CRM, Ventes (dont **Facturation regroupée** pour `sales.validate`), Achats, Stocks, Finance, Rapports & états, Administration. Seuls les modules autorisés apparaissent. |
| **Barre supérieure** | Fil d’Ariane / titre de page, recherche globale (`/recherche`), cloche d’alertes, palette de commandes (`Ctrl+K` ou `⌘K`), menu utilisateur. |
| **Alertes (cloche)** | Factures échues, articles sous le seuil de stock, actions CRM en retard (5 premiers par catégorie, limitées au périmètre du commercial). |
| **Palette `Ctrl+K`** | Accès clavier rapide aux pages autorisées, actions rapides (nouveau devis, nouveau tiers…) et recherche distante (à partir de 2 caractères, 5 résultats max par catégorie). `Échap` ferme la palette. |
| **Messages flash** | Confirmation (vert) ou erreur (rouge) après une action. Les erreurs métier s’affichent sans quitter la page. |
| **Formats** | Montants au format français avec la devise de la société, arrondis et nombre de décimales selon les paramètres société (défaut : 2 décimales, arrondi au plus proche), quantités jusqu’à 3 décimales, dates `jj/mm/aaaa`. |

Astuce : la palette `Ctrl+K` permet de retrouver rapidement un utilisateur, un paramètre ou un document sans passer par les menus.

---

## 3. Rôles et permissions

### 3.1 Les six rôles

| Rôle | Libellé | Description | Périmètre particulier |
|---|---|---|---|
| `admin` | Administrateur | Accès complet : paramétrage, utilisateurs, audit, et toutes les opérations métier. | Toutes les permissions (`*`). |
| `direction` | Direction | Vision consolidée, validation et pilotage. | Peut consulter l’audit ; peut accorder des dérogations aux contrôles commerciaux. |
| `commercial` | Commercial | Portefeuille personnel : prospects, devis, commandes. | **Scopé** à son portefeuille : tiers dont il est propriétaire, documents liés, opportunités/activités dont il est propriétaire, règlements de ses clients ; facturation regroupée limitée à ses BL et avoirs. |
| `achat` | Achats | Fournisseurs, commandes d’achat et réceptions. | Peut gérer le catalogue et les tiers, valider commandes fournisseurs et réceptions. |
| `stock` | Stock & logistique | Stocks, mouvements, transferts et inventaires. | Valide les bons de livraison ; peut valider les réceptions. |
| `facturier` | Facturation & finance | Factures, avoirs, règlements et recouvrement. | Valide factures et avoirs, facture les BL (unitairement ou en regroupement), encaisse sur factures et BL, relance, exporte les rapports. |

> Les dérogations aux contrôles bloquants (`tiers bloqué`, `plafond d’encours dépassé`) ne sont possibles que pour les rôles **administrateur** et **direction**, avec une justification obligatoire tracée dans le journal d’audit.

### 3.2 Matrice des permissions (résumé)

23 permissions réparties ainsi (✔ = accordée) :

| Domaine | Permissions | admin | direction | commercial | achat | stock | facturier |
|---|---|:-:|:-:|:-:|:-:|:-:|:-:|
| Tableau de bord | `dashboard.view` | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Tiers | `thirdparty.view` | ✔ | ✔ | ✔ | ✔ | — | ✔ |
| Tiers | `thirdparty.manage` | ✔ | ✔ | ✔ | ✔ | — | — |
| Catalogue | `product.view` | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Catalogue | `product.manage` | ✔ | ✔ | — | ✔ | — | — |
| CRM | `crm.view`, `crm.manage` | ✔ | ✔ | ✔ | — | — | — |
| Ventes | `sales.view` | ✔ | ✔ | ✔ | — | ✔ | ✔ |
| Ventes | `sales.manage` | ✔ | ✔ | ✔ | — | — | — |
| Ventes | `sales.validate` | ✔ | ✔ | ✔ | — | — | ✔ |
| Ventes | `sales.cancel` | ✔ | ✔ | ✔ | — | — | — |
| Achats | `purchase.view` | ✔ | ✔ | — | ✔ | ✔ | — |
| Achats | `purchase.manage`, `purchase.validate` | ✔ | — | — | ✔ | — | — |
| Stocks | `stock.view` | ✔ | ✔ | — | ✔ | ✔ | — |
| Stocks | `stock.manage` | ✔ | ✔ | — | — | ✔ | — |
| Finance | `finance.view` | ✔ | ✔ | — | — | — | ✔ |
| Finance | `finance.manage` | ✔ | — | — | — | — | ✔ |
| Rapports | `report.view` | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Rapports | `report.export` | ✔ | ✔ | — | — | — | ✔ |
| Administration | `admin.users`, `admin.settings` | ✔ | — | — | — | — | — |
| Administration | `admin.audit` | ✔ | ✔ | — | — | — | — |

La matrice complète est également affichée dans l’écran **Administration → Utilisateurs & rôles** (section matrice des permissions).

**Écran « Facturation regroupée » (`/ventes/facturation`, action `POST /ventes/facturation/generer`)** : réservé à la permission **`sales.validate`** (`admin`, `direction`, `commercial`, `facturier`). Il permet de sélectionner des bons de livraison validés non facturés et des avoirs validés disponibles (filtrés par client et période d’émission) et de générer **une facture brouillon par client**. Un utilisateur sans `sales.validate` (rôles `stock`, `achat`) ne voit pas l’entrée de menu et reçoit un refus (403) s’il accède à l’URL. Un `commercial` ne voit que les BL/avoirs de ses clients. La facturation regroupée génère un brouillon : sa validation reste soumise à `sales.validate`, son annulation à `sales.cancel` (brouillon uniquement).

**Points d’attention :**
- Les permissions sont contrôlées côté serveur sur chaque page et chaque action ; masquer un bouton dans l’interface n’est qu’un confort.
- Le rôle `commercial` ne voit jamais les données hors de son portefeuille, y compris via l’API, les exports et la recherche.
- Un compte désactivé perd immédiatement l’accès à l’interface et à l’API (même avec un jeton existant).

---

## 4. Gérer les utilisateurs

Menu **Administration → Utilisateurs & rôles** (`/admin/utilisateurs`), permission `admin.users` (réservée au rôle `admin`).

### 4.1 Liste des utilisateurs

- Filtres : recherche texte (nom, e-mail), rôle, état (actif / inactif).
- Cartes/indicateurs : nombre total d’utilisateurs, actifs, répartition par rôle.
- Pour chaque utilisateur : nom, e-mail, rôle, état actif/inactif, couleur d’avatar, date de dernière connexion, actions disponibles.

### 4.2 Créer un utilisateur

1. Cliquez sur **Nouvel utilisateur** (`/admin/utilisateurs/nouveau`).
2. Renseignez :
   - **Nom complet** (obligatoire) ;
   - **Adresse e-mail** (obligatoire, valide, unique tous comptes confondus) ;
   - **Rôle** parmi Administrateur, Direction, Commercial, Achats, Stock & logistique, Facturation & finance ;
   - **Couleur** d’avatar au format `#RRGGBB` (défaut `#3b5bfd`) ;
   - **Actif** (coché par défaut) ;
   - **Mot de passe initial** et sa confirmation.
3. Règles du mot de passe : **8 caractères minimum**, au moins **une lettre** et **un chiffre** ; la confirmation doit correspondre. Le mot de passe initial est obligatoire à la création.
4. Enregistrez : le compte est créé, l’action est journalisée (`create` / `user`), un message de confirmation s’affiche.

L’utilisateur créé appartient automatiquement à la société de l’administrateur. Communiquez-lui son mot de passe par un canal sûr ; il pourra le changer depuis son profil.

### 4.3 Modifier un utilisateur

1. Sur la liste, cliquez sur **Modifier** (`/admin/utilisateurs/{id}/modifier`).
2. Vous pouvez modifier le nom, l’e-mail, le rôle, l’état actif, la couleur.
3. **Mot de passe** : laissez les champs vides pour conserver le mot de passe actuel ; sinon, saisissez un nouveau mot de passe et sa confirmation (mêmes règles).
4. Garde-fous :
   - vous ne pouvez **pas retirer votre propre rôle d’administrateur** ni **désactiver votre propre compte** ;
   - il est **impossible de désactiver ou de rétrograder le dernier administrateur actif** de la société (créez/promouvez d’abord un autre administrateur actif).
5. Enregistrez : l’action est journalisée (`update` / `user`, avec indication si le mot de passe a été changé).

### 4.4 Activer / désactiver un compte

- Sur la liste (ou la fiche), utilisez l’action **Désactiver / Activer** (`POST /admin/utilisateurs/{id}/basculer`).
- Un compte désactivé ne peut plus se connecter (Web et API) et ses permissions sont refusées ; les données historiques restent conservées.
- Mêmes garde-fous : pas d’auto-désactivation, pas de désactivation du dernier admin actif.
- Pour un départ : **désactivez** le compte et **régénérez son jeton API** (ou retirez l’accès) ; ne supprimez pas le compte (aucune suppression n’est proposée, afin de préserver l’audit et l’historique).

### 4.5 Bonne pratique de nommage des rôles

- Un seul compte nominatif par personne ; jamais de compte partagé.
- Réservez `admin` à 1–2 personnes maximum ; utilisez `direction` pour le pilotage et l’audit.
- Vérifiez trimestriellement la liste des comptes actifs et les rôles.

---

## 5. Gérer les jetons API

Chaque utilisateur possède **un jeton API personnel** (`of_live_…`), utilisable dans l’en-tête `Authorization: Bearer <jeton>` sur `/api/v1/*` (voir `docs/openapi.yaml` et `README.md`). Le jeton porte les permissions et le périmètre de l’utilisateur ; un compte désactivé ne peut plus s’en servir. La création de règlements (`POST /api/v1/payments`) exige `finance.manage` (`admin` et `facturier` uniquement) et peut affecter le règlement à une facture ouverte **ou à un bon de livraison validé non facturé** (acompte).

### 5.1 Régénérer le jeton d’un utilisateur (administrateur)

1. **Administration → Utilisateurs & rôles**.
2. Sur la ligne de l’utilisateur, cliquez sur **Régénérer le jeton** (`POST /admin/utilisateurs/{id}/jeton`).
3. Le nouveau jeton s’affiche dans un message flash (il n’est pas relisible ensuite dans l’interface) : copiez-le immédiatement et transmettez-le par un canal sûr.
4. **L’ancien jeton est immédiatement invalidé** (401 pour les appels suivants).
5. L’opération est journalisée (`update` / `user`).

### 5.2 Régénérer son propre jeton

Chaque utilisateur peut le faire depuis **Profil & API** (`/admin/profil`) → bouton de régénération de son jeton personnel (`POST /admin/profil/jeton`).

### 5.3 Règles d’hygiène des jetons

- Un jeton par personne et par usage identifié ; ne pas partager le jeton d’un administrateur.
- Stocker les jetons dans un gestionnaire de secrets, jamais dans un document partagé ou un dépôt Git.
- Renouveler périodiquement les jetons sensibles et immédiatement en cas de suspicion de fuite.
- En production, **régénérer ou révoquer tous les jetons de démonstration** listés dans `README.md`.
- En cas de perte de maîtrise d’un jeton : désactiver le compte ou régénérer le jeton sans délai, puis vérifier le journal d’audit.
- L’API est limitée à **60 requêtes/minute par jeton** (429 au-delà) ; si une intégration partage un jeton entre plusieurs flux, elle atteindra plus vite le quota.

---

## 6. Profil personnel et mot de passe

Accessible à tout utilisateur connecté via le menu utilisateur → **Profil** (`/admin/profil`).

### 6.1 Informations du profil

- Modifier votre **nom complet**, votre **adresse e-mail** (unique), votre **couleur** d’avatar (`#RRGGBB`).
- L’e-mail sert d’identifiant de connexion : après modification, reconnectez-vous avec la nouvelle adresse.
- L’action est journalisée (`update` / `user`).

### 6.2 Changer son mot de passe

1. Section **Mot de passe** : saisissez le **mot de passe actuel**, le **nouveau mot de passe** et sa **confirmation**.
2. Règles : 8 caractères minimum, au moins une lettre et un chiffre ; le mot de passe actuel est vérifié.
3. Enregistrez : le mot de passe est mis à jour et l’action est journalisée (`update` / `user`).

### 6.3 Jeton API personnel

- La page affiche votre jeton actuel et permet de le **régénérer** (l’ancien devient invalide).
- Vous y retrouvez la liste de vos permissions et vos statistiques rapides (documents ouverts, dernières activités d’audit).

### 6.4 Sécurité du poste

- Ne laissez pas votre session ouverte sans surveillance ; déconnectez-vous sur poste partagé.
- En cas de compromission, changez votre mot de passe et régénérez votre jeton immédiatement.

---

## 7. Paramètres de la société

Menu **Administration → Paramètres société** (`/admin/parametres`), permission `admin.settings` (rôle `admin`).

### 7.1 Fiche société

Champs modifiables (`POST /admin/parametres/societe`) :

| Champ | Règle / usage |
|---|---|
| **Raison sociale** (`name`) | Obligatoire. Apparaît sur les documents et PDF. |
| **Forme juridique** | Facultatif (SARL, SAS, SA…). |
| **N° TVA / identifiant fiscal** (`taxId`) | Facultatif ; imprimé sur les documents. |
| **E-mail** | Facultatif ; doit être valide s’il est renseigné. |
| **Téléphone** | Facultatif. |
| **Adresse, code postal, ville, pays** | Facultatifs ; en-tête des documents. |
| **Devise** | Liste : EUR, USD, GBP, CHF, CAD, TND, MAD, XOF, XAF. La devise s’applique aux nouveaux documents et à l’affichage des montants ; les documents existants conservent leur devise. |
| **TVA par défaut (%)** | Nombre entre 0 et 100 (accepte la virgule) ; utilisée par défaut sur les nouvelles lignes sans taux spécifique. |
| **Pied de page des factures** (`invoiceFooter`) | Texte libre imprimé en pied de page des PDF (mentions légales, pénalités de retard, coordonnées bancaires…). |
| **Arrondi des montants** (`roundingMode`) | `half_up` (défaut, au plus proche, 0,5 vers le haut), `half_even` (demi-pair, 0,5 vers le chiffre pair), `up` (vers le haut en valeur absolue), `down` (vers le bas en valeur absolue). Appliqué aux calculs de lignes, totaux, écrans, PDF, exports, règlements et API. |
| **Nombre de décimales** (`amountDecimals`) | 0 à 4 (défaut 2). Détermine le format des montants et la tolérance de solde (`0,5 × 10^-décimales`). |
| **Logo société** (`logo`) | Téléversement PNG ou JPG ≤ 2 Mo (voir §7.3) ; affiché sur les documents de vente et d’achat (écran et PDF) et les rapports. |

- Enregistrez : les modifications sont journalisées (`update` / `company`).
- **Attention** : le code société (`ONEFACT` dans la démo) n’est pas modifiable depuis l’écran ; la devise et le pied de page ont un impact direct sur les prochains documents et PDF.

### 7.2 Arrondi et nombre de décimales des montants

- Choisissez le **mode d’arrondi** et le **nombre de décimales** (0 à 4) dans la fiche société, puis enregistrez.
- Règles appliquées par `AmountService` :
  - chaque ligne de document calcule remise, HT, TVA, TTC et **P.U. TTC** (`PU HT × (1 − remise %) × (1 + TVA %)`) avec le mode et les décimales de la société ;
  - le prix unitaire saisi est stocké avec au moins 3 décimales (ou le nombre de décimales société s’il est supérieur) ;
  - les totaux du document, les règlements, les relances, les écrans, les rapports, les exports CSV, les PDF et les réponses API utilisent le même formatage ;
  - la **tolérance de solde** vaut `0,5 × 10^-décimales` : un solde inférieur ou égal est considéré comme soldé (statuts de facture, encours, API).
- Exemple (3 décimales, demi-pair) : un PU HT de 8,125 € avec 50 % de remise donne une remise de 4,062 €, un HT de 4,063 €, une TVA de 0,813 €, un TTC de 4,876 € et un P.U. TTC de 4,875 €.
- Les documents déjà enregistrés ne sont pas recalculés : leurs montants stockés restent inchangés ; le nouveau format s’applique aux nouveaux calculs, aux documents modifiés (brouillons), aux règlements et à l’affichage. Les PDF utilisent les paramètres actuels de la société.

### 7.3 Logo société

- Dans la fiche société, section **Logo**, téléversez une image **PNG ou JPG de 2 Mo maximum** (formats vérifiés par le contenu du fichier).
- Le fichier est stocké dans `public/uploads/logos/logo-{société}-{aléatoire}.{png|jpg}` et référencé dans `company.logo`. Lors d’un remplacement, l’ancien fichier est supprimé.
- Le logo apparaît sur les **documents de vente et d’achat** (fiche, formulaire, PDF) et sur les **rapports**. Le PDF l’intègre en base64 (data URI) pour rester autonome.
- **Supprimer le logo** retire la référence en base et supprime le fichier ; aucun logo n’est alors affiché.
- En cas de refus : vérifiez la taille (≤ 2 Mo), le format (PNG/JPG réel), les limites PHP `upload_max_filesize`/`post_max_size`, les droits d’écriture du dossier `public/uploads/logos/` et l’extension `gd` (voir `EXPLOITATION.md`).

### 7.4 Vérifications après modification

- Ouvrez un document existant et son PDF pour contrôler en-tête (logo), pied de page et colonne P.U. TTC.
- Créez un devis test pour vérifier devise, TVA par défaut, arrondi et nombre de décimales.
- Les documents déjà émis ne sont pas réécrits : l’en-tête du PDF utilise les paramètres actuels de la société.

---

## 8. Dépôts et magasins

Toujours dans **Paramètres société** (`/admin/parametres`), section **Dépôts**.

### 8.1 Créer ou modifier un dépôt

- **Nouveau dépôt** (`POST /admin/parametres/depots`) ou **Modifier** (`POST /admin/parametres/depots/{id}`).
- Champs :
  - **Code** : obligatoire, 2 à 30 caractères, **majuscules, chiffres, tirets** (`[A-Z0-9-_]`), converti en majuscules ; unique dans la société (ex. `DEP-PAR`, `MAG-LYO`).
  - **Nom** : obligatoire (ex. « Dépôt central Paris »).
  - **Ville** : facultative.
  - **Type** : `Dépôt` ou `Magasin`.
  - **Actif** : case à cocher.
- Un dépôt inactif n’est plus proposé par défaut sur les nouveaux documents, mais les stocks et l’historique restent consultables.

### 8.2 Activer / désactiver un dépôt

- Action **Désactiver / Activer** (`POST /admin/parametres/depots/{id}/basculer`).
- **Garde-fou** : impossible de désactiver le **dernier dépôt actif** de la société (activez/créez un autre dépôt d’abord).
- La suppression d’un dépôt n’est pas proposée depuis l’interface (préservation de l’historique des mouvements et documents).

### 8.3 Bonnes pratiques

- Définissez des codes courts et stables (ils apparaissent dans les mouvements et les filtres).
- Vérifiez la répartition des stocks après ajout d’un dépôt (`Stocks → État des stocks`).
- Les transferts inter-dépôts sont réalisés par les rôles habilités `stock.manage` (`admin`, `direction`, `stock`).

---

## 9. Promotions et règles de prix

Section **Promotions** de **Paramètres société** (`/admin/parametres`).

### 9.1 Principe

Le prix d’une ligne de vente est calculé par `PriceResolver` : prix catalogue (`sale_price`) diminué de la **meilleure remise** entre :

1. une **promotion active** ciblant l’article ou sa catégorie, dont la fenêtre de dates couvre le jour courant (bornes incluses ; date de début ou de fin vide = non bornée) ;
2. la **remise contractuelle** du client (`discount_percent` de la fiche tiers).

Le prix retenu est arrondi au centime et **figé** dans la ligne du document au moment de la saisie ; modifier une promotion ne réécrit pas les documents existants.

### 9.2 Créer / modifier une promotion

- **Nouvelle promotion** (`POST /admin/parametres/promotions`) ou **Modifier** (`POST /admin/parametres/promotions/{id}`).
- Champs :
  - **Nom** : obligatoire (ex. « Soldes hiver »).
  - **Remise (%)** : nombre > 0 et ≤ 100 (virgule acceptée).
  - **Cible** : **un article précis** (`product_id`) **ou** une **catégorie** entière (texte libre, doit correspondre à la catégorie des articles ; au moins l’un des deux est obligatoire).
  - **Date de début**, **Date de fin** : facultatives, format `AAAA-MM-JJ` ; la fin doit être postérieure ou égale au début.
  - **Active** : case à cocher (une promotion inactive n’est jamais appliquée).
- Les erreurs sont signalées par message flash ; aucune promotion invalide n’est enregistrée.

### 9.3 Activer / désactiver / supprimer

- **Basculer** (`POST /admin/parametres/promotions/{id}/basculer`) : active/désactive sans supprimer.
- **Supprimer** (`POST /admin/parametres/promotions/{id}/supprimer`) : suppression définitive de la règle (les documents existants ne changent pas) ; action journalisée (`delete` / `price_rule`).
- Toutes les opérations sont tracées dans l’audit (`create`, `update`, `delete` / `price_rule`).

### 9.4 Contrôles liés aux remises

- Lors de la saisie d’un document, une remise manuelle supérieure à **25 %** déclenche un avertissement (`discount`) ; une marge inférieure à **10 %** sur une ligne d’article stockable déclenche un avertissement (`margin`). Ces avertissements n’empêchent pas l’enregistrement mais alertent sur la rentabilité.
- Une remise supérieure à 100 % ou négative est impossible (bornée à la saisie de la ligne).

---

## 10. Journal d’audit

Menu **Administration → Journal d’audit** (`/admin/journal`), permission `admin.audit` (rôles `admin` et `direction`).

### 10.1 Contenu

Chaque entrée comporte : date/heure, utilisateur (ou « système » / inconnu), action, type d’entité et identifiant, résumé lisible, adresse IP, détails complémentaires (JSON).

Actions courantes : `login`, `login_failed`, `create`, `update`, `validate`, `convert`, `cancel`, `override`, `payment`, `reminder`, `stock`, `export`, `delete` (promotions). La validation d’une facture issue de BL génère aussi une entrée `transferred_from_deliveries` lorsque des acomptes BL lui sont transférés ; la facturation regroupée et l’imputation d’un avoir sur une facture sont tracées (`create` / `convert` sur les documents concernés, avec le détail des BL et avoirs).

### 10.2 Filtrage

- **Recherche** `q` : résumé, nom/e-mail de l’utilisateur, type d’entité.
- **Action** : liste des actions (connexion, création, modification, validation, transformation, annulation, dérogation, paiement, relance, stock, export, suppression…).
- **Type d’entité** : document, tiers, article, opportunité, activité, règlement, utilisateur, société, dépôt, règle de prix, stock, etc.
- **Utilisateur** : liste des utilisateurs de la société.
- **Du / Au** : plage de dates.
- Pagination (20 entrées par page).
- Le journal affiché est **limité à la société** de l’administrateur ; il n’est pas modifiable depuis l’interface.

### 10.3 Ce qu’il faut surveiller

- **Échecs de connexion répétés** (`login_failed`) : tentative de force brute ou mot de passe erroné.
- **Dérogations** (`override`) : vérifier le motif et l’identité de celui qui l’a accordée.
- **Annulations** (`cancel`) : s’assurer qu’elles sont justifiées et qu’il ne s’agit pas d’un contournement (notamment l’annulation d’un brouillon de facture regroupée, qui libère les BL et restaure les avoirs).
- **Règlements et acomptes** (`payment`) : vérifier les affectations aux bons de livraison (acomptes) et les transferts automatiques à la validation des factures.
- **Modifications sensibles** : paramètres société, dépôts, promotions, comptes, jetons, mots de passe.
- **Exports** (`export`) : traçabilité des PDF et CSV téléchargés.

### 10.4 Conservation et purge

Le journal n’est pas purgé automatiquement. La rétention (par exemple 24 mois) et la purge associée sont de la responsabilité de l’exploitation ; voir `EXPLOITATION.md` §6.2 (sauvegarder avant toute purge).

---

## 11. Bonnes pratiques de sécurité

### 11.1 À la mise en production (priorité absolue)

- [ ] **Remplacer tous les comptes de démonstration** : changer les mots de passe, régénérer les jetons API, désactiver les comptes non utilisés.
- [ ] Vérifier que les **jetons de démonstration** publiés dans le README renvoient 401.
- [ ] Créer un administrateur nominatif réel et limiter le nombre d’admins.
- [ ] Vérifier que l’application est servie en **HTTPS** et que `APP_DEBUG=0`.
- [ ] Renseigner les paramètres société réels (raison sociale, TVA, devise, arrondi et nombre de décimales, logo, pied de facture).
- [ ] Vérifier que `var/` n’est pas accessible par HTTP et que les droits fichiers sont conformes (`EXPLOITATION.md` §5.1).
- [ ] Mettre en place sauvegardes chiffrées + test de restauration (`EXPLOITATION.md` §7).

### 11.2 Gestion des comptes

- **Moindre privilège** : n’accordez `admin` qu’en cas de nécessité ; utilisez `direction` pour le pilotage/audit, `facturier` pour l’encaissement, etc.
- **Nominatif** : jamais de compte générique ou partagé (« commercial@ », « admin@ » de démo).
- **Départ d’un collaborateur** : désactiver le compte, régénérer son jeton, vérifier ses documents en cours et réattribuer son portefeuille (pour un commercial, les tiers/documents dont il est propriétaire doivent être réattribués à un autre commercial pour rester visibles et modifiables par quelqu’un d’autre).
- **Revue périodique** : liste des utilisateurs actifs, rôles, jetons, dernières connexions (`last_login_at`).

### 11.3 Mots de passe et sessions

- Un mot de passe fort et unique par utilisateur (au-delà du minimum de 8 caractères avec lettre + chiffre, privilégier une phrase de passe).
- Ne communiquez jamais un mot de passe par e-mail en clair ; remettez-le en main propre ou via un gestionnaire de mots de passe.
- Verrouillage automatique après 5 tentatives échouées par minute.
- Déconnexion systématique sur poste partagé.

### 11.4 Jetons API

- Traitez un jeton comme un mot de passe : stockage chiffré côté client, jamais dans le code ou un dépôt.
- Rotation régulière ; révocation immédiate en cas de doute.
- Surveillez les 429 (`rate_limited`) : un jeton partagé ou une boucle d’intégration peut saturer le quota.

### 11.5 Surveillance et réaction

- Consultez régulièrement le **journal d’audit** (échecs de connexion, dérogations, annulations, modifications de paramètres/jetons).
- En cas d’incident suspect (compte compromis, jeton fuité) :
  1. désactiver le compte ou régénérer le jeton ;
  2. changer les mots de passe concernés ;
  3. vérifier l’audit pour identifier les actions réalisées ;
  4. si nécessaire, restaurer une sauvegarde (`EXPLOITATION.md` §7) et informer la direction ;
  5. documenter l’incident.

---

## 12. Exploitation courante et maintenance

L’administration applicative ne couvre pas l’exploitation serveur ; les points ci-dessous relèvent de l’administrateur système (voir `EXPLOITATION.md`) :

| Opération | Où / comment |
|---|---|
| Sauvegarde base + secrets | Tâche planifiée `.backup` SQLite ou `pg_dump` (`EXPLOITATION.md` §7). |
| Mise à jour de l’application | Release + migration + cache (`EXPLOITATION.md` §8). |
| Retour arrière | Release précédente + restauration (`EXPLOITATION.md` §9). |
| Supervision | `/healthz`, logs `var/log/prod.log`, espace disque. |
| Purge audit / idempotence | SQL planifié (`EXPLOITATION.md` §6.2–6.3). |
| Rotation des logs | `logrotate` (`EXPLOITATION.md` §5.3). |

**Commandes utiles réservées à l’exploitation (jamais depuis l’interface Web) :**

```bash
# État du schéma et migrations (trois migrations : Version20261217011324 initiale, Version20261217023000 delta avoirs imputés, Version20261217030000 delta arrondi/décimales/logo)
php bin/console doctrine:schema:validate
php bin/console doctrine:migrations:status

# Vider le cache (après déploiement/config)
php bin/console cache:clear --env=prod

# En développement uniquement : réinitialiser la base de démonstration
php bin/console app:seed-demo --reset
```

> `app:seed-demo --reset` **supprime toutes les tables et toutes les données**. Interdit en production. Le jeu de démonstration recrée le schéma complet (colonnes `imputed_invoice_id`, `rounding_mode`, `amount_decimals` et `logo` incluses) puis charge 55 documents, 7 règlements, 1 avoir validé, 12 bons de livraison validés, la société `ONE FACT` (`half_up`, 2 décimales, logo `onefact-demo.png`) et le scénario **TechnoSolar Industries** (BL non facturés, avoir imputé, acompte sur BL). Sur une base existante, les migrations delta `Version20261217023000` (colonne `imputed_invoice_id`, index et backfill des avoirs) et `Version20261217030000` (colonnes `rounding_mode`, `amount_decimals`, `logo` avec valeurs par défaut) s’appliquent avec `doctrine:migrations:migrate`. Le fichier de logo `public/uploads/logos/onefact-demo.png` doit être présent (ou retéléversé depuis les paramètres) pour que le logo de démonstration s’affiche.

**Réinitialisation d’un mot de passe oublié** : par un autre administrateur via **Utilisateurs → Modifier** ; à défaut, l’exploitation peut utiliser une commande Symfony de hashage et une mise à jour encadrée en base (procédure technique, hors périmètre de ce guide).

---

## 13. Ce que l’administration ne permet pas (limites)

- **Supprimer un utilisateur** ou un tiers/article/document : pas de suppression depuis l’interface ; les comptes se désactivent, les documents s’annulent (selon les règles) ou s’immatriculent par avoir, les promotions se suppriment.
- **Supprimer une société** ou gérer plusieurs sociétés depuis l’interface : le modèle est multi-société, l’interface sert une société par instance (pas de sélecteur de société).
- **Réinitialiser un mot de passe en libre-service** (pas de « mot de passe oublié » par e-mail).
- **Annuler un règlement** ou modifier un règlement existant : pas d’annulation/remboursement dans cette version ; un règlement affecté à un BL est transféré automatiquement à la facture à sa validation.
- **Planifier une facturation périodique automatique** : la facturation regroupée (`/ventes/facturation`) est déclenchée manuellement par un utilisateur habilité ; aucun planificateur ne génère de factures.
- **Modifier le code société** ou les numéros de documents.
- **Créer un entrepôt/dépôt supprimé** : les dépôts se désactivent (dernier dépôt actif protégé), pas de suppression.
- **Envoyer des e-mails** (relances, factures) : les relances sont journalisées, pas expédiées.
- **Configurer les rôles/permissions** : la matrice est fixée dans le code (6 rôles prédéfinis) ; on ne crée pas de rôle personnalisé depuis l’interface.
- **Accéder aux journaux serveur** (`var/log`) ou lancer des sauvegardes depuis l’interface Web.
- **Gérer l’API** (créer des clients OAuth, révoquer un jeton autrement qu’en le régénérant, consulter les quotas) : la régénération remplace le jeton ; le quota est fixe (60/min).

Pour ces besoins, voir les évolutions recommandées dans `ARCHITECTURE.md` §15.3 et `EXPLOITATION.md` §13.

---

## 14. Aide-mémoire de l’administrateur

### 14.1 Checklist d’arrivée d’un utilisateur

- [ ] Créer le compte (nom, e-mail, rôle adapté, mot de passe initial robuste).
- [ ] Communiquer les identifiants par un canal sûr ; demander le changement de mot de passe.
- [ ] Pour un commercial : vérifier que le portefeuille (tiers dont il est propriétaire) lui est bien rattaché ; sinon réattribuer les tiers.
- [ ] Si besoin d’intégrations : récupérer son jeton API et le transmettre de façon sécurisée.

### 14.2 Checklist de départ d’un utilisateur

- [ ] Désactiver le compte (`Utilisateurs → Désactiver`).
- [ ] Régénérer son jeton API (invalidation immédiate).
- [ ] Réattribuer ses tiers/documents/opportunités à un autre commercial si nécessaire.
- [ ] Vérifier les documents en cours et les règlements.

### 14.3 Checklist de revue périodique (trimestrielle)

- [ ] Liste des utilisateurs actifs et rôles : principe du moindre privilège respecté.
- [ ] Nombre d’administrateurs actifs limité ; aucun compte de démonstration actif.
- [ ] Jetons API sensibles renouvelés ; aucun partage de jeton.
- [ ] Paramètres société (dont arrondi, décimales et logo), dépôts, promotions à jour.
- [ ] Journal d’audit : échecs de connexion, dérogations, annulations, exports anormaux.
- [ ] Sauvegardes récentes et test de restauration consigné.
- [ ] Certificat TLS et versions PHP/Symfony à jour.

### 14.4 En cas de problème

| Situation | Action |
|---|---|
| Un utilisateur ne peut plus se connecter | Vérifier compte actif, e-mail exact, réinitialiser le mot de passe depuis Utilisateurs → Modifier ; vérifier l’audit `login_failed`. |
| Impossible de désactiver/rétrograder un admin | C’est le dernier admin actif ou vous-même : créez/promouvez un autre admin actif d’abord. |
| Impossible de désactiver un dépôt | Dernier dépôt actif : activez/créez un autre dépôt. |
| Un commercial ne voit pas un client | Le client n’est pas dans son portefeuille (`owner` différent) : modifiez la fiche tiers pour lui attribuer le portefeuille. |
| Un jeton API renvoie 401 | Jeton régénéré/erroné ou compte désactivé : vérifiez le compte et régénérez le jeton. |
| 429 sur l’API | Quota 60/min atteint : patienter `Retry-After`, répartir les appels. |
| Erreur 500 / site indisponible | Contacter l’exploitation ; voir `EXPLOITATION.md` §11 (dépannage) et `/healthz`. |
