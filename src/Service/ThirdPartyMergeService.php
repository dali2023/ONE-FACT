<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\ThirdParty;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/** Détection de doublons de tiers et fusion (toutes les références sont reportées sur la fiche conservée). */
class ThirdPartyMergeService
{
    public function __construct(private EntityManagerInterface $em, private AuditService $audit)
    {
    }

    private static function norm(?string $v): string
    {
        $v = mb_strtolower(trim((string) $v));

        return preg_replace('/[^a-z0-9]+/', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $v) ?: $v) ?? '';
    }

    /**
     * @return list<array{reason: string, items: list<ThirdParty>}>
     */
    public function findDuplicates(Company $company): array
    {
        $all = $this->em->getRepository(ThirdParty::class)->findBy(['company' => $company], ['name' => 'ASC']);
        $keys = [
            'Même identifiant fiscal' => fn (ThirdParty $t) => self::norm($t->taxId),
            'Même e-mail' => fn (ThirdParty $t) => mb_strtolower(trim((string) $t->email)),
            'Même raison sociale' => fn (ThirdParty $t) => self::norm($t->name),
            'Même téléphone' => fn (ThirdParty $t) => preg_replace('/\D+/', '', (string) $t->phone) ?? '',
        ];
        $groups = [];
        $seen = [];
        foreach ($keys as $reason => $fn) {
            $buckets = [];
            foreach ($all as $t) {
                $k = $fn($t);
                if ($k !== '' && strlen($k) >= 4) {
                    $buckets[$k][] = $t;
                }
            }
            foreach ($buckets as $items) {
                if (count($items) < 2) {
                    continue;
                }
                $ids = array_map(static fn (ThirdParty $t) => $t->id, $items);
                sort($ids);
                $sig = implode('-', $ids);
                if (isset($seen[$sig])) {
                    continue;
                }
                $seen[$sig] = true;
                $groups[] = ['reason' => $reason, 'items' => $items];
            }
        }

        return $groups;
    }

    /** Fusionne $drop dans $keep et supprime $drop. Retourne le nombre de lignes liées reportées. */
    public function merge(ThirdParty $keep, ThirdParty $drop, ?User $user = null): int
    {
        if ($keep->id === $drop->id || $keep->company?->id !== $drop->company?->id) {
            throw new \DomainException('Fusion impossible : tiers identiques ou de sociétés différentes.');
        }
        $conn = $this->em->getConnection();
        $moved = 0;
        $conn->beginTransaction();
        try {
            foreach ($this->em->getMetadataFactory()->getAllMetadata() as $meta) {
                foreach ($meta->associationMappings as $name => $assoc) {
                    if (($assoc->targetEntity ?? null) !== ThirdParty::class || !$assoc->isToOne() || !$assoc->isOwningSide()) {
                        continue;
                    }
                    $col = $assoc->joinColumns[0]->name ?? null;
                    if ($col) {
                        $moved += (int) $conn->executeStatement(sprintf('UPDATE %s SET %s = ? WHERE %s = ?', $meta->getTableName(), $col, $col), [$keep->id, $drop->id]);
                    }
                }
            }
            // Données de la fiche : on complète les champs vides, et l'ancien contact/adresse deviennent des entrées liées.
            foreach (['email', 'phone', 'address', 'postalCode', 'city', 'taxId', 'legalForm', 'category', 'segment', 'currency', 'language', 'source'] as $f) {
                if (($keep->$f === null || $keep->$f === '') && $drop->$f) {
                    $keep->$f = $drop->$f;
                }
            }
            if ($drop->notes) {
                $keep->notes = trim(($keep->notes ? $keep->notes."\n" : '').sprintf('[Fusion %s] %s', $drop->code, $drop->notes));
            }
            $this->em->flush();
            $this->em->refresh($keep);
            $this->em->refresh($drop);
            $dropRef = $drop;
            {
                if ($dropRef->contactName && $dropRef->contactName !== $keep->contactName) {
                    $c = new \App\Entity\ThirdPartyContact();
                    $c->thirdParty = $keep;
                    $c->name = $dropRef->contactName;
                    $c->email = $dropRef->email;
                    $c->phone = $dropRef->phone;
                    $keep->contacts->add($c);
                }
                if ($dropRef->address && $dropRef->address !== $keep->address) {
                    $a = new \App\Entity\ThirdPartyAddress();
                    $a->thirdParty = $keep;
                    $a->kind = 'other';
                    $a->label = 'Issue de la fusion '.$dropRef->code;
                    $a->address = $dropRef->address;
                    $a->postalCode = $dropRef->postalCode;
                    $a->city = $dropRef->city;
                    $a->country = $dropRef->country;
                    $keep->addresses->add($a);
                }
                $this->em->flush();
                $this->em->remove($dropRef);
                $this->em->flush();
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e instanceof \DomainException ? $e : new \DomainException('Fusion impossible : '.$e->getMessage());
        }
        $this->audit->log('merge', 'third_party', $keep->id, sprintf('Fusion du tiers %s dans %s (%d lignes liées reportées)', $drop->code ?? '', $keep->code, $moved));

        return $moved;
    }
}
