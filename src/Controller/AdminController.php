<?php

namespace App\Controller;

use App\Entity\AuditLog;
use App\Entity\Company;
use App\Entity\CompanyMembership;
use App\Entity\EmailLog;
use App\Entity\PriceRule;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AmountService;
use App\Service\AuditService;
use App\Service\InvoiceService;
use App\Service\MailService;
use App\Service\PermissionService;
use App\Service\TranslatorService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

class AdminController extends BaseController
{
    public const CURRENCIES = [
        'EUR' => 'Euro (€)',
        'USD' => 'Dollar américain ($)',
        'GBP' => 'Livre sterling (£)',
        'CHF' => 'Franc suisse (CHF)',
        'CAD' => 'Dollar canadien ($ CA)',
        'TND' => 'Dinar tunisien (DT)',
        'MAD' => 'Dirham marocain (DH)',
        'XOF' => 'Franc CFA BCEAO (FCFA)',
        'XAF' => 'Franc CFA BEAC (FCFA)',
    ];

    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly InvoiceService $invoices,
        private readonly MailService $mail,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    // ------------------------------------------------------------------
    // Utilisateurs & rôles
    // ------------------------------------------------------------------

    #[Route('/admin/utilisateurs', name: 'app_admin_users', methods: ['GET'])]
    public function users(Request $request): Response
    {
        $this->denyPerm('admin.users');
        $user = $this->currentUser();
        $company = $this->company();
        $q = trim((string) $request->query->get('q', ''));
        $role = (string) $request->query->get('role', '');
        $state = (string) $request->query->get('state', '');

        $qb = $this->em->createQueryBuilder()->select('u')->from(User::class, 'u')
            ->andWhere('u.company = :company')->setParameter('company', $company);
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(u.name) LIKE :q OR LOWER(u.email) LIKE :q')->setParameter('q', $term);
        }
        if (isset(User::ROLE_CHOICES[$role])) {
            $qb->andWhere('u.role = :role')->setParameter('role', $role);
        }
        if ($state === 'active') {
            $qb->andWhere('u.active = true');
        } elseif ($state === 'inactive') {
            $qb->andWhere('u.active = false');
        }
        /** @var list<User> $users */
        $users = $qb->orderBy('u.active', 'DESC')->addOrderBy('u.name', 'ASC')->getQuery()->getResult();

        $counts = ['all' => 0, 'active' => 0];
        foreach (User::ROLE_CHOICES as $key => $meta) {
            $counts[$key] = 0;
        }
        $roleStats = [];
        foreach ($this->em->getRepository(User::class)->findBy(['company' => $company]) as $member) {
            $counts['all']++;
            if ($member->active) {
                $counts['active']++;
            }
            $counts[$member->role] = ($counts[$member->role] ?? 0) + 1;
            $roleStats[$member->role] = ($roleStats[$member->role] ?? 0) + 1;
        }

        $matrix = [];
        foreach (PermissionService::PERMISSION_LABELS as $perm => $label) {
            $row = ['label' => $label, 'perm' => $perm, 'roles' => []];
            foreach (User::ROLE_CHOICES as $roleKey => $meta) {
                $row['roles'][$roleKey] = $this->permissions->can((new User())->setRole($roleKey), $perm);
            }
            $matrix[] = $row;
        }

        return $this->renderPage('admin/users.html.twig', [
            'users' => $users,
            'counts' => $counts,
            'q' => $q,
            'role' => $role,
            'state' => $state,
            'roleChoices' => User::ROLE_CHOICES,
            'roleStats' => $roleStats,
            'matrix' => $matrix,
        ], 'admin_users');
    }

    #[Route('/admin/utilisateurs/nouveau', name: 'app_admin_user_new', methods: ['GET', 'POST'])]
    #[Route('/admin/utilisateurs/{id}/modifier', name: 'app_admin_user_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function userForm(Request $request, ?int $id = null): Response
    {
        $this->denyPerm('admin.users');
        $current = $this->currentUser();
        $company = $this->company();
        $target = null;
        if ($id !== null) {
            $target = $this->em->getRepository(User::class)->find($id);
            if (!$target || $target->company?->id !== $company->id) {
                throw new NotFoundHttpException('Utilisateur introuvable.');
            }
        }
        $isNew = $target === null;
        if ($isNew) {
            $target = new User();
            $target->company = $company;
            $target->setRole('commercial');
            $target->active = true;
            $target->color = '#3b5bfd';
        }
        $isSelf = !$isNew && $target->id === $current->id;

        $form = [
            'name' => $target->name,
            'email' => $target->email,
            'role' => $target->role,
            'active' => $target->active,
            'color' => $target->color,
        ];
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $form = [
                'name' => trim((string) $request->request->get('name', '')),
                'email' => mb_strtolower(trim((string) $request->request->get('email', ''))),
                'role' => (string) $request->request->get('role', 'commercial'),
                'active' => $request->request->getBoolean('active'),
                'color' => (string) $request->request->get('color', '#3b5bfd'),
            ];
            $password = (string) $request->request->get('password', '');
            $passwordConfirm = (string) $request->request->get('password_confirm', '');

            if ($form['name'] === '') {
                $errors['name'] = 'Le nom complet est obligatoire.';
            }
            if ($form['email'] === '' || !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = 'Adresse e-mail invalide.';
            } else {
                $existing = $this->em->getRepository(User::class)->findOneBy(['email' => $form['email']]);
                if ($existing && $existing->id !== $target->id) {
                    $errors['email'] = 'Cette adresse e-mail est déjà utilisée par un autre compte.';
                }
            }
            if (!isset(User::ROLE_CHOICES[$form['role']])) {
                $errors['role'] = 'Rôle invalide.';
            }
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $form['color'])) {
                $errors['color'] = 'Couleur invalide (format #RRGGBB).';
            }
            if ($isSelf) {
                if ($form['role'] !== 'admin') {
                    $errors['role'] = 'Vous ne pouvez pas retirer votre propre rôle d’administrateur.';
                }
                if (!$form['active']) {
                    $errors['active'] = 'Vous ne pouvez pas désactiver votre propre compte.';
                }
            }
            if (!$isNew && $target->role === 'admin' && $target->active && ($form['role'] !== 'admin' || !$form['active'])) {
                $otherAdmins = (int) $this->em->createQueryBuilder()->select('COUNT(u.id)')->from(User::class, 'u')
                    ->andWhere('u.company = :company')->andWhere('u.role = :role')->andWhere('u.active = true')->andWhere('u.id != :id')
                    ->setParameter('company', $company)->setParameter('role', 'admin')->setParameter('id', $target->id)
                    ->getQuery()->getSingleScalarResult();
                if ($otherAdmins === 0) {
                    $errors['role'] = 'Impossible de désactiver ou rétrograder le dernier administrateur actif.';
                }
            }
            if ($isNew && $password === '') {
                $errors['password'] = 'Un mot de passe initial est obligatoire.';
            }
            if ($password !== '') {
                if (mb_strlen($password) < 8) {
                    $errors['password'] = 'Le mot de passe doit contenir au moins 8 caractères.';
                } elseif (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
                    $errors['password'] = 'Le mot de passe doit contenir au moins une lettre et un chiffre.';
                } elseif ($password !== $passwordConfirm) {
                    $errors['password_confirm'] = 'La confirmation ne correspond pas au mot de passe.';
                }
            }

            if (!$errors) {
                $target->name = $form['name'];
                $target->email = $form['email'];
                $target->setRole($form['role']);
                $target->active = $form['active'];
                $target->color = strtolower($form['color']);
                if ($password !== '') {
                    $target->password = $this->hasher->hashPassword($target, $password);
                }
                if ($isNew) {
                    $target->createdAt = new \DateTimeImmutable();
                }
                $this->em->persist($target);
                $this->em->flush();
                $membership = $this->em->getRepository(CompanyMembership::class)->findOneBy(['user' => $target, 'company' => $company]);
                if (!$membership && ($isNew || $target->company?->id === $company->id)) {
                    $membership = new CompanyMembership();
                    $membership->user = $target;
                    $membership->company = $company;
                    $membership->createdAt = new \DateTimeImmutable();
                    $this->em->persist($membership);
                }
                if ($membership) {
                    $membership->role = $form['role'];
                    $membership->active = true;
                    $this->em->flush();
                }
                $this->audit->log($isNew ? 'create' : 'update', 'user', $target->id, sprintf('%s de l’utilisateur %s (%s)', $isNew ? 'Création' : 'Modification', $target->name, $target->getRoleLabel()), [
                    'email' => $target->email,
                    'role' => $target->role,
                    'active' => $target->active,
                    'password_changed' => $password !== '',
                ]);
                $this->addFlash('success', $isNew ? sprintf('Le compte de %s a été créé.', $target->name) : sprintf('Le compte de %s a été mis à jour.', $target->name));

                return $this->redirectToRoute('app_admin_users');
            }
        }

        return $this->renderPage('admin/user_form.html.twig', [
            'target' => $target,
            'isNew' => $isNew,
            'isSelf' => $isSelf,
            'form' => $form,
            'errors' => $errors,
            'roleChoices' => User::ROLE_CHOICES,
        ], 'admin_users');
    }

    #[Route('/admin/utilisateurs/{id}/basculer', name: 'app_admin_user_toggle', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function userToggle(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('admin.users');
        $current = $this->currentUser();
        $company = $this->company();
        $target = $this->em->getRepository(User::class)->find($id);
        if (!$target || $target->company?->id !== $company->id) {
            throw new NotFoundHttpException('Utilisateur introuvable.');
        }
        if ($target->id === $current->id) {
            $this->addFlash('error', 'Vous ne pouvez pas désactiver votre propre compte.');

            return $this->back($request, 'app_admin_users');
        }
        if ($target->active && $target->role === 'admin') {
            $otherAdmins = (int) $this->em->createQueryBuilder()->select('COUNT(u.id)')->from(User::class, 'u')
                ->andWhere('u.company = :company')->andWhere('u.role = :role')->andWhere('u.active = true')->andWhere('u.id != :id')
                ->setParameter('company', $company)->setParameter('role', 'admin')->setParameter('id', $target->id)
                ->getQuery()->getSingleScalarResult();
            if ($otherAdmins === 0) {
                $this->addFlash('error', 'Impossible de désactiver le dernier administrateur actif.');

                return $this->back($request, 'app_admin_users');
            }
        }
        $target->active = !$target->active;
        $this->em->flush();
        $this->audit->log('update', 'user', $target->id, sprintf('Compte %s %s', $target->name, $target->active ? 'réactivé' : 'désactivé'), ['active' => $target->active]);
        $this->addFlash('success', sprintf('Le compte de %s est désormais %s.', $target->name, $target->active ? 'actif' : 'désactivé'));

        return $this->back($request, 'app_admin_users');
    }

    #[Route('/admin/utilisateurs/{id}/jeton', name: 'app_admin_user_token', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function userToken(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('admin.users');
        $company = $this->company();
        $target = $this->em->getRepository(User::class)->find($id);
        if (!$target || $target->company?->id !== $company->id) {
            throw new NotFoundHttpException('Utilisateur introuvable.');
        }
        $token = $this->generateToken();
        $target->apiToken = $token;
        $this->em->flush();
        $this->audit->log('update', 'user', $target->id, sprintf('Jeton API régénéré pour %s', $target->name));
        $this->addFlash('success', sprintf('Nouveau jeton API pour %s : %s', $target->name, $token));

        return $this->back($request, 'app_admin_users');
    }

    // ------------------------------------------------------------------
    // Paramètres société / dépôts / promotions
    // ------------------------------------------------------------------

    #[Route('/admin/parametres', name: 'app_admin_settings', methods: ['GET'])]
    public function settings(): Response
    {
        $this->denyPerm('admin.settings');
        $company = $this->company();

        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company], ['id' => 'ASC']);
        $rules = $this->em->createQueryBuilder()->select('r', 'p')->from(PriceRule::class, 'r')->leftJoin('r.product', 'p')
            ->andWhere('r.company = :company')->setParameter('company', $company)
            ->orderBy('r.active', 'DESC')->addOrderBy('r.discountPercent', 'DESC')->getQuery()->getResult();
        $products = $this->em->getRepository(Product::class)->findBy(['company' => $company], ['name' => 'ASC']);
        $categories = [];
        foreach ($products as $product) {
            if ($product->category) {
                $categories[$product->category] = true;
            }
        }
        $categoryList = array_keys($categories);
        sort($categoryList);

        $stockByWarehouse = [];
        foreach ($warehouses as $warehouse) {
            $count = (int) $this->em->createQueryBuilder()->select('COUNT(s.id)')->from(\App\Entity\StockLevel::class, 's')
                ->andWhere('s.warehouse = :w')->andWhere('s.quantity > 0')->setParameter('w', $warehouse)
                ->getQuery()->getSingleScalarResult();
            $stockByWarehouse[$warehouse->id] = $count;
        }

        return $this->renderPage('admin/settings.html.twig', [
            'company' => $company,
            'warehouses' => $warehouses,
            'stockByWarehouse' => $stockByWarehouse,
            'rules' => $rules,
            'products' => $products,
            'categories' => $categoryList,
            'currencies' => self::CURRENCIES,
            'roundingModes' => AmountService::ROUNDING_MODES,
            'decimalsOptions' => AmountService::DECIMALS_OPTIONS,
            'locales' => TranslatorService::LOCALES,
            'valuationMethods' => \App\Entity\Product::VALUATION_METHODS,
            'mailStatus' => $this->em->getRepository(EmailLog::class)->findBy(['company' => $company], ['id' => 'DESC'], 5),
            'today' => new \DateTimeImmutable('today'),
        ], 'admin_settings');
    }

    #[Route('/admin/parametres/societe', name: 'app_admin_company_update', methods: ['POST'])]
    public function updateCompany(Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('admin.settings');
        $company = $this->company();

        $name = trim((string) $request->request->get('name', ''));
        $email = trim((string) $request->request->get('email', ''));
        $currency = (string) $request->request->get('currency', 'EUR');
        $taxRaw = trim((string) $request->request->get('defaultTaxRate', '20'));
        $roundingMode = trim((string) $request->request->get('roundingMode', AmountService::DEFAULT_MODE));
        $decimalsRaw = trim((string) $request->request->get('amountDecimals', (string) AmountService::DEFAULT_DECIMALS));
        $removeLogo = (string) $request->request->get('removeLogo', '') === '1';
        $logoFile = $request->files->get('logo');
        $logoExt = null;
        $errors = [];
        if ($name === '') {
            $errors[] = 'La raison sociale est obligatoire.';
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'L’adresse e-mail de la société est invalide.';
        }
        if (!isset(self::CURRENCIES[$currency])) {
            $errors[] = 'Devise non prise en charge.';
        }
        if (!is_numeric(str_replace(',', '.', $taxRaw)) || (float) str_replace(',', '.', $taxRaw) < 0 || (float) str_replace(',', '.', $taxRaw) > 100) {
            $errors[] = 'Le taux de TVA par défaut doit être compris entre 0 et 100 %.';
        }
        if (!AmountService::isValidMode($roundingMode)) {
            $errors[] = 'Mode d’arrondi invalide.';
        }
        if (!preg_match('/^\d$/', $decimalsRaw) || !AmountService::isValidDecimals((int) $decimalsRaw)) {
            $errors[] = 'Le nombre de décimales doit être compris entre 0 et 4.';
        }
        if ($logoFile instanceof UploadedFile && $logoFile->getError() !== UPLOAD_ERR_NO_FILE) {
            if (in_array($logoFile->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                $errors[] = 'Le logo ne doit pas dépasser 2 Mo.';
            } elseif (!$logoFile->isValid()) {
                $errors[] = 'Le téléversement du logo a échoué. Réessayez avec un fichier PNG ou JPG de moins de 2 Mo.';
            } elseif ($logoFile->getSize() > 2 * 1024 * 1024) {
                $errors[] = 'Le logo ne doit pas dépasser 2 Mo.';
            } else {
                $imageInfo = @getimagesize($logoFile->getPathname());
                $mime = is_array($imageInfo) ? ($imageInfo['mime'] ?? null) : null;
                $extensions = ['image/png' => 'png', 'image/jpeg' => 'jpg'];
                if ($mime === null || !isset($extensions[$mime])) {
                    $errors[] = 'Le logo doit être une image PNG ou JPG valide.';
                } else {
                    $logoExt = $extensions[$mime];
                }
            }
        } elseif ($logoFile !== null && !$logoFile instanceof UploadedFile && $logoFile !== []) {
            $errors[] = 'Le fichier logo transmis est invalide.';
        }
        if ($errors) {
            foreach ($errors as $error) {
                $this->addFlash('error', $error);
            }

            return $this->redirectToRoute('app_admin_settings');
        }
        $company->name = $name;
        $company->legalForm = $this->clean($request->request->get('legalForm'));
        $company->taxId = $this->clean($request->request->get('taxId'));
        $company->email = $email !== '' ? $email : null;
        $company->phone = $this->clean($request->request->get('phone'));
        $company->address = $this->clean($request->request->get('address'));
        $company->postalCode = $this->clean($request->request->get('postalCode'));
        $company->city = $this->clean($request->request->get('city'));
        $company->country = $this->clean($request->request->get('country'));
        $company->currency = $currency;
        $company->defaultTaxRate = number_format((float) str_replace(',', '.', $taxRaw), 2, '.', '');
        $company->roundingMode = $roundingMode;
        $company->amountDecimals = (int) $decimalsRaw;
        $company->invoiceFooter = $this->clean($request->request->get('invoiceFooter'));
        $locale = (string) $request->request->get('locale', $company->locale);
        if (isset(TranslatorService::LOCALES[$locale])) {
            $company->locale = $locale;
        }
        $company->autoInvoicingEnabled = $request->request->has('autoInvoicingEnabled') ? $request->request->getBoolean('autoInvoicingEnabled') : false;
        $frequency = (string) $request->request->get('autoInvoicingFrequency', 'monthly');
        if (in_array($frequency, ['daily', 'weekly', 'monthly'], true)) {
            $company->autoInvoicingFrequency = $frequency;
        }
        $company->autoInvoicingDay = max(1, min(28, (int) $request->request->get('autoInvoicingDay', $company->autoInvoicingDay)));
        $company->allowNegativeStock = $request->request->getBoolean('allowNegativeStock');
        $company->latePenaltyRate = number_format(max(0, min(100, (float) str_replace(',', '.', (string) $request->request->get('latePenaltyRate', '0')))), 2, '.', '');
        $company->matchPriceTolerance = number_format(max(0, min(100, (float) str_replace(',', '.', (string) $request->request->get('matchPriceTolerance', '2')))), 2, '.', '');
        $company->maxDiscountPercent = number_format(max(0, min(100, (float) str_replace(',', '.', (string) $request->request->get('maxDiscountPercent', '25')))), 2, '.', '');
        $company->minMarginPercent = number_format(max(0, min(100, (float) str_replace(',', '.', (string) $request->request->get('minMarginPercent', '10')))), 2, '.', '');
        $company->controlMode = $request->request->get('controlMode') === 'block' ? 'block' : 'warn';
        $company->purchaseAutoApproveBelow = number_format(max(0, min(1000000000, (float) str_replace(',', '.', (string) $request->request->get('purchaseAutoApproveBelow', '0')))), 2, '.', '');
        $company->purchaseBuyerLimit = number_format(max(0, min(1000000000, (float) str_replace(',', '.', (string) $request->request->get('purchaseBuyerLimit', '0')))), 2, '.', '');
        $company->matchQtyTolerance = number_format(max(0, min(100, (float) str_replace(',', '.', (string) $request->request->get('matchQtyTolerance', '0')))), 2, '.', '');
        $company->recoveryFee = number_format(max(0, min(100000, (float) str_replace(',', '.', (string) $request->request->get('recoveryFee', '0')))), 2, '.', '');
            $strategy = (string) $request->request->get('priceStrategy', 'best_price');
            $company->priceStrategy = isset(\App\Service\PriceResolver::STRATEGIES[$strategy]) ? $strategy : 'best_price';
        $valuation = (string) $request->request->get('defaultValuationMethod', 'standard');
        if (isset(\App\Entity\Product::VALUATION_METHODS[$valuation])) {
            $company->defaultValuationMethod = $valuation;
        }
        $company->expiryAlertDays = max(0, min(365, (int) $request->request->get('expiryAlertDays', 30)));
        $wa = (string) $request->request->get('whatsappMode', 'off');
        $company->whatsappMode = in_array($wa, ['off', 'link', 'api'], true) ? $wa : 'off';
        $company->whatsappPhoneId = $this->clean($request->request->get('whatsappPhoneId'));
        $company->whatsappCountryPrefix = preg_replace('/\D/', '', (string) $request->request->get('whatsappCountryPrefix', '')) ?: null;
        $waToken = trim((string) $request->request->get('whatsappToken', ''));
        if ($waToken !== '') {
            $company->whatsappToken = $waToken;
        }
        $company->mailEnabled = $request->request->has('mailEnabled') ? $request->request->getBoolean('mailEnabled') : false;
        $company->mailFromName = $this->clean($request->request->get('mailFromName'));
        $mailFromEmail = $this->clean($request->request->get('mailFromEmail'));
        if ($mailFromEmail !== null && !filter_var($mailFromEmail, FILTER_VALIDATE_EMAIL)) {
            $this->addFlash('error', 'L’adresse d’expédition des e-mails est invalide.');

            return $this->redirectToRoute('app_admin_settings');
        }
        $company->mailFromEmail = $mailFromEmail;
        $company->smtpHost = $this->clean($request->request->get('smtpHost'));
        $company->smtpPort = max(1, min(65535, (int) $request->request->get('smtpPort', 587)));
        $company->smtpUser = $this->clean($request->request->get('smtpUser'));
        $smtpPassword = trim((string) $request->request->get('smtpPassword', ''));
        if ($smtpPassword !== '') {
            $company->smtpPassword = $smtpPassword;
        }
        $encryption = (string) $request->request->get('smtpEncryption', 'tls');
        if (in_array($encryption, ['tls', 'ssl', 'none'], true)) {
            $company->smtpEncryption = $encryption;
        }
        $company->remindersEnabled = $request->request->has('remindersEnabled') ? $request->request->getBoolean('remindersEnabled') : false;
        $company->reminderDelayDays = max(0, min(365, (int) $request->request->get('reminderDelayDays', 7)));

        $logoDir = $this->getParameter('kernel.project_dir').'/public/uploads/logos';
        $previousLogo = $company->logo;
        if ($logoExt !== null && $logoFile instanceof UploadedFile) {
            if (!is_dir($logoDir) && !@mkdir($logoDir, 0775, true) && !is_dir($logoDir)) {
                $this->addFlash('error', 'Impossible de créer le dossier de stockage des logos.');

                return $this->redirectToRoute('app_admin_settings');
            }
            $filename = sprintf('logo-%d-%s.%s', $company->id ?? 0, bin2hex(random_bytes(6)), $logoExt);
            $logoFile->move($logoDir, $filename);
            $company->logo = $filename;
            if ($previousLogo && $previousLogo !== $filename && is_file($logoDir.'/'.basename($previousLogo))) {
                @unlink($logoDir.'/'.basename($previousLogo));
            }
        } elseif ($removeLogo) {
            if ($previousLogo && is_file($logoDir.'/'.basename($previousLogo))) {
                @unlink($logoDir.'/'.basename($previousLogo));
            }
            $company->logo = null;
        }
        $this->em->flush();
        $this->audit->log('update', 'company', $company->id, 'Paramètres société mis à jour', [
            'name' => $company->name,
            'currency' => $company->currency,
            'rounding_mode' => $company->roundingMode,
            'amount_decimals' => $company->amountDecimals,
            'logo' => $company->logo,
        ]);
        $this->addFlash('success', 'Les paramètres de la société ont été enregistrés.');

        return $this->redirectToRoute('app_admin_settings');
    }

    #[Route('/admin/parametres/depots', name: 'app_admin_warehouse_new', methods: ['POST'])]
    #[Route('/admin/parametres/depots/{id}', name: 'app_admin_warehouse_edit', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function saveWarehouse(Request $request, ?int $id = null): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('admin.settings');
        $company = $this->company();
        $warehouse = null;
        if ($id !== null) {
            $warehouse = $this->em->getRepository(Warehouse::class)->find($id);
            if (!$warehouse || $warehouse->company?->id !== $company->id) {
                throw new NotFoundHttpException('Dépôt introuvable.');
            }
        }
        $isNew = $warehouse === null;
        if ($isNew) {
            $warehouse = new Warehouse();
            $warehouse->company = $company;
        }
        $code = strtoupper(trim((string) $request->request->get('code', '')));
        $name = trim((string) $request->request->get('name', ''));
        $type = (string) $request->request->get('type', 'depot');
        if ($code === '' || $name === '') {
            $this->addFlash('error', 'Le code et le nom du dépôt sont obligatoires.');

            return $this->redirectToRoute('app_admin_settings');
        }
        if (!preg_match('/^[A-Z0-9\-_]{2,30}$/', $code)) {
            $this->addFlash('error', 'Le code dépôt doit contenir 2 à 30 caractères (lettres majuscules, chiffres, tirets).');

            return $this->redirectToRoute('app_admin_settings');
        }
        $existing = $this->em->getRepository(Warehouse::class)->findOneBy(['company' => $company, 'code' => $code]);
        if ($existing && $existing->id !== $warehouse->id) {
            $this->addFlash('error', sprintf('Le code dépôt « %s » existe déjà.', $code));

            return $this->redirectToRoute('app_admin_settings');
        }
        if (!in_array($type, ['depot', 'magasin'], true)) {
            $type = 'depot';
        }
        $warehouse->code = $code;
        $warehouse->name = $name;
        $warehouse->city = $this->clean($request->request->get('city'));
        $warehouse->type = $type;
        $warehouse->active = $request->request->getBoolean('active');
        $this->em->persist($warehouse);
        $this->em->flush();
        $this->audit->log($isNew ? 'create' : 'update', 'warehouse', $warehouse->id, sprintf('%s du dépôt %s — %s', $isNew ? 'Création' : 'Modification', $warehouse->code, $warehouse->name), ['active' => $warehouse->active, 'type' => $warehouse->type]);
        $this->addFlash('success', $isNew ? sprintf('Le dépôt « %s » a été créé.', $warehouse->name) : sprintf('Le dépôt « %s » a été mis à jour.', $warehouse->name));

        return $this->redirectToRoute('app_admin_settings');
    }

    #[Route('/admin/parametres/depots/{id}/basculer', name: 'app_admin_warehouse_toggle', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function toggleWarehouse(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('admin.settings');
        $company = $this->company();
        $warehouse = $this->em->getRepository(Warehouse::class)->find($id);
        if (!$warehouse || $warehouse->company?->id !== $company->id) {
            throw new NotFoundHttpException('Dépôt introuvable.');
        }
        if ($warehouse->active) {
            $others = (int) $this->em->createQueryBuilder()->select('COUNT(w.id)')->from(Warehouse::class, 'w')
                ->andWhere('w.company = :company')->andWhere('w.active = true')->andWhere('w.id != :id')
                ->setParameter('company', $company)->setParameter('id', $warehouse->id)->getQuery()->getSingleScalarResult();
            if ($others === 0) {
                $this->addFlash('error', 'Impossible de désactiver le dernier dépôt actif.');

                return $this->redirectToRoute('app_admin_settings');
            }
        }
        $warehouse->active = !$warehouse->active;
        $this->em->flush();
        $this->audit->log('update', 'warehouse', $warehouse->id, sprintf('Dépôt %s %s', $warehouse->code, $warehouse->active ? 'activé' : 'désactivé'), ['active' => $warehouse->active]);
        $this->addFlash('success', sprintf('Le dépôt « %s » est désormais %s.', $warehouse->name, $warehouse->active ? 'actif' : 'inactif'));

        return $this->redirectToRoute('app_admin_settings');
    }

    #[Route('/admin/parametres/promotions', name: 'app_admin_pricerule_new', methods: ['POST'])]
    #[Route('/admin/parametres/promotions/{id}', name: 'app_admin_pricerule_edit', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function savePriceRule(Request $request, ?int $id = null): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('admin.settings');
        $company = $this->company();
        $rule = null;
        if ($id !== null) {
            $rule = $this->em->getRepository(PriceRule::class)->find($id);
            if (!$rule || $rule->company?->id !== $company->id) {
                throw new NotFoundHttpException('Règle de prix introuvable.');
            }
        }
        $isNew = $rule === null;
        if ($isNew) {
            $rule = new PriceRule();
            $rule->company = $company;
        }
        $name = trim((string) $request->request->get('name', ''));
        $discountRaw = trim((string) $request->request->get('discountPercent', ''));
        $productId = $this->inputInt($request, 'product_id', 0, true) ?: null;
        $category = $this->clean($request->request->get('category'));
        $startRaw = trim((string) $request->request->get('startDate', ''));
        $endRaw = trim((string) $request->request->get('endDate', ''));
        $errors = [];
        if ($name === '') {
            $errors[] = 'Le nom de la promotion est obligatoire.';
        }
        if (!is_numeric(str_replace(',', '.', $discountRaw)) || (float) str_replace(',', '.', $discountRaw) <= 0 || (float) str_replace(',', '.', $discountRaw) > 100) {
            $errors[] = 'La remise de la promotion doit être comprise entre 0 et 100 %.';
        }
        if (!$productId && !$category) {
            $errors[] = 'Ciblez un article précis ou une catégorie entière.';
        }
        if ($productId) {
            $product = $this->em->getRepository(Product::class)->find($productId);
            if (!$product || $product->company?->id !== $company->id) {
                $errors[] = 'Article ciblé invalide.';
            }
        }
        $start = null;
        $end = null;
        if ($startRaw !== '') {
            $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $startRaw) ?: null;
            if (!$start || $start->format('Y-m-d') !== $startRaw) {
                $errors[] = 'Date de début invalide.';
                $start = null;
            }
        }
        if ($endRaw !== '') {
            $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $endRaw) ?: null;
            if (!$end || $end->format('Y-m-d') !== $endRaw) {
                $errors[] = 'Date de fin invalide.';
                $end = null;
            }
        }
        if ($start && $end && $end < $start) {
            $errors[] = 'La date de fin doit être postérieure à la date de début.';
        }
        if ($errors) {
            foreach ($errors as $error) {
                $this->addFlash('error', $error);
            }

            return $this->redirectToRoute('app_admin_settings');
        }
        $rule->name = $name;
        $rule->product = $productId ? $this->em->getRepository(Product::class)->find($productId) : null;
        $rule->category = $category;
        $rule->discountPercent = number_format((float) str_replace(',', '.', $discountRaw), 2, '.', '');
        $rule->startDate = $start;
        $rule->endDate = $end;
        $rule->active = $request->request->getBoolean('active');
        $this->em->persist($rule);
        $this->em->flush();
        $this->audit->log($isNew ? 'create' : 'update', 'price_rule', $rule->id, sprintf('%s de la promotion « %s » (−%s %%)', $isNew ? 'Création' : 'Modification', $rule->name, rtrim(rtrim(number_format((float) $rule->discountPercent, 2, ',', ''), '0'), ',')), ['discount' => $rule->discountPercent, 'active' => $rule->active]);
        $this->addFlash('success', $isNew ? sprintf('La promotion « %s » a été créée.', $rule->name) : sprintf('La promotion « %s » a été mise à jour.', $rule->name));

        return $this->redirectToRoute('app_admin_settings');
    }

    #[Route('/admin/parametres/promotions/{id}/basculer', name: 'app_admin_pricerule_toggle', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function togglePriceRule(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('admin.settings');
        $company = $this->company();
        $rule = $this->em->getRepository(PriceRule::class)->find($id);
        if (!$rule || $rule->company?->id !== $company->id) {
            throw new NotFoundHttpException('Règle de prix introuvable.');
        }
        $rule->active = !$rule->active;
        $this->em->flush();
        $this->audit->log('update', 'price_rule', $rule->id, sprintf('Promotion « %s » %s', $rule->name, $rule->active ? 'activée' : 'désactivée'), ['active' => $rule->active]);
        $this->addFlash('success', sprintf('La promotion « %s » est désormais %s.', $rule->name, $rule->active ? 'active' : 'inactive'));

        return $this->redirectToRoute('app_admin_settings');
    }

    #[Route('/admin/parametres/promotions/{id}/supprimer', name: 'app_admin_pricerule_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function deletePriceRule(int $id, Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('admin.settings');
        $company = $this->company();
        $rule = $this->em->getRepository(PriceRule::class)->find($id);
        if (!$rule || $rule->company?->id !== $company->id) {
            throw new NotFoundHttpException('Règle de prix introuvable.');
        }
        $name = $rule->name;
        $ruleId = $rule->id;
        $this->em->remove($rule);
        $this->em->flush();
        $this->audit->log('delete', 'price_rule', $ruleId, sprintf('Suppression de la promotion « %s »', $name));
        $this->addFlash('success', sprintf('La promotion « %s » a été supprimée.', $name));

        return $this->redirectToRoute('app_admin_settings');
    }

    // ------------------------------------------------------------------
    // Journal d'audit
    // ------------------------------------------------------------------

    // ------------------------------------------------------------------
    // Multi-société : sociétés & adhésions
    // ------------------------------------------------------------------

    #[Route('/admin/societes', name: 'app_admin_companies', methods: ['GET'])]
    public function companies(): Response
    {
        $this->denyPerm('admin.users');
        $user = $this->currentUser();
        $companies = $this->em->getRepository(Company::class)->findBy([], ['name' => 'ASC']);
        $memberships = $this->em->getRepository(CompanyMembership::class)->findBy([], ['company' => 'ASC', 'id' => 'ASC']);
        $users = $this->em->getRepository(User::class)->findBy([], ['name' => 'ASC']);
        $byCompany = [];
        foreach ($memberships as $membership) {
            if ($membership->company) {
                $byCompany[$membership->company->id][] = $membership;
            }
        }
        $activeCompany = $this->company();
        $primaryCompany = $this->companyContext->getCompany($user);

        return $this->renderPage('admin/companies.html.twig', [
            'companies' => $companies,
            'membershipsByCompany' => $byCompany,
            'users' => $users,
            'roleChoices' => User::ROLE_CHOICES,
            'currencies' => self::CURRENCIES,
            'locales' => TranslatorService::LOCALES,
            'activeCompany' => $activeCompany,
            'primaryCompany' => $primaryCompany,
            'memberships' => $this->companyContext->getChoices($user),
            'canManage' => $this->permissions->can($user, 'admin.users'),
        ], 'admin_companies');
    }

    #[Route('/admin/societes/nouvelle', name: 'app_admin_company_new', methods: ['POST'])]
    public function companyCreate(Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('admin.users');
        $name = trim((string) $request->request->get('name', ''));
        $code = strtoupper(trim((string) $request->request->get('code', '')));
        $errors = [];
        if ($name === '') {
            $errors[] = 'La raison sociale est obligatoire.';
        }
        if ($code === '' || !preg_match('/^[A-Z0-9_-]{2,30}$/', $code)) {
            $errors[] = 'Le code société doit contenir 2 à 30 caractères (majuscules, chiffres, - ou _).';
        } elseif ($this->em->getRepository(Company::class)->findOneBy(['code' => $code])) {
            $errors[] = 'Ce code société est déjà utilisé.';
        }
        $currency = (string) $request->request->get('currency', 'EUR');
        if (!isset(self::CURRENCIES[$currency])) {
            $currency = 'EUR';
        }
        if ($errors) {
            foreach ($errors as $error) {
                $this->addFlash('error', $error);
            }

            return $this->redirectToRoute('app_admin_companies');
        }
        $company = new Company();
        $company->name = $name;
        $company->code = $code;
        $company->currency = $currency;
        $locale = (string) $request->request->get('locale', 'fr');
        $company->locale = isset(TranslatorService::LOCALES[$locale]) ? $locale : 'fr';
        $company->taxId = $this->clean($request->request->get('taxId'));
        $company->email = $this->clean($request->request->get('email'));
        $company->createdAt = new \DateTimeImmutable();
        $this->em->persist($company);
        $this->em->flush();
        $this->audit->log('create', 'company', $company->id, sprintf('Société %s (%s) créée', $company->name, $company->code), [
            'code' => $company->code,
            'currency' => $company->currency,
            'locale' => $company->locale,
        ]);
        $this->addFlash('success', sprintf('Société %s créée. Ajoutez ensuite des membres avec leur rôle.', $company->name));

        return $this->redirectToRoute('app_admin_companies');
    }

    #[Route('/admin/societes/membres', name: 'app_admin_membership_save', methods: ['POST'])]
    public function membershipSave(Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('admin.users');
        $userId = $this->inputInt($request, 'user_id', 0, true);
        $companyId = $this->inputInt($request, 'company_id', 0, true);
        $role = (string) $request->request->get('role', 'commercial');
        $active = $request->request->getBoolean('active', true);
        $target = $this->em->getRepository(User::class)->find($userId);
        $company = $this->em->getRepository(Company::class)->find($companyId);
        if (!$target || !$company) {
            $this->addFlash('error', 'Utilisateur ou société introuvable.');

            return $this->redirectToRoute('app_admin_companies');
        }
        if (!isset(User::ROLE_CHOICES[$role])) {
            $this->addFlash('error', 'Rôle invalide.');

            return $this->redirectToRoute('app_admin_companies');
        }
        $membership = $this->em->getRepository(CompanyMembership::class)->findOneBy(['user' => $target, 'company' => $company]);
        $wasActiveAdmin = $membership && $membership->role === 'admin' && $membership->active;
        if ($wasActiveAdmin && ($role !== 'admin' || !$active)) {
            $otherAdmins = (int) $this->em->createQueryBuilder()->select('COUNT(m.id)')->from(CompanyMembership::class, 'm')
                ->andWhere('m.company = :company')->andWhere('m.role = :role')->andWhere('m.active = true')->andWhere('m.id != :id')
                ->setParameter('company', $company)->setParameter('role', 'admin')->setParameter('id', $membership->id)
                ->getQuery()->getSingleScalarResult();
            if ($otherAdmins === 0) {
                $this->addFlash('error', 'Impossible de retirer le dernier administrateur actif de cette société.');

                return $this->redirectToRoute('app_admin_companies');
            }
        }
        $isNew = $membership === null;
        if (!$membership) {
            $membership = new CompanyMembership();
            $membership->user = $target;
            $membership->company = $company;
            $membership->createdAt = new \DateTimeImmutable();
            $this->em->persist($membership);
        }
        $membership->role = $role;
        $membership->active = $active;
        $this->em->flush();
        $this->audit->log($isNew ? 'create' : 'update', 'company_membership', $membership->id, sprintf('%s %s dans %s avec le rôle %s%s', $isNew ? 'Ajout de' : 'Mise à jour de', $target->name, $company->name, $membership->getRoleLabel(), $active ? '' : ' (inactif)'), [
            'user_id' => $target->id,
            'company_id' => $company->id,
            'role' => $role,
            'active' => $active,
        ]);
        $this->addFlash('success', sprintf('Adhésion de %s à %s enregistrée (%s).', $target->name, $company->name, $membership->getRoleLabel()));

        return $this->redirectToRoute('app_admin_companies');
    }

    #[Route('/admin/societes/{id}/membres/{membership}/supprimer', name: 'app_admin_membership_delete', methods: ['POST'], requirements: ['id' => '\d+', 'membership' => '\d+'])]
    public function membershipDelete(int $id, int $membership, Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('admin.users');
        $company = $this->em->getRepository(Company::class)->find($id);
        $entity = $this->em->getRepository(CompanyMembership::class)->find($membership);
        if (!$company || !$entity || $entity->company?->id !== $company->id) {
            throw new NotFoundHttpException('Adhésion introuvable.');
        }
        if ($entity->user?->company?->id === $company->id && $entity->active && $entity->role === 'admin') {
            $otherAdmins = (int) $this->em->createQueryBuilder()->select('COUNT(m.id)')->from(CompanyMembership::class, 'm')
                ->andWhere('m.company = :company')->andWhere('m.role = :role')->andWhere('m.active = true')->andWhere('m.id != :id')
                ->setParameter('company', $company)->setParameter('role', 'admin')->setParameter('id', $entity->id)
                ->getQuery()->getSingleScalarResult();
            if ($otherAdmins === 0) {
                $this->addFlash('error', 'Impossible de supprimer le dernier administrateur actif de cette société.');

                return $this->redirectToRoute('app_admin_companies');
            }
        }
        $label = sprintf('%s retiré de %s', $entity->user?->name ?? 'Utilisateur', $company->name);
        $this->em->remove($entity);
        $this->em->flush();
        $this->audit->log('delete', 'company_membership', $membership, $label, ['company_id' => $company->id]);
        $this->addFlash('success', $label.'.');

        return $this->redirectToRoute('app_admin_companies');
    }

    // ------------------------------------------------------------------
    // Journal des e-mails & test SMTP
    // ------------------------------------------------------------------

    #[Route('/admin/emails', name: 'app_admin_emails', methods: ['GET'])]
    public function emails(Request $request): Response
    {
        $this->denyPerm('admin.settings');
        $company = $this->company();
        $q = trim((string) $request->query->get('q', ''));
        $type = (string) $request->query->get('type', '');
        $status = (string) $request->query->get('status', '');
        $page = max(1, $this->inputInt($request, 'page', 1));
        $perPage = 20;
        $base = $this->em->createQueryBuilder()->from(EmailLog::class, 'e')
            ->andWhere('e.company = :company')->setParameter('company', $company);
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $base->andWhere('LOWER(e.toEmail) LIKE :q OR LOWER(e.subject) LIKE :q')->setParameter('q', $term);
        }
        if (isset(EmailLog::TYPE_LABELS[$type])) {
            $base->andWhere('e.type = :type')->setParameter('type', $type);
        }
        if (isset(EmailLog::STATUS_LABELS[$status])) {
            $base->andWhere('e.status = :status')->setParameter('status', $status);
        }
        $total = (int) (clone $base)->select('COUNT(e.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $rows = $base->select('e', 'd', 't')->leftJoin('e.document', 'd')->leftJoin('e.thirdParty', 't')
            ->orderBy('e.createdAt', 'DESC')->addOrderBy('e.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

        return $this->renderPage('admin/emails.html.twig', [
            'emails' => $rows,
            'q' => $q,
            'type' => $type,
            'status' => $status,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'types' => EmailLog::TYPE_LABELS,
            'statuses' => EmailLog::STATUS_LABELS,
            'company' => $company,
        ], 'admin_emails');
    }

    #[Route('/admin/emails/test', name: 'app_admin_email_test', methods: ['POST'])]
    public function emailTest(Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('admin.settings');
        $company = $this->company();
        $user = $this->currentUser();
        $to = trim((string) $request->request->get('to', $user->email));
        try {
            $log = $this->mail->send(
                $company,
                $to,
                'Test de configuration e-mail — '.$company->name,
                '<p>Bonjour '.htmlspecialchars($user->name, ENT_QUOTES, 'UTF-8').',</p><p>Ce message confirme la configuration e-mail de <strong>'.htmlspecialchars($company->name, ENT_QUOTES, 'UTF-8').'</strong> sur ONE FACT.</p><p>Si vous recevez ce message, l’envoi réel est opérationnel.</p>',
                'test',
                [],
                null,
                null,
                $user
            );
            if ($log->status === 'failed') {
                $this->addFlash('error', 'Échec de l’envoi du test : '.($log->error ?? 'erreur SMTP'));
            } elseif ($log->status === 'logged') {
                $this->addFlash('success', 'Envoi réel désactivé : l’e-mail de test a été journalisé dans var/log/mail/ (statut « Journalisé »).');
            } else {
                $this->addFlash('success', 'E-mail de test envoyé à '.$to.'.');
            }
        } catch (\Throwable $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_admin_settings');
    }

    #[Route('/admin/journal', name: 'app_admin_audit', methods: ['GET'])]
    public function audit(Request $request): Response
    {
        $this->denyPerm('admin.audit');
        $company = $this->company();
        $q = trim((string) $request->query->get('q', ''));
        $action = (string) $request->query->get('action', '');
        $entityType = (string) $request->query->get('entity_type', '');
        $userId = $this->inputInt($request, 'user', 0);
        $dateFrom = trim((string) $request->query->get('date_from', ''));
        $dateTo = trim((string) $request->query->get('date_to', ''));
        $page = max(1, $this->inputInt($request, 'page', 1));
        $perPage = 20;

        $base = $this->em->createQueryBuilder()->from(AuditLog::class, 'l')->leftJoin('l.user', 'u')
            ->andWhere('l.company = :company')->setParameter('company', $company);
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $base->andWhere('LOWER(l.summary) LIKE :q OR LOWER(COALESCE(u.name, \'\')) LIKE :q OR LOWER(COALESCE(u.email, \'\')) LIKE :q OR LOWER(l.entityType) LIKE :q')
                ->setParameter('q', $term);
        }
        if ($action !== '') {
            $base->andWhere('l.action = :action')->setParameter('action', $action);
        }
        if ($entityType !== '') {
            $base->andWhere('l.entityType = :et')->setParameter('et', $entityType);
        }
        if ($userId > 0) {
            $base->andWhere('l.user = :uid')->setParameter('uid', $userId);
        }
        if ($dateFrom !== '' && $this->isValidDate($dateFrom)) {
            $base->andWhere('l.createdAt >= :from')->setParameter('from', new \DateTimeImmutable($dateFrom.' 00:00:00'));
        }
        if ($dateTo !== '' && $this->isValidDate($dateTo)) {
            $base->andWhere('l.createdAt <= :to')->setParameter('to', new \DateTimeImmutable($dateTo.' 23:59:59'));
        }

        $total = (int) (clone $base)->select('COUNT(l.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        /** @var list<AuditLog> $logs */
        $logs = $base->select('l', 'u')->orderBy('l.createdAt', 'DESC')->addOrderBy('l.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

        $actions = array_column($this->em->createQueryBuilder()->select('DISTINCT l.action')->from(AuditLog::class, 'l')
            ->andWhere('l.company = :company')->setParameter('company', $company)->orderBy('l.action', 'ASC')->getQuery()->getArrayResult(), 'action');
        $entityTypes = array_column($this->em->createQueryBuilder()->select('DISTINCT l.entityType')->from(AuditLog::class, 'l')
            ->andWhere('l.company = :company')->setParameter('company', $company)->orderBy('l.entityType', 'ASC')->getQuery()->getArrayResult(), 'entityType');
        $users = $this->em->getRepository(User::class)->findBy(['company' => $company], ['name' => 'ASC']);

        $actionLabels = [
            'create' => 'Création', 'update' => 'Modification', 'delete' => 'Suppression', 'validate' => 'Validation', 'cancel' => 'Annulation',
            'convert' => 'Transformation', 'payment' => 'Règlement', 'stock' => 'Mouvement de stock', 'login' => 'Connexion', 'login_failed' => 'Échec de connexion',
            'export' => 'Export', 'reminder' => 'Relance', 'override' => 'Dérogation', 'api' => 'API',
        ];

        return $this->renderPage('admin/audit.html.twig', [
            'logs' => $logs,
            'integrity' => $request->query->getBoolean('verify') ? $this->audit->verify($company) : null,
            'actions' => $actions,
            'entityTypes' => $entityTypes,
            'users' => $users,
            'actionLabels' => $actionLabels,
            'q' => $q,
            'action' => $action,
            'entityType' => $entityType,
            'userId' => $userId,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ], 'admin_audit');
    }

    // ------------------------------------------------------------------
    // Profil
    // ------------------------------------------------------------------

    #[Route('/admin/profil', name: 'app_profile', methods: ['GET', 'POST'])]
    public function profile(Request $request): Response
    {
        $user = $this->currentUser();
        $errors = [];
        $section = 'info';

        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $section = (string) $request->request->get('section', 'info');
            if ($section === 'password') {
                $currentPassword = (string) $request->request->get('current_password', '');
                $newPassword = (string) $request->request->get('new_password', '');
                $confirm = (string) $request->request->get('new_password_confirm', '');
                if (!$this->hasher->isPasswordValid($user, $currentPassword)) {
                    $errors['current_password'] = 'Le mot de passe actuel est incorrect.';
                }
                if (mb_strlen($newPassword) < 8) {
                    $errors['new_password'] = 'Le nouveau mot de passe doit contenir au moins 8 caractères.';
                } elseif (!preg_match('/[A-Za-z]/', $newPassword) || !preg_match('/\d/', $newPassword)) {
                    $errors['new_password'] = 'Le nouveau mot de passe doit contenir au moins une lettre et un chiffre.';
                } elseif ($newPassword !== $confirm) {
                    $errors['new_password_confirm'] = 'La confirmation ne correspond pas.';
                }
                if (!$errors) {
                    $user->password = $this->hasher->hashPassword($user, $newPassword);
                    $this->em->flush();
                    $this->audit->log('update', 'user', $user->id, 'Mot de passe modifié par l’utilisateur', [], $user);
                    $this->addFlash('success', 'Votre mot de passe a été modifié.');

                    return $this->redirectToRoute('app_profile');
                }
            } else {
                $section = 'info';
                $name = trim((string) $request->request->get('name', ''));
                $email = mb_strtolower(trim((string) $request->request->get('email', '')));
                $color = (string) $request->request->get('color', $user->color);
                if ($name === '') {
                    $errors['name'] = 'Le nom est obligatoire.';
                }
                if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errors['email'] = 'Adresse e-mail invalide.';
                } else {
                    $existing = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
                    if ($existing && $existing->id !== $user->id) {
                        $errors['email'] = 'Cette adresse e-mail est déjà utilisée.';
                    }
                }
                if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                    $errors['color'] = 'Couleur invalide.';
                }
                if (!$errors) {
                    $user->name = $name;
                    $user->email = $email;
                    $user->color = strtolower($color);
                    $this->em->flush();
                    $this->audit->log('update', 'user', $user->id, 'Profil mis à jour', [], $user);
                    $this->addFlash('success', 'Votre profil a été mis à jour.');

                    return $this->redirectToRoute('app_profile');
                }
            }
        }

        $permissions = [];
        foreach (PermissionService::PERMISSION_LABELS as $perm => $label) {
            if ($this->permissions->can($user, $perm)) {
                $permissions[] = $label;
            }
        }
        $company = $this->company();
        $myStats = [
            'open_docs' => (int) $this->em->createQueryBuilder()->select('COUNT(d.id)')->from(\App\Entity\CommercialDocument::class, 'd')
                ->andWhere('d.company = :company')->andWhere('d.owner = :me')->andWhere('d.status IN (:statuses)')
                ->setParameter('company', $company)->setParameter('me', $user)->setParameter('statuses', ['draft', 'sent', 'confirmed', 'partially_delivered', 'validated', 'partially_paid'])
                ->getQuery()->getSingleScalarResult(),
            'recent_logs' => $this->em->getRepository(AuditLog::class)->findBy(['user' => $user, 'company' => $company], ['createdAt' => 'DESC'], 6),
        ];

        return $this->renderPage('admin/profile.html.twig', [
            'formUser' => $user,
            'errors' => $errors,
            'section' => $section,
            'permissions' => $permissions,
            'myStats' => $myStats,
        ], null);
    }

    #[Route('/admin/profil/jeton', name: 'app_profile_token', methods: ['POST'])]
    public function profileToken(Request $request): Response
    {
        $this->checkCsrf($request);
        $user = $this->currentUser();
        $token = $this->generateToken();
        $user->apiToken = $token;
        $this->em->flush();
        $this->audit->log('update', 'user', $user->id, 'Jeton API personnel régénéré', [], $user);
        $this->addFlash('success', 'Votre nouveau jeton API est : '.$token);

        return $this->redirectToRoute('app_profile');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function generateToken(): string
    {
        do {
            $token = 'of_live_'.bin2hex(random_bytes(16));
            $existing = $this->em->getRepository(User::class)->findOneBy(['apiToken' => $token]);
        } while ($existing !== null);

        return $token;
    }

    private function clean(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function isValidDate(string $value): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d instanceof \DateTimeImmutable && $d->format('Y-m-d') === $value;
    }
}
