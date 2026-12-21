<?php

namespace App\EventSubscriber;

use App\Entity\AuditLog;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;

/** Le journal d'audit est en ajout seul : toute modification ou suppression via l'ORM est refusée. */
#[AsDoctrineListener(event: Events::preUpdate)]
#[AsDoctrineListener(event: Events::preRemove)]
class AuditImmutabilitySubscriber
{
    public function preUpdate(PreUpdateEventArgs $args): void
    {
        if ($args->getObject() instanceof AuditLog) {
            throw new \LogicException('Le journal d’audit est non modifiable.');
        }
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        if ($args->getObject() instanceof AuditLog) {
            throw new \LogicException('Le journal d’audit est non supprimable.');
        }
    }
}
