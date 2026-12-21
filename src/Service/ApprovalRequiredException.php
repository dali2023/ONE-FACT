<?php

namespace App\Service;

/** Levée quand une action sensible exige l'approbation d'un responsable (demande créée ou déjà en attente). */
class ApprovalRequiredException extends \DomainException
{
}
