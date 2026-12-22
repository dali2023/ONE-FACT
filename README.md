# ONE FACT — Gestion commerciale 100 % Full Web

**ONE FACT** est une application de gestion commerciale complète, accessible intégralement depuis un navigateur Web : prospection et CRM, devis, commandes clients, livraisons, factures, avoirs, achats, réceptions, stocks multi-dépôts avec variantes, lots et péremption, valorisation FIFO/CUMP, règlements étendus et rapprochement bancaire, recouvrement, reporting, administration multi-société, e-mails et API REST versionnée avec webhooks.

L’application est développée avec **Symfony 7.4 / PHP 8.2+**, rendue côté serveur avec **Twig** et enrichie d’une interface premium (sidebar sombre, palette de commandes `Ctrl+K`, graphes Chart.js, composants et styles CSS sur mesure, interface française, anglaise et arabe avec RTL). Toutes les règles métier sensibles sont contrôlées côté serveur.

---

## Sommaire

- [Fonctionnalités](#fonctionnalités)
- [Stack technique](#stack-technique)
- [Prérequis](#prérequis)
- [Installation rapide](#installation-rapide)
- [Comptes de démonstration et jetons API](#comptes-de-démonstration-et-jetons-api)
- [Configuration](#configuration)
- [Lancement](#lancement)
- [Commandes utiles](#commandes-utiles)
- [Cycle commercial](#cycle-commercial)
- [Règles métier clés](#règles-métier-clés)
- [Sécurité](#sécurité)
- [API](#api)
- [Structure du projet](#structure-du-projet)
- [Documentation](#documentation)
- [Limites connues et pistes d’évolution](#limites-connues-et-pistes-dévolution)

---

## Fonctionnalités

| Domaine | Fonctionnalités |
|---|---|
| **Multi-société & langues** | Sélecteur de société active dans la barre latérale (adhésions `CompanyMembership`, rôle effectif par société), gestion des sociétés et adhésions (`/admin/societes`), **isolation stricte des données** et permissions par société en Web et en API (`X-Company-Id` / `company_id`). Interface **français / anglais / arabe** (RTL), bascule de langue persistée par utilisateur (`/contexte/langue`, `?lang=`). |
| **Tableau de bord** | CA du mois et évolution, encours et échéances, commandes en cours, taux de transformation des devis, graphique CA/achats sur 6 mois, pipeline par étape, documents récents, tâches à venir, alertes de stock, péremption et factures échues. |
| **Tiers** | Clients, prospects et fournisseurs ; fiche complète (coordonnées, SIRET/TVA, contact, segment, plafond d’encours, délai de paiement, remise contractuelle, portefeuille commercial) ; historique des documents, opportunités, activités, encours et factures ouvertes. |
| **Catalogue** | Articles stockables et services, **variantes** (SKU, attributs, prix/coût propres), **suivi par lot** avec date de péremption, mode de valorisation (`standard`, `fifo`, `cump`), prix d’achat, prix de vente HT et prix TTC (fiche article et listes), TVA, unité, code-barres, seuil de stock mini ; disponibilité multi-dépôts et par variante ; promotions par article ou catégorie et remises client. |
| **CRM** | Opportunités avec pipeline Kanban (`Nouveau` → `Qualifié` → `Analyse du besoin` → `Proposition en préparation` → `Proposition envoyée` → `Négociation` → `Gagné` / `Perdu`), montants, probabilités, date de clôture prévue, prochaine action ; activités et tâches avec échéances et statut. |
| **Ventes** | Devis (envoi, acceptation, refus, transformation partielle ou totale en commande), commandes clients (confirmation avec réservation de stock, contrôle d’encours et dérogation), bons de livraison (validation avec sortie de stock, variante/lot), factures (validation, envoi par e-mail, statuts `validated` / `partially_paid` / `paid`), **facturation regroupée par client** (manuelle ou **automatique planifiée**), avoirs (retour en stock optionnel, imputation sur la facture d’origine ou sur une facture regroupée). |
| **Achats** | Commandes fournisseurs (confirmation, réception partielle ou totale), bons de réception (entrée en stock avec lot, péremption, coût et valorisation CUMP/FIFO ; statut de la commande mis à jour automatiquement). |
| **Stocks** | État des stocks par dépôt et par variante (physique, réservé, disponible), seuils d’alerte, **lots et alertes de péremption**, mouvements tracés, réception directe, transferts inter-dépôts, ajustements d’inventaire ; réservation automatique à la confirmation des commandes clients et libération à la livraison ou à l’annulation ; **valorisation standard, FIFO (lots par péremption/réception) ou CUMP pondéré**. |
| **Transferts & inventaires** | **Transferts à statuts** (`/stocks/transferts`) : brouillon → demandé → validé (séparation des tâches) → préparé → expédié → reçu partiellement/reçu → clôturé ou annulé ; plusieurs articles et **variantes** par transfert, expédition partielle, **stock en transit**, réceptions successives, **écarts de réception** motivés à la clôture, lots/péremption conservés. **Inventaires** (`/stocks/inventaires`) : complet, par famille ou tournant, **comptage en aveugle**, **gel des mouvements** du dépôt, recherche/scan code-barres, **double comptage** au-delà d’un seuil d’écart, validation par un responsable, régularisations générées et écart valorisé conservé. |
| **Finance** | Règlements multi-modes (virement, chèque, espèces, carte, prélèvement, traite/LCR) affectés aux **factures ouvertes** et/ou aux **bons de livraison validés non facturés**, modification, **annulation**, **remboursement partiel**, **rapprochement bancaire** (référence bancaire) ; import de **relevé bancaire CSV** avec pointage automatique ou manuel ; encours client ; échéancier et balance âgée (`non échue`, `1-30 j`, `31-60 j`, `61-90 j`, `> 90 j`) ; **envoi de factures et relances par e-mail avec PDF joint** (SMTP ou journalisation `.eml`). |
| **Listes de prix** | Listes de vente par client, catégorie/segment ou tous (`/produits/listes-prix`) : paliers de quantité, prix fixe ou remise %, variantes, période de validité (prix futurs), priorité, duplication. Le moteur de prix arbitre listes / promotions / remise contractuelle selon la stratégie de la société (*prix le plus avantageux* ou *liste prioritaire*) et indique la provenance ; le prix se recalcule à la saisie de la quantité (`GET /api/catalog/price`). |
| **Retours** | Bons de retour client (depuis une livraison ou une facture) et fournisseur (depuis une réception) : quantités plafonnées au reliquat retournable, motif, état du produit, destination (remise en stock, quarantaine, rebut), lot ; validation par un second utilisateur, mouvements de stock et génération de l’avoir (`/retours`). |
| **Demandes d’achat & réapprovisionnement** | Propositions de réappro (`/achats/reapprovisionnement`) calculées avec le stock disponible, les commandes en cours, le stock cible, le multiple de commande et le délai fournisseur, groupées par fournisseur ; demandes d’achat (`/achats/demandes`) soumises, approuvées par un autre utilisateur puis converties en commandes fournisseurs brouillon (une par fournisseur). |
| **Échéanciers multiples** | Conditions de règlement paramétrables (acompte + solde, 30/60/90 j, fin de mois) rattachées au client ou à la facture ; échéancier généré à la validation, suivi par échéance (soldée / partielle / en retard) avec imputation chronologique des règlements et avoirs. **Escompte** pour paiement anticipé, **pénalités de retard** (taux annuel + indemnité de recouvrement, réglables dans Paramètres) et **échéanciers fournisseurs** avec suivi des paiements (`/achats/echeances`). |
| **Pro forma, acomptes, contrats, reçus** | Facture pro forma PDF (numéro `PRO`, non comptable) depuis un devis/une commande ; **facture d’acompte** (pourcentage ou montant, ventilée par taux de TVA, plafonnée au total de la commande) automatiquement déduite de la facture finale (CA reconnu à la facture finale) ; **contrats de facturation périodique** (`/ventes/contrats`, mensuel/trimestriel/annuel, fin de mois gérée, rattrapage, commande `app:contracts:invoice`) ; **reçu/quittance** PDF par règlement. |
| **Préparation et expédition** | Bon de préparation depuis une commande confirmée (`/ventes/expeditions`) : picking par ligne, colisage (colis, poids, dimensions), transporteurs avec lien de suivi, expédition qui génère et valide automatiquement le BL des quantités prélevées (expéditions partielles possibles), confirmation de livraison avec preuve (signataire, commentaire, image/PDF). |
| **Lignes spéciales** | Nature de ligne sur devis/commandes/factures : **article offert** (prix forcé à 0, motif obligatoire, valeur commerciale conservée et tracée, sortie de stock maintenue), **frais de transport** et **frais annexes** (sans effet sur le stock). **Équivalences d’articles** déclarées sur la fiche article et **substitution** d’une ligne de brouillon avec trace de l’article d’origine. |
| **Emplacements et quarantaine** | Emplacements par dépôt (`/stocks/emplacements`) : rangement, déplacement entre emplacements, décrément automatique à la sortie, emplacements affichés sur le bon de préparation. **Stock bloqué / quarantaine** (`/stocks/blocages`) par article ou par lot : la quantité n’est plus vendable ni consommée (FEFO ignore les lots bloqués), puis libération ou mise au rebut tracée. |
| **Numéros de série et kits** | Articles « suivis par numéro de série » : un numéro par unité à la réception (liste séparée par virgules), état individuel (en stock / livré / sorti), client et BL de sortie, recherche `/stocks/series`, numéros livrés affichés sur le BL (affectation automatique FIFO à la livraison). **Kits / nomenclatures** : un article non stockable composé d’articles stockables ; la livraison du kit sort les composants (contrôle de stock préalable), nombre de kits constituables affiché sur la fiche. |
| **Compléments achats** | **Offres fournisseurs** (`/achats/offres`) : prix, palier de quantité, délai, validité ; comparatif classé par prix avec écart à la meilleure offre et bouton « Appliquer la meilleure offre » sur une demande d’achat. **Seuils d’approbation** des demandes d’achat par montant (Paramètres) : approbation automatique en dessous d’un seuil, plafond d’approbation des acheteurs, direction au-delà. **Réservation du stock source** dès la validation d’un transfert (libérée à l’annulation, consommée à l’expédition). **Import de tiers** (`/tiers/import`) : Excel/CSV, mappage automatique, aperçu, détection des doublons (N° TVA, e-mail, raison sociale). |
| **Promotions avancées et contrôles** | `/produits/promotions` : remises de **volume** (quantité minimale), remises **panier** (seuil de montant, appliquées/retirées depuis le brouillon), règles **cumulables** ou exclusives (la meilleure exclusive, puis les cumulables s’empilent). **Contrôles commerciaux paramétrables** (Paramètres) : plafond de remise, marge minimale et mode *avertir* ou *bloquer* (dérogation de la direction) à la confirmation de commande. |
| **Multi-devises** | Devises activées et historique des taux de change (`/admin/devises`) ; devise (et taux, automatique ou saisi) choisie à la création du devis/de la commande, figée et propagée aux documents enfants ; devise par défaut portée par la fiche tiers ; équivalent en devise de la société affiché sur la pièce ; tableaux de bord et rapports de ventes/achats consolidés en devise de la société. Les règlements sont saisis dans la devise de la facture (pas de calcul d’écart de change réalisé). |
| **Référentiels** | `/admin/referentiels` : motifs paramétrables (ajustement, retour, annulation, blocage, avoir, remise) proposés en suggestions sur les saisies ; marques (fiche article) ; comptes bancaires (choix sur le règlement client) ; table de conversions d’unités (`UnitService`, non encore appliquée automatiquement aux lignes de documents). Fiche article : codes-barres/conditionnements multiples (retrouvés par la recherche globale) et désignations multilingues utilisées sur les lignes des clients dont la langue est renseignée. |
| **Tiers : doublons et contacts** | `/tiers/doublons` détecte les fiches proches (identifiant fiscal, e-mail, raison sociale, téléphone) et fusionne en reportant documents, règlements, opportunités, etc. ; contacts et adresses (facturation, livraison, autre site) multiples sur la fiche tiers. |
| **CRM : campagnes et concurrents** | `/crm/campagnes` : campagnes de prospection (canal, budget, dates), cibles (sélection ou segment), suivi ciblé → contacté → répondu → converti, conversion en opportunité rattachée à la campagne, indicateurs (réponses, pipeline, gagné, retour/budget) ; `/crm/concurrents` : référentiel et bilan gagné/perdu ; concurrents (avec prix) déclarés sur chaque opportunité. |
| **Finance : relances, litiges, promesses, trop-perçus** | `/finance/relances` : niveaux de relance paramétrables (délai de retard + modèle de courrier avec variables `{numero}`, `{solde}`…) suivis par les relances automatiques ; litiges sur facture et promesses de paiement qui suspendent les relances (promesse échue non soldée → « Non tenue ») ; liste des trop-perçus (règlements non affectés). |
| **Modules optionnels : caisse, fidélité, commissions** | `/caisse` : sessions de caisse (fond, clôture avec écart d’espèces), vente comptoir en une opération (commande → livraison → facture → règlements multi-modes, scan SKU / code-barres / carton) ; `/caisse/fidelite` : points gagnés par tranche de dépense, utilisables comme moyen de paiement, soldes et ajustements ; `/finance/commissions` : commission par commercial sur la base HT des factures soldées (avoirs déduits), taux par commercial ou général. |
| **Saisie rapide et matricielle** | Sur tous les documents saisissables (devis, commandes client, commandes fournisseur) : barre de saisie rapide (SKU, code-barres, code carton, nom ; `SKU*10` pour la quantité ; incrémente la ligne existante) et saisie matricielle des articles à variantes (grille taille × couleur, navigation clavier, une ligne par cellule renseignée). Sur les transformations (bons de livraison, factures, réceptions, avoirs) : scan des codes pour préparer les quantités, « Tout » / « Tout à zéro », Entrée pour passer à la ligne suivante. |
| **Points partiels** | Contrôle « tarif / promotion expiré appliqué » sur devis et commandes en brouillon (alerte ou dérogation selon le mode de contrôle) ; contrôle qualité à la réception (conforme / quarantaine → stock bloqué / refusé → pas d’entrée en stock) saisi sur le bon de réception avant validation ; journal d’audit non modifiable (modification/suppression refusées par l’ORM) et chaîné par empreintes SHA-256, vérifiable depuis « Journal d’audit → Vérifier l’intégrité » ou `php bin/console app:audit:verify` (les entrées antérieures à la chaîne ne sont pas couvertes). Désignations multilingues : reprises sur les lignes à la création du document (donc sur les PDF) ; les conversions d’unités ne sont pas appliquées automatiquement aux quantités de stock. |
| **Tableau de bord avancé** | Page `/analyse` (permission « rapports ») : période (7/30/90 j, mois, trimestre, année, personnalisée) comparée à la période précédente ou N-1 ; 15 KPI avec évolution (CA, marge, encaissements, panier moyen, conversion devis, achats, encours, impayés, DSO, valeur de stock, articles sous seuil, pipeline pondéré) ; CA/marge par mois, trésorerie prévisionnelle 8 semaines, top clients/articles, CA par catégorie et par commercial, pipeline, balance âgée ; widgets masquables et période par défaut enregistrés par utilisateur ; export CSV ; filtré sur les pièces de l’utilisateur s’il est limité à ses données. Marge estimée au coût moyen actuel de l’article. |
| **Centre de rapports** | `/rapports/centre` : 7 rapports multicritères en 4 blocs — Vente (chiffre d’affaires, bénéfice/marge), Achat (par commande ou réception), Transfert (demandé/expédié/reçu/perdu/en transit, valorisé), Stock (état, capital de stock au coût moyen/achat/vente, mouvements) ; regroupement au choix (mois, client/fournisseur, article, catégorie, marque, commercial, dépôt, pièce…), filtres par période/tiers/article/catégorie/marque/dépôt/type, totaux, graphique des principaux résultats, export CSV et PDF (permission export), menu « Rapports & états » par bloc. Bénéfice calculé au coût moyen actuel. |
| **Caisse tactile** | `/caisse/tactile` (bouton « Écran tactile » sur la caisse) : écran plein écran à grosses cibles tactiles — grille d’articles par catégorie avec stock, recherche / scan code-barres (SKU, code-barres, codes multiples, variantes), panier avec +/−/quantité au pavé numérique, choix du client et utilisation des points de fidélité, encaissement multi-règlement avec pavé numérique, montants rapides et monnaie à rendre, remise par ligne et remise sur tout le ticket (plafonnées au plafond de remise de la société, recontrôlées côté serveur ; calcul identique au serveur pour un « Exact » sans écart), tickets mis en attente (stockés dans le navigateur du poste), écran de confirmation avec impression du ticket (rouleau 80 mm, `/caisse/ticket/{id}` : lignes, TTC, règlements, remis/rendu, ventilation TVA, points de fidélité) et lien vers la facture. La vente passe par `PosService::sell` (commande → livraison → facture → règlements) ; les prix du ticket sont ceux du moteur de prix (affichage TTC indicatif dans la grille). |
| **Indicateurs par domaine** | Widget du tableau de bord avancé (`/analyse`) : 6 domaines — Ventes (CA jour/semaine, caisse vs hors caisse, conversion, marge par commercial, clients inactifs 90 j), Stock (rotation, jours de stock, ruptures, surstocks, dormants, lots périmés, stock bloqué, casse), Achats (délai fournisseur, réception conforme, écarts 3 voies, commandes en retard), Finance (DSO, créances > 60 j, promesses non tenues, litiges, trésorerie 30 j, trop-perçus), Caisse (panier moyen, remises, écarts, retours), CRM (pipeline pondéré, durée moyenne, opportunités à relancer) ; statuts coloriés, liens vers les écrans, masquable par utilisateur. |
| **Objectifs de CA** | `/objectifs` (permission `sales.manage`) : objectif mensuel HT par année pour la société et pour chaque commercial, avec le réalisé en regard ; le tableau de bord avancé (domaine Ventes) affiche objectif, avancement, projection de fin de mois (rythme linéaire) et un tableau par commercial. |
| **Règlements, avoirs et relevés** | `CustomerPaymentsTest` (16 tests) et `SupplierPaymentsTest` (13) : règlements partiels/soldés, acomptes affectés plus tard, ventilation sur plusieurs factures, annulation et remboursement de règlement, avoirs avant/après encaissement, règlement sur BL, trop-perçus, 3 décimales, tests différentiels aléatoires contre un modèle indépendant. Corrigé : un règlement déjà remboursé ne peut plus être annulé. **Nouveau côté fournisseurs** : avoirs fournisseur et annulation (totale/partielle) d’un règlement, trop-perçu à récupérer. |
| **Relevés client / fournisseur (PDF)** | Bouton « Relevé » sur la fiche tiers (période au choix) : solde d’ouverture, mouvements avec solde courant, factures restant dues et échéancier par ancienneté ; le solde final est réconcilié avec l’encours client / le reste à payer fournisseur. |
| **Déploiement Docker** | `Dockerfile` multi-étapes, `compose.yaml` (PostgreSQL 16, PHP-FPM, nginx, planificateur, sauvegarde), `Makefile` d’exploitation (`make init/up/update/backup/restore/smoke`), scripts `docker/backup.sh`, `restore.sh`, `smoke.sh` — voir `docs/DEPLOIEMENT_DOCKER.md`. |
| **Journal des mouvements fournisseurs** | Règlements, annulations de règlement et avoirs fournisseur sont datés, référencés et tracés (auteur, motif) ; le relevé fournisseur reprend chaque mouvement à sa vraie date. |
| **Tests approfondis ventes & achats** | `SalesPurchaseFlowsTest` (15 tests) : chaîne vente complète (devis → commande → livraisons partielles → factures → avoir), chaîne achat (commande → réceptions partielles avec contrôle qualité → facture fournisseur), matrice d’annulations (brouillon, envoyé, confirmé, validé), concurrence de deux commandes sur le même stock, retours client/fournisseur, et un **test différentiel** de 140 opérations aléatoires reproductibles comparées à un modèle de stock indépendant (physique, réservé par commande, grand livre). Parcours navigateur complet vente/achat avec contrôle du stock en base à chaque étape. Défauts corrigés : stock négatif autorisé ignoré à la livraison, commande fournisseur confirmée non annulable, reliquat réservé impossible à libérer (nouvelle action **Solder le reliquat** sur commandes partiellement livrées/reçues), même marchandise reprise deux fois via BL puis facture, retour client valorisé au prix de vente (faussait le CUMP). |
| **Tests approfondis du stock** | 3 suites (`StockDeepTest`, `StockFlowDeepTest`, `StockDocumentsDeepTest`, 50 tests) : CUMP, FEFO/FIFO, lots et séries, variantes, réservations, blocages/quarantaine, gel d’inventaire, transferts (séparation des tâches, transit, réception partielle, écart de clôture), inventaires (double comptage, validation), documents (commande → livraisons partielles → avoir, commande fournisseur → réceptions) et invariants « niveau = somme des mouvements = somme des lots ». Ils ont fait corriger 6 défauts (voir le journal de ce commit). Validée aussi sur PostgreSQL 16 (134 tests verts) : cela a révélé que la colonne `freeze` (mot réservé PostgreSQL) empêchait la création de la table des inventaires, désormais citée. Parcours bout en bout navigateur : droits par rôle, réception, ajustement, transferts, cycle complet d’un transfert et d’un inventaire. |
| **Assistant analytique** | `/assistant` (menu « Assistant analytique ») — méthodes statistiques locales et explicables, aucune donnée envoyée à l’extérieur : résumé quotidien (aussi `php bin/console app:insights:daily`), prévisions de demande et quantités à réapprovisionner (moyenne pondérée + tendance + stock de sécurité), score de risque d’impayé par client (0-100 avec facteurs), détection d’anomalies (remises atypiques, ventes sous le coût, écarts de caisse, mouvements de stock inhabituels, doublons de tiers), questions en français vers le Centre de rapports (mots-clés, pas un modèle de langage) et suggestions « souvent achetés avec » dans la caisse tactile (règles d’association). **Non réalisés** (nécessitent un modèle externe et une clé d’API) : lecture de factures fournisseur PDF, rédaction/reformulation de courriers de relance, questions en langage libre. |
| **Factures fournisseurs & rapprochement 3 voies** | Achats → Factures fournisseurs : saisie depuis une commande (lignes reçues non facturées proposées au prix commandé), rapprochement ligne à ligne commande / réceptions validées / facture (quantité > reçu non facturé, prix hors tolérance paramétrable, ligne hors commande), détection de doublon par n° fournisseur, bon à payer automatique si conforme, sinon arbitrage : dérogation motivée réservée à la direction/administration (notification), séparation des tâches, règlements partiels. Tolérances de prix/quantité dans Paramètres. |
| **Générateur d’états** | `/rapports/generateur` : 7 jeux de données (documents, lignes, règlements, niveaux de stock, mouvements, articles, tiers), choix des colonnes, filtres (égal, contient, >, <…, dates JJ/MM/AAAA ou ISO), regroupement avec comptage et totaux, tri, totaux généraux ; vues enregistrées (privées ou partagées) ; exports CSV, XLSX (écriture native sans dépendance) et PDF ; respect des permissions par jeu de données et du périmètre « portefeuille » du commercial ; exports journalisés. |
| **Notifications internes** | Centre de notifications (`/notifications`) : alertes (factures échues, stock bas), tâches (approbations, demandes d’achat à décider), retours de décision, messagerie interne entre utilisateurs ; dédoublonnage par clé, lues/non lues, pastille dans la barre du haut. Génération périodique : `php bin/console app:notifications:scan` (cron). |
| **Notification client WhatsApp** | Paramètres → mode `lien` (message pré-rempli wa.me, envoi manuel) ou `API` (WhatsApp Business Cloud API, envoi automatique ; hors fenêtre de 24 h Meta impose un modèle approuvé). Bouton sur la facture ouverte, numéro normalisé (indicatif par défaut), journal d’envoi (canal `whatsapp`). |
| **Concurrence sur le stock** | Verrou optimiste (colonne `version`) sur les niveaux de stock et les lots : deux utilisateurs qui modifient simultanément la même ligne ne s’écrasent plus ; le second reçoit un message clair (API : HTTP 409) et relance l’opération. Création simultanée d’une même ligne de stock gérée. |
| **Workflow d’approbation** | Paramétrable et désactivable par société (Administration → Workflow d’approbation) : seuil de montant par type de document, remise de ligne maximale, annulations ; boîte des approbations, approbation à usage unique, séparation des tâches, dispense optionnelle des approbateurs (actions tracées). |
| **Variantes taille / couleur** | **Référentiel tailles & couleurs** (`/produits/attributs`, valeurs usuelles chargeables, axes personnalisés, pastilles couleur) ; **générateur de matrice** (`/produits/{id}/matrice`) : produit cartésien taille × couleur, SKU générés depuis les codes du référentiel, prix hérités ou saisis, relance idempotente ; l’import Excel harmonise les valeurs (casse/accents) et enrichit le référentiel. |
| **Import d’articles** | Import **Excel (.xlsx) / CSV** avec **mappage dynamique des colonnes** (`/produits/import`) : reconnaissance automatique des en-têtes (FR/EN/AR, accents), choix du champ par colonne, **variantes taille / couleur / attributs libres** (plusieurs lignes par SKU), stock initial par dépôt, mise à jour ou ignorance des articles existants, **simulation avant import** (créations, mises à jour, erreurs ligne par ligne), import transactionnel, **modèles de mappage enregistrés** réappliqués automatiquement, fichier modèle téléchargeable. |
| **Rapports & exports** | Analyse CA / marge / achats / encaissements, performance par client, par article et par commercial, balance âgée, état de stock ; exports CSV UTF-8 (`ventes`, `clients`, `produits`, `stock`, `balance`, `commercial`). |
| **Recherche & confort** | Palette de commandes `Ctrl+K` (navigation, actions rapides, recherche distante `/api/quick-search`), recherche plein texte par module, filtres, tris, pagination, onglets par statut, actions groupées contextuelles, design responsive, RTL arabe. |
| **Administration** | Utilisateurs et rôles, **sociétés et adhésions multi-sociétés**, activation/désactivation, rotation des jetons API, paramètres société (identité, TVA, **arrondi et nombre de décimales des montants**, **logo**, langue, **valorisation par défaut**, **alerte péremption**, **facturation automatique**, **SMTP/e-mails**, **relances automatiques**), dépôts, promotions, **journal des e-mails avec test SMTP**, journal d’audit filtrable, profil personnel et gestion du mot de passe. |
| **Documents** | Génération PDF A4 des pièces (devis, commandes, bons, factures, avoirs) via Dompdf : **tableau des lignes optimisé pour occuper toute la page**, en-tête compact avec **logo société**, colonne **P.U. TTC**, variante/lot/péremption, mentions société, TVA, pied de page légal et, pour une facture, liste des BL regroupés et des avoirs imputés. |
| **API & intégrations** | **API REST `/api/v1` complète** (40 chemins OpenAPI) : CRUD tiers, articles, variantes, documents, transitions et PDF, facturation regroupée, stocks/lots/mouvements, règlements étendus et relevé bancaire, **webhooks sortants signés HMAC SHA-256** avec journal et relance des échecs ; authentification Bearer, permissions/scoping, pagination, idempotence, limitation de débit et **spécification OpenAPI servie dynamiquement** (`/api/v1/openapi.json`). |
| **Automatisation** | Commandes planifiables `app:invoicing:auto` (facturation regroupée périodique selon la fréquence/le jour configurés par société) et `app:reminders:send` (relances e-mail des factures échues selon le délai configuré), sans doublon. |

---

## Stack technique

- **Langage :** PHP ≥ 8.2 (testé sur PHP 8.4)
- **Framework :** Symfony 7.4 (`framework-bundle`, `security-bundle`, `twig-bundle`, `rate-limiter`, `validator`, `form`, `console`)
- **ORM / base :** Doctrine ORM 3.8, Doctrine Migrations 4, SQLite par défaut (`var/data.db`)
- **Templating :** Twig 3, extension Twig `App\Twig\AppExtension`, i18n maison `TranslatorService` (dictionnaires `src/I18n/{fr,en,ar}.php`)
- **PDF :** `dompdf/dompdf` 3.1
- **E-mails :** client SMTP natif PHP (STARTTLS/SSL, AUTH LOGIN) sans dépendance externe ; mode journalisé `.eml` quand l’envoi réel est désactivé
- **Front :** CSS et JavaScript natifs, Lucide (copie locale), Chart.js (copie locale), police Inter (fichiers locaux) — aucun build Node.js nécessaire
- **Tests / qualité :** suite PHPUnit 12 (`php bin/phpunit`, base SQLite `var/test.db` recréée à chaque test) + CI GitHub Actions (`.github/workflows/ci.yml` : lint, migrations sur base vierge, schéma, tests) ; linters Symfony (`lint:twig`, `lint:container`, `lint:yaml`), validation de schéma Doctrine, recette HTTP/API et parcours navigateur (voir `docs/RECETTE.md`)

---

## Prérequis

- PHP **8.2 ou supérieur** en CLI et pour le serveur Web
- Extensions PHP : `pdo_sqlite`, `sqlite3`, `dom`, `mbstring`, `gd`, `zip`, `intl`, `openssl`, `ctype`, `iconv`, `fileinfo` (SQLite est la base par défaut ; pour un autre SGBD, ajouter `pdo_pgsql` ou `pdo_mysql`)
- [Composer](https://getcomposer.org/) 2.x
- Un navigateur Web moderne
- Aucun serveur de base de données externe n’est requis pour le fonctionnement par défaut

---

## Installation rapide

```bash
# 1. Installer les dépendances PHP
composer install

# 2. (Optionnel) Surcharger la configuration localement
#    Créer .env.local à partir de .env et adapter APP_SECRET / DATABASE_URL

# 3. Initialiser le schéma et charger le jeu de démonstration complet
php bin/console app:seed-demo --reset

# 4. Démarrer le serveur de développement
php -S 127.0.0.1:8000 -t public
```

Ouvrir ensuite <http://127.0.0.1:8000> et se connecter avec l’un des comptes ci-dessous.

> **Attention :** `app:seed-demo --reset` **supprime et recrée toutes les tables** avant de charger les données de démonstration. À n’utiliser que sur une base de démonstration.

### Initialisation alternative par migration

```bash
php bin/console doctrine:migrations:migrate -n
php bin/console app:seed-demo
```

La migration initiale `migrations/Version20261217011324.php` crée les 17 tables du schéma (SQL généré pour SQLite). La migration delta `migrations/Version20261217023000.php` ajoute `commercial_document.imputed_invoice_id` (imputation des avoirs sur une facture) avec son index et complète les avoirs existants vers leur facture parente. La migration delta `migrations/Version20261217030000.php` ajoute à `company` les colonnes `rounding_mode` (`half_up`), `amount_decimals` (`2`) et `logo` (nom du fichier dans `public/uploads/logos/`). La migration delta `migrations/Version20261219090000.php` ajoute le multi-société (`company_membership` et adhésions initiales), les variantes, les lots, les règlements étendus, le relevé bancaire, les e-mails, les webhooks et les paramètres de planification/valorisation/SMTP. La commande `app:seed-demo` crée le schéma via l’outil Doctrine s’il n’existe pas, puis charge les données si la société n’existe pas encore.

Pour une base déjà installée avant ces évolutions, appliquer les migrations delta avec `doctrine:migrations:migrate` puis `doctrine:schema:validate` :

```bash
php bin/console doctrine:migrations:migrate -n
php bin/console doctrine:schema:validate
```

### Vérification de l’installation

```bash
curl http://127.0.0.1:8000/healthz
# {"status":"ok","app":"ONE FACT","time":"...","checks":{"database":"ok"}}
```

---

## Comptes de démonstration et jetons API

Le jeu de données de démonstration crée une société (**ONE FACT**, Paris, devise EUR, arrondi `half_up`, 2 décimales, logo `onefact-demo.png`, langue `fr`), 6 adhésions actives (une par utilisateur, rôle = rôle primaire), 3 dépôts, 19 tiers, 17 articles/services, 4 règles de prix, 12 opportunités, 11 activités, 55 documents commerciaux (dont 12 bons de livraison validés, 1 avoir validé `AV-2026-0001` et, pour TechnoSolar Industries, 2 BL non facturés `BL-2026-0004` / `BL-2026-0005` avec un acompte de 300 € affecté au `BL-2026-0005`), 144 lignes, 29 niveaux de stock, 63 mouvements, 7 règlements (7 affectations) et 127 entrées d’audit. Le fichier du logo de démonstration est `public/uploads/logos/onefact-demo.png` (à conserver dans la sauvegarde ou à retéléverser).

| Rôle | Utilisateur | E-mail | Mot de passe | Jeton API de démonstration |
|---|---|---|---|---|
| Administrateur | Sarah Benali | `admin@onefact.app` | `Admin123!` | `of_live_demo_admin_7f3a9c2e1b4d` |
| Direction | Karim Haddad | `direction@onefact.app` | `Demo123!` | `of_live_demo_direction_4c8e2a6f9d10` |
| Commercial | Léa Martin | `commercial@onefact.app` | `Demo123!` | `of_live_demo_commercial_9b2d5f7a1c30` |
| Achats | Thomas Dubois | `achat@onefact.app` | `Demo123!` | `of_live_demo_achat_6e1f8b3c4a50` |
| Stock | Yanis Moreau | `stock@onefact.app` | `Demo123!` | `of_live_demo_stock_2d7a9e5c8b60` |
| Facturation | Camille Laurent | `facturier@onefact.app` | `Demo123!` | `of_live_demo_finance_5a3c1e9d7f70` |

- Les jetons sont des jetons Bearer personnels (`Authorization: Bearer <jeton>`).
- En production, **remplacer ou révoquer tous les comptes et jetons de démonstration**.
- Chaque utilisateur peut régénérer son propre jeton depuis **Profil & API** (`/admin/profil`) ; un administrateur peut aussi régénérer le jeton d’un utilisateur depuis **Administration → Utilisateurs & rôles**.

---

## Configuration

Les variables sont lues depuis `.env`, `.env.local` (non versionné), `.env.<APP_ENV>` et les variables d’environnement réelles (prioritaires).

| Variable | Valeur par défaut | Rôle |
|---|---|---|
| `APP_ENV` | `dev` | Environnement Symfony (`dev`, `prod`, `test`). |
| `APP_SECRET` | secret de développement | Clé de signature (sessions, rappel de connexion, CSRF). **À remplacer en production** par une chaîne aléatoire longue. |
| `DATABASE_URL` | `sqlite:///%kernel.project_dir%/var/data.db` | Connexion Doctrine. Ex. PostgreSQL : `postgresql://user:pass@127.0.0.1:5432/onefact?serverVersion=16&charset=utf8`. |
| `DEFAULT_URI` | `http://localhost:8000` | URI de base utilisée par le routeur en CLI (génération d’URL, e-mails). À adapter au domaine réel. |
| `APP_SHARE_DIR` | `var/share` | Répertoire partagé Symfony (paramétrage par défaut). |
| `APP_NAME`, `APP_CURRENCY` | `ONE FACT`, `EUR` | Métadonnées de projet ; la devise et les paramètres affichés proviennent de l’entité `Company` en base. |

La limitation de débit de l’API (`framework.rate_limiter.api` : 60 requêtes/minute) se configure dans `config/packages/rate_limiter.yaml`. La limitation des tentatives de connexion (5 tentatives/minute) se règle dans `config/packages/security.yaml`.

---

## Lancement

### Développement

```bash
php -S 127.0.0.1:8000 -t public
```

Ou avec Symfony CLI si installé :

```bash
symfony server:start
```

### Production

Le point d’entrée Web est `public/index.php`. En production, `APP_ENV=prod`, `APP_DEBUG=0`, un virtual host Nginx/Apache avec HTTPS doit pointer sur le dossier `public/`, et le cache doit être vidé après déploiement. Les procédures détaillées (Nginx, Apache, permissions, sauvegarde, mise à jour, retour arrière) sont décrites dans [`docs/EXPLOITATION.md`](docs/EXPLOITATION.md).

---

## Commandes utiles

```bash
# Base de données
php bin/console doctrine:schema:validate
php bin/console doctrine:migrations:migrate -n
php bin/console app:seed-demo --reset

# Automatisation (à planifier via cron / Planificateur de tâches)
php bin/console app:invoicing:auto [--company=ID] [--date=AAAA-MM-JJ] [--force]
php bin/console app:reminders:send [--company=ID] [--date=AAAA-MM-JJ]

# Documentation OpenAPI (JSON par défaut, .yaml/.yml accepté)
php bin/console app:openapi:dump docs/openapi.json
php bin/console app:openapi:dump docs/openapi.yaml

# Qualité
php bin/console lint:twig templates
php bin/console lint:container
php bin/console lint:yaml config docs
php bin/console debug:router
php bin/console debug:config framework rate_limiter

# Cache
php bin/console cache:clear
```

L’API OpenAPI est également servie en direct sur `GET /api/v1/openapi.json` (public, sans jeton). Exemple de planification (cron quotidien) :

```cron
15 2 * * * cd /var/www/onefact/current && php bin/console app:invoicing:auto --env=prod >> var/log/cron.log 2>&1
30 8 * * * cd /var/www/onefact/current && php bin/console app:reminders:send --env=prod >> var/log/cron.log 2>&1
```

---

## Cycle commercial

```
Prospect / Client
      │
      ▼
   Devis (draft → sent → accepted / refused)
      │ transformation partielle ou totale (reliquats suivis)
      ▼
Commande client (draft → confirmed → partially_delivered → delivered)
      │ confirmation : contrôles + réservation de stock
      ▼
Bon de livraison (draft → validated) ──► sortie de stock, libération de réservation
      │ transformation partielle ou totale
      ▼
Facture (draft → validated → partially_paid → paid)
      │ règlements affectés (facture ou BL) · avoirs imputés (facture d’origine ou regroupée)
      ▼
Encaissement, échéances, relances

Facturation regroupée : plusieurs BL validés non facturés d’un même client (+ avoirs disponibles)
      └─► une facture brouillon unique par client, contrôlable avant validation
          (déclenchement manuel ou planifié par app:invoicing:auto)

Achats : Commande fournisseur (draft → confirmed → partially_received → received)
              └─► Bon de réception (draft → validated) ──► entrée de stock (lot, péremption, CUMP/FIFO)

Après-vente : Avoir (credit_note : draft → validated) rattaché à une facture,
              avec remise en stock optionnelle ; la facture d’origine est recalculée.

Règlements : posted → cancelled (si non rapproché) ; remboursement partiel ;
             rapprochement bancaire (relevé CSV, pointage auto ou manuel).

E-mails : facture / relance → journal e-mail (var/log/mail/ si envoi réel désactivé)
          ; relances automatiques planifiées par app:reminders:send.
```

**Transitions de transformation :**

| Source | Cible | Condition |
|---|---|---|
| Devis accepté | Commande client | Reliquat disponible |
| Commande client confirmée / partiellement livrée | Bon de livraison | Reliquat disponible |
| Bon de livraison validé | Facture | Reliquat disponible (à l’unité ou via la **facturation regroupée** `/ventes/facturation`) |
| Facture validée / partiellement payée / payée | Avoir | Reliquat disponible ; l’avoir est imputé sur la facture d’origine ou sur une facture regroupée |
| Commande fournisseur confirmée / partiellement reçue | Bon de réception | Reliquat disponible |

La somme des quantités des documents enfants non annulés est déduite de la quantité parente ligne par ligne : une même quantité ne peut donc jamais être livrée ou facturée deux fois. Les documents enfants conservent le lien vers la ligne d’origine (`sourceLine`) et le document parent (`parent`).

---

## Règles métier clés

- **Brouillons modifiables** ; une pièce validée n’est plus modifiable ni supprimable.
- **Multi-société** : chaque utilisateur dispose d’une ou plusieurs adhésions actives (`CompanyMembership`) avec un rôle propre à chaque société. La société active (session Web ou en-tête `X-Company-Id` / paramètre `company_id` en API) doit correspondre à une adhésion active ; à défaut, repli sur la société primaire. Toutes les requêtes, permissions et le scoping sont filtrés par la société active.
- **Annulation** : seuls les brouillons, les devis `sent`/`accepted`/`refused` et les commandes client `confirmed` sans enfant actif sont annulables directement, avec un **motif obligatoire**. Une facture validée ne s’annule pas : on crée un **avoir**. Un bon de livraison, un bon de réception ou un avoir validé ne s’annule pas.
- **Réservation de stock** : à la confirmation d’une commande client, les quantités sont réservées sans mouvement physique. La validation du bon de livraison sort le stock physique et consomme la réservation. L’annulation d’une commande confirmée libère la réservation.
- **Stock, variantes et lots** : stock suivi par `(article, variante, dépôt)`. Un article peut être `tracking=none` ou `lot` (lot + date de péremption obligatoires à la réception ; sortie FIFO par date de péremption puis date de réception). Stock négatif interdit et contrôle préalable de toutes les lignes d’un BL.
- **Valorisation** : par article (`standard`, `fifo` ou `cump`), valeur par défaut de la société reprise à la création. `standard` = coût d’achat ; `cump` = coût moyen pondéré recalculé à chaque entrée ; `fifo` = coût réel des lots consommés (les lots conservent leur coût unitaire).
- **Contrôles commerciaux** (`ControlService`) : tiers bloqué/inactif, plafond d’encours dépassé (bloquant, dérogeable par `admin`/`direction` avec justification tracée), stock insuffisant, remise > 25 % (avertissement), marge < 10 % (avertissement). Les dérogations sont journalisées.
- **Prix** (`PriceResolver`) : meilleure remise entre promotion active (article ou catégorie, selon dates) et remise contractuelle du client ; le prix unitaire est figé dans la ligne du document.
- **Numérotation** : séquence par société, type de document et année (`NumberSequence`) — préfixes `DEV`, `CMD`, `BL`, `FAC`, `AV`, `BCF`, `BR`, `REC`, `TRF` (ex. `FAC-2026-0001`). Unicité (`company_id`, `number`) garantie en base.
- **Calculs et arrondis** (`AmountService`) : remise en pourcentage, TVA, totaux HT/TTC et **prix unitaire TTC** (`PU HT × (1 − remise %) × (1 + TVA %)`) calculés selon les paramètres de la société : mode d’arrondi (`half_up`, `half_even`, `up`, `down`) et nombre de décimales (0 à 4, défaut 2). Les tolérances de solde valent `0,5 × 10^-décimales` (arrondi au plus proche). Les totaux du document sont recalculés à chaque enregistrement ; écrans, PDF, exports CSV et API appliquent les mêmes règles.
- **Règlements étendus** : montant > 0, documents du même client ; affectation aux factures ouvertes et aux BL validés non facturés ; le trop-perçu reste non affecté. Modification possible tant que le règlement n’est pas annulé ; **annulation** avec motif (interdite si le règlement est rapproché), qui libère les affectations et recalcule les factures ; **remboursement** partiel dans la limite du montant net non affecté ; **rapprochement bancaire** (référence bancaire, pointage manuel ou import CSV avec appariement automatique par montant/référence puis pointage manuel).
- **E-mails et relances** : envoi de facture ou de relance avec PDF joint via SMTP société ; si `mailEnabled` est désactivé ou l’hôte vide, l’e-mail est journalisé (`status=logged`) et écrit en `.eml` dans `var/log/mail/`. Chaque envoi alimente `EmailLog` et l’audit. Les relances automatiques ne ciblent que les factures échues depuis au moins `reminderDelayDays`, non déjà relancées le même jour (`last_reminder_at`).
- **Facturation automatique** : `app:invoicing:auto` traite les sociétés ayant l’option active et la fréquence/le jour échus (`daily`, `weekly`, `monthly`), regroupe par client les BL validés à facturer et les avoirs disponibles en un brouillon unique par client, en ignorant les clients ayant déjà une facture brouillon (`auto_invoicing_last_run_at`, audit `auto_invoice`).
- **Facturation regroupée** : une facture brouillon unique par client regroupe tout ou partie des reliquats de ses BL validés non facturés ; les avoirs validés disponibles du client peuvent être intégrés à la facture (imputation sur la nouvelle facture, la facture d’origine est rafraîchie). Chaque ligne de BL facturée est marquée via `sourceLine` (quantités déjà facturées déduites, brouillons inclus) : un BL ne peut pas être facturé deux fois. L’annulation du brouillon libère les BL et restaure l’imputation des avoirs sur leur facture d’origine. Un avoir est imputé sur sa facture d’origine (`imputedInvoice = parent`) ou sur une facture regroupée ; il n’est plus proposé une fois imputé ailleurs tant que la facture cible n’est pas annulée.
- **Logo société** : image PNG ou JPG (≤ 2 Mo) téléversée dans les paramètres ; stockée dans `public/uploads/logos/` et affichée sur les documents de vente/achat (écran et PDF) et les rapports ; l’ancien fichier est supprimé au remplacement ou à la suppression.
- **Langues** : français (défaut), anglais et arabe (`dir="rtl"`). Langue résolue depuis `?lang=`, la session, la préférence `User.locale`, puis la langue de la société ; la barre latérale permet de basculer la langue (persistée sur l’utilisateur).
- **Scoping commercial** : le rôle `commercial` (rôle effectif dans la société active) ne voit que les tiers dont il est propriétaire, les documents dont il est propriétaire/créateur ou rattachés à ses tiers, les opportunités/activités dont il est propriétaire, et les règlements de ses clients. Ce filtrage est appliqué côté serveur, dans les contrôleurs, les services, l’API et les exports.

---

## Sécurité

- **Authentification** : formulaire de connexion Symfony avec hash de mot de passe automatique, limitation à 5 tentatives/minute, journalisation des connexions et échecs (`LoginSubscriber`). API v1 : jeton Bearer personnel, firewall `stateless`, résolution de la société active via `X-Company-Id`/`company_id` restreinte aux adhésions actives.
- **Autorisations** : matrice de 23 permissions par rôle effectif dans la société active (`PermissionService`), vérifiée côté serveur sur chaque route et dans l’API. Les menus et boutons ne sont que des reflets de ces permissions.
- **CSRF** : protection CSRF stateless de Symfony (`config/packages/csrf.yaml`) sur les formulaires et actions POST (token `_token`). Pour les clients non navigateur, une requête POST doit porter `Origin`/`Referer` de même origine. Les endpoints API v1 `POST` utilisent le firewall stateless et ne requièrent pas de token CSRF.
- **Sessions** : cookies `HttpOnly`, `SameSite=Lax`, `Secure` automatique en HTTPS.
- **Requêtes** : Doctrine QueryBuilder paramétré (pas de concaténation SQL sur les entrées utilisateur), échappement Twig automatique.
- **API** : limitation de débit 60 requêtes/minute par jeton (ou par IP à défaut), en-têtes `X-RateLimit-Limit` / `X-RateLimit-Remaining` / `Retry-After`, idempotence via `Idempotency-Key` ; webhooks signés en HMAC SHA-256 (`X-OneFact-Signature`, comparaison en temps constant).
- **Audit** : journalisation horodatée des créations, modifications, validations, transformations, annulations, dérogations, mouvements de stock, règlements, e-mails, webhooks, exports, connexions et actions API, avec utilisateur, société, IP et détails JSON.

> Les données de démonstration (comptes, mots de passe, jetons) sont publiques et ne doivent jamais être conservées telles quelles en production.

---

## API

L’API REST v1 est servie sous `/api/v1`, authentifiée par `Authorization: Bearer <jeton>`, documentée dynamiquement et exportable dans [`docs/openapi.json`](docs/openapi.json) / [`docs/openapi.yaml`](docs/openapi.yaml) (OpenAPI 3.0.3, 40 chemins, 10 schémas, sécurité `bearerAuth`). La spécification est aussi servie en direct, sans jeton, sur `GET /api/v1/openapi.json`.

**Conventions** : pagination `{"data": [...], "meta": {"page": 1, "per_page": 20, "total": 42, "pages": 3}}`, filtres/recherche `q`, tri, erreurs normalisées `{"error": "code", "message": "..."}` (`validation_error` 422, `unauthorized` 401, `forbidden` 403, `not_found` 404, `conflict` 409, `rate_limited` 429, `server_error` 500), limitation de 60 requêtes/minute par jeton, idempotence des écritures via `Idempotency-Key` (rejeu de la même clé = même réponse). Société active : en-tête `X-Company-Id` ou paramètre de requête `company_id` (doit correspondre à une adhésion active, sinon repli sur la société primaire). Les permissions de l’utilisateur dans la société active et le scoping commercial s’appliquent comme en Web.

| Méthode | Endpoint | Description |
|---|---|---|
| `GET` | `/api/v1/me` | Utilisateur courant, société active, rôle effectif, permissions, adhésions. |
| `GET` `POST` | `/api/v1/third-parties` | Liste paginée (filtres `q`, `type`, `status`) / création d’un tiers. |
| `GET` `PATCH` `PUT` `DELETE` | `/api/v1/third-parties/{id}` | Fiche détaillée (factures ouvertes et encours si permission finance), modification partielle ou complète, suppression. |
| `GET` `POST` | `/api/v1/products` | Catalogue paginé (filtres `q`, `category`, `type`, `active`, `third_party_id`, `warehouse_id`, prix résolu, stock) / création d’un article (variantes, suivi `lot`, valorisation). |
| `GET` `PATCH` `PUT` `DELETE` | `/api/v1/products/{id}` | Fiche article détaillée (stock par dépôt et variante, lots) / modification / suppression. |
| `POST` `PATCH` `PUT` `DELETE` | `/api/v1/products/{id}/variants[/{variant}]` | Gestion des variantes d’un article (SKU, attributs, prix, coût, code-barres, activation). |
| `GET` `POST` | `/api/v1/documents` | Liste paginée (filtres `type`, `status`, `third_party_id`, `q`, `date_from`, `date_to`, tri `date_desc`/`date_asc`/`amount_desc`/`amount_asc`/`recent`) / création d’un brouillon (devis, commande, BL, facture, avoir, commande fournisseur, bon de réception). |
| `GET` `PATCH` `PUT` `DELETE` | `/api/v1/documents/{id}` | Détail (lignes, enfants, reliquats transformables) / modification d’un brouillon / suppression d’un brouillon. |
| `POST` | `/api/v1/documents/{id}/validate` | Validation de la pièce (sortie/entrée de stock, réservation, échéance, imputation d’avoir, transfert des acomptes BL). |
| `POST` | `/api/v1/documents/{id}/confirm` | Confirmation d’une commande (réservation de stock, contrôle d’encours, dérogation éventuelle). |
| `POST` | `/api/v1/documents/{id}/send` | Envoi du devis ou de la facture par e-mail (PDF joint, journal e-mail). |
| `POST` | `/api/v1/documents/{id}/accept` `refuse` | Acceptation ou refus d’un devis envoyé. |
| `POST` | `/api/v1/documents/{id}/cancel` | Annulation d’un brouillon ou d’un devis / d’une commande confirmée sans enfant, avec motif. |
| `POST` | `/api/v1/documents/{id}/transform` | Transformation partielle ou totale vers le type cible (reliquats gérés). |
| `POST` | `/api/v1/documents/{id}/reminder` | Relance e-mail d’une facture échue avec PDF joint. |
| `GET` | `/api/v1/documents/{id}/pdf` | Téléchargement du PDF A4 (logo, PU TTC, variante/lot, BL regroupés, avoirs imputés). |
| `POST` | `/api/v1/documents/consolidated-invoice` | Facturation regroupée : plusieurs BL validés non facturés et avoirs disponibles d’un client → un brouillon de facture. |
| `GET` `POST` | `/api/v1/payments` | Liste paginée (filtre `third_party_id`) / enregistrement d’un règlement (affectations factures et/ou BL, `Idempotency-Key`). |
| `GET` `PATCH` `PUT` | `/api/v1/payments/{id}` | Détail et affectations / modification d’un règlement `posted` (montant, mode, date, référence, affectations). |
| `POST` | `/api/v1/payments/{id}/cancel` | Annulation d’un règlement `posted` non rapproché avec motif (libère les affectations). |
| `POST` | `/api/v1/payments/{id}/refund` | Remboursement partiel dans la limite du montant non affecté. |
| `POST` | `/api/v1/payments/{id}/reconcile` | Rapprochement bancaire (référence bancaire) ou dé-rapprochement. |
| `GET` `POST` | `/api/v1/stock` `/api/v1/stock/receive` | État des stocks par article/variante/dépôt, lots et péremption / réception directe en stock (lot, péremption, coût, CUMP/FIFO). |
| `POST` | `/api/v1/stock/transfer` `adjust` | Transfert inter-dépôts / ajustement d’inventaire (quantité ou nouvelle quantité). |
| `GET` | `/api/v1/stock/lots` `/api/v1/stock/lots/{id}` `/api/v1/stock/movements` | Lots (filtres péremption/article/dépôt), détail d’un lot, mouvements de stock paginés. |
| `GET` `POST` | `/api/v1/bank/lines` `/api/v1/bank/import` | Lignes de relevé bancaire (filtres rapproché/date) / import CSV avec rapprochement automatique (montant/référence) ou manuel. |
| `POST` `DELETE` | `/api/v1/bank/lines/{id}/match` | Pointage manuel d’une ligne sur un règlement / dé-pointage. |
| `GET` `POST` | `/api/v1/webhooks` | Liste / création d’un abonnement webhook (URL, événements, secret, actif). |
| `GET` `PATCH` `PUT` `DELETE` | `/api/v1/webhooks/{id}` | Détail, modification, remplacement, suppression d’un abonnement. |
| `GET` `POST` | `/api/v1/webhooks/{id}/deliveries` `/api/v1/webhooks/{id}/retry` | Journal des livraisons / relance globale des livraisons en échec. |
| `POST` | `/api/v1/webhooks/{id}/test` | Envoi d’un événement de test `webhook.test` signé. |
| `POST` | `/api/v1/webhooks/{id}/deliveries/{delivery}/retry` | Relance d’une livraison précise. |
| `GET` | `/api/v1/openapi.json` | Spécification OpenAPI générée dynamiquement depuis les routes (accès public, sans jeton). |
| `GET` | `/healthz` | Sonde de santé (base de données). |

Des endpoints JSON internes à l’interface (session Web) complètent l’API : `/api/catalog/products`, `/api/catalog/third-party/{id}`, `/api/catalog/third-party/{id}/open-invoices` et `/api/quick-search`.

### Webhooks

Les webhooks sortants notifient les intégrations à chaque événement métier (`document.created`, `document.updated`, `document.validated`, `document.cancelled`, `document.transformed`, `payment.created`, `payment.updated`, `payment.cancelled`, `payment.refunded`, `payment.reconciled`, `stock.movement` et `webhook.test` — voir `WebhookService::EVENTS`). Chaque livraison est envoyée en `POST` JSON avec les en-têtes `X-OneFact-Event`, `X-OneFact-Delivery` et la signature HMAC SHA-256 `X-OneFact-Signature` (`sha256=…`) calculée sur le corps avec le secret de l’abonnement (comparaison en temps constant côté récepteur). Les livraisons et leur statut (`pending`, `delivered`, `failed`, code HTTP, réponse tronquée, durée) sont journalisés (`WebhookDelivery`) et consultables/relançables via l’API.

### Exemples

```bash
# Profil courant
curl -H "Authorization: Bearer of_live_demo_admin_7f3a9c2e1b4d" \
     http://127.0.0.1:8000/api/v1/me

# Catalogue avec prix pour un client et stock d'un dépôt
curl -H "Authorization: Bearer of_live_demo_admin_7f3a9c2e1b4d" \
     "http://127.0.0.1:8000/api/v1/products?third_party_id=1&warehouse_id=1&per_page=5"

# Factures validées, triées par montant décroissant
curl -H "Authorization: Bearer of_live_demo_admin_7f3a9c2e1b4d" \
     "http://127.0.0.1:8000/api/v1/documents?type=invoice&status=validated&sort=amount_desc"

# Enregistrer un règlement de 250,00 € affecté à une facture ouverte du client 1
curl -X POST http://127.0.0.1:8000/api/v1/payments \
  -H "Authorization: Bearer of_live_demo_finance_5a3c1e9d7f70" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: reglement-demo-2026-0001" \
  -d '{
        "third_party_id": 1,
        "amount": "250.00",
        "method": "virement",
        "date": "2026-12-17",
        "reference": "VIR-2026-001",
        "allocations": { "<invoice_id>": "250.00" }
      }'

# Encaisser un acompte de 50,00 € sur un bon de livraison validé non facturé (id 17)
# (la clé de l'objet allocations est l'id du document, facture ou BL)
curl -X POST http://127.0.0.1:8000/api/v1/payments \
  -H "Authorization: Bearer of_live_demo_finance_5a3c1e9d7f70" \
  -H "Content-Type: application/json" \
  -d '{
        "third_party_id": 3,
        "amount": "50.00",
        "method": "virement",
        "allocations": { "17": "50.00" }
      }'

# Rapprocher un règlement et importer un relevé bancaire CSV
curl -X POST http://127.0.0.1:8000/api/v1/payments/1/reconcile \
  -H "Authorization: Bearer of_live_demo_finance_5a3c1e9d7f70" \
  -H "Content-Type: application/json" \
  -d '{"bank_reference": "VIR-2026-001"}'

curl -X POST http://127.0.0.1:8000/api/v1/bank/import \
  -H "Authorization: Bearer of_live_demo_finance_5a3c1e9d7f70" \
  -H "Content-Type: application/json" \
  -d '{"csv": "date;libelle;montant;reference\n2026-12-17;VIR TechnoSolar;250.00;VIR-2026-001\n"}'
```

> La réponse d’un règlement expose `allocations` (`document_id`, `document_type`, `document_number`, `invoice_id`, `amount`), `documents` (factures et BL affectés) et `invoices` (factures mises à jour). Un règlement remboursé/annulé expose son statut et son historique d’audit.

---

## Structure du projet

```
ONE FACT/
├─ bin/console                  # Console Symfony
├─ config/                      # Configuration Symfony (security, doctrine, rate limiter, csrf, twig…)
├─ docs/                        # Documentation (OpenAPI, architecture, recette, exploitation, guides)
├─ migrations/                  # 4 migrations Doctrine (initiale + avoirs imputés, arrondi/décimales/logo, delta multi-société/stock/e-mails/webhooks)
├─ public/
│  ├─ index.php                 # Point d’entrée Web
│  ├─ css/app.css               # Design system complet
│  ├─ js/app.js                 # Comportements front (palette, kanban, formulaires, graphiques, RTL)
│  ├─ fonts/                    # Police Inter locale
│  ├─ uploads/logos/            # Logos société téléversés (PNG/JPG, ≤ 2 Mo)
│  └─ vendor/                   # lucide.min.js, chart.umd.min.js (copies locales)
├─ src/
│  ├─ Command/                  # 4 commandes : seed-demo, invoicing:auto, reminders:send, openapi:dump
│  ├─ Controller/               # 21 contrôleurs concrets (Web, admin, API v1, API catalogue, santé) + BaseController et ApiConcern
│  ├─ Entity/                   # 24 entités Doctrine (24 tables)
│  ├─ EventSubscriber/          # 4 subscribers (exceptions API, rate limit, login, locale)
│  ├─ I18n/                     # Dictionnaires fr.php, en.php, ar.php (hors conteneur)
│  ├─ Security/ApiTokenAuthenticator.php
│  ├─ Service/                  # 23 services (documents, facturation auto, stock FIFO/CUMP, paiements, e-mails, relances, webhooks, OpenAPI, i18n, PDF…)
│  ├─ Twig/AppExtension.php     # Fonctions Twig (can, money, date_fr, statuts, menu, traductions…)
│  └─ Kernel.php
├─ templates/                   # 47 templates Twig (layouts, modules, PDF, administration, erreurs)
├─ var/                         # Cache, logs, journal e-mails .eml (var/log/mail), base SQLite (var/data.db)
├─ composer.json / composer.lock
├─ .env / .env.dev
└─ README.md
```

---

## Documentation

| Document | Contenu |
|---|---|
| [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) | Dossier d’architecture technique : couches, modules, modèle de données (24 tables), services (23), workflows, multi-société, permissions, sécurité, API/webhooks/OpenAPI, limites et évolutions. |
| [`docs/openapi.json`](docs/openapi.json) / [`docs/openapi.yaml`](docs/openapi.yaml) | Spécification OpenAPI 3.0.3 de l’API v1 (40 chemins, 10 schémas), générée par `app:openapi:dump`. |
| [`docs/RECETTE.md`](docs/RECETTE.md) | Plan de tests, rapport d’exécution (E2E API 130 vérifications, web 38, planification 27, smoke 59), scénarios de recette, écarts assumés. |
| [`docs/EXPLOITATION.md`](docs/EXPLOITATION.md) | Installation, déploiement production, sauvegarde/restauration (base, logos, e-mails), mise à jour, retour arrière, cron, supervision. |
| [`docs/GUIDE_ADMINISTRATEUR.md`](docs/GUIDE_ADMINISTRATEUR.md) | Guide administrateur : comptes, rôles, multi-société, sécurité, paramètres (arrondis, logo, facturation auto, relances, SMTP, valorisation), audit, exploitation courante. |
| [`docs/GUIDE_UTILISATEUR.md`](docs/GUIDE_UTILISATEUR.md) | Guide utilisateur par profil et par parcours métier (langues, stock/lots, règlements étendus, rapprochement, API). |

---

## Limites connues et pistes d’évolution

- **Base de données** : SQLite est la base par défaut ; **PostgreSQL 16 est validé** (schéma Doctrine en phase, jeu de données de démo, suite PHPUnit complète — 71 tests — et recette HTTP des écrans principaux). Les migrations versionnées sont écrites en SQL SQLite : sur PostgreSQL, créez le schéma avec `php bin/console doctrine:schema:create` puis marquez les migrations comme exécutées avec `php bin/console doctrine:migrations:version --add --all -n` ; pour les évolutions suivantes, générez les migrations PostgreSQL avec `doctrine:migrations:diff`. La table `user` est déclarée avec un identifiant protégé (mot réservé PostgreSQL). MySQL n’a pas été validé.
- **Files asynchrones** : avec `ASYNC_JOBS=1`, les webhooks sortants sont mis en file (table `async_job`) au lieu d’être envoyés pendant la requête ; le worker `php bin/console app:jobs:work` (planifié chaque minute, ou `--loop`) les livre avec reprises à délai croissant (1, 5, 25, 125 minutes — 5 essais). Par défaut (`ASYNC_JOBS=0`) l’envoi reste synchrone.
- **Données sensibles dans les journaux** : le journal d’audit, les réponses/erreurs de webhooks et les erreurs de tâches masquent automatiquement mots de passe, jetons, secrets, clés d’API, IBAN (4 premiers/derniers caractères conservés) et numéros de carte valides (Luhn).
- **Facturation électronique et caisse** : la réforme e-invoicing, la caisse/POS, la fidélité, le portail client/fournisseur et les connecteurs comptables restent hors périmètre.
- **Stock avancé** : pas de numéros de série individuels, pas de réservation par lot imposée, pas de inventaire tournant guidé ni de réimputation analytique ; les lots suivent FIFO/perception et la valorisation est portée par article (`standard`, `fifo`, `cump`).
- **Rapprochement bancaire** : import CSV et pointage manuel/automatique simple (pas de connexion bancaire directe ni de rapprochement multi-devises).
- **E-mails** : envoi via SMTP société ; pas de file d’attente asynchrone (l’envoi est synchrone, journalisé dans `email_log`, avec fichier `.eml` quand l’envoi réel est désactivé).
- **Tests automatisés** : socle PHPUnit en place (stock, concurrence, tarification, smoke HTTP) ; à étendre aux autres services (facturation, approbations, retours…). Les campagnes E2E restent hors dépôt (scripts de recette).
- **Rate limiter et files** : en déploiement multi-instances, utiliser un cache partagé (Redis) pour `cache.rate_limiter` et un transport de messages asynchrone (Symfony Messenger) pour les e-mails/webhooks/relances à fort volume.
- **Langues** : interface et documents disponibles en français, anglais et arabe (RTL) ; les libellés de données saisies ne sont pas traduits ; les modèles d’e-mails sont localisés selon la langue de l’utilisateur/société.

### Arrondi des montants (2 ou 3 décimales)
Le nombre de décimales (2 ou 3, voire 4) et le mode d’arrondi (`half_up`, `half_even`, `up`, `down`) se règlent par société dans Administration → Paramètres. Toutes les colonnes monétaires (documents, lignes, règlements, affectations, caisse, promesses, litiges, relevés, opportunités…) sont stockées avec **3 décimales** (migration `Version20261222100000`, reconstruction de tables SQLite sans cascade de clés étrangères) ; seuls les pourcentages restent à 2 décimales. La caisse tactile calcule ses totaux avec les mêmes décimales et le même mode que le serveur, l’export CSV et les PDF suivent le paramètre, et le filtre Twig `amt` formate un montant selon la société. Vérifié par un test à 3 décimales sur SQLite et PostgreSQL.
