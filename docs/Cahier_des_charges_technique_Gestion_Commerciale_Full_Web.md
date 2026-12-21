# CAHIER DES CHARGES TECHNIQUE

## Logiciel de gestion commerciale 100 % Full Web

**Version :** 1.0\
**Date :** 15 décembre 2026\
**Statut :** Document de cadrage fonctionnel et technique\
**Périmètre :** Application Web responsive, multi-utilisateur,
multi-société et multi-site

------------------------------------------------------------------------

# 1. Présentation générale

## 1.1 Objet du document

Le présent cahier des charges définit les exigences fonctionnelles,
techniques, de sécurité, d'exploitation et de qualité d'un logiciel de
gestion commerciale accessible intégralement depuis un navigateur Web.
Il constitue le référentiel de conception, de développement, de recette
et de mise en production.

La solution doit couvrir le cycle commercial complet, depuis la
prospection et la création d'une offre jusqu'à la commande, la
livraison, la facturation, l'encaissement, le suivi des créances et
l'analyse de la performance. Elle doit également intégrer les achats,
les approvisionnements, la gestion des stocks, les transferts
inter-dépôts et, selon le périmètre retenu, la gestion de caisse et des
points de vente.

## 1.2 Objectifs

-   Centraliser les données commerciales et logistiques dans un
    référentiel unique.
-   Supprimer les ressaisies grâce à la transformation contrôlée des
    pièces commerciales.
-   Assurer la traçabilité des opérations et des modifications.
-   Mettre à jour les stocks et les encours en temps réel.
-   Fiabiliser la politique tarifaire, les remises et les marges.
-   Améliorer le suivi des clients, fournisseurs, échéances et relances.
-   Permettre le travail collaboratif entre collaborateurs, agences,
    magasins et partenaires autorisés.
-   Fournir des tableaux de bord et des états paramétrables.
-   Exposer des API sécurisées pour l'intégration avec les systèmes
    tiers.
-   Permettre une exploitation SaaS/Cloud ou une installation sur
    infrastructure dédiée du client.

## 1.3 Principes directeurs

1.  **Full Web :** aucune installation d'un client lourd n'est
    nécessaire sur les postes utilisateurs.
2.  **Responsive :** interface adaptée aux ordinateurs, tablettes et
    smartphones.
3.  **Temps réel :** les opérations validées mettent à jour les données
    concernées sans traitement manuel différé, sous réserve des règles
    de cohérence et de disponibilité.
4.  **Modularité :** activation des modules selon les besoins et les
    droits.
5.  **Paramétrabilité :** les règles métier courantes doivent être
    configurables sans modification du code.
6.  **Sécurité par défaut :** droits minimaux, séparation des données,
    journalisation et protection des échanges.
7.  **Interopérabilité :** API documentées, imports/exports et
    connecteurs.
8.  **Évolutivité :** architecture permettant d'ajouter des sociétés,
    sites, utilisateurs, volumes et modules.

## 1.4 Périmètre fonctionnel

Le périmètre cible comprend les domaines suivants :

-   Administration, référentiels et paramétrage.
-   CRM et gestion des tiers.
-   Catalogue articles et services.
-   Tarification, promotions et remises.
-   Ventes et pièces commerciales.
-   Achats et approvisionnements.
-   Gestion des stocks et inventaires.
-   Livraison, expédition et transport.
-   Facturation et avoirs.
-   Règlements, trésorerie commerciale et recouvrement.
-   Caisse et points de vente (module activable).
-   Commissions des commerciaux.
-   Statistiques, reporting et tableaux de bord.
-   Workflows, notifications et tâches.
-   Documents et pièces jointes.
-   Portails clients et fournisseurs (option).
-   Interfaces comptables et systèmes tiers.



------------------------------------------------------------------------

# 2. Utilisateurs, rôles et organisation

## 2.1 Profils utilisateurs

  -----------------------------------------------------------------------
  Profil                              Responsabilités principales
  ----------------------------------- -----------------------------------
  Administrateur technique            Paramétrage technique, supervision,
                                      sécurité et gestion des
                                      environnements

  Administrateur fonctionnel          Sociétés, sites, référentiels,
                                      règles métier et habilitations

  Direction générale                  Consultation consolidée,
                                      indicateurs et validations
                                      exceptionnelles

  Directeur commercial                Politique commerciale, tarifs,
                                      objectifs, suivi des ventes

  Responsable commercial              Équipe, portefeuille clients,
                                      offres et commandes

  Commercial / représentant           Prospects, clients autorisés,
                                      devis, commandes et activités

  Responsable achats                  Fournisseurs, consultations,
                                      commandes et approvisionnements

  Acheteur                            Demandes d'achat, commandes et
                                      suivi fournisseurs

  Gestionnaire de stock               Réceptions, sorties, transferts,
                                      inventaires et ajustements

  Magasinier                          Préparation, réception, picking et
                                      expédition selon habilitation

  Facturier                           Factures, avoirs et échéanciers

  Trésorier / caissier                Encaissements, décaissements,
                                      rapprochements et clôtures

  Contrôleur de gestion               Marges, budgets, coûts,
                                      statistiques et exports

  Auditeur                            Consultation contrôlée des journaux
                                      et pièces

  Client / fournisseur externe        Accès limité à son portail et à ses
                                      propres données
  -----------------------------------------------------------------------

## 2.2 Gestion des habilitations

Le système doit gérer des permissions granulaires selon : - le module et
la fonctionnalité ; - l'action : consulter, créer, modifier, supprimer,
valider, annuler, exporter, imprimer ; - la société, l'agence, le
magasin, le dépôt ou le portefeuille ; - le type de document et son
statut ; - les seuils de montant, remise, marge ou encours ; - la
propriété de l'enregistrement et l'équipe commerciale.

Les permissions doivent être cumulables par rôle et complétées par des
restrictions de périmètre. Le système doit appliquer le principe du
moindre privilège. Une séparation des tâches doit être possible : par
exemple, le créateur d'une commande ne peut pas nécessairement la
valider.

## 2.3 Multi-société et multi-site

La solution doit prendre en charge plusieurs sociétés juridiques,
établissements, agences, magasins, dépôts, caisses et équipes
commerciales. Chaque opération doit être rattachée à son entité
d'origine. Les données consolidées doivent respecter les droits de
l'utilisateur.

Les règles suivantes sont paramétrables : - numérotation par société,
établissement, type de document et exercice ; - devises et conditions
fiscales applicables ; - dépôts autorisés par utilisateur ou site ; -
tarifs et conditions commerciales par société ou canal ; - transferts
inter-sociétés, avec traitement distinct des transferts inter-dépôts
d'une même société.

------------------------------------------------------------------------

# 3. Architecture fonctionnelle cible

## 3.1 Vue d'ensemble

L'application est organisée autour de modules métier interconnectés par
un référentiel partagé et des services transversaux.

**Chaîne de vente :** Prospect → Opportunité → Devis → Commande client →
Préparation → Bon de livraison → Facture → Échéance → Règlement →
Relance / clôture.

**Chaîne d'achat :** Besoin / proposition de réapprovisionnement →
Demande d'achat → Consultation éventuelle → Commande fournisseur →
Réception → Contrôle → Facture fournisseur → Échéance / règlement.

**Chaîne de stock :** Entrée → Stock disponible / réservé → Transfert /
sortie / inventaire → Ajustement tracé.

Les documents doivent pouvoir être transformés en documents aval sans
ressaisie, en conservant les liens, les quantités, les prix, les taxes,
les références et l'historique.

## 3.2 Services transversaux

-   Gestion des identités et des accès.
-   Moteur de workflow et de règles.
-   Moteur de numérotation.
-   Moteur de calcul des prix, taxes, marges et remises.
-   Gestion documentaire et pièces jointes.
-   Notifications et messagerie.
-   Recherche globale.
-   Génération PDF et éditions.
-   Import/export et API.
-   Journal d'audit.
-   Tableaux de bord et indicateurs.

------------------------------------------------------------------------

# 4. Référentiels et données de base

## 4.1 Gestion des clients

La fiche client doit comporter au minimum :

-   Code client unique et statut (prospect, actif, bloqué, inactif).
-   Raison sociale, nom commercial, forme juridique.
-   Identifiants légaux et fiscaux selon le pays.
-   Adresses de facturation, livraison et correspondance.
-   Contacts multiples : nom, fonction, téléphone, e-mail.
-   Catégorie, segment, secteur, zone géographique et commercial
    responsable.
-   Devise, langue, conditions de paiement et mode de règlement
    privilégié.
-   Tarif applicable, remise contractuelle et conditions particulières.
-   Plafond d'encours et délai de paiement.
-   Solde, factures échues, encours, litiges et historique des
    règlements.
-   Documents contractuels et pièces justificatives.
-   Historique complet des devis, commandes, livraisons, factures,
    avoirs, appels, e-mails et relances.

Fonctions : création manuelle ou import, détection de doublons, fusion
contrôlée, recherche multicritère, segmentation, archivage et export
autorisé.

## 4.2 Gestion des fournisseurs

La fiche fournisseur comprend les coordonnées, contacts, identifiants
légaux, conditions d'achat, délais, devises, modes de paiement,
références fournisseurs des articles, historique des commandes et
réceptions, factures, avoirs, règlements, incidents et documents.

Un même article peut être associé à plusieurs fournisseurs avec
référence fournisseur, prix d'achat, unité, conditionnement, délai,
quantité minimale et fournisseur privilégié.

## 4.3 Articles et services

Chaque fiche article doit permettre de gérer :

-   Code interne unique, désignation courte et longue.
-   Désignations multilingues si nécessaire.
-   Code-barres multiples (EAN/UPC ou code interne).
-   Références fabricant et références par fournisseur.
-   Famille, sous-famille, catégorie, marque, gamme et attributs.
-   Type : stockable, non stockable, service, consommable, composé, kit.
-   Unité de vente, unité d'achat et unité de stock avec coefficients de
    conversion.
-   Conditionnements, colisages et unités alternatives.
-   Poids, dimensions, volume et données logistiques.
-   Prix d'achat, prix de revient, prix de vente et historique
    tarifaire.
-   Taux de taxe, comptes ou codes d'imputation à transférer au système
    comptable.
-   Gestion par lot, numéro de série, date de péremption ou date de
    garantie.
-   Seuils minimum, maximum, sécurité et point de commande par dépôt.
-   Photo, fiche technique, notice et documents associés.
-   Statut, dates de validité et traçabilité des modifications.


Les articles composés doivent permettre une nomenclature simple de
composants et une règle de décomposition lors de la vente ou de la
préparation. La gestion de variantes (taille, couleur, modèle) doit être
prévue si activée.

prévoir un modèle d'import intéllégent

## 4.4 Référentiels complémentaires

-   Unités et conversions.
-   Familles et catégories.
-   Marques et fabricants.
-   Devises et taux de change.
-   Taxes et régimes fiscaux.
-   Modes et conditions de paiement.
-   Transporteurs et modes de livraison.
-   Entrepôts, dépôts, magasins, emplacements.
-   Motifs de remise, d'annulation, de retour et d'ajustement.
-   Catégories de prospects et de clients.
-   Sources commerciales et campagnes.
-   Banques, caisses et journaux de règlement.

------------------------------------------------------------------------

# 5. CRM et gestion de la relation client

## 5.1 Prospects et opportunités

Le CRM doit permettre de créer un prospect, enregistrer sa provenance,
son secteur, ses coordonnées, ses besoins, son potentiel, son
responsable et son historique.

Les opportunités doivent comporter : objet, client/prospect, montant
estimé, probabilité, date prévisionnelle de conclusion, étape
commerciale, concurrents, produits concernés, prochaine action et
responsable.

Pipeline paramétrable : nouveau, qualifié, analyse du besoin, offre en
préparation, offre transmise, négociation, gagné, perdu. Les étapes,
probabilités et motifs de perte doivent être configurables.

## 5.2 Activités commerciales

-   Agenda et tâches.
-   Appels, visites, réunions et comptes rendus.
-   E-mails et pièces jointes associés au dossier client.
-   Rappels et échéances.
-   Affectation d'activités à un collaborateur.
-   Historique chronologique du compte.
-   Planification de campagnes et listes de prospection (option).



------------------------------------------------------------------------

# 6. Gestion des ventes

## 6.1 Documents commerciaux

Le système doit gérer au minimum : - Devis / offre commerciale. - Pro
forma (si applicable). - Commande client. - Bon de préparation. - Bon de
livraison. - Facture et facture d'acompte. - Facture périodique ou de
regroupement. - Avoir total ou partiel. - Bon de retour. - Reçu /
quittance.

Chaque document doit posséder un numéro unique, une date, une société,
un client, une adresse, une devise, un statut, des lignes, des totaux,
les taxes, les conditions de règlement, les utilisateurs et les liens
vers les pièces précédentes et suivantes.

## 6.2 Cycle de transformation

Le logiciel doit permettre de convertir un devis accepté en commande,
une commande en livraison, une livraison en facture et une facture en
avoir selon les droits et les règles de gestion.

La transformation doit : - reprendre les lignes et données utiles ; -
autoriser une livraison ou facturation partielle ; - gérer les reliquats
; - éviter la double facturation d'une quantité déjà facturée ; -
conserver le lien entre documents ; - recalculer les montants selon les
règles définies ; - conserver une trace des changements manuels ; -
signaler les quantités restantes et les quantités déjà traitées.

## 6.3 Gestion des lignes

Une ligne de document comprend : article/service, description, quantité,
unité, prix unitaire, remise, taxe, montant HT, montant taxe, montant
TTC, dépôt de sortie, lot/série si requis, date de livraison,
commentaire et analytique éventuelle.

Le système doit supporter : - lignes d'articles, de services, de frais
et de commentaires ; - remises par ligne et remise globale ; - frais de
transport et frais annexes ; - acomptes ; - prix négociés ; - articles
gratuits ou promotionnels avec traçabilité ; - saisie de quantités
décimales selon l'unité ; - lignes de substitution ou équivalence si
paramétrées.

## 6.4 Contrôles commerciaux

Des contrôles doivent être déclenchés selon le paramétrage : - client
bloqué ou inactif ; - dépassement d'encours ; - tarif expiré ; - prix
nul ou inférieur au seuil ; - remise supérieure à la limite du profil
; - marge sous le seuil autorisé ; - stock insuffisant ; - adresse ou
condition obligatoire manquante ; - incohérence de taxe ou de devise.

Le comportement doit être paramétrable : avertissement, blocage, ou
autorisation exceptionnelle par un rôle habilité. Toute dérogation doit
être justifiée et auditée.

## 6.5 Retours et avoirs

Le retour doit être lié à la livraison ou à la facture d'origine lorsque
disponible. Il faut qualifier le motif, l'état du produit, le dépôt de
retour et la destination (remise en stock, quarantaine, rebut, retour
fournisseur). L'avoir peut être total ou partiel et doit reprendre les
références d'origine.

## 6.6 Facturation périodique

La solution doit permettre de regrouper les bons de livraison éligibles
par client, période, contrat ou critère. Un brouillard doit être
contrôlable avant validation définitive. Les documents facturés doivent
être marqués pour éviter une seconde facturation.

------------------------------------------------------------------------

# 7. Gestion des achats et approvisionnements

## 7.1 Cycle d'achat

Demande d'achat → Consultation / demande de prix (option) → Comparaison
des offres (option) → Commande fournisseur → Réception → Contrôle →
Facture fournisseur (ou interface) → Règlement.

## 7.2 Demandes et commandes fournisseurs

La commande doit gérer : fournisseur, adresse de livraison, dépôt
destinataire, devise, conditions d'achat, dates demandées et confirmées,
articles, quantités, prix, remises, taxes, frais, échéances et documents
joints.

La commande peut être générée : - manuellement ; - depuis une demande
d'achat validée ; - depuis un seuil de réapprovisionnement ; - depuis
les reliquats ; - depuis une commande client ou un besoin spécifique ; -
depuis une proposition automatique.

## 7.3 Réception fournisseur

La réception doit être possible avec ou sans commande préalable selon
les droits. Elle doit permettre la réception partielle, le contrôle
quantitatif et qualitatif, les écarts, les lots/séries, les dates de
péremption, la mise en quarantaine et la génération des reliquats.

La validation de réception génère le mouvement de stock correspondant.
Une réception non validée ne doit pas augmenter le stock disponible.

## 7.4 Contrôle facture fournisseur

Le système doit permettre le rapprochement commande / réception /
facture, au minimum sur les quantités et les prix. Les écarts doivent
être signalés et soumis à validation. L'intégration de la comptabilité
fournisseur peut être réalisée par API ou export.

## 7.5 Réapprovisionnement

Le moteur de réapprovisionnement doit calculer des propositions par
article et dépôt à partir de règles configurables : - stock minimum et
maximum ; - stock de sécurité ; - commandes clients non servies ; -
commandes fournisseurs en cours ; - consommation ou ventes historiques
; - prévisions et saisonnalité, si disponibles ; - délai fournisseur ; -
quantité minimale de commande ; - conditionnement et colisage.

Les propositions doivent être regroupées par fournisseur et
transformables en commandes après contrôle humain. Les calculs doivent
être explicables et consultables.

------------------------------------------------------------------------

# 8. Gestion des stocks et logistique

## 8.1 Principes

La gestion de stock doit être multi-dépôts, multi-magasins et
multi-emplacements. Chaque mouvement doit être daté, numéroté, lié à une
pièce d'origine, à un utilisateur et à un motif.

Les quantités doivent être distinguées : - stock physique ; - stock
réservé ; - stock disponible ; - stock en commande ; - stock en transit
; - stock bloqué / quarantaine.

Le calcul du stock disponible doit être défini explicitement par
paramétrage et rester cohérent sur tous les écrans.

## 8.2 Mouvements de stock

Types de mouvements : - réception fournisseur ; - livraison client ; -
retour client ; - retour fournisseur ; - transfert entre dépôts ; -
entrée ou sortie diverse ; - consommation / décomposition de kit ; -
ajustement d'inventaire ; - casse, perte, vol, péremption ; -
régularisation autorisée.

Les mouvements validés sont non supprimables. Une correction doit passer
par un mouvement inverse ou une régularisation documentée.

## 8.3 Transferts inter-dépôts

Le transfert doit suivre les statuts : brouillon, demandé, validé,
préparé, expédié, reçu partiellement, reçu, clôturé ou annulé. Il doit
gérer les quantités expédiées et reçues, les écarts, le stock en transit
et les confirmations de réception.

## 8.4 Inventaires

-   Inventaire global, tournant ou ciblé.
-   Inventaire par dépôt, emplacement, famille ou sélection d'articles.
-   Gel des mouvements ou prise en compte des mouvements pendant
    inventaire selon le mode choisi.
-   Comptage manuel ou par lecteur de code-barres.
-   Comptage en aveugle en option.
-   Double comptage en cas d'écart supérieur au seuil.
-   Validation par responsable.
-   Génération automatique des écarts et mouvements de régularisation.
-   Historique des inventaires et états de valorisation.

## 8.5 Lots, séries et péremption

Pour les articles concernés, la solution doit gérer le numéro de lot,
numéro de série, date de fabrication, date de péremption, fournisseur,
garantie, traçabilité des entrées et sorties. Les règles FEFO/FIFO ou
autres règles de prélèvement doivent être paramétrables selon le métier.

## 8.6 Préparation et expédition

La préparation de commande doit permettre l'édition d'une liste de
picking, la préparation par dépôt, l'identification des articles par
code-barres, le contrôle des quantités, la gestion des colis et la
validation de l'expédition. La livraison doit être liée au transporteur,
au suivi et à la preuve de livraison si cette fonction est activée.

------------------------------------------------------------------------

# 9. Tarification, remises et promotions

## 9.1 Gestion des tarifs

Le système doit gérer plusieurs listes de prix selon : - client ou
groupe de clients ; - catégorie de clients ; - société, magasin ou canal
de vente ; - article, famille ou marque ; - devise ; - quantité ou
tranche ; - date de début et date de fin ; - fournisseur ou condition
d'achat.

Les prix futurs doivent pouvoir être préparés et activés à une date
donnée. L'historique des tarifs doit être conservé.

## 9.2 Moteur de détermination du prix

L'ordre de priorité entre tarif client, tarif groupe, tarif standard,
promotion et prix exceptionnel doit être défini par configuration. Le
moteur doit restituer le prix appliqué et sa provenance.

## 9.3 Remises et promotions

-   Remise en pourcentage ou en valeur.
-   Remise par ligne ou globale.
-   Remise quantitative.
-   Promotion sur période.
-   Prix promotionnel par article ou famille.
-   Remise conditionnée à un volume ou panier.
-   Promotions cumulables ou non cumulables.
-   Plafonds par rôle et seuil de marge.

Chaque remise manuelle doit être tracée avec auteur, date, motif et
éventuelle validation.

------------------------------------------------------------------------

# 10. Facturation, règlements et recouvrement

## 10.1 Facturation

La facturation doit calculer les montants HT, taxes et TTC, gérer les
arrondis, les acomptes, les échéances, les frais, les retenues ou autres
règles fiscales si elles sont applicables au pays et à l'entreprise.

Les modèles de facture doivent être personnalisables et inclure les
mentions légales définies par le client. Le système doit permettre
l'impression PDF, l'envoi par e-mail et le téléchargement sécurisé.

Les obligations fiscales, la numérotation légale, la facturation
électronique et les formats réglementaires doivent faire l'objet d'un
paramétrage spécifique validé par le client et son conseil
comptable/fiscal.

## 10.2 Échéanciers

Les échéances sont calculées selon les conditions de règlement :
comptant, à X jours, fin de mois, plusieurs échéances, acompte et solde.
Le système doit afficher le montant initial, le montant réglé, le reste
dû, la date d'échéance et le retard.

## 10.3 Règlements

Modes de règlement paramétrables : espèces, chèque, virement, carte,
prélèvement, paiement en ligne, compensation ou autre mode local. Un
règlement peut couvrir plusieurs factures ; une facture peut recevoir
plusieurs règlements. Les règlements partiels et avances non affectées
doivent être gérés.

Le système doit gérer les trop-perçus, les remboursements, les rejets,
les annulations contrôlées et l'affectation/désaffectation avec
traçabilité.

## 10.4 Recouvrement

-   Liste des factures échues et à échéance.
-   Balance âgée par client.
-   Relances selon niveaux et délais paramétrables.
-   Modèles de courriers et e-mails.
-   Historique des relances et promesses de paiement.
-   Gestion des litiges et motifs de suspension.
-   Alertes en cas de dépassement d'encours.
-   Tableau des créances par commercial, agence et société.

## 10.5 Trésorerie commerciale

Suivi des caisses, banques et remises en banque. Le rapprochement
bancaire avancé et la comptabilité complète sont hors périmètre sauf
activation d'un module ou d'une interface dédiée.

------------------------------------------------------------------------

# 11. Module caisse et point de vente (option)

## 11.1 Fonctions de caisse

-   Ouverture de caisse avec identification du caissier.
-   Fond de caisse fixe ou variable.
-   Affectation d'un tiroir à un poste ou à un caissier.
-   Vente comptoir et vente nominative.
-   Recherche et scan code-barres.
-   Mise en attente et reprise de tickets.
-   Remises, annulations et retours contrôlés.
-   Paiement multi-règlements sur un même ticket.
-   Calcul du rendu monnaie.
-   Impression ticket et facturette.
-   Décaissements et dépenses de caisse autorisés.
-   Clôture, comptage et calcul des écarts.
-   Historique des clôtures et anomalies.

## 11.2 Coffre et mouvements

Gestion des apports, retraits, remises en banque, transferts entre
caisses et coffre, suivi des chèques en attente de remise et mouvements
multibanques selon le périmètre retenu.

## 11.3 Fidélité

-   Cartes de fidélité client.
-   Attribution de points selon montant, famille, passage ou campagne.
-   Bonus paramétrables.
-   Conversion des points en remise ou cadeau.
-   Chèques cadeaux numérotés.
-   Historique des points acquis et consommés.
-   Contrôles anti-abus et traçabilité.

## 11.4 Périphériques

L'application Web doit prévoir une couche d'intégration pour les
lecteurs code-barres, imprimantes tickets, tiroirs-caisses, afficheurs
clients et terminaux de paiement. Les périphériques nécessitant un accès
local au poste peuvent nécessiter un agent local sécurisé ou un
connecteur certifié ; cette contrainte doit être validée pendant la
conception technique.

------------------------------------------------------------------------

# 12. Commerciaux, représentants et commissions

La solution doit gérer les commerciaux internes et représentants, leur
rattachement aux clients, territoires, équipes et objectifs.

Les commissions doivent être paramétrables selon : - chiffre d'affaires
facturé ou encaissé ; - marge réalisée ; - famille ou article ; - taux
fixe ou progressif ; - période ; - commercial principal et apporteur ; -
annulation, avoir et impayé.

Le système doit produire un état de calcul détaillé, explicable et
validable avant export ou paiement.

------------------------------------------------------------------------

# 13. Tableaux de bord, statistiques et éditions

## 13.1 Tableaux de bord

Les tableaux de bord doivent être personnalisables par rôle,
utilisateur, société et période. Indicateurs minimaux : - CA HT/TTC par
période ; - évolution du CA et comparaison N/N-1 ; - ventes par client,
article, famille, commercial et site ; - marge brute et taux de marge
; - panier moyen et quantité moyenne ; - top clients et top articles ; -
devis émis, taux de transformation et opportunités ; - commandes en
attente et reliquats ; - livraisons à effectuer ; - achats par
fournisseur ; - stock disponible, valeur de stock et rotation ; -
ruptures et surstocks ; - factures échues et balance âgée ; - règlements
reçus et reste à encaisser ; - écarts de caisse si module activé.

## 13.2 Générateur d'états

Un outil d'édition doit permettre aux utilisateurs habilités de filtrer,
grouper, trier et sélectionner les champs autorisés, sauvegarder les
vues, exporter les résultats et générer des états PDF.

Exports : CSV et XLSX au minimum ; XML ou JSON selon besoins
d'intégration. Les données personnelles ou financières doivent rester
soumises aux permissions.

## 13.3 Recherche

Recherche globale sur les tiers, articles, documents, références,
numéros de série et transactions. Les résultats doivent respecter les
droits d'accès et permettre l'ouverture directe du dossier.

------------------------------------------------------------------------

# 14. Workflows, automatisation et notifications

## 14.1 Moteur de workflow

Le moteur doit permettre de définir des circuits selon le type de
document, le montant, la marge, la remise, le site, la famille ou toute
règle métier configurée.

États possibles : brouillon, soumis, en attente, approuvé, rejeté, à
corriger, validé, exécuté, clôturé, annulé. Les transitions autorisées
doivent être contrôlées par rôle et condition.

## 14.2 Exemples de règles

-   Validation d'une remise au-delà d'un seuil.
-   Validation d'une commande au-delà d'un montant.
-   Blocage ou approbation en cas de dépassement d'encours.
-   Approbation d'un ajustement de stock.
-   Validation d'un écart de réception.
-   Alerte de rupture et création d'une proposition d'achat.
-   Relance automatique d'une facture échue.
-   Notification d'une commande en retard.
-   Alerte de marge inférieure au seuil.
-   Notification à l'équipe concernée lors d'un changement de statut.

## 14.3 Notifications

Canaux : notifications internes, e-mail et, si intégration disponible,
SMS ou messagerie. Les notifications doivent être configurables,
historisées et dédoublonnées. L'utilisateur doit pouvoir consulter ses
tâches, alertes et actions en attente.

------------------------------------------------------------------------

# 15. Gestion documentaire

Chaque fiche et chaque document commercial doit pouvoir recevoir des
pièces jointes : contrats, bons signés, preuves de livraison, fiches
techniques, correspondances et justificatifs.

Fonctions requises : - dépôt et téléchargement sécurisé ; - classement
par type et dossier ; - prévisualisation des formats courants ; -
contrôle des extensions et antivirus ; - versionnement si un document
est remplacé ; - droits d'accès hérités ou spécifiques ; - conservation
de la date, de l'auteur et du lien métier ; - recherche par métadonnées
; - politique de rétention et archivage.

Les documents générés par l'application doivent être conservés avec leur
référence et leur version. Une modification d'un document source ne doit
pas altérer silencieusement un document commercial déjà validé.

------------------------------------------------------------------------

# 16. Exigences techniques -- Architecture Full Web

## 16.1 Architecture logique

Architecture recommandée en trois couches :

1.  **Présentation :** interface Web responsive, accessible par
    navigateur.
2.  **Services applicatifs :** API, règles métier, workflows, calculs et
    orchestration.
3.  **Données :** base relationnelle, stockage documentaire, cache et
    journalisation.

Les règles métier ne doivent pas être implémentées uniquement dans le
navigateur. Toute opération sensible doit être recalculée et contrôlée
côté serveur.

## 16.2 Architecture applicative

Architecture modulaire orientée domaines métier, avec séparation claire
entre : - identité et autorisations ; - référentiels ; - CRM ; - ventes
; - achats ; - stocks ; - facturation et règlements ; - caisse ; -
reporting ; - intégrations.

Une architecture monolithe modulaire peut être retenue pour la première
version afin de réduire la complexité opérationnelle, avec des
interfaces internes stables permettant une évolution ultérieure vers des
services séparés si la charge ou l'organisation l'exige.

## 16.3 Technologies indicatives

Les technologies définitives seront arrêtées lors de la conception
détaillée. Une pile possible : - Frontend : React, Vue ou Angular avec
TypeScript. - Backend : Symfony/PHP, Java/Spring ou Node.js/NestJS. -
Base de données : PostgreSQL. - Cache et files de tâches : Redis et
moteur de queue adapté. - Stockage de documents : stockage objet
compatible S3 ou volume dédié sécurisé. - Reverse proxy : Nginx ou
Traefik. - Conteneurisation : Docker. - Documentation API :
OpenAPI/Swagger. - Observabilité : logs centralisés, métriques et
alertes.

Le choix doit privilégier la maintenabilité, la sécurité, les
compétences disponibles, le coût total et l'interopérabilité. Cette
liste constitue une recommandation et non une obligation de marque.

## 16.4 API et interopérabilité

L'application doit exposer des API REST versionnées, sécurisées et
documentées. Les API doivent permettre, selon habilitation : -
consultation et mise à jour des tiers ; - consultation des articles et
tarifs ; - création et consultation des documents ; - consultation des
stocks ; - saisie des règlements ; - récupération des états et
indicateurs ; - réception de notifications ou événements.

Exigences : - authentification OAuth2/OIDC ou mécanisme équivalent ; -
TLS obligatoire ; - contrôle des permissions par endpoint et par
ressource ; - pagination, filtres et tri ; - validation stricte des
entrées ; - idempotence pour les opérations de création sensibles ; -
limitation de débit ; - journalisation des appels ; - versionnement et
politique de dépréciation.

Les échanges asynchrones peuvent utiliser des webhooks ou une file de
messages pour les traitements différés.

## 16.5 Imports et exports

Imports CSV/XLSX avec assistant de mapping, contrôle de format,
prévisualisation, rapport d'erreurs et possibilité de reprise. Les
imports massifs doivent être exécutés en tâche de fond. Les imports ne
doivent pas écraser des données existantes sans règle explicite et
journalisation.

------------------------------------------------------------------------

# 17. Modèle de données -- Entités principales

Le modèle physique détaillé sera établi lors de la conception. Les
principales entités attendues sont :

  -----------------------------------------------------------------------
  Domaine                             Entités indicatives
  ----------------------------------- -----------------------------------
  Organisation                        Société, établissement, agence,
                                      magasin, dépôt, emplacement

  Sécurité                            Utilisateur, rôle, permission,
                                      périmètre, session

  Tiers                               Client, fournisseur, prospect,
                                      contact, adresse, groupe

  Catalogue                           Article, service, famille, unité,
                                      code-barres, variante

  Tarifs                              Liste tarifaire, ligne tarifaire,
                                      promotion, remise

  CRM                                 Opportunité, activité, campagne,
                                      tâche

  Ventes                              Devis, commande client, livraison,
                                      facture, avoir, ligne document

  Achats                              Demande d'achat, consultation,
                                      commande fournisseur, réception

  Stock                               Mouvement, solde, réservation,
                                      transfert, inventaire, lot, série

  Finance commerciale                 Échéance, règlement, affectation,
                                      caisse, banque

  Workflow                            Instance, étape, approbation,
                                      transition, commentaire

  Documents                           Fichier, version, métadonnée, lien
                                      métier

  Audit                               Événement, acteur, date, action,
                                      ancienne valeur, nouvelle valeur
  -----------------------------------------------------------------------

Les documents commerciaux doivent être historisés. Les lignes doivent
conserver les valeurs appliquées au moment de la validation
(désignation, prix, taxe, remise, unité), même si la fiche article
évolue par la suite.

------------------------------------------------------------------------

# 18. Règles de gestion critiques

1.  Un document validé ne peut pas être supprimé physiquement par un
    utilisateur métier.
2.  Toute annulation doit porter un motif, un auteur, une date et une
    référence.
3.  Les numéros de documents validés sont uniques dans leur périmètre de
    numérotation.
4.  Une quantité livrée ou facturée ne peut pas dépasser la quantité
    autorisée, sauf dérogation explicite.
5.  Le stock ne doit être mouvementé qu'à l'étape définie par le
    workflow du document.
6.  Les réservations et libérations de stock doivent être atomiques afin
    d'éviter les doubles allocations.
7.  Un règlement doit être affecté de façon à empêcher les doubles
    imputations.
8.  Les changements de prix, remises et taxes doivent être traçables.
9.  Les opérations multi-sociétés doivent contrôler l'entité juridique
    et les droits.
10. Les dates et heures sont stockées de manière cohérente et affichées
    selon le fuseau configuré.
11. Les calculs monétaires utilisent une précision définie et des règles
    d'arrondi documentées.
12. Les traitements concurrents doivent empêcher les validations
    incohérentes.
13. Les données d'un client portail ne doivent jamais être accessibles à
    un autre client.
14. Les exports doivent respecter le périmètre de données autorisé.

------------------------------------------------------------------------

# 19. Sécurité et conformité

## 19.1 Authentification

-   Connexion sécurisée par identifiant et mot de passe.
-   Politique de robustesse et stockage par hachage adapté.
-   Réinitialisation sécurisée du mot de passe.
-   MFA activable et recommandé pour les profils sensibles.
-   Expiration et révocation des sessions.
-   Protection contre les tentatives répétées.
-   SSO via OIDC/LDAP/Active Directory en option.

## 19.2 Autorisation

Contrôle d'accès côté serveur pour chaque action et chaque ressource.
Les droits d'interface ne constituent jamais une protection suffisante.
Les accès externes doivent être isolés des espaces internes.

## 19.3 Protection des données

-   HTTPS/TLS obligatoire.
-   Chiffrement des sauvegardes et des supports sensibles.
-   Secrets hors du code source.
-   Protection contre les injections, XSS, CSRF et attaques courantes.
-   Contrôle des fichiers téléversés.
-   Masquage des données sensibles dans les journaux.
-   Politique de conservation et suppression conforme au droit
    applicable.
-   Journal d'audit non modifiable par les utilisateurs ordinaires.

## 19.4 Audit

Journaliser au minimum : connexion, échec de connexion, création,
modification, validation, annulation, export, changement de droits,
changement de tarif, mouvement de stock, règlement, clôture de caisse et
dérogation. L'audit doit permettre de retrouver l'utilisateur,
l'horodatage, l'objet et le résultat de l'action.

## 19.5 Conformité réglementaire

Les exigences fiscales, comptables, de protection des données, de
facturation électronique et de conservation légale doivent être validées
pour chaque pays d'exploitation. Le logiciel doit permettre le
paramétrage des mentions et formats requis sans prétendre être conforme
à une réglementation non spécifiée.

------------------------------------------------------------------------

# 20. Performance, disponibilité et capacité

Les valeurs ci-dessous sont des objectifs initiaux à confirmer après
estimation de charge et tests de performance.

  -----------------------------------------------------------------------
  Indicateur                          Objectif initial
  ----------------------------------- -----------------------------------
  Temps de réponse des écrans         95 % des requêtes sous 2 secondes
  courants                            en charge nominale

  Recherche simple                    Sous 2 secondes sur le périmètre
                                      nominal

  Validation d'une pièce standard     Sous 3 secondes hors traitements
                                      externes

  Disponibilité mensuelle cible       99,5 % hors maintenance planifiée

  Utilisateurs simultanés             À dimensionner selon le nombre
                                      contractuel

  Sauvegarde                          Quotidienne au minimum, complétée
                                      par journaux selon RPO

  Reprise après incident              RTO/RPO définis contractuellement

  Responsive                          PC, tablette et smartphone récents
  -----------------------------------------------------------------------

Les tests de charge doivent simuler les connexions simultanées, la
consultation de listes, les recherches, les validations de documents,
les mouvements de stock et les exports.

------------------------------------------------------------------------

# 21. Sauvegarde, continuité et exploitation

## 21.1 Sauvegardes

-   Sauvegarde automatisée de la base de données.
-   Sauvegarde du stockage documentaire.
-   Chiffrement et séparation des sauvegardes de l'environnement de
    production.
-   Rétention quotidienne, hebdomadaire et mensuelle à définir.
-   Vérification automatique des sauvegardes.
-   Tests périodiques de restauration.
-   Journal des opérations de sauvegarde.

## 21.2 Continuité

Le plan de reprise doit définir : - RPO : perte maximale de données
admissible ; - RTO : délai maximal de remise en service ; -
responsabilités et procédure de bascule ; - restauration de la base et
des documents ; - tests de reprise ; - communication aux utilisateurs.

La haute disponibilité (réplication, redondance applicative, base de
données en HA) est une option d'architecture à dimensionner selon le SLA
attendu.

## 21.3 Supervision

Surveiller la disponibilité HTTP, CPU, mémoire, stockage, base de
données, files de tâches, erreurs applicatives, certificats TLS,
sauvegardes et intégrations externes. Les alertes doivent être
transmises à l'équipe d'exploitation.

## 21.4 Environnements

Prévoir des environnements distincts : développement, test/recette,
préproduction et production. Les déploiements doivent être versionnés,
documentés et réversibles. Les données réelles ne doivent pas être
copiées en environnement non sécurisé sans anonymisation.

------------------------------------------------------------------------

# 22. Ergonomie et expérience utilisateur

-   Interface cohérente et homogène entre modules.
-   Menu configurable selon rôle.
-   Tableaux avec filtres, tri, pagination et colonnes personnalisables.
-   Actions rapides depuis les listes et fiches.
-   Recherche globale.
-   Formulaires avec validation et messages explicites.
-   Sauvegarde brouillon lorsque pertinente.
-   Confirmation des actions irréversibles.
-   Indication visible des statuts et alertes.
-   Navigation depuis une statistique vers les pièces justificatives
    (drill-down).
-   Adaptation tactile pour les écrans de caisse et les tablettes.
-   Accessibilité clavier et contrastes lisibles.

------------------------------------------------------------------------

# 23. Exigences de tests et recette

## 23.1 Tests à réaliser

-   Tests unitaires des calculs et règles métier.
-   Tests d'intégration entre ventes, stocks, achats et règlements.
-   Tests API et sécurité.
-   Tests de non-régression.
-   Tests multi-utilisateurs et concurrence.
-   Tests de charge.
-   Tests de sauvegarde et restauration.
-   Tests sur navigateurs et terminaux cibles.
-   Tests des périphériques de caisse si le module est retenu.

## 23.2 Scénarios de recette métier minimaux

1.  Créer un client et ses adresses.
2.  Créer un article stockable avec plusieurs codes-barres.
3.  Définir un tarif client et une promotion datée.
4.  Créer un devis et le transformer en commande.
5.  Contrôler le dépassement d'encours.
6.  Réserver du stock à la commande.
7.  Préparer une livraison partielle.
8.  Générer le reliquat et livrer le solde.
9.  Facturer les livraisons sans double facturation.
10. Enregistrer un règlement partiel puis solder la facture.
11. Générer une relance d'impayé.
12. Créer une commande fournisseur et réceptionner partiellement.
13. Contrôler l'écart de réception.
14. Réaliser un transfert entre dépôts.
15. Réaliser un inventaire et valider les écarts.
16. Annuler une opération par un mouvement correctif.
17. Vérifier les droits d'un commercial limité à son portefeuille.
18. Vérifier l'étanchéité du portail client.
19. Exporter un état et contrôler les droits.
20. Vérifier l'audit d'une modification tarifaire.

## 23.3 Critères d'acceptation

Une fonctionnalité est acceptée lorsque : - les règles de gestion
validées sont respectées ; - les droits et restrictions sont appliqués
côté serveur ; - les données générées sont cohérentes entre modules ; -
les erreurs sont explicites et journalisées ; - les scénarios de recette
associés passent ; - la documentation utilisateur et technique est
disponible ; - aucun défaut bloquant ou critique n'est ouvert.

------------------------------------------------------------------------

# 24. Livrables attendus

Le prestataire ou l'équipe de réalisation doit fournir :

1.  Dossier d'architecture technique.
2.  Spécifications fonctionnelles détaillées par module.
3.  Modèle conceptuel et physique des données.
4.  Maquettes UX/UI et parcours utilisateurs.
5.  Code source et scripts de déploiement.
6.  Documentation des API.
7.  Scripts de migration et d'initialisation.
8.  Plan et rapports de tests.
9.  Procès-verbal de recette.
10. Documentation d'installation et d'exploitation.
11. Guide administrateur.
12. Guide utilisateur par profil.
13. Plan de sauvegarde et de reprise.
14. Procédure de mise à jour et de retour arrière.
15. Formation des administrateurs et utilisateurs clés.

------------------------------------------------------------------------

# 25. Découpage recommandé en lots

  -----------------------------------------------------------------------
  Lot                     Contenu                 Priorité
  ----------------------- ----------------------- -----------------------
  Lot 1                   Socle technique,        Critique
                          authentification,       
                          rôles, sociétés et      
                          référentiels            

  Lot 2                   Clients, fournisseurs,  Critique
                          articles, tarifs et CRM 
                          de base                 

  Lot 3                   Devis, commandes        Critique
                          clients, livraisons,    
                          factures et avoirs      

  Lot 4                   Achats, commandes       Critique
                          fournisseurs et         
                          réceptions              

  Lot 5                   Stocks, multi-dépôts,   Critique
                          transferts, inventaires 
                          et lots/séries          

  Lot 6                   Règlements, échéances,  Haute
                          encours et recouvrement 

  Lot 7                   Tableaux de bord,       Haute
                          statistiques, éditions  
                          et exports              

  Lot 8                   Workflows,              Haute
                          notifications,          
                          documents et API        
                          avancées                

  Lot 9                   Caisse, fidélité et     Option
                          multi-magasins          

  Lot 10                  Portails                Option
                          clients/fournisseurs et 
                          connecteurs externes    
  -----------------------------------------------------------------------

------------------------------------------------------------------------

# 26. Points à arbitrer avant le lancement

Les décisions ci-dessous doivent être consignées dans un dossier de
cadrage signé :

1.  Nombre de sociétés, établissements, magasins et dépôts.
2.  Nombre d'utilisateurs nominatifs et simultanés.
3.  Nombre d'articles, clients, fournisseurs et documents historiques.
4.  Activité principale : négoce, distribution, détail, services ou
    modèle mixte.
5.  Gestion des variantes, lots, séries, péremptions et nomenclatures.
6.  Politique de valorisation du stock : FIFO, CUMP ou autre méthode
    validée.
7.  Autorisation ou interdiction du stock négatif.
8.  Gestion des devises et taux de change.
9.  Régimes fiscaux et pays d'exploitation.
10. Règles de facturation et exigences de facturation électronique.
11. Seuils de remise, marge et encours.
12. Circuits de validation et délégations.
13. Gestion de caisse et périphériques attendus.
14. Intégration comptable : logiciel cible, format, fréquence et sens
    des échanges.
15. Hébergement SaaS, Cloud privé ou On-Premise.
16. SLA, haute disponibilité, RPO et RTO.
17. Portail client/fournisseur et fonctions mobiles.
18. Reprise de données et qualité des fichiers sources.

------------------------------------------------------------------------

# 27. Matrice de traçabilité avec les documents de référence

Cette matrice indique les inspirations fonctionnelles identifiées dans
les plaquettes fournies. Elle ne signifie pas que les logiciels cités
possèdent exactement toutes les exigences de ce cahier des charges.

  -----------------------------------------------------------------------
  Domaine                 Éléments observés dans  Traduction dans le
                          les documents           présent cahier
  ----------------------- ----------------------- -----------------------
  PROGMAG G5              Encaissement,           Sections 8, 9, 11 et 13
                          ouverture/clôture,      
                          multi-règlement,        
                          fidélité, stocks,       
                          réapprovisionnement,    
                          multimagasin,           
                          codes-barres et         
                          statistiques            

  Sage 50cloud Ciel       Prospects, clients,     Sections 4 à 10 et 13
                          fournisseurs, achats,   
                          ventes, devis,          
                          factures, règlements,   
                          relances, stocks        
                          multi-dépôts, tableaux  
                          de bord et intégration  
                          bureautique/comptable   

  Actricity               Application 100 % Web,  Sections 2, 14 à 17 et
                          responsive, rôles,      20 à 22
                          portail externe,        
                          mobilité, workflow,     
                          documents,              
                          communication,          
                          indicateurs, API et     
                          hébergement             
                          Cloud/On-Premise        

  Sage Apinégoce          Chaîne achats/ventes,   Sections 6 à 10 et 17
                          transferts de pièces,   
                          stocks, inventaires,    
                          reliquats,              
                          multi-dépôts,           
                          lots/séries, tiers      
                          payeurs et transfert    
                          comptable               

  SIMAX                   Paramétrage No Code,    Sections 14, 16 et 22
                          droits, alertes,        
                          automatisation,         
                          éditions, statistiques, 
                          interfaçage, Web/SaaS,  
                          mobile et métiers       
                          négoce/retail           
  -----------------------------------------------------------------------


------------------------------------------------------------------------

# 28. Conclusion

La solution attendue est une plateforme de gestion commerciale Full Web
intégrée, sécurisée, modulaire et évolutive. Elle doit couvrir les
processus de vente, d'achat, de stock, de facturation et de règlement
dans un référentiel commun, tout en assurant la traçabilité des
opérations et la maîtrise des habilitations.

La réussite du projet dépendra particulièrement de la validation
préalable des règles métier structurantes : transformation des pièces,
réservation et valorisation des stocks, tarification, encours clients,
fiscalité, workflows et intégration comptable. Ces règles doivent être
formalisées avant le développement afin d'éviter les divergences entre
modules.

**Fin du document.**
