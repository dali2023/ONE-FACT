<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\ThirdParty;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/** Import de tiers (clients, prospects, fournisseurs) depuis un tableur : mappage automatique, aperçu, détection de doublons. */
class ThirdPartyImportService
{
    public const FIELDS = [
        'name' => ['Raison sociale *', ['nom', 'raison sociale', 'name', 'societe', 'entreprise', 'client', 'fournisseur', 'company', 'designation']],
        'type' => ['Type (client / prospect / fournisseur)', ['type', 'nature', 'categorie tiers', 'role']],
        'email' => ['E-mail', ['email', 'e mail', 'mail', 'courriel']],
        'phone' => ['Téléphone', ['telephone', 'tel', 'phone', 'mobile', 'gsm']],
        'address' => ['Adresse', ['adresse', 'address', 'rue']],
        'postalCode' => ['Code postal', ['code postal', 'cp', 'zip', 'postal code']],
        'city' => ['Ville', ['ville', 'city', 'localite']],
        'country' => ['Pays', ['pays', 'country']],
        'taxId' => ['N° TVA / SIRET', ['tva', 'n tva', 'numero tva', 'siret', 'siren', 'tax id', 'vat', 'identifiant fiscal', 'matricule fiscal']],
        'contactName' => ['Contact', ['contact', 'interlocuteur', 'contact name']],
        'category' => ['Catégorie', ['categorie', 'category', 'famille']],
        'paymentTerms' => ['Délai de règlement (jours)', ['delai', 'delai reglement', 'echeance', 'payment terms', 'conditions de reglement']],
        'creditLimit' => ['Plafond de crédit', ['plafond', 'encours max', 'credit limit', 'limite credit']],
        'notes' => ['Notes', ['notes', 'commentaire', 'remarques', 'observations']],
    ];

    private const TYPE_MAP = ['client' => 'customer', 'customer' => 'customer', 'prospect' => 'prospect', 'fournisseur' => 'supplier', 'supplier' => 'supplier', 'vendor' => 'supplier'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NumberGenerator $numbers,
        private readonly AuditService $audit,
    ) {
    }

    /** @param list<string> $headers @return array<string, int> champ => index de colonne */
    public function suggestMapping(array $headers): array
    {
        $map = [];
        foreach ($headers as $i => $h) {
            $n = ProductImportService::normalize((string) $h);
            foreach (self::FIELDS as $key => [, $syn]) {
                if (!isset($map[$key]) && ($n === ProductImportService::normalize(self::FIELDS[$key][0]) || in_array($n, $syn, true))) {
                    $map[$key] = $i;
                    break;
                }
            }
        }

        return $map;
    }

    /**
     * @param list<list<string>> $rows
     * @param array<string, int> $mapping
     *
     * @return array{create: list<array<string, mixed>>, duplicates: list<array{line: int, name: string, reason: string}>, errors: list<array{line: int, message: string}>}
     */
    public function analyze(Company $company, array $rows, array $mapping, string $defaultType): array
    {
        $existing = $this->em->getRepository(ThirdParty::class)->findBy(['company' => $company]);
        $seen = [];
        foreach ($existing as $t) {
            foreach ($this->keys($t->taxId, $t->email, $t->name) as $k) {
                $seen[$k] = $t->code.' — '.$t->name;
            }
        }
        $out = ['create' => [], 'duplicates' => [], 'errors' => []];
        foreach ($rows as $idx => $row) {
            $line = $idx + 2;
            $get = static fn (string $f): string => isset($mapping[$f]) ? trim((string) ($row[$mapping[$f]] ?? '')) : '';
            if (implode('', array_map('trim', $row)) === '') {
                continue;
            }
            $name = $get('name');
            if ($name === '') {
                $out['errors'][] = ['line' => $line, 'message' => 'Raison sociale manquante.'];
                continue;
            }
            $typeRaw = ProductImportService::normalize($get('type'));
            $type = $typeRaw !== '' ? (self::TYPE_MAP[$typeRaw] ?? null) : $defaultType;
            if (!$type) {
                $out['errors'][] = ['line' => $line, 'message' => sprintf('Type inconnu « %s » (client, prospect ou fournisseur).', $get('type'))];
                continue;
            }
            $email = $get('email');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $out['errors'][] = ['line' => $line, 'message' => sprintf('E-mail invalide « %s ».', $email)];
                continue;
            }
            $dup = null;
            foreach ($this->keys($get('taxId'), $email, $name) as $k) {
                if (isset($seen[$k])) {
                    $dup = $seen[$k];
                    break;
                }
            }
            if ($dup) {
                $out['duplicates'][] = ['line' => $line, 'name' => $name, 'reason' => 'Doublon de '.$dup];
                continue;
            }
            foreach ($this->keys($get('taxId'), $email, $name) as $k) {
                $seen[$k] = 'ligne '.$line.' du fichier';
            }
            $out['create'][] = [
                'type' => $type, 'name' => $name, 'email' => $email ?: null, 'phone' => $get('phone') ?: null, 'address' => $get('address') ?: null,
                'postalCode' => $get('postalCode') ?: null, 'city' => $get('city') ?: null, 'country' => $get('country') ?: 'France',
                'taxId' => $get('taxId') ?: null, 'contactName' => $get('contactName') ?: null, 'category' => $get('category') ?: null,
                'paymentTerms' => $get('paymentTerms') !== '' ? max(0, (int) $get('paymentTerms')) : 30,
                'creditLimit' => $get('creditLimit') !== '' ? max(0.0, (float) str_replace([',', ' '], ['.', ''], $get('creditLimit'))) : 0.0,
                'notes' => $get('notes') ?: null,
            ];
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $plan @return int nombre de tiers créés */
    public function execute(Company $company, User $user, array $plan, string $filename): int
    {
        $n = 0;
        $this->em->wrapInTransaction(function () use ($company, $user, $plan, &$n): void {
            foreach ($plan as $r) {
                $t = new ThirdParty();
                $t->company = $company;
                $t->type = $r['type'];
                $t->status = $r['type'] === 'prospect' ? 'prospect' : 'active';
                $t->code = $this->numbers->generate($company, $r['type']);
                foreach (['name', 'email', 'phone', 'address', 'postalCode', 'city', 'country', 'taxId', 'contactName', 'category', 'notes'] as $f) {
                    $t->$f = isset($r[$f]) ? mb_substr((string) $r[$f], 0, $f === 'notes' || $f === 'address' ? 2000 : 180) : null;
                }
                $t->paymentTerms = (int) $r['paymentTerms'];
                $t->creditLimit = number_format((float) $r['creditLimit'], 2, '.', '');
                $t->owner = $user;
                $t->source = 'import';
                $this->em->persist($t);
                ++$n;
            }
        });
        $this->audit->log('import', 'third_party', null, sprintf('Import de %d tiers depuis %s', $n, $filename));

        return $n;
    }

    /** @return list<string> clés de dédoublonnage */
    private function keys(?string $taxId, ?string $email, ?string $name): array
    {
        $k = [];
        if ($taxId && ($t = preg_replace('/\s+/', '', strtolower($taxId)))) {
            $k[] = 'tax:'.$t;
        }
        if ($email) {
            $k[] = 'mail:'.strtolower(trim($email));
        }
        if ($name) {
            $k[] = 'name:'.ProductImportService::normalize($name);
        }

        return $k;
    }
}
