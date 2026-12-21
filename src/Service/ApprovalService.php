<?php

namespace App\Service;

use App\Entity\ApprovalRequest;
use App\Entity\Company;
use App\Entity\CommercialDocument;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Workflow d'approbation paramétrable (désactivé par défaut) : seuils de montant, remises élevées, annulations.
 *
 * Mécanisme : avant une action sensible, `guard()` évalue les règles actives. Si l'une s'applique et que
 * l'utilisateur n'est pas dispensé, une demande est créée et l'action est refusée (ApprovalRequiredException).
 * Un approbateur décide ; l'utilisateur relance ensuite l'action, qui consomme l'approbation (à usage unique,
 * valable tant que le montant du document n'a pas changé).
 */
class ApprovalService
{
    public const DEFAULTS = [
        'enabled' => false,
        'exempt_approvers' => true,
        'amount' => ['enabled' => true, 'threshold' => 10000.0, 'types' => ['order', 'invoice', 'purchase_order', 'credit_note']],
        'discount' => ['enabled' => true, 'threshold' => 15.0],
        'cancellation' => ['enabled' => true, 'min_amount' => 0.0],
    ];

    public const AMOUNT_TYPES = ['order' => 'Commandes clients', 'invoice' => 'Factures', 'credit_note' => 'Avoirs', 'purchase_order' => 'Commandes fournisseurs', 'quote' => 'Devis'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PermissionService $permissions,
        private readonly AuditService $audit,
        private readonly NotificationService $notifications,
    ) {
    }

    /** Configuration effective (valeurs enregistrées complétées par les valeurs par défaut). */
    public function config(?Company $company): array
    {
        $saved = (array) ($company?->approvalConfig ?? []);

        return array_replace_recursive(self::DEFAULTS, $saved);
    }

    public function isEnabled(?Company $company): bool
    {
        return (bool) $this->config($company)['enabled'];
    }

    public function canDecide(?User $user): bool
    {
        return $user !== null && $this->permissions->can($user, 'approval.decide');
    }

    /**
     * Évalue les règles pour (document, action). Ne fait rien si l'approbation n'est pas requise ou déjà accordée.
     *
     * @throws ApprovalRequiredException
     */
    public function guard(CommercialDocument $doc, string $action, User $user, ?string $justification = null): void
    {
        $company = $doc->company;
        if (!$this->isEnabled($company)) {
            return;
        }
        $reasons = $this->reasons($doc, $action);
        if (!$reasons) {
            return;
        }
        $cfg = $this->config($company);
        if ($cfg['exempt_approvers'] && $this->canDecide($user)) {
            $this->audit->log('approval', 'document', $doc->id, sprintf('%s de %s %s sans demande : utilisateur habilité à approuver (%s)', ApprovalRequest::ACTION_LABELS[$action] ?? $action, $doc->getTypeLabel(), $doc->number, implode(' ; ', $reasons)));

            return;
        }
        // Approbation déjà accordée, non consommée et toujours valable ?
        $approved = $this->em->getRepository(ApprovalRequest::class)->findBy(['document' => $doc, 'action' => $action, 'status' => 'approved', 'consumed' => false], ['id' => 'DESC']);
        foreach ($approved as $req) {
            if (abs((float) $req->amount - (float) $doc->total) < 0.0005) {
                $req->consumed = true;
                $this->em->flush();
                $this->audit->log('approval', 'document', $doc->id, sprintf('Approbation #%d utilisée pour %s de %s', $req->id, mb_strtolower(ApprovalRequest::ACTION_LABELS[$action] ?? $action), $doc->number));

                return;
            }
            $req->status = 'expired';
        }
        $this->em->flush();
        $pending = $this->em->getRepository(ApprovalRequest::class)->findOneBy(['document' => $doc, 'action' => $action, 'status' => 'pending']);
        if ($pending) {
            throw new ApprovalRequiredException(sprintf('Approbation requise (%s) : la demande #%d est en attente de décision.', implode(' ; ', $reasons), $pending->id));
        }
        $req = new ApprovalRequest();
        $req->company = $company;
        $req->document = $doc;
        $req->action = $action;
        $req->reasons = $reasons;
        $req->amount = (string) $doc->total;
        $req->justification = $justification ? mb_substr($justification, 0, 2000) : null;
        $req->requestedBy = $user;
        $this->em->persist($req);
        $this->em->flush();
        $this->audit->log('approval', 'document', $doc->id, sprintf('Demande d’approbation #%d : %s de %s %s (%s)', $req->id, mb_strtolower(ApprovalRequest::ACTION_LABELS[$action] ?? $action), $doc->getTypeLabel(), $doc->number, implode(' ; ', $reasons)));

        $this->notifications->notify(
            $company, $this->notifications->usersWithRoles($company, ['admin', 'direction']), 'task',
            sprintf('Approbation à décider : %s %s', mb_strtolower(ApprovalRequest::ACTION_LABELS[$action] ?? $action), $doc->number),
            implode(' ; ', $reasons), '/approbations', 'warning', 'approval:'.$req->id, $user,
        );

        throw new ApprovalRequiredException(sprintf('Approbation requise (%s) : demande #%d envoyée aux approbateurs. Relancez l’action une fois la demande approuvée.', implode(' ; ', $reasons), $req->id));
    }

    /** @return list<string> motifs déclenchés par les règles actives */
    public function reasons(CommercialDocument $doc, string $action): array
    {
        $cfg = $this->config($doc->company);
        $out = [];
        $total = (float) $doc->total;
        $fmt = fn (float $v) => number_format($v, 2, ',', ' ');
        if ($action !== 'cancel') {
            $a = $cfg['amount'];
            if ($a['enabled'] && in_array($doc->type, (array) $a['types'], true) && $total > (float) $a['threshold']) {
                $out[] = sprintf('montant %s supérieur au seuil de %s', $fmt($total), $fmt((float) $a['threshold']));
            }
            $d = $cfg['discount'];
            if ($d['enabled'] && in_array($doc->type, ['quote', 'order', 'invoice'], true)) {
                $max = 0.0;
                foreach ($doc->lines as $line) {
                    $max = max($max, (float) $line->discountPercent);
                }
                if ($max > (float) $d['threshold']) {
                    $out[] = sprintf('remise de ligne de %s %% supérieure au seuil de %s %%', $fmt($max), $fmt((float) $d['threshold']));
                }
            }
        } else {
            $c = $cfg['cancellation'];
            if ($c['enabled'] && !$doc->isDraft() && $total >= (float) $c['min_amount']) {
                $out[] = (float) $c['min_amount'] > 0
                    ? sprintf('annulation d’un document de %s (seuil %s)', $fmt($total), $fmt((float) $c['min_amount']))
                    : 'annulation d’un document validé';
            }
        }

        return $out;
    }

    public function decide(ApprovalRequest $req, User $user, bool $approve, ?string $note): void
    {
        if ($req->status !== 'pending') {
            throw new \DomainException('Cette demande a déjà été traitée.');
        }
        if (!$this->canDecide($user)) {
            throw new \DomainException('Vous n’êtes pas habilité à approuver.');
        }
        if ($req->requestedBy?->id === $user->id && !$this->permissions->canOverrideControls($user)) {
            throw new \DomainException('Séparation des tâches : vous ne pouvez pas approuver votre propre demande.');
        }
        if (!$approve && trim((string) $note) === '') {
            throw new \DomainException('Un motif est obligatoire pour refuser.');
        }
        $req->status = $approve ? 'approved' : 'rejected';
        $req->decidedBy = $user;
        $req->decidedAt = new \DateTimeImmutable();
        $req->decisionNote = $note ? mb_substr($note, 0, 2000) : null;
        $this->em->flush();
        if ($req->requestedBy && $req->company) {
            $this->notifications->notify(
                $req->company, $req->requestedBy, 'info',
                sprintf('Demande d’approbation %s', $approve ? 'approuvée' : 'refusée'),
                sprintf('%s %s%s', ApprovalRequest::ACTION_LABELS[$req->action] ?? $req->action, $req->document?->number, $note ? ' — '.$note : ''),
                '/documents/'.$req->document?->id, $approve ? 'success' : 'danger', 'approval-decision:'.$req->id, $user,
            );
        }
        $this->audit->log('approval', 'document', $req->document?->id, sprintf('Demande d’approbation #%d %s pour %s', $req->id, $approve ? 'approuvée' : 'refusée', $req->document?->number), ['note' => $note]);
    }

    public function cancel(ApprovalRequest $req, User $user): void
    {
        if ($req->status !== 'pending' || ($req->requestedBy?->id !== $user->id && !$this->canDecide($user))) {
            throw new \DomainException('Demande non annulable.');
        }
        $req->status = 'cancelled';
        $this->em->flush();
    }

    public function pendingCount(Company $company): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(r.id)')->from(ApprovalRequest::class, 'r')
            ->andWhere('r.company = :c')->andWhere('r.status = :s')->setParameter('c', $company)->setParameter('s', 'pending')
            ->getQuery()->getSingleScalarResult();
    }
}
