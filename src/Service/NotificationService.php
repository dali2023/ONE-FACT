<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\CompanyMembership;
use App\Entity\Notification;
use App\Entity\Product;
use App\Entity\PurchaseRequest;
use App\Entity\StockLevel;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Centre de notifications internes : alertes, tâches et messages, avec dédoublonnage par clé.
 * Les notifications sont créées par les services métier (approbations, demandes d'achat…)
 * et par scan() (factures échues, stock bas) — à planifier via `app:notifications:scan`.
 */
class NotificationService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceService $invoices,
    ) {
    }

    /**
     * @param User|iterable<User> $recipients
     *
     * @return int nombre de notifications réellement créées (hors doublons)
     */
    public function notify(Company $company, User|iterable $recipients, string $type, string $title, ?string $body = null, ?string $url = null, string $severity = 'info', ?string $dedupeKey = null, ?User $sender = null): int
    {
        $recipients = $recipients instanceof User ? [$recipients] : $recipients;
        $created = 0;
        $seen = [];
        foreach ($recipients as $user) {
            if (isset($seen[$user->id]) || !$user->active) {
                continue;
            }
            $seen[$user->id] = true;
            if ($sender && $sender->id === $user->id && $type !== 'message') {
                continue; // inutile de notifier l'auteur de sa propre action
            }
            if ($dedupeKey !== null && $this->em->getRepository(Notification::class)->findOneBy(['recipient' => $user, 'dedupeKey' => $dedupeKey])) {
                continue;
            }
            $n = new Notification();
            $n->company = $company;
            $n->recipient = $user;
            $n->sender = $sender;
            $n->type = isset(Notification::TYPES[$type]) ? $type : 'info';
            $n->severity = isset(Notification::SEVERITIES[$severity]) ? $severity : 'info';
            $n->title = mb_substr($title, 0, 200);
            $n->body = $body !== null ? mb_substr($body, 0, 4000) : null;
            $n->url = $url;
            $n->dedupeKey = $dedupeKey !== null ? mb_substr($dedupeKey, 0, 120) : null;
            $this->em->persist($n);
            ++$created;
        }
        if ($created) {
            $this->em->flush();
        }

        return $created;
    }

    /**
     * @param list<string> $roles clés de rôle (admin, direction, achat…)
     *
     * @return list<User>
     */
    public function usersWithRoles(Company $company, array $roles): array
    {
        $users = [];
        foreach ($this->em->getRepository(CompanyMembership::class)->findBy(['company' => $company, 'active' => true]) as $m) {
            if ($m->user && in_array($m->role, $roles, true)) {
                $users[$m->user->id] = $m->user;
            }
        }

        return array_values($users);
    }

    /** @return list<User> utilisateurs actifs de la société */
    public function companyUsers(Company $company): array
    {
        $users = [];
        foreach ($this->em->getRepository(CompanyMembership::class)->findBy(['company' => $company, 'active' => true]) as $m) {
            if ($m->user?->active) {
                $users[$m->user->id] = $m->user;
            }
        }

        return array_values($users);
    }

    public function unreadCount(User $user): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(n.id)')->from(Notification::class, 'n')
            ->andWhere('n.recipient = :u')->andWhere('n.readAt IS NULL')->setParameter('u', $user)
            ->getQuery()->getSingleScalarResult();
    }

    public function markRead(Notification $n): void
    {
        if (!$n->readAt) {
            $n->readAt = new \DateTimeImmutable();
            $this->em->flush();
        }
    }

    public function markAllRead(User $user): int
    {
        return (int) $this->em->createQueryBuilder()->update(Notification::class, 'n')
            ->set('n.readAt', ':now')->andWhere('n.recipient = :u')->andWhere('n.readAt IS NULL')
            ->setParameter('now', new \DateTimeImmutable())->setParameter('u', $user)->getQuery()->execute();
    }

    /** Suppression des notifications lues de plus de N jours. */
    public function purge(int $days = 90): int
    {
        return (int) $this->em->createQueryBuilder()->delete(Notification::class, 'n')
            ->andWhere('n.readAt IS NOT NULL')->andWhere('n.readAt < :d')
            ->setParameter('d', new \DateTimeImmutable("-{$days} days"))->getQuery()->execute();
    }

    /**
     * Génère les alertes périodiques de la société (idempotent grâce au dédoublonnage).
     *
     * @return int notifications créées
     */
    public function scan(Company $company): int
    {
        $created = 0;
        $finance = $this->usersWithRoles($company, ['admin', 'direction', 'facturier']);

        // Factures échues → finance (+ commercial propriétaire).
        $invoices = $this->em->getRepository(CommercialDocument::class)->findBy(['company' => $company, 'type' => 'invoice']);
        foreach ($invoices as $invoice) {
            if (!in_array($invoice->status, ['validated', 'partially_paid'], true) || !$this->invoices->isOverdue($invoice)) {
                continue;
            }
            $days = $this->invoices->getDaysOverdue($invoice);
            $recipients = $finance;
            if ($invoice->owner) {
                $recipients[] = $invoice->owner;
            }
            $created += $this->notify(
                $company, $recipients, 'alert',
                sprintf('Facture %s échue', $invoice->number),
                sprintf('%s — échue depuis %d jour(s), reste %s %s.', $invoice->thirdParty?->name ?? 'Client', $days, number_format($this->invoices->getBalance($invoice), 2, ',', ' '), $invoice->currency),
                '/documents/'.$invoice->id, 'danger', 'overdue:'.$invoice->id,
            );
        }

        // Stock sous le seuil minimum → stock, achats, direction.
        $logistics = $this->usersWithRoles($company, ['admin', 'direction', 'stock', 'achat']);
        foreach ($this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true, 'type' => 'stockable']) as $product) {
            if ((float) $product->minStock <= 0) {
                continue;
            }
            $available = 0.0;
            foreach ($this->em->getRepository(StockLevel::class)->findBy(['product' => $product]) as $level) {
                $available += $level->getAvailable();
            }
            if ($available <= (float) $product->minStock) {
                // Une nouvelle alerte par « épisode » de rupture : la clé change quand le stock repasse au-dessus puis redescend (clé datée du mois).
                $created += $this->notify(
                    $company, $logistics, 'alert',
                    sprintf('Stock bas : %s', $product->name),
                    sprintf('%s disponible(s) pour un seuil de %s.', rtrim(rtrim(number_format($available, 2, ',', ' '), '0'), ','), rtrim(rtrim(number_format((float) $product->minStock, 2, ',', ' '), '0'), ',')),
                    '/produits/'.$product->id, 'warning', 'lowstock:'.$product->id.':'.date('Ym'),
                );
            }
        }

        // Demandes d'achat soumises → approbateurs (tâche).
        foreach ($this->em->getRepository(PurchaseRequest::class)->findBy(['company' => $company, 'status' => 'submitted']) as $req) {
            $created += $this->notify(
                $company, $this->usersWithRoles($company, ['admin', 'direction']), 'task',
                sprintf('Demande d’achat %s à décider', $req->reference), null,
                '/achats/demandes/'.$req->id, 'warning', 'pr-pending:'.$req->id, $req->requestedBy,
            );
        }

        return $created;
    }
}
