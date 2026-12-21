# ONE FACT — Guide utilisateur

Ce guide s'adresse à **tous les utilisateurs** de ONE FACT : commercial, achats, stock, facturation, direction et administration. Il décrit l'interface, les écrans, les boutons et les règles à connaître pour travailler au quotidien sur la plateforme. Il ne remplace pas le [Guide administrateur](GUIDE_ADMINISTRATEUR.md) (comptes, rôles, paramètres, audit) ni la documentation technique ([Architecture](ARCHITECTURE.md), [Exploitation](EXPLOITATION.md), [Recette](RECETTE.md), [OpenAPI](openapi.yaml)).

> **Principe général** : toutes les règles sensibles (permissions, réservations de stock, contrôles d'encours, reliquats, TVA, règlements) sont vérifiées **côté serveur**. L'interface masque ou désactive ce que votre rôle ne permet pas, mais la sécurité ne dépend pas du navigateur.

---

## Sommaire

- [1. Avant de commencer](#1-avant-de-commencer)
- [2. Se connecter, se déconnecter et s'orienter](#2-se-connecter-se-déconnecter-et-sorienter)
- [3. Le tableau de bord et les alertes](#3-le-tableau-de-bord-et-les-alertes)
- [4. Clients, prospects et fournisseurs (tiers)](#4-clients-prospects-et-fournisseurs-tiers)
- [5. Catalogue : articles et services](#5-catalogue--articles-et-services)
- [6. CRM : pipeline commercial et activités](#6-crm--pipeline-commercial-et-activités)
- [7. Le cycle de vente : devis, commande, livraison, facture, avoir](#7-le-cycle-de-vente--devis-commande-livraison-facture-avoir)
- [8. Achats : commandes fournisseurs et réceptions](#8-achats--commandes-fournisseurs-et-réceptions)
- [9. Stocks : niveaux, mouvements, transferts, ajustements](#9-stocks--niveaux-mouvements-transferts-ajustements)
- [10. Finance : règlements, échéances et relances](#10-finance--règlements-échéances-et-relances)
- [11. Rapports et exports CSV](#11-rapports-et-exports-csv)
- [12. Recherche globale et palette de commandes](#12-recherche-globale-et-palette-de-commandes)
- [13. API REST : utilisation côté utilisateur](#13-api-rest--utilisation-côté-utilisateur)
- [14. Parcours et permissions par rôle](#14-parcours-et-permissions-par-rôle)
- [15. Bonnes pratiques et pièges fréquents](#15-bonnes-pratiques-et-pièges-fréquents)
- [16. Ce que l'application ne permet pas (limites)](#16-ce-que-lapplication-ne-permet-pas-limites)
- [17. Aide-mémoire](#17-aide-mémoire)

---

## 1. Avant de commencer

### 1.1 Conventions de ce guide

| Terme | Signification dans ONE FACT |
|---|---|
| **Brouillon** | Document non validé, entièrement modifiable (en-tête et lignes pour un document racine). Aucun effet sur le stock ni sur les règlements. |
| **Pièce validée** | Document ayant franchi son étape de validation (commande confirmée, livraison validée, facture validée…). Il ne se modifie plus et ne se supprime jamais. |
| **Racine / enfant** | Un document **racine** est créé directement (devis, commande client, commande fournisseur). Un document **enfant** naît de la transformation d'un autre document (commande depuis un devis, livraison depuis une commande, facture depuis une livraison, avoir depuis une facture, réception depuis une commande fournisseur). |
| **Reliquat** | Quantité d'une ligne restant à transformer vers le document cible (ex. 2 unités commandées dont 1 déjà livrée ⇒ reliquat 1). |
| **Contrôle bloquant** | Alerte rouge qui empêche une validation. Certains contrôles bloquants sont **dérogeables** par l'administration ou la direction avec justification écrite. |
| **Permission** | Droit accordé par le rôle du compte (`sales.manage`, `finance.manage`…). La matrice complète figure au [§14](#14-parcours-et-permissions-par-rôle) et dans le [Guide administrateur](GUIDE_ADMINISTRATEUR.md). |

### 1.2 Le cycle couvert par ONE FACT

```
Prospect / Client ──► Opportunité (CRM) ──► Devis ──► Commande client ──► Bon de livraison ──► Facture ──► Règlement
                                                     (réservation stock)   (sortie de stock)    (avoir possible)
Fournisseur ──► Commande fournisseur ──► Bon de réception ──► Entrée en stock
```

Chaque étape est tracée : documents liés entre eux (chaîne documentaire), mouvements de stock, historique du document et journal d'audit.

### 1.3 Ce qu'il faut retenir dès le départ

- **Rien n'est jamais supprimé** : un document se **annule** (avec motif) tant que les règles l'autorisent, un compte se **désactive**, un tiers passe en statut **Bloqué** ou **Inactif**, un article est rendu **indisponible**. Les pièces validées restent consultables pour la traçabilité.
- **Les documents enfants ne se créent pas directement** : on passe toujours par le bouton de transformation du document source.
- **Un brouillon enfant garde ses lignes figées** : seules les lignes d'un document racine (et d'un nouveau document) sont modifiables. Sur un brouillon enfant, on peut encore ajuster l'en-tête (dates, dépôt, notes, référence, délai de règlement).
- **Une facture validée ne s'annule pas** : on émet un **avoir**.
- **Un bon de livraison validé, une facture validée, un avoir validé ou un bon de réception validé ne s'annulent jamais.**
- **Le stock est réservé à la confirmation d'une commande client** et sort physiquement à la validation du bon de livraison.
- **Facturation regroupée** : plusieurs bons de livraison validés d'un même client (et, au besoin, ses avoirs validés disponibles) peuvent être regroupés en **une seule facture brouillon** depuis `/ventes/facturation` (voir §7.12). Chaque BL n'est facturé qu'une fois.
- **Acomptes sur bon de livraison** : un règlement peut être affecté à une facture ouverte **ou à un bon de livraison validé non facturé**. Les sommes encaissées sur un BL sont automatiquement reportées sur la facture issue de ce BL à sa validation (voir §10.2).
- **Une relance est enregistrée pour mémoire** (historique de la facture + journal d'audit) : ONE FACT n'envoie aucun e-mail automatiquement.
- **Les montants** sont exprimés dans la devise de la société ; les prix et remises se saisissent HT, la TVA est un taux en pourcentage (0–100). Les séparateurs décimaux virgule et point sont acceptés à la saisie.

---

## 2. Se connecter, se déconnecter et s'orienter

### 2.1 Se connecter

1. Ouvrez l'adresse de l'application fournie par votre administrateur dans un navigateur récent (Chrome, Edge, Firefox, Safari).
2. Vous êtes redirigé vers **`/login`**.
3. Saisissez votre **adresse e-mail** et votre **mot de passe**.
4. Cochez éventuellement **« Se souvenir de moi »** pour rester connecté sur ce navigateur.
5. Validez : vous arrivez sur le **Tableau de bord**.

Bon à savoir :

- Après **5 tentatives échouées**, la connexion est temporairement limitée (environ une minute). Patientez avant de réessayer.
- Il n'existe **pas de réinitialisation de mot de passe en libre-service** : si vous avez oublié votre mot de passe, demandez à un administrateur de le réinitialiser (ou de régénérer votre accès).
- Un compte désactivé ne peut plus se connecter et ses jetons API sont refusés.

### 2.2 Comptes de démonstration

Sur l'environnement de démonstration, la page de connexion propose des boutons qui pré-remplissent le compte correspondant :

| Rôle | Adresse e-mail | Mot de passe | Usage principal |
|---|---|---|---|
| `admin` | `admin@onefact.app` | `Admin123!` | Administration complète de la plateforme |
| `direction` | `direction@onefact.app` | `Demo123!` | Pilotage, validations, dérogations, audit |
| `commercial` | `commercial@onefact.app` | `Demo123!` | Portefeuille commercial (tiers, CRM, ventes) |
| `achat` | `achat@onefact.app` | `Demo123!` | Fournisseurs, catalogue, achats, réceptions |
| `stock` | `stock@onefact.app` | `Demo123!` | Stocks, livraisons, réceptions |
| `facturier` | `facturier@onefact.app` | `Demo123!` | Facturation, règlements, relances, exports |

> Ces comptes sont destinés à la démonstration et à la recette. En production, l'administrateur crée des comptes nominatifs et chacun change son mot de passe.

### 2.3 Se déconnecter

Utilisez le menu utilisateur en haut à droite → **« Se déconnecter »**, ou l'icône dédiée dans le bas de la barre latérale. Pour un poste partagé, fermez ensuite le navigateur.

### 2.4 L'écran type

Toutes les pages partagent la même structure :

- **Barre latérale sombre (gauche)** : navigation principale, filtrée automatiquement selon vos permissions.
- **Barre supérieure** : recherche globale, bouton `Ctrl K`, menu **« Créer »**, cloche d'alertes, menu utilisateur.
- **Zone de contenu** : titre de la page, actions principales en haut à droite, filtres, indicateurs (KPI), tableaux ou formulaires, boutons d'action sur chaque ligne.

#### Barre latérale

| Entrée | Sous-entrée | Contenu | Permission d'affichage |
|---|---|---|---|
| Tableau de bord | — | Vue d'ensemble et raccourcis | `dashboard.view` |
| Clients & prospects | — | Liste et fiches des tiers | `thirdparty.view` |
| Catalogue | — | Articles et services | `product.view` |
| CRM | Pipeline commercial | Opportunités en kanban ou liste | `crm.view` |
| CRM | Activités & tâches | Appels, rendez-vous, e-mails, tâches | `crm.view` |
| Ventes | Devis, Commandes clients, Bons de livraison, Factures, Avoirs, Facturation regroupée | Listes filtrées par type de document ; regroupement des BL validés en une facture brouillon | `sales.view` (listes) ; `sales.validate` (Facturation regroupée) |
| Achats | Commandes fournisseurs, Réceptions | Listes filtrées par type de document | `purchase.view` |
| Stocks | État des stocks, Mouvements | Niveaux par article/dépôt et historique | `stock.view` |
| Finance | Règlements, Échéances & relances | Encaissements et recouvrement | `finance.view` |
| Rapports & états | — | Analyse par période et exports CSV | `report.view` |
| Administration | Utilisateurs & rôles, Paramètres société, Journal d'audit | Gestion des comptes et du paramétrage | `admin.users`, `admin.settings`, `admin.audit` |

#### Barre supérieure

| Élément | Action |
|---|---|
| Champ de recherche | Ouvre la recherche globale sur `/recherche` avec le terme saisi (≥ 2 caractères). |
| Bouton `Ctrl K` | Ouvre la **palette de commandes** (voir §12.2). Raccourci clavier : `Ctrl+K` (ou `Cmd+K` sur Mac). |
| Menu **« Créer »** | Création rapide : Devis, Commande client (`sales.manage`) ; Commande fournisseur (`purchase.manage`) ; Client, Prospect, Fournisseur (`thirdparty.manage`) ; Opportunité, Activité (`crm.manage`) ; Règlement client (`finance.manage`). Les entrées non autorisées ne sont pas affichées. |
| Cloche | Ouvre le panneau des alertes (voir §3.3). Une pastille rouge affiche le nombre total d'alertes. |
| Menu utilisateur | **Mon profil & API** (`/admin/profil`), **Paramètres société** (`admin.settings`), **Journal d'audit** (`admin.audit`), **État du service** (`/healthz`, nouvel onglet), **Se déconnecter**. |

### 2.5 Votre profil et votre mot de passe

Depuis **Mon profil & API** (`/admin/profil`), vous pouvez :

- modifier vos **informations personnelles** (nom, e-mail, couleur d'avatar) ;
- **changer votre mot de passe** : le mot de passe actuel est demandé ; le nouveau doit contenir **au moins 8 caractères, dont une lettre et un chiffre** ;
- consulter votre **jeton API**, le copier ou le **régénérer** (voir §13) ;
- consulter la liste de **vos permissions effectives** et un exemple de commande de test de l'API.

> La régénération d'un jeton invalide immédiatement l'ancien. Toute intégration qui l'utilisait cesse de fonctionner jusqu'à mise à jour.

### 2.6 Portée des données (périmètre commercial)

Le rôle **`commercial`** travaille sur **son propre portefeuille** :

- il ne voit que les tiers dont il est le **responsable** ;
- il ne voit que les documents dont il est **responsable ou créateur**, ou dont le tiers est dans son portefeuille ; les documents qu'il crée lui sont automatiquement attribués ;
- il ne voit que les **opportunités** dont il est responsable et, dans les listes, les **activités** dont il est responsable ;
- les alertes, la recherche globale et l'API appliquent le même filtrage.

Les autres rôles voient l'ensemble des données de la société. Pour un commercial, un nouvel enregistrement (tiers, document, opportunité, activité) lui est automatiquement affecté.

---

## 3. Le tableau de bord et les alertes

### 3.1 Indicateurs et graphiques

Le tableau de bord (`/`) synthétise l'activité de la société (ou de votre portefeuille pour un commercial). Les cartes affichées s'adaptent à vos permissions.

| Indicateur | Ce qu'il mesure |
|---|---|
| **CA du mois** | Factures validées (TTC) moins avoirs validés sur le mois en cours, et évolution par rapport au mois précédent. |
| **Encours à recouvrer** | Solde restant dû sur les factures ouvertes ; signale les échéances dépassées. |
| **Commandes en cours** | Commandes clients aux statuts **Confirmé** ou **Partiellement livré**. |
| **Transformation des devis** | Part des devis émis (envoyés, acceptés, convertis, refusés) qui sont **acceptés ou convertis**. |
| **Valeur du stock** | Valorisation du stock au coût d'achat standard. |
| **Alertes de stock** | Articles stockables dont le disponible (tous dépôts) est inférieur ou égal au seuil minimum (au plus 5 affichés sur la carte ; l'état des stocks donne le détail complet). |
| **Panier moyen facturé** | Carte dont le libellé est « Panier moyen facturé » : la valeur affichée est le **chiffre d'affaires net du mois** (factures validées moins avoirs validés), comme l'indique son sous-titre « Chiffre d'affaires net du mois (avoirs déduits) ». |
| **Devis émis** | Nombre de devis émis (envoyés, acceptés, convertis ou refusés), avec le nombre d'acceptés/convertis. |

Deux graphiques (Chart.js) sont affichés : **« Ventes et achats – 6 derniers mois »** et **« Pipeline commercial »** (si vous avez accès au CRM).

### 3.2 Listes et raccourcis

Le tableau de bord regroupe également :

- **Documents récents** (avec accès direct aux listes Devis et Factures) ;
- **Factures échues à relancer** (si vous avez accès à la finance) avec échéance, retard et solde dû, et un bouton **« Voir les échéances »** ;
- **Tâches à venir** (activités CRM non terminées) et bouton **« Planifier une activité »** ;
- **Répartition du pipeline** par étape (si `crm.view`) ;
- **Stock à réapprovisionner** (si `stock.view`) avec lien vers l'état des stocks filtré sur les articles en alerte (bouton **« Tout voir »**).

Raccourcis en haut de page, selon vos permissions : **« Nouveau devis »**, **« Nouvelle commande »**, **« Nouvelle commande fournisseur »** ; dans le bandeau d'accueil : **« Créer un devis »**, **« Ouvrir le pipeline »**, **« Voir les rapports »**.

### 3.3 La cloche d'alertes

La cloche en haut à droite regroupe jusqu'à **5 éléments par famille** ; le compteur rouge indique le **nombre total** d'alertes en cours (au-delà de 99 : `99+`). Cliquer sur une alerte ouvre l'élément concerné.

| Groupe | Contenu | Cible au clic | Visibilité |
|---|---|---|---|
| **Factures échues** | Factures ouvertes (`validated` ou `partially_paid`) dont l'échéance est dépassée, avec ancienneté du retard et solde | Fiche de la facture | Tous les rôles ayant accès à la finance ; pour le commercial : uniquement les factures dont il est responsable |
| **Alertes de stock** | Articles stockables actifs dont le disponible tous dépôts est ≤ seuil minimum | Fiche de l'article | Tous les rôles **sauf** `commercial` |
| **Actions en retard** | Activités non terminées dont l'échéance est dépassée | Formulaire de l'activité | Direction, administration et commercial (pour ses propres activités) ; masqué pour `achat`, `stock` et `facturier` |

Si aucune alerte n'existe, le panneau affiche « Aucune alerte en cours. ».

---

## 4. Clients, prospects et fournisseurs (tiers)

### 4.1 La liste des tiers (`/tiers`)

- **Onglets** avec compteurs : **Tous les tiers**, **Clients**, **Prospects**, **Fournisseurs**.
- **Recherche** (`q`) sur la raison sociale, le code, l'e-mail, la ville, le contact.
- **Filtre Statut** : Tous les statuts, Actif, Prospect, Bloqué, Inactif.
- Colonnes : Tiers, Type / statut, Coordonnées, Responsable, CA / achats, Encours, Actions (ouvrir la fiche, etc.).
- Bouton **« Nouveau tiers »** (si `thirdparty.manage`) avec menu **Client**, **Prospect**, **Fournisseur**.
- Pour un commercial, la liste est limitée à son portefeuille.

### 4.2 La fiche d'un tiers (`/tiers/{id}`)

L'en-tête affiche le nom, le code, le type et le statut. Si le tiers est **Bloqué**, un bandeau prévient que les nouvelles commandes nécessiteront une dérogation de la direction.

**Indicateurs affichés :**

| Indicateur | Lecture |
|---|---|
| Achats cumulés | Commandes fournisseurs confirmées ou reçues. |
| Délai de règlement | Conditions négociées (en jours). |
| Documents | Nombre de commandes et réceptions (pour les fournisseurs). |
| Référence | Code interne du tiers. |
| CA TTC cumulé | Factures validées, avoirs déduits. |
| Encours client | Solde dû sur les factures ouvertes (et éventuelles échéances dépassées). |
| Plafond d'encours | Limite de crédit accordée (« Pas de plafond défini » si 0). |
| Activité commerciale | Nombre de devis et de commandes, devis en cours. |

**Actions disponibles selon le type et vos permissions :** **Modifier**, **Nouveau devis** (client/prospect, `sales.manage`), **Nouvelle commande fournisseur** (fournisseur, `purchase.manage`), **Opportunité** et **Activité** (`crm.manage`), **Règlement** (client, `finance.manage`).

**Onglets :**

| Onglet | Contenu |
|---|---|
| **Aperçu** | Coordonnées, conditions commerciales, notes, etc. |
| **Documents** | Tous les documents commerciaux rattachés au tiers. |
| **Factures & règlements** | Factures, avoirs, règlements et boutons **« Encaisser »**. |
| **CRM** | Opportunités et activités liées (clients/prospects avec `crm.view`). |
| **Notes** | Notes internes. |

La visibilité de certains onglets dépend de vos permissions (`sales.view`, `purchase.view`, `crm.view`, `finance.view`).

### 4.3 Créer un tiers

Depuis **« Nouveau tiers »** (liste des tiers), le menu **« Créer »** ou la palette `Ctrl+K` :

- **Client** : compte client actif (statut initial **Actif**).
- **Prospect** : piste commerciale (statut initial **Prospect**).
- **Fournisseur** : partenaire d'approvisionnement (statut initial **Actif**).

Le formulaire est organisé en trois blocs :

| Bloc | Champs |
|---|---|
| **Identité** | Raison sociale* (obligatoire), Forme juridique, Type de tiers*, Statut*, N° TVA / identifiant fiscal, Catégorie, Segment, Source d'acquisition, Responsable du compte. |
| **Contact & coordonnées** | Contact principal, E-mail, Téléphone, Adresse, Code postal, Ville, Pays. |
| **Conditions commerciales** | Délai de règlement (0–365 jours), Remise contractuelle (0–100 %), Plafond d'encours (≥ 0), Notes internes. |

Règles :

- Pour un commercial, le **responsable** est automatiquement le commercial lui-même.
- Le code du tiers est généré automatiquement par l'application.
- Le type choisi conditionne l'usage du tiers : un **fournisseur** ne peut pas être choisi sur un devis ou une commande client ; un **client** ou un **prospect** ne peut pas être choisi sur une commande fournisseur.

### 4.4 Modifier un tiers

- Le **type** d'un tiers ne peut plus être modifié dès que des **documents** lui sont rattachés (le message « Le type ne peut pas être modifié car des documents sont déjà rattachés à ce tiers. » s'affiche).
- Le **statut** se modifie librement : Actif, Prospect, Bloqué, Inactif.
- Un tiers ne se supprime pas : utilisez le statut **Inactif** (ou **Bloqué** en cas de litige).

### 4.5 Impact des statuts et des conditions commerciales

| Élément | Effet concret |
|---|---|
| **Statut Bloqué ou Inactif** | La fiche affiche un bandeau d'alerte. Les documents de vente portent un **contrôle bloquant** `third_party_blocked` (« Une dérogation de la direction est requise »). La confirmation d'une commande est impossible sans justification d'un compte habilité (`admin` ou `direction`). |
| **Plafond d'encours** | Lors de la confirmation d'une commande, l'encours client (solde des factures ouvertes + montant de la commande) est comparé au plafond. En cas de dépassement : contrôle bloquant `credit_limit`, dérogeable par `admin` ou `direction` avec justification. Un plafond à 0 signifie « pas de plafond ». |
| **Délai de règlement** | Utilisé par défaut pour calculer l'échéance des factures issues des livraisons, et pré-rempli sur les documents. |
| **Remise contractuelle** | Entre en concurrence avec les promotions en cours pour déterminer le meilleur prix proposé lors de la sélection d'un article sur un document (voir §7.4). |

---

## 5. Catalogue : articles et services

### 5.1 La liste des articles (`/produits`)

- **Indicateurs** : Articles au catalogue, Alertes de stock, Valeur du stock, Résultats affichés (selon les filtres).
- **Filtres** : recherche `q` (désignation, SKU, code-barres, catégorie), catégorie, type (Tous les types, Article stockable, Service / prestation), seuil d'alerte (**Tous les articles** / **Stock bas uniquement**).
- Bouton **« Nouvel article »** si `product.manage`.
- Le tableau affiche notamment le stock disponible par article, ainsi que le **prix de vente HT** et le **prix TTC** (calculé : PU HT × (1 + TVA %), arrondi selon les paramètres de la société).

### 5.2 La fiche article (`/produits/{id}`)

- Synthèse : prix de vente **HT** et **prix de vente TTC** (PU HT × (1 + TVA %), arrondi selon les paramètres de la société), stock disponible, seuil d'alerte, etc.
- **Stock par dépôt** : quantités par dépôt.
- **Derniers mouvements de stock** avec lien **« Tous les mouvements »** (pré-filtré sur le SKU).
- **Tarification résolue** : prix calculé selon le tiers et les règles en vigueur.
- **Promotions applicables** : promotions actives pour l'article ou sa catégorie.
- **Informations** : caractéristiques, fournisseur principal (information de référence), etc.

### 5.3 Créer ou modifier un article

Formulaire accessible via **« Nouvel article »** ou **« Modifier »** (`product.manage`).

| Champ | Règle |
|---|---|
| **Code article (SKU)** | Obligatoire, unique dans la société, caractères autorisés : lettres, chiffres, tiret, point, underscore (`A-Z a-z 0-9 - _ .`). |
| **Désignation** | Obligatoire. |
| **Type** | Obligatoire : **Article stockable** ou **Service / prestation**. Un service n'a pas de stock. |
| **Catégorie** | Libre (liste de suggestions). Sert aussi aux promotions par catégorie. |
| **Unité** | Obligatoire (ex. `u`, `h`, `kg`, `lot`). |
| **Code-barres / EAN** | Optionnel. |
| **Fournisseur principal** | Liste des fournisseurs de la société. **Information de référence uniquement** : ce champ n'est pas relié aux commandes fournisseurs ni aux réceptions. |
| **Disponibilité** | Interrupteur : un article désactivé n'est plus proposé à la sélection sur les nouveaux documents. |
| **Description** | Optionnel. |
| **Coût d'achat HT** | Obligatoire, ≥ 0. Sert de **coût standard** pour la valorisation du stock et le calcul de marge. |
| **Prix de vente HT** | Obligatoire, ≥ 0. |
| **TVA (%)** | Obligatoire, entre 0 et 100. |
| **Prix de vente TTC** | **Calculé automatiquement** (non saisi) : prix de vente HT × (1 + TVA %), affiché avec le mode d'arrondi et le nombre de décimales paramétrés par la société (défaut : 2 décimales, arrondi au plus proche). |
| **Stock minimum d'alerte** | ≥ 0. Une alerte est levée dès que le disponible (tous dépôts) est inférieur ou égal à ce seuil. Sans effet sur les services. |

> **Valorisation** : ONE FACT valorise le stock au **coût d'achat standard** (champ « Coût d'achat HT » de l'article). Il n'y a pas de calcul FIFO ni de coût moyen pondéré.

---

## 6. CRM : pipeline commercial et activités

### 6.1 Pipeline commercial (`/crm/opportunites`)

Permissions : `crm.view` pour consulter, `crm.manage` pour créer, modifier, déplacer une opportunité ou basculer une activité.

**Indicateurs :**

| Indicateur | Définition |
|---|---|
| **Pipeline ouvert** | Somme des montants des opportunités qui ne sont ni gagnées ni perdues. |
| **Montant pondéré** | Somme des montants × probabilité des opportunités ouvertes. |
| **Affaires gagnées** | Somme des montants des opportunités à l'étape « Gagné ». |
| **Taux de réussite** | Part des affaires gagnées parmi les affaires closes (gagnées + perdues). |

**Deux vues** : **Kanban** (par défaut, une colonne par étape avec total) et **Liste** (tableau trié). Un bouton permet de passer de l'une à l'autre. La recherche filtre sur l'objet de l'opportunité ou le nom du client.

**Déplacement dans le Kanban** : faites glisser une carte d'une colonne à une autre (si `crm.manage`). L'étape et la probabilité sont mises à jour immédiatement ; le déplacement est journalisé dans l'audit. Déplacer une carte vers une autre étape que « Perdu » efface le motif de perte éventuel.

### 6.2 Les étapes du pipeline

| Étape (clé) | Libellé | Probabilité par défaut |
|---|---|---|
| `new` | Nouveau | 10 % |
| `qualified` | Qualifié | 25 % |
| `needs_analysis` | Analyse du besoin | 40 % |
| `proposal_preparing` | Offre en préparation | 55 % |
| `proposal_sent` | Offre transmise | 70 % |
| `negotiation` | Négociation | 85 % |
| `won` | Gagné | 100 % |
| `lost` | Perdu | 0 % |

Le formulaire d'opportunité impose un **motif de perte** lorsque l'étape est **Perdu**. Le déplacement par glisser-déposer ne saisit pas le motif : ouvrez ensuite la fiche pour le renseigner.

### 6.3 Créer ou modifier une opportunité

Champs du formulaire :

- **Objet de l'opportunité*** (obligatoire)
- **Client / prospect** (tiers associé, optionnel)
- **Montant estimé HT*** (≥ 0)
- **Étape du pipeline*** (probabilité par défaut appliquée)
- **Probabilité personnalisée (%)** (0–100)
- **Source** : Non renseignée, Prospection directe, Site web, Recommandation, Salon / Événement, Appel entrant, Réseau social
- **Date de clôture prévisionnelle**
- **Prochaine action** et **Date de la prochaine action**
- **Motif de perte** (obligatoire si l'étape est « Perdu »)
- **Notes**
- **Commercial en charge** (pour un commercial, le responsable est automatiquement lui-même)

### 6.4 Fiche d'une opportunité (`/crm/opportunites/{id}`)

Actions en haut de fiche : **« Planifier une activité »**, **« Modifier »** (si `crm.manage`), **« Créer un devis »** (si `sales.manage`). La fiche présente les activités liées, les notes, l'avancement dans le pipeline et les détails (montant, probabilité, montant pondéré, dates, source, responsable).

### 6.5 Activités et tâches (`/crm/activites`)

- **Onglets** avec compteurs : **À faire**, **En retard**, **Terminées**, **Toutes**.
- **Recherche** sur l'objet ou les notes.
- **Case à cocher** sur chaque ligne pour marquer l'activité **terminée** (ou la **rouvrir**) ; l'action est immédiate (si `crm.manage`). Le bouton crayon ouvre le formulaire de modification.
- Un commercial ne voit que les activités dont il est responsable.

**Formulaire d'activité :**

| Champ | Règle |
|---|---|
| **Type*** | Appel, Rendez-vous, E-mail, Tâche. |
| **Échéance** | Date et heure ; sert au calcul des activités « En retard ». |
| **Objet*** | Obligatoire. |
| **Notes** | Points à aborder, compte-rendu. |
| **Rattachement** | Client / prospect et/ou Opportunité (optionnels). |
| **Activité terminée** | Interrupteur (statut fait / à faire). |
| **Responsable** | Automatiquement l'utilisateur pour un commercial. |

---

## 7. Le cycle de vente : devis, commande, livraison, facture, avoir

### 7.1 Vue d'ensemble

| Type | Liste | Création directe | Devient par transformation | Transformable en |
|---|---|---|---|---|
| **Devis** (`quote`) | `/ventes/devis` | Oui (`/documents/nouveau/quote`) | — | Commande client (si Accepté, avec reliquats) |
| **Commande client** (`order`) | `/ventes/commandes` | Oui (`/documents/nouveau/order`) | Devis | Bon de livraison (si Confirmée ou Partiellement livrée) |
| **Bon de livraison** (`delivery`) | `/ventes/livraisons` | Non | Commande client | Facture (si Validé) |
| **Facture** (`invoice`) | `/ventes/factures` | Non | Bon de livraison validé | Avoir (si Validée, Partiellement payée ou Payée) |
| **Avoir** (`credit_note`) | `/ventes/avoirs` | Non | Facture | — |

> Un bon de livraison, une facture ou un avoir ne peuvent **pas** être créés directement : utilisez toujours le bouton de transformation du document source, qui garantit la cohérence des quantités et des reliquats.

### 7.2 Statuts et libellés

| Statut | Libellé affiché | Documents concernés |
|---|---|---|
| `draft` | Brouillon | Tous |
| `sent` | Envoyé | Devis |
| `accepted` | Accepté | Devis |
| `refused` | Refusé | Devis |
| `converted` | Converti | Devis |
| `confirmed` | Confirmé | Commande client, commande fournisseur |
| `partially_delivered` | Partiellement livré | Commande client |
| `delivered` | Livré | Commande client |
| `validated` | Validé | Bon de livraison, facture, avoir, bon de réception |
| `partially_received` | Partiellement reçu | Commande fournisseur |
| `received` | Reçu | Commande fournisseur |
| `partially_paid` | Partiellement payée | Facture |
| `paid` | Payée | Facture |
| `cancelled` | Annulé | Tous (selon règles §7.10) |
| `expired` | Expiré | (libellé disponible dans le référentiel) |

La numérotation est automatique, par société, type et année : `DEV-AAAA-NNNN` (devis), `CMD-…` (commande client), `BL-…` (bon de livraison), `FAC-…` (facture), `AV-…` (avoir), `BCF-…` (commande fournisseur), `BR-…` (bon de réception), `REC-…` (règlement), `TRF-…` (transfert de stock), `OPP-…` (opportunité).

### 7.3 Les listes de documents (`/ventes/…`, `/achats/…`)

Chaque liste (Devis, Commandes clients, Bons de livraison, Factures, Avoirs, Commandes fournisseurs, Bons de réception) propose :

- des **cartes KPI** adaptées au type (montant total hors annulés, brouillons, encours à recouvrer, échéances dépassées, en-cours à traiter, taux de traitement, validés/acceptés, annulés…) ;
- des **onglets de statut** avec compteurs (Tous, puis les statuts pertinents pour le type) ;
- des **filtres** : recherche `q` (numéro, référence, client, notes), tiers, période Du/Au, tri (**Plus récents**, **Plus anciens**, **Montant décroissant**, **Montant croissant**) ;
- un bouton **« Réinitialiser »** pour effacer les filtres ;
- pour les commandes fournisseurs et les réceptions : bouton **« Nouvelle commande fournisseur »** (si `purchase.manage`) ;
- pour les devis, commandes clients (et commandes fournisseurs) : bouton **« Nouveau … »** selon la permission ;
- des actions par ligne pour ouvrir la fiche ou le PDF.

### 7.4 Créer un brouillon (`/documents/nouveau/{quote|order|purchase_order}`)

Seuls les **devis**, **commandes clients** et **commandes fournisseurs** peuvent être créés directement. Le document est enregistré en **brouillon** : il reste modifiable et n'a **aucun effet sur le stock** tant qu'il n'est pas validé.

#### En-tête

| Champ | Remarques |
|---|---|
| **Client / prospect** (ou **Fournisseur** pour une commande fournisseur) | Obligatoire. La liste est filtrée par type de tiers. |
| **Date du document** | Obligatoire (par défaut aujourd'hui). |
| **Date d'échéance** | Optionnelle. |
| **Livraison prévue** / **Réception prévue** | Optionnelle (une nouvelle commande client est pré-remplie à J+7). |
| **Dépôt d'expédition** (ventes) / **Dépôt de destination** (achats) | Détermine le dépôt impacté par la réservation et la sortie/entrée de stock. Un dépôt actif est proposé par défaut. |
| **Délai de règlement (jours)** | 0–365. |
| **Responsable** | Automatique pour un commercial. |
| **Référence externe** | Ex. numéro de bon de commande client. |
| **Notes** | Conditions particulières, précisions de livraison. |

Un encart rappelle : « Le stock est réservé à la confirmation et sort à la validation de la livraison. »

Lorsque vous créez un document depuis la fiche d'un tiers (bouton **« Nouveau devis »** ou **« Nouvelle commande fournisseur »**), le tiers et son délai de règlement sont pré-remplis.

#### Lignes du document

- Sélection d'un **article** dans la liste (ou **« Article libre »** pour une désignation sans article au catalogue).
- À la sélection d'un article, l'application propose la **désignation**, l'**unité**, le **prix unitaire HT**, la **remise** et la **TVA** ; les champs restent ajustables ligne par ligne.
- Champs par ligne : **Désignation**, **Quantité** (> 0), **Unité**, **Prix unitaire HT** (≥ 0), **P.U. TTC** (calculé et affiché automatiquement : `PU HT × (1 − remise %) × (1 + TVA %)`), **Remise (%)** (0–100), **TVA (%)** (0–100), **Total** calculé.
- Bouton pour **ajouter une ligne** et icône corbeille pour **supprimer une ligne**.
- Les totaux (sous-total HT, remises, TVA, total TTC) sont recalculés côté navigateur puis contrôlés côté serveur ; tous les montants sont arrondis selon le **mode d'arrondi** et le **nombre de décimales** définis par l'administrateur dans les paramètres de la société (défaut : 2 décimales, arrondi au plus proche).
- Un indicateur de stock disponible peut s'afficher sous la désignation pour les articles stockables.

#### Panneau « Étapes suivantes »

Il rappelle le parcours selon le type :

- **Devis** : Brouillon → Envoi au client (puis acceptation ou refus) → Transformation en commande (partielle ou totale) → Livraison & facturation.
- **Commande client** : Brouillon → Confirmation (contrôles encours & stock, réservation) → Bons de livraison (partiels ou complets) → Facturation depuis les livraisons validées.
- **Commande fournisseur** : Brouillon → Confirmation (engagement fournisseur) → Bons de réception (entrée en stock à la validation).

#### Panneau « Tarification »

Il explique la règle de prix : le prix appliqué à la sélection d'un article est **le meilleur entre la remise contractuelle du client et les promotions en cours**. Vous pouvez ensuite ajuster manuellement le prix, la remise et la TVA ligne par ligne. Les remises supérieures à 25 % et les marges inférieures à 10 % déclenchent de simples avertissements (voir §7.7).

#### Enregistrement

Le bouton **« Créer le brouillon »** enregistre le document et vous redirige vers sa fiche. Les erreurs de saisie sont affichées champ par champ.

### 7.5 Modifier un brouillon (`/documents/{id}/modifier`)

- L'action **« Modifier »** n'est proposée que sur un document au statut **Brouillon** et si vous avez la permission de gestion du type (`sales.manage` pour les devis et commandes clients, `purchase.manage` pour les commandes fournisseurs).
- **Document racine** (créé directement, sans parent) : l'en-tête **et toutes les lignes** sont modifiables tant que le document reste un brouillon.
- **Document enfant** (issu d'une transformation) : les **lignes et quantités sont figées** (elles proviennent du document source) ; vous pouvez seulement ajuster **l'en-tête** (dates, dépôt, notes, référence, délai de règlement…). Un message le précise sur la page.
- Dès qu'un document quitte l'état de brouillon (envoyé, accepté, confirmé, validé…), il n'est plus modifiable.

### 7.6 La fiche document (`/documents/{id}`)

La fiche est le poste de pilotage du document. Elle comprend :

1. **Actions en haut de page** : **PDF** (ouverture dans un nouvel onglet), **Télécharger** (PDF en pièce jointe), **Modifier** (brouillon), et le bouton de **transformation** quand elle est possible (« Transformer en commande », « Créer un bon de livraison », « Facturer », « Créer un avoir », « Réceptionner »).
2. **Alertes de contrôles** : la liste des contrôles en cours (voir §7.7), avec pour les contrôles dérogeables soit le champ **« Justification de la dérogation »**, soit la mention que seule la direction ou l'administration peut l'accorder.
3. **En-tête** : numéro, type, statut, tiers, coordonnées émetteur/client, dates, conditions, référence, dépôt, responsable ; le **logo de la société** est affiché dans l'en-tête lorsqu'il est défini.
4. **Lignes** : quantités, **P.U. HT**, **P.U. TTC** (prix unitaire HT après remise, TVA incluse : `PU HT × (1 − remise %) × (1 + TVA %)`), remises, TVA, totaux HT et TTC ; pour les documents source, la progression des **reliquats** (quantité initiale, déjà transformée, restante). Tous les montants sont affichés avec le mode d'arrondi et le nombre de décimales de la société.
5. **Chaîne documentaire** : document parent et documents enfants (cliquables).
6. **Règlements affectés** : pour une facture, la liste des règlements affectés avec lien vers les règlements ; pour un bon de livraison validé, les **acomptes encaissés** sur le BL et le **reste à encaisser**.
7. **Historique** : journal des événements du document (création, modifications, validations, transformations, relances, etc.).
8. **Actions** : les boutons de workflow disponibles selon le type, le statut et vos permissions (voir §7.8). Un message indique « Aucune action supplémentaire n'est disponible pour votre rôle sur ce document. » le cas échéant.
9. **Cycle de vie** : suivi du statut et des dates clés.
10. **Règlement** (facture) : total TTC, encaissé, avoirs imputés, **solde restant dû** ; badge **Soldée** ou **Ouverte** ; pour une facture ouverte, nombre de relances enregistrées et date de la dernière (ou « Aucune relance enregistrée pour cette facture »). Pour une facture issue d'une **facturation regroupée**, la fiche présente aussi les **Bons de livraison facturés** (numéros et montants) et les **Avoirs imputés** ; pour un avoir, elle indique la facture sur laquelle il est imputé (« Imputé sur »).
11. **Prochaine étape** : reliquats restant à transformer et bouton d'accès à la transformation.

### 7.7 Les contrôles automatiques (`ControlService`)

Les contrôles sont calculés sur les pièces de **vente non annulées** et affichés sur la fiche. Ils sont de deux niveaux : **avertissement** (jaune) ou **contrôle bloquant** (rouge).

| Code | Niveau | Déclenchement | Dérogeable |
|---|---|---|---|
| `third_party_blocked` | Danger | Le tiers est **Bloqué** ou **Inactif**. | **Oui** (dérogation `admin`/`direction` avec justification) |
| `credit_limit` | Danger | Commande client : encours du client (factures ouvertes) + montant de la commande brouillon > **plafond d'encours** du tiers (si plafond > 0). | **Oui** (dérogation `admin`/`direction` avec justification) |
| `stock` | Danger pour un **bon de livraison** brouillon ; Avertissement pour une **commande** brouillon | Stock disponible du dépôt (réservations libérées par la livraison prises en compte) inférieur à la quantité demandée sur les lignes d'articles stockables. | **Non** |
| `discount` | Avertissement | Brouillon de vente (hors bon de livraison) comportant une remise supérieure à 25 %. | Non (informatif) |
| `margin` | Avertissement | Brouillon de vente (hors bon de livraison) comportant une ligne d'article stockable dont la marge nette est inférieure à 10 %. | Non (informatif) |

**Effet concret sur la confirmation d'une commande :**

- S'il existe un contrôle bloquant **dérogeable**, la confirmation exige une **justification de dérogation** saisie et un utilisateur habilité (`admin` ou `direction`). Pour les autres rôles, le bouton « Confirmer la commande » est **désactivé** et un message invite à demander une dérogation à la direction.
- La dérogation est tracée dans le journal d'audit (entrée `override` avec les alertes concernées et le motif).
- Si le stock disponible ne couvre pas toute la commande, la réservation est plafonnée au disponible et un **avertissement** est retourné ; le contrôle `stock` d'une commande n'est pas bloquant mais la validation d'un bon de livraison sans stock suffisant est, elle, bloquée.

### 7.8 Actions de workflow

Toutes les actions de fiche sont des formulaires `POST` protégés par jeton CSRF. Les actions demandant une confirmation affichent une boîte de dialogue.

| Action (bouton) | Code | Document / statut | Permission | Effet |
|---|---|---|---|---|
| **Marquer comme envoyé** | `send_quote` | Devis brouillon | `sales.manage` | Statut **Envoyé**. |
| **Le client accepte le devis** | `accept_quote` | Devis brouillon ou envoyé | `sales.manage` ou `sales.validate` | Statut **Accepté** ; la transformation en commande devient possible. |
| **Marquer comme refusé** | `refuse_quote` | Devis envoyé ou accepté | `sales.manage` | Statut **Refusé**. |
| **Confirmer la commande** | `confirm_order` | Commande client brouillon | `sales.validate` | Contrôles (encours, tiers, stock) ; **réservation du stock** sur le dépôt ; statut **Confirmé**. Dérogation possible pour `admin`/`direction` si contrôle dérogeable. |
| **Confirmer la commande** | `confirm_purchase` | Commande fournisseur brouillon | `purchase.validate` | Statut **Confirmé** ; la réception devient possible. |
| **Valider la livraison** | `validate_delivery` | Bon de livraison brouillon | `stock.manage` | Contrôle de stock bloquant ; **sortie physique du stock** (mouvements `delivery`), libération de la réservation du document source ; statut **Validé** ; recalcul du statut de la commande (`partially_delivered` / `delivered`). Irréversible. |
| **Valider la facture** | `validate_invoice` | Facture brouillon | `sales.validate` | Statut **Validé** ; la facture devient encaissable et transformable en avoir. Les **acomptes encaissés sur les BL sources** sont automatiquement transférés sur la facture (dans la limite de son solde, l'excédent restant sur le BL). Irréversible (plus de modification ni d'annulation). |
| **Valider l'avoir** | `validate_credit_note` | Avoir brouillon | `sales.validate` | Statut **Validé** ; l'avoir vient en déduction du solde de la **facture sur laquelle il est imputé** (facture d'origine ou facture regroupée). Case **« Remise en stock »** cochée par défaut (`restock=1`) : les articles stockables rentrent en stock (mouvement `return`). Irréversible. |
| **Valider la réception** | `validate_receipt` | Bon de réception brouillon | `stock.manage` ou `purchase.validate` | **Entrée en stock** au coût d'achat de la ligne (mouvements `receipt`) ; statut **Validé** ; recalcul du statut de la commande fournisseur (`partially_received` / `received`). Irréversible. |
| **Enregistrer une relance** | (formulaire dédié) | Facture `validated` ou `partially_paid` | `finance.manage` | Enregistre une relance dans l'historique de la facture et le journal d'audit (`reminder`). **Aucun e-mail n'est envoyé.** |
| **Encaisser un règlement** | (lien vers le formulaire) | Facture ouverte ou BL validé non facturé | `finance.manage` | Ouvre le formulaire de règlement pré-rempli avec la facture ou le bon de livraison (voir §10.2). Sur un BL, l'action est proposée sous le libellé **« Encaisser un acompte »**. |
| **Annuler le document** | `cancel` | Voir §7.10 | `sales.cancel` (ventes) ; `purchase.manage` ou `sales.cancel` (achats) | Statut **Annulé** avec motif obligatoire ; les réservations d'une commande confirmée sont libérées. L'annulation d'un brouillon de facture regroupée libère ses BL et restaure les avoirs imputés. |

> Le PDF est généré à la demande (`/documents/{id}/pdf`, `?download=1` pour le téléchargement) et son export est journalisé dans l'audit (`export`).

### 7.9 Transformer un document (`/documents/{id}/transformer`)

La transformation crée un **nouveau document brouillon** (enfant) à partir des **reliquats** du document source. Un même document source peut ainsi être transformé **plusieurs fois partiellement** sans jamais livrer ou facturer deux fois la même quantité.

#### Conditions d'accès

| Transformation | Document source requis | Statut(s) source autorisé(s) | Permission |
|---|---|---|---|
| Devis → **Commande client** (`Transformer en commande`) | Devis | `accepted` (Accepté) | `sales.manage` |
| Commande client → **Bon de livraison** (`Créer un bon de livraison`) | Commande client | `confirmed`, `partially_delivered` | `sales.manage` |
| Bon de livraison → **Facture** (`Facturer`) | Bon de livraison | `validated` | `sales.validate` |
| Bon de livraison(s) → **Facture regroupée** (écran `/ventes/facturation`) | Plusieurs BL d'un même client | `validated` | `sales.validate` |
| Facture → **Avoir** (`Créer un avoir`) | Facture | `validated`, `partially_paid`, `paid` | `sales.validate` |
| Commande fournisseur → **Bon de réception** (`Réceptionner`) | Commande fournisseur | `confirmed`, `partially_received` | `purchase.manage` ou `stock.manage` |

Le bouton n'apparaît que si le statut est correct **et** s'il reste au moins un reliquat à transformer. Sinon, un message explique la condition manquante (ex. « Le devis doit être accepté avant d'être transformé en commande. »).

#### Écran de transformation

- **Reliquats du document source** : un tableau liste chaque ligne avec la quantité restante.
- **Mode de sélection** :
  - **« Quantités au choix »** : vous saisissez, ligne par ligne, la quantité à transformer (par défaut le reliquat).
  - **« Tous les reliquats »** : toutes les quantités restantes sont reprises.
- **Règles de quantité** : une quantité ne peut pas dépasser le reliquat ; une ligne laissée **vide** ou à **0** est exclue de la transformation ; au moins une ligne doit être retenue. En cas de dépassement, un message d'erreur indique la ligne concernée et le reliquat.
- **Dates complémentaires** (uniquement pour la transformation d'un devis en commande) : **Livraison prévue** et **Date d'échéance**.
- Le bouton **« Créer le brouillon {type} »** génère l'enfant avec :
  - son **propre numéro** ;
  - le statut **Brouillon** ;
  - le même tiers, le même dépôt, le même responsable et les mêmes conditions de prix/TVA que la ligne source ;
  - une **référence** égale au numéro du document source ;
  - pour une facture, une échéance calculée à partir du délai de règlement (par défaut 30 jours si absent).
- Un panneau **« Transformations déjà réalisées »** et une section **« Règles de transformation »** figurent sur la page.

**Mise à jour de la source :**

- un devis dont **toutes** les quantités ont été transformées passe automatiquement au statut **Converti** ;
- la fiche source affiche les reliquats restants et la chaîne documentaire (enfants créés) ;
- le statut d'une commande passe à **Partiellement livré** / **Livré** (ou **Partiellement reçu** / **Reçu** pour un achat) lorsque les documents enfants sont **validés** ;
- une facture dont le solde est intégralement réglé passe **Payée** (ou **Partiellement payée** en cas de règlement partiel).

**Exemple de transformation partielle :**

1. Un devis accepté comporte une ligne de 2 unités. Vous transformez **1** unité en commande : le devis reste **Accepté** (reliquat 1) et la commande brouillon contient 1 unité.
2. Vous confirmez la commande, créez un bon de livraison pour 1 unité, le validez : la commande passe **Livré** (pour sa quantité), et la ligne du devis affiche encore un reliquat de 1.
3. Vous pouvez transformer à nouveau le devis pour le reliquat restant : le devis passe alors **Converti**.

### 7.10 Annuler un document

L'annulation s'effectue depuis le panneau **« Actions »** de la fiche, avec un **motif obligatoire** (« Motif d'annulation »). Le document n'est pas supprimé : il passe au statut **Annulé** et reste consultable pour la traçabilité.

**Documents annulables :**

- tout **brouillon** ;
- un **devis** aux statuts `sent`, `accepted` ou `refused` ;
- une **commande client** au statut `confirmed`, **à condition qu'elle n'ait aucun document enfant actif**.

**Documents jamais annulables :**

- un **bon de livraison validé** (« Un bon de livraison validé ne peut pas être annulé. ») ;
- une **facture validée** (« Une facture validée ne peut pas être annulée : créez un avoir. ») ;
- un **avoir validé** ;
- un **bon de réception validé** ;
- tout document aux statuts `converted`, `partially_delivered`, `delivered`, `partially_received`, `received`, `partially_paid`, `paid` ou déjà `cancelled`.

**Cas d'un brouillon de facture issu d'une facturation regroupée (§7.12) :** son annulation (motif obligatoire) libère les bons de livraison regroupés — ils redeviennent visibles dans la facturation regroupée et encaissables — et **restaure les avoirs imputés** sur leur facture d'origine (le solde de celle-ci est recalculé). L'opération est journalisée (`cancel`).

**Règle des enfants actifs :** une pièce qui possède des documents enfants actifs ne peut pas être annulée (« Annulez d'abord les documents liés actifs avant d'annuler cette pièce. »). Annulez d'abord les enfants non validés.

**Permissions :** `sales.cancel` pour les documents de vente ; `purchase.manage` ou `sales.cancel` pour les documents d'achat. L'annulation est journalisée (`cancel`).

**Effet sur le stock :** l'annulation d'une **commande client confirmée** libère les **réservations** de stock qu'elle avait posées.

### 7.11 Générer et télécharger le PDF

- Bouton **« PDF »** : ouvre le PDF dans un nouvel onglet (affichage en ligne).
- Bouton **« Télécharger »** : télécharge le fichier `<numéro>.pdf`.
- Le PDF reprend l'en-tête émetteur/client avec le **logo de la société**, les dates, les lignes (colonnes **P.U. HT** et **P.U. TTC**), les totaux, les conditions et, pour une facture, le suivi de règlement. Pour une facture issue d'une **facturation regroupée**, il mentionne aussi les **bons de livraison regroupés** et les **avoirs imputés**.
- **Mise en page compacte** : le tableau des lignes est dimensionné pour occuper toute la page (hauteur de lignes et polices adaptatives) et regrouper un maximum de lignes par page, afin de réduire le nombre de pages. Les montants sont formatés selon le mode d'arrondi et le nombre de décimales de la société.
- **Logo** : s'il est défini dans les paramètres société (PNG/JPG ≤ 2 Mo), il est intégré au PDF ; sinon l'en-tête reste sans logo.
- Chaque génération est tracée dans le journal d'audit (`export`).

### 7.12 Facturation regroupée : plusieurs BL en une facture (`/ventes/facturation`)

L'écran **Ventes → Facturation regroupée** permet de facturer **plusieurs bons de livraison validés d'un même client en une seule facture brouillon**, en intégrant au passage ses avoirs validés disponibles.

```text
BL-… validé ─┐
BL-… validé ─┼─► une facture brouillon par client (regroupée) ─► Validée ─► Encaissée
Avoir validé ┘   (lignes des BL + avoirs imputés sur la nouvelle facture)
```

**Qui y a accès ?** Permission `sales.validate` : rôles `admin`, `direction`, `commercial` et `facturier`. Un `commercial` ne voit que les BL et avoirs de ses clients.

**Filtres de l'écran :**

| Filtre | Effet |
|---|---|
| **Client** | « Tous les clients » ou un client précis. Laisser « Tous les clients » n'engendre aucune erreur. |
| **Du / Au** | Période sur la **date d'émission des bons de livraison** (bornes incluses ; inversées automatiquement si besoin ; par défaut du 1er jour du mois précédent à aujourd'hui). |
| **Réinitialiser** | Revenir aux filtres par défaut. |

**Listes proposées :**

- **Bons de livraison facturables** : BL au statut *Validé* ayant encore un **reliquat à facturer** (quantités déjà facturées sur des factures non annulées — brouillons inclus — déduites). Chaque BL affiche le client, la date, le **total TTC à facturer** (reliquats) et le **reste à encaisser** (acomptes déjà versés déduits). Les BL déjà inclus dans une facture (même brouillon) ou entièrement facturés ne sont **plus proposés** : pas de double facturation.
- **Avoirs validés disponibles** : avoirs *Validés* du client qui ne sont pas déjà imputés sur une autre facture (y compris sur une facture regroupée en brouillon). L'avoir imputé sur sa facture d'origine reste disponible tant qu'il n'a pas été réutilisé ailleurs.

**Comment facturer :**

1. Cochez un ou plusieurs **bons de livraison** (éventuellement plusieurs clients : une facture sera générée **par client**) et, si vous le souhaitez, les **avoirs** à imputer.
2. Le bandeau de sélection affiche le nombre de BL cochés, le total TTC retenu, l'avoir déduit et le **net à facturer**.
3. Cliquez sur **« Générer la facture »** : l'application crée pour chaque client une **facture brouillon unique** regroupant les lignes des BL sélectionnés (quantités = reliquats restant à facturer).
   - Les **avoirs cochés** sont imputés sur la nouvelle facture (`imputed_invoice`) ; le solde de leur facture d'origine est recalculé (l'avoir n'y compte plus).
   - La fiche de la facture brouillon indique les **Bons de livraison facturés**, les **Avoirs imputés** et le solde.
   - Les BL et avoirs concernés disparaissent des listes de l'écran de facturation.
4. La facture brouillon reste modifiable pour son **en-tête** (dates, dépôt, notes, référence, délai de règlement) comme tout brouillon enfant. Vous pouvez :
   - La **valider** (`validate_invoice`) : les **acomptes encaissés sur les BL sources** sont automatiquement transférés sur la facture (le solde de la facture est diminué d'autant, l'excédent éventuel reste sur le BL), l'avoir imputé s'y applique, et le statut devient *Validée*, *Partiellement payée* ou *Payée* selon les règlements/avoirs.
   - L'**annuler** avec un motif : les BL redeviennent facturables et encaissables, les avoirs sont restaurés sur leur facture d'origine.
5. Une fois la facture validée, elle se consulte, s'imprime en PDF et s'encaisse comme toute facture (§10).

> **À retenir** : un BL ne peut jamais être facturé deux fois (il disparaît des listes dès qu'une facture non annulée le contient) ; si vous annulez le brouillon, il redevient disponible. Pour une facture portant sur un seul BL, le bouton **« Facturer »** de la fiche du BL reste disponible (transformation unitaire, §7.9).

---

## 8. Achats : commandes fournisseurs et réceptions

Le circuit d'achat est symétrique du circuit de vente :

```
Commande fournisseur (brouillon) ──► Confirmée ──► Bon de réception (brouillon) ──► Validé ──► Entrée en stock
```

### 8.1 Créer et confirmer une commande fournisseur

1. **Créer** : menu **« Créer » → « Commande fournisseur »**, liste **« Nouvelle commande fournisseur »** ou `/documents/nouveau/purchase_order`. Permission : `purchase.manage`.
2. **Renseigner** : fournisseur obligatoire (tiers de type Fournisseur), date, réception prévue, **dépôt de destination**, délai de règlement, référence, notes, lignes (articles ou articles libres).
3. **Enregistrer le brouillon** : modifiable tant qu'il reste brouillon (en-tête et lignes).
4. **Confirmer** : bouton **« Confirmer la commande »** sur la fiche (permission `purchase.validate`) → statut **Confirmé**.

### 8.2 Réceptionner

1. Sur une commande fournisseur **Confirmée** ou **Partiellement reçue**, cliquez sur **« Réceptionner »** (`purchase.manage` ou `stock.manage`).
2. Choisissez les quantités reçues (mode **Quantités au choix** ou **Tous les reliquats**) ; une ligne vide ou à 0 est exclue ; la quantité ne peut pas dépasser le reliquat.
3. Le **bon de réception** est créé en **Brouillon** avec son numéro (`BR-AAAA-NNNN`).
4. Vérifiez/ajustez l'en-tête si nécessaire (le dépôt est obligatoire pour valider).
5. Cliquez sur **« Valider la réception »** (permission `stock.manage` ou `purchase.validate`). Le stock **entre** dans le dépôt au **coût d'achat standard** de l'article (mouvements `receipt`). La commande fournisseur passe **Partiellement reçue** ou **Reçue** selon les reliquats.

### 8.3 Annuler

- Annulation possible selon les mêmes règles que pour les ventes : brouillons, ou documents non validés sans enfant actif ; permission `purchase.manage` ou `sales.cancel`.
- Un bon de réception **validé** ne s'annule jamais (l'entrée en stock est définitive).
- Les commandes fournisseurs confirmées ne sont pas annulables dans l'état actuel des règles (seuls les brouillons le sont) ; vérifiez le motif affiché le cas échéant.

### 8.4 Qui fait quoi dans les achats

| Rôle | Droits achat |
|---|---|
| `admin` | Tous. |
| `direction` | Consulter les achats (`purchase.view`), valider les réceptions via `stock.manage` (pas de `purchase.manage` ni `purchase.validate`). |
| `achat` | Gérer les fournisseurs, le catalogue, créer/modifier/confirmer les commandes fournisseurs, créer et valider les réceptions (`purchase.view`, `purchase.manage`, `purchase.validate`), consulter le stock et les rapports. |
| `stock` | Consulter les achats, créer des réceptions (`stock.manage`) et les valider, gérer le stock. |
| `commercial` / `facturier` | Aucun accès aux achats. |

---

## 9. Stocks : niveaux, mouvements, transferts, ajustements

Permissions : `stock.view` pour consulter, `stock.manage` pour transférer, ajuster, valider les livraisons et les réceptions.

### 9.1 État des stocks (`/stocks`)

**Indicateurs :**

| Indicateur | Définition |
|---|---|
| **Valeur du stock (coût d'achat)** | Σ quantité physique × coût d'achat standard. |
| **Valeur de revente potentielle** | Σ quantité physique × prix de vente HT. |
| **Quantités réservées** | Quantités réservées sur commandes confirmées non encore livrées. |
| **Alertes de stock bas** | Nombre d'articles dont le disponible (tous dépôts) est ≤ seuil minimum. |

**Filtres :** recherche `q` (article, SKU, catégorie, code-barres), dépôt, catégorie, filtre **seuil d'alerte** (afficher uniquement le stock bas).

**Tableau :** les niveaux sont présentés par article et par dépôt (ou pour le dépôt sélectionné), avec le total, les quantités **physique**, **réservé**, **disponible**, le **seuil minimum** et la **valeur d'achat**. Actions par ligne : **Fiche article** (toujours) ; **Transférer** et **Ajuster le stock** (si `stock.manage`).

Boutons en haut de page (si `stock.manage`) : **« Transfert »** et **« Ajustement d'inventaire »** ; bouton **« Mouvements »**.

> Les mouvements de stock ne sont **jamais créés à la main** : ils proviennent exclusivement des validations de documents (livraisons, réceptions, retours sur avoir), des transferts et des ajustements d'inventaire.

### 9.2 Comprendre physique, réservé, disponible

| Notion | Définition |
|---|---|
| **Physique** | Quantité réellement présente dans le dépôt. |
| **Réservé** | Quantité bloquée pour des commandes clients **confirmées** non encore livrées. La réservation est posée à la confirmation de la commande, plafonnée au disponible (un avertissement signale une réservation partielle). |
| **Disponible** | `Physique − Réservé`. C'est la quantité utilisable pour de nouvelles réservations ou livraisons. |

Mouvements de stock (libellés) :

| Type | Libellé | Origine |
|---|---|---|
| `initial` | Stock initial | Données d'ouverture / import. |
| `receipt` | Réception fournisseur | Validation d'un bon de réception (entrée). |
| `delivery` | Livraison client | Validation d'un bon de livraison (sortie). |
| `return` | Retour client | Validation d'un avoir avec **Remise en stock** cochée (entrée). |
| `transfer_out` / `transfer_in` | Transfert sortant / entrant | Transfert entre dépôts. |
| `adjustment` | Ajustement d'inventaire | Ajustement après comptage (entrée ou sortie selon l'écart). |
| `scrap` | Casse / perte | Libellé du référentiel. |

### 9.3 Mouvements de stock (`/stocks/mouvements`)

- **Indicateurs** : Entrées cumulées, Sorties cumulées, Mouvement net, nombre de Mouvements.
- **Filtres** : recherche `q` (article, SKU, référence, motif), type, dépôt, période Du/Au.
- **Colonnes** : Date, Type, Article, Dépôt, Référence & motif, Utilisateur, Quantité (signée).

### 9.4 Transférer du stock (`/stocks/transfert`)

Permission : `stock.manage`.

1. **Article***, **Dépôt source***, **Dépôt de destination*** (différent du dépôt source et actif), **Quantité à transférer*** (> 0 et ≤ disponible du dépôt source), **Motif / commentaire** (optionnel).
2. Le panneau latéral affiche le stock disponible de l'article et un rappel **« Bon à savoir »**.
3. **« Enregistrer le transfert »** génère un numéro `TRF-AAAA-NNNN` et **deux mouvements** : `transfer_out` (sortie du dépôt source) et `transfer_in` (entrée dans le dépôt de destination).
4. Si un seul dépôt actif existe, un message invite à en créer un second dans les paramètres.

### 9.5 Ajuster l'inventaire (`/stocks/ajustement`)

Permission : `stock.manage`.

1. **Article***, **Dépôt***, **Quantité comptée***, **Motif de l'ajustement*** (obligatoire).
2. L'application compare la quantité comptée au **stock physique** et affiche l'écart.
3. **« Enregistrer l'ajustement »** crée un mouvement `adjustment` si un écart existe ; si aucun écart n'existe, un message l'indique et aucun mouvement n'est créé.
4. Les quantités **réservées ne sont pas modifiées** par l'ajustement ; l'opération est tracée dans le journal d'audit.

---

## 10. Finance : règlements, échéances et relances

Le rôle `commercial` n'a pas accès à la finance. Les rôles `admin` et `facturier` gèrent les règlements (`finance.view`, `finance.manage`) ; `direction` consulte (`finance.view` uniquement) ; `commercial` n'a rien.

### 10.1 Liste des règlements (`/finance/reglements`)

- **Indicateurs** : Total encaissé (filtre), Encaissements du mois, Modes utilisés, Règlements affichés.
- **Filtres** : recherche `q` (numéro, référence, client, notes), mode de règlement, période Du/Au, bouton **« Réinitialiser »**.
- **Répartition par mode** (panneau graphique).
- **Colonnes** : Numéro, Date, Client, Mode, Référence, Montant, Affecté, Non affecté, nombre de documents affectés (factures et BL).
- Boutons : **« Nouveau règlement »** (`finance.manage`), **« Échéances & relances »** ; par ligne : voir le règlement, **« Nouveau règlement pour ce client »**.

### 10.2 Enregistrer un règlement client (`/finance/reglements/nouveau`)

Permission : `finance.manage` (`admin` ou `facturier`).

| Champ | Règle |
|---|---|
| **Client*** | Uniquement un tiers de type **client** (`customer`). |
| **Montant reçu*** | > 0, dans la devise de la société. |
| **Date du règlement*** | Par défaut la date du jour. |
| **Mode de règlement*** | Virement, Chèque, Espèces, Carte bancaire, Prélèvement, Traite / LCR. |
| **Référence** | Optionnelle (n° de virement, chèque, transaction…). |
| **Notes internes** | Optionnel (commentaire, rapprochement bancaire). |
| **Affectation aux documents** | Deux listes : les **factures ouvertes** du client (statut `validated` ou `partially_paid`) avec leur solde restant dû, et les **bons de livraison validés non facturés** du client avec leur **reste à encaisser** (reste à facturer TTC moins les acomptes déjà affectés au BL). Un champ de montant est proposé pour chaque ligne. |

**Règles d'affectation :**

- Un **double-clic** sur une ligne reporte automatiquement le **solde** de la facture (ou le **reste à encaisser** du BL) dans le champ d'affectation.
- Le montant affecté à une **facture** ne peut pas dépasser son **solde** ; le montant affecté à un **BL** ne peut pas dépasser son **reste à encaisser**.
- Le **total affecté** ne peut pas dépasser le **montant du règlement**.
- Il est possible de laisser tout ou partie du montant **non affecté** (trop-perçu ou acompte) : il apparaît dans la colonne « Non affecté » et est conservé comme **acompte du client**.
- Les statuts des factures réglées sont recalculés dans la même transaction : **Partiellement payée** puis **Payée** lorsque le solde est nul.
- **Acompte sur bon de livraison** : un règlement affecté à un BL validé non facturé reste affecté à ce BL. Lorsque la facture issue de ce BL (ou de la facturation regroupée qui l'inclut) est **validée**, les acomptes sont **automatiquement transférés sur la facture** dans la limite de son solde ; un excédent éventuel reste sur le BL. Le règlement et la fiche du BL reflètent ce transfert.

Le panneau latéral affiche les **règles d'encaissement**, le **client sélectionné** et le bouton **« Enregistrer le règlement »**. Un règlement ne se modifie ni ne s'annule pas depuis l'interface : vérifiez la saisie avant d'enregistrer.

### 10.3 Fiche d'un règlement (`/finance/reglements/{id}`)

Actions : retour à la liste, nouveau règlement pour le même client, fiche client, échéances. La fiche présente le règlement, ses **documents affectés** (factures et/ou bons de livraison, avec leur type et le numéro), ses notes, son **journal** et ses détails. Vous pouvez y accéder aussi depuis la fiche d'une facture (panneau « Règlements affectés ») ou d'un BL (panneau « Acomptes encaissés »).

### 10.4 Échéances & relances (`/finance/echeances`)

- **Indicateurs** : Encours total à recouvrer, Montant échu, Factures échues, Taux de retard.
- **Balance âgée de l'encours** : répartition **Non échues**, **1 à 30 jours**, **31 à 60 jours**, **61 à 90 jours**, **Plus de 90 jours**.
- **Tranches filtrables** : **Toutes**, Non échues, 1 à 30 jours, 31 à 60 jours, 61 à 90 jours, Plus de 90 jours, **Échues** (`overdue`), avec compteurs.
- **Recherche** : numéro de facture, client, code client.
- **Actions par ligne** : voir la facture (**œil**), **« Encaisser »** (ouvre le formulaire de règlement pré-rempli avec la facture, si `finance.manage`), **« Enregistrer une relance »** (icône cloche, si `finance.manage` et facture ouverte).

**Relances :**

- Une relance est **enregistrée** dans l'historique de la facture et dans le journal d'audit (`reminder`) ; la date de la dernière relance et leur nombre s'affichent sur la fiche de la facture.
- **Aucun e-mail ni courrier n'est envoyé automatiquement** par ONE FACT : la relance est une trace de votre action (appel, e-mail envoyé depuis votre messagerie, courrier…).

### 10.5 Ce que la finance ne permet pas

- Pas de **modification ni d'annulation** d'un règlement enregistré.
- Pas de **relance automatique par e-mail**.
- Pas d'accès pour le rôle `commercial`.

---

## 11. Rapports et exports CSV

Permission : `report.view` pour consulter, `report.export` pour exporter (`admin`, `direction`, `facturier`).

Le **logo de la société** (s'il est défini) est affiché dans l'en-tête de la page des rapports ; les montants y sont formatés selon le mode d'arrondi et le nombre de décimales de la société.

### 11.1 Période d'analyse (`/rapports`)

- **Du / Au** : dates `AAAA-MM-JJ`, bornes incluses. La **période par défaut** va du **1er jour du mois situé 5 mois en arrière** jusqu'à **aujourd'hui** (exemple : le 17 décembre 2026, du 1er juillet 2026 au 17 décembre 2026).
- Les champs de date ne dépassent pas la date du jour. Si la date « Du » est postérieure à la date « Au », les deux bornes sont automatiquement permutées.
- La période est limitée à **3 ans** : une borne « Du » plus ancienne que « Au − 3 ans » est ramenée à cette limite.
- Boutons **« Actualiser »** et **« Période par défaut »** (ce dernier rétablit les dates par défaut).

### 11.2 Indicateurs et graphique

| Indicateur | Contenu |
|---|---|
| **CA HT** | Total HT des factures de la période, net des avoirs. Nombre de factures et d'avoirs. |
| **CA TTC** | Total TTC, avec la **TVA collectée**. |
| **Marge brute HT** | CA HT − coût d'achat standard des articles facturés, et **taux de marge**. |
| **Panier moyen TTC** | CA TTC ÷ nombre de factures. |
| **Achats fournisseurs** | Achats de la période. |
| **Encaissements** | Règlements de la période. |
| **Encours clients** | Solde restant dû à date. |
| **Valeur du stock** | Valeur au coût d'achat et marge potentielle. |

Un graphique d'évolution présente **ventes, achats et marge** sur la période.

### 11.3 Sections détaillées

- **Top clients** (classement par CA)
- **Top articles** (quantités, CA, marge)
- **Performance commerciale** (par commercial : devis, conversion, commandes, CA)
- **Achats de la période**
- **Balance âgée**
- **Stocks & alertes**
- **Factures et avoirs de la période**

### 11.4 Exports CSV

Menu **« Exporter en CSV »** (si `report.export`). Chaque export reprend la période sélectionnée et est journalisé dans l'audit (`export`).

| Export | Contenu |
|---|---|
| **Synthèse des ventes** | Indicateurs, évolution mensuelle et documents. |
| **Classement clients** | CA TTC, factures, avoirs et encours. |
| **Ventes par article** | Quantités, CA HT, marge et taux. |
| **État des stocks** | Physique, réservé, disponible et valeur. |
| **Balance âgée** | Factures ouvertes, soldes et retards. |
| **Performance commerciale** | Devis, conversion, commandes et CA. |

**Format des fichiers** : CSV encodé **UTF-8 avec BOM**, séparateur point-virgule (`;`), directement exploitable dans Excel (paramètres régionaux français).

---

## 12. Recherche globale et palette de commandes

### 12.1 La recherche globale (`/recherche`)

- Accessible par la barre supérieure ou par l'URL `/recherche`.
- Saisissez **au moins 2 caractères** (nom, code, e-mail, référence, numéro de document…).
- Les résultats sont regroupés par famille : **Tiers**, **Articles & services**, **Documents**, **Opportunités** ; des onglets permettent de filtrer (**Tout**, **Tiers**, **Articles**, **Documents**, **Opportunités**) avec des compteurs.
- Jusqu'à **25 résultats par famille** ; chaque ligne comporte un bouton pour ouvrir la fiche.
- La recherche respecte **vos permissions** et, pour un commercial, **son portefeuille**.

### 12.2 La palette de commandes (`Ctrl+K`)

- S'ouvre avec `Ctrl+K` (ou `Cmd+K`), le bouton `Ctrl K` de la barre supérieure, ou se ferme avec `Échap`.
- Le champ « Rechercher ou taper une commande. » filtre **instantanément** :
  - les **commandes de navigation** (Tableau de bord, Clients & prospects, Catalogue, Pipeline, Ventes, Achats, Stocks, Finance, Rapports, Administration…) ;
  - les **actions rapides** (Nouveau devis, Nouvelle commande client, Nouvelle commande fournisseur, Nouveau client, Nouveau prospect, Nouvelle opportunité, Nouveau règlement client, Transfert entre dépôts, Ajustement d'inventaire) ;
  - à partir de **2 caractères**, les résultats de la **recherche rapide distante** (`/api/quick-search`, jusqu'à **5 résultats par famille** : Tiers, Catalogue, Documents, CRM/opportunités).
- Seuls les éléments autorisés par vos permissions apparaissent.
- Navigation clavier : **flèches haut/bas** pour sélectionner, **Entrée** pour ouvrir, **Échap** pour fermer.

---

## 13. API REST : utilisation côté utilisateur

L'API versionnée `/api/v1` permet d'automatiser des lectures (catalogue, tiers, documents, stock, règlements) et la **création de règlements**. La référence complète des schémas et des codes de réponse est dans [docs/openapi.yaml](openapi.yaml).

### 13.1 Obtenir et utiliser un jeton

1. Ouvrez **Mon profil & API** (`/admin/profil`).
2. Onglet **Jeton API** : copiez le jeton affiché (format `of_live_…`).
3. Envoyez-le dans l'en-tête HTTP : `Authorization: Bearer <votre_jeton>`.
4. Le jeton hérite de **vos permissions** et de votre périmètre (un commercial ne voit que son portefeuille).
5. **Régénérer** le jeton invalide immédiatement l'ancien. En cas de fuite, régénérez-le sans délai.

Exemples fournis sur la page de profil :

```bash
# Vérifier son identité et ses permissions
curl -H "Authorization: Bearer VOTRE_JETON" \
     -H "Accept: application/json" \
     https://votre-domaine/api/v1/me

# Enregistrer un règlement (idempotent)
curl -X POST -H "Authorization: Bearer VOTRE_JETON" \
     -H "Content-Type: application/json" \
     -H "Idempotency-Key: regl-2026-001" \
     -d '{"third_party_id": 1, "amount": 1200, "method": "virement", "date": "2026-12-17"}' \
     https://votre-domaine/api/v1/payments
```

### 13.2 Points d'entrée

| Méthode | Endpoint | Permission | Objet |
|---|---|---|---|
| `GET` | `/api/v1/me` | Authentifié | Profil, société, rôle et permissions effectives. |
| `GET` | `/api/v1/products` | `product.view` | Articles et services (pagination, filtres `q`, `category`, `type`, `active`, `third_party_id`…). |
| `GET` | `/api/v1/products/{id}` | `product.view` | Détail d'un article. |
| `GET` | `/api/v1/third-parties` | `thirdparty.view` | Tiers (pagination, filtres `q`, `type`, `status`). |
| `GET` | `/api/v1/third-parties/{id}` | `thirdparty.view` | Détail d'un tiers (avec encours si `finance.view`). |
| `GET` | `/api/v1/documents` | `sales.view` et/ou `purchase.view` | Documents accessibles (filtres `type`, `status`, `third_party_id`, `q`, `date_from`, `date_to`, `sort`). |
| `GET` | `/api/v1/documents/{id}` | Vue vente ou achat selon le type | Détail d'un document. |
| `GET` | `/api/v1/stock` | `stock.view` | Niveaux de stock (filtres `q`, `category`, `type`, `third_party_id`, `warehouse_id`, `low`). |
| `GET` | `/api/v1/payments` | `finance.view` | Règlements (filtres `third_party_id`, pagination). |
| `GET` | `/api/v1/payments/{id}` | `finance.view` | Détail d'un règlement. |
| `POST` | `/api/v1/payments` | `finance.manage` (**`admin` ou `facturier` uniquement**) | Enregistrer un règlement client, avec affectations optionnelles. |

**Réponse** : enveloppe JSON `{ "data": … }` ; les listes ajoutent `"meta"` (pagination). Les erreurs renvoient `{ "error": "…", "message": "…" }`.

**Pagination** : `page` (défaut 1) et `per_page` (1 à 100, valeurs par défaut 20 ou 24 selon la ressource).

**Créer un règlement via l'API** :

```json
{
  "third_party_id": 12,
  "amount": "250.00",
  "method": "virement",
  "date": "2026-12-17",
  "reference": "VIR-2026-001",
  "notes": "Acompte facture",
  "allocations": { "42": "250.00" }
}
```

- `method` : `virement`, `cheque`, `especes`, `carte`, `prelevement`, `traite`.
- `allocations` : objet `{ "<id_document>": "<montant>" }` où l'identifiant peut être celui d'une **facture ouverte** (`validated` ou `partially_paid`) **ou d'un bon de livraison validé non facturé**. Chaque montant ≤ solde de la facture ou reste à encaisser du BL ; total affecté ≤ montant du règlement ; les documents doivent appartenir au client. Un montant non affecté est accepté (trop-perçu/acompte). Les alias `document_id`, `invoice_id`, `invoice`, `delivery_id`, `delivery` sont également acceptés pour désigner le document affecté.
  - **Réponse** : en plus de `invoices`, chaque règlement expose `allocations` (`document_id`, `document_type` `invoice` ou `delivery`, `document_number`, `invoice_id`, `amount`) et `documents` (factures et BL affectés, avec le reste à facturer pour un BL). Après validation de la facture issue du BL, l'allocation est transférée à la facture (`document_type: invoice`, `invoice_id` renseigné).
- **Idempotence** : ajoutez l'en-tête `Idempotency-Key`. La première requête crée le règlement (`201`). Rejouer la même clé renvoie la même réponse avec l'en-tête **`Idempotent-Replayed: true`** et **aucun doublon**. Une clé déjà utilisée par une autre société renvoie `409 idempotency_conflict`.

**Limitation de débit** : **60 requêtes par minute** et par jeton. Au-delà, l'API renvoie **`429`** avec `{ "error": "rate_limited", … }` et l'en-tête **`Retry-After`** (secondes à attendre) ainsi que `X-RateLimit-Limit` et `X-RateLimit-Remaining`.

**Codes d'erreur courants** : `401` (jeton absent/invalide), `403` (permission manquante ou hors périmètre), `404` (ressource inexistante ou hors société), `409` (conflit d'idempotence), `422` (validation métier : montant nul, mode inconnu, affectation > solde, BL déjà facturé ou montant > reste à encaisser, document d'un autre client…), `429` (quota dépassé).

> Le détail d'un avoir dans `GET /api/v1/documents/{id}` expose `imputed_invoice` (facture sur laquelle l'avoir est imputé) et `credit_total`.

> Les points d'entrée `/api/catalog/*` et `/api/quick-search` ne font pas partie de l'API publique à jeton : ils alimentent les formulaires et la palette de commandes avec votre **session** et vos permissions.

---

## 14. Parcours et permissions par rôle

### 14.1 Matrice simplifiée des permissions

Légende : **✓** = accordée ; **–** = non accordée. Le rôle `admin` dispose de **toutes** les permissions (`*`). Les permissions `admin.users`, `admin.settings`, `admin.audit` et `purchase.manage`/`purchase.validate` ne sont accordées qu'aux rôles indiqués ci-dessous ou à `admin`.

| Permission | admin | direction | commercial | achat | stock | facturier |
|---|:---:|:---:|:---:|:---:|:---:|:---:|
| `dashboard.view` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `thirdparty.view` | ✓ | ✓ | ✓ | ✓ | – | ✓ |
| `thirdparty.manage` | ✓ | ✓ | ✓ | ✓ | – | – |
| `product.view` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `product.manage` | ✓ | ✓ | – | ✓ | – | – |
| `crm.view` | ✓ | ✓ | ✓ | – | – | – |
| `crm.manage` | ✓ | ✓ | ✓ | – | – | – |
| `sales.view` | ✓ | ✓ | ✓ | – | ✓ | ✓ |
| `sales.manage` | ✓ | ✓ | ✓ | – | – | – |
| `sales.validate` | ✓ | ✓ | ✓ | – | – | ✓ |
| `sales.cancel` | ✓ | ✓ | ✓ | – | – | – |
| `purchase.view` | ✓ | ✓ | – | ✓ | ✓ | – |
| `purchase.manage` | ✓ | – | – | ✓ | – | – |
| `purchase.validate` | ✓ | – | – | ✓ | – | – |
| `stock.view` | ✓ | ✓ | – | ✓ | ✓ | – |
| `stock.manage` | ✓ | ✓ | – | – | ✓ | – |
| `finance.view` | ✓ | ✓ | – | – | – | ✓ |
| `finance.manage` | ✓ | – | – | – | – | ✓ |
| `report.view` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `report.export` | ✓ | ✓ | – | – | – | ✓ |
| `admin.users` / `admin.settings` | ✓ | – | – | – | – | – |
| `admin.audit` | ✓ | ✓ | – | – | – | – |

> La matrice est indicative et reflète `PermissionService::ROLE_PERMISSIONS`. En cas d'écart entre ce guide et l'application, l'application fait foi (l'onglet « Jeton API » de votre profil liste vos permissions effectives).

### 14.2 Parcours par rôle

#### Administrateur (`admin`)

- Accède à **toutes** les fonctionnalités, y compris l'administration des utilisateurs, les paramètres société, les dépôts, les promotions, le journal d'audit et les dérogations aux contrôles.
- Peut confirmer une commande malgré un tiers bloqué ou un dépassement de plafond, avec justification.
- Voit le [Guide administrateur](GUIDE_ADMINISTRATEUR.md) pour les tâches d'administration.

#### Direction (`direction`)

- **Pilote** : tableau de bord, rapports, exports CSV, journal d'audit.
- **Valide** : devis (acceptation/refus), commandes clients (confirmation), livraisons et réceptions (via `stock.manage`), factures et avoirs, facturation regroupée, annulations.
- **Dérogations** : seule la direction (avec l'administration) peut accorder une dérogation « tiers bloqué » ou « plafond d'encours » lors de la confirmation d'une commande.
- **Achats** : consultation uniquement (`purchase.view`), mais peut valider une réception via `stock.manage`.
- **Finance** : consultation des règlements et échéances (`finance.view`) ; ne peut pas encaisser ni enregistrer de relance (`finance.manage` réservé à `admin`/`facturier`).
- Ne gère pas les comptes ni les paramètres société (sauf si un compte `admin` le fait).

#### Commercial (`commercial`)

- **Périmètre** : son portefeuille uniquement (tiers, documents, opportunités, activités, alertes, recherche, API).
- **Tiers** : création et modification de ses clients/prospects/fournisseurs (responsable imposé à lui-même).
- **Catalogue** : consultation (`product.view`).
- **CRM** : pipeline et activités complets (`crm.view`, `crm.manage`).
- **Ventes** : création et modification des devis et commandes clients, acceptation/refus des devis, **confirmation des commandes** (mais pas de dérogation : le bouton est désactivé si un contrôle bloquant dérogeable existe), transformation devis → commande, commande → BL, **validation** factures/avoirs, transformation BL → facture, **facturation regroupée** de ses BL, facture → avoir, annulation des pièces autorisées.
- **Hors périmètre** : achats, stocks, finance, exports CSV, administration, journal d'audit. Il voit les alertes de factures échues dont il est responsable et ses actions en retard, mais pas les alertes de stock.

#### Achat (`achat`)

- **Référentiel** : gestion des fournisseurs (et des clients/prospects) et du catalogue (`thirdparty.manage`, `product.manage`).
- **Achats** : création, modification, confirmation des commandes fournisseurs ; création et validation des réceptions ; transformation commande fournisseur → réception.
- **Stock** : consultation uniquement (`stock.view`) — pas de transfert ni d'ajustement.
- **Rapports** : consultation (`report.view`), pas d'export.
- Pas d'accès au CRM, aux ventes, à la finance ni au journal d'audit.

#### Stock (`stock`)

- **Stocks** : état des stocks, mouvements, **transferts** et **ajustements d'inventaire** (`stock.view`, `stock.manage`).
- **Ventes** : consultation des documents de vente ; **validation des bons de livraison** (sortie de stock) via `stock.manage`.
- **Achats** : consultation ; **création et validation des réceptions** via `stock.manage`.
- **Catalogue** : consultation. **Rapports** : consultation.
- Pas d'accès aux tiers, au CRM, à la finance, ni au journal d'audit ; ne peut ni créer/modifier des devis ou commandes, ni annuler.

#### Facturier (`facturier`)

- **Ventes** : consultation ; **validation des factures et des avoirs** ; transformation **livraison → facture**, **facturation regroupée** (plusieurs BL et avoirs en une facture) et **facture → avoir**.
- **Finance** : liste des règlements, **encaissement** des règlements avec affectation aux **factures ouvertes et aux bons de livraison validés** (acomptes), échéances, **relances** (`finance.view`, `finance.manage`).
- **Référentiel** : consultation des tiers et du catalogue.
- **Rapports** : consultation et **exports CSV**.
- Ne crée pas de devis/commande/BL, ne confirme pas de commande, n'annule pas de document, n'accède pas aux achats ni au stock.

---

## 15. Bonnes pratiques et pièges fréquents

### 15.1 Avant de valider un document

- Vérifiez le **tiers** (statut, plafond d'encours, conditions de règlement) et le **dépôt** (pour les articles stockables).
- Relisez les **contrôles** affichés sur la fiche : un contrôle rouge `stock` sur un bon de livraison ne se contourne pas ; un contrôle `third_party_blocked` ou `credit_limit` exige une dérogation de la direction.
- Vérifiez les **remises** (> 25 % = avertissement) et la **marge** (< 10 % = avertissement) avant d'envoyer un devis.
- Une validation est **définitive** : un BL validé sort le stock, une facture validée ne s'annule plus, un avoir validé ne s'annule plus.

### 15.2 Pièges fréquents

| Situation | Ce qu'il faut faire |
|---|---|
| « Je ne peux plus modifier mon document. » | Il n'est plus au statut **Brouillon**. Utilisez une transformation ou une annulation (si autorisée). |
| « Les lignes de mon brouillon ne sont pas modifiables. » | C'est un **document enfant** (créé par transformation) : seules les lignes d'un document racine sont modifiables. Annulez le brouillon enfant et refaites la transformation avec les bonnes quantités. |
| « Je veux supprimer un document. » | La suppression n'existe pas. Annulez-le (si les règles l'autorisent) : il restera visible au statut Annulé. |
| « Le bouton Confirmer la commande est grisé. » | Un contrôle bloquant dérogeable est actif (tiers bloqué/inactif ou plafond d'encours dépassé) et votre rôle ne permet pas la dérogation. Demandez à la direction ou à l'administration. |
| « Je ne vois pas une facture / un client. » | Vérifiez vos filtres et, pour un commercial, votre périmètre (tiers dont vous êtes responsable, documents où vous êtes responsable/créateur ou liés à votre portefeuille). |
| « Je ne peux pas choisir un fournisseur sur un devis. » | Un devis n'accepte que des clients ou des prospects. Un fournisseur ne s'utilise que sur une commande fournisseur. |
| « Le stock réservé a baissé sans livraison. » | Une commande confirmée a été annulée : ses réservations ont été libérées. |
| « Le stock disponible est inférieur au physique. » | Une partie est **réservée** par des commandes confirmées : disponible = physique − réservé. |
| « Le total affecté dépasse le montant du règlement. » | Réduisez les affectations : le total affecté doit être ≤ au montant reçu. Laissez le reste **non affecté** si besoin. |
| « Le bon de livraison n'apparaît pas dans la facturation regroupée. » | Il n'est pas au statut Validé, sa période d'émission est hors filtre, ou il est déjà inclus dans une facture non annulée (brouillon compris). Annulez le brouillon éventuel pour le libérer. |
| « Le bon de livraison n'est plus proposé pour un acompte. » | Il est intégralement facturé : encaissez plutôt la facture. Un acompte ne peut pas dépasser le reste à facturer TTC du BL. |
| « Un avoir n'apparaît plus dans la facturation regroupée. » | Il a déjà été imputé sur une autre facture (non annulée). Annulez la facture brouillon concernée pour le récupérer. |
| « Je ne peux pas solder une facture avec un avoir. » | L'avoir validé vient automatiquement en déduction du solde de la facture ; consultez le panneau **Règlement** de la facture. |
| « La relance n'est pas partie. » | ONE FACT n'envoie pas d'e-mail : la relance est enregistrée pour mémoire dans l'historique et l'audit. Envoyez votre message depuis votre messagerie. |
| « Je n'ai plus accès à l'API. » | Le jeton a peut-être été régénéré (l'ancien est invalidé) ou le quota de 60 requêtes/minute est atteint (`429`, respectez `Retry-After`). |
| « Mon type de tiers est verrouillé. » | Des documents sont rattachés au tiers : le type ne peut plus être modifié. |

### 15.3 Traçabilité et sécurité au quotidien

- Chaque création, modification, validation, transformation, annulation, encaissement, relance, dérogation, export PDF/CSV et opération de stock est **journalisée** (utilisateur, action, ressource, date, détails).
- Ne partagez jamais votre mot de passe ni votre jeton API ; chaque utilisateur doit utiliser **son propre compte** pour que l'audit reste fiable.
- Verrouillez votre session lorsque vous quittez votre poste (menu **Se déconnecter**).
- En cas de doute sur une opération, consultez l'**Historique** de la fiche et le **Journal d'audit** (si `admin.audit`).

---

## 16. Ce que l'application ne permet pas (limites)

| Limite | Précision / contournement |
|---|---|
| **Pas de suppression** | Aucune suppression de document, de tiers, d'article ou d'utilisateur depuis l'interface. Utilisez l'annulation (documents), le statut Bloqué/Inactif (tiers), la désactivation de disponibilité (articles), la désactivation du compte (utilisateurs). |
| **Pas de modification ni d'annulation de règlement** | Un règlement enregistré est définitif. Contrôlez la saisie avant validation ; en cas d'erreur, contactez l'administrateur/exploitation. |
| **Pas d'e-mail automatique** | Les relances sont uniquement journalisées. Aucun envoi d'e-mail (devis, facture, relance) n'est intégré. |
| **Pas de réinitialisation de mot de passe en libre-service** | Demandez à un administrateur. |
| **Pas de facture ou de BL créé directement** | Passez par les transformations ou par la **facturation regroupée** (`/ventes/facturation`) pour garantir les reliquats. |
| **Pas de facturation périodique automatique** | La facturation regroupée est déclenchée manuellement depuis `/ventes/facturation` (filtres client et période) : aucune facture n'est générée par un planificateur. |
| **Pas d'annulation d'une facture validée ni d'un avoir validé** | Émettez un avoir (avoir sur avoir impossible : l'avoir se crée depuis une facture). Seul un brouillon de facture peut être annulé. |
| **Pas de transformation d'une facture en avoir si la facture est brouillon** | La facture doit être Validée, Partiellement payée ou Payée. |
| **Pas de FIFO / coût moyen pondéré** | Le stock est valorisé au **coût d'achat standard** de l'article ; les entrées en stock (réceptions) enregistrent le coût d'achat de l'article. |
| **Mono-société dans l'interface** | Une installation sert une société ; il n'y a pas de sélecteur de société. |
| **Périmètre de l'API** | L'API publique est en **consultation** (produits, tiers, documents, stock, règlements) et permet la **création de règlements**. Les autres créations passent par l'interface Web. |
| **Pas d'accès finance pour le commercial** | Ni règlements, ni échéances. |
| **Pas d'e-mail à l'utilisateur depuis l'application** | Voir ci-dessus. |
| **« Fournisseur principal » de l'article** | Information de référence non reliée aux commandes fournisseurs. |
| **Journal d'audit en lecture seule** | Pas de purge depuis l'interface (voir [Exploitation](EXPLOITATION.md)). |

---

## 17. Aide-mémoire

### 17.1 Statuts par type de document

| Type | Parcours normal |
|---|---|
| **Devis** | Brouillon → Envoyé → Accepté (ou Refusé) → Converti (lorsque tous les reliquats sont transformés en commandes) ; annulable avant/après acceptation s'il n'a pas d'enfant actif. |
| **Commande client** | Brouillon → Confirmé (réservation de stock) → Partiellement livré → Livré ; annulable uniquement en brouillon ou confirmée sans enfant actif (libère les réservations). |
| **Bon de livraison** | Brouillon → Validé (sortie de stock, irréversible). |
| **Facture** | Brouillon → Validée (les acomptes des BL sources sont transférés dessus) → Partiellement payée → Payée ; jamais annulable après validation (utiliser un avoir). Un brouillon issu d'une facturation regroupée est annulable : ses BL redeviennent facturables et ses avoirs sont restaurés. |
| **Avoir** | Brouillon → Validé (déduit du solde de la facture sur laquelle il est imputé ; remise en stock optionnelle ; irréversible). |
| **Commande fournisseur** | Brouillon → Confirmé → Partiellement reçu → Reçu ; annulable en brouillon. |
| **Bon de réception** | Brouillon → Validé (entrée en stock, irréversible). |

### 17.2 Actions et permissions (rappel)

| Action | Permission(s) |
|---|---|
| Créer / modifier un brouillon de devis ou de commande client ; marquer un devis envoyé/refusé | `sales.manage` |
| Accepter un devis | `sales.manage` ou `sales.validate` |
| Confirmer une commande client | `sales.validate` |
| Dérogation aux contrôles bloquants (tiers bloqué, plafond d'encours) | rôle `admin` ou `direction` |
| Valider un bon de livraison | `stock.manage` |
| Valider une facture / un avoir ; transformer un BL en facture ou une facture en avoir | `sales.validate` |
| Facturer plusieurs BL en une facture regroupée (et imputer des avoirs) | `sales.validate` |
| Confirmer une commande fournisseur | `purchase.validate` |
| Valider un bon de réception | `stock.manage` ou `purchase.validate` |
| Créer / modifier / confirmer une commande fournisseur ; transformer en réception | `purchase.manage` |
| Annuler un document de vente | `sales.cancel` |
| Annuler un document d'achat | `purchase.manage` ou `sales.cancel` |
| Transférer ou ajuster du stock | `stock.manage` |
| Encaisser un règlement, enregistrer une relance | `finance.manage` (admin, facturier) |
| Exporter un CSV | `report.export` (admin, direction, facturier) |
| Consulter le journal d'audit | `admin.audit` (admin, direction) |

### 17.3 Raccourcis et URL utiles

| URL | Page |
|---|---|
| `/login` | Connexion |
| `/` | Tableau de bord |
| `/tiers` | Clients, prospects et fournisseurs |
| `/produits` | Catalogue |
| `/crm/opportunites` | Pipeline commercial |
| `/crm/activites` | Activités & tâches |
| `/ventes/devis`, `/ventes/commandes`, `/ventes/livraisons`, `/ventes/factures`, `/ventes/avoirs` | Listes de vente |
| `/ventes/facturation` | Facturation regroupée (BL et avoirs par client/période → une facture brouillon par client) |
| `/achats/commandes`, `/achats/receptions` | Listes d'achat |
| `/stocks`, `/stocks/mouvements`, `/stocks/transfert`, `/stocks/ajustement` | Stocks |
| `/finance/reglements`, `/finance/reglements/nouveau`, `/finance/echeances` | Finance |
| `/rapports` | Rapports & états |
| `/recherche` | Recherche globale |
| `/admin/profil` | Mon profil & API |
| `/healthz` | État du service (supervision) |

**Raccourcis clavier** : `Ctrl+K` (ou `Cmd+K`) → palette de commandes ; `↑` / `↓` → sélection ; `Entrée` → ouvrir ; `Échap` → fermer.

### 17.4 Glossaire express

- **Encours** : montant restant dû par un client (factures validées non soldées, avoirs déduits).
- **Balance âgée** : répartition des soldes par tranche d'ancienneté de retard (non échu, 1–30, 31–60, 61–90, > 90 jours).
- **Reliquat** : quantité restant à transformer d'une ligne de document source.
- **Dérogation** : accord explicite et journalisé de la direction/administration permettant de passer un contrôle bloquant dérogeable, avec justification écrite.
- **Dépôt** : lieu de stockage (magasin, entrepôt) ; le stock est suivi par article et par dépôt.
- **Avoir** : document de crédit émis depuis une facture validée ; il réduit le solde de la facture sur laquelle il est imputé (facture d'origine ou facture regroupée) et peut remettre les articles en stock.
- **Facturation regroupée** : regroupement de plusieurs bons de livraison validés d'un même client (et d'avoirs validés disponibles) en une seule facture brouillon ; chaque BL n'est facturé qu'une fois.
- **Acompte sur BL** : règlement affecté à un bon de livraison validé non facturé, dans la limite du reste à facturer TTC ; il est automatiquement transféré sur la facture issue du BL à la validation de celle-ci.
- **Idempotence** : propriété d'un appel API qui, rejoué avec la même clé, ne crée pas de doublon.
- **CSV UTF-8 avec BOM, séparé `;`** : format des exports, directement lisible dans Excel francophone.
- **P.U. TTC** : prix unitaire TVA incluse d'une ligne, calculé comme `P.U. HT × (1 − remise %) × (1 + TVA %)` et affiché sur la fiche article, les écrans et formulaires de documents et les PDF.
- **Arrondi et décimales** : paramètres de la société (mode d'arrondi `half_up`, `half_even`, `up`, `down` ; 0 à 4 décimales ; défaut 2) appliqués à tous les calculs et affichages ; la tolérance de solde vaut `0,5 × 10^-décimales`.
- **Logo société** : image PNG/JPG (≤ 2 Mo) définie dans les paramètres société, affichée sur les documents de vente et d'achat (écran et PDF) et les rapports.

---

*Pour toute question sur votre compte, vos droits d'accès ou un dysfonctionnement, contactez votre administrateur (voir [Guide administrateur](GUIDE_ADMINISTRATEUR.md)) ou l'équipe d'exploitation (voir [Exploitation](EXPLOITATION.md)).*
