<?php

namespace App\Command;

use App\Entity\Company;
use App\Service\AuditService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:audit:verify', description: 'Vérifie l’intégrité (chaîne d’empreintes) du journal d’audit de chaque société')]
class AuditVerifyCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly AuditService $audit)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $bad = 0;
        foreach ([...$this->em->getRepository(Company::class)->findAll(), null] as $company) {
            [$broken, $n] = $this->audit->verify($company);
            $label = $company?->name ?? '(sans société)';
            if ($broken) {
                ++$bad;
                $output->writeln(sprintf('<error>%s : chaîne rompue à l’entrée #%d (%d entrées valides avant)</error>', $label, $broken, $n));
            } else {
                $output->writeln(sprintf('%s : %d entrée(s) chaînée(s), intègre', $label, $n));
            }
        }

        return $bad ? Command::FAILURE : Command::SUCCESS;
    }
}
