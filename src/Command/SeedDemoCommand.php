<?php

namespace App\Command;

use App\Entity\Activity;
use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\CompanyMembership;
use App\Entity\Opportunity;
use App\Entity\PriceRule;
use App\Entity\Product;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Service\DocumentService;
use App\Service\PaymentService;
use App\Service\PriceResolver;
use App\Service\StockService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(name: 'app:seed-demo', description: 'Initialise la base et charge un jeu de données de démonstration complet')]
class SeedDemoCommand extends Command
{
    /** @var array<string, User> */
    private array $users = [];
    /** @var array<string, ThirdParty> */
    private array $thirdParties = [];
    /** @var array<string, Product> */
    private array $products = [];
    /** @var array<string, Warehouse> */
    private array $warehouses = [];
    private Company $company;
    private \DateTimeImmutable $today;
    private SymfonyStyle $io;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly DocumentService $documents,
        private readonly StockService $stock,
        private readonly PaymentService $payments,
        private readonly PriceResolver $prices,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('reset', null, InputOption::VALUE_NONE, 'Supprime et recrée le schéma avant de charger les données');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);
        $this->today = new \DateTimeImmutable('today');
        $reset = (bool) $input->getOption('reset');
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool = new SchemaTool($this->em);
        $tablesExist = $this->em->getConnection()->createSchemaManager()->tablesExist(['company']);

        if ($reset) {
            $tool->dropSchema($metadata);
            $tool->createSchema($metadata);
            $this->em->clear();
        } elseif (!$tablesExist) {
            $tool->createSchema($metadata);
            $this->em->clear();
        } elseif ((int) $this->em->getRepository(Company::class)->count([]) > 0) {
            $this->io->warning('La base contient déjà des données. Utilisez --reset pour les remplacer.');

            return Command::SUCCESS;
        }

        $this->seedCompanyAndUsers();
        $this->seedWarehouses();
        $this->seedThirdParties();
        $this->seedProducts();
        $this->seedPriceRules();
        $this->seedInitialStock();
        $this->seedCrm();
        $this->seedPurchases();
        $this->seedSales();
        $this->seedExtraActivities();

        $this->io->newLine();
        $this->io->success('Données de démonstration ONE FACT chargées.');
        $this->io->table(['Profil', 'E-mail', 'Mot de passe'], [
            ['Administrateur', 'admin@onefact.app', 'Admin123!'],
            ['Direction', 'direction@onefact.app', 'Demo123!'],
            ['Commercial', 'commercial@onefact.app', 'Demo123!'],
            ['Achats', 'achat@onefact.app', 'Demo123!'],
            ['Stock', 'stock@onefact.app', 'Demo123!'],
            ['Facturation', 'facturier@onefact.app', 'Demo123!'],
        ]);
        $this->io->writeln('Jeton API admin : <info>'.$this->users['admin']->apiToken.'</info>');

        return Command::SUCCESS;
    }

    private function seedCompanyAndUsers(): void
    {
        $company = new Company();
        $company->name = 'ONE FACT';
        $company->code = 'ONEFACT';
        $company->legalForm = 'SAS';
        $company->taxId = 'FR 84 912 456 789';
        $company->email = 'contact@onefact.app';
        $company->phone = '+33 1 84 80 12 34';
        $company->address = '24 rue de l’Innovation';
        $company->city = 'Paris';
        $company->postalCode = '75009';
        $company->country = 'France';
        $company->currency = 'EUR';
        $company->defaultTaxRate = '20.00';
        $company->roundingMode = 'half_up';
        $company->amountDecimals = 2;
        $company->logo = 'onefact-demo.png';
        $company->invoiceFooter = "ONE FACT SAS — 24 rue de l’Innovation, 75009 Paris — TVA FR 84 912 456 789 — SAS au capital de 50 000 €.\nPaiement par virement IBAN FR76 3000 6000 0112 3456 7890 189 — BIC BNPAFRPPXXX. Pénalités de retard : 3 fois le taux d’intérêt légal. Indemnité forfaitaire de recouvrement : 40 €.";
        $this->em->persist($company);
        $this->em->flush();
        $this->company = $company;

        $definitions = [
            ['admin', 'Sarah Benali', 'admin@onefact.app', 'Admin123!', '#3b5bfd', 'of_live_demo_admin_7f3a9c2e1b4d'],
            ['direction', 'Karim Haddad', 'direction@onefact.app', 'Demo123!', '#0f766e', 'of_live_demo_direction_4c8e2a6f9d10'],
            ['commercial', 'Léa Martin', 'commercial@onefact.app', 'Demo123!', '#7c3aed', 'of_live_demo_commercial_9b2d5f7a1c30'],
            ['achat', 'Thomas Dubois', 'achat@onefact.app', 'Demo123!', '#c2410c', 'of_live_demo_achat_6e1f8b3c4a50'],
            ['stock', 'Yanis Moreau', 'stock@onefact.app', 'Demo123!', '#0369a1', 'of_live_demo_stock_2d7a9e5c8b60'],
            ['facturier', 'Camille Laurent', 'facturier@onefact.app', 'Demo123!', '#be185d', 'of_live_demo_finance_5a3c1e9d7f70'],
        ];
        foreach ($definitions as [$role, $name, $email, $plain, $color, $token]) {
            $user = new User();
            $user->name = $name;
            $user->email = $email;
            $user->company = $company;
            $user->setRole($role);
            $user->color = $color;
            $user->apiToken = $token;
            $user->password = $this->hasher->hashPassword($user, $plain);
            $this->em->persist($user);
            $this->users[$role] = $user;

            // Adhésion explicite à la société de démonstration (rôle effectif = rôle primaire).
            $membership = new CompanyMembership();
            $membership->user = $user;
            $membership->company = $company;
            $membership->role = $role;
            $membership->active = true;
            $this->em->persist($membership);
        }
        $this->em->flush();
    }

    private function seedWarehouses(): void
    {
        $definitions = [
            ['DEP-PAR', 'Dépôt central Paris', 'Paris', 'depot'],
            ['MAG-LYO', 'Magasin Lyon Part-Dieu', 'Lyon', 'magasin'],
            ['DEP-SUD', 'Dépôt Sud Marseille', 'Marseille', 'depot'],
        ];
        foreach ($definitions as [$code, $name, $city, $type]) {
            $warehouse = new Warehouse();
            $warehouse->company = $this->company;
            $warehouse->code = $code;
            $warehouse->name = $name;
            $warehouse->city = $city;
            $warehouse->type = $type;
            $this->em->persist($warehouse);
            $this->warehouses[$code] = $warehouse;
        }
        $this->em->flush();
    }

    private function seedThirdParties(): void
    {
        $commercial = $this->users['commercial'];
        $achat = $this->users['achat'];
        $customers = [
            ['CL-0001', 'Atelier Lumière SAS', 'customer', 'active', '24 rue des Archives', '75004', 'Paris', 'contact@atelier-lumiere.fr', '01 42 77 18 20', 'Claire Fontaine', 'PME', 'Grand compte', 25000, 30, 2.0, 'Recommandation', 'Équipement des espaces créatifs et bureaux du nouveau siège.'],
            ['CL-0002', 'Maison Verte & Co', 'customer', 'active', '8 quai Saint-Antoine', '69002', 'Lyon', 'achats@maisonverte.fr', '04 72 40 11 52', 'Julien Perrin', 'ETI', 'Premium', 12000, 45, 0.0, 'Site web', 'Client fidèle, commandes trimestrielles de fournitures et mobilier.'],
            ['CL-0003', 'TechnoSolar Industries', 'customer', 'active', '12 avenue de la Défense', '92400', 'Courbevoie', 'services.generaux@technosolar.fr', '01 47 76 88 90', 'Nadia Cherif', 'Grand compte', 'Stratégique', 60000, 30, 3.0, 'Salon', 'Renouvellement du parc de bureaux et salles de réunion prévu ce trimestre.'],
            ['CL-0004', 'Bistrot du Port', 'customer', 'active', '2 quai du Port', '13002', 'Marseille', 'gerance@bistrotdimport.fr', '04 91 55 02 14', 'Marc Delorme', 'TPE', 'Local', 5000, 15, 0.0, 'Prospection', 'Aménagement de la terrasse et de la salle.'],
            ['CL-0005', 'Clinique Saint-Clair', 'customer', 'active', '45 avenue de la Mer', '34070', 'Montpellier', 'direction@clinique-saintclair.fr', '04 67 22 45 45', 'Dr Hélène Roux', 'Grand compte', 'Stratégique', 40000, 45, 0.0, 'Recommandation', 'Équipement des bureaux administratifs et contrat de maintenance.'],
            ['CL-0006', 'Studio Nova Design', 'customer', 'active', '18 rue Notre-Dame', '33000', 'Bordeaux', 'hello@studionova.fr', '05 56 44 23 10', 'Emma Legrand', 'PME', 'Créatif', 8000, 30, 0.0, 'Réseau social', 'Studio de création, besoins réguliers en mobilier design.'],
            ['CL-0007', 'Hôtel des Alpes', 'customer', 'active', '10 route du Lac', '74000', 'Annecy', 'reception@hoteldesalpes.fr', '04 50 45 66 77', 'Antoine Berger', 'PME', 'Premium', 20000, 30, 0.0, 'Site web', 'Rénovation des chambres et des espaces seminaristes.'],
            ['CL-0008', 'Saveurs & Traditions', 'customer', 'blocked', '5 place du Marché', '37000', 'Tours', 'compta@saveurs-traditions.fr', '02 47 20 15 80', 'Sophie Garnier', 'TPE', 'Local', 3000, 30, 0.0, 'Prospection', 'Compte bloqué : facture impayée en cours de régularisation.'],
            ['CL-0009', 'Résidence Les Cèdres', 'customer', 'active', '30 allée des Cèdres', '44000', 'Nantes', 'gestion@residence-cedres.fr', '02 40 12 34 56', 'François Leclerc', 'PME', 'Premium', 15000, 30, 0.0, 'Recommandation', 'Équipement des espaces communs.'],
            ['CL-0010', 'Sport Factory', 'customer', 'active', '3 rue du Stade', '59000', 'Lille', 'direction@sportfactory.fr', '03 20 55 44 33', 'Mehdi Bensaïd', 'PME', 'Local', 10000, 30, 0.0, 'Salon', 'Salle de sport et espace boutique.'],
            ['PR-0001', 'Cabinet Horizon Conseil', 'prospect', 'prospect', '22 rue de la République', '76000', 'Rouen', 'contact@horizon-conseil.fr', '02 35 10 20 30', 'Isabelle Morel', 'PME', 'Services', 0, 30, 0.0, 'Recommandation', 'Prospect chaud : projet de réaménagement des bureaux.'],
            ['PR-0002', 'Green Logistics SAS', 'prospect', 'prospect', '7 parc de la Plaine', '93420', 'Villepinte', 'projets@greenlogistics.fr', '01 48 60 74 12', 'Youssef Amrani', 'ETI', 'Stratégique', 0, 30, 0.0, 'Site web', 'Projet de équipement des espaces de formation.'],
            ['PR-0003', 'Boutique Ô Naturel', 'prospect', 'prospect', '14 rue Nationale', '59800', 'Lille', 'bonjour@onaturel.fr', '03 20 12 30 45', 'Chloé Dupont', 'TPE', 'Local', 0, 30, 0.0, 'Salon', 'Premier contact au salon professionnel.'],
            ['PR-0004', 'Groupe Alimentaire Aroma', 'prospect', 'prospect', '1 avenue des Saveurs', '21000', 'Dijon', 'projets@aroma-groupe.fr', '03 80 40 50 60', 'Olivier Simon', 'ETI', 'Stratégique', 0, 30, 0.0, 'Appel entrant', 'Demande d’information sur les offres mobilier et services.'],
        ];
        foreach ($customers as $c) {
            $tp = new ThirdParty();
            $tp->company = $this->company;
            $tp->code = $c[0];
            $tp->name = $c[1];
            $tp->type = $c[2];
            $tp->status = $c[3];
            $tp->address = $c[4];
            $tp->postalCode = $c[5];
            $tp->city = $c[6];
            $tp->country = 'France';
            $tp->email = $c[7];
            $tp->phone = $c[8];
            $tp->contactName = $c[9];
            $tp->category = $c[10];
            $tp->segment = $c[11];
            $tp->creditLimit = number_format($c[12], 2, '.', '');
            $tp->paymentTerms = $c[13];
            $tp->discountPercent = number_format($c[14], 2, '.', '');
            $tp->source = $c[15];
            $tp->notes = $c[16];
            $tp->owner = $commercial;
            $tp->taxId = 'FR '.random_int(10, 99).' '.random_int(100000000, 999999999);
            $this->em->persist($tp);
            $this->thirdParties[$tp->code] = $tp;
        }

        $suppliers = [
            ['FR-0001', 'NordicTech Distribution', '12 rue de la Fonderie', '59000', 'Lille', 'commandes@nordictech.fr', '03 20 88 77 66', 'Paul Mercier', 30],
            ['FR-0002', 'Ateliers du Meuble Français', 'ZA des Charpentiers', '49000', 'Angers', 'ventes@ameublement-fr.fr', '02 41 33 22 11', 'Sandrine Petit', 45],
            ['FR-0003', 'PackPro Emballages', '6 rue de l’Industrie', '69100', 'Villeurbanne', 'commercial@packpro.fr', '04 78 90 12 34', 'Ludovic Blanc', 30],
            ['FR-0004', 'ÉcoLighting Import', '18 avenue des Lumières', '31000', 'Toulouse', 'contact@ecolighting.fr', '05 61 23 45 67', 'Amélie Faure', 30],
            ['FR-0005', 'Papeterie Centrale', '9 boulevard de la Papeterie', '75011', 'Paris', 'pro@papeterie-centrale.fr', '01 43 55 66 77', 'Rémi Garnier', 30],
        ];
        foreach ($suppliers as $s) {
            $tp = new ThirdParty();
            $tp->company = $this->company;
            $tp->code = $s[0];
            $tp->name = $s[1];
            $tp->type = 'supplier';
            $tp->status = 'active';
            $tp->address = $s[2];
            $tp->postalCode = $s[3];
            $tp->city = $s[4];
            $tp->country = 'France';
            $tp->email = $s[5];
            $tp->phone = $s[6];
            $tp->contactName = $s[7];
            $tp->category = 'Fournisseur';
            $tp->paymentTerms = $s[8];
            $tp->owner = $achat;
            $tp->taxId = 'FR '.random_int(10, 99).' '.random_int(100000000, 999999999);
            $tp->notes = 'Fournisseur référencé — conditions négociées annuellement.';
            $this->em->persist($tp);
            $this->thirdParties[$tp->code] = $tp;
        }
        $this->em->flush();
    }

    private function seedProducts(): void
    {
        $definitions = [
            ['ART-001', 'Lampe de bureau LED Aura', 'Éclairage', 'stockable', 'u', 24.50, 59.90, 15, '3760123450011', 'FR-0004', 'Lampe LED à intensité réglable, port USB-C et variateur tactile.'],
            ['ART-002', 'Suspension design Halo', 'Éclairage', 'stockable', 'u', 68.00, 149.00, 8, '3760123450028', 'FR-0004', 'Suspension en aluminium brossé, diamètre 40 cm, éclairage chaud 2700 K.'],
            ['ART-003', 'Fauteuil ergonomique Flux', 'Mobilier', 'stockable', 'u', 145.00, 329.00, 5, '3760123450035', 'FR-0002', 'Fauteuil de bureau ergonomique, soutien lombaire réglable, accoudoirs 3D.'],
            ['ART-004', 'Bureau assis-debout Altitude', 'Mobilier', 'stockable', 'u', 289.00, 649.00, 3, '3760123450042', 'FR-0002', 'Plateau 160 × 80 cm, moteur double, mémoire de hauteur.'],
            ['ART-005', 'Caisson mobile 3 tiroirs', 'Mobilier', 'stockable', 'u', 62.00, 139.00, 6, '3760123450059', 'FR-0002', 'Caisson sur roulettes avec serrure centralisée, finition chêne clair.'],
            ['ART-006', 'Casque audio ProSound X2', 'Audio & visio', 'stockable', 'u', 48.00, 119.00, 12, '3760123450066', 'FR-0001', 'Casque sans fil à réduction de bruit active, autonomie 30 h.'],
            ['ART-007', 'Webcam 4K Studio', 'Audio & visio', 'stockable', 'u', 39.00, 89.90, 10, '3760123450073', 'FR-0001', 'Webcam 4K avec autofocus, micros stéréo et cache de confidentialité.'],
            ['ART-008', 'Enceinte connectée Pulse', 'Audio & visio', 'stockable', 'u', 55.00, 129.00, 8, '3760123450080', 'FR-0001', 'Enceinte Bluetooth et Wi-Fi, 40 W, multiroom.'],
            ['ART-009', 'Carnet de notes premium A5', 'Papeterie', 'stockable', 'u', 4.20, 12.50, 50, '3760123450097', 'FR-0005', 'Carnet A5 pointillé, 160 pages, papier ivoire 100 g, couverture rigide.'],
            ['ART-010', 'Stylo gel recyclé (lot de 12)', 'Papeterie', 'stockable', 'lot', 6.80, 19.90, 40, '3760123450103', 'FR-0005', 'Lot de 12 stylos gel à corps recyclé, pointe 0,7 mm, encre bleue.'],
            ['ART-011', 'Support écran aluminium', 'Accessoires', 'stockable', 'u', 18.00, 49.00, 15, '3760123450110', 'FR-0001', 'Support réglable en hauteur pour écran jusqu’à 32 pouces.'],
            ['ART-012', 'Station d’accueil USB-C 9-en-1', 'Accessoires', 'stockable', 'u', 42.00, 99.00, 10, '3760123450127', 'FR-0001', 'Hub USB-C HDMI 4K, 2 × USB-A, Ethernet, lecteur SD, charge 100 W.'],
            ['ART-013', 'Carton déménagement renforcé', 'Emballage', 'stockable', 'u', 1.80, 4.90, 100, '3760123450134', 'FR-0003', 'Carton double cannelure 60 × 40 × 40 cm, poignées renforcées.'],
            ['ART-014', 'Câble USB-C tressé 2 m', 'Accessoires', 'stockable', 'u', 6.50, 18.90, 30, '3760123450141', 'FR-0001', 'Câble USB-C vers USB-C 100 W, charge rapide et transfert 480 Mb/s.'],
            ['SRV-001', 'Installation et mise en service', 'Services', 'service', 'forfait', 0.00, 450.00, 0, null, null, 'Prestation d’installation, montage et mise en service sur site (jusqu’à 4 heures).'],
            ['SRV-002', 'Formation utilisateurs (demi-journée)', 'Services', 'service', 'session', 0.00, 690.00, 0, null, null, 'Session de formation sur site pour un groupe de 8 personnes maximum.'],
            ['SRV-003', 'Contrat de maintenance annuel', 'Services', 'service', 'an', 0.00, 1200.00, 0, null, null, 'Maintenance préventive et curative annuelle avec intervention sous 48 h.'],
        ];
        $supplierIds = [];
        foreach ($definitions as $d) {
            $product = new Product();
            $product->company = $this->company;
            $product->sku = $d[0];
            $product->name = $d[1];
            $product->category = $d[2];
            $product->type = $d[3];
            $product->unit = $d[4];
            $product->purchaseCost = number_format($d[5], 3, '.', '');
            $product->salePrice = number_format($d[6], 3, '.', '');
            $product->taxRate = '20.00';
            $product->minStock = number_format($d[7], 3, '.', '');
            $product->barcode = $d[8];
            if ($d[9]) {
                $supplier = $this->thirdParties[$d[9]];
                $supplierIds[$d[0]] = $supplier->id;
                $product->supplierId = $supplier->id;
            }
            $product->description = $d[10];
            $this->em->persist($product);
            $this->products[$product->sku] = $product;
        }
        $this->em->flush();
    }

    private function seedPriceRules(): void
    {
        $rules = [
            ['Offre de fin d’année — Éclairage', null, 'Éclairage', 10.0, -15, 45, true],
            ['Black Friday Audio — ProSound X2', 'ART-006', null, 15.0, -5, 5, true],
            ['Rentrée des bureaux — Mobilier', null, 'Mobilier', 5.0, 30, 60, true],
            ['Opération papeterie responsable', null, 'Papeterie', 8.0, -30, -5, true],
        ];
        foreach ($rules as [$name, $sku, $category, $discount, $start, $end, $active]) {
            $rule = new PriceRule();
            $rule->company = $this->company;
            $rule->name = $name;
            $rule->product = $sku ? ($this->products[$sku] ?? null) : null;
            $rule->category = $category;
            $rule->discountPercent = number_format($discount, 2, '.', '');
            $rule->startDate = $this->d($start);
            $rule->endDate = $this->d($end);
            $rule->active = $active;
            $this->em->persist($rule);
        }
        $this->em->flush();
    }

    private function seedInitialStock(): void
    {
        $stock = [
            'ART-001' => ['DEP-PAR' => 70, 'MAG-LYO' => 18, 'DEP-SUD' => 10],
            'ART-002' => ['DEP-PAR' => 3, 'MAG-LYO' => 1],
            'ART-003' => ['DEP-PAR' => 14, 'MAG-LYO' => 4],
            'ART-004' => ['DEP-PAR' => 2],
            'ART-005' => ['DEP-PAR' => 22, 'MAG-LYO' => 6],
            'ART-006' => ['DEP-PAR' => 5, 'MAG-LYO' => 2],
            'ART-007' => ['DEP-PAR' => 16, 'MAG-LYO' => 8],
            'ART-008' => ['DEP-PAR' => 11, 'MAG-LYO' => 5],
            'ART-009' => ['DEP-PAR' => 180, 'MAG-LYO' => 60],
            'ART-010' => ['DEP-PAR' => 95, 'MAG-LYO' => 40],
            'ART-011' => ['DEP-PAR' => 30, 'MAG-LYO' => 12],
            'ART-012' => ['DEP-PAR' => 5, 'MAG-LYO' => 1],
            'ART-013' => ['DEP-PAR' => 300, 'MAG-LYO' => 80],
            'ART-014' => ['DEP-PAR' => 75, 'MAG-LYO' => 30, 'DEP-SUD' => 20],
        ];
        $date = $this->today->modify('-180 days');
        foreach ($stock as $sku => $byWarehouse) {
            foreach ($byWarehouse as $warehouseCode => $quantity) {
                $movement = $this->stock->move(
                    $this->products[$sku],
                    $this->warehouses[$warehouseCode],
                    $quantity,
                    'initial',
                    'STK-INIT',
                    'Stock d’ouverture',
                    $this->users['admin'],
                    $this->company,
                    (float) $this->products[$sku]->purchaseCost,
                    'initial'
                );
                if ($movement) {
                    $movement->createdAt = $date;
                }
            }
        }
        $this->em->flush();
    }

    private function seedCrm(): void
    {
        $commercial = $this->users['commercial'];
        $opportunities = [
            ['Renouvellement parc bureaux — TechnoSolar', 'CL-0003', 34500, 85, 'negotiation', 'recommandation', 12, 'Envoyer l’offre finale', 2, null],
            ['Aménagement espaces de travail — Atelier Lumière', 'CL-0001', 18400, 70, 'proposal_sent', 'recommandation', 20, 'Relancer la direction', 1, null],
            ['Salle de réunion collaborative — Cabinet Horizon', 'PR-0001', 9200, 40, 'needs_analysis', 'recommandation', 35, 'Atelier de cadrage', 4, null],
            ['Parc audio-visuel — Hôtel des Alpes', 'CL-0007', 12750, 25, 'qualified', 'site_web', 45, 'Qualifier le budget', 6, null],
            ['Contrat maintenance & mobilier — Clinique Saint-Clair', 'CL-0005', 24000, 55, 'proposal_preparing', 'recommandation', 25, 'Finaliser la proposition', 3, null],
            ['Programme formation — Green Logistics', 'PR-0002', 5400, 10, 'new', 'site_web', 50, 'Premier rendez-vous de découverte', 5, null],
            ['Mobilier showroom — Studio Nova Design', 'CL-0006', 8900, 85, 'negotiation', 'reseau', 8, 'Négocier les délais de livraison', 2, null],
            ['Éclairage terrasse — Bistrot du Port', 'CL-0004', 3200, 100, 'won', 'prospection', -5, null, null, null],
            ['Refonte accueil — Résidence Les Cèdres', 'CL-0009', 7600, 100, 'won', 'recommandation', -12, null, null, null],
            ['Équipement boutique — Boutique Ô Naturel', 'PR-0003', 6100, 0, 'lost', 'salon', -8, null, null, 'Budget reporté au prochain exercice'],
            ['Fournitures annuelles — Maison Verte & Co', 'CL-0002', 3600, 70, 'proposal_sent', 'site_web', 15, 'Confirmer la commande annuelle', 1, null],
            ['Chantier école partenaire — Sport Factory', 'CL-0010', 4300, 40, 'needs_analysis', 'salon', 38, 'Chiffrer le besoin', 7, null],
        ];
        foreach ($opportunities as $i => $o) {
            $opp = new Opportunity();
            $opp->company = $this->company;
            $opp->title = $o[0];
            $opp->thirdParty = $this->thirdParties[$o[1]];
            $opp->amount = number_format($o[2], 2, '.', '');
            $opp->probability = $o[3];
            $opp->stage = $o[4];
            $opp->source = $o[5];
            $opp->expectedCloseDate = $this->d($o[6]);
            $opp->nextAction = $o[7];
            $opp->nextActionDate = $o[8] !== null ? $this->d($o[8]) : null;
            $opp->lostReason = $o[9];
            $opp->owner = $commercial;
            $opp->createdAt = $this->d(-($i * 3 + 10))->setTime(9, 30);
            $opp->updatedAt = $this->d(-random_int(0, 4))->setTime(16, 15);
            $opp->notes = 'Opportunité suivie par le service commercial.';
            $this->em->persist($opp);
        }
        $this->em->flush();
        $opps = $this->em->getRepository(Opportunity::class)->findBy(['company' => $this->company], ['id' => 'ASC']);

        $activities = [
            ['call', 'Rappeler Claire Fontaine pour validation du devis', 'Faire le point sur les quantités de fauteuils et la date de livraison souhaitée.', $this->today->modify('-1 day')->setTime(10, 0), false, 'CL-0001', $opps[1] ?? null, $commercial],
            ['email', 'Envoyer la proposition commerciale révisée', 'Intégrer la remise globale de 3 % et le plan de déploiement en deux vagues.', $this->today->modify('+1 day')->setTime(9, 30), false, 'CL-0003', $opps[0] ?? null, $commercial],
            ['meeting', 'Visite de site — Hôtel des Alpes', 'Prise de mesures des chambres et de la salle de séminaire.', $this->today->modify('+3 days')->setTime(14, 0), false, 'CL-0007', $opps[3] ?? null, $commercial],
            ['task', 'Préparer la démonstration produit', 'Préparer un scénario de démonstration de 30 minutes pour le cabinet.', $this->today->modify('+2 days')->setTime(11, 0), false, 'PR-0001', $opps[2] ?? null, $commercial],
            ['call', 'Premier échange téléphonique', 'Découverte du besoin : 3 salles de formation à équiper.', $this->today->modify('-6 days')->setTime(15, 30), true, 'PR-0002', $opps[5] ?? null, $commercial],
            ['email', 'Relance devis Maison Verte', 'Devis toujours en attente de validation.', $this->today->modify('+4 days')->setTime(9, 0), false, 'CL-0002', $opps[10] ?? null, $commercial],
            ['meeting', 'Négociation délais showroom', 'Point avec Emma Legrand sur le planning de livraison.', $this->today->modify('+2 days')->setTime(16, 0), false, 'CL-0006', $opps[6] ?? null, $commercial],
            ['task', 'Mettre à jour les prévisions de clôture', 'Actualiser les dates de signature dans le pipeline.', $this->today->modify('+5 days')->setTime(17, 0), false, null, $opps[4] ?? null, $commercial],
        ];
        foreach ($activities as $a) {
            $activity = new Activity();
            $activity->company = $this->company;
            $activity->type = $a[0];
            $activity->subject = $a[1];
            $activity->notes = $a[2];
            $activity->dueAt = $a[3];
            $activity->done = $a[4];
            $activity->completedAt = $a[4] ? $a[3]->modify('+1 hour') : null;
            $activity->thirdParty = $a[5] ? $this->thirdParties[$a[5]] : null;
            $activity->opportunity = $a[6];
            $activity->owner = $a[7];
            $activity->createdBy = $commercial;
            $this->em->persist($activity);
        }
        $this->em->flush();
    }

    private function seedPurchases(): void
    {
        $achat = $this->users['achat'];
        $stock = $this->users['stock'];
        $direction = $this->users['direction'];

        // Commande NordicTech partiellement réceptionnée
        $po = $this->documents->createDocument($this->company, 'purchase_order', $this->thirdParties['FR-0001'], $achat, [
            'issue_date' => $this->d(-12)->format('Y-m-d'),
            'reference' => 'BC-NT-2612',
            'notes' => 'Réapprovisionnement accessoires et audio. Reliquat station d’accueil à livrer sous 10 jours.',
            'items' => [
                ['product_id' => $this->products['ART-007']->id, 'quantity' => 30, 'unit_price' => 39.00],
                ['product_id' => $this->products['ART-012']->id, 'quantity' => 15, 'unit_price' => 42.00],
                ['product_id' => $this->products['ART-014']->id, 'quantity' => 50, 'unit_price' => 6.50],
            ],
        ]);
        $this->documents->confirmPurchaseOrder($po, $direction);
        $receipt = $this->documents->createFromSource($po, $stock, $this->qtyMap($po, [0 => 20, 2 => 50]));
        $receipt->issueDate = $this->d(-7);
        $receipt->deliveryDate = $this->d(-7);
        $this->em->flush();
        $this->documents->validateReceipt($receipt, $stock);

        // Commande Ateliers du Meuble en brouillon
        $this->documents->createDocument($this->company, 'purchase_order', $this->thirdParties['FR-0002'], $achat, [
            'issue_date' => $this->d(-1)->format('Y-m-d'),
            'reference' => 'BC-AMF-2612',
            'notes' => 'Réassort mobilier pour le dépôt central. À confirmer après arbitrage budgétaire.',
            'items' => [
                ['product_id' => $this->products['ART-004']->id, 'quantity' => 10, 'unit_price' => 289.00],
                ['product_id' => $this->products['ART-005']->id, 'quantity' => 15, 'unit_price' => 62.00],
            ],
        ]);

        // Commande Papeterie Centrale entièrement réceptionnée
        $po3 = $this->documents->createDocument($this->company, 'purchase_order', $this->thirdParties['FR-0005'], $achat, [
            'issue_date' => $this->d(-25)->format('Y-m-d'),
            'reference' => 'BC-PC-2611',
            'items' => [
                ['product_id' => $this->products['ART-009']->id, 'quantity' => 200, 'unit_price' => 4.20],
                ['product_id' => $this->products['ART-010']->id, 'quantity' => 100, 'unit_price' => 6.80],
            ],
        ]);
        $this->documents->confirmPurchaseOrder($po3, $direction);
        $receipt3 = $this->documents->createFromSource($po3, $stock);
        $receipt3->issueDate = $this->d(-20);
        $receipt3->deliveryDate = $this->d(-20);
        $this->em->flush();
        $this->documents->validateReceipt($receipt3, $stock);
    }

    private function seedSales(): void
    {
        $commercial = $this->users['commercial'];
        $direction = $this->users['direction'];
        $stock = $this->users['stock'];
        $finance = $this->users['facturier'];

        // ------------------------------------------------------------------
        // Dossier phare : Atelier Lumière — devis accepté, commande livrée en 2 fois,
        // 2 factures dont une partiellement réglée et échue.
        // ------------------------------------------------------------------
        $atelier = $this->thirdParties['CL-0001'];
        $quote = $this->makeQuote($atelier, ['ART-003' => 6, 'ART-001' => 12, 'SRV-001' => 1], $this->d(-48), 'Aménagement du nouveau siège — tranche 1', $commercial);
        $this->documents->markQuoteSent($quote, $commercial);
        $this->documents->acceptQuote($quote, $commercial);
        $order = $this->documents->createFromSource($quote, $commercial);
        $order->issueDate = $this->d(-44);
        $order->deliveryDate = $this->d(-33);
        $order->reference = 'BC-AL-2609';
        $this->em->flush();
        $this->documents->confirmOrder($order, $direction);
        $delivery1 = $this->documents->createFromSource($order, $stock, $this->qtyMap($order, [0 => 4, 1 => 12, 2 => 1]));
        $delivery1->issueDate = $this->d(-40);
        $delivery1->deliveryDate = $this->d(-39);
        $this->em->flush();
        $this->documents->validateDelivery($delivery1, $stock);
        $invoice1 = $this->documents->createFromSource($delivery1, $finance);
        $invoice1->issueDate = $this->d(-38);
        $invoice1->dueDate = $this->d(-8);
        $this->em->flush();
        $this->documents->validateInvoice($invoice1, $finance);
        $this->payments->recordPayment($this->company, $atelier, $finance, [
            'amount' => 1200,
            'method' => 'virement',
            'date' => $this->d(-15)->format('Y-m-d'),
            'reference' => 'VIR-AL-4471',
            'notes' => 'Acompte sur facture — solde en attente.',
        ], [$invoice1->id => 1200]);

        $delivery2 = $this->documents->createFromSource($order, $stock);
        $delivery2->issueDate = $this->d(-34);
        $delivery2->deliveryDate = $this->d(-33);
        $this->em->flush();
        $this->documents->validateDelivery($delivery2, $stock);
        $invoice2 = $this->documents->createFromSource($delivery2, $finance);
        $invoice2->issueDate = $this->d(-32);
        $invoice2->dueDate = $this->d(-2);
        $this->em->flush();
        $this->documents->validateInvoice($invoice2, $finance);

        // ------------------------------------------------------------------
        // Facturation regroupée & acompte sur BL : TechnoSolar Industries
        // 2 BL validés non facturés, 1 facture partiellement créditée par un avoir,
        // 1 acompte client encaissé directement sur un BL.
        // ------------------------------------------------------------------
        $techno = $this->thirdParties['CL-0003'];
        $quoteTechno = $this->makeQuote($techno, ['ART-007' => 3, 'ART-011' => 4, 'ART-009' => 20], $this->d(-24), 'Équipement informatique et fournitures', $commercial);
        $this->documents->markQuoteSent($quoteTechno, $commercial);
        $this->documents->acceptQuote($quoteTechno, $commercial);
        $orderTechno = $this->documents->createFromSource($quoteTechno, $commercial);
        $orderTechno->issueDate = $this->d(-22);
        $orderTechno->deliveryDate = $this->d(-10);
        $orderTechno->reference = 'BC-TS-2612';
        $this->em->flush();
        $this->documents->confirmOrder($orderTechno, $direction);

        // 1re livraison partielle facturée, puis avoir partiel imputé sur cette facture
        $deliveryTechno1 = $this->documents->createFromSource($orderTechno, $stock, $this->qtyMap($orderTechno, [0 => 2, 1 => 0, 2 => 0]));
        $deliveryTechno1->issueDate = $this->d(-20);
        $deliveryTechno1->deliveryDate = $this->d(-19);
        $this->em->flush();
        $this->documents->validateDelivery($deliveryTechno1, $stock);
        $invoiceTechno = $this->documents->createFromSource($deliveryTechno1, $finance);
        $invoiceTechno->issueDate = $this->d(-18);
        $invoiceTechno->dueDate = $this->d(12);
        $this->em->flush();
        $this->documents->validateInvoice($invoiceTechno, $finance);
        $creditTechno = $this->documents->createFromSource($invoiceTechno, $finance, $this->qtyMap($invoiceTechno, [0 => 1]));
        $creditTechno->issueDate = $this->d(-15);
        $creditTechno->notes = 'Retour d’un article non conforme — avoir imputé sur la facture d’origine.';
        $this->em->flush();
        $this->documents->validateCreditNote($creditTechno, $finance, true);

        // 2e livraison (reliquat de la commande) validée non facturée + acompte de 300 € sur le BL
        $deliveryTechno2 = $this->documents->createFromSource($orderTechno, $stock);
        $deliveryTechno2->issueDate = $this->d(-8);
        $deliveryTechno2->deliveryDate = $this->d(-7);
        $this->em->flush();
        $this->documents->validateDelivery($deliveryTechno2, $stock);
        $this->payments->recordPayment($this->company, $techno, $finance, [
            'amount' => 300,
            'method' => 'virement',
            'date' => $this->d(-5)->format('Y-m-d'),
            'reference' => 'VIR-TS-ACOMPTE',
            'notes' => 'Acompte versé avant facturation regroupée — imputé sur le bon de livraison.',
        ], [$deliveryTechno2->id => 300]);

        // 2e commande livrée intégralement, non facturée : 2 BL à regrouper sur une seule facture
        $quoteTechno2 = $this->makeQuote($techno, ['ART-005' => 2, 'ART-010' => 10], $this->d(-12), 'Caissons et fournitures de bureau', $commercial);
        $this->documents->markQuoteSent($quoteTechno2, $commercial);
        $this->documents->acceptQuote($quoteTechno2, $commercial);
        $orderTechno2 = $this->documents->createFromSource($quoteTechno2, $commercial);
        $orderTechno2->issueDate = $this->d(-10);
        $orderTechno2->deliveryDate = $this->d(-4);
        $orderTechno2->reference = 'BC-TS-2613';
        $this->em->flush();
        $this->documents->confirmOrder($orderTechno2, $direction);
        $deliveryTechno3 = $this->documents->createFromSource($orderTechno2, $stock);
        $deliveryTechno3->issueDate = $this->d(-4);
        $deliveryTechno3->deliveryDate = $this->d(-3);
        $this->em->flush();
        $this->documents->validateDelivery($deliveryTechno3, $stock);

        // ------------------------------------------------------------------
        // Devis en attente / brouillons / accepté non transformé
        // ------------------------------------------------------------------
        $quoteVerte = $this->makeQuote($this->thirdParties['CL-0002'], ['ART-005' => 8, 'ART-009' => 50, 'ART-010' => 20], $this->d(-6), 'Équipement du nouvel open space', $commercial);
        $this->documents->markQuoteSent($quoteVerte, $commercial);

        $this->makeQuote($this->thirdParties['CL-0003'], ['ART-004' => 4, 'ART-012' => 10, 'ART-007' => 8, 'SRV-002' => 2], $this->d(-2), 'Renouvellement du parc de bureaux — proposition initiale', $commercial, true);

        $closedQuote = $this->makeQuote($this->thirdParties['CL-0004'], ['ART-001' => 5, 'ART-009' => 30, 'ART-011' => 4], $this->d(-52), 'Éclairage et fournitures de la salle', $commercial);
        $this->documents->markQuoteSent($closedQuote, $commercial);
        $this->documents->acceptQuote($closedQuote, $commercial);
        $closedOrder = $this->documents->createFromSource($closedQuote, $commercial);
        $closedOrder->issueDate = $this->d(-46);
        $closedOrder->reference = 'BC-BP-2609';
        $this->em->flush();
        $this->documents->confirmOrder($closedOrder, $direction);
        $closedDelivery = $this->documents->createFromSource($closedOrder, $stock);
        $closedDelivery->issueDate = $this->d(-44);
        $closedDelivery->deliveryDate = $this->d(-43);
        $this->em->flush();
        $this->documents->validateDelivery($closedDelivery, $stock);
        $closedInvoice = $this->documents->createFromSource($closedDelivery, $finance);
        $closedInvoice->issueDate = $this->d(-42);
        $closedInvoice->dueDate = $this->d(-27);
        $this->em->flush();
        $this->documents->validateInvoice($closedInvoice, $finance);
        $this->payments->recordPayment($this->company, $this->thirdParties['CL-0004'], $finance, [
            'amount' => (float) $closedInvoice->total,
            'method' => 'virement',
            'date' => $this->d(-35)->format('Y-m-d'),
            'reference' => 'VIR-BP-1187',
        ], [$closedInvoice->id => (float) $closedInvoice->total]);

        // Devis accepté en attente de transformation — Green Logistics
        $quoteGreen = $this->makeQuote($this->thirdParties['PR-0002'], ['ART-003' => 4, 'ART-011' => 10, 'SRV-002' => 1], $this->d(-4), 'Équipement de la salle de formation', $commercial);
        $this->documents->markQuoteSent($quoteGreen, $commercial);
        $this->documents->acceptQuote($quoteGreen, $commercial);

        // Commande confirmée en attente de livraison — Clinique Saint-Clair
        $quoteClinique = $this->makeQuote($this->thirdParties['CL-0005'], ['ART-003' => 4, 'ART-001' => 20, 'SRV-003' => 1], $this->d(-30), 'Équipement des bureaux administratifs et maintenance', $commercial);
        $this->documents->markQuoteSent($quoteClinique, $commercial);
        $this->documents->acceptQuote($quoteClinique, $commercial);
        $orderClinique = $this->documents->createFromSource($quoteClinique, $commercial);
        $orderClinique->issueDate = $this->d(-25);
        $orderClinique->deliveryDate = $this->d(-10);
        $orderClinique->reference = 'BC-CSC-2611';
        $this->em->flush();
        $this->documents->confirmOrder($orderClinique, $direction);

        // ------------------------------------------------------------------
        // Historique de ventes facturées et réglées (6 derniers mois)
        // ------------------------------------------------------------------
        $this->paidFlow($this->thirdParties['CL-0006'], ['ART-005' => 4, 'ART-011' => 6, 'ART-012' => 2], -82, -79, -78, -75, -45, -62, 'virement', $commercial, $direction, $stock, $finance);
        $this->paidFlow($this->thirdParties['CL-0009'], ['ART-001' => 10, 'ART-008' => 5, 'ART-007' => 6], -157, -154, -152, -150, -120, -132, 'virement', $commercial, $direction, $stock, $finance);
        $this->paidFlow($this->thirdParties['CL-0002'], ['ART-001' => 8, 'ART-009' => 40, 'SRV-002' => 1], -168, -166, -166, -165, -120, -150, 'virement', $commercial, $direction, $stock, $finance);
        $this->paidFlow($this->thirdParties['CL-0002'], ['ART-009' => 100, 'ART-010' => 40, 'ART-014' => 15], -116, -113, -112, -110, -65, -92, 'cheque', $commercial, $direction, $stock, $finance);

        // Factures ouvertes non échues
        $this->openFlow($this->thirdParties['CL-0010'], ['ART-005' => 6, 'ART-013' => 40, 'ART-014' => 10], -25, -22, -21, -20, 24, $commercial, $direction, $stock, $finance);
        $this->openFlow($this->thirdParties['CL-0007'], ['ART-008' => 6, 'ART-001' => 6], -12, -9, -8, -7, 23, $commercial, $direction, $stock, $finance);

        // Brouillon de commande pour un client bloqué (contrôles visibles)
        $blocked = $this->thirdParties['CL-0008'];
        $blockedQuote = $this->makeQuote($blocked, ['ART-001' => 15, 'ART-005' => 6], $this->d(-1), 'Réaménagement de la salle de restauration', $commercial);
        $this->documents->markQuoteSent($blockedQuote, $commercial);
        $this->documents->acceptQuote($blockedQuote, $commercial);
        $blockedOrder = $this->documents->createFromSource($blockedQuote, $commercial);
        $blockedOrder->issueDate = $this->d(-1);
        $blockedOrder->notes = 'Commande en attente de dérogation : compte client bloqué.';
        $this->em->flush();
    }

    private function seedExtraActivities(): void
    {
        $commercial = $this->users['commercial'];
        $finance = $this->users['facturier'];
        $invoice = $this->em->getRepository(CommercialDocument::class)->findOneBy(['company' => $this->company, 'type' => 'invoice', 'thirdParty' => $this->thirdParties['CL-0003']]);
        $atelierInvoice = null;
        foreach ($this->em->getRepository(CommercialDocument::class)->findBy(['company' => $this->company, 'type' => 'invoice', 'thirdParty' => $this->thirdParties['CL-0001']]) as $candidate) {
            if ($atelierInvoice === null || $candidate->issueDate < $atelierInvoice->issueDate) {
                $atelierInvoice = $candidate;
            }
        }
        if ($atelierInvoice) {
            $this->addActivity('email', 'Relance facture '.$atelierInvoice->number, 'Relance de niveau 1 envoyée pour le solde échu.', $this->today->setTime(8, 30), true, 'CL-0001', null, $finance);
            $this->addActivity('task', 'Appeler le service comptable — facture '.$atelierInvoice->number, 'Proposer un échéancier de règlement du solde.', $this->today->modify('+1 day')->setTime(11, 30), false, 'CL-0001', null, $finance);
        }
        $this->addActivity('task', 'Préparer le comité commercial hebdomadaire', 'Consolider le pipeline et les prévisions de clôture.', $this->today->modify('+3 days')->setTime(9, 0), false, null, null, $commercial);
        $this->em->flush();
        unset($invoice);
    }

    private function addActivity(string $type, string $subject, ?string $notes, \DateTimeImmutable $dueAt, bool $done, ?string $tpCode, ?Opportunity $opp, User $owner): Activity
    {
        $activity = new Activity();
        $activity->company = $this->company;
        $activity->type = $type;
        $activity->subject = $subject;
        $activity->notes = $notes;
        $activity->dueAt = $dueAt;
        $activity->done = $done;
        $activity->completedAt = $done ? $dueAt : null;
        $activity->thirdParty = $tpCode ? $this->thirdParties[$tpCode] : null;
        $activity->opportunity = $opp;
        $activity->owner = $owner;
        $activity->createdBy = $owner;
        $this->em->persist($activity);

        return $activity;
    }

    private function makeQuote(ThirdParty $thirdParty, array $items, \DateTimeImmutable $issueDate, string $title, User $commercial, bool $draftOnly = false): CommercialDocument
    {
        $lines = [];
        foreach ($this->lineItems($thirdParty, $items) as $line) {
            $lines[] = $line;
        }

        return $this->documents->createDocument($this->company, 'quote', $thirdParty, $commercial, [
            'issue_date' => $issueDate->format('Y-m-d'),
            'due_date' => $issueDate->modify('+30 days')->format('Y-m-d'),
            'reference' => $title,
            'notes' => $title,
            'items' => $lines,
        ]);
    }

    private function paidFlow(ThirdParty $thirdParty, array $items, int $quoteDay, int $orderDay, int $deliveryDay, int $invoiceDay, int $dueDay, int $payDay, string $method, User $commercial, User $direction, User $stock, User $finance): CommercialDocument
    {
        $invoice = $this->runFlow($thirdParty, $items, $quoteDay, $orderDay, $deliveryDay, $invoiceDay, $dueDay, $commercial, $direction, $stock, $finance);
        $this->payments->recordPayment($this->company, $thirdParty, $finance, [
            'amount' => (float) $invoice->total,
            'method' => $method,
            'date' => $this->d($payDay)->format('Y-m-d'),
            'reference' => strtoupper(substr($method, 0, 3)).'-'.$invoice->number,
            'notes' => 'Règlement intégral de la facture '.$invoice->number,
        ], [$invoice->id => (float) $invoice->total]);

        return $invoice;
    }

    private function openFlow(ThirdParty $thirdParty, array $items, int $quoteDay, int $orderDay, int $deliveryDay, int $invoiceDay, int $dueDay, User $commercial, User $direction, User $stock, User $finance): CommercialDocument
    {
        return $this->runFlow($thirdParty, $items, $quoteDay, $orderDay, $deliveryDay, $invoiceDay, $dueDay, $commercial, $direction, $stock, $finance);
    }

    private function runFlow(ThirdParty $thirdParty, array $items, int $quoteDay, int $orderDay, int $deliveryDay, int $invoiceDay, int $dueDay, User $commercial, User $direction, User $stock, User $finance): CommercialDocument
    {
        $quote = $this->makeQuote($thirdParty, $items, $this->d($quoteDay), 'Commande '.$thirdParty->name, $commercial);
        $this->documents->markQuoteSent($quote, $commercial);
        $this->documents->acceptQuote($quote, $commercial);
        $order = $this->documents->createFromSource($quote, $commercial);
        $order->issueDate = $this->d($orderDay);
        $this->em->flush();
        $this->documents->confirmOrder($order, $direction);
        $delivery = $this->documents->createFromSource($order, $stock);
        $delivery->issueDate = $this->d($deliveryDay);
        $delivery->deliveryDate = $this->d($deliveryDay);
        $this->em->flush();
        $this->documents->validateDelivery($delivery, $stock);
        $invoice = $this->documents->createFromSource($delivery, $finance);
        $invoice->issueDate = $this->d($invoiceDay);
        $invoice->dueDate = $this->d($dueDay);
        $this->em->flush();
        $this->documents->validateInvoice($invoice, $finance);

        return $invoice;
    }

    /** @return list<array<string, mixed>> */
    private function lineItems(ThirdParty $thirdParty, array $items): array
    {
        $lines = [];
        foreach ($items as $sku => $quantity) {
            $product = $this->products[$sku];
            $resolved = $this->prices->resolve($product, $thirdParty);
            $lines[] = [
                'product_id' => $product->id,
                'designation' => $product->name,
                'description' => $product->description,
                'quantity' => $quantity,
                'unit' => $product->unit,
                'unit_price' => (float) $product->salePrice,
                'discount_percent' => $resolved['discountPercent'],
                'tax_rate' => (float) $product->taxRate,
            ];
        }

        return $lines;
    }

    /** @return array<string, float> */
    private function qtyMap(CommercialDocument $doc, array $indexedQuantities): array
    {
        $map = [];
        $i = 0;
        foreach ($doc->lines as $line) {
            if (array_key_exists($i, $indexedQuantities)) {
                $map[(string) $line->id] = (float) $indexedQuantities[$i];
            }
            $i++;
        }

        return $map;
    }

    private function d(int $offset): \DateTimeImmutable
    {
        return $this->today->modify(($offset >= 0 ? '+' : '').$offset.' days');
    }
}
